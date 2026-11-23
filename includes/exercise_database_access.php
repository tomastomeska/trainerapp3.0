<?php

function exerciseDatabaseAccessEnsureSchema(PDO $pdo): void
{
    $pdo->exec(
        'CREATE TABLE IF NOT EXISTS exercise_database_access (
            coach_id INT UNSIGNED NOT NULL PRIMARY KEY,
            enabled TINYINT(1) NOT NULL DEFAULT 0,
            access_until DATE NULL DEFAULT NULL,
            updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci'
    );
}

function exerciseDatabaseAccessIsEnabled(PDO $pdo, int $coachId): bool
{
    exerciseDatabaseAccessEnsureSchema($pdo);
    $stmt = $pdo->prepare(
        'SELECT 1
         FROM exercise_database_access
         WHERE coach_id = ?
           AND enabled = 1
           AND (access_until IS NULL OR access_until >= CURDATE())
         LIMIT 1'
    );
    $stmt->execute([$coachId]);

    return (bool)$stmt->fetchColumn();
}
