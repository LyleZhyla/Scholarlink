---
description: TAU ScholarLink architecture, coding conventions, security invariants, and development guardrails.
---

# TAU ScholarLink — Workspace Rules

## 1. Project Overview & Tech Stack
- **Application**: TAU ScholarLink — Tarlac Agricultural University scholarship management platform.
- **Stack**: Vanilla PHP (cross-platform Linux LAMPP `/opt/lampp/htdocs/scholarlink` and Windows XAMPP), MySQL/MariaDB via PDO (`includes/db_connect.php`), prebuilt static Tailwind CSS v3 (`assets/css/tailwind.min.css`), and Composer libraries (`dompdf`, `phpmailer`, `phpspreadsheet`, `fpdi`, `php-pdftk`, `smalot/pdfparser`, `google/apiclient`).
- **Portals & Roles**:
  - `student/` (`Student`)
  - `internal_admin/` (`Internal_Admin`)
  - `external_admin/` (`External_Admin`)
  - `super_admin/` (`Super_Admin`)
- **Shared Architecture**:
  - Cross-portal admin pages delegate UI to shared views in `includes/*_view.php` (e.g., `appeals_admin_view.php`, `form_builder_view.php`, `benefits_admin_view.php`, `waitlist_admin_view.php`, `workflow_builder_view.php`, `ai_reviews_view.php`, `scoring_rubrics_view.php`). Edit the shared view instead of duplicating logic across portals.
  - Form submissions, AJAX endpoints, PDF/Excel exports, and AI handlers live in `actions/`.
  - Sidebars live in `includes/*_sidebar.php` and `includes/sidebar_logic.php`.

## 2. Database, Timezone & Migrations
- `includes/db_connect.php` sets `Asia/Manila` (`+08:00`) for PHP and MySQL, enforces `PDO::ATTR_EMULATE_PREPARES => true` (keep enabled — queries reuse named placeholders), and loads audit logging, session timeout, flash helpers, and CSRF checks.
- **Schema changes**: Always add a date-prefixed migration in `migrations/YYYY-MM-DD_<description>.sql` and apply it via `php tools/migrate.php`. When adding a critical table or column, also add it to the `$need` list in `tools/check_system.php`.
- When adding a new reference/configuration table that should be preserved in sanitized public dumps, update `KEEP_TABLES` in `tools/publish_public.sh`.

## 3. Security & Privacy Invariants
- **CSRF**: `enforceCsrf($pdo)` runs on signed-in POST requests. Every authenticated form or `fetch()` POST must send the CSRF token provided by `themeHead()` / `csrfHead()`.
- **Output Safety**: Render `$_SESSION['success']` / `$_SESSION['error']` flash messages with `flashHtml()` (`includes/flash.php`), never raw unescaped HTML. Escape all user/DB output with `htmlspecialchars(..., ENT_QUOTES, 'UTF-8')`.
- **Secrets**: Keep all credentials and API keys (`DB_*`, `GEMINI_API_KEY`, `GOOGLE_VISION_API_KEY`, `GOOGLE_CLIENT_*`, `SMTP_*`, `BACKUP_ENCRYPTION_KEY`) strictly in `.env` (reference `.env.example`). Never hardcode secrets or personal emails in tracked files.
- **Document Protection**: Never link directly to private student uploads without going through the authenticated gatekeeper (`uploads/serve.php` / `actions/serve_document.php`). Keep `.env`, `backups/`, `includes/`, `migrations/`, `tools/`, and `uploads/` blocked from direct web browsing.
- **Cross-Platform**: Avoid hardcoding Windows or Linux binary paths; read optional overrides from `.env` (e.g., `PDFTK_BIN`, `CLAMSCAN_PATH`, `BACKUP_SECONDARY_PATH`), use `127.0.0.1` for MySQL, and use `curlSslVerifyPeer()` (`includes/api_config.php`) for outbound cURL requests.

## 4. Frontend, Tailwind, Dark Mode & PWA
- **Prebuilt Tailwind**: Styles come from `assets/css/tailwind.min.css` (not a CDN). Whenever you introduce a new Tailwind utility class not yet present in `tailwind.min.css`—or a dynamically interpolated PHP class—update `tailwind.config.js` safelist if dynamic and rebuild with `tools/build_tailwind.sh`.
- **Dark Mode**: `includes/theme.php` toggles `html.dark` and remaps standard Tailwind light classes (`bg-white`, `slate-*`, `-50/-100` tints). Verify dark-mode contrast and avoid hardcoded light-only inline colors.
- **Service Worker**: `service-worker.js` caches static `/assets/` only (network-first for CSS/JS, cache-first for images/fonts; never caches `.php`, `/actions/`, or `/uploads/`). Bump `CACHE_NAME` if changing SW caching strategy.

## 5. Git Hygiene & Publishing
- Respect `.gitignore` — never commit `.env`, `vendor/`, `uploads/*` student files, backups, unsanitized `scholarlink_db.sql` dumps, or local XAMPP/LAMPP leftover files.
- Before pushing or deploying, run `php tools/check_system.php` (or `--quick`) and relevant `php tools/test_*.php` scripts.
- **Auto-push after changes**: After completing and verifying changes, stage only the intended project files (never secrets or unsanitized DB dumps), commit with a clear message, and push to `origin main` on GitHub.
