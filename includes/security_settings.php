<?php
// ✨ SECURITY SETTINGS (Super Admin → Security)
// The switches on super_admin/security.php, and what each one enforces:
//   require_2fa      → admin logins need a 6-digit code sent to their email (admin_2fa.php)
//   strict_password  → passwords need 8+ characters, a number and a symbol (otherwise 6+ characters)
//   session_timeout  → inactive users are signed out after this many seconds (server and browser)

const SESSION_TIMEOUT_OPTIONS = [180 => '3 Minutes', 300 => '5 Minutes', 600 => '10 Minutes', 900 => '15 Minutes', 1800 => '30 Minutes'];
const DEFAULT_SESSION_TIMEOUT = 1800;
const TWO_FA_CODE_LIFETIME = 300;    // seconds
const TWO_FA_MAX_ATTEMPTS = 5;
const DEFAULT_ABSOLUTE_SESSION_TIMEOUT = 28800;
const SECURITY_RATE_WINDOW_MINUTES = 15;

function getSecuritySettings(PDO $pdo, bool $fresh = false): array {
    static $cache = null;
    if ($cache !== null && !$fresh) return $cache;
    $cache = ['require_2fa' => '0', 'strict_password' => '1', 'session_timeout' => (string) DEFAULT_SESSION_TIMEOUT];
    try {
        foreach ($pdo->query("SELECT setting_key, setting_value FROM system_settings") as $row) $cache[$row['setting_key']] = (string) $row['setting_value'];
    } catch (PDOException $e) { }
    return $cache;
}

function sessionTimeoutSeconds(PDO $pdo): int {
    $t = (int) getSecuritySettings($pdo)['session_timeout'];
    return isset(SESSION_TIMEOUT_OPTIONS[$t]) ? $t : DEFAULT_SESSION_TIMEOUT;
}

function isTwoFactorRequired(PDO $pdo, string $role): bool {
    // Privileged accounts may never bypass MFA. The stored setting is retained for
    // backward compatibility and reporting, but cannot weaken this rule.
    return in_array($role, ['Internal_Admin', 'External_Admin', 'Super_Admin'], true);
}

function securitySettingInt(PDO $pdo, string $key, int $fallback, int $min, int $max): int {
    $value = (int)(getSecuritySettings($pdo)[$key] ?? $fallback);
    return ($value >= $min && $value <= $max) ? $value : $fallback;
}

function absoluteSessionTimeoutSeconds(PDO $pdo): int {
    return securitySettingInt($pdo, 'absolute_session_timeout', DEFAULT_ABSOLUTE_SESSION_TIMEOUT, 900, 86400);
}

function securityIdentifierHash(string $identifier): string {
    return hash('sha256', mb_strtolower(trim($identifier)));
}

function loginThrottleStatus(PDO $pdo, string $identifier, ?array $user = null): int {
    $remaining = 0;
    if ($user && !empty($user['LockedUntil'])) $remaining = max(0, strtotime($user['LockedUntil']) - time());
    $stmt = $pdo->prepare("SELECT LockedUntil FROM security_rate_limits WHERE Scope='Login' AND IdentifierHash=? AND IPAddress=?");
    $stmt->execute([securityIdentifierHash($identifier), $_SERVER['REMOTE_ADDR'] ?? 'Unknown']);
    $rateLocked = $stmt->fetchColumn();
    if ($rateLocked) $remaining = max($remaining, max(0, strtotime($rateLocked) - time()));
    return $remaining;
}

