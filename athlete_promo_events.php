<?php
// athlete_promo_events.php – seznam aktivních akcí trenéra pro sportovce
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

$events = coachPromoEventsForAthlete($pdo, $coachId);
renderAthleteHeader('Akce trenéra', false, true);
?>

<style>
    .promo-events-page {
        max-width: 1000px;
        margin: 0 auto;
    }

    .promo-events-list {
        display: grid;
        grid-template-columns: repeat(auto-fit, minmax(min(100%, 300px), 1fr));
        gap: 1rem;
    }

    .promo-events-list__card {
        display: flex;
        flex-direction: column;
        overflow: hidden;
        border: 1px solid #e3e8ef;
        border-radius: 1rem;
        background: #fff;
        box-shadow: 0 6px 20px rgba(15, 23, 42, 0.07);
        color: inherit;
        text-decoration: none;
        transition: transform 0.15s ease, box-shadow 0.15s ease;
    }

    .promo-events-list__card:hover,
    .promo-events-list__card:focus {
        color: inherit;
        transform: translateY(-2px);
        box-shadow: 0 10px 26px rgba(15, 23, 42, 0.12);
    }

    .promo-events-list__image {
        width: 100%;
        height: 190px;
        object-fit: contain;
        background: #f3f5f8;
    }

    .promo-events-list__placeholder {
        display: flex;
        align-items: center;
        justify-content: center;
        height: 190px;
        background: linear-gradient(145deg, #111 0%, #272727 100%);
        color: #ffc107;
        font-size: 2.5rem;
    }

    .promo-events-list__body {
        display: flex;
        flex: 1;
        flex-direction: column;
        padding: 1rem;
    }

    .promo-events-list__date {
        color: #8a5b00;
        font-size: 0.88rem;
        font-weight: 700;
    }

    .promo-events-list__facts {
        display: flex;
        flex-wrap: wrap;
        gap: 0.4rem;
        margin-bottom: 0.65rem;
    }

    .promo-events-list__description {
        color: #64748b;
        font-size: 0.92rem;
        line-height: 1.5;
    }

    .promo-events-list__action {
        margin-top: auto;
        padding-top: 0.8rem;
        color: #805600;
        font-size: 0.88rem;
        font-weight: 700;
    }
</style>

<div class="promo-events-page">
    <div class="d-flex align-items-center gap-3 mb-4">
        <a href="<?= BASE_URL ?>/athlete_dashboard.php" class="btn btn-outline-secondary btn-sm" aria-label="Zpět na dashboard">
            <i class="fas fa-arrow-left"></i>
        </a>
        <div>
            <h1 class="h3 fw-bold mb-0"><i class="fas fa-bullhorn me-2 text-warning"></i>Akce trenéra</h1>
            <div class="small text-muted">Všechny aktuálně dostupné akce</div>
        </div>
    </div>

    <?php if (!$events): ?>
    <div class="alert alert-light border text-center py-5">
        <i class="fas fa-calendar-xmark fa-2x text-muted mb-3 d-block"></i>
        <p class="text-muted mb-0">Trenér momentálně nemá žádné dostupné akce.</p>
    </div>
    <?php else: ?>
    <div class="promo-events-list">
        <?php foreach ($events as $event): ?>
        <?php
            $imageUrl = coachPromoEventImageUrl($event);
            $dateLabel = coachPromoEventDateLabel($event['date_from'] ?? null, $event['date_to'] ?? null);
            $description = trim((string)($event['description'] ?? ''));
            $capacityInfo = coachPromoEventCapacityInfo($event);
            $priceLabel = coachPromoEventPriceLabel($event);
        ?>
        <a href="<?= BASE_URL ?>/athlete_promo_event.php?id=<?= (int)$event['id'] ?>" class="promo-events-list__card">
            <?php if ($imageUrl): ?>
            <img src="<?= $imageUrl ?>" alt="<?= h((string)$event['title']) ?>" class="promo-events-list__image" loading="lazy">
            <?php else: ?>
            <span class="promo-events-list__placeholder" aria-hidden="true"><i class="fas fa-bullhorn"></i></span>
            <?php endif; ?>
            <span class="promo-events-list__body">
                <span class="h5 fw-bold mb-2"><?= h((string)$event['title']) ?></span>
                <span class="promo-events-list__date mb-2"><i class="far fa-calendar me-1"></i><?= h($dateLabel) ?></span>
                <span class="promo-events-list__facts">
                    <span class="badge bg-warning-subtle text-dark border"><?= h($priceLabel) ?></span>
                    <?php if ($capacityInfo !== null): ?>
                    <span class="badge <?= $capacityInfo['is_full'] ? 'bg-danger' : 'bg-success' ?>">
                        <?= $capacityInfo['is_full']
                            ? 'Vyprodáno'
                            : 'Volná místa: ' . (int)$capacityInfo['remaining'] ?>
                    </span>
                    <?php endif; ?>
                </span>
                <?php if ($description !== ''): ?>
                <span class="promo-events-list__description"><?= h(mb_strimwidth($description, 0, 180, '…')) ?></span>
                <?php endif; ?>
                <span class="promo-events-list__action">Zobrazit detail <i class="fas fa-arrow-right ms-1"></i></span>
            </span>
        </a>
        <?php endforeach; ?>
    </div>
    <?php endif; ?>
</div>

<?php renderAthleteFooter(); ?>
