<?php
require_once __DIR__ . '/../config/database.php';
require_once __DIR__ . '/../includes/admin_auth.php';
require_once __DIR__ . '/../includes/functions.php';
require_once __DIR__ . '/../includes/exercise_database_catalog.php';
require_once __DIR__ . '/header.php';

requireAdminLogin();

$catalogUrl = BASE_URL . '/admin/exercise_database_catalog.php';
$selectedId = trim((string)($_GET['id'] ?? ''));
$isNew = isset($_GET['new']) || $selectedId === '';
$catalog = [];
$selectedExercise = null;
$pageError = '';
$uploadedImagePath = null;
$formValues = [];
if ($_SERVER['REQUEST_METHOD'] === 'GET' && isset($_SESSION['exercise_database_catalog_form'])) {
    $formValues = is_array($_SESSION['exercise_database_catalog_form'])
        ? $_SESSION['exercise_database_catalog_form']
        : [];
    unset($_SESSION['exercise_database_catalog_form']);
}
$formValue = static function (string $key, string $fallback = '') use (&$formValues): string {
    $value = $formValues[$key] ?? $fallback;
    return is_string($value) ? $value : $fallback;
};

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $action = (string)($_POST['action'] ?? '');
    $selectedId = trim((string)($_POST['exercise_id'] ?? ''));

    if (!verifyCsrf((string)($_POST['csrf_token'] ?? ''))) {
        flash('danger', 'Neplatný bezpečnostní token.');
        redirect($catalogUrl);
    }

    try {
        if ($action === 'delete') {
            if ($selectedId === '') {
                throw new InvalidArgumentException('Vyberte cvik, který chcete smazat.');
            }
            exerciseDatabaseCatalogMutate(static function (array $items) use ($selectedId): array {
                $filtered = array_values(array_filter(
                    $items,
                    static fn(array $item): bool => (string)($item['id'] ?? '') !== $selectedId
                ));
                if (count($filtered) === count($items)) {
                    throw new InvalidArgumentException('Cvik nebyl nalezen.');
                }
                return $filtered;
            });
            unset($_SESSION['exercise_database_catalog_form']);
            flash('success', 'Cvik byl z databáze cviků odebrán.');
            redirect($catalogUrl);
        }

        if ($action !== 'save') {
            throw new InvalidArgumentException('Neplatná operace.');
        }

        $name = trim((string)($_POST['name'] ?? ''));
        $nameCs = trim((string)($_POST['name_cs'] ?? ''));
        $instructions = exerciseDatabaseCatalogParseList((string)($_POST['instructions'] ?? ''));
        $instructionsCs = exerciseDatabaseCatalogParseList((string)($_POST['instructions_cs'] ?? ''));
        if ($name === '' || mb_strlen($name) > 255) {
            throw new InvalidArgumentException('Anglický název cviku je povinný a může mít nejvýše 255 znaků.');
        }
        if ($nameCs !== '' && mb_strlen($nameCs) > 255) {
            throw new InvalidArgumentException('Český název může mít nejvýše 255 znaků.');
        }
        if ($instructionsCs && count($instructionsCs) !== count($instructions)) {
            throw new InvalidArgumentException('Počet českých kroků musí odpovídat počtu anglických kroků.');
        }
        foreach ([$instructions, $instructionsCs] as $steps) {
            foreach ($steps as $step) {
                if (mb_strlen($step) > 5000) {
                    throw new InvalidArgumentException('Jeden krok návodu může mít nejvýše 5 000 znaků.');
                }
            }
        }

        $primaryMuscles = exerciseDatabaseCatalogParseTags((string)($_POST['primary_muscles'] ?? ''));
        if (!$primaryMuscles) {
            throw new InvalidArgumentException('Vyplňte alespoň jednu hlavní svalovou partii.');
        }

        $isEditing = $selectedId !== '';
        $exerciseId = $isEditing ? $selectedId : 'custom-' . bin2hex(random_bytes(8));
        if (!preg_match('/^[A-Za-z0-9_-]+$/', $exerciseId)) {
            throw new InvalidArgumentException('ID cviku má neplatný formát.');
        }

        $currentExercise = null;
        if ($isEditing) {
            foreach (exerciseDatabaseCatalogRead() as $item) {
                if ((string)($item['id'] ?? '') === $exerciseId) {
                    $currentExercise = $item;
                    break;
                }
            }
            if ($currentExercise === null) {
                throw new InvalidArgumentException('Upravovaný cvik nebyl nalezen.');
            }
        }

        $imageFile = $_FILES['image'] ?? null;
        $hasImageUpload = is_array($imageFile) && (int)($imageFile['error'] ?? UPLOAD_ERR_NO_FILE) !== UPLOAD_ERR_NO_FILE;
        $images = is_array($currentExercise) ? (array)($currentExercise['images'] ?? []) : [];
        if (!empty($_POST['remove_image'])) {
            $images = [];
        }
        if ($hasImageUpload) {
            if ((int)($imageFile['error'] ?? UPLOAD_ERR_NO_FILE) !== UPLOAD_ERR_OK) {
                throw new InvalidArgumentException('Obrázek se nepodařilo nahrát.');
            }
            $uploadedImagePath = exerciseDatabaseCatalogStoreImage($exerciseId, $imageFile);
            $images = [$uploadedImagePath];
        }

        $exercise = [
            'id' => $exerciseId,
            'name' => $name,
            'nameCs' => $nameCs,
            'primaryMuscles' => $primaryMuscles,
            'secondaryMuscles' => exerciseDatabaseCatalogParseTags((string)($_POST['secondary_muscles'] ?? '')),
            'equipment' => trim((string)($_POST['equipment'] ?? '')),
            'level' => trim((string)($_POST['level'] ?? '')),
            'force' => trim((string)($_POST['force'] ?? '')),
            'mechanic' => trim((string)($_POST['mechanic'] ?? '')),
            'category' => trim((string)($_POST['category'] ?? '')),
            'instructions' => $instructions,
            'instructionsCs' => $instructionsCs,
            'images' => $images,
        ];
        foreach (['equipment', 'level', 'force', 'mechanic', 'category'] as $field) {
            if (mb_strlen($exercise[$field]) > 80) {
                throw new InvalidArgumentException('Pole vybavení, obtížnost a zařazení mohou mít nejvýše 80 znaků.');
            }
        }

        exerciseDatabaseCatalogMutate(static function (array $items) use ($exercise, $isEditing): array {
            $found = false;
            foreach ($items as $index => $item) {
                if ((string)($item['id'] ?? '') !== $exercise['id']) {
                    continue;
                }
                if (!$isEditing) {
                    throw new InvalidArgumentException('Vygenerované ID cviku již existuje. Zkuste to znovu.');
                }
                $items[$index] = $exercise;
                $found = true;
                break;
            }
            if ($isEditing && !$found) {
                throw new InvalidArgumentException('Upravovaný cvik již v katalogu není.');
            }
            if (!$isEditing) {
                $items[] = $exercise;
            }
            return array_values($items);
        });

        unset($_SESSION['exercise_database_catalog_form']);
        flash('success', $isEditing ? 'Cvik byl upraven.' : 'Nový cvik byl přidán.');
        redirect($catalogUrl . '?id=' . rawurlencode($exerciseId));
    } catch (InvalidArgumentException $e) {
        if ($action === 'save') {
            $_SESSION['exercise_database_catalog_form'] = $_POST;
        }
        if ($uploadedImagePath !== null) {
            $uploadedImageAbsolutePath = dirname(__DIR__) . '/data/exercise-database/images/' . $uploadedImagePath;
            if (is_file($uploadedImageAbsolutePath)) {
                unlink($uploadedImageAbsolutePath);
            }
        }
        flash('danger', $e->getMessage());
        redirect($catalogUrl . ($selectedId !== '' ? '?id=' . rawurlencode($selectedId) : '?new=1'));
    } catch (RuntimeException | JsonException $e) {
        if ($uploadedImagePath !== null) {
            $uploadedImageAbsolutePath = dirname(__DIR__) . '/data/exercise-database/images/' . $uploadedImagePath;
            if (is_file($uploadedImageAbsolutePath)) {
                unlink($uploadedImageAbsolutePath);
            }
        }
        error_log('Exercise database catalog update failed: ' . $e->getMessage());
        flash('danger', 'Změnu se nepodařilo uložit. Zkontrolujte oprávnění složky katalogu a zkuste to znovu.');
        redirect($catalogUrl . ($selectedId !== '' ? '?id=' . rawurlencode($selectedId) : '?new=1'));
    }
}

