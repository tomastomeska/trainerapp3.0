<?php
// athlete_training_plans.php – přehled tréninkových plánů sportovce (jen čtení)
require_once __DIR__ . '/includes/auth.php';
require_once __DIR__ . '/includes/functions.php';
require_once __DIR__ . '/includes/training_plan_schema.php';

requireAthleteLogin();
$athleteId = (int)getCurrentAthleteId();
$pdo = getDB();

trainingPlansEnsureSchema($pdo);

$plansStmt = $pdo->prepare(
    "SELECT p.*,
            c.name AS coach_name, c.username AS coach_username,
            (SELECT COUNT(*) FROM training_plan_weeks w WHERE w.plan_id = p.id) AS week_count,
            (SELECT COALESCE(SUM(w.is_complete), 0) FROM training_plan_weeks w WHERE w.plan_id = p.id) AS completed_week_count
     FROM training_plans p
     JOIN coaches c ON c.id = p.coach_id
     WHERE p.athlete_id = ? AND p.is_template = 0 AND p.status IN ('draft', 'active', 'completed')
     ORDER BY FIELD(p.status, 'active', 'completed'), p.valid_from DESC, p.updated_at DESC"
);
$plansStmt->execute([$athleteId]);
$assignedPlans = $plansStmt->fetchAll();
$plans = [];
$preparingPlans = [];
$lockedFuturePlans = [];
$today = date('Y-m-d');
foreach ($assignedPlans as $assignedPlan) {
    $assignedPlan['completion_percent'] = trainingPlanCompletionProgress(
        isset($assignedPlan['completion_json']) ? (string)$assignedPlan['completion_json'] : null,
        (int)$assignedPlan['completed_week_count'],
        (int)$assignedPlan['week_count']
    );
    $isPublished = !empty($assignedPlan['sent_at'])
        && in_array((string)$assignedPlan['status'], ['active', 'completed'], true);
    if (!$isPublished || $assignedPlan['completion_percent'] < 100) {
        $preparingPlans[] = $assignedPlan;
        continue;
    }

    if (trainingPlanAthleteCanView($assignedPlan, $today)) {
        $assignedPlan['period_category'] = trainingPlanPeriodCategory(
            $assignedPlan['valid_from'] ?? null,
            $assignedPlan['valid_to'] ?? null,
            $today
        );
        $plans[] = $assignedPlan;
        continue;
    }

    if (trainingPlanPeriodCategory($assignedPlan['valid_from'] ?? null, $assignedPlan['valid_to'] ?? null, $today) === 'future') {
        $unlockDate = trainingPlanAthleteUnlockDate($assignedPlan);
        $daysRemaining = $unlockDate !== null
            ? (int)(new DateTimeImmutable($today))->diff(new DateTimeImmutable($unlockDate))->days
            : null;
        $lockedFuturePlans[] = [
            'unlock_date' => $unlockDate,
            'days_remaining' => $daysRemaining,
        ];
    }
}

$goalNamesByPlan = [];
if ($plans) {
    $planIds = array_map(static fn(array $p): int => (int)$p['id'], $plans);
    $goalStmt = $pdo->prepare(
        'SELECT l.plan_id, g.name
         FROM training_plan_goal_links l
         JOIN training_plan_goals g ON g.id = l.goal_id
         WHERE l.plan_id IN (' . implode(',', array_fill(0, count($planIds), '?')) . ')
         ORDER BY g.sort_order ASC'
    );
    $goalStmt->execute($planIds);
    foreach ($goalStmt->fetchAll() as $row) {
        $goalNamesByPlan[(int)$row['plan_id']][] = $row['name'];
    }
}

require_once __DIR__ . '/includes/athlete_header.php';
renderAthleteHeader('Tréninkové plány', false, true);
?>

