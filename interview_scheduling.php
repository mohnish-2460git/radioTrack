<?php
require_once __DIR__ . '/includes/auth.php';
require_once __DIR__ . '/includes/functions.php';
require_role('admin', 'producer');

date_default_timezone_set('Asia/Kuala_Lumpur');   // tip: move this line into includes/auth.php

const ELIGIBLE_LEVELS = ['senior', 'expert'];     // only experienced RJs host high-profile guests
const STATUSES        = ['scheduled', 'completed', 'cancelled', 'rescheduled'];

$today  = date('Y-m-d');
$userId = (int)current_user()['user_id'];

/* ===================== Helpers ===================== */

function load_guest_slot(PDO $pdo, int $id)
{
    $stmt = $pdo->prepare(
        'SELECT a.guest_avail_id, a.guest_id, a.available_date, a.start_time, a.end_time, g.guest_name
         FROM guest_availability a JOIN guests g ON g.guest_id = a.guest_id
         WHERE a.guest_avail_id = ?'
    );
    $stmt->execute([$id]);
    return $stmt->fetch();
}

function load_session(PDO $pdo, int $id)
{
    $stmt = $pdo->prepare(
        'SELECT i.*, g.guest_name, r.full_name AS rj_name, t.full_name AS tech_name
         FROM interview_sessions i
         JOIN guests g ON g.guest_id = i.guest_id
         JOIN staff r  ON r.staff_id = i.rj_id
         JOIN staff t  ON t.staff_id = i.technician_id
         WHERE i.session_id = ?'
    );
    $stmt->execute([$id]);
    return $stmt->fetch();
}

/** The session window must be valid and sit inside the guest's available slot. */
function validate_window(array $slot, string $start, string $end, string $today, array &$errors): void
{
    $re = '/^([01]\d|2[0-3]):[0-5]\d$/';
    if (!preg_match($re, $start) || !preg_match($re, $end)) {
        $errors[] = 'Enter a valid start and end time.';
        return;
    }
    if ($end <= $start) {
        $errors[] = 'End time must be later than start time.';
        return;
    }
    if ($start < hm($slot['start_time']) || $end > hm($slot['end_time'])) {
        $errors[] = 'The session must fall inside the guest\'s available time (' . hm($slot['start_time']) . ' to ' . hm($slot['end_time']) . ').';
    }
    if ($slot['available_date'] < $today) {
        $errors[] = 'That date has already passed.';
    }
}

/** Is the guest already booked for another scheduled session at this time? */
function guest_busy(PDO $pdo, int $guestId, string $date, string $start, string $end, int $excludeId = 0): bool
{
    $stmt = $pdo->prepare(
        'SELECT COUNT(*) FROM interview_sessions
         WHERE guest_id = ? AND session_date = ? AND status = "scheduled"
           AND start_time < ? AND end_time > ? AND session_id <> ?'
    );
    $stmt->execute([$guestId, $date, $end . ':00', $start . ':00', $excludeId]);
    return $stmt->fetchColumn() > 0;
}

/** How many other scheduled interviews are in the same week? (the show airs weekly) */
function week_conflicts(PDO $pdo, string $date, int $excludeId = 0): int
{
    $stmt = $pdo->prepare(
        'SELECT COUNT(*) FROM interview_sessions
         WHERE status = "scheduled" AND YEARWEEK(session_date, 1) = YEARWEEK(?, 1) AND session_id <> ?'
    );
    $stmt->execute([$date, $excludeId]);
    return (int)$stmt->fetchColumn();
}

