<?php
require_once __DIR__ . '/includes/auth.php';
require_once __DIR__ . '/includes/functions.php';
require_once __DIR__ . '/includes/exercise_database_access.php';
require_once __DIR__ . '/includes/exercise_database_picker.php';
require_once __DIR__ . '/includes/workout_set_card.php';
require_once __DIR__ . '/includes/header.php';

requireLogin();

$coachId = getCurrentCoachId();
$pdo     = getDB();
$hasExerciseDatabaseAccess = exerciseDatabaseAccessIsEnabled($pdo, $coachId);
$error   = null;

$supportsArchiving = workoutSetArchivingEnabled();
$supportsArchivedAt = workoutSetsHasColumn('archived_at');
$supportsGlobalSets = workoutSetsHasColumn('is_global') && workoutSetsHasColumn('description');
$defaultTab = $supportsGlobalSets ? 'global' : 'mine';
$tabRaw = trim((string)($_GET['tab'] ?? $_POST['tab'] ?? $defaultTab));
$tab = in_array($tabRaw, ['global', 'mine'], true) ? $tabRaw : $defaultTab;
if (!$supportsGlobalSets && $tab === 'global') {
    $tab = 'mine';
}
$scopeRaw = trim((string)($_GET['scope'] ?? $_POST['scope'] ?? 'active'));
$scope = in_array($scopeRaw, ['active', 'archived', 'all'], true) ? $scopeRaw : 'active';
if (!$supportsArchiving) {
    $scope = 'all';
}

ensureFlexibleWorkoutSet($coachId);

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $action = trim((string)($_POST['action'] ?? ''));
    if (!verifyCsrf($_POST['csrf_token'] ?? '')) {
        $error = 'Neplatný bezpečnostní token.';
    } elseif (in_array($action, ['delete', 'archive', 'restore'], true)) {
        $setId = intParam($_POST, 'set_id');
        $stmt  = $pdo->prepare('SELECT id, name FROM workout_sets WHERE id = ? AND coach_id = ?');
        $stmt->execute([$setId, $coachId]);
        $setRow = $stmt->fetch();
        if ($setRow) {
            if ($action === 'archive' || $action === 'restore') {
                if (!$supportsArchiving) {
                    $error = 'Archivace tréninkových sad zatím není dostupná. Spusťte migrační skript scripts/migrate_workout_sets_archive.php.';
                } elseif ($action === 'archive' && ($setRow['name'] ?? '') === 'Flexibilní sada') {
                    $error = 'Flexibilní tréninkovou sadu nelze archivovat.';
                } else {
                    if ($action === 'archive') {
                        $archiveSql = 'UPDATE workout_sets SET is_active = 0';
                        if ($supportsArchivedAt) {
                            $archiveSql .= ', archived_at = NOW()';
                        }
                        $archiveSql .= ' WHERE id = ? AND coach_id = ?';
                        $pdo->prepare($archiveSql)->execute([$setId, $coachId]);
                        flash('success', 'Tréninková sada byla přesunuta do archivu.');
                        redirect(BASE_URL . '/sady.php?tab=mine&scope=active');
                    }

                    $restoreSql = 'UPDATE workout_sets SET is_active = 1';
                    if ($supportsArchivedAt) {
                        $restoreSql .= ', archived_at = NULL';
                    }
                    $restoreSql .= ' WHERE id = ? AND coach_id = ?';
                    $pdo->prepare($restoreSql)->execute([$setId, $coachId]);
                    flash('success', 'Tréninková sada byla obnovena mezi aktivní.');
                    redirect(BASE_URL . '/sady.php?tab=mine&scope=archived');
                }
            }

            if ($action === 'delete') {
            $stmt2 = $pdo->prepare('SELECT COUNT(*) FROM training_sessions WHERE workout_set_id = ?');
            $stmt2->execute([$setId]);
            if ((int)$stmt2->fetchColumn() > 0) {
                    $error = 'Tuto tréninkovou sadu nelze smazat, protože byla použita v tréninku. Můžete ji archivovat.';
            } else {
                $pdo->prepare('DELETE FROM workout_sets WHERE id = ? AND coach_id = ?')
                    ->execute([$setId, $coachId]);
                flash('success', 'Tréninková sada byla smazána.');
                    redirect(BASE_URL . '/sady.php?tab=mine&scope=' . urlencode($scope));
                }
            }
        }
    }
}

