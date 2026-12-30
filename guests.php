<?php
require_once __DIR__ . '/includes/auth.php';
require_role('admin', 'producer');

date_default_timezone_set('Asia/Kuala_Lumpur');   // tip: move this line into includes/auth.php

const GUEST_CATEGORIES = ['celebrity', 'award_achiever', 'other'];
const PHOTO_DIR        = __DIR__ . '/uploads/photos/';
const PHOTO_MAX_BYTES  = 2 * 1024 * 1024;   // 2 MB

$today = date('Y-m-d');

/* ---------- Helpers ---------- */

function flash(string $type, string $msg): void
{
    $_SESSION['flash'] = ['type' => $type, 'msg' => $msg];
}

function category_label(string $c): string
{
    return ['celebrity' => 'Celebrity', 'award_achiever' => 'Award achiever', 'other' => 'Other'][$c] ?? ucfirst($c);
}

function valid_date(string $d): bool
{
    $dt = DateTime::createFromFormat('Y-m-d', $d);
    return $dt && $dt->format('Y-m-d') === $d;
}

function valid_time(string $t): bool
{
    return (bool)preg_match('/^([01]\d|2[0-3]):[0-5]\d$/', $t);
}

function load_guest(PDO $pdo, int $id)
{
    $stmt = $pdo->prepare('SELECT * FROM guests WHERE guest_id = ?');
    $stmt->execute([$id]);
    return $stmt->fetch();
}

function load_guest_slot(PDO $pdo, int $id)
{
    $stmt = $pdo->prepare('SELECT * FROM guest_availability WHERE guest_avail_id = ?');
    $stmt->execute([$id]);
    return $stmt->fetch();
}

/** Is a scheduled interview inside this slot? Then the slot must not be changed or removed. */
function guest_slot_in_use(PDO $pdo, array $slot): bool
{
    $stmt = $pdo->prepare(
        'SELECT COUNT(*) FROM interview_sessions
         WHERE guest_id = ? AND session_date = ? AND status = "scheduled"
           AND start_time < ? AND end_time > ?'
    );
    $stmt->execute([$slot['guest_id'], $slot['available_date'], $slot['end_time'], $slot['start_time']]);
    return $stmt->fetchColumn() > 0;
}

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

/* ---------- Handle POST ---------- */

