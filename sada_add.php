<?php
require_once __DIR__ . '/includes/auth.php';
require_once __DIR__ . '/includes/functions.php';
require_once __DIR__ . '/includes/workout_set_exercise_selection.php';

requireLogin();

if ($_SERVER['REQUEST_METHOD'] !== 'POST' || !verifyCsrf($_POST['csrf_token'] ?? '')) {
    flash('danger', 'Neplatný požadavek.');
    redirect(BASE_URL . '/sady.php?tab=mine');
}

$coachId = getCurrentCoachId();
$pdo = getDB();
$name = trim((string)($_POST['name'] ?? ''));
if ($name === '') {
    flash('danger', 'Zadejte název tréninkové sady.');
    redirect(BASE_URL . '/sady.php?tab=mine');
}

$items = [];
try {
    $items = workoutSetExerciseRowsFromInput(
        $pdo,
        $coachId,
        is_array($_POST['exercises'] ?? null) ? $_POST['exercises'] : [],
        is_array($_POST['catalog_exercise_ids'] ?? null) ? $_POST['catalog_exercise_ids'] : []
    );
} catch (InvalidArgumentException $e) {
    flash('danger', $e->getMessage());
    redirect(BASE_URL . '/sady.php?tab=mine');
}

$pdo->beginTransaction();
try {
    $pdo->prepare('INSERT INTO workout_sets (coach_id, name) VALUES (?, ?)')->execute([$coachId, $name]);
    $setId = (int)$pdo->lastInsertId();
    $insert = $pdo->prepare(
        'INSERT INTO workout_set_exercises (workout_set_id, exercise_id, exercise_name_snapshot, exercise_order)
         VALUES (?, ?, ?, ?)'
    );
    foreach ($items as $order => $item) {
        $insert->execute([$setId, $item['exercise_id'], $item['exercise_name_snapshot'], $order + 1]);
    }
    $pdo->commit();
    flash('success', "Tréninková sada \"$name\" byla vytvořena.");
} catch (Throwable $e) {
    if ($pdo->inTransaction()) {
        $pdo->rollBack();
    }
    error_log('Creating workout set failed: ' . $e->getMessage());
    flash('danger', 'Chyba při vytváření tréninkové sady.');
}

redirect(BASE_URL . '/sady.php?tab=mine');
