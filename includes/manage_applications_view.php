<?php
// Shared Application Masterlist view for Super Admin, External Admin, and Internal Admin.
// Expects $manage_apps_mode ('super' | 'external' | 'internal') set by the portal wrapper.
require_once __DIR__ . '/reports.php';
require_once __DIR__ . '/application_authority.php';
require_once __DIR__ . '/scholarship_config_versions.php';
require_once __DIR__ . '/scoring_rubrics.php';
require_once __DIR__ . '/review_center.php';
require_once __DIR__ . '/colleges.php';

$mode = $manage_apps_mode ?? 'super';
$is_super    = ($mode === 'super');
$is_external = ($mode === 'external');
$is_internal = ($mode === 'internal');
$has_scoring = ($is_super || $is_external);

$active_tab         = $_GET['tab'] ?? 'pending';
$filter_course      = $_GET['course'] ?? '';
$filter_scholarship = $_GET['scholarship'] ?? '';

$status_map = [
    'pending'     => 'Pending',
    'shortlisted' => 'Shortlisted',
    'approved'    => 'Approved',
    'waitlist'    => 'Waitlisted',
    'rejected'    => 'Rejected',
];
$db_status = $status_map[$active_tab] ?? 'Pending';

$admin_id = (int) ($_SESSION['user_id'] ?? $_SESSION['UserID'] ?? 0);
$courses = $pdo->query("SELECT DISTINCT Major FROM users WHERE Major IS NOT NULL AND Major != '' ORDER BY Major ASC")->fetchAll(PDO::FETCH_ASSOC);

