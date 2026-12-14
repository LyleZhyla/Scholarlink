<?php
require_once __DIR__ . '/colleges.php';
$sql = "
    SELECT ai.*, a.Status AS ApplicationStatus, a.ScholarshipID, s.Name AS ScholarshipName,
           u.FirstName, u.LastName, u.StudentID_Num, u.ProgramID, u.Major, p.ProgramName, dr.DocumentName
    FROM ai_document_analyses ai
    JOIN application a ON a.ApplicationID = ai.ApplicationID
    JOIN scholarship s ON s.ScholarshipID = a.ScholarshipID
    JOIN users u ON u.UserID = a.UserID
    LEFT JOIN program p ON p.ProgramID = u.ProgramID
    JOIN submitted_document sd ON sd.SubmittedDocID = ai.SubmittedDocID
    JOIN document_requirement dr ON dr.RequirementID = sd.RequirementID
";
$params = [];
if (($_SESSION['role'] ?? '') === 'Internal_Admin') {
    $sql .= " LEFT JOIN users cu ON cu.UserID = s.CreatedBy WHERE (cu.Role IS NULL OR cu.Role IN ('Internal_Admin','Super_Admin'))";
} elseif (($_SESSION['role'] ?? '') === 'External_Admin') {
    $sql .= ' WHERE s.CreatedBy = ?';
    $params[] = (int) $_SESSION['user_id'];
} else {
    $sql .= ' WHERE 1=1';
}
$scopeId = (int) ($_GET['scholarship_id'] ?? 0);
if ($scopeId) {
    $sql .= ' AND a.ScholarshipID = ?';
    $params[] = $scopeId;
}
$sql .= " ORDER BY FIELD(ai.ReviewStatus,'Pending','Inconclusive','Overridden','Confirmed'), ai.CreatedAt DESC";
$q = $pdo->prepare($sql);
$q->execute($params);
$analyses = $q->fetchAll(PDO::FETCH_ASSOC);