$activeSetCount = 0;
$archivedSetCount = 0;
if ($supportsArchiving) {
    $stmtCounts = $pdo->prepare(
        'SELECT
            SUM(CASE WHEN is_active = 1 THEN 1 ELSE 0 END) AS active_count,
            SUM(CASE WHEN is_active = 0 THEN 1 ELSE 0 END) AS archived_count
         FROM workout_sets
         WHERE coach_id = ?'
    );
    $stmtCounts->execute([$coachId]);
    $counts = $stmtCounts->fetch();
    $activeSetCount = (int)($counts['active_count'] ?? 0);
    $archivedSetCount = (int)($counts['archived_count'] ?? 0);
}

// Načtení tréninkových sad s cviky
$setsSql = 'SELECT ws.*,
            COUNT(wse.id) AS exercise_count,
            (SELECT COUNT(*) FROM training_sessions ts WHERE ts.workout_set_id = ws.id) AS session_count
     FROM workout_sets ws
     LEFT JOIN workout_set_exercises wse ON ws.id = wse.workout_set_id
    WHERE ' . ($supportsGlobalSets ? '(ws.coach_id = ? OR ws.is_global = 1)' : 'ws.coach_id = ?');
$setsParams = [$coachId];
if ($supportsArchiving) {
    if ($scope === 'active') {
        $setsSql .= ' AND ws.is_active = 1';
    } elseif ($scope === 'archived') {
        $setsSql .= ' AND ws.is_active = 0';
    }
}
$setsSql .= ' GROUP BY ws.id
    ORDER BY CASE WHEN ws.name = ? THEN 0 ELSE 1 END, ' . ($supportsGlobalSets ? 'ws.is_global DESC, ' : '') . 'ws.name';
$setsParams[] = 'Flexibilní sada';

$stmt = $pdo->prepare($setsSql);
$stmt->execute($setsParams);
$sets = $stmt->fetchAll();

$flexibleSet = null;
$globalSets = [];
$mySets = [];
foreach ($sets as $set) {
    if (($set['name'] ?? '') === 'Flexibilní sada') {
        $flexibleSet = $set;
    } elseif ($supportsGlobalSets && (int)($set['is_global'] ?? 0) === 1) {
        $globalSets[] = $set;
    } else {
        $mySets[] = $set;
    }
}

// Načtení cviků pro formulář
$stmtEx = $pdo->prepare('SELECT * FROM exercises WHERE (coach_id = ? OR is_global = 1) ORDER BY name');
$stmtEx->execute([$coachId]);
$exercises = $stmtEx->fetchAll();

$exerciseOptionsHtml = '';
foreach ($exercises as $ex) {
    $label = $ex['name'] . ($ex['is_global'] ? ' [Globální]' : ' [Vlastní]');
    $exerciseOptionsHtml .= sprintf(
        '<option value="%d" data-photo="%s" data-source="%s">%s</option>',
        (int)$ex['id'],
        h(photoUrl($ex['photo'] ?? null, 'exercises')),
        $ex['is_global'] ? 'global' : 'own',
        h($label)
    );
}
$canCreateSet = !empty($exercises) || $hasExerciseDatabaseAccess;

renderHeader('Tréninkové sady', false, true);
?>

<div class="d-flex justify-content-between align-items-center mb-4">
    <h2 class="mb-0"><i class="fas fa-layer-group me-2 text-warning"></i>Tréninkové sady</h2>
    <?php if ($canCreateSet): ?>
        <button class="btn btn-warning btn-sm fw-bold" data-bs-toggle="modal" data-bs-target="#addSetModal">
            <i class="fas fa-plus me-1"></i>Nová tréninková sada
        </button>
    <?php endif; ?>
</div>

<?php if ($supportsArchiving): ?>
    <div class="btn-group mb-3" role="group" aria-label="Filtr tréninkových sad">
        <a href="<?= BASE_URL ?>/sady.php?tab=<?= h($tab) ?>&amp;scope=active"
           class="btn btn-sm <?= $scope === 'active' ? 'btn-dark' : 'btn-outline-dark' ?>">
            Aktivní (<?= $activeSetCount ?>)
        </a>
        <a href="<?= BASE_URL ?>/sady.php?tab=<?= h($tab) ?>&amp;scope=archived"
           class="btn btn-sm <?= $scope === 'archived' ? 'btn-dark' : 'btn-outline-dark' ?>">
            Archiv (<?= $archivedSetCount ?>)
        </a>
        <a href="<?= BASE_URL ?>/sady.php?tab=<?= h($tab) ?>&amp;scope=all"
           class="btn btn-sm <?= $scope === 'all' ? 'btn-dark' : 'btn-outline-dark' ?>">
            Vše
        </a>
    </div>
