<?php
require_once __DIR__ . '/includes/auth.php';
require_role('admin', 'rj');

date_default_timezone_set('Asia/Kuala_Lumpur');   // tip: move this line into includes/auth.php so every page uses it

const AV_STATUSES = ['available', 'unavailable'];

$isAdmin   = has_role('admin');
$myStaffId = current_user()['staff_id'];          // null for admin
$today     = date('Y-m-d');

if (!$isAdmin && $myStaffId === null) {
    http_response_code(403);
    exit('No staff profile is linked to this account.');
}

function flash(string $type, string $msg): void
{
    $_SESSION['flash'] = ['type' => $type, 'msg' => $msg];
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

function load_slot(PDO $pdo, int $id)
{
    $stmt = $pdo->prepare(
        'SELECT a.availability_id, a.staff_id, a.available_date, a.start_time, a.end_time, a.status, s.full_name
         FROM rj_availability a JOIN staff s ON s.staff_id = a.staff_id
         WHERE a.availability_id = ?'
    );
    $stmt->execute([$id]);
    return $stmt->fetch();
}

/** Is a scheduled interview inside this slot? Then the slot must not be changed or removed. */
function has_scheduled_session(PDO $pdo, array $slot): bool
{
    $stmt = $pdo->prepare(
        'SELECT COUNT(*) FROM interview_sessions
         WHERE rj_id = ? AND session_date = ? AND status = "scheduled"
           AND start_time < ? AND end_time > ?'
    );
    $stmt->execute([$slot['staff_id'], $slot['available_date'], $slot['end_time'], $slot['start_time']]);
    return $stmt->fetchColumn() > 0;
}

/** RJs may only touch their own slots (stops tampering with another RJ's IDs). */
function can_touch(array $slot, bool $isAdmin, ?int $myStaffId): bool
{
    return $isAdmin || (int)$slot['staff_id'] === (int)$myStaffId;
}

/* ---------- Handle POST ---------- */

$errors = [];
$form   = null;
$formId = 0;

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    csrf_verify();
    $action  = $_POST['action'] ?? '';
    $availId = (int)($_POST['availability_id'] ?? 0);

    /* ----- Create / update ----- */
    if ($action === 'save') {
        $form = [
            'staff_id'       => $isAdmin ? (int)($_POST['staff_id'] ?? 0) : (int)$myStaffId,
            'available_date' => trim($_POST['available_date'] ?? ''),
            'start_time'     => trim($_POST['start_time'] ?? ''),
            'end_time'       => trim($_POST['end_time'] ?? ''),
            'status'         => $_POST['status'] ?? '',
        ];
        $formId = $availId;
        $old    = null;

        if ($availId > 0) {
            $old = load_slot($pdo, $availId);
            if (!$old || !can_touch($old, $isAdmin, $myStaffId)) {
                http_response_code(403);
                exit('You are not allowed to change this slot.');
            }
            $form['staff_id'] = (int)$old['staff_id'];   // the RJ cannot be changed when editing

            if ($old['available_date'] < $today) {
                $errors[] = 'Past slots cannot be edited.';
            } elseif ($old['status'] === 'available' && has_scheduled_session($pdo, $old)) {
                $errors[] = 'An interview is already scheduled in this slot, so it cannot be changed. Submit a leave request instead.';
            }
        }

        // Validation
        $stmt = $pdo->prepare('SELECT COUNT(*) FROM staff WHERE staff_id = ? AND staff_type = "rj" AND status = "active"');
        $stmt->execute([$form['staff_id']]);
        if ($stmt->fetchColumn() == 0) {
            $errors[] = 'Choose a valid, active RJ.';
        }
        if (!valid_date($form['available_date'])) {
            $errors[] = 'Enter a valid date.';
        } elseif ($form['available_date'] < $today) {
            $errors[] = 'The date cannot be in the past.';
        }
        if (!valid_time($form['start_time']) || !valid_time($form['end_time'])) {
            $errors[] = 'Enter a valid start and end time.';
        } elseif ($form['end_time'] <= $form['start_time']) {
            $errors[] = 'End time must be later than start time.';
        }
        if (!in_array($form['status'], AV_STATUSES, true)) {
            $errors[] = 'Choose a valid status.';
        }

        // No overlapping slots for the same RJ on the same day
        if (!$errors) {
            $stmt = $pdo->prepare(
                'SELECT COUNT(*) FROM rj_availability
                 WHERE staff_id = ? AND available_date = ?
                   AND start_time < ? AND end_time > ? AND availability_id <> ?'
            );
            $stmt->execute([$form['staff_id'], $form['available_date'],
                            $form['end_time'] . ':00', $form['start_time'] . ':00', $availId]);
            if ($stmt->fetchColumn() > 0) {
                $errors[] = 'This overlaps another slot for the same RJ on that day.';
            }
        }

        if (!$errors) {
            try {
                if ($availId === 0) {
                    $pdo->prepare(
                        'INSERT INTO rj_availability (staff_id, available_date, start_time, end_time, status)
                         VALUES (?, ?, ?, ?, ?)'
                    )->execute([$form['staff_id'], $form['available_date'],
                                $form['start_time'] . ':00', $form['end_time'] . ':00', $form['status']]);
                    flash('success', 'Availability slot added.');
                } else {
                    $pdo->prepare(
                        'UPDATE rj_availability SET available_date = ?, start_time = ?, end_time = ?, status = ?
                         WHERE availability_id = ?'
                    )->execute([$form['available_date'], $form['start_time'] . ':00',
                                $form['end_time'] . ':00', $form['status'], $availId]);
                    flash('success', 'Availability slot updated.');
                }
                redirect('availability.php');
            } catch (PDOException $ex) {
                error_log('Availability save failed: ' . $ex->getMessage());
                $errors[] = 'Could not save. Please try again.';
            }
        }
    }

    /* ----- Delete ----- */
    elseif ($action === 'delete') {
        $slot = load_slot($pdo, $availId);
        if (!$slot || !can_touch($slot, $isAdmin, $myStaffId)) {
            http_response_code(403);
            exit('You are not allowed to delete this slot.');
        }
        if ($slot['status'] === 'available' && has_scheduled_session($pdo, $slot)) {
            flash('error', 'An interview is scheduled in this slot, so it cannot be deleted. Submit a leave request instead.');
        } else {
            $pdo->prepare('DELETE FROM rj_availability WHERE availability_id = ?')->execute([$availId]);
            flash('success', 'Availability slot deleted.');
        }
        redirect('availability.php');
    }
}