function recordLoginFailure(PDO $pdo, string $identifier, ?int $userId = null): int {
    $maxAttempts = securitySettingInt($pdo, 'login_max_attempts', 5, 3, 20);
    $lockMinutes = securitySettingInt($pdo, 'login_lock_minutes', 15, 1, 1440);
    $ip = $_SERVER['REMOTE_ADDR'] ?? 'Unknown';
    $hash = securityIdentifierHash($identifier);
    $stmt = $pdo->prepare("SELECT RateLimitID,AttemptCount,WindowStartedAt FROM security_rate_limits WHERE Scope='Login' AND IdentifierHash=? AND IPAddress=?");
    $stmt->execute([$hash,$ip]);$row=$stmt->fetch(PDO::FETCH_ASSOC);
    $count = (!$row || strtotime($row['WindowStartedAt']) < time() - SECURITY_RATE_WINDOW_MINUTES * 60) ? 1 : (int)$row['AttemptCount'] + 1;
    $lockedUntil = $count >= $maxAttempts ? date('Y-m-d H:i:s', time() + $lockMinutes * 60) : null;
    if ($row) $pdo->prepare('UPDATE security_rate_limits SET AttemptCount=?,WindowStartedAt=IF(?>1,WindowStartedAt,NOW()),LastAttemptAt=NOW(),LockedUntil=? WHERE RateLimitID=?')->execute([$count,$count,$lockedUntil,$row['RateLimitID']]);
    else $pdo->prepare("INSERT INTO security_rate_limits(Scope,IdentifierHash,IPAddress,AttemptCount,LockedUntil) VALUES('Login',?,?,?,?)")->execute([$hash,$ip,$count,$lockedUntil]);
    if ($userId) {
        $u=$pdo->prepare('SELECT FailedLoginCount,LockedUntil FROM users WHERE UserID=?');$u->execute([$userId]);$state=$u->fetch(PDO::FETCH_ASSOC);
        $accountCount=(!$state||(!empty($state['LockedUntil'])&&strtotime($state['LockedUntil'])<time()))?1:(int)$state['FailedLoginCount']+1;
        $accountLock=$accountCount >= $maxAttempts ? $lockedUntil : null;
        $pdo->prepare('UPDATE users SET FailedLoginCount=?,LockedUntil=? WHERE UserID=?')->execute([$accountCount,$accountLock,$userId]);
    }
    return $lockedUntil ? $lockMinutes * 60 : 0;
}

function clearLoginFailures(PDO $pdo, string $identifier, int $userId): void {
    $identifiers=[$identifier];$u=$pdo->prepare('SELECT Username,Email FROM users WHERE UserID=?');$u->execute([$userId]);$account=$u->fetch(PDO::FETCH_ASSOC);
    if($account)$identifiers=array_merge($identifiers,[$account['Username']??'',$account['Email']??'']);
    $hashes=array_values(array_unique(array_map('securityIdentifierHash',array_filter($identifiers,fn($v)=>trim((string)$v)!==''))));
    if($hashes){$marks=implode(',',array_fill(0,count($hashes),'?'));$pdo->prepare("DELETE FROM security_rate_limits WHERE Scope='Login' AND IdentifierHash IN ($marks)")->execute($hashes);}
    $pdo->prepare('UPDATE users SET FailedLoginCount=0,LockedUntil=NULL WHERE UserID=?')->execute([$userId]);
}

function recoveryRequestAllowed(PDO $pdo, string $identifier): bool {
    $max = securitySettingInt($pdo, 'recovery_max_requests', 3, 1, 10);$ip=$_SERVER['REMOTE_ADDR']??'Unknown';$hash=securityIdentifierHash($identifier);
    $s=$pdo->prepare("SELECT RateLimitID,AttemptCount,WindowStartedAt,LockedUntil FROM security_rate_limits WHERE Scope='Recovery' AND IdentifierHash=? AND IPAddress=?");$s->execute([$hash,$ip]);$row=$s->fetch(PDO::FETCH_ASSOC);
    if($row&&!empty($row['LockedUntil'])&&strtotime($row['LockedUntil'])>time())return false;
    $count=(!$row||strtotime($row['WindowStartedAt'])<time()-1800)?1:(int)$row['AttemptCount']+1;$lock=$count>$max?date('Y-m-d H:i:s',time()+1800):null;
    if($row)$pdo->prepare('UPDATE security_rate_limits SET AttemptCount=?,WindowStartedAt=IF(?>1,WindowStartedAt,NOW()),LastAttemptAt=NOW(),LockedUntil=? WHERE RateLimitID=?')->execute([$count,$count,$lock,$row['RateLimitID']]);
    else $pdo->prepare("INSERT INTO security_rate_limits(Scope,IdentifierHash,IPAddress,AttemptCount,LockedUntil) VALUES('Recovery',?,?,?,?)")->execute([$hash,$ip,$count,$lock]);
    return $count <= $max;
}

