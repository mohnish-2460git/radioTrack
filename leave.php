<?php
require_once __DIR__ . '/includes/auth.php';
require_once __DIR__ . '/includes/functions.php';
require_role('admin', 'rj', 'technician');

date_default_timezone_set('Asia/Kuala_Lumpur');   // tip: move this line into includes/auth.php

const LEAVE_TYPES  = ['medical', 'emergency'];
const MC_DIR       = __DIR__ . '/uploads/mc/';
const MC_MAX_BYTES = 5 * 1024 * 1024;   // 5 MB

$isAdmin   = has_role('admin');
$myStaffId = current_user()['staff_id'];      // null for admin
$userId    = (int)current_user()['user_id'];
$today     = date('Y-m-d');

if (!$isAdmin && $myStaffId === null) {
    http_response_code(403);
    exit('No staff profile is linked to this account.');
}

/* ===================== Helpers ===================== */

function type_label(string $t): string
{
    return $t === 'medical' ? 'Medical leave (MC)' : 'Emergency leave';
}

/** One leave request with the staff member, session and replacement details. */
function load_leave(PDO $pdo, int $id)
{
    $stmt = $pdo->prepare(
        'SELECT l.*, st.full_name AS staff_name, st.staff_type,
                i.rj_id, i.technician_id, i.session_date, i.start_time, i.end_time, i.status AS session_status,
                g.guest_name, rep.full_name AS rep_name
         FROM leave_requests l
         JOIN staff st ON st.staff_id = l.staff_id
         JOIN interview_sessions i ON i.session_id = l.session_id
         JOIN guests g ON g.guest_id = i.guest_id
         LEFT JOIN staff rep ON rep.staff_id = l.replacement_staff_id
         WHERE l.leave_id = ?'
    );
    $stmt->execute([$id]);
    return $stmt->fetch();
}

/** The staff member's upcoming scheduled sessions that have no pending or approved request yet. */
function my_open_sessions(PDO $pdo, int $staffId, string $today): array
{
    $stmt = $pdo->prepare(
        'SELECT i.session_id, i.session_date, i.start_time, i.end_time, g.guest_name,
                IF(i.rj_id = ?, "RJ", "Technician") AS my_role
         FROM interview_sessions i
         JOIN guests g ON g.guest_id = i.guest_id
         WHERE i.status = "scheduled" AND i.session_date >= ?
           AND (i.rj_id = ? OR i.technician_id = ?)
           AND NOT EXISTS (SELECT 1 FROM leave_requests l
                           WHERE l.session_id = i.session_id AND l.staff_id = ?
                             AND l.status IN ("pending", "approved"))
         ORDER BY i.session_date ASC, i.start_time ASC'
    );
    $stmt->execute([$staffId, $today, $staffId, $staffId, $staffId]);
    return array_column($stmt->fetchAll(), null, 'session_id');
}

/** Validate and store a medical certificate. Returns the file name, or null (reason added to $errors). */
function save_mc(array $file, array &$errors): ?string
{
    if (($file['error'] ?? UPLOAD_ERR_NO_FILE) === UPLOAD_ERR_NO_FILE) {
        return null;
    }
    if ($file['error'] !== UPLOAD_ERR_OK) {
        $errors[] = 'The medical certificate could not be uploaded.';
        return null;
    }
    if ($file['size'] > MC_MAX_BYTES) {
        $errors[] = 'The medical certificate must be 5 MB or smaller.';
        return null;
    }

    $mime    = (new finfo(FILEINFO_MIME_TYPE))->file($file['tmp_name']);   // real content, not the file name
    $allowed = ['application/pdf' => 'pdf', 'image/jpeg' => 'jpg', 'image/png' => 'png'];
    if (!isset($allowed[$mime])) {
        $errors[] = 'The medical certificate must be a PDF, JPG or PNG file.';
        return null;
    }

    if (!is_dir(MC_DIR)) {
        mkdir(MC_DIR, 0755, true);
    }
    $name = bin2hex(random_bytes(16)) . '.' . $allowed[$mime];
    if (!move_uploaded_file($file['tmp_name'], MC_DIR . $name)) {
        $errors[] = 'The medical certificate could not be saved.';
        return null;
    }
    return $name;
}

