<?php
require_once __DIR__ . '/includes/auth.php';
require_once __DIR__ . '/includes/functions.php';
require_role('admin', 'producer', 'rj');

date_default_timezone_set('Asia/Kuala_Lumpur');   // tip: move this line into includes/auth.php

const RJ_STATUSES = ['pending', 'in_progress', 'submitted'];   // statuses an RJ may set (approved is the producer's)

$isReviewer = has_role('admin', 'producer');
$isRj       = has_role('rj');
$myStaffId  = current_user()['staff_id'];
$userId     = (int)current_user()['user_id'];
$today      = date('Y-m-d');

if ($isRj && $myStaffId === null) {
    http_response_code(403);
    exit('No staff profile is linked to this account.');
}

/* ===================== Helpers ===================== */

function status_label(string $s): string
{
    return ['pending' => 'Not started', 'in_progress' => 'In progress',
            'submitted' => 'Submitted for review', 'approved' => 'Approved'][$s] ?? ucfirst($s);
}

function valid_date(string $d): bool
{
    $dt = DateTime::createFromFormat('Y-m-d', $d);
    return $dt && $dt->format('Y-m-d') === $d;
}

function load_prep_session(PDO $pdo, int $id)
{
    $stmt = $pdo->prepare(
        'SELECT i.session_id, i.session_date, i.start_time, i.end_time, i.status, i.rj_id,
                g.guest_name, g.category, g.achievement, g.notes AS guest_notes, r.full_name AS rj_name
         FROM interview_sessions i
         JOIN guests g ON g.guest_id = i.guest_id
         JOIN staff r  ON r.staff_id = i.rj_id
         WHERE i.session_id = ?'
    );
    $stmt->execute([$id]);
    return $stmt->fetch();
}

function load_task(PDO $pdo, int $id)
{
    $stmt = $pdo->prepare(
        'SELECT t.*, i.rj_id, i.status AS session_status, i.session_date
         FROM prep_tasks t JOIN interview_sessions i ON i.session_id = t.session_id
         WHERE t.task_id = ?'
    );
    $stmt->execute([$id]);
    return $stmt->fetch();
}

/** An RJ may only open sessions they are assigned to. Reviewers may open any. */
function can_open(array $session, bool $isReviewer, ?int $myStaffId): bool
{
    return $isReviewer || (int)$session['rj_id'] === (int)$myStaffId;
}

