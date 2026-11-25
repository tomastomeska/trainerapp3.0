<?php
require_once __DIR__ . '/includes/auth.php';
require_once __DIR__ . '/includes/functions.php';
require_once __DIR__ . '/includes/header.php';
require_once __DIR__ . '/includes/health_questionnaire.php';
require_once __DIR__ . '/includes/exercise_database_access.php';
require_once __DIR__ . '/includes/exercise_database_picker.php';

requireLogin();

$coachId   = getCurrentCoachId();
$sessionId = intParam($_GET, 'id');
$pdo       = getDB();
$hasExerciseDatabaseAccess = exerciseDatabaseAccessIsEnabled($pdo, $coachId);
$trainingVenues = getTrainingVenuesForCoach((int)$coachId);

// Načtení session + ověření, že patří trenérovi
$stmt = $pdo->prepare(
    'SELECT ts.*, a.first_name, a.last_name, a.id AS athlete_id,
            ws.name AS set_name,
            (SELECT aw.weight_kg
             FROM athlete_weight_logs aw
             WHERE aw.athlete_id = a.id
             ORDER BY aw.measured_at DESC, aw.id DESC
             LIMIT 1) AS latest_weight_kg,
            (SELECT aw.measured_at
             FROM athlete_weight_logs aw
             WHERE aw.athlete_id = a.id
             ORDER BY aw.measured_at DESC, aw.id DESC
             LIMIT 1) AS latest_weight_measured_at
     FROM training_sessions ts
     JOIN athletes a ON ts.athlete_id = a.id
     JOIN workout_sets ws ON ts.workout_set_id = ws.id
    WHERE ts.id = ? AND a.coach_id = ? AND ts.deleted_by_coach_at IS NULL'
);
$stmt->execute([$sessionId, $coachId]);
$session = $stmt->fetch();

if (!$session) {
    flash('danger', 'Trénink nenalezen.');
    redirect(BASE_URL . '/dashboard.php');
}

$healthStatus = healthQuestionnaireFetchStatus($pdo, (int)$session['athlete_id']);
$healthTextClass = $healthStatus['state'] === 'ok'
    ? 'text-success'
    : ($healthStatus['state'] === 'warning' ? 'text-warning' : 'text-danger');

$stmtAvailableExercises = $pdo->prepare(
    'SELECT id, name, sport_type
     FROM exercises
     WHERE coach_id = ? OR is_global = 1
     ORDER BY name ASC'
);
$stmtAvailableExercises->execute([$coachId]);
$availableExercises = $stmtAvailableExercises->fetchAll();

// Načtení cviků v session snapshotu (fallback pro starší data)
$exercises = getSessionExercises($sessionId, (int)$session['workout_set_id']);

// Načtení existujících sérií pro každý cvik
$seriesByExercise = [];
$lastCompletedByExercise = [];
foreach ($exercises as $ex) {
    $exerciseKey = (int)($ex['session_exercise_id'] ?? 0) ?: (int)($ex['exercise_id'] ?? 0);
    $sourceExerciseId = (int)($ex['exercise_id'] ?? 0);
    $seriesByExercise[$exerciseKey] = !empty($ex['session_exercise_id'])
        ? getSeriesForSessionExercise($sessionId, (int)$ex['session_exercise_id'])
        : getSeriesForExercise($sessionId, $sourceExerciseId);
    $lastCompletedByExercise[$exerciseKey] = $sourceExerciseId > 0 ? getLastCompletedSeriesForExercise(
        (int)$session['athlete_id'],
        $sourceExerciseId,
        $sessionId
    ) : null;
}

renderHeader('Aktivní trénink', false, true);
?>

<div class="d-flex align-items-center mb-3 gap-3 page-header training-session-page-header">
    <a href="<?= BASE_URL ?>/athlete_detail.php?id=<?= (int)$session['athlete_id'] ?>" class="btn btn-outline-secondary btn-sm text-nowrap">
        <i class="fas fa-arrow-left me-1"></i>Zpět
    </a>
    <div>
        <h2 class="mb-0 fw-bold">
            <i class="fas fa-stopwatch me-2 text-warning"></i>
            <?= h($session['first_name'] . ' ' . $session['last_name']) ?>
        </h2>
        <div class="text-muted">
            <span class="badge bg-warning text-dark me-2 fs-6"><?= h($session['set_name']) ?></span>
            <?php if ($session['latest_weight_kg'] !== null): ?>
            <span class="badge bg-info text-dark me-2 fs-6">
                Poslední váha: <?= number_format((float)$session['latest_weight_kg'], 1, ',', '') ?> kg
                <?php if (!empty($session['latest_weight_measured_at'])): ?>
                    (<?= formatDate((string)$session['latest_weight_measured_at']) ?>)
                <?php endif; ?>
            </span>
            <?php endif; ?>
            <div class="mt-1 fw-semibold <?= h($healthTextClass) ?>">
                <i class="fas fa-heart-pulse me-1"></i><?= h((string)$healthStatus['label']) ?>
            </div>
            <div class="mt-1">
                <a href="<?= BASE_URL ?>/health_questionnaire_print.php?athlete_id=<?= (int)$session['athlete_id'] ?>" target="_blank" rel="noopener" class="btn btn-sm btn-outline-dark">
                    <i class="fas fa-file-medical me-1"></i>Náhled dotazníku
                </a>
            </div>
            Zahájeno: <?= formatDateTime($session['started_at']) ?>
        </div>
    </div>
    <div class="ms-auto d-flex gap-2 align-items-center flex-wrap justify-content-end training-session-header-actions">
        <?php if (!empty($availableExercises) || $hasExerciseDatabaseAccess): ?>
        <?php if (!empty($availableExercises)): ?>
        <div class="d-flex gap-2 align-items-center training-session-existing-actions">
            <select id="add-exercise-select" class="form-select form-select-sm">
                <option value="">Přidat cvik do tréninku...</option>
                <?php foreach ($availableExercises as $availableExercise): ?>
                <option value="<?= (int)$availableExercise['id'] ?>">
                    <?= h($availableExercise['name']) ?>
                    <?php
                    $exerciseTypeLabels = [
                        'standard' => 'Cvik',
                    ];
                    $label = $exerciseTypeLabels[$availableExercise['sport_type'] ?? 'standard'] ?? 'Cvik';
                    ?>
                    (<?= h($label) ?>)
                </option>
                <?php endforeach; ?>
            </select>
            <button type="button" class="btn btn-outline-warning btn-sm fw-bold" id="add-exercise-btn" onclick="addExerciseToSession(<?= $sessionId ?>)">
                <i class="fas fa-plus me-1"></i>Přidat cvik
            </button>
        </div>
        <?php endif; ?>
        <?php if ($hasExerciseDatabaseAccess): ?>
        <button type="button" class="btn btn-outline-warning btn-sm fw-bold" data-open-exercise-database-picker>
            <i class="fas fa-database me-1"></i>Přidat z Databáze cviků
        </button>
        <?php endif; ?>
        <?php if (!$session['completed_at']): ?>
        <button class="btn btn-success btn-lg fw-bold training-finish-btn" data-bs-toggle="modal" data-bs-target="#completeModal">
            <i class="fas fa-flag-checkered me-2"></i>Ukončit trénink
        </button>
        <?php endif; ?>
        <?php endif; ?>
    </div>
</div>

<?php if ($hasExerciseDatabaseAccess) { renderExerciseDatabasePicker(); } ?>

<?php if (empty($session['completed_at']) || $session['duration_centiseconds'] !== null): ?>
<div class="text-center mb-3<?= empty($session['completed_at']) ? ' training-timer-sticky' : '' ?>">
    <div class="training-elapsed-timer" id="trainingElapsedTimer"
         data-started-at-ms="<?= (int)(strtotime((string)$session['started_at']) * 1000) ?>"
         data-completed="<?= !empty($session['completed_at']) ? '1' : '0' ?>"
         data-duration-centiseconds="<?= (int)($session['duration_centiseconds'] ?? 0) ?>">
        <?= formatTrainingDuration(!empty($session['completed_at']) ? (int)($session['duration_centiseconds'] ?? 0) : trainingElapsedCentiseconds((string)$session['started_at'])) ?>
    </div>
    <?php endif; ?>
</div>

<?php if (empty($exercises)): ?>
<div class="alert alert-warning">Tréninková sada zatím neobsahuje žádné cviky. Přidejte první cvik pomocí pole nahoře.</div>
<?php else: ?>

<!-- Cviky -->
<div class="small text-muted mb-2">
    <i class="fas fa-grip-vertical me-1"></i>Pořadí cviků můžete změnit přetažením celé karty.
</div>
<div id="exercise-list" class="exercise-sort-list" data-session-id="<?= (int)$sessionId ?>">
<?php foreach ($exercises as $idx => $ex): ?>
<?php
$sourceExerciseId = (int)($ex['exercise_id'] ?? 0);
$exerciseKey = (int)($ex['session_exercise_id'] ?? 0) ?: $sourceExerciseId;
$ex['exercise_id'] = $exerciseKey;
$series = $seriesByExercise[$exerciseKey] ?? [];
?>
<?php $sportType = $ex['sport_type'] ?? 'standard'; ?>
<?php
$exerciseMode = ((int)($ex['is_timed'] ?? 0) === 1)
    ? 'timed'
    : (((int)($ex['is_timed'] ?? 0) === 2) ? 'distance' : (((int)($ex['is_timed'] ?? 0) === 3) ? 'distance_time' : 'standard'));
