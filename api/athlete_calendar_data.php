<?php
require_once __DIR__ . '/../includes/auth.php';
require_once __DIR__ . '/../includes/functions.php';

header('Content-Type: application/json; charset=utf-8');

if (!athleteIsLoggedIn()) {
    echo json_encode(['success' => false, 'error' => 'Nepřihlášen']);
    exit;
}

$athleteId = (int)getCurrentAthleteId();
$pdo = getDB();

$athleteStmt = $pdo->prepare('SELECT id, coach_id FROM athletes WHERE id = ? LIMIT 1');
$athleteStmt->execute([$athleteId]);
$athlete = $athleteStmt->fetch();
if (!$athlete) {
    echo json_encode(['success' => false, 'error' => 'Sportovec nenalezen']);
    exit;
}

$rangeStartRaw = trim((string)($_GET['start_date'] ?? ''));
$rangeEndRaw = trim((string)($_GET['end_date'] ?? ''));
if ($rangeStartRaw !== '' || $rangeEndRaw !== '') {
    $rangeStartDate = DateTimeImmutable::createFromFormat('!Y-m-d', $rangeStartRaw);
    $rangeEndDate = DateTimeImmutable::createFromFormat('!Y-m-d', $rangeEndRaw);
    if (
        !$rangeStartDate
        || !$rangeEndDate
        || $rangeStartDate->format('Y-m-d') !== $rangeStartRaw
        || $rangeEndDate->format('Y-m-d') !== $rangeEndRaw
        || $rangeEndDate < $rangeStartDate
    ) {
        http_response_code(400);
        echo json_encode(['success' => false, 'error' => 'Neplatný časový rozsah.']);
        exit;
    }
    $weekStart = $rangeStartDate;
    $weekEnd = $rangeEndDate->modify('+1 day');
} else {
    $weekStartRaw = trim((string)($_GET['week_start'] ?? ''));
    $weekBase = DateTimeImmutable::createFromFormat('Y-m-d', $weekStartRaw) ?: new DateTimeImmutable('today');
    $weekStart = $weekBase->modify('-' . ((int)$weekBase->format('N') - 1) . ' days')->setTime(0, 0, 0);
    $weekEnd = $weekStart->modify('+7 days');
}

$eventsStmt = $pdo->prepare(
        "SELECT e.id,
                        e.athlete_id,
            e.second_athlete_id,
                        e.requested_by_athlete_id,
                        e.series_id,
                        e.approval_status,
                        e.color_key,
                        e.coach_modified_at,
                        e.billing_month,
                        e.billing_issue_number,
                        e.custom_title,
                        e.location,
                        e.starts_at,
                        e.ends_at,
                        replacement_cancellation.starts_at AS replacement_for_starts_at,
                        replacement_cancellation.payment_status_snapshot AS replacement_payment_status,
                        replacement_cancellation.replacement_deadline_at AS replacement_deadline_at,
                                reschedule_request.id AS reschedule_request_id,
                                reschedule_request.starts_at AS reschedule_request_starts_at,
                                reschedule_request.ends_at AS reschedule_request_ends_at,
                           CASE WHEN ael.event_id IS NULL THEN 0 ELSE 1 END AS is_caldav_synced,
                        CASE WHEN e.approval_status = 'approved' THEN p.status ELSE NULL END AS payment_status,
                        CASE WHEN e.approval_status = 'approved' THEN p.paid_at ELSE NULL END AS payment_paid_at,
                        CASE WHEN e.approval_status = 'approved' THEN p.billed_amount ELSE NULL END AS payment_billed_amount,
                        a.first_name,
                        a.last_name,
                        a2.first_name AS second_first_name,
                        a2.last_name AS second_last_name
         FROM coach_calendar_events e
                  LEFT JOIN athlete_apple_caldav_event_links ael ON ael.athlete_id = ? AND ael.event_id = e.id
         LEFT JOIN athletes a ON a.id = e.athlete_id
         LEFT JOIN athletes a2 ON a2.id = e.second_athlete_id
          LEFT JOIN coach_calendar_event_cancellations replacement_cancellation
              ON replacement_cancellation.replacement_event_id = e.id
         LEFT JOIN athlete_monthly_payments p
                ON p.coach_id = e.coach_id
               AND p.athlete_id = ?
               AND p.billing_month = COALESCE(e.billing_month, DATE_FORMAT(e.starts_at, '%Y-%m-01'))
               AND p.issue_number = COALESCE(e.billing_issue_number, 1)
          LEFT JOIN coach_calendar_events reschedule_request
              ON reschedule_request.coach_id = e.coach_id
             AND reschedule_request.approval_status = 'pending'
             AND reschedule_request.requested_by_athlete_id = ?
             AND reschedule_request.series_id = CONCAT('reschedule:', e.id)
         WHERE e.coach_id = ?
             AND e.starts_at < ?
             AND e.ends_at > ?
             AND (e.approval_status = 'approved' OR e.athlete_id = ? OR e.second_athlete_id = ?)
         ORDER BY e.starts_at ASC, e.id ASC"
);
$eventsStmt->execute([
    $athleteId,
    $athleteId,
    $athleteId,
    (int)$athlete['coach_id'],
    $weekEnd->format('Y-m-d H:i:s'),
    $weekStart->format('Y-m-d H:i:s'),
    $athleteId,
    $athleteId,
]);
$events = $eventsStmt->fetchAll();

