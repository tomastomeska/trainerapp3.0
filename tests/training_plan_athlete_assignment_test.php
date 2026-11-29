<?php
declare(strict_types=1);

require_once __DIR__ . '/../includes/training_plan_schema.php';

$pdo = new PDO('sqlite::memory:');
$pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
$pdo->exec('CREATE TABLE athletes (id INTEGER PRIMARY KEY, first_name TEXT, last_name TEXT, email TEXT, phone_contact TEXT)');
$pdo->exec('CREATE TABLE athlete_weight_logs (id INTEGER PRIMARY KEY, athlete_id INTEGER, weight_kg REAL, measured_at TEXT)');
$pdo->exec(
    "INSERT INTO athletes VALUES
        (2, 'Tomáš', 'Tomeška', 'tomas@example.cz', '+420111222333'),
        (3, 'Eva', 'Nová', NULL, NULL)"
);
$pdo->exec("INSERT INTO athlete_weight_logs VALUES (1, 2, 78.5, '2026-11-20')");

$previousPlanData = [
    'athlete_first_name' => 'Původní',
    'athlete_last_name' => 'Sportovec',
    'athlete_email' => 'old@example.cz',
    'athlete_phone' => '+420000000000',
    'athlete_weight_kg' => 104.3,
];

$preserved = trainingPlanFillAthleteData($pdo, $previousPlanData, 2);
if ($preserved['athlete_first_name'] !== 'Původní' || $preserved['athlete_weight_kg'] !== 104.3) {
    throw new RuntimeException('Default athlete filling must preserve manually entered plan data.');
}

$replaced = trainingPlanFillAthleteData($pdo, $previousPlanData, 2, true);
if (
    $replaced['athlete_first_name'] !== 'Tomáš'
    || $replaced['athlete_last_name'] !== 'Tomeška'
    || $replaced['athlete_email'] !== 'tomas@example.cz'
    || $replaced['athlete_phone'] !== '+420111222333'
    || $replaced['athlete_weight_kg'] !== 78.5
) {
    throw new RuntimeException('Changing the assigned athlete must replace the previous athlete data.');
}

$missingProfile = trainingPlanFillAthleteData($pdo, $previousPlanData, 3, true);
if (
    $missingProfile['athlete_email'] !== null
    || $missingProfile['athlete_phone'] !== null
    || $missingProfile['athlete_weight_kg'] !== null
) {
    throw new RuntimeException('Missing fields on the new athlete profile must not retain old athlete data.');
}

echo "Training plan athlete assignment checks passed.\n";
