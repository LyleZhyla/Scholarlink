<?php
session_start();
require '../includes/db_connect.php';

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $token = trim((string) ($_POST['token'] ?? ''));
    $via_code = !empty($_POST['via_code']) && !empty($_SESSION['verified_reset_hash']);
    $lookup_hash = $token !== '' ? resetTokenHash($token) : ($via_code ? (string) $_SESSION['verified_reset_hash'] : '');
    $back_query = $via_code ? '?code_ok=1' : ('?token=' . urlencode($token));
    $user_id = trim((string) ($_POST['user_id'] ?? ''));
    $new_password = $_POST['new_password'] ?? '';
    $confirm_password = $_POST['confirm_password'] ?? '';

    // 1. Check if passwords match
    if ($new_password !== $confirm_password) {
        $_SESSION['error'] = "Passwords do not match. Please try again.";
        header("Location: ../reset_password.php" . $back_query);
        exit();
    }

    // ==========================================
    // ✨ THE GLOBAL PASSWORD RULE (strict or basic, per Super Admin → Security)
    // ==========================================
    if ($password_error = passwordPolicyError($pdo, $new_password)) {
        $_SESSION['error'] = "Security Policy: " . $password_error . " (" . passwordPolicyText($pdo) . ")";
        header("Location: ../reset_password.php" . $back_query);
        exit();
    }

    try {
        // 2. Verify the hashed reset token matches an unexpired record
        if ($lookup_hash === '') {
            $_SESSION['error'] = "Invalid or expired reset link. Please request a new one.";
            header("Location: ../student_login.php");
            exit();
        }
        $stmt = $pdo->prepare("SELECT UserID,Role,AccountStatus,ProviderAccessStatus,ProviderAccessUntil FROM users WHERE UserID = :uid AND ResetToken = :token AND ResetTokenExpire > NOW()");
        $stmt->execute(['uid' => $user_id, 'token' => $lookup_hash]);

        if (($reset_user = $stmt->fetch()) && !accountArchivedMessage($reset_user)) {
            // Staff sign in on the admin portal, students on the student portal
            $login_page = $reset_user['Role'] === 'Student' ? 'student_login.php' : 'admin_login.php';
            // 3. Hash the new password securely
            $hashed_password = password_hash($new_password, PASSWORD_DEFAULT);

            // 4. Update `PasswordHash` and wipe out the reset token
            $update = $pdo->prepare("UPDATE users SET PasswordHash = :pass, ResetToken = NULL, ResetTokenExpire = NULL, FailedLoginCount=0, LockedUntil=NULL, AuthVersion=AuthVersion+1 WHERE UserID = :uid");
            $update->execute(['pass' => $hashed_password, 'uid' => $user_id]);
            unset($_SESSION['verified_reset_hash']);

            // ✨ THE FIX: Audit Log for Password Reset!
            // ✨ THE FIX: Audit Log for Password Reset!
            $log_stmt = $pdo->prepare("INSERT INTO audit_log (UserID, ActionPerformed, ActionDate, Description, IPAddress) VALUES (?, 'Password Reset', NOW(), 'User successfully changed their password via reset link.', ?)");
            $log_stmt->execute([$user_id, $_SERVER['REMOTE_ADDR']]);

            $_SESSION['success'] = "Password reset successfully! You can now log in.";
            
            // Palitan ang header() ng HTML/JS Redirect para mabura ang Chat History
            ?>
            <!DOCTYPE html>
            <html>
            <script>
                // Siguradong burado ang convo para sa security ng bagong password
                sessionStorage.removeItem('scholarlink_chat_history');
                window.location.replace("../<?= $login_page ?>");
            </script>
            </html>
            <?php
            exit();

        } else {
            $_SESSION['error'] = "This reset link has already been used or is invalid.";
            header("Location: ../student_login.php");
            exit();
        }

    } catch (PDOException $e) {
        error_log("Password Reset DB Error: " . $e->getMessage());
        $_SESSION['error'] = "Unable to reset password right now. Please try again.";
        header("Location: ../reset_password.php" . $back_query);
        exit();
    }
}