if ($is_external) {
    $stmt_sch = $pdo->prepare("SELECT ScholarshipID, Name FROM scholarship WHERE CreatedBy = ? ORDER BY Name ASC");
    $stmt_sch->execute([$admin_id]);
    $scholarships = $stmt_sch->fetchAll(PDO::FETCH_ASSOC);

    $stmt_cf = $pdo->prepare("
        SELECT DISTINCT scf.FieldName
        FROM scholarship_custom_fields scf
        JOIN scholarship s ON scf.ScholarshipID = s.ScholarshipID
        WHERE s.CreatedBy = ?
        ORDER BY scf.FieldName ASC
    ");
    $stmt_cf->execute([$admin_id]);
    $all_custom_fields = $stmt_cf->fetchAll(PDO::FETCH_COLUMN);
} else {
    $scholarships = $pdo->query("SELECT ScholarshipID, Name FROM scholarship ORDER BY Name ASC")->fetchAll(PDO::FETCH_ASSOC);
    $all_custom_fields = $pdo->query("SELECT DISTINCT FieldName FROM scholarship_custom_fields ORDER BY FieldName ASC")->fetchAll(PDO::FETCH_COLUMN);
}

$extra_cols = $is_internal
    ? ", " . INTERNALLY_FUNDED_SQL . " AS IsInternal, COALESCE(NULLIF(cu.Organization, ''), CONCAT(cu.FirstName, ' ', cu.LastName)) AS ProviderName"
    : '';
$extra_join = $is_internal ? " LEFT JOIN users cu ON cu.UserID = s.CreatedBy " : '';

if ($active_tab === 'pending') {
    $status_condition = "a.Status IN ('Pending', 'Submitted', 'Under Review', 'For Resubmission')";
} elseif ($active_tab === 'waitlist') {
    $status_condition = "a.Status IN ('Waitlisted', 'Waitlist Offered')";
} else {
    $status_condition = "a.Status = :status";
}

$query = "
    SELECT a.ApplicationID, a.UserID, a.ScholarshipID, a.Status, a.DateSubmitted, a.ConfigurationVersionID, a.RejectionReason,
           u.FirstName, u.LastName, u.StudentID_Num, u.ProgramID, u.Major, u.GPA, u.Email, u.ContactNumber,
           u.Gender, u.DateOfBirth, u.LRN, u.PhilSysID, u.FourPsID,
           u.StreetBarangay, u.CityMunicipality, u.Province, u.ZipCode,
           u.FatherFirstName, u.FatherMiddleName, u.FatherLastName,
           u.MotherFirstName, u.MotherMiddleName, u.MotherLastName,
           u.DisabilityType, u.IndigenousGroup, u.IsSoloParentChild, u.IsFirstGenStudent,
           p.ProgramName,
           s.Name AS ScholarshipName, s.MinimumGWA $extra_cols
    FROM application a
    JOIN users u ON a.UserID = u.UserID
    LEFT JOIN program p ON p.ProgramID = u.ProgramID
    JOIN scholarship s ON a.ScholarshipID = s.ScholarshipID
    $extra_join
    WHERE $status_condition
";
$params = [];
if (!in_array($active_tab, ['pending', 'waitlist'], true)) {
    $params[':status'] = $db_status;
}
if ($is_external) {
    $query .= " AND s.CreatedBy = :ext_admin_id";
    $params[':ext_admin_id'] = $admin_id;
}
if (!empty($filter_course)) {
    $query .= " AND u.Major = :course";
    $params[':course'] = $filter_course;
}
if (!empty($filter_scholarship)) {
    $query .= " AND a.ScholarshipID = :scholarship";
    $params[':scholarship'] = $filter_scholarship;
}
$query .= " ORDER BY a.DateSubmitted ASC";

$stmt = $pdo->prepare($query);
$stmt->execute($params);
$applications = $stmt->fetchAll(PDO::FETCH_ASSOC);

// Batch-load duplicate / multi-scholarship conflict detection across all non-rejected applications.
// On the Approved tab, only flag actual dual-approved violations (another Approved non-dual grant),
// never leftover non-approved applications.
$initial_program_filter = normalizeCollegeProgramFilter($pdo, (string) ($_GET['program'] ?? ''));
$otherAppsByApp = [];
$conflictCount = 0;
if ($applications) {
    $userIds = array_values(array_unique(array_map('intval', array_column($applications, 'UserID'))));
    if ($userIds) {
        $allActiveByUser = [];
        $cStmt = $pdo->query("
            SELECT a.UserID, a.ApplicationID, a.Status, s.Name AS ScholarshipName, s.ScholarshipType, s.AllowsDual
            FROM application a
            JOIN scholarship s ON s.ScholarshipID = a.ScholarshipID
            WHERE a.UserID IN (" . implode(',', $userIds) . ")
              AND a.Status NOT IN ('Rejected', 'Disqualified', 'Withdrawn', 'Slot Vacated')
        ");
        foreach ($cStmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
            $allActiveByUser[(int) $row['UserID']][] = $row;
        }
        foreach ($applications as $appRow) {
            $aid = (int) $appRow['ApplicationID'];
            $uid = (int) $appRow['UserID'];
            $others = array_values(array_filter($allActiveByUser[$uid] ?? [], function ($o) use ($aid, $active_tab) {
                if ((int) $o['ApplicationID'] === $aid) return false;
                if ($active_tab === 'approved') {
                    return ($o['Status'] ?? '') === 'Approved' && ($o['AllowsDual'] ?? 'No') !== 'Yes';
                }
                return true;
            }));
            if ($others) {
                $otherAppsByApp[$aid] = $others;
                $conflictCount++;
            }
        }
    }
}
$bulk_enabled = in_array($active_tab, ['pending', 'shortlisted'], true);

// Batch-load custom answers + versioned rubrics in O(1) queries and deduplicate rubrics for compact JS payload
$rubricsCatalog = [];
$jsApplications = [];
if ($applications) {
    $answersByApp = [];
    $batched = ['rubrics' => []];
    if ($has_scoring) {
        $appIds = array_map('intval', array_column($applications, 'ApplicationID'));
        $ansStmt = $pdo->query("
            SELECT aca.ApplicationID, scf.FieldName, scf.FieldType, COALESCE(aca.AnswerText, '') AS AnswerText
            FROM application_custom_answers aca
            JOIN scholarship_custom_fields scf ON aca.FieldID = scf.FieldID
            WHERE aca.ApplicationID IN (" . implode(',', $appIds) . ")
        ");
        foreach ($ansStmt->fetchAll(PDO::FETCH_ASSOC) as $ans) {
            $answersByApp[(int) $ans['ApplicationID']][] = $ans['FieldName'] . '~^~' . $ans['FieldType'] . '~^~' . $ans['AnswerText'];
        }
        $batched = batchApplicationCriteriaAndRubrics($pdo, $applications);
    }

    foreach ($applications as $appRow) {
        $aid = (int) $appRow['ApplicationID'];
        $entry = [
            'ApplicationID'     => $aid,
            'UserID'            => (int) $appRow['UserID'],
            'FirstName'         => $appRow['FirstName'],
            'LastName'          => $appRow['LastName'],
            'StudentID_Num'     => $appRow['StudentID_Num'],
            'Major'             => $appRow['Major'],
            'GPA'               => $appRow['GPA'],
            'Email'             => $appRow['Email'],
            'ContactNumber'     => $appRow['ContactNumber'],
            'Gender'            => $appRow['Gender'],
            'DateOfBirth'       => $appRow['DateOfBirth'],
            'LRN'               => $appRow['LRN'],
            'PhilSysID'         => $appRow['PhilSysID'],
            'FourPsID'          => $appRow['FourPsID'],
            'StreetBarangay'    => $appRow['StreetBarangay'],
            'CityMunicipality'  => $appRow['CityMunicipality'],
            'Province'          => $appRow['Province'],
            'ZipCode'           => $appRow['ZipCode'],
            'FatherFirstName'   => $appRow['FatherFirstName'],
            'FatherMiddleName'  => $appRow['FatherMiddleName'],
            'FatherLastName'    => $appRow['FatherLastName'],
            'MotherFirstName'   => $appRow['MotherFirstName'],
            'MotherMiddleName'  => $appRow['MotherMiddleName'],
            'MotherLastName'    => $appRow['MotherLastName'],
            'DisabilityType'    => $appRow['DisabilityType'],
            'IndigenousGroup'   => $appRow['IndigenousGroup'],
            'IsSoloParentChild' => $appRow['IsSoloParentChild'],
            'IsFirstGenStudent' => $appRow['IsFirstGenStudent'],
        ];
        if ($has_scoring) {
            $entry['CustomAnswers'] = isset($answersByApp[$aid]) ? implode('|~|', $answersByApp[$aid]) : null;
            $rKey = (int) $appRow['ScholarshipID'] . ':' . (int) ($appRow['ConfigurationVersionID'] ?? 0);
            if (!isset($rubricsCatalog[$rKey])) {
                $rubricsCatalog[$rKey] = $batched['rubrics'][$aid] ?? [];
            }
            $entry['RubricKey'] = $rKey;
        }
        $jsApplications[] = $entry;
    }
}
?>

<style>
    .modal-active { display: flex !important; animation: fadeIn 0.2s ease-out forwards; }
    @keyframes fadeIn { from { opacity: 0; } to { opacity: 1; } }
</style>

<main class="flex-1 bg-slate-50 min-h-screen pt-20 lg:pt-10 lg:ml-72 p-5 sm:p-6 lg:p-10 transition-all duration-300">
    <div class="max-w-7xl mx-auto">

        <div class="flex flex-col lg:flex-row justify-between items-start lg:items-center gap-4 mb-8">
            <div>
                <h1 class="text-2xl sm:text-3xl font-black text-slate-900 tracking-tight">Application Masterlist</h1>
                <p class="text-sm font-bold text-slate-500 mt-1 uppercase tracking-widest">
                    <?= $is_internal ? 'Manage All Scholarship Phases' : 'Evaluate &amp; Verify Scholarships' ?>
                </p>
            </div>

            <div class="flex flex-wrap items-center gap-3 lg:pr-12">
                <button type="button" onclick="openReportsModal()" class="bg-blue-600 text-white border border-blue-700 px-5 py-2.5 rounded-xl text-[12px] font-black uppercase tracking-widest hover:bg-blue-700 transition-all shadow-md flex items-center gap-2 active:scale-95">
                    📑 Generate Reports
                </button>

                <button type="button" onclick="openAnnexModal()" class="bg-green-600 text-white border border-green-700 px-4 py-2.5 rounded-xl text-[12px] font-black uppercase tracking-widest hover:bg-green-700 transition-all shadow-sm flex items-center gap-2 active:scale-95">
                    📊 CHED Annex 1 (Tulong Dunong)
                </button>

                <?php reviewCenterButton($pdo); ?>
            </div>
        </div>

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

        <!-- TABS -->
        <div class="flex overflow-x-auto gap-2 mb-6 border-b border-slate-200 pb-2 hide-scrollbar">
            <?php
            $tabs = [
                'pending'     => ['label' => '1. Pending',           'icon' => 'fa-clock',        'color' => 'orange'],
                'shortlisted' => ['label' => '2. Shortlisted',       'icon' => 'fa-star',         'color' => 'blue'],
                'approved'    => ['label' => '3. Approved Scholars', 'icon' => 'fa-check-circle', 'color' => 'green'],
                'waitlist'    => ['label' => 'Waitlist',             'icon' => 'fa-list-ol',      'color' => 'amber'],
                'rejected'    => ['label' => 'Rejected',             'icon' => 'fa-times-circle', 'color' => 'red'],
            ];
            foreach ($tabs as $key => $t):
                $isActive = ($active_tab === $key);
                $tabHref = '?tab=' . $key . ($filter_course !== '' ? '&course=' . urlencode($filter_course) : '') . ($filter_scholarship !== '' ? '&scholarship=' . urlencode($filter_scholarship) : '');
            ?>
                <a href="<?= htmlspecialchars($tabHref) ?>"
                   class="flex items-center gap-2 px-5 py-3 rounded-t-xl text-[13px] font-black uppercase tracking-widest transition-all whitespace-nowrap
                   <?= $isActive ? "bg-{$t['color']}-50 text-{$t['color']}-700 border-b-2 border-{$t['color']}-500" : "text-slate-500 hover:bg-slate-100" ?>">
                    <i class="fas <?= $t['icon'] ?>"></i> <?= $t['label'] ?>
                </a>
            <?php endforeach; ?>
        </div>

        <?php if ($active_tab === 'waitlist') { require_once __DIR__ . '/waitlist_admin_view.php'; waitlistPanel($pdo); } ?>

        <div class="<?= $active_tab === 'waitlist' ? 'hidden' : '' ?>">
            <!-- FILTER BAR -->
            <div class="bg-white p-3 sm:p-4 rounded-[1.5rem] shadow-sm border border-slate-200 mb-8">
                <div class="flex flex-col lg:flex-row items-center gap-3">
                    <div class="flex-1 w-full relative group">
                        <div class="absolute inset-y-0 left-4 flex items-center pointer-events-none">
                            <i class="fas fa-search text-slate-400 group-focus-within:text-blue-500 transition-colors"></i>
                        </div>
                        <input type="text" id="liveSearch" oninput="predictiveSearch()" placeholder="Search name or ID..." autocomplete="off" class="w-full bg-slate-50 border border-slate-200 pl-11 pr-4 py-3.5 rounded-xl text-sm font-bold text-slate-700 outline-none focus:ring-2 focus:ring-blue-500/20 focus:border-blue-500 transition-all">
                    </div>
                    <div class="flex-1 w-full relative group">
                        <div class="absolute inset-y-0 left-4 flex items-center pointer-events-none">
                            <i class="fas fa-award text-slate-400 group-focus-within:text-blue-500 transition-colors"></i>
                        </div>
                        <input type="search" id="scholarshipSearch" list="scholarshipList" oninput="predictiveSearch()" placeholder="Type scholarship..." autocomplete="off" class="w-full bg-slate-50 border border-slate-200 pl-11 pr-4 py-3.5 rounded-xl text-sm font-bold text-slate-700 outline-none focus:ring-2 focus:ring-blue-500/20 focus:border-blue-500 transition-all">
                        <datalist id="scholarshipList">
                            <?php foreach ($scholarships as $s): ?>
                                <option value="<?= htmlspecialchars($s['Name']) ?>"></option>
                            <?php endforeach; ?>
                        </datalist>
                    </div>
                    <div class="flex-1 w-full relative group">
                        <div class="absolute inset-y-0 left-4 flex items-center pointer-events-none">
                            <i class="fas fa-graduation-cap text-slate-400 group-focus-within:text-blue-500 transition-colors"></i>
                        </div>
                        <select id="courseSearch" onchange="predictiveSearch()" aria-label="Filter by College or Program" class="w-full bg-slate-50 border border-slate-200 pl-11 pr-4 py-3.5 rounded-xl text-sm font-bold text-slate-700 outline-none focus:ring-2 focus:ring-blue-500/20 focus:border-blue-500 transition-all cursor-pointer">
                            <?= renderCollegeProgramOptions($pdo, $initial_program_filter, [], 'All Colleges & Programs') ?>
                        </select>
                    </div>
                    <?php if ($conflictCount > 0): ?>
                    <label class="inline-flex items-center gap-2 bg-rose-50 border border-rose-200 text-rose-700 rounded-xl px-3.5 py-3 text-[11px] font-black uppercase tracking-wider cursor-pointer shrink-0 select-none hover:bg-rose-100 transition-colors" title="Show only applicants who already hold or applied for another active scholarship">
                        <input type="checkbox" id="conflictsOnlyToggle" onchange="predictiveSearch()" class="w-4 h-4 accent-rose-600 rounded cursor-pointer">
                        <span>⚠️ Conflicts (<?= $conflictCount ?>)</span>
                    </label>
                    <?php endif; ?>
                    <div class="flex items-center gap-2 bg-slate-50 border border-slate-200 rounded-xl px-3.5 py-2 shrink-0">
                        <span class="text-[11px] font-black text-slate-500 uppercase tracking-widest">Show:</span>
                        <select id="itemsPerPage" onchange="changeItemsPerPage()" class="bg-transparent text-sm font-bold text-slate-800 outline-none cursor-pointer py-1">
                            <option value="5">5</option>
                            <option value="10" selected>10</option>
                            <option value="20">20</option>
                            <option value="999999">All</option>
                        </select>
                    </div>
                    <button type="button" onclick="clearFilters()" class="w-full lg:w-auto shrink-0 bg-slate-900 text-white px-5 py-3.5 rounded-xl font-black text-[12px] uppercase tracking-widest hover:bg-slate-800 transition-all shadow-sm active:scale-95">
                        Reset
                    </button>
                </div>
            </div>

            <!-- BULK ACTION BAR -->
            <?php if ($bulk_enabled && !empty($applications)): ?>
            <div class="bg-white border border-slate-200 rounded-2xl px-4 py-3 mb-4 flex flex-wrap items-center justify-between gap-3 shadow-sm">
                <label class="inline-flex items-center gap-2.5 text-xs font-black text-slate-700 uppercase tracking-wider cursor-pointer select-none">
                    <input type="checkbox" id="bulkSelectAll" onchange="toggleSelectAllVisible(this.checked)" class="w-4 h-4 accent-blue-600 rounded cursor-pointer">
                    <span>Select Visible</span>
                    <span id="bulkSelectedBadge" class="hidden px-2 py-0.5 rounded-md bg-blue-100 text-blue-700 text-[10px] font-black">0 selected</span>
                </label>
                <form id="bulkActionForm" action="../actions/process_crud.php" method="POST" class="hidden flex-wrap items-center gap-2 m-0" onsubmit="return submitBulkAction()">
                    <input type="hidden" name="csrf_token" value="<?= htmlspecialchars(csrfToken()) ?>">
                    <input type="hidden" name="module" value="applications">
                    <input type="hidden" name="action" value="bulk_update_status">
                    <input type="hidden" name="return_tab" value="<?= htmlspecialchars($active_tab) ?>">
                    <input type="hidden" name="status" id="bulkTargetStatus" value="">
                    <input type="hidden" name="rejection_reason" id="bulkRejectionReason" value="">
                    <div id="bulkHiddenIds"></div>
                    <?php if ($active_tab === 'pending'): ?>
                        <button type="button" onclick="triggerBulk('Shortlisted')" class="px-3.5 py-2 rounded-xl bg-blue-600 hover:bg-blue-700 text-white text-[11px] font-black uppercase tracking-wider transition-all shadow-sm">⭐ Shortlist Selected</button>
                    <?php endif; ?>
                    <button type="button" onclick="triggerBulk('Approved')" class="px-3.5 py-2 rounded-xl bg-green-600 hover:bg-green-700 text-white text-[11px] font-black uppercase tracking-wider transition-all shadow-sm">✓ Approve Selected</button>
                    <button type="button" onclick="triggerBulk('For Resubmission')" class="px-3.5 py-2 rounded-xl bg-amber-500 hover:bg-amber-600 text-white text-[11px] font-black uppercase tracking-wider transition-all shadow-sm">↺ Request Resubmission</button>
                    <button type="button" onclick="triggerBulk('Rejected')" class="px-3.5 py-2 rounded-xl bg-white hover:bg-red-50 text-red-600 border border-red-200 text-[11px] font-black uppercase tracking-wider transition-all">✕ Reject</button>
                    <button type="button" onclick="clearBulkSelection()" class="px-3 py-2 rounded-xl text-slate-400 hover:text-slate-700 text-[11px] font-black uppercase tracking-wider">Clear</button>
                </form>
            </div>
            <?php endif; ?>

            <!-- APPLICATIONS LIST -->
            <div id="applicationsGrid" class="flex flex-col gap-3">
                <div id="emptyState" class="py-16 text-center bg-white border border-dashed border-slate-300 rounded-[2rem] <?= empty($applications) ? '' : 'hidden' ?>">
                    <div class="w-16 h-16 bg-slate-50 text-slate-300 rounded-full flex items-center justify-center text-3xl mx-auto mb-4">
                        <i class="fas fa-folder-open"></i>
                    </div>
                    <h3 class="text-xl font-black text-slate-900 mb-1">No <?= htmlspecialchars($db_status) ?> records</h3>
                    <p class="text-sm font-bold text-slate-400">There are no applications matching your current search or filters.</p>
                </div>

                <?php foreach ($applications as $app):
                    $appProgramLabel = (string) ($app['ProgramName'] ?: ($app['Major'] ?? ''));
                    $appCollegeCode  = collegeCodeForProgram($appProgramLabel);
                    $aid             = (int) $app['ApplicationID'];
                    $appConflicts    = $otherAppsByApp[$aid] ?? [];
                    $approvedConflictNames = array_values(array_map(fn($c) => $c['ScholarshipName'], array_filter($appConflicts, fn($c) => ($c['Status'] ?? '') === 'Approved')));
                    $hasApprovedConflict = !empty($approvedConflictNames);
                    $conflictTip     = implode('; ', array_map(fn($c) => $c['ScholarshipName'] . ' (' . $c['Status'] . ')', $appConflicts));
                    $dualAutoReason  = $hasApprovedConflict ? ('Already approved for another scholarship (' . implode(', ', $approvedConflictNames) . ') — dual scholarship restriction applies.') : '';
                    $canBulkThis     = $bulk_enabled && (!$is_internal || !empty($app['IsInternal'])) && $app['Status'] !== 'For Resubmission';
                ?>
                    <div class="bg-white rounded-2xl border <?= $hasApprovedConflict ? 'border-rose-300' : 'border-slate-200' ?> shadow-sm hover:shadow-md transition-all p-4 flex flex-col xl:flex-row items-start xl:items-center justify-between gap-4 group app-card"
                         data-id="<?= $aid ?>"
                         data-name="<?= strtolower(htmlspecialchars($app['FirstName'] . ' ' . $app['LastName'] . ' ' . $app['StudentID_Num'])) ?>"
                         data-scholarship="<?= strtolower(htmlspecialchars($app['ScholarshipName'])) ?>"
                         data-course="<?= strtolower(htmlspecialchars($appProgramLabel)) ?>"
                         data-program-id="<?= (int) ($app['ProgramID'] ?? 0) ?>"
                         data-college="<?= htmlspecialchars($appCollegeCode) ?>"
                         data-conflict="<?= !empty($appConflicts) ? '1' : '0' ?>">

                        <div class="flex items-center gap-3.5 w-full xl:w-1/4 shrink-0">
                            <?php if ($bulk_enabled): ?>
                                <input type="checkbox" class="bulk-app-cb w-4 h-4 accent-blue-600 rounded shrink-0 <?= $canBulkThis ? 'cursor-pointer' : 'opacity-30 cursor-not-allowed' ?>" value="<?= $aid ?>" <?= $canBulkThis ? 'onchange="syncBulkBar()"' : 'disabled title="Managed by external sponsor or awaiting resubmission"' ?>>
                            <?php endif; ?>
                            <div class="w-12 h-12 bg-blue-50 text-blue-600 rounded-full flex items-center justify-center font-black text-lg shrink-0">
                                <?= substr(htmlspecialchars($app['FirstName']), 0, 1) ?>
                            </div>
                            <div class="min-w-0">
                                <h3 class="text-sm font-black text-slate-900 leading-tight truncate" title="<?= htmlspecialchars($app['LastName'] . ', ' . $app['FirstName']) ?>">
                                    <?= htmlspecialchars($app['LastName'] . ', ' . $app['FirstName']) ?>
                                </h3>
                                <p class="text-[11px] font-bold text-slate-500 uppercase tracking-widest mt-0.5 truncate">
                                    APP #<?= str_pad((string) $app['ApplicationID'], 5, '0', STR_PAD_LEFT) ?> &bull; <?= htmlspecialchars((string) $app['StudentID_Num']) ?>
                                </p>
                                <div class="flex flex-wrap gap-1 mt-1">
                                    <?php if (in_array($app['Status'], ['Under Review', 'For Resubmission'], true)): ?>
                                        <span class="inline-block px-2 py-0.5 rounded-md text-[9px] font-black uppercase tracking-widest bg-amber-50 text-amber-700 border border-amber-200"><?= htmlspecialchars($app['Status']) ?></span>
                                    <?php endif; ?>
                                    <?php if (!empty($appConflicts)): ?>
                                        <span class="inline-block px-2 py-0.5 rounded-md text-[9px] font-black uppercase tracking-widest border <?= $hasApprovedConflict ? 'bg-rose-50 text-rose-700 border-rose-300' : 'bg-amber-50 text-amber-700 border-amber-300' ?>" title="Other active grant(s): <?= htmlspecialchars($conflictTip) ?>">
                                            <?= $hasApprovedConflict ? '🛑 Holds Active Grant' : '⚠️ Multi-App (' . (count($appConflicts) + 1) . ')' ?>
                                        </span>
                                    <?php endif; ?>
                                </div>
                            </div>
                        </div>

                        <div class="flex-1 min-w-0 w-full xl:w-auto xl:px-4">
                            <p class="text-[10px] font-black text-slate-400 uppercase tracking-widest mb-0.5">Applied For &amp; College / Program</p>
                            <p class="text-[13px] font-bold text-slate-800 truncate" title="<?= htmlspecialchars($app['ScholarshipName']) ?>"><?= htmlspecialchars($app['ScholarshipName']) ?></p>
                            <p class="text-[11px] font-bold text-slate-500 truncate">
                                <?php if ($appCollegeCode !== 'OTHER'): ?><span class="text-blue-600 font-black"><?= htmlspecialchars($appCollegeCode) ?></span> · <?php endif; ?>
                                <?= htmlspecialchars($appProgramLabel ?: 'N/A') ?>
                            </p>
                            <?php if ($active_tab === 'rejected' && !empty($app['RejectionReason'])): ?>
                                <p class="text-[11px] font-bold text-rose-700 bg-rose-50 border border-rose-200 rounded-lg px-2.5 py-1 mt-1.5 line-clamp-2" title="<?= htmlspecialchars($app['RejectionReason']) ?>">
                                    <span class="uppercase text-[9px] font-black tracking-widest text-rose-500 mr-1">Reason:</span><?= htmlspecialchars($app['RejectionReason']) ?>
                                </p>
                            <?php endif; ?>
                        </div>

                        <div class="flex items-center gap-6 w-full xl:w-auto shrink-0 justify-between xl:justify-end">
                            <?php if ($is_internal): ?>
                                <div class="text-center xl:text-right">
                                    <p class="text-[10px] font-black text-slate-400 uppercase tracking-widest mb-0.5">GWA</p>
                                    <div class="flex items-center justify-center xl:justify-end gap-1.5">
                                        <p class="text-[13px] font-black text-green-600" id="gwa_display_<?= (int) $app['UserID'] ?>"><?= number_format((float) $app['GPA'], 2) ?></p>
                                        <button type="button" onclick="editGWA(<?= (int) $app['UserID'] ?>, <?= (float) $app['GPA'] ?>)" class="text-slate-300 hover:text-blue-600 transition-colors" title="Update Verified GWA">
                                            <i class="fas fa-pencil-alt text-[10px]"></i>
                                        </button>
                                    </div>
                                </div>
                            <?php else: ?>
                                <div class="text-center xl:text-right">
                                    <p class="text-[10px] font-black text-slate-400 uppercase tracking-widest mb-0.5">Min GWA</p>
                                    <p class="text-[13px] font-black text-blue-600"><?= number_format((float) $app['MinimumGWA'], 2) ?></p>
                                </div>
                            <?php endif; ?>

                            <div class="w-32 text-right">
                                <?php if ($app['Status'] === 'Approved'): ?>
                                    <span class="inline-flex items-center justify-center w-full gap-1.5 px-3 py-1.5 rounded-lg bg-green-50 text-green-700 text-[10px] font-black uppercase tracking-widest border border-green-200">
                                        <i class="fas fa-check-circle"></i> Active
                                    </span>
                                <?php elseif ($app['Status'] === 'Shortlisted'): ?>
                                    <span class="inline-flex items-center justify-center w-full gap-1.5 px-3 py-1.5 rounded-lg bg-blue-50 text-blue-700 text-[10px] font-black uppercase tracking-widest border border-blue-200">
                                        <i class="fas fa-star"></i> Shortlisted
                                    </span>
                                <?php elseif ($app['Status'] === 'Rejected'): ?>
                                    <span class="inline-flex items-center justify-center w-full gap-1.5 px-3 py-1.5 rounded-lg bg-red-50 text-red-700 text-[10px] font-black uppercase tracking-widest border border-red-200">
                                        <i class="fas fa-times-circle"></i> Rejected
                                    </span>
                                <?php else: ?>
                                    <span class="inline-flex items-center justify-center w-full gap-1.5 px-3 py-1.5 rounded-lg bg-orange-50 text-orange-700 text-[10px] font-black uppercase tracking-widest border border-orange-200">
                                        <i class="fas fa-clock"></i> Pending
                                    </span>
                                <?php endif; ?>
                            </div>
                        </div>

                        <div class="flex items-center gap-2 w-full xl:w-auto shrink-0 border-t xl:border-t-0 xl:border-l border-slate-100 pt-3 xl:pt-0 xl:pl-4 mt-2 xl:mt-0 justify-end">
                            <button type="button" onclick="openDocsModal(<?= (int) $app['ApplicationID'] ?>, <?= (float) ($app['MinimumGWA'] ?: 0) ?>, '<?= htmlspecialchars($app['Status'], ENT_QUOTES) ?>')" class="h-9 px-3 bg-white text-blue-600 border border-blue-200 rounded-xl text-[11px] font-black uppercase tracking-widest hover:bg-blue-50 transition-all shadow-sm flex items-center gap-1.5" title="Review Submitted Documents">
                                <i class="fas fa-folder-open"></i> Vault
                            </button>

                            <?php if ($is_internal): ?>
                                <?php if (empty($app['IsInternal']) && in_array($active_tab, ['pending', 'shortlisted'], true)): ?>
                                    <span class="h-9 px-3 inline-flex items-center gap-1.5 rounded-xl bg-slate-50 border border-slate-200 text-slate-500 text-[10px] font-black uppercase tracking-widest max-w-[220px]" title="Externally funded — decided by <?= htmlspecialchars((string) $app['ProviderName']) ?>">
                                        <i class="fas fa-building"></i> <span class="truncate">Decided by <?= htmlspecialchars((string) $app['ProviderName']) ?></span>
                                    </span>
                                <?php elseif ($app['Status'] === 'For Resubmission'): ?>
                                    <span class="h-9 px-3 inline-flex items-center rounded-xl bg-amber-50 border border-amber-200 text-[11px] font-black text-amber-700">Waiting for the student's correction</span>
                                <?php elseif ($active_tab === 'pending'): ?>
                                    <form action="../actions/process_crud.php" method="POST" class="m-0 p-0">
                                        <input type="hidden" name="module" value="applications">
                                        <input type="hidden" name="action" value="update_status">
                                        <input type="hidden" name="id" value="<?= (int) $app['ApplicationID'] ?>">
                                        <input type="hidden" name="status" value="Shortlisted">
                                        <button type="submit" onclick="return confirm('Shortlist this applicant?');" class="h-9 px-4 bg-blue-600 text-white rounded-xl text-[11px] font-black uppercase tracking-widest hover:bg-blue-700 transition-all shadow-sm flex items-center justify-center">
                                            Shortlist
                                        </button>
                                    </form>
                                    <button type="button" onclick="openRejectModal('single', <?= (int) $app['ApplicationID'] ?>, <?= htmlspecialchars(json_encode($app['FirstName'] . ' ' . $app['LastName']), ENT_QUOTES) ?>, <?= htmlspecialchars(json_encode($app['ScholarshipName']), ENT_QUOTES) ?>, <?= htmlspecialchars(json_encode($dualAutoReason), ENT_QUOTES) ?>)" class="h-9 w-9 bg-white text-red-500 border border-red-200 rounded-xl flex items-center justify-center hover:bg-red-50 transition-all shadow-sm" title="Reject with Reason">
                                        <i class="fas fa-times"></i>
                                    </button>
                                <?php elseif ($active_tab === 'shortlisted'): ?>
                                    <form action="../actions/process_crud.php" method="POST" class="m-0 p-0">
                                        <input type="hidden" name="module" value="applications">
                                        <input type="hidden" name="action" value="update_status">
                                        <input type="hidden" name="id" value="<?= (int) $app['ApplicationID'] ?>">
                                        <input type="hidden" name="status" value="Approved">
                                        <button type="submit" onclick="return confirm('Approve this applicant as an official scholar?');" class="h-9 px-4 bg-green-600 text-white rounded-xl text-[11px] font-black uppercase tracking-widest hover:bg-green-700 transition-all shadow-sm flex items-center justify-center">
                                            Approve
                                        </button>
                                    </form>
                                    <button type="button" onclick="openRejectModal('single', <?= (int) $app['ApplicationID'] ?>, <?= htmlspecialchars(json_encode($app['FirstName'] . ' ' . $app['LastName']), ENT_QUOTES) ?>, <?= htmlspecialchars(json_encode($app['ScholarshipName']), ENT_QUOTES) ?>, <?= htmlspecialchars(json_encode($dualAutoReason), ENT_QUOTES) ?>)" class="h-9 w-9 bg-white text-red-500 border border-red-200 rounded-xl flex items-center justify-center hover:bg-red-50 transition-all shadow-sm" title="Reject with Reason">
                                        <i class="fas fa-times"></i>
                                    </button>
                                <?php elseif ($active_tab === 'approved' || $active_tab === 'rejected'): ?>
                                    <button type="button" onclick="openProfileModal(<?= (int) $app['UserID'] ?>)" class="h-9 px-4 bg-white text-slate-700 border border-slate-200 rounded-xl text-[11px] font-black uppercase tracking-widest hover:bg-slate-100 transition-all shadow-sm flex items-center gap-1.5">
                                        <i class="fas fa-user-circle"></i> Profile
                                    </button>
                                <?php endif; ?>
                            <?php else: ?>
                                <?php if ($active_tab === 'approved' || $active_tab === 'rejected'): ?>
                                    <button type="button" onclick="openProfileModal(<?= (int) $app['UserID'] ?>)" class="h-9 px-4 bg-white text-slate-700 border border-slate-200 rounded-xl text-[11px] font-black uppercase tracking-widest hover:bg-slate-100 transition-all shadow-sm flex items-center gap-1.5">
                                        <i class="fas fa-user-circle"></i> Profile
                                    </button>
                                <?php else: ?>
                                    <button type="button" onclick="triggerScoreModal(<?= (int) $app['ApplicationID'] ?>)" class="h-9 px-4 bg-slate-900 text-white rounded-xl text-[11px] font-black uppercase tracking-widest hover:bg-slate-800 transition-all shadow-sm flex items-center justify-center gap-1.5">
                                        <i class="fas fa-pen"></i> Evaluate
                                    </button>
                                    <?php if ($active_tab === 'pending'): ?>
                                        <button type="button" onclick="openRejectModal('single', <?= (int) $app['ApplicationID'] ?>, <?= htmlspecialchars(json_encode($app['FirstName'] . ' ' . $app['LastName']), ENT_QUOTES) ?>, <?= htmlspecialchars(json_encode($app['ScholarshipName']), ENT_QUOTES) ?>, <?= htmlspecialchars(json_encode($dualAutoReason), ENT_QUOTES) ?>)" class="h-9 w-9 bg-white text-red-500 border border-red-200 rounded-xl flex items-center justify-center hover:bg-red-50 transition-all shadow-sm" title="Reject with Reason">
                                            <i class="fas fa-times"></i>
                                        </button>
                                    <?php elseif ($active_tab === 'shortlisted'): ?>
                                        <form action="../actions/process_crud.php" method="POST" class="m-0 p-0 ml-2 border-l border-slate-200 pl-2 flex gap-2">
                                            <input type="hidden" name="module" value="applications">
                                            <input type="hidden" name="action" value="update_status">
                                            <input type="hidden" name="id" value="<?= (int) $app['ApplicationID'] ?>">
                                            <button type="button" onclick="openRejectModal('single', <?= (int) $app['ApplicationID'] ?>, <?= htmlspecialchars(json_encode($app['FirstName'] . ' ' . $app['LastName']), ENT_QUOTES) ?>, <?= htmlspecialchars(json_encode($app['ScholarshipName']), ENT_QUOTES) ?>, <?= htmlspecialchars(json_encode($dualAutoReason), ENT_QUOTES) ?>)" class="h-9 w-9 bg-white text-red-500 border border-red-200 rounded-xl flex items-center justify-center hover:bg-red-50 transition-all shadow-sm" title="Reject with Reason">
                                                <i class="fas fa-times"></i>
                                            </button>
                                            <button type="submit" name="status" value="Approved" onclick="return confirm('Approve this applicant as an official scholar?');" class="h-9 px-4 bg-green-600 text-white rounded-xl text-[11px] font-black uppercase tracking-widest hover:bg-green-700 transition-all shadow-sm flex items-center justify-center">
                                                Approve
                                            </button>
                                        </form>
                                    <?php endif; ?>
                                <?php endif; ?>
                            <?php endif; ?>
                        </div>
                    </div>
                <?php endforeach; ?>
            </div>

            <div class="flex flex-col items-center justify-center mt-8 gap-2.5">
                <div id="paginationControls" class="flex flex-wrap items-center justify-center gap-2"></div>
                <div id="pageInfo" class="text-[11px] font-black text-slate-400 uppercase tracking-widest text-center"></div>
            </div>
        </div>
    </div>
</main>

<!-- REJECT WITH REASON MODAL -->
<div id="rejectReasonModal" onclick="if(event.target === this) closeRejectModal()" class="fixed inset-0 bg-slate-900/60 backdrop-blur-sm z-[10002] hidden items-center justify-center p-4">
    <div class="bg-white w-full max-w-lg rounded-[2rem] shadow-2xl overflow-hidden">
        <div class="p-6 border-b border-slate-100 flex justify-between items-center bg-rose-50/70">
            <div>
                <h3 class="text-lg font-black text-slate-900 uppercase tracking-tight">Reject Application</h3>
                <p id="rejectModalSubtitle" class="text-xs font-bold text-rose-700 mt-0.5">Provide a clear reason to send to the applicant</p>
            </div>
            <button type="button" onclick="closeRejectModal()" class="w-9 h-9 bg-white border border-slate-200 text-slate-500 rounded-full flex items-center justify-center hover:bg-red-50 hover:text-red-600 font-black">&times;</button>
        </div>
        <form id="rejectModalForm" action="../actions/process_crud.php" method="POST" onsubmit="return handleRejectSubmit(event)" class="p-6 space-y-4">
            <input type="hidden" name="csrf_token" value="<?= htmlspecialchars(csrfToken()) ?>">
            <input type="hidden" name="module" value="applications">
            <input type="hidden" name="action" value="update_status">
            <input type="hidden" name="id" id="rejectAppId" value="">
            <input type="hidden" name="status" value="Rejected">

            <div id="rejectAutoDetectBanner" class="hidden p-3.5 rounded-xl bg-rose-50 border border-rose-200 text-rose-800 text-xs font-bold">
                🛑 <strong>Dual Scholarship Detected:</strong> This applicant already holds an approved scholarship. The reason below has been pre-filled automatically.
            </div>

            <div>
                <label class="block text-[10px] font-black text-slate-500 uppercase tracking-widest mb-1.5">Quick Reason Preset</label>
                <select id="rejectPresetSelect" onchange="applyRejectPreset(this.value)" class="w-full bg-slate-50 border border-slate-200 rounded-xl px-3.5 py-2.5 text-sm font-bold text-slate-700 outline-none focus:border-rose-500 cursor-pointer">
                    <option value="">— Select a common reason (or write your own below) —</option>
                    <option value="Already approved for another scholarship — dual scholarship restriction applies.">Already approved for another scholarship (Dual Scholarship Restriction)</option>
                    <option value="Did not meet the minimum GWA / academic requirement for this scholarship.">Did not meet minimum GWA / academic requirement</option>
                    <option value="Incomplete, invalid, or unverified required documents.">Incomplete, invalid, or unverified required documents</option>
                    <option value="Available scholarship slots have been filled / did not meet the cutoff ranking.">Scholarship slots filled / did not meet cutoff ranking</option>
                    <option value="Ineligible degree program, year level, or eligibility criteria.">Ineligible degree program, year level, or criteria</option>
                </select>
            </div>

            <div>
                <label class="block text-[10px] font-black text-slate-500 uppercase tracking-widest mb-1.5">Reason Sent to Applicant (Email &amp; Portal) *</label>
                <textarea name="rejection_reason" id="rejectReasonText" required rows="4" maxlength="1000" placeholder="Explain clearly why the application could not be approved..." class="w-full bg-slate-50 border border-slate-200 rounded-xl px-4 py-3 text-sm font-semibold text-slate-800 outline-none focus:border-rose-500 resize-y"></textarea>
                <p class="text-[11px] font-semibold text-slate-400 mt-1">This exact explanation is emailed to the student and shown in their My Applications page.</p>
            </div>

            <div class="flex justify-end gap-2 pt-3 border-t border-slate-100">
                <button type="button" onclick="closeRejectModal()" class="px-5 py-2.5 rounded-xl bg-slate-100 hover:bg-slate-200 text-slate-700 text-xs font-black uppercase tracking-widest">Cancel</button>
                <button type="submit" class="px-5 py-2.5 rounded-xl bg-rose-600 hover:bg-rose-700 text-white text-xs font-black uppercase tracking-widest shadow-md">Confirm Reject &amp; Notify</button>
            </div>
        </form>
    </div>
</div>

<!-- ANNEX 1 EXPORT MODAL -->
<div id="annexModal" onclick="if(event.target === this) closeAnnexModal()" class="fixed inset-0 bg-slate-900/60 backdrop-blur-sm z-[10000] hidden items-center justify-center p-4">
    <div class="bg-white w-full max-w-lg rounded-[2rem] shadow-2xl overflow-hidden animate-in fade-in zoom-in duration-200">
        <div class="p-6 border-b border-slate-100 flex justify-between items-center bg-slate-50">
            <div>
                <h3 class="text-xl font-black text-slate-900 uppercase tracking-tight">Export Annex 1</h3>
                <p class="text-xs text-green-600 font-bold mt-1 uppercase tracking-widest">CHED/TES Excel Format</p>
            </div>
            <button type="button" onclick="closeAnnexModal()" class="w-10 h-10 bg-white border border-slate-200 text-slate-600 rounded-full flex items-center justify-center hover:bg-red-50 hover:text-red-600 hover:border-red-200 transition-all shadow-sm active:scale-95" title="Close Annex">
                <svg class="w-5 h-5" fill="none" stroke="currentColor" stroke-width="2.5" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" d="M6 18L18 6M6 6l12 12"></path></svg>
            </button>
        </div>
        <form action="../actions/export_annex1_excel.php" method="POST" class="p-6">
            <div class="space-y-6">
                <div>
                    <label class="block text-[11px] font-black text-slate-400 uppercase tracking-widest mb-2">Select Applicant Status</label>
                    <select name="status" required class="w-full bg-slate-50 border border-slate-200 px-4 py-4 rounded-xl font-bold text-sm text-slate-700 outline-none focus:ring-2 focus:ring-green-500/20">
                        <option value="Approved" <?= $db_status === 'Approved' ? 'selected' : '' ?>>🎓 Approved Scholars</option>
                        <option value="Pending" <?= $db_status === 'Pending' ? 'selected' : '' ?>>🟠 Pending Applicants</option>
                        <option value="Shortlisted" <?= $db_status === 'Shortlisted' ? 'selected' : '' ?>>⭐ Shortlisted Applicants</option>
                        <option value="Rejected" <?= $db_status === 'Rejected' ? 'selected' : '' ?>>🔴 Rejected Applicants</option>
                        <option value="All_Applicants">📝 All Applicants (Combined)</option>
                    </select>
                </div>
                <div>
                    <label class="block text-[11px] font-black text-slate-400 uppercase tracking-widest mb-2">Select Scholarship Group</label>
                    <select name="scholarship_id" required class="w-full bg-slate-50 border border-slate-200 px-4 py-4 rounded-xl font-bold text-sm text-slate-700 outline-none focus:ring-2 focus:ring-green-500/20">
                        <option value="all">📂 All Scholarships (Separated by Tabs)</option>
                        <?php foreach (array_filter($scholarships, fn($row) => isTulongDunong($row['Name'])) as $s): ?>
                            <option value="<?= htmlspecialchars((string) $s['ScholarshipID']) ?>"><?= htmlspecialchars($s['Name']) ?></option>
                        <?php endforeach; ?>
                    </select>
                </div>
                <div>
                    <label class="block text-[11px] font-black text-slate-400 uppercase tracking-widest mb-2">College / Program</label>
                    <select name="program" class="w-full bg-slate-50 border border-slate-200 px-4 py-4 rounded-xl font-bold text-sm text-slate-700 outline-none focus:ring-2 focus:ring-green-500/20">
                        <?= renderCollegeProgramOptions($pdo, '', [], 'All Colleges & Programs') ?>
                    </select>
                </div>
                <div>
                    <label class="block text-[11px] font-black text-slate-400 uppercase tracking-widest mb-3">Data to Include in Excel</label>
                    <div class="grid grid-cols-2 sm:grid-cols-3 gap-3 bg-slate-50 p-4 rounded-xl border border-slate-200 h-48 overflow-y-auto">
                        <?php
                        $annex_fields = [
                            'lrn' => 'LRN', 'philsys' => 'PhilSys ID', '4ps' => '4Ps ID', 'program' => 'Program/Course',
                            'year_level' => 'Year Level', 'father' => "Father's Name", 'mother' => "Mother's Name",
                            'street' => 'Street/Brgy', 'city' => 'City', 'province' => 'Province', 'region' => 'Region',
                            'zipcode' => 'Zip Code', 'contact' => 'Contact No.', 'email' => 'Email',
                            'disability' => 'Disability', 'solo_parent' => 'Solo Parent', 'first_gen' => 'First Gen', 'indigenous' => 'IP Group',
                        ];
                        foreach ($annex_fields as $val => $lbl): ?>
                            <label class="flex items-center gap-2 cursor-pointer"><input type="checkbox" name="fields[]" value="<?= $val ?>" checked class="w-4 h-4 text-green-600"> <span class="text-[10px] font-bold text-slate-700 uppercase"><?= $lbl ?></span></label>
                        <?php endforeach; ?>
                        <?php if (!empty($all_custom_fields)): ?>
                            <div class="col-span-full my-1 border-t border-slate-200"></div>
                            <?php foreach ($all_custom_fields as $cf): ?>
                                <label class="flex items-center gap-2 cursor-pointer">
                                    <input type="checkbox" name="custom_fields_check[]" value="<?= htmlspecialchars($cf) ?>" checked class="w-4 h-4 text-blue-600">
                                    <span class="text-[10px] font-bold text-blue-800 uppercase"><?= htmlspecialchars($cf) ?></span>
                                </label>
                            <?php endforeach; ?>
                        <?php endif; ?>
                    </div>
                    <p class="text-[9px] text-slate-400 font-bold mt-2 uppercase tracking-widest text-center">Note: Names, Gender, and Birthdate are always included.</p>
                </div>
            </div>
            <div class="mt-8 pt-6 border-t border-slate-100">
                <button type="submit" onclick="closeAnnexModal()" class="w-full bg-green-600 text-white px-6 py-4 rounded-xl font-black text-[13px] uppercase tracking-widest hover:bg-green-700 shadow-md flex items-center justify-center gap-2 transition-all active:scale-95">
                    <i class="fas fa-file-excel"></i> Generate Excel File
                </button>
            </div>
        </form>
    </div>
</div>

<!-- DOCUMENT VAULT MODAL -->
<div id="docsModal" onclick="if(event.target === this) closeDocsModal()" class="fixed inset-0 bg-slate-900/60 backdrop-blur-sm z-[10000] hidden items-center justify-center p-4">
    <div class="bg-white w-full max-w-3xl rounded-[2rem] shadow-2xl overflow-hidden flex flex-col max-h-[90vh]">
        <div class="p-6 border-b border-slate-100 flex justify-between items-center bg-slate-50">
            <div>
                <h3 class="text-xl font-black text-slate-900 tracking-tight">Applicant Document Vault</h3>
                <p class="text-xs font-bold text-blue-600 uppercase tracking-widest mt-1">Review &amp; Re-Verify Uploaded Files</p>
            </div>
            <button type="button" onclick="closeDocsModal()" class="w-10 h-10 bg-white border border-slate-200 text-slate-600 rounded-full flex items-center justify-center hover:bg-red-50 hover:text-red-600 hover:border-red-200 transition-all shadow-sm active:scale-95" title="Close Vault">
                <svg class="w-5 h-5" fill="none" stroke="currentColor" stroke-width="2.5" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" d="M6 18L18 6M6 6l12 12"></path></svg>
            </button>
        </div>
        <div class="p-6 overflow-y-auto bg-slate-50/50 flex-1">
            <div id="docsLoading" class="text-center py-10 hidden">
                <i class="fas fa-spinner fa-spin text-3xl text-blue-600 mb-3"></i>
                <p class="text-sm font-bold text-slate-500">Retrieving documents...</p>
            </div>
            <div id="docsList" class="space-y-3"></div>
        </div>
    </div>
</div>

<?php if ($has_scoring): ?>
<!-- MERIT RUBRIC SCORING MODAL -->
<div id="scoreModal" onclick="if(event.target === this) closeScoreModal()" class="fixed inset-0 bg-slate-900/60 backdrop-blur-sm z-[10000] hidden items-center justify-center p-4">
    <div class="bg-white w-full max-w-4xl rounded-[2.5rem] shadow-2xl overflow-hidden flex flex-col max-h-[90vh]">
        <form action="../actions/process_crud.php" method="post" class="flex flex-col flex-1 min-h-0">
            <input type="hidden" name="module" value="applications">
            <input type="hidden" name="action" value="score">
            <input type="hidden" id="modalAppId" name="id">
            <input type="hidden" id="finalScoreInput" name="score">

            <div class="p-8 border-b border-slate-100 bg-slate-50 flex justify-between items-center shrink-0">
                <div>
                    <h3 class="text-xl font-black text-slate-900 uppercase tracking-tight">Merit Rubric</h3>
                    <p id="modalStudentName" class="text-md text-blue-600 font-bold mt-1 uppercase tracking-widest">Name</p>
                </div>
                <div class="flex items-center gap-6">
                    <div class="text-right">
                        <p class="text-3xl font-black text-green-600"><span id="displayTotal">0</span><span class="text-md text-slate-300">/100</span></p>
                    </div>
                    <button type="button" onclick="closeScoreModal()" class="w-10 h-10 bg-white border border-slate-200 text-slate-600 rounded-full flex items-center justify-center hover:bg-red-50 hover:text-red-600 hover:border-red-200 transition-all shadow-sm active:scale-95" title="Close Scoring">
                        <svg class="w-5 h-5" fill="none" stroke="currentColor" stroke-width="2.5" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" d="M6 18L18 6M6 6l12 12"></path></svg>
                    </button>
                </div>
            </div>

            <div class="p-8 overflow-y-auto flex-1 space-y-6 custom-scrollbar">
                <div class="grid grid-cols-2 gap-4">
                    <div class="bg-blue-50 p-4 rounded-xl border border-blue-100 col-span-2">
                        <p class="text-[9px] font-black text-blue-500 uppercase tracking-widest mb-1">Declared GWA</p>
                        <p class="font-black text-blue-700 text-lg" id="refGPA"></p>
                    </div>
                </div>

                <div class="border-t border-slate-100 pt-6">
                    <h4 class="text-[14px] font-black uppercase tracking-widest mb-4 text-slate-900">Applicant's Form Answers</h4>
                    <div id="modalCustomAnswers" class="grid grid-cols-1 md:grid-cols-2 gap-4"></div>
                </div>

                <div class="border-t border-slate-100 pt-6">
                    <h4 class="text-[14px] font-black uppercase tracking-widest mb-4 text-slate-900">Scoring Breakdown</h4>
                    <div id="rubricPolicy" class="mb-4 p-4 rounded-xl bg-violet-50 border border-violet-100 text-xs text-violet-800"></div>
                    <div id="dynamicCriteriaContainer" class="space-y-3"></div>
                </div>
                <label class="block text-xs font-black uppercase text-slate-500">Overall evaluator comments<textarea name="evaluator_comments" id="evaluatorComments" minlength="10" rows="3" class="mt-2 w-full p-3 rounded-xl border border-slate-200"></textarea></label>
                <label class="flex items-start gap-3 p-4 rounded-xl bg-amber-50 border border-amber-200 text-sm font-bold text-amber-900"><input type="checkbox" name="coi_certification" value="1" required class="mt-1"><span>I certify that no relative, personally known applicant, financial interest, or other prohibited relationship is involved.</span></label>
            </div>

            <div class="p-8 bg-slate-50 border-t border-slate-100 flex justify-end gap-3 shrink-0">
                <button type="button" onclick="closeScoreModal()" class="px-6 py-3 font-black text-[14px] uppercase tracking-widest text-slate-500 hover:text-red-500 transition-colors">Cancel</button>
                <button type="submit" id="submitBtn" disabled class="bg-slate-300 text-slate-500 px-10 py-3 rounded-xl font-black text-[14px] uppercase tracking-widest transition-all shadow-sm">Submit Final Score</button>
            </div>
        </form>
    </div>
</div>
<?php endif; ?>

<!-- DOCUMENT VIEWER MODAL WITH AI SCANNER PANEL -->
<div id="docViewerModal" onclick="if(event.target === this) closeViewerModal()" class="fixed inset-0 z-[100000] bg-slate-950/90 backdrop-blur-md hidden items-center justify-center p-4 md:p-10">
    <div class="bg-white w-full max-w-5xl h-full max-h-[90vh] rounded-[1.5rem] lg:rounded-[2rem] shadow-2xl relative flex flex-col overflow-hidden">
        <div class="flex justify-between items-center p-4 lg:p-6 border-b border-slate-100 bg-slate-50 relative z-20">
            <div>
                <h3 id="modalDocTitle" class="text-lg lg:text-xl font-black text-slate-900 uppercase tracking-tight">Document Viewer</h3>
                <p class="text-[14px] lg:text-xs font-bold text-slate-400 mt-1">ScholarLink Secure File Preview</p>
            </div>
            <div class="flex items-center gap-4">
                <button type="button" id="aiScanBtn" onclick="runAIScanner()" class="flex items-center justify-center gap-2 bg-gradient-to-r from-purple-600 to-indigo-600 text-white px-6 py-2.5 rounded-full font-black text-[12px] uppercase tracking-widest shadow-lg shadow-purple-500/30 hover:scale-105 transition-all">
                    <span id="aiScanIcon" class="text-lg">🪄</span>
                    <span id="aiScanText">AI Verify Authenticity</span>
                </button>
                <button type="button" onclick="closeViewerModal()" class="w-10 h-10 bg-white border border-slate-200 text-slate-600 rounded-full flex items-center justify-center hover:bg-red-50 hover:text-red-600 hover:border-red-200 transition-all shadow-sm active:scale-95" title="Close Viewer">
                    <svg class="w-5 h-5" fill="none" stroke="currentColor" stroke-width="2.5" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" d="M6 18L18 6M6 6l12 12"></path></svg>
                </button>
            </div>
        </div>

        <div id="viewerCanvas" class="flex-1 bg-slate-200 overflow-hidden relative flex items-center justify-center">
            <img id="docImage" src="" draggable="false" class="hidden max-h-[80vh] max-w-full rounded-xl shadow-2xl bg-white select-none">
            <iframe id="docIframe" src="" class="hidden w-full h-[70vh] rounded-xl border border-slate-300 shadow-sm bg-white relative z-10" frameborder="0"></iframe>

            <div id="aiAnalysisResults" class="hidden absolute top-4 right-4 md:top-8 md:right-8 w-[90%] md:w-80 bg-white/95 backdrop-blur-xl border border-slate-200 shadow-2xl rounded-[1.5rem] p-6 z-50 transition-all">
                <h4 class="text-sm font-black text-slate-900 mb-4 border-b border-slate-100 pb-3 flex items-center gap-2">
                    <span class="text-lg">🤖</span> AI Analysis Report
                </h4>
                <div class="mb-4 rounded-xl bg-purple-50 border border-purple-200 p-3 text-[10px] font-bold text-purple-800"><strong>AI suggestion only.</strong> This result cannot automatically reject an applicant. Low-confidence or adverse findings require authorized manual verification.</div>
                <div id="aiEvidenceDetails" class="mb-4 text-[10px] text-slate-600 space-y-2"></div>
                <div class="mb-5">
                    <p class="text-[10px] font-black text-slate-400 uppercase tracking-widest mb-1.5">Authenticity &amp; Layout Check</p>
                    <div id="aiAuthStatus" class="flex items-center gap-2 text-sm font-black text-slate-900 bg-slate-50 p-2.5 rounded-xl border border-slate-100">--</div>
                    <p id="aiAuthDetails" class="text-[10px] font-bold text-slate-500 mt-2 leading-relaxed">Waiting for scan...</p>
                </div>
                <div class="mb-6">
                    <p class="text-[10px] font-black text-slate-400 uppercase tracking-widest mb-1.5">Qualification Check</p>
                    <div id="aiQualStatus" class="flex items-center gap-2 text-sm font-black text-slate-900 bg-slate-50 p-2.5 rounded-xl border border-slate-100">--</div>
                    <p id="aiQualDetails" class="text-[10px] font-bold text-slate-500 mt-2 leading-relaxed">Waiting for scan...</p>
                </div>
                <button type="button" onclick="document.getElementById('aiAnalysisResults').classList.add('hidden')" class="w-full bg-slate-900 text-white py-3 rounded-xl text-xs font-black uppercase tracking-widest shadow-md hover:bg-slate-800 transition-all active:scale-95">Dismiss</button>
                <a href="ai_reviews.php" onclick="event.preventDefault(); openReviewCenter(0, 'ai_reviews.php');" class="mt-2 block text-center text-[10px] font-black uppercase tracking-widest text-purple-700">Open manual review queue →</a>
            </div>

            <div id="zoomControls" class="absolute bottom-6 left-1/2 -translate-x-1/2 bg-slate-900/90 backdrop-blur-md p-2 rounded-2xl flex items-center gap-2 z-40 hidden shadow-2xl border border-white/10">
                <button type="button" onclick="zoomImage(-0.2)" class="w-10 h-10 bg-white/10 hover:bg-white/20 text-white rounded-xl flex items-center justify-center transition-all">➖</button>
                <button type="button" onclick="resetZoom()" class="px-4 h-10 bg-white/10 hover:bg-white/20 text-white font-black text-[12px] rounded-xl flex items-center justify-center transition-all uppercase tracking-widest">Reset</button>
                <button type="button" onclick="zoomImage(0.2)" class="w-10 h-10 bg-white/10 hover:bg-white/20 text-white rounded-xl flex items-center justify-center transition-all">➕</button>
            </div>
        </div>
    </div>
</div>

<!-- STUDENT PROFILE MODAL -->
<div id="profileModal" onclick="if(event.target === this) closeProfileModal()" class="fixed inset-0 bg-slate-900/60 backdrop-blur-sm z-[9998] hidden items-center justify-center p-4">
    <div class="bg-white w-full max-w-4xl rounded-[2.5rem] shadow-2xl overflow-hidden animate-in fade-in zoom-in duration-200">
        <div class="p-8 border-b border-slate-100 flex justify-between items-center bg-slate-50">
            <div>
                <h3 class="text-2xl font-black text-slate-900 uppercase tracking-tight">Student Profile</h3>
                <p class="text-[14px] text-blue-600 font-bold mt-1 uppercase tracking-widest">Detailed Scholar Overview</p>
            </div>
            <button type="button" onclick="closeProfileModal()" class="w-10 h-10 bg-white border border-slate-200 text-slate-600 rounded-full flex items-center justify-center hover:bg-red-50 hover:text-red-600 hover:border-red-200 transition-all shadow-sm active:scale-95" title="Close Profile">
                <svg class="w-5 h-5" fill="none" stroke="currentColor" stroke-width="2.5" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" d="M6 18L18 6M6 6l12 12"></path></svg>
            </button>
        </div>
        <div class="p-10">
            <div class="grid grid-cols-1 lg:grid-cols-3 gap-8">
                <div class="text-center bg-slate-50 p-8 rounded-[2rem] border border-slate-200">
                    <div id="prof-initial" class="w-24 h-24 bg-blue-600 text-white rounded-[2rem] flex items-center justify-center text-4xl font-black mx-auto mb-6 shadow-xl shadow-blue-200">A</div>
                    <h3 id="prof-name" class="text-xl font-black text-slate-900 mb-1 leading-tight">Name</h3>
                    <p id="prof-id" class="text-[14px] font-black text-slate-900 uppercase tracking-widest">ID Number</p>
                </div>

                <div class="lg:col-span-2 space-y-6 max-h-[60vh] overflow-y-auto pr-2">
                    <h4 class="text-[11px] font-black text-slate-400 uppercase tracking-widest border-b border-slate-100 pb-2">Basic Info</h4>
                    <div class="grid grid-cols-2 gap-4">
                        <div class="bg-slate-50 p-3 rounded-xl border border-slate-100"><p class="text-[10px] font-black text-slate-500 uppercase tracking-widest mb-1">Program</p><p id="prof-program" class="text-sm font-bold text-slate-900 truncate">N/A</p></div>
                        <div class="bg-green-50 p-3 rounded-xl border border-green-100"><p class="text-[10px] font-black text-green-600 uppercase tracking-widest mb-1">Verified GWA</p><p id="prof-gwa" class="text-sm font-black text-green-700">0.00</p></div>
                        <div class="bg-slate-50 p-3 rounded-xl border border-slate-100"><p class="text-[10px] font-black text-slate-500 uppercase tracking-widest mb-1">Email &amp; Contact</p><p class="text-xs font-bold text-blue-600 truncate mb-0.5" id="prof-email">N/A</p><p class="text-xs font-bold text-slate-900" id="prof-contact">N/A</p></div>
                        <div class="bg-slate-50 p-3 rounded-xl border border-slate-100"><p class="text-[10px] font-black text-slate-500 uppercase tracking-widest mb-1">Gender &amp; Birth Date</p><p class="text-xs font-bold text-slate-900 mb-0.5" id="prof-gender">N/A</p><p class="text-xs font-bold text-slate-900" id="prof-dob">N/A</p></div>
                    </div>

                    <h4 class="text-[11px] font-black text-slate-400 uppercase tracking-widest border-b border-slate-100 pb-2 mt-4">Identifications</h4>
                    <div class="grid grid-cols-3 gap-4">
                        <div class="bg-slate-50 p-3 rounded-xl border border-slate-100"><p class="text-[10px] font-black text-slate-500 uppercase tracking-widest mb-1">LRN</p><p id="prof-lrn" class="text-xs font-bold text-slate-900 truncate">N/A</p></div>
                        <div class="bg-slate-50 p-3 rounded-xl border border-slate-100"><p class="text-[10px] font-black text-slate-500 uppercase tracking-widest mb-1">PhilSys ID</p><p id="prof-philsys" class="text-xs font-bold text-slate-900 truncate">N/A</p></div>
                        <div class="bg-slate-50 p-3 rounded-xl border border-slate-100"><p class="text-[10px] font-black text-slate-500 uppercase tracking-widest mb-1">4Ps ID</p><p id="prof-4ps" class="text-xs font-bold text-slate-900 truncate">N/A</p></div>
                    </div>

                    <h4 class="text-[11px] font-black text-slate-400 uppercase tracking-widest border-b border-slate-100 pb-2 mt-4">Background &amp; Status</h4>
                    <div class="grid grid-cols-1 gap-4">
                        <div class="bg-slate-50 p-3 rounded-xl border border-slate-100"><p class="text-[10px] font-black text-slate-500 uppercase tracking-widest mb-1">Complete Address</p><p id="prof-address" class="text-xs font-bold text-slate-900">N/A</p></div>
                        <div class="grid grid-cols-2 gap-4">
                            <div class="bg-slate-50 p-3 rounded-xl border border-slate-100"><p class="text-[10px] font-black text-slate-500 uppercase tracking-widest mb-1">Father's Name</p><p id="prof-father" class="text-xs font-bold text-slate-900 truncate">N/A</p></div>
                            <div class="bg-slate-50 p-3 rounded-xl border border-slate-100"><p class="text-[10px] font-black text-slate-500 uppercase tracking-widest mb-1">Mother's Maiden Name</p><p id="prof-mother" class="text-xs font-bold text-slate-900 truncate">N/A</p></div>
                        </div>
                        <div class="grid grid-cols-2 gap-4">
                            <div class="bg-slate-50 p-3 rounded-xl border border-slate-100"><p class="text-[10px] font-black text-slate-500 uppercase tracking-widest mb-1">Disability / IP Group</p><p class="text-xs font-bold text-slate-900 truncate"><span id="prof-disability">None</span> / <span id="prof-indigenous">None</span></p></div>
                            <div class="bg-slate-50 p-3 rounded-xl border border-slate-100"><p class="text-[10px] font-black text-slate-500 uppercase tracking-widest mb-1">Solo Parent Child / First Gen</p><p class="text-xs font-bold text-slate-900 truncate"><span id="prof-soloparent">No</span> / <span id="prof-firstgen">No</span></p></div>
                        </div>
                    </div>
                </div>
            </div>
        </div>
    </div>
</div>

<script>
    let scholarsData = <?= json_encode($jsApplications, JSON_HEX_TAG | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_HEX_AMP | JSON_UNESCAPED_UNICODE) ?>;
    const rubricsCatalog = <?= json_encode($rubricsCatalog, JSON_HEX_TAG | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_HEX_AMP | JSON_UNESCAPED_UNICODE) ?>;
    const activeTabParam = <?= json_encode($active_tab) ?>;

    const masterCards = Array.from(document.querySelectorAll('.app-card'));
    let filteredCards = [...masterCards];
    let itemsPerPage = parseInt(document.getElementById('itemsPerPage')?.value, 10) || 10;
    let currentPage = 1;

    function changeItemsPerPage() {
        itemsPerPage = parseInt(document.getElementById('itemsPerPage')?.value, 10) || 10;
        currentPage = 1;
        renderPagination();
    }

    function predictiveSearch() {
        const query       = (document.getElementById('liveSearch')?.value || '').toLowerCase().trim();
        const schQuery    = (document.getElementById('scholarshipSearch')?.value || '').toLowerCase().trim();
        const courseVal   = (document.getElementById('courseSearch')?.value || '').trim();
        const onlyConf    = !!document.getElementById('conflictsOnlyToggle')?.checked;

        filteredCards = masterCards.filter(card => {
            const cardName  = card.getAttribute('data-name') || '';
            const cardSch   = card.getAttribute('data-scholarship') || '';
            let matchCourse = true;
            if (courseVal.startsWith('college:')) {
                matchCourse = (card.getAttribute('data-college') || '') === courseVal.slice(8);
            } else if (courseVal.startsWith('program:')) {
                matchCourse = (card.getAttribute('data-program-id') || '') === courseVal.slice(8);
            } else if (courseVal !== '') {
                matchCourse = (card.getAttribute('data-course') || '').includes(courseVal.toLowerCase());
            }
            return (!query || cardName.includes(query))
                && (!schQuery || cardSch.includes(schQuery))
                && matchCourse
                && (!onlyConf || card.getAttribute('data-conflict') === '1');
        });
        currentPage = 1;
        renderPagination();
    }

    function clearFilters() {
        ['liveSearch', 'scholarshipSearch', 'courseSearch'].forEach(id => {
            const el = document.getElementById(id);
            if (el) el.value = '';
        });
        const conf = document.getElementById('conflictsOnlyToggle');
        if (conf) conf.checked = false;
        predictiveSearch();
    }

    function syncBulkBar() {
        const checked = Array.from(document.querySelectorAll('.bulk-app-cb:checked'));
        const badge = document.getElementById('bulkSelectedBadge');
        const form = document.getElementById('bulkActionForm');
        if (badge) {
            badge.textContent = checked.length + ' selected';
            badge.classList.toggle('hidden', checked.length === 0);
        }
        if (form) {
            form.classList.toggle('hidden', checked.length === 0);
            form.classList.toggle('flex', checked.length > 0);
        }
    }

    function toggleSelectAllVisible(checked) {
        filteredCards.forEach(card => {
            if (card.style.display === 'none') return;
            const cb = card.querySelector('.bulk-app-cb:not(:disabled)');
            if (cb) cb.checked = checked;
        });
        syncBulkBar();
    }

    function clearBulkSelection() {
        document.querySelectorAll('.bulk-app-cb').forEach(cb => cb.checked = false);
        const all = document.getElementById('bulkSelectAll');
        if (all) all.checked = false;
        syncBulkBar();
    }

    let rejectModalMode = 'single';

    function openRejectModal(mode, appId, studentName, schName, autoReason = '') {
        rejectModalMode = mode;
        const modal = document.getElementById('rejectReasonModal');
        const sub = document.getElementById('rejectModalSubtitle');
        const txt = document.getElementById('rejectReasonText');
        const preset = document.getElementById('rejectPresetSelect');
        const banner = document.getElementById('rejectAutoDetectBanner');
        document.getElementById('rejectAppId').value = appId || '';
        if (preset) preset.value = '';
        if (mode === 'bulk') {
            sub.textContent = `Rejecting ${studentName} — reason will be emailed to each selected applicant`;
        } else {
            sub.textContent = `${studentName} · ${schName}`;
        }
        txt.value = autoReason || '';
        if (banner) banner.classList.toggle('hidden', !autoReason);
        modal.classList.remove('hidden');
        modal.classList.add('flex');
        setTimeout(() => txt.focus(), 50);
    }

    function closeRejectModal() {
        const modal = document.getElementById('rejectReasonModal');
        modal.classList.add('hidden');
        modal.classList.remove('flex');
    }

    function applyRejectPreset(val) {
        if (val) document.getElementById('rejectReasonText').value = val;
    }

    function handleRejectSubmit(e) {
        const reason = (document.getElementById('rejectReasonText')?.value || '').trim();
        if (!reason) {
            e.preventDefault();
            alert('Please provide a reason for rejecting this application.');
            return false;
        }
        if (rejectModalMode === 'bulk') {
            e.preventDefault();
            document.getElementById('bulkRejectionReason').value = reason;
            document.getElementById('bulkTargetStatus').value = 'Rejected';
            const checked = Array.from(document.querySelectorAll('.bulk-app-cb:checked'));
            const container = document.getElementById('bulkHiddenIds');
            container.innerHTML = '';
            checked.forEach(cb => {
                const inp = document.createElement('input');
                inp.type = 'hidden';
                inp.name = 'application_ids[]';
                inp.value = cb.value;
                container.appendChild(inp);
            });
            closeRejectModal();
            document.getElementById('bulkActionForm').submit();
            return false;
        }
        return true;
    }

    function triggerBulk(targetStatus) {
        const checked = Array.from(document.querySelectorAll('.bulk-app-cb:checked'));
        if (!checked.length) { alert('Select at least one application first.'); return; }
        if (targetStatus === 'Rejected') {
            openRejectModal('bulk', '', `${checked.length} selected application(s)`, '', '');
            return;
        }
        const labels = { Shortlisted: 'shortlist', Approved: 'approve', Rejected: 'reject', 'For Resubmission': 'request document resubmission for' };
        if (!confirm(`Are you sure you want to ${labels[targetStatus] || targetStatus} ${checked.length} selected application(s)?`)) return;
        document.getElementById('bulkTargetStatus').value = targetStatus;
        document.getElementById('bulkRejectionReason').value = '';
        const container = document.getElementById('bulkHiddenIds');
        container.innerHTML = '';
        checked.forEach(cb => {
            const inp = document.createElement('input');
            inp.type = 'hidden';
            inp.name = 'application_ids[]';
            inp.value = cb.value;
            container.appendChild(inp);
        });
        document.getElementById('bulkActionForm').submit();
    }

    function submitBulkAction() { return true; }

    function renderPagination() {
        masterCards.forEach(card => card.style.display = 'none');
        const emptyState = document.getElementById('emptyState');
        const paginationControls = document.getElementById('paginationControls');
        const pageInfo = document.getElementById('pageInfo');

        if (filteredCards.length === 0) {
            if (emptyState) emptyState.classList.remove('hidden');
            if (paginationControls) paginationControls.innerHTML = '';
            if (pageInfo) pageInfo.textContent = '';
            return;
        }
        if (emptyState) emptyState.classList.add('hidden');

        const totalPages = Math.max(1, Math.ceil(filteredCards.length / itemsPerPage));
        if (currentPage > totalPages) currentPage = totalPages;
        const start = (currentPage - 1) * itemsPerPage;
        const end = Math.min(start + itemsPerPage, filteredCards.length);

        filteredCards.slice(start, end).forEach(card => { card.style.display = 'flex'; });

        if (pageInfo) {
            pageInfo.textContent = `Showing ${start + 1}–${end} of ${filteredCards.length} application${filteredCards.length === 1 ? '' : 's'}`;
        }
        if (paginationControls) {
            if (totalPages <= 1) {
                paginationControls.innerHTML = '';
            } else {
                let btnHtml = `<button type="button" onclick="changePage(${currentPage - 1})" ${currentPage === 1 ? 'disabled' : ''} class="w-10 h-10 rounded-xl font-black text-sm flex items-center justify-center transition-all ${currentPage === 1 ? 'bg-slate-100 text-slate-400 cursor-not-allowed' : 'bg-white border border-slate-200 text-slate-700 hover:bg-slate-100'}">&larr;</button>`;
                for (let i = 1; i <= totalPages; i++) {
                    if (i === 1 || i === totalPages || Math.abs(i - currentPage) <= 1) {
                        btnHtml += `<button type="button" onclick="changePage(${i})" class="w-10 h-10 rounded-xl font-black text-sm flex items-center justify-center transition-all ${currentPage === i ? 'bg-slate-900 text-white shadow-md' : 'bg-white border border-slate-200 text-slate-700 hover:bg-slate-100'}">${i}</button>`;
                    } else if (Math.abs(i - currentPage) === 2) {
                        btnHtml += `<span class="w-7 h-10 flex items-center justify-center text-slate-400 font-bold">…</span>`;
                    }
                }
                btnHtml += `<button type="button" onclick="changePage(${currentPage + 1})" ${currentPage === totalPages ? 'disabled' : ''} class="w-10 h-10 rounded-xl font-black text-sm flex items-center justify-center transition-all ${currentPage === totalPages ? 'bg-slate-100 text-slate-400 cursor-not-allowed' : 'bg-white border border-slate-200 text-slate-700 hover:bg-slate-100'}">&rarr;</button>`;
                paginationControls.innerHTML = btnHtml;
            }
        }
    }

    function changePage(page) {
        const totalPages = Math.ceil(filteredCards.length / itemsPerPage);
        if (page < 1 || page > totalPages) return;
        currentPage = page;
        renderPagination();
        document.getElementById('applicationsGrid')?.scrollIntoView({ behavior: 'smooth' });
    }

    document.addEventListener('DOMContentLoaded', () => {
        if ((document.getElementById('courseSearch')?.value || '') !== '') {
            predictiveSearch();
        } else {
            renderPagination();
        }
    });

    function openAnnexModal() {
        const m = document.getElementById('annexModal');
        m.classList.remove('hidden'); m.classList.add('flex');
    }
    function closeAnnexModal() {
        const m = document.getElementById('annexModal');
        m.classList.add('hidden'); m.classList.remove('flex');
    }

<?php if ($is_internal): ?>
    async function editGWA(userId, currentGWA) {
        const newGWA = prompt("Update verified GWA based on the submitted Report of Grades:", currentGWA);
        if (newGWA !== null && newGWA.trim() !== "" && !isNaN(newGWA)) {
            const formattedGWA = parseFloat(newGWA).toFixed(2);
            const formData = new FormData();
            formData.append('module', 'users');
            formData.append('action', 'update_gwa');
            formData.append('user_id', userId);
            formData.append('gwa', formattedGWA);
            try {
                await fetch('../actions/process_crud.php', { method: 'POST', body: formData });
                const el = document.getElementById('gwa_display_' + userId);
                if (el) el.innerText = formattedGWA;
                const appIndex = scholarsData.findIndex(a => a.UserID == userId);
                if (appIndex !== -1) scholarsData[appIndex].GPA = formattedGWA;
                alert('Official GWA successfully updated!');
            } catch (e) {
                alert('Error updating GWA.');
            }
        }
    }
<?php endif; ?>

<?php if ($has_scoring): ?>
    function triggerScoreModal(appId) {
        const app = scholarsData.find(a => a.ApplicationID == appId);
        if (!app) { alert("Applicant data not found."); return; }

        document.getElementById('modalAppId').value = app.ApplicationID;
        document.querySelector('#scoreModal input[name="coi_certification"]').checked = false;
        document.getElementById('evaluatorComments').value = '';
        document.getElementById('modalStudentName').innerText = app.FirstName + ' ' + app.LastName;
        document.getElementById('refGPA').innerText = app.GPA || 'N/A';

        const ansContainer = document.getElementById('modalCustomAnswers');
        ansContainer.innerHTML = '';
        if (app.CustomAnswers && app.CustomAnswers.trim() !== '') {
            app.CustomAnswers.split('|~|').forEach(ans => {
                const parts = ans.split('~^~');
                if (parts.length >= 3) {
                    const [fieldName, fieldType, answerText] = parts;
                    const safeAnswer = answerText ? answerText.replace(/</g, "&lt;").replace(/>/g, "&gt;") : '<i>No answer provided</i>';
                    const safeLabel  = fieldName.replace(/</g, "&lt;").replace(/>/g, "&gt;");
                    let html = `<div class="${fieldType === 'Paragraph' || fieldType === 'Textarea' ? 'col-span-full' : ''}"><p class="text-[10px] font-black text-slate-400 uppercase tracking-widest mb-2">${safeLabel}</p>`;
                    html += (fieldType === 'Paragraph' || fieldType === 'Textarea')
                        ? `<div class="p-5 bg-slate-50 rounded-xl border border-slate-100 text-sm text-slate-700 leading-relaxed whitespace-pre-wrap font-medium">${safeAnswer}</div>`
                        : `<p class="font-bold text-slate-900 text-sm p-4 bg-slate-50 border border-slate-100 rounded-xl">${safeAnswer}</p>`;
                    html += `</div>`;
                    ansContainer.innerHTML += html;
                }
            });
        } else {
            ansContainer.innerHTML = '<p class="text-sm font-medium text-slate-400 italic col-span-full">No custom form answers provided.</p>';
        }

        const criteriaContainer = document.getElementById('dynamicCriteriaContainer');
        criteriaContainer.innerHTML = '';
        const rubric = (app.RubricKey && rubricsCatalog[app.RubricKey]) ? rubricsCatalog[app.RubricKey] : {};
        const criteria = rubric.criteria || [];
        document.getElementById('rubricPolicy').innerHTML = `<b>Passing score:</b> ${rubric.PassingScore || 75}/100 &nbsp; <b>Tie breaker:</b> ${rubric.TieBreakingRules || 'Highest score, GWA, then submission time.'}`;
        document.getElementById('evaluatorComments').required = !!parseInt(rubric.GeneralCommentsRequired || 0);

        if (criteria.length > 0) {
            criteria.forEach(crit => {
                criteriaContainer.innerHTML += `
                    <div class="bg-white p-4 border border-slate-200 rounded-xl grid md:grid-cols-[1fr_9rem_1fr] items-center gap-4">
                        <label class="font-black uppercase text-black">${crit.CriteriaName}<span class="block text-[10px] text-violet-600">${crit.WeightPercent}% · max ${crit.MaximumScore}</span></label>
                        <input name="criteria_scores[${crit.CriteriaID}]" data-max="${crit.MaximumScore}" data-weight="${crit.WeightPercent}" type="number" oninput="calculateTotal()" required min="0" max="${crit.MaximumScore}" step="0.01" placeholder="Score" class="dynamic-score-input w-full bg-slate-50 border p-2 rounded-lg font-black text-center">
                        <input name="criteria_comments[${crit.CriteriaID}]" ${parseInt(crit.CommentRequired || 0) ? 'required minlength="5"' : ''} placeholder="${parseInt(crit.CommentRequired || 0) ? 'Required comment' : 'Optional comment'}" class="w-full bg-slate-50 border p-2 rounded-lg text-sm">
                    </div>`;
            });
        } else {
            criteriaContainer.innerHTML = `<div class="p-4 bg-red-50 text-red-700 rounded-xl font-bold">Configure an active scoring rubric before evaluating.</div>`;
        }

        calculateTotal();
        document.getElementById('scoreModal').classList.remove('hidden');
        document.getElementById('scoreModal').classList.add('flex');
        document.body.style.overflow = 'hidden';
    }

    function calculateTotal() {
        const inputs = document.querySelectorAll('.dynamic-score-input');
        let total = 0, isFilled = false;
        inputs.forEach(input => {
            total += ((parseFloat(input.value) || 0) / (parseFloat(input.dataset.max) || 1)) * (parseFloat(input.dataset.weight) || 0);
            if (input.value !== '') isFilled = true;
        });
        total = Math.min(100, Math.round(total * 100) / 100);
        document.getElementById('displayTotal').innerText = total;
        document.getElementById('finalScoreInput').value = total;
        const btn = document.getElementById('submitBtn');
        btn.disabled = !isFilled;
        btn.className = isFilled
            ? 'bg-slate-900 text-white px-10 py-3 rounded-xl font-black text-[14px] uppercase tracking-widest hover:bg-green-600 shadow-xl transition-all active:scale-[0.98]'
            : 'bg-slate-300 text-slate-500 px-10 py-3 rounded-xl font-black text-[14px] uppercase tracking-widest transition-all';
    }

    function closeScoreModal() {
        document.getElementById('scoreModal').classList.add('hidden');
        document.getElementById('scoreModal').classList.remove('flex');
        document.body.style.overflow = 'auto';
    }
<?php endif; ?>

    async function openDocsModal(appId, minGWA, appStatus = 'Pending') {
        const modal = document.getElementById('docsModal');
        const list = document.getElementById('docsList');
        const loader = document.getElementById('docsLoading');
        modal.classList.remove('hidden'); modal.classList.add('flex');
        document.body.style.overflow = 'hidden';
        list.innerHTML = ''; loader.classList.remove('hidden');

        try {
            const response = await fetch(`../actions/get_application_docs.php?app_id=${appId}&t=${Date.now()}`);
            const docs = await response.json();
            loader.classList.add('hidden');

            if (!Array.isArray(docs) || docs.length === 0) {
                list.innerHTML = `<div class="text-center py-6 text-slate-500 font-bold text-sm bg-white rounded-xl border border-slate-200">No documents submitted for this application.</div>`;
                return;
            }

            docs.forEach(doc => {
                const ext = doc.FilePath.split('.').pop().toLowerCase();
                const isImage = ['jpg', 'jpeg', 'png', 'webp'].includes(ext);
                const icon = isImage ? 'fa-image text-purple-500' : 'fa-file-pdf text-red-500';
                const statusBadge = doc.VerificationStatus === 'Verified'
                    ? `<span class="bg-green-100 text-green-700 px-2 py-0.5 rounded text-[9px] font-black uppercase tracking-widest border border-green-200 ml-2">Verified</span>`
                    : (doc.VerificationStatus === 'Rejected'
                        ? `<span class="bg-red-100 text-red-700 px-2 py-0.5 rounded text-[9px] font-black uppercase tracking-widest border border-red-200 ml-2">Rejected</span>`
                        : `<span class="bg-orange-100 text-orange-700 px-2 py-0.5 rounded text-[9px] font-black uppercase tracking-widest border border-orange-200 ml-2">Pending</span>`);

                let actionForms = '';
                if (appStatus !== 'Approved' && appStatus !== 'Rejected') {
                    actionForms = `
                        <div class="flex gap-2 m-0 ml-2">
                            <button type="button" onclick="verifyDocAJAX(${doc.SubmittedDocID}, 'Rejected', ${appId}, ${minGWA}, '${appStatus}')"
                                class="px-3 py-1.5 rounded-lg text-[10px] font-black uppercase transition-all shadow-sm active:scale-95 border ${doc.VerificationStatus === 'Rejected' ? 'bg-red-500 text-white border-red-600' : 'bg-white text-red-500 hover:bg-red-50 border-red-200'}">
                                ${doc.VerificationStatus === 'Rejected' ? 'Rejected' : 'Reject'}
                            </button>
                            <button type="button" onclick="verifyDocAJAX(${doc.SubmittedDocID}, 'Verified', ${appId}, ${minGWA}, '${appStatus}')"
                                class="px-3 py-1.5 rounded-lg text-[10px] font-black uppercase transition-all shadow-sm active:scale-95 border ${doc.VerificationStatus === 'Verified' ? 'bg-green-600 text-white border-green-700' : 'bg-slate-900 text-white hover:bg-green-600 border-slate-900'}">
                                ${doc.VerificationStatus === 'Verified' ? 'Verified' : 'Verify'}
                            </button>
                        </div>`;
                }

                list.innerHTML += `
                    <div class="flex items-center justify-between p-4 bg-white rounded-xl border border-slate-200 shadow-sm hover:border-blue-300 transition-colors">
                        <div class="flex items-center gap-4">
                            <div class="w-10 h-10 rounded-lg bg-slate-50 flex items-center justify-center text-xl shrink-0"><i class="fas ${icon}"></i></div>
                            <div class="min-w-0 pr-2">
                                <h4 class="text-sm font-bold text-slate-900 flex items-center flex-wrap gap-y-1">${doc.DocumentType} ${statusBadge}</h4>
                                <p class="text-[10px] text-slate-400 font-bold uppercase tracking-widest mt-0.5">${ext.toUpperCase()} File</p>
                            </div>
                        </div>
                        <div class="flex items-center">
                            <button type="button" onclick="openViewerModal('${doc.FilePath}', '${doc.DocumentType}', ${minGWA}, ${appId})" class="bg-blue-50 hover:bg-blue-600 text-blue-600 hover:text-white px-4 py-2 rounded-lg text-[11px] font-black uppercase tracking-widest transition-colors border border-blue-200">
                                View 👁️
                            </button>
                            ${actionForms}
                        </div>
                    </div>`;
            });
        } catch (error) {
            loader.classList.add('hidden');
            list.innerHTML = `<div class="text-center py-6 text-red-500 font-bold text-sm bg-red-50 rounded-xl">Error loading submitted documents.</div>`;
        }
    }

    async function verifyDocAJAX(docId, status, appId, minGWA, appStatus) {
        if (!confirm(`Are you sure you want to mark this document as ${status}?`)) return;
        try {
            await fetch('../actions/process_crud.php', {
                method: 'POST',
                headers: { 'Content-Type': 'application/x-www-form-urlencoded' },
                body: new URLSearchParams({
                    module: 'verification',
                    action: 'update_status',
                    id: docId,
                    status: status,
                    return_url: 'manage_applications.php?tab=' + encodeURIComponent(activeTabParam),
                })
            });
            openDocsModal(appId, minGWA, appStatus);
        } catch (error) {
            alert("Error updating document status.");
        }
    }

    function closeDocsModal() {
        document.getElementById('docsModal').classList.add('hidden');
        document.getElementById('docsModal').classList.remove('flex');
        document.body.style.overflow = 'auto';
    }

    let currentZoom = 1, translateX = 0, translateY = 0;
    let currentViewedFile = "", currentReqGWA = 0, currentAppID = 0;
    const imgElement = document.getElementById('docImage'), viewerCanvas = document.getElementById('viewerCanvas');

    function applyTransform() { imgElement.style.transform = `translate(${translateX}px, ${translateY}px) scale(${currentZoom})`; }
    function zoomImage(step) { currentZoom = Math.max(0.5, Math.min(5, currentZoom + step)); applyTransform(); }
    function resetZoom() { currentZoom = 1; translateX = 0; translateY = 0; applyTransform(); }
    viewerCanvas?.addEventListener('wheel', e => { if (!imgElement.classList.contains('hidden')) { e.preventDefault(); zoomImage(e.deltaY > 0 ? -0.1 : 0.1); } }, { passive: false });

    function openViewerModal(fileUrl, docType, reqGWA, appID) {
        currentViewedFile = fileUrl; currentReqGWA = reqGWA; currentAppID = appID;
        document.getElementById('modalDocTitle').innerText = docType;
        document.getElementById('aiAnalysisResults').classList.add('hidden');
        resetZoom();
        const rootPath = `../${fileUrl.replace('../', '')}`;
        const ext = fileUrl.split('.').pop().toLowerCase();
        if (['jpg', 'jpeg', 'png', 'gif', 'webp'].includes(ext)) {
            document.getElementById('docIframe').classList.add('hidden');
            document.getElementById('docImage').classList.remove('hidden');
            document.getElementById('docImage').src = rootPath;
            document.getElementById('zoomControls').classList.remove('hidden');
        } else {
            document.getElementById('docImage').classList.add('hidden');
            document.getElementById('docIframe').classList.remove('hidden');
            document.getElementById('docIframe').src = rootPath;
            document.getElementById('zoomControls').classList.add('hidden');
        }
        document.getElementById('docViewerModal').classList.add('modal-active');
    }

    function closeViewerModal() {
        document.getElementById('docViewerModal').classList.remove('modal-active');
        document.getElementById('aiAnalysisResults').classList.add('hidden');
        setTimeout(() => { document.getElementById('docIframe').src = ""; document.getElementById('docImage').src = ""; resetZoom(); }, 200);
    }

    async function runAIScanner() {
        const btn = document.getElementById('aiScanBtn'), icon = document.getElementById('aiScanIcon'), text = document.getElementById('aiScanText');
        const reportPanel = document.getElementById('aiAnalysisResults');
        if (!currentViewedFile) return;

        btn.classList.remove('from-purple-600', 'to-indigo-600');
        btn.classList.add('bg-slate-800', 'cursor-wait');
        icon.classList.add('animate-spin'); icon.innerText = "⏳";
        text.innerText = "Scanning Structure...";
        reportPanel.classList.add('hidden');

        try {
            const expectedDocType = document.getElementById('modalDocTitle').innerText;
            const response = await fetch('../actions/ai_scan_document.php', {
                method: 'POST',
                headers: { 'Content-Type': 'application/json' },
                body: JSON.stringify({ file_url: currentViewedFile, document_type: expectedDocType, required_gwa: currentReqGWA, application_id: currentAppID })
            });
            const data = await response.json();
            icon.classList.remove('animate-spin');
            reportPanel.classList.remove('hidden');

            if (data.success) {
                const safeAIText = v => String(v ?? '').replace(/[&<>'"]/g, c => ({ '&':'&amp;', '<':'&lt;', '>':'&gt;', "'":'&#39;', '"':'&quot;' }[c]));
                btn.classList.remove('bg-slate-800'); btn.classList.add('from-green-500', 'to-emerald-600');
                icon.innerText = "✅"; text.innerText = "AI SCAN COMPLETE";

                const authEl = document.getElementById('aiAuthStatus'), authDet = document.getElementById('aiAuthDetails');
                if (data.authenticity.is_authentic) {
                    authEl.innerHTML = `<span class="text-green-500 text-lg">🛡️</span> <span class="text-green-700">Valid Document Match</span>`;
                    authDet.innerHTML = `Layout and structure appear consistent with <b>${safeAIText(expectedDocType)}</b>.<br><b>Confidence:</b> ${Number(data.authenticity.confidence).toFixed(1)}%<br><b>Source:</b> ${safeAIText(data.authenticity.source_document)} → ${safeAIText(data.authenticity.source_field)}`;
                } else {
                    authEl.innerHTML = `<span class="text-amber-500 text-lg">⚠️</span> <span class="text-amber-700">Potential issue — manual review</span>`;
                    authDet.innerHTML = `<b>AI explanation:</b> ${safeAIText(data.authenticity.flag_reason)}<br><b>Confidence:</b> ${Number(data.authenticity.confidence).toFixed(1)}%<br><b>Source:</b> ${safeAIText(data.authenticity.source_document)} → ${safeAIText(data.authenticity.source_field)}`;
                }

                const qualEl = document.getElementById('aiQualStatus'), qualDet = document.getElementById('aiQualDetails');
                if (data.qualification.is_applicable) {
                    if (data.qualification.is_qualified === null) {
                        qualEl.innerHTML = `<span class="text-amber-500 text-lg">🔎</span> <span class="text-amber-700">Needs manual review</span>`;
                        qualDet.textContent = `Extracted GWA: ${data.qualification.extracted_gwa} (Required: ${Number(currentReqGWA)}). Check the document by hand before relying on this GWA.`;
                    } else if (data.qualification.is_qualified) {
                        qualEl.innerHTML = `<span class="text-blue-500 text-lg">🎯</span> <span class="text-blue-700">Qualified (GWA Met)</span>`;
                        qualDet.innerHTML = `Extracted GWA: <b>${safeAIText(data.qualification.extracted_gwa)}</b> (Required: ${Number(currentReqGWA)})<br><b>Confidence:</b> ${Number(data.qualification.confidence).toFixed(1)}%<br><b>Source:</b> ${safeAIText(data.qualification.source_document)} → ${safeAIText(data.qualification.source_field)}`;
                    } else {
                        qualEl.innerHTML = `<span class="text-orange-500 text-lg">⚠️</span> <span class="text-orange-700">Criterion appears unmet — verify manually</span>`;
                        qualDet.innerHTML = `Extracted GWA: <b>${safeAIText(data.qualification.extracted_gwa)}</b> (Required: ${Number(currentReqGWA)})<br><b>Confidence:</b> ${Number(data.qualification.confidence).toFixed(1)}%<br><b>Source:</b> ${safeAIText(data.qualification.source_document)} → ${safeAIText(data.qualification.source_field)}`;
                    }
                } else {
                    qualEl.innerHTML = `<span class="text-slate-400 text-lg">ℹ️</span> <span class="text-slate-600">N/A for this file</span>`;
                    qualDet.innerHTML = `This document type does not require GWA threshold evaluation.`;
                }
                const evidence = document.getElementById('aiEvidenceDetails');
                const failures = (data.failed_criteria || []).map(f => `<div class="rounded-lg bg-red-50 border border-red-100 p-2"><b>${safeAIText(f.criterion)}</b><br>${safeAIText(f.explanation)}</div>`).join('');
                evidence.innerHTML = `<div class="rounded-lg ${data.manual_verification_required ? 'bg-amber-50 border-amber-200' : 'bg-blue-50 border-blue-200'} border p-2 font-black">${data.manual_verification_required ? 'Manual verification required before any adverse action.' : 'Human confirmation is still required for a final decision.'}</div>${failures}`;
            } else {
                throw new Error(data.error || "Scan failed");
            }
        } catch (error) {
            icon.classList.remove('animate-spin'); btn.classList.remove('bg-slate-800'); btn.classList.add('from-red-500', 'to-rose-600');
            icon.innerText = "❌"; text.innerText = "SCAN ERROR";
            alert(error.message);
        }
        setTimeout(() => { btn.classList.remove('from-green-500', 'to-emerald-600', 'from-red-500', 'to-rose-600', 'cursor-wait'); btn.classList.add('from-purple-600', 'to-indigo-600'); icon.innerText = "🪄"; text.innerText = "AI Verify Authenticity"; }, 3000);
    }

    function openProfileModal(uid) {
        const s = scholarsData.find(item => item.UserID == uid);
        if (!s) return;
        document.getElementById('prof-initial').innerText = (s.FirstName || 'S').charAt(0);
        document.getElementById('prof-name').innerText = (s.FirstName || '') + ' ' + (s.LastName || '');
        document.getElementById('prof-id').innerText = s.StudentID_Num || 'N/A';
        document.getElementById('prof-program').innerText = s.Major || 'N/A';
        document.getElementById('prof-gwa').innerText = s.GPA || '0.00';
        document.getElementById('prof-email').innerText = s.Email || 'N/A';
        document.getElementById('prof-contact').innerText = s.ContactNumber || 'N/A';
        document.getElementById('prof-gender').innerText = s.Gender || 'N/A';
        document.getElementById('prof-dob').innerText = s.DateOfBirth || 'N/A';
        document.getElementById('prof-lrn').innerText = s.LRN || 'N/A';
        document.getElementById('prof-philsys').innerText = s.PhilSysID || 'N/A';
        document.getElementById('prof-4ps').innerText = s.FourPsID || 'N/A';
        document.getElementById('prof-address').innerText = [s.StreetBarangay, s.CityMunicipality, s.Province, s.ZipCode].filter(Boolean).join(', ') || 'N/A';
        document.getElementById('prof-father').innerText = [s.FatherFirstName, s.FatherMiddleName, s.FatherLastName].filter(Boolean).join(' ') || 'N/A';
        document.getElementById('prof-mother').innerText = [s.MotherFirstName, s.MotherMiddleName, s.MotherLastName].filter(Boolean).join(' ') || 'N/A';
        document.getElementById('prof-disability').innerText = s.DisabilityType || 'None';
        document.getElementById('prof-indigenous').innerText = s.IndigenousGroup || 'None';
        document.getElementById('prof-soloparent').innerText = s.IsSoloParentChild || 'No';
        document.getElementById('prof-firstgen').innerText = s.IsFirstGenStudent || 'No';
        document.getElementById('profileModal').classList.remove('hidden');
        document.getElementById('profileModal').classList.add('flex');
    }

    function closeProfileModal() {
        document.getElementById('profileModal').classList.add('hidden');
        document.getElementById('profileModal').classList.remove('flex');
    }
</script>

<?php include __DIR__ . '/reports_modal.php'; ?>
<?php reviewCenterModal($pdo); ?>