/* ===================== Handle POST ===================== */

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    csrf_verify();
    $action = $_POST['action'] ?? '';

    /* ----- Create a session ----- */
    if ($action === 'create') {
        $slotId = (int)($_POST['slot'] ?? 0);
        $start  = trim($_POST['start'] ?? '');
        $end    = trim($_POST['end'] ?? '');
        $rjId   = (int)($_POST['rj_id'] ?? 0);
        $techId = (int)($_POST['technician_id'] ?? 0);
        $back   = "interview_scheduling.php?new=1&slot={$slotId}&start=" . urlencode($start) . '&end=' . urlencode($end);

        $slot = load_guest_slot($pdo, $slotId);
        if (!$slot) {
            flash('error', 'Guest time slot not found.');
            redirect('interview_scheduling.php?new=1');
        }

        $errors = [];
        validate_window($slot, $start, $end, $today, $errors);
        if (!$errors && guest_busy($pdo, (int)$slot['guest_id'], $slot['available_date'], $start, $end)) {
            $errors[] = 'This guest already has an interview at that time.';
        }

        // Re-check eligibility on the server. Never trust the form.
        if (!$errors) {
            $rjs   = eligible_rjs($pdo, $slot['available_date'], $start, $end);
            $techs = eligible_technicians($pdo, $slot['available_date'], $start, $end);
            if (!isset($rjs[$rjId]))     { $errors[] = 'The chosen RJ is not eligible for this session.'; }
            if (!isset($techs[$techId])) { $errors[] = 'The chosen technician is not available for this session.'; }
        }

        if ($errors) {
            flash('error', implode(' ', $errors));
            redirect($back);
        }

        try {
            $pdo->beginTransaction();

            $pdo->prepare(
                'INSERT INTO interview_sessions
                    (guest_id, rj_id, technician_id, session_date, start_time, end_time, status, original_rj_id, created_by, created_at)
                 VALUES (?, ?, ?, ?, ?, ?, "scheduled", NULL, ?, NOW())'
            )->execute([$slot['guest_id'], $rjId, $techId, $slot['available_date'],
                        $start . ':00', $end . ':00', $userId]);
            $sessionId = (int)$pdo->lastInsertId();

            // Default preparation tasks for the RJ (due dates never earlier than today)
            $tasks = [['Research the guest', 3], ['Draft interview questions', 2], ['Submit questions for producer review', 1]];
            $ins   = $pdo->prepare('INSERT INTO prep_tasks (session_id, task_title, task_notes, due_date, status) VALUES (?, ?, "", ?, "pending")');
            foreach ($tasks as [$title, $daysBefore]) {
                $due = date('Y-m-d', strtotime($slot['available_date'] . " -{$daysBefore} days"));
                $ins->execute([$sessionId, $title, max($due, $today)]);
            }

            // This RJ has now had their turn: fair rotation moves on
            $pdo->prepare('UPDATE rotation_list SET last_assigned_date = ? WHERE staff_id = ?')
                ->execute([$slot['available_date'], $rjId]);

            $pdo->commit();

            $msg = "Interview with {$slot['guest_name']} scheduled with {$rjs[$rjId]['full_name']} and {$techs[$techId]['full_name']}. Preparation tasks were created.";
            if (week_conflicts($pdo, $slot['available_date'], $sessionId) > 0) {
                $msg .= ' Note: another interview is already scheduled in the same week.';
            }
            flash('success', $msg);
            redirect('interview_scheduling.php');
        } catch (PDOException $ex) {
            $pdo->rollBack();
            error_log('Create session failed: ' . $ex->getMessage());
            flash('error', 'Could not save the session. Please try again.');
            redirect($back);
        }
    }

    /* ----- Change RJ / technician on an existing session ----- */
    elseif ($action === 'update_session') {
        $sessionId = (int)($_POST['session_id'] ?? 0);
        $rjId      = (int)($_POST['rj_id'] ?? 0);
        $techId    = (int)($_POST['technician_id'] ?? 0);

        $session = load_session($pdo, $sessionId);
        if (!$session || $session['status'] !== 'scheduled' || $session['session_date'] < $today) {
            flash('error', 'Only upcoming scheduled sessions can be changed.');
            redirect('interview_scheduling.php');
        }

        $start = hm($session['start_time']);
        $end   = hm($session['end_time']);
        $rjs   = eligible_rjs($pdo, $session['session_date'], $start, $end, $sessionId);
        $techs = eligible_technicians($pdo, $session['session_date'], $start, $end, $sessionId);

        $errors = [];
        if (!isset($rjs[$rjId]))     { $errors[] = 'The chosen RJ is not eligible for this session.'; }
        if (!isset($techs[$techId])) { $errors[] = 'The chosen technician is not available for this session.'; }
        if ($errors) {
            flash('error', implode(' ', $errors));
            redirect('interview_scheduling.php?edit=' . $sessionId);
        }

        try {
            $pdo->beginTransaction();

            if ($rjId !== (int)$session['rj_id']) {
                // Keep the first RJ on record, so reports can show who was replaced
                $pdo->prepare('UPDATE interview_sessions SET rj_id = ?, original_rj_id = COALESCE(original_rj_id, ?) WHERE session_id = ?')
                    ->execute([$rjId, $session['rj_id'], $sessionId]);
                $pdo->prepare('UPDATE rotation_list SET last_assigned_date = ? WHERE staff_id = ?')
                    ->execute([$session['session_date'], $rjId]);
            }
            $pdo->prepare('UPDATE interview_sessions SET technician_id = ? WHERE session_id = ?')
                ->execute([$techId, $sessionId]);

            $pdo->commit();
            flash('success', 'Session updated.');
        } catch (PDOException $ex) {
            $pdo->rollBack();
            error_log('Update session failed: ' . $ex->getMessage());
            flash('error', 'Could not update the session. Please try again.');
        }
        redirect('interview_scheduling.php');
    }

    /* ----- Cancel / complete ----- */
    elseif ($action === 'cancel' || $action === 'complete') {
        $sessionId = (int)($_POST['session_id'] ?? 0);
        $session   = load_session($pdo, $sessionId);

        if (!$session || $session['status'] !== 'scheduled') {
            flash('error', 'Only scheduled sessions can be changed.');
        } elseif ($action === 'complete' && $session['session_date'] > $today) {
            flash('error', 'A session can only be marked completed on or after its date.');
        } else {
            $new = $action === 'cancel' ? 'cancelled' : 'completed';
            $pdo->prepare('UPDATE interview_sessions SET status = ? WHERE session_id = ?')->execute([$new, $sessionId]);
            flash('success', "Session with {$session['guest_name']} marked as {$new}.");
        }
        redirect('interview_scheduling.php');
    }

    /* ----- Delete (scheduled or cancelled only, and only if there is no history) ----- */
    elseif ($action === 'delete') {
        $sessionId = (int)($_POST['session_id'] ?? 0);
        $session   = load_session($pdo, $sessionId);

        if (!$session || !in_array($session['status'], ['scheduled', 'cancelled'], true)) {
            flash('error', 'Completed sessions are kept as records and cannot be deleted.');
        } else {
            try {
                $pdo->beginTransaction();
                $pdo->prepare('DELETE FROM prep_tasks WHERE session_id = ?')->execute([$sessionId]);
                $pdo->prepare('DELETE FROM interview_sessions WHERE session_id = ?')->execute([$sessionId]);
                $pdo->commit();
                flash('success', 'Session deleted.');
            } catch (PDOException $ex) {
                $pdo->rollBack();
                if ($ex->getCode() === '23000') {   // leave requests or attendance exist
                    flash('error', 'This session has leave or attendance records. Cancel it instead of deleting.');
                } else {
                    error_log('Delete session failed: ' . $ex->getMessage());
                    flash('error', 'Could not delete. Please try again.');
                }
            }
        }
        redirect('interview_scheduling.php');
    }
}