function remove_mc(?string $name): void
{
    if ($name) {
        $path = MC_DIR . basename($name);
        if (is_file($path)) {
            unlink($path);
        }
    }
}

/* ===================== Secure MC download (leave.php?mc=ID) ===================== */
/* The uploads/mc folder is blocked by .htaccess, so files are only ever served here,
   and only to the admin or to the person who uploaded them. */

if (isset($_GET['mc'])) {
    $lv = load_leave($pdo, (int)$_GET['mc']);
    if (!$lv || empty($lv['mc_file']) || (!$isAdmin && (int)$lv['staff_id'] !== (int)$myStaffId)) {
        http_response_code(404);
        exit('File not found.');
    }
    $path = MC_DIR . basename($lv['mc_file']);
    if (!is_file($path)) {
        http_response_code(404);
        exit('File not found.');
    }
    $ext   = strtolower(pathinfo($path, PATHINFO_EXTENSION));
    $types = ['pdf' => 'application/pdf', 'jpg' => 'image/jpeg', 'png' => 'image/png'];
    header('Content-Type: ' . ($types[$ext] ?? 'application/octet-stream'));
    header('Content-Length: ' . filesize($path));
    header('Content-Disposition: inline; filename="medical-certificate-' . (int)$lv['leave_id'] . '.' . $ext . '"');
    header('X-Content-Type-Options: nosniff');
    readfile($path);
    exit;
}

/* ===================== Handle POST ===================== */