/* ---------- Decide: form or list ---------- */

$showForm      = false;
$formStaffName = '';

if ($form !== null) {                                   // validation failed: show the input again
    $showForm = true;
} elseif (($_GET['action'] ?? '') === 'add') {
    $showForm = true;
    $form = ['staff_id' => (int)$myStaffId, 'available_date' => '', 'start_time' => '',
             'end_time' => '', 'status' => 'available'];
} elseif (isset($_GET['edit'])) {
    $formId = (int)$_GET['edit'];
    $slot   = load_slot($pdo, $formId);
    if (!$slot || !can_touch($slot, $isAdmin, $myStaffId)) {
        flash('error', 'Slot not found.');
        redirect('availability.php');
    }
    if ($slot['available_date'] < $today) {
        flash('error', 'Past slots cannot be edited.');
        redirect('availability.php');
    }
    $showForm = true;
    $form = [
        'staff_id'       => (int)$slot['staff_id'],
        'available_date' => $slot['available_date'],
        'start_time'     => substr($slot['start_time'], 0, 5),
        'end_time'       => substr($slot['end_time'], 0, 5),
        'status'         => $slot['status'],
    ];
}

if ($showForm && $formId > 0) {
    $stmt = $pdo->prepare('SELECT full_name FROM staff WHERE staff_id = ?');
    $stmt->execute([$form['staff_id']]);
    $formStaffName = (string)$stmt->fetchColumn();
}

