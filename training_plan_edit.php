<?php
require_once __DIR__ . '/includes/auth.php';
require_once __DIR__ . '/includes/functions.php';
require_once __DIR__ . '/includes/training_plan_access.php';
require_once __DIR__ . '/includes/training_plan_schema.php';
require_once __DIR__ . '/includes/exercise_database_access.php';
require_once __DIR__ . '/includes/exercise_database_picker.php';

requireLogin();

$coachId = (int)getCurrentCoachId();
$pdo     = getDB();

if (!trainingPlanAccessIsEnabled($pdo, $coachId)) {
    flash('warning', 'Tréninkové plány zatím nemáte zpřístupněné.');
    redirect(BASE_URL . '/dashboard.php');
}

trainingPlansEnsureSchema($pdo);

$planId = intParam($_GET, 'id');
$plan   = trainingPlanFetchForCoach($pdo, $coachId, $planId);
if (!$plan) {
    flash('danger', 'Tréninkový plán nebyl nalezen.');
    redirect(BASE_URL . '/training_plans.php');
}
$completionState = trainingPlanCompletionState($plan['completion_json'] ?? null);

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $action = trim((string)($_POST['action'] ?? ''));
    if (!verifyCsrf($_POST['csrf_token'] ?? '')) {
        flash('danger', 'Neplatný bezpečnostní token.');
        redirect(BASE_URL . '/training_plan_edit.php?id=' . $planId);
    }

    if ($action === 'new_version') {
        try {
            $rootId = (int)($plan['root_plan_id'] ?? 0) > 0 ? (int)$plan['root_plan_id'] : $planId;
            $maxVersionStmt = $pdo->prepare('SELECT MAX(version) FROM training_plans WHERE id = ? OR root_plan_id = ?');
            $maxVersionStmt->execute([$rootId, $rootId]);
            $nextVersion = (int)$maxVersionStmt->fetchColumn() + 1;

            $pdo->beginTransaction();
            $newId = trainingPlanDeepCopy($pdo, $planId, [
                'version'      => $nextVersion,
                'root_plan_id' => $rootId,
                'is_template'  => 0,
            ]);
            $pdo->commit();
            flash('success', 'Byla vytvořena nová verze plánu (v' . $nextVersion . '). Původní verze zůstává zachována.');
            redirect(BASE_URL . '/training_plan_edit.php?id=' . $newId);
        } catch (Throwable $e) {
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }
            error_log('Training plan new version failed: ' . $e->getMessage());
            flash('danger', 'Novou verzi se nepodařilo vytvořit.');
            redirect(BASE_URL . '/training_plan_edit.php?id=' . $planId);
        }
    } elseif ($action === 'make_template') {
        try {
            $pdo->beginTransaction();
            trainingPlanDeepCopy($pdo, $planId, [
                'name'               => mb_substr($plan['name'], 0, 190),
                'status'             => 'draft',
                'is_template'        => 1,
                'version'            => 1,
                'root_plan_id'       => null,
                'athlete_id'         => null,
                'athlete_first_name' => null,
                'athlete_last_name'  => null,
                'athlete_email'      => null,
                'athlete_phone'      => null,
                'athlete_weight_kg'  => null,
            ]);
            $pdo->commit();
            flash('success', 'Plán byl uložen jako šablona.');
        } catch (Throwable $e) {
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }
            error_log('Training plan template failed: ' . $e->getMessage());
            flash('danger', 'Šablonu se nepodařilo vytvořit.');
        }
        redirect(BASE_URL . '/training_plan_edit.php?id=' . $planId);
    }
}

$goals         = trainingPlanGoals($pdo, true);
$selectedGoals = trainingPlanGoalIds($pdo, $planId);
$activityTypes = trainingPlanActivityTypes($pdo, true);
trainingPlanGeneratePeriodWeeks($pdo, $planId);
$tree          = trainingPlanFetchTree($pdo, $planId);
$completedWeekCount = count(array_filter(
    $tree,
    static fn(array $week): bool => (int)$week['is_complete'] === 1
));
$completionPercent = trainingPlanCompletionProgress(
    $plan['completion_json'] === null ? null : (string)$plan['completion_json'],
    $completedWeekCount,
    count($tree)
);
$supplements   = trainingPlanFetchSupplements($pdo, $planId);

$athletesStmt = $pdo->prepare(
    'SELECT id, first_name, last_name FROM athletes WHERE coach_id = ? ORDER BY last_name ASC, first_name ASC'
);
$athletesStmt->execute([$coachId]);
$athletes = $athletesStmt->fetchAll();

$coachStmt = $pdo->prepare('SELECT name, username, email FROM coaches WHERE id = ? LIMIT 1');
$coachStmt->execute([$coachId]);
$coachRow = $coachStmt->fetch();
$coachDisplayName = trim((string)($coachRow['name'] ?? '')) !== '' ? (string)$coachRow['name'] : (string)($coachRow['username'] ?? '');
$defaultSignature = trim($coachDisplayName . "\n" . (string)($coachRow['email'] ?? ''));
$planRecipientEmail = trim((string)($plan['athlete_email'] ?? ''));
if ($planRecipientEmail === '' && (int)($plan['athlete_id'] ?? 0) > 0) {
    $recipientEmailStmt = $pdo->prepare('SELECT email FROM athletes WHERE id = ? AND coach_id = ? LIMIT 1');
    $recipientEmailStmt->execute([(int)$plan['athlete_id'], $coachId]);
    $planRecipientEmail = trim((string)$recipientEmailStmt->fetchColumn());
}
$canEmailPlan = (int)$plan['is_template'] !== 1
    && $completionPercent >= 100
    && in_array((string)$plan['status'], ['draft', 'active', 'completed'], true)
    && filter_var($planRecipientEmail, FILTER_VALIDATE_EMAIL) !== false;

