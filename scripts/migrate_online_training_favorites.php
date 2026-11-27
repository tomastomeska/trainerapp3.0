<?php
$isCli = php_sapi_name() === 'cli';
if ($isCli) {
    require_once __DIR__ . '/../config/database.php';
} else {
    require_once __DIR__ . '/../includes/admin_auth.php';
    if (!isAdminLoggedIn()) {
        http_response_code(403);
        $loginUrl = htmlspecialchars(BASE_URL . '/login_admin.php', ENT_QUOTES, 'UTF-8');
        exit('Pro spuštění migrace se nejprve <a href="' . $loginUrl . '">přihlaste jako administrátor</a>, poté tuto stránku znovu otevřete.');
    }
    if ($_SERVER['REQUEST_METHOD'] === 'GET') {
        header('Content-Type: text/html; charset=utf-8');
        echo '<!doctype html><html lang="cs"><meta charset="utf-8"><title>Oblíbené online tréninky</title><body>';
        echo '<h1>Oblíbené online tréninky</h1><p>Před spuštěním zálohujte databázi. Migrace přidá trenérům možnost označit online tréninky jako oblíbené.</p>';
        echo '<form method="post">' . csrfField() . '<button type="submit">Spustit migraci</button></form></body></html>';
        exit;
    }
    if ($_SERVER['REQUEST_METHOD'] !== 'POST' || !verifyCsrf((string)($_POST['csrf_token'] ?? ''))) {
        http_response_code(403);
        exit('Neplatný bezpečnostní token. Otevřete stránku migrace znovu.');
    }
}

header('Content-Type: text/plain; charset=utf-8');
try {
    $pdo = getDB();
    $favoriteColumn = $pdo->query("SHOW COLUMNS FROM online_trainings LIKE 'is_favorite'");
    if (!$favoriteColumn || !$favoriteColumn->fetch()) {
        $pdo->exec('ALTER TABLE online_trainings ADD COLUMN is_favorite TINYINT(1) NOT NULL DEFAULT 0 AFTER status');
    }

    $favoriteIndex = $pdo->query("SHOW INDEX FROM online_trainings WHERE Key_name = 'idx_online_training_favorites'");
    if (!$favoriteIndex || !$favoriteIndex->fetch()) {
        $pdo->exec('CREATE INDEX idx_online_training_favorites ON online_trainings (trainer_id, is_favorite, id)');
    }

    echo "OK: oblíbené online tréninky jsou připravené.\n";
} catch (Throwable $e) {
    http_response_code(500);
    error_log('Online training favorites migration: ' . $e->getMessage());
    echo 'Chyba migrace: ' . $e->getMessage() . "\n";
    exit(1);
}