// Allows $max requests per $seconds for this scope, identifier and address; false once they are used up
function rateLimitAllowed(PDO $pdo, string $scope, string $identifier, int $max, int $seconds): bool {
    $ip = $_SERVER['REMOTE_ADDR'] ?? 'Unknown'; $hash = securityIdentifierHash($identifier);
    $s = $pdo->prepare('SELECT RateLimitID,AttemptCount,WindowStartedAt,LockedUntil FROM security_rate_limits WHERE Scope=? AND IdentifierHash=? AND IPAddress=?');
    $s->execute([$scope, $hash, $ip]); $row = $s->fetch(PDO::FETCH_ASSOC);
    if ($row && !empty($row['LockedUntil']) && strtotime($row['LockedUntil']) > time()) return false;
    $count = (!$row || strtotime($row['WindowStartedAt']) < time() - $seconds) ? 1 : (int) $row['AttemptCount'] + 1;
    $lock = $count > $max ? date('Y-m-d H:i:s', time() + $seconds) : null;
    if ($row) $pdo->prepare('UPDATE security_rate_limits SET AttemptCount=?,WindowStartedAt=IF(?>1,WindowStartedAt,NOW()),LastAttemptAt=NOW(),LockedUntil=? WHERE RateLimitID=?')->execute([$count, $count, $lock, $row['RateLimitID']]);
    else $pdo->prepare('INSERT INTO security_rate_limits(Scope,IdentifierHash,IPAddress,AttemptCount,LockedUntil) VALUES(?,?,?,?,?)')->execute([$scope, $hash, $ip, $count, $lock]);
    return $count <= $max;
}

// Letters (any language), spaces, and . ' - only, so a name can never carry page code
function validPersonName(string $name): bool {
    return $name === '' || (mb_strlen($name) <= 80 && preg_match("/^[\p{L}\p{M}][\p{L}\p{M} .'’\-]*$/u", $name) === 1);
}

function providerAccessMessage(array $user): ?string {
    if (($user['Role'] ?? '') !== 'External_Admin') return null;
    $status = $user['ProviderAccessStatus'] ?? 'Active';
    if ($status !== 'Active') return "This scholarship provider account is $status and its access has been revoked. Contact the OSSD.";
    if (!empty($user['ProviderAccessUntil']) && strtotime($user['ProviderAccessUntil'].' 23:59:59') < time()) return 'This scholarship provider account has expired. Contact the OSSD for an access review.';
    return null;
}

function isStrictPasswordOn(PDO $pdo): bool {
    return getSecuritySettings($pdo)['strict_password'] === '1';
}

// What the password policy asks for, in words (for forms)
function passwordPolicyText(PDO $pdo): string {
    return isStrictPasswordOn($pdo) ? 'At least 8 characters, with at least 1 number and 1 symbol.' : 'At least 6 characters.';
}

// null when the password is acceptable, otherwise the reason
function passwordPolicyError(PDO $pdo, string $password): ?string {
    if (isStrictPasswordOn($pdo)) {
        if (strlen($password) < 8) return 'Password must be at least 8 characters long.';
        if (!preg_match('/[0-9]/', $password)) return 'Password must contain at least one number.';
        if (!preg_match('/[^A-Za-z0-9]/', $password)) return 'Password must contain at least one symbol (e.g. ! @ # $ %).';
        return null;
    }
    return strlen($password) < 6 ? 'Password must be at least 6 characters long.' : null;
}

// ---------- Session timeout ----------
// Requests the browser makes by itself (live polling); they must not count as the user being active
const SESSION_PASSIVE_SCRIPTS = ['fetch_live_assigned', 'fetch_live_scholars', 'fetch_live_score', 'fetch_live_verify'];

