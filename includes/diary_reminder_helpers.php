<?php

function diaryReminderIconOptions(): array
{
    return [
        'capsules' => ['label' => 'Léky', 'class' => 'fa-capsules'],
        'seedling' => ['label' => 'Doplňky / příroda', 'class' => 'fa-seedling'],
        'user-doctor' => ['label' => 'Lékař', 'class' => 'fa-stethoscope'],
        'dumbbell' => ['label' => 'Trénink', 'class' => 'fa-dumbbell'],
        'user' => ['label' => 'Osobní', 'class' => 'fa-user'],
        'bell' => ['label' => 'Ostatní', 'class' => 'fa-bell'],
        'heart-pulse' => ['label' => 'Zdraví', 'class' => 'fa-heart-pulse'],
        'calendar-check' => ['label' => 'Kalendář', 'class' => 'fa-calendar-check'],
        'location-dot' => ['label' => 'Místo', 'class' => 'fa-location-dot'],
        'glass-water' => ['label' => 'Pitný režim', 'class' => 'fa-glass-water'],
    ];
}

function diaryReminderIconClass(string $iconKey): string
{
    $icons = diaryReminderIconOptions();
    return $icons[$iconKey]['class'] ?? $icons['bell']['class'];
}

function diaryReminderSchemaReady(PDO $pdo): bool
{
    $stmt = $pdo->query(
        "SELECT COUNT(*) FROM information_schema.tables
         WHERE table_schema = DATABASE()
           AND table_name IN ('diary_reminder_types', 'diary_reminders')"
    );
    if ((int)$stmt->fetchColumn() !== 2) {
        return false;
    }

    $stmt = $pdo->query(
        "SELECT COUNT(*) FROM information_schema.columns
         WHERE table_schema = DATABASE()
           AND table_name = 'diary_reminders'
           AND column_name IN ('repeat_daily', 'repeat_days')"
    );
    return (int)$stmt->fetchColumn() === 2;
}

function diaryUpcomingReminderWhereSql(): string
{
    return "(
        (r.repeat_daily = 0 AND r.repeat_days = 0
            AND r.completed_at IS NULL AND r.remind_at >= NOW())
        OR ((r.repeat_daily = 1 OR r.repeat_days > 0)
            AND next_occurrence.occurrence_at IS NOT NULL)
    )";
}

function diaryUpcomingReminderJoinSql(): string
{
    return "LEFT JOIN (
        SELECT occurrences.reminder_id, MIN(occurrences.occurrence_at) AS occurrence_at
        FROM (
            SELECT r2.id AS reminder_id, r2.repeat_daily, r2.repeat_days, r2.completed_at,
                   DATE_ADD(GREATEST(DATE(r2.remind_at), CURDATE()), INTERVAL day_offsets.day_offset DAY) AS occurrence_date,
                   TIMESTAMP(
                       DATE_ADD(GREATEST(DATE(r2.remind_at), CURDATE()), INTERVAL day_offsets.day_offset DAY),
                       TIME(r2.remind_at)
                   ) AS occurrence_at
            FROM diary_reminders r2
            CROSS JOIN (
                SELECT 0 AS day_offset UNION ALL SELECT 1 UNION ALL SELECT 2 UNION ALL SELECT 3
                UNION ALL SELECT 4 UNION ALL SELECT 5 UNION ALL SELECT 6 UNION ALL SELECT 7
            ) AS day_offsets
            WHERE r2.owner_type = ? AND r2.owner_id = ?
              AND (r2.repeat_daily = 1 OR r2.repeat_days > 0)
        ) AS occurrences
        WHERE occurrences.occurrence_at >= NOW()
          AND (occurrences.completed_at IS NULL
               OR DATE(occurrences.completed_at) < occurrences.occurrence_date)
          AND (occurrences.repeat_daily = 1
               OR (occurrences.repeat_days & (1 << WEEKDAY(occurrences.occurrence_date))) > 0)
        GROUP BY occurrences.reminder_id
    ) AS next_occurrence ON next_occurrence.reminder_id = r.id";
}

function diaryCountUpcomingReminders(PDO $pdo, string $ownerType, int $ownerId): int
{
    if (!in_array($ownerType, ['athlete', 'coach'], true) || $ownerId < 1) {
        throw new InvalidArgumentException('Invalid diary reminder owner.');
    }
    if (!diaryReminderSchemaReady($pdo)) {
        return 0;
    }

    $stmt = $pdo->prepare(
        'SELECT COUNT(*) FROM diary_reminders r
         WHERE r.owner_type = ? AND r.owner_id = ?
           AND (
                (r.repeat_daily = 0 AND r.repeat_days = 0
                    AND r.completed_at IS NULL AND r.remind_at >= NOW())
                OR r.repeat_daily = 1 OR r.repeat_days > 0
           )'
    );
    $stmt->execute([$ownerType, $ownerId]);
    return (int)$stmt->fetchColumn();
}
