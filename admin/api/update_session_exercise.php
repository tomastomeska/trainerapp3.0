<?php
require_once __DIR__ . '/../includes/auth.php';
require_once __DIR__ . '/../includes/functions.php';

header('Content-Type: application/json; charset=utf-8');

function respondJson(array $payload, int $status = 200): void {
    http_response_code($status);
    echo json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    exit;
}

if (!isLoggedIn()) {
    respondJson(['success' => false, 'error' => 'Nepřihlášen'], 401);
}

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    respondJson(['success' => false, 'error' => 'Neplatná metoda'], 405);
}

$input = json_decode(file_get_contents('php://input'), true);
if (!$input || !verifyCsrf((string)($input['csrf_token'] ?? ''))) {
    respondJson(['success' => false, 'error' => 'Neplatný požadavek'], 400);
}

$coachId = getCurrentCoachId();
$sessionId = (int)($input['session_id'] ?? 0);
$sessionExerciseId = (int)($input['session_exercise_id'] ?? 0);
$legacyExerciseId = (int)($input['exercise_id'] ?? 0);
$action = (string)($input['action'] ?? '');
$newExerciseId = (int)($input['new_exercise_id'] ?? 0);

if (!in_array($action, ['remove', 'replace'], true)) {
    respondJson(['success' => false, 'error' => 'Neplatná akce'], 400);
}

if ($sessionId <= 0 || ($sessionExerciseId <= 0 && $legacyExerciseId <= 0)) {
    respondJson(['success' => false, 'error' => 'Neplatná data'], 400);
}

if ($action === 'replace' && $newExerciseId <= 0) {
    respondJson(['success' => false, 'error' => 'Vyberte cvik pro nahrazení'], 400);
}

if (session_status() === PHP_SESSION_ACTIVE) {
    session_write_close();
}

/** @var PDO|null $pdo */
$pdo = null;
try {
    $pdo = getDB();
} catch (Throwable $e) {
    if (function_exists('appLogDbIssue')) {
        appLogDbIssue('admin/api/update_session_exercise.php', $e);
    }
    respondJson(['success' => false, 'error' => 'Dočasný problém serveru. Zkuste to prosím znovu.'], 503);
}

if (!$pdo instanceof PDO) {
    respondJson(['success' => false, 'error' => 'Dočasný problém serveru. Zkuste to prosím znovu.'], 503);
}

try {
    $pdo->beginTransaction();

    $stmtSession = $pdo->prepare(
        'SELECT ts.id
         FROM training_sessions ts
         JOIN athletes a ON a.id = ts.athlete_id
         WHERE ts.id = ? AND a.coach_id = ?
           AND ts.completed_at IS NULL
           AND ts.deleted_by_coach_at IS NULL'
    );
    $stmtSession->execute([$sessionId, $coachId]);
    if (!$stmtSession->fetch()) {
        throw new RuntimeException('Trénink nenalezen nebo je už ukončen');
    }

    $stmtSnapshot = $pdo->prepare(
        'SELECT id, exercise_id, exercise_order, sport_type
         FROM training_session_exercises
         WHERE session_id = ? AND ' . ($sessionExerciseId > 0 ? 'id = ?' : 'exercise_id = ?') . '
         LIMIT 1'
    );
    $stmtSnapshot->execute([$sessionId, $sessionExerciseId > 0 ? $sessionExerciseId : $legacyExerciseId]);
    $snapshot = $stmtSnapshot->fetch();
    if (!$snapshot) {
        throw new RuntimeException('Cvik v tomto tréninku nenalezen');
    }
    $sessionExerciseId = (int)$snapshot['id'];
    $exerciseId = (int)($snapshot['exercise_id'] ?? 0);

    if ($action === 'replace') {
        if ($newExerciseId > 0 && $newExerciseId === $exerciseId) {
            throw new RuntimeException('Vybraný cvik je stejný jako původní');
        }

        $stmtNewExercise = $pdo->prepare(
            'SELECT id, name, sport_type, is_timed
             FROM exercises
             WHERE id = ? AND (coach_id = ? OR is_global = 1)
             LIMIT 1'
        );
        $stmtNewExercise->execute([$newExerciseId, $coachId]);
        $newExercise = $stmtNewExercise->fetch();
        if (!$newExercise) {
            throw new RuntimeException('Nový cvik nebyl nalezen');
        }

        $stmtDuplicate = $pdo->prepare(
            'SELECT id
             FROM training_session_exercises
             WHERE session_id = ? AND exercise_id = ?
             LIMIT 1'
        );
        $stmtDuplicate->execute([$sessionId, $newExerciseId]);
        if ($stmtDuplicate->fetch()) {
            throw new RuntimeException('Tento cvik už v tréninku je');
        }

        $pdo->prepare(
            'DELETE FROM session_series WHERE session_id = ? AND training_session_exercise_id = ?'
        )->execute([$sessionId, $sessionExerciseId]);

        $stmtReplace = $pdo->prepare(
            'UPDATE training_session_exercises
             SET exercise_id = ?, exercise_name = ?, sport_type = ?, is_timed = ?
             WHERE session_id = ? AND id = ?'
        );
        $stmtReplace->execute([
            $newExerciseId,
            $newExercise['name'],
            $newExercise['sport_type'] ?? 'standard',
            (int)($newExercise['is_timed'] ?? 0),
            $sessionId,
            $sessionExerciseId,
        ]);
    } else {
        $pdo->prepare(
            'DELETE FROM session_series WHERE session_id = ? AND training_session_exercise_id = ?'
        )->execute([$sessionId, $sessionExerciseId]);

        $pdo->prepare(
            'DELETE FROM training_session_exercises WHERE session_id = ? AND id = ?'
        )->execute([$sessionId, $sessionExerciseId]);

        $stmtOrder = $pdo->prepare(
            'SELECT id
             FROM training_session_exercises
             WHERE session_id = ?
             ORDER BY exercise_order ASC, id ASC'
        );
        $stmtOrder->execute([$sessionId]);
        $rows = $stmtOrder->fetchAll();
        $newOrder = 1;
        $stmtReorder = $pdo->prepare(
            'UPDATE training_session_exercises
             SET exercise_order = ?
             WHERE session_id = ? AND id = ?'
        );
        foreach ($rows as $row) {
            $stmtReorder->execute([$newOrder, $sessionId, (int)$row['id']]);
            $newOrder++;
        }
    }

    $pdo->commit();
    respondJson(['success' => true]);
} catch (Throwable $e) {
    if ($pdo->inTransaction()) {
        $pdo->rollBack();
    }
    respondJson(['success' => false, 'error' => $e->getMessage()], 400);
}
