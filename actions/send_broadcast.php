<?php
session_start();
require '../includes/db_connect.php';
require_once '../includes/colleges.php';

$role = (string) ($_SESSION['role'] ?? '');
$me = (int) ($_SESSION['user_id'] ?? 0);
if (empty($_SESSION['logged_in']) || !in_array($role, ['Super_Admin', 'Internal_Admin', 'External_Admin'], true)) {
    http_response_code(403);
    exit('Unauthorized.');
}

function broadcastRecipients(PDO $pdo, string $role, int $me, int $sid, string $status, string $program): array {
    $is_external = ($role === 'External_Admin');
    $norm_prog = normalizeCollegeProgramFilter($pdo, $program);

    // If targeting ALL students (no scholarship filter, status='all_students', non-external)
    if (!$is_external && $sid === 0 && $status === 'all_students') {
        $where = ["u.Role = 'Student'", "COALESCE(u.AccountStatus, 'Active') = 'Active'"];
        $params = [];
        if ($norm_prog !== '') {
            appendCollegeProgramSqlFilter($pdo, $norm_prog, 'u.ProgramID', 'u.Major', $where, $params, false);
        }
        $st = $pdo->prepare("SELECT u.UserID, u.FirstName, u.LastName, u.Email FROM users u WHERE " . implode(' AND ', $where));
        $st->execute($params);
        return $st->fetchAll(PDO::FETCH_ASSOC);
    }

    $where = ["u.Role = 'Student'"];
    $params = [];
    if ($is_external) {
        $where[] = 's.CreatedBy = ?';
        $params[] = $me;
    }
    if ($sid > 0) {
        $where[] = 'a.ScholarshipID = ?';
        $params[] = $sid;
    }
    if ($status === 'Approved') {
        $where[] = "a.Status = 'Approved'";
    } elseif ($status === 'Shortlisted') {
        $where[] = "a.Status = 'Shortlisted'";
    } elseif ($status === 'Pending') {
        $where[] = "a.Status IN ('Pending', 'Submitted', 'Under Review', 'Under_Review', 'For Resubmission')";
    } elseif ($status === 'Waitlisted') {
        $where[] = "a.Status IN ('Waitlisted', 'Waitlist Offered')";
    } elseif ($status === 'Rejected') {
        $where[] = "a.Status IN ('Rejected', 'Disqualified')";
    } else {
        $where[] = "a.Status <> 'Draft'";
    }
    if ($norm_prog !== '') {
        appendCollegeProgramSqlFilter($pdo, $norm_prog, 'u.ProgramID', 'u.Major', $where, $params, false);
    }

    $st = $pdo->prepare("
        SELECT DISTINCT u.UserID, u.FirstName, u.LastName, u.Email
        FROM application a
        JOIN users u ON u.UserID = a.UserID
        JOIN scholarship s ON s.ScholarshipID = a.ScholarshipID
        WHERE " . implode(' AND ', $where)
    );
    $st->execute($params);
    return $st->fetchAll(PDO::FETCH_ASSOC);
}

// Live recipient count preview (GET ?preview=1)
if ($_SERVER['REQUEST_METHOD'] === 'GET' && isset($_GET['preview'])) {
    header('Content-Type: application/json');
    $sid = (int) ($_GET['scholarship_id'] ?? 0);
    $status = trim((string) ($_GET['status'] ?? ''));
    $program = trim((string) ($_GET['program'] ?? ''));
    $recipients = broadcastRecipients($pdo, $role, $me, $sid, $status, $program);
    $with_email = count(array_filter($recipients, fn($r) => !empty($r['Email']) && filter_var($r['Email'], FILTER_VALIDATE_EMAIL)));
    echo json_encode(['success' => true, 'count' => count($recipients), 'with_email' => $with_email]);
    exit();
}

$portal = match($role) {
    'Super_Admin'    => '../super_admin/announcements.php',
    'Internal_Admin' => '../internal_admin/announcements.php',
    default          => '../external_admin/announcements.php',
};

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    header('Location: ' . $portal);
    exit();
}

