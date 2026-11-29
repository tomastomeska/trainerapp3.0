<?php
require_once __DIR__ . '/../config/database.php';
require_once __DIR__ . '/../includes/admin_auth.php';
require_once __DIR__ . '/../includes/functions.php';
require_once __DIR__ . '/../includes/training_plan_access.php';
require_once __DIR__ . '/../includes/training_plan_schema.php';

requireAdminLogin();

$pdo = getDB();
trainingPlanAccessEnsureSchema($pdo);
trainingPlansEnsureSchema($pdo);

$activeTab = (string)($_GET['tab'] ?? 'access');
if (!in_array($activeTab, ['access', 'goals', 'types'], true)) {
    $activeTab = 'access';
}

function tpAdminRedirect(string $tab): void
{
    redirect(BASE_URL . '/admin/training_plans.php?tab=' . urlencode($tab));
}

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (!verifyCsrf($_POST['csrf_token'] ?? '')) {
        flash('danger', 'Neplatný bezpečnostní token.');
        tpAdminRedirect($activeTab);
    }

    $action = (string)($_POST['action'] ?? '');

    if ($action === 'set_access') {
        $coachId = intParam($_POST, 'coach_id');
        $enabledValue = (string)($_POST['enabled'] ?? '');
        if ($coachId <= 0 || !in_array($enabledValue, ['0', '1'], true)) {
            flash('danger', 'Neplatné nastavení přístupu k tréninkovým plánům.');
            tpAdminRedirect('access');
        }

        $coachStmt = $pdo->prepare('SELECT id FROM coaches WHERE id = ? LIMIT 1');
        $coachStmt->execute([$coachId]);
        if (!$coachStmt->fetchColumn()) {
            flash('danger', 'Trenér nebyl nalezen.');
            tpAdminRedirect('access');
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
        tpAdminRedirect('access');
    }

    // Správa číselníků (cíle plánů / typy aktivit)
    $listConfig = [
        'goal' => ['table' => 'training_plan_goals', 'tab' => 'goals', 'label' => 'Cíl'],
        'type' => ['table' => 'training_plan_activity_types', 'tab' => 'types', 'label' => 'Typ aktivity'],
    ];

    foreach ($listConfig as $kind => $cfg) {
        $table = $cfg['table'];
        $tab   = $cfg['tab'];

        if ($action === 'add_' . $kind) {
            $name = trim((string)($_POST['name'] ?? ''));
            $sortOrder = intParam($_POST, 'sort_order');
            if ($name === '' || mb_strlen($name) > 190) {
                flash('danger', 'Zadejte platný název (max. 190 znaků).');
                tpAdminRedirect($tab);
            }
            if ($sortOrder <= 0) {
                $sortOrder = (int)$pdo->query("SELECT COALESCE(MAX(sort_order), 0) + 10 FROM `$table`")->fetchColumn();
            }
            $pdo->prepare("INSERT INTO `$table` (name, sort_order, is_active) VALUES (?, ?, 1)")
                ->execute([$name, $sortOrder]);
            flash('success', $cfg['label'] . ' byl přidán.');
            tpAdminRedirect($tab);
        }

        if ($action === 'update_' . $kind) {
            $itemId = intParam($_POST, 'item_id');
            $name = trim((string)($_POST['name'] ?? ''));
            $sortOrder = intParam($_POST, 'sort_order');
            $isActive = !empty($_POST['is_active']) ? 1 : 0;
            if ($itemId <= 0 || $name === '' || mb_strlen($name) > 190) {
                flash('danger', 'Neplatná úprava položky.');
                tpAdminRedirect($tab);
            }
            $pdo->prepare("UPDATE `$table` SET name = ?, sort_order = ?, is_active = ? WHERE id = ?")
                ->execute([$name, $sortOrder, $isActive, $itemId]);
            flash('success', $cfg['label'] . ' byl upraven.');
            tpAdminRedirect($tab);
        }

        if ($action === 'toggle_' . $kind) {
            $itemId = intParam($_POST, 'item_id');
            if ($itemId > 0) {
                $pdo->prepare("UPDATE `$table` SET is_active = 1 - is_active WHERE id = ?")->execute([$itemId]);
                flash('success', 'Stav položky byl změněn.');
            }
            tpAdminRedirect($tab);
        }
    }

    flash('danger', 'Neznámá akce.');
    tpAdminRedirect($activeTab);
}

