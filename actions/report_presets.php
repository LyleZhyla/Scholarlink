<?php
session_start();
header('Content-Type: application/json');
require '../includes/db_connect.php';
require_once '../includes/reports.php';

$role = (string) ($_SESSION['role'] ?? '');
$me = (int) ($_SESSION['user_id'] ?? 0);
if (empty($_SESSION['logged_in']) || !in_array($role, ['Super_Admin', 'Internal_Admin', 'External_Admin'], true)) {
    http_response_code(403);
    echo json_encode(['success' => false, 'error' => 'Unauthorized']);
    exit();
}

function listReportPresets(PDO $pdo, int $me, string $role): array {
    $st = $pdo->prepare("
        SELECT PresetID, UserID, PresetName, ReportType, ScholarshipID, FiltersJson, ColumnsCsv, IsShared, CreatedAt
        FROM report_presets
        WHERE UserID = ? OR (IsShared = 1 AND ? IN ('Super_Admin', 'Internal_Admin'))
        ORDER BY CreatedAt DESC
        LIMIT 50
    ");
    $st->execute([$me, $role]);
    $out = [];
    foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $r) {
        $out[] = [
            'id'             => (int) $r['PresetID'],
            'name'           => (string) $r['PresetName'],
            'type'           => (string) $r['ReportType'],
            'scholarship_id' => $r['ScholarshipID'] !== null ? (string) $r['ScholarshipID'] : '',
            'filters'        => json_decode((string) $r['FiltersJson'], true) ?: [],
            'columns'        => (string) ($r['ColumnsCsv'] ?? ''),
            'shared'         => (int) $r['IsShared'] === 1,
            'can_delete'     => ((int) $r['UserID'] === $me || $role === 'Super_Admin'),
        ];
    }
    return $out;
}

if ($_SERVER['REQUEST_METHOD'] === 'GET') {
    echo json_encode(['success' => true, 'presets' => listReportPresets($pdo, $me, $role)]);
    exit();
}

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $input = json_decode(file_get_contents('php://input'), true);
    if (!is_array($input)) $input = $_POST;
    $act = (string) ($input['action'] ?? 'save');

    if ($act === 'delete') {
        $pid = (int) ($input['preset_id'] ?? 0);
        if ($pid <= 0) {
            echo json_encode(['success' => false, 'error' => 'Invalid preset.']);
            exit();
        }
        $sql = $role === 'Super_Admin'
            ? "DELETE FROM report_presets WHERE PresetID = ?"
            : "DELETE FROM report_presets WHERE PresetID = ? AND UserID = ?";
        $st = $pdo->prepare($sql);
        $st->execute($role === 'Super_Admin' ? [$pid] : [$pid, $me]);
        echo json_encode(['success' => true, 'presets' => listReportPresets($pdo, $me, $role)]);
        exit();
    }

    $name = trim(mb_substr((string) ($input['name'] ?? ''), 0, 120));
    $type = isset(REPORT_TYPES[$input['type'] ?? '']) ? (string) $input['type'] : 'scholars';
    $sid = (int) ($input['scholarship_id'] ?? 0);
    $columns = trim((string) ($input['columns'] ?? ''));
    $raw_filters = is_array($input['filters'] ?? null) ? $input['filters'] : [];
    $allowed_filter_keys = ['ay', 'semester', 'program', 'gender', 'citizenship', 'region', 'municipality', 'status', 'include_closed'];
    $clean_filters = [];
    foreach ($allowed_filter_keys as $k) {
        if (isset($raw_filters[$k]) && trim((string) $raw_filters[$k]) !== '') {
            $clean_filters[$k] = trim((string) $raw_filters[$k]);
        }
    }
    $is_shared = (!empty($input['shared']) && in_array($role, ['Super_Admin', 'Internal_Admin'], true)) ? 1 : 0;

    if ($name === '') {
        echo json_encode(['success' => false, 'error' => 'Enter a preset name.']);
        exit();
    }

    $st = $pdo->prepare("
        INSERT INTO report_presets (UserID, PresetName, ReportType, ScholarshipID, FiltersJson, ColumnsCsv, IsShared)
        VALUES (?, ?, ?, ?, ?, ?, ?)
    ");
    $st->execute([$me, $name, $type, $sid > 0 ? $sid : null, json_encode($clean_filters), $columns !== '' ? $columns : null, $is_shared]);
    $new_id = (int) $pdo->lastInsertId();
    echo json_encode(['success' => true, 'id' => $new_id, 'presets' => listReportPresets($pdo, $me, $role)]);
    exit();
}

http_response_code(405);
echo json_encode(['success' => false, 'error' => 'Method not allowed']);
