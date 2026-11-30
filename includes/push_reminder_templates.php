<?php

function pushReminderTemplateDefaults(): array
{
    return [
        'diary_title' => 'Připomínka z diáře',
        'diary_body' => 'V {{time}}: {{title}}{{quantity}}{{location}}',
        'calendar_title' => 'TrainerApp',
        'calendar_athlete_body' => 'Váš {{title}} dnes začíná v {{time}}. Místo: {{location}}.',
        'calendar_coach_body' => 'V {{time}} začíná {{title}}{{participants_clause}}. Místo: {{location}}.',
        'calendar_event_title' => 'TrainerApp',
        'calendar_request_received' => '{{athlete_prefix}}Nová žádost o termín. {{date_label}}: {{date_time}}. Místo: {{location}}.',
        'calendar_request_changed' => '{{athlete_prefix}}Změna žádosti o termín. {{date_label}}: {{date_time}}. Místo: {{location}}.',
        'calendar_request_cancelled' => '{{athlete_prefix}}Žádost o termín byla zrušena. {{date_label}}: {{date_time}}. Místo: {{location}}.',
        'calendar_participation_cancelled' => '{{athlete_prefix}}Účast na termínu byla zrušena. {{date_label}}: {{date_time}}. Místo: {{location}}.',
        'calendar_event_created' => 'Trenér vám naplánoval termín. {{date_label}}: {{date_time}}. Místo: {{location}}.',
        'calendar_event_changed' => 'Trenér upravil váš termín. {{date_label}}: {{date_time}}. Místo: {{location}}.',
        'calendar_event_approved' => 'Trenér schválil váš požadavek na termín. {{date_label}}: {{date_time}}. Místo: {{location}}.',
        'calendar_event_cancelled' => 'Trenér zrušil váš termín. {{date_label}}: {{date_time}}. Místo: {{location}}.',
        'calendar_event_rejected' => 'Trenér zamítl váš požadavek na termín. {{date_label}}: {{date_time}}. Místo: {{location}}.',
        'video_coach_athlete_body' => '{{coach_name}} sdílel video: {{video_title}}',
        'video_admin_athlete_body' => 'Nové video od administrátora: {{video_title}}',
        'video_admin_coach_body' => 'Nové video od administrátora: {{video_title}}',
        'training_plan_title' => 'Nový plán: {{plan_name}}',
        'training_plan_body' => 'Trenér {{coach_name}} vám odeslal tréninkový plán. Otevřete Tréninkové plány v TrainerApp.',
    ];
}

function pushReminderTemplateAllowedVariables(): array
{
    return [
        'diary_title' => ['title', 'time'],
        'diary_body' => ['time', 'title', 'quantity', 'location'],
        'calendar_title' => ['title', 'time'],
        'calendar_athlete_body' => ['time', 'title', 'location'],
        'calendar_coach_body' => ['time', 'title', 'participants_clause', 'location'],
        'calendar_event_title' => ['event_type'],
        'calendar_request_received' => ['athlete_prefix', 'date_label', 'date_time', 'location'],
        'calendar_request_changed' => ['athlete_prefix', 'date_label', 'date_time', 'location'],
        'calendar_request_cancelled' => ['athlete_prefix', 'date_label', 'date_time', 'location'],
        'calendar_participation_cancelled' => ['athlete_prefix', 'date_label', 'date_time', 'location'],
        'calendar_event_created' => ['date_label', 'date_time', 'location'],
        'calendar_event_changed' => ['date_label', 'date_time', 'location'],
        'calendar_event_approved' => ['date_label', 'date_time', 'location'],
        'calendar_event_cancelled' => ['date_label', 'date_time', 'location'],
        'calendar_event_rejected' => ['date_label', 'date_time', 'location'],
        'video_coach_athlete_body' => ['coach_name', 'video_title'],
        'video_admin_athlete_body' => ['video_title'],
        'video_admin_coach_body' => ['video_title'],
        'training_plan_title' => ['plan_name'],
        'training_plan_body' => ['coach_name'],
    ];
}