$title = trim((string) ($_POST['title'] ?? ''));
$message = trim((string) ($_POST['message'] ?? ''));
$type = in_array($_POST['type'] ?? '', ['info', 'success', 'warning', 'danger'], true) ? $_POST['type'] : 'info';
$sid = (int) ($_POST['scholarship_id'] ?? 0);
$status = trim((string) ($_POST['status'] ?? ''));
$program = normalizeCollegeProgramFilter($pdo, (string) ($_POST['program'] ?? ''));
$send_email = !empty($_POST['send_email']) ? 1 : 0;

if ($title === '' || $message === '') {
    $_SESSION['error'] = 'Please enter both an announcement title and message.';
    header('Location: ' . $portal);
    exit();
}
if (mb_strlen($title) > 200) $title = mb_substr($title, 0, 200);

// External Admin ownership check on chosen scholarship
if ($role === 'External_Admin' && $sid > 0) {
    $chk = $pdo->prepare("SELECT 1 FROM scholarship WHERE ScholarshipID = ? AND CreatedBy = ?");
    $chk->execute([$sid, $me]);
    if (!$chk->fetchColumn()) {
        $_SESSION['error'] = 'You can only broadcast to applicants of your own scholarships.';
        header('Location: ' . $portal);
        exit();
    }
}

$recipients = broadcastRecipients($pdo, $role, $me, $sid, $status, $program);
if (!$recipients) {
    $_SESSION['error'] = 'No students matched the selected audience filters. Nothing was sent.';
    header('Location: ' . $portal);
    exit();
}

