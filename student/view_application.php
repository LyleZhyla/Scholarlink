<?php 
session_start();
include '../includes/session_manager.php'; 

header("Cache-Control: no-store, no-cache, must-revalidate, max-age=0");
header("Cache-Control: post-check=0, pre-check=0", false);
header("Pragma: no-cache");

if (!isset($_SESSION['logged_in']) || $_SESSION['role'] !== 'Student') { 
    header("Location: ../student_login.php"); exit(); 
}
include '../includes/db_connect.php';

$app_id = $_GET['id'] ?? null;
$user_id = $_SESSION['user_id'];

$stmt = $pdo->prepare("
    SELECT a.*, sch.Name AS scholarship_name, u.Major as course 
    FROM application a
    JOIN scholarship sch ON a.ScholarshipID = sch.ScholarshipID
    JOIN users u ON a.UserID = u.UserID
    WHERE a.ApplicationID = :appid AND a.UserID = :uid
");
$stmt->execute(['appid' => $app_id, 'uid' => $user_id]);
$application = $stmt->fetch();

if (!$application) { header("Location: applications.php"); exit(); }

// Page output starts only after the redirect above (a redirect can't follow output)
include '../includes/header.php';
include '../includes/student_sidebar.php';

$ans_stmt = $pdo->prepare("SELECT f.FieldName, f.FieldType, a.AnswerText FROM application_custom_answers a JOIN scholarship_custom_fields f ON a.FieldID = f.FieldID WHERE a.ApplicationID = :appid");
$ans_stmt->execute(['appid' => $app_id]);
$custom_answers = $ans_stmt->fetchAll();

$docs_stmt = $pdo->prepare("SELECT d.*, dr.DocumentName FROM submitted_document d JOIN document_requirement dr ON d.RequirementID = dr.RequirementID WHERE d.ApplicationID = :appid");
$docs_stmt->execute(['appid' => $app_id]);
$documents = $docs_stmt->fetchAll();

// Fetch status history timeline, waitlist rank, and benefit releases for visual stepper
$timeline = [];
$waitlist_info = null;
$benefit_released_total = 0.0;
$benefit_release_count = 0;
try {
    $ver_stmt = $pdo->prepare("SELECT EventType, Status, Notes, CreatedAt FROM application_versions WHERE ApplicationID = ? ORDER BY CreatedAt ASC, VersionID ASC");
    $ver_stmt->execute([$app_id]);
    $timeline = $ver_stmt->fetchAll(PDO::FETCH_ASSOC);

    $wl_stmt = $pdo->prepare("SELECT RankPosition, Status, RankingScore FROM application_waitlist WHERE ApplicationID = ? LIMIT 1");
    $wl_stmt->execute([$app_id]);
    $waitlist_info = $wl_stmt->fetch(PDO::FETCH_ASSOC) ?: null;

    $br_stmt = $pdo->prepare("
        SELECT COUNT(*) AS cnt, COALESCE(SUM(br.Amount), 0) AS total
        FROM benefit_releases br
        JOIN scholar_benefit_accounts ba ON ba.BenefitAccountID = br.BenefitAccountID
        WHERE ba.ApplicationID = ? AND br.Status IN ('Released', 'Claimed')
    ");
    $br_stmt->execute([$app_id]);
    if ($br = $br_stmt->fetch(PDO::FETCH_ASSOC)) {
        $benefit_release_count = (int) $br['cnt'];
        $benefit_released_total = (float) $br['total'];
    }
} catch (Throwable $e) {
    error_log('View application timeline error: ' . $e->getMessage());
}

// Compute 6-step visual journey state
$docs_total = count($documents);
$docs_verified = count(array_filter($documents, fn($d) => ($d['VerificationStatus'] ?? '') === 'Verified'));
$docs_rejected = count(array_filter($documents, fn($d) => ($d['VerificationStatus'] ?? '') === 'Rejected'));
$st = (string) ($application['Status'] ?? '');
$is_rejected = in_array($st, ['Rejected', 'Disqualified'], true);
$is_approved = ($st === 'Approved');
$stage_rank = match($st) {
    'Draft', 'Pending', 'Submitted' => 1,
    'For Resubmission' => 2,
    'Under Review', 'Under_Review' => 3,
    'Shortlisted', 'Scored', 'Waitlisted', 'Waitlist Offered' => 4,
    'Approved' => $benefit_release_count > 0 ? 6 : 5,
    'Rejected', 'Disqualified', 'Withdrawn', 'Slot Vacated' => 5,
    default => 1,
};
$journey_steps = [
    [
        'num' => 1, 'label' => 'Submitted',
        'sub' => !empty($application['DateSubmitted']) ? date('M j, Y', strtotime($application['DateSubmitted'])) : 'Draft',
        'state' => $st === 'Draft' ? 'current' : 'done',
    ],
    [
        'num' => 2, 'label' => 'Document Check',
        'sub' => $docs_rejected > 0 ? ($docs_rejected . ' rejected') : ($docs_total > 0 ? "$docs_verified/$docs_total verified" : 'No uploads'),
        'state' => $docs_rejected > 0 || $st === 'For Resubmission' ? 'warn' : (($docs_total > 0 && $docs_verified >= $docs_total) || $stage_rank >= 3 ? 'done' : ($stage_rank === 2 ? 'current' : 'upcoming')),
    ],
    [
        'num' => 3, 'label' => 'Evaluation',
        'sub' => !empty($application['TotalScore']) && (float) $application['TotalScore'] > 0 ? ('Score: ' . number_format((float) $application['TotalScore'], 1)) : ($stage_rank >= 3 ? 'In progress' : 'Waiting'),
        'state' => $stage_rank > 3 ? 'done' : ($stage_rank === 3 ? 'current' : 'upcoming'),
    ],
    [
        'num' => 4, 'label' => in_array($st, ['Waitlisted', 'Waitlist Offered'], true) ? 'Waitlisted' : 'Shortlisted',
        'sub' => ($waitlist_info && in_array($st, ['Waitlisted', 'Waitlist Offered'], true)) ? ('Rank #' . (int) $waitlist_info['RankPosition']) : ($stage_rank >= 4 && !$is_rejected ? 'Qualified' : 'Pending'),
        'state' => $stage_rank > 4 ? ($is_rejected ? 'done' : 'done') : ($stage_rank === 4 ? 'current' : 'upcoming'),
    ],
    [
        'num' => 5, 'label' => $is_rejected ? $st : 'Decision',
        'sub' => $is_approved ? 'Approved 🎉' : ($is_rejected ? 'Not selected' : 'Awaiting'),
        'state' => $is_approved ? 'done' : ($is_rejected ? 'fail' : 'upcoming'),
    ],
    [
        'num' => 6, 'label' => 'Benefit Release',
        'sub' => $benefit_release_count > 0 ? ('₱' . number_format($benefit_released_total, 2)) : ($is_approved ? 'Scheduled' : '—'),
        'state' => $benefit_release_count > 0 ? 'done' : ($is_approved ? 'current' : 'upcoming'),
    ],
];

// PROGRESS HELPERS (covers all lifecycle statuses)
function getProgressWidth($status) {
    return match($status) {
        'Draft', 'Pending', 'Submitted', 'For Resubmission' => 'w-1/4',
        'Under Review' => 'w-2/4',
        'Shortlisted', 'Scored', 'Waitlisted', 'Waitlist Offered' => 'w-3/4',
        'Approved', 'Rejected', 'Disqualified', 'Withdrawn', 'Slot Vacated' => 'w-full',
        default => 'w-1/4',
    };
}
function getProgressColor($status) {
    return match($status) {
        'Approved' => 'bg-green-500',
        'Rejected', 'Disqualified', 'Slot Vacated' => 'bg-red-500',
        'Withdrawn' => 'bg-slate-400',
        'Shortlisted', 'Scored' => 'bg-purple-500',
        'Waitlisted', 'Waitlist Offered' => 'bg-indigo-500',
        'Under Review', 'For Resubmission' => 'bg-amber-500',
        default => 'bg-blue-500',
    };
}
function getNextStepBanner(array $app, ?array $wl): ?array {
    $st = $app['Status'] ?? '';
    if ($st === 'For Resubmission') {
        return ['tone' => 'amber', 'title' => 'Action Required: Update Your Submission', 'body' => 'A reviewer requested corrections to your uploaded document(s). Open Edit Application to replace and resubmit.', 'href' => 'edit_application.php?id=' . (int) $app['ApplicationID'], 'cta' => 'Update Application'];
    }
    if ($st === 'Waitlisted' && $wl) {
        return ['tone' => 'indigo', 'title' => 'Ranked Waitlist · Position #' . (int) $wl['RankPosition'], 'body' => 'You qualified for this scholarship, but all current slots are filled. You will be notified automatically if a slot opens.', 'href' => null, 'cta' => null];
    }
    if ($st === 'Waitlist Offered') {
        return ['tone' => 'emerald', 'title' => 'Vacant Slot Offered!', 'body' => 'A scholarship slot opened and has been offered to you. Awaiting final administrator promotion.', 'href' => null, 'cta' => null];
    }
    if (in_array($st, ['Rejected', 'Disqualified'], true) && !empty($app['AppealDeadline']) && strtotime($app['AppealDeadline']) >= time()) {
        return ['tone' => 'red', 'title' => 'Reconsideration Window Open', 'body' => 'You may submit a formal appeal explaining your case until ' . date('M j, Y g:i A', strtotime($app['AppealDeadline'])) . '.', 'href' => 'appeal.php?application_id=' . (int) $app['ApplicationID'], 'cta' => 'Open Appeal Form'];
    }
    return null;
}
$next_step = getNextStepBanner($application, $waitlist_info);
?>

<main class="flex-1 p-5 lg:p-10 lg:ml-72 bg-slate-50/50 min-h-screen transition-all duration-300">
    <header class="mb-8 lg:mb-10 flex items-center gap-4 lg:gap-6">
        <a href="applications.php" class="w-10 h-10 lg:w-14 lg:h-14 shrink-0 bg-white border border-slate-200 rounded-xl lg:rounded-[1.25rem] flex items-center justify-center font-black text-slate-400 hover:text-slate-900 transition-all">←</a>
        <div>
            <h2 class="text-2xl lg:text-4xl font-black text-slate-900 tracking-tight leading-tight">Application Record</h2>
            <p class="text-slate-500 font-medium text-xs lg:text-sm mt-1">Review your submitted details and attached documents.</p>
        </div>
    </header>

    <div class="bg-white rounded-[1.5rem] lg:rounded-[2rem] border border-slate-200 shadow-sm max-w-4xl p-6 lg:p-10 space-y-8">
        
        <div class="grid grid-cols-1 md:grid-cols-2 gap-6 lg:gap-8">
            <div>
                <p class="text-[10px] font-black text-slate-400 uppercase tracking-widest mb-1">Scholarship Program</p>
                <p class="font-bold text-slate-900 text-sm lg:text-base"><?= htmlspecialchars($application['scholarship_name']) ?></p>
            </div>
            <div>
                <p class="text-[10px] font-black text-slate-400 uppercase tracking-widest mb-1">Current Status</p>
                <span class="<?= getProgressColor($application['Status']) ?> text-white px-3 py-1 rounded-full text-[10px] font-black uppercase tracking-widest shadow-sm"><?= htmlspecialchars($application['Status']) ?></span>
            </div>
        </div>

        <div class="border-t border-slate-100 pt-6 w-full">
            <div class="flex items-center justify-between mb-4">
                <p class="text-[10px] font-black text-slate-400 uppercase tracking-widest">Application Journey</p>
                <?php if ($is_rejected && !empty($application['AppealDeadline']) && strtotime($application['AppealDeadline']) >= time()):
                    $appealDays = max(0, (int) ceil((strtotime($application['AppealDeadline']) - time()) / 86400));
                ?>
                    <span class="px-2.5 py-1 rounded-full bg-rose-50 border border-rose-200 text-rose-700 text-[10px] font-black uppercase tracking-wider">⏰ Appeal window: <?= $appealDays ?> day<?= $appealDays === 1 ? '' : 's' ?> left</span>
                <?php elseif ($docs_rejected > 0): ?>
                    <span class="px-2.5 py-1 rounded-full bg-amber-50 border border-amber-200 text-amber-700 text-[10px] font-black uppercase tracking-wider">⚠️ <?= $docs_rejected ?> document<?= $docs_rejected === 1 ? '' : 's' ?> need re-upload</span>
                <?php endif; ?>
            </div>
            <div class="grid grid-cols-2 sm:grid-cols-3 lg:grid-cols-6 gap-3 mb-4">
                <?php foreach ($journey_steps as $js):
                    [$dotCls, $cardCls, $iconTxt] = match($js['state']) {
                        'done'    => ['bg-emerald-600 text-white', 'border-emerald-200 bg-emerald-50/60', '✓'],
                        'current' => ['bg-blue-600 text-white ring-4 ring-blue-100', 'border-blue-300 bg-blue-50/70', (string) $js['num']],
                        'warn'    => ['bg-amber-500 text-white ring-4 ring-amber-100', 'border-amber-300 bg-amber-50', '!'],
                        'fail'    => ['bg-rose-600 text-white', 'border-rose-300 bg-rose-50', '✕'],
                        default   => ['bg-slate-200 text-slate-500', 'border-slate-200 bg-slate-50/40 opacity-75', (string) $js['num']],
                    };
                ?>
                    <div class="rounded-2xl border p-3 flex flex-col items-center text-center <?= $cardCls ?>">
                        <span class="w-7 h-7 rounded-full flex items-center justify-center text-xs font-black mb-2 <?= $dotCls ?>"><?= $iconTxt ?></span>
                        <span class="text-[11px] font-black text-slate-900 leading-tight"><?= htmlspecialchars($js['label']) ?></span>
                        <span class="text-[10px] font-bold text-slate-500 mt-0.5 leading-tight"><?= htmlspecialchars($js['sub']) ?></span>
                    </div>
                <?php endforeach; ?>
            </div>
            <div class="w-full h-2 bg-slate-100 rounded-full overflow-hidden flex">
                <div class="<?= getProgressWidth($application['Status']) ?> <?= getProgressColor($application['Status']) ?> h-full transition-all duration-1000"></div>
            </div>

            <?php if (!empty($application['RejectionReason']) && in_array($application['Status'], ['Rejected', 'Disqualified', 'Withdrawn'], true)):
                $is_closed = ($application['Status'] === 'Withdrawn');
            ?>
                <div class="mt-5 p-4 rounded-2xl border <?= $is_closed ? 'bg-amber-50 border-amber-200 text-amber-900' : 'bg-rose-50 border-rose-200 text-rose-900' ?>">
                    <p class="text-[10px] font-black uppercase tracking-widest <?= $is_closed ? 'text-amber-700' : 'text-rose-700' ?>">
                        <?= $is_closed ? 'ℹ️ Why This Application Was Closed' : '📋 Reason for Decision' ?>
                    </p>
                    <p class="text-xs font-bold mt-1 leading-relaxed"><?= nl2br(htmlspecialchars($application['RejectionReason'])) ?></p>
                </div>
            <?php endif; ?>

            <?php if ($next_step):
                $bannerCls = match($next_step['tone']) {
                    'amber'   => 'bg-amber-50 border-amber-200 text-amber-900',
                    'indigo'  => 'bg-indigo-50 border-indigo-200 text-indigo-900',
                    'emerald' => 'bg-emerald-50 border-emerald-200 text-emerald-900',
                    default   => 'bg-red-50 border-red-200 text-red-900',
                };
            ?>
                <div class="mt-5 p-4 rounded-2xl border flex flex-col sm:flex-row sm:items-center justify-between gap-4 <?= $bannerCls ?>">
                    <div>
                        <p class="text-xs font-black uppercase tracking-widest"><?= htmlspecialchars($next_step['title']) ?></p>
                        <p class="text-xs font-medium opacity-85 mt-1"><?= htmlspecialchars($next_step['body']) ?></p>
                    </div>
                    <?php if (!empty($next_step['href'])): ?>
                        <a href="<?= htmlspecialchars($next_step['href']) ?>" class="shrink-0 bg-slate-900 hover:bg-blue-600 text-white px-5 py-2.5 rounded-xl text-[11px] font-black uppercase tracking-widest transition-all text-center"><?= htmlspecialchars($next_step['cta']) ?></a>
                    <?php endif; ?>
                </div>
            <?php endif; ?>

            <?php if (!empty($timeline)): ?>
                <div class="mt-6 pt-5 border-t border-slate-100">
                    <p class="text-[10px] font-black text-slate-400 uppercase tracking-widest mb-3">Application Activity Timeline</p>
                    <ol class="relative border-l-2 border-slate-200 ml-2 space-y-3">
                        <?php foreach ($timeline as $ev): ?>
                            <li class="pl-5 relative">
                                <span class="w-2.5 h-2.5 rounded-full bg-blue-500 ring-4 ring-white absolute -left-[6px] top-1.5"></span>
                                <div class="flex flex-wrap items-baseline justify-between gap-2">
                                    <p class="text-xs font-black text-slate-800"><?= htmlspecialchars($ev['EventType']) ?> <span class="font-bold text-slate-400">· <?= htmlspecialchars($ev['Status']) ?></span></p>
                                    <time class="text-[11px] font-bold text-slate-400"><?= date('M j, Y g:i A', strtotime($ev['CreatedAt'])) ?></time>
                                </div>
                                <?php if (!empty($ev['Notes'])): ?>
                                    <p class="text-xs text-slate-500 mt-0.5"><?= htmlspecialchars($ev['Notes']) ?></p>
                                <?php endif; ?>
                            </li>
                        <?php endforeach; ?>
                    </ol>
                </div>
            <?php endif; ?>
        </div>

        <div class="border-t border-slate-100 pt-8 space-y-6">
            <h3 class="text-sm font-black text-slate-900 uppercase tracking-widest mb-4">Application Form Answers</h3>
            
            <div class="grid grid-cols-1 md:grid-cols-2 gap-6 lg:gap-8 mb-6">
                <div>
                    <p class="text-[10px] font-black text-slate-400 uppercase tracking-widest mb-1">Declared GWA / GPA</p>
                    <p class="font-black text-blue-600 text-lg lg:text-xl"><?= number_format($application['GPA'], 2) ?></p>
                </div>
                <div>
                    <p class="text-[10px] font-black text-slate-400 uppercase tracking-widest mb-1">Submitted On</p>
                    <p class="font-bold text-slate-900 text-sm lg:text-base"><?= date('F j, Y, g:i A', strtotime($application['DateSubmitted'])) ?></p>
                </div>
            </div>

            <?php if(empty($custom_answers)): ?>
                <p class="text-sm font-medium text-slate-400 italic">No custom form questions were required for this application.</p>
            <?php else: ?>
                <?php foreach($custom_answers as $ans): ?>
                    <div class="<?= $ans['FieldType'] === 'Textarea' ? 'col-span-full' : '' ?> mb-4">
                        <p class="text-[10px] font-black text-slate-400 uppercase tracking-widest mb-2"><?= htmlspecialchars($ans['FieldName']) ?></p>
                        <?php if($ans['FieldType'] === 'Textarea'): ?>
                            <div class="p-5 bg-slate-50 rounded-xl border border-slate-100 text-sm text-slate-700 leading-relaxed whitespace-pre-wrap font-medium">
                                <?= htmlspecialchars($ans['AnswerText']) ?>
                            </div>
                        <?php else: ?>
                            <p class="font-bold text-slate-900 text-sm p-4 bg-slate-50 border border-slate-100 rounded-xl"><?= htmlspecialchars($ans['AnswerText']) ?></p>
                        <?php endif; ?>
                    </div>
                <?php endforeach; ?>
            <?php endif; ?>
        </div>

        <div class="border-t border-slate-100 pt-8">
            <h3 class="text-sm font-black text-slate-900 uppercase tracking-widest mb-4">Attached Documents</h3>
            <div class="grid grid-cols-1 sm:grid-cols-2 gap-4">
                <?php foreach($documents as $doc): ?>
                    <div class="p-4 bg-slate-50 border border-slate-100 rounded-xl flex items-center justify-between">
                        <div class="truncate pr-4">
                            <p class="text-xs font-black text-slate-800 uppercase tracking-widest mb-1 truncate"><?= htmlspecialchars($doc['DocumentName']) ?></p>
                            <span class="text-[10px] font-bold <?= $doc['VerificationStatus'] === 'Verified' ? 'text-green-600' : 'text-slate-500' ?> uppercase tracking-widest">
                                Status: <?= htmlspecialchars($doc['VerificationStatus']) ?>
                            </span>
                        </div>
                        <a href="../actions/serve_document.php?type=submitted&amp;id=<?= (int)$doc['SubmittedDocID'] ?>" target="_blank" class="w-10 h-10 shrink-0 bg-white border border-slate-200 text-blue-600 rounded-xl flex items-center justify-center hover:bg-blue-600 hover:text-white hover:border-blue-600 transition-colors">
                            <svg class="w-4 h-4" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M15 12a3 3 0 11-6 0 3 3 0 016 0z"></path><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M2.458 12C3.732 7.943 7.523 5 12 5c4.478 0 8.268 2.943 9.542 7-1.274 4.057-5.064 7-9.542 7-4.477 0-8.268-2.943-9.542-7z"></path></svg>
                        </a>
                    </div>
                <?php endforeach; ?>
            </div>
        </div>
    </div>
</main>
<?php include '../includes/footer.php'; ?>
