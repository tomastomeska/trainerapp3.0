<?php
$isCli = php_sapi_name() === 'cli';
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

require_once __DIR__ . '/../includes/coach_contacts.php';
header('Content-Type: application/json; charset=utf-8');
try {
    coachContactsEnsureSchema(getDB());
    echo json_encode(['success' => true, 'message' => 'Kontakty trenérů byly připraveny.'], JSON_UNESCAPED_UNICODE);
} catch (Throwable $e) {
    http_response_code(500);
    error_log('Coach contacts migration failed: ' . $e->getMessage());
    echo json_encode(['success' => false, 'error' => 'Migrace kontaktů trenérů selhala.'], JSON_UNESCAPED_UNICODE);
}