/* ===================== Decide the view (GET) ===================== */

$mode   = 'list';       // list | pick | assign | edit
$errors = [];
$slot = $session = null;
$start = $end = '';
$rjs = $techs = [];
$weekWarning = false;

if (isset($_GET['new'])) {
    $mode   = 'pick';
    $slotId = (int)($_GET['slot'] ?? 0);

    if ($slotId > 0) {                       // step 2: the slot was chosen, so find who is eligible
        $slot  = load_guest_slot($pdo, $slotId);
        $start = trim($_GET['start'] ?? '');
        $end   = trim($_GET['end'] ?? '');

        if (!$slot) {
            $errors[] = 'Guest time slot not found.';
        } else {
            validate_window($slot, $start, $end, $today, $errors);
            if (!$errors && guest_busy($pdo, (int)$slot['guest_id'], $slot['available_date'], $start, $end)) {
                $errors[] = 'This guest already has an interview at that time.';
            }
            if (!$errors) {
                $mode        = 'assign';
                $rjs         = eligible_rjs($pdo, $slot['available_date'], $start, $end);
                $techs       = eligible_technicians($pdo, $slot['available_date'], $start, $end);
                $weekWarning = week_conflicts($pdo, $slot['available_date']) > 0;
            }
        }
    }
} elseif (isset($_GET['edit'])) {
    $session = load_session($pdo, (int)$_GET['edit']);
    if (!$session || $session['status'] !== 'scheduled' || $session['session_date'] < $today) {
        flash('error', 'Only upcoming scheduled sessions can be changed.');
        redirect('interview_scheduling.php');
    }
    $mode  = 'edit';
    $start = hm($session['start_time']);
    $end   = hm($session['end_time']);
    $rjs   = eligible_rjs($pdo, $session['session_date'], $start, $end, (int)$session['session_id']);
    $techs = eligible_technicians($pdo, $session['session_date'], $start, $end, (int)$session['session_id']);
}

