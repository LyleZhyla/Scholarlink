---
name: scholarlink-ops
description: >-
  Operational runbook for TAU ScholarLink: rebuilding Tailwind CSS, running database
  migrations, executing system health and security test suites, managing demo data,
  and publishing safely to the public repository. Use when building assets, changing
  schema, verifying changes, or preparing a release/demo.
---

# ScholarLink Operational Runbook

> **PHP Binary Note**: On Linux LAMPP, use `/opt/lampp/bin/php` if system `php` is missing or uses a different version/extensions. On Windows XAMPP, use `C:\xampp\php\php`.

## 1. Rebuild Prebuilt Tailwind CSS
Run whenever new Tailwind utility classes are added to PHP/HTML/JS templates:
```bash
bash tools/build_tailwind.sh
```
- If classes are dynamically assembled in PHP (e.g., `bg-{$color}-50`), add them to `safelist` in `tailwind.config.js` before rebuilding.
- Confirm `assets/css/tailwind.min.css` timestamp/size updated (`includes/header.php` cache-busts via `filemtime()`).

## 2. Database Migrations
Check status, apply pending migrations, or baseline an existing database:
```bash
php tools/migrate.php --status
php tools/migrate.php
# Baseline only when syncing an already-migrated DB:
php tools/migrate.php --baseline
```
- Place new SQL migrations in `migrations/YYYY-MM-DD_<slug>.sql`.
- Add new required tables/columns to `$need` in `tools/check_system.php`.

## 3. System Health Check & Automated Security Tests
Run the full read-only health check (PHP syntax lint, DB schema check, `.env`/SMTP, `.htaccess` security, all 4 role portals, and PDF/Excel/Annex 1 exports):
```bash
php tools/check_system.php
# Faster (skip PHP -l syntax scan):
php tools/check_system.php --quick
# Override URL:
php tools/check_system.php --url=http://localhost/scholarlink
```

Run domain-specific transactional CLI tests (each rolls back its own DB transaction):
```bash
php tools/test_account_security.php
php tools/test_document_security.php
php tools/test_secure_upload_flow.php
php tools/test_scoring_rubrics.php
php tools/test_evaluator_conflicts.php
php tools/test_configuration_versions.php
php tools/test_privacy_lifecycle.php
php tools/test_disaster_recovery.php
```

## 4. Publish Safely to the Public Repository
`tools/publish_public.sh` exports only **committed** code, strips `.env`, `vendor/`, and student uploads, sanitizes `scholarlink_db.sql` (keeping only `KEEP_TABLES` and replacing staff passwords with `ChangeMe@2026`), and scans for leaked API keys or personal emails.
```bash
# 1. Always preview first
tools/publish_public.sh --dry-run "Describe what changed"

# 2. Publish commit to public main
tools/publish_public.sh "Describe what changed"

# After merging teammates' commits from the public repo:
tools/publish_public.sh --mark-synced
```
*(Override `PUBLIC_WORKDIR`, `MYSQL_BIN`, `PHP_BIN`, and `DB_PORT` env vars on Linux LAMPP since script defaults target Windows XAMPP.)*

## 5. Demo Data Management
- Seed demo data: `php tools/seed_demo_data.php` (plus `seed_demo_appeals_waitlist.php`, `seed_demo_logs.php`, `seed_demo_slots.php`).
- Clean up after demos/defense: `php tools/remove_demo_data.php`.