foreach ($events as &$event) {
    $isPending = (($event['approval_status'] ?? 'approved') === 'pending');
    $event['is_mine'] = ((int)$event['athlete_id'] === $athleteId || (int)($event['second_athlete_id'] ?? 0) === $athleteId);
    $event['is_requested_by_me'] = $isPending && ((int)($event['requested_by_athlete_id'] ?? 0) === $athleteId);
    $event['is_foreign'] = !($event['is_mine'] || $event['is_requested_by_me']);
    $canCancelOwnership = ($event['is_mine'] || $event['is_requested_by_me']);
    $eventStartTs = strtotime((string)($event['starts_at'] ?? ''));
    $canCancelByTime = ($eventStartTs !== false && $eventStartTs > time());
    $event['can_cancel'] = ($canCancelOwnership && $canCancelByTime);
    $event['can_edit'] = ($isPending && $event['is_requested_by_me'] && $canCancelByTime);
    $event['can_request_change'] = (!$isPending && $canCancelOwnership && $canCancelByTime);
    $event['is_pending'] = $isPending;
    $event['was_modified_by_coach'] = !empty($event['coach_modified_at']);
    $event['has_reschedule_request'] = (int)($event['reschedule_request_id'] ?? 0) > 0;

    if ($event['is_foreign']) {
        $event['athlete_id'] = null;
        $event['second_athlete_id'] = null;
        $event['requested_by_athlete_id'] = null;
        $event['custom_title'] = null;
        $event['location'] = null;
        $event['first_name'] = null;
        $event['last_name'] = null;
        $event['second_first_name'] = null;
        $event['second_last_name'] = null;
        $event['replacement_for_starts_at'] = null;
        $event['replacement_payment_status'] = null;
        $event['replacement_deadline_at'] = null;
        $event['approval_status'] = 'approved';
        $event['coach_modified_at'] = null;
        $event['can_cancel'] = false;
        $event['can_edit'] = false;
        $event['can_request_change'] = false;
        $event['is_pending'] = false;
        $event['was_modified_by_coach'] = false;
        $event['is_caldav_synced'] = 0;
    }
}
unset($event);

$locksStmt = $pdo->prepare(
    'SELECT id, note, starts_at, ends_at
     FROM coach_calendar_locks
     WHERE coach_id = ?
       AND starts_at < ?
       AND ends_at > ?
     ORDER BY starts_at ASC, id ASC'
);
$locksStmt->execute([
    (int)$athlete['coach_id'],
    $weekEnd->format('Y-m-d H:i:s'),
    $weekStart->format('Y-m-d H:i:s'),
]);
$locks = $locksStmt->fetchAll();

echo json_encode([
    'success' => true,
    'week_start' => $weekStart->format('Y-m-d'),
    'week_end' => $weekEnd->modify('-1 day')->format('Y-m-d'),
    'events' => $events,
    'locks' => $locks,
]);
