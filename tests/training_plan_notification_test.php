<?php
declare(strict_types=1);

require_once __DIR__ . '/../includes/training_plan_schema.php';

$content = trainingPlanAthleteNotificationContent(
    [
        'id' => 42,
        'name' => 'Základní síla',
        'valid_from' => '2099-01-15',
        'valid_to' => '2099-03-15',
        'description' => '<p>Postupně zvyšujte zátěž.</p>',
        'nutrition_text' => '<div>Dostatečně pijte.</div>',
        'regeneration_text' => null,
        'warnings_text' => '<p>Dodržujte techniku.</p>',
        'final_text' => '',
        'supplements_notice' => null,
    ],
    ['Síla', 'Kondice'],
    [
        [
            'name' => 'Kreatin',
            'amount' => '5',
            'unit' => 'g',
            'time_of_day' => 'Ráno',
            'training_relation' => '',
            'duration' => '8 týdnů',
            'note' => 'Každý den',
        ],
    ],
    8,
    'Trenér Novák'
);

if ($content['subject'] !== 'Nový tréninkový plán: Základní síla') {
    throw new RuntimeException('The athlete notification subject must identify the new plan.');
}
foreach ([
    'Trenér Novák',
    '15. 1. 2099 – 15. 3. 2099',
    'Cíl plánu: Síla, Kondice.',
    'Rozsah: 8 týdnů.',
    'Postupně zvyšujte zátěž.',
    'Dostatečně pijte.',
    'Dodržujte techniku.',
    'Kreatin – 5 g (Ráno, 8 týdnů) – Každý den',
    '8. 1. 2099',
    'sekci Tréninkové plány',
] as $expectedText) {
    if (strpos($content['body'], $expectedText) === false) {
        throw new RuntimeException('The athlete notification must include: ' . $expectedText);
    }
}
if (strpos($content['body'], '<p>') !== false || strpos($content['body'], '<div>') !== false) {
    throw new RuntimeException('The athlete notification body must contain readable plain text.');
}

echo "Training plan notification checks passed.\n";
