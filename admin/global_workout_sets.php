<?php
require_once __DIR__ . '/../config/database.php';
require_once __DIR__ . '/../includes/admin_auth.php';
require_once __DIR__ . '/../includes/functions.php';
require_once __DIR__ . '/../includes/exercise_database_picker.php';
require_once __DIR__ . '/../includes/workout_set_exercise_selection.php';
require_once __DIR__ . '/header.php';

requireAdminLogin();
$pdo = getDB();

if ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['action'] ?? '') === 'run_migration') {
    if (!verifyCsrf($_POST['csrf_token'] ?? '')) {
        flash('danger', 'Neplatný bezpečnostní token.');
    } else {
        try {
            if (!$pdo->query("SHOW COLUMNS FROM workout_sets LIKE 'is_global'")->fetch()) {
                $pdo->exec('ALTER TABLE workout_sets ADD COLUMN is_global TINYINT(1) NOT NULL DEFAULT 0 AFTER coach_id');
            }
            if (!$pdo->query("SHOW COLUMNS FROM workout_sets LIKE 'description'")->fetch()) {
                $pdo->exec('ALTER TABLE workout_sets ADD COLUMN description TEXT NULL AFTER name');
            }
            $pdo->exec('ALTER TABLE workout_sets MODIFY coach_id INT NULL');
            $pdo->exec('UPDATE workout_sets SET is_global = 0 WHERE is_global IS NULL');
            flash('success', 'Migrace TrainerApp tréninkových sad proběhla v pořádku.');
        } catch (Throwable $e) {
            flash('danger', 'Migraci se nepodařilo spustit: ' . $e->getMessage());
        }
    }
    redirect(BASE_URL . '/admin/global_workout_sets.php');
}

