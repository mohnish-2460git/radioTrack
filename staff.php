<?php
require_once __DIR__ . '/includes/auth.php';
require_role('admin');

const STAFF_TYPES = ['rj', 'technician'];
const LEVELS      = ['junior', 'senior', 'expert'];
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

/* ---------- Helpers ---------- */

/** One-time message shown after a redirect (Post/Redirect/Get). */
function flash(string $type, string $msg, ?string $temp = null): void
{
    $_SESSION['flash'] = ['type' => $type, 'msg' => $msg, 'temp' => $temp];
}

/** Random 10-character temporary password containing upper, lower and a digit. */
function generate_temp_password(): string
{
    $upper  = 'ABCDEFGHJKLMNPQRSTUVWXYZ';
    $lower  = 'abcdefghijkmnopqrstuvwxyz';
    $digits = '23456789';
    $all    = $upper . $lower . $digits;

    $pw = [
        $upper[random_int(0, strlen($upper) - 1)],
        $lower[random_int(0, strlen($lower) - 1)],
        $digits[random_int(0, strlen($digits) - 1)],
    ];
    while (count($pw) < 10) {
        $pw[] = $all[random_int(0, strlen($all) - 1)];
    }
    for ($i = count($pw) - 1; $i > 0; $i--) {          // secure shuffle
        $j = random_int(0, $i);
        [$pw[$i], $pw[$j]] = [$pw[$j], $pw[$i]];
    }
    return implode('', $pw);
}

/** Keep rotation_list in step with the staff type and the "include in rotation" tick. */
function sync_rotation(PDO $pdo, int $staffId, string $type, bool $include): void
{
    $active = ($type === 'rj' && $include) ? 1 : 0;

    $stmt = $pdo->prepare('SELECT rotation_id FROM rotation_list WHERE staff_id = ?');
    $stmt->execute([$staffId]);

    if ($stmt->fetchColumn()) {
        $pdo->prepare('UPDATE rotation_list SET is_active = ? WHERE staff_id = ?')->execute([$active, $staffId]);
    } elseif ($active) {
        $pdo->prepare(
            'INSERT INTO rotation_list (staff_id, rotation_order, last_assigned_date, is_active)
             SELECT ?, COALESCE(MAX(rotation_order), 0) + 1, NULL, 1 FROM rotation_list'
        )->execute([$staffId]);
    }
}

/* ---------- Handle POST actions ---------- */

