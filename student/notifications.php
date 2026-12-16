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

$user_id = (int) $_SESSION['user_id'];

// Read GET filter & pagination params
$search_q   = trim((string) ($_GET['q'] ?? ''));
$type_filter = strtolower(trim((string) ($_GET['type'] ?? '')));
$allowed_types = ['', 'success', 'warning', 'danger', 'info'];
if (!in_array($type_filter, $allowed_types, true)) {
    $type_filter = '';
}

$per_raw = strtolower(trim((string) ($_GET['per'] ?? '10')));
$allowed_per = ['5', '10', '20', 'all'];
if (!in_array($per_raw, $allowed_per, true)) {
    $per_raw = '10';
}
$per_page = ($per_raw === 'all') ? 0 : (int) $per_raw;
$page = max(1, (int) ($_GET['page'] ?? 1));

// Helper to rebuild query string preserving active filters
function notifBuildUrl(array $overrides = []): string {
    global $search_q, $type_filter, $per_raw, $page;
    $params = [
        'q'    => $search_q,
        'type' => $type_filter,
        'per'  => $per_raw,
        'page' => $page,
    ];
    foreach ($overrides as $k => $v) {
        $params[$k] = $v;
    }
    $clean = [];
    if ($params['q'] !== '') {
        $clean['q'] = $params['q'];
    }
    if ($params['type'] !== '') {
        $clean['type'] = $params['type'];
    }
    if ($params['per'] !== '10') {
        $clean['per'] = $params['per'];
    }
    if ((int) $params['page'] > 1) {
        $clean['page'] = (int) $params['page'];
    }
    return 'notifications.php' . ($clean ? '?' . http_build_query($clean) : '');
}

// Handle POST actions BEFORE outputting HTML
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $action = $_POST['action'] ?? '';
    $redirect_params = [];
    if (!empty($_POST['return_q'])) {
        $redirect_params['q'] = trim((string) $_POST['return_q']);
    }
    if (!empty($_POST['return_type']) && in_array($_POST['return_type'], $allowed_types, true)) {
        $redirect_params['type'] = $_POST['return_type'];
    }
    if (!empty($_POST['return_per']) && in_array($_POST['return_per'], $allowed_per, true) && $_POST['return_per'] !== '10') {
        $redirect_params['per'] = $_POST['return_per'];
    }
    $redirect_url = 'notifications.php' . ($redirect_params ? '?' . http_build_query($redirect_params) : '');

    try {
        if ($action === 'clear_read') {
            $del = $pdo->prepare("DELETE FROM notifications WHERE UserID = :uid AND IsRead = 1");
            $del->execute(['uid' => $user_id]);
            $count = $del->rowCount();
            $_SESSION['success'] = $count > 0
                ? "Cleared {$count} read notification" . ($count === 1 ? '' : 's') . "."
                : "No read notifications to clear.";
        } elseif ($action === 'mark_all_read') {
            $upd = $pdo->prepare("UPDATE notifications SET IsRead = 1 WHERE UserID = :uid AND IsRead = 0");
            $upd->execute(['uid' => $user_id]);
            $count = $upd->rowCount();
            $_SESSION['success'] = $count > 0
                ? "Marked {$count} notification" . ($count === 1 ? '' : 's') . " as read."
                : "All notifications are already read.";
        } elseif ($action === 'delete_one') {
            $nid = (int) ($_POST['notification_id'] ?? 0);
            if ($nid > 0) {
                $del = $pdo->prepare("DELETE FROM notifications WHERE NotificationID = :nid AND UserID = :uid");
                $del->execute(['nid' => $nid, 'uid' => $user_id]);
                if ($del->rowCount() > 0) {
                    $_SESSION['success'] = "Notification dismissed.";
                }
            }
        }
    } catch (PDOException $e) {
        $_SESSION['error'] = "Unable to update notifications right now. Please try again.";
    }

    header("Location: " . $redirect_url);
    exit();
}

