<?php
require_once __DIR__ . '/../includes/auth.php';
require_once __DIR__ . '/../includes/functions.php';
require_once __DIR__ . '/../includes/payment_billing.php';
require_once __DIR__ . '/../includes/push_calendar_notifications.php';

header('Content-Type: application/json; charset=utf-8');

if (!isLoggedIn()) {
    echo json_encode(['success' => false, 'error' => 'Nepřihlášen']);
    exit;
}

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    echo json_encode(['success' => false, 'error' => 'Neplatná metoda']);
    exit;
}

$input = json_decode(file_get_contents('php://input'), true);
if (!is_array($input)) {
    echo json_encode(['success' => false, 'error' => 'Neplatná data']);
    exit;
}

if (!verifyCsrf((string)($input['csrf_token'] ?? ''))) {
    echo json_encode(['success' => false, 'error' => 'Neplatný CSRF token']);
    exit;
}

$eventId = (int)($input['event_id'] ?? 0);
if ($eventId <= 0) {
    echo json_encode(['success' => false, 'error' => 'Neplatné ID události']);
    exit;
}

$coachId = (int)getCurrentCoachId();
$pdo = getDB();
paymentEnsureBillingIssueSchema($pdo);

function approveExtractRescheduleTargetEventId(?string $seriesId): int
{
    if (!is_string($seriesId)) {
        return 0;
    }

    if (preg_match('/^reschedule:(\d+)$/', trim($seriesId), $matches)) {
        return (int)$matches[1];
    }

    return 0;
}

$eventStmt = $pdo->prepare(
    'SELECT e.id,
            e.athlete_id,
            e.second_athlete_id,
            e.requested_by_athlete_id,
            e.series_id,
            e.approval_status,
            e.is_makeup_session,
            e.is_free_session,
            e.billing_month,
            e.billing_issue_number,
            e.billing_transfer_reason,
            e.color_key,
            e.custom_title,
            e.starts_at,
            e.ends_at,
            e.location,
            a.email AS athlete_email,
            a.first_name,
            a.last_name,
            a2.email AS second_athlete_email,
            a2.first_name AS second_first_name,
            a2.last_name AS second_last_name
     FROM coach_calendar_events e
     LEFT JOIN athletes a ON a.id = e.athlete_id
     LEFT JOIN athletes a2 ON a2.id = e.second_athlete_id
     WHERE e.id = ? AND e.coach_id = ?
     LIMIT 1'
);
$eventStmt->execute([$eventId, $coachId]);
$event = $eventStmt->fetch();

if (!$event) {
    echo json_encode(['success' => false, 'error' => 'Událost nenalezena']);
    exit;
}

$isPendingRequest = ((string)($event['approval_status'] ?? 'approved') === 'pending')
    && ((int)($event['requested_by_athlete_id'] ?? 0) > 0);

if (!$isPendingRequest) {
    echo json_encode(['success' => false, 'error' => 'Tuto událost nelze schválit z měsíčního seznamu.']);
    exit;
}

$rescheduleSourceEventId = approveExtractRescheduleTargetEventId((string)($event['series_id'] ?? ''));

$isFreeSession = !empty($input['is_free_session']) || (int)($event['is_free_session'] ?? 0) === 1;

$billingAssignment = null;
if ($rescheduleSourceEventId <= 0 && (int)($event['athlete_id'] ?? 0) > 0 && (int)($event['is_makeup_session'] ?? 0) !== 1 && !$isFreeSession) {
    $targetMonth = date('Y-m-01', strtotime((string)$event['starts_at']));
    $billingAssignment = paymentResolveTrainingAssignment(
        $pdo,
        $coachId,
        [(int)$event['athlete_id'], (int)($event['second_athlete_id'] ?? 0)],
        $targetMonth,
        (string)($input['billing_decision'] ?? '')
    );
    if (isset($billingAssignment['error'])) {
        echo json_encode(['success' => false, 'error' => $billingAssignment['error']], JSON_UNESCAPED_UNICODE);
        exit;
    }
    if (!empty($billingAssignment['requires_choice'])) {
        echo json_encode([
            'success' => false,
            'billing_choice_required' => true,
            'billing_choices' => [$billingAssignment['choice']],
        ], JSON_UNESCAPED_UNICODE);
        exit;
    }
}