try {
    $catalog = exerciseDatabaseCatalogRead();
    if ($selectedId !== '') {
        foreach ($catalog as $item) {
            if ((string)($item['id'] ?? '') === $selectedId) {
                $selectedExercise = $item;
                break;
            }
        }
        if ($selectedExercise === null) {
            $pageError = 'Vybraný cvik nebyl v katalogu nalezen.';
        }
    }
} catch (RuntimeException $e) {
    error_log('Exercise database catalog read failed: ' . $e->getMessage());
    $pageError = 'Katalog nelze načíst. Ověřte, že je na serveru nahraný soubor data/exercise-database/exercises.json a že je složka zapisovatelná.';
}

$muscleOptions = [];
$equipmentOptions = [];
$levelOptions = [];
foreach ($catalog as $item) {
    $muscleOptions = array_merge($muscleOptions, (array)($item['primaryMuscles'] ?? []), (array)($item['secondaryMuscles'] ?? []));
    if (!empty($item['equipment'])) {
        $equipmentOptions[] = (string)$item['equipment'];
    }
    if (!empty($item['level'])) {
        $levelOptions[] = (string)$item['level'];
    }
}
$muscleOptions = array_values(array_unique($muscleOptions));
$equipmentOptions = array_values(array_unique($equipmentOptions));
$levelOptions = array_values(array_unique($levelOptions));
sort($muscleOptions, SORT_NATURAL | SORT_FLAG_CASE);
sort($equipmentOptions, SORT_NATURAL | SORT_FLAG_CASE);
sort($levelOptions, SORT_NATURAL | SORT_FLAG_CASE);

