<?php
require_once __DIR__ . '/includes/auth.php';
require_login();   // first-time users are redirected to change_password.php before they get here

$user    = current_user();
$errors  = [];
$success = '';

/** Load account + staff details. Admin/producer have no staff row, so staff fields are NULL. */
function load_profile(PDO $pdo, int $userId): array
{
    $stmt = $pdo->prepare(
        'SELECT u.email, u.role, s.staff_id, s.full_name, s.phone, s.staff_type,
                s.experience_level, s.years_experience, s.skills
         FROM users u
         LEFT JOIN staff s ON s.user_id = u.user_id
         WHERE u.user_id = ?'
    );
    $stmt->execute([$userId]);
    return $stmt->fetch();
}

$profile  = load_profile($pdo, $user['user_id']);
$hasStaff = $profile['staff_id'] !== null;

$form = [
    'full_name' => $profile['full_name'] ?? '',
    'phone'     => $profile['phone'] ?? '',
    'skills'    => $profile['skills'] ?? '',
];

if ($hasStaff && $_SERVER['REQUEST_METHOD'] === 'POST') {
    csrf_verify();

    // Staff can edit name, phone and skills only. Staff type and experience level are admin-controlled.
    $form['full_name'] = trim($_POST['full_name'] ?? '');
    $form['phone']     = trim($_POST['phone'] ?? '');
    $form['skills']    = trim($_POST['skills'] ?? '');

    if ($form['full_name'] === '' || mb_strlen($form['full_name']) > 100) {
        $errors[] = 'Full name is required (maximum 100 characters).';
    }
    if (!preg_match('/^[0-9+\-\s]{8,20}$/', $form['phone'])) {
        $errors[] = 'Enter a valid phone number (8 to 20 digits; + and - are allowed).';
    }
    if (mb_strlen($form['skills']) > 255) {
        $errors[] = 'Skills must be 255 characters or fewer.';
    }

    if (!$errors) {
        $pdo->prepare('UPDATE staff SET full_name = ?, phone = ?, skills = ? WHERE user_id = ?')
            ->execute([$form['full_name'], $form['phone'], $form['skills'], $user['user_id']]);

        $_SESSION['user']['full_name'] = $form['full_name'];   // header shows the new name
        $success = 'Profile updated successfully.';
        $profile = load_profile($pdo, $user['user_id']);
    }
}

$pageTitle = 'My Profile';
require __DIR__ . '/includes/header.php';
?>

<h1>My Profile</h1>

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

<section class="card">
    <h2>Account Details</h2>
    <dl>
        <dt>Name</dt><dd><?= e($profile['full_name'] ?? ucfirst($profile['role'])) ?></dd>
        <dt>Email</dt><dd><?= e($profile['email']) ?></dd>
        <dt>Role</dt><dd><?= e($profile['role']) ?></dd>
        <?php if ($hasStaff): ?>
            <dt>Staff type</dt><dd><?= e($profile['staff_type']) ?></dd>
            <dt>Experience level</dt><dd><?= e($profile['experience_level']) ?></dd>
            <dt>Years of experience</dt><dd><?= e($profile['years_experience']) ?></dd>
        <?php endif; ?>
    </dl>
    <?php if ($hasStaff): ?>
        <p class="hint">Staff type and experience level are set by the administrator.</p>
    <?php endif; ?>
    <p><a href="change_password.php">Change password</a></p>
</section>

<?php if ($hasStaff): ?>
<section class="card">
    <h2>Edit Details</h2>
    <form method="post" action="profile.php" novalidate>
        <?= csrf_field() ?>

        <label for="full_name">Full name</label>
        <input type="text" id="full_name" name="full_name" maxlength="100"
               value="<?= e($form['full_name']) ?>" required>

        <label for="phone">Phone number</label>
        <input type="tel" id="phone" name="phone" maxlength="20"
               value="<?= e($form['phone']) ?>" required>

        <label for="skills">Skills</label>
        <input type="text" id="skills" name="skills" maxlength="255"
               value="<?= e($form['skills']) ?>">

        <button type="submit">Save Changes</button>
    </form>
</section>
<?php endif; ?>

<?php require __DIR__ . '/includes/footer.php'; ?>