$errors      = [];
$mode        = 'list';     // list | form | slots
$guestForm   = null;       // guest add/edit values
$guestFormId = 0;
$slotGuestId = 0;          // guest whose slots are shown
$slotForm    = null;
$slotFormId  = 0;

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    csrf_verify();
    $action = $_POST['action'] ?? '';

    /* ===== Guest: create / update ===== */
    if ($action === 'save_guest') {
        $mode        = 'form';
        $guestFormId = (int)($_POST['guest_id'] ?? 0);
        $guestForm   = [
            'guest_name'     => trim($_POST['guest_name'] ?? ''),
            'category'       => $_POST['category'] ?? '',
            'achievement'    => trim($_POST['achievement'] ?? ''),
            'contact_person' => trim($_POST['contact_person'] ?? ''),
            'contact_phone'  => trim($_POST['contact_phone'] ?? ''),
            'contact_email'  => strtolower(trim($_POST['contact_email'] ?? '')),
            'notes'          => trim($_POST['notes'] ?? ''),
            'photo'          => '',
        ];

        $old = null;
        if ($guestFormId > 0) {
            $old = load_guest($pdo, $guestFormId);
            if (!$old) {
                flash('error', 'Guest not found.');
                redirect('guests.php');
            }
            $guestForm['photo'] = $old['photo'] ?? '';
        }

        if ($guestForm['guest_name'] === '' || mb_strlen($guestForm['guest_name']) > 100) {
            $errors[] = 'Guest name is required (maximum 100 characters).';
        }
        if (!in_array($guestForm['category'], GUEST_CATEGORIES, true)) {
            $errors[] = 'Choose a valid category.';
        }
        if (mb_strlen($guestForm['achievement']) > 255) {
            $errors[] = 'Achievement must be 255 characters or fewer.';
        }
        if (mb_strlen($guestForm['contact_person']) > 100) {
            $errors[] = 'Contact person must be 100 characters or fewer.';
        }
        if ($guestForm['contact_phone'] !== '' && !preg_match('/^[0-9+\-\s]{8,20}$/', $guestForm['contact_phone'])) {
            $errors[] = 'Enter a valid contact phone number (8 to 20 digits; + and - are allowed).';
        }
        if ($guestForm['contact_email'] !== '' &&
            (!filter_var($guestForm['contact_email'], FILTER_VALIDATE_EMAIL) || mb_strlen($guestForm['contact_email']) > 100)) {
            $errors[] = 'Enter a valid contact email address.';
        }
        if ($guestForm['contact_phone'] === '' && $guestForm['contact_email'] === '') {
            $errors[] = 'Give at least one way to contact the guest: a phone number or an email.';
        }
        if (mb_strlen($guestForm['notes']) > 2000) {
            $errors[] = 'Notes must be 2000 characters or fewer.';
        }

        // Only handle the upload once everything else is valid (avoids orphan files)
        $newPhoto = null;
        if (!$errors) {
            $newPhoto = save_photo($_FILES['photo'] ?? ['error' => UPLOAD_ERR_NO_FILE], $errors);
        }

        if (!$errors) {
            try {
                $photoToStore = $newPhoto ?? ($guestForm['photo'] ?? '');

                if ($guestFormId === 0) {
                    $pdo->prepare(
                        'INSERT INTO guests (guest_name, category, achievement, contact_person,
                                             contact_phone, contact_email, photo, notes)
                         VALUES (?, ?, ?, ?, ?, ?, ?, ?)'
                    )->execute([$guestForm['guest_name'], $guestForm['category'], $guestForm['achievement'],
                                $guestForm['contact_person'], $guestForm['contact_phone'],
                                $guestForm['contact_email'], $photoToStore, $guestForm['notes']]);
                    flash('success', "{$guestForm['guest_name']} was added. Now add their available time slots.");
                    redirect('guests.php?slots=' . (int)$pdo->lastInsertId());
                } else {
                    $pdo->prepare(
                        'UPDATE guests SET guest_name = ?, category = ?, achievement = ?, contact_person = ?,
                                           contact_phone = ?, contact_email = ?, photo = ?, notes = ?
                         WHERE guest_id = ?'
                    )->execute([$guestForm['guest_name'], $guestForm['category'], $guestForm['achievement'],
                                $guestForm['contact_person'], $guestForm['contact_phone'],
                                $guestForm['contact_email'], $photoToStore, $guestForm['notes'], $guestFormId]);

                    if ($newPhoto !== null) {
                        remove_photo($old['photo'] ?? '');   // replaced: delete the old file
                    }
                    flash('success', "{$guestForm['guest_name']} was updated.");
                    redirect('guests.php');
                }
            } catch (PDOException $ex) {
                remove_photo($newPhoto);                      // do not keep a file that was never saved
                error_log('Guest save failed: ' . $ex->getMessage());
                $errors[] = 'Could not save. Please try again.';
            }
        } else {
            remove_photo($newPhoto);
        }
    }

    /* ===== Guest: delete ===== */
    elseif ($action === 'delete_guest') {
        $id    = (int)($_POST['guest_id'] ?? 0);
        $guest = load_guest($pdo, $id);

        if ($guest) {
            try {
                $pdo->beginTransaction();
                $pdo->prepare('DELETE FROM guest_availability WHERE guest_id = ?')->execute([$id]);
                $pdo->prepare('DELETE FROM guests WHERE guest_id = ?')->execute([$id]);
                $pdo->commit();
                remove_photo($guest['photo'] ?? '');
                flash('success', "{$guest['guest_name']} was deleted.");
            } catch (PDOException $ex) {
                $pdo->rollBack();
                if ($ex->getCode() === '23000') {   // foreign key: interview sessions exist
                    flash('error', "{$guest['guest_name']} has interview sessions and cannot be deleted.");
                } else {
                    error_log('Guest delete failed: ' . $ex->getMessage());
                    flash('error', 'Could not delete. Please try again.');
                }
            }
        }
        redirect('guests.php');
    }

    /* ===== Slot: create / update ===== */
    elseif ($action === 'save_slot') {
        $mode        = 'slots';
        $slotGuestId = (int)($_POST['guest_id'] ?? 0);
        $slotFormId  = (int)($_POST['guest_avail_id'] ?? 0);
        $slotForm    = [
            'available_date' => trim($_POST['available_date'] ?? ''),
            'start_time'     => trim($_POST['start_time'] ?? ''),
            'end_time'       => trim($_POST['end_time'] ?? ''),
        ];

        if (!load_guest($pdo, $slotGuestId)) {
            flash('error', 'Guest not found.');
            redirect('guests.php');
        }

        if ($slotFormId > 0) {
            $old = load_guest_slot($pdo, $slotFormId);
            if (!$old || (int)$old['guest_id'] !== $slotGuestId) {
                flash('error', 'Time slot not found.');
                redirect('guests.php?slots=' . $slotGuestId);
            }
            if ($old['available_date'] < $today) {
                $errors[] = 'Past slots cannot be edited.';
            } elseif (guest_slot_in_use($pdo, $old)) {
                $errors[] = 'An interview is already scheduled in this slot, so it cannot be changed.';
            }
        }

        if (!valid_date($slotForm['available_date'])) {
            $errors[] = 'Enter a valid date.';
        } elseif ($slotForm['available_date'] < $today) {
            $errors[] = 'The date cannot be in the past.';
        }
        if (!valid_time($slotForm['start_time']) || !valid_time($slotForm['end_time'])) {
            $errors[] = 'Enter a valid start and end time.';
        } elseif ($slotForm['end_time'] <= $slotForm['start_time']) {
            $errors[] = 'End time must be later than start time.';
        }

        if (!$errors) {
            $stmt = $pdo->prepare(
                'SELECT COUNT(*) FROM guest_availability
                 WHERE guest_id = ? AND available_date = ? AND start_time < ? AND end_time > ? AND guest_avail_id <> ?'
            );
            $stmt->execute([$slotGuestId, $slotForm['available_date'],
                            $slotForm['end_time'] . ':00', $slotForm['start_time'] . ':00', $slotFormId]);
            if ($stmt->fetchColumn() > 0) {
                $errors[] = 'This overlaps another time slot for the same guest on that day.';
            }
        }

        if (!$errors) {
            try {
                if ($slotFormId === 0) {
                    $pdo->prepare(
                        'INSERT INTO guest_availability (guest_id, available_date, start_time, end_time) VALUES (?, ?, ?, ?)'
                    )->execute([$slotGuestId, $slotForm['available_date'],
                                $slotForm['start_time'] . ':00', $slotForm['end_time'] . ':00']);
                    flash('success', 'Time slot added.');
                } else {
                    $pdo->prepare(
                        'UPDATE guest_availability SET available_date = ?, start_time = ?, end_time = ? WHERE guest_avail_id = ?'
                    )->execute([$slotForm['available_date'], $slotForm['start_time'] . ':00',
                                $slotForm['end_time'] . ':00', $slotFormId]);
                    flash('success', 'Time slot updated.');
                }
                redirect('guests.php?slots=' . $slotGuestId);
            } catch (PDOException $ex) {
                error_log('Guest slot save failed: ' . $ex->getMessage());
                $errors[] = 'Could not save. Please try again.';
            }
        }
    }

    /* ===== Slot: delete ===== */
    elseif ($action === 'delete_slot') {
        $slotGuestId = (int)($_POST['guest_id'] ?? 0);
        $slot        = load_guest_slot($pdo, (int)($_POST['guest_avail_id'] ?? 0));

        if ($slot && (int)$slot['guest_id'] === $slotGuestId) {
            if (guest_slot_in_use($pdo, $slot)) {
                flash('error', 'An interview is scheduled in this slot, so it cannot be deleted.');
            } else {
                $pdo->prepare('DELETE FROM guest_availability WHERE guest_avail_id = ?')->execute([$slot['guest_avail_id']]);
                flash('success', 'Time slot deleted.');
            }
        }
        redirect('guests.php?slots=' . $slotGuestId);
    }
}

