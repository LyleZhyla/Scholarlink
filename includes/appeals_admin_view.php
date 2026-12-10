<?php
require_once __DIR__ . '/appeals.php';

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
           u.StudentID_Num AS StudentID, u.FirstName, u.LastName,
           reviewer.FirstName AS ReviewerFirstName, reviewer.LastName AS ReviewerLastName
    FROM application_appeals ap
    JOIN application a ON a.ApplicationID = ap.ApplicationID
    JOIN scholarship s ON s.ScholarshipID = a.ScholarshipID
    JOIN users u ON u.UserID = ap.ApplicantID
    LEFT JOIN users creator ON creator.UserID = s.CreatedBy
    LEFT JOIN users reviewer ON reviewer.UserID = ap.ReviewedBy
    WHERE $where
    ORDER BY FIELD(ap.Status, 'Submitted', 'Under Review', 'Approved', 'Denied'), ap.SubmittedAt DESC
");
$stmt->execute($params);
$appeals = $stmt->fetchAll(PDO::FETCH_ASSOC);

$documents = [];
$status_counts = [
    'all' => count($appeals),
    'open' => 0,
    'Submitted' => 0,
    'Under Review' => 0,
    'Approved' => 0,
    'Denied' => 0,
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
asort($scholarship_options);

if ($appeals) {
    $ids = array_map('intval', array_column($appeals, 'AppealID'));
    $doc_stmt = $pdo->query("SELECT * FROM appeal_documents WHERE AppealID IN (" . implode(',', $ids) . ") ORDER BY UploadedAt");
    foreach ($doc_stmt->fetchAll(PDO::FETCH_ASSOC) as $document) {
        $documents[(int) $document['AppealID']][] = $document;
    }
}
?>
<main class="flex-1 p-5 lg:p-10 lg:ml-72 bg-slate-50/50 min-h-screen transition-all duration-300">
    <header class="mb-6 flex flex-col md:flex-row md:items-end justify-between gap-4">
        <div>
            <p class="text-xs font-black text-blue-600 uppercase tracking-[0.25em]">Formal Review</p>
            <h2 class="text-3xl lg:text-4xl font-black text-slate-900 mt-1">Application Appeals</h2>
            <p class="text-slate-500 font-medium mt-1">Filter, search, and review student reconsideration requests without endless scrolling.</p>
        </div>
        <?php if ($appeals): ?>
        <div class="flex items-center gap-2.5 shrink-0">
            <button type="button" id="toggleAllAppealsBtn" onclick="toggleAllAppealCards()" class="bg-white hover:bg-slate-100 border border-slate-200 text-slate-700 px-4 py-2.5 rounded-xl font-black text-xs uppercase tracking-widest shadow-sm transition-all">
                Expand All
            </button>
            <div class="flex items-center gap-2 bg-white px-3.5 py-2 rounded-xl border border-slate-200 shadow-sm">
                <span class="text-[11px] font-black text-slate-500 uppercase tracking-widest">Show:</span>
                <select id="appealsPerPage" onchange="applyAppealFilters(true)" class="bg-slate-50 border border-slate-200 text-slate-900 text-sm font-bold rounded-lg px-2 py-1 outline-none cursor-pointer">
                    <option value="5" selected>5</option>
                    <option value="10">10</option>
                    <option value="25">25</option>
                    <option value="999">All</option>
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

    <?php if ($appeals): ?>
    <!-- STATUS QUICK TABS & FILTER TOOLBAR -->
    <div class="bg-white border border-slate-200 rounded-[1.5rem] p-4 lg:p-5 shadow-sm mb-6 space-y-4">
        <div class="flex flex-wrap items-center gap-2" id="appealStatusTabs">
            <?php
            $tabs = [
                'all'          => ['label' => 'All Appeals',  'count' => $status_counts['all'],          'tone' => 'slate'],
                'open'         => ['label' => 'Needs Review', 'count' => $status_counts['open'],         'tone' => 'amber'],
                'Submitted'    => ['label' => 'Submitted',    'count' => $status_counts['Submitted'],    'tone' => 'blue'],
                'Under Review' => ['label' => 'Under Review', 'count' => $status_counts['Under Review'], 'tone' => 'purple'],
                'Approved'     => ['label' => 'Approved',     'count' => $status_counts['Approved'],     'tone' => 'emerald'],
                'Denied'       => ['label' => 'Denied',       'count' => $status_counts['Denied'],       'tone' => 'rose'],
            ];
            foreach ($tabs as $key => $t):
            ?>
            <button type="button"
                    data-status-tab="<?= htmlspecialchars($key) ?>"
                    onclick="setAppealStatusTab('<?= htmlspecialchars($key) ?>')"
                    class="appeal-tab px-3.5 py-2 rounded-xl text-xs font-black uppercase tracking-wider border transition-all flex items-center gap-2">
                <span><?= htmlspecialchars($t['label']) ?></span>
                <span class="px-2 py-0.5 rounded-full text-[10px] bg-slate-100 text-slate-700"><?= (int) $t['count'] ?></span>
            </button>
            <?php endforeach; ?>
        </div>

        <div class="grid grid-cols-1 md:grid-cols-12 gap-3 items-center">
            <div class="md:col-span-5">
                <input type="search" id="appealSearchInput" oninput="applyAppealFilters(true)" placeholder="Search student name, ID, App #, scholarship, or reason..." class="w-full h-11 bg-slate-50 border border-slate-200 rounded-xl px-4 text-sm font-semibold text-slate-800 outline-none focus:border-blue-500 transition-all">
            </div>
            <div class="md:col-span-4">
                <select id="appealScholarshipFilter" onchange="applyAppealFilters(true)" class="w-full h-11 bg-slate-50 border border-slate-200 rounded-xl px-3.5 text-sm font-bold text-slate-800 outline-none focus:border-blue-500 cursor-pointer">
                    <option value="">All Scholarships (<?= count($scholarship_options) ?>)</option>
                    <?php foreach ($scholarship_options as $sid => $sname): ?>
                        <option value="<?= (int) $sid ?>"><?= htmlspecialchars($sname) ?></option>
                    <?php endforeach; ?>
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
    <?php endif; ?>

    <!-- APPEALS LIST -->
    <div id="appealsList" class="space-y-4">
        <?php if (!$appeals): ?>
            <div class="bg-white border border-slate-200 rounded-[2rem] p-12 text-center shadow-sm">
                <div class="text-4xl mb-4">⚖️</div>
                <h3 class="text-xl font-black text-slate-900">No appeals found</h3>
                <p class="text-slate-500 mt-2">New appeals within your decision authority will appear here.</p>
            </div>
        <?php endif; ?>

        <?php foreach ($appeals as $idx => $appeal):
            $final = in_array($appeal['Status'], ['Approved', 'Denied'], true);
            $appealDocs = $documents[(int) $appeal['AppealID']] ?? [];
            $docCount = count($appealDocs);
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
            $excerpt = mb_strlen((string) $appeal['AppealReason'], 'UTF-8') > 130
                ? mb_substr((string) $appeal['AppealReason'], 0, 130, 'UTF-8') . '…'
                : (string) $appeal['AppealReason'];
        ?>
            <article class="appeal-card bg-white border border-slate-200 rounded-[1.5rem] shadow-sm hover:border-blue-300 transition-all overflow-hidden"
                     data-status="<?= htmlspecialchars($appeal['Status']) ?>"
                     data-open="<?= $final ? '0' : '1' ?>"
                     data-scholarship-id="<?= (int) $appeal['ScholarshipID'] ?>"
                     data-search="<?= htmlspecialchars($searchBlob) ?>"
                     data-priority="<?= $priorityRank ?>"
                     data-submitted="<?= $submittedTs ?>"
                     data-deadline="<?= $deadlineTs ?>">

                <!-- COMPACT HEADER (Click to expand / collapse full statement & review form) -->
                <div class="p-5 lg:p-6 flex flex-col lg:flex-row lg:items-center justify-between gap-4 cursor-pointer select-none hover:bg-slate-50/70 transition-colors"
                     onclick="toggleAppealCard(this.parentElement)">
                    <div class="min-w-0 flex-1">
                        <div class="flex flex-wrap items-center gap-2.5 mb-1">
                            <span class="inline-block px-2.5 py-0.5 rounded-full border text-[10px] font-black uppercase tracking-wider <?= appealStatusClass($appeal['Status']) ?>">
                                <?= htmlspecialchars($appeal['Status']) ?>
                            </span>
                            <h3 class="text-lg font-black text-slate-900 truncate">
                                <?= htmlspecialchars($appeal['FirstName'] . ' ' . $appeal['LastName']) ?>
                            </h3>
                            <?php if (!empty($appeal['StudentID'])): ?>
                                <span class="text-xs font-bold text-slate-400"><?= htmlspecialchars($appeal['StudentID']) ?></span>
                            <?php endif; ?>
                        </div>
                        <p class="text-sm font-bold text-slate-600 truncate">
                            <?= htmlspecialchars($appeal['ScholarshipName']) ?> · <span class="text-slate-400">App #<?= (int) $appeal['ApplicationID'] ?></span>
                            <?php if ($docCount > 0): ?>
                                · <span class="text-blue-600">📎 <?= $docCount ?> attachment<?= $docCount === 1 ? '' : 's' ?></span>
                            <?php endif; ?>
                        </p>
                        <p class="appeal-excerpt text-xs text-slate-500 mt-1.5 line-clamp-1"><?= htmlspecialchars($excerpt) ?></p>
                    </div>

                    <div class="flex items-center justify-between lg:justify-end gap-4 shrink-0">
                        <div class="text-left lg:text-right">
                            <p class="text-xs font-bold text-slate-500">Filed <?= date('M d, Y', $submittedTs) ?></p>
                            <p class="text-[11px] font-semibold text-slate-400"><?= date('g:i A', $submittedTs) ?></p>
                        </div>
                        <button type="button" class="appeal-toggle-btn bg-slate-900 hover:bg-blue-600 text-white px-4 py-2 rounded-xl text-[11px] font-black uppercase tracking-widest transition-all whitespace-nowrap">
                            <?= $final ? 'View Details ▾' : 'Review ▾' ?>
                        </button>
                    </div>
                </div>

                <!-- EXPANDABLE BODY -->
                <div class="appeal-body hidden border-t border-slate-100 p-5 lg:p-6 bg-slate-50/40">
                    <div class="grid lg:grid-cols-2 gap-6 pb-6">
                        <div>
                            <h4 class="text-xs font-black text-slate-500 uppercase tracking-widest mb-2">Appeal Statement</h4>
                            <div class="bg-white border border-slate-200 rounded-xl p-4 text-sm text-slate-700 whitespace-pre-wrap leading-relaxed"><?= htmlspecialchars($appeal['AppealReason']) ?></div>
                        </div>
                        <div>
                            <h4 class="text-xs font-black text-slate-500 uppercase tracking-widest mb-2">Supporting Documents</h4>
                            <?php if ($appealDocs): ?>
                                <div class="space-y-2">
                                    <?php foreach ($appealDocs as $document): ?>
                                        <a href="<?= htmlspecialchars(appealDocumentUrl($document['FilePath'])) ?>" target="_blank" class="block p-3 bg-white border border-slate-200 rounded-xl text-sm font-bold text-blue-600 hover:bg-blue-50 transition-colors">
                                            📎 <?= htmlspecialchars($document['OriginalFileName']) ?>
                                        </a>
                                    <?php endforeach; ?>
                                </div>
                            <?php else: ?>
                                <p class="text-sm text-slate-400 italic bg-white border border-slate-200 rounded-xl p-4">No supporting documents attached.</p>
                            <?php endif; ?>
                            <?php if (!empty($appeal['Deadline'])): ?>
                                <p class="text-xs font-bold text-slate-400 mt-3">Appeal deadline: <?= date('M d, Y g:i A', strtotime($appeal['Deadline'])) ?></p>
                            <?php endif; ?>
                        </div>
                    </div>

                    <?php if ($final): ?>
                        <div class="grid lg:grid-cols-2 gap-4 border-t border-slate-200 pt-5">
                            <div class="bg-white border border-slate-200 rounded-xl p-4">
                                <p class="text-xs font-black text-slate-500 uppercase tracking-widest">Reviewer Comments</p>
                                <p class="text-sm text-slate-700 mt-2 whitespace-pre-wrap"><?= htmlspecialchars((string) $appeal['ReviewerComments']) ?></p>
                            </div>
                            <div class="bg-white border border-slate-200 rounded-xl p-4">
                                <p class="text-xs font-black text-slate-500 uppercase tracking-widest">Final Resolution</p>
                                <p class="text-sm font-bold text-slate-800 mt-2 whitespace-pre-wrap"><?= htmlspecialchars((string) $appeal['FinalResolution']) ?></p>
                                <p class="text-xs text-slate-400 mt-2">Resolved <?= !empty($appeal['ResolvedAt']) ? date('M d, Y g:i A', strtotime($appeal['ResolvedAt'])) : '' ?><?= $appeal['ReviewerFirstName'] ? ' by ' . htmlspecialchars($appeal['ReviewerFirstName'] . ' ' . $appeal['ReviewerLastName']) : '' ?></p>
                            </div>
                        </div>
                    <?php else: ?>
                        <form action="../actions/process_appeal.php" method="POST" class="border-t border-slate-200 pt-5 grid lg:grid-cols-2 gap-4" onsubmit="return validateAppealResolution(this);">
                            <input type="hidden" name="action" value="review">
                            <input type="hidden" name="appeal_id" value="<?= (int) $appeal['AppealID'] ?>">
                            <div>
                                <label class="block text-xs font-black text-slate-500 uppercase tracking-widest mb-2">Decision</label>
                                <select name="status" required class="w-full h-12 px-4 bg-white border border-slate-200 rounded-xl font-bold text-base text-slate-800 outline-none focus:border-blue-500 cursor-pointer">
                                    <option value="Under Review" <?= $appeal['Status'] === 'Under Review' ? 'selected' : '' ?>>Under Review</option>
                                    <option value="Approved">Approve Reconsideration</option>
                                    <option value="Denied">Deny Appeal</option>
                                </select>
                            </div>
                            <div>
                                <label class="block text-xs font-black text-slate-500 uppercase tracking-widest mb-2">Reviewer Comments *</label>
                                <textarea name="reviewer_comments" required rows="3" class="w-full p-3 bg-white border border-slate-200 rounded-xl text-sm text-slate-800 outline-none focus:border-blue-500" placeholder="Explain what was reviewed and any next steps..."><?= htmlspecialchars((string) $appeal['ReviewerComments']) ?></textarea>
                            </div>
                            <div class="lg:col-span-2">
                                <label class="block text-xs font-black text-slate-500 uppercase tracking-widest mb-2">Final Resolution <span class="normal-case text-slate-400">(required when approving or denying)</span></label>
                                <textarea name="final_resolution" rows="3" class="w-full p-3 bg-white border border-slate-200 rounded-xl text-sm text-slate-800 outline-none focus:border-blue-500" placeholder="State the final basis and outcome of this appeal..."></textarea>
                            </div>
                            <div class="lg:col-span-2 flex justify-end">
                                <button type="submit" class="bg-slate-900 hover:bg-blue-600 text-white px-7 py-3 rounded-xl font-black text-xs uppercase tracking-widest transition-all shadow-md active:scale-95">
                                    Save Review Decision
                                </button>
                            </div>
                        </form>
                    <?php endif; ?>
                </div>
            </article>
        <?php endforeach; ?>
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
    <?php if ($appeals): ?>
    <div id="appealsPaginationWrap" class="flex flex-col items-center justify-center mt-8 gap-3 border-t border-slate-200 pt-6">
        <div id="appealsPaginationBtns" class="flex flex-wrap justify-center gap-2"></div>
        <div id="appealsPageInfo" class="text-[11px] font-black text-slate-400 uppercase tracking-widest"></div>
    </div>
    <?php endif; ?>
</main>

<script>
let activeAppealTab = 'all';
let appealCurrentPage = 1;
let allAppealsExpanded = false;

function toggleAppealCard(card, forceOpen) {
    const body = card.querySelector('.appeal-body');
    const excerpt = card.querySelector('.appeal-excerpt');
    const btn = card.querySelector('.appeal-toggle-btn');
    if (!body) return;
    const isOpening = (typeof forceOpen === 'boolean') ? forceOpen : body.classList.contains('hidden');
    body.classList.toggle('hidden', !isOpening);
    if (excerpt) excerpt.classList.toggle('hidden', isOpening);
    if (btn) {
        const isFinal = card.dataset.open === '0';
        btn.textContent = isOpening ? 'Collapse ▴' : (isFinal ? 'View Details ▾' : 'Review ▾');
    }
}

function toggleAllAppealCards() {
    allAppealsExpanded = !allAppealsExpanded;
    document.querySelectorAll('.appeal-card').forEach(card => {
        if (card.style.display !== 'none') {
            toggleAppealCard(card, allAppealsExpanded);
        }
    });
    const btn = document.getElementById('toggleAllAppealsBtn');
    if (btn) btn.textContent = allAppealsExpanded ? 'Collapse All' : 'Expand All';
}

function setAppealStatusTab(tab) {
    activeAppealTab = tab;
    document.querySelectorAll('.appeal-tab').forEach(btn => {
        const active = btn.dataset.statusTab === tab;
        btn.className = 'appeal-tab px-3.5 py-2 rounded-xl text-xs font-black uppercase tracking-wider border transition-all flex items-center gap-2 ' + (
            active
                ? 'bg-slate-900 text-white border-slate-900 shadow-sm'
                : 'bg-white text-slate-600 border-slate-200 hover:bg-slate-50'
        );
    });
    applyAppealFilters(true);
}

function resetAppealFilters() {
    const q = document.getElementById('appealSearchInput');
    const sch = document.getElementById('appealScholarshipFilter');
    const sort = document.getElementById('appealSortOrder');
    if (q) q.value = '';
    if (sch) sch.value = '';
    if (sort) sort.value = 'priority';
    setAppealStatusTab('all');
}

function applyAppealFilters(resetPage = false) {
    const list = document.getElementById('appealsList');
    if (!list) return;
    const cards = Array.from(list.querySelectorAll('.appeal-card'));
    if (!cards.length) return;

    if (resetPage) appealCurrentPage = 1;

    const query = (document.getElementById('appealSearchInput')?.value || '').trim().toLowerCase();
    const schId = document.getElementById('appealScholarshipFilter')?.value || '';
    const sortBy = document.getElementById('appealSortOrder')?.value || 'priority';
    const perPage = parseInt(document.getElementById('appealsPerPage')?.value || '5', 10) || 5;

    // Sort DOM cards in place according to selected sort order
    cards.sort((a, b) => {
        if (sortBy === 'newest') return Number(b.dataset.submitted) - Number(a.dataset.submitted);
        if (sortBy === 'oldest') return Number(a.dataset.submitted) - Number(b.dataset.submitted);
        if (sortBy === 'deadline') return Number(a.dataset.deadline) - Number(b.dataset.deadline);
        // Default: Action needed first, then newest
        const pDiff = Number(a.dataset.priority) - Number(b.dataset.priority);
        return pDiff !== 0 ? pDiff : (Number(b.dataset.submitted) - Number(a.dataset.submitted));
    });
    cards.forEach(c => list.appendChild(c));

    // Filter
    const matched = cards.filter(card => {
        const st = card.dataset.status || '';
        if (activeAppealTab === 'open' && card.dataset.open !== '1') return false;
        if (activeAppealTab !== 'all' && activeAppealTab !== 'open' && st !== activeAppealTab) return false;
        if (schId && card.dataset.scholarshipId !== schId) return false;
        if (query && !(card.dataset.search || '').includes(query)) return false;
        return true;
    });

    cards.forEach(c => { c.style.display = 'none'; });

    const total = matched.length;
    const noMatch = document.getElementById('appealsNoMatch');
    const pagWrap = document.getElementById('appealsPaginationWrap');
    if (noMatch) noMatch.classList.toggle('hidden', total > 0);
    if (pagWrap) pagWrap.classList.toggle('hidden', total === 0);
    if (total === 0) return;

    const totalPages = Math.max(1, Math.ceil(total / perPage));
    if (appealCurrentPage > totalPages) appealCurrentPage = totalPages;

    const start = (appealCurrentPage - 1) * perPage;
    const end = Math.min(start + perPage, total);
    matched.slice(start, end).forEach(c => { c.style.display = 'block'; });

    const info = document.getElementById('appealsPageInfo');
    if (info) info.textContent = `Showing ${start + 1} to ${end} of ${total} appeal${total === 1 ? '' : 's'}`;

    const btnBox = document.getElementById('appealsPaginationBtns');
    if (btnBox) {
        if (totalPages <= 1) {
            btnBox.innerHTML = '';
        } else {
            let html = `<button type="button" onclick="goAppealPage(${appealCurrentPage - 1})" ${appealCurrentPage === 1 ? 'disabled' : ''} class="w-10 h-10 rounded-xl font-black text-sm flex items-center justify-center transition-all ${appealCurrentPage === 1 ? 'bg-slate-100 text-slate-400 cursor-not-allowed' : 'bg-white border border-slate-200 text-slate-700 hover:bg-slate-100 shadow-sm'}">&larr;</button>`;
            for (let i = 1; i <= totalPages; i++) {
                if (i === 1 || i === totalPages || Math.abs(i - appealCurrentPage) <= 1) {
                    html += `<button type="button" onclick="goAppealPage(${i})" class="w-10 h-10 rounded-xl font-black text-sm flex items-center justify-center transition-all ${i === appealCurrentPage ? 'bg-blue-600 text-white shadow-md' : 'bg-white border border-slate-200 text-slate-700 hover:bg-slate-100 shadow-sm'}">${i}</button>`;
                } else if (i === appealCurrentPage - 2 || i === appealCurrentPage + 2) {
                    html += `<span class="w-8 h-10 flex items-center justify-center text-slate-400 font-bold">…</span>`;
                }
            }
            html += `<button type="button" onclick="goAppealPage(${appealCurrentPage + 1})" ${appealCurrentPage === totalPages ? 'disabled' : ''} class="w-10 h-10 rounded-xl font-black text-sm flex items-center justify-center transition-all ${appealCurrentPage === totalPages ? 'bg-slate-100 text-slate-400 cursor-not-allowed' : 'bg-white border border-slate-200 text-slate-700 hover:bg-slate-100 shadow-sm'}">&rarr;</button>`;
            btnBox.innerHTML = html;
        }
    }
}

function goAppealPage(page) {
    appealCurrentPage = Math.max(1, page);
    applyAppealFilters(false);
    window.scrollTo({ top: 0, behavior: 'smooth' });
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

document.addEventListener('DOMContentLoaded', () => {
    setAppealStatusTab('all');
});
</script>