// Step 1 needs the list of upcoming guest time slots
$pickSlots = [];
if ($mode === 'pick') {
    $stmt = $pdo->prepare(
        'SELECT a.guest_avail_id, a.available_date, a.start_time, a.end_time, g.guest_name
         FROM guest_availability a JOIN guests g ON g.guest_id = a.guest_id
         WHERE a.available_date >= ?
         ORDER BY a.available_date ASC, a.start_time ASC, g.guest_name ASC'
    );
    $stmt->execute([$today]);
    $pickSlots = $stmt->fetchAll();
}

// The session list
$rows = [];
$fStatus = '';
$showPast = false;
if ($mode === 'list') {
    $fStatus  = $_GET['status'] ?? '';
    $showPast = !empty($_GET['past']);

    $sql = 'SELECT i.session_id, i.session_date, i.start_time, i.end_time, i.status, i.original_rj_id,
                   g.guest_name, r.full_name AS rj_name, t.full_name AS tech_name, o.full_name AS orig_name
            FROM interview_sessions i
            JOIN guests g ON g.guest_id = i.guest_id
            JOIN staff r  ON r.staff_id = i.rj_id
            JOIN staff t  ON t.staff_id = i.technician_id
            LEFT JOIN staff o ON o.staff_id = i.original_rj_id
            WHERE 1 = 1';
    $params = [];
    if (in_array($fStatus, STATUSES, true)) {
        $sql .= ' AND i.status = ?';
        $params[] = $fStatus;
    }
    if (!$showPast) {
        $sql .= ' AND i.session_date >= ?';
        $params[] = $today;
    }
    $sql .= ' ORDER BY i.session_date ASC, i.start_time ASC';

    $stmt = $pdo->prepare($sql);
    $stmt->execute($params);
    $rows = $stmt->fetchAll();
}

$flash = $_SESSION['flash'] ?? null;
unset($_SESSION['flash']);

$pageTitle = 'Interview Scheduling';
require __DIR__ . '/includes/header.php';
?>
<link rel="stylesheet" href="style.css">
<h1>Interview Scheduling</h1>

<?php if ($flash): ?>
    <div class="alert alert-<?= e($flash['type']) ?>" role="<?= $flash['type'] === 'error' ? 'alert' : 'status' ?>">
        <?= e($flash['msg']) ?>
    </div>
<?php endif; ?>

<?php if ($errors): ?>
    <div class="alert alert-error" role="alert">
        <ul>
            <?php foreach ($errors as $err): ?><li><?= e($err) ?></li><?php endforeach; ?>
        </ul>
    </div>
<?php endif; ?>

<?php if ($mode === 'pick'): ?>
<!-- ===================== STEP 1: choose guest slot and time ===================== -->
<p><a href="interview_scheduling.php">&larr; Back to sessions</a></p>

