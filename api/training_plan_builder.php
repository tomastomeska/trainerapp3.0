<?php
// ============================================================
// api/training_plan_builder.php
// AJAX endpoint editoru tréninkových plánů (pouze trenér).
// ============================================================
require_once __DIR__ . '/../includes/auth.php';
require_once __DIR__ . '/../includes/functions.php';
require_once __DIR__ . '/../includes/training_plan_access.php';
require_once __DIR__ . '/../includes/training_plan_schema.php';

header('Content-Type: application/json; charset=utf-8');

function tpRespond(array $payload, int $status = 200): void
{
    http_response_code($status);
    echo json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    exit;
}

if (!isLoggedIn()) {
    tpRespond(['success' => false, 'error' => 'Nepřihlášen'], 401);
}
if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    tpRespond(['success' => false, 'error' => 'Neplatná metoda'], 405);
}

$input = json_decode(file_get_contents('php://input'), true);
if (!is_array($input) || !verifyCsrf((string)($input['csrf_token'] ?? ''))) {
    tpRespond(['success' => false, 'error' => 'Neplatný požadavek'], 400);
}

$coachId = (int)getCurrentCoachId();

try {
    $pdo = getDB();
} catch (Throwable $e) {
    tpRespond(['success' => false, 'error' => 'Dočasný problém serveru. Zkuste to prosím znovu.'], 503);
}

if (!trainingPlanAccessIsEnabled($pdo, $coachId)) {
    tpRespond(['success' => false, 'error' => 'Tréninkové plány nemáte zpřístupněné.'], 403);
}
trainingPlansEnsureSchema($pdo);

$action = trim((string)($input['action'] ?? ''));

// ------------------------------------------------------------
// Pomocné funkce pro ověření vlastnictví
// ------------------------------------------------------------

function tpPlanIdOrFail(PDO $pdo, int $coachId, int $planId): int
{
    $stmt = $pdo->prepare('SELECT id FROM training_plans WHERE id = ? AND coach_id = ? LIMIT 1');
    $stmt->execute([$planId, $coachId]);
    if (!$stmt->fetchColumn()) {
        tpRespond(['success' => false, 'error' => 'Plán nebyl nalezen.'], 404);
    }

    return $planId;
}

function tpPlanIdFromWeek(PDO $pdo, int $coachId, int $weekId): int
{
    $stmt = $pdo->prepare(
        'SELECT w.plan_id
         FROM training_plan_weeks w
         JOIN training_plans p ON p.id = w.plan_id
         WHERE w.id = ? AND p.coach_id = ?
         LIMIT 1'
    );
    $stmt->execute([$weekId, $coachId]);
    $planId = $stmt->fetchColumn();
    if (!$planId) {
        tpRespond(['success' => false, 'error' => 'Týden nebyl nalezen.'], 404);
    }

    return (int)$planId;
}

function tpPlanIdFromDay(PDO $pdo, int $coachId, int $dayId): int
{
    $stmt = $pdo->prepare(
        'SELECT w.plan_id
         FROM training_plan_days d
         JOIN training_plan_weeks w ON w.id = d.week_id
         JOIN training_plans p ON p.id = w.plan_id
         WHERE d.id = ? AND p.coach_id = ?
         LIMIT 1'
    );
    $stmt->execute([$dayId, $coachId]);
    $planId = $stmt->fetchColumn();
    if (!$planId) {
        tpRespond(['success' => false, 'error' => 'Den nebyl nalezen.'], 404);
    }

    return (int)$planId;
}

function tpPlanIdFromActivity(PDO $pdo, int $coachId, int $activityId): int
{
    $stmt = $pdo->prepare(
        'SELECT w.plan_id
         FROM training_plan_activities a
         JOIN training_plan_days d ON d.id = a.day_id
         JOIN training_plan_weeks w ON w.id = d.week_id
         JOIN training_plans p ON p.id = w.plan_id
         WHERE a.id = ? AND p.coach_id = ?
         LIMIT 1'
    );
    $stmt->execute([$activityId, $coachId]);
    $planId = $stmt->fetchColumn();
    if (!$planId) {
        tpRespond(['success' => false, 'error' => 'Aktivita nebyla nalezena.'], 404);
    }

    return (int)$planId;
}

function tpPlanIdFromExercise(PDO $pdo, int $coachId, int $exerciseId): int
{
    $stmt = $pdo->prepare(
        'SELECT w.plan_id
         FROM training_plan_exercises e
         JOIN training_plan_activities a ON a.id = e.activity_id
         JOIN training_plan_days d ON d.id = a.day_id
         JOIN training_plan_weeks w ON w.id = d.week_id
         JOIN training_plans p ON p.id = w.plan_id
         WHERE e.id = ? AND p.coach_id = ?
         LIMIT 1'
    );
    $stmt->execute([$exerciseId, $coachId]);
    $planId = $stmt->fetchColumn();
    if (!$planId) {
        tpRespond(['success' => false, 'error' => 'Cvik nebyl nalezen.'], 404);
    }

    return (int)$planId;
}

function tpPlanIdFromSupplement(PDO $pdo, int $coachId, int $supplementId): int
{
    $stmt = $pdo->prepare(
        'SELECT s.plan_id
         FROM training_plan_supplements s
         JOIN training_plans p ON p.id = s.plan_id
         WHERE s.id = ? AND p.coach_id = ?
         LIMIT 1'
    );
    $stmt->execute([$supplementId, $coachId]);
    $planId = $stmt->fetchColumn();
    if (!$planId) {
        tpRespond(['success' => false, 'error' => 'Položka suplementace nebyla nalezena.'], 404);
    }

    return (int)$planId;
}

