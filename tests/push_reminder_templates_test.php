<?php

require_once __DIR__ . '/../includes/push_reminder_templates.php';

class ReminderTemplateTestPdo extends PDO
{
    public ?string $storedValue = null;

    public function __construct() {}

    public function prepare(string $query, array $options = []): PDOStatement|false
    {
        return new ReminderTemplateTestStatement($this, $query);
    }
}

class ReminderTemplateTestStatement extends PDOStatement
{
    private ReminderTemplateTestPdo $db;
    private string $query;
    private mixed $value = false;

    public function __construct(ReminderTemplateTestPdo $db, string $query)
    {
        $this->db = $db;
        $this->query = $query;
    }

    public function execute(?array $params = null): bool
    {
        $params = $params ?? [];
        if (str_starts_with($this->query, 'SELECT `value` FROM app_settings')) {
            $this->value = $this->db->storedValue ?? false;
        } elseif (str_starts_with($this->query, 'INSERT INTO app_settings')) {
            $this->db->storedValue = (string)($params[1] ?? '');
        } else {
            throw new RuntimeException('Unexpected SQL in reminder template test.');
        }
        return true;
    }

    public function fetchColumn(int $column = 0): mixed
    {
        return $this->value;
    }
}

function expectReminderTemplate(bool $condition, string $message): void
{
    if (!$condition) {
        throw new RuntimeException($message);
    }
}

$pdo = new ReminderTemplateTestPdo();
$defaults = pushReminderTemplateDefaults();
expectReminderTemplate(
    pushLoadReminderTemplates($pdo) === $defaults,
    'Missing admin settings must use the built-in reminder templates.'
);

$custom = $defaults;
$custom['diary_title'] = 'Čas na {{title}}';
$custom['video_admin_athlete_body'] = 'Administrátor sdílí: {{video_title}}';
$custom['training_plan_title'] = 'Novinka: {{plan_name}}';
$custom['training_plan_body'] = '{{coach_name}} posílá plán';
$saved = pushSaveReminderTemplates($pdo, $custom);
expectReminderTemplate($saved === $custom, 'Saving valid reminder, video, and training plan templates should preserve their text.');
expectReminderTemplate(
    pushLoadReminderTemplates($pdo) === $custom,
    'Saved reminder and video templates should be loaded for the notification worker.'
);
expectReminderTemplate(
    pushRenderReminderTemplate($custom['video_admin_athlete_body'], ['video_title' => 'Ukázka'], 240, 'Video') === 'Administrátor sdílí: Ukázka',
    'Video templates must render their supported placeholders.'
);
expectReminderTemplate(
    pushRenderReminderTemplate($custom['training_plan_title'], ['plan_name' => 'Síla'], 100, 'Plán') === 'Novinka: Síla',
    'Training plan titles must render their supported placeholders.'
);
expectReminderTemplate(
    pushRenderReminderTemplate($custom['training_plan_body'], ['coach_name' => 'Trenér'], 240, 'Plán') === 'Trenér posílá plán',
    'Training plan bodies must render their supported placeholders.'
);

$invalid = $custom;
$invalid['calendar_coach_body'] = 'V {{time}} s {{unknown}}';
$rejected = false;
try {
    pushValidateReminderTemplates($invalid);
} catch (InvalidArgumentException $e) {
    $rejected = true;
}
expectReminderTemplate($rejected, 'Unknown template placeholders must be rejected.');

echo "Push reminder template validation and persistence checks passed.\n";
