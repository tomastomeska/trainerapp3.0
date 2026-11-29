<?php
require_once __DIR__ . '/includes/auth.php';
require_once __DIR__ . '/includes/functions.php';
require_once __DIR__ . '/includes/training_plan_access.php';
require_once __DIR__ . '/includes/training_plan_schema.php';

requireLogin();

$coachId = (int)getCurrentCoachId();
$pdo     = getDB();
$error   = null;

if (!trainingPlanAccessIsEnabled($pdo, $coachId)) {
    flash('warning', 'Tréninkové plány zatím nemáte zpřístupněné.');
    redirect(BASE_URL . '/dashboard.php');
}

trainingPlansEnsureSchema($pdo);

function tpOwnedPlan(PDO $pdo, int $coachId, int $planId): ?array
{
    return trainingPlanFetchForCoach($pdo, $coachId, $planId);
}

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $action = trim((string)($_POST['action'] ?? ''));
    if (!verifyCsrf($_POST['csrf_token'] ?? '')) {
        $error = 'Neplatný bezpečnostní token.';
    } elseif ($action === 'create') {
        $name      = trim((string)($_POST['name'] ?? ''));
        $mode      = (string)($_POST['mode'] ?? 'library');
        $athleteId = intParam($_POST, 'athlete_id');
        $validFrom = trim((string)($_POST['valid_from'] ?? ''));
        $validTo   = trim((string)($_POST['valid_to'] ?? ''));

        if ($name === '') {
            $error = 'Zadejte název tréninkového plánu.';
        } elseif (mb_strlen($name) > 190) {
            $error = 'Název tréninkového plánu je příliš dlouhý (max. 190 znaků).';
        } elseif (!in_array($mode, ['library', 'athlete'], true)) {
            $error = 'Vyberte, zda má být plán samostatný nebo pro sportovce.';
        } elseif ($mode === 'athlete' && $athleteId <= 0) {
            $error = 'Vyberte sportovce, pro kterého se má plán vytvořit.';
        } else {
            $athleteRow = null;
            if ($mode === 'athlete' && $athleteId > 0) {
                $athleteStmt = $pdo->prepare('SELECT id FROM athletes WHERE id = ? AND coach_id = ? LIMIT 1');
                $athleteStmt->execute([$athleteId, $coachId]);
                $athleteRow = $athleteStmt->fetch();
                if (!$athleteRow) {
                    $error = 'Vybraný sportovec nebyl nalezen.';
                }
            } else {
                $athleteId = 0;
            }

            $validFromSql = $validFrom === '' ? null : DateTime::createFromFormat('!Y-m-d', $validFrom);
            $validToSql   = $validTo === '' ? null : DateTime::createFromFormat('!Y-m-d', $validTo);
            $validFromSql = $validFromSql && $validFromSql->format('Y-m-d') === $validFrom ? $validFrom : null;
            $validToSql   = $validToSql && $validToSql->format('Y-m-d') === $validTo ? $validTo : null;
            if ($validFrom !== '' && $validFromSql === null) {
                $error = 'Datum platnosti OD není platné.';
            } elseif ($validTo !== '' && $validToSql === null) {
                $error = 'Datum platnosti DO není platné.';
            }
            if ($error === null && $validFromSql && $validToSql && $validFromSql > $validToSql) {
                $error = 'Datum platnosti OD nesmí být později než datum platnosti DO.';
            }

            if ($error === null) {
                try {
                    $pdo->beginTransaction();
                    $pdo->prepare(
                        'INSERT INTO training_plans (coach_id, athlete_id, name, status, valid_from, valid_to)
                         VALUES (?, ?, ?, ?, ?, ?)'
                    )->execute([
                        $coachId,
                        $athleteId > 0 ? $athleteId : null,
                        $name,
                        'draft',
                        $validFromSql,
                        $validToSql,
                    ]);
                    $newPlanId = (int)$pdo->lastInsertId();

                    if ($athleteId > 0) {
                        $plan = tpOwnedPlan($pdo, $coachId, $newPlanId);
                        if ($plan) {
                            $plan = trainingPlanFillAthleteData($pdo, $plan, $athleteId);
                            $pdo->prepare(
                                'UPDATE training_plans
                                 SET athlete_first_name = ?, athlete_last_name = ?, athlete_email = ?, athlete_phone = ?, athlete_weight_kg = ?
                                 WHERE id = ?'
                            )->execute([
                                $plan['athlete_first_name'],
                                $plan['athlete_last_name'],
                                $plan['athlete_email'],
                                $plan['athlete_phone'],
                                $plan['athlete_weight_kg'],
                                $newPlanId,
                            ]);
                        }
                    }

                    $generatedWeeks = trainingPlanGeneratePeriodWeeks($pdo, $newPlanId);
                    $pdo->commit();
                    $message = 'Tréninkový plán byl vytvořen.';
                    if ($generatedWeeks > 0) {
                        $message .= ' Týdny pro zadané období byly připraveny.';
                    }
                    flash('success', $message . ' Nyní jej můžete sestavit.');
                    redirect(BASE_URL . '/training_plan_edit.php?id=' . $newPlanId);
                } catch (Throwable $e) {
                    if ($pdo->inTransaction()) {
                        $pdo->rollBack();
                    }
                    error_log('Training plan creation failed: ' . $e->getMessage());
                    $error = 'Tréninkový plán se nepodařilo vytvořit. Zkuste to prosím znovu.';
                }
            }
        }
    } elseif ($action === 'send_to_athlete') {
        $planId = intParam($_POST, 'plan_id');
        $plan = tpOwnedPlan($pdo, $coachId, $planId);
        $athleteId = (int)($plan['athlete_id'] ?? 0);

        if (
            !$plan
            || (int)$plan['is_template'] === 1
            || $athleteId <= 0
            || !in_array((string)$plan['status'], ['active', 'completed'], true)
        ) {
            flash('danger', 'Plán musí být přiřazený sportovci a označený jako aktivní nebo dokončený, než jej odešlete.');
        } elseif (!empty($plan['sent_at'])) {
            flash('warning', 'Tento plán už byl sportovci odeslán.');
        } else {
            $sendStmt = $pdo->prepare(
                "UPDATE training_plans
                 SET sent_at = CURRENT_TIMESTAMP
                 WHERE id = ? AND coach_id = ? AND athlete_id = ? AND is_template = 0
                   AND status IN ('active', 'completed') AND sent_at IS NULL"
            );
            $sendStmt->execute([$planId, $coachId, $athleteId]);
            if ($sendStmt->rowCount() > 0) {
                flash('success', 'Tréninkový plán byl odeslán do profilu sportovce.');
            } else {
                flash('warning', 'Plán se nepodařilo odeslat. Zkontrolujte jeho stav a přiřazení sportovce.');
            }
        }

        redirect(BASE_URL . '/training_plans.php?tab=athletes&athlete_id=' . $athleteId);
    } elseif (in_array($action, ['delete', 'copy', 'archive', 'unarchive', 'make_template'], true)) {
        $planId = intParam($_POST, 'plan_id');
        $plan   = tpOwnedPlan($pdo, $coachId, $planId);
        if (!$plan) {
            flash('danger', 'Tréninkový plán nebyl nalezen.');
            redirect(BASE_URL . '/training_plans.php');
        }

        if ($action === 'delete') {
            $pdo->prepare('DELETE FROM training_plans WHERE id = ? AND coach_id = ?')->execute([$planId, $coachId]);
            flash('success', 'Tréninkový plán byl smazán.');
        } elseif ($action === 'copy') {
            try {
                $pdo->beginTransaction();
                $newId = trainingPlanDeepCopy($pdo, $planId, [
                    'name'         => mb_substr($plan['name'] . ' (kopie)', 0, 190),
                    'status'       => 'draft',
                    'is_template'  => 0,
                    'version'      => 1,
                    'root_plan_id' => null,
                ]);
                $pdo->commit();
                flash('success', 'Tréninkový plán byl zkopírován.');
                redirect(BASE_URL . '/training_plan_edit.php?id=' . $newId);
            } catch (Throwable $e) {
                if ($pdo->inTransaction()) {
                    $pdo->rollBack();
                }
                error_log('Training plan copy failed: ' . $e->getMessage());
                flash('danger', 'Plán se nepodařilo zkopírovat.');
            }
        } elseif ($action === 'archive') {
            $pdo->prepare("UPDATE training_plans SET status = 'archived' WHERE id = ? AND coach_id = ?")
                ->execute([$planId, $coachId]);
            flash('success', 'Tréninkový plán byl archivován.');
        } elseif ($action === 'unarchive') {
            $pdo->prepare("UPDATE training_plans SET status = 'draft' WHERE id = ? AND coach_id = ?")
                ->execute([$planId, $coachId]);
            flash('success', 'Tréninkový plán byl obnoven z archivu.');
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
        }
        redirect(BASE_URL . '/training_plans.php');
    } elseif ($action === 'send_template') {
        $templateId = intParam($_POST, 'template_id');
        $athleteId  = intParam($_POST, 'athlete_id');
        $template   = tpOwnedPlan($pdo, $coachId, $templateId);
        if (!$template || (int)$template['is_template'] !== 1) {
            flash('danger', 'Šablona nebyla nalezena.');
            redirect(BASE_URL . '/training_plans.php?tab=templates');
        }

        $athleteStmt = $pdo->prepare('SELECT id FROM athletes WHERE id = ? AND coach_id = ? LIMIT 1');
        $athleteStmt->execute([$athleteId, $coachId]);
        if ($athleteId <= 0 || !$athleteStmt->fetchColumn()) {
            flash('danger', 'Vyberte platného sportovce, kterému se má šablona odeslat.');
            redirect(BASE_URL . '/training_plans.php?tab=templates');
        }

        try {
            $pdo->beginTransaction();
            $newId = trainingPlanDeepCopy($pdo, $templateId, [
                'name'         => mb_substr($template['name'], 0, 190),
                'status'       => 'active',
                'is_template'  => 0,
                'version'      => 1,
                'root_plan_id' => null,
                'athlete_id'   => $athleteId,
            ]);
            $plan = tpOwnedPlan($pdo, $coachId, $newId);
            if (!$plan) {
                throw new RuntimeException('Nový plán se nepodařilo načíst.');
            }
            $plan = trainingPlanFillAthleteData($pdo, $plan, $athleteId, true);
            $pdo->prepare(
                'UPDATE training_plans
                 SET athlete_first_name = ?, athlete_last_name = ?, athlete_email = ?, athlete_phone = ?,
                     athlete_weight_kg = ?, sent_at = CURRENT_TIMESTAMP
                 WHERE id = ? AND coach_id = ?'
            )->execute([
                $plan['athlete_first_name'],
                $plan['athlete_last_name'],
                $plan['athlete_email'],
                $plan['athlete_phone'],
                $plan['athlete_weight_kg'],
                $newId,
                $coachId,
            ]);
            $pdo->commit();
            flash('success', 'Šablona byla bez úprav odeslána sportovci.');
            redirect(BASE_URL . '/training_plans.php?tab=athletes&athlete_id=' . $athleteId);
        } catch (Throwable $e) {
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }
            error_log('Training plan template send failed: ' . $e->getMessage());
            flash('danger', 'Šablonu se nepodařilo sportovci odeslat.');
            redirect(BASE_URL . '/training_plans.php?tab=templates');
        }
    } elseif ($action === 'use_template') {
        $templateId = intParam($_POST, 'template_id');
        $athleteId  = intParam($_POST, 'athlete_id');
        $template   = tpOwnedPlan($pdo, $coachId, $templateId);
        if (!$template || (int)$template['is_template'] !== 1) {
            flash('danger', 'Šablona nebyla nalezena.');
            redirect(BASE_URL . '/training_plans.php');
        }
        if ($athleteId > 0) {
            $athleteStmt = $pdo->prepare('SELECT id FROM athletes WHERE id = ? AND coach_id = ? LIMIT 1');
            $athleteStmt->execute([$athleteId, $coachId]);
            if (!$athleteStmt->fetch()) {
                $athleteId = 0;
            }
        }
        try {
            $pdo->beginTransaction();
            $newId = trainingPlanDeepCopy($pdo, $templateId, [
                'name'         => mb_substr($template['name'], 0, 190),
                'status'       => 'draft',
                'is_template'  => 0,
                'version'      => 1,
                'root_plan_id' => null,
                'athlete_id'   => $athleteId > 0 ? $athleteId : null,
            ]);
            if ($athleteId > 0) {
                $plan = tpOwnedPlan($pdo, $coachId, $newId);
                if ($plan) {
                    $plan = trainingPlanFillAthleteData($pdo, $plan, $athleteId);
                    $pdo->prepare(
                        'UPDATE training_plans
                         SET athlete_first_name = ?, athlete_last_name = ?, athlete_email = ?, athlete_phone = ?, athlete_weight_kg = ?
                         WHERE id = ?'
                    )->execute([
                        $plan['athlete_first_name'],
                        $plan['athlete_last_name'],
                        $plan['athlete_email'],
                        $plan['athlete_phone'],
                        $plan['athlete_weight_kg'],
                        $newId,
                    ]);
                }
            }
            $pdo->commit();
            flash('success', 'Ze šablony byl vytvořen nový tréninkový plán.');
            redirect(BASE_URL . '/training_plan_edit.php?id=' . $newId);
        } catch (Throwable $e) {
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }
            error_log('Training plan use template failed: ' . $e->getMessage());
            flash('danger', 'Plán se nepodařilo ze šablony vytvořit.');
            redirect(BASE_URL . '/training_plans.php');
        }
    }
}