if ($rescheduleSourceEventId > 0) {
    $sourceStmt = $pdo->prepare(
        'SELECT id, coach_id, athlete_id, second_athlete_id, starts_at, location, billing_issue_number, billing_transfer_reason
         FROM coach_calendar_events
         WHERE id = ?
           AND coach_id = ?
         LIMIT 1'
    );
    $sourceStmt->execute([$rescheduleSourceEventId, $coachId]);
    $sourceEvent = $sourceStmt->fetch();
    if (!$sourceEvent) {
        echo json_encode(['success' => false, 'error' => 'Původní termín pro přesun nebyl nalezen.']);
        exit;
    }

    $lockStmt = $pdo->prepare(
        'SELECT id
         FROM coach_calendar_locks
         WHERE coach_id = ?
           AND starts_at < ?
           AND ends_at > ?
         LIMIT 1'
    );
    $lockStmt->execute([$coachId, (string)($event['ends_at'] ?? ''), (string)($event['starts_at'] ?? '')]);
    if ($lockStmt->fetch()) {
        echo json_encode(['success' => false, 'error' => 'Navržený čas je uzamčený.']);
        exit;
    }

    $overlapStmt = $pdo->prepare(
        'SELECT id
         FROM coach_calendar_events
         WHERE coach_id = ?
           AND starts_at < ?
           AND ends_at > ?
           AND id <> ?
           AND id <> ?
         LIMIT 1'
    );
    $overlapStmt->execute([
        $coachId,
        (string)($event['ends_at'] ?? ''),
        (string)($event['starts_at'] ?? ''),
        $eventId,
        $rescheduleSourceEventId,
    ]);
    if ($overlapStmt->fetch()) {
        echo json_encode(['success' => false, 'error' => 'Navržený čas už koliduje s jinou událostí.']);
        exit;
    }

    $updateSourceStmt = $pdo->prepare(
        'UPDATE coach_calendar_events
         SET athlete_id = ?,
             second_athlete_id = ?,
             requested_by_athlete_id = NULL,
             approval_status = "approved",
             coach_modified_at = NOW(),
             is_makeup_session = ?,
             is_free_session = ?,
             billing_month = ?,
             billing_issue_number = ?,
             billing_transfer_reason = ?,
             color_key = ?,
             custom_title = ?,
             location = ?,
             starts_at = ?,
             ends_at = ?
         WHERE id = ?
           AND coach_id = ?'
    );
    $pendingRequestsStmt = $pdo->prepare(
        'SELECT id
         FROM coach_calendar_events
         WHERE coach_id = ?
           AND approval_status = "pending"
           AND requested_by_athlete_id IS NOT NULL
           AND series_id = ?'
    );
    $pendingRequestsStmt->execute([$coachId, (string)($event['series_id'] ?? '')]);
    $pendingRequestIds = array_map('intval', $pendingRequestsStmt->fetchAll(PDO::FETCH_COLUMN));
    if (!in_array($eventId, $pendingRequestIds, true)) {
        $pendingRequestIds[] = $eventId;
    }
    $deleteRequestStmt = $pdo->prepare('DELETE FROM coach_calendar_events WHERE id = ? AND coach_id = ? LIMIT 1');

    try {
        $pdo->beginTransaction();

        $updateSourceStmt->execute([
            (int)($event['athlete_id'] ?? 0) > 0 ? (int)$event['athlete_id'] : null,
            (int)($event['second_athlete_id'] ?? 0) > 0 ? (int)$event['second_athlete_id'] : null,
            (int)($event['is_makeup_session'] ?? 0) === 1 ? 1 : 0,
            $isFreeSession ? 1 : 0,
            (string)($event['billing_month'] ?? null),
            max(1, (int)($sourceEvent['billing_issue_number'] ?? 1)),
            $sourceEvent['billing_transfer_reason'] ?? null,
            (string)($event['color_key'] ?? 'green') !== '' ? (string)$event['color_key'] : 'green',
            ($event['custom_title'] ?? null) !== '' ? (string)$event['custom_title'] : null,
            ($event['location'] ?? null) !== '' ? (string)$event['location'] : null,
            (string)($event['starts_at'] ?? ''),
            (string)($event['ends_at'] ?? ''),
            $rescheduleSourceEventId,
            $coachId,
        ]);

        foreach ($pendingRequestIds as $pendingRequestId) {
            $deleteRequestStmt->execute([$pendingRequestId, $coachId]);
        }

        $pdo->commit();
    } catch (Throwable $e) {
        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }
        echo json_encode(['success' => false, 'error' => $e->getMessage()]);
        exit;
    }

    pushCalendarNotify($pdo, 'coach_approved', $coachId, [
        (int)($event['athlete_id'] ?? 0), (int)($event['second_athlete_id'] ?? 0),
    ], $eventId, 'calendar-approval:' . $eventId, (string)$event['starts_at'], true, 0, (string)($event['location'] ?? ''));
    pushCalendarNotify($pdo, 'coach_cancelled', $coachId, array_diff([
        (int)($sourceEvent['athlete_id'] ?? 0), (int)($sourceEvent['second_athlete_id'] ?? 0),
    ], [
        (int)($event['athlete_id'] ?? 0), (int)($event['second_athlete_id'] ?? 0),
    ]), $eventId, 'calendar-removed:' . $eventId, (string)$sourceEvent['starts_at'], false, 0, (string)($sourceEvent['location'] ?? ''));

    $syncAthleteIds = array_values(array_unique(array_filter([
        (int)($sourceEvent['athlete_id'] ?? 0),
        (int)($sourceEvent['second_athlete_id'] ?? 0),
        (int)($event['athlete_id'] ?? 0),
        (int)($event['second_athlete_id'] ?? 0),
        (int)($event['requested_by_athlete_id'] ?? 0),
    ])));

    enqueueCoachGoogleCalendarSync($coachId, $rescheduleSourceEventId, 'upsert');
    enqueueCoachAppleCaldavSync($coachId, $rescheduleSourceEventId, 'upsert');
    foreach ($pendingRequestIds as $pendingRequestId) {
        enqueueCoachGoogleCalendarSync($coachId, $pendingRequestId, 'delete');
        enqueueCoachAppleCaldavSync($coachId, $pendingRequestId, 'delete');
    }
    foreach ($syncAthleteIds as $syncAthleteId) {
        enqueueAthleteAppleCaldavSync($syncAthleteId, $rescheduleSourceEventId, 'upsert');
        foreach ($pendingRequestIds as $pendingRequestId) {
            enqueueAthleteAppleCaldavSync($syncAthleteId, $pendingRequestId, 'delete');
        }
    }
    processInlineCalendarSyncQueues(2, 3, 3);

    $notifyParticipants = [];
    if ((int)($event['athlete_id'] ?? 0) > 0) {
        $notifyParticipants[] = [
            'id' => (int)$event['athlete_id'],
            'email' => trim((string)($event['athlete_email'] ?? '')),
            'name' => trim((string)($event['first_name'] ?? '') . ' ' . (string)($event['last_name'] ?? '')),
        ];
    }
    if ((int)($event['second_athlete_id'] ?? 0) > 0) {
        $notifyParticipants[] = [
            'id' => (int)$event['second_athlete_id'],
            'email' => trim((string)($event['second_athlete_email'] ?? '')),
            'name' => trim((string)($event['second_first_name'] ?? '') . ' ' . (string)($event['second_last_name'] ?? '')),
        ];
    }
    if (!empty($notifyParticipants)) {
        $timeStamp = strtotime((string)($event['starts_at'] ?? ''));
        $timeLabel = $timeStamp !== false ? date('d.m.Y H:i', $timeStamp) : 'zvolený termín';

        $subject = 'Žádost o změnu byla schválena';
        $body = 'Trenér schválil změnu termínu. Nový termín: ' . $timeLabel . '.';
        $location = trim((string)($event['location'] ?? ''));
        if ($location !== '') {
            $body .= ' Místo: ' . $location . '.';
        }

        foreach ($notifyParticipants as $notifyParticipant) {
            createAthleteNotification((int)$notifyParticipant['id'], $subject, $body);
            if ($notifyParticipant['email'] !== '') {
                sendAthleteCalendarNotificationEmail($notifyParticipant['email'], $notifyParticipant['name'] !== '' ? $notifyParticipant['name'] : 'sportovec', $subject, $body);
            }
        }
    }

    echo json_encode(['success' => true, 'id' => $rescheduleSourceEventId, 'approval_status' => 'approved']);
    exit;
}

