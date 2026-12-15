<?php
// Async email queue helpers: enqueue in ~1ms, then trigger a detached CLI worker
// that sends all pending emails over a single persistent SMTPKeepAlive connection.

if (!function_exists('queueHtmlEmail')) {

function buildScholarshipEmailContent(string $first_name, string $scholarship_name, string $status, string $reason = ''): array {
    $safe_name   = htmlspecialchars($first_name, ENT_QUOTES, 'UTF-8');
    $safe_sch    = htmlspecialchars($scholarship_name, ENT_QUOTES, 'UTF-8');
    $clean_reason = trim($reason);
    $safe_reason = $clean_reason !== '' ? nl2br(htmlspecialchars($clean_reason, ENT_QUOTES, 'UTF-8')) : '';

    $subject = 'Scholarship Application Update';
    $body = "There has been an update to your application for <strong>$safe_sch</strong>.";
    $plain = "Hello $first_name,\n\nThere has been an update to your application for $scholarship_name (Status: $status).";

    if ($status === 'Approved') {
        $subject = 'Congratulations! Scholarship Approved';
        $body = "We are pleased to inform you that your application for <strong>$safe_sch</strong> has been <strong>APPROVED</strong>.";
        $plain = "Hello $first_name,\n\nCongratulations! Your application for $scholarship_name has been APPROVED.";
    } elseif ($status === 'Under Review') {
        $subject = 'Update: Application Under Review';
        $body = "Your application for <strong>$safe_sch</strong> is now being <strong>EVALUATED</strong> by our committee.";
        $plain = "Hello $first_name,\n\nYour application for $scholarship_name is now under review.";
    } elseif ($status === 'Shortlisted') {
        $subject = 'Great News! You are Shortlisted';
        $body = "You have been <strong>SHORTLISTED</strong> for <strong>$safe_sch</strong>. Please stay tuned for interview details.";
        $plain = "Hello $first_name,\n\nYou have been SHORTLISTED for $scholarship_name.";
    } elseif ($status === 'For Resubmission') {
        $subject = 'Action Required: Application Corrections Needed';
        $body = "Your application for <strong>$safe_sch</strong> requires corrections before it can proceed. Please log in to update and resubmit your requirements.";
        $plain = "Hello $first_name,\n\nYour application for $scholarship_name requires corrections.";
    } elseif ($status === 'Withdrawn') {
        $subject = "Scholarship Application Closed — $scholarship_name";
        $body = "Your application for <strong>$safe_sch</strong> has been closed.";
        $plain = "Hello $first_name,\n\nYour application for $scholarship_name has been closed.";
    } elseif (in_array($status, ['Rejected', 'Disqualified'], true)) {
        $subject = "Scholarship Application Update — $scholarship_name";
        $body = "Thank you for your interest in <strong>$safe_sch</strong>. We regret to inform you that your application was <strong>" . htmlspecialchars($status, ENT_QUOTES, 'UTF-8') . "</strong>.";
        $plain = "Hello $first_name,\n\nThank you for your interest in $scholarship_name. Your application was $status.";
    }

    $reason_box = '';
    if ($safe_reason !== '') {
        $box_bg = in_array($status, ['Rejected', 'Disqualified'], true) ? '#fef2f2' : '#fffbeb';
        $box_bd = in_array($status, ['Rejected', 'Disqualified'], true) ? '#fecaca' : '#fde68a';
        $box_tx = in_array($status, ['Rejected', 'Disqualified'], true) ? '#991b1b' : '#92400e';
        $reason_box = "
            <div style='background: $box_bg; border: 1px solid $box_bd; border-radius: 14px; padding: 16px 18px; margin: 16px 0;'>
                <p style='margin: 0 0 6px; font-size: 11px; font-weight: 800; text-transform: uppercase; letter-spacing: 1px; color: $box_tx;'>Reason</p>
                <p style='margin: 0; color: $box_tx; line-height: 1.55; font-size: 14px;'>$safe_reason</p>
            </div>";
        $plain .= "\n\nReason: $clean_reason";
    }

    $html = "
        <div style='font-family: Arial, sans-serif; max-width: 600px; margin: auto; border: 1px solid #e2e8f0; border-radius: 24px; padding: 40px;'>
            <h2 style='color: #2563eb; font-weight: 900;'>Hello, $safe_name!</h2>
            <p style='color: #475569; line-height: 1.6;'>$body</p>
            $reason_box
            <p style='color: #475569; line-height: 1.6;'>Log in to the ScholarLink portal for full details and next steps.</p>
        </div>";
    $plain .= "\n\nLog in to the ScholarLink portal for full details.";

    return ['subject' => $subject, 'html' => $html, 'text' => $plain];
}

function findPhpCliBinary(): ?string {
    $env = is_file(__DIR__ . '/../.env') ? (@parse_ini_file(__DIR__ . '/../.env') ?: []) : [];
    $override = trim((string) ($env['PHP_CLI_BIN'] ?? getenv('PHP_CLI_BIN') ?: ''));
    if ($override !== '' && is_file($override)) return $override;

    $is_win = stripos(PHP_OS_FAMILY, 'Win') === 0;
    if (PHP_SAPI === 'cli' && defined('PHP_BINARY') && is_file(PHP_BINARY)) {
        return PHP_BINARY;
    }

    $candidates = [];
    if (defined('PHP_BINDIR') && PHP_BINDIR) {
        $candidates[] = PHP_BINDIR . DIRECTORY_SEPARATOR . ($is_win ? 'php.exe' : 'php');
    }
    if ($is_win) {
        $candidates[] = 'C:\\xampp\\php\\php.exe';
    } else {
        $candidates[] = '/opt/lampp/bin/php';
        $candidates[] = '/usr/bin/php';
        $candidates[] = '/usr/local/bin/php';
    }
    foreach ($candidates as $bin) {
        if ($bin && is_file($bin) && ($is_win || is_executable($bin))) {
            return $bin;
        }
    }
    return null;
}

function canRunBackgroundMailWorker(): bool {
    $disabled = array_map('trim', explode(',', (string) ini_get('disable_functions')));
    $is_win = stripos(PHP_OS_FAMILY, 'Win') === 0;
    $fn = $is_win ? 'popen' : 'exec';
    return function_exists($fn) && !in_array($fn, $disabled, true) && findPhpCliBinary() !== null;
}

function triggerMailQueueWorker(): bool {
    if (!canRunBackgroundMailWorker()) return false;
    $php = findPhpCliBinary();
    $worker = realpath(__DIR__ . '/../tools/process_mail_queue.php');
    if (!$php || !$worker) return false;

    $is_win = stripos(PHP_OS_FAMILY, 'Win') === 0;
    if ($is_win) {
        $cmd = 'start /B "" ' . escapeshellarg($php) . ' ' . escapeshellarg($worker);
        $h = @popen($cmd, 'r');
        if ($h) {
            pclose($h);
            return true;
        }
        return false;
    }

    // Fully detached on Linux so Apache/PHP never waits for the child process
    $cmd = escapeshellarg($php) . ' ' . escapeshellarg($worker) . ' < /dev/null > /dev/null 2>&1 &';
    @exec($cmd);
    return true;
}

function queueHtmlEmail(PDO $pdo, string $to_email, string $to_name, string $subject, string $body_html, string $body_text = '', ?int $broadcast_id = null): bool {
    $to_email = trim($to_email);
    if ($to_email === '' || !filter_var($to_email, FILTER_VALIDATE_EMAIL)) return false;
    try {
        $st = $pdo->prepare("
            INSERT INTO email_queue (JobType, RecipientEmail, RecipientName, Subject, BodyHtml, BodyText, BroadcastID, Status)
            VALUES ('html', ?, ?, ?, ?, ?, ?, 'Pending')
        ");
        $st->execute([$to_email, mb_substr(trim($to_name), 0, 160), mb_substr($subject, 0, 255), $body_html, $body_text, $broadcast_id]);
        return true;
    } catch (Throwable $e) {
        error_log('queueHtmlEmail failed: ' . $e->getMessage());
        return false;
    }
}

function scheduleMailQueueWorker(): bool {
    static $scheduled = false;
    if (!canRunBackgroundMailWorker()) return false;
    if (!$scheduled) {
        $scheduled = true;
        register_shutdown_function(static function () {
            triggerMailQueueWorker();
        });
    }
    return true;
}

function queueScholarshipEmail(PDO $pdo, string $to_email, string $first_name, string $scholarship_name, string $status, string $reason = '', bool $auto_trigger = true): bool {
    $c = buildScholarshipEmailContent($first_name, $scholarship_name, $status, $reason);
    if (canRunBackgroundMailWorker() && queueHtmlEmail($pdo, $to_email, $first_name, $c['subject'], $c['html'], $c['text'])) {
        if ($auto_trigger) scheduleMailQueueWorker();
        return true;
    }
    // Sync fallback if CLI worker cannot be spawned
    require_once __DIR__ . '/email_config.php';
    return function_exists('sendScholarshipEmail') && (bool) sendScholarshipEmail($to_email, $first_name, $scholarship_name, $status, $reason, true);
}

function queueAwardNoticeEmail(PDO $pdo, int $application_id, string $to_email, string $to_name, bool $auto_trigger = true): bool {
    $to_email = trim($to_email);
    if ($to_email === '' || !filter_var($to_email, FILTER_VALIDATE_EMAIL)) return false;
    if (!canRunBackgroundMailWorker()) return false;
    try {
        $st = $pdo->prepare("
            INSERT INTO email_queue (JobType, RecipientEmail, RecipientName, Subject, PayloadJson, Status)
            VALUES ('award_notice', ?, ?, 'Approval Notice', ?, 'Pending')
        ");
        $st->execute([$to_email, mb_substr(trim($to_name), 0, 160), json_encode(['application_id' => $application_id])]);
        if ($auto_trigger) scheduleMailQueueWorker();
        return true;
    } catch (Throwable $e) {
        error_log('queueAwardNoticeEmail failed: ' . $e->getMessage());
        return false;
    }
}

}