$errors = [];
$form   = null;       // set when the add/edit form must be shown again with the user's input
$formId = 0;

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    csrf_verify();
    $action  = $_POST['action'] ?? '';
    $staffId = (int)($_POST['staff_id'] ?? 0);

    /* ----- Create / update ----- */
    if ($action === 'save') {
        $form = [
            'full_name'        => trim($_POST['full_name'] ?? ''),
            'email'            => strtolower(trim($_POST['email'] ?? '')),
            'phone'            => trim($_POST['phone'] ?? ''),
            'staff_type'       => $_POST['staff_type'] ?? '',
            'experience_level' => $_POST['experience_level'] ?? '',
            'years_experience' => trim($_POST['years_experience'] ?? ''),
            'skills'           => trim($_POST['skills'] ?? ''),
            'in_rotation'      => !empty($_POST['in_rotation']) ? 1 : 0,
        ];
        $formId   = $staffId;
        $userId   = 0;
        $oldPhoto = '';

        if ($staffId > 0) {
            $stmt = $pdo->prepare('SELECT user_id, photo FROM staff WHERE staff_id = ?');
            $stmt->execute([$staffId]);
            $oldRow   = $stmt->fetch();
            $userId   = (int)($oldRow['user_id'] ?? 0);
            $oldPhoto = (string)($oldRow['photo'] ?? '');
            if ($userId === 0) {
                $errors[] = 'Staff member not found.';
            }
        }
        $form['photo'] = $oldPhoto;   // shown again if the form has to be redisplayed

        // Server-side validation
        if ($form['full_name'] === '' || mb_strlen($form['full_name']) > 100) {
            $errors[] = 'Full name is required (maximum 100 characters).';
        }
        if (!filter_var($form['email'], FILTER_VALIDATE_EMAIL) || mb_strlen($form['email']) > 100) {
            $errors[] = 'Enter a valid email address (maximum 100 characters).';
        }
        if (!preg_match('/^[0-9+\-\s]{8,20}$/', $form['phone'])) {
            $errors[] = 'Enter a valid phone number (8 to 20 digits; + and - are allowed).';
        }
        if (!in_array($form['staff_type'], STAFF_TYPES, true)) {
            $errors[] = 'Choose a valid staff type.';
        }
        if (!in_array($form['experience_level'], LEVELS, true)) {
            $errors[] = 'Choose a valid experience level.';
        }
        if (!ctype_digit($form['years_experience']) || (int)$form['years_experience'] > 60) {
            $errors[] = 'Years of experience must be a whole number from 0 to 60.';
        }
        if (mb_strlen($form['skills']) > 255) {
            $errors[] = 'Skills must be 255 characters or fewer.';
        }

        // Email must be unique (ignore this person's own account when editing)
        if (!$errors) {
            $stmt = $pdo->prepare('SELECT COUNT(*) FROM users WHERE email = ? AND user_id <> ?');
            $stmt->execute([$form['email'], $userId]);
            if ($stmt->fetchColumn() > 0) {
                $errors[] = 'That email address is already in use.';
            }
        }

        // Handle the photo only once everything else is valid (avoids orphan files)
        $newPhoto    = null;
        $removePhoto = !empty($_POST['remove_photo']);
        if (!$errors) {
            $newPhoto = save_photo($_FILES['photo'] ?? ['error' => UPLOAD_ERR_NO_FILE], $errors);
        }
        $photoToStore = $newPhoto ?? ($removePhoto ? '' : $oldPhoto);

        if (!$errors) {
            try {
                $pdo->beginTransaction();

                if ($staffId === 0) {
                    // CREATE: users row + staff row together
                    $temp = generate_temp_password();
                    $pdo->prepare(
                        'INSERT INTO users (email, password_hash, role, must_change_password, created_at)
                         VALUES (?, ?, ?, 1, NOW())'
                    )->execute([$form['email'], password_hash($temp, PASSWORD_DEFAULT), $form['staff_type']]);
                    $newUserId = (int)$pdo->lastInsertId();

                    $pdo->prepare(
                        'INSERT INTO staff (user_id, full_name, phone, staff_type, experience_level, years_experience, skills, photo, status)
                         VALUES (?, ?, ?, ?, ?, ?, ?, ?, "active")'
                    )->execute([$newUserId, $form['full_name'], $form['phone'], $form['staff_type'],
                                $form['experience_level'], (int)$form['years_experience'], $form['skills'], $photoToStore]);
                    $newStaffId = (int)$pdo->lastInsertId();

                    sync_rotation($pdo, $newStaffId, $form['staff_type'], (bool)$form['in_rotation']);
                    $pdo->commit();

                    flash('success', "Account created for {$form['full_name']}. Give them this temporary password (shown only once):", $temp);
                } else {
                    // UPDATE
                    $pdo->prepare('UPDATE users SET email = ?, role = ? WHERE user_id = ?')
                        ->execute([$form['email'], $form['staff_type'], $userId]);

                    $pdo->prepare(
                        'UPDATE staff SET full_name = ?, phone = ?, staff_type = ?, experience_level = ?,
                                          years_experience = ?, skills = ?, photo = ?
                         WHERE staff_id = ?'
                    )->execute([$form['full_name'], $form['phone'], $form['staff_type'], $form['experience_level'],
                                (int)$form['years_experience'], $form['skills'], $photoToStore, $staffId]);

                    sync_rotation($pdo, $staffId, $form['staff_type'], (bool)$form['in_rotation']);
                    $pdo->commit();

                    if ($photoToStore !== $oldPhoto) {
                        remove_photo($oldPhoto);          // replaced or removed: delete the old file
                    }
                    flash('success', "{$form['full_name']} was updated.");
                }
                redirect('staff.php');
            } catch (PDOException $ex) {
                $pdo->rollBack();
                remove_photo($newPhoto);
                error_log('Staff save failed: ' . $ex->getMessage());
                $errors[] = 'Could not save. Please try again.';
            }
        }
    }

    /* ----- Deactivate / reactivate ----- */
    elseif ($action === 'toggle_status') {
        $stmt = $pdo->prepare('SELECT status, full_name FROM staff WHERE staff_id = ?');
        $stmt->execute([$staffId]);
        $row = $stmt->fetch();

        if ($row) {
            $newStatus = $row['status'] === 'active' ? 'inactive' : 'active';
            $pdo->prepare('UPDATE staff SET status = ? WHERE staff_id = ?')->execute([$newStatus, $staffId]);
            if ($newStatus === 'inactive') {   // an inactive RJ must not be offered for sessions
                $pdo->prepare('UPDATE rotation_list SET is_active = 0 WHERE staff_id = ?')->execute([$staffId]);
            }
            flash('success', "{$row['full_name']} is now {$newStatus}.");
        }
        redirect('staff.php');
    }

    /* ----- Reset password ----- */
    elseif ($action === 'reset_password') {
        $stmt = $pdo->prepare('SELECT user_id, full_name FROM staff WHERE staff_id = ?');
        $stmt->execute([$staffId]);
        $row = $stmt->fetch();

        if ($row) {
            $temp = generate_temp_password();
            $pdo->prepare('UPDATE users SET password_hash = ?, must_change_password = 1, reset_requested_at = NULL WHERE user_id = ?')
                ->execute([password_hash($temp, PASSWORD_DEFAULT), $row['user_id']]);
            flash('success', "Password reset for {$row['full_name']}. New temporary password (shown only once):", $temp);
        }
        redirect('staff.php');
    }

    /* ----- Delete (only if the person has no history) ----- */
    elseif ($action === 'delete') {
        $stmt = $pdo->prepare('SELECT user_id, full_name, photo FROM staff WHERE staff_id = ?');
        $stmt->execute([$staffId]);
        $row = $stmt->fetch();

        if ($row) {
            try {
                $pdo->beginTransaction();
                $pdo->prepare('DELETE FROM rotation_list WHERE staff_id = ?')->execute([$staffId]);
                $pdo->prepare('DELETE FROM rj_availability WHERE staff_id = ?')->execute([$staffId]);
                $pdo->prepare('DELETE FROM staff WHERE staff_id = ?')->execute([$staffId]);
                $pdo->prepare('DELETE FROM users WHERE user_id = ?')->execute([$row['user_id']]);
                $pdo->commit();
                remove_photo($row['photo'] ?? '');
                flash('success', "{$row['full_name']} was deleted.");
            } catch (PDOException $ex) {
                $pdo->rollBack();
                if ($ex->getCode() === '23000') {   // foreign key: sessions/leave/attendance exist
                    flash('error', "{$row['full_name']} has session or leave history and cannot be deleted. Deactivate the account instead.");
                } else {
                    error_log('Staff delete failed: ' . $ex->getMessage());
                    flash('error', 'Could not delete. Please try again.');
                }
            }
        }
        redirect('staff.php');
    }
}