?>
<div class="card border-0 shadow-sm mb-4 exercise-sort-item"
     id="exercise-card-<?= $ex['exercise_id'] ?>"
     data-exercise-id="<?= (int)$ex['exercise_id'] ?>"
    data-is-timed="<?= ($exerciseMode === 'timed' || $exerciseMode === 'distance_time') ? '1' : '0' ?>"
    data-exercise-mode="<?= h($exerciseMode) ?>"
     draggable="true">
    <?php $lastCompleted = $lastCompletedByExercise[$ex['exercise_id']] ?? null; ?>
    <div class="card-header exercise-session-card-header bg-dark text-white">
        <div class="exercise-session-card-heading">
            <span class="badge bg-warning text-dark fs-5"><?= $ex['exercise_order'] ?></span>
            <span class="fw-bold fs-5 exercise-session-card-name"><?= h($ex['exercise_name']) ?></span>
            <?php if ($sportType !== 'standard'): ?>
            <span class="badge bg-info">
                <?php
                $typeLabels = [
                ];
                echo $typeLabels[$sportType] ?? 'Speciální';
                ?>
            </span>
            <?php endif; ?>
            <span class="badge bg-secondary" id="series-count-<?= $ex['exercise_id'] ?>">
                <?= count($series) ?> séri<?= count($series) === 1 ? 'e' : 'í' ?>
            </span>
        </div>
        <div class="exercise-session-card-controls<?= !empty($availableExercises) ? ' has-replacement' : '' ?>">
            <?php if (!empty($availableExercises)): ?>
            <select id="replace-exercise-select-<?= (int)$ex['exercise_id'] ?>" class="form-select form-select-sm">
                <option value="">Nahradit cvik...</option>
                <?php foreach ($availableExercises as $availableExercise): ?>
                <?php if ((int)$availableExercise['id'] === $sourceExerciseId) { continue; } ?>
                <option value="<?= (int)$availableExercise['id'] ?>"><?= h($availableExercise['name']) ?></option>
                <?php endforeach; ?>
            </select>
            <button type="button"
                    class="btn btn-outline-light btn-sm"
                    onclick="replaceExerciseInSession(this, <?= (int)$sessionId ?>, <?= (int)$ex['exercise_id'] ?>)">
                <i class="fas fa-right-left me-1"></i>Nahradit
            </button>
            <?php endif; ?>
            <button type="button"
                    class="btn btn-outline-danger btn-sm"
                    onclick="removeExerciseFromSession(this, <?= (int)$sessionId ?>, <?= (int)$ex['exercise_id'] ?>, <?= htmlspecialchars(json_encode((string)$ex['exercise_name'], JSON_HEX_QUOT | JSON_HEX_APOS), ENT_QUOTES, 'UTF-8') ?>)">
                <i class="fas fa-trash me-1"></i>Odebrat
            </button>
        </div>
    </div>
    <div class="card-body p-0">
        <?php if ($exerciseMode === 'timed'): ?>
        <!-- Časový formulář -->
        <div class="table-responsive">
            <table class="table table-bordered mb-0 align-middle text-center" id="series-table-<?= $ex['exercise_id'] ?>">
                <thead class="table-light">
                    <tr>
                        <th style="width:50px">#</th>
                        <th>Čas</th>
                        <th>Váha náčiní&nbsp;<small class="text-muted">(kg)</small></th>
                        <th style="width:60px"></th>
                    </tr>
                </thead>
                <tbody id="series-body-<?= $ex['exercise_id'] ?>">
                    <?php foreach ($series as $s): ?>
                    <tr id="series-row-<?= $s['id'] ?>"
                        data-exercise-id="<?= $ex['exercise_id'] ?>"
                        data-is-timed="1"
                        data-exercise-mode="timed"
                        data-weight="<?= (float)$s['weight'] ?>"
                        data-equipment-weight="<?= (float)($s['equipment_weight'] ?? 0) ?>"
                        data-reps="0"
                        data-assist="0"
                        data-duration-seconds="<?= (int)($s['duration_seconds'] ?? 0) ?>"
                        data-distance-meters="0">
                        <td class="fw-bold text-muted"><?= $s['series_order'] ?></td>
                        <td class="fw-bold"><?= !empty($s['duration_seconds']) ? formatSeriesDuration((int)$s['duration_seconds']) : '–' ?></td>
                        <td class="fw-bold">
                            <?php $timedLoad = (float)$s['weight'] + (float)($s['equipment_weight'] ?? 0); ?>
                            <?= $timedLoad > 0 ? number_format($timedLoad, 1, ',', '') . ' kg' : '–' ?>
                        </td>
                        <td>
                            <button class="btn btn-outline-secondary btn-sm me-1"
                                    onclick="openSeriesEditModal(this)"
                                    title="Upravit sérii">
                                <i class="fas fa-pen"></i>
                            </button>
                            <button class="btn btn-outline-danger btn-sm"
                                    onclick="deleteSeries(<?= $s['id'] ?>, <?= $ex['exercise_id'] ?>)"
                                    title="Smazat sérii">
                                <i class="fas fa-times"></i>
                            </button>
                        </td>
                    </tr>
                    <?php endforeach; ?>
                </tbody>
            </table>
        </div>
        <?php elseif ($exerciseMode === 'distance'): ?>
        <!-- Vzdálenostní formulář -->
        <div class="table-responsive">
            <table class="table table-bordered mb-0 align-middle text-center" id="series-table-<?= $ex['exercise_id'] ?>">
                <thead class="table-light">
                    <tr>
                        <th style="width:50px">#</th>
                        <th>Vzdálenost <small class="text-muted">(m)</small></th>
                        <th>Váha celkem <small class="text-muted">(kg)</small></th>
                        <th style="width:60px"></th>
                    </tr>
                </thead>
                <tbody id="series-body-<?= $ex['exercise_id'] ?>">
                    <?php foreach ($series as $s): ?>
                    <?php $distanceMeters = max(0, (int)($s['reps'] ?? 0)); ?>
                    <tr id="series-row-<?= $s['id'] ?>"
                        data-exercise-id="<?= $ex['exercise_id'] ?>"
                        data-is-timed="0"
                        data-exercise-mode="distance"
                        data-weight="<?= (float)$s['weight'] ?>"
                        data-equipment-weight="<?= (float)($s['equipment_weight'] ?? 0) ?>"
                        data-reps="<?= $distanceMeters ?>"
                        data-assist="0"
                        data-duration-seconds="0"
                        data-distance-meters="<?= $distanceMeters ?>">
                        <td class="fw-bold text-muted"><?= $s['series_order'] ?></td>
                        <td class="fw-bold"><?= $distanceMeters > 0 ? number_format($distanceMeters, 0, ',', ' ') : '–' ?></td>
                        <td class="fw-bold"><?= ((float)$s['weight'] + (float)($s['equipment_weight'] ?? 0)) > 0 ? number_format((float)$s['weight'] + (float)($s['equipment_weight'] ?? 0), 1, ',', '') : '–' ?></td>
                        <td>
                            <button class="btn btn-outline-secondary btn-sm me-1"
                                    onclick="openSeriesEditModal(this)"
                                    title="Upravit sérii">
                                <i class="fas fa-pen"></i>
                            </button>
                            <button class="btn btn-outline-danger btn-sm"
                                    onclick="deleteSeries(<?= $s['id'] ?>, <?= $ex['exercise_id'] ?>)"
                                    title="Smazat sérii">
                                <i class="fas fa-times"></i>
                            </button>
                        </td>
                    </tr>
                    <?php endforeach; ?>
                </tbody>
            </table>
        </div>
        <?php elseif ($exerciseMode === 'distance_time'): ?>
        <!-- Vzdálenost + čas -->
        <div class="table-responsive">
            <table class="table table-bordered mb-0 align-middle text-center" id="series-table-<?= $ex['exercise_id'] ?>">
                <thead class="table-light">
                    <tr>
                        <th style="width:50px">#</th>
                        <th>Vzdálenost <small class="text-muted">(m)</small></th>
                        <th>Čas</th>
                        <th>Váha celkem <small class="text-muted">(kg)</small></th>
                        <th style="width:60px"></th>
                    </tr>
                </thead>
                <tbody id="series-body-<?= $ex['exercise_id'] ?>">
                    <?php foreach ($series as $s): ?>
                    <?php $distanceMeters = max(0, (int)($s['reps'] ?? 0)); ?>
                    <tr id="series-row-<?= $s['id'] ?>"
                        data-exercise-id="<?= $ex['exercise_id'] ?>"
                        data-is-timed="1"
                        data-exercise-mode="distance_time"
                        data-weight="<?= (float)$s['weight'] ?>"
                        data-equipment-weight="<?= (float)($s['equipment_weight'] ?? 0) ?>"
                        data-reps="<?= $distanceMeters ?>"
                        data-assist="0"
                        data-duration-seconds="<?= (int)($s['duration_seconds'] ?? 0) ?>"
                        data-distance-meters="<?= $distanceMeters ?>">
                        <td class="fw-bold text-muted"><?= $s['series_order'] ?></td>
                        <td class="fw-bold"><?= $distanceMeters > 0 ? number_format($distanceMeters, 0, ',', ' ') : '–' ?></td>
                        <td class="fw-bold"><?= !empty($s['duration_seconds']) ? formatSeriesDuration((int)$s['duration_seconds']) : '–' ?></td>
                        <td class="fw-bold"><?= ((float)$s['weight'] + (float)($s['equipment_weight'] ?? 0)) > 0 ? number_format((float)$s['weight'] + (float)($s['equipment_weight'] ?? 0), 1, ',', '') : '–' ?></td>
                        <td>
                            <button class="btn btn-outline-secondary btn-sm me-1"
                                    onclick="openSeriesEditModal(this)"
                                    title="Upravit sérii">
                                <i class="fas fa-pen"></i>
                            </button>
                            <button class="btn btn-outline-danger btn-sm"
                                    onclick="deleteSeries(<?= $s['id'] ?>, <?= $ex['exercise_id'] ?>)"
                                    title="Smazat sérii">
                                <i class="fas fa-times"></i>
                            </button>
                        </td>
                    </tr>
                    <?php endforeach; ?>
                </tbody>
            </table>
        </div>
        <?php else: ?>
        <!-- Standardní formulář (váha, opakování, dopomoc) -->
        <div class="table-responsive">
            <table class="table table-bordered mb-0 align-middle text-center series-records-table no-mobile-stack" id="series-table-<?= $ex['exercise_id'] ?>">
                <thead class="table-light">
                    <tr>
                        <th style="width:50px">#</th>
                        <th>Váha&nbsp;<small class="text-muted">(kg)</small></th>
                        <th>Opakování</th>
                        <th>Dopomoc</th>
                        <th style="width:60px"></th>
                    </tr>
                </thead>
                <tbody id="series-body-<?= $ex['exercise_id'] ?>">
                    <?php foreach ($series as $s): ?>
                    <tr id="series-row-<?= $s['id'] ?>"
                        data-exercise-id="<?= $ex['exercise_id'] ?>"
                        data-is-timed="0"
                        data-exercise-mode="standard"
                        data-weight="<?= (float)$s['weight'] ?>"
                        data-equipment-weight="<?= (float)($s['equipment_weight'] ?? 0) ?>"
                        data-reps="<?= (int)$s['reps'] ?>"
                        data-assist="<?= (int)$s['assistance_reps'] ?>"
                        data-duration-seconds="0"
                        data-distance-meters="0">
                        <td class="fw-bold text-muted"><?= $s['series_order'] ?></td>
                        <td class="fw-bold"><?= ((float)$s['weight'] + (float)($s['equipment_weight'] ?? 0)) > 0 ? number_format((float)$s['weight'] + (float)($s['equipment_weight'] ?? 0), 1, ',', '') : '–' ?></td>
                        <td><?= $s['reps'] ?: '–' ?></td>
                        <td>
                            <?php if ($s['assistance_reps'] > 0): ?>
                            <span class="badge bg-warning text-dark"><?= $s['assistance_reps'] ?></span>
                            <?php else: ?>
                            –
                            <?php endif; ?>
                        </td>
                        <td>
                            <button class="btn btn-outline-secondary btn-sm me-1"
                                    onclick="openSeriesEditModal(this)"
                                    title="Upravit sérii">
                                <i class="fas fa-pen"></i>
                            </button>
                            <button class="btn btn-outline-danger btn-sm"
                                    onclick="deleteSeries(<?= $s['id'] ?>, <?= $ex['exercise_id'] ?>)"
                                    title="Smazat sérii">
                                <i class="fas fa-times"></i>
                            </button>
                        </td>
                    </tr>
                    <?php endforeach; ?>
                </tbody>
            </table>
        </div>
        <?php endif; ?>

        <div class="p-3 border-top bg-light">
            <?php if ($lastCompleted): ?>
            <div class="previous-exercise-session mb-3">
                <?php $lastCompletedSeriesCount = count($lastCompleted['series']); ?>
                <button class="previous-exercise-session__toggle collapsed" type="button"
                        data-bs-toggle="collapse"
                        data-bs-target="#previous-exercise-session-<?= (int)$ex['exercise_id'] ?>"
                        aria-expanded="false"
                        aria-controls="previous-exercise-session-<?= (int)$ex['exercise_id'] ?>">
                    <span class="previous-exercise-session__toggle-main">
                        <span class="previous-exercise-session__toggle-title">
                            <i class="fas fa-history me-1"></i>Poslední trénink cviku
                        </span>
                        <span class="previous-exercise-session__toggle-meta">
                            <?= formatDateTime($lastCompleted['session']['completed_at']) ?>
                            <span class="mx-1">|</span>
                            <?= h($lastCompleted['session']['set_name']) ?>
                        </span>
                    </span>
                    <span class="previous-exercise-session__toggle-side">
                        <span class="badge bg-light text-dark border">
                            <?= $lastCompletedSeriesCount ?> <?= $lastCompletedSeriesCount === 1 ? 'série' : ($lastCompletedSeriesCount < 5 ? 'série' : 'sérií') ?>
                        </span>
                        <i class="fas fa-chevron-down" aria-hidden="true"></i>
                    </span>
                </button>
                <div class="collapse" id="previous-exercise-session-<?= (int)$ex['exercise_id'] ?>">
                <div class="previous-exercise-session__series-list mt-2">
                    <?php foreach ($lastCompleted['series'] as $prev): ?>
                    <?php $previousWeight = (float)$prev['weight'] + (float)($prev['equipment_weight'] ?? 0); ?>
                    <span class="previous-exercise-session__series">
                        <strong>#<?= (int)$prev['series_order'] ?></strong>
                        <?php if ($exerciseMode === 'timed'): ?>
                        <span><?= !empty($prev['duration_seconds']) ? formatSeriesDuration((int)$prev['duration_seconds']) : '–' ?></span>
                        <span><?= number_format($previousWeight, 1, ',', '') ?> kg</span>
                        <?php elseif ($exerciseMode === 'distance'): ?>
                        <span><?= (int)($prev['reps'] ?? 0) > 0 ? number_format((int)$prev['reps'], 0, ',', ' ') . ' m' : '–' ?></span>
                        <span><?= number_format($previousWeight, 1, ',', '') ?> kg</span>
                        <?php elseif ($exerciseMode === 'distance_time'): ?>
                        <span><?= (int)($prev['reps'] ?? 0) > 0 ? number_format((int)$prev['reps'], 0, ',', ' ') . ' m' : '–' ?></span>
                        <span><?= !empty($prev['duration_seconds']) ? formatSeriesDuration((int)$prev['duration_seconds']) : '–' ?></span>
                        <span><?= number_format($previousWeight, 1, ',', '') ?> kg</span>
                        <?php else: ?>
                        <span><?= number_format($previousWeight, 1, ',', '') ?> kg</span>
                        <span>× <?= (int)$prev['reps'] ?></span>
                        <?php if ((int)$prev['assistance_reps'] > 0): ?>
                        <span class="previous-exercise-session__assistance">+<?= (int)$prev['assistance_reps'] ?> dop.</span>
                        <?php endif; ?>
                        <?php endif; ?>
                    </span>
                    <?php endforeach; ?>
                </div>
                </div>
            </div>
            <?php endif; ?>
            <?php if ($sportType === 'standard' && $exerciseMode === 'standard'): ?>
            <!-- Formulář pro přidání série (inline) -->
            <div class="add-series-row" id="add-series-form-<?= $ex['exercise_id'] ?>">
                <div>
                    <label class="form-label small fw-semibold mb-1">Váha (kg)</label>
                    <input type="number" step="0.5" min="0" max="999"
                           class="form-control form-control-sm series-weight"
                           id="weight-<?= $ex['exercise_id'] ?>"
                           placeholder="80" style="width:90px">
                </div>
                <div>
                    <label class="form-label small fw-semibold mb-1">Opakování</label>
                    <input type="number" step="1" min="0" max="999"
                           class="form-control form-control-sm series-reps"
                           id="reps-<?= $ex['exercise_id'] ?>"
                           placeholder="10" style="width:90px">
                </div>
                <div>
                    <label class="form-label small fw-semibold mb-1">Dopomoc</label>
                    <input type="number" step="1" min="0" max="999"
                           class="form-control form-control-sm series-assist"
                           id="assist-<?= $ex['exercise_id'] ?>"
                           placeholder="0" style="width:80px">
                </div>
                <div>
                    <label class="form-label small fw-semibold mb-1">Váha náčiní (kg)</label>
                    <input type="number" step="0.5" min="0" max="999"
                           class="form-control form-control-sm series-equipment-weight"
                           id="equipment-weight-<?= $ex['exercise_id'] ?>"
                           placeholder="10" style="width:120px">
                    <div class="form-text small">Bude přičteno k celkové váze.</div>
                </div>
                <div class="mb-0" style="padding-top:22px">
                    <button type="button"
                            class="btn btn-warning fw-bold"
                            onclick="addSeries(this, <?= $ex['exercise_id'] ?>, <?= $sessionId ?>)">
                        <i class="fas fa-plus me-1"></i>Přidat sérii
                    </button>
                </div>
            </div>
            <?php elseif ($exerciseMode === 'timed'): ?>
            <!-- Formulář pro časový cvik -->
            <div class="add-series-row" id="add-series-form-<?= $ex['exercise_id'] ?>">
                <div>
                    <label class="form-label small fw-semibold mb-1">Čas</label>
                    <div class="d-flex align-items-center gap-1">
                        <select class="form-select form-select-sm" id="time-min-<?= $ex['exercise_id'] ?>" style="width:85px">
                            <?php for ($m = 0; $m <= 60; $m++): ?>
                            <option value="<?= $m ?>"><?= sprintf('%02d', $m) ?> min</option>
                            <?php endfor; ?>
                        </select>
                        <select class="form-select form-select-sm" id="time-sec-<?= $ex['exercise_id'] ?>" style="width:85px">
                            <?php for ($s = 0; $s <= 60; $s++): ?>
                            <option value="<?= $s ?>"><?= sprintf('%02d', $s) ?> s</option>
                            <?php endfor; ?>
                        </select>
                    </div>
                </div>
                <div>
                    <label class="form-label small fw-semibold mb-1">Váha náčiní (kg)</label>
                    <input type="number" step="0.5" min="0" max="999"
                           class="form-control form-control-sm series-equipment-weight"
                           id="equipment-weight-<?= $ex['exercise_id'] ?>"
                           placeholder="10" style="width:120px">
                    <div class="form-text small">Volitelné, bude přičteno k celkové váze.</div>
                </div>
                <div class="mb-0" style="padding-top:22px">
                    <button type="button"
                            class="btn btn-warning fw-bold"
                            onclick="addSeries(this, <?= $ex['exercise_id'] ?>, <?= $sessionId ?>)">
                        <i class="fas fa-plus me-1"></i>Přidat sérii
                    </button>
                </div>
            </div>
            <?php elseif ($exerciseMode === 'distance'): ?>
            <!-- Formulář pro vzdálenostní cvik -->
            <div class="add-series-row" id="add-series-form-<?= $ex['exercise_id'] ?>">
                <div>
                    <label class="form-label small fw-semibold mb-1">Vzdálenost (m)</label>
                    <input type="number" step="1" min="0" max="99999"
                           class="form-control form-control-sm series-distance"
                           id="distance-<?= $ex['exercise_id'] ?>"
                           placeholder="200" style="width:110px">
                </div>
                <div>
                    <label class="form-label small fw-semibold mb-1">Váha (kg)</label>
                    <input type="number" step="0.5" min="0" max="999"
                           class="form-control form-control-sm series-weight"
                           id="weight-<?= $ex['exercise_id'] ?>"
                           placeholder="0" style="width:90px">
                </div>
                <div>
                    <label class="form-label small fw-semibold mb-1">Váha náčiní (kg)</label>
                    <input type="number" step="0.5" min="0" max="999"
                           class="form-control form-control-sm series-equipment-weight"
                           id="equipment-weight-<?= $ex['exercise_id'] ?>"
                           placeholder="10" style="width:120px">
                    <div class="form-text small">Volitelné, bude přičteno k celkové váze.</div>
                </div>
                <div class="mb-0" style="padding-top:22px">
                    <button type="button"
                            class="btn btn-warning fw-bold"
                            onclick="addSeries(this, <?= $ex['exercise_id'] ?>, <?= $sessionId ?>)">
                        <i class="fas fa-plus me-1"></i>Přidat sérii
                    </button>
                </div>
            </div>
            <?php elseif ($exerciseMode === 'distance_time'): ?>
            <!-- Formulář pro vzdálenost + čas -->
            <div class="add-series-row" id="add-series-form-<?= $ex['exercise_id'] ?>">
                <div>
                    <label class="form-label small fw-semibold mb-1">Vzdálenost (m)</label>
                    <input type="number" step="1" min="0" max="99999"
                           class="form-control form-control-sm series-distance"
                           id="distance-<?= $ex['exercise_id'] ?>"
                           placeholder="200" style="width:110px">
                </div>
                <div>
                    <label class="form-label small fw-semibold mb-1">Čas</label>
                    <div class="d-flex align-items-center gap-1">
                        <select class="form-select form-select-sm" id="time-min-<?= $ex['exercise_id'] ?>" style="width:85px">
                            <?php for ($m = 0; $m <= 60; $m++): ?>
                            <option value="<?= $m ?>"><?= sprintf('%02d', $m) ?> min</option>
                            <?php endfor; ?>
                        </select>
                        <select class="form-select form-select-sm" id="time-sec-<?= $ex['exercise_id'] ?>" style="width:85px">
                            <?php for ($s = 0; $s <= 60; $s++): ?>
                            <option value="<?= $s ?>"><?= sprintf('%02d', $s) ?> s</option>
                            <?php endfor; ?>
                        </select>
                    </div>
                </div>
                <div>
                    <label class="form-label small fw-semibold mb-1">Váha (kg)</label>
                    <input type="number" step="0.5" min="0" max="999"
                           class="form-control form-control-sm series-weight"
                           id="weight-<?= $ex['exercise_id'] ?>"
                           placeholder="0" style="width:90px">
                </div>
                <div>
                    <label class="form-label small fw-semibold mb-1">Váha náčiní (kg)</label>
                    <input type="number" step="0.5" min="0" max="999"
                           class="form-control form-control-sm series-equipment-weight"
                           id="equipment-weight-<?= $ex['exercise_id'] ?>"
                           placeholder="10" style="width:120px">
                    <div class="form-text small">Volitelné, bude přičteno k celkové váze.</div>
                </div>
                <div class="mb-0" style="padding-top:22px">
                    <button type="button"
                            class="btn btn-warning fw-bold"
                            onclick="addSeries(this, <?= $ex['exercise_id'] ?>, <?= $sessionId ?>)">
                        <i class="fas fa-plus me-1"></i>Přidat sérii
                    </button>
                </div>
            </div>
            <?php endif; ?>
        </div>
    </div>