if (!(workoutSetsHasColumn('is_global') && workoutSetsHasColumn('description'))) {
    renderAdminHeader('TrainerApp tréninkové sady');
    ?>
    <div class="alert alert-warning mt-4 mb-3">Pro správu TrainerApp tréninkových sad je potřeba doplnit databázové sloupce.</div>
    <form method="post" onsubmit="return confirm('Spustit migraci TrainerApp tréninkových sad?');">
        <?= csrfField() ?>
        <input type="hidden" name="action" value="run_migration">
        <button class="btn btn-warning fw-bold"><i class="fas fa-database me-1"></i>Spustit migraci nyní</button>
    </form>
    <?php
    renderAdminFooter();
    exit;
}

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (!verifyCsrf($_POST['csrf_token'] ?? '')) {
        flash('danger', 'Neplatný bezpečnostní token.');
    } else {
        $action = (string)($_POST['action'] ?? '');
        $setId = intParam($_POST, 'set_id');
        if ($action === 'delete') {
            $usage = $pdo->prepare('SELECT COUNT(*) FROM training_sessions WHERE workout_set_id = ?');
            $usage->execute([$setId]);
            if ((int)$usage->fetchColumn() > 0) {
                flash('danger', 'Použitou TrainerApp tréninkovou sadu nelze smazat.');
            } else {
                $pdo->prepare('DELETE FROM workout_sets WHERE id = ? AND is_global = 1')->execute([$setId]);
                flash('success', 'TrainerApp tréninková sada byla smazána.');
            }
        } elseif (in_array($action, ['create', 'update'], true)) {
            $name = trim((string)($_POST['name'] ?? ''));
            $description = trim((string)($_POST['description'] ?? ''));
            try {
                $exerciseIds = [];
                foreach ((array)($_POST['exercises'] ?? []) as $value) {
                    if (!is_scalar($value)) {
                        throw new InvalidArgumentException('Vybraný globální cvik není platný.');
                    }
                    $value = trim((string)$value);
                    if ($value === '') {
                        continue;
                    }
                    if (!ctype_digit($value) || (int)$value < 1) {
                        throw new InvalidArgumentException('Vybraný globální cvik není platný.');
                    }
                    $exerciseIds[] = (int)$value;
                }

                $catalogExerciseIds = [];
                foreach ((array)($_POST['catalog_exercise_ids'] ?? []) as $value) {
                    if (!is_scalar($value)) {
                        throw new InvalidArgumentException('Vybraný cvik z databáze není platný.');
                    }
                    $value = trim((string)$value);
                    if ($value !== '') {
                        $catalogExerciseIds[] = $value;
                    }
                }

                $namedItemIds = [];
                foreach ((array)($_POST['named_set_item_ids'] ?? []) as $value) {
                    if (!is_scalar($value)) {
                        throw new InvalidArgumentException('Vybraná uložená položka není platná.');
                    }
                    $value = trim((string)$value);
                    if ($value === '') {
                        continue;
                    }
                    if (!ctype_digit($value) || (int)$value < 1) {
                        throw new InvalidArgumentException('Vybraná uložená položka není platná.');
                    }
                    $namedItemIds[] = (int)$value;
                }

                if ($name === '' || $description === '' || (!$exerciseIds && !$catalogExerciseIds && !$namedItemIds)) {
                    throw new InvalidArgumentException('Vyplňte název, vysvětlení a vyberte alespoň jeden cvik.');
                }
                if (
                    count($exerciseIds) !== count(array_unique($exerciseIds))
                    || count($catalogExerciseIds) !== count(array_unique($catalogExerciseIds))
                    || count($namedItemIds) !== count(array_unique($namedItemIds))
                ) {
                    throw new InvalidArgumentException('Stejný cvik nelze do TrainerApp tréninkové sady přidat vícekrát.');
                }
                if ($namedItemIds && ($action !== 'update' || $setId < 1)) {
                    throw new InvalidArgumentException('Vybraná uložená položka již není dostupná.');
                }

                if ($exerciseIds) {
                    $placeholders = implode(',', array_fill(0, count($exerciseIds), '?'));
                    $check = $pdo->prepare("SELECT COUNT(*) FROM exercises WHERE id IN ($placeholders) AND is_global = 1");
                    $check->execute($exerciseIds);
                    if ((int)$check->fetchColumn() !== count($exerciseIds)) {
                        throw new InvalidArgumentException('Můžete vybrat pouze globální cviky nebo cviky z databáze cviků.');
                    }
                }

                $catalogNames = [];
                foreach ($catalogExerciseIds as $catalogExerciseId) {
                    $catalogNames[$catalogExerciseId] = exerciseDatabaseCatalogSelectionName($catalogExerciseId);
                }

                $existingNamedItems = [];
                if ($namedItemIds) {
                    $placeholders = implode(',', array_fill(0, count($namedItemIds), '?'));
                    $stmtNamedItems = $pdo->prepare(
                        "SELECT id, exercise_name_snapshot
                         FROM workout_set_exercises
                         WHERE workout_set_id = ? AND exercise_id IS NULL AND id IN ($placeholders)"
                    );
                    $stmtNamedItems->execute([$setId, ...$namedItemIds]);
                    foreach ($stmtNamedItems->fetchAll() as $item) {
                        $itemName = trim((string)($item['exercise_name_snapshot'] ?? ''));
                        if ($itemName !== '') {
                            $existingNamedItems[(int)$item['id']] = $itemName;
                        }
                    }
                    if (count($existingNamedItems) !== count($namedItemIds)) {
                        throw new InvalidArgumentException('Jedna nebo více uložených položek již v sadě není.');
                    }
                }

                $items = [];
                foreach ($exerciseIds as $exerciseId) {
                    $items[] = ['exercise_id' => $exerciseId, 'exercise_name_snapshot' => null];
                }
                foreach ($catalogExerciseIds as $catalogExerciseId) {
                    $items[] = ['exercise_id' => null, 'exercise_name_snapshot' => $catalogNames[$catalogExerciseId]];
                }
                foreach ($namedItemIds as $namedItemId) {
                    $items[] = ['exercise_id' => null, 'exercise_name_snapshot' => $existingNamedItems[$namedItemId]];
                }

                $pdo->beginTransaction();
                try {
                    if ($action === 'update') {
                        $exists = $pdo->prepare('SELECT id FROM workout_sets WHERE id = ? AND is_global = 1');
                        $exists->execute([$setId]);
                        if (!$exists->fetch()) {
                            throw new RuntimeException('TrainerApp tréninková sada nebyla nalezena.');
                        }
                        $pdo->prepare('UPDATE workout_sets SET name = ?, description = ? WHERE id = ? AND is_global = 1')
                            ->execute([$name, $description, $setId]);
                        $pdo->prepare('DELETE FROM workout_set_exercises WHERE workout_set_id = ?')->execute([$setId]);
                    } else {
                        $pdo->prepare('INSERT INTO workout_sets (coach_id, name, description, is_global) VALUES (NULL, ?, ?, 1)')
                            ->execute([$name, $description]);
                        $setId = (int)$pdo->lastInsertId();
                    }

                    $insert = $pdo->prepare(
                        'INSERT INTO workout_set_exercises (workout_set_id, exercise_id, exercise_name_snapshot, exercise_order)
                         VALUES (?, ?, ?, ?)'
                    );
                    foreach ($items as $order => $item) {
                        $insert->execute([$setId, $item['exercise_id'], $item['exercise_name_snapshot'], $order + 1]);
                    }
                    $pdo->commit();
                    flash('success', $action === 'update' ? 'TrainerApp tréninková sada byla upravena.' : 'TrainerApp tréninková sada byla vytvořena.');
                } catch (Throwable $e) {
                    if ($pdo->inTransaction()) {
                        $pdo->rollBack();
                    }
                    throw $e;
                }
            } catch (InvalidArgumentException $e) {
                flash('danger', $e->getMessage());
            } catch (Throwable $e) {
                error_log('Saving global workout set failed: ' . $e->getMessage());
                flash('danger', 'TrainerApp tréninkovou sadu se nepodařilo uložit.');
            }
        } else {
            flash('danger', 'Neplatná akce.');
        }
    }
    redirect(BASE_URL . '/admin/global_workout_sets.php');
}

