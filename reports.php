<?php
require_once __DIR__ . '/includes/auth.php';
require_role('admin');   // station-wide figures are for the administrator only

/** Run a query that returns one number. A failure is logged (not hidden) and shows as 0. */
function count_q(PDO $pdo, string $sql): int
{
    try {
        return (int)$pdo->query($sql)->fetchColumn();
    } catch (PDOException $ex) {
        error_log('Reports query failed: ' . $ex->getMessage());
        return 0;
    }
}

// [number, label, link to the page where it is managed]
$stats = [
    [count_q($pdo, 'SELECT COUNT(*) FROM guests'),                                                        'Registered guests',            'guests.php'],
    [count_q($pdo, 'SELECT COUNT(*) FROM staff WHERE staff_type = "rj" AND status = "active"'),           'Active RJs',                   'staff.php?type=rj&status=active'],
    [count_q($pdo, 'SELECT COUNT(*) FROM staff WHERE staff_type = "technician" AND status = "active"'),   'Active technicians',          'staff.php?type=technician&status=active'],
    [count_q($pdo, 'SELECT COUNT(*) FROM interview_sessions WHERE status = "scheduled"'),                 'Scheduled interviews',         'interview_scheduling.php'],
    [count_q($pdo, 'SELECT COUNT(*) FROM interview_sessions WHERE status = "completed"'),                 'Completed interviews',         'interview_scheduling.php?status=completed&past=1'],
    [count_q($pdo, 'SELECT COUNT(*) FROM interview_sessions WHERE status = "cancelled"'),                 'Cancelled interviews',         'interview_scheduling.php?status=cancelled&past=1'],
    [count_q($pdo, 'SELECT COUNT(*) FROM leave_requests WHERE status = "pending"'),                       'Leave requests to review',     'leave.php?status=pending'],
    [count_q($pdo, 'SELECT COUNT(*) FROM prep_tasks'),                                                    'Preparation tasks',            'preparation.php'],
    [count_q($pdo, 'SELECT COUNT(*) FROM rj_availability'),                                               'RJ availability slots',        'availability.php'],
];

// Ten most recent sessions
$recentInterviews = [];
try {
    $recentInterviews = $pdo->query(
        'SELECT s.session_id, g.guest_name, st.full_name AS rj_name, s.session_date, s.start_time, s.status
         FROM interview_sessions s
         LEFT JOIN guests g ON g.guest_id = s.guest_id
         LEFT JOIN staff st ON st.staff_id = s.rj_id
         ORDER BY s.session_date DESC, s.start_time DESC
         LIMIT 10'
    )->fetchAll();
} catch (PDOException $ex) {
    error_log('Reports recent sessions failed: ' . $ex->getMessage());
}

// Rotation fairness: who has hosted how many interviews, and who has waited longest
$rotation = [];
try {
    $rotation = $pdo->query(
        'SELECT s.staff_id, s.full_name, s.experience_level, s.status,
                COALESCE(r.is_active, 0) AS in_rotation, r.last_assigned_date,
                SUM(i.status = "completed") AS completed,
                SUM(i.status = "scheduled") AS upcoming,
                SUM(i.original_rj_id IS NOT NULL AND i.status IN ("scheduled", "completed")) AS covered
         FROM staff s
         LEFT JOIN rotation_list r ON r.staff_id = s.staff_id
         LEFT JOIN interview_sessions i ON i.rj_id = s.staff_id
         WHERE s.staff_type = "rj"
         GROUP BY s.staff_id, s.full_name, s.experience_level, s.status, r.is_active, r.last_assigned_date
         ORDER BY (s.status = "active") DESC, COALESCE(r.is_active, 0) DESC, r.last_assigned_date ASC, s.full_name ASC'
    )->fetchAll();
} catch (PDOException $ex) {
    error_log('Reports rotation failed: ' . $ex->getMessage());
}

// The first active RJ in the rotation in this order has waited longest since their last turn
$nextInLine = null;
foreach ($rotation as $r) {
    if ($r['status'] === 'active' && (int)$r['in_rotation'] === 1) {
        $nextInLine = (int)$r['staff_id'];
        break;
    }
}

// Leave summary per staff member
$leaveSummary = [];
try {
    $leaveSummary = $pdo->query(
        'SELECT st.full_name, st.staff_type, COUNT(*) AS total,
                SUM(l.leave_type = "medical")   AS medical,
                SUM(l.leave_type = "emergency") AS emergency,
                SUM(l.status = "approved")      AS approved,
                SUM(l.status = "pending")       AS pending,
                SUM(l.status = "rejected")      AS rejected,
                MAX(l.submitted_at)             AS last_request
         FROM leave_requests l
         JOIN staff st ON st.staff_id = l.staff_id
         GROUP BY st.staff_id, st.full_name, st.staff_type
         ORDER BY total DESC, st.full_name ASC'
    )->fetchAll();
} catch (PDOException $ex) {
    error_log('Reports leave summary failed: ' . $ex->getMessage());
}

