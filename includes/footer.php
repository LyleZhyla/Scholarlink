<script>
    // The remembered open/closed state is applied at the top of the page (includes/header.php).
    // While the sidebar is collapsed, each icon shows its name on hover; the menu buttons report the state to screen readers.
    function syncSidebarHints() {
        const open = document.body.classList.contains('sidebar-expanded');
        document.querySelectorAll('#main-sidebar .nav-link').forEach(link => {
            const label = link.querySelector('.sidebar-text');
            if (label) link.title = open ? '' : label.textContent.trim();
        });
        document.querySelectorAll('#main-sidebar .nav-group').forEach(btn => { btn.tabIndex = (open || window.innerWidth < 768) ? 0 : -1; });
        document.querySelectorAll('[onclick^="toggleSidebar"]').forEach(btn => {
            btn.setAttribute('aria-expanded', open ? 'true' : 'false');
            btn.setAttribute('aria-label', open ? 'Collapse menu' : 'Expand menu');
        });
    }
    syncSidebarHints();

    // The menu keeps its scroll position between pages and always shows the current page
    (function () {
        const nav = document.querySelector('#main-sidebar > nav');
        if (!nav) return;
        try { nav.scrollTop = parseInt(sessionStorage.getItem('scholarlink_nav_scroll'), 10) || 0; } catch (e) {}
        const here = location.pathname.split('/').pop();
        const current = Array.from(nav.querySelectorAll('a')).find(a => a.getAttribute('href') === here);
        if (current) current.scrollIntoView({ block: 'nearest' });
        nav.addEventListener('scroll', () => { try { sessionStorage.setItem('scholarlink_nav_scroll', nav.scrollTop); } catch (e) {} }, { passive: true });
    })();

    // The single toggle function
    function toggleSidebar() {
        const isNowExpanded = document.body.classList.toggle('sidebar-expanded');

        // Only save the state to memory if they are on Desktop/Tablet (>= 768px).
        // We want mobile to always default to closed on a new page load!
        if (window.innerWidth >= 768) {
            try { localStorage.setItem('scholarlink_sidebar_expanded', isNowExpanded); } catch (e) {}
        }
        syncSidebarHints();
    }

    // Close mobile drawer with Escape key
    document.addEventListener('keydown', function (e) {
        if (e.key === 'Escape' && window.innerWidth < 768 && document.body.classList.contains('sidebar-expanded')) {
            toggleSidebar();
        }
    });
</script>

<?php
// ✨ LEFTOVER MESSAGES: some pages never print $_SESSION['success'] / ['error'] (e.g. the result of scoring or verifying),
// so whatever the page didn't show appears here as a notice that hides itself. Messages may contain <b> (see process_crud).
$flash = array_filter(['success' => $_SESSION['success'] ?? null, 'error' => $_SESSION['error'] ?? null]);
unset($_SESSION['success'], $_SESSION['error']);
if ($flash): ?>
<div id="flashStack" class="fixed top-4 left-1/2 -translate-x-1/2 z-[100030] flex flex-col gap-2 w-[min(560px,calc(100vw-32px))]" role="status" aria-live="polite">
    <?php foreach ($flash as $kind => $text): ?>
        <div class="flash-item flex items-start gap-3 p-4 rounded-2xl border shadow-xl text-sm font-bold transition-opacity duration-500 <?= $kind === 'success' ? 'bg-green-50 border-green-200 text-green-800' : 'bg-red-50 border-red-200 text-red-700' ?>">
            <span class="shrink-0"><?= $kind === 'success' ? '✅' : '⚠️' ?></span>
            <span class="flex-1 leading-relaxed"><?= flashHtml($text) ?></span>
            <button type="button" onclick="this.parentElement.remove()" class="shrink-0 opacity-60 hover:opacity-100" aria-label="Dismiss">&times;</button>
        </div>
    <?php endforeach; ?>
</div>
<script>
    // Success notices fade after a few seconds; errors stay until dismissed
    setTimeout(() => document.querySelectorAll('#flashStack .bg-green-50').forEach(el => { el.style.opacity = '0'; setTimeout(() => el.remove(), 500); }), 6000);
</script>
<?php endif; ?>

<?php include __DIR__ . '/chatbot.php'; ?>
<?php include __DIR__ . '/session_timer.php'; ?>