$exercises = $pdo->query('SELECT id, name FROM exercises WHERE is_global = 1 ORDER BY name')->fetchAll();
$sets = $pdo->query(
    "SELECT ws.*,
            COUNT(wse.id) AS exercise_count,
            GROUP_CONCAT(COALESCE(NULLIF(wse.exercise_name_snapshot, ''), e.name) ORDER BY wse.exercise_order SEPARATOR ', ') AS exercise_names
     FROM workout_sets ws
     LEFT JOIN workout_set_exercises wse ON wse.workout_set_id = ws.id
     LEFT JOIN exercises e ON e.id = wse.exercise_id
     WHERE ws.is_global = 1
     GROUP BY ws.id
     ORDER BY ws.name"
)->fetchAll();
$editId = intParam($_GET, 'edit');
$editSet = null;
$editExerciseIds = [];
$editNamedItems = [];
if ($editId > 0) {
    $editStmt = $pdo->prepare('SELECT * FROM workout_sets WHERE id = ? AND is_global = 1');
    $editStmt->execute([$editId]);
    $editSet = $editStmt->fetch();
    if ($editSet) {
        $items = $pdo->prepare(
            'SELECT id, exercise_id, exercise_name_snapshot
             FROM workout_set_exercises
             WHERE workout_set_id = ?
             ORDER BY exercise_order'
        );
        $items->execute([$editId]);
        foreach ($items->fetchAll() as $item) {
            if ($item['exercise_id'] !== null) {
                $editExerciseIds[] = (int)$item['exercise_id'];
            } elseif (trim((string)($item['exercise_name_snapshot'] ?? '')) !== '') {
                $editNamedItems[] = [
                    'id' => (int)$item['id'],
                    'name' => (string)$item['exercise_name_snapshot'],
                ];
            }
        }
    }
}
renderAdminHeader('TrainerApp tréninkové sady');
?>
<div class="d-flex justify-content-between align-items-center mb-4">
    <h2 class="mb-0"><i class="fas fa-layer-group me-2 text-warning"></i>TrainerApp tréninkové sady</h2>