// RJ dropdown (admin only)
$rjs = [];
if ($isAdmin) {
    $rjs = $pdo->query('SELECT staff_id, full_name, status FROM staff WHERE staff_type = "rj" ORDER BY status ASC, full_name ASC')->fetchAll();
}

$rows = [];
$fRj = 0; $fStatus = ''; $showPast = false;

if (!$showForm) {
    $fRj      = $isAdmin ? (int)($_GET['rj'] ?? 0) : (int)$myStaffId;
    $fStatus  = $_GET['status'] ?? '';
    $showPast = !empty($_GET['past']);

    $sql = 'SELECT a.availability_id, a.staff_id, a.available_date, a.start_time, a.end_time, a.status, s.full_name
            FROM rj_availability a JOIN staff s ON s.staff_id = a.staff_id
            WHERE 1 = 1';
    $params = [];

    if (!$isAdmin) {                       // RJs only ever see their own slots
        $sql .= ' AND a.staff_id = ?';
        $params[] = (int)$myStaffId;
    } elseif ($fRj > 0) {
        $sql .= ' AND a.staff_id = ?';
        $params[] = $fRj;
    }
    if (in_array($fStatus, AV_STATUSES, true)) {
        $sql .= ' AND a.status = ?';
        $params[] = $fStatus;
    }
    if (!$showPast) {
        $sql .= ' AND a.available_date >= ?';
        $params[] = $today;
    }
    $sql .= ' ORDER BY a.available_date ASC, a.start_time ASC, s.full_name ASC';

    $stmt = $pdo->prepare($sql);
    $stmt->execute($params);
    $rows = $stmt->fetchAll();
}

$flash = $_SESSION['flash'] ?? null;
unset($_SESSION['flash']);

$pageTitle = 'RJ Availability';
require __DIR__ . '/includes/header.php';
?>
<link rel="stylesheet" href="style.css">
<h1>RJ Availability</h1>
<p class="hint">
    <?= $isAdmin
        ? 'Times when each RJ can host the weekly interview. The scheduler only offers RJs who have an available slot covering the session.'
        : 'Tell the station when you are free to host the weekly interview. Keep this up to date so you are offered the right sessions.' ?>
</p>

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

<?php if ($showForm): ?>
<!-- ===================== ADD / EDIT FORM ===================== -->
<section class="card">
    <h2><?= $formId > 0 ? 'Edit Availability' : 'Add Availability' ?></h2>

    <form method="post" action="availability.php" novalidate>
        <?= csrf_field() ?>
        <input type="hidden" name="action" value="save">
        <input type="hidden" name="availability_id" value="<?= (int)$formId ?>">

        <?php if ($isAdmin && $formId === 0): ?>
            <label for="staff_id">RJ</label>
            <select id="staff_id" name="staff_id" required>
                <option value="">Select an RJ</option>
                <?php foreach ($rjs as $rj): ?>
                    <?php if ($rj['status'] === 'active'): ?>
                        <option value="<?= (int)$rj['staff_id'] ?>" <?= (int)$form['staff_id'] === (int)$rj['staff_id'] ? 'selected' : '' ?>>
                            <?= e($rj['full_name']) ?>
                        </option>
                    <?php endif; ?>
                <?php endforeach; ?>
            </select>
        <?php elseif ($isAdmin): ?>
            <p><strong>RJ:</strong> <?= e($formStaffName) ?></p>
        <?php endif; ?>

        <label for="available_date">Date</label>
        <input type="date" id="available_date" name="available_date" min="<?= e($today) ?>"
               value="<?= e($form['available_date']) ?>" required>

        <label for="start_time">Start time</label>
        <input type="time" id="start_time" name="start_time" value="<?= e($form['start_time']) ?>" required>

        <label for="end_time">End time</label>
        <input type="time" id="end_time" name="end_time" value="<?= e($form['end_time']) ?>" required>

        <label for="status">Status</label>
        <select id="status" name="status" required>
            <option value="available"   <?= $form['status'] === 'available' ? 'selected' : '' ?>>Available</option>
            <option value="unavailable" <?= $form['status'] === 'unavailable' ? 'selected' : '' ?>>Unavailable (blocked)</option>
        </select>
        <small>Use "Unavailable" to block a time you cannot do, for example a medical appointment.</small>

        <button type="submit"><?= $formId > 0 ? 'Save Changes' : 'Add Slot' ?></button>
        <a class="button-link" href="availability.php">Cancel</a>
    </form>
