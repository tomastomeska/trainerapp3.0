<?php

namespace PHPMailer\PHPMailer {
    function mail(string $to, string $subject, string $body, string $headers, string $params = ''): bool
    {
        $GLOBALS['emailQueueTestDeliveries'][] = ['to' => $to, 'subject' => $subject, 'body' => $body];
        return !$GLOBALS['emailQueueTestMailFailure'];
    }
}

namespace {

define('SMTP_HOST', '');
define('SMTP_FROM', 'noreply@example.test');
define('SMTP_FROM_NAME', 'TrainerApp test');
define('BASE_URL', '');
$emailQueueTestDeliveries = [];
$emailQueueTestMailFailure = false;

class EmailQueueTestPdo extends PDO
{
    public string $now = '2026-11-26 12:00:00';
    public bool $advanceOnClaim = false;

    public function __construct()
    {
        parent::__construct('sqlite::memory:');
        $this->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
        $this->setAttribute(PDO::ATTR_DEFAULT_FETCH_MODE, PDO::FETCH_ASSOC);
        $this->sqliteCreateFunction('queue_now', fn() => $this->now, 0);
        $this->exec('CREATE TABLE email_notification_jobs (
            id INTEGER PRIMARY KEY, template_key TEXT, recipient_email TEXT, subject TEXT,
            payload_json TEXT, status TEXT, attempt_count INTEGER, next_attempt_at TEXT,
            last_error TEXT, created_at TEXT DEFAULT (queue_now()), updated_at TEXT DEFAULT (queue_now()), processed_at TEXT
        )');
    }

    public function query(string $query, ?int $fetchMode = null, mixed ...$fetchModeArgs): PDOStatement|false
    {
        if ($query === "SHOW TABLES LIKE 'email_notification_jobs'") {
            return parent::query('SELECT 1');
        }
        return parent::query($query);
    }

    public function prepare(string $query, array $options = []): PDOStatement|false
    {
        if ($this->advanceOnClaim && str_contains($query, 'SET status = "processing"')) {
            $this->now = '2026-11-26 12:00:01';
            $this->advanceOnClaim = false;
        }
        $query = str_replace(
            ['DATE_SUB(NOW(), INTERVAL 5 MINUTE)', 'DATE_SUB(NOW(), INTERVAL 24 HOUR)', 'DATE_ADD(NOW(), INTERVAL ? MINUTE)', 'NOW()'],
            ["datetime(queue_now(), '-5 minutes')", "datetime(queue_now(), '-24 hours')", "datetime(queue_now(), '+' || ? || ' minutes')", 'queue_now()'],
            $query
        );
        return parent::prepare($query, $options);
    }
}

$emailQueueDb = new EmailQueueTestPdo();
function getDB(): PDO { global $emailQueueDb; return $emailQueueDb; }
require_once __DIR__ . '/../includes/functions.php';

function expectEmailQueue(bool $condition, string $message): void
{
    if (!$condition) {
        throw new RuntimeException($message);
    }
}

$insert = $emailQueueDb->prepare(
    'INSERT INTO email_notification_jobs
     (id, template_key, recipient_email, subject, payload_json, status, attempt_count, next_attempt_at, created_at, updated_at)
     VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?)'
);
$addJob = static function (int $id, string $template, string $subject, string $status, int $attempts, string $created, string $updated) use ($insert): void {
    $insert->execute([$id, $template, 'invalid-address', $subject, '{}', $status, $attempts, '2026-11-26 11:00:00', $created, $updated]);
};

$addJob(1, 'athlete_calendar_notification', 'Požadavek termínu byl zamítnut', 'pending', 0, '2026-10-01 10:00:00', '2026-10-01 10:00:00');
$addJob(2, 'athlete_calendar_notification', 'Trenér upravil termín tréninku', 'failed', 2, '2026-11-25 12:00:00', '2026-11-26 11:00:00');
$addJob(3, 'athlete_message_notification', 'Zpráva', 'pending', 0, '2026-11-25 11:59:59', '2026-11-25 11:59:59');
$addJob(4, 'unknown_test_template', 'Čerstvá notifikace', 'pending', 0, '2026-11-25 12:00:01', '2026-11-25 12:00:01');
$addJob(5, 'athlete_calendar_notification', 'Neznámý výsledek', 'processing', 1, '2026-11-26 11:00:00', '2026-11-26 11:54:59');
$addJob(6, 'athlete_calendar_notification', 'Právě odesíláno', 'processing', 1, '2026-11-26 11:00:00', '2026-11-26 11:55:01');

