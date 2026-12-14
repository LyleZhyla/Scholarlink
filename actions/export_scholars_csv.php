<?php
session_start();
require '../includes/db_connect.php';
require_once '../includes/colleges.php';

// Security: Check for the Internal Admin role
if (!isset($_SESSION['logged_in']) || $_SESSION['role'] !== 'Internal_Admin') {
    exit("Unauthorized access.");
}

// 1. Capture the filters from the URL
$search         = trim((string) ($_GET['search'] ?? ''));
$scholarship_id = trim((string) ($_GET['scholarship_id'] ?? ''));
$scholarship_nm = trim((string) ($_GET['scholarship'] ?? ''));
$course         = trim((string) ($_GET['course'] ?? ''));
$year_level     = trim((string) ($_GET['year_level'] ?? ''));
$f_program      = normalizeCollegeProgramFilter($pdo, (string) ($_GET['program'] ?? ''));

// Build dynamic filename
$filename = 'ScholarLink_Active_Scholars_' . date('Y-m-d') . '.csv';

header('Content-Type: text/csv; charset=utf-8');
header('Content-Disposition: attachment; filename=' . $filename);

$output = fopen('php://output', 'w');

// CSV Header
fputcsv($output, ['Student Number', 'First Name', 'Last Name', 'Program', 'Scholarship Name', 'Amount']);

try {
    // 2. Build the Dynamic SQL Query (Must match the UI logic)
    $where = ["a.Status = 'Approved'"];
    $params = [];

    if ($search !== '') {
        $where[] = "(u.FirstName LIKE :search OR u.LastName LIKE :search OR u.StudentID_Num LIKE :search)";
        $params[':search'] = "%$search%";
    }
    if ($scholarship_id !== '') {
        $where[] = "a.ScholarshipID = :sid";
        $params[':sid'] = $scholarship_id;
    } elseif ($scholarship_nm !== '') {
        $where[] = "sch.Name = :sname";
        $params[':sname'] = $scholarship_nm;
    }
    if ($f_program !== '') {
        appendCollegeProgramSqlFilter($pdo, $f_program, 'u.ProgramID', 'u.Major', $where, $params, true, 'sp');
    } elseif ($course !== '') {
        $where[] = "(p.ProgramName = :course OR u.Major = :course)";
        $params[':course'] = $course;
    }
    if ($year_level !== '') {
        $where[] = "u.YearLevel = :ylevel";
        $params[':ylevel'] = $year_level;
    }

    $query = "
        SELECT 
            u.StudentID_Num, 
            u.FirstName, 
            u.LastName, 
            COALESCE(p.ProgramName, u.Major) AS Major, 
            sch.Name AS ScholarshipName, 
            sch.AwardAmount
        FROM application a
        JOIN users u ON a.UserID = u.UserID
        LEFT JOIN program p ON u.ProgramID = p.ProgramID
        JOIN scholarship sch ON a.ScholarshipID = sch.ScholarshipID
        WHERE " . implode(' AND ', $where) . "
        ORDER BY u.LastName ASC
    ";

    $stmt = $pdo->prepare($query);
    $stmt->execute($params);

    while ($row = $stmt->fetch(PDO::FETCH_ASSOC)) {
        fputcsv($output, csvSafeRow([
            $row['StudentID_Num'],
            $row['FirstName'],
            $row['LastName'],
            $row['Major'],
            $row['ScholarshipName'],
            number_format($row['AwardAmount'], 2)
        ]));
    }
} catch (PDOException $e) {
    error_log('Export Scholars CSV Error: ' . $e->getMessage());
    fputcsv($output, ['Error generating CSV.']);
}

fclose($output);
exit();
?>