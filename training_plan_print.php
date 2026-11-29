<?php
// ============================================================
// training_plan_print.php
// Profesionální tiskový výstup tréninkového plánu (A4).
// Přístup: trenér (vlastník plánu) nebo sportovec (přiřazený plán).
// ============================================================
require_once __DIR__ . '/includes/auth.php';
require_once __DIR__ . '/includes/functions.php';
require_once __DIR__ . '/includes/training_plan_schema.php';

$pdo    = getDB();
trainingPlansEnsureSchema($pdo);
$isPdfExport = (string)($_GET['format'] ?? '') === 'pdf';

$planId = intParam($_GET, 'id');
$plan   = null;

if (isLoggedIn()) {
    $plan = trainingPlanFetchForCoach($pdo, (int)getCurrentCoachId(), $planId);
} elseif (athleteIsLoggedIn()) {
    $stmt = $pdo->prepare(
        "SELECT * FROM training_plans
         WHERE id = ? AND athlete_id = ? AND is_template = 0 AND sent_at IS NOT NULL AND status IN ('active', 'completed')
         LIMIT 1"
    );
    $stmt->execute([$planId, (int)getCurrentAthleteId()]);
    $plan = $stmt->fetch(PDO::FETCH_ASSOC) ?: null;
    if ($plan && !trainingPlanAthleteCanView($plan)) {
        $plan = null;
    }
} else {
    header('Location: ' . BASE_URL . '/login.php');
    exit;
}

if (!$plan) {
    http_response_code(404);
    exit('Tréninkový plán nebyl nalezen nebo k němu nemáte přístup.');
}

$coachStmt = $pdo->prepare('SELECT name, username, email FROM coaches WHERE id = ? LIMIT 1');
$coachStmt->execute([(int)$plan['coach_id']]);
$coachRow = $coachStmt->fetch();
$coachDisplayName = trim((string)($coachRow['name'] ?? '')) !== '' ? (string)$coachRow['name'] : (string)($coachRow['username'] ?? '');

$goalNames   = trainingPlanGoalNames($pdo, $planId);
$tree        = trainingPlanFetchTree($pdo, $planId);
$supplements = trainingPlanFetchSupplements($pdo, $planId);

$athleteName = trim((string)($plan['athlete_first_name'] ?? '') . ' ' . (string)($plan['athlete_last_name'] ?? ''));
if ($athleteName === '' && (int)($plan['athlete_id'] ?? 0) > 0) {
    $athleteStmt = $pdo->prepare('SELECT first_name, last_name FROM athletes WHERE id = ? LIMIT 1');
    $athleteStmt->execute([(int)$plan['athlete_id']]);
    if ($athleteRow = $athleteStmt->fetch()) {
        $athleteName = trim((string)$athleteRow['first_name'] . ' ' . (string)$athleteRow['last_name']);
    }
}

$signature = trim((string)($plan['signature_text'] ?? ''));
if ($signature === '') {
    $signature = trim($coachDisplayName . "\n" . (string)($coachRow['email'] ?? ''));
}

$imageBaseUrl = BASE_URL . '/data/exercise-database/images/';

function tpPrintPhotoUrl(?string $photoPath, string $imageBaseUrl): string
{
    $photoPath = (string)$photoPath;
    if (!preg_match('#^([A-Za-z0-9_-]+)/([0-9]+\.jpg)$#i', $photoPath, $m)) {
        return '';
    }

    if (!empty($GLOBALS['isPdfExport'])) {
        $localPath = __DIR__ . '/data/exercise-database/images/' . $m[1] . '/' . $m[2];
        if (is_file($localPath)) {
            $image = file_get_contents($localPath);
            if ($image !== false) {
                return 'data:image/jpeg;base64,' . base64_encode($image);
            }
        }
        return '';
    }

    return $imageBaseUrl . rawurlencode($m[1]) . '/' . rawurlencode($m[2]);
}

