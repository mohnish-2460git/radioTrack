<?php
require_once __DIR__ . '/includes/auth.php';
require_once __DIR__ . '/includes/functions.php';
require_login();   // every role can see the weekly schedule

date_default_timezone_set('Asia/Kuala_Lumpur');   // tip: move this line into includes/auth.php

$today      = date('Y-m-d');
$myStaffId  = current_user()['staff_id'];          // null for admin and producer
$isAdmin    = has_role('admin');
$isReviewer = has_role('admin', 'producer');

/* ===================== Work out the week ===================== */

// ?week= can be ANY date. We show the Monday-to-Sunday week that contains it.
$param = $_GET['week'] ?? $today;
$dt    = DateTime::createFromFormat('Y-m-d', $param);
if (!$dt || $dt->format('Y-m-d') !== $param) {
    $dt = new DateTime($today);                    // invalid input: fall back to today
}
$dt->setTime(0, 0);
$dt->modify('-' . ((int)$dt->format('N') - 1) . ' days');   // N: 1 = Monday ... 7 = Sunday

$weekStart = $dt->format('Y-m-d');
$weekEnd   = (clone $dt)->modify('+6 days')->format('Y-m-d');
$prevWeek  = (clone $dt)->modify('-7 days')->format('Y-m-d');
$nextWeek  = (clone $dt)->modify('+7 days')->format('Y-m-d');

$onlyMine      = !empty($_GET['mine']) && $myStaffId !== null;
$showCancelled = !empty($_GET['cancelled']);

/** Build a calendar link that keeps the filters. */
function cal_url(string $week, bool $mine, bool $cancelled): string
{
    $q = ['week' => $week];
    if ($mine)      { $q['mine'] = 1; }
    if ($cancelled) { $q['cancelled'] = 1; }
    return 'calendar.php?' . http_build_query($q);
}

/* ===================== Load the sessions ===================== */

$sql = 'SELECT i.session_id, i.session_date, i.start_time, i.end_time, i.status, i.rj_id, i.technician_id,
               g.guest_name, g.category,
               r.full_name AS rj_name, t.full_name AS tech_name, o.full_name AS orig_name,
               (SELECT COUNT(*) FROM prep_tasks p WHERE p.session_id = i.session_id) AS prep_total,
               (SELECT COUNT(*) FROM prep_tasks p WHERE p.session_id = i.session_id AND p.status = "approved") AS prep_done,
               (SELECT COUNT(*) FROM leave_requests l WHERE l.session_id = i.session_id AND l.status = "pending") AS pending_leave
        FROM interview_sessions i
        JOIN guests g ON g.guest_id = i.guest_id
        JOIN staff r  ON r.staff_id = i.rj_id
        JOIN staff t  ON t.staff_id = i.technician_id
        LEFT JOIN staff o ON o.staff_id = i.original_rj_id
        WHERE i.session_date BETWEEN ? AND ?';
$params = [$weekStart, $weekEnd];

if (!$showCancelled) {
    $sql .= ' AND i.status <> "cancelled"';
}
if ($onlyMine) {
    $sql .= ' AND (i.rj_id = ? OR i.technician_id = ?)';
    $params[] = (int)$myStaffId;
    $params[] = (int)$myStaffId;
}
$sql .= ' ORDER BY i.session_date ASC, i.start_time ASC';

$stmt = $pdo->prepare($sql);
$stmt->execute($params);
$sessions = $stmt->fetchAll();

// Group by day (every day of the week is listed, even when it is empty)
$days = [];
for ($i = 0; $i < 7; $i++) {
    $days[(clone $dt)->modify("+{$i} days")->format('Y-m-d')] = [];
}
foreach ($sessions as $s) {
    $days[$s['session_date']][] = $s;
}

$rangeLabel = date('j M', strtotime($weekStart)) . ' to ' . date('j M Y', strtotime($weekEnd));
$isThisWeek = $weekStart === (new DateTime($today))->modify('-' . ((int)date('N', strtotime($today)) - 1) . ' days')->format('Y-m-d');

$pageTitle = 'Weekly Schedule';
require __DIR__ . '/includes/header.php';
?>
<link rel="stylesheet" href="style.css">
<h1>Weekly Schedule</h1>