/* ---------- Decide which view to show (GET) ---------- */

if ($mode === 'list') {
    if (($_GET['action'] ?? '') === 'add') {
        $mode        = 'form';
        $guestFormId = 0;
        $guestForm   = ['guest_name' => '', 'category' => 'celebrity', 'achievement' => '', 'contact_person' => '',
                        'contact_phone' => '', 'contact_email' => '', 'notes' => '', 'photo' => ''];
    } elseif (isset($_GET['edit'])) {
        $guestFormId = (int)$_GET['edit'];
        $g = load_guest($pdo, $guestFormId);
        if (!$g) {
            flash('error', 'Guest not found.');
            redirect('guests.php');
        }
        $mode      = 'form';
        $guestForm = [
            'guest_name' => $g['guest_name'], 'category' => $g['category'], 'achievement' => $g['achievement'],
            'contact_person' => $g['contact_person'], 'contact_phone' => $g['contact_phone'],
            'contact_email' => $g['contact_email'], 'notes' => $g['notes'], 'photo' => $g['photo'] ?? '',
        ];
    } elseif (isset($_GET['slots'])) {
        $mode        = 'slots';
        $slotGuestId = (int)$_GET['slots'];
    }
}

// Slots view needs the guest, the slot being edited, and the slot list
$slotGuest = null;
$slots     = [];
if ($mode === 'slots') {
    $slotGuest = load_guest($pdo, $slotGuestId);
    if (!$slotGuest) {
        flash('error', 'Guest not found.');
        redirect('guests.php');
    }

    if ($slotForm === null) {                                   // not a failed POST
        $slotFormId = (int)($_GET['slot_edit'] ?? 0);
        if ($slotFormId > 0) {
            $s = load_guest_slot($pdo, $slotFormId);
            if ($s && (int)$s['guest_id'] === $slotGuestId && $s['available_date'] >= $today) {
                $slotForm = ['available_date' => $s['available_date'],
                             'start_time' => substr($s['start_time'], 0, 5), 'end_time' => substr($s['end_time'], 0, 5)];
            } else {
                $slotFormId = 0;
            }
        }
        if ($slotForm === null) {
            $slotForm = ['available_date' => '', 'start_time' => '', 'end_time' => ''];
        }
    }

    $stmt = $pdo->prepare('SELECT * FROM guest_availability WHERE guest_id = ? ORDER BY available_date ASC, start_time ASC');
    $stmt->execute([$slotGuestId]);
    $slots = $stmt->fetchAll();
}