/* ===================== Handle POST ===================== */

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    csrf_verify();
    $action = $_POST['action'] ?? '';

    /* ----- RJ: save progress on a task ----- */
    if ($action === 'save_task' && $isRj) {
        $task = load_task($pdo, (int)($_POST['task_id'] ?? 0));
        if (!$task || (int)$task['rj_id'] !== (int)$myStaffId) {
            http_response_code(403);
            exit('You are not allowed to change this task.');
        }
        $back = 'preparation.php?session=' . (int)$task['session_id'];

        $status = $_POST['status'] ?? '';
        $notes  = trim($_POST['task_notes'] ?? '');

        if ($task['session_status'] !== 'scheduled') {
            flash('error', 'This session is no longer scheduled, so its tasks are locked.');
        } elseif ($task['status'] === 'approved') {
            flash('error', 'Approved tasks are locked.');
        } elseif (!in_array($status, RJ_STATUSES, true)) {
            flash('error', 'Choose a valid status.');
        } elseif (mb_strlen($notes) > 5000) {
            flash('error', 'Notes must be 5000 characters or fewer.');
        } elseif ($status === 'submitted' && mb_strlen($notes) < 10) {
            flash('error', 'Write your notes or questions (at least 10 characters) before submitting for review.');
        } else {
            $pdo->prepare('UPDATE prep_tasks SET status = ?, task_notes = ? WHERE task_id = ?')
                ->execute([$status, $notes, $task['task_id']]);
            flash('success', $status === 'submitted' ? 'Submitted for the producer to review.' : 'Progress saved.');
        }
        redirect($back);
    }

    /* ----- Producer/admin: approve or ask for changes ----- */
    elseif ($action === 'review_task' && $isReviewer) {
        $task = load_task($pdo, (int)($_POST['task_id'] ?? 0));
        if (!$task) {
            flash('error', 'Task not found.');
            redirect('preparation.php');
        }
        $back     = 'preparation.php?session=' . (int)$task['session_id'];
        $decision = $_POST['decision'] ?? '';
        $comment  = trim($_POST['review_comment'] ?? '');

        if ($task['status'] !== 'submitted') {
            flash('error', 'Only submitted tasks can be reviewed.');
        } elseif (mb_strlen($comment) > 1000) {
            flash('error', 'The comment must be 1000 characters or fewer.');
        } elseif ($decision === 'approve') {
            $pdo->prepare('UPDATE prep_tasks SET status = "approved", reviewed_by = ?, review_comment = ? WHERE task_id = ?')
                ->execute([$userId, $comment, $task['task_id']]);
            flash('success', 'Task approved.');
        } elseif ($decision === 'changes') {
            if (mb_strlen($comment) < 5) {
                flash('error', 'Tell the RJ what to change (at least 5 characters).');
            } else {
                $pdo->prepare('UPDATE prep_tasks SET status = "in_progress", reviewed_by = ?, review_comment = ? WHERE task_id = ?')
                    ->execute([$userId, $comment, $task['task_id']]);
                flash('success', 'Sent back to the RJ with your comment.');
            }
        } else {
            flash('error', 'Choose approve or request changes.');
        }
        redirect($back);
    }

    /* ----- Producer/admin: add a task ----- */
    elseif ($action === 'add_task' && $isReviewer) {
        $session = load_prep_session($pdo, (int)($_POST['session_id'] ?? 0));
        if (!$session) {
            flash('error', 'Session not found.');
            redirect('preparation.php');
        }
        $back  = 'preparation.php?session=' . (int)$session['session_id'];
        $title = trim($_POST['task_title'] ?? '');
        $due   = trim($_POST['due_date'] ?? '');

        if ($session['status'] !== 'scheduled' || $session['session_date'] < $today) {
            flash('error', 'Tasks can only be added to upcoming scheduled sessions.');
        } elseif ($title === '' || mb_strlen($title) > 150) {
            flash('error', 'Task title is required (maximum 150 characters).');
        } elseif (!valid_date($due) || $due < $today || $due > $session['session_date']) {
            flash('error', 'The due date must be between today and the interview date.');
        } else {
            $pdo->prepare('INSERT INTO prep_tasks (session_id, task_title, task_notes, due_date, status) VALUES (?, ?, "", ?, "pending")')
                ->execute([$session['session_id'], $title, $due]);
            flash('success', 'Task added.');
        }
        redirect($back);
    }

    /* ----- Producer/admin: edit title and due date ----- */
    elseif ($action === 'edit_task' && $isReviewer) {
        $task = load_task($pdo, (int)($_POST['task_id'] ?? 0));
        if (!$task) {
            flash('error', 'Task not found.');
            redirect('preparation.php');
        }
        $back  = 'preparation.php?session=' . (int)$task['session_id'];
        $title = trim($_POST['task_title'] ?? '');
        $due   = trim($_POST['due_date'] ?? '');

        if ($task['status'] === 'approved') {
            flash('error', 'Approved tasks are locked.');
        } elseif ($title === '' || mb_strlen($title) > 150) {
            flash('error', 'Task title is required (maximum 150 characters).');
        } elseif (!valid_date($due) || $due > $task['session_date']) {
            flash('error', 'Enter a valid due date on or before the interview date.');
        } else {
            $pdo->prepare('UPDATE prep_tasks SET task_title = ?, due_date = ? WHERE task_id = ?')
                ->execute([$title, $due, $task['task_id']]);
            flash('success', 'Task updated.');
        }
        redirect($back);
    }

    /* ----- Producer/admin: delete a task ----- */
    elseif ($action === 'delete_task' && $isReviewer) {
        $task = load_task($pdo, (int)($_POST['task_id'] ?? 0));
        if ($task && $task['status'] !== 'approved') {
            $pdo->prepare('DELETE FROM prep_tasks WHERE task_id = ?')->execute([$task['task_id']]);
            flash('success', 'Task deleted.');
            redirect('preparation.php?session=' . (int)$task['session_id']);
        }
        flash('error', 'Approved tasks are kept as a record and cannot be deleted.');
        redirect($task ? 'preparation.php?session=' . (int)$task['session_id'] : 'preparation.php');
    }
}

