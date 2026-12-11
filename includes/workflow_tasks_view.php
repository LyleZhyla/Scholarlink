<?php
require_once __DIR__ . '/approval_workflow.php';

// Initialize workflow progress ONLY for active applications that don't have progress rows yet (avoids N+1 on every page load)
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

$sql = "
    SELECT p.*, a.Status AS ApplicationStatus, a.TotalScore, a.ScholarshipID, a.DateSubmitted,
           s.Name AS ScholarshipName, s.CreatedBy,
           u.FirstName, u.LastName, u.StudentID_Num, u.Major
    FROM application_workflow_progress p
    JOIN application a ON a.ApplicationID = p.ApplicationID
    JOIN scholarship s ON s.ScholarshipID = a.ScholarshipID
    JOIN users u ON u.UserID = a.UserID
    WHERE p.Status = 'In Progress'
      AND a.Status NOT IN ('Draft','Withdrawn','Rejected','Disqualified','Waitlisted','Waitlist Offered','Slot Vacated')
";
$params = [];
if (($_SESSION['role'] ?? '') !== 'Super_Admin') {
    $sql .= ' AND p.AssignedRole = ?';
    $params[] = $_SESSION['role'];
}
if (($_SESSION['role'] ?? '') === 'External_Admin') {
    $sql .= ' AND s.CreatedBy = ?';
    $params[] = (int) $_SESSION['user_id'];
}
$scopeId = (int) ($_GET['scholarship_id'] ?? 0);
if ($scopeId) {
    $sql .= ' AND a.ScholarshipID = ?';
    $params[] = $scopeId;
}
$sql .= ' ORDER BY p.StartedAt ASC, a.DateSubmitted ASC';
$stmt = $pdo->prepare($sql);
$stmt->execute($params);
$workflowTasks = $stmt->fetchAll(PDO::FETCH_ASSOC);

