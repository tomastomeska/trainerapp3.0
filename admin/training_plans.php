<?php
require_once __DIR__ . '/../config/database.php';
require_once __DIR__ . '/../includes/admin_auth.php';
require_once __DIR__ . '/../includes/functions.php';
require_once __DIR__ . '/../includes/training_plan_access.php';
require_once __DIR__ . '/header.php';

requireAdminLogin();

$pdo = getDB();
trainingPlanAccessEnsureSchema($pdo);

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (!verifyCsrf($_POST['csrf_token'] ?? '')) {
        flash('danger', 'Neplatný bezpečnostní token.');
        redirect(BASE_URL . '/admin/training_plans.php');
    }

    $action = (string)($_POST['action'] ?? '');
    $coachId = intParam($_POST, 'coach_id');
    $enabledValue = (string)($_POST['enabled'] ?? '');
    if ($action !== 'set_access' || $coachId <= 0 || !in_array($enabledValue, ['0', '1'], true)) {
        flash('danger', 'Neplatné nastavení přístupu k tréninkovým plánům.');
        redirect(BASE_URL . '/admin/training_plans.php');
    }

    $coachStmt = $pdo->prepare('SELECT id FROM coaches WHERE id = ? LIMIT 1');
    $coachStmt->execute([$coachId]);
    if (!$coachStmt->fetchColumn()) {
        flash('danger', 'Trenér nebyl nalezen.');
        redirect(BASE_URL . '/admin/training_plans.php');
    }

    $enabled = (int)$enabledValue;
    $pdo->prepare(
        'INSERT INTO training_plan_access (coach_id, enabled)
         VALUES (?, ?)
         ON DUPLICATE KEY UPDATE enabled = VALUES(enabled)'
    )->execute([$coachId, $enabled]);

    flash('success', $enabled === 1
        ? 'Tréninkové plány byly trenérovi zpřístupněny.'
        : 'Přístup trenéra k tréninkovým plánům byl vypnut.');
    redirect(BASE_URL . '/admin/training_plans.php');
}

$coaches = $pdo->query(
    'SELECT c.id, c.name, c.username, c.email, c.is_active,
            COALESCE(a.enabled, 0) AS access_enabled
     FROM coaches c
     LEFT JOIN training_plan_access a ON a.coach_id = c.id
     ORDER BY c.is_active DESC, c.name ASC, c.username ASC'
)->fetchAll();

renderAdminHeader('Administrace tréninkových plánů');
?>

<div class="d-flex align-items-center justify-content-between mb-4">
    <div>
        <h4 class="mb-0 fw-bold"><i class="fas fa-clipboard-list me-2" style="color:#7c3aed"></i>Tréninkové plány</h4>
        <p class="text-muted small mb-0">Zpřístupnění tréninkových plánů jednotlivým trenérům</p>
    </div>
</div>

<div class="card border-0 shadow-sm">
    <div class="card-header bg-dark text-white fw-semibold">Přístupy trenérů</div>
    <div class="table-responsive">
        <table class="table table-hover align-middle mb-0">
            <thead class="table-light">
                <tr>
                    <th>Trenér</th>
                    <th>Stav přístupu</th>
                    <th class="text-end">Nastavení</th>
                </tr>
            </thead>
            <tbody>
                <?php foreach ($coaches as $coach): ?>
                    <?php $enabled = (int)$coach['access_enabled'] === 1; ?>
                    <tr>
                        <td>
                            <strong><?= h($coach['name'] ?: $coach['username']) ?></strong>
                            <?php if ((int)$coach['is_active'] !== 1): ?>
                                <span class="badge bg-secondary ms-1">Neaktivní účet</span>
                            <?php endif; ?>
                            <div class="small text-muted"><?= h($coach['email'] ?? '') ?></div>
                        </td>
                        <td>
                            <span class="badge <?= $enabled ? 'bg-success' : 'bg-secondary' ?>">
                                <?= $enabled ? 'Zpřístupněno' : 'Připravujeme' ?>
                            </span>
                        </td>
                        <td class="text-end">
                            <form method="post" class="d-inline">
                                <?= csrfField() ?>
                                <input type="hidden" name="action" value="set_access">
                                <input type="hidden" name="coach_id" value="<?= (int)$coach['id'] ?>">
                                <input type="hidden" name="enabled" value="<?= $enabled ? '0' : '1' ?>">
                                <button type="submit" class="btn btn-sm <?= $enabled ? 'btn-outline-danger' : 'btn-outline-success' ?>">
                                    <i class="fas <?= $enabled ? 'fa-lock' : 'fa-unlock' ?> me-1"></i>
                                    <?= $enabled ? 'Vypnout' : 'Zpřístupnit' ?>
                                </button>
                            </form>
                        </td>
                    </tr>
                <?php endforeach; ?>
                <?php if (!$coaches): ?>
                    <tr><td colspan="3" class="text-center text-muted py-4">Zatím nejsou vytvořeni žádní trenéři.</td></tr>
                <?php endif; ?>
            </tbody>
        </table>
    </div>
</div>

<?php renderAdminFooter(); ?>
