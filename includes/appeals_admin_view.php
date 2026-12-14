<?php
require_once __DIR__ . '/appeals.php';
require_once __DIR__ . '/colleges.php';

$role = $_SESSION['role'] ?? '';
$user_id = (int) ($_SESSION['user_id'] ?? 0);
$where = '1=1';
$params = [];
if ($role === 'Internal_Admin') {
    $where = "(creator.Role IS NULL OR creator.Role IN ('Internal_Admin', 'Super_Admin'))";
} elseif ($role === 'External_Admin') {
    $where = 's.CreatedBy = ?';
    $params[] = $user_id;
}

$stmt = $pdo->prepare("
    SELECT ap.*, a.Status AS ApplicationStatus, s.ScholarshipID, s.Name AS ScholarshipName,
           u.StudentID_Num AS StudentID, u.FirstName, u.LastName, u.ProgramID, u.Major, p.ProgramName,
           reviewer.FirstName AS ReviewerFirstName, reviewer.LastName AS ReviewerLastName
    FROM application_appeals ap
    JOIN application a ON a.ApplicationID = ap.ApplicationID
    JOIN scholarship s ON s.ScholarshipID = a.ScholarshipID
    JOIN users u ON u.UserID = ap.ApplicantID
    LEFT JOIN program p ON p.ProgramID = u.ProgramID
    LEFT JOIN users creator ON creator.UserID = s.CreatedBy
    LEFT JOIN users reviewer ON reviewer.UserID = ap.ReviewedBy
    WHERE $where
    ORDER BY FIELD(ap.Status, 'Submitted', 'Under Review', 'Approved', 'Denied'), ap.SubmittedAt DESC
");
$stmt->execute($params);
$appeals = $stmt->fetchAll(PDO::FETCH_ASSOC);

$documents = [];
$status_counts = [
    'all'          => count($appeals),
    'open'         => 0,
    'Submitted'    => 0,
    'Under Review' => 0,
    'Approved'     => 0,
    'Denied'       => 0,
];
$scholarship_options = [];

foreach ($appeals as $ap) {
    $st = (string) ($ap['Status'] ?? '');
    if (isset($status_counts[$st])) {
        $status_counts[$st]++;
    }
    if (in_array($st, ['Submitted', 'Under Review'], true)) {
        $status_counts['open']++;
    }
    $sid = (int) ($ap['ScholarshipID'] ?? 0);
    if ($sid > 0 && !isset($scholarship_options[$sid])) {
        $scholarship_options[$sid] = (string) $ap['ScholarshipName'];
    }
}
asort($scholarship_options, SORT_NATURAL | SORT_FLAG_CASE);

if ($appeals) {
    $ids = array_map('intval', array_column($appeals, 'AppealID'));
    $doc_stmt = $pdo->query("SELECT * FROM appeal_documents WHERE AppealID IN (" . implode(',', $ids) . ") ORDER BY UploadedAt");
    foreach ($doc_stmt->fetchAll(PDO::FETCH_ASSOC) as $document) {
        $documents[(int) $document['AppealID']][] = $document;
    }
}

$appeals_payload = [];
foreach ($appeals as $ap) {
    $aid = (int) $ap['AppealID'];
    $apDocs = [];
    foreach ($documents[$aid] ?? [] as $doc) {
        $apDocs[] = [
            'name' => (string) ($doc['OriginalFileName'] ?? 'Attachment'),
            'url'  => appealDocumentUrl((string) $doc['FilePath']),
        ];
    }
    $submittedTs = strtotime((string) $ap['SubmittedAt']) ?: 0;
    $appeals_payload[$aid] = [
        'id'               => $aid,
        'applicationId'    => (int) $ap['ApplicationID'],
        'status'           => (string) $ap['Status'],
        'statusClass'      => appealStatusClass((string) $ap['Status']),
        'final'            => in_array($ap['Status'], ['Approved', 'Denied'], true),
        'studentName'      => trim(($ap['FirstName'] ?? '') . ' ' . ($ap['LastName'] ?? '')),
        'studentId'        => (string) ($ap['StudentID'] ?? ''),
        'scholarshipName'  => (string) ($ap['ScholarshipName'] ?? ''),
        'reason'           => (string) ($ap['AppealReason'] ?? ''),
        'submittedDisplay' => $submittedTs ? date('M d, Y g:i A', $submittedTs) : '',
        'deadlineDisplay'  => !empty($ap['Deadline']) ? date('M d, Y g:i A', strtotime((string) $ap['Deadline'])) : '',
        'reviewerComments' => (string) ($ap['ReviewerComments'] ?? ''),
        'finalResolution'  => (string) ($ap['FinalResolution'] ?? ''),
        'resolvedDisplay'  => !empty($ap['ResolvedAt']) ? date('M d, Y g:i A', strtotime((string) $ap['ResolvedAt'])) : '',
        'reviewerName'     => trim(($ap['ReviewerFirstName'] ?? '') . ' ' . ($ap['ReviewerLastName'] ?? '')),
        'documents'        => $apDocs,
    ];
}
?>
<main class="flex-1 p-5 lg:p-10 lg:ml-72 bg-slate-50/50 min-h-screen transition-all duration-300">
    <header class="mb-6 flex flex-col md:flex-row md:items-end justify-between gap-4">
        <div>
            <p class="text-xs font-black text-blue-600 uppercase tracking-[0.25em]">Formal Review</p>
            <h2 class="text-3xl lg:text-4xl font-black text-slate-900 mt-1">Application Appeals</h2>
            <p class="text-slate-500 font-medium mt-1">Compact one-line queue with modal review so large appeal lists stay fast and clean.</p>
        </div>
        <?php if ($appeals): ?>
        <div class="flex items-center gap-2.5 shrink-0">
            <div class="flex items-center gap-2 bg-white px-3.5 py-2 rounded-xl border border-slate-200 shadow-sm">
                <span class="text-[11px] font-black text-slate-500 uppercase tracking-widest">Show:</span>
                <select id="appealsPerPage" onchange="onAppealsPerPageChange()" class="bg-slate-50 border border-slate-200 text-slate-900 text-sm font-bold rounded-lg px-2.5 py-1 outline-none cursor-pointer">
                    <option value="5">5</option>
                    <option value="10" selected>10</option>
                    <option value="20">20</option>
                    <option value="all">All</option>
                </select>
            </div>
        </div>
        <?php endif; ?>
    </header>

    <?php if (isset($_SESSION['success'])): ?>
        <div class="bg-green-50 border border-green-200 text-green-700 p-4 rounded-2xl mb-6 font-bold text-sm flex items-center gap-2">
            ✅ <?= flashHtml($_SESSION['success']); unset($_SESSION['success']); ?>
        </div>
    <?php endif; ?>
    <?php if (isset($_SESSION['error'])): ?>
        <div class="bg-red-50 border border-red-200 text-red-700 p-4 rounded-2xl mb-6 font-bold text-sm flex items-center gap-2">
            ⚠️ <?= flashHtml($_SESSION['error']); unset($_SESSION['error']); ?>
        </div>
    <?php endif; ?>

    <?php if (!$appeals): ?>
        <div class="bg-white border border-slate-200 rounded-[2rem] p-12 text-center shadow-sm">
            <div class="text-4xl mb-4">⚖️</div>
            <h3 class="text-xl font-black text-slate-900">No appeals found</h3>
            <p class="text-slate-500 mt-2">New appeals within your decision authority will appear here.</p>
        </div>
    <?php else: ?>
    <!-- STATUS QUICK TABS & FILTER TOOLBAR -->
    <div class="bg-white border border-slate-200 rounded-[1.5rem] p-4 lg:p-5 shadow-sm mb-5 space-y-4">
        <div class="flex flex-wrap items-center gap-2" id="appealStatusTabs">
            <?php
            $tabs = [
                'all'          => ['label' => 'All Appeals',  'count' => $status_counts['all']],
                'open'         => ['label' => 'Needs Review', 'count' => $status_counts['open']],
                'Submitted'    => ['label' => 'Submitted',    'count' => $status_counts['Submitted']],
                'Under Review' => ['label' => 'Under Review', 'count' => $status_counts['Under Review']],
                'Approved'     => ['label' => 'Approved',     'count' => $status_counts['Approved']],
                'Denied'       => ['label' => 'Denied',       'count' => $status_counts['Denied']],
            ];
            foreach ($tabs as $key => $t):
            ?>
            <button type="button"
                    data-status-tab="<?= htmlspecialchars($key) ?>"
                    onclick="setAppealStatusTab('<?= htmlspecialchars($key) ?>')"
                    class="appeal-tab px-3.5 py-2 rounded-xl text-xs font-black uppercase tracking-wider border transition-all flex items-center gap-2">
                <span><?= htmlspecialchars($t['label']) ?></span>
                <span class="appeal-tab-count px-2 py-0.5 rounded-full text-[10px] bg-slate-100 text-slate-700"><?= (int) $t['count'] ?></span>
            </button>
            <?php endforeach; ?>
        </div>

        <div class="grid grid-cols-1 md:grid-cols-12 gap-3 items-center">
            <div class="md:col-span-4">
                <input type="search" id="appealSearchInput" oninput="applyAppealFilters(true)" placeholder="Search student name, ID, App #, scholarship, or reason..." class="w-full h-11 bg-slate-50 border border-slate-200 rounded-xl px-4 text-sm font-semibold text-slate-800 outline-none focus:border-blue-500 transition-all">
            </div>
            <div class="md:col-span-3">
                <select id="appealScholarshipFilter" onchange="applyAppealFilters(true)" class="w-full h-11 bg-slate-50 border border-slate-200 rounded-xl px-3.5 text-sm font-bold text-slate-800 outline-none focus:border-blue-500 cursor-pointer">
                    <option value="">All Scholarships (<?= count($scholarship_options) ?>)</option>
                    <?php foreach ($scholarship_options as $sid => $sname): ?>
                        <option value="<?= (int) $sid ?>"><?= htmlspecialchars($sname) ?></option>
                    <?php endforeach; ?>
                </select>
            </div>
            <div class="md:col-span-2">
                <select id="appealProgramFilter" onchange="applyAppealFilters(true)" aria-label="Filter by College or Program" class="w-full h-11 bg-slate-50 border border-slate-200 rounded-xl px-3.5 text-sm font-bold text-slate-800 outline-none focus:border-blue-500 cursor-pointer">
                    <?= renderCollegeProgramOptions($pdo, '', [], 'All Colleges & Programs') ?>
                </select>
            </div>
            <div class="md:col-span-2">
                <select id="appealSortOrder" onchange="applyAppealFilters(true)" class="w-full h-11 bg-slate-50 border border-slate-200 rounded-xl px-3.5 text-sm font-bold text-slate-800 outline-none focus:border-blue-500 cursor-pointer">
                    <option value="priority">Action Needed First</option>
                    <option value="newest">Newest Filed</option>
                    <option value="oldest">Oldest Filed</option>
                    <option value="deadline">Soonest Deadline</option>
                </select>
            </div>
            <div class="md:col-span-1">
                <button type="button" onclick="resetAppealFilters()" class="w-full h-11 bg-slate-100 hover:bg-slate-200 text-slate-700 rounded-xl font-black text-xs uppercase tracking-widest transition-all" title="Reset all filters">
                    Reset
                </button>
            </div>
        </div>
    </div>

    <!-- COMPACT ONE-LINE APPEALS TABLE -->
    <div id="appealsTableCard" class="bg-white border border-slate-200 rounded-[1.5rem] shadow-sm overflow-hidden">
        <div class="overflow-x-auto">
            <table class="no-datatable w-full text-sm min-w-[860px] border-collapse">
                <thead>
                    <tr class="bg-slate-50 border-b border-slate-200 text-[10px] font-black text-slate-500 uppercase tracking-widest text-left">
                        <th class="px-4 py-3 whitespace-nowrap">Status</th>
                        <th class="px-4 py-3 whitespace-nowrap">Student</th>
                        <th class="px-4 py-3 whitespace-nowrap">Scholarship / App #</th>
                        <th class="px-4 py-3">Appeal Summary</th>
                        <th class="px-4 py-3 whitespace-nowrap text-center">Docs</th>
                        <th class="px-4 py-3 whitespace-nowrap">Filed</th>
                        <th class="px-4 py-3 whitespace-nowrap text-right">Action</th>
                    </tr>
                </thead>
                <tbody id="appealsTableBody" class="divide-y divide-slate-100">
                    <?php foreach ($appeals as $appeal):
                        $aid = (int) $appeal['AppealID'];
                        $final = in_array($appeal['Status'], ['Approved', 'Denied'], true);
                        $docCount = count($documents[$aid] ?? []);
                        $priorityRank = match ($appeal['Status']) {
                            'Submitted'    => 1,
                            'Under Review' => 2,
                            'Approved'     => 3,
                            'Denied'       => 4,
                            default        => 5,
                        };
                        $searchBlob = mb_strtolower(
                            trim(($appeal['FirstName'] ?? '') . ' ' . ($appeal['LastName'] ?? '') . ' ' . ($appeal['StudentID'] ?? '') . ' #' . ($appeal['ApplicationID'] ?? '') . ' ' . ($appeal['ScholarshipName'] ?? '') . ' ' . ($appeal['AppealReason'] ?? '')),
                            'UTF-8'
                        );
                        $submittedTs = strtotime((string) $appeal['SubmittedAt']) ?: 0;
                        $deadlineTs  = !empty($appeal['Deadline']) ? (strtotime((string) $appeal['Deadline']) ?: 9999999999) : 9999999999;
                        $oneLineReason = preg_replace('/\s+/', ' ', trim((string) $appeal['AppealReason']));
                        $apProgName = (string) ($appeal['ProgramName'] ?: ($appeal['Major'] ?? ''));
                        $apCollege  = collegeCodeForProgram($apProgName);
                    ?>
                    <tr class="appeal-row hover:bg-blue-50/40 transition-colors cursor-pointer"
                        onclick="openAppealModal(<?= $aid ?>)"
                        data-appeal-id="<?= $aid ?>"
                        data-status="<?= htmlspecialchars($appeal['Status']) ?>"
                        data-open="<?= $final ? '0' : '1' ?>"
                        data-scholarship-id="<?= (int) $appeal['ScholarshipID'] ?>"
                        data-program-id="<?= (int) ($appeal['ProgramID'] ?? 0) ?>"
                        data-college="<?= htmlspecialchars($apCollege) ?>"
                        data-search="<?= htmlspecialchars($searchBlob) ?>"
                        data-priority="<?= $priorityRank ?>"
                        data-submitted="<?= $submittedTs ?>"
                        data-deadline="<?= $deadlineTs ?>">
                        <td class="px-4 py-3 whitespace-nowrap">
                            <span class="inline-block px-2.5 py-0.5 rounded-full border text-[10px] font-black uppercase tracking-wider <?= appealStatusClass($appeal['Status']) ?>">
                                <?= htmlspecialchars($appeal['Status']) ?>
                            </span>
                        </td>
                        <td class="px-4 py-3 whitespace-nowrap">
                            <span class="font-black text-slate-900"><?= htmlspecialchars($appeal['FirstName'] . ' ' . $appeal['LastName']) ?></span>
                            <?php if (!empty($appeal['StudentID'])): ?>
                                <span class="text-xs font-semibold text-slate-400 ml-1.5"><?= htmlspecialchars($appeal['StudentID']) ?></span>
                            <?php endif; ?>
                        </td>
                        <td class="px-4 py-3 whitespace-nowrap max-w-[240px]">
                            <div class="truncate font-bold text-slate-700" title="<?= htmlspecialchars($appeal['ScholarshipName']) ?> (App #<?= (int) $appeal['ApplicationID'] ?>)">
                                <?= htmlspecialchars($appeal['ScholarshipName']) ?>
                                <span class="text-xs font-semibold text-slate-400 ml-1">#<?= (int) $appeal['ApplicationID'] ?></span>
                            </div>
                        </td>
                        <td class="px-4 py-3 max-w-[260px]">
                            <div class="truncate text-xs text-slate-500" title="<?= htmlspecialchars($oneLineReason) ?>">
                                <?= htmlspecialchars($oneLineReason) ?>
                            </div>
                        </td>
                        <td class="px-4 py-3 whitespace-nowrap text-center">
                            <?php if ($docCount > 0): ?>
                                <span class="inline-flex items-center gap-1 px-2 py-0.5 rounded-lg bg-blue-50 text-blue-700 text-[11px] font-black">📎 <?= $docCount ?></span>
                            <?php else: ?>
                                <span class="text-xs text-slate-300 font-bold">—</span>
                            <?php endif; ?>
                        </td>
                        <td class="px-4 py-3 whitespace-nowrap text-xs font-bold text-slate-500">
                            <?= $submittedTs ? date('M d, Y', $submittedTs) : '—' ?>
                        </td>
                        <td class="px-4 py-3 whitespace-nowrap text-right">
                            <button type="button"
                                    onclick="event.stopPropagation(); openAppealModal(<?= $aid ?>)"
                                    class="<?= $final ? 'bg-slate-100 hover:bg-slate-200 text-slate-700' : 'bg-slate-900 hover:bg-blue-600 text-white' ?> px-3.5 py-1.5 rounded-lg text-[11px] font-black uppercase tracking-wider transition-all">
                                <?= $final ? 'View' : 'Review' ?>
                            </button>
                        </td>
                    </tr>
                    <?php endforeach; ?>
                </tbody>
            </table>
        </div>
    </div>

    <!-- EMPTY FILTER STATE -->
    <div id="appealsNoMatch" class="hidden bg-white border border-slate-200 rounded-[2rem] p-12 text-center shadow-sm mt-4">
        <div class="text-4xl mb-3">🔍</div>
        <h3 class="text-lg font-black text-slate-900">No appeals match your filters</h3>
        <p class="text-sm text-slate-500 mt-1 mb-5">Try clearing your search term or switching back to All Appeals.</p>
        <button type="button" onclick="resetAppealFilters()" class="bg-slate-900 hover:bg-blue-600 text-white px-6 py-2.5 rounded-xl font-black text-xs uppercase tracking-widest transition-all">
            Reset Filters
        </button>
    </div>

    <!-- PAGINATION BAR -->
    <div id="appealsPaginationWrap" class="flex flex-col items-center justify-center mt-6 gap-2.5 bg-white border border-slate-200 rounded-2xl px-5 py-4 shadow-sm text-center">
        <div id="appealsPaginationBtns" class="flex flex-wrap items-center justify-center gap-1.5"></div>
        <div id="appealsPageInfo" class="text-[11px] font-black text-slate-500 uppercase tracking-widest"></div>
    </div>
    <?php endif; ?>
</main>

<!-- APPEAL REVIEW / DETAILS MODAL -->
<div id="appealModal" class="hidden fixed inset-0 z-[100] bg-slate-900/60 backdrop-blur-sm flex items-center justify-center p-4" role="dialog" aria-modal="true" aria-labelledby="appealModalTitle" onclick="if (event.target === this) closeAppealModal()">
    <div class="bg-white border border-slate-200 rounded-[1.75rem] shadow-2xl w-full max-w-3xl max-h-[90vh] flex flex-col overflow-hidden">
        <!-- Modal Header -->
        <div class="px-6 py-5 border-b border-slate-200 flex items-start justify-between gap-4 bg-slate-50/70">
            <div class="min-w-0">
                <div class="flex flex-wrap items-center gap-2 mb-1.5">
                    <span id="appealModalStatus" class="inline-block px-2.5 py-0.5 rounded-full border text-[10px] font-black uppercase tracking-wider"></span>
                    <span id="appealModalAppNum" class="text-xs font-bold text-slate-400"></span>
                    <span id="appealModalQueuePos" class="text-[11px] font-black text-slate-400 uppercase tracking-wider"></span>
                </div>
                <h3 id="appealModalTitle" class="text-xl font-black text-slate-900 truncate"></h3>
                <p id="appealModalSubtitle" class="text-xs font-bold text-slate-500 mt-0.5 truncate"></p>
            </div>
            <div class="flex items-center gap-1.5 shrink-0">
                <button type="button" id="appealModalPrevBtn" onclick="stepAppealModal(-1)" title="Previous appeal" class="w-9 h-9 rounded-xl bg-white border border-slate-200 text-slate-600 hover:bg-slate-100 font-black text-sm flex items-center justify-center transition-all">&larr;</button>
                <button type="button" id="appealModalNextBtn" onclick="stepAppealModal(1)" title="Next appeal" class="w-9 h-9 rounded-xl bg-white border border-slate-200 text-slate-600 hover:bg-slate-100 font-black text-sm flex items-center justify-center transition-all">&rarr;</button>
                <button type="button" onclick="closeAppealModal()" aria-label="Close modal" class="w-9 h-9 rounded-xl bg-white border border-slate-200 text-slate-500 hover:bg-red-50 hover:text-red-600 hover:border-red-200 font-black text-base flex items-center justify-center transition-all ml-1">&times;</button>
            </div>
        </div>

        <!-- Modal Body -->
        <div class="p-6 overflow-y-auto space-y-5">
            <div class="grid md:grid-cols-2 gap-4">
                <div>
                    <h4 class="text-[11px] font-black text-slate-500 uppercase tracking-widest mb-2">Appeal Statement</h4>
                    <div id="appealModalReason" class="bg-slate-50 border border-slate-200 rounded-xl p-4 text-sm text-slate-700 whitespace-pre-wrap leading-relaxed max-h-56 overflow-y-auto"></div>
                </div>
                <div>
                    <h4 class="text-[11px] font-black text-slate-500 uppercase tracking-widest mb-2">Supporting Documents</h4>
                    <div id="appealModalDocs" class="space-y-2"></div>
                    <p id="appealModalMeta" class="text-xs font-bold text-slate-400 mt-3"></p>
                </div>
            </div>

            <!-- Read-only resolution (Approved / Denied) -->
            <div id="appealModalFinalBox" class="hidden grid md:grid-cols-2 gap-4 border-t border-slate-200 pt-5">
                <div class="bg-slate-50 border border-slate-200 rounded-xl p-4">
                    <p class="text-[11px] font-black text-slate-500 uppercase tracking-widest">Reviewer Comments</p>
                    <p id="appealModalFinalComments" class="text-sm text-slate-700 mt-2 whitespace-pre-wrap"></p>
                </div>
                <div class="bg-slate-50 border border-slate-200 rounded-xl p-4">
                    <p class="text-[11px] font-black text-slate-500 uppercase tracking-widest">Final Resolution</p>
                    <p id="appealModalFinalResolution" class="text-sm font-bold text-slate-800 mt-2 whitespace-pre-wrap"></p>
                    <p id="appealModalResolvedBy" class="text-xs text-slate-400 mt-2"></p>
                </div>
            </div>

            <!-- Review Decision Form (Submitted / Under Review) -->
            <form id="appealModalForm" action="../actions/process_appeal.php" method="POST" class="hidden border-t border-slate-200 pt-5 space-y-4" onsubmit="return validateAppealResolution(this);">
                <input type="hidden" name="action" value="review">
                <input type="hidden" name="appeal_id" id="appealFormId" value="">
                <div class="grid md:grid-cols-2 gap-4">
                    <div>
                        <label class="block text-[11px] font-black text-slate-500 uppercase tracking-widest mb-1.5">Decision</label>
                        <select name="status" id="appealFormStatus" required class="w-full h-11 px-3.5 bg-white border border-slate-200 rounded-xl font-bold text-sm text-slate-800 outline-none focus:border-blue-500 cursor-pointer">
                            <option value="Under Review">Under Review</option>
                            <option value="Approved">Approve Reconsideration</option>
                            <option value="Denied">Deny Appeal</option>
                        </select>
                    </div>
                    <div>
                        <label class="block text-[11px] font-black text-slate-500 uppercase tracking-widest mb-1.5">Reviewer Comments *</label>
                        <textarea name="reviewer_comments" id="appealFormComments" required rows="2" class="w-full p-3 bg-white border border-slate-200 rounded-xl text-sm text-slate-800 outline-none focus:border-blue-500" placeholder="Explain what was reviewed and any next steps..."></textarea>
                    </div>
                </div>
                <div>
                    <label class="block text-[11px] font-black text-slate-500 uppercase tracking-widest mb-1.5">Final Resolution <span class="normal-case text-slate-400">(required when approving or denying)</span></label>
                    <textarea name="final_resolution" id="appealFormResolution" rows="2" class="w-full p-3 bg-white border border-slate-200 rounded-xl text-sm text-slate-800 outline-none focus:border-blue-500" placeholder="State the final basis and outcome of this appeal..."></textarea>
                </div>
                <div class="flex items-center justify-end gap-2.5 pt-1">
                    <button type="button" onclick="closeAppealModal()" class="px-5 py-2.5 rounded-xl bg-slate-100 hover:bg-slate-200 text-slate-700 font-black text-xs uppercase tracking-widest transition-all">Cancel</button>
                    <button type="submit" class="bg-slate-900 hover:bg-blue-600 text-white px-6 py-2.5 rounded-xl font-black text-xs uppercase tracking-widest transition-all shadow-md active:scale-95">
                        Save Review Decision
                    </button>
                </div>
            </form>
        </div>
    </div>
</div>

<script id="appealsDataJson" type="application/json"><?= json_encode($appeals_payload, JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT) ?></script>
<script>
const APPEALS_DATA = JSON.parse(document.getElementById('appealsDataJson')?.textContent || '{}');
const APPEALS_STATE_KEY = 'scholarlink_appeals_state_' + location.pathname;
const APPEALS_PER_KEY   = 'scholarlink_appeals_per_page';

let activeAppealTab = 'all';
let appealCurrentPage = 1;
let filteredAppealIds = [];
let currentModalAppealId = null;

function saveAppealsState() {
    try {
        sessionStorage.setItem(APPEALS_STATE_KEY, JSON.stringify({
            tab: activeAppealTab,
            page: appealCurrentPage,
            q: document.getElementById('appealSearchInput')?.value || '',
            sch: document.getElementById('appealScholarshipFilter')?.value || '',
            prog: document.getElementById('appealProgramFilter')?.value || '',
            sort: document.getElementById('appealSortOrder')?.value || 'priority',
        }));
    } catch (e) {}
}

function onAppealsPerPageChange() {
    const val = document.getElementById('appealsPerPage')?.value || '10';
    try { localStorage.setItem(APPEALS_PER_KEY, val); } catch (e) {}
    applyAppealFilters(true);
}

function setAppealStatusTab(tab, keepPage = false) {
    activeAppealTab = tab;
    document.querySelectorAll('.appeal-tab').forEach(btn => {
        const active = btn.dataset.statusTab === tab;
        btn.className = 'appeal-tab px-3.5 py-2 rounded-xl text-xs font-black uppercase tracking-wider border transition-all flex items-center gap-2 ' + (
            active
                ? 'bg-slate-900 text-white border-slate-900 shadow-sm'
                : 'bg-white text-slate-600 border-slate-200 hover:bg-slate-50'
        );
        const badge = btn.querySelector('.appeal-tab-count');
        if (badge) {
            badge.className = 'appeal-tab-count px-2 py-0.5 rounded-full text-[10px] ' + (
                active ? 'bg-white/20 text-white' : 'bg-slate-100 text-slate-700'
            );
        }
    });
    applyAppealFilters(!keepPage);
}

function resetAppealFilters() {
    const q = document.getElementById('appealSearchInput');
    const sch = document.getElementById('appealScholarshipFilter');
    const prog = document.getElementById('appealProgramFilter');
    const sort = document.getElementById('appealSortOrder');
    if (q) q.value = '';
    if (sch) sch.value = '';
    if (prog) prog.value = '';
    if (sort) sort.value = 'priority';
    setAppealStatusTab('all');
}

function applyAppealFilters(resetPage = false) {
    const tbody = document.getElementById('appealsTableBody');
    if (!tbody) return;
    const rows = Array.from(tbody.querySelectorAll('.appeal-row'));
    if (!rows.length) return;

    if (resetPage) appealCurrentPage = 1;

    const query = (document.getElementById('appealSearchInput')?.value || '').trim().toLowerCase();
    const schId = document.getElementById('appealScholarshipFilter')?.value || '';
    const progVal = (document.getElementById('appealProgramFilter')?.value || '').trim();
    const sortBy = document.getElementById('appealSortOrder')?.value || 'priority';
    const perRaw = document.getElementById('appealsPerPage')?.value || '10';

    rows.sort((a, b) => {
        if (sortBy === 'newest') return Number(b.dataset.submitted) - Number(a.dataset.submitted);
        if (sortBy === 'oldest') return Number(a.dataset.submitted) - Number(b.dataset.submitted);
        if (sortBy === 'deadline') return Number(a.dataset.deadline) - Number(b.dataset.deadline);
        const pDiff = Number(a.dataset.priority) - Number(b.dataset.priority);
        return pDiff !== 0 ? pDiff : (Number(b.dataset.submitted) - Number(a.dataset.submitted));
    });
    rows.forEach(r => tbody.appendChild(r));

    const matched = rows.filter(row => {
        const st = row.dataset.status || '';
        if (activeAppealTab === 'open' && row.dataset.open !== '1') return false;
        if (activeAppealTab !== 'all' && activeAppealTab !== 'open' && st !== activeAppealTab) return false;
        if (schId && row.dataset.scholarshipId !== schId) return false;
        if (progVal.startsWith('college:') && row.dataset.college !== progVal.slice(8)) return false;
        if (progVal.startsWith('program:') && row.dataset.programId !== progVal.slice(8)) return false;
        if (query && !(row.dataset.search || '').includes(query)) return false;
        return true;
    });

    filteredAppealIds = matched.map(r => Number(r.dataset.appealId));
    rows.forEach(r => { r.style.display = 'none'; });

    const total = matched.length;
    const tableCard = document.getElementById('appealsTableCard');
    const noMatch = document.getElementById('appealsNoMatch');
    const pagWrap = document.getElementById('appealsPaginationWrap');
    if (tableCard) tableCard.classList.toggle('hidden', total === 0);
    if (noMatch) noMatch.classList.toggle('hidden', total > 0);
    if (pagWrap) pagWrap.classList.toggle('hidden', total === 0);

    saveAppealsState();
    if (total === 0) return;

    const perPage = perRaw === 'all' ? total : (parseInt(perRaw, 10) || 10);
    const totalPages = Math.max(1, Math.ceil(total / perPage));
    if (appealCurrentPage > totalPages) appealCurrentPage = totalPages;

    const start = (appealCurrentPage - 1) * perPage;
    const end = Math.min(start + perPage, total);
    matched.slice(start, end).forEach(r => { r.style.display = ''; });

    const info = document.getElementById('appealsPageInfo');
    if (info) info.textContent = `Showing ${start + 1}–${end} of ${total} appeal${total === 1 ? '' : 's'}`;

    const btnBox = document.getElementById('appealsPaginationBtns');
    if (btnBox) {
        if (totalPages <= 1) {
            btnBox.innerHTML = '';
        } else {
            let html = `<button type="button" onclick="goAppealPage(${appealCurrentPage - 1})" ${appealCurrentPage === 1 ? 'disabled' : ''} class="w-9 h-9 rounded-xl font-black text-xs flex items-center justify-center transition-all ${appealCurrentPage === 1 ? 'bg-slate-100 text-slate-400 cursor-not-allowed' : 'bg-white border border-slate-200 text-slate-700 hover:bg-slate-100'}">&larr;</button>`;
            for (let i = 1; i <= totalPages; i++) {
                if (i === 1 || i === totalPages || Math.abs(i - appealCurrentPage) <= 1) {
                    html += `<button type="button" onclick="goAppealPage(${i})" class="w-9 h-9 rounded-xl font-black text-xs flex items-center justify-center transition-all ${i === appealCurrentPage ? 'bg-blue-600 text-white shadow-sm' : 'bg-white border border-slate-200 text-slate-700 hover:bg-slate-100'}">${i}</button>`;
                } else if (i === appealCurrentPage - 2 || i === appealCurrentPage + 2) {
                    html += `<span class="w-7 h-9 flex items-center justify-center text-slate-400 font-bold">…</span>`;
                }
            }
            html += `<button type="button" onclick="goAppealPage(${appealCurrentPage + 1})" ${appealCurrentPage === totalPages ? 'disabled' : ''} class="w-9 h-9 rounded-xl font-black text-xs flex items-center justify-center transition-all ${appealCurrentPage === totalPages ? 'bg-slate-100 text-slate-400 cursor-not-allowed' : 'bg-white border border-slate-200 text-slate-700 hover:bg-slate-100'}">&rarr;</button>`;
            btnBox.innerHTML = html;
        }
    }
    saveAppealsState();
}

function goAppealPage(page) {
    appealCurrentPage = Math.max(1, page);
    applyAppealFilters(false);
    document.getElementById('appealsTableCard')?.scrollIntoView({ behavior: 'smooth', block: 'start' });
}

function openAppealModal(appealId) {
    const ap = APPEALS_DATA[appealId];
    if (!ap) return;
    currentModalAppealId = Number(appealId);

    const statusEl = document.getElementById('appealModalStatus');
    statusEl.textContent = ap.status;
    statusEl.className = 'inline-block px-2.5 py-0.5 rounded-full border text-[10px] font-black uppercase tracking-wider ' + ap.statusClass;

    document.getElementById('appealModalAppNum').textContent = `App #${ap.applicationId}`;
    document.getElementById('appealModalTitle').textContent = ap.studentName + (ap.studentId ? ` (${ap.studentId})` : '');
    document.getElementById('appealModalSubtitle').textContent = `${ap.scholarshipName} · Filed ${ap.submittedDisplay}`;
    document.getElementById('appealModalReason').textContent = ap.reason;

    const docsEl = document.getElementById('appealModalDocs');
    docsEl.innerHTML = '';
    if (ap.documents && ap.documents.length) {
        ap.documents.forEach(doc => {
            const a = document.createElement('a');
            a.href = doc.url;
            a.target = '_blank';
            a.rel = 'noopener';
            a.className = 'block p-3 bg-slate-50 border border-slate-200 rounded-xl text-xs font-bold text-blue-600 hover:bg-blue-50 transition-colors truncate';
            a.textContent = '📎 ' + doc.name;
            docsEl.appendChild(a);
        });
    } else {
        const p = document.createElement('p');
        p.className = 'text-xs text-slate-400 italic bg-slate-50 border border-slate-200 rounded-xl p-3.5';
        p.textContent = 'No supporting documents attached.';
        docsEl.appendChild(p);
    }

    document.getElementById('appealModalMeta').textContent = ap.deadlineDisplay ? `Appeal deadline: ${ap.deadlineDisplay}` : '';

    const finalBox = document.getElementById('appealModalFinalBox');
    const formEl = document.getElementById('appealModalForm');
    if (ap.final) {
        finalBox.classList.remove('hidden');
        formEl.classList.add('hidden');
        document.getElementById('appealModalFinalComments').textContent = ap.reviewerComments || '—';
        document.getElementById('appealModalFinalResolution').textContent = ap.finalResolution || '—';
        const by = (ap.resolvedDisplay ? `Resolved ${ap.resolvedDisplay}` : 'Resolved') + (ap.reviewerName ? ` by ${ap.reviewerName}` : '');
        document.getElementById('appealModalResolvedBy').textContent = by;
    } else {
        finalBox.classList.add('hidden');
        formEl.classList.remove('hidden');
        document.getElementById('appealFormId').value = String(ap.id);
        document.getElementById('appealFormStatus').value = ap.status === 'Under Review' ? 'Under Review' : 'Under Review';
        document.getElementById('appealFormComments').value = ap.reviewerComments || '';
        document.getElementById('appealFormResolution').value = '';
    }

    // Queue position & Prev/Next controls
    const idx = filteredAppealIds.indexOf(currentModalAppealId);
    const posEl = document.getElementById('appealModalQueuePos');
    const prevBtn = document.getElementById('appealModalPrevBtn');
    const nextBtn = document.getElementById('appealModalNextBtn');
    if (idx >= 0 && filteredAppealIds.length > 1) {
        posEl.textContent = `· ${idx + 1} / ${filteredAppealIds.length}`;
        prevBtn.disabled = idx === 0;
        nextBtn.disabled = idx === filteredAppealIds.length - 1;
        prevBtn.classList.toggle('opacity-40', idx === 0);
        nextBtn.classList.toggle('opacity-40', idx === filteredAppealIds.length - 1);
    } else {
        posEl.textContent = '';
        prevBtn.disabled = true;
        nextBtn.disabled = true;
        prevBtn.classList.add('opacity-40');
        nextBtn.classList.add('opacity-40');
    }

    document.getElementById('appealModal').classList.remove('hidden');
    document.body.style.overflow = 'hidden';
}

function stepAppealModal(delta) {
    const idx = filteredAppealIds.indexOf(currentModalAppealId);
    if (idx < 0) return;
    const nextIdx = idx + delta;
    if (nextIdx >= 0 && nextIdx < filteredAppealIds.length) {
        openAppealModal(filteredAppealIds[nextIdx]);
    }
}

function closeAppealModal() {
    document.getElementById('appealModal')?.classList.add('hidden');
    document.body.style.overflow = '';
    currentModalAppealId = null;
}

function validateAppealResolution(form) {
    const status = form.querySelector('[name="status"]').value;
    const resolution = form.querySelector('[name="final_resolution"]');
    if ((status === 'Approved' || status === 'Denied') && !resolution.value.trim()) {
        alert('Enter the final resolution before approving or denying the appeal.');
        resolution.focus();
        return false;
    }
    return confirm('Save this appeal review decision?');
}

document.addEventListener('keydown', e => {
    if (currentModalAppealId === null) return;
    if (e.key === 'Escape') closeAppealModal();
});

document.addEventListener('DOMContentLoaded', () => {
    const perSel = document.getElementById('appealsPerPage');
    if (perSel) {
        try {
            const savedPer = localStorage.getItem(APPEALS_PER_KEY);
            if (savedPer && ['5', '10', '20', 'all'].includes(savedPer)) perSel.value = savedPer;
        } catch (e) {}
    }
    let saved = null;
    try { saved = JSON.parse(sessionStorage.getItem(APPEALS_STATE_KEY) || 'null'); } catch (e) {}
    if (saved) {
        const q = document.getElementById('appealSearchInput');
        const sch = document.getElementById('appealScholarshipFilter');
        const prog = document.getElementById('appealProgramFilter');
        const sort = document.getElementById('appealSortOrder');
        if (q && typeof saved.q === 'string') q.value = saved.q;
        if (sch && typeof saved.sch === 'string') sch.value = saved.sch;
        if (prog && typeof saved.prog === 'string') prog.value = saved.prog;
        if (sort && typeof saved.sort === 'string') sort.value = saved.sort;
        if (saved.page) appealCurrentPage = Math.max(1, parseInt(saved.page, 10) || 1);
        setAppealStatusTab(saved.tab || 'all', true);
    } else {
        setAppealStatusTab('all');
    }
});
</script>
