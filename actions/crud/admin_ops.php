<?php
if (!defined('PROCESS_CRUD_ROUTER')) { http_response_code(403); exit('Forbidden'); }

// ==========================================
// MODULE: ADMIN ACTIONS (MOA DEACTIVATION NOTICE)
// ==========================================
if ($module === 'super_admin' && $action === 'notify_moa') {
    $scholarship_id = $_POST['scholarship_id'];
    
    try {
        $sch_stmt = $pdo->prepare("SELECT Name, CreatedBy FROM scholarship WHERE ScholarshipID = ?");
        $sch_stmt->execute([$scholarship_id]);
        $sch = $sch_stmt->fetch();

        if ($sch) {
            // Warn External Admin
            $ext_msg = "System Notice: Your scholarship program '{$sch['Name']}' is flagged for deactivation based on the Memorandum of Agreement (MOA). Please review your terms or contact the University Admin.";
            $notif = $pdo->prepare("INSERT INTO notifications (UserID, Title, Message, Type) VALUES (?, 'MOA Deactivation Notice', ?, 'warning')");
            $notif->execute([$sch['CreatedBy'], $ext_msg]);
            
            // Notify all Internal Admins
            $int_msg = "The scholarship program '{$sch['Name']}' was flagged for MOA Deactivation. The External Provider has been officially notified.";
            $internal_admins = $pdo->query("SELECT UserID FROM users WHERE Role = 'Internal_Admin'")->fetchAll(PDO::FETCH_COLUMN);
            foreach($internal_admins as $admin_id) { $notif->execute([$admin_id, $int_msg]); }

            $_SESSION['success'] = "MOA Deactivation Notice successfully sent to the External Provider and Internal Admins.";
        }
    } catch (PDOException $e) { $_SESSION['error'] = "Error: " . $e->getMessage(); }
    header("Location: ../super_admin/programs.php");
    exit();
}

if ($module === 'admin_actions' && $action === 'notify_moa') {
    $scholarship_id = $_POST['scholarship_id'];
    
    try {
        $sch_stmt = $pdo->prepare("SELECT Name, CreatedBy FROM scholarship WHERE ScholarshipID = ?");
        $sch_stmt->execute([$scholarship_id]);
        $sch = $sch_stmt->fetch();

        if ($sch) {
            $ext_msg = "System Notice: Your scholarship program '{$sch['Name']}' is flagged for deactivation based on the Memorandum of Agreement (MOA). Please review your terms or contact the University Admin.";
            $notif = $pdo->prepare("INSERT INTO notifications (UserID, Title, Message, Type) VALUES (?, 'MOA Deactivation Notice', ?, 'warning')");
            $notif->execute([$sch['CreatedBy'], $ext_msg]);

            $_SESSION['success'] = "MOA Deactivation Notice successfully sent to the External Provider.";
        }
    } catch (PDOException $e) { $_SESSION['error'] = "Error: " . $e->getMessage(); }
    header("Location: ../internal_admin/programs.php");
    exit();
}

// ==========================================
// MODULE: DISMISS SYSTEM NOTIFICATIONS
// ==========================================
if ($module === 'notifications' && $action === 'dismiss') {
    // Only the recipient can dismiss their own notice
    $stmt = $pdo->prepare("UPDATE notifications SET IsRead = 1 WHERE NotificationID = ? AND UserID = ?");
    $stmt->execute([(int) ($_POST['notif_id'] ?? 0), $_SESSION['user_id']]);
    // Back to the page the notice was on (same site only); otherwise the admin's dashboard
    $back = $_SERVER['HTTP_REFERER'] ?? '';
    if (parse_url($back, PHP_URL_HOST) !== parse_url('http://' . ($_SERVER['HTTP_HOST'] ?? ''), PHP_URL_HOST)) {
        $back = appBaseUrl() . '/' . (dashboardFor($_SESSION['role'] ?? '') ?? 'admin_login.php');
    }
    header("Location: " . $back);
    exit();
}


// ==========================================
// MODULE: LOGS (SUPER ADMIN)
// ==========================================
if ($module === 'logs') {
    require_once dirname(__DIR__, 2) . '/includes/audit_gate.php';
    if (!isAuditUnlocked()) {
        $_SESSION['error'] = "Audit logs are locked. Re-enter your password first.";
        header("Location: ../super_admin/audit_unlock.php");
        exit();
    }
    $_SESSION['error'] = "Audit logs cannot be deleted directly. Use Privacy Lifecycle after retention eligibility, legal-hold review, and approval.";
    header("Location: ../super_admin/logs.php");
    exit();
}

