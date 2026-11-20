<?php

require_once __DIR__ . '/../includes/push_calendar_reminders.php';

class CalendarReminderTestPdo extends PDO
{
    public array $events = [];
    public array $athletes = [7 => 5, 8 => 5];
    public array $devices = ['coach:5' => [11], 'athlete:7' => [21], 'athlete:8' => [22]];
    public array $disabled = ['athlete:8:calendar_reminders' => true];
    public array $logs = [];
    public array $queue = [];
    public ?string $templatesJson = null;
    public int $lastId = 0;
    public bool $transaction = false;

    public function __construct() {}
    public function inTransaction(): bool { return $this->transaction; }
    public function beginTransaction(): bool { $this->transaction = true; return true; }
    public function commit(): bool { $this->transaction = false; return true; }
    public function rollBack(): bool { $this->transaction = false; return true; }
    public function exec(string $statement): int|false { return 0; }
    public function lastInsertId(?string $name = null): string|false { return (string)$this->lastId; }
    public function prepare(string $query, array $options = []): PDOStatement|false
    {
        return new CalendarReminderTestStatement($this, $query);
    }
}

class CalendarReminderTestStatement extends PDOStatement
{
    private CalendarReminderTestPdo $db;
    private string $sql;
    private array $rows = [];
    private int $position = 0;
    private int $affected = 0;
    private mixed $column = false;

    public function __construct(CalendarReminderTestPdo $db, string $sql) { $this->db = $db; $this->sql = $sql; }
    public function execute(?array $params = null): bool
    {
        $params = $params ?? [];
        $this->rows = [];
        $this->position = 0;
        $this->affected = 0;
        $this->column = false;
        if (str_starts_with($this->sql, 'SELECT e.id')) {
            foreach ($this->db->events as $event) {
                if ($event['approval_status'] === 'approved'
                    && $event['starts_at'] >= $params[0] && $event['starts_at'] <= $params[1]) {
                    $this->rows[] = $event;
                }
            }
        } elseif (str_contains($this->sql, 'SELECT enabled FROM push_notification_settings')) {
            $role = str_contains($this->sql, 'coach_id = ?') ? 'coach' : 'athlete';
            $key = $role . ':' . $params[0] . ':' . $params[1];
            $this->column = isset($this->db->disabled[$key]) ? 0 : false;
        } elseif (str_contains($this->sql, 'SELECT `value` FROM app_settings')) {
            $this->column = $this->db->templatesJson === null ? false : $this->db->templatesJson;
        } elseif (str_contains($this->sql, 'SELECT id FROM push_subscriptions')) {
            $role = str_contains($this->sql, 'coach_id = ?') ? 'coach' : 'athlete';
            $this->rows = array_map(static fn(int $id): array => ['id' => $id], $this->db->devices[$role . ':' . $params[0]] ?? []);
        } elseif (str_starts_with($this->sql, 'SELECT 1 FROM athletes')) {
            $this->column = (($this->db->athletes[(int)$params[0]] ?? 0) === (int)$params[1]) ? 1 : false;
        } elseif (str_starts_with($this->sql, 'INSERT INTO push_notification_logs')) {
            $key = $params[0];
            if (!isset($this->db->logs[$key])) {
                $this->db->logs[$key] = ['id' => count($this->db->logs) + 1, 'params' => $params];
            }
            $this->db->lastId = $this->db->logs[$key]['id'];
        } elseif (str_starts_with($this->sql, 'INSERT INTO push_delivery_queue')) {
            $logId = (int)$params[0];
            if (!isset($this->db->queue[$logId])) {
                $this->db->queue[$logId] = $params;
                $this->affected = 1;
            }
        } elseif (str_starts_with($this->sql, 'SELECT 1 FROM coach_calendar_events')) {
            $eventId = (int)$params[0];
            $this->column = false;
            foreach ($this->db->events as $event) {
                $matches = (int)$event['id'] === $eventId
                    && $event['approval_status'] === 'approved'
                    && $event['starts_at'] === $params[count($params) - 1];
                if ($matches && str_contains($this->sql, 'coach_id = ?')) {
                    $matches = (int)$event['coach_id'] === (int)$params[1];
                } elseif ($matches) {
                    $matches = (int)($event['athlete_id'] ?? 0) === (int)$params[1]
                        || (int)($event['second_athlete_id'] ?? 0) === (int)$params[2];
                }
                if ($matches) {
                    $this->column = 1;
                    break;
                }
            }
        } else {
            throw new RuntimeException('Unexpected SQL in calendar reminder test: ' . $this->sql);
        }
        return true;
    }
    public function fetchAll(int $mode = PDO::FETCH_DEFAULT, mixed ...$args): array { return $this->rows; }
    public function fetchColumn(int $column = 0): mixed
    {
        if ($this->column !== false) {
            $value = $this->column;
            $this->column = false;
            return $value;
        }
        if (isset($this->rows[$this->position])) {
            return $this->rows[$this->position++]['id'];
        }
        return false;
    }
    public function rowCount(): int { return $this->affected; }
}

function expectCalendarReminder(bool $condition, string $message): void
{
    if (!$condition) {
        throw new RuntimeException($message);
    }
}