try {
    $pdo->beginTransaction();
    $updateStmt = $pdo->prepare(
        'UPDATE coach_calendar_events
         SET approval_status = "approved", is_free_session = ?, billing_month = ?, billing_issue_number = ?, billing_transfer_reason = ?
         WHERE id = ? AND coach_id = ?'
    );
    $billingMonth = $billingAssignment !== null
        ? (string)$billingAssignment['billing_month']
        : (!empty($event['billing_month'])
            ? date('Y-m-01', strtotime((string)$event['billing_month']))
            : date('Y-m-01', strtotime((string)$event['starts_at'])));
    $issueNumber = $billingAssignment !== null
        ? (int)$billingAssignment['issue_number']
        : max(1, (int)($event['billing_issue_number'] ?? 1));
    $transferReason = $billingAssignment['billing_transfer_reason'] ?? $event['billing_transfer_reason'] ?? null;
    $updateStmt->execute([$isFreeSession ? 1 : 0, $billingMonth, $issueNumber, $transferReason, $eventId, $coachId]);

    if ($billingAssignment !== null) {
        foreach ($billingAssignment['refresh_athletes'] ?? [] as $refreshAthleteId) {
            paymentRefreshPendingIssue($pdo, $coachId, (int)$refreshAthleteId, $billingMonth, $issueNumber);
        }
        foreach ($billingAssignment['additional_athletes'] ?? [] as $additionalAthleteId) {
            paymentCreateAdditionalIssue($pdo, $coachId, (int)$additionalAthleteId, $billingMonth, $issueNumber, $billingAssignment['session_rates'][(int)$additionalAthleteId] ?? $billingAssignment['session_rate'] ?? null);
        }
    }

    if ($isFreeSession) {
        $freeRefreshAthleteIds = array_values(array_unique(array_filter([
            (int)($event['athlete_id'] ?? 0),
            (int)($event['second_athlete_id'] ?? 0),
        ])));
        foreach ($freeRefreshAthleteIds as $freeRefreshAthleteId) {
            try {
                paymentRefreshPendingIssue($pdo, $coachId, $freeRefreshAthleteId, $billingMonth, $issueNumber);
            } catch (Throwable $refreshError) {
                // Přepočet čekající výzvy není pro schválení kritický.
            }
        }
    }
    $pdo->commit();
} catch (Throwable $e) {
    if ($pdo->inTransaction()) {
        $pdo->rollBack();
    }
    echo json_encode(['success' => false, 'error' => 'Schválení se nepodařilo.'], JSON_UNESCAPED_UNICODE);
    exit;
}

