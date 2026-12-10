<?php
session_start();
require '../includes/db_connect.php';

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    header('Location: ../student_login.php');
    exit;
}

// --- FORM DATA COLLECTION & SANITIZATION ---
$first_name = trim($_POST['first_name'] ?? '');
$last_name = trim($_POST['last_name'] ?? '');
$middle_name = trim($_POST['middle_name'] ?? '');
$ext_name = trim($_POST['ext_name'] ?? ''); 

$student_number = trim($_POST['student_number'] ?? '');
$lrn = trim($_POST['lrn'] ?? '');
$philsys_id = trim($_POST['philsys_id'] ?? '');
$fourps_id = trim($_POST['fourps_id'] ?? '');

$email = trim($_POST['email'] ?? '');
// ✨ Program comes from the scanned student ID (set by scan_id_ocr.php), never from the form
$program_id = (int)($_SESSION['scanned_program_id'] ?? 0);
$year_level = trim($_POST['year_level'] ?? '');

// ✨ GWA comes from the Report of Grades the server itself read (set by scan_rog_pdf.php), never from the form.
// Without one (e.g. the scan expired) it stays empty and the student uploads their ROG on first sign-in
// (student/complete_grades.php).
$rog = $_SESSION['rog_verified'] ?? null;
$rog_fresh = $rog && time() - (int) $rog['at'] < 2 * 3600;
$gpa = $rog_fresh ? (float) $rog['gwa'] : null;
$units_enrolled = $rog_fresh ? (int) $rog['units'] : 0;

$gender = trim($_POST['gender'] ?? '');
$contact_number = trim($_POST['contact_number'] ?? '');
$date_of_birth = trim($_POST['date_of_birth'] ?? '');

// Family Background
$father_ln = trim($_POST['father_ln'] ?? '');
$father_fn = trim($_POST['father_fn'] ?? '');
$father_mn = trim($_POST['father_mn'] ?? '');
$mother_ln = trim($_POST['mother_ln'] ?? '');
$mother_fn = trim($_POST['mother_fn'] ?? '');
$mother_mn = trim($_POST['mother_mn'] ?? '');

// Permanent Address
$street_brgy = trim($_POST['street_brgy'] ?? '');
$city = trim($_POST['city'] ?? '');
$province = trim($_POST['province'] ?? '');
$region = trim($_POST['region'] ?? '');
$zipcode = trim($_POST['zipcode'] ?? '');

// Special Statuses
$disability = trim($_POST['disability'] ?? '');
$is_solo_parent = trim($_POST['is_solo_parent'] ?? 'No'); 
$is_first_gen = trim($_POST['is_first_gen'] ?? 'No');     
$indigenous = trim($_POST['indigenous'] ?? '');

$password = $_POST['password'] ?? '';
$confirm_password = $_POST['confirm_password'] ?? '';
$google_id = trim($_POST['google_id'] ?? '');

// --- VALIDATION (Required fields only) ---
$errors = [];

if (empty($program_id)) {
    $errors[] = "Your program could not be read from your student ID. Please scan a clear photo of your ID.";
}

if (empty($first_name) || empty($last_name) || empty($student_number) || empty($email) || empty($year_level) || empty($gender) || empty($contact_number) || empty($date_of_birth)) {
    $errors[] = "Core identity fields are required.";
}

if (!filter_var($email, FILTER_VALIDATE_EMAIL)) {
    $errors[] = "Invalid email format.";
}

foreach ([$first_name, $last_name, $_POST['middle_name'] ?? '', $_POST['ext_name'] ?? ''] as $name_part) {
    if (!validPersonName(trim((string) $name_part))) { $errors[] = "Names can only contain letters, spaces, periods, apostrophes and hyphens."; break; }
}

if (strlen($student_number) !== 10 || !ctype_digit($student_number)) {
    $errors[] = "Student number must be exactly 10 digits.";
}

// Proof of the email: the code sent to this address, or the Google account just signed in with
if (empty($google_id)) {
    if (($_SESSION['otp_verified_email'] ?? '') !== strtolower($email)) $errors[] = "Please verify your email with the code we sent you.";
} elseif (($_SESSION['google_signup_data']['google_id'] ?? '') !== $google_id) {
    $errors[] = "Your Google sign-up has expired. Please choose Sign up with Google again.";
}

