<?php require_once __DIR__ . '/theme.php'; ?>
<?php include 'sidebar_logic.php'; ?>
<?php renderMobileTopBar('Internal Admin'); ?>
<aside id="main-sidebar" class="fixed left-0 top-0 h-full w-72 bg-slate-900 text-white py-6 z-[9999] flex flex-col border-r border-slate-800 shadow-2xl transition-all duration-300 overflow-hidden">
    
    <div class="mb-10 flex items-center gap-3 px-5 logo-container whitespace-nowrap">
        <button type="button" onclick="toggleSidebar()" class="hamburger-btn w-10 h-10 flex items-center justify-center rounded-xl bg-slate-800 hover:bg-slate-700 text-slate-300 hover:text-white transition-all shrink-0 shadow-sm">
            <svg class="w-6 h-6 hidden md:block" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2.5" d="M4 6h16M4 12h16M4 18h16"></path></svg>
            <svg class="w-6 h-6 md:hidden" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2.5" d="M6 18L18 6M6 6l12 12"></path></svg>
        </button>
        <div class="brand-text">
            <h1 class="text-xl font-black tracking-tighter leading-none">ScholarLink</h1>
            <p class="text-[10px] font-bold text-slate-500 uppercase tracking-widest mt-1">Internal Admin</p>
        </div>
    </div>

    <nav class="space-y-2 flex-1 px-3">
        <?php
        $nav_groups = [
            '' => [
                ['dashboard.php',           '🏠', 'Dashboard'],
            ],
            'Scholarships & Applications' => [
                ['programs.php',            '🎓', 'Programs'],
                ['manage_applications.php', '📋', 'Masterlist'],
                ['appeals.php',             '⚖️', 'Appeals'],
                ['benefits.php',            '💳', 'Benefits'],
                ['semester.php',            '📅', 'Semester'],
                ['manage_renewals.php',     '🔄', 'Renewals'],
            ],
            'Communication' => [
                ['messages.php',            '💬', 'Messages'],
                ['announcements.php',       '📢', 'Announcements'],
            ],
        ];

        foreach ($nav_groups as $group => $nav_items):
            if ($group !== '') sidebarGroup($group);
            foreach ($nav_items as $item):
        ?>
            <a href="<?= $item[0] ?>" class="nav-link flex items-center gap-3 px-2 py-3 rounded-xl font-bold text-sm <?= getSidebarClass($item[0]) ?> whitespace-nowrap">
                <span class="w-10 flex justify-center text-xl shrink-0"><?= $item[1] ?></span>
                <span class="sidebar-text"><?= $item[2] ?></span>
            </a>
        <?php endforeach; if ($group !== '') sidebarGroupEnd(); endforeach; ?>

        <!-- ✨ ITO ANG BAGONG RENEWALS BUTTON 
        <a href="manage_renewals.php" class="nav-link flex items-center gap-3 px-2 py-3 rounded-xl font-bold text-sm <?= getSidebarClass('manage_renewals.php') ?> whitespace-nowrap">
            <span class="w-10 flex justify-center text-xl shrink-0">🔄</span>
            <span class="sidebar-text">Renewals</span>
        </a>
            -->
    </nav>

    <div class="pt-6 border-t border-slate-800 px-3">
        <a href="../actions/process_logout.php" class="nav-link flex items-center gap-3 px-2 py-3 rounded-xl font-bold text-sm text-red-400 hover:bg-red-500/10 whitespace-nowrap transition-all">
            <span class="w-10 flex justify-center text-xl shrink-0">🚪</span>
            <span class="sidebar-text">Sign Out</span>
        </a>
    </div>
</aside>
<?php sidebarMenuScript(); ?>
<?php themeToggle('top', 'theme-top-desktop'); // light/dark switch, top-right on desktop; inline in mobile bar ?>