/* ===================== Decide the view ===================== */

$mode    = 'list';
$session = null;
$tasks   = [];
$editId  = 0;

if (isset($_GET['session'])) {
    $session = load_prep_session($pdo, (int)$_GET['session']);
    if (!$session || !can_open($session, $isReviewer, $myStaffId)) {
        flash('error', 'Session not found.');     // same message either way: do not reveal other RJs' sessions
        redirect('preparation.php');
    }
    $mode   = 'session';
    $editId = $isReviewer ? (int)($_GET['edit'] ?? 0) : 0;

    $stmt = $pdo->prepare('SELECT * FROM prep_tasks WHERE session_id = ? ORDER BY due_date ASC, task_id ASC');
    $stmt->execute([$session['session_id']]);
    $tasks = $stmt->fetchAll();
}

$rows     = [];
$showPast = false;
if ($mode === 'list') {
    $showPast = !empty($_GET['past']);

    $sql = 'SELECT i.session_id, i.session_date, i.start_time, i.end_time, g.guest_name, r.full_name AS rj_name,
                   COUNT(t.task_id) AS total,
                   SUM(t.status = "approved")  AS approved,
                   SUM(t.status = "submitted") AS submitted,
                   SUM(t.status IN ("pending", "in_progress") AND t.due_date < ?) AS overdue
            FROM interview_sessions i
            JOIN guests g ON g.guest_id = i.guest_id
            JOIN staff r  ON r.staff_id = i.rj_id
            LEFT JOIN prep_tasks t ON t.session_id = i.session_id
            WHERE i.status = "scheduled"';
    $params = [$today];

    if ($isRj) {
        $sql .= ' AND i.rj_id = ?';
        $params[] = (int)$myStaffId;
    }
    if (!$showPast) {
        $sql .= ' AND i.session_date >= ?';
        $params[] = $today;
    }
    $sql .= ' GROUP BY i.session_id, i.session_date, i.start_time, i.end_time, g.guest_name, r.full_name
              ORDER BY i.session_date ASC, i.start_time ASC';

    $stmt = $pdo->prepare($sql);
    $stmt->execute($params);
    $rows = $stmt->fetchAll();
}

$flash = $_SESSION['flash'] ?? null;
unset($_SESSION['flash']);

$pageTitle = 'Interview Preparation';
require __DIR__ . '/includes/header.php';
?>
<link rel="stylesheet" href="style.css">
<h1>Interview Preparation</h1>

<?php if ($flash): ?>
    <div class="alert alert-<?= e($flash['type']) ?>" role="<?= $flash['type'] === 'error' ? 'alert' : 'status' ?>">
        <?= e($flash['msg']) ?>
    </div>
<?php endif; ?>

<?php if ($mode === 'session'): ?>
<!-- ===================== ONE SESSION'S TASKS ===================== -->
<p><a href="preparation.php">&larr; Back to sessions</a></p>

<?php $locked = $session['status'] !== 'scheduled'; ?>

<section class="card">
    <h2><?= e($session['guest_name']) ?></h2>
    <p>
        <?= e(date('l, j F Y', strtotime($session['session_date']))) ?>,
        <?= e(hm($session['start_time'])) ?> to <?= e(hm($session['end_time'])) ?><br>
        RJ: <?= e($session['rj_name']) ?>
        <?php if ($locked): ?><br><strong>This session is <?= e($session['status']) ?>, so its tasks are locked.</strong><?php endif; ?>
    </p>
    <dl>
        <dt>Category</dt>
        <dd><?= e(['celebrity' => 'Celebrity', 'award_achiever' => 'Award achiever', 'other' => 'Other'][$session['category']] ?? $session['category']) ?></dd>
        <?php if ($session['achievement'] !== ''): ?>
            <dt>Achievement or notable work</dt><dd><?= e($session['achievement']) ?></dd>
        <?php endif; ?>
        <?php if ($session['guest_notes'] !== ''): ?>
            <dt>Notes about the guest</dt><dd><?= nl2br(e($session['guest_notes'])) ?></dd>
        <?php endif; ?>
    </dl>