function pushValidateReminderTemplates(array $templates): array
{
    $defaults = pushReminderTemplateDefaults();
    $allowedVariables = pushReminderTemplateAllowedVariables();
    $unknownKeys = array_diff(array_keys($templates), array_keys($defaults));
    if ($unknownKeys !== []) {
        throw new InvalidArgumentException('Neznámé pole šablony push oznámení.');
    }

    $validated = [];
    foreach ($defaults as $key => $_default) {
        $value = $templates[$key] ?? null;
        if (!is_string($value) || preg_match('//u', $value) !== 1) {
            throw new InvalidArgumentException('Všechna pole šablon musí obsahovat platný text.');
        }
        $value = trim((string)preg_replace('/[\x00-\x1f\x7f]+/u', ' ', $value));
        if ($value === '' || mb_strlen($value, 'UTF-8') > 500) {
            throw new InvalidArgumentException('Každá šablona musí mít 1 až 500 znaků.');
        }

        preg_match_all('/{{([a-z_]+)}}/', $value, $matches);
        $unparsed = (string)preg_replace('/{{[a-z_]+}}/', '', $value);
        if (str_contains($unparsed, '{{') || str_contains($unparsed, '}}')) {
            throw new InvalidArgumentException('Zástupné proměnné musí být zapsány ve tvaru {{proměnná}}.');
        }
        foreach (array_unique($matches[1]) as $variable) {
            if (!in_array($variable, $allowedVariables[$key], true)) {
                throw new InvalidArgumentException('Šablona obsahuje nepovolenou proměnnou {{' . $variable . '}}.');
            }
        }
        $validated[$key] = $value;
    }

    return $validated;
}

function pushLoadReminderTemplates(PDO $pdo): array
{
    $stmt = $pdo->prepare('SELECT `value` FROM app_settings WHERE `key` = ? LIMIT 1');
    $stmt->execute(['push_reminder_templates']);
    $stored = $stmt->fetchColumn();
    if ($stored === false) {
        return pushReminderTemplateDefaults();
    }
    if (!is_string($stored)) {
        throw new RuntimeException('Push reminder templates setting is invalid.');
    }

    try {
        $decoded = json_decode($stored, false, 16, JSON_THROW_ON_ERROR);
    } catch (JsonException $e) {
        throw new RuntimeException('Push reminder templates setting contains invalid JSON.', 0, $e);
    }
    if (!is_object($decoded)) {
        throw new RuntimeException('Push reminder templates setting must be an object.');
    }

    return pushValidateReminderTemplates(array_replace(
        pushReminderTemplateDefaults(),
        get_object_vars($decoded)
    ));
}

function pushSaveReminderTemplates(PDO $pdo, array $templates): array
{
    $validated = pushValidateReminderTemplates($templates);
    $json = json_encode($validated, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    $stmt = $pdo->prepare(
        'INSERT INTO app_settings (`key`, `value`) VALUES (?, ?)
         ON DUPLICATE KEY UPDATE `value` = VALUES(`value`)'
    );
    $stmt->execute(['push_reminder_templates', $json]);
    return $validated;
}

function pushRenderReminderTemplate(string $template, array $variables, int $limit, string $fallback): string
{
    $replacements = [];
    foreach ($variables as $name => $value) {
        $replacements['{{' . $name . '}}'] = (string)$value;
    }
    $text = strtr($template, $replacements);
    if (preg_match('//u', $text) !== 1) {
        $text = '';
    }
    $text = trim((string)preg_replace('/[\x00-\x1f\x7f]+/u', ' ', $text));
    if ($text === '') {
        $text = $fallback;
    }
    if (mb_strlen($text, 'UTF-8') > $limit) {
        $text = mb_substr($text, 0, $limit - 1, 'UTF-8') . '…';
    }
    return $text;
}
