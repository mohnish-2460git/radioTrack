<?php
require_once __DIR__ . '/includes/auth.php';
require_once __DIR__ . '/includes/functions.php';
require_login();   // every role lands here after login

date_default_timezone_set('Asia/Kuala_Lumpur');   // tip: move this line into includes/auth.php

$user       = current_user();
$today      = date('Y-m-d');
$myStaffId  = $user['staff_id'];                  // null for admin and producer
$isAdmin    = has_role('admin');
$isReviewer = has_role('admin', 'producer');
$isRj       = has_role('rj');
$isTech     = has_role('technician');

/** Run a query that returns one number. */
function count_q(PDO $pdo, string $sql, array $params = []): int
{
    $stmt = $pdo->prepare($sql);
    $stmt->execute($params);
    return (int)$stmt->fetchColumn();
}

/* ===================== On air today (everyone) ===================== */

$stmt = $pdo->prepare(
    'SELECT i.session_id, i.start_time, i.end_time, i.status, i.rj_id, i.technician_id,
            g.guest_name, r.full_name AS rj_name, t.full_name AS tech_name
     FROM interview_sessions i
     JOIN guests g ON g.guest_id = i.guest_id
     JOIN staff r  ON r.staff_id = i.rj_id
     JOIN staff t  ON t.staff_id = i.technician_id
     WHERE i.session_date = ? AND i.status IN ("scheduled", "completed")
     ORDER BY i.start_time ASC'
);
$stmt->execute([$today]);
$todaySessions = $stmt->fetchAll();

/* ===================== Upcoming sessions (own sessions for RJ/technician) ===================== */

$sql = 'SELECT i.session_id, i.session_date, i.start_time, i.end_time, g.guest_name,
               r.full_name AS rj_name, t.full_name AS tech_name
        FROM interview_sessions i
        JOIN guests g ON g.guest_id = i.guest_id
        JOIN staff r  ON r.staff_id = i.rj_id
        JOIN staff t  ON t.staff_id = i.technician_id
        WHERE i.status = "scheduled" AND i.session_date >= ?';
$params = [$today];
if ($myStaffId !== null) {                        // RJ or technician: only their own
    $sql .= ' AND (i.rj_id = ? OR i.technician_id = ?)';
    $params[] = (int)$myStaffId;
    $params[] = (int)$myStaffId;
}
$sql .= ' ORDER BY i.session_date ASC, i.start_time ASC LIMIT 5';
$stmt = $pdo->prepare($sql);
$stmt->execute($params);
$upcoming = $stmt->fetchAll();

/* ===================== Numbers for each role ===================== */

$stats = [];   // each: [number, label, link]