// ------------------------------------------------------------
// Filtry a data
// ------------------------------------------------------------
$filterQ        = trim((string)($_GET['q'] ?? ''));
$filterStatus   = trim((string)($_GET['status'] ?? ''));
$filterValidity = trim((string)($_GET['validity'] ?? ''));
if (!array_key_exists($filterStatus, TRAINING_PLAN_STATUSES)) {
    $filterStatus = '';
}
if (!in_array($filterValidity, ['current', 'future', 'past'], true)) {
    $filterValidity = '';
}

$where  = ['p.coach_id = ?', 'p.is_template = 0'];
$params = [$coachId];

if ($filterQ !== '') {
    $where[]  = '(p.name LIKE ? OR CONCAT(COALESCE(p.athlete_first_name, a.first_name, \'\'), \' \', COALESCE(p.athlete_last_name, a.last_name, \'\')) LIKE ?)';
    $like     = '%' . $filterQ . '%';
    $params[] = $like;
    $params[] = $like;
}
if ($filterStatus !== '') {
    $where[]  = 'p.status = ?';
    $params[] = $filterStatus;
}
if ($filterValidity === 'current') {
    $where[] = '(p.valid_from IS NULL OR p.valid_from <= CURDATE()) AND (p.valid_to IS NULL OR p.valid_to >= CURDATE())';
} elseif ($filterValidity === 'future') {
    $where[] = 'p.valid_from IS NOT NULL AND p.valid_from > CURDATE()';
} elseif ($filterValidity === 'past') {
    $where[] = 'p.valid_to IS NOT NULL AND p.valid_to < CURDATE()';
}