$status_counts = ['all' => count($analyses), 'open' => 0, 'Pending' => 0, 'Inconclusive' => 0, 'Confirmed' => 0, 'Overridden' => 0];
$doc_options = [];
$payload = [];
foreach ($analyses as $ai) {
    $aid = (int) $ai['AnalysisID'];
    $st = (string) ($ai['ReviewStatus'] ?? '');
    if (isset($status_counts[$st])) $status_counts[$st]++;
    if (in_array($st, ['Pending', 'Inconclusive'], true)) $status_counts['open']++;
    $docName = (string) ($ai['SourceDocument'] ?: $ai['DocumentName'] ?: 'Document');
    $doc_options[$docName] = $docName;

    $fields = json_decode((string) ($ai['ExtractedFieldsJson'] ?: '[]'), true) ?: [];
    $fails  = json_decode((string) ($ai['FailedCriteriaJson'] ?: '[]'), true) ?: [];
    $payload[$aid] = [
        'id'              => $aid,
        'applicationId'   => (int) $ai['ApplicationID'],
        'reviewStatus'    => $st,
        'open'            => in_array($st, ['Pending', 'Inconclusive'], true),
        'authenticity'    => (string) ($ai['AuthenticitySuggestion'] ?? ''),
        'confidence'      => (float) ($ai['OverallConfidence'] ?? 0),
        'studentName'     => trim(($ai['FirstName'] ?? '') . ' ' . ($ai['LastName'] ?? '')),
        'studentId'       => (string) ($ai['StudentID_Num'] ?? ''),
        'scholarshipName' => (string) ($ai['ScholarshipName'] ?? ''),
        'sourceDocument'  => $docName,
        'explanation'     => (string) ($ai['Explanation'] ?: 'No explanation returned.'),
        'fields'          => $fields,
        'fails'           => $fails,
        'manualDecision'  => (string) ($ai['ManualDecision'] ?? ''),
        'overrideReason'  => (string) ($ai['OverrideReason'] ?? ''),
        'createdDisplay'  => !empty($ai['CreatedAt']) ? date('M d, Y g:i A', strtotime((string) $ai['CreatedAt'])) : '',
    ];
}
asort($doc_options, SORT_NATURAL | SORT_FLAG_CASE);
?>
<main class="flex-1 p-5 lg:p-10 lg:ml-72 bg-slate-50/50 min-h-screen transition-all duration-300">
    <div class="max-w-7xl mx-auto">
        <header class="mb-6 flex flex-col md:flex-row md:items-end justify-between gap-4">
            <div>
                <p class="text-[11px] font-black uppercase tracking-[.18em] text-purple-600">Human-in-the-loop controls</p>
                <h1 class="text-3xl lg:text-4xl font-black text-slate-900 mt-1">AI Manual Review</h1>
                <p class="text-slate-500 font-medium mt-1">AI suggestions never reject an applicant automatically. Click any row to inspect details and record an authorized decision.</p>
            </div>
            <?php if ($analyses): ?>
            <div class="flex items-center gap-2 bg-white px-3.5 py-2 rounded-xl border border-slate-200 shadow-sm shrink-0">
                <span class="text-[11px] font-black text-slate-500 uppercase tracking-widest">Show:</span>
                <select id="aiPerPage" onchange="onAiPerPageChange()" class="bg-slate-50 border border-slate-200 text-slate-900 text-sm font-bold rounded-lg px-2.5 py-1 outline-none cursor-pointer">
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

        <?php if (!$analyses): ?>
            <div class="bg-white rounded-[2rem] border border-slate-200 p-12 text-center shadow-sm">
                <div class="text-4xl mb-3">🤖</div>
                <h3 class="text-lg font-black text-slate-900">No AI analyses recorded</h3>
                <p class="text-slate-500 text-sm mt-1">No AI document analyses have been run yet.</p>
            </div>
        <?php else: ?>
        <div class="bg-white border border-slate-200 rounded-[1.5rem] p-4 lg:p-5 shadow-sm mb-5 space-y-4">
            <div class="flex flex-wrap items-center gap-2">
                <?php
                $aiTabs = [
                    'all'          => ['label' => 'All',          'count' => $status_counts['all']],
                    'open'         => ['label' => 'Needs Review', 'count' => $status_counts['open']],
                    'Pending'      => ['label' => 'Pending',      'count' => $status_counts['Pending']],
                    'Inconclusive' => ['label' => 'Inconclusive', 'count' => $status_counts['Inconclusive']],
                    'Confirmed'    => ['label' => 'Confirmed',    'count' => $status_counts['Confirmed']],
                    'Overridden'   => ['label' => 'Overridden',   'count' => $status_counts['Overridden']],
                ];
                foreach ($aiTabs as $key => $t): ?>
                <button type="button" data-ai-tab="<?= htmlspecialchars($key) ?>" onclick="setAiTab('<?= htmlspecialchars($key) ?>')"
                        class="ai-tab px-3.5 py-2 rounded-xl text-xs font-black uppercase tracking-wider border transition-all flex items-center gap-2">
                    <span><?= htmlspecialchars($t['label']) ?></span>
                    <span class="ai-tab-count px-2 py-0.5 rounded-full text-[10px] bg-slate-100 text-slate-700"><?= (int) $t['count'] ?></span>
                </button>
                <?php endforeach; ?>
            </div>
            <div class="grid grid-cols-1 md:grid-cols-12 gap-3 items-center">
                <div class="md:col-span-4">
                    <input type="search" id="aiSearchInput" oninput="applyAiFilters(true)" placeholder="Search student name, ID, scholarship, document, or AI note..." class="w-full h-11 bg-slate-50 border border-slate-200 rounded-xl px-4 text-sm font-semibold text-slate-800 outline-none focus:border-blue-500">
                </div>
                <div class="md:col-span-3">
                    <select id="aiDocFilter" onchange="applyAiFilters(true)" class="w-full h-11 bg-slate-50 border border-slate-200 rounded-xl px-3.5 text-sm font-bold text-slate-800 outline-none focus:border-blue-500 cursor-pointer">
                        <option value="">All Documents (<?= count($doc_options) ?>)</option>
                        <?php foreach ($doc_options as $d): ?>
                            <option value="<?= htmlspecialchars($d) ?>"><?= htmlspecialchars($d) ?></option>
                        <?php endforeach; ?>
                    </select>
                </div>
                <div class="md:col-span-3">
                    <select id="aiProgramFilter" onchange="applyAiFilters(true)" aria-label="Filter by College or Program" class="w-full h-11 bg-slate-50 border border-slate-200 rounded-xl px-3.5 text-sm font-bold text-slate-800 outline-none focus:border-blue-500 cursor-pointer">
                        <?= renderCollegeProgramOptions($pdo, '', [], 'All Colleges & Programs') ?>
                    </select>
                </div>
                <div class="md:col-span-2">
                    <button type="button" onclick="resetAiFilters()" class="w-full h-11 bg-slate-100 hover:bg-slate-200 text-slate-700 rounded-xl font-black text-xs uppercase tracking-widest transition-all">Reset</button>
                </div>
            </div>
        </div>

        <div id="aiTableCard" class="bg-white border border-slate-200 rounded-[1.5rem] shadow-sm overflow-hidden">
            <div class="overflow-x-auto">
                <table class="no-datatable w-full text-sm min-w-[880px] border-collapse">
                    <thead>
                        <tr class="bg-slate-50 border-b border-slate-200 text-[10px] font-black text-slate-500 uppercase tracking-widest text-left">
                            <th class="px-4 py-3 whitespace-nowrap">Status</th>
                            <th class="px-4 py-3 whitespace-nowrap">Student</th>
                            <th class="px-4 py-3 whitespace-nowrap">Scholarship</th>
                            <th class="px-4 py-3 whitespace-nowrap">Document</th>
                            <th class="px-4 py-3 whitespace-nowrap">Confidence</th>
                            <th class="px-4 py-3">AI Summary</th>
                            <th class="px-4 py-3 whitespace-nowrap text-right">Action</th>
                        </tr>
                    </thead>
                    <tbody id="aiTableBody" class="divide-y divide-slate-100">
                        <?php foreach ($analyses as $ai):
                            $aid = (int) $ai['AnalysisID'];
                            $open = in_array($ai['ReviewStatus'], ['Pending', 'Inconclusive'], true);
                            $docName = (string) ($ai['SourceDocument'] ?: $ai['DocumentName'] ?: 'Document');
                            $conf = (float) ($ai['OverallConfidence'] ?? 0);
                            $badgeClass = match ($ai['ReviewStatus']) {
                                'Pending'      => 'bg-amber-50 text-amber-700 border-amber-200',
                                'Inconclusive' => 'bg-purple-50 text-purple-700 border-purple-200',
                                'Confirmed'    => 'bg-green-50 text-green-700 border-green-200',
                                'Overridden'   => 'bg-blue-50 text-blue-700 border-blue-200',
                                default        => 'bg-slate-100 text-slate-600 border-slate-200',
                            };
                            $searchBlob = mb_strtolower(trim(($ai['FirstName'] ?? '') . ' ' . ($ai['LastName'] ?? '') . ' ' . ($ai['StudentID_Num'] ?? '') . ' ' . ($ai['ScholarshipName'] ?? '') . ' ' . $docName . ' ' . ($ai['Explanation'] ?? '')), 'UTF-8');
                            $aiProgName = (string) ($ai['ProgramName'] ?: ($ai['Major'] ?? ''));
                            $aiCollege  = collegeCodeForProgram($aiProgName);
                        ?>
                        <tr class="ai-row hover:bg-purple-50/30 transition-colors cursor-pointer"
                            onclick="openAiModal(<?= $aid ?>)"
                            data-id="<?= $aid ?>"
                            data-status="<?= htmlspecialchars((string) $ai['ReviewStatus']) ?>"
                            data-open="<?= $open ? '1' : '0' ?>"
                            data-doc="<?= htmlspecialchars($docName) ?>"
                            data-program-id="<?= (int) ($ai['ProgramID'] ?? 0) ?>"
                            data-college="<?= htmlspecialchars($aiCollege) ?>"
                            data-search="<?= htmlspecialchars($searchBlob) ?>">
                            <td class="px-4 py-3 whitespace-nowrap">
                                <span class="inline-block px-2.5 py-0.5 rounded-full border text-[10px] font-black uppercase tracking-wider <?= $badgeClass ?>">
                                    <?= htmlspecialchars((string) $ai['ReviewStatus']) ?>
                                </span>
                            </td>
                            <td class="px-4 py-3 whitespace-nowrap">
                                <span class="font-black text-slate-900"><?= htmlspecialchars($ai['FirstName'] . ' ' . $ai['LastName']) ?></span>
                                <?php if (!empty($ai['StudentID_Num'])): ?>
                                    <span class="text-xs font-semibold text-slate-400 ml-1.5"><?= htmlspecialchars($ai['StudentID_Num']) ?></span>
                                <?php endif; ?>
                            </td>
                            <td class="px-4 py-3 max-w-[200px]"><div class="truncate font-bold text-slate-700" title="<?= htmlspecialchars((string) $ai['ScholarshipName']) ?>"><?= htmlspecialchars((string) $ai['ScholarshipName']) ?></div></td>
                            <td class="px-4 py-3 whitespace-nowrap text-xs font-bold text-slate-600"><?= htmlspecialchars($docName) ?></td>
                            <td class="px-4 py-3 whitespace-nowrap">
                                <span class="px-2.5 py-0.5 rounded-full text-[11px] font-black <?= $conf < 80 ? 'bg-amber-100 text-amber-800' : 'bg-blue-50 text-blue-700' ?>">
                                    <?= number_format($conf, 1) ?>%
                                </span>
                            </td>
                            <td class="px-4 py-3 max-w-[240px]">
                                <div class="truncate text-xs text-slate-500" title="<?= htmlspecialchars((string) ($ai['Explanation'] ?? '')) ?>">
                                    <?= htmlspecialchars((string) ($ai['Explanation'] ?: 'No explanation returned.')) ?>
                                </div>
                            </td>
                            <td class="px-4 py-3 whitespace-nowrap text-right">
                                <button type="button" onclick="event.stopPropagation(); openAiModal(<?= $aid ?>)"
                                        class="<?= $open ? 'bg-slate-900 hover:bg-purple-600 text-white' : 'bg-slate-100 hover:bg-slate-200 text-slate-700' ?> px-3.5 py-1.5 rounded-lg text-[11px] font-black uppercase tracking-wider transition-all">
                                    <?= $open ? 'Review' : 'View' ?>
                                </button>
                            </td>
                        </tr>
                        <?php endforeach; ?>
                    </tbody>
                </table>
            </div>
        </div>

        <div id="aiNoMatch" class="hidden bg-white border border-slate-200 rounded-[2rem] p-12 text-center shadow-sm mt-4">
            <div class="text-4xl mb-3">🔍</div>
            <h3 class="text-lg font-black text-slate-900">No AI analyses match your filters</h3>
            <button type="button" onclick="resetAiFilters()" class="mt-4 bg-slate-900 hover:bg-purple-600 text-white px-6 py-2.5 rounded-xl font-black text-xs uppercase tracking-widest">Reset Filters</button>
        </div>

        <div id="aiPaginationWrap" class="flex flex-col items-center justify-center mt-6 gap-2.5 bg-white border border-slate-200 rounded-2xl px-5 py-4 shadow-sm text-center">
            <div id="aiPaginationBtns" class="flex flex-wrap items-center justify-center gap-1.5"></div>
            <div id="aiPageInfo" class="text-[11px] font-black text-slate-500 uppercase tracking-widest"></div>
        </div>
        <?php endif; ?>
    </div>
