<?php
// ============================================================
// includes/training_plan_schema.php
// Schéma a sdílené helpery modulu Tréninkové plány.
// ============================================================

const TRAINING_PLAN_STATUSES = [
    'draft'     => 'Rozpracovaný',
    'active'    => 'Aktivní',
    'completed' => 'Dokončený',
    'archived'  => 'Archivovaný',
];

const TRAINING_PLAN_COMPLETION_SECTIONS = [
    'basics'       => 'Základní údaje',
    'intro'        => 'Úvodní text',
    'supplements'  => 'Suplementace',
    'nutrition'    => 'Výživa',
    'regeneration' => 'Regenerace a spánek',
    'warnings'     => 'Upozornění',
    'final'        => 'Závěrečné hodnocení',
    'signature'    => 'Podpis trenéra',
];

const TRAINING_PLAN_DAY_NAMES = [
    1 => 'Pondělí',
    2 => 'Úterý',
    3 => 'Středa',
    4 => 'Čtvrtek',
    5 => 'Pátek',
    6 => 'Sobota',
    7 => 'Neděle',
];

function trainingPlanStatusLabel(string $status): string
{
    return TRAINING_PLAN_STATUSES[$status] ?? $status;
}

function trainingPlanStatusBadgeClass(string $status): string
{
    switch ($status) {
        case 'active':    return 'bg-success';
        case 'completed': return 'bg-primary';
        case 'archived':  return 'bg-secondary';
        default:          return 'bg-warning text-dark';
    }
}

function trainingPlanPeriodCategory(?string $validFrom, ?string $validTo, ?string $today = null): string
{
    $today = $today ?? date('Y-m-d');
    if ($validTo !== null && $validTo !== '' && preg_match('/^\d{4}-\d{2}-\d{2}$/', $validTo) && $validTo < $today) {
        return 'past';
    }
    if ($validFrom !== null && $validFrom !== '' && preg_match('/^\d{4}-\d{2}-\d{2}$/', $validFrom) && $validFrom > $today) {
        return 'future';
    }

    return 'current';
}

function trainingPlanAthleteCardStatus(int $currentPlanCount, int $futurePlanCount): string
{
    if ($currentPlanCount > 0) {
        return 'active';
    }
    if ($futurePlanCount > 0) {
        return 'future';
    }

    return 'none';
}

function trainingPlanCompletionState(?string $completionJson): array
{
    $decoded = json_decode((string)$completionJson, true);
    $decoded = is_array($decoded) ? $decoded : [];
    $state = [];
    foreach (TRAINING_PLAN_COMPLETION_SECTIONS as $sectionId => $_label) {
        $state[$sectionId] = ($decoded[$sectionId] ?? false) === true;
    }

    return $state;
}

function trainingPlanCompletionProgress(?string $completionJson, int $completedWeeks = 0, int $totalWeeks = 0): int
{
    $state = trainingPlanCompletionState($completionJson);
    $totalWeeks = max(0, $totalWeeks);
    $completedWeeks = max(0, min($completedWeeks, $totalWeeks));
    $completed = count(array_filter($state)) + $completedWeeks;
    $total = count(TRAINING_PLAN_COMPLETION_SECTIONS) + $totalWeeks;

    if ($total === 0) {
        return 0;
    }

    return $completed < $total ? min(99, (int)round(($completed / $total) * 100)) : 100;
}

function trainingPlanListStatus(array $plan, int $completionPercent): string
{
    $status = (string)($plan['status'] ?? '');
    if (empty($plan['sent_at']) && in_array($status, ['draft', 'active', 'completed'], true)) {
        return $completionPercent >= 100 ? 'ready' : 'draft';
    }

    return $status;
}

function trainingPlanHasExternalRecipient(array $plan): bool
{
    if ((int)($plan['athlete_id'] ?? 0) > 0) {
        return false;
    }

    foreach (['athlete_first_name', 'athlete_last_name', 'athlete_email', 'athlete_phone'] as $field) {
        if (trim((string)($plan[$field] ?? '')) !== '') {
            return true;
        }
    }

    return false;
}

function trainingPlanListCategory(array $plan): string
{
    if ((int)($plan['athlete_id'] ?? 0) > 0) {
        return 'registered';
    }

    return trainingPlanHasExternalRecipient($plan) ? 'external' : 'library';
}

function trainingPlanDashboardGroup(array $plan, ?string $today = null): ?string
{
    $status = (string)($plan['status'] ?? '');
    if (!in_array($status, ['draft', 'active'], true)) {
        return null;
    }

    if (empty($plan['sent_at'])) {
        return 'preparation';
    }

    $period = trainingPlanPeriodCategory(
        isset($plan['valid_from']) ? (string)$plan['valid_from'] : null,
        isset($plan['valid_to']) ? (string)$plan['valid_to'] : null,
        $today
    );
    if ($status === 'active' && $period === 'future') {
        return 'future';
    }
    if ($status === 'active' && $period === 'current') {
        return 'active_sent';
    }

    return null;
}

function trainingPlanAthleteUnlockDate(array $plan): ?string
{
    $validFrom = (string)($plan['valid_from'] ?? '');
    if ($validFrom === '') {
        return null;
    }
    $start = DateTimeImmutable::createFromFormat('!Y-m-d', $validFrom);
    if (!$start || $start->format('Y-m-d') !== $validFrom) {
        return null;
    }

    return $start->modify('-7 days')->format('Y-m-d');
}

function trainingPlanAthleteCanView(array $plan, ?string $today = null): bool
{
    if (
        empty($plan['sent_at'])
        || !in_array((string)($plan['status'] ?? ''), ['active', 'completed'], true)
        || (int)($plan['is_template'] ?? 0) === 1
        || trainingPlanCompletionProgress(
            isset($plan['completion_json']) ? (string)$plan['completion_json'] : null,
            (int)($plan['completed_week_count'] ?? 0),
            (int)($plan['week_count'] ?? 0)
        ) < 100
    ) {
        return false;
    }

    $unlockDate = trainingPlanAthleteUnlockDate($plan);
    if ($unlockDate === null) {
        return empty($plan['valid_from']);
    }

    return ($today ?? date('Y-m-d')) >= $unlockDate;
}

function trainingPlanFormatDateLabel(?string $date): string
{
    if ($date === null || $date === '') {
        return '';
    }
    $parsed = DateTimeImmutable::createFromFormat('!Y-m-d', $date);
    return $parsed && $parsed->format('Y-m-d') === $date ? $parsed->format('j. n.') : '';
}

function trainingPlanFormatWeekRangeLabel(?string $start, ?string $end): string
{
    if ($start === null || $end === null) {
        return '';
    }
    $from = DateTimeImmutable::createFromFormat('!Y-m-d', $start);
    $to = DateTimeImmutable::createFromFormat('!Y-m-d', $end);
    if (!$from || $from->format('Y-m-d') !== $start || !$to || $to->format('Y-m-d') !== $end) {
        return '';
    }
    if ($from->format('Y-m-d') === $to->format('Y-m-d')) {
        return $from->format('j. n. Y');
    }
    if ($from->format('Y-m') === $to->format('Y-m')) {
        return $from->format('j.') . '–' . $to->format('j. n. Y');
    }
    if ($from->format('Y') === $to->format('Y')) {
        return $from->format('j. n.') . ' – ' . $to->format('j. n. Y');
    }

    return $from->format('j. n. Y') . ' – ' . $to->format('j. n. Y');
}

// ------------------------------------------------------------
// Schéma
// ------------------------------------------------------------

function trainingPlansColumnExists(PDO $pdo, string $table, string $column): bool
{
    $stmt = $pdo->prepare(
        'SELECT 1 FROM information_schema.COLUMNS
         WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ? AND COLUMN_NAME = ?
         LIMIT 1'
    );
    $stmt->execute([$table, $column]);

    return (bool)$stmt->fetchColumn();
}

