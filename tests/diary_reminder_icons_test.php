<?php

require_once __DIR__ . '/../includes/diary_reminder_helpers.php';

function expectDiaryReminderIcon(bool $condition, string $message): void
{
    if (!$condition) {
        throw new RuntimeException($message);
    }
}

$defaultTypeIcons = [
    'capsules',
    'seedling',
    'user-doctor',
    'dumbbell',
    'user',
    'bell',
];
$resolvedIcons = array_map('diaryReminderIconClass', $defaultTypeIcons);

expectDiaryReminderIcon(
    count(array_unique($resolvedIcons)) === count($defaultTypeIcons),
    'Every default reminder type should resolve to a distinct pictogram.'
);
expectDiaryReminderIcon(
    diaryReminderIconClass('unknown') === 'fa-bell',
    'Unknown reminder icon keys should fall back to the generic bell.'
);

echo "Diary reminder icon checks passed.\n";
