<?php
// athlete_training_plan_detail.php – detail tréninkového plánu sportovce (jen čtení)
require_once __DIR__ . '/includes/auth.php';
require_once __DIR__ . '/includes/functions.php';
require_once __DIR__ . '/includes/training_plan_schema.php';

requireAthleteLogin();
$athleteId = (int)getCurrentAthleteId();
$pdo = getDB();

trainingPlansEnsureSchema($pdo);

$planId = intParam($_GET, 'id');
$planStmt = $pdo->prepare(
    "SELECT p.*, c.name AS coach_name, c.username AS coach_username, c.email AS coach_email,
            (SELECT COUNT(*) FROM training_plan_weeks w WHERE w.plan_id = p.id) AS week_count,
            (SELECT COALESCE(SUM(w.is_complete), 0) FROM training_plan_weeks w WHERE w.plan_id = p.id) AS completed_week_count
     FROM training_plans p
     JOIN coaches c ON c.id = p.coach_id
     WHERE p.id = ? AND p.athlete_id = ? AND p.is_template = 0 AND p.sent_at IS NOT NULL AND p.status IN ('active', 'completed')
     LIMIT 1"
);
$planStmt->execute([$planId, $athleteId]);
$plan = $planStmt->fetch();
if (!$plan || !trainingPlanAthleteCanView($plan)) {
    flash('danger', 'Tréninkový plán nebyl nalezen.');
    redirect(BASE_URL . '/athlete_training_plans.php');
}

$goalNames   = trainingPlanGoalNames($pdo, $planId);
$tree        = trainingPlanFetchTree($pdo, $planId);
$supplements = trainingPlanFetchSupplements($pdo, $planId);

$coachName = trim((string)$plan['coach_name']) !== '' ? (string)$plan['coach_name'] : (string)$plan['coach_username'];
$signature = trim((string)($plan['signature_text'] ?? ''));
if ($signature === '') {
    $signature = trim($coachName . "\n" . (string)($plan['coach_email'] ?? ''));
}

$imageBaseUrl = BASE_URL . '/data/exercise-database/images/';

function athleteTpPhotoUrl(?string $photoPath, string $imageBaseUrl): string
{
    $photoPath = (string)$photoPath;
    if (!preg_match('#^([A-Za-z0-9_-]+)/([0-9]+\.jpg)$#i', $photoPath, $m)) {
        return '';
    }

    return $imageBaseUrl . rawurlencode($m[1]) . '/' . rawurlencode($m[2]);
}

function athleteTpRich(?string $html): string
{
    $html = trim((string)$html);
    if ($html === '') {
        return '';
    }
    if (function_exists('sanitizeSpecialEventHtml')) {
        $html = sanitizeSpecialEventHtml($html);
    }
    if ($html === strip_tags($html)) {
        $html = nl2br(h($html));
    }

    return $html;
}

function athleteTpExerciseParams(array $exercise): array
{
    $params = [];
    if (trim((string)($exercise['sets'] ?? '')) !== '')       $params['Série'] = $exercise['sets'];
    if (trim((string)($exercise['reps'] ?? '')) !== '')       $params['Opakování'] = $exercise['reps'];
    if (trim((string)($exercise['weight'] ?? '')) !== '')     $params['Váha'] = preg_match('/[a-zA-Z%]/', (string)$exercise['weight']) ? $exercise['weight'] : $exercise['weight'] . ' kg';
    if (trim((string)($exercise['duration'] ?? '')) !== '')   $params['Délka'] = preg_match('/[a-zA-Z]/', (string)$exercise['duration']) ? $exercise['duration'] : $exercise['duration'] . ' s';
    if (trim((string)($exercise['distance'] ?? '')) !== '')   $params['Vzdálenost'] = $exercise['distance'];
    if (trim((string)($exercise['rest_pause'] ?? '')) !== '') $params['Pauza'] = $exercise['rest_pause'];
    if (trim((string)($exercise['tempo'] ?? '')) !== '')      $params['Tempo'] = $exercise['tempo'];
    if (trim((string)($exercise['rpe'] ?? '')) !== '')        $params['RPE'] = $exercise['rpe'];

    return $params;
}

require_once __DIR__ . '/includes/athlete_header.php';
renderAthleteHeader('Tréninkový plán', false, true);
?>