if ($isReviewer) {
    $stats[] = [
        count_q($pdo, 'SELECT COUNT(*) FROM interview_sessions WHERE status = "scheduled" AND session_date BETWEEN ? AND ?',
                [$today, date('Y-m-d', strtotime('+7 days'))]),
        'Interviews in the next 7 days', 'calendar.php',
    ];
    $stats[] = [
        count_q($pdo, 'SELECT COUNT(*) FROM prep_tasks t JOIN interview_sessions i ON i.session_id = t.session_id
                       WHERE t.status = "submitted" AND i.status = "scheduled"'),
        'Preparation tasks waiting for review', 'preparation.php',
    ];
    $stats[] = [
        count_q($pdo, 'SELECT COUNT(*) FROM prep_tasks t JOIN interview_sessions i ON i.session_id = t.session_id
                       WHERE t.status IN ("pending", "in_progress") AND t.due_date < ?
                         AND i.status = "scheduled" AND i.session_date >= ?', [$today, $today]),
        'Overdue preparation tasks', 'preparation.php',
    ];
}

if ($isAdmin) {
    $stats[] = [
        count_q($pdo, 'SELECT COUNT(*) FROM leave_requests WHERE status = "pending"'),
        'Leave requests to review', 'leave.php?status=pending',
    ];
    $stats[] = [
        count_q($pdo, 'SELECT COUNT(*) FROM rotation_list r JOIN staff s ON s.staff_id = r.staff_id
                       WHERE r.is_active = 1 AND s.status = "active"'),
        'RJs in the rotation', 'staff.php?type=rj&status=active',
    ];
    $stats[] = [
        count_q($pdo, 'SELECT COUNT(*) FROM staff WHERE staff_type = "technician" AND status = "active"'),
        'Active technicians', 'staff.php?type=technician&status=active',
    ];
}

// RJ-specific
$rotation = null;
$reminders = [];
if ($isRj && $myStaffId !== null) {
    $openTasks = count_q($pdo,
        'SELECT COUNT(*) FROM prep_tasks t JOIN interview_sessions i ON i.session_id = t.session_id
         WHERE i.rj_id = ? AND i.status = "scheduled" AND i.session_date >= ?
           AND t.status IN ("pending", "in_progress")', [(int)$myStaffId, $today]);
    $overdue = count_q($pdo,
        'SELECT COUNT(*) FROM prep_tasks t JOIN interview_sessions i ON i.session_id = t.session_id
         WHERE i.rj_id = ? AND i.status = "scheduled" AND i.session_date >= ?
           AND t.status IN ("pending", "in_progress") AND t.due_date < ?', [(int)$myStaffId, $today, $today]);
    $changes = count_q($pdo,
        'SELECT COUNT(*) FROM prep_tasks t JOIN interview_sessions i ON i.session_id = t.session_id
         WHERE i.rj_id = ? AND i.status = "scheduled" AND t.status = "in_progress"
           AND COALESCE(t.review_comment, "") <> ""', [(int)$myStaffId]);
    $freeSlots = count_q($pdo,
        'SELECT COUNT(*) FROM rj_availability WHERE staff_id = ? AND status = "available" AND available_date >= ?',
        [(int)$myStaffId, $today]);

    $stats[] = [$openTasks, 'Preparation tasks to do', 'preparation.php'];
    $stats[] = [$overdue, 'Overdue tasks', 'preparation.php'];
    $stats[] = [$freeSlots, 'Upcoming availability slots', 'availability.php'];

    if ($changes > 0) {
        $reminders[] = ['The producer asked for changes on ' . $changes . ' of your task' . ($changes === 1 ? '' : 's') . '.', 'preparation.php', 'Open preparation'];
    }
    if ($overdue > 0) {
        $reminders[] = ['You have ' . $overdue . ' overdue preparation task' . ($overdue === 1 ? '' : 's') . '.', 'preparation.php', 'Open preparation'];
    }
    if ($freeSlots === 0) {
        $reminders[] = ['You have no upcoming availability set, so you cannot be offered interviews.', 'availability.php', 'Add availability'];
    }

    $stmt = $pdo->prepare('SELECT is_active, last_assigned_date FROM rotation_list WHERE staff_id = ?');
    $stmt->execute([(int)$myStaffId]);
    $rotation = $stmt->fetch() ?: null;
}

// RJ and technician: their own leave requests
if (($isRj || $isTech) && $myStaffId !== null) {
    $pendingLeave = count_q($pdo, 'SELECT COUNT(*) FROM leave_requests WHERE staff_id = ? AND status = "pending"', [(int)$myStaffId]);
    $stats[] = [$pendingLeave, 'Leave requests awaiting a decision', 'leave.php'];
}

$pageTitle = 'Dashboard';
require __DIR__ . '/includes/header.php';
?>
<link rel="stylesheet" href="style.css">
<h1>Dashboard</h1>
<p>
    Welcome, <?= e($user['full_name']) ?>.
    Today is <?= e(date('l, j F Y')) ?>.
</p>

<?php if ($reminders): ?>
    <section class="card" aria-labelledby="attention">
        <h2 id="attention">Needs your attention</h2>
        <ul>
            <?php foreach ($reminders as [$text, $link, $label]): ?>
                <li><?= e($text) ?> <a href="<?= e($link) ?>"><?= e($label) ?></a></li>
            <?php endforeach; ?>
        </ul>
    </section>
<?php endif; ?>

<?php if ($stats): ?>
<section aria-labelledby="overview">
    <h2 id="overview">Overview</h2>
    <ul class="stats">
        <?php foreach ($stats as [$number, $label, $link]): ?>
            <li class="stat">
                <a href="<?= e($link) ?>">
                    <span class="stat-number"><?= (int)$number ?></span>
                    <span class="stat-label"><?= e($label) ?></span>
                </a>
            </li>
        <?php endforeach; ?>
    </ul>
</section>
<?php endif; ?>

<?php if ($rotation): ?>
    <p class="hint">
        Interview rotation: <?= $rotation['is_active'] ? 'you are in the rotation' : 'you are <strong>not</strong> in the rotation' ?>.
        Last turn: <?= $rotation['last_assigned_date'] ? e(date('j M Y', strtotime($rotation['last_assigned_date']))) : 'none yet' ?>.
    </p>
<?php endif; ?>

<section class="card" aria-labelledby="today">
    <h2 id="today">On air today</h2>
    <?php if (!$todaySessions): ?>
        <p>No interviews are scheduled for today.</p>
    <?php else: ?>
        <ul class="today-list">
            <?php foreach ($todaySessions as $s): ?>
                <?php $mine = $myStaffId !== null && ((int)$s['rj_id'] === (int)$myStaffId || (int)$s['technician_id'] === (int)$myStaffId); ?>
                <li>
                    <strong><?= e(hm($s['start_time'])) ?> to <?= e(hm($s['end_time'])) ?></strong>:
                    <?= e($s['guest_name']) ?>
                    with <?= e($s['rj_name']) ?> (technician: <?= e($s['tech_name']) ?>)
                    <?= $s['status'] === 'completed' ? ' <small>completed</small>' : '' ?>
                    <?= $mine ? ' <span class="badge">Your session</span>' : '' ?>
                </li>
            <?php endforeach; ?>
        </ul>
    <?php endif; ?>
</section>

<section aria-labelledby="next">
    <h2 id="next"><?= $myStaffId !== null ? 'Your next sessions' : 'Next interviews' ?></h2>

    <?php if (!$upcoming): ?>
        <p>No upcoming sessions.
            <?php if ($isReviewer): ?><a href="interview_scheduling.php?new=1">Schedule an interview</a>.<?php endif; ?>
        </p>
    <?php else: ?>
    <div class="table-wrap">
    <table>
        <caption>Next <?= count($upcoming) ?> session<?= count($upcoming) === 1 ? '' : 's' ?></caption>
        <thead>
            <tr><th scope="col">Date</th><th scope="col">Time</th><th scope="col">Guest</th>
                <th scope="col">RJ</th><th scope="col">Technician</th></tr>
        </thead>
        <tbody>
        <?php foreach ($upcoming as $s): ?>
            <tr>
                <td><?= e(date('D, j M Y', strtotime($s['session_date']))) ?></td>
                <td><?= e(hm($s['start_time'])) ?> to <?= e(hm($s['end_time'])) ?></td>
                <td><?= e($s['guest_name']) ?></td>
                <td><?= e($s['rj_name']) ?></td>
                <td><?= e($s['tech_name']) ?></td>
            </tr>
        <?php endforeach; ?>
        </tbody>
    </table>
    </div>
    <p><a href="calendar.php">See the full weekly schedule</a></p>
    <?php endif; ?>
</section>

<?php require __DIR__ . '/includes/footer.php'; ?>