$pageTitle = 'Reports';
require __DIR__ . '/includes/header.php';
?>
<link rel="stylesheet" href="style.css">
<h1>Reports and Analytics</h1>
<p>Overview of station activity, staff, guests and interview sessions.</p>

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

<h2>Recent Interview Sessions</h2>

<?php if ($recentInterviews): ?>
    <div class="table-wrap">
        <table>
            <caption>Latest <?= count($recentInterviews) ?> sessions</caption>
            <thead>
                <tr>
                    <th scope="col">Date</th>
                    <th scope="col">Time</th>
                    <th scope="col">Guest</th>
                    <th scope="col">RJ</th>
                    <th scope="col">Status</th>
                </tr>
            </thead>
            <tbody>
                <?php foreach ($recentInterviews as $row): ?>
                    <tr>
                        <td><?= $row['session_date'] ? e(date('D, j M Y', strtotime($row['session_date']))) : '&mdash;' ?></td>
                        <td><?= e(substr((string)$row['start_time'], 0, 5)) ?></td>
                        <td><strong><?= e($row['guest_name'] ?? '—') ?></strong></td>
                        <td><?= e($row['rj_name'] ?? '—') ?></td>
                        <td><span class="badge"><?= e(ucfirst((string)$row['status'])) ?></span></td>
                    </tr>
                <?php endforeach; ?>
            </tbody>
        </table>
    </div>
<?php else: ?>
    <div class="card">
        <p>No interview sessions recorded yet.</p>
    </div>
<?php endif; ?>

<h2>RJ Rotation Fairness</h2>
<p class="hint">Interviews hosted by each RJ. The RJ with the oldest "last turn" is offered first when an interview is scheduled, as long as they are free and eligible.</p>

<?php if ($rotation): ?>
    <div class="table-wrap">
        <table>
            <caption>Interviews per RJ (<?= count($rotation) ?> RJs)</caption>
            <thead>
                <tr>
                    <th scope="col">RJ</th>
                    <th scope="col">Level</th>
                    <th scope="col">In rotation</th>
                    <th scope="col">Completed</th>
                    <th scope="col">Upcoming</th>
                    <th scope="col">Covered for others</th>
                    <th scope="col">Last turn</th>
                </tr>
            </thead>
            <tbody>
                <?php foreach ($rotation as $r): ?>
                    <tr>
                        <td>
                            <strong><?= e($r['full_name']) ?></strong>
                            <?php if ($r['status'] !== 'active'): ?><br><small>Inactive</small><?php endif; ?>
                            <?php if ((int)$r['staff_id'] === $nextInLine): ?><br><span class="badge">Longest wait</span><?php endif; ?>
                        </td>
                        <td><?= e(ucfirst($r['experience_level'])) ?></td>
                        <td><?= (int)$r['in_rotation'] === 1 ? 'Yes' : 'No' ?></td>
                        <td><?= (int)$r['completed'] ?></td>
                        <td><?= (int)$r['upcoming'] ?></td>
                        <td><?= (int)$r['covered'] ?></td>
                        <td><?= $r['last_assigned_date'] ? e(date('j M Y', strtotime($r['last_assigned_date']))) : 'Never' ?></td>
                    </tr>
                <?php endforeach; ?>
            </tbody>
        </table>
    </div>
<?php else: ?>
    <div class="card"><p>No RJs added yet.</p></div>
<?php endif; ?>

<h2>Leave Summary</h2>
<p class="hint">Leave requests per staff member, split by type and by decision.</p>

<?php if ($leaveSummary): ?>
    <div class="table-wrap">
        <table>
            <caption>Leave requests per person (<?= count($leaveSummary) ?>)</caption>
            <thead>
                <tr>
                    <th scope="col">Staff</th>
                    <th scope="col">Total</th>
                    <th scope="col">Medical</th>
                    <th scope="col">Emergency</th>
                    <th scope="col">Approved</th>
                    <th scope="col">Pending</th>
                    <th scope="col">Rejected</th>
                    <th scope="col">Last request</th>
                </tr>
            </thead>
            <tbody>
                <?php foreach ($leaveSummary as $l): ?>
                    <tr>
                        <td>
                            <strong><?= e($l['full_name']) ?></strong><br>
                            <small><?= e($l['staff_type'] === 'rj' ? 'RJ' : 'Technician') ?></small>
                        </td>
                        <td><?= (int)$l['total'] ?></td>
                        <td><?= (int)$l['medical'] ?></td>
                        <td><?= (int)$l['emergency'] ?></td>
                        <td><?= (int)$l['approved'] ?></td>
                        <td><?= (int)$l['pending'] ?></td>
                        <td><?= (int)$l['rejected'] ?></td>
                        <td><?= e(date('j M Y', strtotime($l['last_request']))) ?></td>
                    </tr>
                <?php endforeach; ?>
            </tbody>
        </table>
    </div>
<?php else: ?>
    <div class="card"><p>No leave requests yet.</p></div>
<?php endif; ?>

<?php require __DIR__ . '/includes/footer.php'; ?>