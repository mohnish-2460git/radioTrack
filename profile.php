<?php
require_once __DIR__ . '/includes/auth.php';
require_login();   // first-time users are redirected to change_password.php before they get here

$user    = current_user();
$errors  = [];
$success = '';

const PHOTO_DIR       = __DIR__ . '/uploads/photos/';
const PHOTO_MAX_BYTES = 2 * 1024 * 1024;   // 2 MB

/**
 * Validate and store an uploaded photo. Returns the new file name, or null if none was
 * uploaded or it was rejected (the reason is added to $errors).
 */
function save_photo(array $file, array &$errors): ?string
{
    if (($file['error'] ?? UPLOAD_ERR_NO_FILE) === UPLOAD_ERR_NO_FILE) {
        return null;
    }
    if ($file['error'] !== UPLOAD_ERR_OK) {
        $errors[] = 'The photo could not be uploaded.';
        return null;
    }
    if ($file['size'] > PHOTO_MAX_BYTES) {
        $errors[] = 'The photo must be 2 MB or smaller.';
        return null;
    }

    // Check the real file content, not the name or the browser's claim
    $mime    = (new finfo(FILEINFO_MIME_TYPE))->file($file['tmp_name']);
    $allowed = ['image/jpeg' => 'jpg', 'image/png' => 'png', 'image/webp' => 'webp'];
    if (!isset($allowed[$mime]) || @getimagesize($file['tmp_name']) === false) {
        $errors[] = 'The photo must be a JPG, PNG or WebP image.';
        return null;
    }

    if (!is_dir(PHOTO_DIR)) {
        mkdir(PHOTO_DIR, 0755, true);
    }
    $name = bin2hex(random_bytes(16)) . '.' . $allowed[$mime];   // random name: no clashes, no user-chosen paths
    if (!move_uploaded_file($file['tmp_name'], PHOTO_DIR . $name)) {
        $errors[] = 'The photo could not be saved.';
        return null;
    }
    return $name;
}

function remove_photo(?string $name): void
{
    if ($name) {
        $path = PHOTO_DIR . basename($name);   // basename blocks "../" tricks
        if (is_file($path)) {
            unlink($path);
        }
    }
}

/** Account + staff details. Every account should have a staff row (RJ, technician, producer or admin). */
function load_profile(PDO $pdo, int $userId): array
{
    $stmt = $pdo->prepare(
        'SELECT u.email, u.role, s.staff_id, s.full_name, s.phone, s.staff_type,
                s.experience_level, s.years_experience, s.skills, s.photo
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

    // Staff can edit name, phone and skills only. Staff type and experience level stay admin-controlled.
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

    // Handle the photo only once everything else is valid (avoids orphan files)
    $oldPhoto    = (string)($profile['photo'] ?? '');
    $newPhoto    = null;
    $removePhoto = !empty($_POST['remove_photo']);
    if (!$errors) {
        $newPhoto = save_photo($_FILES['photo'] ?? ['error' => UPLOAD_ERR_NO_FILE], $errors);
    }

    if (!$errors) {
        $photoToStore = $newPhoto ?? ($removePhoto ? '' : $oldPhoto);
        try {
            $pdo->prepare('UPDATE staff SET full_name = ?, phone = ?, skills = ?, photo = ? WHERE user_id = ?')
                ->execute([$form['full_name'], $form['phone'], $form['skills'], $photoToStore, $user['user_id']]);

            if ($photoToStore !== $oldPhoto) {
                remove_photo($oldPhoto);                          // replaced or removed: delete the old file
            }
            $_SESSION['user']['full_name'] = $form['full_name'];   // the header shows the new name
            $success = 'Profile updated successfully.';
            $profile = load_profile($pdo, $user['user_id']);
        } catch (PDOException $ex) {
            remove_photo($newPhoto);                              // do not keep a file that was never saved
            error_log('Profile update failed: ' . $ex->getMessage());
            $errors[] = 'Could not save. Please try again.';
        }
    }
}

$typeLabels = ['rj' => 'RJ', 'technician' => 'Technician', 'producer' => 'Producer', 'admin' => 'Administrator'];

$pageTitle = 'My Profile';
require __DIR__ . '/includes/header.php';
?>
<link rel="stylesheet" href="style.css">
<h1>My Profile</h1>

<?php if ($errors): ?>
    <div class="alert alert-error" role="alert">
        <ul>
            <?php foreach ($errors as $err): ?><li><?= e($err) ?></li><?php endforeach; ?>
        </ul>
    </div>
<?php endif; ?>
<?php if ($success): ?>
    <p class="alert alert-success" role="status"><?= e($success) ?></p>
<?php endif; ?>

<section class="card">
    <h2>Account Details</h2>
    <?php if (!empty($profile['photo'])): ?>
        <img class="avatar" src="<?= BASE_URL ?>/uploads/photos/<?= e($profile['photo']) ?>"
             alt="Your profile photo" width="96" height="96">
    <?php endif; ?>
    <dl>
        <dt>Name</dt><dd><?= e($profile['full_name'] ?? ucfirst($profile['role'])) ?></dd>
        <dt>Email</dt><dd><?= e($profile['email']) ?></dd>
        <dt>Role</dt><dd><?= e($typeLabels[$profile['role']] ?? $profile['role']) ?></dd>
        <?php if ($hasStaff): ?>
            <dt>Experience level</dt><dd><?= e(ucfirst($profile['experience_level'])) ?></dd>
            <dt>Years of experience</dt><dd><?= e($profile['years_experience']) ?></dd>
        <?php endif; ?>
    </dl>
    <?php if ($hasStaff): ?>
        <p class="hint">Role and experience level are set by the administrator.</p>
    <?php else: ?>
        <p class="hint">This account has no staff record yet. Ask an administrator to complete it.</p>
    <?php endif; ?>
    <p><a href="change_password.php">Change password</a></p>
</section>

<?php if ($hasStaff): ?>
<section class="card">
    <h2>Edit Details</h2>
    <form method="post" action="profile.php" enctype="multipart/form-data" novalidate>
        <?= csrf_field() ?>

        <label for="full_name">Full name</label>
        <input type="text" id="full_name" name="full_name" maxlength="100" value="<?= e($form['full_name']) ?>" required>

        <label for="phone">Phone number</label>
        <input type="tel" id="phone" name="phone" maxlength="20" value="<?= e($form['phone']) ?>" required>

        <label for="skills">Skills</label>
        <input type="text" id="skills" name="skills" maxlength="255" value="<?= e($form['skills']) ?>">

        <label for="photo">Profile photo (JPG, PNG or WebP, up to 2 MB)</label>
        <?php if (!empty($profile['photo'])): ?>
            <img class="avatar" src="<?= BASE_URL ?>/uploads/photos/<?= e($profile['photo']) ?>"
                 alt="Your current photo" width="96" height="96">
            <label class="checkbox"><input type="checkbox" name="remove_photo" value="1"> Remove my photo</label>
        <?php endif; ?>
        <input type="file" id="photo" name="photo" accept="image/jpeg,image/png,image/webp">
        <?php if ($profile['staff_type'] === 'rj'): ?>
            <small>RJ photos appear on the public home page. Only upload a photo you are happy to share.</small>
        <?php endif; ?>

        <button type="submit">Save Changes</button>
    </form>
</section>
<?php endif; ?>

<?php require __DIR__ . '/includes/footer.php'; ?>