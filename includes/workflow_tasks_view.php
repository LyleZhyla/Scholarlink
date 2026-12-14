<?php
require_once __DIR__ . '/approval_workflow.php';
require_once __DIR__ . '/colleges.php';

// Initialize workflow progress ONLY for active applications missing progress rows (no N+1)
if (workflowTablesReady($pdo)) {
    $missing = $pdo->query("
        SELECT a.ApplicationID
        FROM application a
        LEFT JOIN application_workflow_progress p ON p.ApplicationID = a.ApplicationID
        WHERE a.Status NOT IN ('Draft','Withdrawn','Rejected','Disqualified')
          AND p.ApplicationID IS NULL
    ")->fetchAll(PDO::FETCH_COLUMN);
    foreach ($missing as $applicationId) {
        initializeApplicationWorkflow($pdo, (int) $applicationId);
    }
}

foreach (['q', 'stage', 'sch', 'program', 'per', 'page'] as $k) {
    if (isset($_GET[$k]) && !is_string($_GET[$k])) unset($_GET[$k]);
}
$scopeId   = (int) ($_GET['scholarship_id'] ?? 0);
$f_q       = trim((string) ($_GET['q'] ?? ''));
$f_stage   = trim((string) ($_GET['stage'] ?? ''));
$f_sch     = $scopeId ?: (int) ($_GET['sch'] ?? 0);
$f_program = normalizeCollegeProgramFilter($pdo, (string) ($_GET['program'] ?? ''));
$per_raw = (string) ($_GET['per'] ?? '10');
if (!in_array($per_raw, ['5', '10', '20', 'all'], true)) $per_raw = '10';
$page    = max(1, (int) ($_GET['page'] ?? 1));

// Role-scoped base WHERE
$base_where = [
    "p.Status = 'In Progress'",
    "a.Status NOT IN ('Draft','Withdrawn','Rejected','Disqualified','Waitlisted','Waitlist Offered','Slot Vacated')",
];
$base_params = [];
if (($_SESSION['role'] ?? '') !== 'Super_Admin') {
    $base_where[] = 'p.AssignedRole = ?';
    $base_params[] = $_SESSION['role'];
}
if (($_SESSION['role'] ?? '') === 'External_Admin') {
    $base_where[] = 's.CreatedBy = ?';
    $base_params[] = (int) $_SESSION['user_id'];
}
if ($scopeId) {
    $base_where[] = 'a.ScholarshipID = ?';
    $base_params[] = $scopeId;
}
$base_from = "
    FROM application_workflow_progress p
    JOIN application a ON a.ApplicationID = p.ApplicationID
    JOIN scholarship s ON s.ScholarshipID = a.ScholarshipID
    JOIN users u ON u.UserID = a.UserID
";
$base_where_sql = implode(' AND ', $base_where);

// Dropdown options from role-scoped active queue (fast GROUP BY)
$stage_stmt = $pdo->prepare("SELECT p.StageName, COUNT(*) AS Cnt $base_from WHERE $base_where_sql GROUP BY p.StageName ORDER BY p.StageName");
$stage_stmt->execute($base_params);
$stage_options = [];
$total_queue = 0;
foreach ($stage_stmt->fetchAll(PDO::FETCH_ASSOC) as $r) {
    $stage_options[(string) $r['StageName']] = (int) $r['Cnt'];
    $total_queue += (int) $r['Cnt'];
}

$sch_stmt = $pdo->prepare("SELECT DISTINCT s.ScholarshipID, s.Name $base_from WHERE $base_where_sql ORDER BY s.Name");
$sch_stmt->execute($base_params);
$scholarship_options = [];
foreach ($sch_stmt->fetchAll(PDO::FETCH_ASSOC) as $r) {
    $scholarship_options[(int) $r['ScholarshipID']] = (string) $r['Name'];
}

// Apply user filters
$where = $base_where;
$params = $base_params;
if ($f_stage !== '') {
    $where[] = 'p.StageName = ?';
    $params[] = $f_stage;
}
if ($f_sch > 0 && !$scopeId) {
    $where[] = 'a.ScholarshipID = ?';
    $params[] = $f_sch;
}
if ($f_program !== '') {
    appendCollegeProgramSqlFilter($pdo, $f_program, 'u.ProgramID', 'u.Major', $where, $params, false);
}
if ($f_q !== '') {
    $where[] = "(CONCAT(u.FirstName, ' ', u.LastName) LIKE ? OR u.StudentID_Num LIKE ? OR u.Major LIKE ? OR s.Name LIKE ? OR p.StageName LIKE ? OR CAST(a.ApplicationID AS CHAR) LIKE ?)";
    $like = '%' . $f_q . '%';
    array_push($params, $like, $like, $like, $like, $like, $like);
}
$where_sql = implode(' AND ', $where);

$cnt_stmt = $pdo->prepare("SELECT COUNT(*) $base_from WHERE $where_sql");
$cnt_stmt->execute($params);
$total_matching = (int) $cnt_stmt->fetchColumn();

$per_int = $per_raw === 'all' ? max(1, $total_matching) : (int) $per_raw;
$total_pages = max(1, (int) ceil($total_matching / $per_int));
if ($page > $total_pages) $page = $total_pages;
$offset = ($page - 1) * $per_int;
$limit_sql = $per_raw === 'all' ? '' : " LIMIT $per_int OFFSET $offset";

$stmt = $pdo->prepare("
    SELECT p.ProgressID, p.ApplicationID, p.StageName, p.Instructions, p.CompletionAction, p.StartedAt,
           a.Status AS ApplicationStatus, a.ScholarshipID, a.DateSubmitted,
           s.Name AS ScholarshipName,
           u.FirstName, u.LastName, u.StudentID_Num, u.Major
    $base_from
    WHERE $where_sql
    ORDER BY p.StartedAt ASC, a.DateSubmitted ASC
    $limit_sql
");
$stmt->execute($params);
$workflowTasks = $stmt->fetchAll(PDO::FETCH_ASSOC);

$payload = [];
$page_ids = [];
foreach ($workflowTasks as $task) {
    $pid = (int) $task['ProgressID'];
    $page_ids[] = $pid;
    $payload[$pid] = [
        'id'                => $pid,
        'applicationId'     => (int) $task['ApplicationID'],
        'stageName'         => (string) $task['StageName'],
        'applicationStatus' => (string) $task['ApplicationStatus'],
        'studentName'       => trim(($task['FirstName'] ?? '') . ' ' . ($task['LastName'] ?? '')),
        'studentId'         => (string) ($task['StudentID_Num'] ?? ''),
        'major'             => (string) ($task['Major'] ?? ''),
        'scholarshipName'   => (string) ($task['ScholarshipName'] ?? ''),
        'instructions'      => (string) ($task['Instructions'] ?? ''),
        'startedDisplay'    => !empty($task['StartedAt']) ? date('M d, Y g:i A', strtotime((string) $task['StartedAt'])) : '',
        'completionAction'  => WORKFLOW_COMPLETION_ACTIONS[$task['CompletionAction'] ?? 'none'] ?? 'Advance to next stage',
    ];
}

$active_filters = array_filter([
    'scholarship_id' => $scopeId ?: '',
    'q'              => $f_q,
    'stage'          => $f_stage,
    'sch'            => (!$scopeId && $f_sch) ? $f_sch : '',
    'program'        => $f_program,
], fn($v) => $v !== '');
$wf_page_url = function (array $overrides) use ($active_filters, $per_raw, $page): string {
    $q = array_merge($active_filters, ['per' => $per_raw, 'page' => $page], $overrides);
    $q = array_filter($q, fn($v) => $v !== '' && $v !== null);
    return '?' . http_build_query($q);
};
$showing_start = $total_matching > 0 ? ($offset + 1) : 0;
$showing_end   = $total_matching > 0 ? min($offset + count($workflowTasks), $total_matching) : 0;
$reset_href    = $scopeId ? ('?scholarship_id=' . $scopeId) : strtok($_SERVER['REQUEST_URI'], '?');
?>
<main class="flex-1 p-5 lg:p-10 lg:ml-72 bg-slate-50/50 min-h-screen transition-all duration-300">
    <div class="max-w-7xl mx-auto">
        <header class="mb-6 flex flex-col md:flex-row md:items-end justify-between gap-4">
            <div>
                <p class="text-[11px] font-black uppercase tracking-[.18em] text-blue-600">Configured review queue</p>
                <h1 class="text-3xl lg:text-4xl font-black text-slate-900 mt-1">Workflow Tasks</h1>
                <p class="text-slate-500 font-medium mt-1">Only the active stage assigned to your role appears here. Click any task to open the review modal.</p>
            </div>
            <?php if ($total_queue > 0): ?>
            <form method="GET" class="flex items-center gap-2 bg-white px-3.5 py-2 rounded-xl border border-slate-200 shadow-sm shrink-0">
                <?php foreach ($active_filters as $fk => $fv): ?>
                    <input type="hidden" name="<?= htmlspecialchars($fk) ?>" value="<?= htmlspecialchars((string) $fv) ?>">
                <?php endforeach; ?>
                <span class="text-[11px] font-black text-slate-500 uppercase tracking-widest">Show:</span>
                <select name="per" onchange="this.form.submit()" class="bg-slate-50 border border-slate-200 text-slate-900 text-sm font-bold rounded-lg px-2.5 py-1 outline-none cursor-pointer">
                    <option value="5" <?= $per_raw === '5' ? 'selected' : '' ?>>5</option>
                    <option value="10" <?= $per_raw === '10' ? 'selected' : '' ?>>10</option>
                    <option value="20" <?= $per_raw === '20' ? 'selected' : '' ?>>20</option>
                    <option value="all" <?= $per_raw === 'all' ? 'selected' : '' ?>>All</option>
                </select>
            </form>
            <?php endif; ?>
        </header>

        <?php if (isset($_SESSION['success'])): ?>
            <div class="mb-5 p-4 rounded-2xl bg-green-50 border border-green-200 text-green-800 font-bold text-sm flex items-center gap-2">
                ✅ <?= flashHtml($_SESSION['success']); unset($_SESSION['success']); ?>
            </div>
        <?php endif; ?>
        <?php if (isset($_SESSION['error'])): ?>
            <div class="mb-5 p-4 rounded-2xl bg-red-50 border border-red-200 text-red-800 font-bold text-sm flex items-center gap-2">
                ⚠️ <?= flashHtml($_SESSION['error']); unset($_SESSION['error']); ?>
            </div>
        <?php endif; ?>

        <?php if ($total_queue === 0): ?>
            <div class="bg-white border border-slate-200 rounded-[2rem] p-12 text-center shadow-sm">
                <div class="text-4xl mb-3">✅</div>
                <h2 class="text-lg font-black text-slate-900">No active tasks assigned</h2>
                <p class="text-sm text-slate-500 mt-2">New tasks will appear when the preceding stage is completed.</p>
            </div>
        <?php else: ?>
        <form method="GET" class="bg-white border border-slate-200 rounded-[1.5rem] p-4 lg:p-5 shadow-sm mb-5 grid grid-cols-1 md:grid-cols-12 gap-3 items-center">
            <?php if ($scopeId): ?><input type="hidden" name="scholarship_id" value="<?= $scopeId ?>"><?php endif; ?>
            <input type="hidden" name="per" value="<?= htmlspecialchars($per_raw) ?>">
            <div class="md:col-span-3">
                <input type="search" name="q" value="<?= htmlspecialchars($f_q) ?>" placeholder="Search student name, ID, course, or stage..." class="w-full h-11 bg-slate-50 border border-slate-200 rounded-xl px-4 text-sm font-semibold text-slate-800 outline-none focus:border-blue-500">
            </div>
            <div class="md:col-span-2">
                <select name="stage" onchange="this.form.submit()" class="w-full h-11 bg-slate-50 border border-slate-200 rounded-xl px-3.5 text-sm font-bold text-slate-800 outline-none focus:border-blue-500 cursor-pointer">
                    <option value="">All Stages (<?= count($stage_options) ?>)</option>
                    <?php foreach ($stage_options as $st => $cnt): ?>
                        <option value="<?= htmlspecialchars($st) ?>" <?= $f_stage === $st ? 'selected' : '' ?>><?= htmlspecialchars($st) ?> (<?= (int) $cnt ?>)</option>
                    <?php endforeach; ?>
                </select>
            </div>
            <div class="md:col-span-2">
                <select name="sch" onchange="this.form.submit()" <?= $scopeId ? 'disabled' : '' ?> class="w-full h-11 bg-slate-50 border border-slate-200 rounded-xl px-3.5 text-sm font-bold text-slate-800 outline-none focus:border-blue-500 cursor-pointer">
                    <option value="">All Scholarships (<?= count($scholarship_options) ?>)</option>
                    <?php foreach ($scholarship_options as $sid => $sname): ?>
                        <option value="<?= (int) $sid ?>" <?= $f_sch === (int) $sid ? 'selected' : '' ?>><?= htmlspecialchars($sname) ?></option>
                    <?php endforeach; ?>
                </select>
            </div>
            <div class="md:col-span-3">
                <select name="program" onchange="this.form.submit()" aria-label="Filter by College or Program" class="w-full h-11 bg-slate-50 border border-slate-200 rounded-xl px-3.5 text-sm font-bold text-slate-800 outline-none focus:border-blue-500 cursor-pointer">
                    <?= renderCollegeProgramOptions($pdo, $f_program, [], 'All Colleges & Programs') ?>
                </select>
            </div>
            <div class="md:col-span-2 flex gap-2">
                <button type="submit" class="flex-1 h-11 bg-slate-900 hover:bg-blue-600 text-white rounded-xl font-black text-xs uppercase tracking-widest transition-all">Filter</button>
                <a href="<?= htmlspecialchars($reset_href) ?>" class="h-11 px-3.5 bg-slate-100 hover:bg-slate-200 text-slate-700 rounded-xl font-black text-xs uppercase tracking-widest flex items-center justify-center transition-all">Reset</a>
            </div>
        </form>

        <?php if (empty($workflowTasks)): ?>
            <div class="bg-white border border-slate-200 rounded-[2rem] p-12 text-center shadow-sm">
                <div class="text-4xl mb-3">🔍</div>
                <h3 class="text-lg font-black text-slate-900">No workflow tasks match your filters</h3>
                <a href="<?= htmlspecialchars($reset_href) ?>" class="inline-block mt-4 bg-slate-900 hover:bg-blue-600 text-white px-6 py-2.5 rounded-xl font-black text-xs uppercase tracking-widest">Reset Filters</a>
            </div>
        <?php else: ?>
        <div class="bg-white border border-slate-200 rounded-[1.5rem] shadow-sm overflow-hidden">
            <div class="overflow-x-auto">
                <table class="no-datatable w-full text-sm min-w-[840px] border-collapse">
                    <thead>
                        <tr class="bg-slate-50 border-b border-slate-200 text-[10px] font-black text-slate-500 uppercase tracking-widest text-left">
                            <th class="px-4 py-3 whitespace-nowrap">Active Stage</th>
                            <th class="px-4 py-3 whitespace-nowrap">Student</th>
                            <th class="px-4 py-3 whitespace-nowrap">Scholarship / App #</th>
                            <th class="px-4 py-3 whitespace-nowrap">App Status</th>
                            <th class="px-4 py-3 whitespace-nowrap">Started</th>
                            <th class="px-4 py-3 whitespace-nowrap text-right">Action</th>
                        </tr>
                    </thead>
                    <tbody class="divide-y divide-slate-100">
                        <?php foreach ($workflowTasks as $task):
                            $pid = (int) $task['ProgressID'];
                            $startedTs = !empty($task['StartedAt']) ? (strtotime((string) $task['StartedAt']) ?: 0) : 0;
                        ?>
                        <tr class="hover:bg-blue-50/40 transition-colors cursor-pointer" onclick="openWfModal(<?= $pid ?>)">
                            <td class="px-4 py-3 whitespace-nowrap">
                                <span class="inline-flex px-2.5 py-0.5 rounded-full bg-blue-50 text-blue-700 border border-blue-200 text-[10px] font-black uppercase tracking-wider">
                                    <?= htmlspecialchars((string) $task['StageName']) ?>
                                </span>
                            </td>
                            <td class="px-4 py-3 whitespace-nowrap">
                                <span class="font-black text-slate-900"><?= htmlspecialchars($task['FirstName'] . ' ' . $task['LastName']) ?></span>
                                <?php if (!empty($task['StudentID_Num'])): ?>
                                    <span class="text-xs font-semibold text-slate-400 ml-1.5"><?= htmlspecialchars($task['StudentID_Num']) ?></span>
                                <?php endif; ?>
                            </td>
                            <td class="px-4 py-3 max-w-[260px]">
                                <div class="truncate font-bold text-slate-700" title="<?= htmlspecialchars((string) $task['ScholarshipName']) ?> (App #<?= (int) $task['ApplicationID'] ?>)">
                                    <?= htmlspecialchars((string) $task['ScholarshipName']) ?>
                                    <span class="text-xs font-semibold text-slate-400 ml-1">#<?= (int) $task['ApplicationID'] ?></span>
                                </div>
                            </td>
                            <td class="px-4 py-3 whitespace-nowrap">
                                <span class="px-2.5 py-0.5 rounded-full bg-slate-100 text-slate-700 text-[10px] font-black uppercase">
                                    <?= htmlspecialchars((string) $task['ApplicationStatus']) ?>
                                </span>
                            </td>
                            <td class="px-4 py-3 whitespace-nowrap text-xs font-bold text-slate-500">
                                <?= $startedTs ? date('M d, Y', $startedTs) : '—' ?>
                            </td>
                            <td class="px-4 py-3 whitespace-nowrap text-right">
                                <button type="button" onclick="event.stopPropagation(); openWfModal(<?= $pid ?>)" class="bg-slate-900 hover:bg-blue-600 text-white px-3.5 py-1.5 rounded-lg text-[11px] font-black uppercase tracking-wider transition-all">
                                    Complete
                                </button>
                            </td>
                        </tr>
                        <?php endforeach; ?>
                    </tbody>
                </table>
            </div>
        </div>

        <div class="flex flex-col items-center justify-center mt-6 gap-2.5 bg-white border border-slate-200 rounded-2xl px-5 py-4 shadow-sm text-center">
            <?php if ($total_pages > 1): ?>
            <nav class="flex flex-wrap items-center justify-center gap-1.5" aria-label="Workflow task pages">
                <a href="<?= $page > 1 ? htmlspecialchars($wf_page_url(['page' => $page - 1])) : '#' ?>"
                   class="w-9 h-9 rounded-xl font-black text-xs flex items-center justify-center <?= $page <= 1 ? 'bg-slate-100 text-slate-400 pointer-events-none' : 'bg-white border border-slate-200 text-slate-700 hover:bg-slate-100' ?>">&larr;</a>
                <?php for ($i = 1; $i <= $total_pages; $i++):
                    if ($i === 1 || $i === $total_pages || abs($i - $page) <= 1): ?>
                    <a href="<?= htmlspecialchars($wf_page_url(['page' => $i])) ?>"
                       class="w-9 h-9 rounded-xl font-black text-xs flex items-center justify-center <?= $i === $page ? 'bg-blue-600 text-white shadow-sm' : 'bg-white border border-slate-200 text-slate-700 hover:bg-slate-100' ?>"><?= $i ?></a>
                    <?php elseif (abs($i - $page) === 2): ?>
                    <span class="w-7 h-9 flex items-center justify-center text-slate-400 font-bold">…</span>
                    <?php endif;
                endfor; ?>
                <a href="<?= $page < $total_pages ? htmlspecialchars($wf_page_url(['page' => $page + 1])) : '#' ?>"
                   class="w-9 h-9 rounded-xl font-black text-xs flex items-center justify-center <?= $page >= $total_pages ? 'bg-slate-100 text-slate-400 pointer-events-none' : 'bg-white border border-slate-200 text-slate-700 hover:bg-slate-100' ?>">&rarr;</a>
            </nav>
            <?php endif; ?>
            <div class="text-[11px] font-black text-slate-500 uppercase tracking-widest">
                Showing <?= number_format($showing_start) ?>–<?= number_format($showing_end) ?> of <?= number_format($total_matching) ?> task<?= $total_matching === 1 ? '' : 's' ?>
            </div>
        </div>
        <?php endif; ?>
        <?php endif; ?>
    </div>
</main>

<!-- WORKFLOW TASK MODAL -->
<div id="wfTaskModal" class="hidden fixed inset-0 z-[100] bg-slate-900/60 backdrop-blur-sm flex items-center justify-center p-4" role="dialog" aria-modal="true" onclick="if (event.target === this) closeWfModal()">
    <div class="bg-white border border-slate-200 rounded-[1.75rem] shadow-2xl w-full max-w-2xl max-h-[90vh] flex flex-col overflow-hidden">
        <div class="px-6 py-5 border-b border-slate-200 flex items-start justify-between gap-4 bg-slate-50/70">
            <div class="min-w-0">
                <div class="flex flex-wrap items-center gap-2 mb-1.5">
                    <span id="wfModalStage" class="px-2.5 py-0.5 rounded-full bg-blue-50 text-blue-700 border border-blue-200 text-[10px] font-black uppercase tracking-wider"></span>
                    <span id="wfModalAppStatus" class="px-2.5 py-0.5 rounded-full bg-slate-100 text-slate-700 text-[10px] font-black uppercase"></span>
                    <span id="wfModalPos" class="text-[11px] font-black text-slate-400"></span>
                </div>
                <h3 id="wfModalTitle" class="text-xl font-black text-slate-900 truncate"></h3>
                <p id="wfModalSub" class="text-xs font-bold text-slate-500 mt-0.5 truncate"></p>
            </div>
            <div class="flex items-center gap-1.5 shrink-0">
                <button type="button" id="wfModalPrev" onclick="stepWfModal(-1)" class="w-9 h-9 rounded-xl bg-white border border-slate-200 text-slate-600 hover:bg-slate-100 font-black text-sm flex items-center justify-center">&larr;</button>
                <button type="button" id="wfModalNext" onclick="stepWfModal(1)" class="w-9 h-9 rounded-xl bg-white border border-slate-200 text-slate-600 hover:bg-slate-100 font-black text-sm flex items-center justify-center">&rarr;</button>
                <button type="button" onclick="closeWfModal()" aria-label="Close" class="w-9 h-9 rounded-xl bg-white border border-slate-200 text-slate-500 hover:bg-red-50 hover:text-red-600 font-black text-base flex items-center justify-center ml-1">&times;</button>
            </div>
        </div>
        <div class="p-6 overflow-y-auto space-y-4">
            <div id="wfModalInstructionsWrap" class="hidden bg-slate-50 border border-slate-200 rounded-xl p-4 text-sm text-slate-700">
                <p class="text-[11px] font-black uppercase tracking-widest text-slate-500 mb-1">Stage Instructions</p>
                <p id="wfModalInstructions" class="whitespace-pre-wrap"></p>
            </div>
            <p id="wfModalMeta" class="text-xs font-bold text-slate-500"></p>
            <form method="post" action="../actions/process_workflow.php" class="space-y-4 border-t border-slate-200 pt-4" onsubmit="return confirm('Complete this stage and move to the next configured step?');">
                <input type="hidden" name="action" value="complete">
                <input type="hidden" name="progress_id" id="wfFormId" value="">
                <div>
                    <label class="block text-[11px] font-black uppercase tracking-widest text-slate-500 mb-1.5">Reviewer Comments</label>
                    <textarea name="comments" id="wfFormComments" rows="3" maxlength="2000" class="w-full rounded-xl border border-slate-200 px-4 py-3 text-sm bg-white text-slate-800 outline-none focus:border-blue-500" placeholder="Record findings or decision notes"></textarea>
                </div>
                <div class="flex justify-end gap-2">
                    <button type="button" onclick="closeWfModal()" class="px-5 py-2.5 rounded-xl bg-slate-100 hover:bg-slate-200 text-slate-700 text-xs font-black uppercase tracking-widest">Cancel</button>
                    <button type="submit" class="px-6 py-2.5 rounded-xl bg-blue-600 hover:bg-blue-700 text-white text-xs font-black uppercase tracking-widest shadow-md">Complete Stage</button>
                </div>
            </form>
        </div>
    </div>
</div>

<script id="wfTasksJson" type="application/json"><?= json_encode($payload, JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT) ?></script>
<script>
const WF_DATA = JSON.parse(document.getElementById('wfTasksJson')?.textContent || '{}');
const WF_PAGE_IDS = <?= json_encode($page_ids) ?>;
let wfModalId = null;

function openWfModal(id) {
    const item = WF_DATA[id];
    if (!item) return;
    wfModalId = Number(id);
    document.getElementById('wfModalStage').textContent = item.stageName;
    document.getElementById('wfModalAppStatus').textContent = item.applicationStatus;
    document.getElementById('wfModalTitle').textContent = item.studentName + (item.studentId ? ` (${item.studentId})` : '');
    document.getElementById('wfModalSub').textContent = `${item.scholarshipName} · App #${item.applicationId}` + (item.major ? ` · ${item.major}` : '');

    const iWrap = document.getElementById('wfModalInstructionsWrap');
    if (item.instructions) {
        iWrap.classList.remove('hidden');
        document.getElementById('wfModalInstructions').textContent = item.instructions;
    } else {
        iWrap.classList.add('hidden');
    }
    document.getElementById('wfModalMeta').textContent = `On completion: ${item.completionAction}` + (item.startedDisplay ? ` · Started ${item.startedDisplay}` : '');
    document.getElementById('wfFormId').value = String(item.id);
    document.getElementById('wfFormComments').value = '';

    const idx = WF_PAGE_IDS.indexOf(wfModalId);
    const prev = document.getElementById('wfModalPrev'), next = document.getElementById('wfModalNext');
    document.getElementById('wfModalPos').textContent = (idx >= 0 && WF_PAGE_IDS.length > 1) ? `· ${idx + 1} / ${WF_PAGE_IDS.length}` : '';
    prev.disabled = idx <= 0; next.disabled = idx < 0 || idx >= WF_PAGE_IDS.length - 1;
    prev.classList.toggle('opacity-40', prev.disabled); next.classList.toggle('opacity-40', next.disabled);

    document.getElementById('wfTaskModal').classList.remove('hidden');
    document.body.style.overflow = 'hidden';
}
function stepWfModal(d) {
    const idx = WF_PAGE_IDS.indexOf(wfModalId);
    if (idx >= 0 && idx + d >= 0 && idx + d < WF_PAGE_IDS.length) openWfModal(WF_PAGE_IDS[idx + d]);
}
function closeWfModal() {
    document.getElementById('wfTaskModal')?.classList.add('hidden');
    document.body.style.overflow = '';
    wfModalId = null;
}
document.addEventListener('keydown', e => { if (wfModalId !== null && e.key === 'Escape') closeWfModal(); });
</script>