</section>

<?php if (!$tasks): ?>
    <p>No preparation tasks yet.</p>
<?php endif; ?>

<?php foreach ($tasks as $t): ?>
    <?php
        $overdue  = in_array($t['status'], ['pending', 'in_progress'], true) && $t['due_date'] < $today;
        $approved = $t['status'] === 'approved';
    ?>
    <section class="card" id="task<?= (int)$t['task_id'] ?>">

        <?php if ($editId === (int)$t['task_id'] && !$approved): ?>
            <!-- Producer edits the title and due date -->
            <form method="post" action="preparation.php?session=<?= (int)$session['session_id'] ?>" novalidate>
                <?= csrf_field() ?>
                <input type="hidden" name="action" value="edit_task">
                <input type="hidden" name="task_id" value="<?= (int)$t['task_id'] ?>">

                <label for="title<?= (int)$t['task_id'] ?>">Task</label>
                <input type="text" id="title<?= (int)$t['task_id'] ?>" name="task_title" maxlength="150"
                       value="<?= e($t['task_title']) ?>" required>

                <label for="due<?= (int)$t['task_id'] ?>">Due date</label>
                <input type="date" id="due<?= (int)$t['task_id'] ?>" name="due_date"
                       max="<?= e($session['session_date']) ?>" value="<?= e($t['due_date']) ?>" required>

                <button type="submit">Save</button>
                <a class="button-link" href="preparation.php?session=<?= (int)$session['session_id'] ?>">Cancel</a>
            </form>
        <?php else: ?>
            <h3><?= e($t['task_title']) ?></h3>
            <p>
                Due <?= e(date('D, j M Y', strtotime($t['due_date']))) ?>
                &middot; <strong><?= e(status_label($t['status'])) ?></strong>
                <?php if ($overdue): ?> &middot; <strong>Overdue</strong><?php endif; ?>
            </p>

            <?php if (!empty($t['review_comment'])): ?>
                <p class="alert alert-info" role="status"><strong>Producer comment:</strong> <?= nl2br(e($t['review_comment'])) ?></p>
            <?php endif; ?>

            <?php if ($isRj && !$approved && !$locked): ?>
                <!-- RJ updates progress -->
                <form method="post" action="preparation.php?session=<?= (int)$session['session_id'] ?>" novalidate>
                    <?= csrf_field() ?>
                    <input type="hidden" name="action" value="save_task">
                    <input type="hidden" name="task_id" value="<?= (int)$t['task_id'] ?>">

                    <label for="notes<?= (int)$t['task_id'] ?>">Your notes, research or questions</label>
                    <textarea id="notes<?= (int)$t['task_id'] ?>" name="task_notes" rows="6" maxlength="5000"><?= e($t['task_notes']) ?></textarea>

                    <label for="status<?= (int)$t['task_id'] ?>">Status</label>
                    <select id="status<?= (int)$t['task_id'] ?>" name="status">
                        <?php foreach (RJ_STATUSES as $s): ?>
                            <option value="<?= e($s) ?>" <?= $t['status'] === $s ? 'selected' : '' ?>><?= e(status_label($s)) ?></option>
                        <?php endforeach; ?>
                    </select>
                    <small>Choose "Submitted for review" when you are ready for the producer to check it.</small>

                    <button type="submit">Save</button>
                </form>
            <?php else: ?>
                <p><strong>RJ notes:</strong></p>
                <?php if ($t['task_notes'] !== ''): ?>
                    <p><?= nl2br(e($t['task_notes'])) ?></p>
                <?php else: ?>
                    <p><em>Nothing written yet.</em></p>
                <?php endif; ?>
            <?php endif; ?>

            <?php if ($isReviewer && $t['status'] === 'submitted' && !$locked): ?>
                <!-- Producer review -->
                <form method="post" action="preparation.php?session=<?= (int)$session['session_id'] ?>" novalidate>
                    <?= csrf_field() ?>
                    <input type="hidden" name="action" value="review_task">
                    <input type="hidden" name="task_id" value="<?= (int)$t['task_id'] ?>">

                    <label for="comment<?= (int)$t['task_id'] ?>">Comment for the RJ (required when asking for changes)</label>
                    <textarea id="comment<?= (int)$t['task_id'] ?>" name="review_comment" rows="3" maxlength="1000"></textarea>

                    <button type="submit" name="decision" value="approve">Approve</button>
                    <button type="submit" name="decision" value="changes">Request changes</button>
                </form>
            <?php endif; ?>

            <?php if ($isReviewer && !$approved): ?>
                <div class="actions">
                    <a href="preparation.php?session=<?= (int)$session['session_id'] ?>&amp;edit=<?= (int)$t['task_id'] ?>#task<?= (int)$t['task_id'] ?>">Edit task</a>
                    <form method="post" action="preparation.php?session=<?= (int)$session['session_id'] ?>"
                          onsubmit="return confirm('Delete this task?');">
                        <?= csrf_field() ?>
                        <input type="hidden" name="task_id" value="<?= (int)$t['task_id'] ?>">
                        <button type="submit" name="action" value="delete_task">Delete</button>
                    </form>
                </div>
            <?php endif; ?>
        <?php endif; ?>
    </section>