<!-- Lazy-load simple-datatables (105 KB) ONLY on pages that actually render an auto-DataTable -->
<style>
    .dataTable-wrapper { font-family: 'Inter', sans-serif; }
    .dataTable-input { border-radius: 0.75rem; border: 1px solid #e2e8f0; padding: 0.5rem 1rem; font-size: 0.875rem; outline: none; }
    .dataTable-input:focus { border-color: #16a34a; box-shadow: 0 0 0 3px rgba(22, 163, 74, 0.1); }
    .dataTable-selector { border-radius: 0.5rem; border: 1px solid #e2e8f0; padding: 0.25rem 2rem 0.25rem 0.5rem; font-weight: bold; font-size: 0.875rem; }
    .dataTable-pagination a { border-radius: 0.5rem; font-weight: bold; transition: all 0.2s; padding: 0.5rem 0.75rem; }
    .dataTable-pagination .active a { background-color: #16a34a !important; color: white !important; box-shadow: 0 4px 6px -1px rgba(22, 163, 74, 0.2); }
    .dataTable-info { color: #64748b; font-size: 0.875rem; font-weight: bold; text-transform: uppercase; letter-spacing: 0.05em; }
    
    /* ✨ RESPONSIVE MOBILE FIXES */
    .dataTable-container { overflow-x: auto; -webkit-overflow-scrolling: touch; }
    .dataTable-top { padding: 1rem 0; display: flex; align-items: center; justify-content: space-between; gap: 1rem; flex-wrap: wrap; }
    .dataTable-bottom { padding: 1rem 0; display: flex; flex-direction: column-reverse; align-items: center; justify-content: center; gap: 0.75rem; text-align: center; }
    .dataTable-pagination ul { display: flex; flex-wrap: wrap; gap: 0.25rem; justify-content: center; margin: 0; padding: 0; list-style: none; }
    
    @media (max-width: 767.98px) {
        .dataTable-top, .dataTable-bottom { flex-direction: column; text-align: center; justify-content: center; }
        .dataTable-search { width: 100%; }
        .dataTable-input { width: 100%; text-align: center; }
        .dataTable-pagination ul { justify-content: center; }
        .dataTable-pagination li:not(.active):not(:first-child):not(:last-child) { display: none; }
        .dataTable-info { text-align: center; width: 100%; }
    }
</style>

<script>
    document.addEventListener('DOMContentLoaded', function() {
        const autoTables = Array.from(document.querySelectorAll('table:not(.no-datatable)'));
        if (!autoTables.length) return;

        const css = document.createElement('link');
        css.rel = 'stylesheet';
        css.href = '../assets/lib/simple-datatables/style.css';
        document.head.appendChild(css);

        const script = document.createElement('script');
        script.src = '../assets/lib/simple-datatables/simple-datatables.js';
        script.onload = function () {
            autoTables.forEach(table => {
                new simpleDatatables.DataTable(table, {
                    perPage: 5,
                    perPageSelect: [5, 10, 20, ['All', -1]],
                    searchable: true,
                    truncatePager: true,
                    labels: {
                        placeholder: "Search records...",
                        perPage: "entries per page",
                        noRows: "No entries found",
                        info: "Showing {start} to {end} of {rows}",
                    }
                });
            });
        };
        document.head.appendChild(script);
    });
</script>

<?php if (($_SESSION['role'] ?? '') === 'Super_Admin'): ?>
<!-- ✨ SCHOLARLINK SMART AUTO-BACKUP TRIGGER (Super Admin only, POST + CSRF, throttled once per 30 min) -->
<script>
    (function () {
        const key = 'scholarlink_auto_backup_ping';
        const now = Date.now();
        try {
            const last = parseInt(sessionStorage.getItem(key) || '0', 10);
            if (last && (now - last) < 30 * 60 * 1000) return;
            sessionStorage.setItem(key, String(now));
        } catch (e) {}
        setTimeout(() => {
            fetch('../actions/auto_backup.php', { method: 'POST' }).catch(() => {});
        }, 5000);
    })();
</script>
<?php endif; ?>
<script src="../assets/js/smart_select.js?v=<?= @filemtime(__DIR__ . '/../assets/js/smart_select.js') ?: '1' ?>" defer></script>
</body>
</html>