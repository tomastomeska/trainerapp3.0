<?php
declare(strict_types=1);

require_once __DIR__ . '/../includes/training_plan_schema.php';

$weeks = trainingPlanPeriodWeekRanges('2026-12-01', '2026-12-31');
$expected = [
    ['start' => '2026-12-01', 'end' => '2026-12-06', 'week_start' => '2026-11-30', 'weekdays' => [2, 3, 4, 5, 6, 7]],
    ['start' => '2026-12-07', 'end' => '2026-12-13', 'week_start' => '2026-12-07', 'weekdays' => [1, 2, 3, 4, 5, 6, 7]],
    ['start' => '2026-12-14', 'end' => '2026-12-20', 'week_start' => '2026-12-14', 'weekdays' => [1, 2, 3, 4, 5, 6, 7]],
    ['start' => '2026-12-21', 'end' => '2026-12-27', 'week_start' => '2026-12-21', 'weekdays' => [1, 2, 3, 4, 5, 6, 7]],
    ['start' => '2026-12-28', 'end' => '2026-12-31', 'week_start' => '2026-12-28', 'weekdays' => [1, 2, 3, 4]],
];

if ($weeks !== $expected) {
    throw new RuntimeException('Calendar weeks must include only the dates within the plan period.');
}

$pdo = new PDO('sqlite::memory:');
$pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
$pdo->exec('CREATE TABLE training_plans (id INTEGER PRIMARY KEY, valid_from TEXT, valid_to TEXT, updated_at TEXT)');
$pdo->exec('CREATE TABLE training_plan_weeks (id INTEGER PRIMARY KEY AUTOINCREMENT, plan_id INTEGER, position INTEGER, week_start TEXT, is_complete INTEGER NOT NULL DEFAULT 0, note TEXT)');
$pdo->exec('CREATE TABLE training_plan_days (id INTEGER PRIMARY KEY AUTOINCREMENT, week_id INTEGER, weekday INTEGER, is_rest INTEGER DEFAULT 0, rest_note TEXT)');
$pdo->exec('CREATE TABLE training_plan_activity_types (id INTEGER PRIMARY KEY, name TEXT)');
$pdo->exec('CREATE TABLE training_plan_activities (id INTEGER PRIMARY KEY, day_id INTEGER, position INTEGER, name TEXT, activity_type_id INTEGER, description TEXT, duration TEXT, intensity TEXT, note TEXT)');
$pdo->exec('CREATE TABLE training_plan_exercises (id INTEGER PRIMARY KEY, activity_id INTEGER, position INTEGER, name TEXT, catalog_exercise_id TEXT, photo_path TEXT, description TEXT, sets TEXT, reps TEXT, weight TEXT, duration TEXT, distance TEXT, rest_pause TEXT, tempo TEXT, rpe TEXT, note TEXT)');
$pdo->exec("INSERT INTO training_plans (id, valid_from, valid_to) VALUES (1, '2026-12-01', '2026-12-31')");

if (trainingPlanGeneratePeriodWeeks($pdo, 1) !== 5) {
    throw new RuntimeException('The plan period must generate five calendar weeks.');
}
if (trainingPlanGeneratePeriodWeeks($pdo, 1) !== 0) {
    throw new RuntimeException('Saving the plan again must not duplicate generated weeks.');
}

$tree = trainingPlanFetchTree($pdo, 1);
if (count($tree) !== 5 || count($tree[0]['days']) !== 6 || count($tree[4]['days']) !== 4) {
    throw new RuntimeException('The first and last weeks must contain only days inside the period.');
}
$firstTuesday = array_values(array_filter($tree[0]['days'], static fn(array $day): bool => $day['weekday'] === 2))[0] ?? null;
$lastThursday = array_values(array_filter($tree[4]['days'], static fn(array $day): bool => $day['weekday'] === 4))[0] ?? null;
if (($firstTuesday['date'] ?? null) !== '2026-12-01' || ($lastThursday['date'] ?? null) !== '2026-12-31') {
    throw new RuntimeException('Day labels must use the exact start and end dates.');
}
if ($tree[0]['period_label'] !== '1.–6. 12. 2026') {
    throw new RuntimeException('The first week must display its partial calendar date range.');
}

$pdo->exec("UPDATE training_plans SET valid_from = '2026-12-03' WHERE id = 1");
$treeAfterDateChange = trainingPlanFetchTree($pdo, 1);
$oldTuesday = array_values(array_filter(
    $treeAfterDateChange[0]['days'],
    static fn(array $day): bool => $day['weekday'] === 2
))[0] ?? null;
if (($oldTuesday['in_period'] ?? true) !== false) {
    throw new RuntimeException('Existing days outside a changed period must be marked out of period.');
}

$pdo->exec('DELETE FROM training_plan_weeks WHERE position = 1');
$pdo->exec('UPDATE training_plan_weeks SET position = position - 1 WHERE position > 1');
$treeAfterDelete = trainingPlanFetchTree($pdo, 1);
if (($treeAfterDelete[0]['period_start'] ?? null) !== '2026-12-07') {
    throw new RuntimeException('Deleting a week must not shift dates on the remaining weeks.');
}

try {
    trainingPlanPeriodWeekRanges('2026-12-31', '2026-12-01');
    throw new RuntimeException('An inverted plan period must be rejected.');
} catch (InvalidArgumentException $e) {
}

echo "Training plan period checks passed.\n";