function enforceSessionTimeout(PDO $pdo): void {
    static $done = false;
    if ($done || session_status() !== PHP_SESSION_ACTIVE || empty($_SESSION['logged_in'])) return;
    $done = true;

    $script = basename($_SERVER['SCRIPT_NAME'] ?? '', '.php');

    // An account archived (or deleted) by the Super Admin loses access at once, even in a session already open
    try {
        $st = $pdo->prepare("SELECT AccountStatus,GPA,Role,AuthVersion,ProviderAccessStatus,ProviderAccessUntil FROM users WHERE UserID = ?");
        $st->execute([$_SESSION['user_id'] ?? 0]);
        $account = $st->fetch(PDO::FETCH_ASSOC);
        $account_status = $account ? $account['AccountStatus'] : false;
    } catch (PDOException $e) { $account_status = 'Active'; $account = null; }
    if ($account_status === false || $account_status === 'Archived') {
        endSessionAndRedirect($pdo, $script, 'Signed Out (Account Archived)',
            $account_status === false ? 'The account no longer exists; its open session was ended.' : 'The account is archived; its open session was ended.',
            'Your account has been archived, so you can no longer use ScholarLink. Please contact the OSSD if you think this is a mistake.');
    }

    if ($account && ($providerBlocked = providerAccessMessage($account))) {
        if (($account['ProviderAccessStatus'] ?? 'Active') === 'Active') {
            $pdo->prepare("UPDATE users SET ProviderAccessStatus='Expired',AuthVersion=AuthVersion+1 WHERE UserID=?")->execute([$_SESSION['user_id']]);
        }
        endSessionAndRedirect($pdo, $script, 'Signed Out (Provider Access Revoked)', $providerBlocked, $providerBlocked);
    }
    if ($account && isset($_SESSION['auth_version']) && (int)$_SESSION['auth_version'] !== (int)$account['AuthVersion']) {
        endSessionAndRedirect($pdo, $script, 'Signed Out (Access Revoked)', 'The account security version changed; its open session was immediately revoked.', 'Your access or credentials changed. Please sign in again.');
    }
    if ($account && !isset($_SESSION['auth_version'])) $_SESSION['auth_version'] = (int)$account['AuthVersion'];

    if (isset($_SESSION['login_started_at']) && time() - (int)$_SESSION['login_started_at'] > absoluteSessionTimeoutSeconds($pdo)) {
        endSessionAndRedirect($pdo, $script, 'Absolute Session Expired', 'The maximum signed-in session lifetime was reached.', 'Your secure session has expired. Please sign in again.');
    }

    if (isset($_SESSION['last_activity']) && time() - $_SESSION['last_activity'] > sessionTimeoutSeconds($pdo)) {
        endSessionAndRedirect($pdo, $script, 'Auto Logout',
            'User session expired after ' . intdiv(sessionTimeoutSeconds($pdo), 60) . ' minutes of inactivity.',
            'For your security, you have been automatically logged out due to inactivity.');
    }
    if (!in_array($script, SESSION_PASSIVE_SCRIPTS, true)) $_SESSION['last_activity'] = time();

    // Students without a GWA (e.g. accounts the Super Admin created) must upload their Report of Grades first
    if (($_SESSION['role'] ?? '') === 'Student' && $account && $account['GPA'] === null) {
        requireGradesFirst($script);
    }
    // A new semester: every student uploads their COR for it before using ScholarLink (includes/semester.php)
    if (($_SESSION['role'] ?? '') === 'Student' && $account) {
        require_once __DIR__ . '/semester.php';
        if (studentNeedsCor($pdo, (int) $_SESSION['user_id'])) requireSemesterCorFirst($script);
    }
}

// Pages and actions a student can't use until student/semester_cor.php has their COR for the new semester
const COR_WALL_OPEN = ['semester_cor', 'complete_grades'];
const COR_WALL_ACTIONS = ['process_application', 'process_crud', 'upload_requirement', 'process_upload', 'process_renewal', 'process_program_shift', 'process_appeal', 'process_vault_link', 'process_profile', 'process_profile_request', 'process_chat'];

function requireSemesterCorFirst(string $script): void {
    $folder = basename(dirname($_SERVER['SCRIPT_NAME'] ?? ''));
    $walled = ($folder === 'student' && !in_array($script, COR_WALL_OPEN, true)) || ($folder === 'actions' && in_array($script, COR_WALL_ACTIONS, true));
    if (!$walled) return;
    $wants_json = stripos($_SERVER['HTTP_ACCEPT'] ?? '', 'application/json') !== false || ($_SERVER['HTTP_X_REQUESTED_WITH'] ?? '') === 'XMLHttpRequest';
    if ($wants_json || headers_sent()) {
        if (!headers_sent()) { http_response_code(403); header('Content-Type: application/json'); }
        echo json_encode(['success' => false, 'error' => 'Upload your Certificate of Registration for the new semester first.', 'redirect' => appBaseUrl() . '/student/semester_cor.php']);
        exit();
    }
    header('Location: ' . appBaseUrl() . '/student/semester_cor.php');
    exit();
}

// Pages and actions a student without a GWA can't use until student/complete_grades.php has read their ROG
const GWA_WALL_ACTIONS = ['process_application', 'upload_requirement', 'process_renewal', 'process_program_shift'];

function requireGradesFirst(string $script): void {
    $folder = basename(dirname($_SERVER['SCRIPT_NAME'] ?? ''));
    $walled = ($folder === 'student' && $script !== 'complete_grades') || ($folder === 'actions' && in_array($script, GWA_WALL_ACTIONS, true));
    if (!$walled) return;

    $wants_json = stripos($_SERVER['HTTP_ACCEPT'] ?? '', 'application/json') !== false
        || ($_SERVER['HTTP_X_REQUESTED_WITH'] ?? '') === 'XMLHttpRequest';
    if ($wants_json || headers_sent()) {
        if (!headers_sent()) { http_response_code(403); header('Content-Type: application/json'); }
        echo json_encode(['success' => false, 'error' => 'Upload your Report of Grades first so we can record your GWA.', 'redirect' => appBaseUrl() . '/student/complete_grades.php']);
        exit();
    }
    header('Location: ' . appBaseUrl() . '/student/complete_grades.php');
    exit();
}

