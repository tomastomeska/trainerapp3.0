<?php
declare(strict_types=1);

require_once __DIR__ . '/../includes/training_plan_schema.php';

$basePlan = [
    'status' => 'active',
    'is_template' => 0,
    'sent_at' => '2026-11-20 12:00:00',
    'valid_from' => '2026-12-10',
    'valid_to' => '2027-01-10',
];

if (trainingPlanPeriodCategory('2026-12-10', '2027-01-10', '2026-12-09') !== 'future') {
    throw new RuntimeException('Plans starting tomorrow must be classified as future.');
}
if (trainingPlanPeriodCategory('2026-12-10', '2027-01-10', '2026-12-10') !== 'current') {
    throw new RuntimeException('The first valid day must be classified as current.');
}
if (trainingPlanPeriodCategory('2026-11-01', '2026-12-09', '2026-12-10') !== 'past') {
    throw new RuntimeException('Plans ending yesterday must be classified as past.');
}
if (trainingPlanPeriodCategory(null, null, '2026-12-10') !== 'current') {
    throw new RuntimeException('Plans without dates must remain visible as current.');
}

if (trainingPlanAthleteCardStatus(1, 0) !== 'active') {
    throw new RuntimeException('Athletes with an active current plan must show the active status.');
}
if (trainingPlanAthleteCardStatus(0, 1) !== 'future') {
    throw new RuntimeException('Athletes with only a future plan must show the future status.');
}
if (trainingPlanAthleteCardStatus(0, 0) !== 'none') {
    throw new RuntimeException('Athletes without a current or future plan must show no plan.');
}
if (trainingPlanAthleteCardStatus(1, 1) !== 'active') {
    throw new RuntimeException('A current active plan must take priority over a future plan.');
}

if (trainingPlanAthleteCanView($basePlan, '2026-12-02')) {
    throw new RuntimeException('A future plan must remain hidden before its seven-day release date.');
}
if (!trainingPlanAthleteCanView($basePlan, '2026-12-03')) {
    throw new RuntimeException('A future plan must become visible exactly seven days before it starts.');
}
if (!trainingPlanAthleteCanView($basePlan, '2026-12-10')) {
    throw new RuntimeException('A future plan must remain visible once its start date arrives.');
}

$pastPlan = $basePlan;
$pastPlan['valid_from'] = '2026-11-01';
$pastPlan['valid_to'] = '2026-11-20';
if (!trainingPlanAthleteCanView($pastPlan, '2026-12-10')) {
    throw new RuntimeException('A sent past plan must remain available to the athlete.');
}

$templatePlan = $basePlan;
$templatePlan['is_template'] = 1;
if (trainingPlanAthleteCanView($templatePlan, '2026-12-03')) {
    throw new RuntimeException('Templates must never be directly available to an athlete.');
}

$unsentPlan = $basePlan;
$unsentPlan['sent_at'] = null;
if (trainingPlanAthleteCanView($unsentPlan, '2026-12-03')) {
    throw new RuntimeException('A plan must not appear to the athlete before the coach sends it.');
}

$draftPlan = $basePlan;
$draftPlan['status'] = 'draft';
if (trainingPlanAthleteCanView($draftPlan, '2026-12-03')) {
    throw new RuntimeException('A draft plan must not appear to the athlete.');
}

if (trainingPlanAthleteUnlockDate($basePlan) !== '2026-12-03') {
    throw new RuntimeException('The unlock date must be exactly seven days before the plan starts.');
}

$undatedPlan = $basePlan;
$undatedPlan['valid_from'] = null;
if (!trainingPlanAthleteCanView($undatedPlan, '2026-12-03')) {
    throw new RuntimeException('Sent plans without a start date must be available immediately.');
}

echo "Training plan visibility checks passed.\n";
