<?php

require_once __DIR__ . '/push_reminder_templates.php';

function pushNotifyTrainingPlanSent(PDO $pdo, int $planId, int $athleteId, int $coachId): void
{
    try {
        if ($pdo->inTransaction() || $planId < 1 || $athleteId < 1 || $coachId < 1) {
            throw new LogicException('Training plan push requires a committed plan and valid recipient.');
        }

        $stmt = $pdo->prepare(
            "SELECT p.id, p.name, p.athlete_id,
                    COALESCE(NULLIF(c.name, ''), c.username) AS coach_name
             FROM training_plans p
             JOIN coaches c ON c.id = p.coach_id
             WHERE p.id = ? AND p.coach_id = ? AND p.athlete_id = ?
               AND p.is_template = 0 AND p.sent_at IS NOT NULL AND p.status IN ('active', 'completed')
             LIMIT 1"
        );
        $stmt->execute([$planId, $coachId, $athleteId]);
        $plan = $stmt->fetch(PDO::FETCH_ASSOC);
        if (!$plan) {
            throw new RuntimeException('Sent training plan or its athlete assignment was not found.');
        }

        $planName = trim((string)$plan['name']);
        $coachName = trim((string)($plan['coach_name'] ?? ''));
        $templates = pushLoadReminderTemplates($pdo);
        $title = pushRenderReminderTemplate(
            $templates['training_plan_title'],
            ['plan_name' => $planName],
            100,
            'Nový tréninkový plán'
        );
        $body = pushRenderReminderTemplate(
            $templates['training_plan_body'],
            ['coach_name' => $coachName !== '' ? $coachName : 'Trenér'],
            240,
            'Trenér vám odeslal nový tréninkový plán.'
        );
        $queued = pushEnqueueNotification(
            $pdo,
            'athlete',
            $athleteId,
            $title,
            $body,
            '/athlete_training_plan_detail.php?id=' . $planId,
            'training_plan_sent',
            'training_plans',
            'training_plan_sent:' . $planId
        );
        if ($queued > 0 && !pushDispatchAfterResponse($pdo)) {
            error_log('Training plan push is queued for the scheduled worker.');
        }
    } catch (Throwable $e) {
        error_log('Training plan push enqueue failed: ' . get_class($e) . ': ' . $e->getMessage());
    }
}

function pushTrainingPlanDeliveryAllowed(PDO $pdo, array $delivery): bool
{
    if ($delivery['notification_type'] !== 'training_plan_sent'
        || $delivery['coach_id'] !== null
        || $delivery['athlete_id'] === null
    ) {
        return false;
    }

    $targetUrl = (string)($delivery['target_url'] ?? '');
    $parts = parse_url($targetUrl);
    if (!is_array($parts) || ($parts['path'] ?? '') !== '/athlete_training_plan_detail.php') {
        return false;
    }
    parse_str((string)($parts['query'] ?? ''), $query);
    $rawPlanId = $query['id'] ?? null;
    if (!is_string($rawPlanId) || preg_match('/^[1-9][0-9]*$/D', $rawPlanId) !== 1) {
        return false;
    }
    $planId = (int)$rawPlanId;
    if ($planId < 1 || '/athlete_training_plan_detail.php?id=' . $planId !== $targetUrl) {
        return false;
    }

    $stmt = $pdo->prepare(
        "SELECT 1
         FROM training_plans
         WHERE id = ? AND athlete_id = ? AND is_template = 0
           AND sent_at IS NOT NULL AND status IN ('active', 'completed')
         LIMIT 1"
    );
    $stmt->execute([$planId, (int)$delivery['athlete_id']]);

    return $stmt->fetchColumn() !== false;
}
