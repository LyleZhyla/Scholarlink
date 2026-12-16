<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>ScholarLink | TAU</title>
    <script>if (window.self !== window.top) document.documentElement.classList.add('in-frame');</script>
    <?php require_once __DIR__ . '/theme.php'; themeHead(); ?>
    <link rel="stylesheet" href="../assets/css/tailwind.min.css?v=<?= @filemtime(__DIR__ . '/../assets/css/tailwind.min.css') ?: '1' ?>">
    <link rel="stylesheet" href="../assets/css/smart_select.css?v=<?= @filemtime(__DIR__ . '/../assets/css/smart_select.css') ?: '1' ?>">
    <link href="../assets/lib/fonts/fonts.css" rel="stylesheet">
    <style>
        :root {
            --sidebar-width: 5.5rem;
            --transition-speed: 0.38s;
            --transition-curve: cubic-bezier(0.22, 1, 0.36, 1);   /* quick start, soft landing */
        }

        body.sidebar-expanded {
            --sidebar-width: 18rem;
        }

        *, *::before, *::after { box-sizing: border-box; }
        html { -webkit-text-size-adjust: 100%; }
        body { font-family: 'Plus Jakarta Sans', sans-serif; letter-spacing: -0.02em; overflow-x: hidden; }
        img, video, canvas { max-width: 100%; }
        
        /* --- DESKTOP FRAMEWORK --- */
        aside#main-sidebar { 
            width: var(--sidebar-width); 
            transition: width var(--transition-speed) var(--transition-curve), transform var(--transition-speed) var(--transition-curve);
            overflow: hidden;
            display: flex;
            flex-direction: column;
            padding: 0 !important;
        }
        /* The menu scrolls when it is taller than the screen, so Sign Out (below it) always stays visible */
        aside#main-sidebar > nav { flex: 1 1 0; min-height: 0; overflow-y: auto; overflow-x: hidden; scrollbar-width: thin; scrollbar-color: rgba(255, 255, 255, 0.22) transparent; }
        aside#main-sidebar > nav::-webkit-scrollbar { width: 5px; }
        aside#main-sidebar > nav::-webkit-scrollbar-thumb { background: rgba(255, 255, 255, 0.22); border-radius: 5px; }
        aside#main-sidebar > nav::-webkit-scrollbar-track { background: transparent; }
        aside#main-sidebar > :not(nav) { flex-shrink: 0; }

        main {
            margin-left: var(--sidebar-width) !important; 
            width: calc(100vw - var(--sidebar-width));
            min-width: 0;
            max-width: 100%;
        }
        /* Same speed and curve as the sidebar, so their edges move together. main[class] outranks the pages' own
           Tailwind "transition-all duration-300", which made the content lag behind the sidebar */
        main[class] { transition: margin-left var(--transition-speed) var(--transition-curve), width var(--transition-speed) var(--transition-curve); }

        /* First paint: the saved open/closed state is applied before anything shows, without animating */
        body.sb-preload aside#main-sidebar, body.sb-preload aside#main-sidebar *, body.sb-preload main[class], body.sb-preload #mobile-overlay { transition: none !important; }

        .nav-link {
            display: flex;
            align-items: center;
            height: 3.25rem;
            position: relative;
            margin: 0.25rem 0.5rem; 
            border-radius: 0.75rem;
            transition: background-color 0.3s ease, color 0.3s ease;
            overflow: hidden;
            padding: 0 !important;
        }

        .nav-link > .icon-box {
            width: 4.5rem; 
            height: 100%;
            display: flex;
            align-items: center;
            justify-content: center;
            flex-shrink: 0;
            font-size: 1.25rem;
            z-index: 10;
        }
        /* Icons lift a little on hover */
        .nav-link > span:first-child { transition: transform 0.25s var(--transition-curve); }
        .nav-link:hover > span:first-child { transform: scale(1.12); }

        /* Closing: every label fades out together, fast */
        .sidebar-text {
            position: absolute;
            left: 4.5rem; 
            opacity: 0;
            transform: translateX(-8px);
            transition: opacity 0.15s ease, transform 0.15s ease;
            white-space: nowrap;
            font-weight: 700;
        }

        /* Opening: labels arrive one after another, top to bottom */
        body.sidebar-expanded .sidebar-text {
            opacity: 1;
            transform: translateX(0);
            transition: opacity 0.3s ease calc(0.08s + var(--sb-i, 0) * 0.035s), transform 0.35s var(--transition-curve) calc(0.08s + var(--sb-i, 0) * 0.035s);
        }
        nav .nav-link:nth-child(1) { --sb-i: 0; } nav .nav-link:nth-child(2) { --sb-i: 1; } nav .nav-link:nth-child(3) { --sb-i: 2; }
        nav .nav-link:nth-child(4) { --sb-i: 3; } nav .nav-link:nth-child(5) { --sb-i: 4; } nav .nav-link:nth-child(6) { --sb-i: 5; }
        nav .nav-link:nth-child(7) { --sb-i: 6; } nav .nav-link:nth-child(8) { --sb-i: 7; } nav .nav-link:nth-child(9) { --sb-i: 8; }
        nav .nav-link:nth-child(n+10) { --sb-i: 9; }

        /* The menu button turns as the sidebar opens */
        #main-sidebar .logo-container button svg { transition: transform var(--transition-speed) var(--transition-curve); }
        body.sidebar-expanded #main-sidebar .logo-container button svg { transform: rotate(90deg); }

        /* Menu groups: dropdowns when the sidebar is open; a thin line and all icons while it is collapsed */
        aside#main-sidebar .nav-group { display: block; width: calc(100% - 36px); padding: 0; margin: 12px 18px 6px; height: 1px; border: 0; background: rgba(255, 255, 255, 0.12); overflow: hidden; pointer-events: none; }
        .nav-group span { font-size: 10px; line-height: 1.2; font-weight: 900; letter-spacing: 0.14em; text-transform: uppercase; color: #94a3b8; opacity: 0; white-space: nowrap; overflow: hidden; text-overflow: ellipsis; text-align: left; }
        .nav-group svg { display: none; width: 14px; height: 14px; flex-shrink: 0; color: #94a3b8; transition: transform 0.25s var(--transition-curve); }
        .nav-group[aria-expanded="false"] svg { transform: rotate(-90deg); }
        body.sidebar-expanded aside#main-sidebar .nav-group { display: flex; align-items: center; justify-content: space-between; gap: 8px; width: calc(100% - 16px); height: auto; padding: 8px 10px; margin: 8px 8px 2px; background: none; border-radius: 10px; cursor: pointer; pointer-events: auto; }
        body.sidebar-expanded aside#main-sidebar .nav-group:hover { background: rgba(255, 255, 255, 0.07); }
        body.sidebar-expanded aside#main-sidebar .nav-group:focus-visible { outline: 2px solid #60a5fa; outline-offset: -2px; }
        body.sidebar-expanded .nav-group span { opacity: 1; transition: opacity 0.3s ease 0.08s; }
        body.sidebar-expanded .nav-group svg { display: block; }
        .nav-group-items { display: grid; grid-template-rows: 1fr; transition: grid-template-rows 0.28s var(--transition-curve); }
        .nav-group-inner { min-height: 0; overflow: hidden; transition: visibility 0.28s; }
        .nav-group-items.is-closed { grid-template-rows: 0fr; }
        .nav-group-items.is-closed .nav-group-inner { visibility: hidden; }
        /* Collapsed to icons there are no titles to click, so every icon stays; the tour also needs every item */
        body.nav-show-all .nav-group-items.is-closed { grid-template-rows: 1fr; }
        body.nav-show-all .nav-group-items.is-closed .nav-group-inner { visibility: visible; }
        @media (min-width: 768px) {
            body:not(.sidebar-expanded) .nav-group-items.is-closed { grid-template-rows: 1fr; }
            body:not(.sidebar-expanded) .nav-group-items.is-closed .nav-group-inner { visibility: visible; }
        }

        .logo-container {
            width: 100%;
            height: 4rem;
            display: flex;
            align-items: center;
            margin-bottom: 1.5rem;
        }

        .hamburger-wrapper { width: 5.5rem; display: flex; justify-content: center; flex-shrink: 0; }
        .brand-text { position: absolute; left: 4.5rem; opacity: 0; transform: translateX(-8px); transition: opacity 0.15s ease, transform 0.15s ease; }
        body.sidebar-expanded .brand-text { opacity: 1; transform: none; transition: opacity 0.3s ease 0.05s, transform 0.35s var(--transition-curve) 0.05s; }

        /* --- MOBILE OVERLAY LOGIC --- */
        #mobile-overlay {
            transition: opacity var(--transition-speed) var(--transition-curve);
        }
        body.sidebar-expanded #mobile-overlay {
            opacity: 1 !important;
            pointer-events: auto !important;
        }

        /* ==========================================
           MOBILE & SMALL TABLET OPTIMIZATION (< 768px)
           ========================================== */
        .overflow-x-auto { -webkit-overflow-scrolling: touch; }

        @media (max-width: 767.98px) {
            :root { --sidebar-width: 0px; }
            
            main {
                width: 100% !important;
                margin-left: 0 !important;
                padding: 5.25rem 1rem 5.5rem 1rem !important; /* Room for fixed mobile top bar + bottom ISKO button */
            }
            main header h2 {
                font-size: clamp(1.5rem, 6vw, 2.25rem);
                line-height: 1.15;
            }

            /* Turn sidebar into a hidden drawer */
            aside#main-sidebar {
                width: min(18rem, 85vw) !important;
                transform: translateX(-100%);
                z-index: 9999;
            }

            /* Slide the drawer in when active, with a shadow over the page */
            body.sidebar-expanded aside#main-sidebar {
                transform: translateX(0);
                box-shadow: 12px 0 40px rgba(2, 6, 23, 0.35);
            }
            /* The page behind the open drawer stays still */
            body.sidebar-expanded { overflow: hidden; }

            /* Force text to always show inside the mobile drawer */
            .sidebar-text {
                position: static !important;
                opacity: 1 !important;
                transform: none !important;
            }
            .brand-text {
                position: static !important;
                opacity: 1 !important;
                transform: none !important;
            }
            aside#main-sidebar .nav-group { display: flex; align-items: center; justify-content: space-between; gap: 8px; width: calc(100% - 16px); height: auto; padding: 8px 10px; margin: 8px 8px 2px; background: none; border-radius: 10px; cursor: pointer; pointer-events: auto; }
            .nav-group span { opacity: 1; }
            .nav-group svg { display: block; }
            .nav-link { width: calc(100% - 1rem); justify-content: flex-start; gap: 0.75rem; padding: 0 0.75rem !important; }
            .nav-link > .icon-box { width: 2.5rem; }

            /* Keep modal cards comfortably inside mobile viewports */
            [id$="Modal"] { padding: 0.75rem !important; }
            [id$="Modal"] > div { max-height: 92dvh; overflow-y: auto; border-radius: 1.5rem !important; }
        }

        /* Tablet / compact laptop comfort (768px - 1024px) */
        @media (min-width: 768px) and (max-width: 1024px) {
            main { padding: 1.5rem !important; }
        }

        /* Shown inside the Evaluation Center modal (includes/review_center.php): only the page's content */
        html.in-frame body { --sidebar-width: 0px !important; }
        html.in-frame #main-sidebar, html.in-frame #mobile-overlay, html.in-frame .theme-top, html.in-frame #chatbotToggle, html.in-frame #chatWindow, html.in-frame #sessionWarn { display: none !important; }
        html.in-frame body > div.md\:hidden.fixed { display: none !important; }
        html.in-frame main[class] { width: 100% !important; margin-left: 0 !important; padding: 16px !important; min-height: 0 !important; background: transparent !important; }
        html.in-frame main > div > header, html.in-frame main > div > .mb-8:first-child, html.in-frame main > div > h1, html.in-frame main > div > p { display: none; }

        /* People who asked their system for less motion get none */
        @media (prefers-reduced-motion: reduce) {
            aside#main-sidebar, aside#main-sidebar *, main[class], #mobile-overlay { transition: none !important; }
        }
    </style>

    <script>
    window.addEventListener('pageshow', function (event) {
        // If the browser loaded this page from its history "screenshot"
        if (event.persisted) {
            // Force the browser to secretly refresh and ask the server for the real page
            window.location.reload(); 
        }
    });
</script>

</head>
<body class="bg-slate-50/50 flex min-h-screen sb-preload">
<script>
    // Apply the remembered open/closed sidebar now (not at the end of the page), so it doesn't slide on every page load
    try {
        if (window.innerWidth >= 768 && localStorage.getItem('scholarlink_sidebar_expanded') === 'true') document.body.classList.add('sidebar-expanded');
    } catch (e) {}
    // Animations back on once the first frame has been drawn
    requestAnimationFrame(() => requestAnimationFrame(() => document.body.classList.remove('sb-preload')));
</script>