/* ---------- Guest list (search + filter) ---------- */

$rows = [];
$q = $fCategory = '';
if ($mode === 'list') {
    $q         = trim($_GET['q'] ?? '');
    $fCategory = $_GET['category'] ?? '';

    $sql = 'SELECT g.guest_id, g.guest_name, g.category, g.achievement, g.contact_person, g.contact_phone,
                   g.contact_email, g.photo,
                   (SELECT COUNT(*) FROM guest_availability a
                     WHERE a.guest_id = g.guest_id AND a.available_date >= ?) AS upcoming_slots
            FROM guests g WHERE 1 = 1';
    $params = [$today];

    if ($q !== '') {
        $sql .= ' AND (g.guest_name LIKE ? OR g.contact_person LIKE ?)';
        $params[] = "%{$q}%";
        $params[] = "%{$q}%";
    }
    if (in_array($fCategory, GUEST_CATEGORIES, true)) {
        $sql .= ' AND g.category = ?';
        $params[] = $fCategory;
    }
    $sql .= ' ORDER BY g.guest_name ASC';

    $stmt = $pdo->prepare($sql);
    $stmt->execute($params);
    $rows = $stmt->fetchAll();
}

$flash = $_SESSION['flash'] ?? null;
unset($_SESSION['flash']);

$pageTitle = 'Guest Management';
require __DIR__ . '/includes/header.php';
?>

<h1>Guest Management</h1>
<link rel="stylesheet" href="style.css">
<?php if ($flash): ?>
    <div class="alert alert-<?= e($flash['type']) ?>" role="<?= $flash['type'] === 'error' ? 'alert' : 'status' ?>">
        <?= e($flash['msg']) ?>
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

