<?php

require_once __DIR__ . '/../includes/push_diary_reminders.php';

class DiaryReminderDeliveryTestPdo extends PDO
{
    public array $reminder = [];

    public function __construct() {}

    public function prepare(string $query, array $options = []): PDOStatement|false
    {
        return new DiaryReminderDeliveryTestStatement($this, $query);
    }
}

class DiaryReminderDeliveryTestStatement extends PDOStatement
{
    private DiaryReminderDeliveryTestPdo $db;
    private array $row = [];

    public function __construct(DiaryReminderDeliveryTestPdo $db, string $query)
    {
        $this->db = $db;
    }

    public function execute(?array $params = null): bool
    {
        $params = $params ?? [];
        $this->row = [];
        if ((int)($this->db->reminder['id'] ?? 0) === (int)($params[0] ?? 0)
            && (string)($this->db->reminder['owner_type'] ?? '') === (string)($params[1] ?? '')
            && (int)($this->db->reminder['owner_id'] ?? 0) === (int)($params[2] ?? 0)
        ) {
            $this->row = $this->db->reminder;
        }
        return true;
    }

    public function fetch(int $mode = PDO::FETCH_DEFAULT, mixed ...$args): mixed
    {
        return $this->row ?: false;
    }
}

function expectDiaryPush(bool $condition, string $message): void
{
    if (!$condition) {
        throw new RuntimeException($message);
    }
}

$now = new DateTimeImmutable('2030-01-02 08:00:00', new DateTimeZone('Europe/Prague'));
expectDiaryPush(
    pushDiaryReminderWindow($now) === ['2030-01-02 08:55:00', '2030-01-02 09:05:00'],
    'Diary reminders must be queued one hour before within the existing five-minute cron window.'
);

$reminder = [
    'id' => 12,
    'owner_type' => 'athlete',
    'owner_id' => 8,
    'remind_at' => '2030-01-02 09:00:00',
    'repeat_daily' => 0,
    'repeat_days' => 0,
    'completed_at' => null,
];
$db = new DiaryReminderDeliveryTestPdo();
$db->reminder = $reminder;
$delivery = [
    'coach_id' => null,
    'athlete_id' => 8,
    'target_url' => '/diary.php?focus_reminder=12&focus_at=20300102T090000',
];
expectDiaryPush(
    pushDiaryReminderDeliveryAllowed($db, $delivery),
    'An unchanged one-time reminder should allow delivery.'
);
expectDiaryPush(
    str_contains(pushDiaryReminderBody(['title' => 'Vzít si lék', 'quantity' => '1 tableta'], $reminder['remind_at']), '09:00: Vzít si lék'),
    'Reminder notification should include its scheduled time and title.'
);
$customTemplates = pushReminderTemplateDefaults();
$customTemplates['diary_title'] = 'Čas na {{title}}';
$customTemplates['diary_body'] = '{{time}} | {{title}}{{quantity}}{{location}}';
expectDiaryPush(
    pushRenderReminderTemplate(
        $customTemplates['diary_title'],
        ['title' => 'Vzít si lék', 'time' => '09:00'],
        100,
        'Připomínka z diáře'
    ) === 'Čas na Vzít si lék',
    'Diary notification title template was not rendered.'
);
expectDiaryPush(
    pushDiaryReminderBody(
        ['title' => 'Vzít si lék', 'quantity' => '1 tableta', 'location' => 'doma'],
        $reminder['remind_at'],
        $customTemplates
    ) === '09:00 | Vzít si lék (1 tableta) – doma',
    'Diary notification body template was not rendered.'
);
expectDiaryPush(
    pushNotificationInputIsValid(
        'athlete',
        8,
        'Připomínka za hodinu',
        'V 09:00: Vzít si lék',
        $delivery['target_url'],
        'diary_reminder',
        'diary_reminders',
        'diary-reminder:12:2030-01-02 09:00:00'
    ),
    'Diary reminder notification should pass standard push validation.'
);

$delivery['athlete_id'] = 9;
expectDiaryPush(!pushDiaryReminderDeliveryAllowed($db, $delivery), 'A reminder must not be delivered to a different owner.');
$delivery['athlete_id'] = 8;
$db->reminder['remind_at'] = '2030-01-02 10:00:00';
expectDiaryPush(!pushDiaryReminderDeliveryAllowed($db, $delivery), 'An edited reminder time must invalidate an old queued push.');

$db->reminder = [
    'id' => 12,
    'owner_type' => 'athlete',
    'owner_id' => 8,
    'remind_at' => '2030-01-01 09:00:00',
    'repeat_daily' => 0,
    'repeat_days' => 2,
    'completed_at' => null,
];
$delivery['target_url'] = '/diary.php?focus_reminder=12&focus_at=20300108T090000';
expectDiaryPush(pushDiaryReminderDeliveryAllowed($db, $delivery), 'A selected Tuesday recurrence should allow its scheduled occurrence.');
$db->reminder['completed_at'] = '2030-01-08 08:30:00';
expectDiaryPush(!pushDiaryReminderDeliveryAllowed($db, $delivery), 'A completed recurring occurrence must not send.');

$db->reminder['completed_at'] = null;
$db->reminder['repeat_days'] = 32;
$delivery['target_url'] = '/diary.php?focus_reminder=12&focus_at=20300105T090000';
expectDiaryPush(pushDiaryReminderDeliveryAllowed($db, $delivery), 'A selected Saturday recurrence should allow its scheduled occurrence.');
$db->reminder['repeat_days'] = 64;
$delivery['target_url'] = '/diary.php?focus_reminder=12&focus_at=20300106T090000';
expectDiaryPush(pushDiaryReminderDeliveryAllowed($db, $delivery), 'A selected Sunday recurrence should allow its scheduled occurrence.');

echo "Diary reminder timing, ownership and stale-delivery checks passed.\n";