// Ends the session (logged in the audit trail) and sends the user to their login page with $message
function endSessionAndRedirect(PDO $pdo, string $script, string $action, string $log, string $message): void {
    $role = $_SESSION['role'] ?? '';
    try {
        $pdo->prepare("INSERT INTO audit_log (UserID, ActionPerformed, ActionDate, Description, IPAddress) VALUES (?, ?, NOW(), ?, ?)")
            ->execute([$_SESSION['user_id'] ?? null, $action, $log, $_SERVER['REMOTE_ADDR'] ?? 'Unknown']);
    } catch (PDOException $e) { }

    // Wipe the user's data but keep the session just long enough to carry the message
    session_unset();
    if (!headers_sent()) session_regenerate_id(true);
    $_SESSION['error'] = $message;
    $login_page = ($role === 'Student' ? 'student_login.php' : 'admin_login.php');
    $base = appBaseUrl();

    // Background / AJAX calls get JSON; pages and forms are sent to the login screen
    $wants_json = stripos($_SERVER['HTTP_ACCEPT'] ?? '', 'application/json') !== false
        || ($_SERVER['HTTP_X_REQUESTED_WITH'] ?? '') === 'XMLHttpRequest'
        || in_array($script, SESSION_PASSIVE_SCRIPTS, true)
        || stripos($_SERVER['CONTENT_TYPE'] ?? '', 'application/json') !== false;
    if ($wants_json) {
        http_response_code(401);
        header('Content-Type: application/json');
        echo json_encode(['success' => false, 'session_expired' => true, 'error' => $message, 'redirect' => "$base/$login_page"]);
        exit();
    }
    echo "<script>sessionStorage.removeItem('scholarlink_chat_history'); window.location.replace('$base/$login_page');</script>";
    exit();
}

// Sign-in is refused for archived accounts (password, Google and the 2FA step all check this)
function accountArchivedMessage(array $user): ?string {
    $archived = ($user['AccountStatus'] ?? 'Active') === 'Archived'
        ? 'This account has been archived and can no longer sign in. Please contact the OSSD if you think this is a mistake.'
        : null;
    return $archived ?: providerAccessMessage($user);
}

// ---------- Two-factor authentication (admins) ----------
// Holds the signed-in user in $_SESSION['pending_2fa'] until the emailed code is entered
function startTwoFactor(PDO $pdo, array $user, string $portal_label): bool {
    require_once __DIR__ . '/email_config.php';
    $code = (string) random_int(100000, 999999);
    $_SESSION['pending_2fa'] = [
        'user_id' => (int) $user['UserID'], 'portal' => $portal_label,
        'code_hash' => password_hash($code, PASSWORD_DEFAULT), 'expires' => time() + TWO_FA_CODE_LIFETIME,
        'attempts' => 0, 'sent_at' => time(), 'email' => $user['Email'],
        'identifier' => $user['Username'] ?: $user['Email'],
    ];
    return sendLoginCodeEmail($user['Email'], $user['FirstName'], $code);
}

// Signs the user in for real (after the password, and the code when 2FA is on)
function completeLogin(PDO $pdo, array $user, string $portal_label, string $method = '', string $identifier = ''): void {
    clearLoginFailures($pdo, $identifier !== '' ? $identifier : ($user['Username'] ?: $user['Email']), (int)$user['UserID']);
    session_regenerate_id(true);
    unset($_SESSION['pending_2fa'], $_SESSION['csrf_token']);   // a new security token for the new sign-in
    $_SESSION['logged_in']  = true;
    $_SESSION['user_id']    = $user['UserID'];
    $_SESSION['username']   = $user['Username'];
    $_SESSION['role']       = $user['Role'];
    $_SESSION['first_name'] = $user['FirstName'];
    $_SESSION['last_name']  = $user['LastName'];
    $_SESSION['email']      = $user['Email'];
    $_SESSION['last_activity'] = time();
    $_SESSION['login_started_at'] = time();
    $_SESSION['auth_version'] = (int)($user['AuthVersion'] ?? 1);
    logAudit($pdo, $user['UserID'], 'Login', $user['FirstName'] . ' ' . $user['LastName'] . ' logged in as ' . $user['Role'] . ' via ' . $portal_label . $method);
}

