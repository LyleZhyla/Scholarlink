<?php
session_start();
require_once __DIR__ . '/../includes/db_connect.php'; // records the activity in the audit trail

// 1. Wipe the Server Backend Memory & Expire Session Cookie
session_unset();
if (ini_get('session.use_cookies')) {
    $params = session_get_cookie_params();
    setcookie(session_name(), '', time() - 42000, $params['path'], $params['domain'], $params['secure'], $params['httponly']);
}
session_destroy();

// 2. Determine the correct login screen
$redirect_url = (isset($_GET['type']) && $_GET['type'] === 'admin') ? '../admin_login.php' : '../student_login.php';
?>
<!DOCTYPE html>
<html>
<head>
    <title>Logging Out...</title>
    <script>
        // ✨ 3. THE BULLETPROOF FRONTEND WIPE
        // Delete chat memory and any service-worker caches BEFORE moving to the login screen.
        sessionStorage.removeItem('scholarlink_chat_history');
        (function finishLogout() {
            const go = () => window.location.replace("<?php echo $redirect_url; ?>");
            if ('caches' in window) {
                caches.keys().then(keys => Promise.all(keys.map(k => caches.delete(k)))).finally(go);
            } else {
                go();
            }
        })();
    </script>
</head>
<body style="background-color: #f8fafc; display: flex; justify-content: center; align-items: center; height: 100vh; font-family: sans-serif; margin: 0;">
    <h3 style="color: #64748b;">Securely wiping memory and logging out...</h3>
</body>
</html>