<?php
declare(strict_types=1);

require_once __DIR__ . '/../includes/coach_promo_events.php';

function expectPromoEvent(bool $condition, string $message): void
{
    if (!$condition) {
        throw new RuntimeException($message);
    }
}

$available = coachPromoEventCapacityInfo(['capacity' => 35, 'registered_count' => 10]);
expectPromoEvent(
    $available === ['capacity' => 35, 'registered' => 10, 'remaining' => 25, 'is_full' => false],
    'Available capacity should subtract registered attendees.'
);

$full = coachPromoEventCapacityInfo(['capacity' => 35, 'registered_count' => 35]);
expectPromoEvent(
    $full === ['capacity' => 35, 'registered' => 35, 'remaining' => 0, 'is_full' => true],
    'Capacity is full when registered attendees equal capacity.'
);

$overbooked = coachPromoEventCapacityInfo(['capacity' => 35, 'registered_count' => 36]);
expectPromoEvent(
    $overbooked === ['capacity' => 35, 'registered' => 36, 'remaining' => 0, 'is_full' => true],
    'Remaining capacity cannot be negative when overbooked.'
);

expectPromoEvent(
    coachPromoEventCapacityInfo(['capacity' => null, 'registered_count' => 10]) === null,
    'Unset capacity should not display availability.'
);
expectPromoEvent(
    coachPromoEventPriceLabel(['price' => '0.00']) === 'Zdarma',
    'Zero price should be displayed as free.'
);
expectPromoEvent(
    coachPromoEventPriceLabel(['price' => '1250.00']) === '1 250 Kč',
    'Whole-crown prices should not display unnecessary decimals.'
);
expectPromoEvent(
    coachPromoEventPriceLabel(['price' => '1250.50']) === '1 250,50 Kč',
    'Fractional prices should use Czech number formatting.'
);

echo "Coach promo event checks passed.\n";