<?php if ($mode === 'form'): ?>
<!-- ===================== ADD / EDIT GUEST ===================== -->
<section class="card">
    <h2><?= $guestFormId > 0 ? 'Edit Guest' : 'Add Guest' ?></h2>

    <form method="post" action="guests.php" enctype="multipart/form-data" novalidate>
        <?= csrf_field() ?>
        <input type="hidden" name="action" value="save_guest">
        <input type="hidden" name="guest_id" value="<?= (int)$guestFormId ?>">

        <label for="guest_name">Guest name</label>
        <input type="text" id="guest_name" name="guest_name" maxlength="100" value="<?= e($guestForm['guest_name']) ?>" required>

        <label for="category">Category</label>
        <select id="category" name="category" required>
            <?php foreach (GUEST_CATEGORIES as $c): ?>
                <option value="<?= e($c) ?>" <?= $guestForm['category'] === $c ? 'selected' : '' ?>><?= e(category_label($c)) ?></option>
            <?php endforeach; ?>
        </select>

        <label for="achievement">Achievement or notable work</label>
        <input type="text" id="achievement" name="achievement" maxlength="255" value="<?= e($guestForm['achievement']) ?>">

        <label for="contact_person">Contact person (manager or agent)</label>
        <input type="text" id="contact_person" name="contact_person" maxlength="100" value="<?= e($guestForm['contact_person']) ?>">

        <label for="contact_phone">Contact phone</label>
        <input type="tel" id="contact_phone" name="contact_phone" maxlength="20" value="<?= e($guestForm['contact_phone']) ?>">

        <label for="contact_email">Contact email</label>
        <input type="email" id="contact_email" name="contact_email" maxlength="100" value="<?= e($guestForm['contact_email']) ?>">
        <small>Give at least a phone number or an email.</small>

        <label for="photo">Photo (JPG, PNG or WebP, up to 2 MB)</label>
        <?php if (!empty($guestForm['photo'])): ?>
            <img class="avatar" src="<?= BASE_URL ?>/uploads/photos/<?= e($guestForm['photo']) ?>"
                 alt="Current photo of <?= e($guestForm['guest_name']) ?>" width="96" height="96">
            <small>Choose a new file only if you want to replace this photo.</small>
        <?php endif; ?>
        <input type="file" id="photo" name="photo" accept="image/jpeg,image/png,image/webp">

        <label for="notes">Notes for the RJ (topics to avoid, preferences)</label>
        <textarea id="notes" name="notes" rows="4" maxlength="2000"><?= e($guestForm['notes']) ?></textarea>

        <button type="submit"><?= $guestFormId > 0 ? 'Save Changes' : 'Add Guest' ?></button>
        <a class="button-link" href="guests.php">Cancel</a>
    </form>
</section>

<?php elseif ($mode === 'slots'): ?>
<!-- ===================== GUEST TIME SLOTS ===================== -->
<p><a href="guests.php">&larr; Back to guests</a></p>

<section class="card">
    <h2><?= e($slotGuest['guest_name']) ?>: available times</h2>
    <p><?= e(category_label($slotGuest['category'])) ?><?= $slotGuest['achievement'] !== '' ? ' &middot; ' . e($slotGuest['achievement']) : '' ?></p>
    <p class="hint">Interviews can only be scheduled inside one of these time slots.</p>
</section>

<section class="card">
    <h2><?= $slotFormId > 0 ? 'Edit Time Slot' : 'Add Time Slot' ?></h2>

    <form method="post" action="guests.php?slots=<?= (int)$slotGuestId ?>" novalidate>
        <?= csrf_field() ?>
        <input type="hidden" name="action" value="save_slot">
        <input type="hidden" name="guest_id" value="<?= (int)$slotGuestId ?>">
        <input type="hidden" name="guest_avail_id" value="<?= (int)$slotFormId ?>">

        <label for="available_date">Date</label>
        <input type="date" id="available_date" name="available_date" min="<?= e($today) ?>"
               value="<?= e($slotForm['available_date']) ?>" required>

        <label for="start_time">Start time</label>
        <input type="time" id="start_time" name="start_time" value="<?= e($slotForm['start_time']) ?>" required>

        <label for="end_time">End time</label>
        <input type="time" id="end_time" name="end_time" value="<?= e($slotForm['end_time']) ?>" required>

        <button type="submit"><?= $slotFormId > 0 ? 'Save Slot' : 'Add Slot' ?></button>
        <?php if ($slotFormId > 0): ?>
            <a class="button-link" href="guests.php?slots=<?= (int)$slotGuestId ?>">Cancel</a>
        <?php endif; ?>
    </form>
</section>

