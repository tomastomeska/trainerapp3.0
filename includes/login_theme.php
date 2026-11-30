<?php

function loginThemeOptions(): array
{
    return [
        'default' => 'Výchozí vzhled',
        'christmas' => 'Vánoce',
        'new_year' => 'Nový rok',
        'easter' => 'Velikonoce',
        'valentines' => 'Valentýn',
        'spring' => 'Jaro',
        'summer' => 'Léto',
        'autumn' => 'Halloween',
    ];
}

function normalizeLoginThemeAnnualDate(string $value): ?string
{
    if (preg_match('/^(\d{1,2})\.(\d{1,2})\.?$/', trim($value), $matches) !== 1) {
        return null;
    }

    $day = (int)$matches[1];
    $month = (int)$matches[2];
    if (!checkdate($month, $day, 2000)) {
        return null;
    }

    return sprintf('%02d-%02d', $month, $day);
}

function formatLoginThemeAnnualDate(string $value): string
{
    if (!preg_match('/^(\d{2})-(\d{2})$/', $value, $matches)
        || !checkdate((int)$matches[1], (int)$matches[2], 2000)) {
        return '';
    }

    return sprintf('%02d.%02d.', (int)$matches[2], (int)$matches[1]);
}

function isLoginThemeAnnualDate(string $value): bool
{
    return preg_match('/^\d{2}-\d{2}$/', $value) === 1
        && checkdate((int)substr($value, 0, 2), (int)substr($value, 3, 2), 2000);
}

function loginThemeDateIsInRange(string $date, string $start, string $end): bool
{
    if (!isLoginThemeAnnualDate($date) || !isLoginThemeAnnualDate($start) || !isLoginThemeAnnualDate($end)) {
        return false;
    }

    if ($start <= $end) {
        return $date >= $start && $date <= $end;
    }

    return $date >= $start || $date <= $end;
}

function loginThemeAnnualDayNumber(string $value): ?int
{
    if (!isLoginThemeAnnualDate($value)) {
        return null;
    }

    $date = DateTimeImmutable::createFromFormat('!Y-m-d', '2000-' . $value);
    return $date ? (int)$date->format('z') : null;
}

function loginThemeAnnualPeriodsOverlap(string $startA, string $endA, string $startB, string $endB): bool
{
    $startDayA = loginThemeAnnualDayNumber($startA);
    $endDayA = loginThemeAnnualDayNumber($endA);
    $startDayB = loginThemeAnnualDayNumber($startB);
    $endDayB = loginThemeAnnualDayNumber($endB);

    if ($startDayA === null || $endDayA === null || $startDayB === null || $endDayB === null) {
        return false;
    }

    $toSegments = static function (int $start, int $end): array {
        return $start <= $end
            ? [[$start, $end]]
            : [[$start, 365], [0, $end]];
    };

    foreach ($toSegments($startDayA, $endDayA) as [$segmentStartA, $segmentEndA]) {
        foreach ($toSegments($startDayB, $endDayB) as [$segmentStartB, $segmentEndB]) {
            if ($segmentStartA <= $segmentEndB && $segmentStartB <= $segmentEndA) {
                return true;
            }
        }
    }

    return false;
}

function getActiveLoginTheme(array $schedule, ?DateTimeImmutable $date = null): string
{
    $dateValue = ($date ?? new DateTimeImmutable('now'))->format('m-d');

    foreach (loginThemeOptions() as $theme => $_label) {
        if ($theme === 'default') {
            continue;
        }

        $period = $schedule[$theme] ?? null;
        if (!is_array($period) || empty($period['enabled'])) {
            continue;
        }

        $start = (string)($period['start'] ?? '');
        $end = (string)($period['end'] ?? '');
        if (loginThemeDateIsInRange($dateValue, $start, $end)) {
            return $theme;
        }
    }

    return 'default';
}