</div>
<?php endforeach; ?>
</div>

<!-- Tlačítko ukončit trénink dole -->
<?php if (!$session['completed_at']): ?>
<div class="text-center my-4">
    <button class="btn btn-success btn-lg fw-bold px-5"
            data-bs-toggle="modal" data-bs-target="#completeModal">
        <i class="fas fa-flag-checkered me-2"></i>Ukončit trénink
    </button>
</div>
<?php endif; ?>

<?php endif; ?>

<!-- Modal: Ukončit trénink -->
<div class="modal fade" id="completeModal" tabindex="-1">
    <div class="modal-dialog">
        <div class="modal-content">
            <form method="post" action="<?= BASE_URL ?>/training_complete.php" enctype="multipart/form-data">
                <?= csrfField() ?>
                <input type="hidden" name="session_id" value="<?= $sessionId ?>">
                <div class="modal-header bg-success text-white">
                    <h5 class="modal-title">
                        <i class="fas fa-flag-checkered me-2"></i>Ukončit trénink
                    </h5>
                    <button type="button" class="btn-close btn-close-white" data-bs-dismiss="modal"></button>
                </div>
                <div class="modal-body">
                    <p class="text-muted">Chcete ukončit trénink?</p>
                    <div class="mb-3">
                        <label class="form-label fw-semibold" for="duration-minutes">Celková doba tréninku</label>
                        <?php $durationCentiseconds = trainingElapsedCentiseconds((string)$session['started_at']); ?>
                        <div class="input-group">
                            <input type="number" class="form-control" id="duration-minutes" name="duration_minutes" min="0" max="999999" value="<?= intdiv($durationCentiseconds, 6000) ?>" required aria-label="Minuty">
                            <span class="input-group-text">min</span>
                            <input type="number" class="form-control" id="duration-seconds" name="duration_seconds" min="0" max="59" value="<?= intdiv($durationCentiseconds % 6000, 100) ?>" required aria-label="Sekundy">
                            <span class="input-group-text">s</span>
                        </div>
                        <div class="form-text">Čas se předvyplní podle časomíry a před uložením ho můžete upravit.</div>
                    </div>
                    <div class="mb-3">
                        <label class="form-label fw-semibold">
                            <i class="fas fa-map-marker-alt me-1"></i>Místo tréninku
                            <small class="text-muted">(volitelné)</small>
                        </label>
                        <?php
                        $currentLocation = (string)($session['location'] ?? '');
                        $knownVenueNames = array_map(static fn(array $venue): string => (string)$venue['name'], $trainingVenues);
                        $isCustomLocation = $currentLocation !== '' && !in_array($currentLocation, $knownVenueNames, true);
                        ?>
                        <select class="form-select mb-2" id="complete-location-select">
                            <option value="">- Bez místa -</option>
                            <?php foreach ($trainingVenues as $venue): ?>
                            <?php $venueName = (string)$venue['name']; ?>
                            <option value="<?= h($venueName) ?>" <?= $venueName === $currentLocation ? 'selected' : '' ?>>
                                <?= h($venueName) ?><?= !empty($venue['address']) ? ' - ' . h((string)$venue['address']) : '' ?>
                            </option>
                            <?php endforeach; ?>
                            <option value="__custom__" <?= $isCustomLocation ? 'selected' : '' ?>>Jiné místo (zadat ručně)</option>
                        </select>
                        <input type="text" name="location" class="form-control"
                               id="complete-location-input"
                               value="<?= h($currentLocation) ?>"
                               placeholder="Napište nové místo..."
                               <?= $isCustomLocation ? '' : 'readonly' ?>>
                        <div class="form-text">Vyberte sportoviště ze seznamu, nebo zvolte „Jiné místo" a napište vlastní.</div>
                    </div>
                    <div class="mb-2">
                        <label class="form-label fw-semibold">Poznámka <small class="text-muted">(volitelné)</small></label>
                        <textarea name="notes" class="form-control" rows="2"
                                  placeholder="Celkové hodnocení tréninku..."></textarea>
                    </div>
                    <div class="mb-2 mt-3">
                        <label class="form-label fw-semibold">
                            <i class="fas fa-camera me-1"></i>Fotografie z tréninku
                            <small class="text-muted">(volitelné)</small>
                        </label>
                        <div class="d-flex flex-wrap gap-2 mb-2">
                            <input type="file"
                                   id="cameraCaptureInput"
                                   class="d-none"
                                   accept="image/*"
                                   capture="environment"
                                   onchange="collectTrainingPhotos(this.files)">
                            <label for="cameraCaptureInput" class="btn btn-outline-warning btn-sm mb-0">
                                <i class="fas fa-camera me-1"></i>Vyfotit
                            </label>

                            <input type="file"
                                   id="gallerySelectInput"
                                   class="d-none"
                                   accept="image/*"
                                   multiple
                                   onchange="collectTrainingPhotos(this.files)">
                            <label for="gallerySelectInput" class="btn btn-outline-secondary btn-sm mb-0">
                                <i class="fas fa-images me-1"></i>Vybrat z galerie
                            </label>
                        </div>

                        <!-- Skutečný submit input s nasbíranými soubory -->
                        <input type="file"
                               id="trainingPhotosCollector"
                               name="training_photos[]"
                               class="d-none"
                               accept="image/*"
                               multiple>

                        <div class="form-text">
                            Na mobilu/tabletu můžete fotky postupně přidávat: vyfotit i vybrat z galerie.
                            Podporováno JPG, PNG, GIF, WEBP (max 8 MB na soubor).
                        </div>
                            <div id="training-photo-summary" class="small text-muted mt-2">Zatím nejsou vybrané žádné fotky.</div>
                            <div id="training-photo-previews" class="d-flex flex-wrap gap-2 mt-2"></div>
                    </div>
                </div>
                <div class="modal-footer">
                    <button type="button" class="btn btn-secondary" data-bs-dismiss="modal">
                        <i class="fas fa-arrow-left me-1"></i>Zpět k tréninku
                    </button>
                    <button type="submit" class="btn btn-success fw-bold">
                        <i class="fas fa-check me-1"></i>Uložit a ukončit
                    </button>
                </div>
            </form>
        </div>
    </div>
