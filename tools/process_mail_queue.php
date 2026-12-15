<?php
// Background CLI worker for email_queue.
// Uses a single persistent SMTPKeepAlive connection + non-blocking flock so multiple triggers coalesce cleanly.
if (PHP_SAPI !== 'cli') {
    http_response_code(403);
    exit('CLI only.');
}

@set_time_limit(0);
@ignore_user_abort(true);

require_once __DIR__ . '/../includes/db_connect.php';
require_once __DIR__ . '/../includes/email_config.php';
require_once __DIR__ . '/../includes/award_notice.php';

// Cross-platform, UID-independent single-worker lock via MySQL GET_LOCK (auto-releases on process exit/crash)
$got_lock = (int) $pdo->query("SELECT GET_LOCK('scholarlink_mail_worker', 0)")->fetchColumn();
if ($got_lock !== 1) {
    exit(0); // Another worker is already draining the queue
}

use PHPMailer\PHPMailer\PHPMailer;

// Recover jobs stuck in Processing for > 5 minutes (e.g., if a previous process crashed)
try {
    $pdo->exec("UPDATE email_queue SET Status = 'Pending' WHERE Status = 'Processing' AND CreatedAt < DATE_SUB(NOW(), INTERVAL 5 MINUTE) AND Attempts < 3");
} catch (Throwable $e) {}

$mail = null;
$openMailer = function () use (&$mail): PHPMailer {
    if ($mail instanceof PHPMailer) {
        $mail->clearAllRecipients();
        $mail->clearAttachments();
        $mail->clearCustomHeaders();
        return $mail;
    }
    $m = new PHPMailer(true);
    configureMailer($m, 'TAU ScholarLink');
    $m->SMTPKeepAlive = true;
    $m->Timeout = 15;
    $m->isHTML(true);
    return $mail = $m;
};

$resetMailer = function () use (&$mail): void {
    if ($mail instanceof PHPMailer) {
        try { $mail->smtpClose(); } catch (Throwable $e) {}
    }
    $mail = null;
};

$max_total = 400;
$processed = 0;
$sent_on_conn = 0;