$formExercise = $selectedExercise ?? [];
$imagePaths = (array)($formExercise['images'] ?? []);
$imagePath = isset($imagePaths[0]) ? (string)$imagePaths[0] : '';
$imageUrl = '';
if (preg_match('~^([A-Za-z0-9_-]+)/([A-Za-z0-9_.-]+\.jpg)$~i', $imagePath, $imageParts)) {
    $imageUrl = BASE_URL . '/data/exercise-database/images/'
        . rawurlencode($imageParts[1]) . '/' . rawurlencode($imageParts[2]);
}

renderAdminHeader('Správa cviků v databázi');
?>

<div class="d-flex align-items-center justify-content-between flex-wrap gap-2 mb-4">
    <div>
        <h4 class="mb-0 fw-bold"><i class="fas fa-dumbbell me-2" style="color:#7c3aed"></i>Databáze cviků</h4>
        <p class="text-muted small mb-0">Samostatný katalog cviků včetně českých překladů a obrázků</p>
    </div>
</div>

<ul class="nav nav-tabs mb-4">
    <li class="nav-item"><a class="nav-link" href="<?= h(BASE_URL . '/admin/exercise_database.php') ?>">Přístupy trenérů</a></li>
    <li class="nav-item"><a class="nav-link active" href="<?= h($catalogUrl) ?>">Správa cviků</a></li>
</ul>

<?php if ($pageError !== ''): ?>
<div class="alert alert-danger"><?= h($pageError) ?></div>
<?php endif; ?>

