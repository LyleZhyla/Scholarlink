<?php
session_start();

if (!isset($_SESSION['logged_in']) || $_SESSION['role'] !== 'Super_Admin') {
    http_response_code(403);
    die('Unauthorized access.');
}

require '../includes/db_connect.php';
require '../vendor/autoload.php';

use Dompdf\Dompdf;
use Dompdf\Options;

$report_id = isset($_GET['id']) ? (int) $_GET['id'] : 0;

try {
    if ($report_id > 0) {
        $st = $pdo->prepare("
            SELECT r.*, CONCAT(COALESCE(u.FirstName, 'Super'), ' ', COALESCE(u.LastName, 'Admin')) AS AuthorName
            FROM ai_system_reports r
            LEFT JOIN users u ON u.UserID = r.GeneratedBy
            WHERE r.ReportID = ?
            LIMIT 1
        ");
        $st->execute([$report_id]);
    } else {
        $st = $pdo->query("
            SELECT r.*, CONCAT(COALESCE(u.FirstName, 'Super'), ' ', COALESCE(u.LastName, 'Admin')) AS AuthorName
            FROM ai_system_reports r
            LEFT JOIN users u ON u.UserID = r.GeneratedBy
            ORDER BY r.ReportID DESC
            LIMIT 1
        ");
    }
    $report = $st->fetch(PDO::FETCH_ASSOC);
} catch (PDOException $e) {
    die('Database error loading AI report: ' . htmlspecialchars($e->getMessage()));
}

if (!$report) {
    die('No saved Executive AI System Analysis report found yet. Generate a report on the Super Admin dashboard first.');
}

$metrics = json_decode((string) ($report['MetricsJson'] ?? '{}'), true);
if (!is_array($metrics)) {
    $metrics = [];
}

$health = (string) ($report['HealthStatus'] ?? 'Healthy');
$healthBg = '#dcfce7';
$healthFg = '#166534';
if ($health === 'Needs Attention') {
    $healthBg = '#ffe4e6';
    $healthFg = '#9f1239';
} elseif (stripos($health, 'Action') !== false) {
    $healthBg = '#fef3c7';
    $healthFg = '#92400e';
}

// Convert structured plain text into clean PDF HTML blocks
$lines = explode("\n", str_replace("\r", '', (string) $report['ReportText']));
$bodyHtml = '';
$inList = false;

$decorate = function (string $text): string {
    $safe = htmlspecialchars($text, ENT_QUOTES, 'UTF-8');
    $safe = str_replace('[HIGH]', '<span class="tag tag-high">HIGH</span>', $safe);
    $safe = str_replace('[MEDIUM]', '<span class="tag tag-med">MEDIUM</span>', $safe);
    $safe = str_replace('[OPTIMIZE]', '<span class="tag tag-opt">OPTIMIZE</span>', $safe);
    return $safe;
};

foreach ($lines as $raw) {
    $line = trim($raw);
    if ($line === '') {
        if ($inList) { $bodyHtml .= '</ul>'; $inList = false; }
        continue;
    }
    if (preg_match('/^[1-5]\.\s+[A-Z0-9\s,&\/\-]+$/', $line)) {
        if ($inList) { $bodyHtml .= '</ul>'; $inList = false; }
        $bodyHtml .= '<h2>' . htmlspecialchars($line, ENT_QUOTES, 'UTF-8') . '</h2>';
        continue;
    }
    if (preg_match('/^[-•]\s+(.+)$/u', $line, $m)) {
        if (!$inList) { $bodyHtml .= '<ul>'; $inList = true; }
        $bodyHtml .= '<li>' . $decorate($m[1]) . '</li>';
        continue;
    }
    if (preg_match('/^[1-9]\.\s+/', $line)) {
        if ($inList) { $bodyHtml .= '</ul>'; $inList = false; }
        $bodyHtml .= '<div class="action-box">' . $decorate($line) . '</div>';
        continue;
    }
    if ($inList) { $bodyHtml .= '</ul>'; $inList = false; }
    $bodyHtml .= '<p>' . $decorate($line) . '</p>';
}
if ($inList) { $bodyHtml .= '</ul>'; }

$createdFmt = date('F j, Y • g:i A', strtotime((string) $report['CreatedAt']));
$fileDate   = date('Y-m-d_Hi', strtotime((string) $report['CreatedAt']));
$author     = trim((string) ($report['AuthorName'] ?? 'Super Admin'));

$kpiCells = [
    ['Approval Rate',    $metrics['approval_rate'] ?? '—'],
    ['Slot Utilization', $metrics['slot_utilization'] ?? '—'],
    ['Review Backlog',   $metrics['pending_backlog'] ?? '—'],
    ['Appeals / Waitlist', $metrics['appeals_waitlist'] ?? '—'],
    ['Unverified Docs',  $metrics['unverified_docs'] ?? '—'],
    ['Latest Backup',    $metrics['last_backup'] ?? '—'],
];

$kpiHtml = '<table class="kpi-table"><tr>';
foreach ($kpiCells as $idx => [$kLabel, $kVal]) {
    if ($idx === 3) {
        $kpiHtml .= '</tr><tr>';
    }
    $kpiHtml .= '<td><div class="kpi-label">' . htmlspecialchars($kLabel) . '</div><div class="kpi-val">' . htmlspecialchars((string) $kVal) . '</div></td>';
}
$kpiHtml .= '</tr></table>';

$html = '<!DOCTYPE html>
<html lang="en">
<head>
<meta charset="UTF-8">
<style>
    @page { margin: 22mm 18mm 20mm 18mm; }
    body { font-family: DejaVu Sans, Arial, sans-serif; color: #0f172a; font-size: 10.5pt; line-height: 1.5; }
    .header { border-bottom: 3px solid #059669; padding-bottom: 12px; margin-bottom: 16px; }
    .org { font-size: 9pt; font-weight: bold; color: #047857; text-transform: uppercase; letter-spacing: 1px; }
    h1 { margin: 4px 0 6px 0; font-size: 18pt; color: #0f172a; }
    .meta { font-size: 9pt; color: #475569; }
    .badge { display: inline-block; padding: 3px 10px; border-radius: 999px; font-size: 8.5pt; font-weight: bold; text-transform: uppercase; background: ' . $healthBg . '; color: ' . $healthFg . '; margin-left: 8px; }
    .kpi-table { width: 100%; border-collapse: separate; border-spacing: 6px; margin: 12px -6px 16px -6px; }
    .kpi-table td { background: #f8fafc; border: 1px solid #cbd5e1; border-radius: 6px; padding: 8px 10px; width: 33.3%; }
    .kpi-label { font-size: 7.5pt; font-weight: bold; text-transform: uppercase; color: #64748b; letter-spacing: 0.6px; }
    .kpi-val { font-size: 11.5pt; font-weight: bold; color: #0f172a; margin-top: 2px; }
    h2 { font-size: 11pt; color: #0f172a; background: #f1f5f9; border-left: 4px solid #2563eb; padding: 6px 10px; margin: 16px 0 8px 0; text-transform: uppercase; letter-spacing: 0.5px; }
    p { margin: 0 0 8px 0; color: #1e293b; }
    ul { margin: 0 0 10px 0; padding-left: 18px; }
    li { margin-bottom: 5px; color: #1e293b; }
    .action-box { background: #f8fafc; border: 1px solid #cbd5e1; border-left: 3px solid #059669; padding: 8px 10px; margin-bottom: 7px; border-radius: 4px; }
    .tag { display: inline-block; padding: 1px 6px; border-radius: 4px; font-size: 7.5pt; font-weight: bold; margin-right: 5px; }
    .tag-high { background: #ffe4e6; color: #9f1239; }
    .tag-med { background: #fef3c7; color: #92400e; }
    .tag-opt { background: #e0f2fe; color: #075985; }
    .footer { margin-top: 22px; padding-top: 10px; border-top: 1px solid #cbd5e1; font-size: 8.5pt; color: #64748b; text-align: center; }
</style>
</head>
<body>
    <div class="header">
        <div class="org">Tarlac Agricultural University • Office of Student Services and Development (OSSD)</div>
        <h1>Executive System Analysis Report <span class="badge">' . htmlspecialchars($health) . '</span></h1>
        <div class="meta">
            <strong>Snapshot ID:</strong> #' . (int) $report['ReportID'] . ' &nbsp;|&nbsp;
            <strong>Generated:</strong> ' . htmlspecialchars($createdFmt) . ' &nbsp;|&nbsp;
            <strong>Requested By:</strong> ' . htmlspecialchars($author) . '
        </div>
    </div>
    ' . $kpiHtml . '
    ' . $bodyHtml . '
    <div class="footer">
        ScholarLink Management System • Executive AI System Analysis • Confidential Administrative Briefing
    </div>
</body>
</html>';

$options = new Options();
$options->set('isRemoteEnabled', false);
$options->set('defaultFont', 'DejaVu Sans');

$dompdf = new Dompdf($options);
$dompdf->loadHtml($html);
$dompdf->setPaper('A4', 'portrait');
$dompdf->render();

$dompdf->stream("ScholarLink_System_Analysis_{$fileDate}.pdf", ['Attachment' => true]);
