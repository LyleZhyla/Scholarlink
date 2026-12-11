<?php
$params = [];
$where = "d.ConflictStatus = 'Conflict Disclosed'";
$scopeId = (int) ($_GET['scholarship_id'] ?? 0);
if ($scopeId) {
    $where .= ' AND a.ScholarshipID = ?';
    $params[] = $scopeId;
}
if (($_SESSION['role'] ?? '') === 'External_Admin') {
    $where .= ' AND s.CreatedBy = ?';
    $params[] = (int) $_SESSION['user_id'];
}
$q = $pdo->prepare("
    SELECT d.*, ea.EvaluatorID AS OldEvaluatorID, a.Status AS ApplicationStatus, s.Name AS ScholarshipName,
           old.FirstName AS OldFirstName, old.LastName AS OldLastName,
           new.FirstName AS NewFirstName, new.LastName AS NewLastName
    FROM evaluation_conflict_declarations d
    JOIN evaluation_assignments ea ON ea.AssignmentID = d.AssignmentID
    JOIN application a ON a.ApplicationID = d.ApplicationID
    JOIN scholarship s ON s.ScholarshipID = a.ScholarshipID
    JOIN users old ON old.UserID = d.EvaluatorID
    LEFT JOIN users new ON new.UserID = d.ReassignedTo
    WHERE $where
    ORDER BY FIELD(d.ResolutionStatus, 'Pending Reassignment', 'Reassigned', 'Cleared'), d.DeclaredAt DESC
");
$q->execute($params);
$conflicts = $q->fetchAll(PDO::FETCH_ASSOC);

if (($_SESSION['role'] ?? '') === 'External_Admin') {
    $u = $pdo->prepare("SELECT UserID, FirstName, LastName, Organization FROM users WHERE Role = 'External_Admin' AND AccountStatus = 'Active' AND Organization = (SELECT Organization FROM users WHERE UserID = ?) ORDER BY LastName");
    $u->execute([(int) $_SESSION['user_id']]);
    $evaluators = $u->fetchAll(PDO::FETCH_ASSOC);
} else {
    $evaluators = $pdo->query("SELECT UserID, FirstName, LastName, Organization FROM users WHERE Role = 'External_Admin' AND AccountStatus = 'Active' ORDER BY Organization, LastName")->fetchAll(PDO::FETCH_ASSOC);
}

$status_counts = ['all' => count($conflicts), 'Pending Reassignment' => 0, 'Reassigned' => 0, 'Cleared' => 0];
$payload = [];
foreach ($conflicts as $c) {
    $cid = (int) $c['DeclarationID'];
    $st = (string) ($c['ResolutionStatus'] ?? '');
    if (isset($status_counts[$st])) $status_counts[$st]++;
    $payload[$cid] = [
        'id'               => $cid,
        'applicationId'    => (int) $c['ApplicationID'],
        'scholarshipName'  => (string) ($c['ScholarshipName'] ?? ''),
        'relationshipType' => (string) ($c['RelationshipType'] ?? ''),
        'resolutionStatus' => $st,
        'pending'          => $st === 'Pending Reassignment',
        'oldEvaluatorId'   => (int) $c['OldEvaluatorID'],
        'oldEvaluatorName' => trim(($c['OldFirstName'] ?? '') . ' ' . ($c['OldLastName'] ?? '')),
        'newEvaluatorName' => trim(($c['NewFirstName'] ?? '') . ' ' . ($c['NewLastName'] ?? '')),
        'details'          => (string) ($c['Details'] ?? ''),
        'declaredDisplay'  => !empty($c['DeclaredAt']) ? date('M d, Y g:i A', strtotime((string) $c['DeclaredAt'])) : '',
        'resolvedDisplay'  => !empty($c['ResolvedAt']) ? date('M d, Y g:i A', strtotime((string) $c['ResolvedAt'])) : '',
    ];
}
$evaluators_payload = array_map(fn($e) => [
    'id'    => (int) $e['UserID'],
    'label' => trim(($e['FirstName'] ?? '') . ' ' . ($e['LastName'] ?? '')) . (!empty($e['Organization']) ? ' · ' . $e['Organization'] : ''),
], $evaluators);
?>
<main class="flex-1 p-5 lg:p-10 lg:ml-72 bg-slate-50/50 min-h-screen transition-all duration-300">
    <div class="max-w-7xl mx-auto">
        <header class="mb-6 flex flex-col md:flex-row md:items-end justify-between gap-4">
            <div>
                <p class="text-[11px] font-black uppercase tracking-widest text-red-600">Ethics and impartiality</p>
                <h1 class="text-3xl lg:text-4xl font-black text-slate-900 mt-1">Evaluator Conflicts</h1>
                <p class="text-slate-500 font-medium mt-1">Conflicted evaluators are blocked from scoring. Click any case to inspect or reassign.</p>
            </div>
            <?php if ($conflicts): ?>
            <div class="flex items-center gap-2 bg-white px-3.5 py-2 rounded-xl border border-slate-200 shadow-sm shrink-0">
                <span class="text-[11px] font-black text-slate-500 uppercase tracking-widest">Show:</span>
                <select id="cfPerPage" onchange="onCfPerPageChange()" class="bg-slate-50 border border-slate-200 text-slate-900 text-sm font-bold rounded-lg px-2.5 py-1 outline-none cursor-pointer">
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

        <?php if (!$conflicts): ?>
            <div class="bg-white border border-slate-200 rounded-[2rem] p-12 text-center shadow-sm">
                <div class="text-4xl mb-3">🛡️</div>
                <h3 class="text-lg font-black text-slate-900">No conflict disclosures recorded</h3>
                <p class="text-slate-500 text-sm mt-1">All active evaluations are clear of disclosed conflicts.</p>
            </div>
        <?php else: ?>
        <div class="bg-white border border-slate-200 rounded-[1.5rem] p-4 lg:p-5 shadow-sm mb-5 space-y-4">
            <div class="flex flex-wrap items-center gap-2">
                <?php
                $cfTabs = [
                    'all'                  => ['label' => 'All Cases',            'count' => $status_counts['all']],
                    'Pending Reassignment' => ['label' => 'Pending Reassignment', 'count' => $status_counts['Pending Reassignment']],
                    'Reassigned'           => ['label' => 'Reassigned',           'count' => $status_counts['Reassigned']],
                    'Cleared'              => ['label' => 'Cleared',              'count' => $status_counts['Cleared']],
                ];
                foreach ($cfTabs as $key => $t): ?>
                <button type="button" data-cf-tab="<?= htmlspecialchars($key) ?>" onclick="setCfTab('<?= htmlspecialchars($key) ?>')"
                        class="cf-tab px-3.5 py-2 rounded-xl text-xs font-black uppercase tracking-wider border transition-all flex items-center gap-2">
                    <span><?= htmlspecialchars($t['label']) ?></span>
                    <span class="cf-tab-count px-2 py-0.5 rounded-full text-[10px] bg-slate-100 text-slate-700"><?= (int) $t['count'] ?></span>
                </button>
                <?php endforeach; ?>
            </div>
            <div class="flex flex-col sm:flex-row gap-3">
                <input type="search" id="cfSearchInput" oninput="applyCfFilters(true)" placeholder="Search scholarship, App #, evaluator, relationship, or details..." class="flex-1 h-11 bg-slate-50 border border-slate-200 rounded-xl px-4 text-sm font-semibold text-slate-800 outline-none focus:border-blue-500">
                <button type="button" onclick="resetCfFilters()" class="h-11 px-5 bg-slate-100 hover:bg-slate-200 text-slate-700 rounded-xl font-black text-xs uppercase tracking-widest">Reset</button>
            </div>
        </div>

        <div id="cfTableCard" class="bg-white border border-slate-200 rounded-[1.5rem] shadow-sm overflow-hidden">
            <div class="overflow-x-auto">
                <table class="no-datatable w-full text-sm min-w-[860px] border-collapse">
                    <thead>
                        <tr class="bg-slate-50 border-b border-slate-200 text-[10px] font-black text-slate-500 uppercase tracking-widest text-left">
                            <th class="px-4 py-3 whitespace-nowrap">Resolution</th>
                            <th class="px-4 py-3 whitespace-nowrap">Relationship</th>
                            <th class="px-4 py-3 whitespace-nowrap">Scholarship / App #</th>
                            <th class="px-4 py-3 whitespace-nowrap">Disclosed By</th>
                            <th class="px-4 py-3">Details</th>
                            <th class="px-4 py-3 whitespace-nowrap">Declared</th>
                            <th class="px-4 py-3 whitespace-nowrap text-right">Action</th>
                        </tr>
                    </thead>
                    <tbody id="cfTableBody" class="divide-y divide-slate-100">
                        <?php foreach ($conflicts as $c):
                            $cid = (int) $c['DeclarationID'];
                            $pending = $c['ResolutionStatus'] === 'Pending Reassignment';
                            $resBadge = $pending ? 'bg-red-50 text-red-700 border-red-200' : 'bg-green-50 text-green-700 border-green-200';
                            $searchBlob = mb_strtolower(trim(($c['ScholarshipName'] ?? '') . ' #' . $c['ApplicationID'] . ' ' . ($c['OldFirstName'] ?? '') . ' ' . ($c['OldLastName'] ?? '') . ' ' . ($c['RelationshipType'] ?? '') . ' ' . ($c['Details'] ?? '')), 'UTF-8');
                        ?>
                        <tr class="cf-row hover:bg-red-50/30 transition-colors cursor-pointer"
                            onclick="openCfModal(<?= $cid ?>)"
                            data-id="<?= $cid ?>"
                            data-status="<?= htmlspecialchars((string) $c['ResolutionStatus']) ?>"
                            data-search="<?= htmlspecialchars($searchBlob) ?>">
                            <td class="px-4 py-3 whitespace-nowrap">
                                <span class="inline-block px-2.5 py-0.5 rounded-full border text-[10px] font-black uppercase tracking-wider <?= $resBadge ?>">
                                    <?= htmlspecialchars((string) $c['ResolutionStatus']) ?>
                                </span>
                            </td>
                            <td class="px-4 py-3 whitespace-nowrap">
                                <span class="px-2.5 py-0.5 rounded-full bg-red-50 text-red-700 text-[10px] font-black uppercase">
                                    <?= htmlspecialchars((string) $c['RelationshipType']) ?>
                                </span>
                            </td>
                            <td class="px-4 py-3 max-w-[220px]">
                                <div class="truncate font-bold text-slate-800" title="<?= htmlspecialchars((string) $c['ScholarshipName']) ?> (App #<?= (int) $c['ApplicationID'] ?>)">
                                    <?= htmlspecialchars((string) $c['ScholarshipName']) ?>
                                    <span class="text-xs font-semibold text-slate-400 ml-1">#<?= (int) $c['ApplicationID'] ?></span>
                                </div>
                            </td>
                            <td class="px-4 py-3 whitespace-nowrap font-bold text-slate-700"><?= htmlspecialchars($c['OldFirstName'] . ' ' . $c['OldLastName']) ?></td>
                            <td class="px-4 py-3 max-w-[220px]"><div class="truncate text-xs text-slate-500" title="<?= htmlspecialchars((string) $c['Details']) ?>"><?= htmlspecialchars((string) $c['Details']) ?></div></td>
                            <td class="px-4 py-3 whitespace-nowrap text-xs font-bold text-slate-500"><?= !empty($c['DeclaredAt']) ? date('M d, Y', strtotime((string) $c['DeclaredAt'])) : '—' ?></td>
                            <td class="px-4 py-3 whitespace-nowrap text-right">
                                <button type="button" onclick="event.stopPropagation(); openCfModal(<?= $cid ?>)"
                                        class="<?= $pending ? 'bg-slate-900 hover:bg-red-600 text-white' : 'bg-slate-100 hover:bg-slate-200 text-slate-700' ?> px-3.5 py-1.5 rounded-lg text-[11px] font-black uppercase tracking-wider transition-all">
                                    <?= $pending ? 'Reassign' : 'View' ?>
                                </button>
                            </td>
                        </tr>
                        <?php endforeach; ?>
                    </tbody>
                </table>
            </div>
        </div>

        <div id="cfNoMatch" class="hidden bg-white border border-slate-200 rounded-[2rem] p-12 text-center shadow-sm mt-4">
            <div class="text-4xl mb-3">🔍</div>
            <h3 class="text-lg font-black text-slate-900">No conflicts match your filters</h3>
            <button type="button" onclick="resetCfFilters()" class="mt-4 bg-slate-900 hover:bg-red-600 text-white px-6 py-2.5 rounded-xl font-black text-xs uppercase tracking-widest">Reset Filters</button>
        </div>

        <div id="cfPaginationWrap" class="flex flex-col items-center justify-center mt-6 gap-2.5 bg-white border border-slate-200 rounded-2xl px-5 py-4 shadow-sm text-center">
            <div id="cfPaginationBtns" class="flex flex-wrap items-center justify-center gap-1.5"></div>
            <div id="cfPageInfo" class="text-[11px] font-black text-slate-500 uppercase tracking-widest"></div>
        </div>
        <?php endif; ?>
    </div>
</main>

<!-- CONFLICT REASSIGNMENT MODAL -->
<div id="cfModal" class="hidden fixed inset-0 z-[100] bg-slate-900/60 backdrop-blur-sm flex items-center justify-center p-4" role="dialog" aria-modal="true" onclick="if (event.target === this) closeCfModal()">
    <div class="bg-white border border-slate-200 rounded-[1.75rem] shadow-2xl w-full max-w-2xl max-h-[90vh] flex flex-col overflow-hidden">
        <div class="px-6 py-5 border-b border-slate-200 flex items-start justify-between gap-4 bg-slate-50/70">
            <div class="min-w-0">
                <div class="flex flex-wrap items-center gap-2 mb-1.5">
                    <span id="cfModalRel" class="px-2.5 py-0.5 rounded-full bg-red-50 text-red-700 border border-red-200 text-[10px] font-black uppercase"></span>
                    <span id="cfModalStatus" class="px-2.5 py-0.5 rounded-full bg-slate-100 text-slate-700 text-[10px] font-black uppercase"></span>
                    <span id="cfModalPos" class="text-[11px] font-black text-slate-400"></span>
                </div>
                <h3 id="cfModalTitle" class="text-xl font-black text-slate-900 truncate"></h3>
                <p id="cfModalSub" class="text-xs font-bold text-slate-500 mt-0.5 truncate"></p>
            </div>
            <div class="flex items-center gap-1.5 shrink-0">
                <button type="button" id="cfModalPrev" onclick="stepCfModal(-1)" class="w-9 h-9 rounded-xl bg-white border border-slate-200 text-slate-600 hover:bg-slate-100 font-black text-sm flex items-center justify-center">&larr;</button>
                <button type="button" id="cfModalNext" onclick="stepCfModal(1)" class="w-9 h-9 rounded-xl bg-white border border-slate-200 text-slate-600 hover:bg-slate-100 font-black text-sm flex items-center justify-center">&rarr;</button>
                <button type="button" onclick="closeCfModal()" aria-label="Close" class="w-9 h-9 rounded-xl bg-white border border-slate-200 text-slate-500 hover:bg-red-50 hover:text-red-600 font-black text-base flex items-center justify-center ml-1">&times;</button>
            </div>
        </div>
        <div class="p-6 overflow-y-auto space-y-4">
            <div class="bg-slate-50 border border-slate-200 rounded-xl p-4 text-sm text-slate-700">
                <p class="text-[11px] font-black uppercase tracking-widest text-slate-500 mb-1">Conflict Disclosure</p>
                <p id="cfModalDetails" class="whitespace-pre-wrap"></p>
            </div>
            <div id="cfModalResolvedBox" class="hidden bg-green-50 border border-green-200 rounded-xl p-4 text-sm font-bold text-green-800"></div>
            <form id="cfModalForm" action="../actions/process_evaluator_reassignment.php" method="post" class="hidden border-t border-slate-200 pt-4 space-y-3.5">
                <input type="hidden" name="declaration_id" id="cfFormId" value="">
                <div>
                    <label class="block text-[11px] font-black uppercase tracking-widest text-slate-500 mb-1.5">Replacement Evaluator *</label>
                    <select name="evaluator_id" id="cfFormEvaluator" required class="w-full h-11 px-3 rounded-xl border border-slate-200 bg-white font-bold text-sm text-slate-800 outline-none focus:border-blue-500"></select>
                </div>
                <div>
                    <label class="block text-[11px] font-black uppercase tracking-widest text-slate-500 mb-1.5">Reassignment Reason *</label>
                    <textarea name="reason" id="cfFormReason" required minlength="10" rows="3" class="w-full p-3 rounded-xl border border-slate-200 bg-white text-sm text-slate-800 outline-none focus:border-blue-500" placeholder="Provide reason for reassignment (min 10 chars)"></textarea>
                </div>
                <div class="flex justify-end gap-2">
                    <button type="button" onclick="closeCfModal()" class="px-5 py-2.5 rounded-xl bg-slate-100 hover:bg-slate-200 text-slate-700 text-xs font-black uppercase tracking-widest">Cancel</button>
                    <button type="submit" class="px-6 py-2.5 rounded-xl bg-slate-900 hover:bg-red-600 text-white text-xs font-black uppercase tracking-widest shadow-md">Reassign and Audit</button>
                </div>
            </form>
        </div>
    </div>
</div>

<script id="cfDataJson" type="application/json"><?= json_encode($payload, JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT) ?></script>
<script id="cfEvalJson" type="application/json"><?= json_encode($evaluators_payload, JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT) ?></script>
<script>
const CF_DATA = JSON.parse(document.getElementById('cfDataJson')?.textContent || '{}');
const CF_EVALS = JSON.parse(document.getElementById('cfEvalJson')?.textContent || '[]');
const CF_STATE_KEY = 'scholarlink_cf_state_' + location.pathname;
const CF_PER_KEY   = 'scholarlink_cf_per_page';
let cfTab = 'all', cfPage = 1, cfFilteredIds = [], cfModalId = null;

function onCfPerPageChange() {
    const v = document.getElementById('cfPerPage')?.value || '10';
    try { localStorage.setItem(CF_PER_KEY, v); } catch (e) {}
    applyCfFilters(true);
}
function setCfTab(tab, keepPage = false) {
    cfTab = tab;
    document.querySelectorAll('.cf-tab').forEach(btn => {
        const active = btn.dataset.cfTab === tab;
        btn.className = 'cf-tab px-3.5 py-2 rounded-xl text-xs font-black uppercase tracking-wider border transition-all flex items-center gap-2 ' + (active ? 'bg-slate-900 text-white border-slate-900 shadow-sm' : 'bg-white text-slate-600 border-slate-200 hover:bg-slate-50');
        const c = btn.querySelector('.cf-tab-count');
        if (c) c.className = 'cf-tab-count px-2 py-0.5 rounded-full text-[10px] ' + (active ? 'bg-white/20 text-white' : 'bg-slate-100 text-slate-700');
    });
    applyCfFilters(!keepPage);
}
function resetCfFilters() {
    const q = document.getElementById('cfSearchInput');
    if (q) q.value = '';
    setCfTab('all');
}
function applyCfFilters(resetPage = false) {
    const rows = Array.from(document.querySelectorAll('#cfTableBody .cf-row'));
    if (!rows.length) return;
    if (resetPage) cfPage = 1;
    const q = (document.getElementById('cfSearchInput')?.value || '').trim().toLowerCase();
    const perRaw = document.getElementById('cfPerPage')?.value || '10';

    const matched = rows.filter(r => {
        if (cfTab !== 'all' && r.dataset.status !== cfTab) return false;
        if (q && !(r.dataset.search || '').includes(q)) return false;
        return true;
    });
    cfFilteredIds = matched.map(r => Number(r.dataset.id));
    rows.forEach(r => r.style.display = 'none');

    const total = matched.length;
    document.getElementById('cfTableCard')?.classList.toggle('hidden', total === 0);
    document.getElementById('cfNoMatch')?.classList.toggle('hidden', total > 0);
    document.getElementById('cfPaginationWrap')?.classList.toggle('hidden', total === 0);
    try { sessionStorage.setItem(CF_STATE_KEY, JSON.stringify({ tab: cfTab, page: cfPage, q })); } catch (e) {}
    if (!total) return;

    const per = perRaw === 'all' ? total : (parseInt(perRaw, 10) || 10);
    const pages = Math.max(1, Math.ceil(total / per));
    if (cfPage > pages) cfPage = pages;
    const start = (cfPage - 1) * per, end = Math.min(start + per, total);
    matched.slice(start, end).forEach(r => r.style.display = '');
    document.getElementById('cfPageInfo').textContent = `Showing ${start + 1}–${end} of ${total} case${total === 1 ? '' : 's'}`;

    const box = document.getElementById('cfPaginationBtns');
    if (pages <= 1) { box.innerHTML = ''; return; }
    let html = `<button type="button" onclick="goCfPage(${cfPage - 1})" ${cfPage === 1 ? 'disabled' : ''} class="w-9 h-9 rounded-xl font-black text-xs flex items-center justify-center ${cfPage === 1 ? 'bg-slate-100 text-slate-400 cursor-not-allowed' : 'bg-white border border-slate-200 text-slate-700 hover:bg-slate-100'}">&larr;</button>`;
    for (let i = 1; i <= pages; i++) {
        if (i === 1 || i === pages || Math.abs(i - cfPage) <= 1) {
            html += `<button type="button" onclick="goCfPage(${i})" class="w-9 h-9 rounded-xl font-black text-xs flex items-center justify-center ${i === cfPage ? 'bg-blue-600 text-white' : 'bg-white border border-slate-200 text-slate-700 hover:bg-slate-100'}">${i}</button>`;
        } else if (Math.abs(i - cfPage) === 2) {
            html += `<span class="w-7 h-9 flex items-center justify-center text-slate-400 font-bold">…</span>`;
        }
    }
    html += `<button type="button" onclick="goCfPage(${cfPage + 1})" ${cfPage === pages ? 'disabled' : ''} class="w-9 h-9 rounded-xl font-black text-xs flex items-center justify-center ${cfPage === pages ? 'bg-slate-100 text-slate-400 cursor-not-allowed' : 'bg-white border border-slate-200 text-slate-700 hover:bg-slate-100'}">&rarr;</button>`;
    box.innerHTML = html;
}
function goCfPage(p) { cfPage = Math.max(1, p); applyCfFilters(false); }

function openCfModal(id) {
    const item = CF_DATA[id];
    if (!item) return;
    cfModalId = Number(id);
    document.getElementById('cfModalRel').textContent = item.relationshipType;
    document.getElementById('cfModalStatus').textContent = item.resolutionStatus;
    document.getElementById('cfModalTitle').textContent = `${item.scholarshipName} · App #${item.applicationId}`;
    document.getElementById('cfModalSub').textContent = `Disclosed by ${item.oldEvaluatorName}` + (item.declaredDisplay ? ` on ${item.declaredDisplay}` : '');
    document.getElementById('cfModalDetails').textContent = item.details || '—';

    const resolvedBox = document.getElementById('cfModalResolvedBox');
    const formEl = document.getElementById('cfModalForm');
    if (item.pending) {
        resolvedBox.classList.add('hidden');
        formEl.classList.remove('hidden');
        document.getElementById('cfFormId').value = String(item.id);
        document.getElementById('cfFormReason').value = '';
        const sel = document.getElementById('cfFormEvaluator');
        sel.innerHTML = '<option value="">Select replacement evaluator…</option>';
        CF_EVALS.forEach(ev => {
            if (ev.id !== item.oldEvaluatorId) {
                const opt = document.createElement('option');
                opt.value = String(ev.id);
                opt.textContent = ev.label;
                sel.appendChild(opt);
            }
        });
    } else {
        formEl.classList.add('hidden');
        resolvedBox.classList.remove('hidden');
        resolvedBox.textContent = item.newEvaluatorName
            ? `Reassigned to ${item.newEvaluatorName}` + (item.resolvedDisplay ? ` on ${item.resolvedDisplay}` : '')
            : `Resolution: ${item.resolutionStatus}`;
    }

    const idx = cfFilteredIds.indexOf(cfModalId);
    const prev = document.getElementById('cfModalPrev'), next = document.getElementById('cfModalNext');
    document.getElementById('cfModalPos').textContent = (idx >= 0 && cfFilteredIds.length > 1) ? `· ${idx + 1} / ${cfFilteredIds.length}` : '';
    prev.disabled = idx <= 0; next.disabled = idx < 0 || idx >= cfFilteredIds.length - 1;
    prev.classList.toggle('opacity-40', prev.disabled); next.classList.toggle('opacity-40', next.disabled);

    document.getElementById('cfModal').classList.remove('hidden');
    document.body.style.overflow = 'hidden';
}
function stepCfModal(d) {
    const idx = cfFilteredIds.indexOf(cfModalId);
    if (idx >= 0 && idx + d >= 0 && idx + d < cfFilteredIds.length) openCfModal(cfFilteredIds[idx + d]);
}
function closeCfModal() {
    document.getElementById('cfModal')?.classList.add('hidden');
    document.body.style.overflow = '';
    cfModalId = null;
}
document.addEventListener('keydown', e => { if (cfModalId !== null && e.key === 'Escape') closeCfModal(); });
document.addEventListener('DOMContentLoaded', () => {
    const perSel = document.getElementById('cfPerPage');
    if (perSel) { try { const p = localStorage.getItem(CF_PER_KEY); if (p && ['5','10','20','all'].includes(p)) perSel.value = p; } catch (e) {} }
    let s = null; try { s = JSON.parse(sessionStorage.getItem(CF_STATE_KEY) || 'null'); } catch (e) {}
    if (s) {
        if (s.q) document.getElementById('cfSearchInput').value = s.q;
        if (s.page) cfPage = Math.max(1, parseInt(s.page, 10) || 1);
        setCfTab(s.tab || 'all', true);
    } else {
        setCfTab('all');
    }
});
</script>
