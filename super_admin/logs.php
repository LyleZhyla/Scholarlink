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

// 🔐 4. AUDIT LOG GATE (password re-check before viewing)
require_once '../includes/audit_gate.php';
requireAuditUnlock();

include '../includes/db_connect.php';
include '../includes/header.php';
include '../includes/super_sidebar.php';

// --- SERVER-SIDE FILTERS & PAGINATION (unlocks full audit history, not just latest 500) ---
foreach (['q', 'role', 'user', 'action', 'month', 'date', 'date_from', 'date_to', 'time_start', 'time_end', 'per', 'page'] as $k) {
    if (isset($_GET[$k]) && !is_string($_GET[$k])) unset($_GET[$k]);
}
$filter_q          = trim((string) ($_GET['q'] ?? ''));
$filter_role       = isset(AUDIT_ROLE_LABELS[$_GET['role'] ?? '']) ? $_GET['role'] : '';
$filter_user       = trim((string) ($_GET['user'] ?? ''));
$filter_action     = trim((string) ($_GET['action'] ?? ''));
$filter_month      = preg_match('/^\d{4}-\d{2}$/', (string) ($_GET['month'] ?? '')) ? $_GET['month'] : '';
$filter_date       = preg_match('/^\d{4}-\d{2}-\d{2}$/', (string) ($_GET['date'] ?? '')) ? $_GET['date'] : '';
$filter_date_from  = preg_match('/^\d{4}-\d{2}-\d{2}$/', (string) ($_GET['date_from'] ?? '')) ? $_GET['date_from'] : '';
$filter_date_to    = preg_match('/^\d{4}-\d{2}-\d{2}$/', (string) ($_GET['date_to'] ?? '')) ? $_GET['date_to'] : '';
$filter_time_start = preg_match('/^\d{2}:\d{2}$/', (string) ($_GET['time_start'] ?? '')) ? $_GET['time_start'] : '';
$filter_time_end   = preg_match('/^\d{2}:\d{2}$/', (string) ($_GET['time_end'] ?? '')) ? $_GET['time_end'] : '';

$per_raw = (string) ($_GET['per'] ?? '10');
$per_choices = ['5', '10', '20', 'all'];
if (!in_array($per_raw, $per_choices, true)) $per_raw = '10';
$page = max(1, (int) ($_GET['page'] ?? 1));

$where = ['1=1'];
$params = [];
if ($filter_role === 'System') {
    $where[] = 'u.UserID IS NULL';
} elseif ($filter_role !== '') {
    $where[] = 'u.Role = :role';
    $params['role'] = $filter_role;
}
if ($filter_user !== '') {
    if (stripos('system / unknown', $filter_user) !== false) {
        $where[] = "(u.UserID IS NULL OR CONCAT(u.FirstName, ' ', u.LastName) LIKE :user_name)";
    } else {
        $where[] = "CONCAT(u.FirstName, ' ', u.LastName) LIKE :user_name";
    }
    $params['user_name'] = '%' . $filter_user . '%';
}
if ($filter_action !== '') {
    $where[] = 'l.ActionPerformed LIKE :action_txt';
    $params['action_txt'] = '%' . $filter_action . '%';
}
if ($filter_q !== '') {
    $where[] = "(l.Description LIKE :q_txt OR l.ActionPerformed LIKE :q_txt OR l.IPAddress LIKE :q_txt OR CONCAT(COALESCE(u.FirstName,''), ' ', COALESCE(u.LastName,'')) LIKE :q_txt)";
    $params['q_txt'] = '%' . $filter_q . '%';
}
if ($filter_month !== '') {
    $where[] = "DATE_FORMAT(l.ActionDate, '%Y-%m') = :month";
    $params['month'] = $filter_month;
}
if ($filter_date !== '') {
    $where[] = 'DATE(l.ActionDate) = :date';
    $params['date'] = $filter_date;
}
if ($filter_date_from !== '') {
    $where[] = 'DATE(l.ActionDate) >= :date_from';
    $params['date_from'] = $filter_date_from;
}
if ($filter_date_to !== '') {
    $where[] = 'DATE(l.ActionDate) <= :date_to';
    $params['date_to'] = $filter_date_to;
}
if ($filter_time_start !== '') {
    $where[] = "TIME_FORMAT(l.ActionDate, '%H:%i') >= :time_start";
    $params['time_start'] = $filter_time_start;
}
if ($filter_time_end !== '') {
    $where[] = "TIME_FORMAT(l.ActionDate, '%H:%i') <= :time_end";
    $params['time_end'] = $filter_time_end;
}
$where_sql = implode(' AND ', $where);