<div class="card border-0 shadow-sm mb-4">
    <div class="card-header bg-dark text-white fw-semibold d-flex justify-content-between align-items-center gap-2">
        <span><?= $selectedExercise ? 'Upravit cvik' : 'Přidat cvik' ?></span>
        <?php if ($selectedExercise): ?>
        <a class="btn btn-sm btn-outline-light" href="<?= h($catalogUrl . '?new=1') ?>">Přidat nový</a>
        <?php endif; ?>
    </div>
    <div class="card-body">
        <p class="small text-muted">Změny se ukládají do samostatného lokálního katalogu, nikoli do původních cviků trenérů. Při nasazení musí mít PHP právo zápisu do složky <code>data/exercise-database</code>.</p>
        <form method="post" enctype="multipart/form-data" class="row g-3">
            <?= csrfField() ?>
            <input type="hidden" name="action" value="save">
            <input type="hidden" name="exercise_id" value="<?= h($formValue('exercise_id', (string)($formExercise['id'] ?? ''))) ?>">

            <div class="col-12 col-md-6">
                <label class="form-label fw-semibold" for="exercise-name">Název anglicky *</label>
                <input class="form-control" id="exercise-name" name="name" maxlength="255" required
                       value="<?= h($formValue('name', (string)($formExercise['name'] ?? ''))) ?>">
            </div>
            <div class="col-12 col-md-6">
                <label class="form-label fw-semibold" for="exercise-name-cs">Název česky</label>
                <input class="form-control" id="exercise-name-cs" name="name_cs" maxlength="255"
                       value="<?= h($formValue('name_cs', (string)($formExercise['nameCs'] ?? ''))) ?>">
            </div>
            <div class="col-12 col-md-6">
                <label class="form-label fw-semibold" for="exercise-primary-muscles">Hlavní svalové partie *</label>
                <input class="form-control" id="exercise-primary-muscles" name="primary_muscles" list="exercise-muscle-options"
                       placeholder="např. chest, triceps" required
                       value="<?= h($formValue('primary_muscles', implode(', ', (array)($formExercise['primaryMuscles'] ?? [])))) ?>">
                <datalist id="exercise-muscle-options"><?php foreach ($muscleOptions as $option): ?><option value="<?= h((string)$option) ?>"><?php endforeach; ?></datalist>
            </div>
            <div class="col-12 col-md-6">
                <label class="form-label fw-semibold" for="exercise-secondary-muscles">Vedlejší svalové partie</label>
                <input class="form-control" id="exercise-secondary-muscles" name="secondary_muscles" list="exercise-muscle-options"
                       placeholder="Oddělujte čárkou"
                       value="<?= h($formValue('secondary_muscles', implode(', ', (array)($formExercise['secondaryMuscles'] ?? [])))) ?>">
            </div>
            <div class="col-12 col-sm-6 col-lg-3">
                <label class="form-label fw-semibold" for="exercise-equipment">Vybavení</label>
                <input class="form-control" id="exercise-equipment" name="equipment" list="exercise-equipment-options"
                       value="<?= h($formValue('equipment', (string)($formExercise['equipment'] ?? ''))) ?>">
                <datalist id="exercise-equipment-options"><?php foreach ($equipmentOptions as $option): ?><option value="<?= h($option) ?>"><?php endforeach; ?></datalist>
            </div>
            <div class="col-12 col-sm-6 col-lg-3">
                <label class="form-label fw-semibold" for="exercise-level">Obtížnost</label>
                <input class="form-control" id="exercise-level" name="level" list="exercise-level-options"
                       value="<?= h($formValue('level', (string)($formExercise['level'] ?? ''))) ?>">
                <datalist id="exercise-level-options"><?php foreach ($levelOptions as $option): ?><option value="<?= h($option) ?>"><?php endforeach; ?></datalist>
            </div>
            <div class="col-12 col-sm-6 col-lg-2">
                <label class="form-label fw-semibold" for="exercise-force">Typ síly</label>
                <input class="form-control" id="exercise-force" name="force" maxlength="80"
                       value="<?= h($formValue('force', (string)($formExercise['force'] ?? ''))) ?>">
            </div>
            <div class="col-12 col-sm-6 col-lg-2">
                <label class="form-label fw-semibold" for="exercise-mechanic">Mechanika</label>
                <input class="form-control" id="exercise-mechanic" name="mechanic" maxlength="80"
                       value="<?= h($formValue('mechanic', (string)($formExercise['mechanic'] ?? ''))) ?>">
            </div>
            <div class="col-12 col-sm-6 col-lg-2">
                <label class="form-label fw-semibold" for="exercise-category">Kategorie</label>
                <input class="form-control" id="exercise-category" name="category" maxlength="80"
                       value="<?= h($formValue('category', (string)($formExercise['category'] ?? ''))) ?>">
            </div>
            <div class="col-12 col-lg-6">
                <label class="form-label fw-semibold" for="exercise-instructions">Postup anglicky</label>
                <textarea class="form-control" id="exercise-instructions" name="instructions" rows="8"
                          aria-describedby="instruction-help"><?= h($formValue('instructions', exerciseDatabaseCatalogFormatList((array)($formExercise['instructions'] ?? [])))) ?></textarea>
                <div class="form-text" id="instruction-help">Každý krok zadejte na samostatný řádek. Nový řádek uvnitř kroku zapište jako \n.</div>
            </div>
            <div class="col-12 col-lg-6">
                <label class="form-label fw-semibold" for="exercise-instructions-cs">Postup česky</label>
                <textarea class="form-control" id="exercise-instructions-cs" name="instructions_cs" rows="8"
                          aria-describedby="instruction-cs-help"><?= h($formValue('instructions_cs', exerciseDatabaseCatalogFormatList((array)($formExercise['instructionsCs'] ?? [])))) ?></textarea>
                <div class="form-text" id="instruction-cs-help">Každý český krok musí odpovídat jednomu anglickému.</div>
            </div>
            <div class="col-12 col-lg-6">
                <label class="form-label fw-semibold" for="exercise-image">Obrázek cviku (JPEG, max. 12 MB)</label>
                <input class="form-control" id="exercise-image" name="image" type="file" accept="image/jpeg">
                <?php if ($imageUrl !== ''): ?>
                <div class="d-flex align-items-center gap-3 mt-2">
                    <img src="<?= h($imageUrl) ?>" alt="" style="width:100px;height:75px;object-fit:cover" class="rounded border">
                    <label class="form-check-label"><input class="form-check-input me-1" type="checkbox" name="remove_image" value="1"<?= isset($formValues['remove_image']) ? ' checked' : '' ?>>Odebrat aktuální obrázek</label>
                </div>
                <?php endif; ?>
            </div>
            <div class="col-12">
                <button class="btn btn-primary" type="submit"><i class="fas fa-floppy-disk me-1"></i><?= $selectedExercise ? 'Uložit změny' : 'Přidat cvik' ?></button>
                <?php if ($selectedExercise): ?>
                <a class="btn btn-outline-secondary" href="<?= h($catalogUrl . '?new=1') ?>">Zrušit úpravu</a>
                <?php endif; ?>
            </div>
        </form>
    </div>
