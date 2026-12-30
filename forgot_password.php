<?php
require_once __DIR__ . '/includes/auth.php';

// Logged-in users already have change_password.php
if (is_logged_in()) {
    redirect('change_password.php');
}

$error = '';
$sent  = false;
$email = '';

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    csrf_verify();
    $email = trim($_POST['email'] ?? '');

    // Basic rate limit per browser session: 5 requests per 10 minutes
    $now = time();
    if (($_SESSION['forgot_window'] ?? 0) < $now - 600) {
        $_SESSION['forgot_window'] = $now;
        $_SESSION['forgot_count']  = 0;
    }
    $_SESSION['forgot_count'] = ($_SESSION['forgot_count'] ?? 0) + 1;

    if ($_SESSION['forgot_count'] > 5) {
        $error = 'Too many requests. Please try again in a few minutes.';
    } elseif (!filter_var($email, FILTER_VALIDATE_EMAIL)) {
        $error = 'Please enter a valid email address.';
    } else {
        // Only flags the account for the admin. Nothing is changed and no password is revealed.
        $pdo->prepare(
            'UPDATE users u
             JOIN staff s ON s.user_id = u.user_id
             SET u.reset_requested_at = NOW()
             WHERE u.email = ? AND s.status = "active"'
        )->execute([$email]);

        // Same message whether or not the email exists, so nobody can find out which emails are registered
        $sent = true;
    }
}

$pageTitle = 'Forgot Password';
require __DIR__ . '/includes/header.php';
?>

<section class="auth-card">
    <link rel="stylesheet" href="style.css">
    <h1>Forgot Password</h1>

    <?php if ($sent): ?>
        <p class="alert alert-success" role="status">
            Request received. If that email belongs to an active staff account, the administrator
            has been notified. Please contact the administrator to receive your new temporary password.
            You will be asked to change it when you log in.
        </p>
        <p class="hint"><a href="login.php">Back to login</a></p>
    <?php else: ?>
        <p>Enter your registered email. The administrator will be notified and will issue you a new temporary password.</p>

        <?php if ($error): ?>
            <p class="alert alert-error" role="alert"><?= e($error) ?></p>
        <?php endif; ?>

        <form method="post" action="forgot_password.php" novalidate>
            <?= csrf_field() ?>

            <label for="email">Email</label>
            <input type="email" id="email" name="email" value="<?= e($email) ?>"
                   autocomplete="username" required autofocus>

            <button type="submit">Request Password Reset</button>
        </form>

        <p class="hint"><a href="login.php">Back to login</a></p>
    <?php endif; ?>
</section>

<?php require __DIR__ . '/includes/footer.php'; ?>