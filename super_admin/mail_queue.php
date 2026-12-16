<?php
session_start();
include '../includes/session_manager.php';

header("Cache-Control: no-store, no-cache, must-revalidate, max-age=0");
header("Cache-Control: post-check=0, pre-check=0", false);
header("Pragma: no-cache");

if (!isset($_SESSION['logged_in']) || $_SESSION['role'] !== 'Super_Admin') {
    header("Location: ../admin_login.php");
    exit();
}

include '../includes/db_connect.php';
require_once '../includes/mail_queue.php';

// Handle POST actions (CSRF enforced automatically via db_connect.php)
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $act = (string) ($_POST['queue_action'] ?? '');
    try {
        if ($act === 'flush') {
            $pending = (int) $pdo->query("SELECT COUNT(*) FROM email_queue WHERE Status = 'Pending' AND Attempts < 3")->fetchColumn();
            if ($pending > 0) {
                $ok = triggerMailQueueWorker();
                $_SESSION['success'] = $ok
                    ? "Background mail worker started to process $pending pending email" . ($pending === 1 ? '' : 's') . "."
                    : "Could not spawn background worker. Run `php tools/process_mail_queue.php` manually.";
            } else {
                $_SESSION['success'] = "No pending emails in the queue right now.";
            }
        } elseif ($act === 'retry_all') {
            $cnt = $pdo->exec("UPDATE email_queue SET Status = 'Pending', Attempts = 0, LastError = NULL WHERE Status = 'Failed'");
            if ($cnt > 0) {
                triggerMailQueueWorker();
                logAudit($pdo, (int) $_SESSION['user_id'], 'Email Queue Retry', "Re-queued $cnt failed email(s) for delivery.");
                $_SESSION['success'] = "Re-queued $cnt failed email" . ($cnt === 1 ? '' : 's') . " and triggered the background worker.";
            } else {
                $_SESSION['success'] = "There are no failed emails to retry.";
            }
        } elseif ($act === 'retry_one') {
            $qid = (int) ($_POST['queue_id'] ?? 0);
            if ($qid > 0) {
                $st = $pdo->prepare("UPDATE email_queue SET Status = 'Pending', Attempts = 0, LastError = NULL WHERE QueueID = ? AND Status IN ('Failed', 'Processing')");
                $st->execute([$qid]);
                if ($st->rowCount() > 0) {
                    triggerMailQueueWorker();
                    $_SESSION['success'] = "Email #$qid re-queued for delivery.";
                }
            }
        } elseif ($act === 'purge_sent') {
            $cnt = $pdo->exec("DELETE FROM email_queue WHERE Status = 'Sent' AND SentAt < DATE_SUB(NOW(), INTERVAL 30 DAY)");
            logAudit($pdo, (int) $_SESSION['user_id'], 'Email Queue Purge', "Purged $cnt sent email log(s) older than 30 days.");
            $_SESSION['success'] = "Removed $cnt sent email record" . ($cnt === 1 ? '' : 's') . " older than 30 days.";
        }
    } catch (Throwable $e) {
        $_SESSION['error'] = 'Mail queue action failed: ' . $e->getMessage();
    }
    header('Location: mail_queue.php');
    exit();
}

include '../includes/header.php';
include '../includes/super_sidebar.php';

// Filters & server-side pagination
$f_status = (string) ($_GET['status'] ?? '');
if (!in_array($f_status, ['', 'Pending', 'Processing', 'Sent', 'Failed'], true)) $f_status = '';
$f_q = trim((string) ($_GET['q'] ?? ''));
$per_raw = (string) ($_GET['per'] ?? '10');
if (!in_array($per_raw, ['5', '10', '20', 'all'], true)) $per_raw = '10';
$page = max(1, (int) ($_GET['page'] ?? 1));

$counts = ['Pending' => 0, 'Processing' => 0, 'Sent' => 0, 'Failed' => 0];
$rows = [];
$total_rows = 0;

