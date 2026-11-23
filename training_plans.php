<?php
require_once __DIR__ . '/includes/auth.php';
require_once __DIR__ . '/includes/functions.php';
require_once __DIR__ . '/includes/training_plan_access.php';
require_once __DIR__ . '/includes/header.php';

requireLogin();

$coachId = (int)getCurrentCoachId();
$pdo     = getDB();
$error   = null;

if (!trainingPlanAccessIsEnabled($pdo, $coachId)) {
    flash('warning', 'Tréninkové plány zatím nemáte zpřístupněné.');
    redirect(BASE_URL . '/dashboard.php');
}

// Základní tabulka tréninkových plánů.
// Detailní struktura plánu (týdny, dny, cviky, tabulky) bude doplněna později.
$pdo->exec(
    "CREATE TABLE IF NOT EXISTS `training_plans` (
        `id`          INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
        `coach_id`    INT NOT NULL,
        `name`        VARCHAR(190) NOT NULL,
        `description` TEXT NULL,
        `created_at`  DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
        `updated_at`  DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
        KEY `idx_training_plans_coach` (`coach_id`, `created_at`)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci"
);

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $action = trim((string)($_POST['action'] ?? ''));
    if (!verifyCsrf($_POST['csrf_token'] ?? '')) {
        $error = 'Neplatný bezpečnostní token.';
    } elseif ($action === 'create') {
        $name        = trim((string)($_POST['name'] ?? ''));
        $description = trim((string)($_POST['description'] ?? ''));
        if ($name === '') {
            $error = 'Zadejte název tréninkového plánu.';
        } elseif (mb_strlen($name) > 190) {
            $error = 'Název tréninkového plánu je příliš dlouhý (max. 190 znaků).';
        } else {
            $stmt = $pdo->prepare(
                'INSERT INTO training_plans (coach_id, name, description) VALUES (?, ?, ?)'
            );
            $stmt->execute([$coachId, $name, $description !== '' ? $description : null]);
            flash('success', 'Tréninkový plán byl vytvořen.');
            redirect(BASE_URL . '/training_plans.php');
        }
    } elseif ($action === 'delete') {
        $planId = intParam($_POST, 'plan_id');
        $stmt   = $pdo->prepare('DELETE FROM training_plans WHERE id = ? AND coach_id = ?');
        $stmt->execute([$planId, $coachId]);
        if ($stmt->rowCount() > 0) {
            flash('success', 'Tréninkový plán byl smazán.');
        }
        redirect(BASE_URL . '/training_plans.php');
    }
}

$plansStmt = $pdo->prepare(
    'SELECT id, name, description, created_at
     FROM training_plans
     WHERE coach_id = ?
     ORDER BY created_at DESC, id DESC'
);
$plansStmt->execute([$coachId]);
$plans = $plansStmt->fetchAll();

renderHeader('Tréninkové plány', false, true);
?>

<div class="d-flex justify-content-between align-items-center mb-4">
    <h2 class="mb-0"><i class="fas fa-clipboard-list me-2 text-warning"></i>Tréninkové plány</h2>
    <button class="btn btn-warning btn-sm fw-bold" data-bs-toggle="modal" data-bs-target="#addPlanModal">
        <i class="fas fa-plus me-1"></i>Nový plán
    </button>
</div>

<?php if ($error): ?>
    <div class="alert alert-danger"><?= h($error) ?></div>
<?php endif; ?>

<?php if (empty($plans)): ?>
    <div class="card border-0 shadow-sm">
        <div class="card-body text-center py-5">
            <div class="display-3 text-muted mb-3">📝</div>
            <h4 class="text-muted">Zatím žádné tréninkové plány</h4>
            <p class="text-muted">Vytvořte svůj první tréninkový plán a začněte plánovat tréninky.</p>
            <button class="btn btn-warning fw-bold" data-bs-toggle="modal" data-bs-target="#addPlanModal">
                <i class="fas fa-plus me-1"></i>Vytvořit první plán
            </button>
        </div>
    </div>
<?php else: ?>
    <div class="row g-3">
        <?php foreach ($plans as $plan): ?>
            <div class="col-md-6 col-xl-4">
                <div class="card border-0 shadow-sm h-100">
                    <div class="card-header d-flex justify-content-between align-items-center bg-dark text-white">
                        <span class="fw-bold">
                            <i class="fas fa-clipboard-list me-2 text-warning"></i><?= h($plan['name']) ?>
                        </span>
                    </div>
                    <div class="card-body">
                        <?php if (trim((string)($plan['description'] ?? '')) !== ''): ?>
                            <p class="mb-2" style="white-space:pre-wrap"><?= h($plan['description']) ?></p>
                        <?php else: ?>
                            <p class="text-muted small mb-2">Bez popisu.</p>
                        <?php endif; ?>
                        <small class="text-muted">
                            <i class="fas fa-clock me-1"></i>Vytvořeno <?= h(date('j. n. Y H:i', strtotime($plan['created_at']))) ?>
                        </small>
                    </div>
                    <div class="card-footer bg-transparent d-flex gap-2">
                        <button class="btn btn-outline-secondary btn-sm flex-fill" disabled
                                title="Úprava obsahu plánu bude dostupná již brzy">
                            <i class="fas fa-edit me-1"></i>Upravit
                        </button>
                        <form method="post" class="d-inline"
                              onsubmit="return confirm('Opravdu smazat tréninkový plán <?= h(addslashes($plan['name'])) ?>?');">
                            <?= csrfField() ?>
                            <input type="hidden" name="action" value="delete">
                            <input type="hidden" name="plan_id" value="<?= (int)$plan['id'] ?>">
                            <button type="submit" class="btn btn-outline-danger btn-sm">
                                <i class="fas fa-trash"></i>
                            </button>
                        </form>
                    </div>
                </div>
            </div>
        <?php endforeach; ?>
    </div>
<?php endif; ?>

<!-- Modal: nový tréninkový plán -->
<div class="modal fade" id="addPlanModal" tabindex="-1" aria-labelledby="addPlanModalLabel" aria-hidden="true">
    <div class="modal-dialog modal-dialog-centered">
        <div class="modal-content border-0 shadow-lg">
            <form method="post">
                <?= csrfField() ?>
                <input type="hidden" name="action" value="create">
                <div class="modal-header bg-dark text-white">
                    <h5 class="modal-title fw-bold" id="addPlanModalLabel">
                        <i class="fas fa-clipboard-list me-2 text-warning"></i>Nový tréninkový plán
                    </h5>
                    <button type="button" class="btn-close btn-close-white" data-bs-dismiss="modal" aria-label="Zavřít"></button>
                </div>
                <div class="modal-body">
                    <div class="mb-3">
                        <label for="planName" class="form-label fw-bold">Název plánu *</label>
                        <input type="text" class="form-control" id="planName" name="name"
                               maxlength="190" required placeholder="Např. Příprava na HYROX – 12 týdnů">
                    </div>
                    <div class="mb-0">
                        <label for="planDescription" class="form-label fw-bold">Popis</label>
                        <textarea class="form-control" id="planDescription" name="description" rows="3"
                                  placeholder="Volitelný popis plánu…"></textarea>
                    </div>
                </div>
                <div class="modal-footer">
                    <button type="button" class="btn btn-outline-secondary" data-bs-dismiss="modal">Zrušit</button>
                    <button type="submit" class="btn btn-warning fw-bold">
                        <i class="fas fa-plus me-1"></i>Vytvořit plán
                    </button>
                </div>
            </form>
        </div>
    </div>
</div>

<?php renderFooter(); ?>
