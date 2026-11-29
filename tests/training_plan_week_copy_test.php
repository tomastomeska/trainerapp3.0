<?php
declare(strict_types=1);

require_once __DIR__ . '/../includes/training_plan_schema.php';

$pdo = new PDO('sqlite::memory:');
$pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
$pdo->exec('PRAGMA foreign_keys = ON');
$pdo->exec('CREATE TABLE training_plans (id INTEGER PRIMARY KEY, valid_from TEXT, valid_to TEXT, updated_at TEXT)');
$pdo->exec(
    'CREATE TABLE training_plan_weeks (
        id INTEGER PRIMARY KEY AUTOINCREMENT,
        plan_id INTEGER NOT NULL,
        position INTEGER NOT NULL,
        week_start TEXT,
        is_complete INTEGER NOT NULL DEFAULT 0,
        note TEXT,
        FOREIGN KEY (plan_id) REFERENCES training_plans(id) ON DELETE CASCADE
    )'
);
$pdo->exec(
    'CREATE TABLE training_plan_days (
        id INTEGER PRIMARY KEY AUTOINCREMENT,
        week_id INTEGER NOT NULL,
        weekday INTEGER NOT NULL,
        is_rest INTEGER NOT NULL DEFAULT 0,
        rest_note TEXT,
        FOREIGN KEY (week_id) REFERENCES training_plan_weeks(id) ON DELETE CASCADE
    )'
);
$pdo->exec('CREATE TABLE training_plan_activity_types (id INTEGER PRIMARY KEY, name TEXT)');
$pdo->exec(
    'CREATE TABLE training_plan_activities (
        id INTEGER PRIMARY KEY AUTOINCREMENT,
        day_id INTEGER NOT NULL,
        position INTEGER NOT NULL,
        name TEXT NOT NULL,
        activity_type_id INTEGER,
        description TEXT,
        duration TEXT,
        intensity TEXT,
        note TEXT,
        FOREIGN KEY (day_id) REFERENCES training_plan_days(id) ON DELETE CASCADE
    )'
);
$pdo->exec(
    'CREATE TABLE training_plan_exercises (
        id INTEGER PRIMARY KEY AUTOINCREMENT,
        activity_id INTEGER NOT NULL,
        position INTEGER NOT NULL,
        name TEXT NOT NULL,
        catalog_exercise_id TEXT,
        photo_path TEXT,
        description TEXT,
        sets TEXT,
        reps TEXT,
        weight TEXT,
        duration TEXT,
        distance TEXT,
        rest_pause TEXT,
        tempo TEXT,
        rpe TEXT,
        note TEXT,
        FOREIGN KEY (activity_id) REFERENCES training_plan_activities(id) ON DELETE CASCADE
    )'
);
$pdo->exec("INSERT INTO training_plans (id, valid_from, valid_to) VALUES (1, '2026-12-01', '2026-12-31')");

$sourceWeekId = trainingPlanCreateWeek($pdo, 1, [1, 2, 3, 4], '2026-12-28');
$pdo->prepare('UPDATE training_plan_weeks SET note = ? WHERE id = ?')->execute(['Zdrojová poznámka', $sourceWeekId]);
$sourceDayStmt = $pdo->prepare('SELECT id FROM training_plan_days WHERE week_id = ? AND weekday = ?');
$sourceDayStmt->execute([$sourceWeekId, 1]);
$sourceMondayId = (int)$sourceDayStmt->fetchColumn();
$pdo->prepare(
    'INSERT INTO training_plan_activities (day_id, position, name, description) VALUES (?, 1, ?, ?)'
)->execute([$sourceMondayId, 'Silový trénink', 'Zdrojový rozpis']);
$sourceActivityId = (int)$pdo->lastInsertId();
$pdo->prepare(
    'INSERT INTO training_plan_exercises (activity_id, position, name, sets, reps) VALUES (?, 1, ?, ?, ?)'
)->execute([$sourceActivityId, 'Dřep', '4', '8']);