function trainingPlansEnsureSchema(PDO $pdo): void
{
    static $done = false;
    if ($done) {
        return;
    }
    $done = true;

    $pdo->exec(
        "CREATE TABLE IF NOT EXISTS `training_plans` (
            `id`          INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
            `coach_id`    INT NOT NULL,
            `name`        VARCHAR(190) NOT NULL,
            `description` TEXT NULL,
            `created_at`  DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
            `updated_at`  DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
            KEY `idx_training_plans_coach` (`coach_id`, `created_at`)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci"
    );

    $planColumns = [
        'athlete_id'          => 'ADD COLUMN `athlete_id` INT NULL AFTER `coach_id`, ADD KEY `idx_training_plans_athlete` (`athlete_id`)',
        'status'              => "ADD COLUMN `status` VARCHAR(20) NOT NULL DEFAULT 'draft' AFTER `name`",
        'valid_from'          => 'ADD COLUMN `valid_from` DATE NULL AFTER `status`',
        'valid_to'            => 'ADD COLUMN `valid_to` DATE NULL AFTER `valid_from`',
        'athlete_first_name'  => 'ADD COLUMN `athlete_first_name` VARCHAR(100) NULL',
        'athlete_last_name'   => 'ADD COLUMN `athlete_last_name` VARCHAR(100) NULL',
        'athlete_email'       => 'ADD COLUMN `athlete_email` VARCHAR(190) NULL',
        'athlete_phone'       => 'ADD COLUMN `athlete_phone` VARCHAR(50) NULL',
        'athlete_weight_kg'   => 'ADD COLUMN `athlete_weight_kg` DECIMAL(5,1) NULL',
        'sent_at'             => 'ADD COLUMN `sent_at` DATETIME NULL AFTER `athlete_weight_kg`',
        'completion_json'     => 'ADD COLUMN `completion_json` MEDIUMTEXT NULL',
        'nutrition_text'      => 'ADD COLUMN `nutrition_text` MEDIUMTEXT NULL',
        'regeneration_text'   => 'ADD COLUMN `regeneration_text` MEDIUMTEXT NULL',
        'warnings_text'       => 'ADD COLUMN `warnings_text` MEDIUMTEXT NULL',
        'final_text'          => 'ADD COLUMN `final_text` MEDIUMTEXT NULL',
        'supplements_notice'  => 'ADD COLUMN `supplements_notice` TEXT NULL',
        'signature_text'      => 'ADD COLUMN `signature_text` TEXT NULL',
        'is_template'         => 'ADD COLUMN `is_template` TINYINT(1) NOT NULL DEFAULT 0',
        'version'             => 'ADD COLUMN `version` INT NOT NULL DEFAULT 1',
        'root_plan_id'        => 'ADD COLUMN `root_plan_id` INT UNSIGNED NULL, ADD KEY `idx_training_plans_root` (`root_plan_id`)',
    ];
    $sentAtAdded = false;
    foreach ($planColumns as $column => $ddl) {
        if (!trainingPlansColumnExists($pdo, 'training_plans', $column)) {
            $pdo->exec('ALTER TABLE `training_plans` ' . $ddl);
            if ($column === 'sent_at') {
                $sentAtAdded = true;
            }
        }
    }
    if ($sentAtAdded) {
        // Existing active plans were already visible before publication became explicit.
        $pdo->exec(
            "UPDATE training_plans
             SET sent_at = COALESCE(updated_at, created_at, CURRENT_TIMESTAMP)
             WHERE athlete_id IS NOT NULL AND is_template = 0 AND status IN ('active', 'completed')"
        );
    }

    $pdo->exec(
        "CREATE TABLE IF NOT EXISTS `training_plan_names` (
            `id`         INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
            `coach_id`   INT NOT NULL,
            `name`       VARCHAR(190) NOT NULL,
            `created_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
            UNIQUE KEY `uq_training_plan_names_coach_name` (`coach_id`, `name`),
            KEY `idx_training_plan_names_coach` (`coach_id`)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci"
    );

    $completedSections = array_fill_keys(array_keys(TRAINING_PLAN_COMPLETION_SECTIONS), true);
    $completedSections['schedule'] = true;
    $completedSectionsJson = json_encode($completedSections);
    $emptySectionsJson = json_encode(array_fill_keys(array_keys(TRAINING_PLAN_COMPLETION_SECTIONS), false));
    $backfillCompletionStmt = $pdo->prepare(
        "UPDATE training_plans
         SET completion_json = CASE
             WHEN sent_at IS NOT NULL AND status IN ('active', 'completed') THEN ?
             ELSE ?
         END
         WHERE completion_json IS NULL"
    );
    $backfillCompletionStmt->execute([$completedSectionsJson, $emptySectionsJson]);

    $pdo->exec(
        "CREATE TABLE IF NOT EXISTS `training_plan_goals` (
            `id`         INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
            `name`       VARCHAR(190) NOT NULL,
            `is_active`  TINYINT(1) NOT NULL DEFAULT 1,
            `sort_order` INT NOT NULL DEFAULT 0,
            `created_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci"
    );

    $pdo->exec(
        "CREATE TABLE IF NOT EXISTS `training_plan_goal_links` (
            `plan_id` INT UNSIGNED NOT NULL,
            `goal_id` INT UNSIGNED NOT NULL,
            PRIMARY KEY (`plan_id`, `goal_id`),
            CONSTRAINT `fk_tp_goal_links_plan` FOREIGN KEY (`plan_id`)
                REFERENCES `training_plans` (`id`) ON DELETE CASCADE,
            CONSTRAINT `fk_tp_goal_links_goal` FOREIGN KEY (`goal_id`)
                REFERENCES `training_plan_goals` (`id`) ON DELETE CASCADE
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci"
    );

    $pdo->exec(
        "CREATE TABLE IF NOT EXISTS `training_plan_activity_types` (
            `id`         INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
            `name`       VARCHAR(190) NOT NULL,
            `is_active`  TINYINT(1) NOT NULL DEFAULT 1,
            `sort_order` INT NOT NULL DEFAULT 0,
            `created_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci"
    );

    $pdo->exec(
        "CREATE TABLE IF NOT EXISTS `training_plan_weeks` (
            `id`       INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
            `plan_id`  INT UNSIGNED NOT NULL,
            `position` INT NOT NULL DEFAULT 1,
            `week_start` DATE NULL,
            `is_complete` TINYINT(1) NOT NULL DEFAULT 0,
            `note`     TEXT NULL,
            KEY `idx_tp_weeks_plan` (`plan_id`, `position`),
            CONSTRAINT `fk_tp_weeks_plan` FOREIGN KEY (`plan_id`)
                REFERENCES `training_plans` (`id`) ON DELETE CASCADE
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci"
    );
    if (!trainingPlansColumnExists($pdo, 'training_plan_weeks', 'week_start')) {
        $pdo->exec('ALTER TABLE `training_plan_weeks` ADD COLUMN `week_start` DATE NULL AFTER `position`');
    }
    if (!trainingPlansColumnExists($pdo, 'training_plan_weeks', 'is_complete')) {
        $pdo->exec('ALTER TABLE `training_plan_weeks` ADD COLUMN `is_complete` TINYINT(1) NOT NULL DEFAULT 0 AFTER `week_start`');
        $legacyCompletionStmt = $pdo->query(
            'SELECT id, completion_json FROM training_plans WHERE completion_json IS NOT NULL'
        );
        $completeWeeksStmt = $pdo->prepare('UPDATE training_plan_weeks SET is_complete = 1 WHERE plan_id = ?');
        foreach ($legacyCompletionStmt->fetchAll(PDO::FETCH_ASSOC) as $legacyPlan) {
            $legacyState = json_decode((string)$legacyPlan['completion_json'], true);
            if (is_array($legacyState) && ($legacyState['schedule'] ?? false) === true) {
                $completeWeeksStmt->execute([(int)$legacyPlan['id']]);
            }
        }
    }

    $weeksWithoutStartStmt = $pdo->query(
        'SELECT w.id, w.position, p.valid_from
         FROM training_plan_weeks w
         JOIN training_plans p ON p.id = w.plan_id
         WHERE w.week_start IS NULL AND p.valid_from IS NOT NULL'
    );
    $setWeekStartStmt = $pdo->prepare('UPDATE training_plan_weeks SET week_start = ? WHERE id = ?');
    foreach ($weeksWithoutStartStmt->fetchAll(PDO::FETCH_ASSOC) as $weekRow) {
        $planStart = DateTimeImmutable::createFromFormat('!Y-m-d', (string)$weekRow['valid_from']);
        if ($planStart && $planStart->format('Y-m-d') === (string)$weekRow['valid_from']) {
            $weekStart = $planStart->modify('monday this week')
                ->modify('+' . (((int)$weekRow['position'] - 1) * 7) . ' days');
            $setWeekStartStmt->execute([$weekStart->format('Y-m-d'), (int)$weekRow['id']]);
        }
    }

    $pdo->exec(
        "CREATE TABLE IF NOT EXISTS `training_plan_days` (
            `id`        INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
            `week_id`   INT UNSIGNED NOT NULL,
            `weekday`   TINYINT NOT NULL,
            `is_rest`   TINYINT(1) NOT NULL DEFAULT 0,
            `rest_note` TEXT NULL,
            UNIQUE KEY `uq_tp_days_week_weekday` (`week_id`, `weekday`),
            CONSTRAINT `fk_tp_days_week` FOREIGN KEY (`week_id`)
                REFERENCES `training_plan_weeks` (`id`) ON DELETE CASCADE
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci"
    );

    $pdo->exec(
        "CREATE TABLE IF NOT EXISTS `training_plan_activities` (
            `id`               INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
            `day_id`           INT UNSIGNED NOT NULL,
            `position`         INT NOT NULL DEFAULT 1,
            `name`             VARCHAR(190) NOT NULL,
            `activity_type_id` INT UNSIGNED NULL,
            `description`      TEXT NULL,
            `duration`         VARCHAR(100) NULL,
            `intensity`        VARCHAR(100) NULL,
            `note`             TEXT NULL,
            KEY `idx_tp_activities_day` (`day_id`, `position`),
            CONSTRAINT `fk_tp_activities_day` FOREIGN KEY (`day_id`)
                REFERENCES `training_plan_days` (`id`) ON DELETE CASCADE,
            CONSTRAINT `fk_tp_activities_type` FOREIGN KEY (`activity_type_id`)
                REFERENCES `training_plan_activity_types` (`id`) ON DELETE SET NULL
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci"
    );

    $pdo->exec(
        "CREATE TABLE IF NOT EXISTS `training_plan_exercises` (
            `id`                  INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
            `activity_id`         INT UNSIGNED NOT NULL,
            `position`            INT NOT NULL DEFAULT 1,
            `name`                VARCHAR(190) NOT NULL,
            `catalog_exercise_id` VARCHAR(120) NULL,
            `photo_path`          VARCHAR(255) NULL,
            `description`         TEXT NULL,
            `sets`                VARCHAR(30) NULL,
            `reps`                VARCHAR(60) NULL,
            `weight`              VARCHAR(60) NULL,
            `duration`            VARCHAR(60) NULL,
            `distance`            VARCHAR(60) NULL,
            `rest_pause`          VARCHAR(60) NULL,
            `tempo`               VARCHAR(60) NULL,
            `rpe`                 VARCHAR(30) NULL,
            `note`                TEXT NULL,
            KEY `idx_tp_exercises_activity` (`activity_id`, `position`),
            CONSTRAINT `fk_tp_exercises_activity` FOREIGN KEY (`activity_id`)
                REFERENCES `training_plan_activities` (`id`) ON DELETE CASCADE
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci"
    );

    $pdo->exec(
        "CREATE TABLE IF NOT EXISTS `training_plan_supplements` (
            `id`                INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
            `plan_id`           INT UNSIGNED NOT NULL,
            `position`          INT NOT NULL DEFAULT 1,
            `name`              VARCHAR(190) NOT NULL,
            `amount`            VARCHAR(100) NULL,
            `unit`              VARCHAR(50) NULL,
            `time_of_day`       VARCHAR(190) NULL,
            `training_relation` VARCHAR(100) NULL,
            `duration`          VARCHAR(190) NULL,
            `note`              TEXT NULL,
            KEY `idx_tp_supplements_plan` (`plan_id`, `position`),
            CONSTRAINT `fk_tp_supplements_plan` FOREIGN KEY (`plan_id`)
                REFERENCES `training_plans` (`id`) ON DELETE CASCADE
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci"
    );

    trainingPlansSeedDefaults($pdo);
}

function trainingPlansSeedDefaults(PDO $pdo): void
{
    $goalCount = (int)$pdo->query('SELECT COUNT(*) FROM training_plan_goals')->fetchColumn();
    if ($goalCount === 0) {
        $goals = [
            'Redukce tělesného tuku',
            'Budování svalové hmoty',
            'Zvýšení maximální síly',
            'Zvýšení svalové vytrvalosti',
            'Zlepšení kondice',
            'Zlepšení mobility a flexibility',
            'Zlepšení sportovního výkonu',
            'Příprava na závody',
            'Regenerace a návrat po pauze',
            'Zlepšení celkové fyzické kondice',
        ];
        $stmt = $pdo->prepare('INSERT INTO training_plan_goals (name, sort_order) VALUES (?, ?)');
        foreach ($goals as $i => $goal) {
            $stmt->execute([$goal, ($i + 1) * 10]);
        }
    }

    $typeCount = (int)$pdo->query('SELECT COUNT(*) FROM training_plan_activity_types')->fetchColumn();
    if ($typeCount === 0) {
        $types = [
            'Posilovna',
            'Běh venku',
            'Běh na běžeckém pásu',
            'Cyklistika',
            'Plavání',
            'HIIT',
            'Tabata',
            'TRX',
            'Mobilita',
            'Regenerace',
            'Individuální aktivita',
        ];
        $stmt = $pdo->prepare('INSERT INTO training_plan_activity_types (name, sort_order) VALUES (?, ?)');
        foreach ($types as $i => $type) {
            $stmt->execute([$type, ($i + 1) * 10]);
        }
    }
}

// ------------------------------------------------------------
// Načítání dat
// ------------------------------------------------------------

function trainingPlanFetchForCoach(PDO $pdo, int $coachId, int $planId): ?array
{
    $stmt = $pdo->prepare('SELECT * FROM training_plans WHERE id = ? AND coach_id = ? LIMIT 1');
    $stmt->execute([$planId, $coachId]);
    $plan = $stmt->fetch(PDO::FETCH_ASSOC);

    return $plan ?: null;
}

function trainingPlanSavedNames(PDO $pdo, int $coachId): array
{
    $stmt = $pdo->prepare(
        'SELECT id, name
         FROM training_plan_names
         WHERE coach_id = ?
         ORDER BY name ASC, id ASC'
    );
    $stmt->execute([$coachId]);

    return $stmt->fetchAll(PDO::FETCH_ASSOC);
}

function trainingPlanGoals(PDO $pdo, bool $onlyActive = true): array
{
    $sql = 'SELECT id, name, is_active, sort_order FROM training_plan_goals'
        . ($onlyActive ? ' WHERE is_active = 1' : '')
        . ' ORDER BY sort_order ASC, name ASC';

    return $pdo->query($sql)->fetchAll(PDO::FETCH_ASSOC);
}

function trainingPlanActivityTypes(PDO $pdo, bool $onlyActive = true): array
{
    $sql = 'SELECT id, name, is_active, sort_order FROM training_plan_activity_types'
        . ($onlyActive ? ' WHERE is_active = 1' : '')
        . ' ORDER BY sort_order ASC, name ASC';

    return $pdo->query($sql)->fetchAll(PDO::FETCH_ASSOC);
}

function trainingPlanGoalIds(PDO $pdo, int $planId): array
{
    $stmt = $pdo->prepare('SELECT goal_id FROM training_plan_goal_links WHERE plan_id = ?');
    $stmt->execute([$planId]);

    return array_map('intval', $stmt->fetchAll(PDO::FETCH_COLUMN));
}

function trainingPlanGoalNames(PDO $pdo, int $planId): array
{
    $stmt = $pdo->prepare(
        'SELECT g.name
         FROM training_plan_goal_links l
         JOIN training_plan_goals g ON g.id = l.goal_id
         WHERE l.plan_id = ?
         ORDER BY g.sort_order ASC, g.name ASC'
    );
    $stmt->execute([$planId]);

    return $stmt->fetchAll(PDO::FETCH_COLUMN);
}

/**
 * Vrátí kompletní strom plánu: týdny -> dny -> aktivity -> cviky.
 */
function trainingPlanFetchTree(PDO $pdo, int $planId): array
{
    $weeksStmt = $pdo->prepare(
        'SELECT w.id, w.position, w.week_start, w.is_complete, w.note, p.valid_from, p.valid_to
         FROM training_plan_weeks w
         JOIN training_plans p ON p.id = w.plan_id
         WHERE w.plan_id = ?
         ORDER BY w.position ASC, w.id ASC'
    );
    $weeksStmt->execute([$planId]);
    $weeks = $weeksStmt->fetchAll(PDO::FETCH_ASSOC);
    if (!$weeks) {
        return [];
    }

    $periodWeeks = [];
    $validFrom = (string)($weeks[0]['valid_from'] ?? '');
    $validTo = (string)($weeks[0]['valid_to'] ?? '');
    if ($validFrom !== '' && $validTo !== '') {
        $periodWeeks = trainingPlanPeriodWeekRanges($validFrom, $validTo);
    }
    $periodByWeekStart = [];
    foreach ($periodWeeks as $periodWeek) {
        $periodByWeekStart[$periodWeek['week_start']] = $periodWeek;
    }

    $weekIds = array_map(static fn(array $w): int => (int)$w['id'], $weeks);
    $weekPlaceholders = implode(',', array_fill(0, count($weekIds), '?'));

    $daysStmt = $pdo->prepare(
        "SELECT id, week_id, weekday, is_rest, rest_note
         FROM training_plan_days
         WHERE week_id IN ($weekPlaceholders)
         ORDER BY weekday ASC"
    );
    $daysStmt->execute($weekIds);
    $days = $daysStmt->fetchAll(PDO::FETCH_ASSOC);

    $dayIds = array_map(static fn(array $d): int => (int)$d['id'], $days);
    $activities = [];
    $exercises = [];
    if ($dayIds) {
        $dayPlaceholders = implode(',', array_fill(0, count($dayIds), '?'));
        $activitiesStmt = $pdo->prepare(
            "SELECT a.id, a.day_id, a.position, a.name, a.activity_type_id, t.name AS activity_type_name,
                    a.description, a.duration, a.intensity, a.note
             FROM training_plan_activities a
             LEFT JOIN training_plan_activity_types t ON t.id = a.activity_type_id
             WHERE a.day_id IN ($dayPlaceholders)
             ORDER BY a.position ASC, a.id ASC"
        );
        $activitiesStmt->execute($dayIds);
        $activities = $activitiesStmt->fetchAll(PDO::FETCH_ASSOC);
    }

    $activityIds = array_map(static fn(array $a): int => (int)$a['id'], $activities);
    if ($activityIds) {
        $activityPlaceholders = implode(',', array_fill(0, count($activityIds), '?'));
        $exercisesStmt = $pdo->prepare(
            "SELECT id, activity_id, position, name, catalog_exercise_id, photo_path, description,
                    sets, reps, weight, duration, distance, rest_pause, tempo, rpe, note
             FROM training_plan_exercises
             WHERE activity_id IN ($activityPlaceholders)
             ORDER BY position ASC, id ASC"
        );
        $exercisesStmt->execute($activityIds);
        $exercises = $exercisesStmt->fetchAll(PDO::FETCH_ASSOC);
    }

    $exercisesByActivity = [];
    foreach ($exercises as $exercise) {
        $exercise['id'] = (int)$exercise['id'];
        $exercise['activity_id'] = (int)$exercise['activity_id'];
        $exercise['position'] = (int)$exercise['position'];
        $exercisesByActivity[$exercise['activity_id']][] = $exercise;
    }

    $activitiesByDay = [];
    foreach ($activities as $activity) {
        $activity['id'] = (int)$activity['id'];
        $activity['day_id'] = (int)$activity['day_id'];
        $activity['position'] = (int)$activity['position'];
        $activity['activity_type_id'] = $activity['activity_type_id'] !== null ? (int)$activity['activity_type_id'] : null;
        $activity['exercises'] = $exercisesByActivity[$activity['id']] ?? [];
        $activitiesByDay[$activity['day_id']][] = $activity;
    }

    $daysByWeek = [];
    foreach ($days as $day) {
        $day['id'] = (int)$day['id'];
        $day['week_id'] = (int)$day['week_id'];
        $day['weekday'] = (int)$day['weekday'];
        $day['is_rest'] = (int)$day['is_rest'];
        $day['activities'] = $activitiesByDay[$day['id']] ?? [];
        $daysByWeek[$day['week_id']][] = $day;
    }

    $tree = [];
    foreach ($weeks as $week) {
        $week['id'] = (int)$week['id'];
        $week['position'] = (int)$week['position'];
        $week['is_complete'] = (int)$week['is_complete'];
        $weekStart = (string)($week['week_start'] ?? '');
        if ($weekStart === '' && isset($periodWeeks[$week['position'] - 1])) {
            $weekStart = $periodWeeks[$week['position'] - 1]['week_start'];
        }
        $week['week_start'] = $weekStart !== '' ? $weekStart : null;
        $period = $periodByWeekStart[$weekStart] ?? null;
        $week['period_start'] = $period['start'] ?? null;
        $week['period_end'] = $period['end'] ?? null;
        $week['period_label'] = trainingPlanFormatWeekRangeLabel($week['period_start'], $week['period_end']);
        $week['days'] = $daysByWeek[$week['id']] ?? [];
        foreach ($week['days'] as &$day) {
            $weekMonday = $weekStart !== ''
                ? new DateTimeImmutable($weekStart)
                : null;
            $dayDate = $weekMonday
                ? $weekMonday->modify('+' . ((int)$day['weekday'] - 1) . ' days')
                : null;
            $dayDateString = $dayDate ? $dayDate->format('Y-m-d') : null;
            $day['date'] = $dayDateString;
            $day['date_label'] = trainingPlanFormatDateLabel($dayDateString);
            $day['in_period'] = $dayDateString !== null
                && ($validFrom === '' || $dayDateString >= $validFrom)
                && ($validTo === '' || $dayDateString <= $validTo);
        }
        unset($day);
        $tree[] = $week;
    }

    return $tree;
}

function trainingPlanFetchSupplements(PDO $pdo, int $planId): array
{
    $stmt = $pdo->prepare(
        'SELECT id, position, name, amount, unit, time_of_day, training_relation, duration, note
         FROM training_plan_supplements
         WHERE plan_id = ?
         ORDER BY position ASC, id ASC'
    );
    $stmt->execute([$planId]);

    return $stmt->fetchAll(PDO::FETCH_ASSOC);
}

function trainingPlanAthleteNotificationContent(
    array $plan,
    array $goalNames,
    array $supplements,
    int $weekCount,
    string $coachName
): array {
    $formatFullDate = static function (?string $value): string {
        $value = trim((string)$value);
        $date = $value !== '' ? DateTimeImmutable::createFromFormat('!Y-m-d', $value) : false;

        return $date && $date->format('Y-m-d') === $value ? $date->format('j. n. Y') : '';
    };
    $cleanText = static function (?string $value): string {
        $value = trim((string)$value);
        if ($value === '') {
            return '';
        }
        $value = preg_replace('/<\s*\/?(?:p|div|br|li|h[1-6])\b[^>]*>/i', "\n", $value) ?? $value;
        $value = html_entity_decode(strip_tags($value), ENT_QUOTES | ENT_HTML5, 'UTF-8');
        $value = preg_replace('/[ \t]+/', ' ', $value) ?? $value;
        $value = preg_replace('/\n[ \t]+/', "\n", $value) ?? $value;
        $value = preg_replace('/\n{3,}/', "\n\n", $value) ?? $value;

        return trim($value);
    };

    $subject = 'Nový tréninkový plán: ' . trim((string)($plan['name'] ?? ''));
    $lines = [
        'Trenér ' . ($coachName !== '' ? $coachName : 'váš trenér') . ' vám odeslal nový tréninkový plán.',
        '',
        'Název: ' . trim((string)($plan['name'] ?? '')),
    ];

    $validFrom = trim((string)($plan['valid_from'] ?? ''));
    $validTo = trim((string)($plan['valid_to'] ?? ''));
    if ($validFrom !== '' || $validTo !== '') {
        $fromLabel = $validFrom !== '' ? $formatFullDate($validFrom) : 'bez začátku';
        $toLabel = $validTo !== '' ? $formatFullDate($validTo) : 'bez konce';
        $lines[] = 'Platnost: ' . $fromLabel . ' – ' . $toLabel . '.';
    } else {
        $lines[] = 'Platnost: není časově omezená.';
    }

    $goalNames = array_values(array_filter(array_map('trim', $goalNames), static fn(string $name): bool => $name !== ''));
    if ($goalNames) {
        $lines[] = 'Cíl plánu: ' . implode(', ', $goalNames) . '.';
    }
    $lines[] = 'Rozsah: ' . max(0, $weekCount) . ' ' . ($weekCount === 1 ? 'týden' : ($weekCount >= 2 && $weekCount <= 4 ? 'týdny' : 'týdnů')) . '.';

    $sections = [
        'Informace od trenéra' => $plan['description'] ?? null,
        'Výživa' => $plan['nutrition_text'] ?? null,
        'Regenerace a spánek' => $plan['regeneration_text'] ?? null,
        'Upozornění' => $plan['warnings_text'] ?? null,
        'Závěrečné doporučení' => $plan['final_text'] ?? null,
        'Poznámka k suplementaci' => $plan['supplements_notice'] ?? null,
    ];
    foreach ($sections as $label => $value) {
        $text = $cleanText($value === null ? null : (string)$value);
        if ($text !== '') {
            $lines[] = '';
            $lines[] = $label . ':';
            $lines[] = $text;
        }
    }

    if ($supplements) {
        $lines[] = '';
        $lines[] = 'Doporučená suplementace:';
        foreach ($supplements as $supplement) {
            $supplementLine = trim((string)($supplement['name'] ?? ''));
            $amount = trim(implode(' ', array_filter([
                trim((string)($supplement['amount'] ?? '')),
                trim((string)($supplement['unit'] ?? '')),
            ])));
            if ($amount !== '') {
                $supplementLine .= ' – ' . $amount;
            }
            $timeOfDay = trim((string)($supplement['time_of_day'] ?? ''));
            $relation = trim((string)($supplement['training_relation'] ?? ''));
            $duration = trim((string)($supplement['duration'] ?? ''));
            $details = array_filter([$timeOfDay, $relation, $duration], static fn(string $detail): bool => $detail !== '');
            if ($details) {
                $supplementLine .= ' (' . implode(', ', $details) . ')';
            }
            $note = $cleanText(isset($supplement['note']) ? (string)$supplement['note'] : null);
            if ($note !== '') {
                $supplementLine .= ' – ' . $note;
            }
            $lines[] = '- ' . $supplementLine;
        }
    }

    $unlockDate = trainingPlanAthleteUnlockDate($plan);
    $today = (new DateTimeImmutable('today'))->format('Y-m-d');
    $lines[] = '';
    if ($unlockDate !== null && $unlockDate > $today) {
        $lines[] = 'Celý rozpis a cviky se vám zpřístupní ' . $formatFullDate($unlockDate)
            . ' v sekci Tréninkové plány ve vašem profilu.';
    } else {
        $lines[] = 'Celý rozpis a cviky najdete v sekci Tréninkové plány ve svém profilu.';
    }

    return [
        'subject' => mb_substr($subject, 0, 255),
        'body' => implode("\n", $lines),
    ];
}

function trainingPlanNotifyAthlete(PDO $pdo, int $planId, int $athleteId, int $coachId): int
{
    $planStmt = $pdo->prepare(
        "SELECT p.*, c.name AS coach_name, c.username AS coach_username
         FROM training_plans p
         JOIN coaches c ON c.id = p.coach_id
         WHERE p.id = ? AND p.coach_id = ? AND p.athlete_id = ?
           AND p.is_template = 0 AND p.sent_at IS NOT NULL AND p.status IN ('active', 'completed')
         LIMIT 1"
    );
    $planStmt->execute([$planId, $coachId, $athleteId]);
    $plan = $planStmt->fetch(PDO::FETCH_ASSOC);
    if (!$plan) {
        throw new RuntimeException('Cannot notify athlete about a missing or unsent training plan.');
    }

    $weekCountStmt = $pdo->prepare('SELECT COUNT(*) FROM training_plan_weeks WHERE plan_id = ?');
    $weekCountStmt->execute([$planId]);
    $goalNames = trainingPlanGoalNames($pdo, $planId);
    $supplements = trainingPlanFetchSupplements($pdo, $planId);
    $coachName = trim((string)($plan['coach_name'] ?? ''));
    if ($coachName === '') {
        $coachName = trim((string)($plan['coach_username'] ?? ''));
    }
    $content = trainingPlanAthleteNotificationContent(
        $plan,
        $goalNames,
        $supplements,
        (int)$weekCountStmt->fetchColumn(),
        $coachName
    );

    $insertStmt = $pdo->prepare(
        'INSERT INTO athlete_notifications (athlete_id, subject, body) VALUES (?, ?, ?)'
    );
    $insertStmt->execute([$athleteId, $content['subject'], $content['body']]);

    return (int)$pdo->lastInsertId();
}

// ------------------------------------------------------------
// Vytváření a kopírování
// ------------------------------------------------------------

/**
 * Vytvoří týden s vybranými dny. Při neuvedení vytvoří celý týden.
 */
function trainingPlanCreateWeek(PDO $pdo, int $planId, ?array $weekdays = null, ?string $weekStart = null): int
{
    $positionStmt = $pdo->prepare('SELECT COALESCE(MAX(position), 0) + 1 FROM training_plan_weeks WHERE plan_id = ?');
    $positionStmt->execute([$planId]);
    $position = (int)$positionStmt->fetchColumn();

    if ($weekStart === null) {
        $dateStmt = $pdo->prepare(
            'SELECT
                (SELECT MAX(week_start) FROM training_plan_weeks WHERE plan_id = ?) AS latest_week_start,
                valid_from
             FROM training_plans
             WHERE id = ?
             LIMIT 1'
        );
        $dateStmt->execute([$planId, $planId]);
        $dateRow = $dateStmt->fetch(PDO::FETCH_ASSOC) ?: [];
        $latestWeekStart = (string)($dateRow['latest_week_start'] ?? '');
        $planStart = (string)($dateRow['valid_from'] ?? '');
        if ($latestWeekStart !== '') {
            $weekStart = (new DateTimeImmutable($latestWeekStart))->modify('+7 days')->format('Y-m-d');
        } elseif ($planStart !== '') {
            $start = DateTimeImmutable::createFromFormat('!Y-m-d', $planStart);
            if ($start && $start->format('Y-m-d') === $planStart) {
                $weekStart = $start->modify('monday this week')
                    ->modify('+' . (($position - 1) * 7) . ' days')
                    ->format('Y-m-d');
            }
        }
    }

    $pdo->prepare('INSERT INTO training_plan_weeks (plan_id, position, week_start) VALUES (?, ?, ?)')
        ->execute([$planId, $position, $weekStart]);
    $weekId = (int)$pdo->lastInsertId();

    $dayStmt = $pdo->prepare('INSERT INTO training_plan_days (week_id, weekday) VALUES (?, ?)');
    $weekdays = $weekdays ?? range(1, 7);
    foreach (array_values(array_unique(array_filter(
        array_map('intval', $weekdays),
        static fn(int $weekday): bool => $weekday >= 1 && $weekday <= 7
    ))) as $weekday) {
        $dayStmt->execute([$weekId, $weekday]);
    }

    return $weekId;
}

/**
 * Rozdělí období na kalendářní týdny od pondělí do neděle včetně krajních dnů.
 */
function trainingPlanPeriodWeekRanges(string $validFrom, string $validTo): array
{
    $start = DateTimeImmutable::createFromFormat('!Y-m-d', $validFrom);
    $end = DateTimeImmutable::createFromFormat('!Y-m-d', $validTo);
    if (!$start || $start->format('Y-m-d') !== $validFrom || !$end || $end->format('Y-m-d') !== $validTo) {
        throw new InvalidArgumentException('Neplatné datum období tréninkového plánu.');
    }
    if ($end < $start) {
        throw new InvalidArgumentException('Konec období nesmí být před začátkem.');
    }

    $firstMonday = $start->modify('monday this week');
    $lastMonday = $end->modify('monday this week');
    $ranges = [];
    for ($monday = $firstMonday; $monday <= $lastMonday; $monday = $monday->modify('+7 days')) {
        $weekSunday = $monday->modify('+6 days');
        $periodStart = $monday < $start ? $start : $monday;
        $periodEnd = $weekSunday > $end ? $end : $weekSunday;
        $weekdays = [];
        for ($weekday = 1; $weekday <= 7; $weekday++) {
            $date = $monday->modify('+' . ($weekday - 1) . ' days');
            if ($date >= $start && $date <= $end) {
                $weekdays[] = $weekday;
            }
        }
        $ranges[] = [
            'start' => $periodStart->format('Y-m-d'),
            'end' => $periodEnd->format('Y-m-d'),
            'week_start' => $monday->format('Y-m-d'),
            'weekdays' => $weekdays,
        ];
    }

    return $ranges;
}

/**
 * Vytvoří týdny podle období, ale pouze pokud plán zatím žádné nemá.
 */
function trainingPlanGeneratePeriodWeeks(PDO $pdo, int $planId): int
{
    $ownsTransaction = !$pdo->inTransaction();
    if ($ownsTransaction) {
        $pdo->beginTransaction();
    }

    try {
        $lockClause = $pdo->getAttribute(PDO::ATTR_DRIVER_NAME) === 'mysql' ? ' FOR UPDATE' : '';
        $planStmt = $pdo->prepare(
            'SELECT valid_from, valid_to FROM training_plans WHERE id = ? LIMIT 1' . $lockClause
        );
        $planStmt->execute([$planId]);
        $plan = $planStmt->fetch(PDO::FETCH_ASSOC);
        if (!$plan || empty($plan['valid_from']) || empty($plan['valid_to'])) {
            if ($ownsTransaction) {
                $pdo->commit();
            }
            return 0;
        }

        $countStmt = $pdo->prepare('SELECT COUNT(*) FROM training_plan_weeks WHERE plan_id = ?');
        $countStmt->execute([$planId]);
        if ((int)$countStmt->fetchColumn() > 0) {
            if ($ownsTransaction) {
                $pdo->commit();
            }
            return 0;
        }

        $ranges = trainingPlanPeriodWeekRanges((string)$plan['valid_from'], (string)$plan['valid_to']);
        foreach ($ranges as $range) {
            trainingPlanCreateWeek($pdo, $planId, $range['weekdays'], $range['week_start']);
        }
        $pdo->prepare('UPDATE training_plans SET updated_at = CURRENT_TIMESTAMP WHERE id = ?')->execute([$planId]);
        if ($ownsTransaction) {
            $pdo->commit();
        }

        return count($ranges);
    } catch (Throwable $e) {
        if ($ownsTransaction && $pdo->inTransaction()) {
            $pdo->rollBack();
        }
        throw $e;
    }
}

/**
 * Zkopíruje obsah dne (odpočinek, aktivity, cviky) do cílového dne (přidá k existujícímu obsahu).
 */
function trainingPlanCopyDayContents(PDO $pdo, int $sourceDayId, int $targetDayId): void
{
    $sourceStmt = $pdo->prepare('SELECT is_rest, rest_note FROM training_plan_days WHERE id = ?');
    $sourceStmt->execute([$sourceDayId]);
    $source = $sourceStmt->fetch(PDO::FETCH_ASSOC);
    if ($source) {
        $pdo->prepare('UPDATE training_plan_days SET is_rest = ?, rest_note = ? WHERE id = ?')
            ->execute([(int)$source['is_rest'], $source['rest_note'], $targetDayId]);
    }

    $positionStmt = $pdo->prepare('SELECT COALESCE(MAX(position), 0) FROM training_plan_activities WHERE day_id = ?');
    $positionStmt->execute([$targetDayId]);
    $position = (int)$positionStmt->fetchColumn();

    $activitiesStmt = $pdo->prepare(
        'SELECT id, name, activity_type_id, description, duration, intensity, note
         FROM training_plan_activities WHERE day_id = ? ORDER BY position ASC, id ASC'
    );
    $activitiesStmt->execute([$sourceDayId]);

    $insertActivity = $pdo->prepare(
        'INSERT INTO training_plan_activities (day_id, position, name, activity_type_id, description, duration, intensity, note)
         VALUES (?, ?, ?, ?, ?, ?, ?, ?)'
    );
    $selectExercises = $pdo->prepare(
        'SELECT position, name, catalog_exercise_id, photo_path, description, sets, reps, weight,
                duration, distance, rest_pause, tempo, rpe, note
         FROM training_plan_exercises WHERE activity_id = ? ORDER BY position ASC, id ASC'
    );
    $insertExercise = $pdo->prepare(
        'INSERT INTO training_plan_exercises
            (activity_id, position, name, catalog_exercise_id, photo_path, description, sets, reps, weight,
             duration, distance, rest_pause, tempo, rpe, note)
         VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)'
    );

    foreach ($activitiesStmt->fetchAll(PDO::FETCH_ASSOC) as $activity) {
        $position++;
        $insertActivity->execute([
            $targetDayId,
            $position,
            $activity['name'],
            $activity['activity_type_id'],
            $activity['description'],
            $activity['duration'],
            $activity['intensity'],
            $activity['note'],
        ]);
        $newActivityId = (int)$pdo->lastInsertId();

        $selectExercises->execute([(int)$activity['id']]);
        foreach ($selectExercises->fetchAll(PDO::FETCH_ASSOC) as $exercise) {
            $insertExercise->execute([
                $newActivityId,
                (int)$exercise['position'],
                $exercise['name'],
                $exercise['catalog_exercise_id'],
                $exercise['photo_path'],
                $exercise['description'],
                $exercise['sets'],
                $exercise['reps'],
                $exercise['weight'],
                $exercise['duration'],
                $exercise['distance'],
                $exercise['rest_pause'],
                $exercise['tempo'],
                $exercise['rpe'],
                $exercise['note'],
            ]);
        }
    }
}

/**
 * Přepíše stejný den v následujících týdnech obsahem zdrojového dne.
 */
function trainingPlanRepeatDayInFutureWeeks(PDO $pdo, int $sourceDayId): int
{
    $sourceStmt = $pdo->prepare(
        'SELECT d.weekday, w.plan_id, w.position
         FROM training_plan_days d
         JOIN training_plan_weeks w ON w.id = d.week_id
         WHERE d.id = ?
         LIMIT 1'
    );
    $sourceStmt->execute([$sourceDayId]);
    $source = $sourceStmt->fetch(PDO::FETCH_ASSOC);
    if (!$source) {
        return 0;
    }

    $targetsStmt = $pdo->prepare(
        'SELECT d.id
         FROM training_plan_days d
         JOIN training_plan_weeks w ON w.id = d.week_id
         WHERE w.plan_id = ? AND w.position > ? AND d.weekday = ?
         ORDER BY w.position ASC'
    );
    $targetsStmt->execute([(int)$source['plan_id'], (int)$source['position'], (int)$source['weekday']]);
    $targetDayIds = array_map('intval', $targetsStmt->fetchAll(PDO::FETCH_COLUMN));
    if (!$targetDayIds) {
        return 0;
    }

    $deleteActivities = $pdo->prepare('DELETE FROM training_plan_activities WHERE day_id = ?');
    foreach ($targetDayIds as $targetDayId) {
        $deleteActivities->execute([$targetDayId]);
        trainingPlanCopyDayContents($pdo, $sourceDayId, $targetDayId);
    }

    return count($targetDayIds);
}

/**
 * Hluboká kopie týdne do daného plánu (na konec). Vrací ID nového týdne.
 */
function trainingPlanCopyWeek(
    PDO $pdo,
    int $sourceWeekId,
    int $targetPlanId,
    bool $preserveWeekStart = false,
    ?string $targetWeekStart = null
): int
{
    $weekStmt = $pdo->prepare('SELECT note, week_start FROM training_plan_weeks WHERE id = ?');
    $weekStmt->execute([$sourceWeekId]);
    $sourceWeek = $weekStmt->fetch(PDO::FETCH_ASSOC) ?: [];
    $note = $sourceWeek['note'] ?? null;
    $weekStart = $targetWeekStart ?? (
        $preserveWeekStart && !empty($sourceWeek['week_start'])
            ? (string)$sourceWeek['week_start']
            : null
    );

    $newWeekId = trainingPlanCreateWeek($pdo, $targetPlanId, null, $weekStart);
    if ($note !== false && $note !== null && $note !== '') {
        $pdo->prepare('UPDATE training_plan_weeks SET note = ? WHERE id = ?')->execute([$note, $newWeekId]);
    }

    $sourceDaysStmt = $pdo->prepare('SELECT weekday, id FROM training_plan_days WHERE week_id = ?');
    $sourceDaysStmt->execute([$sourceWeekId]);
    $sourceDayByWeekday = $sourceDaysStmt->fetchAll(PDO::FETCH_KEY_PAIR);

    $targetDaysStmt = $pdo->prepare('SELECT weekday, id FROM training_plan_days WHERE week_id = ?');
    $targetDaysStmt->execute([$newWeekId]);
    $targetDayByWeekday = $targetDaysStmt->fetchAll(PDO::FETCH_KEY_PAIR);

    foreach ($sourceDayByWeekday as $weekday => $sourceDayId) {
        $targetDayId = (int)($targetDayByWeekday[$weekday] ?? 0);
        if ($targetDayId > 0) {
            trainingPlanCopyDayContents($pdo, (int)$sourceDayId, $targetDayId);
        }
    }

    return $newWeekId;
}

function trainingPlanAppendCopiedWeek(PDO $pdo, int $sourceWeekId, int $targetPlanId): array
{
    $lockClause = $pdo->getAttribute(PDO::ATTR_DRIVER_NAME) === 'mysql' ? ' FOR UPDATE' : '';
    $planStmt = $pdo->prepare('SELECT valid_to FROM training_plans WHERE id = ? LIMIT 1' . $lockClause);
    $planStmt->execute([$targetPlanId]);
    $plan = $planStmt->fetch(PDO::FETCH_ASSOC);
    if (!$plan) {
        throw new RuntimeException('Cílový plán nebyl nalezen.');
    }

    $sourceStmt = $pdo->prepare('SELECT plan_id FROM training_plan_weeks WHERE id = ? LIMIT 1');
    $sourceStmt->execute([$sourceWeekId]);
    if ((int)$sourceStmt->fetchColumn() !== $targetPlanId) {
        throw new RuntimeException('Zdrojový týden nepatří do cílového plánu.');
    }

    $validTo = trim((string)($plan['valid_to'] ?? ''));
    $targetWeekStart = null;
    $extendedValidTo = null;
    $extendedValidToDate = null;
    if ($validTo !== '') {
        $validToDate = DateTimeImmutable::createFromFormat('!Y-m-d', $validTo);
        if (!$validToDate || $validToDate->format('Y-m-d') !== $validTo) {
            throw new InvalidArgumentException('Konec platnosti plánu není platné datum.');
        }
        $targetWeekStart = $validToDate->modify('monday this week')->modify('+7 days')->format('Y-m-d');
        $extendedValidToDate = $validToDate->modify('+7 days');
        $extendedValidTo = $extendedValidToDate->format('Y-m-d');
    }

    $newWeekId = trainingPlanCopyWeek($pdo, $sourceWeekId, $targetPlanId, false, $targetWeekStart);
    if ($extendedValidTo !== null) {
        $weekIdStmt = $pdo->prepare(
            'SELECT id FROM training_plan_weeks WHERE plan_id = ? AND week_start = ? ORDER BY position DESC LIMIT 1'
        );
        $dayIdStmt = $pdo->prepare(
            'SELECT id FROM training_plan_days WHERE week_id = ? AND weekday = ? LIMIT 1'
        );
        $insertDayStmt = $pdo->prepare('INSERT INTO training_plan_days (week_id, weekday) VALUES (?, ?)');
        for ($date = (new DateTimeImmutable($validTo))->modify('+1 day');
            $date <= $extendedValidToDate;
            $date = $date->modify('+1 day')) {
            $weekIdStmt->execute([
                $targetPlanId,
                $date->modify('monday this week')->format('Y-m-d'),
            ]);
            $weekId = (int)$weekIdStmt->fetchColumn();
            if ($weekId <= 0) {
                continue;
            }
            $weekday = (int)$date->format('N');
            $dayIdStmt->execute([$weekId, $weekday]);
            if (!$dayIdStmt->fetchColumn()) {
                $insertDayStmt->execute([$weekId, $weekday]);
            }
        }

        $pdo->prepare(
            'UPDATE training_plans SET valid_to = ?, updated_at = CURRENT_TIMESTAMP WHERE id = ?'
        )->execute([$extendedValidTo, $targetPlanId]);
    }

    return ['week_id' => $newWeekId, 'valid_to' => $extendedValidTo ?? ($plan['valid_to'] ?? null)];
}

function trainingPlanReplaceWeek(PDO $pdo, int $sourceWeekId, int $targetWeekId): void
{
    if ($sourceWeekId === $targetWeekId) {
        throw new InvalidArgumentException('Týden nelze nahradit sám sebou.');
    }

    $weekStmt = $pdo->prepare('SELECT id, plan_id, note FROM training_plan_weeks WHERE id IN (?, ?)');
    $weekStmt->execute([$sourceWeekId, $targetWeekId]);
    $weeksById = [];
    foreach ($weekStmt->fetchAll(PDO::FETCH_ASSOC) as $week) {
        $weeksById[(int)$week['id']] = $week;
    }
    if (!isset($weeksById[$sourceWeekId], $weeksById[$targetWeekId])
        || (int)$weeksById[$sourceWeekId]['plan_id'] !== (int)$weeksById[$targetWeekId]['plan_id']) {
        throw new RuntimeException('Zdrojový a cílový týden musí patřit do stejného plánu.');
    }

    $sourceDaysStmt = $pdo->prepare(
        'SELECT id, weekday FROM training_plan_days WHERE week_id = ? ORDER BY weekday ASC'
    );
    $sourceDaysStmt->execute([$sourceWeekId]);
    $sourceDays = $sourceDaysStmt->fetchAll(PDO::FETCH_ASSOC);
    $sourceWeekdays = [];
    foreach ($sourceDays as $day) {
        $sourceWeekdays[(int)$day['weekday']] = (int)$day['id'];
    }

    $targetDaysStmt = $pdo->prepare(
        'SELECT id, weekday FROM training_plan_days WHERE week_id = ? ORDER BY weekday ASC'
    );
    $targetDaysStmt->execute([$targetWeekId]);
    $targetDayIds = [];
    foreach ($targetDaysStmt->fetchAll(PDO::FETCH_ASSOC) as $day) {
        $targetDayIds[(int)$day['weekday']] = (int)$day['id'];
    }

    $insertDayStmt = $pdo->prepare('INSERT INTO training_plan_days (week_id, weekday) VALUES (?, ?)');
    $deleteDayStmt = $pdo->prepare('DELETE FROM training_plan_days WHERE id = ?');
    foreach ($targetDayIds as $weekday => $targetDayId) {
        if (!array_key_exists($weekday, $sourceWeekdays)) {
            $deleteDayStmt->execute([$targetDayId]);
            unset($targetDayIds[$weekday]);
        }
    }

    $deleteActivitiesStmt = $pdo->prepare('DELETE FROM training_plan_activities WHERE day_id = ?');
    foreach ($sourceWeekdays as $weekday => $sourceDayId) {
        if (!isset($targetDayIds[$weekday])) {
            $insertDayStmt->execute([$targetWeekId, $weekday]);
            $targetDayIds[$weekday] = (int)$pdo->lastInsertId();
        }
        $targetDayId = $targetDayIds[$weekday];
        $deleteActivitiesStmt->execute([$targetDayId]);
        trainingPlanCopyDayContents($pdo, $sourceDayId, $targetDayId);
    }

    $pdo->prepare('UPDATE training_plan_weeks SET note = ?, is_complete = 0 WHERE id = ?')
        ->execute([$weeksById[$sourceWeekId]['note'], $targetWeekId]);
}

/**
 * Hluboká kopie celého plánu (včetně cílů, týdnů a suplementace).
 * $overrides umožňuje přepsat sloupce hlavního záznamu (name, athlete_id, is_template, version, root_plan_id, status, ...).
 * Vrací ID nového plánu.
 */
function trainingPlanDeepCopy(PDO $pdo, int $sourcePlanId, array $overrides = []): int
{
    $stmt = $pdo->prepare('SELECT * FROM training_plans WHERE id = ? LIMIT 1');
    $stmt->execute([$sourcePlanId]);
    $plan = $stmt->fetch(PDO::FETCH_ASSOC);
    if (!$plan) {
        throw new RuntimeException('Zdrojový plán nebyl nalezen.');
    }

    unset($plan['id'], $plan['created_at'], $plan['updated_at']);
    if (array_key_exists('sent_at', $plan)) {
        $plan['sent_at'] = null;
    }
    if (array_key_exists('completion_json', $plan)) {
        $plan['completion_json'] = '{}';
    }
    foreach ($overrides as $column => $value) {
        if (array_key_exists($column, $plan)) {
            $plan[$column] = $value;
        }
    }

    $columns = array_keys($plan);
    $columnSql = implode(', ', array_map(static fn(string $c): string => "`$c`", $columns));
    $placeholders = implode(', ', array_fill(0, count($columns), '?'));
    $pdo->prepare("INSERT INTO training_plans ($columnSql) VALUES ($placeholders)")
        ->execute(array_values($plan));
    $newPlanId = (int)$pdo->lastInsertId();

    $goalStmt = $pdo->prepare(
        'INSERT INTO training_plan_goal_links (plan_id, goal_id)
         SELECT ?, goal_id FROM training_plan_goal_links WHERE plan_id = ?'
    );
    $goalStmt->execute([$newPlanId, $sourcePlanId]);

    $weeksStmt = $pdo->prepare('SELECT id FROM training_plan_weeks WHERE plan_id = ? ORDER BY position ASC, id ASC');
    $weeksStmt->execute([$sourcePlanId]);
    foreach ($weeksStmt->fetchAll(PDO::FETCH_COLUMN) as $weekId) {
        trainingPlanCopyWeek($pdo, (int)$weekId, $newPlanId, true);
    }

    $supplementStmt = $pdo->prepare(
        'INSERT INTO training_plan_supplements (plan_id, position, name, amount, unit, time_of_day, training_relation, duration, note)
         SELECT ?, position, name, amount, unit, time_of_day, training_relation, duration, note
         FROM training_plan_supplements WHERE plan_id = ?'
    );
    $supplementStmt->execute([$newPlanId, $sourcePlanId]);

    return $newPlanId;
}

/**
 * Při přiřazení sportovce doplní do plánu chybějící údaje z jeho karty
 * (kartu sportovce nikdy nemění).
 */
function trainingPlanFillAthleteData(PDO $pdo, array $plan, int $athleteId, bool $replaceExisting = false): array
{
    $stmt = $pdo->prepare('SELECT first_name, last_name, email, phone_contact FROM athletes WHERE id = ? LIMIT 1');
    $stmt->execute([$athleteId]);
    $athlete = $stmt->fetch(PDO::FETCH_ASSOC);
    if (!$athlete) {
        return $plan;
    }

    $weightStmt = $pdo->prepare(
        'SELECT weight_kg FROM athlete_weight_logs WHERE athlete_id = ? ORDER BY measured_at DESC, id DESC LIMIT 1'
    );
    $weightStmt->execute([$athleteId]);
    $weightValue = $weightStmt->fetchColumn();
    $weight = null;
    if ($weightValue !== false && $weightValue !== null) {
        $weight = (float)$weightValue;
    }

    if ($replaceExisting || trim((string)($plan['athlete_first_name'] ?? '')) === '') {
        $plan['athlete_first_name'] = $athlete['first_name'];
    }
    if ($replaceExisting || trim((string)($plan['athlete_last_name'] ?? '')) === '') {
        $plan['athlete_last_name'] = $athlete['last_name'];
    }
    if ($replaceExisting || trim((string)($plan['athlete_email'] ?? '')) === '') {
        $plan['athlete_email'] = $athlete['email'];
    }
    if ($replaceExisting || trim((string)($plan['athlete_phone'] ?? '')) === '') {
        $plan['athlete_phone'] = $athlete['phone_contact'];
    }
    if ($replaceExisting) {
        $plan['athlete_weight_kg'] = $weight;
    } elseif (($plan['athlete_weight_kg'] ?? null) === null && $weight !== null) {
        $plan['athlete_weight_kg'] = $weight;
    }

    return $plan;
}