</div>

<!-- Modal: Upravit sérii -->
<div class="modal fade" id="editSeriesModal" tabindex="-1" aria-hidden="true">
    <div class="modal-dialog modal-dialog-centered">
        <div class="modal-content">
            <div class="modal-header bg-warning text-dark">
                <h5 class="modal-title"><i class="fas fa-pen me-2"></i>Upravit sérii</h5>
                <button type="button" class="btn-close" data-bs-dismiss="modal"></button>
            </div>
            <div class="modal-body">
                <input type="hidden" id="edit-series-id">
                <input type="hidden" id="edit-series-exercise-id">
                <input type="hidden" id="edit-series-mode">

                <div class="mb-3 edit-series-standard-fields">
                    <label class="form-label small fw-semibold mb-1">Váha (kg)</label>
                    <input type="number" step="0.5" min="0" max="999" class="form-control" id="edit-series-weight">
                </div>
                <div class="mb-3 edit-series-standard-fields">
                    <label class="form-label small fw-semibold mb-1">Opakování</label>
                    <input type="number" step="1" min="0" max="999" class="form-control" id="edit-series-reps">
                </div>
                <div class="mb-3 edit-series-standard-fields">
                    <label class="form-label small fw-semibold mb-1">Dopomoc</label>
                    <input type="number" step="1" min="0" max="999" class="form-control" id="edit-series-assist">
                </div>
                <div class="mb-3 edit-series-distance-fields d-none">
                    <label class="form-label small fw-semibold mb-1">Vzdálenost (m)</label>
                    <input type="number" step="1" min="0" max="99999" class="form-control" id="edit-series-distance-meters">
                </div>
                <div class="mb-3 edit-series-standard-fields">
                    <label class="form-label small fw-semibold mb-1">Váha náčiní (kg)</label>
                    <input type="number" step="0.5" min="0" max="999" class="form-control" id="edit-series-equipment-weight">
                </div>

                <div class="mb-3 edit-series-timed-fields d-none">
                    <label class="form-label small fw-semibold mb-1">Čas</label>
                    <div class="d-flex align-items-center gap-1">
                        <select class="form-select" id="edit-series-duration-min">
                            <?php for ($m = 0; $m <= 60; $m++): ?>
                            <option value="<?= $m ?>"><?= sprintf('%02d', $m) ?> min</option>
                            <?php endfor; ?>
                        </select>
                        <select class="form-select" id="edit-series-duration-sec">
                            <?php for ($s = 0; $s <= 60; $s++): ?>
                            <option value="<?= $s ?>"><?= sprintf('%02d', $s) ?> s</option>
                            <?php endfor; ?>
                        </select>
                    </div>
                </div>
                <div class="mb-3 edit-series-timed-fields d-none">
                    <label class="form-label small fw-semibold mb-1">Váha náčiní (kg)</label>
                    <input type="number" step="0.5" min="0" max="999" class="form-control" id="edit-series-timed-equipment-weight">
                </div>
            </div>
            <div class="modal-footer">
                <button type="button" class="btn btn-secondary" data-bs-dismiss="modal">Zrušit</button>
                <button type="button" class="btn btn-warning fw-bold" onclick="saveSeriesEdit()">
                    <i class="fas fa-save me-1"></i>Uložit změny
                </button>
            </div>
        </div>
    </div>