$pdo->beginTransaction();
$appendResult = trainingPlanAppendCopiedWeek($pdo, $sourceWeekId, 1);
$pdo->commit();
$appendedWeekStmt = $pdo->prepare(
    'SELECT position, week_start, note, is_complete FROM training_plan_weeks WHERE id = ?'
);
$appendedWeekStmt->execute([$appendResult['week_id']]);
$appendedWeek = $appendedWeekStmt->fetch(PDO::FETCH_ASSOC);
$appendedWeekdayStmt = $pdo->prepare(
    'SELECT weekday FROM training_plan_days WHERE week_id = ? ORDER BY weekday'
);
$appendedWeekdayStmt->execute([$appendResult['week_id']]);
$appendedWeekdays = array_map('intval', $appendedWeekdayStmt->fetchAll(PDO::FETCH_COLUMN));
$storedValidTo = $pdo->query('SELECT valid_to FROM training_plans WHERE id = 1')->fetchColumn();
$sourceWeekdayStmt = $pdo->prepare(
    'SELECT weekday FROM training_plan_days WHERE week_id = ? ORDER BY weekday'
);
$sourceWeekdayStmt->execute([$sourceWeekId]);
$sourceWeekdaysAfterAppend = array_map('intval', $sourceWeekdayStmt->fetchAll(PDO::FETCH_COLUMN));
if ($appendResult['valid_to'] !== '2027-01-07'
    || $storedValidTo !== '2027-01-07'
    || (int)$appendedWeek['position'] !== 2
    || $appendedWeek['week_start'] !== '2027-01-04'
    || $appendedWeek['note'] !== 'Zdrojová poznámka'
    || (int)$appendedWeek['is_complete'] !== 0
    || $appendedWeekdays !== [1, 2, 3, 4, 5, 6, 7]
    || $sourceWeekdaysAfterAppend !== [1, 2, 3, 4, 5, 6, 7]) {
    throw new RuntimeException('Appending a copied week must extend the plan by seven days and copy its contents.');
}
$appendedActivityStmt = $pdo->prepare(
    'SELECT a.name, e.name AS exercise_name
     FROM training_plan_activities a
     JOIN training_plan_days d ON d.id = a.day_id
     JOIN training_plan_exercises e ON e.activity_id = a.id
     WHERE d.week_id = ?'
);
$appendedActivityStmt->execute([$appendResult['week_id']]);
$appendedContents = $appendedActivityStmt->fetch(PDO::FETCH_ASSOC);
if (($appendedContents['name'] ?? null) !== 'Silový trénink'
    || ($appendedContents['exercise_name'] ?? null) !== 'Dřep') {
    throw new RuntimeException('Appending a copied week must deep-copy activities and exercises.');
}

$targetWeekId = trainingPlanCreateWeek($pdo, 1, [2, 5], '2026-12-14');
$pdo->prepare('UPDATE training_plan_weeks SET is_complete = 1, note = ? WHERE id = ?')
    ->execute(['Původní poznámka', $targetWeekId]);
$targetDayStmt = $pdo->prepare('SELECT id FROM training_plan_days WHERE week_id = ? AND weekday = ?');
$targetDayStmt->execute([$targetWeekId, 5]);
$targetFridayId = (int)$targetDayStmt->fetchColumn();
$pdo->prepare(
    'INSERT INTO training_plan_activities (day_id, position, name) VALUES (?, 1, ?)'
)->execute([$targetFridayId, 'Aktivita k odstranění']);

$pdo->beginTransaction();
trainingPlanReplaceWeek($pdo, $sourceWeekId, $targetWeekId);
$pdo->commit();
$replacedWeekStmt = $pdo->prepare(
    'SELECT position, week_start, note, is_complete FROM training_plan_weeks WHERE id = ?'
);
$replacedWeekStmt->execute([$targetWeekId]);
$replacedWeek = $replacedWeekStmt->fetch(PDO::FETCH_ASSOC);
$replacedDaysStmt = $pdo->prepare(
    'SELECT weekday FROM training_plan_days WHERE week_id = ? ORDER BY weekday'
);
$replacedDaysStmt->execute([$targetWeekId]);
$replacedWeekdays = array_map('intval', $replacedDaysStmt->fetchAll(PDO::FETCH_COLUMN));
$replacedActivitiesStmt = $pdo->prepare(
    'SELECT a.name
     FROM training_plan_activities a
     JOIN training_plan_days d ON d.id = a.day_id
     WHERE d.week_id = ?'
);
$replacedActivitiesStmt->execute([$targetWeekId]);
$replacedActivities = $replacedActivitiesStmt->fetchAll(PDO::FETCH_COLUMN);
if ($replacedWeek['position'] !== 3
    || $replacedWeek['week_start'] !== '2026-12-14'
    || $replacedWeek['note'] !== 'Zdrojová poznámka'
    || (int)$replacedWeek['is_complete'] !== 0
    || $replacedWeekdays !== [1, 2, 3, 4, 5, 6, 7]
    || $replacedActivities !== ['Silový trénink']) {
    throw new RuntimeException('Replacing a week must preserve its date and replace its full schedule.');
}

echo "Training plan week copy checks passed.\n";