$coaches = $pdo->query(
    'SELECT c.id, c.name, c.username, c.email, c.is_active,
            COALESCE(a.enabled, 0) AS access_enabled,
            (SELECT COUNT(*) FROM training_plans p WHERE p.coach_id = c.id AND p.is_template = 0) AS plan_count
     FROM coaches c
     LEFT JOIN training_plan_access a ON a.coach_id = c.id
     ORDER BY c.is_active DESC, c.name ASC, c.username ASC'
)->fetchAll();

$goals = trainingPlanGoals($pdo, false);
$activityTypes = trainingPlanActivityTypes($pdo, false);

require_once __DIR__ . '/header.php';
renderAdminHeader('Administrace tréninkových plánů');

function tpAdminRenderListTable(array $items, string $kind, string $addLabel): void
{
    ?>
    <div class="card border-0 shadow-sm mb-4">
        <div class="card-header bg-dark text-white fw-semibold d-flex justify-content-between align-items-center">
            <span><?= h($addLabel) ?></span>
            <span class="badge bg-warning text-dark"><?= count($items) ?></span>
        </div>
        <div class="card-body border-bottom">
            <form method="post" class="row g-2 align-items-end">
                <?= csrfField() ?>
                <input type="hidden" name="action" value="add_<?= h($kind) ?>">
                <div class="col-12 col-md-7">
                    <label class="form-label small fw-bold mb-1">Název *</label>
                    <input type="text" class="form-control form-control-sm" name="name" maxlength="190" required>
                </div>
                <div class="col-6 col-md-2">
                    <label class="form-label small fw-bold mb-1">Pořadí</label>
                    <input type="number" class="form-control form-control-sm" name="sort_order" min="0" placeholder="auto">
                </div>
                <div class="col-6 col-md-3">
                    <button type="submit" class="btn btn-sm btn-success w-100"><i class="fas fa-plus me-1"></i>Přidat</button>
                </div>
            </form>
        </div>
        <div class="table-responsive">
            <table class="table table-hover align-middle mb-0">
                <thead class="table-light">
                    <tr>
                        <th style="width:90px">Pořadí</th>
                        <th>Název</th>
                        <th style="width:120px">Stav</th>
                        <th class="text-end" style="width:220px">Akce</th>
                    </tr>
                </thead>
                <tbody>
                    <?php foreach ($items as $item): ?>
                        <?php $formId = 'tpUpdate' . h($kind) . (int)$item['id']; ?>
                        <tr class="<?= (int)$item['is_active'] === 1 ? '' : 'table-secondary' ?>">
                            <td>
                                <input type="number" name="sort_order" form="<?= $formId ?>" class="form-control form-control-sm"
                                       value="<?= (int)$item['sort_order'] ?>" style="max-width:80px">
                            </td>
                            <td>
                                <input type="text" name="name" form="<?= $formId ?>" class="form-control form-control-sm"
                                       value="<?= h($item['name']) ?>" maxlength="190" required>
                            </td>
                            <td>
                                <span class="badge <?= (int)$item['is_active'] === 1 ? 'bg-success' : 'bg-secondary' ?>">
                                    <?= (int)$item['is_active'] === 1 ? 'Aktivní' : 'Neaktivní' ?>
                                </span>
                            </td>
                            <td class="text-end text-nowrap">
                                <form method="post" class="d-inline" id="<?= $formId ?>">
                                    <?= csrfField() ?>
                                    <input type="hidden" name="action" value="update_<?= h($kind) ?>">
                                    <input type="hidden" name="item_id" value="<?= (int)$item['id'] ?>">
                                    <input type="hidden" name="is_active" value="<?= (int)$item['is_active'] ?>">
                                    <button type="submit" class="btn btn-sm btn-outline-primary" title="Uložit změny">
                                        <i class="fas fa-save"></i>
                                    </button>
                                </form>
                                <form method="post" class="d-inline">
                                    <?= csrfField() ?>
                                    <input type="hidden" name="action" value="toggle_<?= h($kind) ?>">
                                    <input type="hidden" name="item_id" value="<?= (int)$item['id'] ?>">
                                    <button type="submit" class="btn btn-sm <?= (int)$item['is_active'] === 1 ? 'btn-outline-danger' : 'btn-outline-success' ?>"
                                            title="<?= (int)$item['is_active'] === 1 ? 'Deaktivovat' : 'Aktivovat' ?>">
                                        <i class="fas <?= (int)$item['is_active'] === 1 ? 'fa-ban' : 'fa-check' ?>"></i>
                                    </button>
                                </form>
                            </td>
                        </tr>
                    <?php endforeach; ?>
                    <?php if (!$items): ?>
                        <tr><td colspan="4" class="text-center text-muted py-4">Zatím žádné položky.</td></tr>
                    <?php endif; ?>
                </tbody>
            </table>
        </div>
        <div class="card-footer small text-muted">
            Neaktivní položky se trenérům nenabízejí u nových plánů, u stávajících plánů zůstávají zachovány.
        </div>
    </div>
    <?php
}
?>

