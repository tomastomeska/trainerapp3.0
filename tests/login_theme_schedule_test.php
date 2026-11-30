<?php
declare(strict_types=1);

require_once __DIR__ . '/../includes/login_theme.php';

if (normalizeLoginThemeAnnualDate('24.12.') !== '12-24') {
    throw new RuntimeException('Annual dates must normalize to month-day values.');
}
if (normalizeLoginThemeAnnualDate('31.04.') !== null || normalizeLoginThemeAnnualDate('not-a-date') !== null) {
    throw new RuntimeException('Invalid annual dates must be rejected.');
}

if (!loginThemeDateIsInRange('12-24', '12-24', '01-02')
    || !loginThemeDateIsInRange('01-02', '12-24', '01-02')
    || loginThemeDateIsInRange('01-03', '12-24', '01-02')) {
    throw new RuntimeException('Annual date ranges must include both bounds and support year transitions.');
}

if (!loginThemeAnnualPeriodsOverlap('12-24', '01-02', '12-31', '01-01')
    || loginThemeAnnualPeriodsOverlap('12-24', '12-30', '12-31', '01-02')) {
    throw new RuntimeException('Annual period overlap checks must handle year transitions and non-overlapping ranges.');
}

$schedule = [
    'christmas' => ['enabled' => true, 'start' => '12-24', 'end' => '01-02'],
    'new_year' => ['enabled' => true, 'start' => '01-03', 'end' => '01-05'],
    'easter' => ['enabled' => true, 'start' => '04-01', 'end' => '04-03'],
    'valentines' => ['enabled' => true, 'start' => '02-14', 'end' => '02-14'],
    'spring' => ['enabled' => true, 'start' => '05-01', 'end' => '05-31'],
    'summer' => ['enabled' => true, 'start' => '06-01', 'end' => '08-31'],
    'autumn' => ['enabled' => true, 'start' => '10-25', 'end' => '10-31'],
];
if (getActiveLoginTheme($schedule, new DateTimeImmutable('2026-12-25')) !== 'christmas'
    || getActiveLoginTheme($schedule, new DateTimeImmutable('2026-01-04')) !== 'new_year'
    || getActiveLoginTheme($schedule, new DateTimeImmutable('2026-02-14')) !== 'valentines'
    || getActiveLoginTheme($schedule, new DateTimeImmutable('2026-04-02')) !== 'easter'
    || getActiveLoginTheme($schedule, new DateTimeImmutable('2026-05-15')) !== 'spring'
    || getActiveLoginTheme($schedule, new DateTimeImmutable('2026-06-15')) !== 'summer'
    || getActiveLoginTheme($schedule, new DateTimeImmutable('2026-10-31')) !== 'autumn'
    || getActiveLoginTheme($schedule, new DateTimeImmutable('2026-01-08')) !== 'default'
    || array_values(loginThemeOptions()) !== ['Výchozí vzhled', 'Vánoce', 'Nový rok', 'Velikonoce', 'Valentýn', 'Jaro', 'Léto', 'Halloween']) {
    throw new RuntimeException('Only enabled themes within their annual range may replace the default appearance.');
}

echo "Login theme schedule checks passed.\n";
