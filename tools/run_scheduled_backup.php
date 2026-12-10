<?php
if (PHP_SAPI !== 'cli') { http_response_code(403); exit('Forbidden'); }
// Recommended scheduler entry point: php C:\xampp\htdocs\scholarlink\tools\run_scheduled_backup.php
$_SERVER['REMOTE_ADDR']='System';require __DIR__.'/../actions/auto_backup.php';