<section class="card">
    <h2>Step 1: Choose the guest and time</h2>

    <?php if (!$pickSlots): ?>
        <p>No upcoming guest time slots. <a href="guests.php">Add a guest and their available times</a> first.</p>
    <?php else: ?>
    <form method="get" action="interview_scheduling.php" novalidate>
        <input type="hidden" name="new" value="1">

        <label for="slot">Guest and available time</label>
        <select id="slot" name="slot" required>
            <option value="">Select a guest time slot</option>
            <?php foreach ($pickSlots as $p): ?>
                <option value="<?= (int)$p['guest_avail_id'] ?>"
                        <?= isset($slot['guest_avail_id']) && (int)$slot['guest_avail_id'] === (int)$p['guest_avail_id'] ? 'selected' : '' ?>>
                    <?= e($p['guest_name']) ?>: <?= e(date('D, j M Y', strtotime($p['available_date']))) ?>,
                    <?= e(hm($p['start_time'])) ?> to <?= e(hm($p['end_time'])) ?>
                </option>
            <?php endforeach; ?>
        </select>

        <label for="start">Interview start time</label>
        <input type="time" id="start" name="start" value="<?= e($start) ?>" required>

        <label for="end">Interview end time</label>
        <input type="time" id="end" name="end" value="<?= e($end) ?>" required>
        <small>The interview must fall inside the guest's available time.</small>

        <button type="submit">Find eligible staff</button>
    </form>
    <?php endif; ?>
</section>

<?php elseif ($mode === 'assign'): ?>
<!-- ===================== STEP 2: choose RJ and technician ===================== -->
<p><a href="interview_scheduling.php?new=1">&larr; Change guest or time</a></p>

<section class="card">
    <h2>Step 2: Assign the team</h2>
    <p>
        <strong><?= e($slot['guest_name']) ?></strong><br>
        <?= e(date('l, j F Y', strtotime($slot['available_date']))) ?>,
        <?= e($start) ?> to <?= e($end) ?>
    </p>
    <?php if ($weekWarning): ?>
        <p class="alert alert-info" role="status">Another interview is already scheduled in the same week. The show airs weekly, so check this is intended.</p>
    <?php endif; ?>
</section>

<form method="post" action="interview_scheduling.php" novalidate>
    <?= csrf_field() ?>
    <input type="hidden" name="action" value="create">
    <input type="hidden" name="slot" value="<?= (int)$slot['guest_avail_id'] ?>">
    <input type="hidden" name="start" value="<?= e($start) ?>">
    <input type="hidden" name="end" value="<?= e($end) ?>">

    <section class="card">
        <h2>Eligible RJs (<?= count($rjs) ?>)</h2>
        <p class="hint">Senior or expert RJs in the rotation, free at this time, with no approved leave that day. The first one has waited longest since their last turn.</p>

        <?php if (!$rjs): ?>
            <p class="alert alert-error" role="alert">
                No eligible RJ. Check that an RJ has an <a href="availability.php">available slot</a> covering
                <?= e($start) ?> to <?= e($end) ?> on this date, and that they are in the rotation.
            </p>
        <?php else: ?>
        <div class="table-wrap">
        <table>
            <thead>
                <tr><th scope="col">Select</th><th scope="col">RJ</th><th scope="col">Level</th>
                    <th scope="col">Years</th><th scope="col">Last turn</th><th scope="col"></th></tr>
            </thead>
            <tbody>
            <?php $first = true; foreach ($rjs as $r): ?>
                <tr>
                    <td><input type="radio" id="rj<?= (int)$r['staff_id'] ?>" name="rj_id" value="<?= (int)$r['staff_id'] ?>"
                               <?= $first ? 'checked' : '' ?> required></td>
                    <td><label for="rj<?= (int)$r['staff_id'] ?>"><?= e($r['full_name']) ?></label></td>
                    <td><?= e(ucfirst($r['experience_level'])) ?></td>
                    <td><?= e($r['years_experience']) ?></td>
                    <td><?= $r['last_assigned_date'] ? e(date('j M Y', strtotime($r['last_assigned_date']))) : 'Never' ?></td>
                    <td><?= $first ? '<strong>Suggested</strong>' : '' ?></td>
                </tr>
            <?php $first = false; endforeach; ?>
            </tbody>
        </table>
        </div>
        <?php endif; ?>
    </section>

    <section class="card">
        <h2>Technician (<?= count($techs) ?> available)</h2>
        <?php if (!$techs): ?>
            <p class="alert alert-error" role="alert">No technician is available at this time. Check <a href="staff.php">staff</a> status and other sessions.</p>
        <?php else: ?>
            <label for="technician_id">Technician</label>
            <select id="technician_id" name="technician_id" required>
                <?php foreach ($techs as $t): ?>
                    <option value="<?= (int)$t['staff_id'] ?>"><?= e($t['full_name']) ?> (<?= e(ucfirst($t['experience_level'])) ?>, <?= e($t['years_experience']) ?> yrs)</option>
                <?php endforeach; ?>
            </select>
        <?php endif; ?>
    </section>

    <?php if ($rjs && $techs): ?>
        <button type="submit">Confirm Session</button>
    <?php endif; ?>
    <a class="button-link" href="interview_scheduling.php">Cancel</a>