if ($module === 'security' && $action === 'toggle_setting') {
    $setting_key = (string) ($_POST['setting_key'] ?? '');
    $new_value = (string) ($_POST['new_value'] ?? '');

    // Only the known switches, with values they can actually take
    if ($setting_key === 'require_2fa' && $new_value !== '1') {
        $_SESSION['error'] = 'MFA is mandatory for privileged accounts and cannot be disabled.';
        header('Location: ../super_admin/security.php');exit();
    }
    $valid = ($setting_key === 'session_timeout') ? isset(SESSION_TIMEOUT_OPTIONS[(int) $new_value]) && ctype_digit($new_value)
           : (in_array($setting_key, ['require_2fa', 'strict_password'], true) && in_array($new_value, ['0', '1'], true));
    if (!$valid) {
        $_SESSION['error'] = "Invalid security setting.";
        header("Location: ../super_admin/security.php");
        exit();
    }

    // 2FA emails a code at login: every admin needs an email address first, or they'd be locked out
    if ($setting_key === 'require_2fa' && $new_value === '1') {
        $no_email = $pdo->query("SELECT CONCAT(FirstName, ' ', LastName) FROM users WHERE Role IN ('Internal_Admin', 'External_Admin', 'Super_Admin') AND AccountStatus <> 'Archived' AND (Email IS NULL OR Email NOT LIKE '%_@_%._%')")->fetchAll(PDO::FETCH_COLUMN);
        if ($no_email) {
            $_SESSION['error'] = "2FA was not turned on: these admin accounts have no valid email address to receive login codes: " . htmlspecialchars(implode(', ', $no_email)) . ".";
            header("Location: ../super_admin/security.php");
            exit();
        }
    }

    try {
        $stmt = $pdo->prepare("INSERT INTO system_settings (setting_key, setting_value) VALUES (:key, :val) ON DUPLICATE KEY UPDATE setting_value = VALUES(setting_value)");
        $stmt->execute(['val' => $new_value, 'key' => $setting_key]);

        $formatted_name = ['require_2fa' => 'Two-Factor Authentication', 'strict_password' => 'Strict Password Requirements', 'session_timeout' => 'Session Timeout'][$setting_key];
        $log_value = ($setting_key === 'session_timeout') ? SESSION_TIMEOUT_OPTIONS[(int) $new_value] : ($new_value === '1' ? 'ON' : 'OFF');

        $log = $pdo->prepare("INSERT INTO audit_log (UserID, ActionPerformed, ActionDate, Description, IPAddress) VALUES (?, 'Security Update', NOW(), ?, ?)");
        $log->execute([$_SESSION['user_id'], "Super Admin changed $formatted_name to $log_value", $_SERVER['REMOTE_ADDR']]);

        $_SESSION['success'] = "$formatted_name updated successfully!";
    } catch (PDOException $e) {
        $_SESSION['error'] = "Database Error: " . $e->getMessage();
    }
    header("Location: ../super_admin/security.php");
    exit();

    
}

if ($module === 'security' && $action === 'provider_access') {
    $providerId=(int)($_POST['provider_id']??0);$status=(string)($_POST['provider_status']??'');$until=trim((string)($_POST['access_until']??''));$reason=trim((string)($_POST['reason']??''));
    if(!in_array($status,['Active','Suspended','Revoked'],true)||($until!==''&&!preg_match('/^\d{4}-\d{2}-\d{2}$/',$until))||mb_strlen($reason)<10){$_SESSION['error']='Select a valid provider status and enter a reason of at least 10 characters.';header('Location: ../super_admin/security.php');exit();}
    $q=$pdo->prepare("SELECT CONCAT(FirstName,' ',LastName) Name,ProviderAccessStatus FROM users WHERE UserID=? AND Role='External_Admin'");$q->execute([$providerId]);$provider=$q->fetch(PDO::FETCH_ASSOC);
    if(!$provider){$_SESSION['error']='Scholarship provider account not found.';header('Location: ../super_admin/security.php');exit();}
    $effective=$status;if($status==='Active'&&$until!==''&&strtotime($until.' 23:59:59')<time())$effective='Expired';
    $pdo->prepare('UPDATE users SET ProviderAccessStatus=?,ProviderAccessUntil=?,ProviderAccessReason=?,ProviderAccessReviewedAt=NOW(),ProviderAccessReviewedBy=?,AuthVersion=AuthVersion+1 WHERE UserID=?')->execute([$effective,$until?:null,$reason,$_SESSION['user_id'],$providerId]);
    logAudit($pdo,$_SESSION['user_id'],'Provider Access Updated',"{$provider['Name']} provider access changed from {$provider['ProviderAccessStatus']} to $effective".($until?" until $until":'').". Reason: $reason");
    $_SESSION['success']="Provider access updated to $effective. Any open provider session was revoked immediately.";header('Location: ../super_admin/security.php');exit();
}