</div>

<div class="card border-0 shadow-sm">
    <div class="card-header bg-dark text-white fw-semibold">Cviky v katalogu (<?= count($catalog) ?>)</div>
    <div class="card-body border-bottom">
        <label class="form-label fw-semibold" for="exercise-catalog-search">Vyhledat cvik</label>
        <input type="search" class="form-control" id="exercise-catalog-search" placeholder="Název anglicky nebo česky…" autocomplete="off">
    </div>
    <div class="table-responsive" style="max-height:70vh">
        <table class="table table-hover align-middle mb-0" id="exercise-catalog-table">
            <thead class="table-light position-sticky top-0">
                <tr><th>Název anglicky</th><th>Název česky</th><th>Hlavní partie</th><th class="text-end">Akce</th></tr>
            </thead>
            <tbody>
                <?php foreach ($catalog as $item): ?>
                <tr data-exercise-search="<?= h(mb_strtolower(implode(' ', [
                    (string)($item['name'] ?? ''),
                    (string)($item['nameCs'] ?? ''),
                    implode(' ', (array)($item['primaryMuscles'] ?? [])),
                    implode(' ', (array)($item['secondaryMuscles'] ?? [])),
                ]))) ?>">
                    <td><?= h((string)($item['name'] ?? '')) ?></td>
                    <td><?= h((string)($item['nameCs'] ?? '')) ?></td>
                    <td><?= h(implode(', ', (array)($item['primaryMuscles'] ?? []))) ?></td>
                    <td class="text-end text-nowrap">
                        <a class="btn btn-sm btn-outline-primary" href="<?= h($catalogUrl . '?id=' . rawurlencode((string)($item['id'] ?? ''))) ?>">Upravit</a>
                        <form method="post" class="d-inline" onsubmit="return confirm('Opravdu chcete tento cvik odebrat z databáze cviků?')">
                            <?= csrfField() ?>
                            <input type="hidden" name="action" value="delete">
                            <input type="hidden" name="exercise_id" value="<?= h((string)($item['id'] ?? '')) ?>">
                            <button class="btn btn-sm btn-outline-danger" type="submit">Smazat</button>
                        </form>
                    </td>
                </tr>
                <?php endforeach; ?>
                <?php if (!$catalog): ?>
                <tr><td colspan="4" class="text-center text-muted py-4">V katalogu zatím nejsou žádné cviky.</td></tr>
                <?php endif; ?>
            </tbody>
        </table>
        <div id="exercise-catalog-empty" class="text-center text-muted py-4 d-none">Žádný cvik hledání neodpovídá.</div>
    </div>
</div>

<script>
document.getElementById('exercise-catalog-search').addEventListener('input', function () {
    var query = this.value.trim().toLocaleLowerCase('cs');
    var visibleCount = 0;
    document.querySelectorAll('#exercise-catalog-table tbody tr[data-exercise-search]').forEach(function (row) {
        var matches = row.getAttribute('data-exercise-search').toLocaleLowerCase('cs').includes(query);
        row.classList.toggle('d-none', !matches);
        if (matches) visibleCount++;
    });
    document.getElementById('exercise-catalog-empty').classList.toggle('d-none', visibleCount > 0);
});
</script>

<?php renderAdminFooter(); ?>