$filtered = processEmailNotificationQueue(20, 'athlete_calendar_notification');
expectEmailQueue($filtered === [], 'Old calendar emails must be deactivated before dispatch.');
expectEmailQueue(
    (int)$emailQueueDb->query('SELECT attempt_count FROM email_notification_jobs WHERE id = 3')->fetchColumn() === EMAIL_QUEUE_MAX_ATTEMPTS,
    'Expiry must deactivate other templates even when the worker is filtered.'
);

$remaining = processEmailNotificationQueue(20);
expectEmailQueue(array_column($remaining, 'job_id') === [4], 'Unfiltered processing must handle the remaining fresh job.');
expectEmailQueue(array_column($remaining, 'status') === ['failed'], 'Fresh jobs must reach normal processing.');

$rows = $emailQueueDb->query('SELECT id, status, attempt_count, last_error FROM email_notification_jobs ORDER BY id')->fetchAll(PDO::FETCH_UNIQUE);
foreach ([1, 2, 3] as $id) {
    expectEmailQueue($rows[$id]['status'] === 'failed' && (int)$rows[$id]['attempt_count'] === 5 && str_contains($rows[$id]['last_error'], 'vyprsela'), 'Expired jobs must be terminal and explain why.');
}
expectEmailQueue($rows[4]['status'] === 'failed' && (int)$rows[4]['attempt_count'] === 1 && str_contains($rows[4]['last_error'], 'Neznamy template'), 'Fresh jobs must retain normal retry behavior.');
expectEmailQueue($rows[5]['status'] === 'failed' && (int)$rows[5]['attempt_count'] === 5 && str_contains($rows[5]['last_error'], 'stav doruceni neni znamy'), 'Interrupted sends must not be retried blindly.');
expectEmailQueue($rows[6]['status'] === 'processing' && (int)$rows[6]['attempt_count'] === 1, 'Active sends must not be interrupted.');
expectEmailQueue(processEmailNotificationQueue(20) === [], 'Expired and interrupted jobs must not be reprocessed.');

$addJob(7, 'athlete_calendar_notification', 'Trénink byl schválen', 'pending', 0, '2026-11-25 12:00:01', '2026-11-25 12:00:01');
$emailQueueDb->advanceOnClaim = true;
$boundary = processEmailNotificationQueue(20);
expectEmailQueue($boundary === [['job_id' => 7, 'status' => 'expired', 'template' => 'athlete_calendar_notification']], 'A job crossing the 24-hour boundary after selection must expire before sending.');

$addJob(8, 'unknown_test_template', 'Odložená', 'pending', 0, '2026-11-26 11:00:00', '2026-11-26 11:00:00');
$emailQueueDb->exec("UPDATE email_notification_jobs SET next_attempt_at = '2026-11-26 13:00:00' WHERE id = 8");
$addJob(9, 'unknown_test_template', 'Historická', 'pending', 0, '2026-11-24 11:00:00', '2026-11-24 11:00:00');
$addJob(10, 'unknown_test_template', 'Nezávislá', 'pending', 0, '2026-11-26 11:00:00', '2026-11-26 11:00:00');
$manual = processEmailNotificationQueue(1, null, 8);
expectEmailQueue(count($manual) === 1 && $manual[0]['job_id'] === 8 && $manual[0]['status'] === 'failed', 'Manual sending must bypass the scheduled retry for only the selected fresh job.');
$unrelated = $emailQueueDb->query('SELECT status, attempt_count FROM email_notification_jobs WHERE id = 10')->fetch();
expectEmailQueue($unrelated['status'] === 'pending' && (int)$unrelated['attempt_count'] === 0, 'Manual sending must not process other jobs.');

expectEmailQueue(processEmailNotificationQueue(1, null, 9) === [], 'Manual sending must never dispatch an expired job.');
expectEmailQueue(processEmailNotificationQueue(1, null, 9) === [], 'An expired terminal job must stay blocked on repeated requests.');
expectEmailQueue(processEmailNotificationQueue(1, null, 5) === [], 'An interrupted send with unknown delivery must never be manually retried.');
expectEmailQueue(processEmailNotificationQueue(1, null, 6) === [], 'An in-progress job must not be manually retried.');