<div class="table-wrap">
<table>
    <caption>Time slots (<?= count($slots) ?>)</caption>
    <thead>
        <tr><th scope="col">Date</th><th scope="col">Time</th><th scope="col">Actions</th></tr>
    </thead>
    <tbody>
    <?php if (!$slots): ?>
        <tr><td colspan="3">No time slots yet. Add one above.</td></tr>
    <?php endif; ?>
    <?php foreach ($slots as $s): ?>
        <?php $isPast = $s['available_date'] < $today; ?>
        <tr>
            <td><?= e(date('D, j M Y', strtotime($s['available_date']))) ?><?= $isPast ? ' <small>(past)</small>' : '' ?></td>
            <td><?= e(substr($s['start_time'], 0, 5)) ?> to <?= e(substr($s['end_time'], 0, 5)) ?></td>
            <td class="actions">
                <?php if (!$isPast): ?>
                    <a href="guests.php?slots=<?= (int)$slotGuestId ?>&amp;slot_edit=<?= (int)$s['guest_avail_id'] ?>">Edit</a>
                <?php endif; ?>
                <form method="post" action="guests.php?slots=<?= (int)$slotGuestId ?>"
                      onsubmit="return confirm('Delete this time slot?');">
                    <?= csrf_field() ?>
                    <input type="hidden" name="guest_id" value="<?= (int)$slotGuestId ?>">
                    <input type="hidden" name="guest_avail_id" value="<?= (int)$s['guest_avail_id'] ?>">
                    <button type="submit" name="action" value="delete_slot">Delete</button>
                </form>
            </td>
        </tr>
    <?php endforeach; ?>
    </tbody>
</table>
</div>

<?php else: ?>
<!-- ===================== GUEST LIST ===================== -->
<section class="card">
    <form method="get" action="guests.php" class="filter-bar">
        <label for="q">Search</label>
        <input type="search" id="q" name="q" value="<?= e($q) ?>" placeholder="Guest or contact person">

        <label for="category">Category</label>
        <select id="category" name="category">
            <option value="">All</option>
            <?php foreach (GUEST_CATEGORIES as $c): ?>
                <option value="<?= e($c) ?>" <?= $fCategory === $c ? 'selected' : '' ?>><?= e(category_label($c)) ?></option>
            <?php endforeach; ?>
        </select>

        <button type="submit">Filter</button>
        <a class="button-link" href="guests.php">Reset</a>
        <a class="button-link primary" href="guests.php?action=add">+ Add Guest</a>
    </form>
</section>

<div class="table-wrap">
<table>
    <caption>Guests (<?= count($rows) ?>)</caption>
    <thead>
        <tr>
            <th scope="col">Photo</th>
            <th scope="col">Guest</th>
            <th scope="col">Category</th>
            <th scope="col">Contact</th>
            <th scope="col">Upcoming slots</th>
            <th scope="col">Actions</th>
        </tr>
    </thead>
    <tbody>
    <?php if (!$rows): ?>
        <tr><td colspan="6">No guests found.</td></tr>
    <?php endif; ?>

    <?php foreach ($rows as $g): ?>
        <tr>
            <td>
                <?php if (!empty($g['photo'])): ?>
                    <img class="avatar" src="<?= BASE_URL ?>/uploads/photos/<?= e($g['photo']) ?>"
                         alt="Photo of <?= e($g['guest_name']) ?>" width="48" height="48">
                <?php else: ?>
                    <span aria-label="No photo">&mdash;</span>
                <?php endif; ?>
            </td>
            <td>
                <?= e($g['guest_name']) ?>
                <?php if ($g['achievement'] !== ''): ?><br><small><?= e($g['achievement']) ?></small><?php endif; ?>
            </td>
            <td><?= e(category_label($g['category'])) ?></td>
            <td>
                <?= e($g['contact_person']) ?>
                <?php if ($g['contact_phone'] !== ''): ?><br><small><?= e($g['contact_phone']) ?></small><?php endif; ?>
                <?php if ($g['contact_email'] !== ''): ?><br><small><?= e($g['contact_email']) ?></small><?php endif; ?>
            </td>
            <td><?= (int)$g['upcoming_slots'] ?></td>
            <td class="actions">
                <a href="guests.php?slots=<?= (int)$g['guest_id'] ?>">Time slots</a>
                <a href="guests.php?edit=<?= (int)$g['guest_id'] ?>">Edit</a>
                <form method="post" action="guests.php"
                      onsubmit="return confirm('Delete this guest and all their time slots? This cannot be undone.');">
                    <?= csrf_field() ?>
                    <input type="hidden" name="guest_id" value="<?= (int)$g['guest_id'] ?>">
                    <button type="submit" name="action" value="delete_guest">Delete</button>
                </form>
            </td>
        </tr>
    <?php endforeach; ?>
    </tbody>
</table>
</div>
<?php endif; ?>

<?php require __DIR__ . '/includes/footer.php'; ?>