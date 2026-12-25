<?php

require_once __DIR__ . '/conn.php';

define('BASE_URL', '/radioTrack');          // change if your folder name differs
define('SESSION_TIMEOUT', 30 * 60);        // auto-logout after 30 min idle
define('MAX_LOGIN_ATTEMPTS', 5);
define('LOCKOUT_SECONDS', 5 * 60);

//Session Setup
if (session_status() === PHP_SESSION_NONE) {
    session_set_cookie_params([
        'lifetime' => 0,
        'path'     => '/',
        'httponly' => true,       // JavaScript cannot read the session cookie
        'samesite' => 'Lax',
    ]);
    session_start();
}


/** Escape output to prevent XSS. Use on EVERY value printed in HTML: <?= e($x) ?> */
function e($value): string
{
    return htmlspecialchars((string)$value, ENT_QUOTES, 'UTF-8');
}

function redirect(string $path): void
{
    header('Location: ' . BASE_URL . '/' . ltrim($path, '/'));
    exit;
}

//CSRF Protection

function csrf_token(): string
{
    if (empty($_SESSION['csrf_token'])) {
        $_SESSION['csrf_token'] = bin2hex(random_bytes(32));
    }
    return $_SESSION['csrf_token'];
}

/** Put inside every POST form: <?= csrf_field() ?> */
function csrf_field(): string
{
    return '<input type="hidden" name="csrf_token" value="' . e(csrf_token()) . '">';
}

// Call at the top of every action file that handles a POST. 
function csrf_verify(): void
{
    $sent = $_POST['csrf_token'] ?? '';
    if (!hash_equals($_SESSION['csrf_token'] ?? '', $sent)) {
        http_response_code(403);
        exit('Invalid request (CSRF check failed).');
    }
}

// Login state 
function is_logged_in(): bool
{
    return isset($_SESSION['user']);
}

//Returns the logged-in user array or null. Keys: user_id, email, role, staff_id, full_name 
function current_user(): ?array
{
    return $_SESSION['user'] ?? null;
}

function has_role(string ...$roles): bool
{
    return is_logged_in() && in_array($_SESSION['user']['role'], $roles, true);
}

// Block guests. Also handles idle timeout and forced password change. 
function require_login(): void
{
    if (!is_logged_in()) {
        redirect('login.php');
    }

    // Idle timeout
    if (isset($_SESSION['last_activity']) && (time() - $_SESSION['last_activity']) > SESSION_TIMEOUT) {
        logout_user();
        redirect('login.php?timeout=1');
    }
    $_SESSION['last_activity'] = time();

    // First login: force password change (profile.php must allow this flag)
$page = basename($_SERVER['SCRIPT_NAME']);
if (!empty($_SESSION['user']['must_change_password'])
    && !in_array($page, ['change_password.php', 'logout.php'], true)) {
    redirect('change_password.php?force=1');
}
}

// Allow only the listed roles. Example: require_role('admin', 'producer'); 
function require_role(string ...$roles): void
{
    require_login();
    if (!has_role(...$roles)) {
        http_response_code(403);
        exit('Access denied. You do not have permission to view this page.');
    }
}

// Login / logout


 // Try to log in. Returns [true, ''] on success or [false, 'error message'].

function login_lock_message(): ?string
{
    $lockedUntil = $_SESSION['locked_until'] ?? 0;
    if ($lockedUntil > time()) {
        $mins = (int)ceil(($lockedUntil - time()) / 60);
        return "Too many failed attempts. Try again in {$mins} minute(s).";
    }
    return null;
}

function register_failed_attempt(): void
{
    $_SESSION['login_attempts'] = ($_SESSION['login_attempts'] ?? 0) + 1;
    if ($_SESSION['login_attempts'] >= MAX_LOGIN_ATTEMPTS) {
        $_SESSION['locked_until']   = time() + LOCKOUT_SECONDS;
        $_SESSION['login_attempts'] = 0;
    }
}

function clear_failed_attempts(): void
{
    $_SESSION['login_attempts'] = 0;
    unset($_SESSION['locked_until']);
}
   
function find_user_by_credentials(PDO $pdo, string $email, string $password): ?array
{
    $stmt = $pdo->prepare(
        'SELECT u.user_id, u.email, u.password_hash, u.role, u.must_change_password,
                s.staff_id, s.full_name, s.status
         FROM users u
         LEFT JOIN staff s ON s.user_id = u.user_id
         WHERE u.email = ? LIMIT 1'
    );
    $stmt->execute([$email]);
    $user = $stmt->fetch();

    $dummyHash = '$2y$10$usesomesillystringforsaleuOi5a7Zs0yq5wH0V0m3T5Yw9sZ1u6e';
    $valid = password_verify($password, $user['password_hash'] ?? $dummyHash);

    return ($user && $valid) ? $user : null;
}
function password_rule_errors(string $new, string $confirm, string $current): array
{
    $errors = [];
    if (strlen($new) < 8 || !preg_match('/[A-Z]/', $new)
        || !preg_match('/[a-z]/', $new) || !preg_match('/[0-9]/', $new)) {
        $errors[] = 'New password must be at least 8 characters and include an uppercase letter, a lowercase letter and a number.';
    }
    if ($new !== $confirm) {
        $errors[] = 'New password and confirmation do not match.';
    }
    if ($new !== '' && $new === $current) {
        $errors[] = 'New password cannot be the same as the current password.';
    }
    return $errors;
}
function attempt_login(PDO $pdo, string $email, string $password): array
{
    if ($msg = login_lock_message()) {
        return [false, $msg];
    }

    $user = find_user_by_credentials($pdo, $email, $password);

    if (!$user) {
        register_failed_attempt();
        return [false, 'Invalid email or password.'];
    }

    // Deactivated staff cannot log in (admin/producer have no staff row, so status is null)
    if ($user['status'] === 'inactive') {
        return [false, 'This account has been deactivated. Contact the administrator.'];
    }
    // Success
   session_regenerate_id(true);   // prevents session fixation
    clear_failed_attempts();
    $_SESSION['last_activity'] = time();
    $_SESSION['user'] = [
        'user_id'              => (int)$user['user_id'],
        'email'                => $user['email'],
        'role'                 => $user['role'],
        'staff_id'             => $user['staff_id'] !== null ? (int)$user['staff_id'] : null,
        'full_name'            => $user['full_name'] ?? ucfirst($user['role']),
        'must_change_password' => (bool)$user['must_change_password'],
    ];

    // Upgrade hash automatically if PHP's default algorithm improves
    if (password_needs_rehash($user['password_hash'], PASSWORD_DEFAULT)) {
        $pdo->prepare('UPDATE users SET password_hash = ? WHERE user_id = ?')
            ->execute([password_hash($password, PASSWORD_DEFAULT), $user['user_id']]);
    }

    return [true, ''];
}

function logout_user(): void
{
    $_SESSION = [];
    if (ini_get('session.use_cookies')) {
        $p = session_get_cookie_params();
        setcookie(session_name(), '', time() - 42000, $p['path'], $p['domain'], $p['secure'], $p['httponly']);
    }
    session_destroy();
}