try {
    foreach ($pdo->query("SELECT Status, COUNT(*) AS c FROM email_queue GROUP BY Status")->fetchAll(PDO::FETCH_ASSOC) as $r) {
        if (isset($counts[$r['Status']])) $counts[$r['Status']] = (int) $r['c'];
    }

    $where = ['1=1'];
    $params = [];
    if ($f_status !== '') {
        $where[] = 'Status = :st';
        $params[':st'] = $f_status;
    }
    if ($f_q !== '') {
        $where[] = '(RecipientEmail LIKE :q OR RecipientName LIKE :q OR Subject LIKE :q OR LastError LIKE :q)';
        $params[':q'] = '%' . $f_q . '%';
    }
    $where_sql = implode(' AND ', $where);

    $cnt_st = $pdo->prepare("SELECT COUNT(*) FROM email_queue WHERE $where_sql");
    $cnt_st->execute($params);
    $total_rows = (int) $cnt_st->fetchColumn();

    $per_int = $per_raw === 'all' ? max(1, $total_rows) : (int) $per_raw;
    $total_pages = max(1, (int) ceil($total_rows / $per_int));
    if ($page > $total_pages) $page = $total_pages;
    $offset = ($page - 1) * $per_int;
    $limit_sql = $per_raw === 'all' ? '' : " LIMIT $per_int OFFSET $offset";

    $st = $pdo->prepare("SELECT * FROM email_queue WHERE $where_sql ORDER BY QueueID DESC $limit_sql");
    $st->execute($params);
    $rows = $st->fetchAll(PDO::FETCH_ASSOC);
} catch (Throwable $e) {
    $_SESSION['error'] = 'Could not load email queue: ' . $e->getMessage();
}

$active_filters = array_filter(['status' => $f_status, 'q' => $f_q], fn($v) => $v !== '');
$mq_url = function (array $overrides) use ($active_filters, $per_raw, $page): string {
    $q = array_filter(array_merge($active_filters, ['per' => $per_raw, 'page' => $page], $overrides), fn($v) => $v !== '' && $v !== null);
    return '?' . http_build_query($q);
};
$showing_start = $total_rows > 0 ? ($offset + 1) : 0;
$showing_end   = $total_rows > 0 ? min($offset + count($rows), $total_rows) : 0;
?>