</main>

<!-- AI REVIEW MODAL -->
<div id="aiReviewModal" class="hidden fixed inset-0 z-[100] bg-slate-900/60 backdrop-blur-sm flex items-center justify-center p-4" role="dialog" aria-modal="true" onclick="if (event.target === this) closeAiModal()">
    <div class="bg-white border border-slate-200 rounded-[1.75rem] shadow-2xl w-full max-w-3xl max-h-[90vh] flex flex-col overflow-hidden">
        <div class="px-6 py-5 border-b border-slate-200 flex items-start justify-between gap-4 bg-slate-50/70">
            <div class="min-w-0">
                <div class="flex flex-wrap items-center gap-2 mb-1.5">
                    <span class="px-2.5 py-0.5 rounded-full text-[10px] font-black uppercase bg-purple-50 text-purple-700 border border-purple-200">AI suggestion only</span>
                    <span id="aiModalConfidence" class="px-2.5 py-0.5 rounded-full text-[10px] font-black uppercase"></span>
                    <span id="aiModalStatus" class="px-2.5 py-0.5 rounded-full text-[10px] font-black uppercase bg-slate-100 text-slate-700"></span>
                    <span id="aiModalPos" class="text-[11px] font-black text-slate-400"></span>
                </div>
                <h3 id="aiModalTitle" class="text-xl font-black text-slate-900 truncate"></h3>
                <p id="aiModalSub" class="text-xs font-bold text-slate-500 mt-0.5 truncate"></p>
            </div>
            <div class="flex items-center gap-1.5 shrink-0">
                <button type="button" id="aiModalPrev" onclick="stepAiModal(-1)" class="w-9 h-9 rounded-xl bg-white border border-slate-200 text-slate-600 hover:bg-slate-100 font-black text-sm flex items-center justify-center">&larr;</button>
                <button type="button" id="aiModalNext" onclick="stepAiModal(1)" class="w-9 h-9 rounded-xl bg-white border border-slate-200 text-slate-600 hover:bg-slate-100 font-black text-sm flex items-center justify-center">&rarr;</button>
                <button type="button" onclick="closeAiModal()" aria-label="Close" class="w-9 h-9 rounded-xl bg-white border border-slate-200 text-slate-500 hover:bg-red-50 hover:text-red-600 font-black text-base flex items-center justify-center ml-1">&times;</button>
            </div>
        </div>
        <div class="p-6 overflow-y-auto space-y-4">
            <div class="bg-slate-50 border border-slate-200 rounded-xl p-4 text-sm text-slate-700">
                <p class="text-[11px] font-black uppercase tracking-widest text-slate-500 mb-1">AI Explanation</p>
                <p id="aiModalExplanation" class="whitespace-pre-wrap"></p>
            </div>
            <div id="aiModalFieldsWrap" class="hidden space-y-2">
                <p class="text-[11px] font-black uppercase tracking-widest text-slate-500">Extracted Fields</p>
                <div id="aiModalFields" class="grid sm:grid-cols-2 gap-2.5"></div>
            </div>
            <div id="aiModalFailsWrap" class="hidden bg-red-50 border border-red-200 rounded-xl p-4">
                <p class="text-[11px] font-black uppercase tracking-widest text-red-700 mb-2">Failed Criteria</p>
                <div id="aiModalFails" class="space-y-1 text-sm text-red-800"></div>
            </div>

            <div id="aiModalDoneBox" class="hidden bg-green-50 border border-green-200 rounded-xl p-4">
                <p class="text-[11px] font-black uppercase tracking-widest text-green-700">Recorded Manual Decision</p>
                <p id="aiModalManualDecision" class="font-black text-slate-900 mt-1"></p>
                <p id="aiModalOverrideReason" class="text-sm text-slate-600 mt-1 whitespace-pre-wrap"></p>
            </div>

            <form id="aiModalForm" method="post" action="../actions/process_ai_review.php" class="hidden border-t border-slate-200 pt-4 space-y-3.5">
                <input type="hidden" name="analysis_id" id="aiFormId" value="">
                <div class="grid sm:grid-cols-2 gap-3.5">
                    <div>
                        <label class="block text-[11px] font-black uppercase tracking-widest text-slate-500 mb-1.5">Authorized Decision *</label>
                        <select name="decision" id="aiFormDecision" required class="w-full h-11 rounded-xl border border-slate-200 px-3 bg-white font-bold text-sm text-slate-800 outline-none focus:border-purple-500">
                            <option value="">Select…</option>
                            <option value="Verify Document">Verify Document</option>
                            <option value="Request Correction">Request Correction</option>
                            <option value="Inconclusive">Inconclusive</option>
                        </select>
                    </div>
                    <div>
                        <label class="block text-[11px] font-black uppercase tracking-widest text-slate-500 mb-1.5">Manual Findings / Override Reason *</label>
                        <textarea name="reason" id="aiFormReason" required minlength="10" rows="3" class="w-full rounded-xl border border-slate-200 p-3 text-sm bg-white text-slate-800 outline-none focus:border-purple-500" placeholder="Explain the evidence used for the human decision (min 10 chars)"></textarea>
                    </div>
                </div>
                <div class="flex justify-end gap-2">
                    <button type="button" onclick="closeAiModal()" class="px-5 py-2.5 rounded-xl bg-slate-100 hover:bg-slate-200 text-slate-700 text-xs font-black uppercase tracking-widest">Cancel</button>
                    <button type="submit" class="px-6 py-2.5 rounded-xl bg-slate-900 hover:bg-purple-600 text-white text-xs font-black uppercase tracking-widest shadow-md">Record Manual Decision</button>
                </div>
            </form>
        </div>
    </div>
