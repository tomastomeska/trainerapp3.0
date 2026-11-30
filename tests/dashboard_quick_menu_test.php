<?php
declare(strict_types=1);

require_once __DIR__ . '/../includes/dashboard_quick_menu.php';

function expectQuickMenu(bool $condition, string $message): void
{
    if (!$condition) {
        throw new RuntimeException($message);
    }
}

$legacyCoachItems = ['athletes', 'messages', 'calendar'];
$upgradedCoachItems = dashboardQuickMenuUpgradeSelection('coach', $legacyCoachItems, 1);
expectQuickMenu(
    in_array('training_plans', $upgradedCoachItems['items'], true),
    'Existing coach quick menus must gain the training plans shortcut once.'
);

$removedCoachItems = dashboardQuickMenuUpgradeSelection('coach', $legacyCoachItems, 2);
expectQuickMenu(
    !in_array('training_plans', $removedCoachItems['items'], true),
    'Coaches must be able to remove the shortcut after the one-time upgrade.'
);

$upgradedAthleteItems = dashboardQuickMenuUpgradeSelection('athlete', ['messages'], 2);
expectQuickMenu(
    in_array('training_plans', $upgradedAthleteItems['items'], true),
    'Existing athlete quick menus must gain the training plans shortcut once.'
);

$removedAthleteItems = dashboardQuickMenuUpgradeSelection('athlete', ['messages'], 3);
expectQuickMenu(
    !in_array('training_plans', $removedAthleteItems['items'], true),
    'Athletes must be able to remove the shortcut after the one-time upgrade.'
);

echo "Dashboard quick menu migration checks passed.\n";
