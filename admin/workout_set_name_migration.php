<?php
require_once __DIR__ . '/includes/admin_auth.php';
require_once __DIR__ . '/header.php';
require_once __DIR__ . '/../includes/workout_set_name_migration.php';

requireAdminLogin();

$pdo = getDB();
$error = null;
$confirmationPhrase = 'MIGROVAT ' . DB_NAME;

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (!verifyCsrf((string)($_POST['csrf_token'] ?? ''))) {
        http_response_code(400);
        $error = 'Neplatný bezpečnostní token. Obnovte stránku a zkuste to znovu.';
    } elseif (($_POST['backup_confirmed'] ?? '') !== '1') {
        $error = 'Před spuštěním potvrďte, že máte zálohu databáze.';
    } elseif (!hash_equals($confirmationPhrase, trim((string)($_POST['confirmation'] ?? '')))) {
        $error = 'Zadaný potvrzovací text nesouhlasí.';
    } else {
        try {
            if (function_exists('set_time_limit')) {
                set_time_limit(0);
            }
            runWorkoutSetNameMigration($pdo);
            flash('success', 'Migrace proběhla úspěšně. Tréninky a tréninkové sady jsou připravené.');
            redirect(BASE_URL . '/admin/workout_set_name_migration.php');
        } catch (Throwable $e) {
            error_log('Workout set name migration failed: ' . $e->getMessage());
            $error = 'Migrace selhala: ' . $e->getMessage();
        }
    }
}

try {
    $missingItems = workoutSetNameMigrationMissingItems($pdo);
} catch (Throwable $e) {
    error_log('Workout set name migration status check failed: ' . $e->getMessage());
    $missingItems = null;
    if ($error === null) {
        $error = 'Stav databáze se nepodařilo ověřit: ' . $e->getMessage();
    }
}

renderAdminHeader('Příprava tréninkových sad a tréninků');
?>

<div class="container-fluid py-3">
    <h2 class="fw-bold mb-3"><i class="fas fa-database me-2 text-warning"></i>Příprava tréninkových sad a tréninků</h2>

    <?php if ($error !== null): ?>
        <div class="alert alert-danger"><?= h($error) ?></div>
    <?php endif; ?>

    <div class="alert alert-warning">
        <strong>Pozor:</strong> tato akce upraví databázové schéma a doplní vazby existujících tréninků.
        Spusťte ji pouze po vytvoření zálohy.
    </div>

    <div class="card border-0 shadow-sm mb-3">
        <div class="card-body">
            <div class="mb-2"><strong>Databáze:</strong> <?= h(DB_NAME) ?></div>
            <?php if ($missingItems === null): ?>
                <p class="mb-0">Nepodařilo se zjistit stav migrace.</p>
            <?php elseif (empty($missingItems)): ?>
                <p class="text-success mb-0"><i class="fas fa-circle-check me-1"></i>Požadované sloupce a index jsou přítomné.</p>
            <?php else: ?>
                <p class="mb-2">Je potřeba doplnit:</p>
                <ul class="mb-0">
                    <?php foreach ($missingItems as $item): ?>
                        <li><?= h($item) ?></li>
                    <?php endforeach; ?>
                </ul>
            <?php endif; ?>
        </div>
    </div>

    <form method="post" class="card border-0 shadow-sm">
        <div class="card-body">
            <?= csrfField() ?>
            <div class="form-check mb-3">
                <input class="form-check-input" type="checkbox" value="1" id="backup_confirmed" name="backup_confirmed" required>
                <label class="form-check-label" for="backup_confirmed">Mám vytvořenou zálohu této databáze.</label>
            </div>
            <label for="migration_confirmation" class="form-label">
                Pro potvrzení napište přesně: <code><?= h($confirmationPhrase) ?></code>
            </label>
            <input class="form-control mb-3" id="migration_confirmation" name="confirmation" autocomplete="off" required>
            <button type="submit" class="btn btn-warning fw-bold">
                <i class="fas fa-play me-1"></i>Spustit migraci
            </button>
        </div>
    </form>
</div>

<?php renderAdminFooter(); ?>
