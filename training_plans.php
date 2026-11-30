<?php
require_once __DIR__ . '/includes/auth.php';
require_once __DIR__ . '/includes/functions.php';
require_once __DIR__ . '/includes/training_plan_access.php';
require_once __DIR__ . '/includes/training_plan_schema.php';
require_once __DIR__ . '/includes/push_notifications.php';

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
    } elseif ($action === 'save_plan_name') {
        $name = trim((string)($_POST['name'] ?? ''));
        if ($name === '') {
            flash('danger', 'Zadejte název, který chcete uložit.');
        } elseif (mb_strlen($name) > 190) {
            flash('danger', 'Název může mít nejvýše 190 znaků.');
        } else {
            try {
                $existingNameStmt = $pdo->prepare(
                    'SELECT id FROM training_plan_names WHERE coach_id = ? AND name = ? LIMIT 1'
                );
                $existingNameStmt->execute([$coachId, $name]);
                if ($existingNameStmt->fetchColumn()) {
                    flash('warning', 'Tento název už máte uložený.');
                } else {
                    $pdo->prepare(
                        'INSERT INTO training_plan_names (coach_id, name) VALUES (?, ?)
                         ON DUPLICATE KEY UPDATE name = VALUES(name)'
                    )
                        ->execute([$coachId, $name]);
                    flash('success', 'Název plánu byl uložen.');
                }
            } catch (Throwable $e) {
                error_log('Training plan name save failed: ' . $e->getMessage());
                flash('danger', 'Název plánu se nepodařilo uložit.');
            }
        }
        redirect(BASE_URL . '/training_plans.php?tab=settings');
    } elseif ($action === 'delete_plan_name') {
        $nameId = intParam($_POST, 'name_id');
        try {
            $deleteNameStmt = $pdo->prepare('DELETE FROM training_plan_names WHERE id = ? AND coach_id = ?');
            $deleteNameStmt->execute([$nameId, $coachId]);
            if ($deleteNameStmt->rowCount() > 0) {
                flash('success', 'Uložený název byl smazán.');
            } else {
                flash('warning', 'Uložený název nebyl nalezen.');
            }
        } catch (Throwable $e) {
            error_log('Training plan name deletion failed: ' . $e->getMessage());
            flash('danger', 'Uložený název se nepodařilo smazat.');
        }
        redirect(BASE_URL . '/training_plans.php?tab=settings');
    } elseif ($action === 'create') {
        $name      = trim((string)($_POST['name'] ?? ''));
        $mode      = (string)($_POST['mode'] ?? 'library');
        $athleteId = intParam($_POST, 'athlete_id');
        $externalFirstName = trim((string)($_POST['external_first_name'] ?? ''));
        $externalLastName  = trim((string)($_POST['external_last_name'] ?? ''));
        $externalEmail     = trim((string)($_POST['external_email'] ?? ''));
        $externalPhone     = trim((string)($_POST['external_phone'] ?? ''));
        $validFrom = trim((string)($_POST['valid_from'] ?? ''));
        $validTo   = trim((string)($_POST['valid_to'] ?? ''));

        if ($name === '') {
            $error = 'Zadejte název tréninkového plánu.';
        } elseif (mb_strlen($name) > 190) {
            $error = 'Název tréninkového plánu je příliš dlouhý (max. 190 znaků).';
        } elseif (!in_array($mode, ['library', 'athlete', 'external'], true)) {
            $error = 'Vyberte, zda má být plán samostatný, pro sportovce nebo externího příjemce.';
        } elseif ($mode === 'athlete' && $athleteId <= 0) {
            $error = 'Vyberte sportovce, pro kterého se má plán vytvořit.';
        } elseif (
            $mode === 'external'
            && ($externalFirstName === '' || !filter_var($externalEmail, FILTER_VALIDATE_EMAIL))
        ) {
            $error = 'U externího sportovce zadejte jméno a platný e-mail.';
        } elseif (
            $mode === 'external'
            && (
                mb_strlen($externalFirstName) > 100
                || mb_strlen($externalLastName) > 100
                || mb_strlen($externalEmail) > 190
                || mb_strlen($externalPhone) > 50
            )
        ) {
            $error = 'Kontaktní údaje externího sportovce překračují povolenou délku.';
        } else {
            $athleteRow = null;
            if ($mode === 'athlete' && $athleteId > 0) {
                $athleteStmt = $pdo->prepare('SELECT id FROM athletes WHERE id = ? AND coach_id = ? LIMIT 1');
                $athleteStmt->execute([$athleteId, $coachId]);
                $athleteRow = $athleteStmt->fetch();
                if (!$athleteRow) {
                    $error = 'Vybraný sportovec nebyl nalezen.';
                }
            } elseif ($mode !== 'athlete') {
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
                    if (!empty($_POST['save_name'])) {
                        $pdo->prepare(
                            'INSERT INTO training_plan_names (coach_id, name) VALUES (?, ?)
                             ON DUPLICATE KEY UPDATE name = VALUES(name)'
                        )->execute([$coachId, $name]);
                    }
                    $pdo->prepare(
                        'INSERT INTO training_plans (
                            coach_id, athlete_id, name, status, valid_from, valid_to,
                            athlete_first_name, athlete_last_name, athlete_email, athlete_phone
                         ) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?)'
                    )->execute([
                        $coachId,
                        $athleteId > 0 ? $athleteId : null,
                        $name,
                        'draft',
                        $validFromSql,
                        $validToSql,
                        $mode === 'external' ? $externalFirstName : null,
                        $mode === 'external' ? ($externalLastName !== '' ? $externalLastName : null) : null,
                        $mode === 'external' ? $externalEmail : null,
                        $mode === 'external' && $externalPhone !== '' ? $externalPhone : null,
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
        $completionPercent = 0;
        if ($plan) {
            $weekProgressStmt = $pdo->prepare(
                'SELECT COUNT(*) AS week_count, COALESCE(SUM(is_complete), 0) AS completed_week_count
                 FROM training_plan_weeks
                 WHERE plan_id = ?'
            );
            $weekProgressStmt->execute([$planId]);
            $weekProgress = $weekProgressStmt->fetch(PDO::FETCH_ASSOC) ?: [];
            $completionPercent = trainingPlanCompletionProgress(
                $plan['completion_json'] === null ? null : (string)$plan['completion_json'],
                (int)($weekProgress['completed_week_count'] ?? 0),
                (int)($weekProgress['week_count'] ?? 0)
            );
        }

        if (
            !$plan
            || (int)$plan['is_template'] === 1
            || $athleteId <= 0
            || !in_array((string)$plan['status'], ['draft', 'active', 'completed'], true)
        ) {
            flash('danger', 'Plán musí být přiřazený sportovci a nesmí být šablonou.');
        } elseif (!empty($plan['sent_at'])) {
            flash('warning', 'Tento plán už byl sportovci odeslán.');
        } elseif ($completionPercent < 100) {
            flash('warning', 'Plán lze odeslat až po dokončení všech sekcí a týdnů na 100 %.');
        } else {
            try {
                $pdo->beginTransaction();
                $sendStmt = $pdo->prepare(
                    "UPDATE training_plans
                     SET status = 'active', sent_at = CURRENT_TIMESTAMP
                     WHERE id = ? AND coach_id = ? AND athlete_id = ? AND is_template = 0
                       AND status IN ('draft', 'active', 'completed') AND sent_at IS NULL"
                );
                $sendStmt->execute([$planId, $coachId, $athleteId]);
                if ($sendStmt->rowCount() > 0) {
                    trainingPlanNotifyAthlete($pdo, $planId, $athleteId, $coachId);
                    $pdo->commit();
                    pushNotifyTrainingPlanSent($pdo, $planId, $athleteId, $coachId);
                    flash('success', 'Tréninkový plán byl odeslán do profilu sportovce včetně zprávy s důležitými informacemi.');
                } else {
                    $pdo->rollBack();
                    flash('warning', 'Plán se nepodařilo odeslat. Zkontrolujte dokončení a přiřazení sportovce.');
                }
            } catch (Throwable $e) {
                if ($pdo->inTransaction()) {
                    $pdo->rollBack();
                }
                error_log('Training plan athlete notification failed: ' . $e->getMessage());
                flash('danger', 'Plán ani zprávu sportovci se nepodařilo odeslat.');
            }
        }

        $returnTab = in_array((string)($_POST['return_to'] ?? ''), ['plans', 'registered'], true) ? (string)$_POST['return_to'] : 'athletes';
        redirect(BASE_URL . '/training_plans.php?tab=' . $returnTab);
    } elseif (in_array($action, ['delete', 'copy', 'archive', 'unarchive', 'make_template'], true)) {
        $planId = intParam($_POST, 'plan_id');
        $plan   = tpOwnedPlan($pdo, $coachId, $planId);
        if (!$plan) {
            flash('danger', 'Tréninkový plán nebyl nalezen.');
            $returnTab = in_array((string)($_GET['tab'] ?? ''), ['plans', 'external', 'registered'], true) ? (string)$_GET['tab'] : 'athletes';
            redirect(BASE_URL . '/training_plans.php?tab=' . $returnTab);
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
        $returnTab = in_array((string)($_GET['tab'] ?? ''), ['plans', 'external', 'registered'], true) ? (string)$_GET['tab'] : 'athletes';
        redirect(BASE_URL . '/training_plans.php?tab=' . $returnTab);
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
            trainingPlanNotifyAthlete($pdo, $newId, $athleteId, $coachId);
            $pdo->commit();
            pushNotifyTrainingPlanSent($pdo, $newId, $athleteId, $coachId);
            flash('success', 'Šablona byla odeslána sportovci včetně zprávy s důležitými informacemi.');
            redirect(BASE_URL . '/training_plans.php?tab=athletes');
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
$activeTab = trim((string)($_GET['tab'] ?? 'athletes'));
if ($activeTab === 'library') {
    $activeTab = 'plans';
}
if (!in_array($activeTab, ['athletes', 'plans', 'external', 'registered', 'templates', 'settings'], true)) {
    $activeTab = 'athletes';
}
if ($filterStatus !== 'ready' && !array_key_exists($filterStatus, TRAINING_PLAN_STATUSES)) {
    $filterStatus = '';
}
if (!in_array($filterValidity, ['current', 'future', 'past'], true)) {
    $filterValidity = '';
}

$where  = ['p.coach_id = ?', 'p.is_template = 0'];
$params = [$coachId];

if ($filterQ !== '') {
    $where[]  = '(p.name LIKE ? OR CONCAT(COALESCE(p.athlete_first_name, a.first_name, \'\'), \' \', COALESCE(p.athlete_last_name, a.last_name, \'\')) LIKE ? OR COALESCE(p.athlete_email, \'\') LIKE ?)';
    $like     = '%' . $filterQ . '%';
    $params[] = $like;
    $params[] = $like;
    $params[] = $like;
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
            COALESCE(NULLIF(TRIM(p.athlete_email), \'\'), NULLIF(TRIM(a.email), \'\')) AS recipient_email,
            (SELECT COUNT(*) FROM training_plan_weeks w WHERE w.plan_id = p.id) AS week_count,
            (SELECT COALESCE(SUM(w.is_complete), 0) FROM training_plan_weeks w WHERE w.plan_id = p.id) AS completed_week_count
     FROM training_plans p
     LEFT JOIN athletes a ON a.id = p.athlete_id
     WHERE ' . implode(' AND ', $where) . '
     ORDER BY p.updated_at DESC, p.id DESC'
);
$plansStmt->execute($params);
$plans = $plansStmt->fetchAll();
foreach ($plans as &$plan) {
    $plan['completion_percent'] = trainingPlanCompletionProgress(
        $plan['completion_json'] === null ? null : (string)$plan['completion_json'],
        (int)$plan['completed_week_count'],
        (int)$plan['week_count']
    );
    $plan['list_status'] = trainingPlanListStatus($plan, $plan['completion_percent']);
}
unset($plan);
$plans = array_values(array_filter($plans, static function (array $plan) use ($activeTab, $filterStatus): bool {
    if ($filterStatus !== '' && $plan['list_status'] !== $filterStatus) {
        return false;
    }
    if (in_array($activeTab, ['external', 'registered'], true)) {
        return trainingPlanListCategory($plan) === $activeTab;
    }
    return true;
}));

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
    'SELECT id, first_name, last_name
     FROM athletes
     WHERE coach_id = ?
     ORDER BY last_name ASC, first_name ASC'
);
$athletesStmt->execute([$coachId]);
$athletes = $athletesStmt->fetchAll();
$planNameOptions = trainingPlanSavedNames($pdo, $coachId);

$dashboardPlanGroups = ['active_sent' => [], 'preparation' => [], 'future' => []];
$dashboardPlansStmt = $pdo->prepare(
    "SELECT p.id, p.name, p.status, p.valid_from, p.valid_to, p.sent_at, p.completion_json,
            p.athlete_id,
            COALESCE(NULLIF(TRIM(p.athlete_email), ''), NULLIF(TRIM(a.email), '')) AS athlete_email,
            COALESCE(
                NULLIF(TRIM(CONCAT(COALESCE(p.athlete_first_name, ''), ' ', COALESCE(p.athlete_last_name, ''))), ''),
                NULLIF(TRIM(CONCAT(COALESCE(a.first_name, ''), ' ', COALESCE(a.last_name, ''))), ''),
                NULLIF(TRIM(p.athlete_email), ''),
                'Bez sportovce'
            ) AS athlete_display_name,
            (SELECT COUNT(*) FROM training_plan_weeks w WHERE w.plan_id = p.id) AS week_count,
            (SELECT COALESCE(SUM(w.is_complete), 0) FROM training_plan_weeks w WHERE w.plan_id = p.id) AS completed_week_count
     FROM training_plans p
     LEFT JOIN athletes a ON a.id = p.athlete_id
     WHERE p.coach_id = ? AND p.is_template = 0
       AND p.athlete_id IS NOT NULL
       AND p.status IN ('draft', 'active')
     ORDER BY p.valid_from ASC, p.updated_at DESC, p.id DESC"
);
$dashboardPlansStmt->execute([$coachId]);
foreach ($dashboardPlansStmt->fetchAll() as $dashboardPlan) {
    $group = trainingPlanDashboardGroup($dashboardPlan);
    if ($group === null) {
        continue;
    }

    $dashboardPlan['completion_percent'] = trainingPlanCompletionProgress(
        $dashboardPlan['completion_json'] === null ? null : (string)$dashboardPlan['completion_json'],
        (int)$dashboardPlan['completed_week_count'],
        (int)$dashboardPlan['week_count']
    );
    $dashboardPlanGroups[$group][] = $dashboardPlan;
}

require_once __DIR__ . '/includes/header.php';
renderHeader('Tréninkové plány', false, true);
?>

<style>
    .training-plan-table-wrap { overflow: visible; }
    .training-plan-table td { overflow-wrap: anywhere; }
    @media (max-width: 991.98px) {
        .training-plan-table thead { display: none; }
        .training-plan-table,
        .training-plan-table tbody,
        .training-plan-table tr,
        .training-plan-table td { display: block; width: 100%; }
        .training-plan-table tr {
            width: auto;
            border: 1px solid #e2e8f0;
            border-radius: 10px;
            margin: .7rem;
            padding: .45rem .65rem;
        }
        .training-plan-table td {
            border: 0;
            border-bottom: 1px dashed #e2e8f0;
            padding: .42rem 0;
            text-align: left !important;
            white-space: normal;
        }
        .training-plan-table td:last-child { border-bottom: 0; }
        .training-plan-table td::before {
            content: attr(data-label);
            display: block;
            color: #64748b;
            font-size: .68rem;
            font-weight: 700;
            text-transform: uppercase;
        }
    }
</style>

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
            <i class="fas fa-clipboard-check me-1"></i>Aktivní plány
        </a>
    </li>
    <li class="nav-item">
        <a class="nav-link <?= $activeTab === 'plans' ? 'active fw-bold' : '' ?>" href="<?= BASE_URL ?>/training_plans.php?tab=plans">
            <i class="fas fa-clipboard-list me-1"></i>Všechny plány
        </a>
    </li>
    <li class="nav-item">
        <a class="nav-link <?= $activeTab === 'external' ? 'active fw-bold' : '' ?>" href="<?= BASE_URL ?>/training_plans.php?tab=external">
            <i class="fas fa-envelope me-1"></i>Plány mimo TrainerApp
        </a>
    </li>
    <li class="nav-item">
        <a class="nav-link <?= $activeTab === 'registered' ? 'active fw-bold' : '' ?>" href="<?= BASE_URL ?>/training_plans.php?tab=registered">
            <i class="fas fa-users me-1"></i>Plány v TrainerApp
        </a>
    </li>
    <li class="nav-item">
        <a class="nav-link <?= $activeTab === 'templates' ? 'active fw-bold' : '' ?>" href="<?= BASE_URL ?>/training_plans.php?tab=templates">
            <i class="fas fa-layer-group me-1"></i>Šablony
            <span class="badge rounded-pill bg-warning text-dark ms-1"><?= count($templates) ?></span>
        </a>
    </li>
    <li class="nav-item">
        <a class="nav-link <?= $activeTab === 'settings' ? 'active fw-bold' : '' ?>" href="<?= BASE_URL ?>/training_plans.php?tab=settings">
            <i class="fas fa-gear me-1"></i>Nastavení
        </a>
    </li>
</ul>

<?php if ($activeTab === 'athletes'): ?>
    <?php
    $planColumns = [
        'active_sent' => ['Aktivní odeslané plány', 'fa-paper-plane', 'bg-success'],
        'preparation' => ['Plány v přípravě', 'fa-pen-to-square', 'bg-warning text-dark'],
        'future' => ['Budoucí plány', 'fa-calendar-days', 'bg-info text-dark'],
    ];
    ?>
    <div class="row g-3 align-items-start">
        <?php foreach ($planColumns as $group => [$columnTitle, $columnIcon, $columnBadge]): ?>
            <div class="col-12 col-lg-4">
                <section class="card border-0 shadow-sm">
                    <div class="card-header bg-dark text-white d-flex justify-content-between align-items-center gap-2">
                        <span class="fw-bold"><i class="fas <?= h($columnIcon) ?> me-2 text-warning"></i><?= h($columnTitle) ?></span>
                        <span class="badge <?= h($columnBadge) ?>"><?= count($dashboardPlanGroups[$group]) ?></span>
                    </div>
                    <div class="card-body d-flex flex-column gap-3">
                        <?php if (!$dashboardPlanGroups[$group]): ?>
                            <p class="small text-muted mb-0">V této kategorii zatím žádné plány.</p>
                        <?php else: ?>
                            <?php foreach ($dashboardPlanGroups[$group] as $dashboardPlan): ?>
                                <?php
                                $planId = (int)$dashboardPlan['id'];
                                $validFrom = $dashboardPlan['valid_from'] ?? null;
                                $validTo = $dashboardPlan['valid_to'] ?? null;
                                $canEmailPlan = (int)$dashboardPlan['completion_percent'] >= 100
                                    && filter_var(trim((string)($dashboardPlan['athlete_email'] ?? '')), FILTER_VALIDATE_EMAIL) !== false;
                                ?>
                                <article class="card border">
                                    <div class="card-body">
                                        <div class="d-flex justify-content-between align-items-start gap-2">
                                            <h3 class="h6 fw-bold mb-1">
                                                <a class="text-decoration-none" href="<?= BASE_URL ?>/training_plan_edit.php?id=<?= $planId ?>"><?= h($dashboardPlan['name']) ?></a>
                                            </h3>
                                            <?php if ($group === 'preparation'): ?>
                                                <span class="badge bg-warning text-dark"><?= (int)$dashboardPlan['completion_percent'] >= 100 ? 'Připraveno k odeslání' : (int)$dashboardPlan['completion_percent'] . ' %' ?></span>
                                            <?php elseif ($group === 'future'): ?>
                                                <span class="badge <?= !empty($dashboardPlan['sent_at']) ? 'bg-success' : 'bg-secondary' ?>">
                                                    <?= !empty($dashboardPlan['sent_at']) ? 'Odesláno' : 'Neodesláno' ?>
                                                </span>
                                            <?php endif; ?>
                                        </div>
                                        <div class="small text-muted mb-2">
                                            <i class="fas fa-user me-1"></i><?= h($dashboardPlan['athlete_display_name']) ?>
                                        </div>
                                        <div class="small text-muted mb-2">
                                            <?php if ($validFrom || $validTo): ?>
                                                <?= $validFrom ? h(date('j. n. Y', strtotime($validFrom))) : '…' ?>
                                                – <?= $validTo ? h(date('j. n. Y', strtotime($validTo))) : '…' ?>
                                            <?php else: ?>
                                                Bez určené platnosti
                                            <?php endif; ?>
                                            · <?= (int)$dashboardPlan['week_count'] ?> týdnů
                                        </div>
                                        <?php if ($group === 'preparation'): ?>
                                            <div class="progress mb-2" role="progressbar"
                                                 aria-label="Dokončení plánu"
                                                 aria-valuenow="<?= (int)$dashboardPlan['completion_percent'] ?>"
                                                 aria-valuemin="0" aria-valuemax="100">
                                                <div class="progress-bar bg-warning" style="width: <?= (int)$dashboardPlan['completion_percent'] ?>%">
                                                    <?= (int)$dashboardPlan['completion_percent'] ?>%
                                                </div>
                                            </div>
                                        <?php endif; ?>
                                        <div class="d-flex flex-wrap gap-2 mt-3">
                                            <a href="<?= BASE_URL ?>/training_plan_edit.php?id=<?= $planId ?>" class="btn btn-sm btn-outline-primary">
                                                <i class="fas fa-edit me-1"></i><?= $group === 'preparation' ? 'Pokračovat' : 'Upravit' ?>
                                            </a>
                                            <?php if ($group === 'preparation'): ?>
                                                <form method="post" onsubmit="return confirm('Odeslat hotový plán do profilu sportovce?');">
                                                    <?= csrfField() ?>
                                                    <input type="hidden" name="action" value="send_to_athlete">
                                                    <input type="hidden" name="plan_id" value="<?= $planId ?>">
                                                    <button type="submit" class="btn btn-sm btn-warning fw-bold"<?= (int)$dashboardPlan['completion_percent'] < 100 ? ' disabled' : '' ?>>
                                                        <i class="fas fa-paper-plane me-1"></i>Odeslat do profilu
                                                    </button>
                                                </form>
                                            <?php endif; ?>
                                            <form method="post" action="<?= BASE_URL ?>/training_plan_print.php"
                                                  onsubmit="return confirm('Odeslat sportovci PDF s tréninkovým plánem e-mailem?');">
                                                <?= csrfField() ?>
                                                <input type="hidden" name="action" value="email_pdf">
                                                <input type="hidden" name="plan_id" value="<?= $planId ?>">
                                                <input type="hidden" name="return_to" value="dashboard">
                                                <button type="submit" class="btn btn-sm btn-outline-danger"<?= $canEmailPlan ? '' : ' disabled' ?>>
                                                    <i class="fas fa-envelope me-1"></i>Odeslat PDF e-mailem
                                                </button>
                                            </form>
                                        </div>
                                        <?php if ((int)$dashboardPlan['completion_percent'] < 100): ?>
                                            <div class="small text-muted mt-2">Odeslání je možné po dokončení plánu na 100 %.</div>
                                        <?php elseif (!$canEmailPlan): ?>
                                            <div class="small text-muted mt-2">Pro odeslání e-mailem doplňte platnou adresu v plánu nebo profilu sportovce.</div>
                                        <?php endif; ?>
                                    </div>
                                </article>
                            <?php endforeach; ?>
                        <?php endif; ?>
                    </div>
                </section>
            </div>
        <?php endforeach; ?>
    </div>
<?php endif; ?>

<?php if (in_array($activeTab, ['plans', 'external', 'registered'], true)): ?>
<div class="card border-0 shadow-sm mb-4">
    <div class="card-body py-3">
        <form method="get" class="row g-2 align-items-end">
            <input type="hidden" name="tab" value="<?= h($activeTab) ?>">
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
                    <option value="ready" <?= $filterStatus === 'ready' ? 'selected' : '' ?>>Připravený k odeslání</option>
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
                <a href="<?= BASE_URL ?>/training_plans.php?tab=<?= h($activeTab) ?>" class="btn btn-sm btn-outline-secondary" title="Zrušit filtry"><i class="fas fa-times"></i></a>
            </div>
        </form>
    </div>
</div>
<?php endif; ?>

<div class="row g-4 <?= $activeTab === 'athletes' ? 'd-none' : '' ?>">
    <div class="col-12">
        <div class="card border-0 shadow-sm mb-4 <?= in_array($activeTab, ['plans', 'external', 'registered'], true) ? '' : 'd-none' ?>">
            <div class="card-header bg-dark text-white d-flex justify-content-between align-items-center">
                <span class="fw-bold"><i class="fas fa-clipboard-list me-2 text-warning"></i><?= $activeTab === 'external' ? 'Plány mimo TrainerApp' : ($activeTab === 'registered' ? 'Plány v TrainerApp' : 'Všechny plány') ?></span>
                <span class="badge bg-warning text-dark"><?= count($plans) ?></span>
            </div>
            <?php if (empty($plans)): ?>
                <div class="card-body text-center py-5">
                    <div class="display-4 text-muted mb-3">📝</div>
                    <h5 class="text-muted">Žádné plány k zobrazení</h5>
                    <p class="text-muted mb-3"><?= $activeTab === 'external' ? 'Tyto plány jsou určeny příjemcům bez profilu a odesílají se e-mailem.' : ($activeTab === 'registered' ? 'Zde najdete plány přiřazené registrovaným sportovcům.' : 'Zde najdete všechny své plány včetně plánů bez sportovce.') ?></p>
                    <button class="btn btn-warning fw-bold" data-bs-toggle="modal" data-bs-target="#addPlanModal">
                        <i class="fas fa-plus me-1"></i>Vytvořit první plán
                    </button>
                </div>
            <?php else: ?>
                <div class="training-plan-table-wrap">
                    <table class="table table-hover align-middle mb-0 training-plan-table">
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
                                $planCategory = trainingPlanListCategory($plan);
                                $canSend = in_array((string)$plan['status'], ['draft', 'active', 'completed'], true);
                                $hasEmail = filter_var(trim((string)($plan['recipient_email'] ?? '')), FILTER_VALIDATE_EMAIL) !== false;
                                $isReady = (int)$plan['completion_percent'] >= 100;
                                $canEmailPlan = $canSend && $hasEmail && $isReady;
                                ?>
                                <tr>
                                    <td data-label="Plán">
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
                                    <td data-label="Sportovec">
                                        <?php if (trim((string)$plan['athlete_display_name']) !== ''): ?>
                                            <i class="fas fa-user me-1 text-muted"></i><?= h($plan['athlete_display_name']) ?>
                                        <?php else: ?>
                                            <span class="badge bg-light text-muted border">Bez sportovce</span>
                                        <?php endif; ?>
                                        <?php if ($planCategory === 'registered'): ?>
                                            <div><span class="badge bg-light text-dark border">Sportovec v TrainerApp</span></div>
                                        <?php elseif ($planCategory === 'external'): ?>
                                            <div><span class="badge bg-light text-dark border">Mimo TrainerApp</span></div>
                                        <?php endif; ?>
                                        <?php if ($planCategory === 'external' && trim((string)($plan['athlete_email'] ?? '')) !== ''): ?>
                                            <div class="small text-muted"><?= h($plan['athlete_email']) ?></div>
                                        <?php endif; ?>
                                    </td>
                                    <td data-label="Stav">
                                        <span class="badge <?= $plan['list_status'] === 'ready' ? 'bg-info text-dark' : h(trainingPlanStatusBadgeClass((string)$plan['list_status'])) ?>">
                                            <?= $plan['list_status'] === 'ready' ? 'Připravený k odeslání' : h(trainingPlanStatusLabel((string)$plan['list_status'])) ?>
                                        </span>
                                        <?php if (!empty($plan['sent_at'])): ?>
                                            <div class="small text-success mt-1">Odesláno</div>
                                        <?php endif; ?>
                                        <?php if (empty($plan['sent_at'])): ?>
                                            <div class="small text-muted mt-1">Dokončeno <?= (int)$plan['completion_percent'] ?> %</div>
                                        <?php endif; ?>
                                    </td>
                                    <td class="small" data-label="Platnost">
                                        <?php if ($plan['valid_from'] || $plan['valid_to']): ?>
                                            <?= $plan['valid_from'] ? h(date('j. n. Y', strtotime($plan['valid_from']))) : '…' ?>
                                            –
                                            <?= $plan['valid_to'] ? h(date('j. n. Y', strtotime($plan['valid_to']))) : '…' ?>
                                        <?php else: ?>
                                            <span class="text-muted">Neurčeno</span>
                                        <?php endif; ?>
                                    </td>
                                    <td class="text-end" data-label="Akce">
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
                                        <?php if ($planCategory === 'registered' && empty($plan['sent_at'])): ?>
                                            <form method="post" class="d-inline"
                                                  onsubmit="return confirm('Odeslat hotový plán do profilu sportovce?');">
                                                <?= csrfField() ?>
                                                <input type="hidden" name="action" value="send_to_athlete">
                                                <input type="hidden" name="plan_id" value="<?= $planId ?>">
                                                <input type="hidden" name="return_to" value="<?= h($activeTab) ?>">
                                                <button type="submit" class="btn btn-sm btn-warning"<?= $canSend && $isReady ? '' : ' disabled' ?>>
                                                    <i class="fas fa-paper-plane me-1"></i>Odeslat do profilu
                                                </button>
                                            </form>
                                        <?php endif; ?>
                                        <?php if (in_array($planCategory, ['registered', 'external'], true)): ?>
                                            <form method="post" action="<?= BASE_URL ?>/training_plan_print.php" class="d-inline"
                                                  onsubmit="return confirm('Odeslat PDF s tréninkovým plánem e-mailem?');">
                                                <?= csrfField() ?>
                                                <input type="hidden" name="action" value="email_pdf">
                                                <input type="hidden" name="plan_id" value="<?= $planId ?>">
                                                <input type="hidden" name="return_to" value="<?= h($activeTab) ?>">
                                                <button type="submit" class="btn btn-sm btn-outline-danger"<?= $canEmailPlan ? '' : ' disabled' ?>>
                                                    <i class="fas fa-envelope me-1"></i>Odeslat PDF e-mailem
                                                </button>
                                            </form>
                                        <?php endif; ?>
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
                                        <?php if (in_array($planCategory, ['registered', 'external'], true) && !$canEmailPlan): ?>
                                            <div class="small text-muted mt-1">
                                                <?php if (!$canSend): ?>
                                                    Pro odeslání nejprve obnovte plán z archivu.
                                                <?php elseif (!$isReady): ?>
                                                    Odeslání je možné po dokončení plánu na 100 %.
                                                <?php else: ?>
                                                    Pro odeslání e-mailem doplňte platnou adresu.
                                                <?php endif; ?>
                                            </div>
                                        <?php endif; ?>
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
                <div class="training-plan-table-wrap">
                    <table class="table table-hover align-middle mb-0 training-plan-table">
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
                                    <td data-label="Šablona">
                                        <span class="fw-bold"><?= h($template['name']) ?></span>
                                        <div class="small text-muted">Upraveno <?= h(date('j. n. Y H:i', strtotime($template['updated_at']))) ?></div>
                                    </td>
                                    <td class="small text-muted" data-label="Rozsah"><?= (int)$template['week_count'] ?> týdnů</td>
                                    <td class="text-end" data-label="Akce">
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

    <?php if ($activeTab === 'settings'): ?>
        <div class="row g-3">
            <div class="col-12 col-lg-8">
                <section class="card border-0 shadow-sm">
                    <div class="card-header bg-dark text-white">
                        <h3 class="h5 mb-0"><i class="fas fa-heading me-2 text-warning"></i>Názvy plánů</h3>
                    </div>
                    <div class="card-body">
                        <p class="text-muted">Uložte si vlastní názvy. Budou dostupné pouze vám při vytváření dalších plánů.</p>
                        <form method="post" action="<?= BASE_URL ?>/training_plans.php?tab=settings" class="row g-2 align-items-end mb-4">
                            <?= csrfField() ?>
                            <input type="hidden" name="action" value="save_plan_name">
                            <div class="col-12 col-md">
                                <label for="savedPlanName" class="form-label fw-bold">Nový název</label>
                                <input type="text" class="form-control" id="savedPlanName" name="name" maxlength="190" required
                                       placeholder="Např. Silová příprava">
                            </div>
                            <div class="col-12 col-md-auto">
                                <button type="submit" class="btn btn-warning fw-bold w-100">
                                    <i class="fas fa-plus me-1"></i>Uložit název
                                </button>
                            </div>
                        </form>

                        <?php if (!$planNameOptions): ?>
                            <div class="alert alert-light border mb-0">Zatím nemáte uložené žádné názvy plánů.</div>
                        <?php else: ?>
                            <ul class="list-group">
                                <?php foreach ($planNameOptions as $savedName): ?>
                                    <li class="list-group-item d-flex justify-content-between align-items-center gap-3">
                                        <span class="fw-semibold"><?= h($savedName['name']) ?></span>
                                        <form method="post" action="<?= BASE_URL ?>/training_plans.php?tab=settings"
                                              onsubmit="return confirm('Opravdu smazat tento uložený název?');">
                                            <?= csrfField() ?>
                                            <input type="hidden" name="action" value="delete_plan_name">
                                            <input type="hidden" name="name_id" value="<?= (int)$savedName['id'] ?>">
                                            <button type="submit" class="btn btn-sm btn-outline-danger" aria-label="Smazat název <?= h($savedName['name']) ?>">
                                                <i class="fas fa-trash"></i>
                                            </button>
                                        </form>
                                    </li>
                                <?php endforeach; ?>
                            </ul>
                        <?php endif; ?>
                    </div>
                </section>
            </div>
        </div>
    <?php endif; ?>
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
                    <?php if ($planNameOptions): ?>
                        <div class="mb-3">
                            <label for="savedPlanNamePreset" class="form-label fw-bold">Použít uložený název</label>
                            <select class="form-select" id="savedPlanNamePreset">
                                <option value="">Zadat nový název</option>
                                <?php foreach ($planNameOptions as $savedName): ?>
                                    <option value="<?= (int)$savedName['id'] ?>" data-plan-name="<?= h($savedName['name']) ?>">
                                        <?= h($savedName['name']) ?>
                                    </option>
                                <?php endforeach; ?>
                            </select>
                        </div>
                    <?php endif; ?>
                    <div id="customPlanNameWrap">
                        <div class="mb-3">
                            <label for="planName" class="form-label fw-bold">Název plánu *</label>
                            <input type="text" class="form-control" id="planName" name="name"
                                   maxlength="190" required placeholder="Např. Příprava na HYROX – 12 týdnů">
                        </div>
                        <div class="form-check mb-3">
                            <input class="form-check-input" type="checkbox" id="savePlanName" name="save_name" value="1">
                            <label class="form-check-label" for="savePlanName">Uložit tento název do mých nastavení</label>
                        </div>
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
                        <div class="form-check">
                            <input class="form-check-input" type="radio" name="mode" id="modeExternal" value="external">
                            <label class="form-check-label" for="modeExternal">
                                <i class="fas fa-envelope me-1 text-muted"></i>Plán pro externího sportovce mimo aplikaci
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
                    <div class="row g-2 mb-3 d-none" id="externalAthleteWrap">
                        <div class="col-6">
                            <label for="externalAthleteFirstName" class="form-label fw-bold">Jméno *</label>
                            <input type="text" class="form-control" id="externalAthleteFirstName" name="external_first_name"
                                   maxlength="100">
                        </div>
                        <div class="col-6">
                            <label for="externalAthleteLastName" class="form-label fw-bold">Příjmení</label>
                            <input type="text" class="form-control" id="externalAthleteLastName" name="external_last_name"
                                   maxlength="100">
                        </div>
                        <div class="col-8">
                            <label for="externalAthleteEmail" class="form-label fw-bold">E-mail *</label>
                            <input type="email" class="form-control" id="externalAthleteEmail" name="external_email"
                                   maxlength="190">
                        </div>
                        <div class="col-4">
                            <label for="externalAthletePhone" class="form-label fw-bold">Telefon</label>
                            <input type="text" class="form-control" id="externalAthletePhone" name="external_phone"
                                   maxlength="50">
                        </div>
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
    var modeExternal = document.getElementById('modeExternal');
    var athleteWrap = document.getElementById('athleteSelectWrap');
    var athleteSelect = document.getElementById('planAthlete');
    var externalWrap = document.getElementById('externalAthleteWrap');
    var externalFirstName = document.getElementById('externalAthleteFirstName');
    var externalEmail = document.getElementById('externalAthleteEmail');
    var namePreset = document.getElementById('savedPlanNamePreset');
    var nameInput = document.getElementById('planName');
    var saveNameCheckbox = document.getElementById('savePlanName');
    var customNameWrap = document.getElementById('customPlanNameWrap');

    function syncRecipientFields() {
        var forAthlete = modeAthlete.checked;
        var forExternal = modeExternal.checked;
        athleteWrap.classList.toggle('d-none', !forAthlete);
        athleteSelect.required = forAthlete;
        if (!forAthlete) { athleteSelect.value = '0'; }
        externalWrap.classList.toggle('d-none', !forExternal);
        externalFirstName.required = forExternal;
        externalEmail.required = forExternal;
    }
    modeLibrary.addEventListener('change', syncRecipientFields);
    modeAthlete.addEventListener('change', syncRecipientFields);
    modeExternal.addEventListener('change', syncRecipientFields);
    syncRecipientFields();

    if (namePreset) {
        namePreset.addEventListener('change', function () {
            var selectedOption = namePreset.options[namePreset.selectedIndex];
            nameInput.value = selectedOption.dataset.planName || '';
            customNameWrap.classList.toggle('d-none', namePreset.value !== '');
            saveNameCheckbox.checked = false;
        });
    }
})();
</script>

<?php renderFooter(); ?>