$plansStmt = $pdo->prepare(
    'SELECT p.*,
            COALESCE(NULLIF(TRIM(CONCAT(COALESCE(p.athlete_first_name, \'\'), \' \', COALESCE(p.athlete_last_name, \'\'))), \'\'),
                     NULLIF(TRIM(CONCAT(COALESCE(a.first_name, \'\'), \' \', COALESCE(a.last_name, \'\'))), \'\')) AS athlete_display_name,
            (SELECT COUNT(*) FROM training_plan_weeks w WHERE w.plan_id = p.id) AS week_count
     FROM training_plans p
     LEFT JOIN athletes a ON a.id = p.athlete_id
     WHERE ' . implode(' AND ', $where) . '
     ORDER BY p.updated_at DESC, p.id DESC'
);
$plansStmt->execute($params);
$plans = $plansStmt->fetchAll();

$goalNamesByPlan = [];
if ($plans) {
    $planIds = array_map(static fn(array $p): int => (int)$p['id'], $plans);
    $goalStmt = $pdo->prepare(
        'SELECT l.plan_id, g.name
         FROM training_plan_goal_links l
         JOIN training_plan_goals g ON g.id = l.goal_id
         WHERE l.plan_id IN (' . implode(',', array_fill(0, count($planIds), '?')) . ')
         ORDER BY g.sort_order ASC'
    );
    $goalStmt->execute($planIds);
    foreach ($goalStmt->fetchAll() as $row) {
        $goalNamesByPlan[(int)$row['plan_id']][] = $row['name'];
    }
}

$templatesStmt = $pdo->prepare(
    'SELECT p.*, (SELECT COUNT(*) FROM training_plan_weeks w WHERE w.plan_id = p.id) AS week_count
     FROM training_plans p
     WHERE p.coach_id = ? AND p.is_template = 1
     ORDER BY p.updated_at DESC, p.id DESC'
);
$templatesStmt->execute([$coachId]);
$templates = $templatesStmt->fetchAll();

$athletesStmt = $pdo->prepare(
    "SELECT a.id, a.first_name, a.last_name, a.email, a.phone_contact,
            (SELECT w.weight_kg FROM athlete_weight_logs w WHERE w.athlete_id = a.id ORDER BY w.measured_at DESC, w.id DESC LIMIT 1) AS current_weight,
            (SELECT COUNT(*) FROM training_plans p WHERE p.athlete_id = a.id AND p.coach_id = a.coach_id AND p.is_template = 0) AS plan_count,
            (SELECT COUNT(*) FROM training_plans p
             WHERE p.athlete_id = a.id AND p.coach_id = a.coach_id AND p.is_template = 0 AND p.status = 'active'
               AND (p.valid_from IS NULL OR p.valid_from <= CURDATE())
               AND (p.valid_to IS NULL OR p.valid_to >= CURDATE())) AS current_plan_count,
            (SELECT COUNT(*) FROM training_plans p
             WHERE p.athlete_id = a.id AND p.coach_id = a.coach_id AND p.is_template = 0 AND p.status = 'active'
               AND p.valid_from IS NOT NULL AND p.valid_from > CURDATE()) AS future_plan_count
     FROM athletes a
     WHERE a.coach_id = ?
     ORDER BY a.last_name ASC, a.first_name ASC"
);
$athletesStmt->execute([$coachId]);
$athletes = $athletesStmt->fetchAll();
$athletesWithPlans = array_values(array_filter(
    $athletes,
    static fn(array $athlete): bool => (int)$athlete['plan_count'] > 0
));

$activeTab = trim((string)($_GET['tab'] ?? 'athletes'));
if (!in_array($activeTab, ['athletes', 'plans', 'templates'], true)) {
    $activeTab = 'athletes';
}
$selectedAthleteId = intParam($_GET, 'athlete_id');
$selectedAthlete = null;
$athletePlanGroups = ['past' => [], 'current' => [], 'future' => [], 'archived' => []];
foreach ($athletes as $athlete) {
    if ((int)$athlete['id'] === $selectedAthleteId) {
        $selectedAthlete = $athlete;
        break;
    }
}
if ($selectedAthlete) {
    $athletePlansStmt = $pdo->prepare(
        'SELECT p.*,
                (SELECT COUNT(*) FROM training_plan_weeks w WHERE w.plan_id = p.id) AS week_count
         FROM training_plans p
         WHERE p.coach_id = ? AND p.athlete_id = ? AND p.is_template = 0
         ORDER BY p.valid_from DESC, p.updated_at DESC, p.id DESC'
    );
    $athletePlansStmt->execute([$coachId, $selectedAthleteId]);
    foreach ($athletePlansStmt->fetchAll() as $athletePlan) {
        $group = (string)$athletePlan['status'] === 'archived'
            ? 'archived'
            : trainingPlanPeriodCategory($athletePlan['valid_from'] ?? null, $athletePlan['valid_to'] ?? null);
        $athletePlan['period_group'] = $group;
        $athletePlanGroups[$group][] = $athletePlan;
    }
}

require_once __DIR__ . '/includes/header.php';
renderHeader('Tréninkové plány', false, true);
?>

<div class="d-flex flex-wrap justify-content-between align-items-center gap-2 mb-4">
    <h2 class="mb-0"><i class="fas fa-clipboard-list me-2 text-warning"></i>Tréninkové plány</h2>
    <button class="btn btn-warning fw-bold" data-bs-toggle="modal" data-bs-target="#addPlanModal">
        <i class="fas fa-plus me-1"></i>Nový tréninkový plán
    </button>
</div>

<?php if ($error): ?>
    <div class="alert alert-danger"><?= h($error) ?></div>
<?php endif; ?>

<ul class="nav nav-tabs mb-4" role="tablist">
    <li class="nav-item">
        <a class="nav-link <?= $activeTab === 'athletes' ? 'active fw-bold' : '' ?>" href="<?= BASE_URL ?>/training_plans.php?tab=athletes">
            <i class="fas fa-users me-1"></i>Sportovci
        </a>
    </li>
    <li class="nav-item">
        <a class="nav-link <?= $activeTab === 'plans' ? 'active fw-bold' : '' ?>" href="<?= BASE_URL ?>/training_plans.php?tab=plans">
            <i class="fas fa-clipboard-list me-1"></i>Všechny plány
        </a>
    </li>
    <li class="nav-item">
        <a class="nav-link <?= $activeTab === 'templates' ? 'active fw-bold' : '' ?>" href="<?= BASE_URL ?>/training_plans.php?tab=templates">
            <i class="fas fa-layer-group me-1"></i>Šablony
            <span class="badge rounded-pill bg-warning text-dark ms-1"><?= count($templates) ?></span>
        </a>
    </li>
</ul>

<?php if ($activeTab === 'athletes'): ?>
    <section class="card border-0 shadow-sm mb-4">
        <div class="card-header bg-dark text-white d-flex justify-content-between align-items-center gap-2">
            <span class="fw-bold"><i class="fas fa-users me-2 text-warning"></i>Sportovci</span>
            <span class="badge bg-warning text-dark"><?= count($athletesWithPlans) ?></span>
        </div>
        <?php if (!$athletesWithPlans): ?>
            <div class="card-body text-muted">Zatím nemáte sportovce s přiřazeným tréninkovým plánem.</div>
        <?php else: ?>
            <div class="card-body">
                <div class="row g-3">
                    <?php foreach ($athletesWithPlans as $athlete): ?>
                        <?php
                        $athleteId = (int)$athlete['id'];
                        $athleteName = trim((string)$athlete['first_name'] . ' ' . (string)$athlete['last_name']);
                        $athleteCardStatus = trainingPlanAthleteCardStatus(
                            (int)$athlete['current_plan_count'],
                            (int)$athlete['future_plan_count']
                        );
                        $statusLabels = [
                            'active' => ['Aktivní plán', 'bg-success'],
                            'future' => ['Budoucí plán', 'bg-info text-dark'],
                            'none' => ['Bez plánu', 'bg-secondary'],
                        ];
                        [$statusLabel, $statusClass] = $statusLabels[$athleteCardStatus];
                        ?>
                        <div class="col-12 col-md-6 col-xl-4">
                            <div class="card h-100 shadow-sm">
                                <div class="card-body d-flex flex-column">
                                    <div class="d-flex justify-content-between align-items-start gap-2 mb-2">
                                        <h3 class="h6 fw-bold mb-0"><?= h($athleteName) ?></h3>
                                        <span class="badge <?= h($statusClass) ?>"><?= h($statusLabel) ?></span>
                                    </div>
                                    <div class="small text-muted mb-3">
                                        <?php if ($athlete['current_weight'] !== null): ?>
                                            <i class="fas fa-weight-scale me-1"></i><?= h(rtrim(rtrim(number_format((float)$athlete['current_weight'], 1, ',', ' '), '0'), ',')) ?> kg ·
                                        <?php endif; ?>
                                        <?= (int)$athlete['plan_count'] ?> <?= (int)$athlete['plan_count'] === 1 ? 'plán' : 'plánů' ?>
                                    </div>
                                    <div class="d-flex gap-2 mt-auto">
                                        <a class="btn btn-sm btn-outline-dark flex-grow-1"
                                           href="<?= BASE_URL ?>/training_plans.php?tab=athletes&amp;athlete_id=<?= $athleteId ?>#athlete-detail">
                                            <i class="fas fa-folder-open me-1"></i>Plány sportovce
                                        </a>
                                        <button type="button" class="btn btn-sm btn-warning js-create-for-athlete"
                                                data-athlete-id="<?= $athleteId ?>"
                                                data-athlete-name="<?= h($athleteName) ?>"
                                                title="Vytvořit plán pro tohoto sportovce">
                                            <i class="fas fa-plus"></i>
                                        </button>
                                    </div>
                                </div>
                            </div>
                        </div>
                    <?php endforeach; ?>
                </div>
            </div>
        <?php endif; ?>
    </section>

    <?php if ($selectedAthlete): ?>
        <?php
        $categoryLabels = [
            'past' => ['Prošlé plány', 'fa-clock-rotate-left'],
            'current' => ['Probíhající plány', 'fa-person-running'],
            'future' => ['Budoucí plány', 'fa-calendar-plus'],
        ];
        ?>
        <section class="card border-0 shadow-sm mb-4" id="athlete-detail">
            <div class="card-header bg-dark text-white d-flex flex-wrap justify-content-between align-items-center gap-2">
                <h3 class="h5 mb-0"><i class="fas fa-user me-2 text-warning"></i><?= h(trim((string)$selectedAthlete['first_name'] . ' ' . (string)$selectedAthlete['last_name'])) ?></h3>
                <button type="button" class="btn btn-sm btn-warning fw-bold js-create-for-athlete"
                        data-athlete-id="<?= (int)$selectedAthlete['id'] ?>"
                        data-athlete-name="<?= h(trim((string)$selectedAthlete['first_name'] . ' ' . (string)$selectedAthlete['last_name'])) ?>">
                    <i class="fas fa-plus me-1"></i>Nový plán
                </button>
            </div>
            <div class="card-body">
                <div class="row g-2 mb-4">
                    <?php foreach ($categoryLabels as $category => [$label, $icon]): ?>
                        <div class="col-12 col-md-4">
                            <a class="card card-body text-decoration-none text-dark h-100" href="#athlete-plans-<?= h($category) ?>">
                                <span class="small text-muted"><i class="fas <?= h($icon) ?> me-1"></i><?= h($label) ?></span>
                                <strong class="fs-4"><?= count($athletePlanGroups[$category]) ?></strong>
                            </a>
                        </div>
                    <?php endforeach; ?>
                </div>

                <?php foreach ($categoryLabels as $category => [$label, $icon]): ?>
                    <section class="mb-4" id="athlete-plans-<?= h($category) ?>">
                        <h4 class="h6 fw-bold border-bottom pb-2">
                            <i class="fas <?= h($icon) ?> me-2 text-warning"></i><?= h($label) ?>
                            <span class="badge bg-light text-dark border"><?= count($athletePlanGroups[$category]) ?></span>
                        </h4>
                        <?php if (!$athletePlanGroups[$category]): ?>
                            <p class="small text-muted mb-0">V této kategorii zatím žádné plány.</p>
                        <?php else: ?>
                            <div class="list-group">
                                <?php foreach ($athletePlanGroups[$category] as $plan): ?>
                                    <?php $planId = (int)$plan['id']; ?>
                                    <div class="list-group-item">
                                        <div class="d-flex flex-wrap justify-content-between align-items-start gap-2">
                                            <div>
                                                <a class="fw-bold text-decoration-none" href="<?= BASE_URL ?>/training_plan_edit.php?id=<?= $planId ?>"><?= h($plan['name']) ?></a>
                                                <div class="small text-muted">
                                                    <?= (int)$plan['week_count'] ?> týdnů ·
                                                    <?php if ($plan['valid_from'] || $plan['valid_to']): ?>
                                                        <?= $plan['valid_from'] ? h(date('j. n. Y', strtotime($plan['valid_from']))) : '…' ?>
                                                        – <?= $plan['valid_to'] ? h(date('j. n. Y', strtotime($plan['valid_to']))) : '…' ?>
                                                    <?php else: ?>
                                                        Bez určené platnosti
                                                    <?php endif; ?>
                                                </div>
                                            </div>
                                            <div class="d-flex align-items-center gap-2 flex-wrap">
                                                <span class="badge <?= !empty($plan['sent_at']) ? 'bg-success' : 'bg-secondary' ?>">
                                                    <?= !empty($plan['sent_at']) ? 'Odesláno sportovci' : 'Neodesláno' ?>
                                                </span>
                                                <?php if (empty($plan['sent_at']) && in_array((string)$plan['status'], ['active', 'completed'], true)): ?>
                                                    <form method="post" onsubmit="return confirm('Odeslat tento plán do profilu sportovce?');">
                                                        <?= csrfField() ?>
                                                        <input type="hidden" name="action" value="send_to_athlete">
                                                        <input type="hidden" name="plan_id" value="<?= $planId ?>">
                                                        <button type="submit" class="btn btn-sm btn-warning fw-bold">
                                                            <i class="fas fa-paper-plane me-1"></i>Odeslat sportovci
                                                        </button>
                                                    </form>
                                                <?php elseif (empty($plan['sent_at']) && (string)$plan['status'] !== 'archived'): ?>
                                                    <span class="small text-muted">Před odesláním nastavte stav na Aktivní.</span>
                                                <?php endif; ?>
                                            </div>
                                        </div>
                                    </div>
                                <?php endforeach; ?>
                            </div>
                        <?php endif; ?>
                    </section>
                <?php endforeach; ?>

                <?php if ($athletePlanGroups['archived']): ?>
                    <details>
                        <summary class="fw-bold text-muted">Archivované plány (<?= count($athletePlanGroups['archived']) ?>)</summary>
                        <div class="list-group mt-2">
                            <?php foreach ($athletePlanGroups['archived'] as $plan): ?>
                                <a class="list-group-item list-group-item-action" href="<?= BASE_URL ?>/training_plan_edit.php?id=<?= (int)$plan['id'] ?>"><?= h($plan['name']) ?></a>
                            <?php endforeach; ?>
                        </div>
                    </details>
                <?php endif; ?>
            </div>
        </section>
    <?php endif; ?>
<?php endif; ?>

<?php if ($activeTab === 'plans'): ?>
<div class="card border-0 shadow-sm mb-4">
    <div class="card-body py-3">
        <form method="get" class="row g-2 align-items-end">
            <div class="col-12 col-md-4">
                <label class="form-label small fw-bold mb-1" for="filterQ">Hledat (název / sportovec)</label>
                <input type="search" class="form-control form-control-sm" id="filterQ" name="q"
                       value="<?= h($filterQ) ?>" placeholder="Např. HYROX nebo Novák">
            </div>
            <div class="col-6 col-md-3">
                <label class="form-label small fw-bold mb-1" for="filterStatus">Stav</label>
                <select class="form-select form-select-sm" id="filterStatus" name="status">
                    <option value="">Všechny stavy</option>
                    <?php foreach (TRAINING_PLAN_STATUSES as $statusKey => $statusLabel): ?>
                        <option value="<?= h($statusKey) ?>" <?= $filterStatus === $statusKey ? 'selected' : '' ?>><?= h($statusLabel) ?></option>
                    <?php endforeach; ?>
                </select>
            </div>
            <div class="col-6 col-md-3">
                <label class="form-label small fw-bold mb-1" for="filterValidity">Platnost</label>
                <select class="form-select form-select-sm" id="filterValidity" name="validity">
                    <option value="">Bez omezení</option>
                    <option value="current" <?= $filterValidity === 'current' ? 'selected' : '' ?>>Právě platné</option>
                    <option value="future" <?= $filterValidity === 'future' ? 'selected' : '' ?>>Budoucí</option>
                    <option value="past" <?= $filterValidity === 'past' ? 'selected' : '' ?>>Ukončené</option>
                </select>
            </div>
            <div class="col-12 col-md-2 d-flex gap-2">
                <button type="submit" class="btn btn-sm btn-dark flex-fill"><i class="fas fa-filter me-1"></i>Filtrovat</button>
                <a href="<?= BASE_URL ?>/training_plans.php" class="btn btn-sm btn-outline-secondary" title="Zrušit filtry"><i class="fas fa-times"></i></a>
            </div>
        </form>
    </div>
</div>
<?php endif; ?>

<div class="row g-4 <?= $activeTab === 'athletes' ? 'd-none' : '' ?>">
    <div class="col-12">
        <div class="card border-0 shadow-sm mb-4 <?= $activeTab === 'plans' ? '' : 'd-none' ?>">
            <div class="card-header bg-dark text-white d-flex justify-content-between align-items-center">
                <span class="fw-bold"><i class="fas fa-clipboard-list me-2 text-warning"></i>Moje plány</span>
                <span class="badge bg-warning text-dark"><?= count($plans) ?></span>
            </div>
            <?php if (empty($plans)): ?>
                <div class="card-body text-center py-5">
                    <div class="display-4 text-muted mb-3">📝</div>
                    <h5 class="text-muted">Zatím žádné tréninkové plány</h5>
                    <p class="text-muted mb-3">Vytvořte svůj první tréninkový plán – samostatně do knihovny, nebo rovnou pro sportovce.</p>
                    <button class="btn btn-warning fw-bold" data-bs-toggle="modal" data-bs-target="#addPlanModal">
                        <i class="fas fa-plus me-1"></i>Vytvořit první plán
                    </button>
                </div>
            <?php else: ?>
                <div class="table-responsive">
                    <table class="table table-hover align-middle mb-0">
                        <thead class="table-light">
                            <tr>
                                <th>Plán</th>
                                <th>Sportovec</th>
                                <th>Stav</th>
                                <th>Platnost</th>
                                <th class="text-end">Akce</th>
                            </tr>
                        </thead>
                        <tbody>
                            <?php foreach ($plans as $plan): ?>
                                <?php
                                $planId = (int)$plan['id'];
                                $goalNames = $goalNamesByPlan[$planId] ?? [];
                                ?>
                                <tr>
                                    <td>
                                        <a href="<?= BASE_URL ?>/training_plan_edit.php?id=<?= $planId ?>" class="fw-bold text-decoration-none">
                                            <?= h($plan['name']) ?>
                                        </a>
                                        <?php if ((int)$plan['version'] > 1): ?>
                                            <span class="badge bg-info text-dark ms-1">v<?= (int)$plan['version'] ?></span>
                                        <?php endif; ?>
                                        <div class="small text-muted">
                                            <?= (int)$plan['week_count'] ?> týdnů
                                            <?php if ($goalNames): ?>
                                                · <?= h(implode(', ', array_slice($goalNames, 0, 2))) ?><?= count($goalNames) > 2 ? '…' : '' ?>
                                            <?php endif; ?>
                                        </div>
                                        <div class="small text-muted">
                                            Vytvořeno <?= h(date('j. n. Y', strtotime($plan['created_at']))) ?>
                                            · upraveno <?= h(date('j. n. Y H:i', strtotime($plan['updated_at']))) ?>
                                        </div>
                                    </td>
                                    <td>
                                        <?php if (trim((string)$plan['athlete_display_name']) !== ''): ?>
                                            <i class="fas fa-user me-1 text-muted"></i><?= h($plan['athlete_display_name']) ?>
                                        <?php else: ?>
                                            <span class="badge bg-light text-muted border">Bez sportovce</span>
                                        <?php endif; ?>
                                    </td>
                                    <td>
                                        <span class="badge <?= h(trainingPlanStatusBadgeClass((string)$plan['status'])) ?>">
                                            <?= h(trainingPlanStatusLabel((string)$plan['status'])) ?>
                                        </span>
                                    </td>
                                    <td class="small">
                                        <?php if ($plan['valid_from'] || $plan['valid_to']): ?>
                                            <?= $plan['valid_from'] ? h(date('j. n. Y', strtotime($plan['valid_from']))) : '…' ?>
                                            –
                                            <?= $plan['valid_to'] ? h(date('j. n. Y', strtotime($plan['valid_to']))) : '…' ?>
                                        <?php else: ?>
                                            <span class="text-muted">Neurčeno</span>
                                        <?php endif; ?>
                                    </td>
                                    <td class="text-end text-nowrap">
                                        <a href="<?= BASE_URL ?>/training_plan_edit.php?id=<?= $planId ?>"
                                           class="btn btn-sm btn-outline-primary" title="Otevřít a upravit">
                                            <i class="fas fa-edit"></i>
                                        </a>
                                        <a href="<?= BASE_URL ?>/training_plan_print.php?id=<?= $planId ?>" target="_blank"
                                           class="btn btn-sm btn-outline-secondary" title="Náhled tisku / PDF">
                                            <i class="fas fa-print"></i>
                                        </a>
                                        <a href="<?= BASE_URL ?>/training_plan_print.php?id=<?= $planId ?>&amp;format=pdf"
                                           class="btn btn-sm btn-outline-danger" title="Stáhnout PDF">
                                            <i class="fas fa-file-pdf"></i>
                                        </a>
                                        <div class="btn-group">
                                            <button type="button" class="btn btn-sm btn-outline-secondary dropdown-toggle"
                                                    data-bs-toggle="dropdown" aria-expanded="false" title="Další akce">
                                                <i class="fas fa-ellipsis-v"></i>
                                            </button>
                                            <ul class="dropdown-menu dropdown-menu-end">
                                                <li>
                                                    <form method="post">
                                                        <?= csrfField() ?>
                                                        <input type="hidden" name="action" value="copy">
                                                        <input type="hidden" name="plan_id" value="<?= $planId ?>">
                                                        <button type="submit" class="dropdown-item"><i class="fas fa-copy me-2"></i>Zkopírovat</button>
                                                    </form>
                                                </li>
                                                <li>
                                                    <form method="post">
                                                        <?= csrfField() ?>
                                                        <input type="hidden" name="action" value="make_template">
                                                        <input type="hidden" name="plan_id" value="<?= $planId ?>">
                                                        <button type="submit" class="dropdown-item"><i class="fas fa-layer-group me-2"></i>Uložit jako šablonu</button>
                                                    </form>
                                                </li>
                                                <li>
                                                    <form method="post">
                                                        <?= csrfField() ?>
                                                        <?php if ((string)$plan['status'] === 'archived'): ?>
                                                            <input type="hidden" name="action" value="unarchive">
                                                            <input type="hidden" name="plan_id" value="<?= $planId ?>">
                                                            <button type="submit" class="dropdown-item"><i class="fas fa-box-open me-2"></i>Obnovit z archivu</button>
                                                        <?php else: ?>
                                                            <input type="hidden" name="action" value="archive">
                                                            <input type="hidden" name="plan_id" value="<?= $planId ?>">
                                                            <button type="submit" class="dropdown-item"><i class="fas fa-box-archive me-2"></i>Archivovat</button>
                                                        <?php endif; ?>
                                                    </form>
                                                </li>
                                                <li><hr class="dropdown-divider"></li>
                                                <li>
                                                    <form method="post"
                                                          onsubmit="return confirm('Opravdu trvale smazat tréninkový plán „<?= h(addslashes($plan['name'])) ?>“ včetně všech týdnů a cviků?');">
                                                        <?= csrfField() ?>
                                                        <input type="hidden" name="action" value="delete">
                                                        <input type="hidden" name="plan_id" value="<?= $planId ?>">
                                                        <button type="submit" class="dropdown-item text-danger"><i class="fas fa-trash me-2"></i>Smazat</button>
                                                    </form>
                                                </li>
                                            </ul>
                                        </div>
                                    </td>
                                </tr>
                            <?php endforeach; ?>
                        </tbody>
                    </table>
                </div>
            <?php endif; ?>
        </div>

        <div class="card border-0 shadow-sm <?= $activeTab === 'templates' ? '' : 'd-none' ?>">
            <div class="card-header bg-dark text-white d-flex justify-content-between align-items-center">
                <span class="fw-bold"><i class="fas fa-layer-group me-2 text-warning"></i>Šablony plánů</span>
                <span class="badge bg-warning text-dark"><?= count($templates) ?></span>
            </div>
            <?php if (empty($templates)): ?>
                <div class="card-body text-muted small">
                    Zatím nemáte žádné šablony. U libovolného plánu zvolte <em>Uložit jako šablonu</em> a poté ji použijte pro dalšího sportovce.
                </div>
            <?php else: ?>
                <div class="table-responsive">
                    <table class="table table-hover align-middle mb-0">
                        <thead class="table-light">
                            <tr>
                                <th>Šablona</th>
                                <th>Rozsah</th>
                                <th class="text-end">Akce</th>
                            </tr>
                        </thead>
                        <tbody>
                            <?php foreach ($templates as $template): ?>
                                <?php $templateId = (int)$template['id']; ?>
                                <tr>
                                    <td>
                                        <span class="fw-bold"><?= h($template['name']) ?></span>
                                        <div class="small text-muted">Upraveno <?= h(date('j. n. Y H:i', strtotime($template['updated_at']))) ?></div>
                                    </td>
                                    <td class="small text-muted"><?= (int)$template['week_count'] ?> týdnů</td>
                                    <td class="text-end text-nowrap">
                                        <form method="post" class="d-inline-flex gap-1 align-items-center flex-wrap justify-content-end">
                                            <?= csrfField() ?>
                                            <input type="hidden" name="action" value="use_template">
                                            <input type="hidden" name="template_id" value="<?= $templateId ?>">
                                            <select name="athlete_id" class="form-select form-select-sm d-inline-block" style="width:auto;max-width:180px">
                                                <option value="0">Bez sportovce</option>
                                                <?php foreach ($athletes as $athlete): ?>
                                                    <option value="<?= (int)$athlete['id'] ?>"><?= h(trim($athlete['last_name'] . ' ' . $athlete['first_name'])) ?></option>
                                                <?php endforeach; ?>
                                            </select>
                                            <button type="submit" class="btn btn-sm btn-outline-warning fw-bold" title="Vytvořit kopii šablony a před odesláním ji upravit">
                                                <i class="fas fa-edit me-1"></i>Použít a upravit
                                            </button>
                                        </form>
                                        <form method="post" class="d-inline-flex gap-1 align-items-center flex-wrap justify-content-end mt-1"
                                              onsubmit="return confirm('Odeslat tuto šablonu bez úprav přímo do profilu vybraného sportovce?');">
                                            <?= csrfField() ?>
                                            <input type="hidden" name="action" value="send_template">
                                            <input type="hidden" name="template_id" value="<?= $templateId ?>">
                                            <select name="athlete_id" class="form-select form-select-sm d-inline-block" style="width:auto;max-width:180px" required>
                                                <option value="">Vyberte sportovce</option>
                                                <?php foreach ($athletes as $athlete): ?>
                                                    <option value="<?= (int)$athlete['id'] ?>"><?= h(trim($athlete['last_name'] . ' ' . $athlete['first_name'])) ?></option>
                                                <?php endforeach; ?>
                                            </select>
                                            <button type="submit" class="btn btn-sm btn-warning fw-bold">
                                                <i class="fas fa-paper-plane me-1"></i>Odeslat rovnou
                                            </button>
                                        </form>
                                        <a href="<?= BASE_URL ?>/training_plan_edit.php?id=<?= $templateId ?>"
                                           class="btn btn-sm btn-outline-primary" title="Upravit šablonu">
                                            <i class="fas fa-edit"></i>
                                        </a>
                                        <form method="post" class="d-inline"
                                              onsubmit="return confirm('Opravdu smazat šablonu „<?= h(addslashes($template['name'])) ?>“?');">
                                            <?= csrfField() ?>
                                            <input type="hidden" name="action" value="delete">
                                            <input type="hidden" name="plan_id" value="<?= $templateId ?>">
                                            <button type="submit" class="btn btn-sm btn-outline-danger" title="Smazat šablonu">
                                                <i class="fas fa-trash"></i>
                                            </button>
                                        </form>
                                    </td>
                                </tr>
                            <?php endforeach; ?>
                        </tbody>
                    </table>
                </div>
            <?php endif; ?>
        </div>
    </div>

    <div class="col-12 d-none">
        <div class="card border-0 shadow-sm">
            <div class="card-header bg-dark text-white d-flex justify-content-between align-items-center">
                <span class="fw-bold"><i class="fas fa-users me-2 text-warning"></i>Moji sportovci</span>
                <span class="badge bg-warning text-dark"><?= count($athletes) ?></span>
            </div>
            <?php if (empty($athletes)): ?>
                <div class="card-body text-muted small">Zatím nemáte žádné sportovce.</div>
            <?php else: ?>
                <ul class="list-group list-group-flush">
                    <?php foreach ($athletes as $athlete): ?>
                        <li class="list-group-item d-flex justify-content-between align-items-center gap-2">
                            <div>
                                <div class="fw-bold"><?= h(trim($athlete['last_name'] . ' ' . $athlete['first_name'])) ?></div>
                                <div class="small text-muted">
                                    <?php if ($athlete['current_weight'] !== null): ?>
                                        <i class="fas fa-weight-scale me-1"></i><?= h(rtrim(rtrim(number_format((float)$athlete['current_weight'], 1, ',', ' '), '0'), ',')) ?> kg ·
                                    <?php endif; ?>
                                    <?= (int)$athlete['plan_count'] ?> plánů
                                </div>
                            </div>
                            <button type="button" class="btn btn-sm btn-outline-warning text-dark fw-bold js-create-for-athlete"
                                    data-athlete-id="<?= (int)$athlete['id'] ?>"
                                    data-athlete-name="<?= h(trim($athlete['first_name'] . ' ' . $athlete['last_name'])) ?>"
                                    title="Vytvořit plán pro tohoto sportovce">
                                <i class="fas fa-plus"></i>
                            </button>
                        </li>
                    <?php endforeach; ?>
                </ul>
            <?php endif; ?>
        </div>
    </div>
</div>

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
                    <div class="mb-3">
                        <label class="form-label fw-bold d-block">Pro koho je plán určen?</label>
                        <div class="form-check">
                            <input class="form-check-input" type="radio" name="mode" id="modeLibrary" value="library" checked>
                            <label class="form-check-label" for="modeLibrary">
                                <i class="fas fa-book me-1 text-muted"></i>Samostatný plán (knihovna – sportovce přiřadím později)
                            </label>
                        </div>
                        <div class="form-check">
                            <input class="form-check-input" type="radio" name="mode" id="modeAthlete" value="athlete">
                            <label class="form-check-label" for="modeAthlete">
                                <i class="fas fa-user me-1 text-muted"></i>Plán pro konkrétního sportovce
                            </label>
                        </div>
                    </div>
                    <div class="mb-3 d-none" id="athleteSelectWrap">
                        <label for="planAthlete" class="form-label fw-bold">Sportovec</label>
                        <select class="form-select" id="planAthlete" name="athlete_id">
                            <option value="0">– Vyberte sportovce –</option>
                            <?php foreach ($athletes as $athlete): ?>
                                <option value="<?= (int)$athlete['id'] ?>"><?= h(trim($athlete['last_name'] . ' ' . $athlete['first_name'])) ?></option>
                            <?php endforeach; ?>
                        </select>
                    </div>
                    <div class="row g-2 mb-0">
                        <div class="col-6">
                            <label for="planValidFrom" class="form-label fw-bold">Platnost od</label>
                            <input type="date" class="form-control" id="planValidFrom" name="valid_from">
                        </div>
                        <div class="col-6">
                            <label for="planValidTo" class="form-label fw-bold">Platnost do</label>
                            <input type="date" class="form-control" id="planValidTo" name="valid_to">
                        </div>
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

<script>
(function () {
    'use strict';
    var modeLibrary = document.getElementById('modeLibrary');
    var modeAthlete = document.getElementById('modeAthlete');
    var wrap = document.getElementById('athleteSelectWrap');
    var select = document.getElementById('planAthlete');

    function syncAthleteSelect() {
        var forAthlete = modeAthlete.checked;
        wrap.classList.toggle('d-none', !forAthlete);
        select.required = forAthlete;
        if (!forAthlete) { select.value = '0'; }
    }
    modeLibrary.addEventListener('change', syncAthleteSelect);
    modeAthlete.addEventListener('change', syncAthleteSelect);

    document.querySelectorAll('.js-create-for-athlete').forEach(function (button) {
        button.addEventListener('click', function () {
            modeAthlete.checked = true;
            syncAthleteSelect();
            select.value = button.dataset.athleteId;
            var nameInput = document.getElementById('planName');
            if (!nameInput.value) {
                nameInput.value = 'Tréninkový plán – ' + button.dataset.athleteName;
            }
            bootstrap.Modal.getOrCreateInstance(document.getElementById('addPlanModal')).show();
        });
    });
})();
</script>

<?php renderFooter(); ?>