function tpPrintLocalLogo(): string
{
    $path = __DIR__ . '/assets/pwa/icon-192.png';
    if (!is_file($path)) {
        return '';
    }
    $image = file_get_contents($path);

    return $image === false ? '' : 'data:image/png;base64,' . base64_encode($image);
}

function tpPrintRich(?string $html): string
{
    $html = trim((string)$html);
    if ($html === '') {
        return '';
    }
    if (function_exists('sanitizeSpecialEventHtml')) {
        $html = sanitizeSpecialEventHtml($html);
    }
    // Prostý text (bez HTML značek) převést na odstavce.
    if ($html === strip_tags($html)) {
        $html = nl2br(h($html));
    }

    return $html;
}

function tpPrintExerciseParams(array $exercise): array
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

$hasFinalSections = $supplements
    || trim((string)($plan['supplements_notice'] ?? '')) !== ''
    || trim((string)($plan['nutrition_text'] ?? '')) !== ''
    || trim((string)($plan['regeneration_text'] ?? '')) !== ''
    || trim((string)($plan['warnings_text'] ?? '')) !== ''
    || trim((string)($plan['final_text'] ?? '')) !== '';

if ($isPdfExport) {
    ob_start();
}
?>
<!DOCTYPE html>
<html lang="cs">
<head>
<meta charset="UTF-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<title>Tréninkový plán – <?= h($plan['name']) ?></title>
<style>
    :root {
        --tp-dark: #1d1d1f;
        --tp-accent: #c9a227;
        --tp-muted: #6c757d;
        --tp-line: #d9d9d9;
    }
    * { box-sizing: border-box; }
    html, body {
        margin: 0;
        padding: 0;
        background: #e8e8e8;
        font-family: 'DejaVu Sans', 'Segoe UI', Arial, sans-serif;
        color: #222;
        font-size: 11pt;
        line-height: 1.45;
    }
    .toolbar {
        position: sticky;
        top: 0;
        z-index: 50;
        background: var(--tp-dark);
        color: #fff;
        padding: 10px 18px;
        display: flex;
        gap: 10px;
        align-items: center;
        flex-wrap: wrap;
    }
    .toolbar .spacer { flex: 1; }
    .toolbar button, .toolbar a {
        background: var(--tp-accent);
        border: none;
        color: #1d1d1f;
        font-weight: 700;
        padding: 8px 16px;
        border-radius: 6px;
        cursor: pointer;
        text-decoration: none;
        font-size: 10.5pt;
    }
    .toolbar a.secondary { background: transparent; color: #fff; border: 1px solid #777; }
    .sheet {
        width: 210mm;
        min-height: 297mm;
        margin: 10mm auto;
        background: #fff;
        box-shadow: 0 2px 14px rgba(0,0,0,.25);
        padding: 16mm 15mm;
    }

    /* ---------- Titulní strana ---------- */
    .cover { display: flex; flex-direction: column; min-height: 260mm; }
    .cover-brand { display: flex; align-items: center; gap: 10px; }
    .cover-brand img { width: 44px; height: 44px; border-radius: 10px; }
    .cover-brand span { font-size: 13pt; font-weight: 700; letter-spacing: .14em; text-transform: uppercase; }
    .cover-rule { height: 3px; background: var(--tp-accent); margin: 8mm 0 14mm; border: none; }
    .cover h1 { font-size: 26pt; margin: 0 0 4mm; line-height: 1.2; color: var(--tp-dark); }
    .cover .subtitle { font-size: 12pt; color: var(--tp-muted); text-transform: uppercase; letter-spacing: .1em; margin-bottom: 12mm; }
    .cover-grid { display: grid; grid-template-columns: 1fr 1fr; gap: 6mm 10mm; margin-bottom: 12mm; }
    .cover-grid .item .label { font-size: 8.5pt; text-transform: uppercase; letter-spacing: .08em; color: var(--tp-muted); margin-bottom: 1mm; }
    .cover-grid .item .value { font-size: 12pt; font-weight: 600; }
    .cover-goals { margin-bottom: 10mm; }
    .cover-goals .goal {
        display: inline-block;
        border: 1.2pt solid var(--tp-accent);
        border-radius: 999px;
        padding: 1.2mm 4mm;
        margin: 0 2mm 2mm 0;
        font-size: 10pt;
        font-weight: 600;
    }
    .cover-intro { border-left: 3pt solid var(--tp-accent); padding-left: 5mm; }
    .cover-intro h3 { margin: 0 0 2mm; font-size: 11pt; text-transform: uppercase; letter-spacing: .06em; }
    .cover-footer { margin-top: auto; padding-top: 8mm; border-top: .6pt solid var(--tp-line); color: var(--tp-muted); font-size: 9pt; display: flex; justify-content: space-between; }

    /* ---------- Týdny ---------- */
    .week { page-break-before: always; }
    .week-header {
        background: var(--tp-dark);
        color: #fff;
        padding: 4mm 6mm;
        border-radius: 2.5mm;
        margin-bottom: 5mm;
        display: flex;
        justify-content: space-between;
        align-items: baseline;
    }
    .week-header h2 { margin: 0; font-size: 15pt; }
    .week-header .plan-name { font-size: 9pt; color: #cfcfcf; }
    .week-note { font-style: italic; color: var(--tp-muted); margin: -2mm 0 5mm; font-size: 10pt; }

    .day { border: .6pt solid var(--tp-line); border-radius: 2.5mm; margin-bottom: 4mm; break-inside: avoid-page; overflow: hidden; }
    .day-header { background: #f2f2f2; padding: 2.5mm 5mm; font-weight: 700; font-size: 11pt; display: flex; justify-content: space-between; align-items: center; }
    .day-body { padding: 3mm 5mm; }
    .day.rest { background: #faf6ea; border-color: #e4d9b0; }
    .day.rest .day-header { background: #efe6c8; color: #6b5b1e; }
    .day .empty { color: #a0a0a0; font-size: 9.5pt; font-style: italic; }
    .rest-label { font-weight: 700; letter-spacing: .1em; text-transform: uppercase; color: #6b5b1e; font-size: 10pt; }
    .rest-note { color: #6b5b1e; font-size: 10pt; margin-top: 1mm; }

    .activity { margin-bottom: 4mm; }
    .activity:last-child { margin-bottom: 0; }
    .activity-header { border-bottom: 1pt solid var(--tp-accent); padding-bottom: 1mm; margin-bottom: 2mm; }
    .activity-header .name { font-weight: 700; font-size: 11pt; }
    .activity-header .meta { color: var(--tp-muted); font-size: 9pt; }
    .activity .description { font-size: 10pt; margin-bottom: 2mm; }
    .activity .note { font-size: 9.5pt; font-style: italic; color: var(--tp-muted); margin-top: 1.5mm; }

    .exercise { display: flex; gap: 4mm; padding: 2mm 0; border-bottom: .4pt dotted var(--tp-line); break-inside: avoid; }
    .exercise:last-child { border-bottom: none; }
    .exercise img { width: 22mm; height: 22mm; object-fit: cover; border-radius: 1.5mm; border: .5pt solid var(--tp-line); flex-shrink: 0; }
    .exercise .content { flex: 1; }
    .exercise .name { font-weight: 600; font-size: 10.5pt; }
    .exercise .desc { font-size: 9pt; color: #444; margin-top: .5mm; white-space: pre-line; }
    .exercise .params { margin-top: 1.2mm; }
    .exercise .params span {
        display: inline-block;
        border: .5pt solid #bbb;
        border-radius: 1mm;
        padding: .4mm 2mm;
        margin: 0 1.5mm 1mm 0;
        font-size: 8.5pt;
    }
    .exercise .params span b { font-weight: 700; }
    .exercise .note { font-size: 9pt; font-style: italic; color: var(--tp-muted); margin-top: 1mm; }

    /* ---------- Závěrečné sekce ---------- */
    .final { page-break-before: always; }
    .final h2 {
        font-size: 14pt;
        border-bottom: 1.5pt solid var(--tp-accent);
        padding-bottom: 1.5mm;
        margin: 8mm 0 4mm;
    }
    .final h2:first-child { margin-top: 0; }
    .final .section { break-inside: avoid-page; }
    table.supplements { width: 100%; border-collapse: collapse; font-size: 9.5pt; }
    table.supplements th, table.supplements td { border: .5pt solid var(--tp-line); padding: 2mm 2.5mm; text-align: left; vertical-align: top; }
    table.supplements th { background: #f2f2f2; font-size: 8.5pt; text-transform: uppercase; letter-spacing: .05em; }
    .notice { background: #faf6ea; border: .6pt solid #e4d9b0; border-radius: 2mm; padding: 3mm 4mm; font-size: 9.5pt; margin-top: 3mm; }
    .signature { margin-top: 10mm; display: flex; justify-content: space-between; align-items: flex-end; }
    .signature .sig-block { white-space: pre-line; font-size: 10.5pt; }
    .signature .sig-line { border-top: .6pt solid #555; padding-top: 1.5mm; min-width: 55mm; text-align: center; font-size: 9pt; color: var(--tp-muted); }
    .doc-footer { margin-top: 8mm; padding-top: 3mm; border-top: .6pt solid var(--tp-line); color: var(--tp-muted); font-size: 8.5pt; display: flex; justify-content: space-between; }

    @page { size: A4; margin: 12mm; }
    @media print {
        html, body { background: #fff; }
        .toolbar { display: none !important; }
        .sheet {
            width: auto;
            min-height: 0;
            margin: 0;
            box-shadow: none;
            padding: 0;
        }
        .week, .final { page-break-before: always; }
        a { color: inherit; text-decoration: none; }
    }
</style>
</head>
<body>

<div class="toolbar">
    <strong><i></i>Tiskový náhled tréninkového plánu</strong>
    <span class="spacer"></span>
    <?php if (isLoggedIn()): ?>
        <a class="secondary" href="<?= BASE_URL ?>/training_plan_edit.php?id=<?= (int)$plan['id'] ?>">← Zpět do editoru</a>
    <?php elseif (athleteIsLoggedIn()): ?>
        <a class="secondary" href="<?= BASE_URL ?>/athlete_training_plan_detail.php?id=<?= (int)$plan['id'] ?>">← Zpět na plán</a>
    <?php endif; ?>
    <a href="<?= h(BASE_URL . '/training_plan_print.php?id=' . (int)$plan['id'] . '&format=pdf') ?>">⬇ Stáhnout PDF</a>
    <button type="button" onclick="window.print()">🖨 Tisk</button>
</div>

<!-- ==================== TITULNÍ STRANA ==================== -->
<div class="sheet">
    <div class="cover">
        <div class="cover-brand">
            <img src="<?= h($isPdfExport ? tpPrintLocalLogo() : BASE_URL . '/assets/pwa/icon-192.png') ?>" alt="TrainerApp">
            <span>TrainerApp</span>
        </div>
        <hr class="cover-rule">
        <div class="subtitle">Individuální tréninkový plán</div>
        <h1><?= h($plan['name']) ?></h1>

        <div class="cover-grid">
            <?php if ($athleteName !== ''): ?>
                <div class="item">
                    <div class="label">Sportovec</div>
                    <div class="value"><?= h($athleteName) ?></div>
                </div>
            <?php endif; ?>
            <div class="item">
                <div class="label">Trenér</div>
                <div class="value"><?= h($coachDisplayName) ?></div>
            </div>
            <?php if ($plan['valid_from'] || $plan['valid_to']): ?>
                <div class="item">
                    <div class="label">Platnost plánu</div>
                    <div class="value">
                        <?= $plan['valid_from'] ? h(date('j. n. Y', strtotime($plan['valid_from']))) : '…' ?>
                        –
                        <?= $plan['valid_to'] ? h(date('j. n. Y', strtotime($plan['valid_to']))) : '…' ?>
                    </div>
                </div>
            <?php endif; ?>
            <?php if (trim((string)($plan['athlete_email'] ?? '')) !== '' || trim((string)($plan['athlete_phone'] ?? '')) !== ''): ?>
                <div class="item">
                    <div class="label">Kontakt sportovce</div>
                    <div class="value" style="font-size:10.5pt">
                        <?= h(implode(' · ', array_filter([trim((string)($plan['athlete_email'] ?? '')), trim((string)($plan['athlete_phone'] ?? ''))]))) ?>
                    </div>
                </div>
            <?php endif; ?>
            <?php if ($plan['athlete_weight_kg'] !== null): ?>
                <div class="item">
                    <div class="label">Aktuální hmotnost</div>
                    <div class="value"><?= h(rtrim(rtrim(number_format((float)$plan['athlete_weight_kg'], 1, ',', ' '), '0'), ',')) ?> kg</div>
                </div>
            <?php endif; ?>
            <div class="item">
                <div class="label">Rozsah plánu</div>
                <div class="value"><?= count($tree) ?> týdnů</div>
            </div>
        </div>

        <?php if ($goalNames): ?>
            <div class="cover-goals">
                <div class="label" style="font-size:8.5pt;text-transform:uppercase;letter-spacing:.08em;color:var(--tp-muted);margin-bottom:2mm">Cíle tréninkového plánu</div>
                <?php foreach ($goalNames as $goalName): ?>
                    <span class="goal"><?= h($goalName) ?></span>
                <?php endforeach; ?>
            </div>
        <?php endif; ?>

        <?php $intro = tpPrintRich($plan['description'] ?? ''); ?>
        <?php if ($intro !== ''): ?>
            <div class="cover-intro">
                <h3>Slovo trenéra</h3>
                <div><?= $intro ?></div>
            </div>
        <?php endif; ?>

        <div class="cover-footer">
            <span>Vypracoval: <?= h($coachDisplayName) ?></span>
            <span>Dokument vytvořen <?= h(date('j. n. Y')) ?></span>
        </div>
    </div>
</div>

<!-- ==================== TÝDNY ==================== -->
<?php foreach ($tree as $week): ?>
    <div class="sheet week">
        <div class="week-header">
            <h2>
                <?= (int)$week['position'] ?>. týden
                <?php if ($week['period_label'] !== ''): ?><span> · <?= h($week['period_label']) ?></span><?php endif; ?>
            </h2>
            <span class="plan-name"><?= h($plan['name']) ?><?= $athleteName !== '' ? ' · ' . h($athleteName) : '' ?></span>
        </div>
        <?php if (trim((string)($week['note'] ?? '')) !== ''): ?>
            <p class="week-note"><?= h($week['note']) ?></p>
        <?php endif; ?>

        <?php foreach ($week['days'] as $day): ?>
            <div class="day<?= (int)$day['is_rest'] === 1 ? ' rest' : '' ?>">
                <div class="day-header">
                    <span>
                        <?= h(TRAINING_PLAN_DAY_NAMES[(int)$day['weekday']] ?? '') ?>
                        <?php if ($day['date_label'] !== ''): ?> · <?= h($day['date_label']) ?><?php endif; ?>
                        <?php if ($day['in_period'] === false): ?> (mimo platnost)<?php endif; ?>
                    </span>
                    <?php if ((int)$day['is_rest'] === 1): ?>
                        <span class="rest-label">Odpočinek</span>
                    <?php endif; ?>
                </div>
                <div class="day-body">
                    <?php if ((int)$day['is_rest'] === 1): ?>
                        <?php if (trim((string)($day['rest_note'] ?? '')) !== ''): ?>
                            <div class="rest-note"><?= nl2br(h($day['rest_note'])) ?></div>
                        <?php else: ?>
                            <div class="rest-note">Den věnovaný regeneraci a odpočinku.</div>
                        <?php endif; ?>
                    <?php elseif (empty($day['activities'])): ?>
                        <div class="empty">Bez naplánované aktivity</div>
                    <?php endif; ?>

                    <?php foreach ($day['activities'] as $activity): ?>
                        <div class="activity">
                            <div class="activity-header">
                                <span class="name"><?= h($activity['name']) ?></span>
                                <?php
                                $activityMeta = array_filter([
                                    $activity['activity_type_name'] ?? null,
                                    trim((string)($activity['duration'] ?? '')) !== '' ? $activity['duration'] : null,
                                    trim((string)($activity['intensity'] ?? '')) !== '' ? 'intenzita: ' . $activity['intensity'] : null,
                                ]);
                                ?>
                                <?php if ($activityMeta): ?>
                                    <span class="meta"> · <?= h(implode(' · ', $activityMeta)) ?></span>
                                <?php endif; ?>
                            </div>
                            <?php if (trim((string)($activity['description'] ?? '')) !== ''): ?>
                                <div class="description"><?= nl2br(h($activity['description'])) ?></div>
                            <?php endif; ?>

                            <?php foreach ($activity['exercises'] as $exercise): ?>
                                <div class="exercise">
                                    <?php $exercisePhoto = tpPrintPhotoUrl($exercise['photo_path'] ?? null, $imageBaseUrl); ?>
                                    <?php if ($exercisePhoto !== ''): ?>
                                        <img src="<?= h($exercisePhoto) ?>" alt="">
                                    <?php endif; ?>
                                    <div class="content">
                                        <div class="name"><?= h($exercise['name']) ?></div>
                                        <?php if (trim((string)($exercise['description'] ?? '')) !== ''): ?>
                                            <div class="desc"><?= h($exercise['description']) ?></div>
                                        <?php endif; ?>
                                        <?php $exerciseParams = tpPrintExerciseParams($exercise); ?>
                                        <?php if ($exerciseParams): ?>
                                            <div class="params">
                                                <?php foreach ($exerciseParams as $label => $value): ?>
                                                    <span><b><?= h($label) ?>:</b> <?= h((string)$value) ?></span>
                                                <?php endforeach; ?>
                                            </div>
                                        <?php endif; ?>
                                        <?php if (trim((string)($exercise['note'] ?? '')) !== ''): ?>
                                            <div class="note"><?= h($exercise['note']) ?></div>
                                        <?php endif; ?>
                                    </div>
                                </div>
                            <?php endforeach; ?>

                            <?php if (trim((string)($activity['note'] ?? '')) !== ''): ?>
                                <div class="note">Poznámka trenéra: <?= h($activity['note']) ?></div>
                            <?php endif; ?>
                        </div>
                    <?php endforeach; ?>
                </div>
            </div>
        <?php endforeach; ?>

        <div class="doc-footer">
            <span><?= h($plan['name']) ?></span>
            <span><?= (int)$week['position'] ?>. týden · TrainerApp</span>
        </div>
    </div>
<?php endforeach; ?>

<!-- ==================== ZÁVĚREČNÉ SEKCE ==================== -->
<?php if ($hasFinalSections): ?>
    <div class="sheet final">
        <?php if ($supplements): ?>
            <div class="section">
                <h2>Doporučená suplementace</h2>
                <table class="supplements">
                    <thead>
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
                                        <br><span style="font-size:8.5pt;color:#666"><?= h($supplement['note']) ?></span>
                                    <?php endif; ?>
                                </td>
                                <td><?= h(trim(implode(' ', array_filter([(string)($supplement['amount'] ?? ''), (string)($supplement['unit'] ?? '')])))) ?: '–' ?></td>
                                <td><?= h((string)($supplement['time_of_day'] ?? '')) ?: '–' ?></td>
                                <td><?= h((string)($supplement['training_relation'] ?? '')) ?: '–' ?></td>
                                <td><?= h((string)($supplement['duration'] ?? '')) ?: '–' ?></td>
                            </tr>
                        <?php endforeach; ?>
                    </tbody>
                </table>
            </div>
        <?php endif; ?>

        <?php if (trim((string)($plan['supplements_notice'] ?? '')) !== ''): ?>
            <div class="notice">⚠ <?= nl2br(h($plan['supplements_notice'])) ?></div>
        <?php endif; ?>

        <?php $nutrition = tpPrintRich($plan['nutrition_text'] ?? ''); ?>
        <?php if ($nutrition !== ''): ?>
            <div class="section"><h2>Výživová doporučení</h2><div><?= $nutrition ?></div></div>
        <?php endif; ?>

        <?php $regeneration = tpPrintRich($plan['regeneration_text'] ?? ''); ?>
        <?php if ($regeneration !== ''): ?>
            <div class="section"><h2>Regenerace a spánek</h2><div><?= $regeneration ?></div></div>
        <?php endif; ?>

        <?php $warnings = tpPrintRich($plan['warnings_text'] ?? ''); ?>
        <?php if ($warnings !== ''): ?>
            <div class="section"><h2>Obecná upozornění</h2><div><?= $warnings ?></div></div>
        <?php endif; ?>

        <?php $finalText = tpPrintRich($plan['final_text'] ?? ''); ?>
        <?php if ($finalText !== ''): ?>
            <div class="section"><h2>Závěrečné hodnocení a motivace</h2><div><?= $finalText ?></div></div>
        <?php endif; ?>

        <div class="signature">
            <div class="sig-block"><?= nl2br(h($signature)) ?></div>
            <div class="sig-line">podpis trenéra</div>
        </div>

        <div class="doc-footer">
            <span><?= h($plan['name']) ?></span>
            <span>Dokument vytvořen <?= h(date('j. n. Y')) ?> · TrainerApp</span>
        </div>
    </div>
<?php endif; ?>

</body>
</html>
<?php
if ($isPdfExport) {
    $autoload = __DIR__ . '/vendor/autoload.php';
    if (!is_file($autoload)) {
        ob_end_clean();
        http_response_code(503);
        header('Content-Type: text/plain; charset=UTF-8');
        exit('Export PDF není nakonfigurován. Na serveru spusťte composer install.');
    }

    require_once $autoload;
    $html = ob_get_clean();

    try {
        $options = new \Dompdf\Options();
        $options->set('isRemoteEnabled', false);
        $options->set('isHtml5ParserEnabled', true);
        $options->set('defaultFont', 'DejaVu Sans');
        $options->setDefaultMediaType('print');

        $dompdf = new \Dompdf\Dompdf($options);
        $dompdf->setPaper('A4', 'portrait');
        $dompdf->loadHtml($html, 'UTF-8');
        $dompdf->render();
        $dompdf->getCanvas()->page_text(
            470,
            824,
            'Strana {PAGE_NUM} / {PAGE_COUNT}',
            $dompdf->getFontMetrics()->getFont('DejaVu Sans', 'normal'),
            8,
            [0.35, 0.35, 0.35]
        );

        $safeName = iconv('UTF-8', 'ASCII//TRANSLIT//IGNORE', (string)$plan['name']);
        $safeName = preg_replace('/[^A-Za-z0-9_-]+/', '-', (string)$safeName) ?? '';
        $safeName = trim($safeName, '-_');
        if ($safeName === '') {
            $safeName = 'treninkovy-plan';
        }
        $dompdf->stream($safeName . '.pdf', ['Attachment' => true]);
    } catch (Throwable $e) {
        error_log('Training plan PDF export failed: ' . $e->getMessage());
        http_response_code(500);
        header('Content-Type: text/plain; charset=UTF-8');
        echo 'PDF se nepodařilo vygenerovat. Zkuste to prosím znovu.';
    }
}
?>
