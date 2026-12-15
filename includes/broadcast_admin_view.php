<?php
// Shared Targeted Broadcast Announcements Center (Super Admin, Internal Admin, External Admin)
require_once __DIR__ . '/colleges.php';

$role = (string) ($_SESSION['role'] ?? '');
$me = (int) ($_SESSION['user_id'] ?? 0);
$is_external = ($role === 'External_Admin');

// Scholarships this admin may target
$sch_sql = "SELECT ScholarshipID, Name FROM scholarship";
$sch_params = [];
if ($is_external) {
    $sch_sql .= " WHERE CreatedBy = ?";
    $sch_params[] = $me;
}
$sch_st = $pdo->prepare($sch_sql . " ORDER BY Name ASC");
$sch_st->execute($sch_params);
$broadcast_scholarships = $sch_st->fetchAll(PDO::FETCH_ASSOC);

// Paginated Broadcast History
$per_raw = (string) ($_GET['per'] ?? '10');
if (!in_array($per_raw, ['5', '10', '20', 'all'], true)) $per_raw = '10';
$per_num = $per_raw === 'all' ? 0 : (int) $per_raw;
$page = max(1, (int) ($_GET['page'] ?? 1));

$hist_where = $is_external ? "WHERE b.SenderID = ?" : "";
$hist_params = $is_external ? [$me] : [];

$cnt_st = $pdo->prepare("SELECT COUNT(*) FROM broadcast_announcements b $hist_where");
$cnt_st->execute($hist_params);
$total_broadcasts = (int) $cnt_st->fetchColumn();
$total_pages = $per_num > 0 ? max(1, (int) ceil($total_broadcasts / $per_num)) : 1;
$page = min($page, $total_pages);
$offset = $per_num > 0 ? ($page - 1) * $per_num : 0;