</div>
<div class="alert alert-info">
    TrainerApp tréninkové sady mohou používat všichni trenéři. Popis se jim zobrazí při výběru tréninkové sady pro online trénink.
</div>
<div class="row g-4">
    <div class="col-lg-5">
        <div class="card shadow-sm">
            <div class="card-body">
                <h5><?= $editSet ? 'Upravit TrainerApp tréninkovou sadu' : 'Nová TrainerApp tréninková sada' ?></h5>
                <form method="post" id="global-workout-set-form">
                    <?= csrfField() ?>
                    <input type="hidden" name="action" value="<?= $editSet ? 'update' : 'create' ?>">
                    <?php if ($editSet): ?>
                        <input type="hidden" name="set_id" value="<?= (int)$editSet['id'] ?>">
                    <?php endif; ?>
                    <div class="mb-3">
                        <label class="form-label" for="global-workout-set-name">Název</label>
                        <input class="form-control" id="global-workout-set-name" name="name" required
                               value="<?= h($editSet['name'] ?? '') ?>">
                    </div>
                    <div class="mb-3">
                        <label class="form-label" for="global-workout-set-description">K čemu je tréninková sada vhodná</label>
                        <textarea class="form-control" id="global-workout-set-description" name="description" rows="4" required
                                  placeholder="Např. pro začátečníky, partie, cíl a doporučená frekvence."><?= h($editSet['description'] ?? '') ?></textarea>
                    </div>
                    <label class="form-label">Globální cviky</label>
                    <div class="border rounded p-2 mb-3" style="max-height:260px;overflow:auto">
                        <?php if (!$exercises): ?>
                            <p class="text-muted small mb-0">Zatím nejsou přidané žádné vlastní globální cviky.</p>
                        <?php endif; ?>
                        <?php foreach ($exercises as $exercise): ?>
                            <div class="form-check">
                                <input class="form-check-input" type="checkbox" name="exercises[]"
                                       value="<?= (int)$exercise['id'] ?>" id="exercise-<?= (int)$exercise['id'] ?>"
                                    <?= in_array((int)$exercise['id'], $editExerciseIds, true) ? 'checked' : '' ?>>
                                <label class="form-check-label" for="exercise-<?= (int)$exercise['id'] ?>">
                                    <?= h($exercise['name']) ?>
                                </label>
                            </div>
                        <?php endforeach; ?>
                    </div>
                    <div class="mb-3">
                        <button type="button" class="btn btn-outline-warning btn-sm" data-open-exercise-database-picker>
                            <i class="fas fa-database me-1"></i>Vybrat z Databáze cviků
                        </button>
                        <div id="catalog-exercise-selection-list" class="mt-2" aria-live="polite">
                            <?php foreach ($editNamedItems as $item): ?>
                                <div class="d-flex justify-content-between align-items-center gap-2 border rounded p-2 mb-2"
                                     data-selected-catalog-exercise>
                                    <input type="hidden" name="named_set_item_ids[]" value="<?= (int)$item['id'] ?>">
                                    <span class="small"><?= h($item['name']) ?></span>
                                    <button type="button" class="btn btn-outline-danger btn-sm"
                                            data-remove-catalog-exercise aria-label="Odebrat cvik <?= h($item['name']) ?>">
                                        <i class="fas fa-times" aria-hidden="true"></i>
                                    </button>
                                </div>
                            <?php endforeach; ?>
                        </div>
                    </div>
                    <button type="submit" class="btn btn-warning fw-bold">Uložit tréninkovou sadu</button>
                    <?php if ($editSet): ?>
                        <a class="btn btn-secondary" href="<?= BASE_URL ?>/admin/global_workout_sets.php">Zrušit</a>
                    <?php endif; ?>
                </form>
            </div>
        </div>
    </div>
    <div class="col-lg-7">
        <?php if (!$sets): ?>
            <div class="alert alert-secondary">Zatím nejsou vytvořeny žádné TrainerApp tréninkové sady.</div>
        <?php endif; ?>
        <?php foreach ($sets as $set): ?>
            <div class="card shadow-sm mb-3">
                <div class="card-body">
                    <div class="d-flex justify-content-between gap-2">
                        <div>
                            <h5 class="mb-1"><?= h($set['name']) ?></h5>
                            <p class="mb-2 text-muted"><?= nl2br(h((string)$set['description'])) ?></p>
                        </div>
                        <span class="badge bg-primary align-self-start">TrainerApp</span>
                    </div>
                    <div class="small mb-3">
                        <strong><?= (int)$set['exercise_count'] ?> cviků:</strong> <?= h((string)$set['exercise_names']) ?>
                    </div>
                    <a class="btn btn-outline-secondary btn-sm" href="<?= BASE_URL ?>/admin/global_workout_sets.php?edit=<?= (int)$set['id'] ?>">
                        Upravit
                    </a>
                    <form class="d-inline" method="post" onsubmit="return confirm('Smazat TrainerApp tréninkovou sadu?')">
                        <?= csrfField() ?>
                        <input type="hidden" name="action" value="delete">
                        <input type="hidden" name="set_id" value="<?= (int)$set['id'] ?>">
                        <button class="btn btn-outline-danger btn-sm">Smazat</button>
                    </form>
                </div>
            </div>
        <?php endforeach; ?>
    </div>