<?php endif; ?>

<?php if ($error): ?>
    <div class="alert alert-danger"><?= h($error) ?></div>
<?php endif; ?>

<?php if (empty($exercises) && !$hasExerciseDatabaseAccess): ?>
    <div class="alert alert-warning">
        <i class="fas fa-exclamation-triangle me-2"></i>
        Nejprve přidejte <a href="<?= BASE_URL ?>/exercises.php" class="alert-link">cviky</a>,
        pak teprve můžete vytvářet tréninkové sady.
    </div>
<?php endif; ?>

<?php if ($flexibleSet): ?>
    <div class="row g-3 mb-4">
        <div class="col-md-6 col-xl-4">
            <?php renderWorkoutSetCard($pdo, $flexibleSet, $supportsArchiving, $supportsGlobalSets, $tab, $scope); ?>
        </div>
    </div>
<?php endif; ?>

<nav class="mb-3" aria-label="Kategorie tréninkových sad">
    <ul class="nav nav-tabs">
        <?php if ($supportsGlobalSets): ?>
        <li class="nav-item">
            <a class="nav-link <?= $tab === 'global' ? 'active' : '' ?>"
               href="<?= BASE_URL ?>/sady.php?tab=global&amp;scope=<?= h($scope) ?>"
               <?= $tab === 'global' ? 'aria-current="page"' : '' ?>>
                Tréninkové sady <span class="badge bg-secondary ms-1"><?= count($globalSets) ?></span>
            </a>
        </li>
        <?php endif; ?>
        <li class="nav-item">
            <a class="nav-link <?= $tab === 'mine' ? 'active' : '' ?>"
               href="<?= BASE_URL ?>/sady.php?tab=mine&amp;scope=<?= h($scope) ?>"
               <?= $tab === 'mine' ? 'aria-current="page"' : '' ?>>
                Moje tréninkové sady <span class="badge bg-secondary ms-1"><?= count($mySets) ?></span>
            </a>
        </li>
    </ul>
</nav>

<?php $tabSets = $tab === 'global' ? $globalSets : $mySets; ?>
<?php if (!$tabSets): ?>
    <div class="card border-0 shadow-sm">
        <div class="card-body text-center py-5">
            <div class="display-3 text-muted mb-3">📋</div>
            <?php if ($tab === 'global'): ?>
                <h4 class="text-muted">Zatím nejsou dostupné žádné globální tréninkové sady</h4>
            <?php else: ?>
                <h4 class="text-muted">Zatím nemáte žádné vlastní tréninkové sady</h4>
                <?php if ($canCreateSet): ?>
                    <button class="btn btn-warning fw-bold" data-bs-toggle="modal" data-bs-target="#addSetModal">
                        <i class="fas fa-plus me-1"></i>Vytvořit první tréninkovou sadu
                    </button>
                <?php endif; ?>
            <?php endif; ?>
        </div>
    </div>
<?php else: ?>
    <div class="row g-3">
        <?php foreach ($tabSets as $ws): ?>
            <div class="col-md-6 col-xl-4">
                <?php renderWorkoutSetCard($pdo, $ws, $supportsArchiving, $supportsGlobalSets, $tab, $scope); ?>
            </div>
        <?php endforeach; ?>
    </div>
<?php endif; ?>

