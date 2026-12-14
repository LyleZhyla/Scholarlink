<?php 
session_start();
include '../includes/session_manager.php'; 

header("Cache-Control: no-store, no-cache, must-revalidate, max-age=0");
header("Cache-Control: post-check=0, pre-check=0", false);
header("Pragma: no-cache");

if (!isset($_SESSION['logged_in']) || $_SESSION['role'] !== 'Student') { 
    header("Location: ../student_login.php"); 
    exit(); 
}
include '../includes/db_connect.php';
require_once '../includes/scholarship_categories.php';
require_once '../includes/form_fields.php';
include '../includes/header.php';
include '../includes/student_sidebar.php'; 

$user_id = $_SESSION['user_id'];
try {
    $user_stmt = $pdo->prepare("SELECT * FROM users WHERE UserID = :uid");
    $user_stmt->execute(['uid' => $user_id]);
    $student = $user_stmt->fetch();
    
    $student_program_id = $student['ProgramID'];
    $student_year_level = $student['YearLevel'];
    $has_student_gpa = (isset($student['GPA']) && $student['GPA'] !== '' && $student['GPA'] !== null && (float) $student['GPA'] > 0);
    $current_db_gpa = $has_student_gpa ? (float) $student['GPA'] : null;

    $applied_stmt = $pdo->prepare("SELECT ScholarshipID, ApplicationID, Status FROM application WHERE UserID = :uid");
    $applied_stmt->execute(['uid' => $user_id]);
    $application_rows = $applied_stmt->fetchAll(PDO::FETCH_ASSOC);
    $applied_applications = [];
    $application_statuses = [];
    foreach ($application_rows as $row) {
        $applied_applications[$row['ScholarshipID']] = $row['ApplicationID'];
        $application_statuses[$row['ScholarshipID']] = $row['Status'];
    }

    // ✨ STRICT ONE ACTIVE APPLICATION CHECKER
    $app_stmt = $pdo->prepare("SELECT COUNT(*) FROM application WHERE UserID = :uid AND Status != 'Rejected'");
    $app_stmt->execute(['uid' => $user_id]);
    $has_active_app = $app_stmt->fetchColumn() > 0; 

    // ✨ STRICT MULTI-COURSE MATCHING (with live approved count for slot availability)
    $stmt = $pdo->prepare("
        SELECT sch.*,
               (SELECT COUNT(*) FROM application ap WHERE ap.ScholarshipID = sch.ScholarshipID AND ap.Status = 'Approved') AS ApprovedCount,
               (SELECT GROUP_CONCAT(CriteriaName SEPARATOR '||') 
                FROM scholarship_criteria sc WHERE sc.ScholarshipID = sch.ScholarshipID AND sc.IsActive = 1) AS CriteriaList
        FROM scholarship sch
        WHERE sch.Status = 'Active'
        AND (sch.YearLevel = :yl OR sch.YearLevel IS NULL OR sch.YearLevel = '')
        AND (
            NOT EXISTS (SELECT 1 FROM scholarship_programs sp WHERE sp.ScholarshipID = sch.ScholarshipID)
            OR EXISTS (SELECT 1 FROM scholarship_programs sp WHERE sp.ScholarshipID = sch.ScholarshipID AND sp.ProgramID = :pid)
        )
    ");
    $stmt->execute(['pid' => $student_program_id, 'yl' => $student_year_level]);
    $available_scholarships = $stmt->fetchAll(PDO::FETCH_ASSOC);

    // FETCH USER VAULT ITEMS + VERIFIED SUBMITTED DOC NAMES (for "Why You Match" readiness check)
    $v_stmt = $pdo->prepare("SELECT * FROM user_vault WHERE UserID = ?");
    $v_stmt->execute([$user_id]);
    $vault_files = $v_stmt->fetchAll(PDO::FETCH_ASSOC);

    $owned_doc_names = [];
    foreach ($vault_files as $vf) {
        if (!empty($vf['DocumentType'])) {
            $owned_doc_names[] = mb_strtolower(trim((string) $vf['DocumentType']), 'UTF-8');
        }
    }
    $ver_stmt = $pdo->prepare("
        SELECT DISTINCT dr.DocumentName
        FROM submitted_document sd
        JOIN document_requirement dr ON dr.RequirementID = sd.RequirementID
        JOIN application a ON a.ApplicationID = sd.ApplicationID
        WHERE a.UserID = ? AND sd.VerificationStatus = 'Verified'
    ");
    $ver_stmt->execute([$user_id]);
    foreach ($ver_stmt->fetchAll(PDO::FETCH_COLUMN) as $vdoc) {
        $owned_doc_names[] = mb_strtolower(trim((string) $vdoc), 'UTF-8');
    }
    $owned_doc_names = array_values(array_unique(array_filter($owned_doc_names)));

    $docMatchesOwned = function (string $reqName) use ($owned_doc_names): bool {
        $req = mb_strtolower(trim($reqName), 'UTF-8');
        if ($req === '' || empty($owned_doc_names)) return false;
        $aliases = [
            'cor' => ['certificate of registration', 'cor', 'registration form'],
            'grades' => ['report of grades', 'copy of grades', 'grades', 'rog', 'transcript', 'tor'],
            'id' => ['student id', 'school id', 'tau id', 'valid id'],
            'good moral' => ['good moral', 'moral character'],
            'indigency' => ['indigency', 'income', 'itr', 'tax'],
        ];
        foreach ($owned_doc_names as $have) {
            if ($have === $req || str_contains($have, $req) || str_contains($req, $have)) {
                return true;
            }
            foreach ($aliases as $group) {
                $reqIn = false; $haveIn = false;
                foreach ($group as $kw) {
                    if (str_contains($req, $kw)) $reqIn = true;
                    if (str_contains($have, $kw)) $haveIn = true;
                }
                if ($reqIn && $haveIn) return true;
            }
        }
        return false;
    };

    // FETCH DYNAMIC DATA FOR MODALS & ELIGIBILITY BREAKDOWN
    $jsScholarshipData = [];
    $eligibilityMap = [];
    foreach ($available_scholarships as $sch) {
        $sid = $sch['ScholarshipID'];
        
        // ✨ Application form designed in the Form Builder, rendered by the shared renderer
        $sch['custom_fields'] = getFormFields($pdo, $sid);
        $sch['form_html'] = renderApplicationForm($pdo, $sch['custom_fields'], $student, [], $sch['FormInstructions'] ?? null);

        $r_stmt = $pdo->prepare("SELECT * FROM document_requirement WHERE ScholarshipID = ? AND IsActive = 1");
        $r_stmt->execute([$sid]);
        $sch['requirements'] = $r_stmt->fetchAll(PDO::FETCH_ASSOC);

        $reqTotal = count($sch['requirements']);
        $reqReady = 0;
        $reqMissing = [];
        foreach ($sch['requirements'] as $rq) {
            if ($docMatchesOwned((string) $rq['DocumentName'])) {
                $reqReady++;
            } else {
                $reqMissing[] = (string) $rq['DocumentName'];
            }
        }

        $minGwa = (float) ($sch['MinimumGWA'] ?? 0);
        $gwaOk = ($minGwa <= 0) || ($current_db_gpa !== null && $current_db_gpa <= $minGwa);
        $slotsCap = (int) ($sch['NumberOfSlots'] ?? 0);
        $approvedCnt = (int) ($sch['ApprovedCount'] ?? 0);
        $slotsLeft = $slotsCap > 0 ? max(0, $slotsCap - $approvedCnt) : null;
        $daysLeft = !empty($sch['Deadline']) ? (int) floor((strtotime($sch['Deadline']) - strtotime(date('Y-m-d'))) / 86400) : null;
        $genderReq = (string) ($sch['GenderRequirement'] ?? 'Any');
        $genderOk = ($genderReq === '' || $genderReq === 'Any' || $genderReq === ($student['Gender'] ?? ''));
        $deadlineOk = ($daysLeft === null || $daysLeft >= 0);

        $ineligibleReasons = [];
        if (!$genderOk) $ineligibleReasons[] = $genderReq . ' applicants only';
        if (!$deadlineOk) $ineligibleReasons[] = 'Deadline closed';
        if ($minGwa > 0 && $current_db_gpa !== null && !$gwaOk) $ineligibleReasons[] = 'GWA must be ≤ ' . number_format($minGwa, 2);

        $checkReasons = [];
        if ($minGwa > 0 && $current_db_gpa === null) $checkReasons[] = 'Add GWA in profile';
        if ($slotsLeft === 0) $checkReasons[] = 'Waitlist only';
        if ($reqTotal > 0 && $reqReady < $reqTotal) $checkReasons[] = ($reqTotal - $reqReady) . ' document(s) to upload';

        if (!empty($ineligibleReasons)) {
            $matchTier = 'no';
            $matchReason = implode(' · ', $ineligibleReasons);
        } elseif (!empty($checkReasons)) {
            $matchTier = 'partial';
            $matchReason = implode(' · ', $checkReasons);
        } else {
            $matchTier = 'yes';
            $matchReason = 'Meets GWA, course, year level, and vault requirements';
        }

        $eligibilityMap[$sid] = [
            'min_gwa'      => $minGwa,
            'gwa_ok'       => $gwaOk,
            'has_gpa'      => $current_db_gpa !== null,
            'slots_cap'    => $slotsCap,
            'slots_left'   => $slotsLeft,
            'req_total'    => $reqTotal,
            'req_ready'    => $reqReady,
            'req_missing'  => $reqMissing,
            'days_left'    => $daysLeft,
            'match_tier'   => $matchTier,
            'match_reason' => $matchReason,
        ];

        $jsScholarshipData[$sid] = $sch;
    }
    
} catch (PDOException $e) { die("Error: " . $e->getMessage()); }
?>

<main class="flex-1 p-5 lg:p-10 lg:ml-72 bg-slate-50/50 min-h-screen transition-all duration-300">
    <header class="mb-8 lg:mb-10 flex flex-col md:flex-row justify-between items-start md:items-end gap-4">
        <div>
            <h2 class="text-3xl lg:text-4xl font-black text-slate-900 tracking-tight">Available Scholarships</h2>
            <p class="text-slate-500 text-sm lg:text-base font-medium mt-1">
                Showing matched programs for: <strong class="text-green-600"><?= htmlspecialchars($student['Major'] ?? 'N/A') ?> (<?= htmlspecialchars($student['YearLevel'] ?? 'N/A') ?>) (<?= htmlspecialchars($student['Gender'] ?? 'N/A') ?>)</strong>
            </p>
        </div>
        
        <div class="flex items-center gap-3 bg-white px-4 py-2 rounded-xl border border-slate-200 shadow-sm shrink-0">
            <span class="text-xs font-bold text-slate-500 uppercase tracking-widest">Show:</span>
            <select id="itemsPerPage" onchange="changeItemsPerPage()" class="bg-slate-50 border border-slate-200 text-slate-900 text-sm font-bold rounded-lg focus:ring-green-500 focus:border-green-500 block px-2 py-1 outline-none cursor-pointer">
                <option value="5">5 items</option>
                <option value="10" selected>10 items</option>
                <option value="20">20 items</option>
                <option value="999999">All items</option>
            </select>
        </div>
    </header>

    <?php if (!empty($available_scholarships)): ?>
        <?php
            // Count matched grants per category for the filter chips
            $category_counts = array_fill_keys(array_keys(SCHOLARSHIP_CATEGORIES), 0);
            foreach ($available_scholarships as $s) {
                $cat = $s['Category'] ?? DEFAULT_SCHOLARSHIP_CATEGORY;
                if (isset($category_counts[$cat])) $category_counts[$cat]++;
            }
        ?>
        <!-- ✨ CATEGORY FILTER (Scholarship / Incentive / Allowance) -->
        <div class="bg-white p-4 rounded-2xl border border-slate-200 shadow-sm mb-5 flex flex-col md:flex-row md:items-center justify-between gap-4">
            <div class="flex flex-wrap gap-2" id="categoryChips">
                <button type="button" data-filter-category="" onclick="setCategoryFilter(this)" class="category-chip px-4 py-2 rounded-xl text-[11px] font-black uppercase tracking-widest border transition-all">
                    All <span class="opacity-60">(<?= count($available_scholarships) ?>)</span>
                </button>
                <?php foreach (SCHOLARSHIP_CATEGORIES as $cat => $icon): ?>
                    <button type="button" data-filter-category="<?= htmlspecialchars($cat) ?>" onclick="setCategoryFilter(this)" class="category-chip px-4 py-2 rounded-xl text-[11px] font-black uppercase tracking-widest border transition-all">
                        <?= $icon . ' ' . htmlspecialchars($cat) ?> <span class="opacity-60">(<?= $category_counts[$cat] ?>)</span>
                    </button>
                <?php endforeach; ?>
            </div>
            <div class="flex flex-wrap items-center gap-2.5 shrink-0">
                <label class="inline-flex items-center gap-2 px-3.5 py-2 rounded-xl bg-emerald-50 border border-emerald-200 text-emerald-800 text-xs font-black uppercase tracking-wider cursor-pointer select-none hover:bg-emerald-100 transition-colors">
                    <input type="checkbox" id="eligibleOnlyToggle" onchange="applyFilters()" class="w-4 h-4 accent-emerald-600 rounded cursor-pointer">
                    <span>Only Eligible (<?= count(array_filter($eligibilityMap, fn($e) => $e['match_tier'] !== 'no')) ?>)</span>
                </label>
                <select id="typeFilter" onchange="applyFilters()" class="bg-slate-50 border border-slate-200 text-slate-900 text-sm font-bold rounded-lg px-3 py-2 outline-none focus:ring-green-500 focus:border-green-500 cursor-pointer shrink-0">
                    <option value="">All Sources</option>
                    <option value="Government">🏛️ Government</option>
                    <option value="Private">🏢 Private</option>
                </select>
            </div>
        </div>
    <?php endif; ?>

    <div id="scholarshipsGrid" class="flex flex-col gap-3">
        <?php if(empty($available_scholarships)): ?>
            <div class="col-span-full bg-white p-10 lg:p-20 rounded-[2rem] border border-slate-200 text-center shadow-sm">
                <div class="w-16 h-16 bg-slate-50 rounded-2xl flex items-center justify-center text-3xl mx-auto mb-4 grayscale opacity-50">🔍</div>
                <h3 class="text-lg font-black text-slate-900 mb-1">No Matches Found</h3>
                <p class="text-slate-500 font-medium text-sm">There are currently no active scholarships matching your specific course and year level.</p>
            </div>
        <?php else: ?>
            <?php foreach($available_scholarships as $s):
                $el = $eligibilityMap[$s['ScholarshipID']] ?? null;
                $tier = $el['match_tier'] ?? 'partial';
                $accentBar = $tier === 'yes' ? 'bg-green-500' : ($tier === 'partial' ? 'bg-amber-400' : 'bg-rose-400');
            ?>
                <div data-category="<?= htmlspecialchars($s['Category'] ?? DEFAULT_SCHOLARSHIP_CATEGORY) ?>" data-type="<?= htmlspecialchars($s['ScholarshipType'] ?? 'Private') ?>" data-eligible="<?= htmlspecialchars($tier) ?>" class="scholarship-card bg-white rounded-2xl border border-slate-200 shadow-sm hover:shadow-md hover:border-green-300 transition-all flex flex-col lg:flex-row items-start lg:items-center justify-between p-5 group relative overflow-hidden">
                    
                    <div class="absolute top-0 left-0 w-1 h-full <?= $accentBar ?>"></div>

                    <div class="flex-1 min-w-0 pr-4 lg:pr-8 pl-3 w-full lg:w-auto">
                        <div class="flex items-center gap-2.5 mb-1.5 flex-wrap">
                            <?php if ($tier === 'yes'): ?>
                                <span class="bg-emerald-100 text-emerald-800 px-2.5 py-0.5 rounded-md text-[9px] font-black uppercase tracking-widest border border-emerald-300 shrink-0" title="<?= htmlspecialchars($el['match_reason'] ?? '') ?>">✅ Fully Eligible</span>
                            <?php elseif ($tier === 'partial'): ?>
                                <span class="bg-amber-100 text-amber-800 px-2.5 py-0.5 rounded-md text-[9px] font-black uppercase tracking-widest border border-amber-300 shrink-0" title="<?= htmlspecialchars($el['match_reason'] ?? '') ?>">⚡ Eligible · <?= htmlspecialchars($el['match_reason'] ?? 'Check Requirements') ?></span>
                            <?php else: ?>
                                <span class="bg-rose-100 text-rose-800 px-2.5 py-0.5 rounded-md text-[9px] font-black uppercase tracking-widest border border-rose-300 shrink-0" title="<?= htmlspecialchars($el['match_reason'] ?? '') ?>">⛔ Not Qualified · <?= htmlspecialchars($el['match_reason'] ?? '') ?></span>
                            <?php endif; ?>
                            <span class="bg-amber-50 text-amber-700 px-2 py-0.5 rounded-md text-[9px] font-black uppercase tracking-widest border border-amber-200 shrink-0"><?= htmlspecialchars(categoryLabel($s['Category'] ?? null)) ?></span>
                            <?php if(!$s['ProgramID'] && !$s['YearLevel']): ?>
                                <span class="bg-purple-50 text-purple-700 px-2 py-0.5 rounded-md text-[9px] font-black uppercase tracking-widest border border-purple-100 shrink-0">🌍 Open to All</span>
                            <?php else: ?>
                                <?php if($s['ProgramID']): ?>
                                    <span class="bg-blue-50 text-blue-700 px-2 py-0.5 rounded-md text-[9px] font-black uppercase tracking-widest border border-blue-100 shrink-0">🎯 Course Match</span>
                                <?php endif; ?>
                            <?php endif; ?>
                            <h4 class="text-base font-black text-slate-900 group-hover:text-green-600 transition-colors truncate">
                                <?= htmlspecialchars($s['Name']) ?>
                            </h4>
                        </div>
                        <div class="flex items-center gap-2 text-xs font-medium text-slate-500 truncate mb-2">
                            <span class="text-slate-700 font-bold"><?= htmlspecialchars($s['YearLevel'] ? $s['YearLevel'] . ' Only' : 'All Levels') ?></span>
                            <span class="hidden md:inline">•</span>
                            <span class="truncate hidden md:inline"><?= htmlspecialchars($s['Description']) ?></span>
                        </div>

                        <?php $el = $eligibilityMap[$s['ScholarshipID']] ?? null; ?>
                        <?php if ($el): ?>
                        <!-- ✨ "WHY YOU MATCH" ELIGIBILITY BREAKDOWN -->
                        <div class="flex flex-wrap items-center gap-1.5 mt-1">
                            <?php if ($el['min_gwa'] > 0): ?>
                                <?php if (!$el['has_gpa']): ?>
                                    <span class="bg-slate-100 text-slate-600 border border-slate-200 px-2 py-0.5 rounded-md text-[10px] font-bold">ℹ Add GWA in Profile (Cutoff ≤ <?= number_format($el['min_gwa'], 2) ?>)</span>
                                <?php elseif ($el['gwa_ok']): ?>
                                    <span class="bg-emerald-50 text-emerald-700 border border-emerald-200 px-2 py-0.5 rounded-md text-[10px] font-bold">✓ GWA Qualified (<?= number_format($current_db_gpa, 2) ?> ≤ <?= number_format($el['min_gwa'], 2) ?>)</span>
                                <?php else: ?>
                                    <span class="bg-rose-50 text-rose-700 border border-rose-200 px-2 py-0.5 rounded-md text-[10px] font-bold">⚠ Needs ≤ <?= number_format($el['min_gwa'], 2) ?> GWA (Yours: <?= number_format($current_db_gpa, 2) ?>)</span>
                                <?php endif; ?>
                            <?php endif; ?>

                            <?php if ($el['slots_cap'] > 0): ?>
                                <?php if ($el['slots_left'] === 0): ?>
                                    <span class="bg-indigo-50 text-indigo-700 border border-indigo-200 px-2 py-0.5 rounded-md text-[10px] font-bold">⏳ Full • Waitlist Open</span>
                                <?php elseif ($el['slots_left'] <= 3): ?>
                                    <span class="bg-amber-50 text-amber-700 border border-amber-200 px-2 py-0.5 rounded-md text-[10px] font-bold">🔥 <?= (int) $el['slots_left'] ?> of <?= (int) $el['slots_cap'] ?> Slots Left</span>
                                <?php else: ?>
                                    <span class="bg-teal-50 text-teal-700 border border-teal-200 px-2 py-0.5 rounded-md text-[10px] font-bold">✓ <?= (int) $el['slots_left'] ?>/<?= (int) $el['slots_cap'] ?> Slots Left</span>
                                <?php endif; ?>
                            <?php endif; ?>

                            <?php if ($el['req_total'] > 0): ?>
                                <?php $missingTip = !empty($el['req_missing']) ? 'Still needed: ' . implode(', ', $el['req_missing']) : 'All required documents found in your Vault!'; ?>
                                <?php if ($el['req_ready'] >= $el['req_total']): ?>
                                    <span class="bg-emerald-50 text-emerald-700 border border-emerald-200 px-2 py-0.5 rounded-md text-[10px] font-bold" title="<?= htmlspecialchars($missingTip) ?>">📄 Vault Ready (<?= (int) $el['req_ready'] ?>/<?= (int) $el['req_total'] ?>)</span>
                                <?php else: ?>
                                    <span class="bg-slate-100 text-slate-600 border border-slate-200 px-2 py-0.5 rounded-md text-[10px] font-bold" title="<?= htmlspecialchars($missingTip) ?>">📄 Vault: <?= (int) $el['req_ready'] ?>/<?= (int) $el['req_total'] ?> Docs Ready</span>
                                <?php endif; ?>
                            <?php endif; ?>

                            <?php if (!empty($s['Deadline'])): ?>
                                <?php $dlClass = ($el['days_left'] !== null && $el['days_left'] <= 7) ? 'bg-rose-50 text-rose-700 border-rose-200' : 'bg-slate-50 text-slate-500 border-slate-200'; ?>
                                <span class="<?= $dlClass ?> border px-2 py-0.5 rounded-md text-[10px] font-bold">📅 Closes <?= date('M j, Y', strtotime($s['Deadline'])) ?></span>
                            <?php endif; ?>
                        </div>
                        <?php endif; ?>
                    </div>

                    <div class="hidden md:flex items-center gap-6 px-6 border-x border-slate-100 shrink-0">
                        <div>
                            <span class="text-[9px] font-bold text-slate-400 uppercase tracking-widest block mb-0.5">Min GPA</span>
                            <span class="text-sm font-black text-slate-800"><?= number_format($s['MinimumGWA'] ?? 2.00, 2) ?></span>
                        </div>
                        <div>
                            <span class="text-[9px] font-bold text-slate-400 uppercase tracking-widest block mb-0.5">Award Amount</span>
                            <span class="text-sm font-black text-green-600">₱ <?= number_format($s['AwardAmount'], 2) ?></span>
                        </div>
                    </div>

                    <div class="mt-4 lg:mt-0 flex items-center justify-between lg:justify-end w-full lg:w-auto shrink-0 gap-6 pl-0 lg:pl-6">
                        <?php $is_gender_mismatch = (isset($s['GenderRequirement']) && $s['GenderRequirement'] !== 'Any' && $s['GenderRequirement'] !== $student['Gender']); ?>
                        
                        <?php if (array_key_exists($s['ScholarshipID'], $applied_applications)): ?>
                            <!-- ALREADY APPLIED -->
                            <div class="flex flex-col sm:flex-row gap-2 w-full lg:w-auto">
                                <?php if (($application_statuses[$s['ScholarshipID']] ?? '') === 'Draft'): ?>
                                    <a href="apply_form.php?id=<?= (int) $s['ScholarshipID'] ?>" class="flex-1 text-center bg-amber-500 text-white px-4 py-2.5 rounded-xl font-black text-[10px] uppercase tracking-widest hover:bg-amber-600 transition-all shadow-md whitespace-nowrap">Continue Draft ✏️</a>
                                <?php else: ?>
                                    <button disabled class="flex-1 bg-slate-100 text-slate-400 px-4 py-2.5 rounded-xl font-black text-[10px] uppercase tracking-widest cursor-not-allowed border border-slate-200 shadow-inner">Applied ✓</button>
                                <?php endif; ?>
                                <a href="../actions/generate_application_pdf.php?app_id=<?= $applied_applications[$s['ScholarshipID']] ?>" target="_blank" class="flex-1 text-center bg-blue-600 text-white px-4 py-2.5 rounded-xl font-black text-[10px] uppercase tracking-widest hover:bg-blue-700 transition-all shadow-md whitespace-nowrap">
                                    View Form 📄
                                </a>
                            </div>
                        
                        <?php elseif ($has_active_app): ?>
                            <!-- ✨ ONE ACTIVE APPLICATION BLOCKER UI -->
                            <button disabled class="bg-red-50 text-red-500 px-6 py-2.5 rounded-xl font-black text-[10px] uppercase tracking-widest cursor-not-allowed border border-red-200 w-full lg:w-auto" title="You already have a pending or approved application. You can only apply for one grant at a time.">
                                1 Active App Only 🛑
                            </button>

                        <?php elseif ($is_gender_mismatch): ?>
                            <!-- GENDER MISMATCH -->
                            <button disabled class="bg-slate-100 text-slate-400 px-6 py-2.5 rounded-xl font-black text-[10px] uppercase tracking-widest cursor-not-allowed border border-slate-200 shadow-inner w-full lg:w-auto">
                                <?= htmlspecialchars($s['GenderRequirement']) ?>s Only 🛑
                            </button>
                        
                        <?php else: ?>
                            <!-- START APPLICATION -->
                            <a href="apply_form.php?id=<?= (int) $s['ScholarshipID'] ?>"
                               class="bg-slate-900 text-center text-white hover:bg-green-600 px-6 py-2.5 rounded-xl font-black text-[10px] uppercase tracking-widest active:scale-[0.98] transition-all shadow-md w-full lg:w-auto whitespace-nowrap">
                                Start Application
                            </a>
                        <?php endif; ?>
                    </div>
                </div>
            <?php endforeach; ?>
        <?php endif; ?>
    </div>

    <div id="noFilterMatches" class="hidden bg-white p-10 rounded-[2rem] border border-slate-200 text-center shadow-sm">
        <div class="text-3xl mb-3 grayscale opacity-50">🏷️</div>
        <h3 class="text-lg font-black text-slate-900 mb-1">Nothing in This Category</h3>
        <p class="text-slate-500 font-medium text-sm">None of your matched grants fit this filter. Try another category.</p>
    </div>

    <div class="flex flex-col items-center justify-center mt-12 gap-4 border-t border-slate-200 pt-8 pb-10">
        <div id="paginationControls" class="flex flex-wrap justify-center gap-2"></div>
        <div id="pageInfo" class="text-[11px] font-black text-slate-400 uppercase tracking-widest text-center mt-2"></div>
    </div>
</main>

<div id="applyModal" class="fixed inset-0 z-[9999] hidden bg-slate-900/60 backdrop-blur-sm flex items-center justify-center p-4 transition-opacity duration-300 opacity-0">
    <div id="applyModalContent" class="bg-white rounded-[1.5rem] lg:rounded-[2.5rem] shadow-2xl w-full max-w-4xl overflow-hidden relative transform transition-transform duration-300 scale-95 flex flex-col max-h-[90vh]">
        
        <div class="px-6 lg:px-8 py-6 border-b border-slate-100 flex justify-between items-center bg-slate-50 shrink-0">
            <div>
                <h3 class="font-black text-slate-900 text-xl lg:text-2xl uppercase tracking-tight">Application Form</h3>
                <p id="applyModalTitle" class="text-xs font-bold text-blue-600 mt-1">Scholarship Name</p>
            </div>
            <button type="button" onclick="closeApplyModal()" class="w-8 h-8 flex items-center justify-center bg-slate-200 text-slate-600 rounded-full hover:bg-red-500 hover:text-white transition-colors font-bold">&times;</button>
        </div>
        
        <div class="p-6 lg:p-8 overflow-y-auto custom-scrollbar">
            <form action="../actions/process_crud.php" method="POST" enctype="multipart/form-data" id="scholarshipApplyForm">
                <input type="hidden" name="module" value="student_apply">
                <input type="hidden" name="action" value="create">
                <input type="hidden" name="scholarship_id" id="applyScholarshipId" value="">
                
                <div class="space-y-4 mb-8">
                    <h3 class="text-sm font-black text-slate-900 uppercase tracking-widest border-b border-slate-100 pb-2">Academic Profile</h3>
                    <div>
                        <label class="text-[10px] font-black text-slate-400 uppercase tracking-widest block mb-2">Declared GWA / GPA</label>
                        <input type="number" step="0.01" name="gpa" readonly title="Verified from your Report of Grades" id="applyGpa" value="<?= htmlspecialchars($current_db_gpa) ?>" required class="w-full md:w-1/3 p-4 bg-slate-50 border border-slate-200 rounded-xl font-bold outline-none focus:border-blue-500 transition-colors">
                    </div>
                </div>

                <div id="applyModalCustomFields" class="mb-8 space-y-4"></div>
                <div id="applyModalRequirements" class="mb-8 space-y-4"></div>

                <div class="mt-8 pt-6 border-t border-slate-100 flex justify-end gap-3">
                    <button type="button" onclick="closeApplyModal()" class="bg-slate-100 text-slate-600 px-6 py-4 rounded-xl font-black text-sm uppercase tracking-widest hover:bg-slate-200 transition-all">Cancel</button>
                    <button type="submit" class="bg-slate-900 text-white px-10 py-4 rounded-xl font-black text-sm uppercase tracking-widest hover:bg-blue-600 transition-all shadow-lg active:scale-95">Submit Application 🚀</button>
                </div>
            </form>
        </div>
    </div>
</div>

<div id="vaultModal" class="fixed inset-0 z-[10000] hidden bg-slate-900/80 backdrop-blur-sm flex items-center justify-center p-4 transition-opacity duration-300 opacity-0">
    <div id="vaultModalContent" class="bg-white rounded-2xl shadow-2xl w-full max-w-2xl overflow-hidden relative transform transition-transform duration-300 scale-95 flex flex-col max-h-[80vh]">
        <div class="px-6 py-4 border-b border-slate-200 flex justify-between items-center bg-slate-50 shrink-0">
            <h3 class="font-black text-slate-900 uppercase tracking-widest text-sm">Select from Vault</h3>
            <button type="button" onclick="closeVaultPicker()" class="text-slate-400 hover:text-red-500 transition-colors">
                <svg class="w-6 h-6" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M6 18L18 6M6 6l12 12"></path></svg>
            </button>
        </div>
        <div class="p-6 overflow-y-auto">
            <?php if (count($vault_files) > 0): ?>
                <div class="grid grid-cols-1 gap-3">
                    <?php foreach($vault_files as $file): ?>
                    <button type="button" onclick="selectVaultFile(<?= $file['VaultID'] ?>, '<?= htmlspecialchars($file['DocumentType'], ENT_QUOTES) ?>')" class="w-full text-left border border-slate-200 rounded-xl p-4 flex items-center gap-4 hover:border-blue-500 hover:bg-blue-50 transition-all group">
                        <div class="w-10 h-10 rounded-lg bg-slate-100 group-hover:bg-blue-100 flex items-center justify-center text-lg transition-colors">📄</div>
                        <div>
                            <p class="font-bold text-slate-900"><?= htmlspecialchars($file['DocumentType']) ?></p>
                            <p class="text-xs text-slate-500 mt-1">Uploaded: <?= date('M d, Y', strtotime($file['UploadDate'])) ?></p>
                        </div>
                        <div class="ml-auto text-blue-600 opacity-0 group-hover:opacity-100 font-bold text-sm transition-opacity">Select &rarr;</div>
                    </button>
                    <?php endforeach; ?>
                </div>
            <?php else: ?>
                <div class="text-center py-10">
                    <p class="text-slate-500 font-medium">Your vault is empty. You can upload files directly in the form.</p>
                </div>
            <?php endif; ?>
        </div>
    </div>
</div>

<script>
    // System contextual reference state
  // System contextual reference state
    const jsScholarshipData = <?= json_encode($jsScholarshipData, JSON_HEX_TAG | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_HEX_AMP) ?>;
    
    // ✨ NEW: Ipasa ang buong student profile sa JavaScript!
    const studentProfile = <?= json_encode($student, JSON_HEX_TAG | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_HEX_AMP) ?>;

    // ✨ Escape helper to prevent XSS when injecting auto-filled DB values into template literals
    function escapeHtml(str) {
        return String(str)
            .replace(/&/g, '&amp;')
            .replace(/</g, '&lt;')
            .replace(/>/g, '&gt;')
            .replace(/"/g, '&quot;')
            .replace(/'/g, '&#039;');
    }

    // Required checkbox questions: at least one box must be ticked (browsers can't require a checkbox group)
    document.getElementById('scholarshipApplyForm').addEventListener('submit', function (e) {
        const missing = [...this.querySelectorAll('[data-required-group]')].find(group => !group.querySelector('input:checked'));
        if (missing) {
            e.preventDefault();
            alert('Please select at least one option for: ' + missing.closest('[data-field-id]').querySelector('label').innerText.replace('*', '').trim());
            missing.scrollIntoView({ behavior: 'smooth', block: 'center' });
        }
    });

    // --- APPLY MODAL LOGIC ---
    function openApplyModal(id) {
        const data = jsScholarshipData[id];
        if (!data) return;

        document.getElementById('applyScholarshipId').value = id;
        document.getElementById('applyModalTitle').innerText = 'Applying for: ' + data.Name;
        
        // Render Custom Form Questions
        const fieldsContainer = document.getElementById('applyModalCustomFields');
        fieldsContainer.innerHTML = '';
        if (data.form_html) {
            fieldsContainer.innerHTML = '<h3 class="text-sm font-black text-slate-900 uppercase tracking-widest border-b border-slate-100 pb-2 mb-4">Application Form</h3>'
                + '<div class="space-y-5">' + data.form_html + '</div>';
        }

        // Render Document Requirements
        const reqContainer = document.getElementById('applyModalRequirements');
        reqContainer.innerHTML = '';
        if(data.requirements && data.requirements.length > 0) {
            reqContainer.innerHTML = '<h3 class="text-sm font-black text-slate-900 uppercase tracking-widest border-b border-slate-100 pb-2 mb-4">Required Documents</h3>';
            data.requirements.forEach(r => {
                reqContainer.innerHTML += `
                <div class="flex flex-col sm:flex-row sm:items-center justify-between p-4 border border-slate-200 rounded-xl bg-slate-50 gap-4 mb-3 transition-all hover:border-blue-400">
                    <div>
                        <p class="font-bold text-slate-900 text-sm">${r.DocumentName}</p>
                        <p class="text-xs text-slate-500 mt-1">Status: <span id="status_${r.RequirementID}" class="text-red-500 font-bold">Pending</span></p>
                    </div>
                    <div class="flex items-center gap-3">
                        <div class="relative">
                            <input type="file" name="new_docs[${r.RequirementID}]" id="file_${r.RequirementID}" accept=".pdf,.png,.jpg,.jpeg" class="hidden" onchange="handleNewUpload(${r.RequirementID}, this)" required>
                            <button type="button" onclick="document.getElementById('file_${r.RequirementID}').click()" class="bg-white border border-slate-300 text-slate-700 hover:bg-slate-50 font-bold py-2 px-4 rounded-xl text-sm transition-colors shadow-sm">
                                Upload PC File
                            </button>
                        </div>
                        <span class="text-xs text-slate-400 font-bold uppercase">OR</span>
                        <button type="button" onclick="openVaultPicker(${r.RequirementID})" class="bg-slate-900 hover:bg-slate-800 text-white font-bold py-2 px-4 rounded-xl text-sm transition-colors shadow-sm flex items-center gap-2">
                            <span>🔒</span> Vault
                        </button>
                        <input type="hidden" name="vault_docs[${r.RequirementID}]" id="vault_input_${r.RequirementID}" value="">
                    </div>
                </div>`;
            });
        }

        const modal = document.getElementById('applyModal');
        const content = document.getElementById('applyModalContent');
        modal.classList.remove('hidden');
        setTimeout(() => { modal.classList.remove('opacity-0'); content.classList.remove('scale-95'); }, 10);
    }

    function closeApplyModal() {
        const modal = document.getElementById('applyModal');
        const content = document.getElementById('applyModalContent');
        modal.classList.add('opacity-0');
        content.classList.add('scale-95');
        setTimeout(() => { modal.classList.add('hidden'); }, 300);
    }

    // --- VAULT & UPLOAD LOGIC ---
    let currentRequirementId = null;
    const vaultModal = document.getElementById('vaultModal');
    const vaultModalContent = document.getElementById('vaultModalContent');

    function handleNewUpload(reqId, inputElement) {
        if (inputElement.files.length > 0) {
            const fileName = inputElement.files[0].name;
            const statusBadge = document.getElementById('status_' + reqId);
            
            // Remove Vault trace if standard PC upload is selected
            document.getElementById('vault_input_' + reqId).value = "";
            
            statusBadge.className = "text-green-600 font-bold";
            statusBadge.innerText = "Attached: " + fileName;
        }
    }

    function openVaultPicker(reqId) {
        currentRequirementId = reqId;
        vaultModal.classList.remove('hidden');
        setTimeout(() => {
            vaultModal.classList.remove('opacity-0');
            vaultModalContent.classList.remove('scale-95');
        }, 10);
    }

    function closeVaultPicker() {
        vaultModal.classList.add('opacity-0');
        vaultModalContent.classList.add('scale-95');
        setTimeout(() => {
            vaultModal.classList.add('hidden');
            currentRequirementId = null;
        }, 300);
    }

    function selectVaultFile(vaultId, docType) {
        if (!currentRequirementId) return;

        // Apply vault ID and strip away standard 'required' state on the actual file input since it's sourced from Vault
        document.getElementById('vault_input_' + currentRequirementId).value = vaultId;
        document.getElementById('file_' + currentRequirementId).value = "";
        document.getElementById('file_' + currentRequirementId).removeAttribute('required');

        const statusBadge = document.getElementById('status_' + currentRequirementId);
        statusBadge.className = "text-blue-600 font-bold";
        statusBadge.innerText = "Vault Linked: " + docType;

        closeVaultPicker();
    }

    // --- PAGINATION LOGIC ---
    let currentPage = 1;
    let itemsPerPage = parseInt(document.getElementById('itemsPerPage') ? document.getElementById('itemsPerPage').value : 10) || 10;
    const allCards = Array.from(document.querySelectorAll('.scholarship-card'));
    let cards = allCards;          // cards that pass the current filters
    let totalItems = cards.length;

    // --- CATEGORY / SOURCE FILTERS ---
    let activeCategory = '';

    function setCategoryFilter(chip) {
        activeCategory = chip.dataset.filterCategory;
        applyFilters();
    }

    function applyFilters() {
        const typeFilter = document.getElementById('typeFilter');
        const activeType = typeFilter ? typeFilter.value : '';
        const eligibleOnly = !!document.getElementById('eligibleOnlyToggle')?.checked;

        cards = allCards.filter(card =>
            (!activeCategory || card.dataset.category === activeCategory) &&
            (!activeType || card.dataset.type === activeType) &&
            (!eligibleOnly || card.dataset.eligible !== 'no')
        );
        totalItems = cards.length;
        currentPage = 1;

        document.querySelectorAll('.category-chip').forEach(chip => {
            const isActive = chip.dataset.filterCategory === activeCategory;
            chip.classList.toggle('bg-green-600', isActive);
            chip.classList.toggle('text-white', isActive);
            chip.classList.toggle('border-green-600', isActive);
            chip.classList.toggle('bg-white', !isActive);
            chip.classList.toggle('text-slate-600', !isActive);
            chip.classList.toggle('border-slate-200', !isActive);
        });

        const noMatches = document.getElementById('noFilterMatches');
        if (noMatches) noMatches.classList.toggle('hidden', totalItems > 0 || allCards.length === 0);

        allCards.forEach(card => card.style.display = 'none');
        if (totalItems === 0) {
            document.getElementById('paginationControls').innerHTML = '';
            document.getElementById('pageInfo').innerText = '';
            return;
        }
        renderPagination();
    }

    function renderPagination() {
        if (totalItems === 0) return;
        const totalPages = Math.ceil(totalItems / itemsPerPage);
        allCards.forEach(card => card.style.display = 'none');
        const start = (currentPage - 1) * itemsPerPage;
        const end = start + itemsPerPage;
        cards.slice(start, end).forEach(card => card.style.display = 'flex');

        const pageInfo = document.getElementById('pageInfo');
        if (pageInfo) pageInfo.innerText = `Showing ${start + 1} to ${Math.min(end, totalItems)} of ${totalItems} Grants`;

        let btnHtml = '';
        btnHtml += `<button onclick="changePage(${currentPage - 1})" ${currentPage === 1 ? 'disabled' : ''} class="w-10 h-10 rounded-xl font-black text-sm flex items-center justify-center transition-all ${currentPage === 1 ? 'bg-slate-100 text-slate-400 cursor-not-allowed' : 'bg-white border border-slate-200 text-slate-700 hover:bg-slate-100'}">&larr;</button>`;
        
        let startPage = Math.max(1, currentPage - 1);
        let endPage = Math.min(totalPages, currentPage + 1);

        if (currentPage === 1) endPage = Math.min(totalPages, 3);
        else if (currentPage === totalPages) startPage = Math.max(1, totalPages - 2);

        if (startPage > 1) {
            btnHtml += `<button onclick="changePage(1)" class="w-10 h-10 rounded-xl font-black text-sm flex items-center justify-center transition-all bg-white border border-slate-200 text-slate-700 hover:bg-slate-100">1</button>`;
            if (startPage > 2) btnHtml += `<span class="w-10 h-10 flex items-center justify-center text-slate-400 font-bold">...</span>`;
        }

        for(let i = startPage; i <= endPage; i++) {
            btnHtml += `<button onclick="changePage(${i})" class="w-10 h-10 rounded-xl font-black text-sm flex items-center justify-center transition-all ${currentPage === i ? 'bg-green-600 text-white shadow-md' : 'bg-white border border-slate-200 text-slate-700 hover:bg-slate-100'}">${i}</button>`;
        }

        if (endPage < totalPages) {
            if (endPage < totalPages - 1) btnHtml += `<span class="w-10 h-10 flex items-center justify-center text-slate-400 font-bold">...</span>`;
            btnHtml += `<button onclick="changePage(${totalPages})" class="w-10 h-10 rounded-xl font-black text-sm flex items-center justify-center transition-all bg-white border border-slate-200 text-slate-700 hover:bg-slate-100">${totalPages}</button>`;
        }
        
        btnHtml += `<button onclick="changePage(${currentPage + 1})" ${currentPage === totalPages ? 'disabled' : ''} class="w-10 h-10 rounded-xl font-black text-sm flex items-center justify-center transition-all ${currentPage === totalPages ? 'bg-slate-100 text-slate-400 cursor-not-allowed' : 'bg-white border border-slate-200 text-slate-700 hover:bg-slate-100'}">&rarr;</button>`;
        
        const paginationControls = document.getElementById('paginationControls');
        if(paginationControls) paginationControls.innerHTML = btnHtml;
    }

    function changePage(page) {
        const totalPages = Math.ceil(totalItems / itemsPerPage);
        if(page < 1 || page > totalPages) return;
        currentPage = page;
        renderPagination();
        document.getElementById('scholarshipsGrid').scrollIntoView({ behavior: 'smooth' });
    }

    function changeItemsPerPage() {
        itemsPerPage = parseInt(document.getElementById('itemsPerPage').value) || 10;
        currentPage = 1;
        renderPagination();
    }

    // applyFilters styles the "All" chip as active and renders the first page
    document.addEventListener('DOMContentLoaded', applyFilters);
</script>

<?php include '../includes/footer.php'; ?>
