<?php
/**
 * includes/functions.php
 * Shared helpers used by more than one page (interview scheduling and leave).
 * Include AFTER auth.php:  require_once __DIR__ . '/includes/functions.php';
 * Pages that include this file must NOT define flash() or hm() themselves.
 */

/** One-time message shown after a redirect (Post/Redirect/Get). */
function flash(string $type, string $msg): void
{
    $_SESSION['flash'] = ['type' => $type, 'msg' => $msg];
}

/** "14:30:00" becomes "14:30". */
function hm(string $t): string
{
    return substr($t, 0, 5);
}

/**
 * ELIGIBLE RJs for a session window. All of these must be true:
 *  1. active RJ, senior or expert, and active in the rotation list
 *  2. has an AVAILABLE slot that covers the whole session
 *  3. has no approved leave for any session on that date
 *  4. is not already assigned to another scheduled session at the same time
 * Sorted so the RJ who has waited LONGEST since their last turn comes first
 * (never-assigned RJs first, because NULL sorts first).
 * Returns rows keyed by staff_id.
 */
function eligible_rjs(PDO $pdo, string $date, string $start, string $end, int $excludeSessionId = 0): array
{
    $sql = 'SELECT s.staff_id, s.full_name, s.experience_level, s.years_experience,
                   r.last_assigned_date, r.rotation_order
            FROM staff s
            JOIN rotation_list r ON r.staff_id = s.staff_id AND r.is_active = 1
            WHERE s.staff_type = "rj" AND s.status = "active"
              AND s.experience_level IN ("senior", "expert")
              AND EXISTS (
                    SELECT 1 FROM rj_availability a
                    WHERE a.staff_id = s.staff_id AND a.available_date = :d1 AND a.status = "available"
                      AND a.start_time <= :s1 AND a.end_time >= :e1)
              AND NOT EXISTS (
                    SELECT 1 FROM leave_requests l
                    JOIN interview_sessions x ON x.session_id = l.session_id
                    WHERE l.staff_id = s.staff_id AND l.status = "approved" AND x.session_date = :d2)
              AND NOT EXISTS (
                    SELECT 1 FROM interview_sessions i
                    WHERE i.rj_id = s.staff_id AND i.session_date = :d3 AND i.status = "scheduled"
                      AND i.start_time < :e2 AND i.end_time > :s2 AND i.session_id <> :x1)
            ORDER BY r.last_assigned_date ASC, r.rotation_order ASC, s.full_name ASC';

    $stmt = $pdo->prepare($sql);
    $stmt->execute([
        ':d1' => $date, ':s1' => $start . ':00', ':e1' => $end . ':00',
        ':d2' => $date,
        ':d3' => $date, ':e2' => $end . ':00', ':s2' => $start . ':00', ':x1' => $excludeSessionId,
    ]);
    return array_column($stmt->fetchAll(), null, 'staff_id');
}

/** ELIGIBLE technicians: active, no approved leave that date, not in another session at that time. */
function eligible_technicians(PDO $pdo, string $date, string $start, string $end, int $excludeSessionId = 0): array
{
    $sql = 'SELECT s.staff_id, s.full_name, s.experience_level, s.years_experience
            FROM staff s
            WHERE s.staff_type = "technician" AND s.status = "active"
              AND NOT EXISTS (
                    SELECT 1 FROM leave_requests l
                    JOIN interview_sessions x ON x.session_id = l.session_id
                    WHERE l.staff_id = s.staff_id AND l.status = "approved" AND x.session_date = :d1)
              AND NOT EXISTS (
                    SELECT 1 FROM interview_sessions i
                    WHERE i.technician_id = s.staff_id AND i.session_date = :d2 AND i.status = "scheduled"
                      AND i.start_time < :e1 AND i.end_time > :s1 AND i.session_id <> :x1)
            ORDER BY s.full_name ASC';

    $stmt = $pdo->prepare($sql);
    $stmt->execute([':d1' => $date, ':d2' => $date, ':e1' => $end . ':00', ':s1' => $start . ':00', ':x1' => $excludeSessionId]);
    return array_column($stmt->fetchAll(), null, 'staff_id');
}