try {
    $count_stmt = $pdo->prepare("SELECT COUNT(*) FROM audit_log l LEFT JOIN users u ON l.UserID = u.UserID WHERE $where_sql");
    $count_stmt->execute($params);
    $total_logs = (int) $count_stmt->fetchColumn();

    $per_int = $per_raw === 'all' ? max(1, $total_logs) : (int) $per_raw;
    $total_pages = max(1, (int) ceil($total_logs / $per_int));
    if ($page > $total_pages) $page = $total_pages;
    $offset = ($page - 1) * $per_int;

    $limit_sql = $per_raw === 'all' ? '' : " LIMIT $per_int OFFSET $offset";
    $stmt = $pdo->prepare("
        SELECT l.*, u.FirstName, u.LastName, u.Role
        FROM audit_log l
        LEFT JOIN users u ON l.UserID = u.UserID
        WHERE $where_sql
        ORDER BY l.ActionDate DESC, l.AuditID DESC
        $limit_sql
    ");
    $stmt->execute($params);
    $logs = $stmt->fetchAll();

    $users_stmt = $pdo->query("SELECT UserID, FirstName, LastName FROM users ORDER BY FirstName ASC");
    $all_users = $users_stmt->fetchAll();

    $actions_stmt = $pdo->query("SELECT DISTINCT ActionPerformed FROM audit_log");
    $db_actions = $actions_stmt->fetchAll(PDO::FETCH_COLUMN);
    $expected_actions = [
        'Account Created', 'Password Reset', 'User Active', 'User Archived',
        'Security Update', 'System Reset', 'Auto Logout', 'Application Submitted',
        'Document Verified', 'Document Rejected', 'Application Scored',
        'Application Approved', 'Application Rejected',
    ];
    $all_actions = array_unique(array_merge($expected_actions, $db_actions));
    sort($all_actions);

    // Full-table counts by user role
    $role_counts = [];
    $rc_stmt = $pdo->query("SELECT COALESCE(u.Role, 'System') AS RoleKey, COUNT(*) AS Cnt FROM audit_log l LEFT JOIN users u ON l.UserID = u.UserID GROUP BY RoleKey");
    foreach ($rc_stmt->fetchAll(PDO::FETCH_ASSOC) as $rc) {
        $k = isset(AUDIT_ROLE_LABELS[$rc['RoleKey']]) ? $rc['RoleKey'] : 'System';
        $role_counts[$k] = ($role_counts[$k] ?? 0) + (int) $rc['Cnt'];
    }
} catch (PDOException $e) {
    die("Database Error: " . htmlspecialchars($e->getMessage()));
}

$active_filters = array_filter([
    'q'          => $filter_q,
    'role'       => $filter_role,
    'user'       => $filter_user,
    'action'     => $filter_action,
    'month'      => $filter_month,
    'date'       => $filter_date,
    'date_from'  => $filter_date_from,
    'date_to'    => $filter_date_to,
    'time_start' => $filter_time_start,
    'time_end'   => $filter_time_end,
], fn($v) => $v !== '');
$export_query = http_build_query($active_filters);
$export_href = 'export_logs_pdf.php' . ($export_query ? '?' . $export_query : '');

$page_url = function (array $overrides) use ($active_filters, $per_raw, $page): string {
    $q = array_merge($active_filters, ['per' => $per_raw, 'page' => $page], $overrides);
    $q = array_filter($q, fn($v) => $v !== '' && $v !== null);
    return '?' . http_build_query($q);
};
$showing_start = $total_logs > 0 ? ($offset + 1) : 0;
$showing_end = $total_logs > 0 ? min($offset + count($logs), $total_logs) : 0;
?>

<main class="flex-1 p-5 lg:p-10 lg:ml-72 bg-slate-50/50 min-h-screen transition-all duration-300">

    <header class="flex flex-col sm:flex-row sm:justify-between sm:items-end gap-4 mb-8">
        <div>
            <h2 class="text-3xl lg:text-4xl font-black text-slate-900 tracking-tight">Audit Logs</h2>
            <p class="text-slate-500 text-sm lg:text-base font-medium mt-1">Server-paged full audit trail covering all recorded administrative and system actions.</p>
        </div>

        <div class="flex flex-wrap items-center gap-3">
            <span class="text-[12px] font-black text-slate-400 uppercase tracking-widest hidden sm:inline">
                🔓 Unlocked until <?= date('h:i A', $_SESSION['audit_unlocked_until']) ?>
            </span>
            <a href="audit_unlock.php?action=lock" class="bg-white text-slate-600 border border-slate-200 px-5 py-2.5 rounded-xl text-[13px] font-black uppercase tracking-widest hover:bg-red-600 hover:text-white hover:border-red-600 transition-all shadow-sm flex items-center gap-2">
                🔒 Lock
            </a>
            <a href="<?= htmlspecialchars($export_href) ?>" target="_blank" class="bg-white text-slate-600 border border-slate-200 px-5 py-2.5 rounded-xl text-[13px] font-black uppercase tracking-widest hover:bg-slate-900 hover:text-white hover:border-slate-900 transition-all shadow-sm flex items-center gap-2 group">
                <span class="opacity-50 group-hover:opacity-100 transition-opacity">📄</span> Generate PDF Report
            </a>
        </div>
    </header>

    <?php if (isset($_SESSION['success'])): ?>
        <div class="bg-green-50 text-green-700 p-4 rounded-2xl mb-6 font-bold border border-green-200 text-sm flex items-center gap-3 shadow-sm">
            <span class="text-lg">✅</span> <?= flashHtml($_SESSION['success']); unset($_SESSION['success']); ?>
        </div>
    <?php endif; ?>
    <?php if (isset($_SESSION['error'])): ?>
        <div class="bg-red-50 text-red-600 p-4 rounded-2xl mb-6 font-bold border border-red-100 text-sm flex items-center gap-3 shadow-sm">
            <span class="text-lg">⚠️</span> <?= flashHtml($_SESSION['error']); unset($_SESSION['error']); ?>
        </div>
    <?php endif; ?>

    <form method="GET" id="logsFilterForm" class="bg-white p-5 lg:p-6 rounded-[1.75rem] border border-slate-200 shadow-sm mb-6">
        <input type="hidden" name="per" value="<?= htmlspecialchars($per_raw) ?>">
        <div class="flex flex-col gap-4">
            <div class="grid grid-cols-1 md:grid-cols-2 lg:grid-cols-4 gap-3">
                <div class="md:col-span-2">
                    <label class="block text-[11px] font-black text-slate-500 uppercase tracking-widest mb-1.5">Keyword / Description / IP</label>
                    <input type="search" name="q" value="<?= htmlspecialchars($filter_q) ?>" placeholder="Search details, scholarship, student, or IP address..." autocomplete="off" class="w-full h-11 bg-slate-50 border border-slate-200 px-3.5 rounded-xl font-semibold text-sm text-slate-700 outline-none focus:border-blue-500">
                </div>
                <div>
                    <label class="block text-[11px] font-black text-slate-500 uppercase tracking-widest mb-1.5">User Type</label>
                    <select name="role" onchange="this.form.submit()" class="w-full h-11 bg-slate-50 border border-slate-200 px-3 rounded-xl font-bold text-sm text-slate-700 outline-none focus:border-blue-500 cursor-pointer">
                        <option value="">All user types</option>
                        <?php foreach (AUDIT_ROLE_LABELS as $role_key => $role_label): ?>
                            <option value="<?= htmlspecialchars($role_key) ?>" <?= $filter_role === $role_key ? 'selected' : '' ?>>
                                <?= htmlspecialchars($role_label) ?> (<?= (int) ($role_counts[$role_key] ?? 0) ?>)
                            </option>
                        <?php endforeach; ?>
                    </select>
                </div>
                <div>
                    <label class="block text-[11px] font-black text-slate-500 uppercase tracking-widest mb-1.5">Action</label>
                    <input type="text" name="action" value="<?= htmlspecialchars($filter_action) ?>" list="actionsList" placeholder="Search action..." autocomplete="off" class="w-full h-11 bg-slate-50 border border-slate-200 px-3.5 rounded-xl font-semibold text-sm text-slate-700 outline-none focus:border-blue-500">
                    <datalist id="actionsList">
                        <?php foreach ($all_actions as $act): ?>
                            <option value="<?= htmlspecialchars($act) ?>"></option>
                        <?php endforeach; ?>
                    </datalist>
                </div>
            </div>

            <div class="grid grid-cols-1 sm:grid-cols-2 lg:grid-cols-5 gap-3">
                <div>
                    <label class="block text-[11px] font-black text-slate-500 uppercase tracking-widest mb-1.5">User</label>
                    <input type="text" name="user" value="<?= htmlspecialchars($filter_user) ?>" list="usersList" placeholder="Search user..." autocomplete="off" class="w-full h-11 bg-slate-50 border border-slate-200 px-3.5 rounded-xl font-semibold text-sm text-slate-700 outline-none focus:border-blue-500">
                    <datalist id="usersList">
                        <?php foreach ($all_users as $u): ?>
                            <option value="<?= htmlspecialchars($u['FirstName'] . ' ' . $u['LastName']) ?>"></option>
                        <?php endforeach; ?>
                        <option value="System / Unknown"></option>
                    </datalist>
                </div>
                <div>
                    <label class="block text-[11px] font-black text-slate-500 uppercase tracking-widest mb-1.5">From Date</label>
                    <input type="date" name="date_from" value="<?= htmlspecialchars($filter_date_from) ?>" class="w-full h-11 bg-slate-50 border border-slate-200 px-3 rounded-xl font-bold text-sm text-slate-700 outline-none focus:border-blue-500 cursor-pointer">
                </div>
                <div>
                    <label class="block text-[11px] font-black text-slate-500 uppercase tracking-widest mb-1.5">To Date</label>
                    <input type="date" name="date_to" value="<?= htmlspecialchars($filter_date_to) ?>" class="w-full h-11 bg-slate-50 border border-slate-200 px-3 rounded-xl font-bold text-sm text-slate-700 outline-none focus:border-blue-500 cursor-pointer">
                </div>
                <div>
                    <label class="block text-[11px] font-black text-slate-500 uppercase tracking-widest mb-1.5">Start Time</label>
                    <input type="time" name="time_start" value="<?= htmlspecialchars($filter_time_start) ?>" class="w-full h-11 bg-slate-50 border border-slate-200 px-3 rounded-xl font-bold text-sm text-slate-700 outline-none focus:border-blue-500 cursor-pointer">
                </div>
                <div>
                    <label class="block text-[11px] font-black text-slate-500 uppercase tracking-widest mb-1.5">End Time</label>
                    <input type="time" name="time_end" value="<?= htmlspecialchars($filter_time_end) ?>" class="w-full h-11 bg-slate-50 border border-slate-200 px-3 rounded-xl font-bold text-sm text-slate-700 outline-none focus:border-blue-500 cursor-pointer">
                </div>
            </div>

            <div class="flex flex-wrap items-center justify-between gap-3 pt-3 border-t border-slate-100">
                <div class="flex flex-wrap items-center gap-2">
                    <p class="text-xs font-bold text-slate-500 mr-2">
                        <?= number_format($total_logs) ?> matching log<?= $total_logs === 1 ? '' : 's' ?>
                    </p>
                    <?php
                        $today_str = date('Y-m-d');
                        $last7_str = date('Y-m-d', strtotime('-6 days'));
                        $last30_str = date('Y-m-d', strtotime('-29 days'));
                    ?>
                    <a href="<?= htmlspecialchars($page_url(['date_from' => $today_str, 'date_to' => $today_str, 'date' => '', 'month' => '', 'page' => 1])) ?>" class="px-3 py-1 rounded-lg bg-slate-100 hover:bg-blue-600 hover:text-white text-[11px] font-black text-slate-600 uppercase tracking-wider transition-all">Today</a>
                    <a href="<?= htmlspecialchars($page_url(['date_from' => $last7_str, 'date_to' => $today_str, 'date' => '', 'month' => '', 'page' => 1])) ?>" class="px-3 py-1 rounded-lg bg-slate-100 hover:bg-blue-600 hover:text-white text-[11px] font-black text-slate-600 uppercase tracking-wider transition-all">Last 7 Days</a>
                    <a href="<?= htmlspecialchars($page_url(['date_from' => $last30_str, 'date_to' => $today_str, 'date' => '', 'month' => '', 'page' => 1])) ?>" class="px-3 py-1 rounded-lg bg-slate-100 hover:bg-blue-600 hover:text-white text-[11px] font-black text-slate-600 uppercase tracking-wider transition-all">Last 30 Days</a>
                </div>
                <div class="flex items-center gap-2">
                    <a href="logs.php" class="bg-slate-100 hover:bg-slate-200 text-slate-700 px-5 py-2.5 rounded-xl font-black text-xs uppercase tracking-widest transition-all">Reset</a>
                    <button type="submit" class="bg-slate-900 hover:bg-blue-600 text-white px-6 py-2.5 rounded-xl font-black text-xs uppercase tracking-widest transition-all shadow-sm">Apply Filters</button>
                </div>
            </div>
        </div>
    </form>

    <div class="flex flex-wrap items-center justify-between gap-3 mb-4" id="logContainer">
        <div class="flex items-center gap-3">
            <a href="privacy_lifecycle.php" class="bg-blue-600 text-white px-4 py-2 rounded-xl text-[11px] font-black uppercase tracking-widest hover:bg-blue-700 transition-all shadow-sm">Retention &amp; Disposal</a>
            <span class="hidden sm:inline-flex items-center gap-2 text-[10px] font-black text-slate-400 uppercase tracking-widest">
                Protected Audit Records <span class="w-1.5 h-1.5 rounded-full bg-red-500 animate-pulse"></span>
            </span>
        </div>
        <form method="GET" class="flex items-center gap-2 bg-white px-3.5 py-2 rounded-xl border border-slate-200 shadow-sm shrink-0">
            <?php foreach ($active_filters as $fk => $fv): ?>
                <input type="hidden" name="<?= htmlspecialchars($fk) ?>" value="<?= htmlspecialchars($fv) ?>">
            <?php endforeach; ?>
            <span class="text-[11px] font-black text-slate-500 uppercase tracking-widest">Show:</span>
            <select name="per" onchange="this.form.submit()" class="bg-slate-50 border border-slate-200 text-slate-900 text-sm font-bold rounded-lg px-2.5 py-1 outline-none cursor-pointer">
                <option value="5" <?= $per_raw === '5' ? 'selected' : '' ?>>5</option>
                <option value="10" <?= $per_raw === '10' ? 'selected' : '' ?>>10</option>
                <option value="20" <?= $per_raw === '20' ? 'selected' : '' ?>>20</option>
                <option value="all" <?= $per_raw === 'all' ? 'selected' : '' ?>>All</option>
            </select>
        </form>
    </div>

    <div id="logsGrid" class="flex flex-col gap-2">
        <?php foreach ($logs as $log):
            $user_fullname = $log['FirstName'] ? $log['FirstName'] . ' ' . $log['LastName'] : 'System / Unknown';
        ?>
        <div class="log-card bg-white rounded-2xl border border-slate-200 shadow-sm hover:border-blue-300 transition-all flex flex-col lg:flex-row items-start lg:items-center justify-between px-4 py-3 relative overflow-hidden">
            <div class="absolute top-0 left-0 w-1 h-full bg-blue-500"></div>
            <div class="flex gap-4 items-center flex-1 min-w-0 pl-2.5 w-full lg:w-auto">
                <div class="shrink-0 w-28 border-r border-slate-100 pr-3 hidden sm:block">
                    <p class="text-[11px] font-black text-slate-900 uppercase tracking-wider"><?= date('M d, Y', strtotime($log['ActionDate'])) ?></p>
                    <p class="text-[10px] font-bold text-slate-500 font-mono mt-0.5"><?= date('h:i:s A', strtotime($log['ActionDate'])) ?></p>
                </div>
                <div class="flex-1 min-w-0 flex flex-col sm:flex-row sm:items-center gap-1.5 sm:gap-3">
                    <span class="bg-blue-50 text-blue-700 px-2 py-0.5 rounded-md font-black text-[9px] uppercase tracking-widest border border-blue-100 shrink-0 w-fit">
                        <?= htmlspecialchars($log['ActionPerformed']) ?>
                    </span>
                    <p class="text-sm font-bold text-slate-800 truncate" title="<?= htmlspecialchars($log['Description']) ?>">
                        <?= htmlspecialchars($log['Description']) ?>
                    </p>
                </div>
            </div>
            <div class="flex items-center justify-between w-full lg:w-auto shrink-0 mt-2 lg:mt-0 border-t lg:border-t-0 lg:border-l border-slate-100 pt-2 lg:pt-0 lg:pl-4 pl-2.5">
                <div class="text-left lg:text-right lg:w-44">
                    <p class="text-xs font-black text-slate-900 truncate"><?= htmlspecialchars($user_fullname) ?></p>
                    <p class="text-[9px] font-black text-slate-400 uppercase tracking-widest">
                        <?= htmlspecialchars(AUDIT_ROLE_LABELS[$log['Role'] ?? ''] ?? 'System / Not signed in') ?>
                    </p>
                </div>
            </div>
        </div>
        <?php endforeach; ?>

        <?php if (empty($logs)): ?>
            <div class="p-16 text-center bg-white rounded-[2rem] border border-slate-200">
                <div class="text-4xl mb-3 opacity-40">📜</div>
                <p class="text-slate-500 font-bold text-sm">No activity logs found matching your filters.</p>
            </div>
        <?php endif; ?>
    </div>

    <?php if ($total_logs > 0): ?>
    <div class="flex flex-col items-center justify-center mt-6 gap-2.5 bg-white border border-slate-200 rounded-2xl px-5 py-4 shadow-sm mb-6 text-center">
        <?php if ($total_pages > 1): ?>
        <nav class="flex flex-wrap items-center justify-center gap-1.5" aria-label="Audit log pages">
            <a href="<?= $page > 1 ? htmlspecialchars($page_url(['page' => $page - 1])) : '#' ?>"
               class="w-9 h-9 rounded-xl font-black text-xs flex items-center justify-center transition-all <?= $page <= 1 ? 'bg-slate-100 text-slate-400 pointer-events-none' : 'bg-white border border-slate-200 text-slate-700 hover:bg-slate-100' ?>">&larr;</a>
            <?php for ($i = 1; $i <= $total_pages; $i++):
                if ($i === 1 || $i === $total_pages || abs($i - $page) <= 1): ?>
                <a href="<?= htmlspecialchars($page_url(['page' => $i])) ?>"
                   class="w-9 h-9 rounded-xl font-black text-xs flex items-center justify-center transition-all <?= $i === $page ? 'bg-blue-600 text-white shadow-sm' : 'bg-white border border-slate-200 text-slate-700 hover:bg-slate-100' ?>"><?= $i ?></a>
                <?php elseif (abs($i - $page) === 2): ?>
                <span class="w-7 h-9 flex items-center justify-center text-slate-400 font-bold">…</span>
                <?php endif;
            endfor; ?>
            <a href="<?= $page < $total_pages ? htmlspecialchars($page_url(['page' => $page + 1])) : '#' ?>"
               class="w-9 h-9 rounded-xl font-black text-xs flex items-center justify-center transition-all <?= $page >= $total_pages ? 'bg-slate-100 text-slate-400 pointer-events-none' : 'bg-white border border-slate-200 text-slate-700 hover:bg-slate-100' ?>">&rarr;</a>
        </nav>
        <?php endif; ?>
        <div class="text-[11px] font-black text-slate-500 uppercase tracking-widest">
            Showing <?= number_format($showing_start) ?>–<?= number_format($showing_end) ?> of <?= number_format($total_logs) ?> logs
        </div>
    </div>
    <?php endif; ?>
</main>

<?php include '../includes/footer.php'; ?>
