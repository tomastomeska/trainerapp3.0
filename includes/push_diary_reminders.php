<?php

require_once __DIR__ . '/diary_reminder_helpers.php';
require_once __DIR__ . '/push_notifications.php';
require_once __DIR__ . '/push_reminder_templates.php';

function pushDiaryReminderWindow(DateTimeImmutable $now): array
{
    return [
        $now->modify('+55 minutes')->format('Y-m-d H:i:s'),
        $now->modify('+65 minutes')->format('Y-m-d H:i:s'),
    ];
}

function pushDiaryReminderText(string $text, string $fallback, int $limit = 220): string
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

function pushDiaryReminderBody(array $reminder, string $occurrenceAt, ?array $templates = null): string
{
    $time = DateTimeImmutable::createFromFormat('!Y-m-d H:i:s', $occurrenceAt);
    if (!$time || $time->format('Y-m-d H:i:s') !== $occurrenceAt) {
        throw new UnexpectedValueException('Diary reminder occurrence time is invalid.');
    }

    $templates = $templates ?? pushReminderTemplateDefaults();
    $title = pushDiaryReminderText((string)($reminder['title'] ?? ''), 'vaše připomínka', 160);
    $quantityText = '';
    if (!empty($reminder['quantity'])) {
        $quantity = pushDiaryReminderText((string)$reminder['quantity'], '', 40);
        if ($quantity !== '') {
            $quantityText = ' (' . $quantity . ')';
        }
    }
    $locationText = '';
    if (!empty($reminder['location'])) {
        $location = pushDiaryReminderText((string)$reminder['location'], '', 55);
        if ($location !== '') {
            $locationText = ' – ' . $location;
        }
    }
    return pushRenderReminderTemplate(
        $templates['diary_body'],
        [
            'time' => $time->format('H:i'),
            'title' => $title,
            'quantity' => $quantityText,
            'location' => $locationText,
        ],
        220,
        'Za hodinu máte naplánovanou připomínku.'
    );
}

function pushQueueDiaryReminder(PDO $pdo, array $reminder, string $occurrenceAt, ?array $templates = null): int
{
    $ownerType = (string)($reminder['owner_type'] ?? '');
    $ownerId = (int)($reminder['owner_id'] ?? 0);
    $reminderId = (int)($reminder['id'] ?? 0);
    $time = DateTimeImmutable::createFromFormat('!Y-m-d H:i:s', $occurrenceAt);
    if (!in_array($ownerType, ['coach', 'athlete'], true) || $ownerId < 1 || $reminderId < 1
        || !$time || $time->format('Y-m-d H:i:s') !== $occurrenceAt
    ) {
        throw new InvalidArgumentException('Invalid diary reminder event.');
    }

    $templates = $templates ?? pushReminderTemplateDefaults();
    $reminderTitle = pushDiaryReminderText((string)($reminder['title'] ?? ''), 'vaše připomínka', 160);
    $title = pushRenderReminderTemplate(
        $templates['diary_title'],
        ['title' => $reminderTitle, 'time' => $time->format('H:i')],
        100,
        'Připomínka z diáře'
    );
    $eventKey = 'diary-reminder:' . $reminderId . ':' . $occurrenceAt;
    $targetUrl = '/diary.php?focus_reminder=' . $reminderId
        . '&focus_at=' . $time->format('Ymd\THis');

    return pushEnqueueNotification(
        $pdo,
        $ownerType,
        $ownerId,
        $title,
        pushDiaryReminderBody($reminder, $occurrenceAt, $templates),
        $targetUrl,
        'diary_reminder',
        'diary_reminders',
        $eventKey
    );
}

function pushQueueDiaryReminders(PDO $pdo, ?DateTimeImmutable $now = null): int
{
    try {
        if ($pdo->inTransaction()) {
            throw new LogicException('Diary reminders require a separate committed queue operation.');
        }
        if (!diaryReminderSchemaReady($pdo)) {
            return 0;
        }

        $now = $now ?? new DateTimeImmutable('now');
        $templates = null;
        $loadTemplates = static function () use ($pdo, &$templates): array {
            if ($templates === null) {
                $templates = pushLoadReminderTemplates($pdo);
            }
            return $templates;
        };
        [$windowStart, $windowEnd] = pushDiaryReminderWindow($now);
        $queued = 0;
        $enqueueFailures = 0;

        $onceStmt = $pdo->prepare(
            "SELECT id, owner_type, owner_id, title, remind_at, quantity, location
             FROM diary_reminders
             WHERE repeat_daily = 0 AND repeat_days = 0
               AND completed_at IS NULL
               AND remind_at >= ? AND remind_at <= ?
             ORDER BY remind_at ASC, id ASC"
        );
        $onceStmt->execute([$windowStart, $windowEnd]);
        foreach ($onceStmt->fetchAll(PDO::FETCH_ASSOC) as $reminder) {
            try {
                $queued += pushQueueDiaryReminder($pdo, $reminder, (string)$reminder['remind_at'], $loadTemplates());
            } catch (Throwable $e) {
                $enqueueFailures++;
                error_log('Diary reminder enqueue failed: ' . get_class($e));
            }
        }

        $firstDate = new DateTimeImmutable(substr($windowStart, 0, 10), $now->getTimezone());
        $lastDate = new DateTimeImmutable(substr($windowEnd, 0, 10), $now->getTimezone());
        $repeatStmt = $pdo->prepare(
            "SELECT r.id, r.owner_type, r.owner_id, r.title, r.quantity, r.location,
                    TIMESTAMP(?, TIME(r.remind_at)) AS occurrence_at
             FROM diary_reminders r
             WHERE DATE(r.remind_at) <= ?
               AND TIMESTAMP(?, TIME(r.remind_at)) BETWEEN ? AND ?
               AND (
                    (r.repeat_daily = 1
                     AND (r.completed_at IS NULL OR DATE(r.completed_at) < ?))
                    OR (r.repeat_daily = 0 AND r.repeat_days > 0
                        AND (r.repeat_days & (1 << WEEKDAY(?))) > 0
                        AND (r.completed_at IS NULL OR DATE(r.completed_at) < ?))
               )
             ORDER BY occurrence_at ASC, r.id ASC"
        );
        for ($date = $firstDate; $date <= $lastDate; $date = $date->modify('+1 day')) {
            $candidateDate = $date->format('Y-m-d');
            $repeatStmt->execute([
                $candidateDate,
                $candidateDate,
                $candidateDate,
                $windowStart,
                $windowEnd,
                $candidateDate,
                $candidateDate,
                $candidateDate,
            ]);
            foreach ($repeatStmt->fetchAll(PDO::FETCH_ASSOC) as $reminder) {
                try {
                    $queued += pushQueueDiaryReminder($pdo, $reminder, (string)$reminder['occurrence_at'], $loadTemplates());
                } catch (Throwable $e) {
                    $enqueueFailures++;
                    error_log('Recurring diary reminder enqueue failed: ' . get_class($e));
                }
            }
        }

        if ($enqueueFailures > 0) {
            throw new RuntimeException('One or more diary reminders could not be queued.');
        }
        return $queued;
    } catch (Throwable $e) {
        error_log('Diary reminder scan failed: ' . get_class($e));
        throw $e;
    }
}
