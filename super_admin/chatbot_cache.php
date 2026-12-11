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
require_once '../includes/chatbot_cache.php';

$valid_roles = ['Student', 'Guest', 'Internal_Admin', 'External_Admin', 'Super_Admin'];

// =========================================================================
// POST ACTIONS (Add, Edit, Promote to FAQ, Delete, Clear AI Cache / Expired)
// =========================================================================
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $action = (string) ($_POST['action'] ?? '');

    try {
        if ($action === 'save_entry') {
            $cache_id = (int) ($_POST['cache_id'] ?? 0);
            $role_scope = (string) ($_POST['role_scope'] ?? 'Student');
            if (!in_array($role_scope, $valid_roles, true)) {
                $role_scope = 'Student';
            }
            $sample_q = trim((string) ($_POST['sample_question'] ?? ''));
            $reply_text = trim((string) ($_POST['response_text'] ?? ''));
            $source = ($_POST['source'] ?? 'FAQ') === 'AI_Cache' ? 'AI_Cache' : 'FAQ';

            if (mb_strlen($sample_q, 'UTF-8') < 4 || mb_strlen($reply_text, 'UTF-8') < 10) {
                $_SESSION['error'] = 'Please enter a valid question (at least 4 characters) and answer (at least 10 characters).';
            } else {
                $norm = chatbotNormalizeQuestion($sample_q);
                $hash = chatbotQuestionHash($norm);
                $expires_sql = ($source === 'FAQ') ? 'NULL' : 'DATE_ADD(NOW(), INTERVAL 30 DAY)';

                if ($cache_id > 0) {
                    $st = $pdo->prepare("
                        UPDATE chatbot_response_cache
                        SET RoleScope = ?, NormalizedQuestion = ?, QuestionHash = ?, SampleQuestion = ?,
                            ResponseText = ?, Source = ?, ExpiresAt = $expires_sql
                        WHERE CacheID = ?
                    ");
                    $st->execute([$role_scope, $norm, $hash, mb_substr($sample_q, 0, 480, 'UTF-8'), $reply_text, $source, $cache_id]);
                    $_SESSION['success'] = "Updated cached ISKO response #{$cache_id}.";
                } else {
                    $st = $pdo->prepare("
                        INSERT INTO chatbot_response_cache
                            (RoleScope, NormalizedQuestion, QuestionHash, SampleQuestion, ResponseText, Source, HitCount, ExpiresAt)
                        VALUES (?, ?, ?, ?, ?, ?, 0, $expires_sql)
                        ON DUPLICATE KEY UPDATE
                            SampleQuestion = VALUES(SampleQuestion),
                            ResponseText   = VALUES(ResponseText),
                            Source         = VALUES(Source),
                            ExpiresAt      = VALUES(ExpiresAt)
                    ");
                    $st->execute([$role_scope, $norm, $hash, mb_substr($sample_q, 0, 480, 'UTF-8'), $reply_text, $source]);
                    $_SESSION['success'] = 'Saved new ISKO cached response.';
                }
            }
        } elseif ($action === 'promote_faq') {
            $cache_id = (int) ($_POST['cache_id'] ?? 0);
            if ($cache_id > 0) {
                $st = $pdo->prepare("UPDATE chatbot_response_cache SET Source = 'FAQ', ExpiresAt = NULL WHERE CacheID = ?");
                $st->execute([$cache_id]);
                $_SESSION['success'] = "Promoted entry #{$cache_id} to a permanent FAQ (never expires).";
            }
        } elseif ($action === 'delete_entry') {
            $cache_id = (int) ($_POST['cache_id'] ?? 0);
            if ($cache_id > 0) {
                $st = $pdo->prepare("DELETE FROM chatbot_response_cache WHERE CacheID = ?");
                $st->execute([$cache_id]);
                $_SESSION['success'] = "Deleted cache entry #{$cache_id}.";
            }
        } elseif ($action === 'clear_expired') {
            $deleted = $pdo->exec("DELETE FROM chatbot_response_cache WHERE ExpiresAt IS NOT NULL AND ExpiresAt <= NOW()");
            $_SESSION['success'] = "Cleared " . (int) $deleted . " expired AI cache entry(ies).";
        } elseif ($action === 'clear_ai_cache') {
            $deleted = $pdo->exec("DELETE FROM chatbot_response_cache WHERE Source = 'AI_Cache'");
            $_SESSION['success'] = "Cleared " . (int) $deleted . " auto-learned AI cache entry(ies). Permanent FAQs were kept intact.";
        }
    } catch (PDOException $e) {
        $_SESSION['error'] = 'Could not save change: ' . ($e->getCode() === '23000'
            ? 'An identical normalized question already exists for that role.'
            : $e->getMessage());
    }

    header("Location: chatbot_cache.php");
    exit();
}

include '../includes/header.php';
include '../includes/super_sidebar.php';

// =========================================================================
// FILTERS & LIVE CACHE ANALYTICS
// =========================================================================
$filter_role   = (string) ($_GET['role'] ?? '');
$filter_source = (string) ($_GET['source'] ?? '');
$search_q      = trim((string) ($_GET['q'] ?? ''));
$per_raw       = (string) ($_GET['per'] ?? '10');
if (!in_array($per_raw, ['5', '10', '15', '20', 'all'], true)) {
    $per_raw = '10';
}
$page          = max(1, (int) ($_GET['page'] ?? 1));
$total_entries = 0;
$total_pages   = 1;
$offset        = 0;

$summary = [
    'total' => 0,
    'faq_count' => 0,
    'ai_count' => 0,
    'total_hits' => 0,
    'expired_count' => 0,
];
$top_entry = null;
$entries = [];

try {
    $summary = $pdo->query("
        SELECT COUNT(*) AS total,
               SUM(Source = 'FAQ') AS faq_count,
               SUM(Source = 'AI_Cache') AS ai_count,
               COALESCE(SUM(HitCount), 0) AS total_hits,
               SUM(ExpiresAt IS NOT NULL AND ExpiresAt <= NOW()) AS expired_count
        FROM chatbot_response_cache
    ")->fetch(PDO::FETCH_ASSOC) ?: $summary;

    $top_entry = $pdo->query("
        SELECT SampleQuestion, RoleScope, HitCount
        FROM chatbot_response_cache
        ORDER BY HitCount DESC, CacheID ASC
        LIMIT 1
    ")->fetch(PDO::FETCH_ASSOC) ?: null;

    $where = ['1=1'];
    $params = [];
    if ($filter_role !== '' && in_array($filter_role, $valid_roles, true)) {
        $where[] = 'RoleScope = ?';
        $params[] = $filter_role;
    }
    if (in_array($filter_source, ['FAQ', 'AI_Cache'], true)) {
        $where[] = 'Source = ?';
        $params[] = $filter_source;
    }
    if ($search_q !== '') {
        $where[] = '(SampleQuestion LIKE ? OR NormalizedQuestion LIKE ? OR ResponseText LIKE ?)';
        $like = '%' . $search_q . '%';
        $params[] = $like;
        $params[] = $like;
        $params[] = $like;
    }

    $where_sql = implode(' AND ', $where);
    $cnt_st = $pdo->prepare("SELECT COUNT(*) FROM chatbot_response_cache WHERE $where_sql");
    $cnt_st->execute($params);
    $total_entries = (int) $cnt_st->fetchColumn();

    $per_int = $per_raw === 'all' ? max(1, $total_entries) : (int) $per_raw;
    $total_pages = max(1, (int) ceil($total_entries / $per_int));
    if ($page > $total_pages) {
        $page = $total_pages;
    }
    $offset = ($page - 1) * $per_int;
    $limit_sql = $per_raw === 'all' ? '' : " LIMIT $per_int OFFSET $offset";

    $st = $pdo->prepare("
        SELECT CacheID, RoleScope, NormalizedQuestion, SampleQuestion, ResponseText,
               Source, HitCount, LastHitAt, CreatedAt, UpdatedAt, ExpiresAt
        FROM chatbot_response_cache
        WHERE $where_sql
        ORDER BY HitCount DESC, (Source = 'AI_Cache') DESC, UpdatedAt DESC
        $limit_sql
    ");
    $st->execute($params);
    $entries = $st->fetchAll(PDO::FETCH_ASSOC);
} catch (PDOException $e) {
    $_SESSION['error'] = 'Could not load chatbot cache table. Run php tools/migrate.php first.';
}

$cache_page_url = function (array $overrides) use ($search_q, $filter_role, $filter_source, $per_raw, $page): string {
    $q = array_merge([
        'q'      => $search_q,
        'role'   => $filter_role,
        'source' => $filter_source,
        'per'    => $per_raw,
        'page'   => $page,
    ], $overrides);
    $q = array_filter($q, fn($v) => $v !== '' && $v !== null);
    return '?' . http_build_query($q);
};
$showing_start = $total_entries > 0 ? ($offset + 1) : 0;
$showing_end   = $total_entries > 0 ? min($offset + count($entries), $total_entries) : 0;

$role_badge = [
    'Student'        => 'bg-emerald-50 text-emerald-700 border-emerald-200',
    'Guest'          => 'bg-slate-100 text-slate-700 border-slate-200',
    'Internal_Admin' => 'bg-blue-50 text-blue-700 border-blue-200',
    'External_Admin' => 'bg-orange-50 text-orange-700 border-orange-200',
    'Super_Admin'    => 'bg-purple-50 text-purple-700 border-purple-200',
];
?>

<main class="flex-1 p-5 lg:p-10 lg:ml-72 bg-slate-50/50 min-h-screen transition-all duration-300">
    <header class="mb-8 flex flex-col lg:flex-row lg:items-center justify-between gap-4">
        <div>
            <h2 class="text-3xl lg:text-4xl font-black text-slate-900 tracking-tight">ISKO AI Cache &amp; Knowledge Base</h2>
            <p class="text-slate-500 font-medium mt-1">Manage zero-API cached answers, promote popular student questions to permanent FAQs, and monitor Gemini API budget savings.</p>
        </div>
        <div class="flex flex-wrap items-center gap-2.5 shrink-0 lg:pr-12">
            <button type="button" onclick="openCacheModal()" class="bg-emerald-600 hover:bg-emerald-700 text-white px-5 py-3 rounded-xl font-black text-xs uppercase tracking-widest shadow-md active:scale-95 transition-all">
                + Add FAQ / Answer
            </button>
            <form method="POST" class="m-0" onsubmit="return confirm('Clear expired auto-learned cache entries?');">
                <input type="hidden" name="csrf_token" value="<?= htmlspecialchars(csrfToken()) ?>">
                <input type="hidden" name="action" value="clear_expired">
                <button type="submit" class="bg-white hover:bg-slate-100 text-slate-700 border border-slate-200 px-4 py-3 rounded-xl font-black text-xs uppercase tracking-widest shadow-sm transition-all">
                    Purge Expired (<?= (int) ($summary['expired_count'] ?? 0) ?>)
                </button>
            </form>
            <form method="POST" class="m-0" onsubmit="return confirm('Clear ALL auto-learned AI cache entries? Permanent FAQs will NOT be deleted.');">
                <input type="hidden" name="csrf_token" value="<?= htmlspecialchars(csrfToken()) ?>">
                <input type="hidden" name="action" value="clear_ai_cache">
                <button type="submit" class="bg-rose-50 hover:bg-rose-600 text-rose-700 hover:text-white border border-rose-200 px-4 py-3 rounded-xl font-black text-xs uppercase tracking-widest transition-all">
                    Clear AI Cache
                </button>
            </form>
        </div>
    </header>

    <?php if (isset($_SESSION['success'])): ?>
        <div class="bg-green-50 border border-green-200 text-green-700 p-4 rounded-xl mb-6 text-sm font-bold flex items-center gap-3">
            ✅ <?= flashHtml($_SESSION['success']); unset($_SESSION['success']); ?>
        </div>
    <?php endif; ?>
    <?php if (isset($_SESSION['error'])): ?>
        <div class="bg-red-50 border border-red-200 text-red-700 p-4 rounded-xl mb-6 text-sm font-bold flex items-center gap-3">
            ⚠️ <?= flashHtml($_SESSION['error']); unset($_SESSION['error']); ?>
        </div>
    <?php endif; ?>

    <!-- KPI CARDS -->
    <div class="grid grid-cols-1 sm:grid-cols-2 xl:grid-cols-4 gap-5 mb-8">
        <div class="bg-white p-6 rounded-[1.5rem] border border-slate-200 shadow-sm">
            <p class="text-[11px] font-black text-slate-500 uppercase tracking-widest">API Calls Saved (Hits)</p>
            <p class="text-4xl font-black text-emerald-600 mt-2"><?= number_format((int) ($summary['total_hits'] ?? 0)) ?></p>
            <p class="text-xs text-slate-500 font-medium mt-1">Served directly from MariaDB (0 Gemini credits)</p>
        </div>
        <div class="bg-white p-6 rounded-[1.5rem] border border-slate-200 shadow-sm">
            <p class="text-[11px] font-black text-slate-500 uppercase tracking-widest">Permanent FAQs</p>
            <p class="text-4xl font-black text-blue-600 mt-2"><?= number_format((int) ($summary['faq_count'] ?? 0)) ?></p>
            <p class="text-xs text-slate-500 font-medium mt-1">Verified answers across all 5 user roles</p>
        </div>
        <div class="bg-white p-6 rounded-[1.5rem] border border-slate-200 shadow-sm">
            <p class="text-[11px] font-black text-slate-500 uppercase tracking-widest">Auto-Learned AI Cache</p>
            <p class="text-4xl font-black text-purple-600 mt-2"><?= number_format((int) ($summary['ai_count'] ?? 0)) ?></p>
            <p class="text-xs text-slate-500 font-medium mt-1">Non-personal Gemini answers stored for 30 days</p>
        </div>
        <div class="bg-white p-6 rounded-[1.5rem] border border-slate-200 shadow-sm">
            <p class="text-[11px] font-black text-slate-500 uppercase tracking-widest">Most Asked Question</p>
            <?php if ($top_entry && (int) $top_entry['HitCount'] > 0): ?>
                <p class="text-sm font-black text-slate-900 mt-2 line-clamp-2" title="<?= htmlspecialchars($top_entry['SampleQuestion']) ?>"><?= htmlspecialchars($top_entry['SampleQuestion']) ?></p>
                <p class="text-xs text-emerald-600 font-bold mt-1"><?= (int) $top_entry['HitCount'] ?> instant hit(s) • <?= htmlspecialchars($top_entry['RoleScope']) ?></p>
            <?php else: ?>
                <p class="text-sm font-bold text-slate-400 mt-3">No cache hits recorded yet</p>
                <p class="text-xs text-slate-400 mt-1">Hits increment automatically when users chat with ISKO</p>
            <?php endif; ?>
        </div>
    </div>

    <!-- FILTER BAR -->
    <form method="GET" class="bg-white p-5 rounded-2xl border border-slate-200 shadow-sm mb-6 flex flex-col md:flex-row gap-3 items-stretch md:items-center">
        <input type="text" name="q" value="<?= htmlspecialchars($search_q) ?>" placeholder="Search questions or stored answers..." class="flex-1 bg-slate-50 border border-slate-200 rounded-xl px-4 py-2.5 text-sm font-medium text-slate-800 outline-none focus:border-emerald-500">
        <select name="role" class="bg-slate-50 border border-slate-200 rounded-xl px-3.5 py-2.5 text-sm font-bold text-slate-700 outline-none focus:border-emerald-500">
            <option value="">All Roles</option>
            <?php foreach ($valid_roles as $r): ?>
                <option value="<?= htmlspecialchars($r) ?>" <?= $filter_role === $r ? 'selected' : '' ?>><?= htmlspecialchars($r) ?></option>
            <?php endforeach; ?>
        </select>
        <select name="source" class="bg-slate-50 border border-slate-200 rounded-xl px-3.5 py-2.5 text-sm font-bold text-slate-700 outline-none focus:border-emerald-500">
            <option value="">All Sources</option>
            <option value="FAQ" <?= $filter_source === 'FAQ' ? 'selected' : '' ?>>Permanent FAQ</option>
            <option value="AI_Cache" <?= $filter_source === 'AI_Cache' ? 'selected' : '' ?>>Auto-Learned AI Cache</option>
        </select>
        <div class="flex items-center gap-2 bg-slate-50 border border-slate-200 rounded-xl px-3 py-1.5">
            <span class="text-[11px] font-black text-slate-500 uppercase tracking-widest">Show:</span>
            <select name="per" onchange="this.form.submit()" class="bg-transparent text-sm font-bold text-slate-800 outline-none cursor-pointer py-1">
                <option value="5" <?= $per_raw === '5' ? 'selected' : '' ?>>5</option>
                <option value="10" <?= $per_raw === '10' ? 'selected' : '' ?>>10</option>
                <option value="15" <?= $per_raw === '15' ? 'selected' : '' ?>>15</option>
                <option value="20" <?= $per_raw === '20' ? 'selected' : '' ?>>20</option>
                <option value="all" <?= $per_raw === 'all' ? 'selected' : '' ?>>All</option>
            </select>
        </div>
        <button type="submit" class="bg-slate-900 hover:bg-blue-600 text-white px-5 py-2.5 rounded-xl font-black text-xs uppercase tracking-widest transition-all">Filter</button>
        <?php if ($filter_role !== '' || $filter_source !== '' || $search_q !== '' || $per_raw !== '10'): ?>
            <a href="chatbot_cache.php" class="text-center bg-slate-100 hover:bg-slate-200 text-slate-600 px-4 py-2.5 rounded-xl font-black text-xs uppercase tracking-widest transition-all">Reset</a>
        <?php endif; ?>
    </form>

    <!-- ENTRIES LIST -->
    <div class="bg-white rounded-[1.5rem] border border-slate-200 shadow-sm overflow-hidden">
        <div class="px-6 py-4 border-b border-slate-100 flex items-center justify-between bg-slate-50/50">
            <h3 class="font-black text-slate-900 text-sm uppercase tracking-widest">Stored Knowledge Entries (<?= number_format($total_entries) ?>)</h3>
            <span class="text-xs font-bold text-slate-400">Personal student queries are never stored here</span>
        </div>

        <?php if (empty($entries)): ?>
            <div class="p-14 text-center">
                <p class="text-3xl mb-3">🤖</p>
                <p class="font-black text-slate-800">No matching cached entries found</p>
                <p class="text-sm text-slate-500 mt-1">Try adjusting your filters or click "+ Add FAQ / Answer" to create one.</p>
            </div>
        <?php else: ?>
            <div class="divide-y divide-slate-100">
                <?php foreach ($entries as $row):
                    $rb = $role_badge[$row['RoleScope']] ?? 'bg-slate-100 text-slate-700 border-slate-200';
                    $isFaq = ($row['Source'] === 'FAQ');
                    $isExpired = (!$isFaq && !empty($row['ExpiresAt']) && strtotime($row['ExpiresAt']) <= time());
                ?>
                <div class="p-5 lg:p-6 hover:bg-slate-50/60 transition-all flex flex-col lg:flex-row lg:items-start justify-between gap-4">
                    <div class="flex-1 min-w-0">
                        <div class="flex flex-wrap items-center gap-2 mb-2">
                            <span class="<?= $rb ?> border px-2.5 py-0.5 rounded-md text-[10px] font-black uppercase tracking-widest"><?= htmlspecialchars($row['RoleScope']) ?></span>
                            <?php if ($isFaq): ?>
                                <span class="bg-blue-50 text-blue-700 border border-blue-200 px-2.5 py-0.5 rounded-md text-[10px] font-black uppercase tracking-widest">Permanent FAQ</span>
                            <?php else: ?>
                                <span class="bg-purple-50 text-purple-700 border border-purple-200 px-2.5 py-0.5 rounded-md text-[10px] font-black uppercase tracking-widest">AI Cache</span>
                            <?php endif; ?>
                            <?php if ($isExpired): ?>
                                <span class="bg-rose-50 text-rose-700 border border-rose-200 px-2.5 py-0.5 rounded-md text-[10px] font-black uppercase tracking-widest">Expired</span>
                            <?php endif; ?>
                            <span class="bg-emerald-50 text-emerald-700 border border-emerald-200 px-2.5 py-0.5 rounded-md text-[10px] font-black uppercase tracking-widest">⚡ <?= (int) $row['HitCount'] ?> hit<?= (int) $row['HitCount'] === 1 ? '' : 's' ?></span>
                            <?php if (!empty($row['LastHitAt'])): ?>
                                <span class="text-[11px] font-semibold text-slate-400">Last hit: <?= date('M j, Y g:i A', strtotime($row['LastHitAt'])) ?></span>
                            <?php endif; ?>
                            <?php if (!$isFaq && !empty($row['ExpiresAt'])): ?>
                                <span class="text-[11px] font-semibold text-slate-400">Expires: <?= date('M j, Y', strtotime($row['ExpiresAt'])) ?></span>
                            <?php endif; ?>
                        </div>
                        <p class="font-black text-slate-900 text-base leading-snug"><?= htmlspecialchars($row['SampleQuestion']) ?></p>
                        <p class="text-sm text-slate-600 mt-2 whitespace-pre-line leading-relaxed line-clamp-3"><?= htmlspecialchars($row['ResponseText']) ?></p>
                    </div>

                    <div class="flex flex-wrap lg:flex-col items-center lg:items-end gap-2 shrink-0">
                        <button type="button"
                                onclick='editCacheEntry(<?= htmlspecialchars(json_encode([
                                    "id" => (int) $row["CacheID"],
                                    "role" => $row["RoleScope"],
                                    "question" => $row["SampleQuestion"],
                                    "reply" => $row["ResponseText"],
                                    "source" => $row["Source"],
                                ]), ENT_QUOTES) ?>)'
                                class="bg-slate-900 hover:bg-blue-600 text-white px-4 py-2 rounded-xl text-[11px] font-black uppercase tracking-widest transition-all">
                            Edit
                        </button>
                        <?php if (!$isFaq): ?>
                            <form method="POST" class="m-0">
                                <input type="hidden" name="csrf_token" value="<?= htmlspecialchars(csrfToken()) ?>">
                                <input type="hidden" name="action" value="promote_faq">
                                <input type="hidden" name="cache_id" value="<?= (int) $row['CacheID'] ?>">
                                <button type="submit" class="bg-blue-50 hover:bg-blue-600 text-blue-700 hover:text-white border border-blue-200 px-3.5 py-2 rounded-xl text-[11px] font-black uppercase tracking-widest transition-all">
                                    Promote to FAQ
                                </button>
                            </form>
                        <?php endif; ?>
                        <form method="POST" class="m-0" onsubmit="return confirm('Delete this cached answer?');">
                            <input type="hidden" name="csrf_token" value="<?= htmlspecialchars(csrfToken()) ?>">
                            <input type="hidden" name="action" value="delete_entry">
                            <input type="hidden" name="cache_id" value="<?= (int) $row['CacheID'] ?>">
                            <button type="submit" class="bg-rose-50 hover:bg-rose-600 text-rose-700 hover:text-white border border-rose-200 px-3.5 py-2 rounded-xl text-[11px] font-black uppercase tracking-widest transition-all">
                                Delete
                            </button>
                        </form>
                    </div>
                </div>
                <?php endforeach; ?>
            </div>

            <!-- CENTERED PAGINATION BAR -->
            <div class="flex flex-col items-center justify-center gap-2.5 px-6 py-5 border-t border-slate-100 bg-slate-50/40 text-center">
                <?php if ($total_pages > 1): ?>
                    <nav class="flex flex-wrap items-center justify-center gap-1.5" aria-label="Knowledge base pages">
                        <a href="<?= $page > 1 ? htmlspecialchars($cache_page_url(['page' => $page - 1])) : '#' ?>"
                           class="w-9 h-9 rounded-xl font-black text-xs flex items-center justify-center transition-all <?= $page <= 1 ? 'bg-slate-100 text-slate-400 pointer-events-none' : 'bg-white border border-slate-200 text-slate-700 hover:bg-slate-100 shadow-sm' ?>">&larr;</a>
                        <?php for ($i = 1; $i <= $total_pages; $i++):
                            if ($i === 1 || $i === $total_pages || abs($i - $page) <= 1): ?>
                                <a href="<?= htmlspecialchars($cache_page_url(['page' => $i])) ?>"
                                   class="w-9 h-9 rounded-xl font-black text-xs flex items-center justify-center transition-all <?= $i === $page ? 'bg-blue-600 text-white shadow-sm' : 'bg-white border border-slate-200 text-slate-700 hover:bg-slate-100 shadow-sm' ?>"><?= $i ?></a>
                            <?php elseif (abs($i - $page) === 2): ?>
                                <span class="w-7 h-9 flex items-center justify-center text-slate-400 font-bold">…</span>
                            <?php endif;
                        endfor; ?>
                        <a href="<?= $page < $total_pages ? htmlspecialchars($cache_page_url(['page' => $page + 1])) : '#' ?>"
                           class="w-9 h-9 rounded-xl font-black text-xs flex items-center justify-center transition-all <?= $page >= $total_pages ? 'bg-slate-100 text-slate-400 pointer-events-none' : 'bg-white border border-slate-200 text-slate-700 hover:bg-slate-100 shadow-sm' ?>">&rarr;</a>
                    </nav>
                <?php endif; ?>
                <div class="text-[11px] font-black text-slate-500 uppercase tracking-widest">
                    Showing <?= number_format($showing_start) ?>–<?= number_format($showing_end) ?> of <?= number_format($total_entries) ?> entr<?= $total_entries === 1 ? 'y' : 'ies' ?>
                </div>
            </div>
        <?php endif; ?>
    </div>