/* ---------- Decide what to show: form or list ---------- */

$showForm = false;

if ($form !== null) {                                  // save failed validation: show the user's input again
    $showForm = true;
} elseif (($_GET['action'] ?? '') === 'add') {         // blank "add" form
    $showForm = true;
    $form = ['full_name' => '', 'email' => '', 'phone' => '', 'staff_type' => 'rj',
             'experience_level' => 'junior', 'years_experience' => '0', 'skills' => '', 'photo' => '', 'in_rotation' => 1];
} elseif (isset($_GET['edit'])) {                      // edit form loaded from the database
    $formId = (int)$_GET['edit'];
    $stmt = $pdo->prepare(
        'SELECT s.full_name, u.email, s.phone, s.staff_type, s.experience_level, s.years_experience, s.skills, s.photo,
                COALESCE((SELECT r.is_active FROM rotation_list r WHERE r.staff_id = s.staff_id), 0) AS in_rotation
         FROM staff s JOIN users u ON u.user_id = s.user_id
         WHERE s.staff_id = ?'
    );
    $stmt->execute([$formId]);
    $form = $stmt->fetch();
    if ($form) {
        $showForm = true;
    } else {
        flash('error', 'Staff member not found.');
        redirect('staff.php');
    }
}

/* ---------- List (search + filters) ---------- */

$rows = [];
$q = $fType = $fStatus = '';

if (!$showForm) {
    $q       = trim($_GET['q'] ?? '');
    $fType   = $_GET['type'] ?? '';
    $fStatus = $_GET['status'] ?? '';

    $sql = 'SELECT s.staff_id, s.photo, s.full_name, s.phone, s.staff_type, s.experience_level, s.years_experience,
                   s.status, u.email, u.must_change_password, u.reset_requested_at, r.is_active AS in_rotation
            FROM staff s
            JOIN users u ON u.user_id = s.user_id
            LEFT JOIN rotation_list r ON r.staff_id = s.staff_id
            WHERE 1 = 1';
    $params = [];

    if ($q !== '') {
        $sql .= ' AND (s.full_name LIKE ? OR u.email LIKE ?)';
        $params[] = "%{$q}%";
        $params[] = "%{$q}%";
    }
    if (in_array($fType, STAFF_TYPES, true)) {
        $sql .= ' AND s.staff_type = ?';
        $params[] = $fType;
    }
    if (in_array($fStatus, ['active', 'inactive'], true)) {
        $sql .= ' AND s.status = ?';
        $params[] = $fStatus;
    }
    $sql .= ' ORDER BY (u.reset_requested_at IS NULL) ASC, s.status ASC, s.staff_type ASC, s.full_name ASC';

    $stmt = $pdo->prepare($sql);
    $stmt->execute($params);
    $rows = $stmt->fetchAll();
}

