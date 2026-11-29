<?php
declare(strict_types=1);

require_once __DIR__ . '/../includes/training_plan_schema.php';

$pdo = new PDO('sqlite::memory:');
$pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
$pdo->exec('PRAGMA foreign_keys = ON');
$pdo->exec('CREATE TABLE training_plan_weeks (id INTEGER PRIMARY KEY, plan_id INTEGER, position INTEGER)');
$pdo->exec(
    'CREATE TABLE training_plan_days (
        id INTEGER PRIMARY KEY, week_id INTEGER, weekday INTEGER, is_rest INTEGER DEFAULT 0, rest_note TEXT,
        FOREIGN KEY (week_id) REFERENCES training_plan_weeks(id) ON DELETE CASCADE
    )'
);
$pdo->exec(
    'CREATE TABLE training_plan_activities (
        id INTEGER PRIMARY KEY AUTOINCREMENT, day_id INTEGER, position INTEGER, name TEXT, activity_type_id INTEGER,
        description TEXT, duration TEXT, intensity TEXT, note TEXT,
        FOREIGN KEY (day_id) REFERENCES training_plan_days(id) ON DELETE CASCADE
    )'
);
$pdo->exec(
    'CREATE TABLE training_plan_exercises (
        id INTEGER PRIMARY KEY AUTOINCREMENT, activity_id INTEGER, position INTEGER, name TEXT,
        catalog_exercise_id TEXT, photo_path TEXT, description TEXT, sets TEXT, reps TEXT, weight TEXT,
        duration TEXT, distance TEXT, rest_pause TEXT, tempo TEXT, rpe TEXT, note TEXT,
        FOREIGN KEY (activity_id) REFERENCES training_plan_activities(id) ON DELETE CASCADE
    )'
);
$pdo->exec("INSERT INTO training_plan_weeks VALUES (1, 10, 1), (2, 10, 2), (3, 10, 3)");
$pdo->exec("INSERT INTO training_plan_days VALUES (101, 1, 2, 0, NULL), (201, 2, 2, 0, NULL), (301, 3, 2, 0, NULL)");
$pdo->exec(
    "INSERT INTO training_plan_activities (id, day_id, position, name, description)
     VALUES (1001, 101, 1, 'Silový trénink', 'Zdrojový den'),
            (2001, 201, 1, 'Původní trénink', 'Musí být nahrazen'),
            (3001, 301, 1, 'Starý trénink', 'Musí být nahrazen')"
);
$pdo->exec(
    "INSERT INTO training_plan_exercises (activity_id, position, name, sets, reps)
     VALUES (1001, 1, 'Dřep', '4', '8'),
            (2001, 1, 'Starý cvik', '2', '12'),
            (3001, 1, 'Jiný starý cvik', '3', '10')"
);

$copiedDays = trainingPlanRepeatDayInFutureWeeks($pdo, 101);
if ($copiedDays !== 2) {
    throw new RuntimeException('The source day must repeat to each later matching weekday.');
}

$targetActivities = $pdo->query(
    'SELECT d.id AS day_id, a.name AS activity_name, e.name AS exercise_name
     FROM training_plan_days d
     JOIN training_plan_activities a ON a.day_id = d.id
     JOIN training_plan_exercises e ON e.activity_id = a.id
     WHERE d.id IN (201, 301)
     ORDER BY d.id'
)->fetchAll(PDO::FETCH_ASSOC);
if (count($targetActivities) !== 2) {
    throw new RuntimeException('Each future day must contain one copied activity and exercise.');
}
foreach ($targetActivities as $target) {
    if ($target['activity_name'] !== 'Silový trénink' || $target['exercise_name'] !== 'Dřep') {
        throw new RuntimeException('Repeating a day must replace existing content with the source activities and exercises.');
    }
}

if (trainingPlanRepeatDayInFutureWeeks($pdo, 301) !== 0) {
    throw new RuntimeException('The final week must not report future repetition targets.');
}

echo "Training plan repeat-day checks passed.\n";
