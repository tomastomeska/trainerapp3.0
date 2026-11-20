<?php
header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store, private');
header('X-Robots-Tag: noindex, nofollow');

function trainerAppPushCronRespond(int $status, array $response): void
{
    http_response_code($status);
    $response['cron_version'] = '2026-11-19-diagnostic-1';
    echo json_encode($response, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES);
    exit;
}

$isHttps = (!empty($_SERVER['HTTPS']) && strtolower((string)$_SERVER['HTTPS']) !== 'off')
    || (isset($_SERVER['HTTP_X_FORWARDED_PROTO'])
        && strtolower(trim((string)$_SERVER['HTTP_X_FORWARDED_PROTO'])) === 'https')
    || (isset($_SERVER['SERVER_PORT']) && (int)$_SERVER['SERVER_PORT'] === 443);

if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'GET'
    || !$isHttps
    || !is_string($_GET['secret'] ?? null)
    || preg_match('/^[a-f0-9]{64}$/D', $_GET['secret']) !== 1
) {
    trainerAppPushCronRespond(403, ['success' => false, 'error' => 'invalid_request']);
}

require_once __DIR__ . '/config/database.php';
require_once __DIR__ . '/includes/push_notifications.php';
require_once __DIR__ . '/includes/push_calendar_reminders.php';
require_once __DIR__ . '/includes/push_diary_reminders.php';

try {
    $pdo = getDB();
    $stmt = $pdo->prepare('SELECT `value` FROM app_settings WHERE `key` = ? LIMIT 1');
    $stmt->execute(['push_cron_secret']);
    $secret = $stmt->fetchColumn();
    if (!is_string($secret) || preg_match('/^[a-f0-9]{64}$/D', $secret) !== 1
        || !hash_equals($secret, $_GET['secret'])
    ) {
        trainerAppPushCronRespond(403, ['success' => false, 'error' => 'authentication_failed']);
    }
    $failedSteps = [];
    $remindersQueued = 0;
    try {
        $remindersQueued = pushQueueCalendarReminders($pdo);
    } catch (Throwable $e) {
        $failedSteps[] = 'calendar_reminders';
        error_log('Calendar reminder CRON step failed: ' . get_class($e));
    }

    $diaryRemindersQueued = 0;
    try {
        $diaryRemindersQueued = pushQueueDiaryReminders($pdo);
    } catch (Throwable $e) {
        $failedSteps[] = 'diary_reminders';
        error_log('Diary reminder CRON step failed: ' . get_class($e));
    }

    $processed = pushProcessQueue($pdo);
    $response = [
        'success' => !$failedSteps,
        'processed' => $processed,
        'reminders_queued' => $remindersQueued,
        'diary_reminders_queued' => $diaryRemindersQueued,
        'failed_steps' => $failedSteps,
    ];
    trainerAppPushCronRespond(
        $failedSteps ? 503 : 200,
        $failedSteps ? array_merge($response, ['error' => 'reminder_queue_failed']) : $response
    );
} catch (Throwable $e) {
    error_log('Push cron failed: ' . get_class($e));
    trainerAppPushCronRespond(503, ['success' => false, 'error' => 'internal_error']);
}