expectEmailQueue(cancelEmailNotificationJob(10), 'A pending job must be cancellable.');
expectEmailQueue(!cancelEmailNotificationJob(10), 'Cancellation must not be repeated.');
expectEmailQueue(!cancelEmailNotificationJob(6), 'An in-progress job must not be cancelled.');
expectEmailQueue(!cancelEmailNotificationJob(5), 'An interrupted send must not be represented as cancelled.');
expectEmailQueue(processEmailNotificationQueue(1, null, 10) === [], 'A cancelled job must not be sent manually.');
$cancelled = $emailQueueDb->query('SELECT status, attempt_count, last_error FROM email_notification_jobs WHERE id = 10')->fetch();
expectEmailQueue($cancelled['status'] === 'failed' && (int)$cancelled['attempt_count'] === EMAIL_QUEUE_MAX_ATTEMPTS && $cancelled['last_error'] === EMAIL_QUEUE_CANCELLED_ERROR, 'Cancellation must be terminal and distinguishable from failure.');

$addJob(12, 'unknown_test_template', 'Staré vypršení', 'failed', 5, '2026-11-24 11:00:00', '2026-11-24 11:00:00');
$legacyError = $emailQueueDb->prepare('UPDATE email_notification_jobs SET last_error = ? WHERE id = 12');
$legacyError->execute([EMAIL_QUEUE_LEGACY_EXPIRED_ERROR]);
expectEmailQueue(cancelEmailNotificationJob(12), 'A previously expired job must be cancellable.');
expectEmailQueue(processEmailNotificationQueue(1, null, 12) === [], 'Cancellation must prevent an expired job from being manually sent.');

$addJob(13, 'unknown_test_template', 'Již odesláno', 'done', 1, '2026-11-26 11:00:00', '2026-11-26 11:00:00');
expectEmailQueue(!cancelEmailNotificationJob(13) && processEmailNotificationQueue(1, null, 13) === [], 'A completed job must not be cancelled or resent.');

$addJob(14, 'unknown_test_template', 'Přesná hranice', 'pending', 0, '2026-11-25 12:00:01', '2026-11-25 12:00:01');
$addJob(15, 'unknown_test_template', 'Ještě platná', 'pending', 0, '2026-11-25 12:00:02', '2026-11-25 12:00:02');
$addJob(16, 'unknown_test_template', 'Již odeslaná historická', 'done', 1, '2026-10-01 11:00:00', '2026-10-01 11:00:00');
$addJob(17, 'unknown_test_template', 'Právě odesílaná historická', 'processing', 1, '2026-10-01 11:00:00', '2026-11-26 12:00:01');
for ($id = 100; $id < 160; $id++) {
    $addJob($id, 'unknown_test_template', 'Historická', $id % 2 === 0 ? 'pending' : 'failed', 0, '2026-10-01 11:00:00', '2026-10-01 11:00:00');
}
$emailQueueDb->exec("UPDATE email_notification_jobs SET next_attempt_at = '2026-12-01 12:00:00' WHERE id >= 100");
expectEmailQueue(deactivateExpiredEmailNotificationJobs() === 61, 'Bulk deactivation must cover the entire queue, including future retries and the exact 24-hour boundary.');
expectEmailQueue(deactivateExpiredEmailNotificationJobs() === 0, 'Bulk deactivation must be idempotent.');
$bulkRows = $emailQueueDb->query('SELECT id, status, attempt_count, last_error FROM email_notification_jobs WHERE id >= 14')->fetchAll(PDO::FETCH_UNIQUE);
expectEmailQueue($bulkRows[15]['status'] === 'pending' && (int)$bulkRows[15]['attempt_count'] === 0, 'Bulk deactivation must preserve fresh jobs.');
expectEmailQueue($bulkRows[16]['status'] === 'done' && $bulkRows[17]['status'] === 'processing', 'Bulk deactivation must preserve completed and in-progress jobs.');
foreach (array_merge([14], range(100, 159)) as $id) {
    expectEmailQueue($bulkRows[$id]['status'] === 'failed' && (int)$bulkRows[$id]['attempt_count'] === EMAIL_QUEUE_MAX_ATTEMPTS && $bulkRows[$id]['last_error'] === EMAIL_QUEUE_EXPIRED_ERROR, 'Deactivated jobs must be terminal with an explicit reason.');
}
expectEmailQueue(processEmailNotificationQueue(1, null, 100) === [], 'A bulk-deactivated historical job must not be manually sent.');

$addJob(18, 'athlete_calendar_notification', 'Historická čekající', 'pending', 0, '2026-10-01 11:00:00', '2026-10-01 11:00:00');
$addJob(19, 'athlete_message_notification', 'Historická odložená', 'failed', 1, '2026-10-01 11:00:00', '2026-10-01 11:00:00');
$emailQueueDb->exec("UPDATE email_notification_jobs SET next_attempt_at = '2026-12-01 12:00:00' WHERE id IN (18, 19)");
expectEmailQueue(processEmailNotificationQueue(1, 'athlete_calendar_notification') === [], 'The worker must not dispatch expired jobs scheduled for the future.');
expectEmailQueue(
    (int)$emailQueueDb->query('SELECT COUNT(*) FROM email_notification_jobs WHERE id IN (18, 19) AND status = "failed" AND attempt_count = 5')->fetchColumn() === 2,
    'The worker must deactivate all expired jobs regardless of its batch limit, template filter, or retry schedule.'
);

