<?php
// AI key for the chatbot (process_chat.php) and the AI system report (ai_system_report.php).
// The key itself lives only in .env (GEMINI_API_KEY), like every other secret, so changing it there is enough.
if (!defined('GEMINI_API_KEY')) {
    $api_env = is_file(__DIR__ . '/../.env') ? (@parse_ini_file(__DIR__ . '/../.env') ?: []) : [];
    define('GEMINI_API_KEY', trim((string) ($api_env['GEMINI_API_KEY'] ?? '')));
}

if (!function_exists('curlSslVerifyPeer')) {
    // Enforce TLS certificate checks by default; opt-out only when explicitly enabled in .env for local XAMPP without a CA bundle.
    function curlSslVerifyPeer(): bool {
        static $verify = null;
        if ($verify === null) {
            $env = is_file(__DIR__ . '/../.env') ? (@parse_ini_file(__DIR__ . '/../.env') ?: []) : [];
            $allow = (string) ($env['CURL_ALLOW_SELF_SIGNED'] ?? $env['SMTP_ALLOW_SELF_SIGNED'] ?? '0');
            $verify = ($allow !== '1');
        }
        return $verify;
    }
}