$now = new DateTimeImmutable('2030-01-02 08:00:00', new DateTimeZone('Europe/Prague'));
$db = new CalendarReminderTestPdo();
$makeEvent = static function (int $id, string $offset, string $status = 'approved', ?int $athleteId = 7, ?int $secondAthleteId = null): array {
    $start = (new DateTimeImmutable('2030-01-02 08:00:00', new DateTimeZone('Europe/Prague')))->modify($offset);
    return [
        'id' => $id, 'coach_id' => 5, 'athlete_id' => $athleteId, 'second_athlete_id' => $secondAthleteId,
        'custom_title' => null, 'location' => 'Tělocvična', 'starts_at' => $start->format('Y-m-d H:i:s'),
        'approval_status' => $status, 'first_name' => 'Jana', 'last_name' => 'Nová',
        'second_first_name' => $secondAthleteId ? 'Petr' : null, 'second_last_name' => $secondAthleteId ? 'Malý' : null,
    ];
};
$db->events = [
    $makeEvent(100, '+60 minutes'),
    $makeEvent(101, '+65 minutes', 'approved', 7, 8),
    $makeEvent(102, '+60 minutes', 'pending'),
    $makeEvent(103, '+70 minutes'),
    $makeEvent(104, '+60 minutes', 'approved', null),
    $makeEvent(105, '+55 minutes'),
];
$storedTemplates = pushReminderTemplateDefaults();
$storedTemplates['calendar_title'] = 'Za hodinu';
$db->templatesJson = json_encode($storedTemplates, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE);

$start = $now->modify('+60 minutes');
$expectedWindow = pushCalendarReminderWindow($now);
expectCalendarReminder($expectedWindow === ['2030-01-02 08:55:00', '2030-01-02 09:05:00'], 'Reminder window must match the configured five-minute cron cadence.');
$expectedBodies = pushCalendarReminderBodies($db->events[0]);
expectCalendarReminder($expectedBodies['athlete'] === 'Váš trénink dnes začíná v 09:00. Místo: Tělocvična.', 'Athlete reminder text is incorrect.');
expectCalendarReminder(str_contains($expectedBodies['coach'], 'Jana Nová'), 'Coach reminder must include the athlete name.');
$customTemplates = pushReminderTemplateDefaults();
$customTemplates['calendar_title'] = 'Za chvíli: {{title}}';
$customTemplates['calendar_athlete_body'] = '{{time}} — {{title}} / {{location}}';
$customBodies = pushCalendarReminderBodies($db->events[0], $customTemplates);
expectCalendarReminder($customBodies['title'] === 'Za chvíli: trénink', 'Calendar notification title template was not rendered.');
expectCalendarReminder($customBodies['athlete'] === '09:00 — trénink / Tělocvična', 'Athlete calendar template was not rendered.');
$pairedBodies = pushCalendarReminderBodies($db->events[1]);
expectCalendarReminder(str_contains($pairedBodies['coach'], 'Jana Nová a Petr Malý'), 'Coach reminder must name both participants in a paired event.');
expectCalendarReminder(str_contains(pushCalendarReminderBodies($db->events[4])['coach'], 'začíná událost'), 'Coach-only calendar entries must still receive a reminder.');

expectCalendarReminder(pushQueueCalendarReminders($db, $now) === 7, 'Approved reminders should queue for coaches and enabled participating athletes.');
expectCalendarReminder(count($db->queue) === 7, 'Pending and out-of-window events must not queue reminders.');
$queued = array_values($db->queue);
expectCalendarReminder($queued[0][1] === 'calendar_reminders', 'Reminder must use its dedicated preference category.');
expectCalendarReminder($queued[0][2] === $expectedBodies['coach'], 'Coach queue body is incorrect.');
$coachLog = array_values(array_filter(array_map(
    static fn(array $log): array => $log['params'],
    array_values($db->logs)
), static fn(array $params): bool => $params[2] === null))[0];
expectCalendarReminder(
    str_contains($coachLog[6], 'focus_event=100') && str_contains($coachLog[6], 'focus_start=20300102T090000'),
    'Reminder target must focus the correct calendar event and scheduled start.'
);
expectCalendarReminder($coachLog[5] === 'Za hodinu', 'The worker must use the saved calendar notification title.');
pushQueueCalendarReminders($db, $now);
expectCalendarReminder(count($db->queue) === 7, 'Repeated cron runs must not duplicate reminders.');

$delivery = [
    'coach_id' => null, 'athlete_id' => 7,
    'target_url' => '/athlete_calendar.php?focus_date=2030-01-02&focus_event=100&focus_start=20300102T090000',
];
expectCalendarReminder(pushCalendarReminderDeliveryAllowed($db, $delivery), 'An unchanged approved event should still permit its queued reminder.');
$coachDelivery = [
    'coach_id' => 5, 'athlete_id' => null,
    'target_url' => '/calendar.php?tab=week&focus_date=2030-01-02&focus_event=100&focus_start=20300102T090000',
];
expectCalendarReminder(pushCalendarReminderDeliveryAllowed($db, $coachDelivery), 'An unchanged approved event should permit its coach reminder.');
$db->events[0]['starts_at'] = $start->modify('+15 minutes')->format('Y-m-d H:i:s');
expectCalendarReminder(!pushCalendarReminderDeliveryAllowed($db, $delivery), 'A rescheduled event must not send its obsolete reminder.');
$db->events[0]['starts_at'] = $start->format('Y-m-d H:i:s');
$db->events[0]['approval_status'] = 'cancelled';
expectCalendarReminder(!pushCalendarReminderDeliveryAllowed($db, $delivery), 'A cancelled event must not send its queued reminder.');

echo "Calendar reminder window, routing, preferences, deduplication and stale-event checks passed.\n";