// The site's web path (e.g. /scholarlink), wherever the current script sits
function appBaseUrl(): string {
    $root = rtrim(str_replace('\\', '/', (string) realpath($_SERVER['DOCUMENT_ROOT'] ?? '')), '/');
    $app = str_replace('\\', '/', (string) realpath(__DIR__ . '/..'));
    return ($root !== '' && stripos($app, $root) === 0) ? substr($app, strlen($root)) : '';
}

// ✨ TYPED BACKUP CODE for password links (e.g. K7F2-9QXD): emailed next to the link, so the user can still finish on
// reset_code.php if the link's address no longer opens (e.g. this PC's IP changed). The code is derived from the
// reset token, so it lives and dies with the link: used, replaced by a newer request, or expired.
const RESET_CODE_ALPHABET = '23456789ABCDEFGHJKMNPQRSTUVWXYZ';   // no 0/O, 1/I/L mix-ups
const RESET_CODE_MAX_TRIES = 8;                                   // wrong codes per address per 15 minutes

function resetTokenHash(string $token): string {
    return hash('sha256', $token);
}

function resetCodeSecret(): string {
    static $secret = null;
    if ($secret === null) {
        $env = is_file(__DIR__ . '/../.env') ? (@parse_ini_file(__DIR__ . '/../.env') ?: []) : [];
        $secret = trim((string) ($env['RESET_CODE_SECRET'] ?? getenv('RESET_CODE_SECRET') ?: $env['BACKUP_ENCRYPTION_KEY'] ?? $env['GOOGLE_CLIENT_SECRET'] ?? ''));
        if ($secret === '') $secret = 'scholarlink-reset-code';
    }
    return $secret;
}

function resetCodeFromHash(string $token_hash): string {
    $bytes = hash_hmac('sha256', $token_hash, resetCodeSecret(), true);
    $code = '';
    for ($i = 0; $i < 8; $i++) $code .= RESET_CODE_ALPHABET[ord($bytes[$i]) % strlen(RESET_CODE_ALPHABET)];
    return substr($code, 0, 4) . '-' . substr($code, 4);
}

function resetCodeFor(string $token): string {
    return resetCodeFromHash(resetTokenHash($token));
}

// The stored reset-token hash a typed code belongs to, or null
function findResetTokenByCode(PDO $pdo, string $typed): ?string {
    $typed = strtoupper(preg_replace('/[^A-Za-z0-9]/', '', $typed));
    if (strlen($typed) !== 8) return null;
    $rows = $pdo->query("SELECT ResetToken FROM users WHERE ResetToken IS NOT NULL AND ResetTokenExpire > NOW()")->fetchAll(PDO::FETCH_COLUMN);
    foreach ($rows as $stored_hash) {
        if (hash_equals(str_replace('-', '', resetCodeFromHash($stored_hash)), $typed)) return $stored_hash;
    }
    return null;
}

// Safe same-host redirect helper (prevents open redirects via spoofed HTTP_REFERER)
function safeRedirectUrl(?string $candidate, string $fallback): string {
    $url = trim((string) $candidate);
    if ($url === '' || preg_match('/[\r\n]/', $url)) return $fallback;
    $cand_host = parse_url($url, PHP_URL_HOST);
    $curr_host = parse_url('http://' . ($_SERVER['HTTP_HOST'] ?? ''), PHP_URL_HOST);
    if ($cand_host !== null && $curr_host !== null && strcasecmp((string) $cand_host, (string) $curr_host) === 0) {
        return $url;
    }
    return $fallback;
}

// Neutralize spreadsheet formula injection (=, +, -, @) in exported CSV/Excel cells
function csvSafeValue($value) {
    if (!is_string($value) || $value === '') return $value;
    if (preg_match('/^[\t\r\n]*[=+\-@]/', $value)) return "'" . $value;
    return $value;
}

function csvSafeRow(array $row): array {
    return array_map('csvSafeValue', $row);
}

// ✨ CSRF PROTECTION: stops other websites from submitting forms as a signed-in user.
// Every session gets one secret token. csrfHead() (called by themeHead) prints it and a small script that attaches it
// to every POST form and every same-site fetch/XHR, so pages need no changes. enforceCsrf() (called by db_connect.php
// on every request) refuses a signed-in user's POST without the right token.
function csrfToken(): string {
    if (session_status() !== PHP_SESSION_ACTIVE) return '';
    if (empty($_SESSION['csrf_token'])) $_SESSION['csrf_token'] = bin2hex(random_bytes(32));
    return $_SESSION['csrf_token'];
}