// One-time message from a previous action
$flash = $_SESSION['flash'] ?? null;
unset($_SESSION['flash']);

$pageTitle = 'Staff Management';
require __DIR__ . '/includes/header.php';
?>
<link rel="stylesheet" href="style.css">
<h1>Staff Management</h1>


<?php if ($flash): ?>
    <div class="alert alert-<?= e($flash['type']) ?>" role="<?= $flash['type'] === 'error' ? 'alert' : 'status' ?>">
        <?= e($flash['msg']) ?>
        <?php if ($flash['temp']): ?>
            <strong class="temp-password"><?= e($flash['temp']) ?></strong>
        <?php endif; ?>
    </div>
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

<?php if ($showForm): ?>
<!-- ===================== ADD / EDIT FORM ===================== -->
<section class="card">
    <h2><?= $formId > 0 ? 'Edit Staff' : 'Add Staff' ?></h2>

    <form method="post" action="staff.php" enctype="multipart/form-data" novalidate>
        <?= csrf_field() ?>
        <input type="hidden" name="action" value="save">
        <input type="hidden" name="staff_id" value="<?= (int)$formId ?>">

        <label for="full_name">Full name</label>
        <input type="text" id="full_name" name="full_name" maxlength="100" value="<?= e($form['full_name']) ?>" required>

        <label for="email">Email (used to log in)</label>
        <input type="email" id="email" name="email" maxlength="100" value="<?= e($form['email']) ?>" required>

        <label for="phone">Phone number</label>
        <input type="tel" id="phone" name="phone" maxlength="20" value="<?= e($form['phone']) ?>" required>

        <label for="staff_type">Staff type</label>
        <select id="staff_type" name="staff_type" required>
            <?php foreach (STAFF_TYPES as $t): ?>
                <option value="<?= e($t) ?>" <?= $form['staff_type'] === $t ? 'selected' : '' ?>><?= e(strtoupper($t) === 'RJ' ? 'RJ' : ucfirst($t)) ?></option>
            <?php endforeach; ?>
        </select>

        <label for="experience_level">Experience level</label>
        <select id="experience_level" name="experience_level" required>
            <?php foreach (LEVELS as $l): ?>
                <option value="<?= e($l) ?>" <?= $form['experience_level'] === $l ? 'selected' : '' ?>><?= e(ucfirst($l)) ?></option>
            <?php endforeach; ?>
        </select>
        <small>Only senior and expert RJs can be assigned to high-profile guests.</small>

        <label for="years_experience">Years of experience</label>
        <input type="number" id="years_experience" name="years_experience" min="0" max="60"
               value="<?= e($form['years_experience']) ?>" required>

        <label for="skills">Skills</label>
        <input type="text" id="skills" name="skills" maxlength="255" value="<?= e($form['skills']) ?>">

        <label for="photo">Photo (JPG, PNG or WebP, up to 2 MB)</label>
        <?php if (!empty($form['photo'])): ?>
            <img class="avatar" src="<?= BASE_URL ?>/uploads/photos/<?= e($form['photo']) ?>"
                 alt="Current photo of <?= e($form['full_name']) ?>" width="96" height="96">
            <label class="checkbox"><input type="checkbox" name="remove_photo" value="1"> Remove this photo</label>
        <?php endif; ?>
        <input type="file" id="photo" name="photo" accept="image/jpeg,image/png,image/webp">
        <small>RJ photos appear on the public home page. Only upload a photo the person has agreed to share.</small>

        <label class="checkbox">
            <input type="checkbox" name="in_rotation" value="1" <?= !empty($form['in_rotation']) ? 'checked' : '' ?>>
            Include in the interview rotation (RJs only)
        </label>

        <?php if ($formId === 0): ?>
            <p class="hint">A temporary password is generated automatically. The staff member must change it on first login.</p>
        <?php endif; ?>

        <button type="submit"><?= $formId > 0 ? 'Save Changes' : 'Create Account' ?></button>
        <a class="button-link" href="staff.php">Cancel</a>
    </form>