<section class="card athlete-page-card mb-4">
    <div class="card-header d-flex align-items-center justify-content-between gap-2">
        <h2><i class="fas fa-clipboard-list me-2 text-warning"></i>Moje tréninkové plány</h2>
        <?php if ($plans || $preparingPlans || $lockedFuturePlans): ?>
            <span class="badge rounded-pill text-bg-warning"><?= count($plans) + count($preparingPlans) + count($lockedFuturePlans) ?></span>
        <?php endif; ?>
    </div>
    <div class="card-body p-2 p-md-3">
        <?php if (empty($plans) && empty($preparingPlans) && empty($lockedFuturePlans)): ?>
            <div class="alert alert-light border text-center py-4 mb-0">
                <i class="fas fa-clipboard-list fa-2x text-muted mb-2 d-block"></i>
                <p class="text-muted mb-0">Trenér pro vás zatím nezačal připravovat žádný tréninkový plán.</p>
            </div>
        <?php else: ?>
            <?php if ($preparingPlans): ?>
                <div class="mb-3">
                    <?php foreach ($preparingPlans as $preparingPlan): ?>
                        <?php $completionPercent = (int)$preparingPlan['completion_percent']; ?>
                        <div class="alert alert-info d-flex align-items-start gap-3 mb-2">
                            <i class="fas fa-pen-to-square mt-1"></i>
                            <div class="flex-grow-1">
                                <div class="fw-bold">
                                    <?= $completionPercent === 100
                                        ? 'Váš tréninkový plán je dokončen a čeká na odeslání trenérem.'
                                        : 'Trenér pro vás připravuje tréninkový plán.' ?>
                                </div>
                                <div class="small mb-2">
                                    Hotovo <?= $completionPercent ?> %. Obsah bude dostupný po dokončení plánu a jeho odeslání trenérem.
                                </div>
                                <div class="progress" role="progressbar" aria-label="Dokončení přípravy plánu"
                                     aria-valuenow="<?= $completionPercent ?>" aria-valuemin="0" aria-valuemax="100">
                                    <div class="progress-bar bg-info" style="width: <?= $completionPercent ?>%"></div>
                                </div>
                            </div>
                        </div>
                    <?php endforeach; ?>
                </div>
            <?php endif; ?>
            <?php if ($lockedFuturePlans): ?>
                <div class="mb-3">
                    <?php foreach ($lockedFuturePlans as $lockedPlan): ?>
                        <div class="alert alert-warning d-flex align-items-start gap-3 mb-2">
                            <i class="fas fa-lock mt-1"></i>
                            <div>
                                <div class="fw-bold">Trenér pro vás připravil další tréninkový plán.</div>
                                <div class="small">
                                    Obsah se zobrazí <?= $lockedPlan['unlock_date'] !== null
                                        ? ' ' . h(date('j. n. Y', strtotime($lockedPlan['unlock_date']))) . ' (za ' . (int)$lockedPlan['days_remaining'] . ' dní)'
                                        : '7 dní před začátkem plánu' ?>.
                                </div>
                            </div>
                        </div>
                    <?php endforeach; ?>
                </div>
            <?php endif; ?>
            <?php if ($plans): ?>
            <div class="row g-3">
                <?php foreach ($plans as $plan): ?>
                    <?php
                    $planId = (int)$plan['id'];
                    $goalNames = $goalNamesByPlan[$planId] ?? [];
                    $coachName = trim((string)$plan['coach_name']) !== '' ? (string)$plan['coach_name'] : (string)$plan['coach_username'];
                    $periodLabel = [
                        'past' => 'Prošlý',
                        'current' => 'Probíhající',
                        'future' => 'Budoucí',
                    ][$plan['period_category']] ?? 'Tréninkový plán';
                    ?>
                    <div class="col-12 col-md-6">
                        <div class="card border-0 shadow-sm h-100">
                            <div class="card-header bg-dark text-white d-flex justify-content-between align-items-center gap-2">
                                <span class="fw-bold text-truncate"><i class="fas fa-clipboard-list me-2 text-warning"></i><?= h($plan['name']) ?></span>
                                <span class="badge <?= $plan['period_category'] === 'past' ? 'bg-secondary' : ($plan['period_category'] === 'future' ? 'bg-info text-dark' : 'bg-success') ?>">
                                    <?= h($periodLabel) ?>
                                </span>
                            </div>
                            <div class="card-body">
                                <div class="small text-muted mb-2">
                                    <i class="fas fa-user-tie me-1"></i>Trenér: <?= h($coachName) ?>
                                </div>
                                <?php if ($plan['valid_from'] || $plan['valid_to']): ?>
                                    <div class="small text-muted mb-2">
                                        <i class="fas fa-calendar me-1"></i>Platnost:
                                        <?= $plan['valid_from'] ? h(date('j. n. Y', strtotime($plan['valid_from']))) : '…' ?>
                                        –
                                        <?= $plan['valid_to'] ? h(date('j. n. Y', strtotime($plan['valid_to']))) : '…' ?>
                                    </div>
                                <?php endif; ?>
                                <div class="small text-muted mb-2">
                                    <i class="fas fa-calendar-week me-1"></i><?= (int)$plan['week_count'] ?> týdnů
                                </div>
                                <?php if ($goalNames): ?>
                                    <div class="d-flex flex-wrap gap-1">
                                        <?php foreach ($goalNames as $goalName): ?>
                                            <span class="badge bg-light text-dark border"><?= h($goalName) ?></span>
                                        <?php endforeach; ?>
                                    </div>
                                <?php endif; ?>
                            </div>
                            <div class="card-footer bg-transparent d-flex gap-2">
                                <a href="<?= BASE_URL ?>/athlete_training_plan_detail.php?id=<?= $planId ?>"
                                   class="btn btn-warning btn-sm fw-bold flex-fill">
                                    <i class="fas fa-eye me-1"></i>Zobrazit plán
                                </a>
                                <a href="<?= BASE_URL ?>/training_plan_print.php?id=<?= $planId ?>" target="_blank"
                                   class="btn btn-outline-secondary btn-sm" title="Tisk / PDF">
                                    <i class="fas fa-print"></i>
                                </a>
                                <a href="<?= BASE_URL ?>/training_plan_print.php?id=<?= $planId ?>&amp;format=pdf"
                                   class="btn btn-outline-danger btn-sm" title="Stáhnout PDF">
                                    <i class="fas fa-file-pdf"></i>
                                </a>
                            </div>
                        </div>
                    </div>
                <?php endforeach; ?>
            </div>
            <?php endif; ?>
        <?php endif; ?>
    </div>
</section>

<?php renderAthleteFooter(); ?>