try {
    processEmailNotificationQueue(20, null, 0);
    throw new RuntimeException('An invalid selected job must be rejected.');
} catch (InvalidArgumentException $expected) {
}

for ($id = 30; $id < 45; $id++) {
    $addJob($id, 'athlete_calendar_notification', 'Older backlog', 'pending', 0, '2026-11-26 11:00:00', '2026-11-26 11:00:00');
}
$templates = [
    'athlete_calendar_notification' => ['athlete_name' => 'Test athlete', 'message' => 'New calendar update'],
    'athlete_message_notification' => ['athlete_name' => 'Test athlete', 'message' => 'New message'],
    'coach_message_notification' => ['coach_name' => 'Test coach', 'message_id' => 1],
    'gallery_notification' => ['recipient_name' => 'Test athlete', 'recipient_role' => 'athlete', 'post_title' => 'Test gallery'],
    'survey_notification' => ['recipient_name' => 'Test athlete', 'recipient_role' => 'athlete', 'survey_title' => 'Test survey'],
];
foreach ($templates as $template => $payload) {
    $before = count($emailQueueTestDeliveries);
    expectEmailQueue(enqueueEmailNotificationJob($template, 'recipient@example.test', 'New notification', $payload), 'New notification must be accepted.');
    $newJob = $emailQueueDb->query('SELECT id, template_key, status, attempt_count FROM email_notification_jobs ORDER BY id DESC LIMIT 1')->fetch();
    expectEmailQueue($newJob['template_key'] === $template && $newJob['status'] === 'done' && (int)$newJob['attempt_count'] === 1, 'Each supported template must be sent during enqueue, without waiting for cron.');
    expectEmailQueue(count($emailQueueTestDeliveries) === $before + 1 && $emailQueueTestDeliveries[$before]['to'] === 'recipient@example.test', 'Immediate dispatch must hand off exactly the new email.');
    expectEmailQueue(processEmailNotificationQueue(1, null, (int)$newJob['id']) === [] && count($emailQueueTestDeliveries) === $before + 1, 'The queue must not send an already delivered new notification twice.');
}
expectEmailQueue(
    (int)$emailQueueDb->query('SELECT COUNT(*) FROM email_notification_jobs WHERE id >= 30 AND id < 45 AND status = "pending" AND attempt_count = 0')->fetchColumn() === 15,
    'Immediate sending must not consume older backlog even when it exceeds the previous inline batch limit.'
);

$emailQueueTestMailFailure = true;
$before = count($emailQueueTestDeliveries);
expectEmailQueue(enqueueEmailNotificationJob('athlete_calendar_notification', 'recipient@example.test', 'Failure test', $templates['athlete_calendar_notification']), 'A failed immediate attempt must preserve the accepted queue entry.');
$failedJob = $emailQueueDb->query('SELECT id, status, attempt_count, last_error, next_attempt_at FROM email_notification_jobs ORDER BY id DESC LIMIT 1')->fetch();
expectEmailQueue($failedJob['status'] === 'failed' && (int)$failedJob['attempt_count'] === 1 && $failedJob['last_error'] !== null, 'A transport failure must be recorded explicitly for retry.');
expectEmailQueue(count($emailQueueTestDeliveries) === $before + 1 && $failedJob['next_attempt_at'] > $emailQueueDb->now, 'A transport failure must not loop or immediately retry.');
$emailQueueTestMailFailure = false;

$before = count($emailQueueTestDeliveries);
$emailQueueDb->beginTransaction();
expectEmailQueue(enqueueEmailNotificationJob('athlete_calendar_notification', 'recipient@example.test', 'Uncommitted test', $templates['athlete_calendar_notification']), 'A transactional enqueue must remain durable only if committed.');
expectEmailQueue(count($emailQueueTestDeliveries) === $before, 'An uncommitted notification must not be sent.');
try {
    processEmailNotificationQueue(1);
    throw new RuntimeException('Dispatch inside a transaction must be rejected.');
} catch (LogicException $expected) {
}
$emailQueueDb->rollBack();
expectEmailQueue(count($emailQueueTestDeliveries) === $before, 'Rolling back must not emit an email.');

echo "Email notification queue tests passed.\n";

}
