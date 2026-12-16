@echo off
REM Installs daily Windows Task Scheduler jobs for ScholarLink (XAMPP).
REM Run from an Administrator Command Prompt: tools\setup_windows_tasks.bat

set "APP_DIR=%~dp0.."
set "PHP_BIN=C:\xampp\php\php.exe"

schtasks /Create /F /SC DAILY /ST 02:00 /TN "ScholarLink_Scheduled_Backup" /TR "\"%PHP_BIN%\" \"%APP_DIR%\tools\run_scheduled_backup.php\""
schtasks /Create /F /SC DAILY /ST 07:00 /TN "ScholarLink_Deadline_Reminders" /TR "\"%PHP_BIN%\" \"%APP_DIR%\tools\send_deadline_reminders.php\""
schtasks /Create /F /SC MINUTE /MO 5 /TN "ScholarLink_Mail_Queue" /TR "\"%PHP_BIN%\" \"%APP_DIR%\tools\process_mail_queue.php\""

echo Done! Scheduled tasks created: ScholarLink_Scheduled_Backup (02:00), ScholarLink_Deadline_Reminders (07:00), and ScholarLink_Mail_Queue (every 5 min).
