<?php

function snapshotWorkoutSetExercises(PDO $pdo, int $sessionId, int $setId): void
{
    $stmt = $pdo->prepare(
        'INSERT INTO training_session_exercises
            (session_id, exercise_id, exercise_order, exercise_name, sport_type, is_timed)
         SELECT ?, wse.exercise_id, wse.exercise_order,
                COALESCE(NULLIF(wse.exercise_name_snapshot, \'\'), e.name),
                COALESCE(e.sport_type, \'standard\'), COALESCE(e.is_timed, 0)
         FROM workout_set_exercises wse
         LEFT JOIN exercises e ON e.id = wse.exercise_id
         WHERE wse.workout_set_id = ?
           AND (wse.exercise_id IS NOT NULL OR NULLIF(wse.exercise_name_snapshot, \'\') IS NOT NULL)
         ORDER BY wse.exercise_order'
    );
    $stmt->execute([$sessionId, $setId]);
}