</main>

<!-- ADD / EDIT MODAL -->
<div id="cacheModal" class="fixed inset-0 bg-slate-900/60 backdrop-blur-sm z-[1000] hidden items-center justify-center p-4">
    <div class="bg-white rounded-[1.5rem] border border-slate-200 shadow-2xl w-full max-w-2xl overflow-hidden">
        <div class="px-6 py-4 bg-slate-900 text-white flex items-center justify-between">
            <h3 id="cacheModalTitle" class="font-black text-base uppercase tracking-widest">Add ISKO Cached Answer</h3>
            <button type="button" onclick="closeCacheModal()" class="text-slate-300 hover:text-white font-black text-lg px-2">&times;</button>
        </div>
        <form method="POST" class="p-6 space-y-4">
            <input type="hidden" name="csrf_token" value="<?= htmlspecialchars(csrfToken()) ?>">
            <input type="hidden" name="action" value="save_entry">
            <input type="hidden" name="cache_id" id="modalCacheId" value="0">

            <div class="grid grid-cols-1 sm:grid-cols-2 gap-4">
                <div>
                    <label class="block text-[11px] font-black uppercase tracking-widest text-slate-500 mb-1.5">Target Role</label>
                    <select name="role_scope" id="modalRoleScope" class="w-full bg-slate-50 border border-slate-200 rounded-xl px-3.5 py-2.5 text-sm font-bold text-slate-800 outline-none focus:border-emerald-500">
                        <?php foreach ($valid_roles as $r): ?>
                            <option value="<?= htmlspecialchars($r) ?>"><?= htmlspecialchars($r) ?></option>
                        <?php endforeach; ?>
                    </select>
                </div>
                <div>
                    <label class="block text-[11px] font-black uppercase tracking-widest text-slate-500 mb-1.5">Entry Type</label>
                    <select name="source" id="modalSource" class="w-full bg-slate-50 border border-slate-200 rounded-xl px-3.5 py-2.5 text-sm font-bold text-slate-800 outline-none focus:border-emerald-500">
                        <option value="FAQ">Permanent FAQ (Never Expires)</option>
                        <option value="AI_Cache">AI Cache (30-Day TTL)</option>
                    </select>
                </div>
            </div>

            <div>
                <label class="block text-[11px] font-black uppercase tracking-widest text-slate-500 mb-1.5">Question</label>
                <input type="text" name="sample_question" id="modalQuestion" required maxlength="480" placeholder="e.g. How do I apply for a scholarship?" class="w-full bg-slate-50 border border-slate-200 rounded-xl px-4 py-2.5 text-sm font-semibold text-slate-800 outline-none focus:border-emerald-500">
                <p class="text-[11px] text-slate-400 mt-1">ISKO automatically normalizes casing, punctuation, and wording variations to match similar student questions.</p>
            </div>

            <div>
                <label class="block text-[11px] font-black uppercase tracking-widest text-slate-500 mb-1.5">Stored Answer</label>
                <textarea name="response_text" id="modalReply" required rows="7" placeholder="Write the clear answer. Use **bold** for emphasis and optional [GOTO:student/programs.php] action buttons." class="w-full bg-slate-50 border border-slate-200 rounded-xl px-4 py-3 text-sm font-medium text-slate-800 outline-none focus:border-emerald-500"></textarea>
            </div>

            <div class="flex items-center justify-end gap-3 pt-2">
                <button type="button" onclick="closeCacheModal()" class="bg-slate-100 hover:bg-slate-200 text-slate-700 px-5 py-2.5 rounded-xl font-black text-xs uppercase tracking-widest">Cancel</button>
                <button type="submit" class="bg-emerald-600 hover:bg-emerald-700 text-white px-6 py-2.5 rounded-xl font-black text-xs uppercase tracking-widest shadow-md">Save Entry</button>
            </div>
        </form>
    </div>
</div>

<script>
function openCacheModal() {
    document.getElementById('cacheModalTitle').innerText = 'Add ISKO Cached Answer';
    document.getElementById('modalCacheId').value = '0';
    document.getElementById('modalRoleScope').value = 'Student';
    document.getElementById('modalSource').value = 'FAQ';
    document.getElementById('modalQuestion').value = '';
    document.getElementById('modalReply').value = '';
    const m = document.getElementById('cacheModal');
    m.classList.remove('hidden');
    m.classList.add('flex');
}

function editCacheEntry(entry) {
    document.getElementById('cacheModalTitle').innerText = 'Edit Cached Answer #' + entry.id;
    document.getElementById('modalCacheId').value = entry.id;
    document.getElementById('modalRoleScope').value = entry.role;
    document.getElementById('modalSource').value = entry.source;
    document.getElementById('modalQuestion').value = entry.question;
    document.getElementById('modalReply').value = entry.reply;
    const m = document.getElementById('cacheModal');
    m.classList.remove('hidden');
    m.classList.add('flex');
}

function closeCacheModal() {
    const m = document.getElementById('cacheModal');
    m.classList.add('hidden');
    m.classList.remove('flex');
}
</script>
</body>
</html>
