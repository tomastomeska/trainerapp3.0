<?php
$isCli = PHP_SAPI === 'cli';
if ($isCli) {
    require_once __DIR__ . '/../config/database.php';
} else {
    require_once __DIR__ . '/../includes/admin_auth.php';
    if (!hash_equals(getCronSecret(), (string)($_GET['secret'] ?? ''))) {
        http_response_code(403);
        header('Content-Type: text/plain; charset=UTF-8');
        exit('Unauthorized - neplatny secret token.');
    }
}

header('Content-Type: application/json; charset=utf-8');

try {
    $pdo = getDB();
    $categories = "'messages','calendar','online_training','athlete','payments',"
        . "'surveys','info_channel','gallery','calendar_reminders','diary_reminders','training_plans'";
    $pdo->exec(
        "ALTER TABLE push_notification_settings
         MODIFY category ENUM($categories)
         CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci NOT NULL"
    );
    $pdo->exec(
        "ALTER TABLE push_delivery_queue
         MODIFY category ENUM($categories)
         CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci NOT NULL"
    );

    echo json_encode([
        'success' => true,
        'message' => 'Kategorie push oznámení pro tréninkové plány byla přidána.',
    ], JSON_UNESCAPED_UNICODE);
} catch (Throwable $e) {
    error_log('Training plan push category migration failed: ' . $e->getMessage());
    http_response_code(500);
    echo json_encode([
        'success' => false,
        'error' => 'Migraci kategorie oznámení se nepodařilo dokončit.',
    ], JSON_UNESCAPED_UNICODE);
}