pushCalendarNotify($pdo, 'coach_approved', $coachId, [
    (int)($event['athlete_id'] ?? 0), (int)($event['second_athlete_id'] ?? 0),
], $eventId, 'calendar-approval:' . $eventId, (string)$event['starts_at'], true, 0, (string)($event['location'] ?? ''));

enqueueCoachGoogleCalendarSync($coachId, $eventId, 'upsert');
enqueueCoachAppleCaldavSync($coachId, $eventId, 'upsert');
if ((int)($event['athlete_id'] ?? 0) > 0) {
    enqueueAthleteAppleCaldavSync((int)$event['athlete_id'], $eventId, 'upsert');
}
if ((int)($event['second_athlete_id'] ?? 0) > 0) {
    enqueueAthleteAppleCaldavSync((int)$event['second_athlete_id'], $eventId, 'upsert');
}
processInlineCalendarSyncQueues(2, 3, 3);

$notifyParticipants = [];
if ((int)($event['athlete_id'] ?? 0) > 0) {
    $notifyParticipants[] = [
        'id' => (int)$event['athlete_id'],
        'email' => trim((string)($event['athlete_email'] ?? '')),
        'name' => trim((string)($event['first_name'] ?? '') . ' ' . (string)($event['last_name'] ?? '')),
    ];
}
if ((int)($event['second_athlete_id'] ?? 0) > 0) {
    $notifyParticipants[] = [
        'id' => (int)$event['second_athlete_id'],
        'email' => trim((string)($event['second_athlete_email'] ?? '')),
        'name' => trim((string)($event['second_first_name'] ?? '') . ' ' . (string)($event['second_last_name'] ?? '')),
    ];
}
if (!empty($notifyParticipants)) {
    $isPairedEvent = count($notifyParticipants) > 1;
    $timeStamp = strtotime((string)($event['starts_at'] ?? ''));
    $timeLabel = $timeStamp !== false ? date('d.m.Y H:i', $timeStamp) : 'zvolený termín';

    $subject = $isPairedEvent ? 'Párový trénink byl schválen' : 'Trénink byl schválen';
    $body = 'Trenér schválil váš ' . ($isPairedEvent ? 'párový trénink' : 'termín') . ' ' . $timeLabel . '.';
    $location = trim((string)($event['location'] ?? ''));
    if ($location !== '') {
        $body .= ' Místo: ' . $location . '.';
    }

    foreach ($notifyParticipants as $notifyParticipant) {
        createAthleteNotification((int)$notifyParticipant['id'], $subject, $body);
        if ($notifyParticipant['email'] !== '') {
            sendAthleteCalendarNotificationEmail($notifyParticipant['email'], $notifyParticipant['name'] !== '' ? $notifyParticipant['name'] : 'sportovec', $subject, $body);
        }
    }
}

echo json_encode(['success' => true, 'id' => $eventId, 'approval_status' => 'approved']);
