#!/usr/bin/env bash
# Installs daily Linux cron jobs for ScholarLink backups and deadline reminders.
# Usage: bash tools/setup_cron.sh
set -euo pipefail

APP_DIR="$(cd "$(dirname "${BASH_SOURCE[0]}")/.." && pwd)"
PHP_BIN="${PHP_BIN:-/opt/lampp/bin/php}"
[ -x "$PHP_BIN" ] || PHP_BIN="$(command -v php)"

BACKUP_JOB="0 2 * * * $PHP_BIN $APP_DIR/tools/run_scheduled_backup.php >> $APP_DIR/temp/cron_backup.log 2>&1 # scholarlink-backup"
REMINDER_JOB="0 7 * * * $PHP_BIN $APP_DIR/tools/send_deadline_reminders.php >> $APP_DIR/temp/cron_reminders.log 2>&1 # scholarlink-reminders"

EXISTING="$(crontab -l 2>/dev/null | grep -v '# scholarlink-backup' | grep -v '# scholarlink-reminders' || true)"
printf "%s\n%s\n%s\n" "$EXISTING" "$BACKUP_JOB" "$REMINDER_JOB" | sed '/^$/d' | crontab -

echo "ScholarLink cron jobs installed:"
crontab -l | grep '# scholarlink-'