</section>

<?php else: ?>
<!-- ===================== LIST ===================== -->
<section class="card">
    <form method="get" action="availability.php" class="filter-bar">
        <?php if ($isAdmin): ?>
            <label for="rj">RJ</label>
            <select id="rj" name="rj">
                <option value="0">All RJs</option>
                <?php foreach ($rjs as $rj): ?>
                    <option value="<?= (int)$rj['staff_id'] ?>" <?= $fRj === (int)$rj['staff_id'] ? 'selected' : '' ?>>
                        <?= e($rj['full_name']) ?><?= $rj['status'] === 'inactive' ? ' (inactive)' : '' ?>
                    </option>
                <?php endforeach; ?>
            </select>
        <?php endif; ?>

        <label for="status">Status</label>
        <select id="status" name="status">
            <option value="">All</option>
            <option value="available"   <?= $fStatus === 'available' ? 'selected' : '' ?>>Available</option>
            <option value="unavailable" <?= $fStatus === 'unavailable' ? 'selected' : '' ?>>Unavailable</option>
        </select>

        <label class="checkbox">
            <input type="checkbox" name="past" value="1" <?= $showPast ? 'checked' : '' ?>> Include past dates
        </label>

        <button type="submit">Filter</button>
        <a class="button-link" href="availability.php">Reset</a>
        <a class="button-link primary" href="availability.php?action=add">+ Add Slot</a>
    </form>
</section>

<div class="table-wrap">
<table>
    <caption>Availability slots (<?= count($rows) ?>)</caption>
    <thead>
        <tr>
            <?php if ($isAdmin): ?><th scope="col">RJ</th><?php endif; ?>
            <th scope="col">Date</th>
            <th scope="col">Time</th>
            <th scope="col">Status</th>
            <th scope="col">Actions</th>
        </tr>
    </thead>
    <tbody>
    <?php if (!$rows): ?>
        <tr><td colspan="<?= $isAdmin ? 5 : 4 ?>">No availability slots found.</td></tr>
    <?php endif; ?>

    <?php foreach ($rows as $r): ?>
        <?php $isPast = $r['available_date'] < $today; ?>
        <tr>
            <?php if ($isAdmin): ?><td><?= e($r['full_name']) ?></td><?php endif; ?>
            <td><?= e(date('D, j M Y', strtotime($r['available_date']))) ?><?= $isPast ? ' <small>(past)</small>' : '' ?></td>
            <td><?= e(substr($r['start_time'], 0, 5)) ?> to <?= e(substr($r['end_time'], 0, 5)) ?></td>
            <td><?= e(ucfirst($r['status'])) ?></td>
            <td class="actions">
                <?php if (!$isPast): ?>
                    <a href="availability.php?edit=<?= (int)$r['availability_id'] ?>">Edit</a>
                <?php endif; ?>
                <form method="post" action="availability.php"
                      onsubmit="return confirm('Delete this availability slot?');">
                    <?= csrf_field() ?>
                    <input type="hidden" name="availability_id" value="<?= (int)$r['availability_id'] ?>">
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