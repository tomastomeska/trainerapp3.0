<?php
declare(strict_types=1);

require_once __DIR__ . '/../includes/training_plan_schema.php';

$basePlan = [
    'status' => 'active',
    'is_template' => 0,
    'sent_at' => '2026-11-20 12:00:00',
    'valid_from' => '2026-12-10',
    'valid_to' => '2027-01-10',
    'week_count' => 2,
    'completed_week_count' => 2,
    'completion_json' => json_encode(array_fill_keys(array_keys(TRAINING_PLAN_COMPLETION_SECTIONS), true)),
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

$emptyCompletion = trainingPlanCompletionState(null);
if (count($emptyCompletion) !== count(TRAINING_PLAN_COMPLETION_SECTIONS) || trainingPlanCompletionProgress(null) !== 0) {
    throw new RuntimeException('A new plan must start with all completion sections unchecked.');
}
$partialCompletion = json_encode(['basics' => true, 'intro' => true, 'supplements' => true]);
if (trainingPlanCompletionProgress($partialCompletion) !== 38) {
    throw new RuntimeException('Completion progress must reflect the share of manually completed sections.');
}
if (trainingPlanCompletionProgress(json_encode(['schedule' => true])) !== 0) {
    throw new RuntimeException('Weekly completion must be counted per week instead of as one schedule section.');
}
$allCompletion = json_encode(array_fill_keys(array_keys(TRAINING_PLAN_COMPLETION_SECTIONS), true));
if (trainingPlanCompletionProgress($allCompletion) !== 100) {
    throw new RuntimeException('All completed sections must result in 100% progress.');
}
if (trainingPlanCompletionProgress($allCompletion, 2, 4) !== 83) {
    throw new RuntimeException('Every week must contribute to the completion percentage.');
}
if (trainingPlanCompletionProgress($allCompletion, 4, 4) !== 100) {
    throw new RuntimeException('All sections and all weeks must result in 100% progress.');
}
if (trainingPlanCompletionProgress($allCompletion, 999, 1000) !== 99) {
    throw new RuntimeException('Incomplete plans must never round up to 100%.');
}
if (trainingPlanListStatus(['status' => 'draft', 'sent_at' => null], 100) !== 'ready'
    || trainingPlanListStatus(['status' => 'draft', 'sent_at' => null], 99) !== 'draft'
    || trainingPlanListStatus(['status' => 'active', 'sent_at' => '2026-11-29'], 100) !== 'active'
    || trainingPlanListStatus(['status' => 'archived', 'sent_at' => null], 100) !== 'archived'
) {
    throw new RuntimeException('Plan list status must distinguish ready, incomplete, sent and archived plans.');
}
if (trainingPlanCompletionProgress('invalid json') !== 0) {
    throw new RuntimeException('Invalid saved completion data must safely result in 0% progress.');
}

$planForDashboard = [
    'status' => 'active',
    'sent_at' => '2026-11-20 12:00:00',
    'valid_from' => '2026-11-20',
    'valid_to' => '2026-12-20',
];
if (trainingPlanDashboardGroup($planForDashboard, '2026-11-29') !== 'active_sent') {
    throw new RuntimeException('Sent active plans in their validity period must appear in the active column.');
}
$planForDashboard['sent_at'] = null;
if (trainingPlanDashboardGroup($planForDashboard, '2026-11-29') !== 'preparation') {
    throw new RuntimeException('Unsent plans must appear in the preparation column.');
}
$planForDashboard['status'] = 'draft';
$planForDashboard['valid_from'] = '2026-12-10';
if (trainingPlanDashboardGroup($planForDashboard, '2026-11-29') !== 'preparation') {
    throw new RuntimeException('Draft future plans must remain in preparation.');
}
$planForDashboard['status'] = 'active';
if (trainingPlanDashboardGroup($planForDashboard, '2026-11-29') !== 'preparation') {
    throw new RuntimeException('Unsent plans must remain in preparation regardless of their start date.');
}
$planForDashboard['sent_at'] = '2026-11-28 12:00:00';
if (trainingPlanDashboardGroup($planForDashboard, '2026-11-29') !== 'future') {
    throw new RuntimeException('Sent active plans with a future start date must appear in the future column.');
}
$planForDashboard['status'] = 'completed';
if (trainingPlanDashboardGroup($planForDashboard, '2026-11-29') !== null) {
    throw new RuntimeException('Completed plans must not appear in active plan columns.');
}

if (trainingPlanAthleteCanView($basePlan, '2026-12-02')) {
    throw new RuntimeException('A future plan must remain hidden before its seven-day release date.');
}
if (!trainingPlanAthleteCanView($basePlan, '2026-12-03')) {
    throw new RuntimeException('A future plan must become visible exactly seven days before it starts.');
}
$incompletePlan = $basePlan;
$incompleteSections = array_fill_keys(array_keys(TRAINING_PLAN_COMPLETION_SECTIONS), false);
$firstSection = array_key_first($incompleteSections);
$incompleteSections[$firstSection] = true;
$incompletePlan['completion_json'] = json_encode($incompleteSections);
if (trainingPlanAthleteCanView($incompletePlan, '2026-12-03')) {
    throw new RuntimeException('A sent plan must remain hidden until all completion sections are marked done.');
}
$incompleteWeekPlan = $basePlan;
$incompleteWeekPlan['completed_week_count'] = 1;
if (trainingPlanAthleteCanView($incompleteWeekPlan, '2026-12-03')) {
    throw new RuntimeException('A sent plan must remain hidden until every week is marked done.');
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