<div class="d-flex align-items-center justify-content-between mb-4">
    <div>
        <h4 class="mb-0 fw-bold"><i class="fas fa-clipboard-list me-2" style="color:#7c3aed"></i>Tréninkové plány</h4>
        <p class="text-muted small mb-0">Přístupy trenérů a správa číselníků modulu tréninkových plánů</p>
    </div>
</div>

<ul class="nav nav-tabs mb-4">
    <li class="nav-item">
        <a class="nav-link <?= $activeTab === 'access' ? 'active' : '' ?>" href="?tab=access">
            <i class="fas fa-user-lock me-1"></i>Přístupy trenérů
        </a>
    </li>
    <li class="nav-item">
        <a class="nav-link <?= $activeTab === 'goals' ? 'active' : '' ?>" href="?tab=goals">
            <i class="fas fa-bullseye me-1"></i>Cíle plánů
        </a>
    </li>
    <li class="nav-item">
        <a class="nav-link <?= $activeTab === 'types' ? 'active' : '' ?>" href="?tab=types">
            <i class="fas fa-person-running me-1"></i>Typy aktivit
        </a>
    </li>
</ul>

<?php if ($activeTab === 'access'): ?>
    <div class="card border-0 shadow-sm">
        <div class="card-header bg-dark text-white fw-semibold">Přístupy trenérů</div>
        <div class="table-responsive">
            <table class="table table-hover align-middle mb-0">
                <thead class="table-light">
                    <tr>
                        <th>Trenér</th>
                        <th>Plánů</th>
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
                            <td><span class="badge bg-light text-dark border"><?= (int)$coach['plan_count'] ?></span></td>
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
                        <tr><td colspan="4" class="text-center text-muted py-4">Zatím nejsou vytvořeni žádní trenéři.</td></tr>
                    <?php endif; ?>
                </tbody>
            </table>
        </div>
    </div>
<?php elseif ($activeTab === 'goals'): ?>
    <?php tpAdminRenderListTable($goals, 'goal', 'Cíle tréninkových plánů'); ?>
<?php else: ?>
    <?php tpAdminRenderListTable($activityTypes, 'type', 'Typy sportovních aktivit'); ?>
<?php endif; ?>

<?php renderAdminFooter(); ?>
