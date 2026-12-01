<?php
// coach_promo_events.php – akce trenéra (soustředění, workshopy, školení…)
// Trenér je spravuje v coach_promo_events.php, sportovcům se zobrazují na dashboardu.

function coachPromoEventsEnsureSchema(PDO $pdo): void {
    $pdo->exec("
        CREATE TABLE IF NOT EXISTS `coach_promo_events` (
            `id`                    INT AUTO_INCREMENT PRIMARY KEY,
            `coach_id`              INT NOT NULL,
            `title`                 VARCHAR(190) NOT NULL,
            `description`           TEXT NULL,
            `date_from`             DATE NULL,
            `date_to`               DATE NULL,
            `image_path`            VARCHAR(255) NULL,
            `capacity`              INT UNSIGNED NULL,
            `registered_count`      INT UNSIGNED NOT NULL DEFAULT 0,
            `price`                 DECIMAL(10,2) NOT NULL DEFAULT 0.00,
            `event_url`             VARCHAR(500) NULL,
            `event_url_label`       VARCHAR(100) NULL,
            `reservation_url`       VARCHAR(500) NULL,
            `reservation_url_label` VARCHAR(100) NULL,
            `is_active`             TINYINT(1) NOT NULL DEFAULT 1,
            `created_at`            DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
            `updated_at`            DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
            KEY `idx_coach_promo_events_coach` (`coach_id`, `is_active`, `date_from`)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4
    ");

    $columns = [
        'capacity' => 'INT UNSIGNED NULL AFTER `image_path`',
        'registered_count' => 'INT UNSIGNED NOT NULL DEFAULT 0 AFTER `capacity`',
        'price' => 'DECIMAL(10,2) NOT NULL DEFAULT 0.00 AFTER `registered_count`',
    ];
    $columnStmt = $pdo->prepare(
        'SELECT 1 FROM information_schema.COLUMNS
         WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ? AND COLUMN_NAME = ?
         LIMIT 1'
    );
    foreach ($columns as $column => $definition) {
        $columnStmt->execute(['coach_promo_events', $column]);
        if (!$columnStmt->fetchColumn()) {
            $pdo->exec('ALTER TABLE `coach_promo_events` ADD COLUMN `' . $column . '` ' . $definition);
        }
    }
}

/**
 * Aktivní akce trenéra pro dashboard sportovce (neskončené), seřazené od nejbližší.
 */
function coachPromoEventsForAthlete(PDO $pdo, int $coachId): array {
    try {
        $stmt = $pdo->prepare(
            "SELECT * FROM coach_promo_events
             WHERE coach_id = ?
               AND is_active = 1
               AND NOT (
                   (date_to IS NOT NULL AND date_to < CURDATE())
                   OR (date_to IS NULL AND date_from IS NOT NULL AND date_from < CURDATE())
               )
             ORDER BY (date_from IS NULL) ASC, date_from ASC, id DESC"
        );
        $stmt->execute([$coachId]);
        return $stmt->fetchAll(PDO::FETCH_ASSOC) ?: [];
    } catch (Throwable $e) {
        error_log('coachPromoEventsForAthlete error: ' . $e->getMessage());
        return [];
    }
}

function coachPromoEventDateLabel(?string $from, ?string $to): string {
    $from = $from !== null && $from !== '' ? $from : null;
    $to   = $to !== null && $to !== '' ? $to : null;
    if ($from === null && $to === null) {
        return 'Termín upřesníme';
    }
    if ($from !== null && $to !== null && $to !== $from) {
        return formatDate($from) . ' – ' . formatDate($to);
    }
    return formatDate($from ?? $to);
}

function coachPromoEventCapacityInfo(array $event): ?array {
    if (!isset($event['capacity']) || $event['capacity'] === '') {
        return null;
    }

    $capacity = max(0, (int)$event['capacity']);
    $registered = max(0, (int)($event['registered_count'] ?? 0));
    return [
        'capacity' => $capacity,
        'registered' => $registered,
        'remaining' => max(0, $capacity - $registered),
        'is_full' => $registered >= $capacity,
    ];
}

function coachPromoEventPriceLabel(array $event): string {
    $price = max(0, (float)($event['price'] ?? 0));
    if ($price <= 0.0) {
        return 'Zdarma';
    }

    $formatted = number_format($price, 2, ',', ' ');
    if (str_ends_with($formatted, ',00')) {
        $formatted = substr($formatted, 0, -3);
    }
    return $formatted . ' Kč';
}

function coachPromoEventUploadDir(int $coachId): string {
    return __DIR__ . '/../uploads/promo_events/coach_' . $coachId . '/';
}

/**
 * URL obrázku akce, pokud soubor fyzicky existuje, jinak null.
 */
function coachPromoEventImageUrl(array $event): ?string {
    $imagePath = (string)($event['image_path'] ?? '');
    $coachId   = (int)($event['coach_id'] ?? 0);
    if ($imagePath === '' || $coachId <= 0) {
        return null;
    }
    if (!is_file(coachPromoEventUploadDir($coachId) . $imagePath)) {
        return null;
    }
    return BASE_URL . '/uploads/promo_events/coach_' . $coachId . '/' . rawurlencode($imagePath);
}

/**
 * Miniatura akce pro dashboard sportovce (odkaz na detail akce).
 */
function renderCoachPromoEventMiniCard(array $event): void {
    $imageUrl  = coachPromoEventImageUrl($event);
    $dateLabel = coachPromoEventDateLabel($event['date_from'] ?? null, $event['date_to'] ?? null);
    $capacityInfo = coachPromoEventCapacityInfo($event);
    $priceLabel = coachPromoEventPriceLabel($event);
    ?>
    <a href="<?= BASE_URL ?>/athlete_promo_event.php?id=<?= (int)$event['id'] ?>" class="coach-promo-card">
        <span class="coach-promo-card__thumb">
            <?php if ($imageUrl): ?>
            <img src="<?= $imageUrl ?>" alt="<?= h((string)$event['title']) ?>" loading="lazy">
            <?php else: ?>
            <i class="fas fa-bullhorn"></i>
            <?php endif; ?>
        </span>
        <span class="coach-promo-card__body">
            <span class="coach-promo-card__kicker">Akce trenéra</span>
            <span class="coach-promo-card__title"><?= h((string)$event['title']) ?></span>
            <span class="coach-promo-card__date"><i class="far fa-calendar me-1"></i><?= h($dateLabel) ?></span>
            <span class="coach-promo-card__meta">
                <span><?= h($priceLabel) ?></span>
                <?php if ($capacityInfo !== null): ?>
                <span><?= $capacityInfo['is_full'] ? 'Vyprodáno' : 'Volná místa: ' . (int)$capacityInfo['remaining'] ?></span>
                <?php endif; ?>
            </span>
        </span>
        <i class="fas fa-chevron-right coach-promo-card__arrow"></i>
    </a>
    <?php
}