</form>

<?php elseif ($mode === 'edit'): ?>
<!-- ===================== CHANGE RJ / TECHNICIAN ===================== -->
<p><a href="interview_scheduling.php">&larr; Back to sessions</a></p>

<section class="card">
    <h2>Change staff for this session</h2>
    <p>
        <strong><?= e($session['guest_name']) ?></strong><br>
        <?= e(date('l, j F Y', strtotime($session['session_date']))) ?>, <?= e($start) ?> to <?= e($end) ?><br>
        Current RJ: <?= e($session['rj_name']) ?> &middot; Technician: <?= e($session['tech_name']) ?>
    </p>
</section>

<form method="post" action="interview_scheduling.php" novalidate>
    <?= csrf_field() ?>
    <input type="hidden" name="action" value="update_session">
    <input type="hidden" name="session_id" value="<?= (int)$session['session_id'] ?>">

    <section class="card">
        <h2>RJ</h2>
        <?php if (!$rjs): ?>
            <p class="alert alert-error" role="alert">No RJ is currently eligible for this session.</p>
        <?php else: ?>
            <?php $firstRj = array_key_first($rjs); ?>
            <?php foreach ($rjs as $r): ?>
                <?php $checked = isset($rjs[(int)$session['rj_id']]) ? (int)$session['rj_id'] === (int)$r['staff_id'] : (int)$r['staff_id'] === $firstRj; ?>
                <div>
                    <input type="radio" id="rj<?= (int)$r['staff_id'] ?>" name="rj_id" value="<?= (int)$r['staff_id'] ?>" <?= $checked ? 'checked' : '' ?> required>
                    <label for="rj<?= (int)$r['staff_id'] ?>">
                        <?= e($r['full_name']) ?> (<?= e(ucfirst($r['experience_level'])) ?>,
                        last turn: <?= $r['last_assigned_date'] ? e(date('j M Y', strtotime($r['last_assigned_date']))) : 'never' ?>)
                        <?= (int)$r['staff_id'] === (int)$session['rj_id'] ? ' <small>current</small>' : '' ?>
                    </label>
                </div>
            <?php endforeach; ?>
        <?php endif; ?>
    </section>

    <section class="card">
        <h2>Technician</h2>
        <?php if (!$techs): ?>
            <p class="alert alert-error" role="alert">No technician is available for this session.</p>
        <?php else: ?>
            <label for="technician_id">Technician</label>
            <select id="technician_id" name="technician_id" required>
                <?php foreach ($techs as $t): ?>
                    <option value="<?= (int)$t['staff_id'] ?>" <?= (int)$t['staff_id'] === (int)$session['technician_id'] ? 'selected' : '' ?>>
                        <?= e($t['full_name']) ?><?= (int)$t['staff_id'] === (int)$session['technician_id'] ? ' (current)' : '' ?>
                    </option>
                <?php endforeach; ?>
            </select>
        <?php endif; ?>
    </section>

    <?php if ($rjs && $techs): ?><button type="submit">Save Changes</button><?php endif; ?>
    <a class="button-link" href="interview_scheduling.php">Cancel</a>
