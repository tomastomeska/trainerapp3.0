<?php
require_once __DIR__ . '/includes/auth.php';
require_once __DIR__ . '/includes/functions.php';
require_once __DIR__ . '/includes/exercise_database_access.php';
require_once __DIR__ . '/includes/exercise_database_catalog.php';

requireLogin();

$pdo = getDB();
$coachId = (int)getCurrentCoachId();
if (!exerciseDatabaseAccessIsEnabled($pdo, $coachId)) {
    http_response_code(403);
    exit;
}

header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-cache, must-revalidate');

try {
    echo json_encode(exerciseDatabaseCatalogRead(), JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);
} catch (RuntimeException | JsonException $e) {
    error_log('Exercise database catalog response failed: ' . $e->getMessage());
    http_response_code(500);
    echo json_encode(['error' => 'Katalog cviků se nepodařilo načíst.'], JSON_UNESCAPED_UNICODE);
}
