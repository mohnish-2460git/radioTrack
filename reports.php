<?php
declare(strict_types=1);

require_once __DIR__ . '/includes/conn.php';
if (is_file(__DIR__ . '/includes/functions.php')) {
    require_once __DIR__ . '/includes/functions.php';
}
if (is_file(__DIR__ . '/includes/auth.php')) {
    require_once __DIR__ . '/includes/auth.php';
}

if (!function_exists('e')) {
    function e(?string $value): string
    {
        return htmlspecialchars($value ?? '', ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
    }
}

if (!function_exists('current_user')) {
    function current_user()
    {
        return $_SESSION['user'] ?? null;
    }
}

if (session_status() === PHP_SESSION_NONE) {
    session_start();
}

// Require login if auth helper exists
if (function_exists('require_login')) {
    require_login();
}

// Gather stats from actual tables
$stats = [
    'guests'       => 0,
    'rjs'          => 0,
    'technicians'  => 0,
    'scheduled'    => 0,
    'completed'    => 0,
    'cancelled'    => 0,
    'leave_pending'=> 0,
    'prep_tasks'   => 0,
    'availability' => 0,
];

try {
    $stats['guests']       = (int)$pdo->query("SELECT COUNT(*) FROM guests")->fetchColumn();
    $stats['rjs']          = (int)$pdo->query("SELECT COUNT(*) FROM staff WHERE staff_type = 'rj' AND status = 'active'")->fetchColumn();
    $stats['technicians']  = (int)$pdo->query("SELECT COUNT(*) FROM staff WHERE staff_type = 'technician' AND status = 'active'")->fetchColumn();
    $stats['scheduled']    = (int)$pdo->query("SELECT COUNT(*) FROM interview_sessions WHERE status = 'scheduled'")->fetchColumn();
    $stats['completed']    = (int)$pdo->query("SELECT COUNT(*) FROM interview_sessions WHERE status = 'completed'")->fetchColumn();
    $stats['cancelled']    = (int)$pdo->query("SELECT COUNT(*) FROM interview_sessions WHERE status = 'cancelled'")->fetchColumn();
} catch (Throwable $ex) {}

try {
    $stats['leave_pending'] = (int)$pdo->query("SELECT COUNT(*) FROM leave_requests WHERE status = 'pending'")->fetchColumn();
} catch (Throwable $ex) {}

try {
    $stats['prep_tasks'] = (int)$pdo->query("SELECT COUNT(*) FROM prep_tasks")->fetchColumn();
} catch (Throwable $ex) {}

try {
    $stats['availability'] = (int)$pdo->query("SELECT COUNT(*) FROM rj_availability")->fetchColumn();
} catch (Throwable $ex) {}

// Recent interviews table
$recentInterviews = [];
try {
    $sql = "
        SELECT 
            s.session_id,
            g.guest_name,
            st.full_name AS rj_name,
            s.session_date,
            s.start_time,
            s.status
        FROM interview_sessions s
        LEFT JOIN guests g ON g.guest_id = s.guest_id
        LEFT JOIN staff st ON st.staff_id = s.rj_id
        ORDER BY s.session_date DESC, s.start_time DESC
        LIMIT 10
    ";
    $recentInterviews = $pdo->query($sql)->fetchAll();
} catch (Throwable $ex) {
    $recentInterviews = [];
}

$hasHeader = is_file(__DIR__ . '/includes/header.php');
$hasFooter = is_file(__DIR__ . '/includes/footer.php');

if ($hasHeader) {
    $pageTitle = 'Reports — radioTrack';
    require_once __DIR__ . '/includes/header.php';
} else {
    ?>
    <!DOCTYPE html>
    <html lang="en">
    <head>
        <meta charset="UTF-8">
        <meta name="viewport" content="width=device-width, initial-scale=1.0">
        <title>Reports — radioTrack</title>
        <link rel="stylesheet" href="style.css">
    </head>
    <body>
    <?php
}
?>

<main class="container" style="padding-top: 2rem; padding-bottom: 3rem;">
    <h1 style="margin-bottom: 0.5rem;">Reports &amp; Analytics</h1>
    <p style="color: var(--text-muted); margin-bottom: 2rem;">
        Overview of station activity, staff, guests, and interview sessions.
    </p>

    <!-- Summary Cards -->
    <div class="grid-cards" style="margin-bottom: 2.5rem;">
        <div class="card">
            <span class="badge">Guests</span>
            <h2 style="font-size: 2rem; margin: 0.5rem 0; border: none; padding: 0;"><?= $stats['guests'] ?></h2>
            <p>Total registered guests</p>
        </div>

        <div class="card">
            <span class="badge">Active RJs</span>
            <h2 style="font-size: 2rem; margin: 0.5rem 0; border: none; padding: 0;"><?= $stats['rjs'] ?></h2>
            <p>Radio Jockeys available</p>
        </div>

        <div class="card">
            <span class="badge">Technicians</span>
            <h2 style="font-size: 2rem; margin: 0.5rem 0; border: none; padding: 0;"><?= $stats['technicians'] ?></h2>
            <p>Active technical staff</p>
        </div>

        <div class="card">
            <span class="badge">Scheduled</span>
            <h2 style="font-size: 2rem; margin: 0.5rem 0; border: none; padding: 0;"><?= $stats['scheduled'] ?></h2>
            <p>Upcoming interview sessions</p>
        </div>

        <div class="card">
            <span class="badge">Completed</span>
            <h2 style="font-size: 2rem; margin: 0.5rem 0; border: none; padding: 0;"><?= $stats['completed'] ?></h2>
            <p>Finished interviews</p>
        </div>

        <div class="card">
            <span class="badge">Cancelled</span>
            <h2 style="font-size: 2rem; margin: 0.5rem 0; border: none; padding: 0;"><?= $stats['cancelled'] ?></h2>
            <p>Cancelled sessions</p>
        </div>

        <div class="card">
            <span class="badge">Pending Leave</span>
            <h2 style="font-size: 2rem; margin: 0.5rem 0; border: none; padding: 0;"><?= $stats['leave_pending'] ?></h2>
            <p>Leave requests awaiting review</p>
        </div>

        <div class="card">
            <span class="badge">Prep Tasks</span>
            <h2 style="font-size: 2rem; margin: 0.5rem 0; border: none; padding: 0;"><?= $stats['prep_tasks'] ?></h2>
            <p>Total preparation tasks</p>
        </div>
    </div>

    <!-- Recent Interviews Table -->
    <h2 class="section-title" style="margin-top: 2rem; margin-bottom: 1rem;">Recent Interview Sessions</h2>

    <?php if (count($recentInterviews) > 0): ?>
        <table>
            <thead>
                <tr>
                    <th>Date</th>
                    <th>Time</th>
                    <th>Guest</th>
                    <th>RJ</th>
                    <th>Status</th>
                </tr>
            </thead>
            <tbody>
                <?php foreach ($recentInterviews as $row): ?>
                    <tr>
                        <td><?= e($row['session_date'] ?? '') ?></td>
                        <td><?= e(substr((string)($row['start_time'] ?? ''), 0, 5)) ?></td>
                        <td><strong><?= e($row['guest_name'] ?? '—') ?></strong></td>
                        <td><?= e($row['rj_name'] ?? '—') ?></td>
                        <td>
                            <span class="badge">
                                <?= e(ucfirst((string)($row['status'] ?? 'scheduled'))) ?>
                            </span>
                        </td>
                    </tr>
                <?php endforeach; ?>
            </tbody>
        </table>
    <?php else: ?>
        <div class="card">
            <p>No interview sessions recorded yet.</p>
        </div>
    <?php endif; ?>
</main>

<?php
if ($hasFooter) {
    require_once __DIR__ . '/includes/footer.php';
} else {
    echo '</body></html>';
}