if (empty($google_id)) {
    // Strict or basic rules, per Super Admin → Security
    if ($password_error = passwordPolicyError($pdo, $password)) {
        $errors[] = $password_error;
    }
    if ($password !== $confirm_password) {
        $errors[] = "Passwords do not match.";
    }
}

// Data Privacy Act (RA 10173): personal data is processed only with the student's consent
if (empty($_POST['privacy_consent'])) {
    $errors[] = "Please read and agree to the Data Privacy Notice to create your account.";
}

try {
    $stmt = $pdo->prepare("SELECT UserID FROM users WHERE Email = ? OR StudentID_Num = ?");
    $stmt->execute([$email, $student_number]);
    if ($stmt->fetch()) {
        $errors[] = "An account with this email or student number already exists.";
    }
} catch (PDOException $e) {
    $errors[] = "Database error during user check. Please try again.";
}

if (!empty($errors)) {
    $_SESSION['error'] = implode('<br>', $errors);
    header('Location: ../student_login.php');
    exit;
}

// --- DATABASE INSERTION ---
try {
    $hashed_password = !empty($google_id) ? password_hash(bin2hex(random_bytes(16)), PASSWORD_DEFAULT) : password_hash($password, PASSWORD_DEFAULT);
    $final_google_id = !empty($google_id) ? $google_id : null;

            // ✨ DECODE AND SAVE EXTRACTED ID PORTRAIT PHOTO
        $profile_pic_db_path = null;
        if (!empty($_POST['extracted_id_photo'])) {
            $data_uri = (string) $_POST['extracted_id_photo'];
            if (strlen($data_uri) <= 7 * 1024 * 1024 && preg_match('/^data:image\/(jpeg|jpg|png|webp);base64,/', $data_uri)) {
                $img_data = base64_decode(substr($data_uri, strpos($data_uri, ',') + 1), true);
                $img_info = ($img_data !== false && strlen($img_data) <= 5 * 1024 * 1024) ? @getimagesizefromstring($img_data) : false;
                $allowed_mimes = ['image/jpeg' => 'jpg', 'image/png' => 'png', 'image/webp' => 'webp'];

                if ($img_info && isset($allowed_mimes[$img_info['mime'] ?? ''])) {
                    $upload_dir = '../uploads/profiles/';
                    if (!is_dir($upload_dir)) {
                        mkdir($upload_dir, 0755, true);
                    }
                    $clean_stud_num = preg_replace('/[^0-9]/', '', $_POST['student_number'] ?? uniqid());
                    $file_name = 'ID_PORTRAIT_' . $clean_stud_num . '_' . time() . '.' . $allowed_mimes[$img_info['mime']];
                    $file_path = $upload_dir . $file_name;

                    if (file_put_contents($file_path, $img_data)) {
                        // Path relative to student/profile.php
                        $profile_pic_db_path = '../uploads/profiles/' . $file_name;
                    }
                }
            }
        }

    // ✨ ISINAMA NA NATIN ANG USERNAME AT GPA SA DATABASE INSERT
    $sql = "INSERT INTO users (
                Username, FirstName, LastName, MiddleName, ExtName, 
                StudentID_Num, LRN, PhilSysID, FourPsID, 
                Email, ProgramID, YearLevel, GPA, Gender, ContactNumber, DateOfBirth, 
                FatherLastName, FatherFirstName, FatherMiddleName, 
                MotherLastName, MotherFirstName, MotherMiddleName, 
                StreetBarangay, CityMunicipality, Province, Region, ZipCode, 
                DisabilityType, IsSoloParentChild, IsFirstGenStudent, IndigenousGroup,
                PasswordHash, Role, AccountStatus, GoogleID
            ) VALUES (
                :username, :first_name, :last_name, :middle_name, :ext_name,
                :student_number, :lrn, :philsys_id, :fourps_id,
                :email, :program_id, :year_level, :gpa, :gender, :contact_number, :date_of_birth,
                :father_ln, :father_fn, :father_mn,
                :mother_ln, :mother_fn, :mother_mn,
                :street_brgy, :city, :province, :region, :zipcode,
                :disability, :is_solo_parent, :is_first_gen, :indigenous,
                :password, 'Student', 'Active', :google_id
            )";
    
    $stmt = $pdo->prepare($sql);
    
    // ✨ INI-MAP NA NATIN ANG MGA VALUES PARA SA USERNAME AT GPA
    $stmt->execute([
        ':username'       => $student_number,
        ':first_name'     => $first_name, 
        ':last_name'      => $last_name, 
        ':middle_name'    => $middle_name,
        ':ext_name'       => $ext_name,
        ':student_number' => $student_number, 
        ':lrn'            => $lrn,
        ':philsys_id'     => $philsys_id,
        ':fourps_id'      => $fourps_id,
        ':email'          => $email, 
        ':program_id'     => $program_id, 
        ':year_level'     => $year_level, 
        ':gpa'            => $gpa, 
        ':gender'         => $gender, 
        ':contact_number' => $contact_number, 
        ':date_of_birth'  => $date_of_birth,
        ':father_ln'      => $father_ln,
        ':father_fn'      => $father_fn,
        ':father_mn'      => $father_mn,
        ':mother_ln'      => $mother_ln,
        ':mother_fn'      => $mother_fn,
        ':mother_mn'      => $mother_mn,
        ':street_brgy'    => $street_brgy,
        ':city'           => $city,
        ':province'       => $province,
        ':region'         => $region,
        ':zipcode'        => $zipcode,
        ':disability'     => $disability,
        ':is_solo_parent' => $is_solo_parent,
        ':is_first_gen'   => $is_first_gen,
        ':indigenous'     => $indigenous,
        ':password'       => $hashed_password, 
        ':google_id'      => $final_google_id
    ]);

    $new_user_id = (int) $pdo->lastInsertId();
    $consent = $pdo->prepare("INSERT INTO privacy_consents (UserID, NoticeVersion, ConsentStatus, ConsentText, IPAddress) VALUES (?, '2026-11-02', 'Granted', ?, ?)");
    $consent->execute([$new_user_id, 'I have read and agree to the ScholarLink Data Privacy Notice and consent to the processing described in it.', $_SERVER['REMOTE_ADDR'] ?? null]);
    unset($_SESSION['scanned_program_id'], $_SESSION['rog_verified'], $_SESSION['otp_verified_email'], $_SESSION['otp_email'], $_SESSION['otp_attempts']);
    if ($units_enrolled > 0) {
        $pdo->prepare("UPDATE users SET UnitsEnrolled = ? WHERE UserID = ?")->execute([$units_enrolled, $new_user_id]);
    }

    // The portrait cut from the scanned ID becomes the profile picture (it can only be linked once the account exists)
    if ($profile_pic_db_path !== null) {
        $pdo->prepare("UPDATE users SET ProfilePicture = ? WHERE UserID = ?")->execute([$profile_pic_db_path, $new_user_id]);
    }

    // Record the registration together with the student's privacy consent
    logAudit($pdo, $new_user_id, 'Account Created', "Student account registered: $first_name $last_name ($student_number) · Agreed to the Data Privacy Notice on " . date('F j, Y g:i A'));

    // Automatically log them in after a successful Google Sign-up
    if (!empty($google_id)) {
        session_regenerate_id(true);
        unset($_SESSION['csrf_token']);
        $_SESSION['logged_in']        = true;
        $_SESSION['user_id']          = $new_user_id;
        $_SESSION['username']         = $student_number;
        $_SESSION['role']             = 'Student';
        $_SESSION['first_name']       = $first_name;
        $_SESSION['last_name']        = $last_name;
        $_SESSION['email']            = $email;
        $_SESSION['last_activity']    = time();
        $_SESSION['login_started_at'] = time();
        $_SESSION['auth_version']     = 1;
        $_SESSION['success']          = "Registration complete! Welcome to ScholarLink.";
        header('Location: ../student/dashboard.php');
        exit;
    }

    $_SESSION['success'] = "Registration successful! You can now log in.";
    header('Location: ../student_login.php');
    exit;

} catch (PDOException $e) {
    error_log("Registration DB Error: " . $e->getMessage());
    $_SESSION['error'] = "Registration could not be completed. Please check your details and try again.";
    header('Location: ../student_login.php');
    exit;
}