function tpTouchPlan(PDO $pdo, int $planId): void
{
    $pdo->prepare('UPDATE training_plans SET updated_at = CURRENT_TIMESTAMP WHERE id = ?')->execute([$planId]);
}

function tpStr(array $input, string $key, int $maxLength): ?string
{
    $value = trim((string)($input[$key] ?? ''));
    if ($value === '') {
        return null;
    }

    return mb_substr($value, 0, $maxLength);
}

function tpTreeResponse(PDO $pdo, int $planId, array $extra = []): void
{
    tpTouchPlan($pdo, $planId);
    tpRespond(array_merge([
        'success' => true,
        'tree'    => trainingPlanFetchTree($pdo, $planId),
        'completion_percent' => tpPlanCompletionPercent($pdo, $planId),
    ], $extra));
}

function tpPlanCompletionPercent(PDO $pdo, int $planId): int
{
    $stmt = $pdo->prepare(
        'SELECT p.completion_json,
                (SELECT COUNT(*) FROM training_plan_weeks w WHERE w.plan_id = p.id) AS week_count,
                (SELECT COALESCE(SUM(w.is_complete), 0) FROM training_plan_weeks w WHERE w.plan_id = p.id) AS completed_week_count
         FROM training_plans p
         WHERE p.id = ?
         LIMIT 1'
    );
    $stmt->execute([$planId]);
    $plan = $stmt->fetch(PDO::FETCH_ASSOC);
    if (!$plan) {
        throw new RuntimeException('Plán pro výpočet dokončení nebyl nalezen.');
    }

    return trainingPlanCompletionProgress(
        $plan['completion_json'] === null ? null : (string)$plan['completion_json'],
        (int)$plan['completed_week_count'],
        (int)$plan['week_count']
    );
}

function tpActivityValuesFromInput(array $input, PDO $pdo): array
{
    $typeId = (int)($input['activity_type_id'] ?? 0);
    if ($typeId > 0) {
        $stmt = $pdo->prepare('SELECT id FROM training_plan_activity_types WHERE id = ? LIMIT 1');
        $stmt->execute([$typeId]);
        if (!$stmt->fetchColumn()) {
            $typeId = 0;
        }
    }

    return [
        'name'             => tpStr($input, 'name', 190),
        'activity_type_id' => $typeId > 0 ? $typeId : null,
        'description'      => tpStr($input, 'description', 10000),
        'duration'         => tpStr($input, 'duration', 100),
        'intensity'        => tpStr($input, 'intensity', 100),
        'note'             => tpStr($input, 'note', 5000),
    ];
}

function tpExerciseValuesFromInput(array $input, PDO $pdo, int $coachId, ?int $existingExerciseId = null): array
{
    $catalogExerciseId = tpStr($input, 'catalog_exercise_id', 120);
    $photoPath = tpStr($input, 'photo_path', 255);
    if ($catalogExerciseId !== null && strpos($catalogExerciseId, 'app-exercise-') === 0) {
        if (!preg_match('/^app-exercise-(\d+)$/', $catalogExerciseId, $matches)) {
            tpRespond(['success' => false, 'error' => 'Vybraný cvik z databáze není platný.'], 422);
        }

        $sourceStmt = $pdo->prepare(
            'SELECT photo FROM exercises WHERE id = ? AND (coach_id = ? OR is_global = 1) LIMIT 1'
        );
        $sourceStmt->execute([(int)$matches[1], $coachId]);
        $sourceExercise = $sourceStmt->fetch(PDO::FETCH_ASSOC);
        if ($sourceExercise) {
            $sourcePhoto = trim((string)($sourceExercise['photo'] ?? ''));
            $photoPath = preg_match('/^[A-Za-z0-9_-]+\.(?:jpe?g|png|gif|webp)$/i', $sourcePhoto)
                ? 'uploads-exercises:' . $sourcePhoto
                : null;
        } elseif ($existingExerciseId !== null) {
            $existingStmt = $pdo->prepare(
                'SELECT catalog_exercise_id, photo_path FROM training_plan_exercises WHERE id = ? LIMIT 1'
            );
            $existingStmt->execute([$existingExerciseId]);
            $existing = $existingStmt->fetch(PDO::FETCH_ASSOC);
            if (!$existing || (string)$existing['catalog_exercise_id'] !== $catalogExerciseId) {
                tpRespond(['success' => false, 'error' => 'Vybraný cvik již není dostupný.'], 422);
            }
            $photoPath = (string)($existing['photo_path'] ?? '');
            if (!preg_match('/^uploads-exercises:[A-Za-z0-9_-]+\.(?:jpe?g|png|gif|webp)$/i', $photoPath)) {
                $photoPath = null;
            }
        } else {
            tpRespond(['success' => false, 'error' => 'Vybraný cvik již není dostupný.'], 422);
        }
    } elseif ($photoPath !== null && !preg_match('#^[A-Za-z0-9_-]+/[0-9]+\.jpg$#i', $photoPath)) {
        $photoPath = null;
    }

    return [
        'name'                => tpStr($input, 'name', 190),
        'catalog_exercise_id' => $catalogExerciseId,
        'photo_path'          => $photoPath,
        'description'         => tpStr($input, 'description', 10000),
        'sets'                => tpStr($input, 'sets', 30),
        'reps'                => tpStr($input, 'reps', 60),
        'weight'              => tpStr($input, 'weight', 60),
        'duration'            => tpStr($input, 'duration', 60),
        'distance'            => tpStr($input, 'distance', 60),
        'rest_pause'          => tpStr($input, 'rest_pause', 60),
        'tempo'               => tpStr($input, 'tempo', 60),
        'rpe'                 => tpStr($input, 'rpe', 30),
        'note'                => tpStr($input, 'note', 5000),
    ];
}

