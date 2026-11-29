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
    $catalog = exerciseDatabaseCatalogRead();
    if ((string)($_GET['include_app_exercises'] ?? '') === '1') {
        $exercisesStmt = $pdo->prepare(
            'SELECT id, name, photo, is_global, muscle_categories
             FROM exercises
             WHERE is_global = 1 OR coach_id = ?
             ORDER BY is_global DESC, name ASC'
        );
        $exercisesStmt->execute([$coachId]);
        foreach ($exercisesStmt->fetchAll(PDO::FETCH_ASSOC) as $exercise) {
            $muscles = json_decode((string)($exercise['muscle_categories'] ?? ''), true);
            $photo = trim((string)($exercise['photo'] ?? ''));
            if (!preg_match('/^[A-Za-z0-9_-]+\.(?:jpe?g|png|gif|webp)$/i', $photo)) {
                $photo = '';
            }

            $catalog[] = [
                'id' => 'app-exercise-' . (int)$exercise['id'],
                'name' => (string)$exercise['name'],
                'nameCs' => '',
                'primaryMuscles' => is_array($muscles) ? array_values(array_filter($muscles, 'is_string')) : [],
                'secondaryMuscles' => [],
                'equipment' => '',
                'level' => '',
                'instructions' => [],
                'instructionsCs' => [],
                'images' => [],
                'photo' => $photo,
                'sourceType' => 'app',
                'sourceCategory' => (int)$exercise['is_global'] === 1 ? 'global' : 'coach',
                'sourceLabel' => (int)$exercise['is_global'] === 1 ? 'Globální cvik' : 'Můj cvik',
            ];
        }
    }

    echo json_encode($catalog, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);
} catch (RuntimeException | JsonException $e) {
    error_log('Exercise database catalog response failed: ' . $e->getMessage());
    http_response_code(500);
    echo json_encode(['error' => 'Katalog cviků se nepodařilo načíst.'], JSON_UNESCAPED_UNICODE);
}