</div>

<script>
const APP_BASE_PATH = <?= json_encode(rtrim((string)(parse_url((string)BASE_URL, PHP_URL_PATH) ?? ''), '/'), JSON_UNESCAPED_SLASHES) ?>;

function apiUrl(path) {
    const normalizedPath = path.startsWith('/') ? path : ('/' + path);
    return APP_BASE_PATH + normalizedPath;
}

function sleep(ms) {
    return new Promise(resolve => setTimeout(resolve, ms));
}

async function fetchWithRetry(url, options = {}, attempts = 3) {
    let lastError = null;
    for (let i = 1; i <= attempts; i++) {
        try {
            return await fetch(url, options);
        } catch (error) {
            lastError = error;
            if (i < attempts) {
                await sleep(i * 250);
            }
        }
    }
    throw (lastError || new Error('Network request failed'));
}

async function saveExerciseOrder(sessionId, orderedExerciseIds) {
    try {
        const response = await fetchWithRetry(apiUrl('/api/reorder_session_exercises.php'), {
            method: 'POST',
            headers: { 'Content-Type': 'application/json' },
            body: JSON.stringify({
                session_id: sessionId,
                session_exercise_ids: orderedExerciseIds,
                csrf_token: '<?= csrfToken() ?>'
            })
        });
        const data = await response.json();
        if (!data.success) {
            alert('Chyba při ukládání pořadí cviků: ' + (data.error || 'Neznámá chyba'));
            return false;
        }
        return true;
    } catch (error) {
        alert('Chyba připojení k serveru.');
        return false;
    }
}

function initExerciseSort() {
    const list = document.getElementById('exercise-list');
    if (!list) return;

    const sessionId = parseInt(list.dataset.sessionId || '0', 10);
    if (!sessionId) return;

    let draggedCard = null;
    let isSaving = false;
    const initialOrder = Array.from(list.querySelectorAll('.exercise-sort-item'))
        .map(card => parseInt(card.dataset.exerciseId || '0', 10));

    const getDragAfterElement = (container, y) => {
        const draggableElements = [...container.querySelectorAll('.exercise-sort-item:not(.dragging)')];
        return draggableElements.reduce((closest, child) => {
            const box = child.getBoundingClientRect();
            const offset = y - box.top - box.height / 2;
            if (offset < 0 && offset > closest.offset) {
                return { offset, element: child };
            }
            return closest;
        }, { offset: Number.NEGATIVE_INFINITY, element: null }).element;
    };

    list.querySelectorAll('.exercise-sort-item').forEach(card => {
        card.addEventListener('dragstart', () => {
            if (isSaving) return;
            draggedCard = card;
            card.classList.add('dragging', 'opacity-75');
        });

        card.addEventListener('dragend', async () => {
            card.classList.remove('dragging', 'opacity-75');
            if (!draggedCard || isSaving) {
                draggedCard = null;
                return;
            }

            const newOrder = Array.from(list.querySelectorAll('.exercise-sort-item'))
                .map(el => parseInt(el.dataset.exerciseId || '0', 10))
                .filter(Boolean);
            draggedCard = null;

            const changed = newOrder.length === initialOrder.length && newOrder.some((id, idx) => id !== initialOrder[idx]);
            if (!changed) {
                return;
            }

            isSaving = true;
            const ok = await saveExerciseOrder(sessionId, newOrder);
            if (ok) {
                window.location.reload();
                return;
            }
            window.location.reload();
        });
    });

    list.addEventListener('dragover', event => {
        event.preventDefault();
        if (!draggedCard || isSaving) return;
        const afterElement = getDragAfterElement(list, event.clientY);
        if (!afterElement) {
            list.appendChild(draggedCard);
            return;
        }
        if (afterElement !== draggedCard) {
            list.insertBefore(draggedCard, afterElement);
        }
    });
}

initExerciseSort();

async function updateSessionExercise(button, payload) {
    const originalHtml = button?.innerHTML || '';
    if (button) {
        button.disabled = true;
        button.innerHTML = '<i class="fas fa-spinner fa-spin me-1"></i>Ukládám...';
    }

    try {
        const response = await fetchWithRetry(apiUrl('/api/update_session_exercise.php'), {
            method: 'POST',
            headers: { 'Content-Type': 'application/json' },
            body: JSON.stringify({
                ...payload,
                csrf_token: '<?= csrfToken() ?>'
            })
        });
        const raw = await response.text();
        let data;
        try {
            data = JSON.parse(raw);
        } catch (_parseError) {
            throw new Error('Server vrátil neplatnou odpověď: ' + raw.slice(0, 180));
        }
        if (!data.success) {
            alert('Chyba při úpravě cviku: ' + (data.error || 'Neznámá chyba'));
            return false;
        }
        return true;
    } catch (error) {
        alert('Chyba při komunikaci se serverem: ' + (error?.message || 'Neznámá chyba'));
        return false;
    } finally {
        if (button) {
            button.disabled = false;
            button.innerHTML = originalHtml;
        }
    }
}

