<?php
require_once __DIR__ . '/../config/database.php';
require_once __DIR__ . '/../includes/workout_set_name_migration.php';

if (PHP_SAPI !== 'cli') {
    http_response_code(403);
    exit('Tato migrace se spouští pouze z příkazové řádky.');
}

if (getenv('TRAINERAPP_ALLOW_SET_NAME_MIGRATION') !== '1') {
    fwrite(STDERR, "Nastavte TRAINERAPP_ALLOW_SET_NAME_MIGRATION=1 až po ověření cílové databáze.\n");
    exit(1);
}

try {
    $pdo = getDB();
    runWorkoutSetNameMigration($pdo);
    fwrite(STDOUT, "Migrace názvových položek tréninkových sad a tréninků proběhla úspěšně.\n");
} catch (Throwable $e) {
    fwrite(STDERR, 'Migrace selhala: ' . $e->getMessage() . "\n");
    exit(1);
}