$limit_sql = $per_num > 0 ? "LIMIT $per_num OFFSET $offset" : "";
$h_st = $pdo->prepare("
    SELECT b.*, s.Name AS ScholarshipName, CONCAT(u.FirstName, ' ', u.LastName) AS SenderName
    FROM broadcast_announcements b
    LEFT JOIN scholarship s ON s.ScholarshipID = b.TargetScholarshipID
    LEFT JOIN users u ON u.UserID = b.SenderID
    $hist_where
    ORDER BY b.CreatedAt DESC
    $limit_sql
");
$h_st->execute($hist_params);
$history_rows = $h_st->fetchAll(PDO::FETCH_ASSOC);

$input_cls = 'w-full bg-slate-50 border border-slate-200 rounded-xl px-4 py-3 text-sm font-bold text-slate-800 outline-none focus:border-blue-500 transition-colors';
$label_cls = 'block text-[11px] font-black text-slate-500 uppercase tracking-widest mb-1.5';
$status_labels = [
    'all_students' => 'All Active Students',
    ''             => 'All Applicants',
    'Approved'     => 'Approved Scholars',
    'Shortlisted'  => 'Shortlisted Applicants',
    'Pending'      => 'Pending / Under Review',
    'Waitlisted'   => 'Waitlisted Applicants',
    'Rejected'     => 'Rejected Applicants',
];
?>
<main class="flex-1 p-5 lg:p-10 lg:ml-72 bg-slate-50/50 min-h-screen transition-all duration-300">
    <header class="mb-8 flex flex-col sm:flex-row sm:items-end justify-between gap-4">
        <div>
            <h2 class="text-3xl lg:text-4xl font-black text-slate-900 tracking-tight">📢 Broadcast Announcements</h2>
            <p class="text-slate-500 text-sm lg:text-base font-medium mt-1">Send targeted portal notifications and optional emails by scholarship, application status, or TAU college/program.</p>
        </div>
    </header>

    <?php if (!empty($_SESSION['success'])): ?>
        <div class="mb-6 bg-emerald-50 border border-emerald-200 text-emerald-800 px-5 py-4 rounded-2xl text-sm font-bold flex items-center justify-between shadow-sm">
            <span>✅ <?= flashHtml($_SESSION['success']); unset($_SESSION['success']); ?></span>
        </div>
    <?php endif; ?>
    <?php if (!empty($_SESSION['error'])): ?>
        <div class="mb-6 bg-rose-50 border border-rose-200 text-rose-800 px-5 py-4 rounded-2xl text-sm font-bold flex items-center justify-between shadow-sm">
            <span>⚠️ <?= flashHtml($_SESSION['error']); unset($_SESSION['error']); ?></span>
        </div>
    <?php endif; ?>

    <!-- COMPOSER -->
    <form action="../actions/send_broadcast.php" method="POST" onsubmit="return confirmBroadcast()" class="bg-white rounded-[2rem] border border-slate-200 shadow-sm p-6 lg:p-8 mb-8 space-y-6">
        <input type="hidden" name="csrf_token" value="<?= htmlspecialchars(csrfToken()) ?>">
        <div class="flex flex-col sm:flex-row sm:items-center justify-between gap-3 border-b border-slate-100 pb-4">
            <div>
                <h3 class="text-lg font-black text-slate-900 uppercase tracking-tight">Compose Announcement</h3>
                <p class="text-xs font-semibold text-slate-500 mt-0.5">Choose your target audience below — recipient count updates live before you send.</p>
            </div>
            <div id="broadcastAudiencePill" class="px-4 py-2 rounded-xl bg-blue-50 border border-blue-200 text-blue-800 text-xs font-black uppercase tracking-wider shrink-0">
                Calculating audience…
            </div>
        </div>

        <div class="grid grid-cols-1 md:grid-cols-3 gap-4">
            <div>
                <label class="<?= $label_cls ?>">Audience Status</label>
                <select name="status" id="bcStatus" onchange="refreshBroadcastCount()" class="<?= $input_cls ?> cursor-pointer">
                    <?php if (!$is_external): ?>
                        <option value="all_students">🌍 All Active Students</option>
                    <?php endif; ?>
                    <option value="Approved" selected>🎓 Approved Scholars</option>
                    <option value="">📋 All Applicants (Any Status)</option>
                    <option value="Pending">⏳ Pending / Under Review</option>
                    <option value="Shortlisted">⭐ Shortlisted Applicants</option>
                    <option value="Waitlisted">📑 Waitlisted Applicants</option>
                    <option value="Rejected">❌ Rejected Applicants</option>
                </select>
            </div>
            <div>
                <label class="<?= $label_cls ?>">Target Scholarship</label>
                <select name="scholarship_id" id="bcScholarship" onchange="refreshBroadcastCount()" class="<?= $input_cls ?> cursor-pointer">
                    <option value="0">All Scholarships<?= $is_external ? ' (Yours)' : '' ?></option>
                    <?php foreach ($broadcast_scholarships as $s): ?>
                        <option value="<?= (int) $s['ScholarshipID'] ?>"><?= htmlspecialchars($s['Name']) ?></option>
                    <?php endforeach; ?>
                </select>
            </div>
            <div>
                <label class="<?= $label_cls ?>">College / Program</label>
                <select name="program" id="bcProgram" onchange="refreshBroadcastCount()" class="<?= $input_cls ?> cursor-pointer">
                    <?= renderCollegeProgramOptions($pdo, '', [], 'All Colleges & Programs') ?>
                </select>
            </div>
        </div>

        <div class="grid grid-cols-1 md:grid-cols-4 gap-4">
            <div class="md:col-span-3">
                <label class="<?= $label_cls ?>">Announcement Title</label>
                <input type="text" name="title" id="bcTitle" required maxlength="200" placeholder="e.g., 1st Semester Stipend Release Schedule or COR Submission Reminder" class="<?= $input_cls ?>">
            </div>
            <div>
                <label class="<?= $label_cls ?>">Alert Tone</label>
                <select name="type" class="<?= $input_cls ?> cursor-pointer">
                    <option value="info">🔔 Update (Blue)</option>
                    <option value="success">🎉 Good News (Green)</option>
                    <option value="warning">⚠️ Reminder / Deadline (Amber)</option>
                    <option value="danger">🛑 Urgent Action (Red)</option>
                </select>
            </div>
        </div>

        <div>
            <label class="<?= $label_cls ?>">Message</label>
            <textarea name="message" id="bcMessage" required rows="4" placeholder="Write the announcement details, venue, dates, or instructions for students..." class="<?= $input_cls ?> resize-y"></textarea>
        </div>

        <div class="flex flex-col sm:flex-row sm:items-center justify-between gap-4 pt-2 border-t border-slate-100">
            <label class="inline-flex items-center gap-2.5 text-sm font-bold text-slate-700 cursor-pointer select-none">
                <input type="checkbox" name="send_email" value="1" class="w-4 h-4 accent-blue-600 rounded cursor-pointer">
                <span>Also send an email copy via SMTP <span id="bcEmailCount" class="text-xs text-slate-400 font-semibold"></span></span>
            </label>
            <button type="submit" id="bcSubmitBtn" class="bg-slate-900 hover:bg-blue-600 text-white px-7 py-3.5 rounded-xl text-xs font-black uppercase tracking-widest shadow-md transition-all active:scale-95">
                📢 Send Announcement
            </button>
        </div>
    </form>

    <!-- BROADCAST HISTORY -->
    <div class="bg-white rounded-[2rem] border border-slate-200 shadow-sm overflow-hidden">
        <div class="p-6 lg:p-8 border-b border-slate-100 bg-slate-50/60 flex flex-col sm:flex-row sm:items-center justify-between gap-4">
            <div>
                <h3 class="text-lg font-black text-slate-900 uppercase tracking-tight">Broadcast History</h3>
                <p class="text-xs font-bold text-slate-400 uppercase tracking-widest mt-0.5"><?= number_format($total_broadcasts) ?> announcement<?= $total_broadcasts === 1 ? '' : 's' ?> sent</p>
            </div>
            <form method="GET" class="flex items-center gap-2 bg-white px-3.5 py-2 rounded-xl border border-slate-200 shadow-sm">
                <span class="text-[11px] font-black text-slate-500 uppercase tracking-widest">Show:</span>
                <select name="per" onchange="this.form.submit()" class="bg-transparent text-sm font-bold text-slate-800 outline-none cursor-pointer">
                    <?php foreach (['5' => '5', '10' => '10', '20' => '20', 'all' => 'All'] as $k => $lbl): ?>
                        <option value="<?= $k ?>" <?= $per_raw === $k ? 'selected' : '' ?>><?= $lbl ?></option>
                    <?php endforeach; ?>
                </select>
            </form>
        </div>

        <?php if (empty($history_rows)): ?>
            <div class="p-12 text-center text-slate-400 font-bold text-sm">No broadcast announcements have been sent yet.</div>
        <?php else: ?>
            <div class="overflow-x-auto">
                <table class="no-datatable w-full text-left text-sm min-w-[680px]">
                    <thead class="bg-slate-50 border-b border-slate-100 text-[10px] font-black uppercase tracking-widest text-slate-500">
                        <tr>
                            <th class="px-5 py-3.5">Date</th>
                            <th class="px-5 py-3.5">Title &amp; Message</th>
                            <th class="px-5 py-3.5">Audience</th>
                            <th class="px-5 py-3.5 text-center">Reached</th>
                            <th class="px-5 py-3.5">Sent By</th>
                        </tr>
                    </thead>
                    <tbody class="divide-y divide-slate-100">
                        <?php foreach ($history_rows as $h):
                            $toneBadge = match($h['NotificationType']) {
                                'success' => 'bg-emerald-50 text-emerald-700 border-emerald-200',
                                'warning' => 'bg-amber-50 text-amber-700 border-amber-200',
                                'danger'  => 'bg-rose-50 text-rose-700 border-rose-200',
                                default   => 'bg-blue-50 text-blue-700 border-blue-200',
                            };
                            $audParts = [];
                            $audParts[] = $status_labels[$h['TargetStatus']] ?? ($h['TargetStatus'] ?: 'All Applicants');
                            if (!empty($h['ScholarshipName'])) $audParts[] = $h['ScholarshipName'];
                            if (!empty($h['TargetProgram'])) {
                                $lbl = collegeProgramFilterLabel($pdo, $h['TargetProgram']);
                                if ($lbl !== '') $audParts[] = $lbl;
                            }
                        ?>
                        <tr class="hover:bg-slate-50/70 transition-colors">
                            <td class="px-5 py-4 whitespace-nowrap text-xs font-bold text-slate-500">
                                <?= date('M j, Y', strtotime($h['CreatedAt'])) ?><br>
                                <span class="text-[10px] text-slate-400"><?= date('g:i A', strtotime($h['CreatedAt'])) ?></span>
                            </td>
                            <td class="px-5 py-4 max-w-md">
                                <div class="flex items-center gap-2 mb-1">
                                    <span class="px-2 py-0.5 rounded-md border text-[9px] font-black uppercase <?= $toneBadge ?>"><?= htmlspecialchars($h['NotificationType']) ?></span>
                                    <p class="font-black text-slate-900 truncate"><?= htmlspecialchars($h['Title']) ?></p>
                                </div>
                                <p class="text-xs text-slate-500 line-clamp-2"><?= htmlspecialchars($h['Message']) ?></p>
                            </td>
                            <td class="px-5 py-4 text-xs font-bold text-slate-600">
                                <?= htmlspecialchars(implode(' · ', $audParts)) ?>
                            </td>
                            <td class="px-5 py-4 text-center whitespace-nowrap">
                                <span class="inline-block px-2.5 py-1 rounded-lg bg-slate-100 text-slate-800 text-xs font-black"><?= number_format((int) $h['RecipientCount']) ?></span>
                                <?php if (!empty($h['SendEmail'])): ?>
                                    <span class="block text-[10px] font-bold text-blue-600 mt-0.5">✉ <?= (int) $h['EmailsSent'] ?> emailed</span>
                                <?php endif; ?>
                            </td>
                            <td class="px-5 py-4 whitespace-nowrap text-xs font-bold text-slate-600">
                                <?= htmlspecialchars($h['SenderName'] ?: $h['SenderRole']) ?>
                            </td>
                        </tr>
                        <?php endforeach; ?>
                    </tbody>
                </table>
            </div>

            <?php if ($total_pages > 1): ?>
            <div class="p-6 border-t border-slate-100 flex flex-col items-center justify-center gap-2">
                <div class="flex flex-wrap justify-center gap-2">
                    <?php if ($page > 1): ?>
                        <a href="?per=<?= urlencode($per_raw) ?>&page=<?= $page - 1 ?>" class="w-10 h-10 rounded-xl bg-white border border-slate-200 text-slate-700 font-black text-sm flex items-center justify-center hover:bg-slate-100">&larr;</a>
                    <?php endif; ?>
                    <?php for ($i = 1; $i <= $total_pages; $i++): ?>
                        <a href="?per=<?= urlencode($per_raw) ?>&page=<?= $i ?>" class="w-10 h-10 rounded-xl font-black text-sm flex items-center justify-center <?= $i === $page ? 'bg-slate-900 text-white shadow-md' : 'bg-white border border-slate-200 text-slate-700 hover:bg-slate-100' ?>"><?= $i ?></a>
                    <?php endfor; ?>
                    <?php if ($page < $total_pages): ?>
                        <a href="?per=<?= urlencode($per_raw) ?>&page=<?= $page + 1 ?>" class="w-10 h-10 rounded-xl bg-white border border-slate-200 text-slate-700 font-black text-sm flex items-center justify-center hover:bg-slate-100">&rarr;</a>
                    <?php endif; ?>
                </div>
                <p class="text-[11px] font-black text-slate-400 uppercase tracking-widest">Page <?= $page ?> of <?= $total_pages ?></p>
            </div>
            <?php endif; ?>
        <?php endif; ?>
    </div>
</main>

<script>
    let bcLastCount = 0;
    async function refreshBroadcastCount() {
        const pill = document.getElementById('broadcastAudiencePill');
        const emailSpan = document.getElementById('bcEmailCount');
        const status = document.getElementById('bcStatus')?.value ?? '';
        const sid = document.getElementById('bcScholarship')?.value ?? '0';
        const prog = document.getElementById('bcProgram')?.value ?? '';
        // Disable scholarship dropdown when targeting "All Active Students"
        const schEl = document.getElementById('bcScholarship');
        if (schEl) {
            const allStu = status === 'all_students';
            schEl.disabled = allStu;
            if (allStu) schEl.value = '0';
        }
        if (pill) pill.textContent = 'Checking audience…';
        try {
            const url = '../actions/send_broadcast.php?preview=1&status=' + encodeURIComponent(status)
                + '&scholarship_id=' + encodeURIComponent(status === 'all_students' ? '0' : sid)
                + '&program=' + encodeURIComponent(prog);
            const res = await fetch(url);
            const data = await res.json();
            bcLastCount = Number(data.count || 0);
            if (pill) {
                pill.textContent = bcLastCount === 0
                    ? '⚠️ 0 students match'
                    : `🎯 Will reach ${bcLastCount.toLocaleString()} student${bcLastCount === 1 ? '' : 's'}`;
                pill.className = 'px-4 py-2 rounded-xl border text-xs font-black uppercase tracking-wider shrink-0 '
                    + (bcLastCount === 0 ? 'bg-amber-50 border-amber-200 text-amber-800' : 'bg-blue-50 border-blue-200 text-blue-800');
            }
            if (emailSpan) emailSpan.textContent = `(${Number(data.with_email || 0).toLocaleString()} with email)`;
        } catch (e) {
            if (pill) pill.textContent = 'Could not preview audience';
        }
    }

    function confirmBroadcast() {
        if (bcLastCount === 0) {
            alert('No students match the selected filters. Adjust your target audience first.');
            return false;
        }
        return confirm(`Send this announcement to ${bcLastCount.toLocaleString()} student(s)?`);
    }

    document.addEventListener('DOMContentLoaded', refreshBroadcastCount);
</script>
