<?php
// athlete_promo_event.php – detail akce trenéra pro sportovce
require_once __DIR__ . '/includes/auth.php';
require_once __DIR__ . '/includes/functions.php';
require_once __DIR__ . '/includes/coach_promo_events.php';
require_once __DIR__ . '/includes/athlete_header.php';

requireAthleteLogin();

$pdo       = getDB();
$athleteId = (int)getCurrentAthleteId();

$athleteStmt = $pdo->prepare('SELECT coach_id FROM athletes WHERE id = ? LIMIT 1');
$athleteStmt->execute([$athleteId]);
$coachId = (int)($athleteStmt->fetchColumn() ?: 0);
if ($coachId <= 0) {
    redirect(BASE_URL . '/athlete_dashboard.php');
}

$eventId = intParam($_GET, 'id');
$eventStmt = $pdo->prepare(
    'SELECT * FROM coach_promo_events WHERE id = ? AND coach_id = ? AND is_active = 1 LIMIT 1'
);
$eventStmt->execute([$eventId, $coachId]);
$event = $eventStmt->fetch(PDO::FETCH_ASSOC);
if (!$event) {
    flash('warning', 'Akce nebyla nalezena nebo již není dostupná.');
    redirect(BASE_URL . '/athlete_dashboard.php');
}

$imageUrl   = coachPromoEventImageUrl($event);
$dateLabel  = coachPromoEventDateLabel($event['date_from'] ?? null, $event['date_to'] ?? null);
$capacityInfo = coachPromoEventCapacityInfo($event);
$priceLabel = coachPromoEventPriceLabel($event);
$eventUrl   = trim((string)($event['event_url'] ?? ''));
$resUrl     = trim((string)($event['reservation_url'] ?? ''));
$eventLabel = trim((string)($event['event_url_label'] ?? '')) ?: 'Více informací';
$resLabel   = trim((string)($event['reservation_url_label'] ?? '')) ?: 'Rezervovat místo';

renderAthleteHeader('Akce – ' . (string)$event['title'], false, true);
?>

<style>
    .promo-event-detail {
        max-width: 860px;
        margin: 0 auto;
    }

    .promo-event-detail__card {
        border: 1px solid #e3e8ef;
        border-radius: 1rem;
        overflow: hidden;
        background: #fff;
        box-shadow: 0 10px 30px rgba(15, 23, 42, 0.08);
    }

    .promo-event-detail__hero {
        width: 100%;
        height: auto;
        object-fit: contain;
        display: block;
    }

    .promo-event-detail__hero-placeholder {
        display: flex;
        align-items: center;
        justify-content: center;
        height: 180px;
        background: linear-gradient(145deg, #111111 0%, #1f1f1f 100%);
    }

    .promo-event-detail__body {
        padding: 1.5rem;
    }

    .promo-event-detail__date {
        display: inline-flex;
        align-items: center;
        gap: 0.45rem;
        background: #fff6e0;
        border: 1px solid #ffe2a8;
        color: #8a5b00;
        border-radius: 999px;
        padding: 0.3rem 0.85rem;
        font-weight: 700;
        font-size: 0.9rem;
    }

    .promo-event-detail__fact {
        display: inline-flex;
        align-items: center;
        gap: 0.4rem;
        border-radius: 999px;
        padding: 0.3rem 0.85rem;
        font-size: 0.9rem;
        font-weight: 700;
    }

    .promo-event-detail__price {
        border: 1px solid #ffe2a8;
        background: #fff6e0;
        color: #8a5b00;
    }

    .promo-event-detail__availability {
        border: 1px solid #b7e4c7;
        background: #e9f8ef;
        color: #176b37;
    }

    .promo-event-detail__availability--full {
        border-color: #f1b8bd;
        background: #fff0f1;
        color: #a51d2d;
    }

    .promo-event-detail__description {
        white-space: pre-line;
        line-height: 1.7;
        font-size: 1.02rem;
    }

    .promo-event-detail__actions .btn {
        min-width: 200px;
    }

    @media (max-width: 575.98px) {
        .promo-event-detail__body {
            padding: 1.1rem;
        }

        .promo-event-detail__actions .btn {
            width: 100%;
        }
    }
</style>

<div class="promo-event-detail">
    <div class="d-flex align-items-center gap-3 mb-3">
        <a href="<?= BASE_URL ?>/athlete_dashboard.php" class="btn btn-outline-secondary btn-sm">
            <i class="fas fa-arrow-left"></i>
        </a>
        <h2 class="mb-0 h4"><i class="fas fa-bullhorn me-2 text-warning"></i>Akce trenéra</h2>
    </div>

    <div class="promo-event-detail__card">
        <?php if ($imageUrl): ?>
        <img src="<?= $imageUrl ?>" alt="<?= h((string)$event['title']) ?>" class="promo-event-detail__hero">
        <?php else: ?>
        <div class="promo-event-detail__hero-placeholder">
            <i class="fas fa-bullhorn text-warning" style="font-size:3rem"></i>
        </div>
        <?php endif; ?>

        <div class="promo-event-detail__body">
            <h1 class="h3 fw-bold mb-3"><?= h((string)$event['title']) ?></h1>

            <div class="d-flex flex-wrap gap-2 mb-4">
                <span class="promo-event-detail__date">
                    <i class="far fa-calendar"></i><?= h($dateLabel) ?>
                </span>
                <span class="promo-event-detail__fact promo-event-detail__price">
                    <i class="fas fa-tag"></i><?= h($priceLabel) ?>
                </span>
                <?php if ($capacityInfo !== null): ?>
                <span class="promo-event-detail__fact promo-event-detail__availability <?= $capacityInfo['is_full'] ? 'promo-event-detail__availability--full' : '' ?>">
                    <i class="fas fa-users"></i>
                    <?php if ($capacityInfo['is_full']): ?>
                    Vyprodáno · kapacita naplněna (<?= (int)$capacityInfo['registered'] ?>/<?= (int)$capacityInfo['capacity'] ?>)
                    <?php else: ?>
                    Zbývá <?= (int)$capacityInfo['remaining'] ?> volných míst
                    <?php endif; ?>
                </span>
                <?php endif; ?>
            </div>

            <?php if (!empty($event['description'])): ?>
            <div class="promo-event-detail__description mb-4"><?= nl2br(h((string)$event['description'])) ?></div>
            <?php endif; ?>

            <?php if ($eventUrl !== '' || $resUrl !== ''): ?>
            <div class="promo-event-detail__actions d-flex flex-wrap gap-2">
                <?php if ($resUrl !== ''): ?>
                <a href="<?= h($resUrl) ?>" target="_blank" rel="noopener noreferrer" class="btn btn-warning fw-bold">
                    <i class="fas fa-ticket me-1"></i><?= h($resLabel) ?>
                </a>
                <?php endif; ?>
                <?php if ($eventUrl !== ''): ?>
                <a href="<?= h($eventUrl) ?>" target="_blank" rel="noopener noreferrer" class="btn btn-outline-dark fw-bold">
                    <i class="fas fa-arrow-up-right-from-square me-1"></i><?= h($eventLabel) ?>
                </a>
                <?php endif; ?>
            </div>
            <?php endif; ?>
        </div>
    </div>
</div>

<?php renderAthleteFooter(); ?>