<!-- Modal: Přidat tréninkovou sadu -->
<?php if ($canCreateSet): ?>
    <div class="modal fade" id="addSetModal" tabindex="-1">
        <div class="modal-dialog">
            <div class="modal-content">
                <form method="post" action="<?= BASE_URL ?>/sada_add.php" novalidate>
                    <?= csrfField() ?>
                    <div class="modal-header bg-dark text-white">
                        <h5 class="modal-title"><i class="fas fa-plus me-2 text-warning"></i>Nová tréninková sada</h5>
                        <button type="button" class="btn-close btn-close-white" data-bs-dismiss="modal"></button>
                    </div>
                    <div class="modal-body">
                        <div class="mb-3">
                            <label class="form-label fw-semibold">Název tréninkové sady <span class="text-danger">*</span></label>
                            <input type="text" name="name" class="form-control"
                                placeholder="např. Začátečník A, Push Day, Horní tělo..." required
                                aria-describedby="add-set-name-feedback" aria-invalid="false">
                            <div id="add-set-name-feedback" class="invalid-feedback" aria-live="polite">
                                Zadejte název tréninkové sady.
                            </div>
                        </div>
                        <div class="mb-2">
                            <label class="form-label fw-semibold">Cviky v tréninkové sadě</label>
                            <p class="text-muted small mb-2">Přidejte cviky v pořadí, v jakém se budou cvičit.</p>
                        </div>
                        <div id="exercise-slots">
                            <div class="exercise-slot mb-3 d-flex gap-2 align-items-start">
                                <span class="badge bg-warning text-dark mt-2">1.</span>
                                <div class="flex-grow-1">
                                    <select name="exercises[]" class="exercise-select">
                                        <option value="">– vyberte cvik –</option>
                                        <?= $exerciseOptionsHtml ?>
                                    </select>
                                    <input type="hidden" name="catalog_exercise_ids[]" value="">
                                    <input type="hidden" name="named_set_item_ids[]" value="">
                                    <div class="catalog-selection-label small text-success mt-1"></div>
                                    <?php if ($hasExerciseDatabaseAccess): ?>
                                        <button type="button" class="btn btn-outline-warning btn-sm mt-2" data-open-exercise-database-picker>
                                            <i class="fas fa-database me-1"></i>Vybrat z Databáze cviků
                                        </button>
                                    <?php endif; ?>
                                </div>
                                <button type="button" class="btn btn-outline-danger btn-sm remove-slot mt-1" style="display:none">
                                    <i class="fas fa-times"></i>
                                </button>
                            </div>
                        </div>
                        <div class="small text-muted mb-2">
                            <span class="badge text-bg-primary me-1">Globální</span> cvik superadmina &nbsp;
                            <span class="badge text-bg-secondary me-1">Vlastní</span> cvik trenéra
                        </div>
                        <button type="button" class="btn btn-outline-secondary btn-sm mt-1" id="add-slot-btn">
                            <i class="fas fa-plus me-1"></i>Přidat cvik
                        </button>
                    </div>
                    <div class="modal-footer">
                        <button type="button" class="btn btn-secondary" data-bs-dismiss="modal">Zrušit</button>
                        <button type="submit" class="btn btn-warning fw-bold">
                            <i class="fas fa-save me-1"></i>Vytvořit tréninkovou sadu
                        </button>
                    </div>
                </form>
            </div>
        </div>
    </div>

    <?php if ($hasExerciseDatabaseAccess) { renderExerciseDatabasePicker(); } ?>

    <script>
        const exerciseOptions = <?= json_encode($exerciseOptionsHtml, JSON_UNESCAPED_UNICODE) ?>;
        const hasExerciseDatabaseAccess = <?= $hasExerciseDatabaseAccess ? 'true' : 'false' ?>;

        function csThumb(photo, size) {
            if (photo) {
                return '<img src="' + photo + '" alt="" class="rounded border flex-shrink-0" style="width:' + size + 'px;height:' + size + 'px;object-fit:cover;">';
            }
            return '<div class="rounded border flex-shrink-0 d-flex align-items-center justify-content-center bg-light" style="width:' + size + 'px;height:' + size + 'px;"><i class="fas fa-dumbbell text-muted small"></i></div>';
        }

        function initCustomSelect(nativeSel) {
            const opts = Array.from(nativeSel.options);
            nativeSel.style.display = 'none';
            nativeSel.addEventListener('change', function() {
                var slot = nativeSel.closest('.exercise-slot');
                if (slot) {
                    slot.querySelector('[name="catalog_exercise_ids[]"]').value = '';
                    slot.querySelector('[name="named_set_item_ids[]"]').value = '';
                    slot.querySelector('.catalog-selection-label').textContent = '';
                }
            });

            const wrapper = document.createElement('div');
            wrapper.className = 'cs-wrapper position-relative';

            const trigger = document.createElement('div');
            trigger.className = 'cs-trigger form-control d-flex align-items-center gap-2';
            trigger.style.cssText = 'cursor:pointer;user-select:none;min-height:44px;';

            const panel = document.createElement('div');
            panel.style.cssText = 'position:absolute;top:calc(100% + 2px);left:0;right:0;z-index:9999;' +
                'background:#fff;border:1px solid #dee2e6;border-radius:.375rem;' +
                'box-shadow:0 4px 12px rgba(0,0,0,.12);display:none;flex-direction:column;max-height:300px;';

            const searchWrap = document.createElement('div');
            searchWrap.style.cssText = 'padding:8px;border-bottom:1px solid #e9ecef;flex-shrink:0;';
            const searchInput = document.createElement('input');
            searchInput.type = 'text';
            searchInput.className = 'form-control form-control-sm';
            searchInput.placeholder = 'Hledat cvik...';
            searchWrap.appendChild(searchInput);

            const optList = document.createElement('div');
            optList.style.cssText = 'overflow-y:auto;flex:1;';

            panel.appendChild(searchWrap);
            panel.appendChild(optList);

            function renderOpts(q) {
                optList.innerHTML = '';
                var found = 0;
                opts.forEach(function(opt) {
                    if (!opt.value) return;
                    var name = opt.text.replace(/\s\[(Globální|Vlastní)\]$/, '');
                    if (q && name.toLowerCase().indexOf(q.toLowerCase()) === -1) return;
                    found++;
                    var isGlobal = opt.dataset.source === 'global';
                    var photo = opt.dataset.photo || '';
                    var selected = String(opt.value) === String(nativeSel.value);
                    var item = document.createElement('div');
                    item.style.cssText = 'cursor:pointer;padding:8px 12px;display:flex;align-items:center;gap:10px;' +
                        (selected ? 'background:#e8f0fe;font-weight:600;' : '');
                    item.innerHTML = csThumb(photo, 36) +
                        '<span class="flex-grow-1 small">' + name + '</span>' +
                        '<span class="badge ' + (isGlobal ? 'text-bg-primary' : 'text-bg-secondary') + '">' + (isGlobal ? 'Globální' : 'Vlastní') + '</span>';
                    item.addEventListener('mouseenter', function() {
                        if (!selected) item.style.background = '#f8f9fa';
                    });
                    item.addEventListener('mouseleave', function() {
                        if (!selected) item.style.background = '';
                    });
                    item.addEventListener('click', function() {
                        nativeSel.value = opt.value;
                        nativeSel.dispatchEvent(new Event('change', { bubbles: true }));
                        updateTrigger();
                        closePanel();
                    });
                    optList.appendChild(item);
                });
                if (!found) optList.innerHTML = '<div style="padding:12px;text-align:center;color:#6c757d;font-size:.85em;">Žádné výsledky</div>';
            }

            function updateTrigger() {
                var sel = null;
                opts.forEach(function(o) {
                    if (String(o.value) === String(nativeSel.value) && o.value) sel = o;
                });
                if (sel) {
                    var name = sel.text.replace(/\s\[(Globální|Vlastní)\]$/, '');
                    var isGlobal = sel.dataset.source === 'global';
                    trigger.innerHTML = csThumb(sel.dataset.photo || '', 32) +
                        '<span class="fw-semibold small flex-grow-1">' + name + '</span>' +
                        '<span class="badge ' + (isGlobal ? 'text-bg-primary' : 'text-bg-secondary') + ' me-1">' + (isGlobal ? 'Globální' : 'Vlastní') + '</span>' +
                        '<i class="fas fa-chevron-down text-muted small"></i>';
                } else {
                    trigger.innerHTML = '<span class="text-muted flex-grow-1 small">– vyberte cvik –</span>' +
                        '<i class="fas fa-chevron-down text-muted small"></i>';
                }
            }
            nativeSel.addEventListener('change', updateTrigger);

            function openPanel() {
                renderOpts('');
                searchInput.value = '';
                panel.style.display = 'flex';
                setTimeout(function() {
                    searchInput.focus();
                }, 0);
            }

            function closePanel() {
                panel.style.display = 'none';
            }

            trigger.addEventListener('click', function(e) {
                e.stopPropagation();
                panel.style.display === 'none' ? openPanel() : closePanel();
            });
            searchInput.addEventListener('input', function() {
                renderOpts(searchInput.value);
            });
            searchInput.addEventListener('click', function(e) {
                e.stopPropagation();
            });
            document.addEventListener('click', closePanel);

            wrapper.appendChild(trigger);
            wrapper.appendChild(panel);
            nativeSel.parentNode.insertBefore(wrapper, nativeSel);
            updateTrigger();
        }

        document.getElementById('add-slot-btn').addEventListener('click', function() {
            var num = document.querySelectorAll('.exercise-slot').length + 1;
            var div = document.createElement('div');
            div.className = 'exercise-slot mb-3 d-flex gap-2 align-items-start';
            var sel = document.createElement('select');
            sel.name = 'exercises[]';
            sel.className = 'exercise-select';
            sel.innerHTML = '<option value="">– vyberte cvik –</option>' + exerciseOptions;
            var wrap = document.createElement('div');
            wrap.className = 'flex-grow-1';
            wrap.appendChild(sel);
            var catalogId = document.createElement('input');
            catalogId.type = 'hidden';
            catalogId.name = 'catalog_exercise_ids[]';
            wrap.appendChild(catalogId);
            var namedId = document.createElement('input');
            namedId.type = 'hidden';
            namedId.name = 'named_set_item_ids[]';
            wrap.appendChild(namedId);
            var selectedLabel = document.createElement('div');
            selectedLabel.className = 'catalog-selection-label small text-success mt-1';
            wrap.appendChild(selectedLabel);
            if (hasExerciseDatabaseAccess) {
                var catalogButton = document.createElement('button');
                catalogButton.type = 'button';
                catalogButton.className = 'btn btn-outline-warning btn-sm mt-2';
                catalogButton.setAttribute('data-open-exercise-database-picker', '');
                catalogButton.innerHTML = '<i class="fas fa-database me-1"></i>Vybrat z Databáze cviků';
                wrap.appendChild(catalogButton);
            }
            var badge = document.createElement('span');
            badge.className = 'badge bg-warning text-dark mt-2';
            badge.textContent = num + '.';
            var removeBtn = document.createElement('button');
            removeBtn.type = 'button';
            removeBtn.className = 'btn btn-outline-danger btn-sm remove-slot mt-1';
            removeBtn.innerHTML = '<i class="fas fa-times"></i>';
            div.appendChild(badge);
            div.appendChild(wrap);
            div.appendChild(removeBtn);
            document.getElementById('exercise-slots').appendChild(div);
            initCustomSelect(sel);
            updateRemoveButtons();
        });

        document.getElementById('exercise-slots').addEventListener('click', function(e) {
            if (e.target.closest('.remove-slot')) {
                e.target.closest('.exercise-slot').remove();
                renumberSlots();
                updateRemoveButtons();
            }
        });

        function renumberSlots() {
            document.querySelectorAll('.exercise-slot').forEach(function(slot, i) {
                slot.querySelector('.badge').textContent = (i + 1) + '.';
            });
        }

        function updateRemoveButtons() {
            var btns = document.querySelectorAll('.remove-slot');
            btns.forEach(function(b) {
                b.style.display = btns.length > 1 ? '' : 'none';
            });
        }

        document.querySelectorAll('.exercise-slot').forEach(function(slot) {
            initCustomSelect(slot.querySelector('.exercise-select'));
        });

        var addSetForm = document.querySelector('#addSetModal form');
        var setNameInput = addSetForm.querySelector('input[name="name"]');
        setNameInput.addEventListener('input', function() {
            if (setNameInput.value.trim() !== '') {
                setNameInput.classList.remove('is-invalid');
                setNameInput.setAttribute('aria-invalid', 'false');
            }
        });
        addSetForm.addEventListener('submit', function(event) {
            if (setNameInput.value.trim() === '') {
                event.preventDefault();
                setNameInput.classList.add('is-invalid');
                setNameInput.setAttribute('aria-invalid', 'true');
                setNameInput.focus();
            }
        });

        document.addEventListener('exercise-database:selected', function(event) {
            var trigger = event.detail.trigger;
            var exercise = event.detail.exercise;
            var slot = trigger && trigger.closest('.exercise-slot');
            if (!slot) return;
            var select = slot.querySelector('.exercise-select');
            select.value = '';
            select.dispatchEvent(new Event('change', { bubbles: true }));
            slot.querySelector('[name="catalog_exercise_ids[]"]').value = exercise.id;
            slot.querySelector('.catalog-selection-label').textContent =
                exercise.name + (exercise.nameCs && exercise.nameCs.trim() && exercise.nameCs.trim().toLocaleLowerCase() !== exercise.name.toLocaleLowerCase()
                    ? ' (' + exercise.nameCs.trim() + ')' : '');
            var visibleTrigger = select.parentNode.querySelector('.cs-trigger');
            if (visibleTrigger) visibleTrigger.innerHTML = '<span class="text-muted flex-grow-1 small">– vyberte cvik –</span><i class="fas fa-chevron-down text-muted small"></i>';
        });
    </script>
<?php endif; ?>

<?php renderFooter(); ?>