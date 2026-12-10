<?php
session_start();
require '../includes/db_connect.php';
require_once '../includes/api_config.php';

header('Content-Type: application/json');

// Security: Only the Super Admin can run this
if (!isset($_SESSION['logged_in']) || $_SESSION['role'] !== 'Super_Admin') {
    http_response_code(403);
    echo json_encode(['success' => false, 'error' => 'Unauthorized access.']);
    exit;
}

$generated_by = isset($_SESSION['user_id']) ? (int) $_SESSION['user_id'] : null;

// Release the session lock - nothing below writes to the session
session_write_close();

function scalarQuery(PDO $pdo, string $sql, $default = 0) {
    try {
        $val = $pdo->query($sql)->fetchColumn();
        return ($val !== false && $val !== null) ? $val : $default;
    } catch (PDOException $e) {
        return $default;
    }
}

function fetchAiReportHistory(PDO $pdo, int $limit = 12): array {
    try {
        $st = $pdo->prepare("
            SELECT r.ReportID, r.HealthStatus, r.CreatedAt,
                   CONCAT(COALESCE(u.FirstName, 'Super'), ' ', COALESCE(u.LastName, 'Admin')) AS AuthorName
            FROM ai_system_reports r
            LEFT JOIN users u ON u.UserID = r.GeneratedBy
            ORDER BY r.ReportID DESC
            LIMIT ?
        ");
        $st->bindValue(1, $limit, PDO::PARAM_INT);
        $st->execute();
        $rows = $st->fetchAll(PDO::FETCH_ASSOC);
        return array_map(function ($r) {
            return [
                'id'            => (int) $r['ReportID'],
                'health_status' => (string) $r['HealthStatus'],
                'label'         => date('M j, Y • g:i A', strtotime((string) $r['CreatedAt'])),
                'author'        => trim((string) $r['AuthorName']),
            ];
        }, $rows);
    } catch (PDOException $e) {
        return [];
    }
}

function loadSavedAiReport(PDO $pdo, ?int $reportId = null): ?array {
    try {
        if ($reportId !== null && $reportId > 0) {
            $st = $pdo->prepare("SELECT * FROM ai_system_reports WHERE ReportID = ? LIMIT 1");
            $st->execute([$reportId]);
        } else {
            $st = $pdo->query("SELECT * FROM ai_system_reports ORDER BY ReportID DESC LIMIT 1");
        }
        $row = $st->fetch(PDO::FETCH_ASSOC);
        if (!$row) {
            return null;
        }
        $metrics = json_decode((string) ($row['MetricsJson'] ?? '{}'), true);
        return [
            'report_id'     => (int) $row['ReportID'],
            'report'        => (string) $row['ReportText'],
            'health_status' => (string) $row['HealthStatus'],
            'generated_at'  => date('M j, Y • g:i A', strtotime((string) $row['CreatedAt'])),
            'metrics'       => is_array($metrics) ? $metrics : [],
        ];
    } catch (PDOException $e) {
        return null;
    }
}

try {
    // =========================================================================
    // ZERO-API READ MODES: Load latest saved report or a specific snapshot by ID
    // =========================================================================
    $mode = (string) ($_GET['mode'] ?? '');
    $requested_id = isset($_GET['id']) ? (int) $_GET['id'] : 0;

    if ($mode === 'latest' || $requested_id > 0) {
        $saved = loadSavedAiReport($pdo, $requested_id > 0 ? $requested_id : null);
        $history = fetchAiReportHistory($pdo);
        if ($saved) {
            echo json_encode([
                'success'       => true,
                'has_report'    => true,
                'from_history'  => true,
                'report_id'     => $saved['report_id'],
                'report'        => $saved['report'],
                'health_status' => $saved['health_status'],
                'generated_at'  => $saved['generated_at'],
                'metrics'       => $saved['metrics'],
                'history'       => $history,
            ]);
        } else {
            echo json_encode([
                'success'    => true,
                'has_report' => false,
                'history'    => $history,
            ]);
        }
        exit;
    }

    // =========================================================================
    // STEP 1: Gather Comprehensive Live System Analysis Metrics
    // =========================================================================
    $stats = [];

    // 1. Academic Term
    $active_term = null;
    try {
        $active_term = $pdo->query("SELECT TermName, Semester, SchoolYear, StartDate, RenewalDeadline FROM academic_terms WHERE Status = 'Active' LIMIT 1")->fetch(PDO::FETCH_ASSOC) ?: null;
    } catch (PDOException $e) { $active_term = null; }
    $stats['active_term'] = $active_term ? ($active_term['TermName'] . ($active_term['RenewalDeadline'] ? " (Renewal Deadline: {$active_term['RenewalDeadline']})" : '')) : 'None set';

    // 2. Users & Roles
    $stats['total_users']       = (int) scalarQuery($pdo, "SELECT COUNT(*) FROM users");
    $stats['total_students']    = (int) scalarQuery($pdo, "SELECT COUNT(*) FROM users WHERE Role = 'Student'");
    $stats['internal_admins']   = (int) scalarQuery($pdo, "SELECT COUNT(*) FROM users WHERE Role = 'Internal_Admin'");
    $stats['external_admins']   = (int) scalarQuery($pdo, "SELECT COUNT(*) FROM users WHERE Role = 'External_Admin'");
    $stats['super_admins']      = (int) scalarQuery($pdo, "SELECT COUNT(*) FROM users WHERE Role = 'Super_Admin'");
    $stats['profile_requests']  = (int) scalarQuery($pdo, "SELECT COUNT(*) FROM profile_change_requests WHERE Status = 'Pending'");

    // 3. Application Pipeline Breakdown
    $stats['total_applications'] = (int) scalarQuery($pdo, "SELECT COUNT(*) FROM application");
    $stats['pending_apps']       = (int) scalarQuery($pdo, "SELECT COUNT(*) FROM application WHERE Status IN ('Pending', 'Submitted', 'Under Review', 'Under_Review')");
    $stats['shortlisted_apps']   = (int) scalarQuery($pdo, "SELECT COUNT(*) FROM application WHERE Status IN ('Shortlisted', 'Scored')");
    $stats['approved_apps']      = (int) scalarQuery($pdo, "SELECT COUNT(*) FROM application WHERE Status = 'Approved'");
    $stats['waitlisted_apps']    = (int) scalarQuery($pdo, "SELECT COUNT(*) FROM application WHERE Status IN ('Waitlisted', 'Waitlist Offered')");
    $stats['rejected_apps']      = (int) scalarQuery($pdo, "SELECT COUNT(*) FROM application WHERE Status IN ('Rejected', 'Disqualified')");
    $stats['resubmission_apps']  = (int) scalarQuery($pdo, "SELECT COUNT(*) FROM application WHERE Status = 'For Resubmission'");

    $decided = $stats['approved_apps'] + $stats['rejected_apps'];
    $stats['approval_rate_pct'] = $decided > 0 ? round(($stats['approved_apps'] / $decided) * 100, 1) : 0.0;
    $stats['backlog_ratio_pct'] = $stats['total_applications'] > 0 ? round(($stats['pending_apps'] / $stats['total_applications']) * 100, 1) : 0.0;

    // 4. Scholarships & Slot Capacity
    $stats['active_scholarships'] = (int) scalarQuery($pdo, "SELECT COUNT(*) FROM scholarship WHERE Status = 'Active'");
    $stats['total_slots']         = (int) scalarQuery($pdo, "SELECT COALESCE(SUM(NumberOfSlots), 0) FROM scholarship WHERE Status = 'Active' AND NumberOfSlots IS NOT NULL AND NumberOfSlots > 0");
    $stats['closing_soon']        = (int) scalarQuery($pdo, "SELECT COUNT(*) FROM scholarship WHERE Status = 'Active' AND Deadline BETWEEN CURDATE() AND DATE_ADD(CURDATE(), INTERVAL 14 DAY)");

    $slot_rows = [];
    try {
        $slot_rows = $pdo->query("
            SELECT s.Name, s.NumberOfSlots,
                   COUNT(a.ApplicationID) AS total_apps,
                   SUM(a.Status = 'Approved') AS approved_cnt,
                   SUM(a.Status IN ('Pending', 'Submitted', 'Under Review', 'Under_Review')) AS pending_cnt
            FROM scholarship s
            LEFT JOIN application a ON a.ScholarshipID = s.ScholarshipID
            WHERE s.Status = 'Active'
            GROUP BY s.ScholarshipID
            ORDER BY total_apps DESC
        ")->fetchAll(PDO::FETCH_ASSOC);
    } catch (PDOException $e) { $slot_rows = []; }

    $full_scholarships = 0;
    $filled_limited_slots = 0;
    foreach ($slot_rows as $sr) {
        $cap = (int) ($sr['NumberOfSlots'] ?? 0);
        $app = (int) ($sr['approved_cnt'] ?? 0);
        if ($cap > 0) {
            $filled_limited_slots += min($app, $cap);
            if ($app >= $cap) {
                $full_scholarships++;
            }
        }
    }
    $stats['full_scholarships'] = $full_scholarships;
    $stats['slot_utilization_pct'] = $stats['total_slots'] > 0
        ? round(($filled_limited_slots / $stats['total_slots']) * 100, 1)
        : 0.0;

    $top_demanded = array_slice($slot_rows, 0, 4);
    $top_demand_lines = [];
    foreach ($top_demanded as $td) {
        $capTxt = ((int) ($td['NumberOfSlots'] ?? 0) > 0) ? "{$td['approved_cnt']}/{$td['NumberOfSlots']} slots filled" : "{$td['approved_cnt']} approved";
        $top_demand_lines[] = "{$td['Name']}: {$td['total_apps']} apps ({$capTxt}, {$td['pending_cnt']} pending)";
    }
    $top_demand_summary = $top_demand_lines ? implode('; ', $top_demand_lines) : 'No active application demand data';

    // 5. Appeals & Waitlist Queues
    $stats['open_appeals']     = (int) scalarQuery($pdo, "SELECT COUNT(*) FROM application_appeals WHERE Status IN ('Submitted', 'Under Review')");
    $stats['resolved_appeals'] = (int) scalarQuery($pdo, "SELECT COUNT(*) FROM application_appeals WHERE Status IN ('Upheld', 'Denied')");
    $stats['active_waitlist']  = (int) scalarQuery($pdo, "SELECT COUNT(*) FROM application_waitlist WHERE Status IN ('Waiting', 'Waitlisted', 'Offered')");
    $stats['waitlist_offered'] = (int) scalarQuery($pdo, "SELECT COUNT(*) FROM application_waitlist WHERE Status = 'Offered'");

    // 6. Documents, Security & Malware Scanning
    $stats['unverified_docs']  = (int) scalarQuery($pdo, "SELECT COUNT(*) FROM submitted_document WHERE VerificationStatus = 'Pending' OR VerificationStatus IS NULL");
    $stats['verified_docs']    = (int) scalarQuery($pdo, "SELECT COUNT(*) FROM submitted_document WHERE VerificationStatus = 'Verified'");
    $stats['rejected_docs']    = (int) scalarQuery($pdo, "SELECT COUNT(*) FROM submitted_document WHERE VerificationStatus = 'Rejected'");
    $stats['clean_scans']      = (int) scalarQuery($pdo, "SELECT COUNT(*) FROM submitted_document WHERE MalwareScanStatus = 'Clean'");
    $stats['legacy_scans']     = (int) scalarQuery($pdo, "SELECT COUNT(*) FROM submitted_document WHERE MalwareScanStatus = 'LegacyUnchecked'");

    // 7. Benefits Disbursement
    $stats['benefit_releases_cnt'] = (int) scalarQuery($pdo, "SELECT COUNT(*) FROM benefit_releases");
    $stats['benefit_total_php']    = (float) scalarQuery($pdo, "SELECT COALESCE(SUM(Amount), 0) FROM benefit_releases", 0.0);

    // 8. Governance, Backups, Audit Activity & AI Budget Efficiency
    $stats['total_audit_logs']  = (int) scalarQuery($pdo, "SELECT COUNT(*) FROM audit_log");
    $stats['audit_logs_7d']     = (int) scalarQuery($pdo, "SELECT COUNT(*) FROM audit_log WHERE ActionDate >= NOW() - INTERVAL 7 DAY");
    $stats['available_backups'] = (int) scalarQuery($pdo, "SELECT COUNT(*) FROM backup_records WHERE Status = 'Available'");
    $last_backup_raw            = scalarQuery($pdo, "SELECT MAX(CreatedAt) FROM backup_records WHERE Status = 'Available'", null);
    $stats['last_backup']       = $last_backup_raw ? date('M j, Y g:i A', strtotime((string) $last_backup_raw)) : 'No verified backup recorded';
    $stats['ai_cache_entries']  = (int) scalarQuery($pdo, "SELECT COUNT(*) FROM chatbot_response_cache");
    $stats['ai_cache_hits']     = (int) scalarQuery($pdo, "SELECT COALESCE(SUM(HitCount), 0) FROM chatbot_response_cache");

    // Determine overall health indicator for UI badge
    $health_status = 'Healthy';
    if ($stats['backlog_ratio_pct'] >= 35 || $stats['unverified_docs'] >= 50 || $stats['available_backups'] === 0) {
        $health_status = 'Needs Attention';
    } elseif ($stats['open_appeals'] > 0 || $stats['pending_apps'] > 25 || $stats['resubmission_apps'] > 0) {
        $health_status = 'Operational (Action Items)';
    }

    // =========================================================================
    // STEP 2: Build Detailed System Analysis Prompt for Gemini
    // =========================================================================
    $api_key = trim(GEMINI_API_KEY);
    $model = "gemini-3.5-flash";

    if ($api_key === '') {
        echo json_encode(['success' => false, 'error' => 'GEMINI_API_KEY is empty. Check .env / includes/api_config.php.']);
        exit;
    }

    $disbursed_fmt = number_format($stats['benefit_total_php'], 2);

    $prompt = "You are the Senior Systems & Operations Analyst for TAU ScholarLink (Tarlac Agricultural University's Scholarship Management System).
Perform a thorough, executive-grade SYSTEM ANALYSIS based strictly on these live database telemetry figures (do NOT invent any numbers):

[PLATFORM & USERS]
- Active Academic Term: {$stats['active_term']}
- Total Users: {$stats['total_users']} (Students: {$stats['total_students']}, Internal Admins: {$stats['internal_admins']}, External Sponsors: {$stats['external_admins']}, Super Admins: {$stats['super_admins']})
- Pending Profile Change Requests: {$stats['profile_requests']}

[APPLICATION FUNNEL & THROUGHPUT]
- Total Applications: {$stats['total_applications']}
- Pending / Under Review Backlog: {$stats['pending_apps']} ({$stats['backlog_ratio_pct']}% of total volume)
- Shortlisted / Scored: {$stats['shortlisted_apps']}
- Approved Scholars: {$stats['approved_apps']} (Approval Rate among decided apps: {$stats['approval_rate_pct']}%)
- Waitlisted / Waitlist Offered: {$stats['waitlisted_apps']}
- For Resubmission: {$stats['resubmission_apps']}
- Rejected / Disqualified: {$stats['rejected_apps']}

[SCHOLARSHIP CAPACITY, APPEALS & WAITLIST]
- Active Scholarships: {$stats['active_scholarships']} (Closing within 14 days: {$stats['closing_soon']})
- Slot Capacity Utilization: {$stats['slot_utilization_pct']}% across {$stats['total_slots']} capped slots ({$stats['full_scholarships']} scholarship(s) currently at full capacity)
- Highest-Demand Programs: {$top_demand_summary}
- Appeals Queue: {$stats['open_appeals']} open appeal(s) awaiting decision ({$stats['resolved_appeals']} resolved)
- Ranked Waitlist Queue: {$stats['active_waitlist']} active candidate(s) ({$stats['waitlist_offered']} with pending slot offers)

[DOCUMENTS, DISBURSEMENTS, SECURITY & OPERATIONS]
- Submitted Documents: {$stats['verified_docs']} verified, {$stats['unverified_docs']} pending verification, {$stats['rejected_docs']} rejected
- Upload Malware Scanning: {$stats['clean_scans']} scanned clean, {$stats['legacy_scans']} legacy/unchecked
- Benefit Releases: {$stats['benefit_releases_cnt']} release(s) totaling PHP {$disbursed_fmt}
- Governance & Backups: {$stats['total_audit_logs']} total audit logs ({$stats['audit_logs_7d']} in the last 7 days), {$stats['available_backups']} available encrypted backup(s), latest backup: {$stats['last_backup']}
- ISKO Chatbot Cost Optimization: {$stats['ai_cache_entries']} cached knowledge entries with {$stats['ai_cache_hits']} zero-API cache hit(s)

Write a comprehensive, structured SYSTEM ANALYSIS REPORT for the Super Admin using EXACTLY these 5 section headings (keep the exact numbering and titles, plain text only, NO markdown asterisks ** or # symbols):

1. EXECUTIVE SYSTEM HEALTH & LOAD SUMMARY
(2-3 sentences evaluating overall system health, active term readiness, user-to-admin workload ratio, and platform throughput.)

2. APPLICATION PIPELINE & BOTTLENECK ANALYSIS
(3-4 bullet points starting with '- ' analyzing the pending review backlog, approval rate, resubmission/unverified document bottlenecks, and concrete workflow throughput findings.)

3. CAPACITY, WAITLIST & APPEALS ASSESSMENT
(3-4 bullet points starting with '- ' analyzing scholarship slot utilization, top oversubscribed programs, waitlist readiness, and open appeals risk.)

4. SECURITY, COMPLIANCE & OPERATIONAL POSTURE
(2-3 bullet points starting with '- ' evaluating audit trail activity, encrypted backup freshness, document verification/malware scan posture, benefit tracking, and AI cache efficiency.)

5. PRIORITIZED ACTION PLAN
(Exactly 4 concrete, data-driven action items numbered 1. to 4., each prefixed with [HIGH], [MEDIUM], or [OPTIMIZE], telling the Super Admin and OSSD team exactly what to do next based on the live numbers.)";

    $payload = [
        "contents" => [["parts" => [["text" => $prompt]]]],
        "generationConfig" => [
            "temperature" => 0.35,
            "maxOutputTokens" => 1200,
        ],
    ];

    // =========================================================================
    // STEP 3: Send to Gemini API
    // =========================================================================
    $ch = curl_init("https://generativelanguage.googleapis.com/v1beta/models/{$model}:generateContent");
    curl_setopt($ch, CURLOPT_HTTPHEADER, ['Content-Type: application/json', 'X-goog-api-key: ' . $api_key]);
    curl_setopt($ch, CURLOPT_RETURNTRANSFER, true);
    curl_setopt($ch, CURLOPT_POST, true);
    curl_setopt($ch, CURLOPT_POSTFIELDS, json_encode($payload));
    $verify_tls = curlSslVerifyPeer();
    curl_setopt($ch, CURLOPT_SSL_VERIFYPEER, $verify_tls);
    curl_setopt($ch, CURLOPT_SSL_VERIFYHOST, $verify_tls ? 2 : 0);
    curl_setopt($ch, CURLOPT_TIMEOUT, 45);

    $response = curl_exec($ch);

    if (curl_errno($ch)) {
        $curl_error = curl_error($ch);
        curl_close($ch);
        echo json_encode(['success' => false, 'error' => 'Network error: ' . $curl_error]);
        exit;
    }
    curl_close($ch);

    $result = json_decode($response, true);

    if (isset($result['error'])) {
        echo json_encode(['success' => false, 'error' => "Google API Error: " . $result['error']['message']]);
        exit;
    }

    $ai_reply = $result['candidates'][0]['content']['parts'][0]['text'] ?? null;

    if ($ai_reply) {
        $ai_reply = trim(str_replace(["\r", "**", "###", "##"], '', $ai_reply));
        $metrics_payload = [
            'approval_rate'    => $stats['approval_rate_pct'] . '%',
            'slot_utilization' => $stats['slot_utilization_pct'] . '%',
            'pending_backlog'  => $stats['pending_apps'],
            'appeals_waitlist' => $stats['open_appeals'] . ' / ' . $stats['active_waitlist'],
            'unverified_docs'  => $stats['unverified_docs'],
            'last_backup'      => $stats['last_backup'],
        ];

        // Persist snapshot in MariaDB so future page loads reuse it with 0 API calls
        $saved_id = null;
        try {
            $ins = $pdo->prepare("
                INSERT INTO ai_system_reports (HealthStatus, MetricsJson, ReportText, GeneratedBy)
                VALUES (?, ?, ?, ?)
            ");
            $ins->execute([$health_status, json_encode($metrics_payload), $ai_reply, $generated_by]);
            $saved_id = (int) $pdo->lastInsertId();
        } catch (PDOException $e) {
            $saved_id = null;
        }

        echo json_encode([
            'success'       => true,
            'has_report'    => true,
            'from_history'  => false,
            'report_id'     => $saved_id,
            'report'        => $ai_reply,
            'health_status' => $health_status,
            'generated_at'  => date('M j, Y • g:i A'),
            'metrics'       => $metrics_payload,
            'history'       => fetchAiReportHistory($pdo),
        ]);
    } else {
        echo json_encode(['success' => false, 'error' => "Unexpected API Response."]);
    }
} catch (Exception $e) {
    echo json_encode(['success' => false, 'error' => 'Database error: ' . $e->getMessage()]);
}