</div>

<script id="aiAnalysesJson" type="application/json"><?= json_encode($payload, JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT) ?></script>
<script>
const AI_DATA = JSON.parse(document.getElementById('aiAnalysesJson')?.textContent || '{}');
const AI_STATE_KEY = 'scholarlink_ai_state_' + location.pathname;
const AI_PER_KEY   = 'scholarlink_ai_per_page';
let aiTab = 'all', aiPage = 1, aiFilteredIds = [], aiModalId = null;

function onAiPerPageChange() {
    const v = document.getElementById('aiPerPage')?.value || '10';
    try { localStorage.setItem(AI_PER_KEY, v); } catch (e) {}
    applyAiFilters(true);
}
function setAiTab(tab, keepPage = false) {
    aiTab = tab;
    document.querySelectorAll('.ai-tab').forEach(btn => {
        const active = btn.dataset.aiTab === tab;
        btn.className = 'ai-tab px-3.5 py-2 rounded-xl text-xs font-black uppercase tracking-wider border transition-all flex items-center gap-2 ' + (active ? 'bg-slate-900 text-white border-slate-900 shadow-sm' : 'bg-white text-slate-600 border-slate-200 hover:bg-slate-50');
        const c = btn.querySelector('.ai-tab-count');
        if (c) c.className = 'ai-tab-count px-2 py-0.5 rounded-full text-[10px] ' + (active ? 'bg-white/20 text-white' : 'bg-slate-100 text-slate-700');
    });
    applyAiFilters(!keepPage);
}
function resetAiFilters() {
    const q = document.getElementById('aiSearchInput');
    const d = document.getElementById('aiDocFilter');
    const p = document.getElementById('aiProgramFilter');
    if (q) q.value = '';
    if (d) d.value = '';
    if (p) p.value = '';
    setAiTab('all');
}
function applyAiFilters(resetPage = false) {
    const rows = Array.from(document.querySelectorAll('#aiTableBody .ai-row'));
    if (!rows.length) return;
    if (resetPage) aiPage = 1;
    const q = (document.getElementById('aiSearchInput')?.value || '').trim().toLowerCase();
    const doc = document.getElementById('aiDocFilter')?.value || '';
    const prog = (document.getElementById('aiProgramFilter')?.value || '').trim();
    const perRaw = document.getElementById('aiPerPage')?.value || '10';

    const matched = rows.filter(r => {
        if (aiTab === 'open' && r.dataset.open !== '1') return false;
        if (aiTab !== 'all' && aiTab !== 'open' && r.dataset.status !== aiTab) return false;
        if (doc && r.dataset.doc !== doc) return false;
        if (prog.startsWith('college:') && r.dataset.college !== prog.slice(8)) return false;
        if (prog.startsWith('program:') && r.dataset.programId !== prog.slice(8)) return false;
        if (q && !(r.dataset.search || '').includes(q)) return false;
        return true;
    });
    aiFilteredIds = matched.map(r => Number(r.dataset.id));
    rows.forEach(r => r.style.display = 'none');

    const total = matched.length;
    document.getElementById('aiTableCard')?.classList.toggle('hidden', total === 0);
    document.getElementById('aiNoMatch')?.classList.toggle('hidden', total > 0);
    document.getElementById('aiPaginationWrap')?.classList.toggle('hidden', total === 0);
    try { sessionStorage.setItem(AI_STATE_KEY, JSON.stringify({ tab: aiTab, page: aiPage, q, doc, prog })); } catch (e) {}
    if (!total) return;

    const per = perRaw === 'all' ? total : (parseInt(perRaw, 10) || 10);
    const pages = Math.max(1, Math.ceil(total / per));
    if (aiPage > pages) aiPage = pages;
    const start = (aiPage - 1) * per, end = Math.min(start + per, total);
    matched.slice(start, end).forEach(r => r.style.display = '');
    document.getElementById('aiPageInfo').textContent = `Showing ${start + 1}–${end} of ${total} record${total === 1 ? '' : 's'}`;

    const box = document.getElementById('aiPaginationBtns');
    if (pages <= 1) { box.innerHTML = ''; return; }
    let html = `<button type="button" onclick="goAiPage(${aiPage - 1})" ${aiPage === 1 ? 'disabled' : ''} class="w-9 h-9 rounded-xl font-black text-xs flex items-center justify-center ${aiPage === 1 ? 'bg-slate-100 text-slate-400 cursor-not-allowed' : 'bg-white border border-slate-200 text-slate-700 hover:bg-slate-100'}">&larr;</button>`;
    for (let i = 1; i <= pages; i++) {
        if (i === 1 || i === pages || Math.abs(i - aiPage) <= 1) {
            html += `<button type="button" onclick="goAiPage(${i})" class="w-9 h-9 rounded-xl font-black text-xs flex items-center justify-center ${i === aiPage ? 'bg-blue-600 text-white' : 'bg-white border border-slate-200 text-slate-700 hover:bg-slate-100'}">${i}</button>`;
        } else if (Math.abs(i - aiPage) === 2) {
            html += `<span class="w-7 h-9 flex items-center justify-center text-slate-400 font-bold">…</span>`;
        }
    }
    html += `<button type="button" onclick="goAiPage(${aiPage + 1})" ${aiPage === pages ? 'disabled' : ''} class="w-9 h-9 rounded-xl font-black text-xs flex items-center justify-center ${aiPage === pages ? 'bg-slate-100 text-slate-400 cursor-not-allowed' : 'bg-white border border-slate-200 text-slate-700 hover:bg-slate-100'}">&rarr;</button>`;
    box.innerHTML = html;
}
function goAiPage(p) { aiPage = Math.max(1, p); applyAiFilters(false); }