function csrfHead(): void {
    static $printed = false;
    $token = csrfToken();
    if ($printed || $token === '') return;
    $printed = true;
    ?>
    <meta name="csrf-token" content="<?= htmlspecialchars($token) ?>">
    <script>
    (function () {
        const token = document.querySelector('meta[name="csrf-token"]').content;
        const sameSite = url => { try { return new URL(url, location.href).origin === location.origin; } catch (e) { return false; } };
        // getAttribute: many forms have inputs named "action", which hide form.action
        const stamp = form => {
            if (!(form instanceof HTMLFormElement) || (form.getAttribute('method') || 'get').toLowerCase() !== 'post') return;
            if (!sameSite(form.getAttribute('action') || location.href)) return;
            let input = form.querySelector('input[name="csrf_token"]');
            if (!input) { input = document.createElement('input'); input.type = 'hidden'; input.name = 'csrf_token'; form.appendChild(input); }
            input.value = token;
        };
        document.addEventListener('submit', e => stamp(e.target), true);
        const nativeSubmit = HTMLFormElement.prototype.submit;   // form.submit() fires no submit event
        HTMLFormElement.prototype.submit = function () { stamp(this); return nativeSubmit.call(this); };

        const nativeFetch = window.fetch;
        window.fetch = function (input, init = {}) {
            const url = typeof input === 'string' || input instanceof URL ? String(input) : (input && input.url) || '';
            const method = (init.method || (input instanceof Request ? input.method : 'GET')).toUpperCase();
            if (!['GET', 'HEAD'].includes(method) && sameSite(url)) {
                const headers = new Headers(init.headers || (input instanceof Request ? input.headers : undefined));
                headers.set('X-CSRF-Token', token);
                init = Object.assign({}, init, { headers });
            }
            return nativeFetch.call(this, input, init);
        };
        const nativeOpen = XMLHttpRequest.prototype.open, nativeSend = XMLHttpRequest.prototype.send;
        XMLHttpRequest.prototype.open = function (method, url) {
            this._csrf = !/^(GET|HEAD)$/i.test(method) && sameSite(url);
            return nativeOpen.apply(this, arguments);
        };
        XMLHttpRequest.prototype.send = function () {
            if (this._csrf) this.setRequestHeader('X-CSRF-Token', token);
            return nativeSend.apply(this, arguments);
        };
    })();
    </script>
    <?php
}

function enforceCsrf(PDO $pdo): void {
    if (($_SERVER['REQUEST_METHOD'] ?? 'GET') !== 'POST' || PHP_SAPI === 'cli') return;
    if (session_status() !== PHP_SESSION_ACTIVE || empty($_SESSION['logged_in'])) return;   // nothing to act on behalf of
    // An upload over post_max_size arrives with empty $_POST/$_FILES on form posts: let the page report the size.
    // Never skip CSRF for JSON or text/plain php://input requests (which always leave $_POST and $_FILES empty).
    $content_type = strtolower((string) ($_SERVER['CONTENT_TYPE'] ?? ''));
    $is_form_post = str_starts_with($content_type, 'multipart/form-data') || str_starts_with($content_type, 'application/x-www-form-urlencoded');
    if ($is_form_post && empty($_POST) && empty($_FILES) && (int) ($_SERVER['CONTENT_LENGTH'] ?? 0) > 0) return;

    $sent = $_POST['csrf_token'] ?? $_SERVER['HTTP_X_CSRF_TOKEN'] ?? '';
    $expected = $_SESSION['csrf_token'] ?? '';
    if ($expected !== '' && is_string($sent) && hash_equals($expected, $sent)) return;

    $script = basename($_SERVER['SCRIPT_NAME'] ?? '', '.php');
    logAudit($pdo, $_SESSION['user_id'] ?? null, 'Blocked Request',
        "A submission to $script was refused: its security token was " . ($sent === '' ? 'missing' : 'wrong') . ' (possible forged request from another site)');
    $message = 'For your security, that action was blocked because the page had expired. Please reload the page and try again.';

    $wants_json = !empty($_SERVER['HTTP_X_CSRF_TOKEN']) || ($_SERVER['HTTP_X_REQUESTED_WITH'] ?? '') === 'XMLHttpRequest'
        || stripos($_SERVER['HTTP_ACCEPT'] ?? '', 'application/json') !== false || !empty($_SERVER['HTTP_SEC_FETCH_MODE']) && $_SERVER['HTTP_SEC_FETCH_MODE'] !== 'navigate';
    if ($wants_json) {
        http_response_code(403);
        header('Content-Type: application/json');
        echo json_encode(['success' => false, 'error' => $message]);
        exit();
    }
    $_SESSION['error'] = $message;
    $back = $_SERVER['HTTP_REFERER'] ?? '';
    if (parse_url($back, PHP_URL_HOST) !== parse_url('http://' . ($_SERVER['HTTP_HOST'] ?? ''), PHP_URL_HOST)) {
        $back = appBaseUrl() . '/' . (dashboardFor($_SESSION['role'] ?? '') ?? 'index.php');
    }
    header('Location: ' . $back);
    exit();
}

