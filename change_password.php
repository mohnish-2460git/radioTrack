<?php
require_once __DIR__ . '/includes/auth.php';

/**
 * Change password. Only for LOGGED-IN users, so the login is the proof of identity
 * and no "current password" field is needed.
 * Logged-out visitors are sent to the login page first, then brought back here.
 */
if (!is_logged_in()) {
    redirect('login.php?next=change_password');
}
require_login();   // idle timeout; first-time users are allowed to stay on this page

$user    = current_user();
$forced  = !empty($user['must_change_password']);   // first login with a temporary password
$errors  = [];
$success = '';

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    csrf_verify();

    $new     = $_POST['new_password'] ?? '';
    $confirm = $_POST['confirm_password'] ?? '';

    $stmt = $pdo->prepare('SELECT password_hash FROM users WHERE user_id = ?');
    $stmt->execute([$user['user_id']]);
    $hash = $stmt->fetchColumn();

    if (!$hash) {
        $errors[] = 'Account not found.';
    } elseif (password_verify($new, $hash)) {
        // The new password must not be the one already stored (the temporary password on first login)
        $errors[] = $forced
            ? 'New password cannot be the same as the temporary password.'
            : 'New password must be different from your current password.';
    }

    // Strength + confirmation rules (third argument is unused here, so pass an empty string)
    $errors = array_merge($errors, password_rule_errors($new, $confirm, ''));

    if (!$errors) {
        $pdo->prepare('UPDATE users SET password_hash = ?, must_change_password = 0 WHERE user_id = ?')
            ->execute([password_hash($new, PASSWORD_DEFAULT), $user['user_id']]);

        $_SESSION['user']['must_change_password'] = false;   // stops the redirect loop
        session_regenerate_id(true);

        if ($forced) {
            redirect('dashboard.php');   // first login finished
        }
        $success = 'Password changed successfully.';
    }
}

$pageTitle = 'Change Password';
require __DIR__ . '/includes/header.php';
?>
    <link rel="stylesheet" href="style.css">
<section class="auth-card">
    <h1>Change Password</h1>

    <?php if ($forced): ?>
        <p class="alert alert-info" role="alert">
            Welcome! This is your first login. For security, you must change your temporary
            password before you can use the system.
        </p>
    <?php endif; ?>

    <?php if ($errors): ?>
        <div class="alert alert-error" role="alert">
            <ul>
                <?php foreach ($errors as $err): ?>
                    <li><?= e($err) ?></li>
                <?php endforeach; ?>
            </ul>
        </div>
    <?php endif; ?>
    <?php if ($success): ?>
        <p class="alert alert-success" role="status"><?= e($success) ?></p>
    <?php endif; ?>

    <form method="post" action="change_password.php<?= $forced ? '?force=1' : '' ?>" novalidate>
        <?= csrf_field() ?>

        <label for="new_password">New password</label>
        <input type="password" id="new_password" name="new_password"
               autocomplete="new-password" minlength="8" required autofocus>
        <small>At least 8 characters, with an uppercase letter, a lowercase letter and a number.</small>

        <label for="confirm_password">Confirm new password</label>
        <input type="password" id="confirm_password" name="confirm_password"
               autocomplete="new-password" required>

        <button type="submit">Change Password</button>
    </form>
</section>

<?php require __DIR__ . '/includes/footer.php'; ?>