</form>

<?php else: ?>
<!-- ===================== SESSION LIST ===================== -->
<section class="card">
    <form method="get" action="interview_scheduling.php" class="filter-bar">
        <label for="status">Status</label>
        <select id="status" name="status">
            <option value="">All</option>
            <?php foreach (STATUSES as $s): ?>
                <option value="<?= e($s) ?>" <?= $fStatus === $s ? 'selected' : '' ?>><?= e(ucfirst($s)) ?></option>
            <?php endforeach; ?>
        </select>

        <label class="checkbox"><input type="checkbox" name="past" value="1" <?= $showPast ? 'checked' : '' ?>> Include past sessions</label>

        <button type="submit">Filter</button>
        <a class="button-link" href="interview_scheduling.php">Reset</a>
        <a class="button-link primary" href="interview_scheduling.php?new=1">+ Schedule Interview</a>
    </form>
</section>

<div class="table-wrap">
<table>
    <caption>Interview sessions (<?= count($rows) ?>)</caption>
    <thead>
        <tr>
            <th scope="col">Date</th><th scope="col">Time</th><th scope="col">Guest</th>
            <th scope="col">RJ</th><th scope="col">Technician</th><th scope="col">Status</th><th scope="col">Actions</th>
        </tr>
    </thead>
    <tbody>
    <?php if (!$rows): ?>
        <tr><td colspan="7">No sessions found.</td></tr>
    <?php endif; ?>

    <?php foreach ($rows as $r): ?>
        <?php $upcoming = $r['status'] === 'scheduled' && $r['session_date'] >= $today; ?>
        <tr>
            <td><?= e(date('D, j M Y', strtotime($r['session_date']))) ?></td>
            <td><?= e(hm($r['start_time'])) ?> to <?= e(hm($r['end_time'])) ?></td>
            <td><?= e($r['guest_name']) ?></td>
            <td>
                <?= e($r['rj_name']) ?>
                <?php if ($r['orig_name']): ?><br><small>replaced <?= e($r['orig_name']) ?></small><?php endif; ?>
            </td>
            <td><?= e($r['tech_name']) ?></td>
            <td><?= e(ucfirst($r['status'])) ?></td>
            <td class="actions">
                <?php if ($upcoming): ?>
                    <a href="interview_scheduling.php?edit=<?= (int)$r['session_id'] ?>">Change staff</a>
                <?php endif; ?>

                <?php if ($r['status'] === 'scheduled'): ?>
                    <?php if ($r['session_date'] <= $today): ?>
                        <form method="post" action="interview_scheduling.php">
                            <?= csrf_field() ?>
                            <input type="hidden" name="session_id" value="<?= (int)$r['session_id'] ?>">
                            <button type="submit" name="action" value="complete">Mark completed</button>
                        </form>
                    <?php endif; ?>
                    <form method="post" action="interview_scheduling.php" onsubmit="return confirm('Cancel this interview?');">
                        <?= csrf_field() ?>
                        <input type="hidden" name="session_id" value="<?= (int)$r['session_id'] ?>">
                        <button type="submit" name="action" value="cancel">Cancel</button>
                    </form>
                <?php endif; ?>

                <?php if (in_array($r['status'], ['scheduled', 'cancelled'], true)): ?>
                    <form method="post" action="interview_scheduling.php" onsubmit="return confirm('Delete this session permanently?');">
                        <?= csrf_field() ?>
                        <input type="hidden" name="session_id" value="<?= (int)$r['session_id'] ?>">
                        <button type="submit" name="action" value="delete">Delete</button>
                    </form>
                <?php endif; ?>
            </td>
        </tr>
    <?php endforeach; ?>
    </tbody>
</table>
</div>
<?php endif; ?>

<?php require __DIR__ . '/includes/footer.php'; ?>