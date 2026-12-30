<?php
require_once __DIR__ . '/includes/auth.php';

// Only one destination is allowed (a fixed whitelist, so this cannot be abused as an open redirect)
$next = (($_GET['next'] ?? '') === 'change_password') ? 'change_password' : '';

// Already logged in? Go straight on.
if (is_logged_in()) {
    redirect($next ? 'change_password.php' : 'dashboard.php');
}

$error = '';
$email = '';

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    csrf_verify();

    $email    = trim($_POST['email'] ?? '');
    $password = $_POST['password'] ?? '';

    // Server-side validation (never trust the browser)
    if ($email === '' || $password === '') {
        $error = 'Please enter your email and password.';
    } elseif (!filter_var($email, FILTER_VALIDATE_EMAIL)) {
        $error = 'Please enter a valid email address.';
    } else {
        [$ok, $message] = attempt_login($pdo, $email, $password);

        if ($ok) {
            if (!empty($_SESSION['user']['must_change_password'])) {
                redirect('change_password.php?force=1');   // first login
            }
            redirect($next ? 'change_password.php' : 'dashboard.php');
        }
        $error = $message;
    }
}

$pageTitle = 'Login';
require __DIR__ . '/includes/header.php';
?>
<link rel="stylesheet" href="style.css">
<section class="auth-card">
    <h1>Staff Login</h1>

    <?php if ($next && !$error): ?>
        <p class="alert alert-info" role="status">Please log in first. You will then be taken to the change password page.</p>
    <?php endif; ?>
    <?php if (!empty($_GET['timeout'])): ?>
        <p class="alert alert-info" role="alert">You were logged out due to inactivity. Please log in again.</p>
    <?php endif; ?>
    <?php if (!empty($_GET['inactive'])): ?>
        <p class="alert alert-error" role="alert">Your account has been deactivated. Contact the administrator.</p>
    <?php endif; ?>
    <?php if (!empty($_GET['loggedout'])): ?>
        <p class="alert alert-success" role="status">You have been logged out.</p>
    <?php endif; ?>
    <?php if ($error): ?>
        <p class="alert alert-error" role="alert"><?= e($error) ?></p>
    <?php endif; ?>

    <form method="post" action="login.php<?= $next ? '?next=change_password' : '' ?>" novalidate>
        <?= csrf_field() ?>

        <label for="email">Email</label>
        <input type="email" id="email" name="email" value="<?= e($email) ?>"
               autocomplete="username" required autofocus>

        <label for="password">Password</label>
        <input type="password" id="password" name="password"
               autocomplete="current-password" required>

        <button type="submit">Login</button>
    </form>

    <p class="hint"><a href="forgot_password.php">Forgot password?</a></p>

    <p class="hint">Accounts are created by the administrator. Contact your station manager if you need access.</p>
</section>

<?php require __DIR__ . '/includes/footer.php'; ?>