$inserted = 0;
$emails_sent = 0;
try {
    $pdo->beginTransaction();
    $nStmt = $pdo->prepare("INSERT INTO notifications (UserID, Title, Message, Type) VALUES (?, ?, ?, ?)");
    foreach ($recipients as $r) {
        $nStmt->execute([(int) $r['UserID'], $title, $message, $type]);
        $inserted++;
    }
    $bStmt = $pdo->prepare("
        INSERT INTO broadcast_announcements
            (SenderID, SenderRole, Title, Message, NotificationType, TargetScholarshipID, TargetStatus, TargetProgram, SendEmail, RecipientCount, EmailsSent)
        VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, 0)
    ");
    $bStmt->execute([$me, $role, $title, $message, $type, $sid ?: null, $status, $program, $send_email, $inserted]);
    $broadcast_id = (int) $pdo->lastInsertId();
    $pdo->commit();

    $emails_queued = 0;
    if ($send_email) {
        require_once '../includes/mail_queue.php';
        $safe_title = htmlspecialchars($title, ENT_QUOTES, 'UTF-8');
        $safe_body = nl2br(htmlspecialchars($message, ENT_QUOTES, 'UTF-8'));
        $use_queue = canRunBackgroundMailWorker();

        if ($use_queue) {
            foreach ($recipients as $r) {
                if (empty($r['Email']) || !filter_var($r['Email'], FILTER_VALIDATE_EMAIL)) continue;
                $safe_first = htmlspecialchars((string) ($r['FirstName'] ?? 'Student'), ENT_QUOTES, 'UTF-8');
                $html = "<div style='font-family:Arial,sans-serif;max-width:600px;margin:auto;border:1px solid #e2e8f0;border-radius:18px;padding:28px;'>"
                    . "<p style='font-size:12px;font-weight:bold;color:#15803d;text-transform:uppercase;letter-spacing:1px;margin:0 0 8px;'>TAU ScholarLink Announcement</p>"
                    . "<h2 style='color:#0f172a;margin:0 0 14px;'>$safe_title</h2>"
                    . "<p style='color:#334155;'>Hello, <strong>$safe_first</strong>,</p>"
                    . "<div style='color:#334155;line-height:1.6;'>$safe_body</div>"
                    . "<hr style='border:none;border-top:1px solid #e2e8f0;margin:20px 0;'>"
                    . "<p style='font-size:11px;color:#64748b;margin:0;'>Tarlac Agricultural University · Office of Student Services and Development</p></div>";
                $text = "TAU ScholarLink Announcement: $title\n\n$message";
                if (queueHtmlEmail($pdo, $r['Email'], trim(($r['FirstName'] ?? '') . ' ' . ($r['LastName'] ?? '')), '[TAU ScholarLink] ' . $title, $html, $text, $broadcast_id)) {
                    $emails_queued++;
                }
            }
            if ($emails_queued > 0) scheduleMailQueueWorker();
        } else {
            // Sync fallback reusing a single SMTPKeepAlive connection
            try {
                require_once '../includes/email_config.php';
                $mail = new \PHPMailer\PHPMailer\PHPMailer(true);
                configureMailer($mail, 'TAU ScholarLink');
                $mail->SMTPKeepAlive = true;
                $mail->isHTML(true);
                $mail->Subject = '[TAU ScholarLink] ' . $title;
                $mail->AltBody = "TAU ScholarLink Announcement: $title\n\n$message";
                foreach ($recipients as $r) {
                    if (empty($r['Email']) || !filter_var($r['Email'], FILTER_VALIDATE_EMAIL)) continue;
                    try {
                        $mail->clearAllRecipients();
                        $mail->addAddress($r['Email'], trim(($r['FirstName'] ?? '') . ' ' . ($r['LastName'] ?? '')));
                        $safe_first = htmlspecialchars((string) ($r['FirstName'] ?? 'Student'), ENT_QUOTES, 'UTF-8');
                        $mail->Body = "<div style='font-family:Arial,sans-serif;max-width:600px;margin:auto;border:1px solid #e2e8f0;border-radius:18px;padding:28px;'>"
                            . "<p style='font-size:12px;font-weight:bold;color:#15803d;text-transform:uppercase;letter-spacing:1px;margin:0 0 8px;'>TAU ScholarLink Announcement</p>"
                            . "<h2 style='color:#0f172a;margin:0 0 14px;'>$safe_title</h2>"
                            . "<p style='color:#334155;'>Hello, <strong>$safe_first</strong>,</p>"
                            . "<div style='color:#334155;line-height:1.6;'>$safe_body</div>"
                            . "<hr style='border:none;border-top:1px solid #e2e8f0;margin:20px 0;'>"
                            . "<p style='font-size:11px;color:#64748b;margin:0;'>Tarlac Agricultural University · Office of Student Services and Development</p></div>";
                        $mail->send();
                        $emails_sent++;
                    } catch (Throwable $me_err) {
                        error_log('Broadcast email failed for ' . $r['Email'] . ': ' . $me_err->getMessage());
                    }
                }
                try { $mail->smtpClose(); } catch (Throwable $e) {}
                if ($emails_sent > 0) {
                    $pdo->prepare("UPDATE broadcast_announcements SET EmailsSent = ? WHERE BroadcastID = ?")->execute([$emails_sent, $broadcast_id]);
                }
            } catch (Throwable $e) {
                error_log('Broadcast SMTP setup error: ' . $e->getMessage());
            }
        }
    }

    $email_note = $send_email
        ? ($emails_queued > 0 ? " ($emails_queued email" . ($emails_queued === 1 ? '' : 's') . " queued for background delivery)" : " ($emails_sent email" . ($emails_sent === 1 ? '' : 's') . " sent)")
        : '';
    logAudit($pdo, $me, 'Broadcast Announcement Sent', "Sent \"$title\" to $inserted student(s)$email_note.");
    $_SESSION['success'] = "Announcement sent to $inserted student" . ($inserted === 1 ? '' : 's') . ($email_note ? " —" . ltrim($email_note) . '.' : '.');
} catch (Throwable $e) {
    if ($pdo->inTransaction()) $pdo->rollBack();
    error_log('Broadcast error: ' . $e->getMessage());
    $_SESSION['error'] = 'Failed to send announcement: ' . $e->getMessage();
}

header('Location: ' . $portal);
exit();
