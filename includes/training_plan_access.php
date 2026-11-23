<?php

function trainingPlanAccessEnsureSchema(PDO $pdo): void
{
    $pdo->exec(
        'CREATE TABLE IF NOT EXISTS training_plan_access (
            coach_id INT UNSIGNED NOT NULL PRIMARY KEY,
            enabled TINYINT(1) NOT NULL DEFAULT 0,
            updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci'
    );
}

function trainingPlanAccessIsEnabled(PDO $pdo, int $coachId): bool
{
    trainingPlanAccessEnsureSchema($pdo);
    $stmt = $pdo->prepare(
        'SELECT 1
         FROM training_plan_access
         WHERE coach_id = ? AND enabled = 1
         LIMIT 1'
    );
    $stmt->execute([$coachId]);

    return (bool)$stmt->fetchColumn();
}