</section>

<?php else: ?>
<!-- ===================== LIST ===================== -->
<section class="card">
    <form method="get" action="staff.php" class="filter-bar">
        <label for="q">Search</label>
        <input type="search" id="q" name="q" value="<?= e($q) ?>" placeholder="Name or email">

        <label for="type">Type</label>
        <select id="type" name="type">
            <option value="">All</option>
            <option value="rj" <?= $fType === 'rj' ? 'selected' : '' ?>>RJ</option>
            <option value="technician" <?= $fType === 'technician' ? 'selected' : '' ?>>Technician</option>
        </select>

        <label for="status">Status</label>
        <select id="status" name="status">
            <option value="">All</option>
            <option value="active" <?= $fStatus === 'active' ? 'selected' : '' ?>>Active</option>
            <option value="inactive" <?= $fStatus === 'inactive' ? 'selected' : '' ?>>Inactive</option>
        </select>

        <button type="submit">Filter</button>
        <a class="button-link" href="staff.php">Reset</a>
        <a class="button-link primary" href="staff.php?action=add">+ Add Staff</a>
    </form>
</section>

<div class="table-wrap">
<table>
    <caption>Staff list (<?= count($rows) ?>)</caption>
    <thead>
        <tr>
            <th scope="col">Name</th>
            <th scope="col">Email</th>
            <th scope="col">Type</th>
            <th scope="col">Level</th>
            <th scope="col">Years</th>
            <th scope="col">Rotation</th>
            <th scope="col">Status</th>
            <th scope="col">Actions</th>
        </tr>
    </thead>
    <tbody>
    <?php if (!$rows): ?>
        <tr><td colspan="8">No staff found.</td></tr>
    <?php endif; ?>

    <?php foreach ($rows as $r): ?>
        <tr>
            <td>
                <?php if (!empty($r['photo'])): ?>
                    <img class="avatar" src="<?= BASE_URL ?>/uploads/photos/<?= e($r['photo']) ?>" alt="" width="40" height="40">
                <?php endif; ?>
                <?= e($r['full_name']) ?>
                <?php if ($r['must_change_password']): ?><br><small>(has not changed temporary password)</small><?php endif; ?>
                <?php if ($r['reset_requested_at']): ?><br><small><strong>Password reset requested</strong> (<?= e($r['reset_requested_at']) ?>)</small><?php endif; ?>
            </td>
            <td><?= e($r['email']) ?></td>
            <td><?= e($r['staff_type'] === 'rj' ? 'RJ' : ucfirst($r['staff_type'])) ?></td>
            <td><?= e(ucfirst($r['experience_level'])) ?></td>
            <td><?= e($r['years_experience']) ?></td>
            <td><?= $r['staff_type'] === 'rj' ? ($r['in_rotation'] ? 'Yes' : 'No') : 'n/a' ?></td>
            <td><?= e(ucfirst($r['status'])) ?></td>
            <td class="actions">
                <a href="staff.php?edit=<?= (int)$r['staff_id'] ?>">Edit</a>

                <form method="post" action="staff.php">
                    <?= csrf_field() ?>
                    <input type="hidden" name="staff_id" value="<?= (int)$r['staff_id'] ?>">
                    <button type="submit" name="action" value="toggle_status">
                        <?= $r['status'] === 'active' ? 'Deactivate' : 'Reactivate' ?>
                    </button>
                </form>

                <form method="post" action="staff.php"
                      onsubmit="return confirm('Reset the password for this person? Their current password will stop working.');">
                    <?= csrf_field() ?>
                    <input type="hidden" name="staff_id" value="<?= (int)$r['staff_id'] ?>">
                    <button type="submit" name="action" value="reset_password">Reset password</button>
                </form>

                <form method="post" action="staff.php"
                      onsubmit="return confirm('Delete this person permanently? This cannot be undone.');">
                    <?= csrf_field() ?>
                    <input type="hidden" name="staff_id" value="<?= (int)$r['staff_id'] ?>">
                    <button type="submit" name="action" value="delete">Delete</button>
                </form>
            </td>
        </tr>
    <?php endforeach; ?>
    </tbody>
</table>
</div>
<?php endif; ?>

<?php require __DIR__ . '/includes/footer.php'; ?>