$stage_options = [];
$scholarship_options = [];
$payload = [];
foreach ($workflowTasks as $task) {
    $pid = (int) $task['ProgressID'];
    $stageName = (string) $task['StageName'];
    $stage_options[$stageName] = ($stage_options[$stageName] ?? 0) + 1;
    $sid = (int) $task['ScholarshipID'];
    $scholarship_options[$sid] = (string) $task['ScholarshipName'];

    $payload[$pid] = [
        'id'                => $pid,
        'applicationId'     => (int) $task['ApplicationID'],
        'stageName'         => $stageName,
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
asort($scholarship_options, SORT_NATURAL | SORT_FLAG_CASE);
?>
<main class="flex-1 p-5 lg:p-10 lg:ml-72 bg-slate-50/50 min-h-screen transition-all duration-300">
    <div class="max-w-7xl mx-auto">
        <header class="mb-6 flex flex-col md:flex-row md:items-end justify-between gap-4">
            <div>
                <p class="text-[11px] font-black uppercase tracking-[.18em] text-blue-600">Configured review queue</p>
                <h1 class="text-3xl lg:text-4xl font-black text-slate-900 mt-1">Workflow Tasks</h1>
                <p class="text-slate-500 font-medium mt-1">Only the active stage assigned to your role appears here. Click any task to open the review modal.</p>
            </div>
            <?php if ($workflowTasks): ?>
            <div class="flex items-center gap-2 bg-white px-3.5 py-2 rounded-xl border border-slate-200 shadow-sm shrink-0">
                <span class="text-[11px] font-black text-slate-500 uppercase tracking-widest">Show:</span>
                <select id="wfPerPage" onchange="onWfPerPageChange()" class="bg-slate-50 border border-slate-200 text-slate-900 text-sm font-bold rounded-lg px-2.5 py-1 outline-none cursor-pointer">
                    <option value="5">5</option>
                    <option value="10" selected>10</option>
                    <option value="20">20</option>
                    <option value="all">All</option>
                </select>
            </div>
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

        <?php if (!$workflowTasks): ?>
            <div class="bg-white border border-slate-200 rounded-[2rem] p-12 text-center shadow-sm">
                <div class="text-4xl mb-3">✅</div>
                <h2 class="text-lg font-black text-slate-900">No active tasks assigned</h2>
                <p class="text-sm text-slate-500 mt-2">New tasks will appear when the preceding stage is completed.</p>
            </div>
        <?php else: ?>
        <div class="bg-white border border-slate-200 rounded-[1.5rem] p-4 lg:p-5 shadow-sm mb-5 grid grid-cols-1 md:grid-cols-12 gap-3 items-center">
            <div class="md:col-span-5">
                <input type="search" id="wfSearchInput" oninput="applyWfFilters(true)" placeholder="Search student name, ID, course, scholarship, or stage..." class="w-full h-11 bg-slate-50 border border-slate-200 rounded-xl px-4 text-sm font-semibold text-slate-800 outline-none focus:border-blue-500">
            </div>
            <div class="md:col-span-3">
                <select id="wfStageFilter" onchange="applyWfFilters(true)" class="w-full h-11 bg-slate-50 border border-slate-200 rounded-xl px-3.5 text-sm font-bold text-slate-800 outline-none focus:border-blue-500 cursor-pointer">
                    <option value="">All Stages (<?= count($stage_options) ?>)</option>
                    <?php foreach ($stage_options as $st => $cnt): ?>
                        <option value="<?= htmlspecialchars($st) ?>"><?= htmlspecialchars($st) ?> (<?= (int) $cnt ?>)</option>
                    <?php endforeach; ?>
                </select>
            </div>
            <div class="md:col-span-3">
                <select id="wfScholarshipFilter" onchange="applyWfFilters(true)" class="w-full h-11 bg-slate-50 border border-slate-200 rounded-xl px-3.5 text-sm font-bold text-slate-800 outline-none focus:border-blue-500 cursor-pointer">
                    <option value="">All Scholarships (<?= count($scholarship_options) ?>)</option>
                    <?php foreach ($scholarship_options as $sid => $sname): ?>
                        <option value="<?= (int) $sid ?>"><?= htmlspecialchars($sname) ?></option>
                    <?php endforeach; ?>
                </select>
            </div>
            <div class="md:col-span-1">
                <button type="button" onclick="resetWfFilters()" class="w-full h-11 bg-slate-100 hover:bg-slate-200 text-slate-700 rounded-xl font-black text-xs uppercase tracking-widest transition-all">Reset</button>
            </div>
        </div>

        <div id="wfTableCard" class="bg-white border border-slate-200 rounded-[1.5rem] shadow-sm overflow-hidden">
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
                    <tbody id="wfTableBody" class="divide-y divide-slate-100">
                        <?php foreach ($workflowTasks as $task):
                            $pid = (int) $task['ProgressID'];
                            $startedTs = !empty($task['StartedAt']) ? (strtotime((string) $task['StartedAt']) ?: 0) : 0;
                            $searchBlob = mb_strtolower(trim(($task['FirstName'] ?? '') . ' ' . ($task['LastName'] ?? '') . ' ' . ($task['StudentID_Num'] ?? '') . ' ' . ($task['Major'] ?? '') . ' ' . ($task['ScholarshipName'] ?? '') . ' ' . ($task['StageName'] ?? '') . ' #' . $task['ApplicationID']), 'UTF-8');
                        ?>
                        <tr class="wf-row hover:bg-blue-50/40 transition-colors cursor-pointer"
                            onclick="openWfModal(<?= $pid ?>)"
                            data-id="<?= $pid ?>"
                            data-stage="<?= htmlspecialchars((string) $task['StageName']) ?>"
                            data-scholarship-id="<?= (int) $task['ScholarshipID'] ?>"
                            data-search="<?= htmlspecialchars($searchBlob) ?>">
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

        <div id="wfNoMatch" class="hidden bg-white border border-slate-200 rounded-[2rem] p-12 text-center shadow-sm mt-4">
            <div class="text-4xl mb-3">🔍</div>
            <h3 class="text-lg font-black text-slate-900">No workflow tasks match your filters</h3>
            <button type="button" onclick="resetWfFilters()" class="mt-4 bg-slate-900 hover:bg-blue-600 text-white px-6 py-2.5 rounded-xl font-black text-xs uppercase tracking-widest">Reset Filters</button>
        </div>

        <div id="wfPaginationWrap" class="flex flex-col items-center justify-center mt-6 gap-2.5 bg-white border border-slate-200 rounded-2xl px-5 py-4 shadow-sm text-center">
            <div id="wfPaginationBtns" class="flex flex-wrap items-center justify-center gap-1.5"></div>
            <div id="wfPageInfo" class="text-[11px] font-black text-slate-500 uppercase tracking-widest"></div>
        </div>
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
const WF_STATE_KEY = 'scholarlink_wf_state_' + location.pathname;
const WF_PER_KEY   = 'scholarlink_wf_per_page';
let wfPage = 1, wfFilteredIds = [], wfModalId = null;

function onWfPerPageChange() {
    const v = document.getElementById('wfPerPage')?.value || '10';
    try { localStorage.setItem(WF_PER_KEY, v); } catch (e) {}
    applyWfFilters(true);
}
function resetWfFilters() {
    ['wfSearchInput','wfStageFilter','wfScholarshipFilter'].forEach(id => { const el = document.getElementById(id); if (el) el.value = ''; });
    applyWfFilters(true);
}
function applyWfFilters(resetPage = false) {
    const rows = Array.from(document.querySelectorAll('#wfTableBody .wf-row'));
    if (!rows.length) return;
    if (resetPage) wfPage = 1;
    const q = (document.getElementById('wfSearchInput')?.value || '').trim().toLowerCase();
    const st = document.getElementById('wfStageFilter')?.value || '';
    const sch = document.getElementById('wfScholarshipFilter')?.value || '';
    const perRaw = document.getElementById('wfPerPage')?.value || '10';

    const matched = rows.filter(r => {
        if (st && r.dataset.stage !== st) return false;
        if (sch && r.dataset.scholarshipId !== sch) return false;
        if (q && !(r.dataset.search || '').includes(q)) return false;
        return true;
    });
    wfFilteredIds = matched.map(r => Number(r.dataset.id));
    rows.forEach(r => r.style.display = 'none');

    const total = matched.length;
    document.getElementById('wfTableCard')?.classList.toggle('hidden', total === 0);
    document.getElementById('wfNoMatch')?.classList.toggle('hidden', total > 0);
    document.getElementById('wfPaginationWrap')?.classList.toggle('hidden', total === 0);
    try { sessionStorage.setItem(WF_STATE_KEY, JSON.stringify({ page: wfPage, q, st, sch })); } catch (e) {}
    if (!total) return;

    const per = perRaw === 'all' ? total : (parseInt(perRaw, 10) || 10);
    const pages = Math.max(1, Math.ceil(total / per));
    if (wfPage > pages) wfPage = pages;
    const start = (wfPage - 1) * per, end = Math.min(start + per, total);
    matched.slice(start, end).forEach(r => r.style.display = '');
    document.getElementById('wfPageInfo').textContent = `Showing ${start + 1}–${end} of ${total} task${total === 1 ? '' : 's'}`;

    const box = document.getElementById('wfPaginationBtns');
    if (pages <= 1) { box.innerHTML = ''; return; }
    let html = `<button type="button" onclick="goWfPage(${wfPage - 1})" ${wfPage === 1 ? 'disabled' : ''} class="w-9 h-9 rounded-xl font-black text-xs flex items-center justify-center ${wfPage === 1 ? 'bg-slate-100 text-slate-400 cursor-not-allowed' : 'bg-white border border-slate-200 text-slate-700 hover:bg-slate-100'}">&larr;</button>`;
    for (let i = 1; i <= pages; i++) {
        if (i === 1 || i === pages || Math.abs(i - wfPage) <= 1) {
            html += `<button type="button" onclick="goWfPage(${i})" class="w-9 h-9 rounded-xl font-black text-xs flex items-center justify-center ${i === wfPage ? 'bg-blue-600 text-white' : 'bg-white border border-slate-200 text-slate-700 hover:bg-slate-100'}">${i}</button>`;
        } else if (Math.abs(i - wfPage) === 2) {
            html += `<span class="w-7 h-9 flex items-center justify-center text-slate-400 font-bold">…</span>`;
        }
    }
    html += `<button type="button" onclick="goWfPage(${wfPage + 1})" ${wfPage === pages ? 'disabled' : ''} class="w-9 h-9 rounded-xl font-black text-xs flex items-center justify-center ${wfPage === pages ? 'bg-slate-100 text-slate-400 cursor-not-allowed' : 'bg-white border border-slate-200 text-slate-700 hover:bg-slate-100'}">&rarr;</button>`;
    box.innerHTML = html;
}
function goWfPage(p) { wfPage = Math.max(1, p); applyWfFilters(false); }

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

    const idx = wfFilteredIds.indexOf(wfModalId);
    const prev = document.getElementById('wfModalPrev'), next = document.getElementById('wfModalNext');
    document.getElementById('wfModalPos').textContent = (idx >= 0 && wfFilteredIds.length > 1) ? `· ${idx + 1} / ${wfFilteredIds.length}` : '';
    prev.disabled = idx <= 0; next.disabled = idx < 0 || idx >= wfFilteredIds.length - 1;
    prev.classList.toggle('opacity-40', prev.disabled); next.classList.toggle('opacity-40', next.disabled);

    document.getElementById('wfTaskModal').classList.remove('hidden');
    document.body.style.overflow = 'hidden';
}
function stepWfModal(d) {
    const idx = wfFilteredIds.indexOf(wfModalId);
    if (idx >= 0 && idx + d >= 0 && idx + d < wfFilteredIds.length) openWfModal(wfFilteredIds[idx + d]);
}
function closeWfModal() {
    document.getElementById('wfTaskModal')?.classList.add('hidden');
    document.body.style.overflow = '';
    wfModalId = null;
}
document.addEventListener('keydown', e => { if (wfModalId !== null && e.key === 'Escape') closeWfModal(); });
document.addEventListener('DOMContentLoaded', () => {
    const perSel = document.getElementById('wfPerPage');
    if (perSel) { try { const p = localStorage.getItem(WF_PER_KEY); if (p && ['5','10','20','all'].includes(p)) perSel.value = p; } catch (e) {} }
    let s = null; try { s = JSON.parse(sessionStorage.getItem(WF_STATE_KEY) || 'null'); } catch (e) {}
    if (s) {
        if (s.q) document.getElementById('wfSearchInput').value = s.q;
        if (s.st) document.getElementById('wfStageFilter').value = s.st;
        if (s.sch) document.getElementById('wfScholarshipFilter').value = s.sch;
        if (s.page) wfPage = Math.max(1, parseInt(s.page, 10) || 1);
    }
    applyWfFilters(false);
});
</script>
