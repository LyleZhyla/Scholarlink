<?php
session_start();

// ✨ 1. SESSION MANAGER
include '../includes/session_manager.php';

// 🛑 2. THE BACK BUTTON KILLER
header("Cache-Control: no-store, no-cache, must-revalidate, max-age=0");
header("Cache-Control: post-check=0, pre-check=0", false);
header("Pragma: no-cache");

// 🔒 3. THE SECURITY GATEKEEPER
if (!isset($_SESSION['logged_in']) || $_SESSION['role'] !== 'Super_Admin') {
    
    header("Location: ../admin_login.php"); 
    exit();
}

include '../includes/db_connect.php';
require_once '../includes/audit_gate.php';
require_once '../includes/colleges.php';
$logs_unlocked = isAuditUnlocked();
include '../includes/header.php';
include '../includes/super_sidebar.php';

$admin_name = $_SESSION['first_name'] ?? 'Super Admin';

$totalUsers = 0;
$activePrograms = 0;
$totalLogs = 0;
$recentLogs = [];
$execCharts = [
    'funnel' => ['labels' => [], 'counts' => [], 'colors' => []],
    'capacity' => ['labels' => [], 'filled' => [], 'remaining' => []],
    'colleges' => ['codes' => [], 'labels' => [], 'scholars' => [], 'applicants' => []],
];

