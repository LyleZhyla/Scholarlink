<?php
if (!defined('PROCESS_CRUD_ROUTER')) { http_response_code(403); exit('Forbidden'); }

// ==========================================
// MODULE: SUPER ADMIN USERS & SECURITY
// ==========================================
if ($module === 'users' && $action === 'create') {
    $first_name = trim((string) ($_POST['first_name'] ?? ''));
    $last_name = trim((string) ($_POST['last_name'] ?? ''));
    $email = strtolower(trim((string) ($_POST['email'] ?? '')));
    $role = (string) ($_POST['role'] ?? '');
    $username = trim((string) ($_POST['username'] ?? ''));
    $student_number = preg_replace('/\D/', '', (string) ($_POST['student_number'] ?? ''));
    $organization = trim((string) ($_POST['organization'] ?? ''));
    // On a mistake: back to the form with what was typed (never the password)
    $back = function (string $error) {
        $_SESSION['error'] = $error;
        $_SESSION['old_user_form'] = array_diff_key($_POST, ['password' => true, 'module' => true, 'action' => true]);
        header("Location: ../super_admin/users.php");
        exit();
    };

    // Who and what
    if ($role === 'Super_Admin') $back("There can only be one Super Admin.");
    if (!in_array($role, ['Student', 'Internal_Admin', 'External_Admin'], true)) $back("Choose a role for the account.");
    if ($first_name === '' || $last_name === '') $back("First and last name are required.");
    if (!validPersonName($first_name) || !validPersonName($last_name)) $back("Names can only contain letters, spaces, periods, apostrophes and hyphens.");
    if (!filter_var($email, FILTER_VALIDATE_EMAIL)) $back("\"" . htmlspecialchars($email) . "\" is not a valid email address.");
    if ($password_error = passwordPolicyError($pdo, (string) ($_POST['password'] ?? ''))) $back("Security Policy: " . $password_error);

    // Username (what they type to sign in): the student number for students; for admins as given, or made from the email
    if ($role === 'Student') {
        if (strlen($student_number) !== 10) $back("A student account needs the 10-digit student number (it is also their username).");
        $username = $student_number;
    } else {
        if ($role === 'External_Admin' && $organization === '') $back("Enter the provider's organization (e.g. CHED Region III): it is how the provider is shown across ScholarLink.");
        $username = preg_replace('/[^a-z0-9._-]/', '', strtolower($username !== '' ? $username : strstr($email, '@', true)));
        if ($username === '') $username = 'user';
    }

    try {
        $exists = $pdo->prepare("SELECT 1 FROM users WHERE LOWER(Email) = ?");
        $exists->execute([$email]);
        if ($exists->fetchColumn()) $back("An account with the email " . htmlspecialchars($email) . " already exists.");
        if ($role === 'Student') {
            $taken = $pdo->prepare("SELECT 1 FROM users WHERE Username = ? OR StudentID_Num = ?");
            $taken->execute([$username, $student_number]);
            if ($taken->fetchColumn()) $back("Student number $student_number is already registered.");
        } else {
            // Typed or not, make the username unique: ched.region3, ched.region32, ...
            $base_name = mb_substr($username, 0, 45);
            $taken = $pdo->prepare("SELECT 1 FROM users WHERE Username = ?");
            for ($n = 2; $taken->execute([$username]) && $taken->fetchColumn(); $n++) $username = $base_name . $n;
        }

        $pdo->prepare("INSERT INTO users (Username, FirstName, LastName, Email, Role, PasswordHash, AccountStatus, StudentID_Num, Organization)
                       VALUES (?, ?, ?, ?, ?, ?, 'Active', ?, ?)")
            ->execute([$username, $first_name, $last_name, $email, $role, password_hash($_POST['password'], PASSWORD_DEFAULT),
                       $role === 'Student' ? $student_number : null, $role === 'External_Admin' ? $organization : null]);
        $new_id = (int) $pdo->lastInsertId();
        if ($role === 'External_Admin') {
            $days=securitySettingInt($pdo,'provider_default_access_days',365,1,3650);
            $pdo->prepare('UPDATE users SET ProviderAccessUntil=DATE_ADD(CURDATE(),INTERVAL ? DAY),ProviderAccessReviewedAt=NOW(),ProviderAccessReviewedBy=? WHERE UserID=?')->execute([$days,$_SESSION['user_id'],$new_id]);
        }
        unset($_SESSION['old_user_form']);
        logAudit($pdo, $_SESSION['user_id'], 'User Account Created', (AUDIT_ROLE_LABELS[$role] ?? $role) . " account for $first_name $last_name ($email), username $username"
            . ($role === 'External_Admin' ? ", organization $organization" : ''));

        // Welcome email: username, sign-in page and a 24-hour "set your password" link
        $token = bin2hex(random_bytes(32));
        $pdo->prepare("UPDATE users SET ResetToken = ?, ResetTokenExpire = DATE_ADD(NOW(), INTERVAL 24 HOUR) WHERE UserID = ?")->execute([resetTokenHash($token), $new_id]);
        $base = appPublicUrl();   // works from the recipient's device, not just "localhost"
        $role_label = ['Student' => 'Student', 'Internal_Admin' => 'OSSD (Internal Admin)', 'External_Admin' => 'Scholarship Provider'][$role];
        $emailed = function_exists('sendWelcomeEmail') && sendWelcomeEmail($email, $first_name, $role_label, $username,
            $base . ($role === 'Student' ? '/student_login.php' : '/admin_login.php'), $base . '/reset_password.php?token=' . $token);
        if ($emailed) {
            logAudit($pdo, $_SESSION['user_id'], 'Welcome Email Sent', "Sign-in details emailed to $first_name $last_name (" . maskEmail($email) . ")");
        } else {
            $pdo->prepare("UPDATE users SET ResetToken = NULL, ResetTokenExpire = NULL WHERE UserID = ?")->execute([$new_id]);
            logAudit($pdo, $_SESSION['user_id'], 'Welcome Email Failed', "The welcome email to $first_name $last_name could not be sent");
        }

        $_SESSION['success'] = "Account created for " . htmlspecialchars("$first_name $last_name") . ". They sign in with the username <b>" . htmlspecialchars($username) . "</b> or their email. "
            . ($emailed ? "A welcome email with a link to set their password was sent to " . htmlspecialchars(maskEmail($email)) . "."
                        : "<b>The welcome email couldn't be sent</b>, so share the temporary password with them yourself, or use Reset link later.");
    } catch (PDOException $e) { $_SESSION['error'] = "Database Error: " . $e->getMessage(); }
    header("Location: ../super_admin/users.php");
    exit();
}

if ($module === 'users' && $action === 'toggle_archive') {
    $user_id = (int) $_POST['user_id'];
    // The new status comes from the account itself, not from the form
    $target = $pdo->prepare("SELECT Role, AccountStatus, CONCAT(FirstName, ' ', LastName) AS Name FROM users WHERE UserID = ?");
    $target->execute([$user_id]);
    $target = $target->fetch(PDO::FETCH_ASSOC);
    if (!$target) {
        $_SESSION['error'] = "User not found.";
        header("Location: ../super_admin/users.php");
        exit();
    }
    $new_status = ($target['AccountStatus'] ?? 'Active') === 'Archived' ? 'Active' : 'Archived';
    // Safeguards: never archive yourself or the last active Super Admin (no one could manage the system)
    if ($new_status === 'Archived') {
        $active_supers = (int) $pdo->query("SELECT COUNT(*) FROM users WHERE Role = 'Super_Admin' AND COALESCE(AccountStatus, 'Active') <> 'Archived'")->fetchColumn();
        $why = $user_id === (int) $_SESSION['user_id'] ? "You can't archive your own account."
            : ($target['Role'] === 'Super_Admin' && $active_supers <= 1 ? "{$target['Name']} is the only active Super Admin and can't be archived." : null);
        if ($why) {
            $_SESSION['error'] = $why;
            header("Location: ../super_admin/users.php");
            exit();
        }
    }
    try {
        $pdo->prepare("UPDATE users SET AccountStatus = :status, AuthVersion=AuthVersion+1 WHERE UserID = :uid")->execute(['status' => $new_status, 'uid' => $user_id]);
        $pdo->prepare("INSERT INTO audit_log (UserID, ActionPerformed, ActionDate, Description, IPAddress) VALUES (?, ?, NOW(), ?, ?)")->execute([$_SESSION['user_id'], "User $new_status", "Super Admin changed UserID $user_id status to $new_status", $_SERVER['REMOTE_ADDR']]);
        $_SESSION['success'] = "User account successfully marked as $new_status!";
    } catch (PDOException $e) { $_SESSION['error'] = "Database Error: " . $e->getMessage(); }
    header("Location: ../super_admin/users.php");
    exit();
}

// ✨ BULK ARCHIVE / RESTORE (e.g. graduated students at the end of the year), with the same safeguards as one at a time
if ($module === 'users' && $action === 'bulk_status') {
    $new_status = ($_POST['status'] ?? '') === 'Active' ? 'Active' : 'Archived';
    $ids = array_values(array_unique(array_filter(array_map('intval', (array) ($_POST['user_ids'] ?? [])))));
    if (!$ids) {
        $_SESSION['error'] = "Select at least one account first.";
        header("Location: ../super_admin/users.php");
        exit();
    }
    $done = [];
    $skipped = [];
    try {
        $pdo->beginTransaction();
        $find = $pdo->prepare("SELECT UserID, Role, COALESCE(NULLIF(AccountStatus, ''), 'Active') AS Status, CONCAT(FirstName, ' ', LastName) AS Name FROM users WHERE UserID = ?");
        $set = $pdo->prepare("UPDATE users SET AccountStatus = ?, AuthVersion=AuthVersion+1 WHERE UserID = ?");
        foreach ($ids as $id) {
            $find->execute([$id]);
            $u = $find->fetch(PDO::FETCH_ASSOC);
            if (!$u || $u['Status'] === $new_status) continue;   // gone, or already in that state
            if ($new_status === 'Archived') {
                if ($id === (int) $_SESSION['user_id']) { $skipped[] = "your own account"; continue; }
                if ($u['Role'] === 'Super_Admin') {
                    $active_supers = (int) $pdo->query("SELECT COUNT(*) FROM users WHERE Role = 'Super_Admin' AND COALESCE(AccountStatus, 'Active') <> 'Archived'")->fetchColumn();
                    if ($active_supers <= 1) { $skipped[] = "{$u['Name']} (the only active Super Admin)"; continue; }
                }
            }
            $set->execute([$new_status, $id]);
            $done[] = $u['Name'];
        }
        if ($done) {
            $verb = $new_status === 'Archived' ? 'archived' : 'restored';
            logAudit($pdo, $_SESSION['user_id'], "User $new_status", "Super Admin $verb " . count($done) . " account(s) at once: " . implode(', ', $done));
        }
        $pdo->commit();
    } catch (PDOException $e) {
        if ($pdo->inTransaction()) $pdo->rollBack();
        $_SESSION['error'] = "Database Error: " . $e->getMessage();
        header("Location: ../super_admin/users.php");
        exit();
    }
    $verb = $new_status === 'Archived' ? 'Archived' : 'Restored';
    $msg = $done ? "$verb " . count($done) . " account" . (count($done) === 1 ? '' : 's') . "." : "No accounts were changed (they were already " . strtolower($new_status) . ").";
    if ($skipped) $msg .= " Skipped " . implode(', ', $skipped) . ".";
    $_SESSION[$done ? 'success' : 'error'] = $msg;
    header("Location: ../super_admin/users.php");
    exit();
}

// ✨ PASSWORD RESET LINK for a locked-out user: same email and 1-hour link as "Forgot password", so the admin never picks or sees the password
if ($module === 'users' && $action === 'send_reset') {
    $user_id = (int) ($_POST['user_id'] ?? 0);
    $stmt = $pdo->prepare("SELECT UserID,Email,FirstName,LastName,Role,AccountStatus,ProviderAccessStatus,ProviderAccessUntil FROM users WHERE UserID = ?");
    $stmt->execute([$user_id]);
    $u = $stmt->fetch(PDO::FETCH_ASSOC);
    $name = $u ? $u['FirstName'] . ' ' . $u['LastName'] : '';
    $why = !$u ? "User not found."
         : (($u['AccountStatus'] ?? '') === 'Archived' ? "$name's account is archived. Restore it first, then send the reset link."
         : (providerAccessMessage($u) ? "$name's provider access is inactive. Restore provider access before sending a reset link."
         : (!filter_var($u['Email'] ?? '', FILTER_VALIDATE_EMAIL) ? "$name has no valid email address on file, so a reset link can't be sent."
         : (str_ends_with(strtolower($u['Email']), '@demo.tau.edu.ph') ? "$name is a demo account; its email address doesn't exist." : null))));
    if ($why) {
        $_SESSION['error'] = $why;
        header("Location: ../super_admin/users.php");
        exit();
    }
    $token = bin2hex(random_bytes(32));
    $pdo->prepare("UPDATE users SET ResetToken = ?, ResetTokenExpire = DATE_ADD(NOW(), INTERVAL 1 HOUR) WHERE UserID = ?")->execute([resetTokenHash($token), $user_id]);
    $reset_link = appPublicUrl() . '/reset_password.php?token=' . $token;

    if (function_exists('sendPasswordResetEmail') && sendPasswordResetEmail($u['Email'], $u['FirstName'], $reset_link)) {
        logAudit($pdo, $_SESSION['user_id'], 'Password Reset Link Sent', "Super Admin emailed a password reset link to $name (" . maskEmail($u['Email']) . ")");
        $_SESSION['success'] = "A password reset link was emailed to $name at " . maskEmail($u['Email']) . ". It works for 1 hour.";
    } else {
        // Don't leave a usable link behind when the email never went out
        $pdo->prepare("UPDATE users SET ResetToken = NULL, ResetTokenExpire = NULL WHERE UserID = ?")->execute([$user_id]);
        logAudit($pdo, $_SESSION['user_id'], 'Password Reset Link Failed', "The reset email to $name could not be sent");
        $_SESSION['error'] = "The reset email to $name couldn't be sent. Check the email settings (SMTP) in .env.";
    }
    header("Location: ../super_admin/users.php");
    exit();
}

// ✨ UPDATE OFFICIAL STUDENT GWA
if (isset($_POST['module']) && $_POST['module'] === 'users' && isset($_POST['action']) && $_POST['action'] === 'update_gwa') {
    $user_id = (int) ($_POST['user_id'] ?? 0);
    $new_gwa = filter_var($_POST['gwa'] ?? null, FILTER_VALIDATE_FLOAT);
    if ($user_id <= 0 || $new_gwa === false || $new_gwa < 1.00 || $new_gwa > 5.00) {
        http_response_code(400);
        exit('Invalid GWA value.');
    }

    try {
        $stmt = $pdo->prepare("UPDATE users SET GPA = ? WHERE UserID = ? AND Role = 'Student'");
        $stmt->execute([round($new_gwa, 2), $user_id]);
        if ($stmt->rowCount() > 0) {
            logAudit($pdo, $_SESSION['user_id'], 'Student GWA Updated', "Updated Student #$user_id GWA to " . number_format($new_gwa, 2));
        }
        exit(); // Tapusin agad para makabalik sa dashboard nang walang error
    } catch (PDOException $e) {
        error_log('Error updating GWA: ' . $e->getMessage());
        http_response_code(500);
        exit('Failed to update GWA.');
    }
}
