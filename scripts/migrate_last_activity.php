<?php
// Migrace: sloupce last_activity_at u tabulek coaches a athletes
// (evidence posledni aktivity uzivatele nezavisle na last_login)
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

header('Content-Type: application/json; charset=utf-8');

try {
    $pdo = getDB();
    ensureSchemaUpgrades($pdo);

    echo json_encode([
        'success' => true,
        'message' => 'Last activity schema migrace probehla v poradku.',
    ]);
} catch (Throwable $e) {
    http_response_code(500);
    echo json_encode([
        'success' => false,
        'error' => $e->getMessage(),
    ]);
}