$errors = [];
$form   = ['session_id' => 0, 'leave_type' => 'medical', 'reason' => ''];

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    csrf_verify();
    $action = $_POST['action'] ?? '';

    /* ----- Staff: submit a request ----- */
    if ($action === 'submit' && !$isAdmin) {
        $form = [
            'session_id' => (int)($_POST['session_id'] ?? 0),
            'leave_type' => $_POST['leave_type'] ?? '',
            'reason'     => trim($_POST['reason'] ?? ''),
        ];

        $open = my_open_sessions($pdo, (int)$myStaffId, $today);
        if (!isset($open[$form['session_id']])) {
            $errors[] = 'Choose one of your upcoming sessions.';
        }
        if (!in_array($form['leave_type'], LEAVE_TYPES, true)) {
            $errors[] = 'Choose a leave type.';
        }
        if (mb_strlen($form['reason']) > 1000) {
            $errors[] = 'The reason must be 1000 characters or fewer.';
        }
        if ($form['leave_type'] === 'emergency' && mb_strlen($form['reason']) < 10) {
            $errors[] = 'Emergency leave needs a reason (at least 10 characters).';
        }

        // The upload is only handled once everything else is valid (avoids orphan files)
        $mc = null;
        if (!$errors && $form['leave_type'] === 'medical') {
            $mc = save_mc($_FILES['mc_file'] ?? ['error' => UPLOAD_ERR_NO_FILE], $errors);
            if ($mc === null && !$errors) {
                $errors[] = 'Medical leave needs a medical certificate (PDF, JPG or PNG).';
            }
        }

        if (!$errors) {
            try {
                $pdo->prepare(
                    'INSERT INTO leave_requests
                        (staff_id, session_id, leave_type, reason, mc_file, status,
                         replacement_staff_id, reviewed_by, submitted_at, reviewed_at)
                     VALUES (?, ?, ?, ?, ?, "pending", NULL, NULL, NOW(), NULL)'
                )->execute([$myStaffId, $form['session_id'], $form['leave_type'], $form['reason'], $mc ?? '']);

                flash('success', 'Your leave request was submitted. The administrator will review it.');
                redirect('leave.php');
            } catch (PDOException $ex) {
                remove_mc($mc);
                error_log('Leave submit failed: ' . $ex->getMessage());
                $errors[] = 'Could not submit the request. Please try again.';
            }
        } else {
            remove_mc($mc);
        }
    }

    /* ----- Staff: withdraw a pending request ----- */
    elseif ($action === 'withdraw' && !$isAdmin) {
        $lv = load_leave($pdo, (int)($_POST['leave_id'] ?? 0));
        if ($lv && (int)$lv['staff_id'] === (int)$myStaffId && $lv['status'] === 'pending') {
            $pdo->prepare('DELETE FROM leave_requests WHERE leave_id = ?')->execute([$lv['leave_id']]);
            remove_mc($lv['mc_file'] ?? '');
            flash('success', 'Your leave request was withdrawn.');
        } else {
            flash('error', 'Only your own pending requests can be withdrawn.');
        }
        redirect('leave.php');
    }

    /* ----- Admin: approve (with replacement), approve and cancel, reject ----- */
    elseif ($isAdmin && in_array($action, ['approve', 'approve_cancel', 'reject'], true)) {
        $leaveId = (int)($_POST['leave_id'] ?? 0);
        $lv      = load_leave($pdo, $leaveId);
        $back    = 'leave.php?review=' . $leaveId;

        if (!$lv || $lv['status'] !== 'pending') {
            flash('error', 'This request was already reviewed.');
            redirect('leave.php');
        }

        /* Reject */
        if ($action === 'reject') {
            $pdo->prepare('UPDATE leave_requests SET status = "rejected", reviewed_by = ?, reviewed_at = NOW()
                           WHERE leave_id = ? AND status = "pending"')->execute([$userId, $leaveId]);
            flash('success', "Request from {$lv['staff_name']} was rejected.");
            redirect('leave.php');
        }

        /* Approve needs an upcoming scheduled session */
        $sid        = (int)$lv['session_id'];
        $staffId    = (int)$lv['staff_id'];
        $isSessionRj = (int)$lv['rj_id'] === $staffId;
        $isSessionTech = (int)$lv['technician_id'] === $staffId;

        if ($lv['session_status'] !== 'scheduled' || $lv['session_date'] < $today) {
            flash('error', 'That session has passed or is no longer scheduled. Reject this request instead.');
            redirect($back);
        }
        if (!$isSessionRj && !$isSessionTech) {
            flash('error', 'This person is no longer assigned to the session. Reject this request instead.');
            redirect($back);
        }

        $start = hm($lv['start_time']);
        $end   = hm($lv['end_time']);
        $cands = $isSessionRj
            ? eligible_rjs($pdo, $lv['session_date'], $start, $end, $sid)
            : eligible_technicians($pdo, $lv['session_date'], $start, $end, $sid);
        unset($cands[$staffId]);   // the person on leave cannot replace themselves

        try {
            $pdo->beginTransaction();

            if ($action === 'approve') {
                $replId = (int)($_POST['replacement_id'] ?? 0);
                if (!isset($cands[$replId])) {
                    $pdo->rollBack();
                    flash('error', 'Choose a valid, eligible replacement.');
                    redirect($back);
                }

                $pdo->prepare('UPDATE leave_requests SET status = "approved", replacement_staff_id = ?,
                                      reviewed_by = ?, reviewed_at = NOW()
                               WHERE leave_id = ? AND status = "pending"')->execute([$replId, $userId, $leaveId]);

                if ($isSessionRj) {
                    // Put the replacement on the session and keep the first RJ on record
                    $pdo->prepare('UPDATE interview_sessions SET rj_id = ?, original_rj_id = COALESCE(original_rj_id, ?)
                                   WHERE session_id = ?')->execute([$replId, $staffId, $sid]);
                    $pdo->prepare('UPDATE rotation_list SET last_assigned_date = ? WHERE staff_id = ?')
                        ->execute([$lv['session_date'], $replId]);
                } else {
                    $pdo->prepare('UPDATE interview_sessions SET technician_id = ? WHERE session_id = ?')
                        ->execute([$replId, $sid]);
                }
                $msg = "Leave approved. {$cands[$replId]['full_name']} now covers the session with {$lv['guest_name']}.";
            } else {   // approve_cancel: only when nobody can cover
                if ($cands) {
                    $pdo->rollBack();
                    flash('error', 'A replacement is available, so choose one instead of cancelling.');
                    redirect($back);
                }
                $pdo->prepare('UPDATE leave_requests SET status = "approved", replacement_staff_id = NULL,
                                      reviewed_by = ?, reviewed_at = NOW()
                               WHERE leave_id = ? AND status = "pending"')->execute([$userId, $leaveId]);
                $pdo->prepare('UPDATE interview_sessions SET status = "cancelled" WHERE session_id = ?')->execute([$sid]);
                $msg = "Leave approved and the interview with {$lv['guest_name']} was cancelled. Reschedule it when the guest is available.";
            }

            $pdo->commit();
            flash('success', $msg);
        } catch (PDOException $ex) {
            $pdo->rollBack();
            error_log('Leave review failed: ' . $ex->getMessage());
            flash('error', 'Could not save the decision. Please try again.');
        }
        redirect('leave.php');
    }
}

/* ===================== Decide the view ===================== */

$mode   = 'list';
$review = null;
$cands  = [];
$canCover = false;

if ($isAdmin && isset($_GET['review'])) {
    $review = load_leave($pdo, (int)$_GET['review']);
    if (!$review) {
        flash('error', 'Leave request not found.');
        redirect('leave.php');
    }
    $mode = 'review';

    $staffId = (int)$review['staff_id'];
    $canCover = $review['status'] === 'pending' && $review['session_status'] === 'scheduled'
                && $review['session_date'] >= $today
                && ((int)$review['rj_id'] === $staffId || (int)$review['technician_id'] === $staffId);

    if ($canCover) {
        $start = hm($review['start_time']);
        $end   = hm($review['end_time']);
        $cands = (int)$review['rj_id'] === $staffId
            ? eligible_rjs($pdo, $review['session_date'], $start, $end, (int)$review['session_id'])
            : eligible_technicians($pdo, $review['session_date'], $start, $end, (int)$review['session_id']);
        unset($cands[$staffId]);
    }
}

$open = [];
$rows = [];
$fStatus = '';

if ($mode === 'list') {
    if (!$isAdmin) {
        $open = my_open_sessions($pdo, (int)$myStaffId, $today);
    }

    $fStatus = $_GET['status'] ?? '';
    $sql = 'SELECT l.leave_id, l.leave_type, l.status, l.mc_file, l.submitted_at,
                   st.full_name AS staff_name, st.staff_type,
                   g.guest_name, i.session_date, i.start_time, i.end_time, rep.full_name AS rep_name
            FROM leave_requests l
            JOIN staff st ON st.staff_id = l.staff_id
            JOIN interview_sessions i ON i.session_id = l.session_id
            JOIN guests g ON g.guest_id = i.guest_id
            LEFT JOIN staff rep ON rep.staff_id = l.replacement_staff_id
            WHERE 1 = 1';
    $params = [];

    if (!$isAdmin) {                       // staff only ever see their own requests
        $sql .= ' AND l.staff_id = ?';
        $params[] = (int)$myStaffId;
    }
    if (in_array($fStatus, ['pending', 'approved', 'rejected'], true)) {
        $sql .= ' AND l.status = ?';
        $params[] = $fStatus;
    }
    $sql .= ' ORDER BY (l.status = "pending") DESC, i.session_date ASC, l.submitted_at DESC';

    $stmt = $pdo->prepare($sql);
    $stmt->execute($params);
    $rows = $stmt->fetchAll();
}

$flash = $_SESSION['flash'] ?? null;
unset($_SESSION['flash']);

$pageTitle = 'Leave Requests';
require __DIR__ . '/includes/header.php';
?>
<link rel="stylesheet" href="style.css">
<h1>Leave Requests</h1>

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

<?php if ($mode === 'review'): ?>
<!-- ===================== ADMIN: REVIEW ONE REQUEST ===================== -->
<p><a href="leave.php">&larr; Back to requests</a></p>

<section class="card">
    <h2>Request details</h2>
    <dl>
        <dt>Staff member</dt>
        <dd><?= e($review['staff_name']) ?> (<?= e($review['staff_type'] === 'rj' ? 'RJ' : 'Technician') ?>)</dd>
        <dt>Session</dt>
        <dd><?= e($review['guest_name']) ?>, <?= e(date('l, j F Y', strtotime($review['session_date']))) ?>,
            <?= e(hm($review['start_time'])) ?> to <?= e(hm($review['end_time'])) ?></dd>
        <dt>Leave type</dt><dd><?= e(type_label($review['leave_type'])) ?></dd>
        <dt>Reason</dt><dd><?= $review['reason'] !== '' ? nl2br(e($review['reason'])) : '<em>None given</em>' ?></dd>
        <dt>Medical certificate</dt>
        <dd>
            <?php if (!empty($review['mc_file'])): ?>
                <a href="leave.php?mc=<?= (int)$review['leave_id'] ?>" target="_blank" rel="noopener">View certificate</a>
            <?php else: ?>
                <em>None attached</em>
            <?php endif; ?>
        </dd>
        <dt>Submitted</dt><dd><?= e(date('j M Y, H:i', strtotime($review['submitted_at']))) ?></dd>
        <dt>Status</dt>
        <dd><?= e(ucfirst($review['status'])) ?>
            <?php if ($review['rep_name']): ?> &middot; replacement: <?= e($review['rep_name']) ?><?php endif; ?></dd>
    </dl>
</section>

<?php if ($review['status'] === 'pending'): ?>
<form method="post" action="leave.php">
    <?= csrf_field() ?>
    <input type="hidden" name="leave_id" value="<?= (int)$review['leave_id'] ?>">

    <?php if ($canCover): ?>
    <section class="card">
        <h2>Replacement (<?= count($cands) ?> eligible)</h2>
        <p class="hint">
            <?= (int)$review['rj_id'] === (int)$review['staff_id']
                ? 'Eligible RJs use the same rules as scheduling. The first one has waited longest since their last turn.'
                : 'Technicians who are free at this time.' ?>
        </p>

        <?php if ($cands): ?>
            <?php $first = true; foreach ($cands as $c): ?>
                <div>
                    <input type="radio" id="rep<?= (int)$c['staff_id'] ?>" name="replacement_id"
                           value="<?= (int)$c['staff_id'] ?>" <?= $first ? 'checked' : '' ?> required>
                    <label for="rep<?= (int)$c['staff_id'] ?>">
                        <?= e($c['full_name']) ?> (<?= e(ucfirst($c['experience_level'])) ?>, <?= e($c['years_experience']) ?> yrs)
                        <?php if (isset($c['last_assigned_date'])): ?>
                            , last turn: <?= $c['last_assigned_date'] ? e(date('j M Y', strtotime($c['last_assigned_date']))) : 'never' ?>
                        <?php endif; ?>
                        <?= $first ? ' <strong>Suggested</strong>' : '' ?>
                    </label>
                </div>
            <?php $first = false; endforeach; ?>
            <button type="submit" name="action" value="approve">Approve and assign replacement</button>
        <?php else: ?>
            <p class="alert alert-error" role="alert">
                No eligible replacement for this session. You can add availability for another RJ or technician
                and come back, approve the leave and cancel the interview, or reject the request.
            </p>
            <button type="submit" name="action" value="approve_cancel"
                    onclick="return confirm('Approve the leave and CANCEL this interview?');">Approve and cancel interview</button>
        <?php endif; ?>
    </section>
    <?php else: ?>
        <p class="alert alert-info" role="status">
            This session has passed, is no longer scheduled, or the person is no longer assigned to it, so it cannot be approved.
        </p>
    <?php endif; ?>

    <button type="submit" name="action" value="reject"
            onclick="return confirm('Reject this leave request?');">Reject request</button>
    <a class="button-link" href="leave.php">Cancel</a>
</form>
<?php endif; ?>

<?php else: ?>
<!-- ===================== LIST (and the staff request form) ===================== -->

<?php if (!$isAdmin): ?>
<section class="card">
    <h2>Request leave</h2>

    <?php if (!$open): ?>
        <p>You have no upcoming sessions that need a leave request.</p>
    <?php else: ?>
    <form method="post" action="leave.php" enctype="multipart/form-data" novalidate>
        <?= csrf_field() ?>
        <input type="hidden" name="action" value="submit">

        <label for="session_id">Session</label>
        <select id="session_id" name="session_id" required>
            <option value="">Select a session</option>
            <?php foreach ($open as $s): ?>
                <option value="<?= (int)$s['session_id'] ?>" <?= $form['session_id'] === (int)$s['session_id'] ? 'selected' : '' ?>>
                    <?= e(date('D, j M Y', strtotime($s['session_date']))) ?>,
                    <?= e(hm($s['start_time'])) ?> to <?= e(hm($s['end_time'])) ?>:
                    <?= e($s['guest_name']) ?> (as <?= e($s['my_role']) ?>)
                </option>
            <?php endforeach; ?>
        </select>

        <label for="leave_type">Leave type</label>
        <select id="leave_type" name="leave_type" required>
            <option value="medical"   <?= $form['leave_type'] === 'medical' ? 'selected' : '' ?>>Medical leave (MC)</option>
            <option value="emergency" <?= $form['leave_type'] === 'emergency' ? 'selected' : '' ?>>Emergency leave</option>
        </select>

        <label for="reason">Reason</label>
        <textarea id="reason" name="reason" rows="4" maxlength="1000"><?= e($form['reason']) ?></textarea>
        <small>Required for emergency leave (at least 10 characters). Optional for medical leave.</small>

        <label for="mc_file">Medical certificate (PDF, JPG or PNG, up to 5 MB)</label>
        <input type="file" id="mc_file" name="mc_file" accept="application/pdf,image/jpeg,image/png">
        <small>Required for medical leave. Ignored for emergency leave.</small>

        <button type="submit">Submit Request</button>
    </form>
    <?php endif; ?>
</section>
<?php endif; ?>

<section class="card">
    <form method="get" action="leave.php" class="filter-bar">
        <label for="status">Status</label>
        <select id="status" name="status">
            <option value="">All</option>
            <option value="pending"  <?= $fStatus === 'pending' ? 'selected' : '' ?>>Pending</option>
            <option value="approved" <?= $fStatus === 'approved' ? 'selected' : '' ?>>Approved</option>
            <option value="rejected" <?= $fStatus === 'rejected' ? 'selected' : '' ?>>Rejected</option>
        </select>
        <button type="submit">Filter</button>
        <a class="button-link" href="leave.php">Reset</a>
    </form>
</section>

<div class="table-wrap">
<table>
    <caption><?= $isAdmin ? 'All leave requests' : 'My leave requests' ?> (<?= count($rows) ?>)</caption>
    <thead>
        <tr>
            <?php if ($isAdmin): ?><th scope="col">Staff</th><?php endif; ?>
            <th scope="col">Session</th>
            <th scope="col">Type</th>
            <th scope="col">Status</th>
            <th scope="col">Replacement</th>
            <th scope="col">MC</th>
            <th scope="col">Actions</th>
        </tr>
    </thead>
    <tbody>
    <?php if (!$rows): ?>
        <tr><td colspan="<?= $isAdmin ? 7 : 6 ?>">No leave requests found.</td></tr>
    <?php endif; ?>

    <?php foreach ($rows as $r): ?>
        <tr>
            <?php if ($isAdmin): ?>
                <td><?= e($r['staff_name']) ?><br><small><?= e($r['staff_type'] === 'rj' ? 'RJ' : 'Technician') ?></small></td>
            <?php endif; ?>
            <td>
                <?= e($r['guest_name']) ?><br>
                <small><?= e(date('D, j M Y', strtotime($r['session_date']))) ?>, <?= e(hm($r['start_time'])) ?> to <?= e(hm($r['end_time'])) ?></small>
            </td>
            <td><?= e(type_label($r['leave_type'])) ?></td>
            <td><?= e(ucfirst($r['status'])) ?></td>
            <td><?= $r['rep_name'] ? e($r['rep_name']) : '&mdash;' ?></td>
            <td>
                <?php if (!empty($r['mc_file'])): ?>
                    <a href="leave.php?mc=<?= (int)$r['leave_id'] ?>" target="_blank" rel="noopener">View</a>
                <?php else: ?>&mdash;<?php endif; ?>
            </td>
            <td class="actions">
                <?php if ($isAdmin): ?>
                    <a href="leave.php?review=<?= (int)$r['leave_id'] ?>"><?= $r['status'] === 'pending' ? 'Review' : 'View' ?></a>
                <?php elseif ($r['status'] === 'pending'): ?>
                    <form method="post" action="leave.php" onsubmit="return confirm('Withdraw this leave request?');">
                        <?= csrf_field() ?>
                        <input type="hidden" name="leave_id" value="<?= (int)$r['leave_id'] ?>">
                        <button type="submit" name="action" value="withdraw">Withdraw</button>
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