// Fetch counts and paginated notifications
$counts = [
    'all'     => 0,
    'success' => 0,
    'warning' => 0,
    'danger'  => 0,
    'info'    => 0,
];
$read_total = 0;
$unread_remaining = 0;
$total_filtered = 0;
$total_pages = 1;
$offset = 0;
$notifications = [];

try {
    // Tone & read/unread summary counts for this student
    $summary_stmt = $pdo->prepare("
        SELECT
            LOWER(COALESCE(Type, 'info')) AS tone,
            COUNT(*) AS cnt,
            SUM(CASE WHEN IsRead = 1 THEN 1 ELSE 0 END) AS read_cnt
        FROM notifications
        WHERE UserID = :uid
        GROUP BY LOWER(COALESCE(Type, 'info'))
    ");
    $summary_stmt->execute(['uid' => $user_id]);
    foreach ($summary_stmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
        $tone = $row['tone'];
        $cnt  = (int) $row['cnt'];
        $counts['all'] += $cnt;
        $read_total += (int) $row['read_cnt'];
        if (isset($counts[$tone])) {
            $counts[$tone] += $cnt;
        } else {
            $counts['info'] += $cnt;
        }
    }

    // Build filtered WHERE clause
    $where = ["UserID = :uid"];
    $params = ['uid' => $user_id];

    if ($type_filter !== '') {
        if ($type_filter === 'info') {
            $where[] = "(Type = 'info' OR Type IS NULL OR Type NOT IN ('success', 'warning', 'danger'))";
        } else {
            $where[] = "Type = :type";
            $params['type'] = $type_filter;
        }
    }

    if ($search_q !== '') {
        $where[] = "(Title LIKE :q OR Message LIKE :q)";
        $params['q'] = '%' . $search_q . '%';
    }

    $where_sql = implode(' AND ', $where);

    $count_stmt = $pdo->prepare("SELECT COUNT(*) FROM notifications WHERE {$where_sql}");
    $count_stmt->execute($params);
    $total_filtered = (int) $count_stmt->fetchColumn();

    if ($per_page > 0) {
        $total_pages = max(1, (int) ceil($total_filtered / $per_page));
        if ($page > $total_pages) {
            $page = $total_pages;
        }
        $offset = ($page - 1) * $per_page;
        $limit_sql = " LIMIT {$per_page} OFFSET {$offset}";
    } else {
        $page = 1;
        $total_pages = 1;
        $offset = 0;
        $limit_sql = "";
    }

    $list_stmt = $pdo->prepare("SELECT * FROM notifications WHERE {$where_sql} ORDER BY CreatedAt DESC, NotificationID DESC{$limit_sql}");
    $list_stmt->execute($params);
    $notifications = $list_stmt->fetchAll(PDO::FETCH_ASSOC);

    // Mark currently displayed unread notifications as read (preserving original IsRead in $notifications so "New" badge renders on first view)
    $displayed_unread_ids = [];
    foreach ($notifications as $n) {
        if ((int) $n['IsRead'] === 0) {
            $displayed_unread_ids[] = (int) $n['NotificationID'];
        }
    }
    if (!empty($displayed_unread_ids)) {
        $placeholders = implode(',', array_fill(0, count($displayed_unread_ids), '?'));
        $mark_stmt = $pdo->prepare("UPDATE notifications SET IsRead = 1 WHERE UserID = ? AND NotificationID IN ({$placeholders})");
        $mark_stmt->execute(array_merge([$user_id], $displayed_unread_ids));
        $read_total += count($displayed_unread_ids);
    }

    // Check if any unread notifications remain on other pages/filters
    $rem_stmt = $pdo->prepare("SELECT COUNT(*) FROM notifications WHERE UserID = :uid AND IsRead = 0");
    $rem_stmt->execute(['uid' => $user_id]);
    $unread_remaining = (int) $rem_stmt->fetchColumn();
} catch (PDOException $e) {
    $notifications = [];
}

include '../includes/header.php';
include '../includes/student_sidebar.php';

// Helper function to pick colors and icons based on the notification type
function getNotificationStyle(string $type): array {
    return match (strtolower($type)) {
        'success' => [
            'bg'     => 'bg-green-50',
            'text'   => 'text-green-700',
            'badge'  => 'bg-green-100 text-green-700',
            'border' => 'hover:border-green-500',
            'label'  => 'Good News',
            'icon'   => '🎉',
        ],
        'warning' => [
            'bg'     => 'bg-amber-50',
            'text'   => 'text-amber-700',
            'badge'  => 'bg-amber-100 text-amber-700',
            'border' => 'hover:border-amber-500',
            'label'  => 'Reminder',
            'icon'   => '⚠️',
        ],
        'danger'  => [
            'bg'     => 'bg-red-50',
            'text'   => 'text-red-700',
            'badge'  => 'bg-red-100 text-red-700',
            'border' => 'hover:border-red-500',
            'label'  => 'Alert',
            'icon'   => '🛑',
        ],
        default   => [
            'bg'     => 'bg-blue-50',
            'text'   => 'text-blue-700',
            'badge'  => 'bg-blue-100 text-blue-700',
            'border' => 'hover:border-blue-500',
            'label'  => 'Update',
            'icon'   => '🔔',
        ],
    };
}

// Helper function to format relative time without PHP 8.2+ dynamic property deprecation
function time_elapsed_string(string $datetime, bool $full = false): string {
    try {
        $now = new DateTime();
        $ago = new DateTime($datetime);
        $diff = $now->diff($ago);
        $weeks = (int) floor($diff->d / 7);
        $days  = $diff->d - ($weeks * 7);

        $units = [
            'year'   => $diff->y,
            'month'  => $diff->m,
            'week'   => $weeks,
            'day'    => $days,
            'hour'   => $diff->h,
            'minute' => $diff->i,
            'second' => $diff->s,
        ];
        $parts = [];
        foreach ($units as $label => $val) {
            if ($val > 0) {
                $parts[] = $val . ' ' . $label . ($val > 1 ? 's' : '');
            }
        }
        if (!$full) {
            $parts = array_slice($parts, 0, 1);
        }
        return $parts ? implode(', ', $parts) . ' ago' : 'Just now';
    } catch (Exception $e) {
        return $datetime;
    }
}

$showing_from = $total_filtered > 0 ? $offset + 1 : 0;
$showing_to   = $total_filtered > 0 ? ($per_page > 0 ? min($offset + $per_page, $total_filtered) : $total_filtered) : 0;
$has_filters  = ($search_q !== '' || $type_filter !== '');

$tone_chips = [
    ''        => ['label' => 'All',        'icon' => '📬', 'count' => $counts['all']],
    'success' => ['label' => 'Good News',  'icon' => '🎉', 'count' => $counts['success']],
    'warning' => ['label' => 'Reminders',  'icon' => '⚠️', 'count' => $counts['warning']],
    'danger'  => ['label' => 'Alerts',     'icon' => '🛑', 'count' => $counts['danger']],
    'info'    => ['label' => 'Updates',    'icon' => '🔔', 'count' => $counts['info']],
];
?>

<main class="flex-1 p-4 sm:p-6 lg:p-10 lg:ml-72 bg-slate-50/50 min-h-screen transition-all duration-300">
    <div class="max-w-5xl">
        <header class="mb-6 lg:mb-8 flex flex-col sm:flex-row sm:items-end justify-between gap-4">
            <div>
                <h2 class="text-2xl sm:text-3xl lg:text-4xl font-black text-slate-900 tracking-tight mb-1">Notifications</h2>
                <p class="text-slate-500 text-sm lg:text-base font-medium">Search, filter, and manage live updates regarding your scholarship applications.</p>
            </div>

            <div class="flex flex-wrap items-center gap-2">
                <?php if ($unread_remaining > 0): ?>
                    <form method="POST" action="notifications.php" class="inline">
                        <input type="hidden" name="csrf_token" value="<?= htmlspecialchars(csrfToken(), ENT_QUOTES, 'UTF-8') ?>">
                        <input type="hidden" name="action" value="mark_all_read">
                        <input type="hidden" name="return_q" value="<?= htmlspecialchars($search_q, ENT_QUOTES, 'UTF-8') ?>">
                        <input type="hidden" name="return_type" value="<?= htmlspecialchars($type_filter, ENT_QUOTES, 'UTF-8') ?>">
                        <input type="hidden" name="return_per" value="<?= htmlspecialchars($per_raw, ENT_QUOTES, 'UTF-8') ?>">
                        <button type="submit" class="px-4 py-2.5 rounded-xl bg-blue-600 hover:bg-blue-700 text-white text-xs font-bold shadow-sm transition-colors">
                            ✓ Mark All Read (<?= $unread_remaining ?>)
                        </button>
                    </form>
                <?php endif; ?>

                <?php if ($read_total > 0): ?>
                    <form method="POST" action="notifications.php" class="inline" onsubmit="return confirm('Clear all <?= (int) $read_total ?> read notification(s)? This cannot be undone.');">
                        <input type="hidden" name="csrf_token" value="<?= htmlspecialchars(csrfToken(), ENT_QUOTES, 'UTF-8') ?>">
                        <input type="hidden" name="action" value="clear_read">
                        <input type="hidden" name="return_q" value="<?= htmlspecialchars($search_q, ENT_QUOTES, 'UTF-8') ?>">
                        <input type="hidden" name="return_type" value="<?= htmlspecialchars($type_filter, ENT_QUOTES, 'UTF-8') ?>">
                        <input type="hidden" name="return_per" value="<?= htmlspecialchars($per_raw, ENT_QUOTES, 'UTF-8') ?>">
                        <button type="submit" class="px-4 py-2.5 rounded-xl bg-white hover:bg-red-50 text-slate-700 hover:text-red-700 border border-slate-200 hover:border-red-200 text-xs font-bold shadow-sm transition-colors">
                            🧹 Clear Read (<?= $read_total ?>)
                        </button>
                    </form>
                <?php endif; ?>
            </div>
        </header>

        <?php if (!empty($_SESSION['success'])): ?>
            <div class="mb-5 p-4 rounded-2xl bg-green-50 border border-green-200 text-green-800 text-sm font-semibold flex items-center justify-between gap-3">
                <span>✅ <?= flashHtml($_SESSION['success']) ?></span>
            </div>
            <?php unset($_SESSION['success']); ?>
        <?php endif; ?>

        <?php if (!empty($_SESSION['error'])): ?>
            <div class="mb-5 p-4 rounded-2xl bg-red-50 border border-red-200 text-red-800 text-sm font-semibold flex items-center justify-between gap-3">
                <span>⚠️ <?= flashHtml($_SESSION['error']) ?></span>
            </div>
            <?php unset($_SESSION['error']); ?>
        <?php endif; ?>

        <!-- Tone Filter Chips -->
        <div class="flex flex-wrap items-center gap-2 mb-4">
            <?php foreach ($tone_chips as $tone_key => $chip):
                $active = ($type_filter === $tone_key);
                $chip_url = notifBuildUrl(['type' => $tone_key, 'page' => 1]);
            ?>
                <a href="<?= htmlspecialchars($chip_url, ENT_QUOTES, 'UTF-8') ?>"
                   class="inline-flex items-center gap-2 px-3.5 py-2 rounded-xl text-xs font-bold border transition-all <?= $active ? 'bg-slate-900 text-white border-slate-900 shadow-sm' : 'bg-white text-slate-600 border-slate-200 hover:border-slate-300 hover:bg-slate-50' ?>">
                    <span><?= $chip['icon'] ?></span>
                    <span><?= htmlspecialchars($chip['label'], ENT_QUOTES, 'UTF-8') ?></span>
                    <span class="px-1.5 py-0.5 rounded-md text-[10px] font-black <?= $active ? 'bg-white/20 text-white' : 'bg-slate-100 text-slate-600' ?>">
                        <?= (int) $chip['count'] ?>
                    </span>
                </a>
            <?php endforeach; ?>
        </div>

        <!-- Search & Per-Page Toolbar -->
        <form method="GET" action="notifications.php" class="bg-white p-3.5 sm:p-4 rounded-2xl border border-slate-200 shadow-sm mb-6 flex flex-col sm:flex-row items-stretch sm:items-center gap-3">
            <?php if ($type_filter !== ''): ?>
                <input type="hidden" name="type" value="<?= htmlspecialchars($type_filter, ENT_QUOTES, 'UTF-8') ?>">
            <?php endif; ?>
            <div class="relative flex-1">
                <span class="absolute left-3.5 top-1/2 -translate-y-1/2 text-slate-400 text-sm">🔍</span>
                <input type="text"
                       name="q"
                       value="<?= htmlspecialchars($search_q, ENT_QUOTES, 'UTF-8') ?>"
                       placeholder="Search notification title or message..."
                       class="w-full pl-10 pr-4 py-2.5 rounded-xl border border-slate-200 bg-slate-50 focus:bg-white text-sm text-slate-800 placeholder-slate-400 focus:outline-none focus:ring-2 focus:ring-green-600/20 focus:border-green-600 transition-colors">
            </div>

            <div class="flex flex-wrap items-center gap-2">
                <label for="notifPerSelect" class="text-xs font-bold text-slate-500 whitespace-nowrap">Show:</label>
                <select id="notifPerSelect"
                        name="per"
                        onchange="this.form.submit()"
                        class="px-3 py-2.5 rounded-xl border border-slate-200 bg-slate-50 text-xs font-bold text-slate-700 focus:outline-none focus:ring-2 focus:ring-green-600/20 focus:border-green-600">
                    <option value="5" <?= $per_raw === '5' ? 'selected' : '' ?>>5</option>
                    <option value="10" <?= $per_raw === '10' ? 'selected' : '' ?>>10</option>
                    <option value="20" <?= $per_raw === '20' ? 'selected' : '' ?>>20</option>
                    <option value="all" <?= $per_raw === 'all' ? 'selected' : '' ?>>All</option>
                </select>

                <button type="submit" class="px-4 py-2.5 rounded-xl bg-green-700 hover:bg-green-800 text-white text-xs font-bold transition-colors">
                    Search
                </button>

                <?php if ($has_filters): ?>
                    <a href="<?= htmlspecialchars(notifBuildUrl(['q' => '', 'type' => '', 'page' => 1]), ENT_QUOTES, 'UTF-8') ?>"
                       class="px-3.5 py-2.5 rounded-xl bg-slate-100 hover:bg-slate-200 text-slate-700 text-xs font-bold transition-colors">
                        Reset
                    </a>
                <?php endif; ?>
            </div>
        </form>

        <!-- Notification List -->
        <div class="space-y-3.5 sm:space-y-4">
            <?php foreach ($notifications as $notif):
                $style = getNotificationStyle((string) ($notif['Type'] ?? 'info'));
                $is_unread = ((int) $notif['IsRead'] === 0);
                $full_time = !empty($notif['CreatedAt']) ? date('M j, Y · g:i A', strtotime($notif['CreatedAt'])) : '';
            ?>
                <div class="bg-white p-4 sm:p-5 lg:p-6 rounded-2xl shadow-sm border <?= $is_unread ? 'border-blue-400 bg-blue-50/20' : 'border-slate-200' ?> flex items-start gap-3.5 sm:gap-4 <?= $style['border'] ?> transition-colors group relative">
                    <?php if ($is_unread): ?>
                        <div class="absolute -top-1 -right-1 w-3 h-3 bg-blue-500 rounded-full animate-ping"></div>
                        <div class="absolute -top-1 -right-1 w-3 h-3 bg-blue-500 rounded-full"></div>
                    <?php endif; ?>

                    <div class="w-10 h-10 sm:w-12 sm:h-12 <?= $style['bg'] ?> <?= $style['text'] ?> rounded-full flex items-center justify-center text-lg sm:text-xl shrink-0">
                        <?= $style['icon'] ?>
                    </div>

                    <div class="flex-1 min-w-0">
                        <div class="flex flex-wrap items-center justify-between gap-2 mb-1.5">
                            <div class="flex flex-wrap items-center gap-2 min-w-0">
                                <h4 class="font-black text-slate-900 text-sm lg:text-base break-words"><?= htmlspecialchars($notif['Title'], ENT_QUOTES, 'UTF-8') ?></h4>
                                <span class="px-2 py-0.5 rounded-md text-[10px] font-bold uppercase tracking-wider <?= $style['badge'] ?>">
                                    <?= htmlspecialchars($style['label'], ENT_QUOTES, 'UTF-8') ?>
                                </span>
                                <?php if ($is_unread): ?>
                                    <span class="px-2 py-0.5 rounded-md text-[10px] font-black uppercase tracking-wider bg-blue-600 text-white">New</span>
                                <?php endif; ?>
                            </div>

                            <div class="flex items-center gap-2 shrink-0">
                                <span title="<?= htmlspecialchars($full_time, ENT_QUOTES, 'UTF-8') ?>" class="text-[10px] font-bold text-slate-400 uppercase tracking-widest whitespace-nowrap">
                                    <?= htmlspecialchars(time_elapsed_string((string) $notif['CreatedAt']), ENT_QUOTES, 'UTF-8') ?>
                                </span>
                                <form method="POST" action="notifications.php" class="inline">
                                    <input type="hidden" name="csrf_token" value="<?= htmlspecialchars(csrfToken(), ENT_QUOTES, 'UTF-8') ?>">
                                    <input type="hidden" name="action" value="delete_one">
                                    <input type="hidden" name="notification_id" value="<?= (int) $notif['NotificationID'] ?>">
                                    <input type="hidden" name="return_q" value="<?= htmlspecialchars($search_q, ENT_QUOTES, 'UTF-8') ?>">
                                    <input type="hidden" name="return_type" value="<?= htmlspecialchars($type_filter, ENT_QUOTES, 'UTF-8') ?>">
                                    <input type="hidden" name="return_per" value="<?= htmlspecialchars($per_raw, ENT_QUOTES, 'UTF-8') ?>">
                                    <button type="submit"
                                            title="Dismiss notification"
                                            aria-label="Dismiss notification"
                                            class="w-7 h-7 rounded-lg text-slate-400 hover:text-red-600 hover:bg-red-50 flex items-center justify-center text-sm font-bold transition-colors">
                                        ×
                                    </button>
                                </form>
                            </div>
                        </div>

                        <p class="text-xs sm:text-sm text-slate-600 font-medium leading-relaxed break-words">
                            <?= nl2br(htmlspecialchars($notif['Message'], ENT_QUOTES, 'UTF-8')) ?>
                        </p>
                    </div>
                </div>
            <?php endforeach; ?>

            <?php if (empty($notifications)): ?>
                <div class="text-center p-10 sm:p-12 bg-white rounded-3xl border border-slate-200">
                    <div class="text-4xl mb-3 opacity-60">📭</div>
                    <h3 class="text-lg font-black text-slate-900 mb-1">
                        <?= $has_filters ? 'No Matching Notifications' : 'No Notifications Yet' ?>
                    </h3>
                    <p class="text-slate-500 font-medium text-sm mb-4">
                        <?= $has_filters
                            ? 'Try adjusting your keyword search or selecting another notification category.'
                            : "We'll alert you here when there are updates to your scholarship applications." ?>
                    </p>
                    <?php if ($has_filters): ?>
                        <a href="notifications.php" class="inline-flex items-center px-4 py-2 rounded-xl bg-slate-900 text-white text-xs font-bold hover:bg-slate-800 transition-colors">
                            View All Notifications
                        </a>
                    <?php endif; ?>
                </div>
            <?php endif; ?>
        </div>

        <!-- Centered Pagination Footer -->
        <?php if ($total_filtered > 0): ?>
            <div class="mt-6 bg-white p-4 rounded-2xl border border-slate-200 shadow-sm flex flex-col items-center justify-center gap-3">
                <p class="text-xs font-semibold text-slate-500 text-center">
                    Showing <span class="font-black text-slate-800"><?= $showing_from ?>–<?= $showing_to ?></span> of
                    <span class="font-black text-slate-800"><?= $total_filtered ?></span> notification<?= $total_filtered === 1 ? '' : 's' ?>
                </p>

                <?php if ($total_pages > 1): ?>
                    <nav class="flex flex-wrap items-center justify-center gap-1.5" aria-label="Notifications pagination">
                        <?php if ($page > 1): ?>
                            <a href="<?= htmlspecialchars(notifBuildUrl(['page' => $page - 1]), ENT_QUOTES, 'UTF-8') ?>"
                               class="px-3 py-1.5 rounded-xl border border-slate-200 bg-white hover:bg-slate-50 text-xs font-bold text-slate-700 transition-colors">
                                ← Prev
                            </a>
                        <?php else: ?>
                            <span class="px-3 py-1.5 rounded-xl border border-slate-100 bg-slate-50 text-xs font-bold text-slate-300 cursor-not-allowed">
                                ← Prev
                            </span>
                        <?php endif; ?>

                        <?php
                        $window_start = max(1, $page - 2);
                        $window_end   = min($total_pages, $page + 2);
                        if ($window_start > 1): ?>
                            <a href="<?= htmlspecialchars(notifBuildUrl(['page' => 1]), ENT_QUOTES, 'UTF-8') ?>"
                               class="w-8 h-8 rounded-xl border border-slate-200 bg-white hover:bg-slate-50 text-xs font-bold text-slate-700 flex items-center justify-center transition-colors">1</a>
                            <?php if ($window_start > 2): ?>
                                <span class="px-1 text-xs font-bold text-slate-400">…</span>
                            <?php endif; ?>
                        <?php endif; ?>

                        <?php for ($p = $window_start; $p <= $window_end; $p++): ?>
                            <a href="<?= htmlspecialchars(notifBuildUrl(['page' => $p]), ENT_QUOTES, 'UTF-8') ?>"
                               class="w-8 h-8 rounded-xl text-xs font-bold flex items-center justify-center transition-colors <?= $p === $page ? 'bg-green-700 text-white shadow-sm' : 'border border-slate-200 bg-white hover:bg-slate-50 text-slate-700' ?>">
                                <?= $p ?>
                            </a>
                        <?php endfor; ?>

                        <?php if ($window_end < $total_pages): ?>
                            <?php if ($window_end < $total_pages - 1): ?>
                                <span class="px-1 text-xs font-bold text-slate-400">…</span>
                            <?php endif; ?>
                            <a href="<?= htmlspecialchars(notifBuildUrl(['page' => $total_pages]), ENT_QUOTES, 'UTF-8') ?>"
                               class="w-8 h-8 rounded-xl border border-slate-200 bg-white hover:bg-slate-50 text-xs font-bold text-slate-700 flex items-center justify-center transition-colors"><?= $total_pages ?></a>
                        <?php endif; ?>

                        <?php if ($page < $total_pages): ?>
                            <a href="<?= htmlspecialchars(notifBuildUrl(['page' => $page + 1]), ENT_QUOTES, 'UTF-8') ?>"
                               class="px-3 py-1.5 rounded-xl border border-slate-200 bg-white hover:bg-slate-50 text-xs font-bold text-slate-700 transition-colors">
                                Next →
                            </a>
                        <?php else: ?>
                            <span class="px-3 py-1.5 rounded-xl border border-slate-100 bg-slate-50 text-xs font-bold text-slate-300 cursor-not-allowed">
                                Next →
                            </span>
                        <?php endif; ?>
                    </nav>
                <?php endif; ?>
            </div>
        <?php endif; ?>
    </div>
</main>
<?php include '../includes/footer.php'; ?>
