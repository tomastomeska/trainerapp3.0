<?php
require_once __DIR__ . '/includes/admin_auth.php';
require_once __DIR__ . '/header.php';
require_once __DIR__ . '/../includes/diary_reminder_helpers.php';

requireAdminLogin();

$pdo = getDB();
$schemaCheck = $pdo->query(
    "SELECT COUNT(*) FROM information_schema.tables
     WHERE table_schema = DATABASE()
       AND table_name IN ('diary_reminder_types', 'diary_reminders')"
);
$tablesReady = (int)$schemaCheck->fetchColumn() === 2;
$iconColumnCheck = $pdo->query(
    "SELECT COUNT(*) FROM information_schema.columns
     WHERE table_schema = DATABASE()
       AND table_name = 'diary_reminder_types'
       AND column_name = 'icon_key'"
);
$iconColumnReady = (int)$iconColumnCheck->fetchColumn() === 1;
$schemaReady = $tablesReady && $iconColumnReady;
$iconOptions = diaryReminderIconOptions();
$flashMessage = null;
$flashType = 'danger';

if ($schemaReady && $_SERVER['REQUEST_METHOD'] === 'POST') {
    if (!verifyCsrf($_POST['csrf_token'] ?? '')) {
        $flashMessage = 'Neplatný bezpečnostní token.';
    } else {
        $action = (string)($_POST['action'] ?? '');
        $typeId = (int)($_POST['type_id'] ?? 0);

        try {
            if ($action === 'add' || $action === 'update') {
                $name = trim((string)($_POST['name'] ?? ''));
                $iconKey = (string)($_POST['icon_key'] ?? 'bell');
                $sortOrder = max(-10000, min(10000, (int)($_POST['sort_order'] ?? 0)));
                $isActive = isset($_POST['is_active']) ? 1 : 0;
                if ($name === '' || strlen($name) > 320) {
                    throw new InvalidArgumentException('Zadejte název typu (maximálně 80 znaků).');
                }
                if (!array_key_exists($iconKey, $iconOptions)) {
                    throw new InvalidArgumentException('Vyberte platný piktogram.');
                }

                if ($action === 'add') {
                    $stmt = $pdo->prepare(
                        'INSERT INTO diary_reminder_types (name, icon_key, sort_order, is_active) VALUES (?, ?, ?, ?)'
                    );
                    $stmt->execute([$name, $iconKey, $sortOrder, $isActive]);
                    $flashMessage = 'Druh připomínky byl přidán.';
                } elseif ($typeId > 0) {
                    $stmt = $pdo->prepare(
                        'UPDATE diary_reminder_types SET name = ?, icon_key = ?, sort_order = ?, is_active = ? WHERE id = ?'
                    );
                    $stmt->execute([$name, $iconKey, $sortOrder, $isActive, $typeId]);
                    if ($stmt->rowCount() < 1) {
                        $existsStmt = $pdo->prepare('SELECT 1 FROM diary_reminder_types WHERE id = ?');
                        $existsStmt->execute([$typeId]);
                        if (!$existsStmt->fetchColumn()) {
                            throw new InvalidArgumentException('Druh připomínky nebyl nalezen.');
                        }
                    }
                    $flashMessage = 'Druh připomínky byl upraven.';
                } else {
                    throw new InvalidArgumentException('Neplatný druh připomínky.');
                }
                $flashType = 'success';
            } elseif ($action === 'delete' && $typeId > 0) {
                $countStmt = $pdo->prepare('SELECT COUNT(*) FROM diary_reminders WHERE type_id = ?');
                $countStmt->execute([$typeId]);
                if ((int)$countStmt->fetchColumn() > 0) {
                    throw new InvalidArgumentException('Tento druh už používají připomínky. Místo smazání ho můžete deaktivovat.');
                }
                $deleteStmt = $pdo->prepare('DELETE FROM diary_reminder_types WHERE id = ?');
                $deleteStmt->execute([$typeId]);
                if ($deleteStmt->rowCount() < 1) {
                    throw new InvalidArgumentException('Druh připomínky nebyl nalezen.');
                }
                $flashMessage = 'Druh připomínky byl smazán.';
                $flashType = 'success';
            } else {
                throw new InvalidArgumentException('Neznámá akce.');
            }
        } catch (InvalidArgumentException $e) {
            $flashMessage = $e->getMessage();
        } catch (PDOException $e) {
            if ((string)$e->getCode() === '23000') {
                $flashMessage = 'Druh s tímto názvem už existuje.';
            } else {
                error_log('Diary type admin failed: ' . $e->getMessage());
                $flashMessage = 'Změnu se nepodařilo uložit.';
            }
        } catch (Throwable $e) {
            error_log('Diary type admin failed: ' . get_class($e) . ': ' . $e->getMessage());
            $flashMessage = 'Změnu se nepodařilo uložit.';
        }
    }

    if ($flashMessage !== null && $flashType === 'success') {
        flash($flashType, $flashMessage);
        redirect(BASE_URL . '/admin/diary.php');
    }
}

$types = [];
if ($schemaReady) {
    $types = $pdo->query(
        'SELECT t.*, COUNT(r.id) AS reminder_count
         FROM diary_reminder_types t
         LEFT JOIN diary_reminders r ON r.type_id = t.id
         GROUP BY t.id
         ORDER BY t.sort_order, t.name'
    )->fetchAll(PDO::FETCH_ASSOC);
}