<?php endforeach; ?>

<?php if ($isReviewer && !$locked && $session['session_date'] >= $today): ?>
<section class="card">
    <h2>Add a task</h2>
    <form method="post" action="preparation.php?session=<?= (int)$session['session_id'] ?>" novalidate>
        <?= csrf_field() ?>
        <input type="hidden" name="action" value="add_task">
        <input type="hidden" name="session_id" value="<?= (int)$session['session_id'] ?>">

        <label for="new_title">Task (for example: "Prepare 5 questions about the new film")</label>
        <input type="text" id="new_title" name="task_title" maxlength="150" required>

        <label for="new_due">Due date</label>
        <input type="date" id="new_due" name="due_date" min="<?= e($today) ?>" max="<?= e($session['session_date']) ?>" required>

        <button type="submit">Add Task</button>
    </form>
</section>
<?php endif; ?>

<?php else: ?>
<!-- ===================== SESSION LIST ===================== -->
<p class="hint">
    <?= $isRj
        ? 'Your upcoming interviews. Open one to research the guest, draft questions and submit them for review.'
        : 'Upcoming interviews and how far the RJs have got. Sessions with submitted tasks are waiting for your review.' ?>
</p>

<section class="card">
    <form method="get" action="preparation.php" class="filter-bar">
        <label class="checkbox"><input type="checkbox" name="past" value="1" <?= $showPast ? 'checked' : '' ?>> Include past sessions</label>
        <button type="submit">Filter</button>
    </form>
</section>

<div class="table-wrap">
<table>
    <caption>Sessions (<?= count($rows) ?>)</caption>
    <thead>
        <tr>
            <th scope="col">Date</th><th scope="col">Time</th><th scope="col">Guest</th>
            <?php if ($isReviewer): ?><th scope="col">RJ</th><?php endif; ?>
            <th scope="col">Approved</th><th scope="col">Waiting for review</th><th scope="col">Overdue</th>
            <th scope="col">Actions</th>
        </tr>
    </thead>
    <tbody>
    <?php if (!$rows): ?>
        <tr><td colspan="<?= $isReviewer ? 8 : 7 ?>">No sessions found.</td></tr>
    <?php endif; ?>

    <?php foreach ($rows as $r): ?>
        <tr>
            <td><?= e(date('D, j M Y', strtotime($r['session_date']))) ?></td>
            <td><?= e(hm($r['start_time'])) ?> to <?= e(hm($r['end_time'])) ?></td>
            <td><?= e($r['guest_name']) ?></td>
            <?php if ($isReviewer): ?><td><?= e($r['rj_name']) ?></td><?php endif; ?>
            <td><?= (int)$r['approved'] ?> of <?= (int)$r['total'] ?></td>
            <td><?= (int)$r['submitted'] ?></td>
            <td><?= (int)$r['overdue'] ?></td>
            <td class="actions"><a href="preparation.php?session=<?= (int)$r['session_id'] ?>">Open</a></td>
        </tr>
    <?php endforeach; ?>
    </tbody>
</table>
</div>
<?php endif; ?>

<?php require __DIR__ . '/includes/footer.php'; ?>