<nav class="week-nav" aria-label="Choose week">
    <a class="button-link" href="<?= e(cal_url($prevWeek, $onlyMine, $showCancelled)) ?>" aria-label="Previous week">&larr; Previous</a>
    <strong class="week-label"><?= e($rangeLabel) ?><?= $isThisWeek ? ' (this week)' : '' ?></strong>
    <a class="button-link" href="<?= e(cal_url($nextWeek, $onlyMine, $showCancelled)) ?>" aria-label="Next week">Next &rarr;</a>
    <?php if (!$isThisWeek): ?>
        <a class="button-link" href="<?= e(cal_url($today, $onlyMine, $showCancelled)) ?>">This week</a>
    <?php endif; ?>
</nav>

<section class="card">
    <form method="get" action="calendar.php" class="filter-bar">
        <label for="week">Go to week containing</label>
        <input type="date" id="week" name="week" value="<?= e($weekStart) ?>">

        <?php if ($myStaffId !== null): ?>
            <label class="checkbox"><input type="checkbox" name="mine" value="1" <?= $onlyMine ? 'checked' : '' ?>> Only my sessions</label>
        <?php endif; ?>
        <label class="checkbox"><input type="checkbox" name="cancelled" value="1" <?= $showCancelled ? 'checked' : '' ?>> Show cancelled</label>

        <button type="submit">Show</button>
    </form>
</section>

<p class="hint"><?= count($sessions) ?> session<?= count($sessions) === 1 ? '' : 's' ?> this week.</p>

<div class="week-grid">
<?php foreach ($days as $date => $list): ?>
    <?php $isToday = $date === $today; ?>
    <section class="day<?= $isToday ? ' today' : '' ?>" aria-labelledby="day-<?= e($date) ?>">
        <h2 id="day-<?= e($date) ?>">
            <?= e(date('l', strtotime($date))) ?>
            <small><?= e(date('j M', strtotime($date))) ?><?= $isToday ? ' (today)' : '' ?></small>
        </h2>

        <?php if (!$list): ?>
            <p class="empty">No sessions</p>
        <?php else: ?>
        <ol class="session-list">
            <?php foreach ($list as $s): ?>
                <?php
                    $mine = $myStaffId !== null && ((int)$s['rj_id'] === (int)$myStaffId || (int)$s['technician_id'] === (int)$myStaffId);
                    $myPrep = $isReviewer || ($myStaffId !== null && (int)$s['rj_id'] === (int)$myStaffId);
                ?>
                <li class="session status-<?= e($s['status']) ?><?= $mine ? ' mine' : '' ?>">
                    <p class="time"><?= e(hm($s['start_time'])) ?> to <?= e(hm($s['end_time'])) ?></p>
                    <p class="guest"><strong><?= e($s['guest_name']) ?></strong></p>
                    <p>
                        RJ: <?= e($s['rj_name']) ?>
                        <?php if ($s['orig_name']): ?><small>(replaced <?= e($s['orig_name']) ?>)</small><?php endif; ?>
                        <br>Technician: <?= e($s['tech_name']) ?>
                    </p>
                    <p>
                        <span class="badge"><?= e(ucfirst($s['status'])) ?></span>
                        <?php if ($mine): ?><span class="badge">Your session</span><?php endif; ?>
                    </p>

                    <?php if ($s['status'] === 'scheduled' && (int)$s['prep_total'] > 0 && $myPrep): ?>
                        <p><small>Preparation: <?= (int)$s['prep_done'] ?> of <?= (int)$s['prep_total'] ?> approved
                            &middot; <a href="preparation.php?session=<?= (int)$s['session_id'] ?>">Open</a></small></p>
                    <?php endif; ?>

                    <?php if ($isAdmin && (int)$s['pending_leave'] > 0): ?>
                        <p><small><strong>Leave request pending</strong> &middot; <a href="leave.php?status=pending">Review</a></small></p>
                    <?php endif; ?>
                </li>
            <?php endforeach; ?>
        </ol>
        <?php endif; ?>
    </section>
<?php endforeach; ?>
</div>

<?php require __DIR__ . '/includes/footer.php'; ?>