$exercisePickerEnabled = exerciseDatabaseAccessIsEnabled($pdo, $coachId);

$versionsStmt = $pdo->prepare(
    'SELECT id, version, status, updated_at FROM training_plans
     WHERE coach_id = ? AND (id = ? OR root_plan_id = ? OR (? > 0 AND (id = ? OR root_plan_id = ?)))
     ORDER BY version ASC, id ASC'
);
$rootForVersions = (int)($plan['root_plan_id'] ?? 0);
$versionsStmt->execute([
    $coachId,
    $rootForVersions > 0 ? $rootForVersions : $planId,
    $rootForVersions > 0 ? $rootForVersions : $planId,
    $rootForVersions,
    $rootForVersions,
    $rootForVersions,
]);
$versions = $versionsStmt->fetchAll();

require_once __DIR__ . '/includes/header.php';
renderHeader('Tréninkový plán – ' . $plan['name'], false, true);
?>

<style>
.tp-save-indicator {
    position: fixed;
    bottom: 1rem;
    right: 1rem;
    z-index: 1080;
    display: none;
    min-width: 140px;
    text-align: center;
}
.tp-day-card { min-height: 0; }
.tp-day-card.tp-rest { background: #fdf6e3; }
.tp-day-card.tp-rest .card-header { background: #f0e4c0 !important; color: #6b5b1e !important; }
.tp-exercise-row { cursor: grab; }
.tp-exercise-row.sortable-ghost { opacity: .4; }
.tp-exercise-photo { width: 44px; height: 44px; object-fit: cover; }
.tp-activity-card { border-left: 3px solid #ffc107; }
.tp-week-days { display: grid; grid-template-columns: minmax(0, 1fr); gap: .75rem; }
.tp-param-badge { font-weight: 500; }
.tp-editor-actions { display: flex; flex-wrap: wrap; justify-content: flex-end; align-items: stretch; gap: .5rem; }
.tp-editor-actions > a,
.tp-editor-actions > form { display: inline-flex; flex: 0 0 auto; }
.tp-editor-actions .tp-editor-action { display: inline-flex; align-items: center; justify-content: center; min-height: 42px; }
.tp-week-actions { display: flex; flex-wrap: wrap; align-items: center; gap: .375rem; }
.tp-week-actions > button { min-height: 40px; white-space: nowrap; }
.tp-week-actions > .tp-week-icon-action { width: 40px; flex: 0 0 40px; }
.tp-modal-actions { display: flex; justify-content: flex-end; gap: .5rem; }
.tp-copy-day-targets { max-height: 45vh; overflow-y: auto; }
@media (max-width: 767.98px) {
    .tp-editor-actions { display: grid !important; grid-template-columns: repeat(2, minmax(0, 1fr)); width: 100%; }
    .tp-editor-actions > a,
    .tp-editor-actions > form { width: 100%; min-width: 0; }
    .tp-editor-actions .tp-editor-action { width: 100%; min-width: 0; padding-inline: .5rem; white-space: normal; }
    .tp-week-header { display: grid !important; grid-template-columns: minmax(0, 1fr); align-items: stretch !important; }
    .tp-week-actions { display: grid !important; grid-template-columns: 40px 40px minmax(0, 1fr) 40px; align-items: stretch; }
    .tp-week-actions > button { width: 100%; min-width: 0; }
    .tp-modal-actions { display: grid; grid-template-columns: repeat(2, minmax(0, 1fr)); }
    .tp-modal-actions > button { min-width: 0; }
}
</style>

<div class="d-flex flex-wrap justify-content-between align-items-center gap-2 mb-3">
    <div>
        <a href="<?= BASE_URL ?>/training_plans.php" class="text-decoration-none small">
            <i class="fas fa-arrow-left me-1"></i>Zpět na přehled plánů
        </a>
        <h2 class="mb-0">
            <i class="fas fa-clipboard-list me-2 text-warning"></i><span id="tpPlanTitle"><?= h($plan['name']) ?></span>
            <span class="badge bg-info text-dark align-middle" id="tpCompletionProgress"><?= $completionPercent ?>% hotovo</span>
            <?php if ((int)$plan['is_template'] === 1): ?>
                <span class="badge bg-info text-dark align-middle">Šablona</span>
            <?php endif; ?>
            <?php if ((int)$plan['version'] > 1): ?>
                <span class="badge bg-secondary align-middle">v<?= (int)$plan['version'] ?></span>
            <?php endif; ?>
        </h2>
    </div>
    <div class="d-flex flex-wrap gap-2 tp-editor-actions">
        <a href="<?= BASE_URL ?>/training_plan_print.php?id=<?= $planId ?>" target="_blank" class="btn btn-outline-secondary tp-editor-action">
            <i class="fas fa-print me-1"></i>Náhled tisku / PDF
        </a>
        <a href="<?= BASE_URL ?>/training_plan_print.php?id=<?= $planId ?>&amp;format=pdf" class="btn btn-outline-danger tp-editor-action">
            <i class="fas fa-file-pdf me-1"></i>Stáhnout PDF
        </a>
        <?php if ($canEmailPlan): ?>
            <form method="post" action="<?= BASE_URL ?>/training_plan_print.php"
                  onsubmit="return confirm('Odeslat sportovci PDF s tréninkovým plánem e-mailem?');">
                <?= csrfField() ?>
                <input type="hidden" name="action" value="email_pdf">
                <input type="hidden" name="plan_id" value="<?= $planId ?>">
                <input type="hidden" name="return_to" value="editor">
                <button type="submit" class="btn btn-outline-danger tp-editor-action">
                    <i class="fas fa-envelope me-1"></i>Odeslat PDF e-mailem
                </button>
            </form>
        <?php endif; ?>
        <?php if ((int)$plan['is_template'] !== 1): ?>
            <form method="post" class="d-inline tp-editor-action-form">
                <?= csrfField() ?>
                <input type="hidden" name="action" value="make_template">
                <button type="submit" class="btn btn-outline-secondary tp-editor-action" title="Uložit kopii plánu jako šablonu">
                    <i class="fas fa-layer-group me-1"></i>Uložit jako šablonu
                </button>
            </form>
            <form method="post" class="d-inline tp-editor-action-form"
                  onsubmit="return confirm('Vytvořit novou verzi plánu? Současná verze zůstane zachována pro porovnání.');">
                <?= csrfField() ?>
                <input type="hidden" name="action" value="new_version">
                <button type="submit" class="btn btn-outline-primary tp-editor-action" title="Vytvořit novou verzi plánu">
                    <i class="fas fa-code-branch me-1"></i>Nová verze
                </button>
            </form>
        <?php endif; ?>
    </div>
</div>

<?php if (count($versions) > 1): ?>
    <div class="alert alert-light border small d-flex flex-wrap align-items-center gap-2 py-2">
        <i class="fas fa-code-branch text-muted"></i>
        <span class="fw-bold">Verze plánu:</span>
        <?php foreach ($versions as $versionRow): ?>
            <?php if ((int)$versionRow['id'] === $planId): ?>
                <span class="badge bg-dark">v<?= (int)$versionRow['version'] ?> (aktuální)</span>
            <?php else: ?>
                <a href="<?= BASE_URL ?>/training_plan_edit.php?id=<?= (int)$versionRow['id'] ?>" class="badge bg-light text-dark border text-decoration-none">
                    v<?= (int)$versionRow['version'] ?> · <?= h(trainingPlanStatusLabel((string)$versionRow['status'])) ?>
                </a>
            <?php endif; ?>
        <?php endforeach; ?>
    </div>
<?php endif; ?>

<!-- ======================== Základní údaje ======================== -->
<div class="card border-0 shadow-sm mb-4">
    <div class="card-header bg-dark text-white fw-bold">
        <div class="d-flex justify-content-between align-items-center gap-2">
            <span><i class="fas fa-circle-info me-2 text-warning"></i>Základní údaje plánu</span>
            <label class="form-check form-check-inline text-white small mb-0">
                <input class="form-check-input tp-completion-toggle" type="checkbox" data-section-id="basics" <?= $completionState['basics'] ? 'checked' : '' ?>>
                <span class="form-check-label">Hotovo</span>
            </label>
        </div>
    </div>
    <div class="card-body">
        <form id="tpBasicsForm" class="row g-3">
            <div class="col-12 col-lg-6">
                <label class="form-label fw-bold" for="tpName">Název tréninkového plánu *</label>
                <input type="text" class="form-control" id="tpName" name="name" maxlength="190" required
                       value="<?= h($plan['name']) ?>">
            </div>
            <div class="col-6 col-lg-2">
                <label class="form-label fw-bold" for="tpValidFrom">Platnost od</label>
                <input type="date" class="form-control" id="tpValidFrom" name="valid_from"
                       value="<?= h((string)($plan['valid_from'] ?? '')) ?>">
            </div>
            <div class="col-6 col-lg-2">
                <label class="form-label fw-bold" for="tpValidTo">Platnost do</label>
                <input type="date" class="form-control" id="tpValidTo" name="valid_to"
                       value="<?= h((string)($plan['valid_to'] ?? '')) ?>">
            </div>
            <div class="col-12 col-lg-2">
                <div class="form-label fw-bold">Stav plánu</div>
                <div id="tpPlanReadiness"
                     class="form-control bg-light"
                     role="status"
                     aria-live="polite"
                     data-sent="<?= !empty($plan['sent_at']) ? '1' : '0' ?>"
                     data-template="<?= (int)$plan['is_template'] === 1 ? '1' : '0' ?>">
                    <?php if ((int)$plan['is_template'] === 1): ?>
                        Šablona
                    <?php elseif (!empty($plan['sent_at'])): ?>
                        Odesláno
                    <?php elseif ($completionPercent >= 100): ?>
                        Připraveno k odeslání
                    <?php else: ?>
                        Rozpracovaný
                    <?php endif; ?>
                </div>
            </div>

            <div class="col-12">
                <label class="form-label fw-bold d-block mb-2">Cíle tréninkového plánu</label>
                <?php if (empty($goals)): ?>
                    <p class="text-muted small mb-0">Žádné cíle nejsou k dispozici. Cíle spravuje administrátor aplikace.</p>
                <?php else: ?>
                    <div class="d-flex flex-wrap gap-3">
                        <?php foreach ($goals as $goal): ?>
                            <div class="form-check">
                                <input class="form-check-input tp-goal" type="checkbox" name="goal_ids[]"
                                       value="<?= (int)$goal['id'] ?>" id="tpGoal<?= (int)$goal['id'] ?>"
                                       <?= in_array((int)$goal['id'], $selectedGoals, true) ? 'checked' : '' ?>>
                                <label class="form-check-label" for="tpGoal<?= (int)$goal['id'] ?>"><?= h($goal['name']) ?></label>
                            </div>
                        <?php endforeach; ?>
                    </div>
                <?php endif; ?>
            </div>

            <div class="col-12"><hr class="my-1"></div>

            <div class="col-12 col-lg-4">
                <label class="form-label fw-bold" for="tpAthleteSelect">Sportovec</label>
                <select class="form-select" id="tpAthleteSelect">
                    <option value="0">– Bez přiřazení (knihovna) –</option>
                    <?php foreach ($athletes as $athlete): ?>
                        <option value="<?= (int)$athlete['id'] ?>"
                                <?= (int)($plan['athlete_id'] ?? 0) === (int)$athlete['id'] ? 'selected' : '' ?>>
                            <?= h(trim($athlete['last_name'] . ' ' . $athlete['first_name'])) ?>
                        </option>
                    <?php endforeach; ?>
                </select>
                <div class="form-text">Po přiřazení se doplní dostupné údaje z karty sportovce. Karta sportovce se nikdy nemění.</div>
            </div>
            <div class="col-6 col-lg-2">
                <label class="form-label fw-bold" for="tpAthleteFirstName">Jméno</label>
                <input type="text" class="form-control" id="tpAthleteFirstName" name="athlete_first_name"
                       maxlength="100" value="<?= h((string)($plan['athlete_first_name'] ?? '')) ?>">
            </div>
            <div class="col-6 col-lg-2">
                <label class="form-label fw-bold" for="tpAthleteLastName">Příjmení</label>
                <input type="text" class="form-control" id="tpAthleteLastName" name="athlete_last_name"
                       maxlength="100" value="<?= h((string)($plan['athlete_last_name'] ?? '')) ?>">
            </div>
            <div class="col-6 col-lg-2">
                <label class="form-label fw-bold" for="tpAthleteEmail">E-mail</label>
                <input type="email" class="form-control" id="tpAthleteEmail" name="athlete_email"
                       maxlength="190" value="<?= h((string)($plan['athlete_email'] ?? '')) ?>">
            </div>
            <div class="col-6 col-lg-1">
                <label class="form-label fw-bold" for="tpAthletePhone">Telefon</label>
                <input type="text" class="form-control" id="tpAthletePhone" name="athlete_phone"
                       maxlength="50" value="<?= h((string)($plan['athlete_phone'] ?? '')) ?>">
            </div>
            <div class="col-6 col-lg-1">
                <label class="form-label fw-bold" for="tpAthleteWeight">Váha (kg)</label>
                <input type="text" inputmode="decimal" class="form-control" id="tpAthleteWeight" name="athlete_weight_kg"
                       value="<?= $plan['athlete_weight_kg'] !== null ? h(rtrim(rtrim(number_format((float)$plan['athlete_weight_kg'], 1, '.', ''), '0'), '.')) : '' ?>">
            </div>
        </form>
    </div>
</div>

<!-- ======================== Úvodní text ======================== -->
<div class="card border-0 shadow-sm mb-4">
    <div class="card-header bg-dark text-white fw-bold d-flex justify-content-between align-items-center gap-2">
        <span><i class="fas fa-align-left me-2 text-warning"></i>Úvodní text k plánu</span>
        <label class="form-check form-check-inline text-white small mb-0">
            <input class="form-check-input tp-completion-toggle" type="checkbox" data-section-id="intro" <?= $completionState['intro'] ? 'checked' : '' ?>>
            <span class="form-check-label">Hotovo</span>
        </label>
    </div>
    <div class="card-body">
        <p class="text-muted small mb-2">Charakteristika plánu, doporučení, zaměření období, intenzita, upozornění a individuální pokyny pro sportovce.</p>
        <textarea class="form-control tp-rich-editor" id="tpIntroText" data-field="description" rows="6"><?= h((string)($plan['description'] ?? '')) ?></textarea>
    </div>
</div>

<!-- ======================== Týdenní rozpis ======================== -->
<div class="card border-0 shadow-sm mb-4">
    <div class="card-header bg-dark text-white d-flex justify-content-between align-items-center">
        <div class="d-flex flex-wrap align-items-center gap-3">
            <span class="fw-bold"><i class="fas fa-calendar-week me-2 text-warning"></i>Týdenní tréninkový rozpis</span>
        </div>
        <button type="button" class="btn btn-warning btn-sm fw-bold" id="tpAddWeek">
            <i class="fas fa-plus me-1"></i>Přidat týden
        </button>
    </div>
    <div class="card-body">
        <p class="text-muted small mb-3">
            Pokud plán obsahuje začátek i konec platnosti a zatím nemá týdny, systém je vytvoří podle kalendáře.
            Týdny lze ručně přidávat, kopírovat na konec nebo jimi nahradit vybraný týden, přesouvat a mazat.
            Kopie na konec prodlouží platnost plánu přesně o 7 dní. Při změně dat se týdny automaticky nepřidávají ani nemažou;
            dny mimo novou platnost zůstávají označené.
            Opakovací tlačítko u dne přepíše stejný den v dalších týdnech jeho obsahem včetně cviků.
            Každý připravený týden označte jako hotový; do celkového procenta se započítávají všechny týdny.
        </p>
        <div id="tpWeeks"></div>
        <div id="tpWeeksEmpty" class="text-center text-muted py-5 d-none">
            <div class="display-5 mb-2">📅</div>
            <p class="mb-3">Zatím žádné týdny. Začněte přidáním prvního týdne.</p>
            <button type="button" class="btn btn-warning fw-bold" onclick="document.getElementById('tpAddWeek').click()">
                <i class="fas fa-plus me-1"></i>Přidat týden
            </button>
        </div>
    </div>
</div>

<!-- ======================== Suplementace ======================== -->
<div class="card border-0 shadow-sm mb-4">
    <div class="card-header bg-dark text-white d-flex justify-content-between align-items-center">
        <div class="d-flex flex-wrap align-items-center gap-3">
            <span class="fw-bold"><i class="fas fa-pills me-2 text-warning"></i>Doporučená suplementace</span>
            <label class="form-check form-check-inline text-white small mb-0">
                <input class="form-check-input tp-completion-toggle" type="checkbox" data-section-id="supplements" <?= $completionState['supplements'] ? 'checked' : '' ?>>
                <span class="form-check-label">Hotovo</span>
            </label>
        </div>
        <button type="button" class="btn btn-warning btn-sm fw-bold" id="tpAddSupplement">
            <i class="fas fa-plus me-1"></i>Přidat suplement
        </button>
    </div>
    <div class="card-body">
        <div class="table-responsive">
            <table class="table align-middle mb-3 d-none" id="tpSupplementsTable">
                <thead class="table-light">
                    <tr>
                        <th>Suplement</th>
                        <th>Množství</th>
                        <th>Denní doba</th>
                        <th>Vztah k tréninku</th>
                        <th>Délka užívání</th>
                        <th class="text-end">Akce</th>
                    </tr>
                </thead>
                <tbody id="tpSupplementsBody"></tbody>
            </table>
        </div>
        <p class="text-muted small d-none" id="tpSupplementsEmpty">Zatím žádné položky suplementace.</p>
        <label class="form-label fw-bold" for="tpSupplementsNotice">Obecná upozornění k suplementaci</label>
        <textarea class="form-control tp-plain-autosave" id="tpSupplementsNotice" data-field="supplements_notice" rows="2"
                  placeholder="Např. Vhodnost suplementace konzultujte se svým lékařem nebo lékárníkem."><?= h((string)($plan['supplements_notice'] ?? '')) ?></textarea>
    </div>
</div>

<!-- ======================== Další doporučené sekce ======================== -->
<div class="row g-4 mb-4">
    <div class="col-12 col-lg-6">
        <div class="card border-0 shadow-sm h-100">
            <div class="card-header bg-dark text-white fw-bold d-flex justify-content-between align-items-center gap-2">
                <span><i class="fas fa-utensils me-2 text-warning"></i>Výživová doporučení</span>
                <label class="form-check form-check-inline text-white small mb-0">
                    <input class="form-check-input tp-completion-toggle" type="checkbox" data-section-id="nutrition" <?= $completionState['nutrition'] ? 'checked' : '' ?>>
                    <span class="form-check-label">Hotovo</span>
                </label>
            </div>
            <div class="card-body">
                <textarea class="form-control tp-rich-editor" data-field="nutrition_text" rows="5"><?= h((string)($plan['nutrition_text'] ?? '')) ?></textarea>
            </div>
        </div>
    </div>
    <div class="col-12 col-lg-6">
        <div class="card border-0 shadow-sm h-100">
            <div class="card-header bg-dark text-white fw-bold d-flex justify-content-between align-items-center gap-2">
                <span><i class="fas fa-bed me-2 text-warning"></i>Regenerace a spánek</span>
                <label class="form-check form-check-inline text-white small mb-0">
                    <input class="form-check-input tp-completion-toggle" type="checkbox" data-section-id="regeneration" <?= $completionState['regeneration'] ? 'checked' : '' ?>>
                    <span class="form-check-label">Hotovo</span>
                </label>
            </div>
            <div class="card-body">
                <textarea class="form-control tp-rich-editor" data-field="regeneration_text" rows="5"><?= h((string)($plan['regeneration_text'] ?? '')) ?></textarea>
            </div>
        </div>
    </div>
    <div class="col-12 col-lg-6">
        <div class="card border-0 shadow-sm h-100">
            <div class="card-header bg-dark text-white fw-bold d-flex justify-content-between align-items-center gap-2">
                <span><i class="fas fa-triangle-exclamation me-2 text-warning"></i>Obecná upozornění</span>
                <label class="form-check form-check-inline text-white small mb-0">
                    <input class="form-check-input tp-completion-toggle" type="checkbox" data-section-id="warnings" <?= $completionState['warnings'] ? 'checked' : '' ?>>
                    <span class="form-check-label">Hotovo</span>
                </label>
            </div>
            <div class="card-body">
                <textarea class="form-control tp-rich-editor" data-field="warnings_text" rows="5"><?= h((string)($plan['warnings_text'] ?? '')) ?></textarea>
            </div>
        </div>
    </div>
    <div class="col-12 col-lg-6">
        <div class="card border-0 shadow-sm h-100">
            <div class="card-header bg-dark text-white fw-bold d-flex justify-content-between align-items-center gap-2">
                <span><i class="fas fa-flag-checkered me-2 text-warning"></i>Závěrečné hodnocení a motivace</span>
                <label class="form-check form-check-inline text-white small mb-0">
                    <input class="form-check-input tp-completion-toggle" type="checkbox" data-section-id="final" <?= $completionState['final'] ? 'checked' : '' ?>>
                    <span class="form-check-label">Hotovo</span>
                </label>
            </div>
            <div class="card-body">
                <textarea class="form-control tp-rich-editor" data-field="final_text" rows="5"><?= h((string)($plan['final_text'] ?? '')) ?></textarea>
            </div>
        </div>
    </div>
    <div class="col-12">
        <div class="card border-0 shadow-sm">
            <div class="card-header bg-dark text-white fw-bold d-flex justify-content-between align-items-center gap-2">
                <span><i class="fas fa-signature me-2 text-warning"></i>Podpis trenéra</span>
                <label class="form-check form-check-inline text-white small mb-0">
                    <input class="form-check-input tp-completion-toggle" type="checkbox" data-section-id="signature" <?= $completionState['signature'] ? 'checked' : '' ?>>
                    <span class="form-check-label">Hotovo</span>
                </label>
            </div>
            <div class="card-body">
                <textarea class="form-control tp-plain-autosave" id="tpSignature" data-field="signature_text" rows="3"
                          placeholder="<?= h($defaultSignature) ?>"><?= h((string)($plan['signature_text'] ?? '')) ?></textarea>
                <div class="form-text">Jméno, kontaktní údaje, případně název provozovny. Pokud pole necháte prázdné, použije se v tiskovém výstupu „<?= h($coachDisplayName) ?>“.</div>
            </div>
        </div>
    </div>
</div>

<!-- ======================== Modal: aktivita ======================== -->
<div class="modal fade" id="tpActivityModal" tabindex="-1" aria-hidden="true">
    <div class="modal-dialog modal-lg modal-dialog-centered">
        <div class="modal-content border-0 shadow-lg">
            <form id="tpActivityForm">
                <div class="modal-header bg-dark text-white">
                    <h5 class="modal-title fw-bold" id="tpActivityModalTitle"><i class="fas fa-person-running me-2 text-warning"></i>Trénink</h5>
                    <button type="button" class="btn-close btn-close-white" data-bs-dismiss="modal" aria-label="Zavřít"></button>
                </div>
                <div class="modal-body">
                    <input type="hidden" id="tpActivityId">
                    <input type="hidden" id="tpActivityDayId">
                    <div class="row g-3">
                        <div class="col-12 col-md-7">
                            <label class="form-label fw-bold" for="tpActivityName">Název tréninku *</label>
                            <input type="text" class="form-control" id="tpActivityName" maxlength="190" required
                                   placeholder="Např. Silový trénink – nohy">
                        </div>
                        <div class="col-12 col-md-5">
                            <label class="form-label fw-bold" for="tpActivityType">Typ aktivity</label>
                            <select class="form-select" id="tpActivityType">
                                <option value="0">– Nezvoleno –</option>
                                <?php foreach ($activityTypes as $type): ?>
                                    <option value="<?= (int)$type['id'] ?>"><?= h($type['name']) ?></option>
                                <?php endforeach; ?>
                            </select>
                        </div>
                        <div class="col-12">
                            <label class="form-label fw-bold" for="tpActivityDescription">Popis tréninku</label>
                            <textarea class="form-control" id="tpActivityDescription" rows="3"></textarea>
                        </div>
                        <div class="col-12 col-sm-6">
                            <label class="form-label fw-bold" for="tpActivityDuration">Doporučená délka trvání</label>
                            <input type="text" class="form-control" id="tpActivityDuration" maxlength="100" placeholder="Např. 60 minut">
                        </div>
                        <div class="col-12 col-sm-6">
                            <label class="form-label fw-bold" for="tpActivityIntensity">Doporučená intenzita</label>
                            <input type="text" class="form-control" id="tpActivityIntensity" maxlength="100" placeholder="Např. střední, 70 % TF max">
                        </div>
                        <div class="col-12">
                            <label class="form-label fw-bold" for="tpActivityNote">Poznámka trenéra</label>
                            <textarea class="form-control" id="tpActivityNote" rows="2"></textarea>
                        </div>
                    </div>
                </div>
                <div class="modal-footer tp-modal-actions">
                    <button type="button" class="btn btn-outline-secondary" data-bs-dismiss="modal">Zrušit</button>
                    <button type="submit" class="btn btn-warning fw-bold"><i class="fas fa-check me-1"></i>Uložit trénink</button>
                </div>
            </form>
        </div>
    </div>
</div>

<!-- ======================== Modal: cvik ======================== -->
<div class="modal fade" id="tpExerciseModal" tabindex="-1" aria-hidden="true">
    <div class="modal-dialog modal-lg modal-dialog-centered modal-dialog-scrollable">
        <div class="modal-content border-0 shadow-lg">
            <form id="tpExerciseForm">
                <div class="modal-header bg-dark text-white">
                    <h5 class="modal-title fw-bold" id="tpExerciseModalTitle"><i class="fas fa-dumbbell me-2 text-warning"></i>Cvik</h5>
                    <button type="button" class="btn-close btn-close-white" data-bs-dismiss="modal" aria-label="Zavřít"></button>
                </div>
                <div class="modal-body">
                    <input type="hidden" id="tpExerciseId">
                    <input type="hidden" id="tpExerciseActivityId">
                    <input type="hidden" id="tpExerciseCatalogId">
                    <input type="hidden" id="tpExercisePhotoPath">
                    <div class="row g-3">
                        <div class="col-12 d-flex gap-3 align-items-start">
                            <img id="tpExercisePhotoPreview" src="" alt="" class="rounded border d-none" style="width:96px;height:96px;object-fit:cover">
                            <div class="flex-grow-1">
                                <label class="form-label fw-bold" for="tpExerciseName">Název cviku *</label>
                                <div class="input-group">
                                    <input type="text" class="form-control" id="tpExerciseName" maxlength="190" required
                                           placeholder="Např. Dřep s velkou činkou">
                                    <?php if ($exercisePickerEnabled): ?>
                                        <button type="button" class="btn btn-outline-secondary" data-open-exercise-database-picker
                                                title="Vybrat cvik z Databáze cviků">
                                            <i class="fas fa-database me-1"></i>Z databáze
                                        </button>
                                    <?php endif; ?>
                                </div>
                                <div class="form-text" id="tpExerciseCatalogInfo"></div>
                            </div>
                        </div>
                        <div class="col-12">
                            <label class="form-label fw-bold" for="tpExerciseDescription">Popis / instrukce k provedení</label>
                            <textarea class="form-control" id="tpExerciseDescription" rows="3"></textarea>
                        </div>
                        <div class="col-4 col-md-2">
                            <label class="form-label fw-bold" for="tpExerciseSets">Série</label>
                            <input type="text" class="form-control" id="tpExerciseSets" maxlength="30" placeholder="4">
                        </div>
                        <div class="col-4 col-md-2">
                            <label class="form-label fw-bold" for="tpExerciseReps">Opakování</label>
                            <input type="text" class="form-control" id="tpExerciseReps" maxlength="60" placeholder="8–12">
                        </div>
                        <div class="col-4 col-md-2">
                            <label class="form-label fw-bold" for="tpExerciseWeight">Váha (kg)</label>
                            <input type="text" class="form-control" id="tpExerciseWeight" maxlength="60" placeholder="60">
                        </div>
                        <div class="col-4 col-md-2">
                            <label class="form-label fw-bold" for="tpExerciseDuration">Délka (s)</label>
                            <input type="text" class="form-control" id="tpExerciseDuration" maxlength="60" placeholder="45">
                        </div>
                        <div class="col-4 col-md-2">
                            <label class="form-label fw-bold" for="tpExerciseDistance">Vzdálenost</label>
                            <input type="text" class="form-control" id="tpExerciseDistance" maxlength="60" placeholder="400 m">
                        </div>
                        <div class="col-4 col-md-2">
                            <label class="form-label fw-bold" for="tpExerciseRest">Pauza</label>
                            <input type="text" class="form-control" id="tpExerciseRest" maxlength="60" placeholder="90 s">
                        </div>
                        <div class="col-6 col-md-3">
                            <label class="form-label fw-bold" for="tpExerciseTempo">Tempo</label>
                            <input type="text" class="form-control" id="tpExerciseTempo" maxlength="60" placeholder="3-1-1">
                        </div>
                        <div class="col-6 col-md-3">
                            <label class="form-label fw-bold" for="tpExerciseRpe">RPE / náročnost</label>
                            <input type="text" class="form-control" id="tpExerciseRpe" maxlength="30" placeholder="RPE 8">
                        </div>
                        <div class="col-12 col-md-6">
                            <label class="form-label fw-bold" for="tpExerciseNote">Individuální poznámka</label>
                            <input type="text" class="form-control" id="tpExerciseNote" maxlength="500">
                        </div>
                    </div>
                </div>
                <div class="modal-footer">
                    <button type="button" class="btn btn-outline-secondary" data-bs-dismiss="modal">Zrušit</button>
                    <button type="submit" class="btn btn-warning fw-bold"><i class="fas fa-check me-1"></i>Uložit cvik</button>
                </div>
            </form>
        </div>
    </div>
</div>

<!-- ======================== Modal: odpočinkový den ======================== -->
<div class="modal fade" id="tpRestModal" tabindex="-1" aria-hidden="true">
    <div class="modal-dialog modal-dialog-centered">
        <div class="modal-content border-0 shadow-lg">
            <form id="tpRestForm">
                <div class="modal-header bg-dark text-white">
                    <h5 class="modal-title fw-bold"><i class="fas fa-mug-hot me-2 text-warning"></i>Odpočinkový den</h5>
                    <button type="button" class="btn-close btn-close-white" data-bs-dismiss="modal" aria-label="Zavřít"></button>
                </div>
                <div class="modal-body">
                    <input type="hidden" id="tpRestDayId">
                    <div class="form-check form-switch mb-3">
                        <input class="form-check-input" type="checkbox" id="tpRestIsRest">
                        <label class="form-check-label fw-bold" for="tpRestIsRest">Označit den jako odpočinkový</label>
                    </div>
                    <label class="form-label fw-bold" for="tpRestNote">Doporučení trenéra</label>
                    <textarea class="form-control" id="tpRestNote" rows="3"
                              placeholder="Např. aktivní regenerace, procházka, strečink, dostatečný spánek, mobilita…"></textarea>
                </div>
                <div class="modal-footer">
                    <button type="button" class="btn btn-outline-secondary" data-bs-dismiss="modal">Zrušit</button>
                    <button type="submit" class="btn btn-warning fw-bold"><i class="fas fa-check me-1"></i>Uložit</button>
                </div>
            </form>
        </div>
    </div>
</div>

<!-- ======================== Modal: kopírovat den ======================== -->
<div class="modal fade" id="tpCopyDayModal" tabindex="-1" aria-hidden="true">
    <div class="modal-dialog modal-dialog-centered">
        <div class="modal-content border-0 shadow-lg">
            <form id="tpCopyDayForm">
                <div class="modal-header bg-dark text-white">
                    <h5 class="modal-title fw-bold"><i class="fas fa-copy me-2 text-warning"></i>Kopírovat den</h5>
                    <button type="button" class="btn-close btn-close-white" data-bs-dismiss="modal" aria-label="Zavřít"></button>
                </div>
                <div class="modal-body">
                    <input type="hidden" id="tpCopyDaySourceId">
                    <p class="small text-muted mb-2" id="tpCopyDaySourceLabel"></p>
                    <div class="fw-bold mb-2">Zkopírovat obsah do dnů</div>
                    <div id="tpCopyDayTargets" class="tp-copy-day-targets border rounded p-2" role="group" aria-label="Cílové dny"></div>
                    <div class="form-text mt-2">Vyberte jeden nebo více dnů. Zkopírovaný obsah se přidá k případným stávajícím aktivitám.</div>
                    <div id="tpCopyDayError" class="small text-danger mt-2 d-none" role="alert">Vyberte alespoň jeden cílový den.</div>
                </div>
                <div class="modal-footer">
                    <button type="button" class="btn btn-outline-secondary" data-bs-dismiss="modal">Zrušit</button>
                    <button type="submit" class="btn btn-warning fw-bold" id="tpCopyDaySubmit"><i class="fas fa-copy me-1"></i>Zkopírovat</button>
                </div>
            </form>
        </div>
    </div>
</div>

<!-- ======================== Modal: kopírovat týden ======================== -->
<div class="modal fade" id="tpCopyWeekModal" tabindex="-1" aria-hidden="true">
    <div class="modal-dialog modal-dialog-centered">
        <div class="modal-content border-0 shadow-lg">
            <form id="tpCopyWeekForm">
                <div class="modal-header bg-dark text-white">
                    <h5 class="modal-title fw-bold"><i class="fas fa-copy me-2 text-warning"></i>Kopírovat týden</h5>
                    <button type="button" class="btn-close btn-close-white" data-bs-dismiss="modal" aria-label="Zavřít"></button>
                </div>
                <div class="modal-body">
                    <input type="hidden" id="tpCopyWeekSourceId">
                    <p class="small text-muted mb-3" id="tpCopyWeekSourceLabel"></p>
                    <div class="form-check mb-3">
                        <input class="form-check-input" type="radio" name="tpCopyWeekMode" id="tpCopyWeekModeAppend" value="append" checked>
                        <label class="form-check-label fw-bold" for="tpCopyWeekModeAppend">Přidat týden na konec</label>
                    </div>
                    <div class="form-check mb-3">
                        <input class="form-check-input" type="radio" name="tpCopyWeekMode" id="tpCopyWeekModeReplace" value="replace">
                        <label class="form-check-label fw-bold" for="tpCopyWeekModeReplace">Nahradit existující týden</label>
                    </div>
                    <div id="tpCopyWeekTargetWrap" class="mb-3 d-none">
                        <label class="form-label fw-bold" for="tpCopyWeekTarget">Týden, který se nahradí</label>
                        <select class="form-select" id="tpCopyWeekTarget"></select>
                    </div>
                    <p class="small text-muted mb-0" id="tpCopyWeekModeHelp"></p>
                </div>
                <div class="modal-footer">
                    <button type="button" class="btn btn-outline-secondary" data-bs-dismiss="modal">Zrušit</button>
                    <button type="submit" class="btn btn-warning fw-bold"><i class="fas fa-copy me-1"></i>Pokračovat</button>
                </div>
            </form>
        </div>
    </div>
</div>

<!-- ======================== Modal: suplement ======================== -->
<div class="modal fade" id="tpSupplementModal" tabindex="-1" aria-hidden="true">
    <div class="modal-dialog modal-lg modal-dialog-centered">
        <div class="modal-content border-0 shadow-lg">
            <form id="tpSupplementForm">
                <div class="modal-header bg-dark text-white">
                    <h5 class="modal-title fw-bold"><i class="fas fa-pills me-2 text-warning"></i>Suplement</h5>
                    <button type="button" class="btn-close btn-close-white" data-bs-dismiss="modal" aria-label="Zavřít"></button>
                </div>
                <div class="modal-body">
                    <input type="hidden" id="tpSupplementId">
                    <div class="row g-3">
                        <div class="col-12 col-md-6">
                            <label class="form-label fw-bold" for="tpSupplementName">Název suplementu *</label>
                            <input type="text" class="form-control" id="tpSupplementName" maxlength="190" required placeholder="Např. Kreatin monohydrát">
                        </div>
                        <div class="col-6 col-md-3">
                            <label class="form-label fw-bold" for="tpSupplementAmount">Množství</label>
                            <input type="text" class="form-control" id="tpSupplementAmount" maxlength="100" placeholder="5">
                        </div>
                        <div class="col-6 col-md-3">
                            <label class="form-label fw-bold" for="tpSupplementUnit">Jednotka</label>
                            <input type="text" class="form-control" id="tpSupplementUnit" maxlength="50" placeholder="g">
                        </div>
                        <div class="col-12 col-md-4">
                            <label class="form-label fw-bold" for="tpSupplementTime">Denní doba užívání</label>
                            <input type="text" class="form-control" id="tpSupplementTime" maxlength="190" placeholder="Ráno / večer">
                        </div>
                        <div class="col-12 col-md-4">
                            <label class="form-label fw-bold" for="tpSupplementRelation">Vztah k tréninku</label>
                            <select class="form-select" id="tpSupplementRelation">
                                <option value="">– Nezvoleno –</option>
                                <option value="Před tréninkem">Před tréninkem</option>
                                <option value="Po tréninku">Po tréninku</option>
                                <option value="Během tréninku">Během tréninku</option>
                                <option value="Během dne">Během dne</option>
                            </select>
                        </div>
                        <div class="col-12 col-md-4">
                            <label class="form-label fw-bold" for="tpSupplementDuration">Délka užívání</label>
                            <input type="text" class="form-control" id="tpSupplementDuration" maxlength="190" placeholder="Např. po dobu plánu">
                        </div>
                        <div class="col-12">
                            <label class="form-label fw-bold" for="tpSupplementNote">Poznámka trenéra</label>
                            <textarea class="form-control" id="tpSupplementNote" rows="2"></textarea>
                        </div>
                    </div>
                </div>
                <div class="modal-footer">
                    <button type="button" class="btn btn-outline-secondary" data-bs-dismiss="modal">Zrušit</button>
                    <button type="submit" class="btn btn-warning fw-bold"><i class="fas fa-check me-1"></i>Uložit suplement</button>
                </div>
            </form>
        </div>
    </div>
</div>

<div class="tp-save-indicator alert py-2 px-3 mb-0 shadow" id="tpSaveIndicator" role="status" aria-live="polite"></div>

<?php if ($exercisePickerEnabled): ?>
    <?php renderExerciseDatabasePicker(BASE_URL . '/exercise_database_catalog_data.php?include_app_exercises=1'); ?>
<?php endif; ?>

<script>
window.TP_EDITOR_CONFIG = {
    planId: <?= (int)$planId ?>,
    csrfToken: <?= json_encode(csrfToken(), JSON_UNESCAPED_UNICODE | JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT) ?>,
    apiUrl: <?= json_encode(BASE_URL . '/api/training_plan_builder.php', JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT) ?>,
    imageBaseUrl: <?= json_encode(BASE_URL . '/data/exercise-database/images/', JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT) ?>,
    uploadExerciseImageBaseUrl: <?= json_encode(BASE_URL . '/uploads/exercises/', JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT) ?>,
    tree: <?= json_encode($tree, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT) ?>,
    supplements: <?= json_encode($supplements, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT) ?>,
    completionState: <?= json_encode($completionState, JSON_UNESCAPED_UNICODE | JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT) ?>,
    dayNames: <?= json_encode(TRAINING_PLAN_DAY_NAMES, JSON_UNESCAPED_UNICODE | JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT) ?>
};
</script>
<script src="https://cdn.jsdelivr.net/npm/sortablejs@1.15.3/Sortable.min.js"></script>
<script src="https://cdn.jsdelivr.net/npm/tinymce@7/tinymce.min.js" referrerpolicy="origin"></script>
<script src="<?= h(BASE_URL . '/assets/js/training-plan-editor.js?v=9') ?>" defer></script>

<?php renderFooter(); ?>