async function removeExerciseFromSession(button, sessionId, exerciseId, exerciseName) {
    if (!confirm('Odebrat cvik "' + (exerciseName || 'bez názvu') + '" z tohoto tréninku?\nSmažou se i jeho zadané série v tomto tréninku.')) {
        return;
    }

    const ok = await updateSessionExercise(button, {
        action: 'remove',
        session_id: sessionId,
        session_exercise_id: exerciseId
    });
    if (ok) {
        window.location.reload();
    }
}

async function replaceExerciseInSession(button, sessionId, exerciseId) {
    const select = document.getElementById('replace-exercise-select-' + exerciseId);
    const newExerciseId = parseInt(select?.value || '0', 10);
    if (!newExerciseId) {
        alert('Vyberte nejdřív cvik, kterým chcete nahradit aktuální cvik.');
        return;
    }

    if (!confirm('Nahradit tento cvik vybraným cvikem?\nPůvodní série tohoto cviku v aktuálním tréninku budou smazány.')) {
        return;
    }

    const ok = await updateSessionExercise(button, {
        action: 'replace',
        session_id: sessionId,
        session_exercise_id: exerciseId,
        new_exercise_id: newExerciseId
    });
    if (ok) {
        window.location.reload();
    }
}

async function addExerciseToSession(sessionId) {
    const select = document.getElementById('add-exercise-select');
    const button = document.getElementById('add-exercise-btn');
    if (!select || !button) return;

    const exerciseId = parseInt(select.value || '0', 10);
    if (!exerciseId) {
        alert('Vyberte cvik, který chcete do tréninku přidat.');
        return;
    }

    button.disabled = true;
    const originalHtml = button.innerHTML;
    button.innerHTML = '<i class="fas fa-spinner fa-spin me-1"></i>Přidávám...';

    try {
        const resp = await fetchWithRetry(apiUrl('/api/add_session_exercise.php'), {
            method: 'POST',
            headers: {'Content-Type': 'application/json'},
            body: JSON.stringify({
                session_id: sessionId,
                exercise_id: exerciseId,
                csrf_token: '<?= csrfToken() ?>'
            })
        });
        const raw = await resp.text();
        let data;
        try {
            data = JSON.parse(raw);
        } catch (_parseError) {
            throw new Error('Server vrátil neplatnou odpověď: ' + raw.slice(0, 180));
        }
        if (!data.success) {
            alert('Chyba při přidání cviku: ' + (data.error || 'Neznámá chyba'));
            return;
        }

        window.location.reload();
    } catch (error) {
        alert('Chyba při komunikaci se serverem: ' + (error?.message || 'Neznámá chyba'));
    } finally {
        button.disabled = false;
        button.innerHTML = originalHtml;
    }
}

// Přidání série přes AJAX
function parseSeriesDuration(value) {
    const raw = String(value || '').trim();
    if (!raw) return 0;
    const parts = raw.split(':').map(part => parseInt(part, 10));
    if (parts.some(Number.isNaN)) return 0;
    if (parts.length === 3) {
        return (parts[0] * 3600) + (parts[1] * 60) + parts[2];
    }
    if (parts.length === 2) {
        return (parts[0] * 60) + parts[1];
    }
    return parts[0];
}

function formatSeriesDurationJs(seconds) {
    const total = Math.max(0, parseInt(seconds, 10) || 0);
    const hours = Math.floor(total / 3600);
    const minutes = Math.floor((total % 3600) / 60);
    const restSeconds = total % 60;
    if (hours > 0) {
        return `${hours}:${String(minutes).padStart(2, '0')}:${String(restSeconds).padStart(2, '0')}`;
    }
    return `${minutes}:${String(restSeconds).padStart(2, '0')}`;
}

function durationFromMinuteSecondInputs(minEl, secEl) {
    const minutes = parseInt(minEl?.value || '0', 10) || 0;
    const seconds = parseInt(secEl?.value || '0', 10) || 0;
    return Math.max(0, minutes * 60 + seconds);
}

function fillMinuteSecondInputs(totalSeconds, minEl, secEl) {
    const safe = Math.max(0, parseInt(totalSeconds, 10) || 0);
    const minutes = Math.min(60, Math.floor(safe / 60));
    const seconds = Math.min(60, safe % 60);
    if (minEl) minEl.value = String(minutes);
    if (secEl) secEl.value = String(seconds);
}

function renderSeriesRowHtml(exerciseId, rowNumber, seriesId, mode, payload) {
    const editButton = `<button class="btn btn-outline-secondary btn-sm me-1"
                            onclick="openSeriesEditModal(this)"
                            title="Upravit sérii">
                        <i class="fas fa-pen"></i>
                    </button>`;
    if (mode === 'timed') {
        const load = (payload.weight + payload.equipmentWeight) > 0 ? (payload.weight + payload.equipmentWeight).toFixed(1).replace('.', ',') + ' kg' : '–';
        return `
                <td class="fw-bold text-muted">${rowNumber}</td>
                <td class="fw-bold">${payload.durationSeconds > 0 ? formatSeriesDurationJs(payload.durationSeconds) : '–'}</td>
                <td class="fw-bold">${load}</td>
                <td>
                    ${editButton}
                    <button class="btn btn-outline-danger btn-sm"
                            onclick="deleteSeries(${seriesId}, ${exerciseId})"
                            title="Smazat sérii">
                        <i class="fas fa-times"></i>
                    </button>
                </td>`;
    }

    if (mode === 'distance') {
        const load = (payload.weight + payload.equipmentWeight) > 0 ? (payload.weight + payload.equipmentWeight).toFixed(1).replace('.', ',') : '–';
        return `
                <td class="fw-bold text-muted">${rowNumber}</td>
                <td class="fw-bold">${payload.distanceMeters > 0 ? payload.distanceMeters : '–'}</td>
                <td class="fw-bold">${load}</td>
                <td>
                    ${editButton}
                    <button class="btn btn-outline-danger btn-sm"
                            onclick="deleteSeries(${seriesId}, ${exerciseId})"
                            title="Smazat sérii">
                        <i class="fas fa-times"></i>
                    </button>
                </td>`;
    }

    if (mode === 'distance_time') {
        const load = (payload.weight + payload.equipmentWeight) > 0 ? (payload.weight + payload.equipmentWeight).toFixed(1).replace('.', ',') : '–';
        return `
                <td class="fw-bold text-muted">${rowNumber}</td>
                <td class="fw-bold">${payload.distanceMeters > 0 ? payload.distanceMeters : '–'}</td>
                <td class="fw-bold">${payload.durationSeconds > 0 ? formatSeriesDurationJs(payload.durationSeconds) : '–'}</td>
                <td class="fw-bold">${load}</td>
                <td>
                    ${editButton}
                    <button class="btn btn-outline-danger btn-sm"
                            onclick="deleteSeries(${seriesId}, ${exerciseId})"
                            title="Smazat sérii">
                        <i class="fas fa-times"></i>
                    </button>
                </td>`;
    }

    return `
                <td class="fw-bold text-muted">${rowNumber}</td>
                <td class="fw-bold">${(payload.weight + payload.equipmentWeight) > 0 ? (payload.weight + payload.equipmentWeight).toFixed(1).replace('.', ',') : '–'}</td>
                <td>${payload.reps || '–'}</td>
                <td>${payload.assist > 0 ? '<span class="badge bg-warning text-dark">' + payload.assist + '</span>' : '–'}</td>
                <td>
                    ${editButton}
                    <button class="btn btn-outline-danger btn-sm"
                            onclick="deleteSeries(${seriesId}, ${exerciseId})"
                            title="Smazat sérii">
                        <i class="fas fa-times"></i>
                    </button>
                </td>`;
}

function setSeriesRowData(row, exerciseId, mode, payload) {
    row.dataset.exerciseId = String(exerciseId);
    row.dataset.isTimed = mode === 'timed' ? '1' : '0';
    row.dataset.exerciseMode = mode;
    row.dataset.weight = String(payload.weight || 0);
    row.dataset.equipmentWeight = String(payload.equipmentWeight || 0);
    row.dataset.reps = String(payload.reps || 0);
    row.dataset.assist = String(payload.assist || 0);
    row.dataset.durationSeconds = String(payload.durationSeconds || 0);
    row.dataset.distanceMeters = String(payload.distanceMeters || 0);
}

