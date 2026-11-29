<?php
$isCli = (php_sapi_name() === 'cli');

if ($isCli) {
    require_once __DIR__ . '/../config/database.php';
} else {
    require_once __DIR__ . '/../includes/admin_auth.php';

    $secret = getCronSecret();
    $provided = (string)($_GET['secret'] ?? '');
    if (!hash_equals($secret, $provided)) {
        http_response_code(403);
        header('Content-Type: text/plain; charset=UTF-8');
        exit('Unauthorized - neplatny secret token.');
    }
}

require_once __DIR__ . '/../includes/training_plan_schema.php';
require_once __DIR__ . '/../includes/training_plan_access.php';

header('Content-Type: application/json; charset=utf-8');

try {
    $pdo = getDB();
    trainingPlanAccessEnsureSchema($pdo);
    trainingPlansEnsureSchema($pdo);

    echo json_encode([
        'success' => true,
        'message' => 'Training plans schema migrace probehla v poradku.',
    ]);
} catch (Throwable $e) {
    http_response_code(500);
    echo json_encode([
        'success' => false,
        'error' => $e->getMessage(),
    ]);
}