<main class="flex-1 p-5 lg:p-10 lg:ml-72 bg-slate-50/50 min-h-screen transition-all duration-300">
    <header class="mb-8 flex flex-col lg:flex-row lg:items-end justify-between gap-4">
        <div>
            <h2 class="text-3xl lg:text-4xl font-black text-slate-900 tracking-tight">📬 Email Delivery Queue</h2>
            <p class="text-slate-500 text-sm lg:text-base font-medium mt-1">Monitor async KeepAlive email delivery, inspect SMTP errors, and retry failed messages in one click.</p>
        </div>
        <div class="flex flex-wrap gap-2">
            <form method="POST" class="m-0">
                <input type="hidden" name="csrf_token" value="<?= htmlspecialchars(csrfToken()) ?>">
                <input type="hidden" name="queue_action" value="flush">
                <button type="submit" class="px-4 py-2.5 rounded-xl bg-slate-900 hover:bg-blue-600 text-white text-xs font-black uppercase tracking-widest shadow-sm transition-all">⚡ Flush Queue Now</button>
            </form>
            <?php if ($counts['Failed'] > 0): ?>
            <form method="POST" class="m-0" onsubmit="return confirm('Retry all <?= $counts['Failed'] ?> failed email(s)?');">
                <input type="hidden" name="csrf_token" value="<?= htmlspecialchars(csrfToken()) ?>">
                <input type="hidden" name="queue_action" value="retry_all">
                <button type="submit" class="px-4 py-2.5 rounded-xl bg-amber-500 hover:bg-amber-600 text-white text-xs font-black uppercase tracking-widest shadow-sm transition-all">↺ Retry Failed (<?= $counts['Failed'] ?>)</button>
            </form>
            <?php endif; ?>
            <form method="POST" class="m-0" onsubmit="return confirm('Delete sent email log entries older than 30 days?');">
                <input type="hidden" name="csrf_token" value="<?= htmlspecialchars(csrfToken()) ?>">
                <input type="hidden" name="queue_action" value="purge_sent">
                <button type="submit" class="px-4 py-2.5 rounded-xl bg-white hover:bg-slate-100 border border-slate-200 text-slate-700 text-xs font-black uppercase tracking-widest transition-all">🧹 Purge Old Sent</button>
            </form>
        </div>
    </header>

    <?php if (!empty($_SESSION['success'])): ?>
        <div class="mb-6 bg-emerald-50 border border-emerald-200 text-emerald-800 px-5 py-4 rounded-2xl text-sm font-bold shadow-sm">
            ✅ <?= flashHtml($_SESSION['success']); unset($_SESSION['success']); ?>
        </div>
    <?php endif; ?>
    <?php if (!empty($_SESSION['error'])): ?>
        <div class="mb-6 bg-rose-50 border border-rose-200 text-rose-800 px-5 py-4 rounded-2xl text-sm font-bold shadow-sm">
            ⚠️ <?= flashHtml($_SESSION['error']); unset($_SESSION['error']); ?>
        </div>
    <?php endif; ?>

    <!-- KPI CARDS -->
    <div class="grid grid-cols-2 lg:grid-cols-4 gap-4 mb-6">
        <a href="<?= htmlspecialchars($mq_url(['status' => 'Pending', 'page' => 1])) ?>" class="bg-white p-5 rounded-2xl border <?= $f_status === 'Pending' ? 'border-amber-400 ring-2 ring-amber-200' : 'border-slate-200 hover:border-amber-300' ?> shadow-sm transition-all">
            <p class="text-[11px] font-black text-amber-600 uppercase tracking-widest">Pending</p>
            <p class="text-3xl font-black text-slate-900 mt-1"><?= number_format($counts['Pending']) ?></p>
        </a>
        <a href="<?= htmlspecialchars($mq_url(['status' => 'Processing', 'page' => 1])) ?>" class="bg-white p-5 rounded-2xl border <?= $f_status === 'Processing' ? 'border-blue-400 ring-2 ring-blue-200' : 'border-slate-200 hover:border-blue-300' ?> shadow-sm transition-all">
            <p class="text-[11px] font-black text-blue-600 uppercase tracking-widest">Processing</p>
            <p class="text-3xl font-black text-slate-900 mt-1"><?= number_format($counts['Processing']) ?></p>
        </a>
        <a href="<?= htmlspecialchars($mq_url(['status' => 'Sent', 'page' => 1])) ?>" class="bg-white p-5 rounded-2xl border <?= $f_status === 'Sent' ? 'border-emerald-400 ring-2 ring-emerald-200' : 'border-slate-200 hover:border-emerald-300' ?> shadow-sm transition-all">
            <p class="text-[11px] font-black text-emerald-600 uppercase tracking-widest">Delivered</p>
            <p class="text-3xl font-black text-slate-900 mt-1"><?= number_format($counts['Sent']) ?></p>
        </a>
        <a href="<?= htmlspecialchars($mq_url(['status' => 'Failed', 'page' => 1])) ?>" class="bg-white p-5 rounded-2xl border <?= $f_status === 'Failed' ? 'border-rose-400 ring-2 ring-rose-200' : 'border-slate-200 hover:border-rose-300' ?> shadow-sm transition-all">
            <p class="text-[11px] font-black text-rose-600 uppercase tracking-widest">Failed</p>
            <p class="text-3xl font-black text-slate-900 mt-1"><?= number_format($counts['Failed']) ?></p>
        </a>
    </div>

    <!-- FILTER BAR -->
    <form method="GET" class="bg-white p-4 rounded-2xl border border-slate-200 shadow-sm mb-6 flex flex-col md:flex-row items-stretch md:items-center gap-3">
        <input type="search" name="q" value="<?= htmlspecialchars($f_q) ?>" placeholder="Search recipient email, name, subject, or error..." class="flex-1 bg-slate-50 border border-slate-200 rounded-xl px-4 py-2.5 text-sm font-bold text-slate-800 outline-none focus:border-blue-500">
        <select name="status" onchange="this.form.submit()" class="bg-slate-50 border border-slate-200 rounded-xl px-3.5 py-2.5 text-sm font-bold text-slate-700 outline-none cursor-pointer">
            <option value="">All Statuses</option>
            <?php foreach (['Pending', 'Processing', 'Sent', 'Failed'] as $s): ?>
                <option value="<?= $s ?>" <?= $f_status === $s ? 'selected' : '' ?>><?= $s ?> (<?= $counts[$s] ?>)</option>
            <?php endforeach; ?>
        </select>
        <div class="flex items-center gap-2 bg-slate-50 border border-slate-200 rounded-xl px-3 py-2 shrink-0">
            <span class="text-[11px] font-black text-slate-500 uppercase tracking-widest">Show:</span>
            <select name="per" onchange="this.form.submit()" class="bg-transparent text-sm font-bold text-slate-800 outline-none cursor-pointer">
                <?php foreach (['5' => '5', '10' => '10', '20' => '20', 'all' => 'All'] as $k => $lbl): ?>
                    <option value="<?= $k ?>" <?= $per_raw === $k ? 'selected' : '' ?>><?= $lbl ?></option>
                <?php endforeach; ?>
            </select>
        </div>
        <button type="submit" class="px-5 py-2.5 rounded-xl bg-slate-900 hover:bg-blue-600 text-white text-xs font-black uppercase tracking-widest transition-all">Filter</button>
        <?php if ($f_status !== '' || $f_q !== ''): ?>
            <a href="mail_queue.php" class="px-4 py-2.5 rounded-xl bg-slate-100 hover:bg-slate-200 text-slate-700 text-xs font-black uppercase tracking-widest text-center">Reset</a>
        <?php endif; ?>
    </form>

    <!-- QUEUE TABLE -->
    <div class="bg-white rounded-[2rem] border border-slate-200 shadow-sm overflow-hidden">
        <div class="overflow-x-auto">
            <table class="no-datatable w-full text-left text-sm min-w-[780px]">
                <thead class="bg-slate-50 border-b border-slate-100 text-[10px] font-black uppercase tracking-widest text-slate-500">
                    <tr>
                        <th class="px-5 py-3.5">ID</th>
                        <th class="px-5 py-3.5">Recipient</th>
                        <th class="px-5 py-3.5">Type &amp; Subject</th>
                        <th class="px-5 py-3.5 text-center">Status</th>
                        <th class="px-5 py-3.5">Queued / Sent</th>
                        <th class="px-5 py-3.5 text-right">Action</th>
                    </tr>
                </thead>
                <tbody class="divide-y divide-slate-100">
                    <?php if (empty($rows)): ?>
                        <tr><td colspan="6" class="px-6 py-12 text-center text-slate-400 font-bold">No queued email records match your filter.</td></tr>
                    <?php else: foreach ($rows as $row):
                        $badge = match($row['Status']) {
                            'Sent'       => 'bg-emerald-50 text-emerald-700 border-emerald-200',
                            'Failed'     => 'bg-rose-50 text-rose-700 border-rose-200',
                            'Processing' => 'bg-blue-50 text-blue-700 border-blue-200',
                            default      => 'bg-amber-50 text-amber-700 border-amber-200',
                        };
                    ?>
                        <tr class="hover:bg-slate-50/70 transition-colors">
                            <td class="px-5 py-3.5 font-black text-slate-500 whitespace-nowrap">#<?= (int) $row['QueueID'] ?></td>
                            <td class="px-5 py-3.5">
                                <p class="font-bold text-slate-900"><?= htmlspecialchars($row['RecipientName'] ?: 'Recipient') ?></p>
                                <p class="text-xs text-slate-500 font-medium"><?= htmlspecialchars($row['RecipientEmail']) ?></p>
                            </td>
                            <td class="px-5 py-3.5 max-w-md">
                                <div class="flex items-center gap-2">
                                    <span class="px-2 py-0.5 rounded-md text-[9px] font-black uppercase tracking-wider <?= $row['JobType'] === 'award_notice' ? 'bg-purple-50 text-purple-700 border border-purple-200' : 'bg-slate-100 text-slate-600' ?>">
                                        <?= $row['JobType'] === 'award_notice' ? 'Approval PDF' : 'Email' ?>
                                    </span>
                                    <p class="font-bold text-slate-800 truncate" title="<?= htmlspecialchars($row['Subject']) ?>"><?= htmlspecialchars($row['Subject']) ?></p>
                                </div>
                                <?php if (!empty($row['LastError'])): ?>
                                    <p class="text-[11px] font-bold text-rose-600 mt-1 break-words"><?= htmlspecialchars($row['LastError']) ?></p>
                                <?php endif; ?>
                            </td>
                            <td class="px-5 py-3.5 text-center whitespace-nowrap">
                                <span class="inline-block px-2.5 py-1 rounded-full border text-[10px] font-black uppercase tracking-wider <?= $badge ?>"><?= htmlspecialchars($row['Status']) ?></span>
                                <span class="block text-[10px] font-bold text-slate-400 mt-0.5"><?= (int) $row['Attempts'] ?>/3 tries</span>
                            </td>
                            <td class="px-5 py-3.5 whitespace-nowrap text-xs font-bold text-slate-500">
                                <div>In: <?= date('M j, g:i A', strtotime($row['CreatedAt'])) ?></div>
                                <?php if (!empty($row['SentAt'])): ?>
                                    <div class="text-emerald-600">Sent: <?= date('M j, g:i A', strtotime($row['SentAt'])) ?></div>
                                <?php endif; ?>
                            </td>
                            <td class="px-5 py-3.5 text-right whitespace-nowrap">
                                <?php if (in_array($row['Status'], ['Failed', 'Processing'], true)): ?>
                                    <form method="POST" class="inline m-0">
                                        <input type="hidden" name="csrf_token" value="<?= htmlspecialchars(csrfToken()) ?>">
                                        <input type="hidden" name="queue_action" value="retry_one">
                                        <input type="hidden" name="queue_id" value="<?= (int) $row['QueueID'] ?>">
                                        <button type="submit" class="px-3 py-1.5 rounded-lg bg-amber-50 hover:bg-amber-500 hover:text-white text-amber-700 border border-amber-200 text-[11px] font-black uppercase tracking-wider transition-all">↺ Retry</button>
                                    </form>
                                <?php else: ?>
                                    <span class="text-xs text-slate-300 font-bold">—</span>
                                <?php endif; ?>
                            </td>
                        </tr>
                    <?php endforeach; endif; ?>
                </tbody>
            </table>
        </div>

        <div class="p-6 border-t border-slate-100 flex flex-col items-center justify-center gap-2">
            <?php if ($total_pages > 1): ?>
                <div class="flex flex-wrap justify-center gap-2">
                    <a href="<?= $page > 1 ? htmlspecialchars($mq_url(['page' => $page - 1])) : '#' ?>" class="w-10 h-10 rounded-xl font-black text-sm flex items-center justify-center <?= $page <= 1 ? 'bg-slate-100 text-slate-400 pointer-events-none' : 'bg-white border border-slate-200 text-slate-700 hover:bg-slate-100' ?>">&larr;</a>
                    <?php for ($i = 1; $i <= $total_pages; $i++): ?>
                        <?php if ($i === 1 || $i === $total_pages || abs($i - $page) <= 1): ?>
                            <a href="<?= htmlspecialchars($mq_url(['page' => $i])) ?>" class="w-10 h-10 rounded-xl font-black text-sm flex items-center justify-center <?= $i === $page ? 'bg-slate-900 text-white shadow-md' : 'bg-white border border-slate-200 text-slate-700 hover:bg-slate-100' ?>"><?= $i ?></a>
                        <?php elseif (abs($i - $page) === 2): ?>
                            <span class="w-7 h-10 flex items-center justify-center text-slate-400 font-bold">…</span>
                        <?php endif; ?>
                    <?php endfor; ?>
                    <a href="<?= $page < $total_pages ? htmlspecialchars($mq_url(['page' => $page + 1])) : '#' ?>" class="w-10 h-10 rounded-xl font-black text-sm flex items-center justify-center <?= $page >= $total_pages ? 'bg-slate-100 text-slate-400 pointer-events-none' : 'bg-white border border-slate-200 text-slate-700 hover:bg-slate-100' ?>">&rarr;</a>
                </div>
            <?php endif; ?>
            <p class="text-[11px] font-black text-slate-400 uppercase tracking-widest">
                Showing <?= $showing_start ?>–<?= $showing_end ?> of <?= number_format($total_rows) ?> email record<?= $total_rows === 1 ? '' : 's' ?>
            </p>
        </div>
    </div>
</main>

<?php include '../includes/footer.php'; ?>
