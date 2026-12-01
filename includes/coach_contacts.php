<?php

function coachContactsEnsureSchema(PDO $pdo): void
{
    $columns = [
        'contact_phone' => 'VARCHAR(64)',
        'contact_website' => 'VARCHAR(500)',
        'contact_facebook' => 'VARCHAR(500)',
        'contact_instagram' => 'VARCHAR(500)',
        'contact_other' => 'VARCHAR(500)',
    ];
    $existing = $pdo->query('SHOW COLUMNS FROM coaches')->fetchAll(PDO::FETCH_COLUMN);
    foreach ($columns as $column => $type) {
        if (!in_array($column, $existing, true)) {
            $pdo->exec("ALTER TABLE coaches ADD COLUMN `$column` $type NULL");
        }
    }
}

function coachContactUrl(string $value): ?string
{
    $value = trim($value);
    if ($value === '') {
        return null;
    }
    if (!preg_match('~^[a-z][a-z0-9+.-]*://~i', $value)) {
        $value = 'https://' . $value;
    }
    $parts = parse_url($value);
    if (strlen($value) > 500 || !filter_var($value, FILTER_VALIDATE_URL) || $parts === false
        || !in_array(strtolower($parts['scheme'] ?? ''), ['http', 'https'], true)
        || isset($parts['user']) || isset($parts['pass'])) {
        throw new InvalidArgumentException('Zadejte platný odkaz začínající http:// nebo https://.');
    }
    return $value;
}

function coachContactPhone(string $value): ?string
{
    $value = trim($value);
    if ($value === '') {
        return null;
    }
    if (strlen($value) > 64 || !preg_match('/^\+?[0-9][0-9 ()\-\.]*$/D', $value)
        || strlen(preg_replace('/\D/', '', $value)) < 3) {
        throw new InvalidArgumentException('Zadejte platné telefonní číslo.');
    }
    return $value;
}

function coachContactLinks(array $coach): array
{
    $links = [];
    $phone = trim((string)($coach['contact_phone'] ?? ''));
    if ($phone !== '') {
        try {
            $phone = coachContactPhone($phone);
            $links[] = ['Telefon: ' . $phone, 'fas fa-phone', 'tel:' . preg_replace('/[^0-9+]/', '', $phone), false];
        } catch (InvalidArgumentException $e) {
            error_log('Invalid stored coach contact phone.');
        }
    }
    $email = trim((string)($coach['email'] ?? ''));
    if ($email !== '' && filter_var($email, FILTER_VALIDATE_EMAIL)) {
        $links[] = ['E-mail: ' . $email, 'fas fa-envelope', 'mailto:' . str_replace('%40', '@', rawurlencode($email)), false];
    }
    foreach ([
        'contact_website' => ['Web', 'fas fa-globe'],
        'contact_facebook' => ['Facebook', 'fab fa-facebook'],
        'contact_instagram' => ['Instagram', 'fab fa-instagram'],
        'contact_other' => ['Další sociální síť', 'fas fa-link'],
    ] as $field => [$label, $icon]) {
        $value = trim((string)($coach[$field] ?? ''));
        if ($value === '') {
            continue;
        }
        try {
            $url = coachContactUrl($value);
            $links[] = [$label, $icon, $url, true];
        } catch (InvalidArgumentException $e) {
            error_log('Invalid stored coach contact URL: ' . $field);
        }
    }
    return $links;
}

function renderCoachContacts(string $name, array $links): void
{
    ?>
    <strong><?= h($name) ?></strong>
    <span class="coach-contact-icons">
        <?php foreach ($links as [$label, $icon, $url, $external]): ?>
        <a class="d-inline-flex align-items-center justify-content-center ms-1" style="min-width:2rem;min-height:2rem" href="<?= h($url) ?>" aria-label="<?= h($label) ?>" title="<?= h($label) ?>"<?= $external ? ' target="_blank" rel="noopener noreferrer"' : '' ?>><i class="<?= h($icon) ?>" aria-hidden="true"></i></a>
        <?php endforeach; ?>
    </span>
    <?php
}
