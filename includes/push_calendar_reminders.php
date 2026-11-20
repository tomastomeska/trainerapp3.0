<?php

require_once __DIR__ . '/push_notifications.php';
require_once __DIR__ . '/push_reminder_templates.php';

function pushCalendarReminderWindow(DateTimeImmutable $now): array
{
    return [
        $now->modify('+55 minutes')->format('Y-m-d H:i:s'),
        $now->modify('+65 minutes')->format('Y-m-d H:i:s'),
    ];
}

function pushCalendarReminderText(string $text, string $fallback, int $limit = 240): string
{
    if (preg_match('//u', $text) !== 1) {
        $text = '';
    }
    $text = trim((string)preg_replace('/[\x00-\x1f\x7f]+/u', ' ', $text));
    if ($text === '') {
        $text = $fallback;
    }
    if (mb_strlen($text, 'UTF-8') > $limit) {
        $text = mb_substr($text, 0, $limit - 1, 'UTF-8') . '…';
    }
    return $text;
}

function pushCalendarReminderBodies(array $event, ?array $templates = null): array
{
    $start = DateTimeImmutable::createFromFormat('!Y-m-d H:i:s', (string)($event['starts_at'] ?? ''));
    if (!$start || $start->format('Y-m-d H:i:s') !== (string)$event['starts_at']) {
        throw new UnexpectedValueException('Calendar reminder event time is invalid.');
    }
    $time = $start->format('H:i');
    $templates = $templates ?? pushReminderTemplateDefaults();
    $location = pushCalendarReminderText((string)($event['location'] ?? ''), 'místo neuvedeno', 100);
    $hasAthlete = (int)($event['athlete_id'] ?? 0) > 0 || (int)($event['second_athlete_id'] ?? 0) > 0;
    $title = pushCalendarReminderText((string)($event['custom_title'] ?? ''), $hasAthlete ? 'trénink' : 'událost', 80);

    $names = [];
    foreach (['first_name', 'last_name', 'second_first_name', 'second_last_name'] as $field) {
        if (isset($event[$field]) && is_string($event[$field])) {
            $names[] = $event[$field];
        }
    }
    $athleteName = trim(pushCalendarReminderText(implode(' ', array_slice($names, 0, 2)), '', 80));
    $secondName = trim(pushCalendarReminderText(implode(' ', array_slice($names, 2, 2)), '', 80));
    $participants = $athleteName;
    if ($secondName !== '') {
        $participants = $participants !== '' ? $participants . ' a ' . $secondName : $secondName;
    }
    $participants = pushCalendarReminderText($participants, 'sportovcem', 100);

    $athleteBody = pushRenderReminderTemplate(
        $templates['calendar_athlete_body'],
        ['time' => $time, 'title' => $title, 'location' => $location],
        240,
        'Váš trénink dnes začíná v ' . $time . '.'
    );
    $coachBody = pushRenderReminderTemplate(
        $templates['calendar_coach_body'],
        [
            'time' => $time,
            'title' => $title,
            'participants_clause' => $hasAthlete ? ' s ' . $participants : '',
            'location' => $location,
        ],
        240,
        'V ' . $time . ' začíná ' . ($hasAthlete ? $title . ' s ' . $participants : 'událost') . '.'
    );
    return [
        'title' => pushRenderReminderTemplate(
            $templates['calendar_title'],
            ['title' => $title, 'time' => $time],
            100,
            'TrainerApp'
        ),
        'athlete' => $athleteBody,
        'coach' => $coachBody,
    ];
}

function pushQueueCalendarReminders(PDO $pdo, ?DateTimeImmutable $now = null): int
{
    try {
        if ($pdo->inTransaction()) {
            throw new LogicException('Calendar reminders require a separate committed queue operation.');
        }
        $now = $now ?? new DateTimeImmutable('now');
        [$windowStart, $windowEnd] = pushCalendarReminderWindow($now);
        $eventsStmt = $pdo->prepare(
            "SELECT e.id, e.coach_id, e.athlete_id, e.second_athlete_id,
                    e.custom_title, e.location, e.starts_at,
                    a.first_name, a.last_name,
                    a2.first_name AS second_first_name, a2.last_name AS second_last_name
             FROM coach_calendar_events e
             LEFT JOIN athletes a ON a.id = e.athlete_id
             LEFT JOIN athletes a2 ON a2.id = e.second_athlete_id
             WHERE e.approval_status = 'approved'
               AND e.starts_at >= ? AND e.starts_at <= ?
             ORDER BY e.starts_at ASC, e.id ASC"
        );
        $eventsStmt->execute([$windowStart, $windowEnd]);
        $events = $eventsStmt->fetchAll(PDO::FETCH_ASSOC);
        $queued = 0;
        $enqueueFailures = 0;
        $templates = $events ? pushLoadReminderTemplates($pdo) : pushReminderTemplateDefaults();

        foreach ($events as $event) {
            $eventId = (int)$event['id'];
            $coachId = (int)$event['coach_id'];
            $start = (string)$event['starts_at'];
            try {
                $eventKey = 'calendar-reminder:' . $eventId . ':' . $start;
                $compactStart = str_replace(['-', ':', ' '], '', $start);
                $startToken = substr($compactStart, 0, 8) . 'T' . substr($compactStart, 8);
                $bodies = pushCalendarReminderBodies($event, $templates);
                $date = substr($start, 0, 10);
                $targetBase = '?focus_date=' . $date . '&focus_event=' . $eventId . '&focus_start=' . $startToken;
            } catch (Throwable $e) {
                error_log('Calendar reminder event data is invalid: ' . get_class($e));
                continue;
            }

            try {
                $queued += pushEnqueueNotification(
                    $pdo, 'coach', $coachId, $bodies['title'], $bodies['coach'],
                    '/calendar.php?tab=week&focus_date=' . $date . '&focus_event=' . $eventId . '&focus_start=' . $startToken,
                    'calendar_reminder', 'calendar_reminders', $eventKey
                );
            } catch (Throwable $e) {
                $enqueueFailures++;
                error_log('Coach calendar reminder enqueue failed: ' . get_class($e));
            }

            foreach (array_unique(array_filter([
                (int)($event['athlete_id'] ?? 0),
                (int)($event['second_athlete_id'] ?? 0),
            ], static fn(int $id): bool => $id > 0)) as $athleteId) {
                try {
                    $owner = $pdo->prepare('SELECT 1 FROM athletes WHERE id = ? AND coach_id = ? LIMIT 1');
                    $owner->execute([$athleteId, $coachId]);
                    if ($owner->fetchColumn() === false) {
                        error_log('Calendar reminder athlete does not belong to the event coach.');
                        continue;
                    }
                    $queued += pushEnqueueNotification(
                        $pdo, 'athlete', $athleteId, $bodies['title'], $bodies['athlete'],
                        '/athlete_calendar.php' . $targetBase,
                        'calendar_reminder', 'calendar_reminders', $eventKey
                    );
                } catch (Throwable $e) {
                    $enqueueFailures++;
                    error_log('Athlete calendar reminder enqueue failed: ' . get_class($e));
                }
            }
        }
        if ($enqueueFailures > 0) {
            throw new RuntimeException('One or more calendar reminders could not be queued.');
        }
        return $queued;
    } catch (Throwable $e) {
        error_log('Calendar reminder scan failed: ' . get_class($e));
        throw $e;
    }
}