<style>
.atp-day-rest { background: #fdf6e3; border-color: #e4d9b0 !important; }
.atp-exercise-photo { width: 64px; height: 64px; object-fit: cover; }
</style>

<div class="d-flex flex-wrap justify-content-between align-items-center gap-2 mb-3">
    <a href="<?= BASE_URL ?>/athlete_training_plans.php" class="btn btn-sm btn-outline-secondary">
        <i class="fas fa-arrow-left me-1"></i>Zpět na přehled
    </a>
    <a href="<?= BASE_URL ?>/training_plan_print.php?id=<?= $planId ?>" target="_blank" class="btn btn-sm athlete-page-action">
        <i class="fas fa-print me-1"></i>Tisk / PDF
    </a>
    <a href="<?= BASE_URL ?>/training_plan_print.php?id=<?= $planId ?>&amp;format=pdf" class="btn btn-sm btn-outline-danger">
        <i class="fas fa-file-pdf me-1"></i>Stáhnout PDF
    </a>
</div>

<section class="card athlete-page-card mb-4">
    <div class="card-header d-flex align-items-center justify-content-between gap-2">
        <h2><i class="fas fa-clipboard-list me-2 text-warning"></i><?= h($plan['name']) ?></h2>
        <span class="badge <?= h(trainingPlanStatusBadgeClass((string)$plan['status'])) ?>">
            <?= h(trainingPlanStatusLabel((string)$plan['status'])) ?>
        </span>
    </div>
    <div class="card-body">
        <div class="row g-3 mb-2">
            <div class="col-6 col-md-3">
                <div class="small text-muted text-uppercase">Trenér</div>
                <div class="fw-bold"><?= h($coachName) ?></div>
            </div>
            <?php if ($plan['valid_from'] || $plan['valid_to']): ?>
                <div class="col-6 col-md-3">
                    <div class="small text-muted text-uppercase">Platnost</div>
                    <div class="fw-bold">
                        <?= $plan['valid_from'] ? h(date('j. n. Y', strtotime($plan['valid_from']))) : '…' ?>
                        –
                        <?= $plan['valid_to'] ? h(date('j. n. Y', strtotime($plan['valid_to']))) : '…' ?>
                    </div>
                </div>
            <?php endif; ?>
            <div class="col-6 col-md-3">
                <div class="small text-muted text-uppercase">Rozsah</div>
                <div class="fw-bold"><?= count($tree) ?> týdnů</div>
            </div>
            <?php if ($plan['athlete_weight_kg'] !== null): ?>
                <div class="col-6 col-md-3">
                    <div class="small text-muted text-uppercase">Výchozí hmotnost</div>
                    <div class="fw-bold"><?= h(rtrim(rtrim(number_format((float)$plan['athlete_weight_kg'], 1, ',', ' '), '0'), ',')) ?> kg</div>
                </div>
            <?php endif; ?>
        </div>
        <?php if ($goalNames): ?>
            <div class="d-flex flex-wrap gap-1 mb-2">
                <?php foreach ($goalNames as $goalName): ?>
                    <span class="badge bg-light text-dark border"><?= h($goalName) ?></span>
                <?php endforeach; ?>
            </div>
        <?php endif; ?>
        <?php $intro = athleteTpRich($plan['description'] ?? ''); ?>
        <?php if ($intro !== ''): ?>
            <div class="border-start border-warning border-3 ps-3 mt-3">
                <div class="small text-muted text-uppercase fw-bold mb-1">Slovo trenéra</div>
                <div><?= $intro ?></div>
            </div>
        <?php endif; ?>
    </div>
</section>

<?php if ($tree): ?>
<section class="card athlete-page-card mb-4">
    <div class="card-header">
        <h2><i class="fas fa-calendar-week me-2 text-warning"></i>Týdenní rozpis</h2>
    </div>
    <div class="card-body p-2 p-md-3">
        <div class="accordion" id="atpWeeks">
            <?php foreach ($tree as $weekIndex => $week): ?>
                <div class="accordion-item">
                    <h3 class="accordion-header">
                        <button class="accordion-button <?= $weekIndex > 0 ? 'collapsed' : '' ?> fw-bold" type="button"
                                data-bs-toggle="collapse" data-bs-target="#atpWeek<?= (int)$week['id'] ?>">
                            <?= (int)$week['position'] ?>. týden
                            <?php if ($week['period_label'] !== ''): ?>
                                <span class="ms-2 small text-muted fw-normal"><?= h($week['period_label']) ?></span>
                            <?php endif; ?>
                            <?php if (trim((string)($week['note'] ?? '')) !== ''): ?>
                                <span class="ms-2 small text-muted fw-normal"><?= h($week['note']) ?></span>
                            <?php endif; ?>
                        </button>
                    </h3>
                    <div id="atpWeek<?= (int)$week['id'] ?>" class="accordion-collapse collapse <?= $weekIndex === 0 ? 'show' : '' ?>"
                         data-bs-parent="#atpWeeks">
                        <div class="accordion-body p-2 p-md-3">
                            <div class="row g-2">
                                <?php foreach ($week['days'] as $day): ?>
                                    <div class="col-12">
                                        <div class="card border <?= (int)$day['is_rest'] === 1 ? 'atp-day-rest' : '' ?>">
                                            <div class="card-header py-2 d-flex justify-content-between align-items-center">
                                                <span class="fw-bold">
                                                    <?= h(TRAINING_PLAN_DAY_NAMES[(int)$day['weekday']] ?? '') ?>
                                                    <?php if ($day['date_label'] !== ''): ?> · <?= h($day['date_label']) ?><?php endif; ?>
                                                    <?php if ($day['in_period'] === false): ?><span class="small text-danger">(mimo platnost)</span><?php endif; ?>
                                                </span>
                                                <?php if ((int)$day['is_rest'] === 1): ?>
                                                    <span class="badge bg-warning text-dark">😴 Odpočinek</span>
                                                <?php endif; ?>
                                            </div>
                                            <div class="card-body py-2">
                                                <?php if ((int)$day['is_rest'] === 1): ?>
                                                    <div class="small text-muted">
                                                        <?= trim((string)($day['rest_note'] ?? '')) !== '' ? nl2br(h($day['rest_note'])) : 'Den věnovaný regeneraci a odpočinku.' ?>
                                                    </div>
                                                <?php elseif (empty($day['activities'])): ?>
                                                    <div class="small text-muted fst-italic">Bez naplánované aktivity</div>
                                                <?php endif; ?>

                                                <?php foreach ($day['activities'] as $activity): ?>
                                                    <div class="mb-3">
                                                        <div class="border-bottom border-warning pb-1 mb-2">
                                                            <span class="fw-bold"><?= h($activity['name']) ?></span>
                                                            <?php
                                                            $activityMeta = array_filter([
                                                                $activity['activity_type_name'] ?? null,
                                                                trim((string)($activity['duration'] ?? '')) !== '' ? $activity['duration'] : null,
                                                                trim((string)($activity['intensity'] ?? '')) !== '' ? 'intenzita: ' . $activity['intensity'] : null,
                                                            ]);
                                                            ?>
                                                            <?php if ($activityMeta): ?>
                                                                <span class="small text-muted"> · <?= h(implode(' · ', $activityMeta)) ?></span>
                                                            <?php endif; ?>
                                                        </div>
                                                        <?php if (trim((string)($activity['description'] ?? '')) !== ''): ?>
                                                            <div class="small mb-2"><?= nl2br(h($activity['description'])) ?></div>
                                                        <?php endif; ?>

                                                        <?php foreach ($activity['exercises'] as $exercise): ?>
                                                            <div class="d-flex gap-2 py-2 border-bottom">
                                                                <?php $exercisePhoto = athleteTpPhotoUrl($exercise['photo_path'] ?? null, $imageBaseUrl); ?>
                                                                <?php if ($exercisePhoto !== ''): ?>
                                                                    <img src="<?= h($exercisePhoto) ?>" alt="" loading="lazy"
                                                                         class="rounded border atp-exercise-photo flex-shrink-0">
                                                                <?php endif; ?>
                                                                <div>
                                                                    <div class="fw-semibold"><?= h($exercise['name']) ?></div>
                                                                    <?php if (trim((string)($exercise['description'] ?? '')) !== ''): ?>
                                                                        <div class="small text-muted" style="white-space:pre-line"><?= h($exercise['description']) ?></div>
                                                                    <?php endif; ?>
                                                                    <?php $exerciseParams = athleteTpExerciseParams($exercise); ?>
                                                                    <?php if ($exerciseParams): ?>
                                                                        <div class="d-flex flex-wrap gap-1 mt-1">
                                                                            <?php foreach ($exerciseParams as $label => $value): ?>
                                                                                <span class="badge bg-light text-dark border"><?= h($label) ?>: <?= h((string)$value) ?></span>
                                                                            <?php endforeach; ?>
                                                                        </div>
                                                                    <?php endif; ?>
                                                                    <?php if (trim((string)($exercise['note'] ?? '')) !== ''): ?>
                                                                        <div class="small fst-italic text-muted mt-1"><?= h($exercise['note']) ?></div>
                                                                    <?php endif; ?>
                                                                </div>
                                                            </div>
                                                        <?php endforeach; ?>

                                                        <?php if (trim((string)($activity['note'] ?? '')) !== ''): ?>
                                                            <div class="small fst-italic text-muted mt-1">Poznámka trenéra: <?= h($activity['note']) ?></div>
                                                        <?php endif; ?>
                                                    </div>
                                                <?php endforeach; ?>
                                            </div>
                                        </div>
                                    </div>
                                <?php endforeach; ?>
                            </div>
                        </div>
                    </div>
                </div>
            <?php endforeach; ?>
        </div>
    </div>
</section>
<?php endif; ?>

<?php if ($supplements || trim((string)($plan['supplements_notice'] ?? '')) !== ''): ?>
<section class="card athlete-page-card mb-4">
    <div class="card-header">
        <h2><i class="fas fa-pills me-2 text-warning"></i>Doporučená suplementace</h2>
    </div>
    <div class="card-body p-2 p-md-3">
        <?php if ($supplements): ?>
            <div class="table-responsive">
                <table class="table table-sm align-middle">
                    <thead class="table-light">
                        <tr>
                            <th>Suplement</th>
                            <th>Množství</th>
                            <th>Denní doba</th>
                            <th>Vztah k tréninku</th>
                            <th>Délka užívání</th>
                        </tr>
                    </thead>
                    <tbody>
                        <?php foreach ($supplements as $supplement): ?>
                            <tr>
                                <td>
                                    <strong><?= h($supplement['name']) ?></strong>
                                    <?php if (trim((string)($supplement['note'] ?? '')) !== ''): ?>
                                        <div class="small text-muted"><?= h($supplement['note']) ?></div>
                                    <?php endif; ?>
                                </td>
                                <td class="small"><?= h(trim(implode(' ', array_filter([(string)($supplement['amount'] ?? ''), (string)($supplement['unit'] ?? '')])))) ?: '–' ?></td>
                                <td class="small"><?= h((string)($supplement['time_of_day'] ?? '')) ?: '–' ?></td>
                                <td class="small"><?= h((string)($supplement['training_relation'] ?? '')) ?: '–' ?></td>
                                <td class="small"><?= h((string)($supplement['duration'] ?? '')) ?: '–' ?></td>
                            </tr>
                        <?php endforeach; ?>
                    </tbody>
                </table>
            </div>
        <?php endif; ?>
        <?php if (trim((string)($plan['supplements_notice'] ?? '')) !== ''): ?>
            <div class="alert alert-warning small mb-0">⚠ <?= nl2br(h($plan['supplements_notice'])) ?></div>
        <?php endif; ?>
    </div>
</section>
<?php endif; ?>

<?php
$textSections = [
    ['nutrition_text', 'Výživová doporučení', 'fa-utensils'],
    ['regeneration_text', 'Regenerace a spánek', 'fa-bed'],
    ['warnings_text', 'Obecná upozornění', 'fa-triangle-exclamation'],
    ['final_text', 'Závěrečné hodnocení a motivace', 'fa-flag-checkered'],
];
?>
<?php foreach ($textSections as [$field, $label, $icon]): ?>
    <?php $content = athleteTpRich($plan[$field] ?? ''); ?>
    <?php if ($content !== ''): ?>
        <section class="card athlete-page-card mb-4">
            <div class="card-header"><h2><i class="fas <?= h($icon) ?> me-2 text-warning"></i><?= h($label) ?></h2></div>
            <div class="card-body"><?= $content ?></div>
        </section>
    <?php endif; ?>
<?php endforeach; ?>

<section class="card athlete-page-card mb-4">
    <div class="card-body d-flex justify-content-between align-items-end flex-wrap gap-3">
        <div style="white-space:pre-line"><?= h($signature) ?></div>
        <div class="text-muted small">Váš trenér · TrainerApp</div>
    </div>
</section>

<?php renderAthleteFooter(); ?>