</div>

<?php renderExerciseDatabasePicker(BASE_URL . '/admin/exercise_database_catalog_data.php'); ?>
<script>
    (function () {
        var form = document.getElementById('global-workout-set-form');
        var selectionList = document.getElementById('catalog-exercise-selection-list');
        if (!form || !selectionList) return;

        document.addEventListener('exercise-database:selected', function (event) {
            var trigger = event.detail.trigger;
            var exercise = event.detail.exercise;
            if (!trigger || !form.contains(trigger) || !exercise || typeof exercise.id !== 'string') return;

            var duplicate = Array.from(selectionList.querySelectorAll('input[name="catalog_exercise_ids[]"]'))
                .some(function (input) { return input.value === exercise.id; });
            if (duplicate) return;

            var row = document.createElement('div');
            row.className = 'd-flex justify-content-between align-items-center gap-2 border rounded p-2 mb-2';
            row.setAttribute('data-selected-catalog-exercise', '');

            var input = document.createElement('input');
            input.type = 'hidden';
            input.name = 'catalog_exercise_ids[]';
            input.value = exercise.id;

            var nameCs = typeof exercise.nameCs === 'string' ? exercise.nameCs.trim() : '';
            var exerciseName = exercise.name + (
                nameCs && nameCs.toLocaleLowerCase() !== exercise.name.toLocaleLowerCase()
                    ? ' (' + nameCs + ')'
                    : ''
            );
            var label = document.createElement('span');
            label.className = 'small';
            label.textContent = exerciseName;

            var removeButton = document.createElement('button');
            removeButton.type = 'button';
            removeButton.className = 'btn btn-outline-danger btn-sm';
            removeButton.setAttribute('data-remove-catalog-exercise', '');
            removeButton.setAttribute('aria-label', 'Odebrat cvik ' + exerciseName);
            removeButton.innerHTML = '<i class="fas fa-times" aria-hidden="true"></i>';

            row.append(input, label, removeButton);
            selectionList.appendChild(row);
        });

        selectionList.addEventListener('click', function (event) {
            var removeButton = event.target.closest('[data-remove-catalog-exercise]');
            if (removeButton) removeButton.closest('[data-selected-catalog-exercise]').remove();
        });
    }());
</script>
<?php renderAdminFooter(); ?>