function openAiModal(id) {
    const item = AI_DATA[id];
    if (!item) return;
    aiModalId = Number(id);
    const confEl = document.getElementById('aiModalConfidence');
    confEl.textContent = `${item.confidence.toFixed(1)}% confidence`;
    confEl.className = 'px-2.5 py-0.5 rounded-full text-[10px] font-black uppercase ' + (item.confidence < 80 ? 'bg-amber-100 text-amber-800' : 'bg-blue-50 text-blue-700');
    document.getElementById('aiModalStatus').textContent = item.reviewStatus;
    document.getElementById('aiModalTitle').textContent = item.studentName + (item.studentId ? ` (${item.studentId})` : '');
    document.getElementById('aiModalSub').textContent = `${item.scholarshipName} · ${item.sourceDocument}` + (item.createdDisplay ? ` · ${item.createdDisplay}` : '');
    document.getElementById('aiModalExplanation').textContent = item.explanation;

    const fieldsWrap = document.getElementById('aiModalFieldsWrap');
    const fieldsEl = document.getElementById('aiModalFields');
    fieldsEl.innerHTML = '';
    if (item.fields && item.fields.length) {
        fieldsWrap.classList.remove('hidden');
        item.fields.forEach(f => {
            const card = document.createElement('div');
            card.className = 'bg-blue-50 border border-blue-100 rounded-xl p-3 text-xs';
            const lbl = document.createElement('p');
            lbl.className = 'font-black text-slate-900';
            lbl.textContent = `${f.label || 'Extracted field'}: ${f.value ?? 'N/A'}`;
            const src = document.createElement('p');
            src.className = 'text-[11px] text-blue-700 mt-1';
            src.textContent = `${f.source_document || item.sourceDocument} → ${f.source_field || 'unspecified'} · ${Number(f.confidence || 0).toFixed(1)}%`;
            card.append(lbl, src);
            fieldsEl.appendChild(card);
        });
    } else {
        fieldsWrap.classList.add('hidden');
    }

    const failsWrap = document.getElementById('aiModalFailsWrap');
    const failsEl = document.getElementById('aiModalFails');
    failsEl.innerHTML = '';
    if (item.fails && item.fails.length) {
        failsWrap.classList.remove('hidden');
        item.fails.forEach(fail => {
            const p = document.createElement('p');
            p.textContent = `• ${fail.criterion || 'Criterion'} — ${fail.explanation || 'Not met'}`;
            failsEl.appendChild(p);
        });
    } else {
        failsWrap.classList.add('hidden');
    }

    const doneBox = document.getElementById('aiModalDoneBox');
    const formEl = document.getElementById('aiModalForm');
    if (item.open) {
        doneBox.classList.add('hidden');
        formEl.classList.remove('hidden');
        document.getElementById('aiFormId').value = String(item.id);
        document.getElementById('aiFormDecision').value = '';
        document.getElementById('aiFormReason').value = '';
    } else {
        doneBox.classList.remove('hidden');
        formEl.classList.add('hidden');
        document.getElementById('aiModalManualDecision').textContent = item.manualDecision || item.reviewStatus;
        document.getElementById('aiModalOverrideReason').textContent = item.overrideReason || '—';
    }

    const idx = aiFilteredIds.indexOf(aiModalId);
    const prev = document.getElementById('aiModalPrev'), next = document.getElementById('aiModalNext');
    document.getElementById('aiModalPos').textContent = (idx >= 0 && aiFilteredIds.length > 1) ? `· ${idx + 1} / ${aiFilteredIds.length}` : '';
    prev.disabled = idx <= 0; next.disabled = idx < 0 || idx >= aiFilteredIds.length - 1;
    prev.classList.toggle('opacity-40', prev.disabled); next.classList.toggle('opacity-40', next.disabled);

    document.getElementById('aiReviewModal').classList.remove('hidden');
    document.body.style.overflow = 'hidden';
}
function stepAiModal(d) {
    const idx = aiFilteredIds.indexOf(aiModalId);
    if (idx >= 0 && idx + d >= 0 && idx + d < aiFilteredIds.length) openAiModal(aiFilteredIds[idx + d]);
}
function closeAiModal() {
    document.getElementById('aiReviewModal')?.classList.add('hidden');
    document.body.style.overflow = '';
    aiModalId = null;
}
document.addEventListener('keydown', e => { if (aiModalId !== null && e.key === 'Escape') closeAiModal(); });
document.addEventListener('DOMContentLoaded', () => {
    const perSel = document.getElementById('aiPerPage');
    if (perSel) { try { const p = localStorage.getItem(AI_PER_KEY); if (p && ['5','10','20','all'].includes(p)) perSel.value = p; } catch (e) {} }
    let s = null; try { s = JSON.parse(sessionStorage.getItem(AI_STATE_KEY) || 'null'); } catch (e) {}
    if (s) {
        if (s.q) document.getElementById('aiSearchInput').value = s.q;
        if (s.doc) document.getElementById('aiDocFilter').value = s.doc;
        if (s.prog && document.getElementById('aiProgramFilter')) document.getElementById('aiProgramFilter').value = s.prog;
        if (s.page) aiPage = Math.max(1, parseInt(s.page, 10) || 1);
        setAiTab(s.tab || 'all', true);
    } else {
        setAiTab('all');
    }
});
</script>