function tpSupplementValuesFromInput(array $input): array
{
    return [
        'name'              => tpStr($input, 'name', 190),
        'amount'            => tpStr($input, 'amount', 100),
        'unit'              => tpStr($input, 'unit', 50),
        'time_of_day'       => tpStr($input, 'time_of_day', 190),
        'training_relation' => tpStr($input, 'training_relation', 100),
        'duration'          => tpStr($input, 'duration', 190),
        'note'              => tpStr($input, 'note', 5000),
    ];
}

// ------------------------------------------------------------
// Akce
// ------------------------------------------------------------

try {
    switch ($action) {
        // ------------------------- plán -------------------------
        case 'get_plan': {
            $planId = tpPlanIdOrFail($pdo, $coachId, (int)($input['plan_id'] ?? 0));
            tpRespond([
                'success'     => true,
                'tree'        => trainingPlanFetchTree($pdo, $planId),
                'supplements' => trainingPlanFetchSupplements($pdo, $planId),
                'completion_percent' => tpPlanCompletionPercent($pdo, $planId),
            ]);
        }

        case 'save_basics': {
            $planId = tpPlanIdOrFail($pdo, $coachId, (int)($input['plan_id'] ?? 0));

            $name = tpStr($input, 'name', 190);
            if ($name === null) {
                tpRespond(['success' => false, 'error' => 'Název plánu nesmí být prázdný.'], 422);
            }

            $validFrom = tpStr($input, 'valid_from', 10);
            $validTo   = tpStr($input, 'valid_to', 10);
            if ($validFrom !== null) {
                $date = DateTime::createFromFormat('!Y-m-d', $validFrom);
                if (!$date || $date->format('Y-m-d') !== $validFrom) {
                    tpRespond(['success' => false, 'error' => 'Datum platnosti OD není platné.'], 422);
                }
            }
            if ($validTo !== null) {
                $date = DateTime::createFromFormat('!Y-m-d', $validTo);
                if (!$date || $date->format('Y-m-d') !== $validTo) {
                    tpRespond(['success' => false, 'error' => 'Datum platnosti DO není platné.'], 422);
                }
            }
            if ($validFrom !== null && $validTo !== null && $validFrom > $validTo) {
                tpRespond(['success' => false, 'error' => 'Datum platnosti OD nesmí být později než DO.'], 422);
            }

            $weightRaw = trim(str_replace(',', '.', (string)($input['athlete_weight_kg'] ?? '')));
            if ($weightRaw !== '' && !is_numeric($weightRaw)) {
                tpRespond(['success' => false, 'error' => 'Hmotnost musí být číslo.'], 422);
            }
            $weight = ($weightRaw !== '') ? round((float)$weightRaw, 1) : null;
            if ($weight !== null && ($weight <= 0 || $weight > 500)) {
                tpRespond(['success' => false, 'error' => 'Hmotnost musí být větší než 0 a nejvýše 500 kg.'], 422);
            }
            $email = tpStr($input, 'athlete_email', 190);
            if ($email !== null && !filter_var($email, FILTER_VALIDATE_EMAIL)) {
                tpRespond(['success' => false, 'error' => 'Zadejte platnou e-mailovou adresu sportovce.'], 422);
            }

            $periodStmt = $pdo->prepare('SELECT valid_from, valid_to FROM training_plans WHERE id = ? LIMIT 1');
            $periodStmt->execute([$planId]);
            $previousPeriod = $periodStmt->fetch(PDO::FETCH_ASSOC) ?: [];
            $periodChanged = ($previousPeriod['valid_from'] ?? null) !== $validFrom
                || ($previousPeriod['valid_to'] ?? null) !== $validTo;

            $pdo->beginTransaction();
            $pdo->prepare(
                'UPDATE training_plans
                 SET name = ?, valid_from = ?, valid_to = ?,
                     athlete_first_name = ?, athlete_last_name = ?, athlete_email = ?, athlete_phone = ?, athlete_weight_kg = ?
                 WHERE id = ?'
            )->execute([
                $name,
                $validFrom,
                $validTo,
                tpStr($input, 'athlete_first_name', 100),
                tpStr($input, 'athlete_last_name', 100),
                $email,
                tpStr($input, 'athlete_phone', 50),
                $weight,
                $planId,
            ]);

            $goalIds = array_values(array_unique(array_filter(array_map('intval', (array)($input['goal_ids'] ?? [])), static fn(int $id): bool => $id > 0)));
            $pdo->prepare('DELETE FROM training_plan_goal_links WHERE plan_id = ?')->execute([$planId]);
            if ($goalIds) {
                $validStmt = $pdo->prepare(
                    'SELECT id FROM training_plan_goals WHERE id IN (' . implode(',', array_fill(0, count($goalIds), '?')) . ')'
                );
                $validStmt->execute($goalIds);
                $insertStmt = $pdo->prepare('INSERT INTO training_plan_goal_links (plan_id, goal_id) VALUES (?, ?)');
                foreach ($validStmt->fetchAll(PDO::FETCH_COLUMN) as $goalId) {
                    $insertStmt->execute([$planId, (int)$goalId]);
                }
            }
            $generatedWeeks = trainingPlanGeneratePeriodWeeks($pdo, $planId);
            $pdo->commit();

            $response = ['success' => true];
            if ($periodChanged || $generatedWeeks > 0) {
                $response['tree'] = trainingPlanFetchTree($pdo, $planId);
            }
            $response['completion_percent'] = tpPlanCompletionPercent($pdo, $planId);
            tpRespond($response);
        }

        case 'set_completion_section': {
            $planId = tpPlanIdOrFail($pdo, $coachId, (int)($input['plan_id'] ?? 0));
            $sectionId = (string)($input['section_id'] ?? '');
            if (!array_key_exists($sectionId, TRAINING_PLAN_COMPLETION_SECTIONS)) {
                tpRespond(['success' => false, 'error' => 'Neplatná sekce plánu.'], 422);
            }
            if (!array_key_exists('completed', $input) || !is_bool($input['completed'])) {
                tpRespond(['success' => false, 'error' => 'Stav dokončení sekce není platný.'], 422);
            }

            $pdo->beginTransaction();
            $completionStmt = $pdo->prepare('SELECT completion_json FROM training_plans WHERE id = ? AND coach_id = ? FOR UPDATE');
            $completionStmt->execute([$planId, $coachId]);
            $completionJson = $completionStmt->fetchColumn();
            if ($completionJson === false) {
                $pdo->rollBack();
                tpRespond(['success' => false, 'error' => 'Plán nebyl nalezen.'], 404);
            }
            $completionState = trainingPlanCompletionState($completionJson === null ? null : (string)$completionJson);
            $completionState[$sectionId] = $input['completed'];
            $pdo->prepare(
                'UPDATE training_plans SET completion_json = ?, updated_at = CURRENT_TIMESTAMP WHERE id = ? AND coach_id = ?'
            )->execute([
                json_encode($completionState, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES),
                $planId,
                $coachId,
            ]);
            $pdo->commit();

            tpRespond([
                'success' => true,
                'completion_state' => $completionState,
                'completion_percent' => tpPlanCompletionPercent($pdo, $planId),
            ]);
        }

        case 'assign_athlete': {
            $planId    = tpPlanIdOrFail($pdo, $coachId, (int)($input['plan_id'] ?? 0));
            $athleteId = (int)($input['athlete_id'] ?? 0);

            if ($athleteId > 0) {
                $athleteStmt = $pdo->prepare('SELECT id FROM athletes WHERE id = ? AND coach_id = ? LIMIT 1');
                $athleteStmt->execute([$athleteId, $coachId]);
                if (!$athleteStmt->fetchColumn()) {
                    tpRespond(['success' => false, 'error' => 'Sportovec nebyl nalezen.'], 404);
                }
            }

            $planStmt = $pdo->prepare('SELECT * FROM training_plans WHERE id = ? LIMIT 1');
            $planStmt->execute([$planId]);
            $plan = $planStmt->fetch(PDO::FETCH_ASSOC);
            $previousAthleteId = (int)($plan['athlete_id'] ?? 0);

            $plan['athlete_id'] = $athleteId > 0 ? $athleteId : null;
            if ($athleteId > 0) {
                $plan = trainingPlanFillAthleteData($pdo, $plan, $athleteId, true);
            }
            $sentAt = $previousAthleteId === $athleteId ? ($plan['sent_at'] ?? null) : null;

            $pdo->prepare(
                'UPDATE training_plans
                 SET athlete_id = ?, athlete_first_name = ?, athlete_last_name = ?, athlete_email = ?, athlete_phone = ?, athlete_weight_kg = ?, sent_at = ?
                 WHERE id = ?'
            )->execute([
                $plan['athlete_id'],
                $plan['athlete_first_name'],
                $plan['athlete_last_name'],
                $plan['athlete_email'],
                $plan['athlete_phone'],
                $plan['athlete_weight_kg'],
                $sentAt,
                $planId,
            ]);

            tpRespond([
                'success' => true,
                'athlete' => [
                    'athlete_id'         => $plan['athlete_id'],
                    'athlete_first_name' => $plan['athlete_first_name'],
                    'athlete_last_name'  => $plan['athlete_last_name'],
                    'athlete_email'      => $plan['athlete_email'],
                    'athlete_phone'      => $plan['athlete_phone'],
                    'athlete_weight_kg'  => $plan['athlete_weight_kg'],
                ],
            ]);
        }

        case 'save_texts': {
            $planId = tpPlanIdOrFail($pdo, $coachId, (int)($input['plan_id'] ?? 0));
            $allowed = [
                'description', 'nutrition_text', 'regeneration_text',
                'warnings_text', 'final_text', 'supplements_notice', 'signature_text',
            ];
            $field = (string)($input['field'] ?? '');
            if (!in_array($field, $allowed, true)) {
                tpRespond(['success' => false, 'error' => 'Neplatné pole.'], 422);
            }
            $value = (string)($input['value'] ?? '');
            if (function_exists('sanitizeSpecialEventHtml')) {
                $value = sanitizeSpecialEventHtml($value);
            }
            $value = trim($value);
            $pdo->prepare("UPDATE training_plans SET `$field` = ? WHERE id = ?")
                ->execute([$value !== '' ? $value : null, $planId]);
            tpRespond(['success' => true]);
        }

        case 'new_version': {
            $planId = tpPlanIdOrFail($pdo, $coachId, (int)($input['plan_id'] ?? 0));
            $planStmt = $pdo->prepare('SELECT * FROM training_plans WHERE id = ? LIMIT 1');
            $planStmt->execute([$planId]);
            $plan = $planStmt->fetch(PDO::FETCH_ASSOC);

            $rootId = (int)($plan['root_plan_id'] ?? 0) > 0 ? (int)$plan['root_plan_id'] : $planId;
            $maxVersionStmt = $pdo->prepare(
                'SELECT MAX(version) FROM training_plans WHERE id = ? OR root_plan_id = ?'
            );
            $maxVersionStmt->execute([$rootId, $rootId]);
            $nextVersion = (int)$maxVersionStmt->fetchColumn() + 1;

            $pdo->beginTransaction();
            $newId = trainingPlanDeepCopy($pdo, $planId, [
                'version'      => $nextVersion,
                'root_plan_id' => $rootId,
                'is_template'  => 0,
            ]);
            $pdo->commit();

            tpRespond(['success' => true, 'new_plan_id' => $newId, 'version' => $nextVersion]);
        }

        // ------------------------- týdny -------------------------
        case 'set_week_completion': {
            $weekId = (int)($input['week_id'] ?? 0);
            $planId = tpPlanIdFromWeek($pdo, $coachId, $weekId);
            if (!array_key_exists('completed', $input) || !is_bool($input['completed'])) {
                tpRespond(['success' => false, 'error' => 'Stav dokončení týdne není platný.'], 422);
            }

            $pdo->prepare(
                'UPDATE training_plan_weeks SET is_complete = ? WHERE id = ? AND plan_id = ?'
            )->execute([$input['completed'] ? 1 : 0, $weekId, $planId]);
            tpTreeResponse($pdo, $planId);
        }

        case 'add_week': {
            $planId = tpPlanIdOrFail($pdo, $coachId, (int)($input['plan_id'] ?? 0));
            $pdo->beginTransaction();
            trainingPlanCreateWeek($pdo, $planId);
            $pdo->commit();
            tpTreeResponse($pdo, $planId);
        }

        case 'copy_week': {
            $weekId = (int)($input['week_id'] ?? 0);
            $planId = tpPlanIdFromWeek($pdo, $coachId, $weekId);
            $mode = (string)($input['mode'] ?? '');
            if (!in_array($mode, ['append', 'replace'], true)) {
                tpRespond(['success' => false, 'error' => 'Zvolte, jak se má týden zkopírovat.'], 422);
            }

            $targetWeekId = 0;
            if ($mode === 'replace') {
                $targetWeekId = (int)($input['target_week_id'] ?? 0);
                if ($targetWeekId <= 0 || $targetWeekId === $weekId) {
                    tpRespond(['success' => false, 'error' => 'Vyberte jiný týden, který chcete nahradit.'], 422);
                }
                if (tpPlanIdFromWeek($pdo, $coachId, $targetWeekId) !== $planId) {
                    tpRespond(['success' => false, 'error' => 'Cílový týden musí být ve stejném plánu.'], 422);
                }
            }

            $pdo->beginTransaction();
            if ($mode === 'append') {
                $copyResult = trainingPlanAppendCopiedWeek($pdo, $weekId, $planId);
                $pdo->commit();
                tpTreeResponse($pdo, $planId, ['valid_to' => $copyResult['valid_to']]);
            }
            trainingPlanReplaceWeek($pdo, $weekId, $targetWeekId);
            $pdo->commit();
            tpTreeResponse($pdo, $planId);
        }

        case 'delete_week': {
            $weekId = (int)($input['week_id'] ?? 0);
            $planId = tpPlanIdFromWeek($pdo, $coachId, $weekId);
            $pdo->beginTransaction();
            $pdo->prepare('DELETE FROM training_plan_weeks WHERE id = ?')->execute([$weekId]);
            // Přečíslování týdnů
            $weeksStmt = $pdo->prepare('SELECT id FROM training_plan_weeks WHERE plan_id = ? ORDER BY position ASC, id ASC');
            $weeksStmt->execute([$planId]);
            $updateStmt = $pdo->prepare('UPDATE training_plan_weeks SET position = ? WHERE id = ?');
            $position = 0;
            foreach ($weeksStmt->fetchAll(PDO::FETCH_COLUMN) as $id) {
                $updateStmt->execute([++$position, (int)$id]);
            }
            $pdo->commit();
            tpTreeResponse($pdo, $planId);
        }

        case 'move_week': {
            $weekId    = (int)($input['week_id'] ?? 0);
            $direction = (string)($input['direction'] ?? '');
            $planId    = tpPlanIdFromWeek($pdo, $coachId, $weekId);
            if (!in_array($direction, ['up', 'down'], true)) {
                tpRespond(['success' => false, 'error' => 'Neplatný směr přesunu.'], 422);
            }
            $pdo->beginTransaction();
            $weeksStmt = $pdo->prepare(
                'SELECT id, week_start FROM training_plan_weeks WHERE plan_id = ? ORDER BY position ASC, id ASC'
            );
            $weeksStmt->execute([$planId]);
            $weekRows = $weeksStmt->fetchAll(PDO::FETCH_ASSOC);
            $ids = array_map(static fn(array $row): int => (int)$row['id'], $weekRows);
            $weekStarts = [];
            foreach ($weekRows as $weekRow) {
                $weekStarts[(int)$weekRow['id']] = $weekRow['week_start'];
            }
            $index = array_search($weekId, $ids, true);
            if ($index !== false) {
                $swapWith = $direction === 'up' ? $index - 1 : $index + 1;
                if ($swapWith >= 0 && $swapWith < count($ids)) {
                    $currentId = $ids[$index];
                    $swapId = $ids[$swapWith];
                    [$ids[$index], $ids[$swapWith]] = [$ids[$swapWith], $ids[$index]];
                    [$weekStarts[$currentId], $weekStarts[$swapId]] = [$weekStarts[$swapId], $weekStarts[$currentId]];
                }
            }
            $updateStmt = $pdo->prepare('UPDATE training_plan_weeks SET position = ?, week_start = ? WHERE id = ?');
            foreach ($ids as $i => $id) {
                $updateStmt->execute([$i + 1, $weekStarts[$id] ?? null, $id]);
            }
            $pdo->commit();
            tpTreeResponse($pdo, $planId);
        }

        case 'save_week_note': {
            $weekId = (int)($input['week_id'] ?? 0);
            $planId = tpPlanIdFromWeek($pdo, $coachId, $weekId);
            $pdo->prepare('UPDATE training_plan_weeks SET note = ? WHERE id = ?')
                ->execute([tpStr($input, 'note', 5000), $weekId]);
            tpTouchPlan($pdo, $planId);
            tpRespond(['success' => true]);
        }

        // ------------------------- dny -------------------------
        case 'update_day': {
            $dayId  = (int)($input['day_id'] ?? 0);
            $planId = tpPlanIdFromDay($pdo, $coachId, $dayId);
            $pdo->prepare('UPDATE training_plan_days SET is_rest = ?, rest_note = ? WHERE id = ?')
                ->execute([
                    !empty($input['is_rest']) ? 1 : 0,
                    tpStr($input, 'rest_note', 5000),
                    $dayId,
                ]);
            tpTreeResponse($pdo, $planId);
        }

        case 'copy_day': {
            $dayId  = (int)($input['day_id'] ?? 0);
            $planId = tpPlanIdFromDay($pdo, $coachId, $dayId);
            $targetValues = array_key_exists('target_day_ids', $input)
                ? $input['target_day_ids']
                : [$input['target_day_id'] ?? 0];
            if (!is_array($targetValues)) {
                tpRespond(['success' => false, 'error' => 'Seznam cílových dnů není platný.'], 422);
            }

            $targetDayIds = [];
            foreach ($targetValues as $targetValue) {
                if (!is_int($targetValue) && !(is_string($targetValue) && ctype_digit($targetValue))) {
                    tpRespond(['success' => false, 'error' => 'Cílový den není platný.'], 422);
                }
                $targetDayId = (int)$targetValue;
                if ($targetDayId <= 0 || $targetDayId === $dayId) {
                    tpRespond(['success' => false, 'error' => 'Vyberte platné cílové dny odlišné od zdroje.'], 422);
                }
                $targetDayIds[$targetDayId] = $targetDayId;
            }
            if (!$targetDayIds) {
                tpRespond(['success' => false, 'error' => 'Vyberte alespoň jeden cílový den.'], 422);
            }

            foreach ($targetDayIds as $targetDayId) {
                if (tpPlanIdFromDay($pdo, $coachId, $targetDayId) !== $planId) {
                    tpRespond(['success' => false, 'error' => 'Všechny dny musí patřit do stejného plánu.'], 422);
                }
            }

            $pdo->beginTransaction();
            foreach ($targetDayIds as $targetDayId) {
                trainingPlanCopyDayContents($pdo, $dayId, $targetDayId);
            }
            $pdo->commit();
            tpTreeResponse($pdo, $planId, ['copied_days' => count($targetDayIds)]);
        }

        case 'repeat_day': {
            $dayId = (int)($input['day_id'] ?? 0);
            $planId = tpPlanIdFromDay($pdo, $coachId, $dayId);
            $pdo->beginTransaction();
            $copiedDays = trainingPlanRepeatDayInFutureWeeks($pdo, $dayId);
            if ($copiedDays === 0) {
                $pdo->rollBack();
                tpRespond(['success' => false, 'error' => 'Pro tento den už nejsou v plánu další týdny.'], 422);
            }
            $pdo->commit();
            tpTreeResponse($pdo, $planId, ['copied_days' => $copiedDays]);
        }

        // ------------------------- aktivity -------------------------
        case 'add_activity': {
            $dayId  = (int)($input['day_id'] ?? 0);
            $planId = tpPlanIdFromDay($pdo, $coachId, $dayId);
            $values = tpActivityValuesFromInput($input, $pdo);
            if ($values['name'] === null) {
                tpRespond(['success' => false, 'error' => 'Zadejte název aktivity.'], 422);
            }
            $positionStmt = $pdo->prepare('SELECT COALESCE(MAX(position), 0) + 1 FROM training_plan_activities WHERE day_id = ?');
            $positionStmt->execute([$dayId]);
            $pdo->prepare(
                'INSERT INTO training_plan_activities (day_id, position, name, activity_type_id, description, duration, intensity, note)
                 VALUES (?, ?, ?, ?, ?, ?, ?, ?)'
            )->execute([
                $dayId,
                (int)$positionStmt->fetchColumn(),
                $values['name'],
                $values['activity_type_id'],
                $values['description'],
                $values['duration'],
                $values['intensity'],
                $values['note'],
            ]);
            tpTreeResponse($pdo, $planId);
        }

        case 'update_activity': {
            $activityId = (int)($input['activity_id'] ?? 0);
            $planId     = tpPlanIdFromActivity($pdo, $coachId, $activityId);
            $values     = tpActivityValuesFromInput($input, $pdo);
            if ($values['name'] === null) {
                tpRespond(['success' => false, 'error' => 'Zadejte název aktivity.'], 422);
            }
            $pdo->prepare(
                'UPDATE training_plan_activities
                 SET name = ?, activity_type_id = ?, description = ?, duration = ?, intensity = ?, note = ?
                 WHERE id = ?'
            )->execute([
                $values['name'],
                $values['activity_type_id'],
                $values['description'],
                $values['duration'],
                $values['intensity'],
                $values['note'],
                $activityId,
            ]);
            tpTreeResponse($pdo, $planId);
        }

        case 'delete_activity': {
            $activityId = (int)($input['activity_id'] ?? 0);
            $planId     = tpPlanIdFromActivity($pdo, $coachId, $activityId);
            $pdo->prepare('DELETE FROM training_plan_activities WHERE id = ?')->execute([$activityId]);
            tpTreeResponse($pdo, $planId);
        }

        case 'move_activity': {
            $activityId = (int)($input['activity_id'] ?? 0);
            $direction  = (string)($input['direction'] ?? '');
            $planId     = tpPlanIdFromActivity($pdo, $coachId, $activityId);
            if (!in_array($direction, ['up', 'down'], true)) {
                tpRespond(['success' => false, 'error' => 'Neplatný směr přesunu.'], 422);
            }
            $dayStmt = $pdo->prepare('SELECT day_id FROM training_plan_activities WHERE id = ?');
            $dayStmt->execute([$activityId]);
            $dayId = (int)$dayStmt->fetchColumn();

            $pdo->beginTransaction();
            $idsStmt = $pdo->prepare('SELECT id FROM training_plan_activities WHERE day_id = ? ORDER BY position ASC, id ASC');
            $idsStmt->execute([$dayId]);
            $ids = array_map('intval', $idsStmt->fetchAll(PDO::FETCH_COLUMN));
            $index = array_search($activityId, $ids, true);
            if ($index !== false) {
                $swapWith = $direction === 'up' ? $index - 1 : $index + 1;
                if ($swapWith >= 0 && $swapWith < count($ids)) {
                    [$ids[$index], $ids[$swapWith]] = [$ids[$swapWith], $ids[$index]];
                }
            }
            $updateStmt = $pdo->prepare('UPDATE training_plan_activities SET position = ? WHERE id = ?');
            foreach ($ids as $i => $id) {
                $updateStmt->execute([$i + 1, $id]);
            }
            $pdo->commit();
            tpTreeResponse($pdo, $planId);
        }

        // ------------------------- cviky -------------------------
        case 'add_exercise': {
            $activityId = (int)($input['activity_id'] ?? 0);
            $planId     = tpPlanIdFromActivity($pdo, $coachId, $activityId);
            $values     = tpExerciseValuesFromInput($input, $pdo, $coachId);
            if ($values['name'] === null) {
                tpRespond(['success' => false, 'error' => 'Zadejte název cviku.'], 422);
            }
            $positionStmt = $pdo->prepare('SELECT COALESCE(MAX(position), 0) + 1 FROM training_plan_exercises WHERE activity_id = ?');
            $positionStmt->execute([$activityId]);
            $pdo->prepare(
                'INSERT INTO training_plan_exercises
                    (activity_id, position, name, catalog_exercise_id, photo_path, description,
                     sets, reps, weight, duration, distance, rest_pause, tempo, rpe, note)
                 VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)'
            )->execute([
                $activityId,
                (int)$positionStmt->fetchColumn(),
                $values['name'],
                $values['catalog_exercise_id'],
                $values['photo_path'],
                $values['description'],
                $values['sets'],
                $values['reps'],
                $values['weight'],
                $values['duration'],
                $values['distance'],
                $values['rest_pause'],
                $values['tempo'],
                $values['rpe'],
                $values['note'],
            ]);
            tpTreeResponse($pdo, $planId);
        }

        case 'update_exercise': {
            $exerciseId = (int)($input['exercise_id'] ?? 0);
            $planId     = tpPlanIdFromExercise($pdo, $coachId, $exerciseId);
            $values     = tpExerciseValuesFromInput($input, $pdo, $coachId, $exerciseId);
            if ($values['name'] === null) {
                tpRespond(['success' => false, 'error' => 'Zadejte název cviku.'], 422);
            }
            $pdo->prepare(
                'UPDATE training_plan_exercises
                 SET name = ?, catalog_exercise_id = ?, photo_path = ?, description = ?,
                     sets = ?, reps = ?, weight = ?, duration = ?, distance = ?, rest_pause = ?, tempo = ?, rpe = ?, note = ?
                 WHERE id = ?'
            )->execute([
                $values['name'],
                $values['catalog_exercise_id'],
                $values['photo_path'],
                $values['description'],
                $values['sets'],
                $values['reps'],
                $values['weight'],
                $values['duration'],
                $values['distance'],
                $values['rest_pause'],
                $values['tempo'],
                $values['rpe'],
                $values['note'],
                $exerciseId,
            ]);
            tpTreeResponse($pdo, $planId);
        }

        case 'delete_exercise': {
            $exerciseId = (int)($input['exercise_id'] ?? 0);
            $planId     = tpPlanIdFromExercise($pdo, $coachId, $exerciseId);
            $pdo->prepare('DELETE FROM training_plan_exercises WHERE id = ?')->execute([$exerciseId]);
            tpTreeResponse($pdo, $planId);
        }

        case 'reorder_exercises': {
            $activityId = (int)($input['activity_id'] ?? 0);
            $planId     = tpPlanIdFromActivity($pdo, $coachId, $activityId);
            $orderedIds = array_values(array_unique(array_map('intval', (array)($input['exercise_ids'] ?? []))));

            $pdo->beginTransaction();
            $currentStmt = $pdo->prepare('SELECT id FROM training_plan_exercises WHERE activity_id = ? ORDER BY position ASC, id ASC');
            $currentStmt->execute([$activityId]);
            $currentIds = array_map('intval', $currentStmt->fetchAll(PDO::FETCH_COLUMN));

            // Nové pořadí: nejdřív platná ID v požadovaném pořadí, pak zbytek.
            $finalOrder = array_values(array_filter($orderedIds, static fn(int $id): bool => in_array($id, $currentIds, true)));
            foreach ($currentIds as $id) {
                if (!in_array($id, $finalOrder, true)) {
                    $finalOrder[] = $id;
                }
            }
            $updateStmt = $pdo->prepare('UPDATE training_plan_exercises SET position = ? WHERE id = ? AND activity_id = ?');
            foreach ($finalOrder as $i => $id) {
                $updateStmt->execute([$i + 1, $id, $activityId]);
            }
            $pdo->commit();
            tpTreeResponse($pdo, $planId);
        }

        case 'move_exercise': {
            $exerciseId       = (int)($input['exercise_id'] ?? 0);
            $targetActivityId = (int)($input['target_activity_id'] ?? 0);
            $planId       = tpPlanIdFromExercise($pdo, $coachId, $exerciseId);
            $targetPlanId = tpPlanIdFromActivity($pdo, $coachId, $targetActivityId);
            if ($planId !== $targetPlanId) {
                tpRespond(['success' => false, 'error' => 'Cvik lze přesouvat jen v rámci jednoho plánu.'], 422);
            }
            $pdo->beginTransaction();
            $positionStmt = $pdo->prepare('SELECT COALESCE(MAX(position), 0) + 1 FROM training_plan_exercises WHERE activity_id = ?');
            $positionStmt->execute([$targetActivityId]);
            $pdo->prepare('UPDATE training_plan_exercises SET activity_id = ?, position = ? WHERE id = ?')
                ->execute([$targetActivityId, (int)$positionStmt->fetchColumn(), $exerciseId]);
            $pdo->commit();
            tpTreeResponse($pdo, $planId);
        }

        // ------------------------- suplementace -------------------------
        case 'add_supplement': {
            $planId = tpPlanIdOrFail($pdo, $coachId, (int)($input['plan_id'] ?? 0));
            $values = tpSupplementValuesFromInput($input);
            if ($values['name'] === null) {
                tpRespond(['success' => false, 'error' => 'Zadejte název suplementu.'], 422);
            }
            $positionStmt = $pdo->prepare('SELECT COALESCE(MAX(position), 0) + 1 FROM training_plan_supplements WHERE plan_id = ?');
            $positionStmt->execute([$planId]);
            $pdo->prepare(
                'INSERT INTO training_plan_supplements (plan_id, position, name, amount, unit, time_of_day, training_relation, duration, note)
                 VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?)'
            )->execute([
                $planId,
                (int)$positionStmt->fetchColumn(),
                $values['name'],
                $values['amount'],
                $values['unit'],
                $values['time_of_day'],
                $values['training_relation'],
                $values['duration'],
                $values['note'],
            ]);
            tpTouchPlan($pdo, $planId);
            tpRespond(['success' => true, 'supplements' => trainingPlanFetchSupplements($pdo, $planId)]);
        }

        case 'update_supplement': {
            $supplementId = (int)($input['supplement_id'] ?? 0);
            $planId       = tpPlanIdFromSupplement($pdo, $coachId, $supplementId);
            $values       = tpSupplementValuesFromInput($input);
            if ($values['name'] === null) {
                tpRespond(['success' => false, 'error' => 'Zadejte název suplementu.'], 422);
            }
            $pdo->prepare(
                'UPDATE training_plan_supplements
                 SET name = ?, amount = ?, unit = ?, time_of_day = ?, training_relation = ?, duration = ?, note = ?
                 WHERE id = ?'
            )->execute([
                $values['name'],
                $values['amount'],
                $values['unit'],
                $values['time_of_day'],
                $values['training_relation'],
                $values['duration'],
                $values['note'],
                $supplementId,
            ]);
            tpTouchPlan($pdo, $planId);
            tpRespond(['success' => true, 'supplements' => trainingPlanFetchSupplements($pdo, $planId)]);
        }

        case 'delete_supplement': {
            $supplementId = (int)($input['supplement_id'] ?? 0);
            $planId       = tpPlanIdFromSupplement($pdo, $coachId, $supplementId);
            $pdo->prepare('DELETE FROM training_plan_supplements WHERE id = ?')->execute([$supplementId]);
            tpTouchPlan($pdo, $planId);
            tpRespond(['success' => true, 'supplements' => trainingPlanFetchSupplements($pdo, $planId)]);
        }

        default:
            tpRespond(['success' => false, 'error' => 'Neznámá akce.'], 400);
    }
} catch (Throwable $e) {
    if ($pdo->inTransaction()) {
        $pdo->rollBack();
    }
    error_log('training_plan_builder failed (' . $action . '): ' . $e->getMessage());
    tpRespond(['success' => false, 'error' => 'Operaci se nepodařilo dokončit. Zkuste to prosím znovu.'], 500);
}