renderAdminHeader('Druhy připomínek');
?>
<div class="container-fluid py-3">
    <div class="mb-4">
        <h1 class="h3 mb-1"><i class="fas fa-bell me-2 text-warning"></i>Druhy připomínek</h1>
        <p class="text-muted mb-0">Správa kategorií, které si uživatelé vybírají ve svém diáři.</p>
    </div>

    <?php if (!$schemaReady): ?>
    <div class="alert alert-warning">
        <?php if (!$tablesReady): ?>
        Nejdříve spusťte databázový soubor <code>sql/diary.sql</code>.
        <?php else: ?>
        Nejdříve spusťte databázový soubor <code>sql/diary_type_icons.sql</code>.
        <?php endif; ?>
    </div>
    <?php else: ?>
    <?php if ($flashMessage !== null): ?><div class="alert alert-<?= h($flashType) ?>"><?= h($flashMessage) ?></div><?php endif; ?>

    <div class="card border-0 shadow-sm mb-4">
        <div class="card-header fw-bold bg-dark text-white"><i class="fas fa-plus me-2"></i>Nový druh</div>
        <div class="card-body">
            <form method="post" class="row g-3 align-items-end">
                <?= csrfField() ?>
                <input type="hidden" name="action" value="add">
                <div class="col-12 col-md-4">
                    <label class="form-label" for="newTypeName">Název</label>
                    <input class="form-control" id="newTypeName" name="name" maxlength="80" required placeholder="Např. Léky">
                </div>
                <div class="col-12 col-md-3">
                    <label class="form-label" for="newTypeIcon">Piktogram</label>
                    <select class="form-select" id="newTypeIcon" name="icon_key">
                        <?php foreach ($iconOptions as $key => $icon): ?>
                        <option value="<?= h($key) ?>" <?= $key === 'bell' ? 'selected' : '' ?>><?= h($icon['label']) ?></option>
                        <?php endforeach; ?>
                    </select>
                </div>
                <div class="col-6 col-md-2">
                    <label class="form-label" for="newTypeOrder">Pořadí</label>
                    <input class="form-control" type="number" id="newTypeOrder" name="sort_order" value="100">
                </div>
                <div class="col-6 col-md-1">
                    <div class="form-check mb-2"><input class="form-check-input" type="checkbox" id="newTypeActive" name="is_active" checked><label class="form-check-label" for="newTypeActive">Aktivní</label></div>
                </div>
                <div class="col-12 col-md-2"><button class="btn btn-warning fw-bold w-100" type="submit">Přidat</button></div>
            </form>
        </div>
    </div>

    <div class="card border-0 shadow-sm">
        <div class="card-header fw-bold bg-dark text-white"><i class="fas fa-list me-2"></i>Existující druhy</div>
        <div class="card-body p-0">
            <?php if (!$types): ?>
            <div class="p-3 text-muted">Zatím nejsou vytvořené žádné druhy.</div>
            <?php else: ?>
            <div class="table-responsive">
                <table class="table table-hover align-middle mb-0">
                    <thead class="table-light"><tr><th>Název</th><th>Piktogram</th><th>Pořadí</th><th>Připomínky</th><th>Stav</th><th>Úpravy</th></tr></thead>
                    <tbody>
                    <?php foreach ($types as $type): ?>
                    <tr>
                        <td>
                            <form id="updateType<?= (int)$type['id'] ?>" method="post">
                                <?= csrfField() ?><input type="hidden" name="action" value="update"><input type="hidden" name="type_id" value="<?= (int)$type['id'] ?>">
                            </form>
                            <input class="form-control form-control-sm" form="updateType<?= (int)$type['id'] ?>" name="name" maxlength="80" required value="<?= h((string)$type['name']) ?>" aria-label="Název druhu">
                        </td>
                        <td>
                            <div class="d-flex align-items-center gap-2">
                                <i class="fas <?= h(diaryReminderIconClass((string)$type['icon_key'])) ?>" aria-hidden="true"></i>
                                <select class="form-select form-select-sm" form="updateType<?= (int)$type['id'] ?>" name="icon_key" aria-label="Piktogram druhu">
                                    <?php foreach ($iconOptions as $key => $icon): ?>
                                    <option value="<?= h($key) ?>" <?= (string)$type['icon_key'] === $key ? 'selected' : '' ?>><?= h($icon['label']) ?></option>
                                    <?php endforeach; ?>
                                </select>
                            </div>
                        </td>
                        <td><input class="form-control form-control-sm" form="updateType<?= (int)$type['id'] ?>" type="number" name="sort_order" value="<?= (int)$type['sort_order'] ?>" aria-label="Pořadí"></td>
                        <td><span class="badge text-bg-secondary"><?= (int)$type['reminder_count'] ?></span></td>
                        <td><div class="form-check"><input class="form-check-input" form="updateType<?= (int)$type['id'] ?>" type="checkbox" name="is_active" id="typeActive<?= (int)$type['id'] ?>" <?= (int)$type['is_active'] === 1 ? 'checked' : '' ?>><label class="form-check-label" for="typeActive<?= (int)$type['id'] ?>">Aktivní</label></div></td>
                        <td>
                            <button class="btn btn-sm btn-outline-primary" form="updateType<?= (int)$type['id'] ?>" type="submit"><i class="fas fa-save me-1"></i>Uložit</button>
                            <?php if ((int)$type['reminder_count'] === 0): ?>
                            <form method="post" class="d-inline" onsubmit="return confirm('Opravdu smazat tento druh?');">
                                <?= csrfField() ?><input type="hidden" name="action" value="delete"><input type="hidden" name="type_id" value="<?= (int)$type['id'] ?>">
                                <button class="btn btn-sm btn-outline-danger" type="submit" aria-label="Smazat druh"><i class="fas fa-trash"></i></button>
                            </form>
                            <?php endif; ?>
                        </td>
                    </tr>
                    <?php endforeach; ?>
                    </tbody>
                </table>
            </div>
            <?php endif; ?>
        </div>
    </div>
    <?php endif; ?>
</div>
<?php renderAdminFooter(); ?>