try {
    // 1. Fetch Top-Level Metrics
    $totalUsers = $pdo->query("SELECT COUNT(*) FROM users")->fetchColumn();
    $activePrograms = $pdo->query("SELECT COUNT(*) FROM scholarship WHERE Status = 'Active'")->fetchColumn(); 
    $totalLogs = $pdo->query("SELECT COUNT(*) FROM audit_log")->fetchColumn();

    // 1B. Executive Analytics Chart Data (Application Funnel + Top Scholarship Capacity)
    $funnelBuckets = [
        'Pending / Review' => ['color' => '#f59e0b', 'count' => 0],
        'Shortlisted'      => ['color' => '#8b5cf6', 'count' => 0],
        'Approved'         => ['color' => '#10b981', 'count' => 0],
        'Waitlisted'       => ['color' => '#3b82f6', 'count' => 0],
        'Resubmission'     => ['color' => '#f97316', 'count' => 0],
        'Rejected'         => ['color' => '#ef4444', 'count' => 0],
    ];
    $fRows = $pdo->query("
        SELECT
            CASE
                WHEN Status IN ('Pending', 'Submitted', 'Under Review', 'Under_Review') THEN 'Pending / Review'
                WHEN Status IN ('Shortlisted', 'Scored') THEN 'Shortlisted'
                WHEN Status = 'Approved' THEN 'Approved'
                WHEN Status IN ('Waitlisted', 'Waitlist Offered') THEN 'Waitlisted'
                WHEN Status = 'For Resubmission' THEN 'Resubmission'
                WHEN Status IN ('Rejected', 'Disqualified') THEN 'Rejected'
                ELSE NULL
            END AS bucket,
            COUNT(*) AS cnt
        FROM application
        GROUP BY bucket
    ")->fetchAll(PDO::FETCH_ASSOC);
    foreach ($fRows as $fr) {
        if ($fr['bucket'] && isset($funnelBuckets[$fr['bucket']])) {
            $funnelBuckets[$fr['bucket']]['count'] = (int) $fr['cnt'];
        }
    }
    foreach ($funnelBuckets as $label => $meta) {
        $execCharts['funnel']['labels'][] = $label;
        $execCharts['funnel']['counts'][] = $meta['count'];
        $execCharts['funnel']['colors'][] = $meta['color'];
    }

    $capRows = $pdo->query("
        SELECT s.Name, s.NumberOfSlots,
               SUM(CASE WHEN a.Status = 'Approved' THEN 1 ELSE 0 END) AS approved_cnt,
               COUNT(a.ApplicationID) AS total_apps
        FROM scholarship s
        LEFT JOIN application a ON a.ScholarshipID = s.ScholarshipID
        WHERE s.Status = 'Active' AND s.NumberOfSlots IS NOT NULL AND s.NumberOfSlots > 0
        GROUP BY s.ScholarshipID
        ORDER BY (SUM(CASE WHEN a.Status = 'Approved' THEN 1 ELSE 0 END) / NULLIF(s.NumberOfSlots, 0)) DESC, COUNT(a.ApplicationID) DESC
        LIMIT 8
    ")->fetchAll(PDO::FETCH_ASSOC);
    foreach ($capRows as $cr) {
        $cap = (int) $cr['NumberOfSlots'];
        $filled = min($cap, (int) $cr['approved_cnt']);
        $rem = max(0, $cap - $filled);
        $shortName = mb_strlen($cr['Name'], 'UTF-8') > 28 ? mb_substr($cr['Name'], 0, 26, 'UTF-8') . '…' : $cr['Name'];
        $execCharts['capacity']['labels'][] = $shortName;
        $execCharts['capacity']['filled'][] = $filled;
        $execCharts['capacity']['remaining'][] = $rem;
    }

    // 1C. Scholars & Applicants by TAU College
    $collegeBuckets = [];
    foreach (array_keys(TAU_COLLEGES) as $code) {
        $collegeBuckets[$code] = ['scholars' => 0, 'applicants' => 0];
    }
    $colRows = $pdo->query("
        SELECT COALESCE(p.ProgramName, u.Major) AS ProgName,
               COUNT(a.ApplicationID) AS total_apps,
               SUM(CASE WHEN a.Status = 'Approved' THEN 1 ELSE 0 END) AS approved_cnt
        FROM application a
        JOIN users u ON u.UserID = a.UserID
        LEFT JOIN program p ON p.ProgramID = u.ProgramID
        GROUP BY ProgName
    ")->fetchAll(PDO::FETCH_ASSOC);
    foreach ($colRows as $cr) {
        $cCode = collegeCodeForProgram((string) ($cr['ProgName'] ?? ''));
        if (!isset($collegeBuckets[$cCode])) continue;
        $collegeBuckets[$cCode]['applicants'] += (int) $cr['total_apps'];
        $collegeBuckets[$cCode]['scholars']   += (int) $cr['approved_cnt'];
    }
    foreach ($collegeBuckets as $code => $counts) {
        $execCharts['colleges']['codes'][] = $code;
        $execCharts['colleges']['labels'][] = $code;
        $execCharts['colleges']['scholars'][] = $counts['scholars'];
        $execCharts['colleges']['applicants'][] = $counts['applicants'];
    }

    // 2. Fetch the Recent Audit Logs only when unlocked (Increased LIMIT for Pagination to work well)
    if ($logs_unlocked) {
        $log_stmt = $pdo->query("
            SELECT al.AuditID, al.ActionPerformed, al.ActionDate, al.Description, al.IPAddress,
                   u.FirstName, u.LastName, u.Role, u.Username
            FROM audit_log al
            LEFT JOIN users u ON al.UserID = u.UserID
            ORDER BY al.ActionDate DESC
            LIMIT 500
        ");
        $recentLogs = $log_stmt->fetchAll(PDO::FETCH_ASSOC);
    }

} catch (PDOException $e) {
    error_log("Super Admin Dashboard Error: " . $e->getMessage());
}
?>

<main class="flex-1 p-5 lg:p-10 lg:ml-72 bg-slate-50/50 min-h-screen transition-all duration-300">
    
    <header class="mb-10 flex flex-col md:flex-row md:items-end justify-between gap-4">
        <div>
            <h2 class="text-3xl lg:text-4xl font-black text-slate-900 tracking-tight">System Command Center</h2>
            <p class="text-slate-500 font-medium mt-1">Welcome back, <?= htmlspecialchars($admin_name) ?>. Here is your system oversight dashboard.</p>
        </div>
        <div class="text-right hidden sm:block">
            <p class="text-[14px] font-black text-slate-900 uppercase tracking-widest"><?= date('l, F j, Y') ?></p>
        </div>
    </header>

    <?php require_once '../includes/admin_action_alerts.php'; renderAdminActionAlerts($pdo, 'Super_Admin', (int) ($_SESSION['user_id'] ?? 0)); ?>

    <div class="mb-10 bg-gradient-to-br from-slate-900 to-slate-800 rounded-[2rem] p-8 lg:p-10 shadow-2xl relative overflow-hidden group">
        <div class="absolute top-0 right-0 w-64 h-64 bg-white/5 rounded-full -translate-y-32 translate-x-32 group-hover:scale-110 transition-transform duration-700"></div>

        <div class="relative z-10 flex flex-col xl:flex-row justify-between items-start xl:items-center gap-4 mb-6 border-b border-white/10 pb-6">
            <div>
                <h3 class="text-2xl font-black text-white flex items-center gap-3">
                    <span class="text-3xl">🧠</span> Executive AI Analyst
                </h3>
                <p class="text-slate-400 text-sm font-medium mt-1">Persisted 5-section system analysis — reloads automatically with 0 API calls until you refresh.</p>
            </div>
            <div class="flex flex-wrap items-center gap-2.5 shrink-0">
                <select id="aiHistorySelect" onchange="loadSavedAIReport(this.value)" class="hidden bg-slate-800 border border-white/15 text-slate-200 text-xs font-bold rounded-xl px-3.5 py-3 outline-none cursor-pointer">
                </select>
                <a id="aiExportPdfBtn" href="export_ai_report_pdf.php" class="hidden bg-emerald-600 hover:bg-emerald-500 text-white px-5 py-3.5 rounded-xl font-black text-[11px] uppercase tracking-widest transition-all shadow-lg flex items-center gap-2 active:scale-95">
                    <span>📄</span> <span>Export PDF</span>
                </a>
                <button id="generateReportBtn" onclick="generateAIReport()" class="bg-blue-600 hover:bg-blue-500 text-white px-6 py-3.5 rounded-xl font-black text-[11px] uppercase tracking-widest transition-all shadow-lg shadow-blue-500/30 flex items-center gap-2 shrink-0 active:scale-95">
                    <span id="btnIcon" class="text-base">🪄</span> <span id="btnText">Generate Live Report</span>
                </button>
            </div>
        </div>

        <div id="aiReportContainer" class="relative z-10 bg-slate-950/60 rounded-2xl p-6 lg:p-7 border border-white/10 hidden space-y-5">
            <div id="aiReportHeader" class="hidden flex flex-wrap items-center justify-between gap-3 pb-4 border-b border-white/10">
                <div class="flex items-center gap-2.5">
                    <span id="aiHealthBadge" class="px-3 py-1 rounded-full text-[11px] font-black uppercase tracking-widest bg-emerald-500/20 text-emerald-300 border border-emerald-400/30">System Healthy</span>
                    <span class="text-xs font-bold text-slate-400 uppercase tracking-widest">Full System Analysis</span>
                </div>
                <span id="aiGeneratedAt" class="text-[11px] font-bold text-slate-400"></span>
            </div>

            <div id="aiMetricsStrip" class="hidden grid grid-cols-2 md:grid-cols-3 xl:grid-cols-6 gap-3"></div>

            <div id="aiReportText" class="text-slate-200 text-sm lg:text-[15px] leading-relaxed font-medium space-y-4"></div>
        </div>
    </div>
    
    <div class="grid grid-cols-1 md:grid-cols-3 gap-6 lg:gap-8 mb-10">
        
        <a href="users.php" class="bg-white p-8 rounded-[2rem] border border-slate-200 shadow-sm transition-all hover:-translate-y-1 hover:border-blue-400 hover:shadow-xl hover:shadow-blue-500/5 group block relative overflow-hidden">
            <div class="absolute top-0 left-0 w-full h-1 bg-blue-500 opacity-0 group-hover:opacity-100 transition-opacity"></div>
            <div class="flex items-center justify-between mb-4">
                <div class="w-14 h-14 bg-blue-50 text-blue-600 rounded-2xl flex items-center justify-center text-2xl group-hover:bg-blue-600 group-hover:text-white transition-all">👥</div>
                <span class="text-[14px] font-black text-blue-400 uppercase tracking-widest opacity-0 group-hover:opacity-100 transition-opacity">Manage Users →</span>
            </div>
            <p class="text-[14px] font-black text-slate-900 uppercase tracking-widest mb-1 group-hover:text-blue-500 transition-colors">Total Registered Users</p>
            <p class="text-4xl font-black text-slate-900"><?= number_format($totalUsers) ?></p>
        </a>

        <a href="programs.php" class="bg-white p-8 rounded-[2rem] border border-slate-200 shadow-sm transition-all hover:-translate-y-1 hover:border-green-400 hover:shadow-xl hover:shadow-green-500/5 group block relative overflow-hidden">
            <div class="absolute top-0 left-0 w-full h-1 bg-green-500 opacity-0 group-hover:opacity-100 transition-opacity"></div>
            <div class="flex items-center justify-between mb-4">
                <div class="w-14 h-14 bg-green-50 text-green-600 rounded-2xl flex items-center justify-center text-2xl group-hover:bg-green-600 group-hover:text-white transition-all">🎓</div>
                <span class="text-[14px] font-black text-green-400 uppercase tracking-widest opacity-0 group-hover:opacity-100 transition-opacity">View Programs →</span>
            </div>
            <p class="text-[14px] font-black text-slate-900 uppercase tracking-widest mb-1 group-hover:text-green-500 transition-colors">Active Scholarships</p>
            <p class="text-4xl font-black text-slate-900"><?= number_format($activePrograms) ?></p>
        </a>

        <a href="logs.php" class="bg-white p-8 rounded-[2rem] border border-slate-200 shadow-sm transition-all hover:-translate-y-1 hover:border-slate-900 hover:shadow-xl hover:shadow-slate-900/5 group block relative overflow-hidden">
            <div class="absolute top-0 left-0 w-full h-1 bg-slate-900 opacity-0 group-hover:opacity-100 transition-opacity"></div>
            <div class="flex items-center justify-between mb-4">
                <div class="w-14 h-14 bg-slate-100 text-slate-600 rounded-2xl flex items-center justify-center text-2xl group-hover:bg-slate-900 group-hover:text-white transition-all">📜</div>
                <span class="text-[14px] font-black text-slate-900 uppercase tracking-widest opacity-0 group-hover:opacity-100 transition-opacity">Review Full Logs →</span>
            </div>
            <p class="text-[14px] font-black text-slate-900 uppercase tracking-widest mb-1 group-hover:text-slate-900 transition-colors">Total Audit Logs</p>
            <p class="text-4xl font-black text-slate-900"><?= number_format($totalLogs) ?></p>
        </a>

    </div>

    <!-- EXECUTIVE VISUAL ANALYTICS CHARTS -->
    <div class="grid grid-cols-1 xl:grid-cols-12 gap-6 lg:gap-8 mb-10">
        <div class="xl:col-span-5 bg-white p-6 lg:p-8 rounded-[2rem] border border-slate-200 shadow-sm flex flex-col">
            <div class="flex items-center justify-between mb-5">
                <div>
                    <h3 class="text-base font-black text-slate-900 uppercase tracking-tight">Application Pipeline</h3>
                    <p class="text-xs text-slate-500 font-semibold mt-0.5">Live distribution across every workflow stage</p>
                </div>
                <a href="manage_applications.php" class="text-[11px] font-black text-blue-600 hover:text-blue-700 uppercase tracking-widest">Masterlist →</a>
            </div>
            <div class="relative h-64 flex items-center justify-center">
                <canvas id="superFunnelChart"></canvas>
            </div>
        </div>

        <div class="xl:col-span-7 bg-white p-6 lg:p-8 rounded-[2rem] border border-slate-200 shadow-sm flex flex-col">
            <div class="flex items-center justify-between mb-5">
                <div>
                    <h3 class="text-base font-black text-slate-900 uppercase tracking-tight">Slot Utilization (Top Capped Grants)</h3>
                    <p class="text-xs text-slate-500 font-semibold mt-0.5">Approved scholars vs remaining open slots</p>
                </div>
                <a href="scholarships.php" class="text-[11px] font-black text-emerald-600 hover:text-emerald-700 uppercase tracking-widest">Scholarships →</a>
            </div>
            <div class="relative h-64">
                <canvas id="superCapacityChart"></canvas>
            </div>
        </div>

        <div class="xl:col-span-12 bg-white p-6 lg:p-8 rounded-[2rem] border border-slate-200 shadow-sm flex flex-col">
            <div class="flex flex-col md:flex-row md:items-center justify-between gap-3 mb-5">
                <div>
                    <h3 class="text-base font-black text-slate-900 uppercase tracking-tight">Scholars &amp; Applications by TAU College</h3>
                    <p class="text-xs text-slate-500 font-semibold mt-0.5">Click any college bar or pill to drill straight into filtered applications</p>
                </div>
                <div class="flex flex-wrap gap-1.5">
                    <?php foreach (TAU_COLLEGES as $cCode => $cFull): ?>
                        <a href="manage_applications.php?program=<?= urlencode('college:' . $cCode) ?>" title="<?= htmlspecialchars($cFull) ?>"
                           class="px-3 py-1.5 rounded-xl bg-slate-50 hover:bg-blue-600 hover:text-white border border-slate-200 text-[11px] font-black text-slate-700 uppercase tracking-wider transition-all">
                            <?= htmlspecialchars($cCode) ?>
                        </a>
                    <?php endforeach; ?>
                </div>
            </div>
            <div class="relative h-64">
                <canvas id="superCollegeChart"></canvas>
            </div>
        </div>
    </div>

    <div class="bg-white rounded-[2rem] border border-slate-200 shadow-sm overflow-hidden mb-10" id="dashboardTableArea">
        <div class="p-6 lg:p-8 border-b border-slate-100 flex flex-col sm:flex-row justify-between items-start sm:items-center gap-4 bg-slate-50/50">
            <div>
                <h3 class="text-xl font-black text-slate-900 uppercase tracking-tight">Recent System Activity</h3>
                <p class="text-[14px] text-blue-500 font-bold mt-1 uppercase tracking-widest">Live feed of the latest administrative actions</p>
            </div>
            <div class="flex items-center gap-3">
                <div class="flex items-center gap-3 bg-white px-4 py-2 rounded-xl border border-slate-200 shadow-sm shrink-0">
                    <span class="text-xs font-bold text-slate-500 uppercase tracking-widest hidden sm:inline">Show:</span>
                    <select id="itemsPerPage" onchange="changeItemsPerPage()" class="bg-slate-50 border border-slate-200 text-slate-900 text-sm font-bold rounded-lg focus:ring-blue-500 focus:border-blue-500 block px-2 py-1 outline-none cursor-pointer">
                        <option value="5" selected>5 items</option>
                        <option value="10">10 items</option>
                        <option value="20">20 items</option>
                        <option value="999999">All items</option>
                    </select>
                </div>
                <a href="logs.php" class="bg-slate-900 text-white px-5 py-2.5 rounded-xl text-[14px] font-black uppercase tracking-widest hover:bg-blue-600 transition-all shadow-md active:scale-95 hidden sm:block">
                    View All Logs
                </a>
            </div>
        </div>
        
        <div class="p-6 lg:p-8">
            <div id="dashboardGrid" class="flex flex-col gap-2.5">
                <?php foreach($recentLogs as $log): 
                    // Determine Colors based on Role
                    $roleClass = 'bg-slate-50 text-slate-600 border-slate-200';
                    $borderClass = 'bg-slate-400';
                    if ($log['Role'] === 'Super_Admin') { $roleClass = 'bg-purple-50 text-purple-700 border-purple-200'; $borderClass = 'bg-purple-500'; }
                    if ($log['Role'] === 'Internal_Admin') { $roleClass = 'bg-blue-50 text-blue-700 border-blue-200'; $borderClass = 'bg-blue-500'; }
                    if ($log['Role'] === 'External_Admin') { $roleClass = 'bg-orange-50 text-orange-700 border-orange-200'; $borderClass = 'bg-orange-500'; }
                    if ($log['Role'] === 'Student') { $roleClass = 'bg-green-50 text-green-700 border-green-200'; $borderClass = 'bg-green-500'; }
                ?>
                <div class="dashboard-card bg-white rounded-2xl border border-slate-200 shadow-sm hover:shadow-md hover:border-blue-300 transition-all flex flex-col lg:flex-row items-start lg:items-center justify-between p-4 sm:p-5 relative overflow-hidden group">
                    
                    <div class="absolute top-0 left-0 w-1 h-full <?= $borderClass ?>"></div>

                    <div class="flex gap-4 items-center flex-1 min-w-0 pl-3 w-full lg:w-auto">
                        <div class="shrink-0 w-24 lg:w-28 border-r border-slate-100 pr-3 lg:pr-4 hidden sm:block">
                            <p class="text-[11px] lg:text-[12px] font-black text-slate-900 uppercase tracking-widest"><?= date('M d, Y', strtotime($log['ActionDate'])) ?></p>
                            <p class="text-[10px] font-black text-slate-500 font-mono tracking-wider mt-0.5"><?= date('h:i:s A', strtotime($log['ActionDate'])) ?></p>
                        </div>
                        
                        <div class="flex-1 min-w-0 pr-2">
                            <div class="flex items-center gap-2 mb-1.5 flex-wrap">
                                <span class="<?= $roleClass ?> px-2 py-0.5 rounded-md font-black text-[9px] uppercase tracking-widest border shrink-0">
                                    <?= htmlspecialchars($log['ActionPerformed']) ?>
                                </span>
                                <span class="text-[9px] font-black text-slate-400 uppercase tracking-widest sm:hidden"><span class="mr-1">•</span> <?= date('M d, y h:i A', strtotime($log['ActionDate'])) ?></span>
                            </div>
                            <p class="text-sm lg:text-[15px] font-bold text-slate-800 leading-tight truncate" title="<?= htmlspecialchars($log['Description']) ?>">
                                <?= htmlspecialchars($log['Description']) ?>
                            </p>
                        </div>
                    </div>

                    <div class="flex items-center justify-between w-full lg:w-auto shrink-0 mt-3 lg:mt-0 border-t lg:border-t-0 lg:border-l border-slate-100 pt-3 lg:pt-0 lg:pl-5 pl-3 sm:pl-4">
                        <div class="text-left lg:text-right w-40 flex-1 lg:flex-none">
                            <p class="text-[13px] font-black text-slate-900 truncate">
                                <?= $log['FirstName'] ? htmlspecialchars($log['FirstName'] . ' ' . $log['LastName']) : 'System / Unknown' ?>
                            </p>
                            <p class="text-[9px] font-black text-slate-500 uppercase tracking-widest mt-0.5">
                                <?= htmlspecialchars($log['Role'] ?? 'Automated') ?>
                            </p>
                        </div>
                        <div class="text-right w-24 shrink-0 border-l border-slate-100 pl-4 lg:pl-5 ml-2 lg:ml-0 hidden sm:block">
                            <p class="text-[9px] font-bold text-slate-400 uppercase tracking-widest mb-0.5">IP Address</p>
                            <p class="text-[11px] font-black text-slate-600 truncate"><?= htmlspecialchars($log['IPAddress'] ?? 'Hidden') ?></p>
                        </div>
                    </div>

                </div>
                <?php endforeach; ?>
                
                <?php if(!$logs_unlocked): ?>
                    <div class="col-span-full p-16 lg:p-20 bg-slate-50 rounded-[2rem] border border-slate-100 text-center shadow-sm">
                        <div class="text-4xl mb-4">🔒</div>
                        <h3 class="text-lg font-black text-slate-900">Activity Feed Locked</h3>
                        <p class="text-slate-400 font-medium text-sm mt-1 mb-6">Audit records are restricted. Re-enter your password to view them.</p>
                        <a href="audit_unlock.php?next=dashboard.php" class="inline-block bg-slate-900 text-white px-5 py-2.5 rounded-xl text-[14px] font-black uppercase tracking-widest hover:bg-blue-600 transition-all shadow-md active:scale-95">
                            Unlock Audit Logs
                        </a>
                    </div>
                <?php elseif(empty($recentLogs)): ?>
                    <div class="col-span-full p-16 lg:p-20 bg-slate-50 rounded-[2rem] border border-slate-100 text-center shadow-sm">
                        <div class="text-4xl mb-4 grayscale opacity-30">🛡️</div>
                        <h3 class="text-lg font-black text-slate-900">No Activity Found</h3>
                        <p class="text-slate-400 font-medium text-sm mt-1">The system audit log is currently empty.</p>
                    </div>
                <?php endif; ?>
            </div>

            <?php if (!empty($recentLogs)): ?>
            <div class="flex flex-col items-center justify-center mt-8 gap-4 border-t border-slate-100 pt-6">
                <div id="paginationControls" class="flex flex-wrap justify-center gap-2"></div>
                <div id="pageInfo" class="text-[11px] font-black text-slate-400 uppercase tracking-widest text-center mt-2">
                    Showing 1 to X of X Logs
                </div>
            </div>
            <?php endif; ?>

            <div class="mt-6 text-center sm:hidden">
                 <a href="logs.php" class="inline-block w-full bg-slate-900 text-white px-5 py-3 rounded-xl text-[14px] font-black uppercase tracking-widest hover:bg-blue-600 transition-all shadow-md active:scale-95">
                    View All Logs
                </a>
            </div>
        </div>
    </div>

    <script src="../assets/lib/chart.umd.min.js"></script>
    <script>
    const EXEC_CHARTS = <?= json_encode($execCharts) ?>;
    let superFunnelChartInst = null;
    let superCapacityChartInst = null;
    let superCollegeChartInst = null;

    function renderExecutiveCharts() {
        if (typeof Chart === 'undefined') return;
        const isDark = document.documentElement.classList.contains('dark');
        const txtColor = isDark ? '#cbd5e1' : '#334155';
        const gridColor = isDark ? 'rgba(148, 163, 184, 0.14)' : 'rgba(15, 23, 42, 0.08)';
        const remColor = isDark ? 'rgba(59, 130, 246, 0.28)' : 'rgba(148, 163, 184, 0.35)';

        const fCanvas = document.getElementById('superFunnelChart');
        if (fCanvas) {
            if (superFunnelChartInst) superFunnelChartInst.destroy();
            superFunnelChartInst = new Chart(fCanvas, {
                type: 'doughnut',
                data: {
                    labels: EXEC_CHARTS.funnel.labels,
                    datasets: [{
                        data: EXEC_CHARTS.funnel.counts,
                        backgroundColor: EXEC_CHARTS.funnel.colors,
                        borderColor: isDark ? '#131c2e' : '#ffffff',
                        borderWidth: 3,
                        hoverOffset: 6
                    }]
                },
                options: {
                    responsive: true,
                    maintainAspectRatio: false,
                    cutout: '62%',
                    plugins: {
                        legend: {
                            position: 'right',
                            labels: { color: txtColor, boxWidth: 12, padding: 12, font: { weight: 'bold', size: 11 } }
                        }
                    }
                }
            });
        }

        const cCanvas = document.getElementById('superCapacityChart');
        if (cCanvas) {
            if (superCapacityChartInst) superCapacityChartInst.destroy();
            superCapacityChartInst = new Chart(cCanvas, {
                type: 'bar',
                data: {
                    labels: EXEC_CHARTS.capacity.labels,
                    datasets: [
                        { label: 'Approved / Filled', data: EXEC_CHARTS.capacity.filled, backgroundColor: '#10b981', borderRadius: 4 },
                        { label: 'Remaining Slots', data: EXEC_CHARTS.capacity.remaining, backgroundColor: remColor, borderRadius: 4 }
                    ]
                },
                options: {
                    indexAxis: 'y',
                    responsive: true,
                    maintainAspectRatio: false,
                    scales: {
                        x: { stacked: true, beginAtZero: true, ticks: { color: txtColor, precision: 0 }, grid: { color: gridColor } },
                        y: { stacked: true, ticks: { color: txtColor, font: { weight: 'bold', size: 11 } }, grid: { display: false } }
                    },
                    plugins: {
                        legend: {
                            position: 'top',
                            align: 'end',
                            labels: { color: txtColor, boxWidth: 12, font: { weight: 'bold', size: 11 } }
                        }
                    }
                }
            });
        }

        const colCanvas = document.getElementById('superCollegeChart');
        if (colCanvas && EXEC_CHARTS.colleges) {
            if (superCollegeChartInst) superCollegeChartInst.destroy();
            superCollegeChartInst = new Chart(colCanvas, {
                type: 'bar',
                data: {
                    labels: EXEC_CHARTS.colleges.labels,
                    datasets: [
                        { label: 'Total Applications', data: EXEC_CHARTS.colleges.applicants, backgroundColor: '#2563eb', borderRadius: 6, maxBarThickness: 36 },
                        { label: 'Approved Scholars', data: EXEC_CHARTS.colleges.scholars, backgroundColor: '#10b981', borderRadius: 6, maxBarThickness: 36 }
                    ]
                },
                options: {
                    responsive: true,
                    maintainAspectRatio: false,
                    onClick: (_evt, elements) => {
                        if (!elements.length) return;
                        const code = EXEC_CHARTS.colleges.codes[elements[0].index];
                        if (code) window.location.href = 'manage_applications.php?program=' + encodeURIComponent('college:' + code);
                    },
                    onHover: (evt, elements) => {
                        if (evt?.native?.target) evt.native.target.style.cursor = elements.length ? 'pointer' : 'default';
                    },
                    scales: {
                        x: { ticks: { color: txtColor, font: { weight: 'bold', size: 12 } }, grid: { display: false } },
                        y: { beginAtZero: true, ticks: { color: txtColor, precision: 0 }, grid: { color: gridColor } }
                    },
                    plugins: {
                        legend: {
                            position: 'top',
                            align: 'end',
                            labels: { color: txtColor, boxWidth: 12, font: { weight: 'bold', size: 11 } }
                        }
                    }
                }
            });
        }
    }

    // Re-tint charts automatically when Dark/Light mode is toggled
    new MutationObserver(() => renderExecutiveCharts()).observe(document.documentElement, { attributes: true, attributeFilter: ['class'] });

    // ========================================================
    // ✨ CENTERED PAGINATION ENGINE
    // ========================================================
    let currentPage = 1;
    let itemsPerPage = parseInt(document.getElementById('itemsPerPage') ? document.getElementById('itemsPerPage').value : 5) || 5;
    const cards = Array.from(document.querySelectorAll('.dashboard-card'));
    const totalItems = cards.length;

    function renderPagination() {
        if (totalItems === 0) return;
        const totalPages = Math.ceil(totalItems / itemsPerPage);
        
        cards.forEach(card => card.style.display = 'none');

        const start = (currentPage - 1) * itemsPerPage;
        const end = start + itemsPerPage;
        cards.slice(start, end).forEach(card => card.style.display = 'flex');

        const pageInfo = document.getElementById('pageInfo');
        if (pageInfo) {
            pageInfo.innerText = `Showing ${start + 1} to ${Math.min(end, totalItems)} of ${totalItems} Logs`;
        }

        let btnHtml = '';
        btnHtml += `<button onclick="changePage(${currentPage - 1})" ${currentPage === 1 ? 'disabled' : ''} class="w-10 h-10 rounded-xl font-black text-sm flex items-center justify-center transition-all ${currentPage === 1 ? 'bg-slate-100 text-slate-400 cursor-not-allowed' : 'bg-white border border-slate-200 text-slate-700 hover:bg-slate-100 shadow-sm'}">&larr;</button>`;
        
        let startPage = Math.max(1, currentPage - 1);
        let endPage = Math.min(totalPages, currentPage + 1);

        if (currentPage === 1) {
            endPage = Math.min(totalPages, 3);
        } else if (currentPage === totalPages) {
            startPage = Math.max(1, totalPages - 2);
        }

        if (startPage > 1) {
            btnHtml += `<button onclick="changePage(1)" class="w-10 h-10 rounded-xl font-black text-sm flex items-center justify-center transition-all bg-white border border-slate-200 text-slate-700 hover:bg-slate-100 shadow-sm">1</button>`;
            if (startPage > 2) {
                btnHtml += `<span class="w-10 h-10 flex items-center justify-center text-slate-400 font-bold">...</span>`;
            }
        }

        for(let i = startPage; i <= endPage; i++) {
            btnHtml += `<button onclick="changePage(${i})" class="w-10 h-10 rounded-xl font-black text-sm flex items-center justify-center transition-all ${currentPage === i ? 'bg-blue-600 text-white shadow-md' : 'bg-white border border-slate-200 text-slate-700 hover:bg-slate-100 shadow-sm'}">${i}</button>`;
        }

        if (endPage < totalPages) {
            if (endPage < totalPages - 1) {
                btnHtml += `<span class="w-10 h-10 flex items-center justify-center text-slate-400 font-bold">...</span>`;
            }
            btnHtml += `<button onclick="changePage(${totalPages})" class="w-10 h-10 rounded-xl font-black text-sm flex items-center justify-center transition-all bg-white border border-slate-200 text-slate-700 hover:bg-slate-100 shadow-sm">${totalPages}</button>`;
        }
        
        btnHtml += `<button onclick="changePage(${currentPage + 1})" ${currentPage === totalPages ? 'disabled' : ''} class="w-10 h-10 rounded-xl font-black text-sm flex items-center justify-center transition-all ${currentPage === totalPages ? 'bg-slate-100 text-slate-400 cursor-not-allowed' : 'bg-white border border-slate-200 text-slate-700 hover:bg-slate-100 shadow-sm'}">&rarr;</button>`;
        
        const paginationControls = document.getElementById('paginationControls');
        if(paginationControls) {
            paginationControls.innerHTML = btnHtml;
        }
    }

    function changePage(page) {
        const totalPages = Math.ceil(totalItems / itemsPerPage);
        if(page < 1 || page > totalPages) return;
        currentPage = page;
        renderPagination();
        document.getElementById('dashboardTableArea').scrollIntoView({ behavior: 'smooth', block: 'start' });
    }

    function changeItemsPerPage() {
        const selector = document.getElementById('itemsPerPage');
        if(selector) {
            itemsPerPage = parseInt(selector.value);
            currentPage = 1;
            renderPagination();
        }
    }

    document.addEventListener('DOMContentLoaded', () => {
        renderPagination();
        renderExecutiveCharts();
        loadSavedAIReport('latest');
    });

    function renderAIReportPayload(data) {
        const container = document.getElementById('aiReportContainer');
        const header = document.getElementById('aiReportHeader');
        const badge = document.getElementById('aiHealthBadge');
        const generatedAt = document.getElementById('aiGeneratedAt');
        const metricsStrip = document.getElementById('aiMetricsStrip');
        const reportText = document.getElementById('aiReportText');
        const historySelect = document.getElementById('aiHistorySelect');
        const exportBtn = document.getElementById('aiExportPdfBtn');
        const btnText = document.getElementById('btnText');

        if (Array.isArray(data.history) && data.history.length > 0 && historySelect) {
            historySelect.innerHTML = data.history.map((h, i) =>
                `<option value="${h.id}" ${Number(data.report_id) === Number(h.id) ? 'selected' : ''}>${i === 0 ? 'Latest • ' : '#' + h.id + ' • '}${escapeAnalystHtml(h.label)}</option>`
            ).join('');
            historySelect.classList.remove('hidden');
        }

        if (!data.has_report || !data.report) {
            return;
        }

        container.classList.remove('hidden');
        if (exportBtn) {
            exportBtn.href = 'export_ai_report_pdf.php' + (data.report_id ? ('?id=' + encodeURIComponent(data.report_id)) : '');
            exportBtn.classList.remove('hidden');
        }
        if (btnText) btnText.innerText = 'Refresh Report';

        if (data.health_status) {
            badge.innerText = data.health_status;
            badge.className = 'px-3 py-1 rounded-full text-[11px] font-black uppercase tracking-widest border ' + (
                data.health_status === 'Needs Attention'
                    ? 'bg-rose-500/20 text-rose-300 border-rose-400/30'
                    : (data.health_status.includes('Action')
                        ? 'bg-amber-500/20 text-amber-300 border-amber-400/30'
                        : 'bg-emerald-500/20 text-emerald-300 border-emerald-400/30')
            );
            const savedTag = data.from_history ? ' • Saved Snapshot (0 API Credits)' : ' • Live Snapshot';
            generatedAt.innerText = (data.generated_at ? ('Snapshot: ' + data.generated_at) : '') + savedTag;
            header.classList.remove('hidden');
        }

        if (data.metrics) {
            const m = data.metrics;
            const kpis = [
                { label: 'Approval Rate', val: m.approval_rate, tone: 'text-emerald-300' },
                { label: 'Slot Utilization', val: m.slot_utilization, tone: 'text-blue-300' },
                { label: 'Review Backlog', val: m.pending_backlog, tone: 'text-amber-300' },
                { label: 'Appeals / Waitlist', val: m.appeals_waitlist, tone: 'text-purple-300' },
                { label: 'Unverified Docs', val: m.unverified_docs, tone: 'text-rose-300' },
                { label: 'Latest Backup', val: m.last_backup, tone: 'text-slate-200 text-xs' },
            ];
            metricsStrip.innerHTML = kpis.map(k => `
                <div class="bg-white/5 border border-white/10 rounded-xl px-3.5 py-2.5">
                    <p class="text-[10px] font-black uppercase tracking-widest text-slate-400">${escapeAnalystHtml(k.label)}</p>
                    <p class="font-black text-base mt-1 ${k.tone} truncate" title="${escapeAnalystHtml(k.val)}">${escapeAnalystHtml(k.val)}</p>
                </div>
            `).join('');
            metricsStrip.classList.remove('hidden');
        }

        reportText.innerHTML = formatSystemAnalysisReport(data.report);
    }

    async function loadSavedAIReport(target) {
        const url = target === 'latest'
            ? '../actions/ai_system_report.php?mode=latest'
            : '../actions/ai_system_report.php?id=' + encodeURIComponent(target);
        try {
            const response = await fetch(url);
            const data = await response.json();
            if (data.success && data.has_report) {
                renderAIReportPayload(data);
            }
        } catch (e) {
            // Silently ignore on initial background load
        }
    }

    // AI SYSTEM ANALYSIS REPORT LOGIC
    function escapeAnalystHtml(str) {
        return String(str ?? '')
            .replace(/&/g, '&amp;')
            .replace(/</g, '&lt;')
            .replace(/>/g, '&gt;')
            .replace(/"/g, '&quot;')
            .replace(/'/g, '&#39;');
    }

    function formatSystemAnalysisReport(rawText) {
        const lines = String(rawText || '').split('\n');
        let html = '';
        let inList = false;

        const closeList = () => {
            if (inList) {
                html += '</ul>';
                inList = false;
            }
        };

        const decorateTags = (text) => {
            let safe = escapeAnalystHtml(text);
            safe = safe.replace(/\[HIGH\]/g, '<span class="inline-block px-2 py-0.5 mr-1.5 rounded-md bg-rose-500/20 text-rose-300 border border-rose-400/30 text-[10px] font-black tracking-wider align-middle">HIGH</span>');
            safe = safe.replace(/\[MEDIUM\]/g, '<span class="inline-block px-2 py-0.5 mr-1.5 rounded-md bg-amber-500/20 text-amber-300 border border-amber-400/30 text-[10px] font-black tracking-wider align-middle">MEDIUM</span>');
            safe = safe.replace(/\[OPTIMIZE\]/g, '<span class="inline-block px-2 py-0.5 mr-1.5 rounded-md bg-sky-500/20 text-sky-300 border border-sky-400/30 text-[10px] font-black tracking-wider align-middle">OPTIMIZE</span>');
            return safe;
        };

        for (const rawLine of lines) {
            const line = rawLine.trim();
            if (!line) {
                closeList();
                continue;
            }

            // Section headings like "1. EXECUTIVE SYSTEM HEALTH & LOAD SUMMARY"
            if (/^[1-5]\.\s+[A-Z0-9\s,&\/\-]+$/.test(line)) {
                closeList();
                html += `<div class="pt-3 first:pt-0 border-t first:border-t-0 border-white/10">
                    <h4 class="text-xs lg:text-[13px] font-black uppercase tracking-widest text-blue-300 mb-2">${escapeAnalystHtml(line)}</h4>
                </div>`;
                continue;
            }

            // Bullet points "- ..."
            if (/^[-•]\s+/.test(line)) {
                if (!inList) {
                    html += '<ul class="space-y-2 pl-1">';
                    inList = true;
                }
                const itemText = line.replace(/^[-•]\s+/, '');
                html += `<li class="flex items-start gap-2.5 text-slate-200"><span class="text-blue-400 font-black mt-0.5">▸</span><span>${decorateTags(itemText)}</span></li>`;
                continue;
            }

            // Numbered action items "1. [HIGH] ..."
            if (/^[1-9]\.\s+/.test(line)) {
                closeList();
                html += `<div class="bg-white/5 border border-white/10 rounded-xl px-4 py-3 text-slate-100 leading-relaxed">${decorateTags(line)}</div>`;
                continue;
            }

            closeList();
            html += `<p class="text-slate-200 leading-relaxed">${decorateTags(line)}</p>`;
        }

        closeList();
        return html;
    }

    async function generateAIReport() {
        const btn = document.getElementById('generateReportBtn');
        const icon = document.getElementById('btnIcon');
        const text = document.getElementById('btnText');
        const container = document.getElementById('aiReportContainer');
        const header = document.getElementById('aiReportHeader');
        const badge = document.getElementById('aiHealthBadge');
        const generatedAt = document.getElementById('aiGeneratedAt');
        const metricsStrip = document.getElementById('aiMetricsStrip');
        const reportText = document.getElementById('aiReportText');

        // Loading State
        btn.classList.add('opacity-75', 'cursor-wait');
        icon.classList.add('animate-spin');
        icon.innerText = "⏳";
        text.innerText = "Analyzing System...";
        container.classList.remove('hidden');
        header.classList.add('hidden');
        metricsStrip.classList.add('hidden');
        reportText.innerHTML = "<span class='text-slate-400 animate-pulse'>Running full system analysis across users, application funnel, slot capacity, appeals, waitlist, documents, and backups...</span>";

        try {
            const response = await fetch('../actions/ai_system_report.php');
            const data = await response.json();

            icon.classList.remove('animate-spin');

            if (data.success) {
                renderAIReportPayload(data);
                icon.innerText = "✅";
                text.innerText = "Report Saved";
            } else {
                reportText.innerText = "⚠️ Error: " + data.error;
                icon.innerText = "❌";
                text.innerText = "Analysis Failed";
            }
        } catch (error) {
            icon.classList.remove('animate-spin');
            reportText.innerText = "⚠️ Network error occurred while contacting the AI.";
            icon.innerText = "❌";
        }

        // Reset button
        setTimeout(() => {
            btn.classList.remove('opacity-75', 'cursor-wait');
            icon.innerText = "🪄";
            text.innerText = "Refresh Report";
        }, 4000);
    }
    </script>
</main>

<?php include '../includes/footer.php'; ?>