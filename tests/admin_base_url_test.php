<?php
declare(strict_types=1);

define('BASE_URL', '');
require_once __DIR__ . '/../includes/admin_auth.php';

foreach ([
    '/scripts/migrate_dashboard_layout.php' => '',
    '/trainerapp/scripts/migrate_dashboard_layout.php' => '/trainerapp',
    '/trainerapp/admin/index.php' => '/trainerapp',
] as $script => $expected) {
    $_SERVER['SCRIPT_NAME'] = $script;
    if (adminBaseUrl() !== $expected) {
        throw new RuntimeException('Incorrect admin base URL for ' . $script);
    }
}

echo "Admin base URL checks passed.\n";