while ($processed < $max_total) {
    $jobs = $pdo->query("SELECT * FROM email_queue WHERE Status = 'Pending' AND Attempts < 3 ORDER BY QueueID ASC LIMIT 25")->fetchAll(PDO::FETCH_ASSOC);
    if (!$jobs) break;

    $ids = array_map(fn($j) => (int) $j['QueueID'], $jobs);
    $pdo->exec("UPDATE email_queue SET Status = 'Processing', Attempts = Attempts + 1 WHERE QueueID IN (" . implode(',', $ids) . ")");

    foreach ($jobs as $job) {
        $qid = (int) $job['QueueID'];
        $processed++;
        try {
            // Rotate the KeepAlive SMTP connection every 20 emails so Gmail never drops a long-lived session
            if ($sent_on_conn >= 20) {
                $resetMailer();
                $sent_on_conn = 0;
            }
            $m = $openMailer();
            $m->addAddress($job['RecipientEmail'], $job['RecipientName']);

            if ($job['JobType'] === 'award_notice') {
                $payload = json_decode((string) $job['PayloadJson'], true) ?: [];
                $app_id = (int) ($payload['application_id'] ?? 0);
                $copy = $app_id > 0 ? awardNoticeForApplication($pdo, $app_id) : null;
                if (!$copy) {
                    $pdo->prepare("UPDATE email_queue SET Status = 'Failed', LastError = 'Application no longer approved' WHERE QueueID = ?")->execute([$qid]);
                    continue;
                }
                $app = $copy['app'];
                $name = awardDisplayName($copy['scholarship'], $copy['notice']);
                $notice = $copy['notice'];
                $first = htmlspecialchars((string) $app['FirstName'], ENT_QUOTES, 'UTF-8');
                $sname = htmlspecialchars($name, ENT_QUOTES, 'UTF-8');
                $m->Subject = "Congratulations! Approval Notice — $name";
                $req_html = '';
                if (!empty($notice['Requirements'])) {
                    $items = '';
                    foreach ($notice['Requirements'] as $r) {
                        $items .= '<li>' . htmlspecialchars((string) $r['text'], ENT_QUOTES, 'UTF-8') . '</li>';
                    }
                    $req_html = '<p style="color:#475569;margin-bottom:6px;">' . htmlspecialchars((string) $notice['Intro'], ENT_QUOTES, 'UTF-8') . '</p><ol style="color:#334155;line-height:1.6;">' . $items . '</ol>';
                }
                $dl_html = !empty($notice['SubmissionDeadline'])
                    ? '<p style="color:#b91c1c;font-weight:bold;">Last day of submission: ' . htmlspecialchars(date('l, F j, Y', strtotime($notice['SubmissionDeadline'])), ENT_QUOTES, 'UTF-8') . '</p>'
                    : '';
                $m->Body = "<div style='font-family:Arial,sans-serif;max-width:600px;margin:auto;border:1px solid #e2e8f0;border-radius:24px;padding:36px;'>"
                    . "<h2 style='color:#16a34a;font-weight:900;'>Congratulations, $first!</h2>"
                    . "<p style='color:#475569;line-height:1.6;'>Your application for <strong>$sname</strong> has been officially <strong>APPROVED</strong>. Your personal Approval Notice PDF is attached to this email.</p>"
                    . $req_html . $dl_html
                    . "<p style='color:#64748b;font-size:12px;margin-top:20px;'>You can also download your Approval Notice anytime from My Applications in ScholarLink.</p></div>";
                $m->AltBody = "Congratulations $first! Your application for $name has been APPROVED. Your Approval Notice PDF is attached.";
                $m->addStringAttachment($copy['pdf'], $copy['filename'], 'base64', 'application/pdf');
            } else {
                $m->Subject = (string) $job['Subject'];
                $m->Body    = (string) $job['BodyHtml'];
                $m->AltBody = (string) ($job['BodyText'] ?: strip_tags((string) $job['BodyHtml']));
            }

            $m->send();
            $sent_on_conn++;
            $pdo->prepare("UPDATE email_queue SET Status = 'Sent', SentAt = NOW(), LastError = NULL WHERE QueueID = ?")->execute([$qid]);
            if (!empty($job['BroadcastID'])) {
                $pdo->prepare("UPDATE broadcast_announcements SET EmailsSent = EmailsSent + 1 WHERE BroadcastID = ?")->execute([(int) $job['BroadcastID']]);
            }
            // Gentle pacing (~5 emails/sec max) to respect SMTP rate limits during large batches
            usleep(200000);
        } catch (Throwable $e) {
            $err = mb_substr($e->getMessage(), 0, 500);
            error_log("Mail queue job #$qid failed: $err");
            $attempts = (int) $job['Attempts'] + 1;
            $next_status = $attempts >= 3 ? 'Failed' : 'Pending';
            $pdo->prepare("UPDATE email_queue SET Status = ?, LastError = ? WHERE QueueID = ?")->execute([$next_status, $err, $qid]);
            $resetMailer(); // Re-establish clean SMTP session on next job
            $sent_on_conn = 0;
            usleep(500000); // Brief cool-off before retry/next job
        }
    }
}

$resetMailer();
$more_pending = (int) $pdo->query("SELECT COUNT(*) FROM email_queue WHERE Status = 'Pending' AND Attempts < 3")->fetchColumn();
try { $pdo->query("SELECT RELEASE_LOCK('scholarlink_mail_worker')"); } catch (Throwable $e) {}

// If a huge batch (>400) still has pending jobs, spawn a fresh worker process to keep memory flat
if ($more_pending > 0) {
    require_once __DIR__ . '/../includes/mail_queue.php';
    triggerMailQueueWorker();
}