// "?scholarship_id=N" when the page that sent a form was limited to one scholarship (Evaluation Center tabs)
function keepScholarshipScope(): string {
    return preg_match('/[?&]scholarship_id=(\d+)/', $_SERVER['HTTP_REFERER'] ?? '', $m) ? '?scholarship_id=' . $m[1] : '';
}

// The signed-in admin's Manage Applications: 'tab=waitlist' picks a tab, 'review=workflow_tasks.php' opens that Evaluation Center tab
function manageApplicationsUrl(string $query = ''): string {
    $folders = ['Internal_Admin' => 'internal_admin', 'External_Admin' => 'external_admin', 'Super_Admin' => 'super_admin'];
    $folder = $folders[$_SESSION['role'] ?? ''] ?? 'super_admin';
    return '../' . $folder . '/manage_applications.php' . ($query !== '' ? '?' . $query : '');
}

// Full address for links in emails (e.g. http://192.168.1.36/scholarlink), so they open on the recipient's device.
// A "localhost" address only works on this PC, so it is swapped for LAN_URL in .env, or else this PC's
// network (LAN) address. Any other address (the live domain, or an IP someone browsed with) is kept as is.
function appPublicUrl(): string {
    $env = is_file(__DIR__ . '/../.env') ? (@parse_ini_file(__DIR__ . '/../.env') ?: []) : [];
    $app_url = trim((string) ($env['APP_URL'] ?? ''));
    $app_host = strtolower((string) (parse_url($app_url, PHP_URL_HOST) ?? ''));
    if ($app_url !== '' && !in_array($app_host, ['', 'localhost', '127.0.0.1', '::1'], true)) {
        return rtrim($app_url, '/');
    }
    if (!empty($env['LAN_URL'])) return rtrim((string) $env['LAN_URL'], '/');

    $scheme = (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off') ? 'https://' : 'http://';
    $port = preg_match('/:(\d+)$/', (string) ($_SERVER['HTTP_HOST'] ?? ''), $m) ? ':' . $m[1] : '';
    $ip = lanAddress();
    if ($ip !== null) {
        return $scheme . $ip . $port . appBaseUrl();
    }
    return $app_url !== '' ? rtrim($app_url, '/') : ($scheme . 'localhost' . $port . appBaseUrl());
}

// This PC's address on the local network: the one Windows uses for its default route (Wi-Fi/Ethernet),
// found by opening a UDP socket (no data is sent). Falls back to the host name lookup.
function lanAddress(): ?string {
    $sock = @stream_socket_client('udp://8.8.8.8:53', $errno, $errstr, 1);
    if ($sock) {
        $name = stream_socket_get_name($sock, false);
        fclose($sock);
        $ip = $name ? preg_replace('/:\d+$/', '', $name) : '';
        if (filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4) && !str_starts_with($ip, '127.')) return $ip;
    }
    $ip = gethostbyname(gethostname());
    return (filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4) && !str_starts_with($ip, '127.')) ? $ip : null;
}

function dashboardFor(string $role): ?string {
    return ['Student' => 'student/dashboard.php', 'Internal_Admin' => 'internal_admin/dashboard.php',
            'External_Admin' => 'external_admin/dashboard.php', 'Super_Admin' => 'super_admin/dashboard.php'][$role] ?? null;
}

// Shows "a****@gmail.com" on the code screen
function maskEmail(string $email): string {
    [$name, $domain] = array_pad(explode('@', $email, 2), 2, '');
    return mb_substr($name, 0, 1) . str_repeat('*', max(2, mb_strlen($name) - 1)) . '@' . $domain;
}