function openSeriesEditModal(button) {
    const row = button.closest('tr');
    if (!row) return;

    const seriesId = row.id.replace('series-row-', '');
    const exerciseId = row.dataset.exerciseId || '';
    const mode = row.dataset.exerciseMode || (row.dataset.isTimed === '1' ? 'timed' : 'standard');
    const weight = row.dataset.weight || '0';
    const equipmentWeight = row.dataset.equipmentWeight || '0';
    const reps = row.dataset.reps || '0';
    const assist = row.dataset.assist || '0';
    const durationSeconds = parseInt(row.dataset.durationSeconds || '0', 10) || 0;
    const distanceMeters = parseInt(row.dataset.distanceMeters || reps || '0', 10) || 0;

    document.getElementById('edit-series-id').value = seriesId;
    document.getElementById('edit-series-exercise-id').value = exerciseId;
    document.getElementById('edit-series-mode').value = mode;

    document.getElementById('edit-series-weight').value = weight;
    document.getElementById('edit-series-reps').value = reps;
    document.getElementById('edit-series-assist').value = assist;
    document.getElementById('edit-series-distance-meters').value = distanceMeters > 0 ? String(distanceMeters) : '';
    document.getElementById('edit-series-equipment-weight').value = equipmentWeight;
    fillMinuteSecondInputs(durationSeconds, document.getElementById('edit-series-duration-min'), document.getElementById('edit-series-duration-sec'));
    document.getElementById('edit-series-timed-equipment-weight').value = equipmentWeight;

    const isTimed = mode === 'timed';
    const isDistance = mode === 'distance';
    const isDistanceTime = mode === 'distance_time';
    const weightWrap = document.getElementById('edit-series-weight').closest('.edit-series-standard-fields');
    const repsWrap = document.getElementById('edit-series-reps').closest('.edit-series-standard-fields');
    const assistWrap = document.getElementById('edit-series-assist').closest('.edit-series-standard-fields');
    const equipmentWrap = document.getElementById('edit-series-equipment-weight').closest('.edit-series-standard-fields');

    if (weightWrap) weightWrap.classList.toggle('d-none', isTimed);
    if (equipmentWrap) equipmentWrap.classList.toggle('d-none', isTimed);
    if (repsWrap) repsWrap.classList.toggle('d-none', isTimed || isDistance || isDistanceTime);
    if (assistWrap) assistWrap.classList.toggle('d-none', isTimed || isDistance || isDistanceTime);

    document.querySelectorAll('.edit-series-timed-fields').forEach(el => el.classList.toggle('d-none', !(isTimed || isDistanceTime)));
    document.querySelectorAll('.edit-series-distance-fields').forEach(el => el.classList.toggle('d-none', !(isDistance || isDistanceTime)));

    const modalEl = document.getElementById('editSeriesModal');
    const modal = bootstrap.Modal.getOrCreateInstance(modalEl);
    modal.show();
}

async function saveSeriesEdit() {
    const seriesId = parseInt(document.getElementById('edit-series-id').value || '0', 10);
    const exerciseId = parseInt(document.getElementById('edit-series-exercise-id').value || '0', 10);
    const mode = document.getElementById('edit-series-mode').value || 'standard';
    const isTimed = mode === 'timed';
    const isDistance = mode === 'distance';
    const isDistanceTime = mode === 'distance_time';
    const weight = parseFloat(document.getElementById('edit-series-weight').value) || 0;
    const reps = parseInt(document.getElementById('edit-series-reps').value) || 0;
    const assist = parseInt(document.getElementById('edit-series-assist').value) || 0;
    const equipmentWeight = parseFloat((isTimed ? document.getElementById('edit-series-timed-equipment-weight').value : document.getElementById('edit-series-equipment-weight').value) || '0') || 0;
    const durationSeconds = (isTimed || isDistanceTime)
        ? durationFromMinuteSecondInputs(document.getElementById('edit-series-duration-min'), document.getElementById('edit-series-duration-sec'))
        : 0;
    const distanceMeters = (isDistance || isDistanceTime) ? (parseInt(document.getElementById('edit-series-distance-meters').value, 10) || 0) : 0;

    if (!seriesId) return;
    if ((isTimed || isDistanceTime) && durationSeconds <= 0) {
        alert('Zadejte čas série ve formátu mm:ss.');
        return;
    }
    if ((isDistance || isDistanceTime) && distanceMeters <= 0) {
        alert('Zadejte vzdálenost v metrech.');
        return;
    }

    try {
        const resp = await fetchWithRetry(apiUrl('/api/update_series.php'), {
            method: 'POST',
            headers: {'Content-Type': 'application/json'},
            body: JSON.stringify({
                csrf_token: '<?= csrfToken() ?>',
                series_id: seriesId,
                weight: isTimed ? 0 : weight,
                equipment_weight: equipmentWeight,
                reps: isTimed ? 0 : ((isDistance || isDistanceTime) ? distanceMeters : reps),
                assistance_reps: (isTimed || isDistance || isDistanceTime) ? 0 : assist,
                duration_seconds: durationSeconds,
                distance_meters: distanceMeters
            })
        });
        const raw = await resp.text();
        let data;
        try {
            data = JSON.parse(raw);
        } catch (_parseError) {
            throw new Error('Server vrátil neplatnou odpověď: ' + raw.slice(0, 180));
        }
        if (!data.success) {
            alert('Chyba při ukládání: ' + (data.error || 'Neznámá chyba'));
            return;
        }

        const row = document.getElementById('series-row-' + seriesId);
        if (row) {
            setSeriesRowData(row, exerciseId, mode, {
                weight: isTimed ? 0 : weight,
                equipmentWeight: equipmentWeight,
                reps: isTimed ? 0 : ((isDistance || isDistanceTime) ? distanceMeters : reps),
                assist: (isTimed || isDistance || isDistanceTime) ? 0 : assist,
                durationSeconds: durationSeconds,
                distanceMeters: distanceMeters
            });
            const rowNumber = Array.from(row.parentElement.children).indexOf(row) + 1;
            row.innerHTML = renderSeriesRowHtml(exerciseId, rowNumber, seriesId, mode, {
                weight: isTimed ? 0 : weight,
                equipmentWeight: equipmentWeight,
                reps: isTimed ? 0 : ((isDistance || isDistanceTime) ? distanceMeters : reps),
                assist: (isTimed || isDistance || isDistanceTime) ? 0 : assist,
                durationSeconds: durationSeconds,
                distanceMeters: distanceMeters
            });
        }

        const modalEl = document.getElementById('editSeriesModal');
        bootstrap.Modal.getOrCreateInstance(modalEl).hide();
    } catch (error) {
        alert('Chyba při komunikaci se serverem: ' + (error?.message || 'Neznámá chyba'));
    }
}

async function addCatalogExerciseToSession(sessionId, catalogExerciseId, trigger) {
    if (!catalogExerciseId || !trigger) return;
    trigger.disabled = true;
    const originalHtml = trigger.innerHTML;
    trigger.innerHTML = '<i class="fas fa-spinner fa-spin me-1"></i>Přidávám...';
    try {
        const response = await fetchWithRetry(apiUrl('/api/add_session_exercise.php'), {
            method: 'POST',
            headers: { 'Content-Type': 'application/json' },
            body: JSON.stringify({
                session_id: sessionId,
                catalog_exercise_id: catalogExerciseId,
                csrf_token: '<?= csrfToken() ?>'
            })
        });
        const data = await response.json();
        if (!data.success) {
            alert('Cvik se nepodařilo přidat: ' + (data.error || 'Neznámá chyba'));
            return;
        }
        window.location.reload();
    } catch (error) {
        alert('Chyba při komunikaci se serverem: ' + (error?.message || 'Neznámá chyba'));
    } finally {
        trigger.disabled = false;
        trigger.innerHTML = originalHtml;
    }
}

document.addEventListener('exercise-database:selected', function(event) {
    const trigger = event.detail.trigger;
    const exercise = event.detail.exercise;
    if (trigger && trigger.closest('#exercise-list') === null) {
        addCatalogExerciseToSession(<?= (int)$sessionId ?>, exercise.id, trigger);
    }
});

async function addSeries(button, exerciseId, sessionId) {
    const mode = document.getElementById('exercise-card-' + exerciseId)?.dataset.exerciseMode || 'standard';
    const isTimed = mode === 'timed';
    const isDistance = mode === 'distance';
    const isDistanceTime = mode === 'distance_time';
    const weightInput = document.getElementById('weight-' + exerciseId);
    const timeMinInput = document.getElementById('time-min-' + exerciseId);
    const timeSecInput = document.getElementById('time-sec-' + exerciseId);
    const equipmentWeightInput = document.getElementById('equipment-weight-' + exerciseId);
    const distanceInput = document.getElementById('distance-' + exerciseId);
    const repsInput = document.getElementById('reps-' + exerciseId);
    const assistInput = document.getElementById('assist-' + exerciseId);

    const weight = isTimed ? 0 : (parseFloat(weightInput?.value) || 0);
    const equipmentWeight = parseFloat(equipmentWeightInput?.value) || 0;
    const distanceMeters = (isDistance || isDistanceTime) ? (parseInt(distanceInput?.value, 10) || 0) : 0;
    const reps = isTimed ? 0 : ((isDistance || isDistanceTime) ? distanceMeters : (parseInt(repsInput?.value) || 0));
    const assist = (isTimed || isDistance || isDistanceTime) ? 0 : (parseInt(assistInput?.value) || 0);
    const durationSeconds = (isTimed || isDistanceTime) ? durationFromMinuteSecondInputs(timeMinInput, timeSecInput) : 0;

    if ((isTimed || isDistanceTime) && durationSeconds <= 0) {
        alert('Zadejte čas série ve formátu mm:ss.');
        return;
    }
    if ((isDistance || isDistanceTime) && distanceMeters <= 0) {
        alert('Zadejte vzdálenost v metrech.');
        return;
    }

    const tbody   = document.getElementById('series-body-' + exerciseId);
    const rowCount = tbody.querySelectorAll('tr').length;

    const btn = button;
    if (!btn) return;
    btn.disabled = true;
    btn.innerHTML = '<i class="fas fa-spinner fa-spin me-1"></i>Ukládám...';

    try {
        const resp = await fetchWithRetry(apiUrl('/api/save_series.php'), {
            method: 'POST',
            headers: {'Content-Type': 'application/json'},
            body: JSON.stringify({
                csrf_token: '<?= csrfToken() ?>',
                session_id:      sessionId,
                session_exercise_id: exerciseId,
                series_order:    rowCount + 1,
                weight:          weight,
                equipment_weight: equipmentWeight,
                reps:            reps,
                assistance_reps: assist,
                duration_seconds: durationSeconds,
                distance_meters: distanceMeters
            })
        });
        const raw = await resp.text();
        let data;
        try {
            data = JSON.parse(raw);
        } catch (_parseError) {
            throw new Error('Server vrátil neplatnou odpověď: ' + raw.slice(0, 180));
        }
        if (data.success) {
            // Přidej řádek do tabulky
            const tr = document.createElement('tr');
            tr.id = 'series-row-' + data.id;
            setSeriesRowData(tr, exerciseId, mode, {
                weight: weight,
                equipmentWeight: equipmentWeight,
                reps: reps,
                assist: assist,
                durationSeconds: durationSeconds,
                distanceMeters: distanceMeters
            });
            tr.innerHTML = renderSeriesRowHtml(exerciseId, rowCount + 1, data.id, mode, {
                weight: weight,
                equipmentWeight: equipmentWeight,
                reps: reps,
                assist: assist,
                durationSeconds: durationSeconds,
                distanceMeters: distanceMeters
            });
            tbody.appendChild(tr);

            // Reset formuláře
            if (isTimed) {
                fillMinuteSecondInputs(0, timeMinInput, timeSecInput);
                if (equipmentWeightInput) equipmentWeightInput.value = '';
                timeMinInput?.focus();
            } else if (isDistance) {
                if (distanceInput) distanceInput.value = '';
                if (weightInput) weightInput.value = '';
                if (equipmentWeightInput) equipmentWeightInput.value = '';
                distanceInput?.focus();
            } else if (isDistanceTime) {
                if (distanceInput) distanceInput.value = '';
                fillMinuteSecondInputs(0, timeMinInput, timeSecInput);
                if (weightInput) weightInput.value = '';
                if (equipmentWeightInput) equipmentWeightInput.value = '';
                distanceInput?.focus();
            } else {
                if (weightInput) weightInput.value = '';
                if (equipmentWeightInput) equipmentWeightInput.value = '';
                if (repsInput) repsInput.value = '';
                if (assistInput) assistInput.value = '';
                weightInput?.focus();
            }

            // Aktualizuj počítadlo
            updateSeriesCount(exerciseId);
        } else {
            alert('Chyba při ukládání: ' + (data.error || 'Neznámá chyba'));
        }
    } catch (error) {
        alert('Chyba při komunikaci se serverem: ' + (error?.message || 'Neznámá chyba'));
    } finally {
        btn.disabled = false;
        btn.innerHTML = '<i class="fas fa-plus me-1"></i>Přidat sérii';
    }
}

