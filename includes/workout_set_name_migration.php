<?php

function workoutSetNameMigrationColumn(PDO $pdo, string $table, string $column): ?array
{
    $stmt = $pdo->prepare(
        'SELECT COLUMN_TYPE, IS_NULLABLE
         FROM information_schema.COLUMNS
         WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ? AND COLUMN_NAME = ?'
    );
    $stmt->execute([$table, $column]);
    $row = $stmt->fetch();
    return $row ?: null;
}

function workoutSetNameMigrationMakeNullable(PDO $pdo, string $table, string $column): void
{
    $definition = workoutSetNameMigrationColumn($pdo, $table, $column);
    if ($definition === null) {
        throw new RuntimeException("Chybí očekávaný sloupec {$table}.{$column}.");
    }
    if ($definition['IS_NULLABLE'] === 'YES') {
        return;
    }

    $type = (string)$definition['COLUMN_TYPE'];
    if (!preg_match('/^(tinyint|smallint|mediumint|int|bigint)(\(\d+\))?( unsigned)?$/i', $type)) {
        throw new RuntimeException("Neočekávaný datový typ {$table}.{$column}.");
    }

    $pdo->exec("ALTER TABLE `{$table}` MODIFY `{$column}` {$type} NULL");
}

function workoutSetNameMigrationMissingItems(PDO $pdo): array
{
    $requiredColumns = [
        ['workout_set_exercises', 'exercise_name_snapshot', 'Název cviku uložený v tréninkové sadě'],
        ['workout_set_exercises', 'exercise_id', 'Možnost uložit textovou položku v tréninkové sadě'],
        ['training_session_exercises', 'exercise_id', 'Možnost uložit textovou položku v tréninku'],
        ['session_series', 'exercise_id', 'Možnost uložit sérii textové položky'],
        ['session_series', 'training_session_exercise_id', 'Vazba série na položku tréninku'],
    ];
    $missing = [];

    foreach ($requiredColumns as [$table, $column, $label]) {
        $definition = workoutSetNameMigrationColumn($pdo, $table, $column);
        if ($definition === null || ($column === 'exercise_id' && $definition['IS_NULLABLE'] !== 'YES')) {
            $missing[] = $label;
        }
    }

    $onlineTable = $pdo->query("SHOW TABLES LIKE 'online_training_exercises'")->fetchColumn();
    if ($onlineTable) {
        $definition = workoutSetNameMigrationColumn($pdo, 'online_training_exercises', 'exercise_id');
        if ($definition === null || $definition['IS_NULLABLE'] !== 'YES') {
            $missing[] = 'Textové položky online tréninků';
        }
    }

    $seriesIndex = $pdo->query(
        "SELECT 1 FROM information_schema.STATISTICS
         WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'session_series'
           AND INDEX_NAME = 'idx_series_session_exercise_snapshot' LIMIT 1"
    )->fetchColumn();
    if (!$seriesIndex) {
        $missing[] = 'Index pro série tréninků';
    }

    return $missing;
}

function runWorkoutSetNameMigration(PDO $pdo): void
{
    $pdo->query('SELECT 1 FROM workout_set_exercises LIMIT 0');
    $pdo->query('SELECT 1 FROM training_session_exercises LIMIT 0');
    $pdo->query('SELECT 1 FROM session_series LIMIT 0');

    if (workoutSetNameMigrationColumn($pdo, 'workout_set_exercises', 'exercise_name_snapshot') === null) {
        $pdo->exec('ALTER TABLE workout_set_exercises ADD COLUMN exercise_name_snapshot VARCHAR(255) NULL AFTER exercise_id');
    }
    workoutSetNameMigrationMakeNullable($pdo, 'workout_set_exercises', 'exercise_id');
    workoutSetNameMigrationMakeNullable($pdo, 'training_session_exercises', 'exercise_id');
    workoutSetNameMigrationMakeNullable($pdo, 'session_series', 'exercise_id');

    if (workoutSetNameMigrationColumn($pdo, 'session_series', 'training_session_exercise_id') === null) {
        $pdo->exec('ALTER TABLE session_series ADD COLUMN training_session_exercise_id INT NULL AFTER exercise_id');
    }
    if (workoutSetNameMigrationColumn($pdo, 'session_series', 'training_session_exercise_id')['IS_NULLABLE'] !== 'YES') {
        throw new RuntimeException('Sloupec session_series.training_session_exercise_id musí být NULL.');
    }

    $seriesIndex = $pdo->query(
        "SELECT 1 FROM information_schema.STATISTICS
         WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'session_series'
           AND INDEX_NAME = 'idx_series_session_exercise_snapshot' LIMIT 1"
    )->fetchColumn();
    if (!$seriesIndex) {
        $pdo->exec('ALTER TABLE session_series ADD INDEX idx_series_session_exercise_snapshot (training_session_exercise_id, series_order)');
    }

    $pdo->exec(
        'INSERT INTO training_session_exercises
            (session_id, exercise_id, exercise_order, exercise_name, sport_type, is_timed)
         SELECT ts.id, wse.exercise_id, wse.exercise_order,
                COALESCE(NULLIF(wse.exercise_name_snapshot, \'\'), e.name),
                COALESCE(e.sport_type, \'standard\'), COALESCE(e.is_timed, 0)
         FROM training_sessions ts
         INNER JOIN workout_set_exercises wse ON wse.workout_set_id = ts.workout_set_id
         LEFT JOIN exercises e ON e.id = wse.exercise_id
         WHERE NOT EXISTS (
             SELECT 1 FROM training_session_exercises tse WHERE tse.session_id = ts.id
         )
           AND (wse.exercise_id IS NOT NULL OR NULLIF(wse.exercise_name_snapshot, \'\') IS NOT NULL)'
    );

    $pdo->exec(
        'UPDATE session_series ss
         INNER JOIN training_session_exercises tse
            ON tse.session_id = ss.session_id AND tse.exercise_id = ss.exercise_id
         SET ss.training_session_exercise_id = tse.id
         WHERE ss.training_session_exercise_id IS NULL'
    );

    $onlineTable = $pdo->query("SHOW TABLES LIKE 'online_training_exercises'")->fetchColumn();
    if ($onlineTable) {
        workoutSetNameMigrationMakeNullable($pdo, 'online_training_exercises', 'exercise_id');
    }
}