// Smazání série přes AJAX
async function deleteSeries(seriesId, exerciseId) {
    if (!confirm('Smazat tuto sérii?')) return;

    try {
        const resp = await fetchWithRetry(apiUrl('/api/delete_series.php'), {
            method: 'POST',
            headers: {'Content-Type': 'application/json'},
            body: JSON.stringify({
                csrf_token: '<?= csrfToken() ?>',
                series_id: seriesId
            })
        });
        const raw = await resp.text();
        let data;
        try {
            data = JSON.parse(raw);
        } catch (_parseError) {
            throw new Error('Server vrátil neplatnou odpověď: ' + raw.slice(0, 180));
        }
        if (data.success) {
            document.getElementById('series-row-' + seriesId)?.remove();
            renumberSeries(exerciseId);
            updateSeriesCount(exerciseId);
        } else {
            alert('Chyba při mazání: ' + (data.error || 'Neznámá chyba'));
        }
    } catch (error) {
        alert('Chyba při komunikaci se serverem: ' + (error?.message || 'Neznámá chyba'));
    }
}

// Přečíslování sérií po smazání
function renumberSeries(exerciseId) {
    const rows = document.querySelectorAll('#series-body-' + exerciseId + ' tr');
    rows.forEach((row, i) => {
        row.cells[0].textContent = i + 1;
    });
}

// Aktualizace počítadla sérií v hlavičce
function updateSeriesCount(exerciseId) {
    const count = document.querySelectorAll('#series-body-' + exerciseId + ' tr').length;
    const badge = document.getElementById('series-count-' + exerciseId);
    if (badge) {
        badge.textContent = count + ' séri' + (count === 1 ? 'e' : 'í');
    }
}

function renderTrainingPhotoPreviews() {
    const collector = document.getElementById('trainingPhotosCollector');
    const previews = document.getElementById('training-photo-previews');
    if (!collector || !previews) return;
    previews.innerHTML = '';
    const files = collector.files ? Array.from(collector.files) : [];
    if (files.length === 0) return;
    files.forEach((file, idx) => {
        const previewable = ['image/jpeg', 'image/jpg', 'image/png', 'image/gif', 'image/webp'];
        if (!previewable.includes(file.type.toLowerCase())) return;
        const reader = new FileReader();
        reader.onload = function(e) {
            const wrapper = document.createElement('div');
            wrapper.className = 'position-relative';
            wrapper.style.display = 'inline-block';
            wrapper.style.maxWidth = '110px';
            wrapper.style.maxHeight = '110px';
            wrapper.style.marginRight = '6px';
            wrapper.style.marginBottom = '6px';

            const img = document.createElement('img');
            img.src = e.target.result;
            img.className = 'img-thumbnail';
            img.style.width = '100px';
            img.style.height = '100px';
            img.style.objectFit = 'cover';
            img.alt = 'Náhled fotky';

            // Křížek pro odstranění
            const removeBtn = document.createElement('button');
            removeBtn.type = 'button';
            removeBtn.className = 'btn btn-sm btn-danger position-absolute top-0 end-0 translate-middle p-1';
            removeBtn.style.zIndex = '2';
            removeBtn.style.borderRadius = '50%';
            removeBtn.title = 'Odebrat fotku';
            removeBtn.innerHTML = '<i class="fas fa-times"></i>';
            removeBtn.onclick = function() {
                removeTrainingPhoto(idx);
            };

            wrapper.appendChild(img);
            wrapper.appendChild(removeBtn);
            previews.appendChild(wrapper);
        };
        reader.readAsDataURL(file);
    });
}

function collectTrainingPhotos(fileList) {
    const collector = document.getElementById('trainingPhotosCollector');
    const summary = document.getElementById('training-photo-summary');
    if (!collector || !summary || !fileList || fileList.length === 0) {
        return;
    }

    const dt = new DataTransfer();
    const existing = collector.files ? Array.from(collector.files) : [];
    existing.forEach(file => dt.items.add(file));
    Array.from(fileList).forEach(file => dt.items.add(file));
    collector.files = dt.files;

    const total = collector.files.length;
    summary.textContent = total === 1
        ? 'Vybraná 1 fotka.'
        : ('Vybráno fotek: ' + total);

    renderTrainingPhotoPreviews();

    const cameraInput = document.getElementById('cameraCaptureInput');
    const galleryInput = document.getElementById('gallerySelectInput');
    if (cameraInput) {
        cameraInput.value = '';
    }
    if (galleryInput) {
        galleryInput.value = '';
    }
}

function removeTrainingPhoto(idx) {
    const collector = document.getElementById('trainingPhotosCollector');
    const summary = document.getElementById('training-photo-summary');
    if (!collector || !summary) return;
    const files = collector.files ? Array.from(collector.files) : [];
    if (idx < 0 || idx >= files.length) return;
    files.splice(idx, 1);
    const dt = new DataTransfer();
    files.forEach(file => dt.items.add(file));
    collector.files = dt.files;
    const total = collector.files.length;
    summary.textContent = total === 0
        ? 'Zatím nejsou vybrané žádné fotky.'
        : (total === 1 ? 'Vybraná 1 fotka.' : ('Vybráno fotek: ' + total));
    renderTrainingPhotoPreviews();
}

document.addEventListener('DOMContentLoaded', function() {
    const completeForm = document.querySelector('#completeModal form[action$="training_complete.php"]');
    const collector = document.getElementById('trainingPhotosCollector');
    if (!completeForm || !collector) {
        return;
    }

    renderTrainingPhotoPreviews();

    completeForm.addEventListener('submit', function() {
        // fallback kompatibilita: pokud je k dispozici i starý single input, necháme backend zpracovat collector
    });
});

// Klávesa Enter v poli dopomoci = přidá sérii
document.querySelectorAll('.series-assist').forEach(function(el) {
    el.addEventListener('keydown', function(e) {
        if (e.key === 'Enter') {
            e.preventDefault();
            const exerciseId = this.id.replace('assist-', '');
            const addButton = document.querySelector('#add-series-form-' + exerciseId + ' button[onclick*="addSeries("]');
            if (addButton) {
                addSeries(addButton, parseInt(exerciseId, 10), <?= $sessionId ?>);
            }
        }
    });
});

document.querySelectorAll('.series-distance').forEach(function(el) {
    el.addEventListener('keydown', function(e) {
        if (e.key === 'Enter') {
            e.preventDefault();
            const exerciseId = this.id.replace('distance-', '');
            const addButton = document.querySelector('#add-series-form-' + exerciseId + ' button[onclick*="addSeries("]');
            if (addButton) {
                addSeries(addButton, parseInt(exerciseId, 10), <?= $sessionId ?>);
            }
        }
    });
});

document.addEventListener('DOMContentLoaded', function() {
    const locationSelect = document.getElementById('complete-location-select');
    const locationInput = document.getElementById('complete-location-input');
    if (!locationSelect || !locationInput) {
        return;
    }

    const syncLocationInput = function() {
        const value = locationSelect.value;
        if (value === '__custom__') {
            locationInput.readOnly = false;
            locationInput.focus();
            return;
        }

        locationInput.readOnly = true;
        locationInput.value = value;
    };

    locationSelect.addEventListener('change', syncLocationInput);
    syncLocationInput();
});
</script>
<script src="<?= BASE_URL ?>/assets/js/training-timer.js"></script>

<?php renderFooter(); ?>
