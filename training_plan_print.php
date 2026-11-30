<?php
// ============================================================
// training_plan_print.php
// Profesionální tiskový výstup tréninkového plánu (A4).
// Přístup: trenér (vlastník plánu) nebo sportovec (přiřazený plán).
// ============================================================
require_once __DIR__ . '/includes/auth.php';
require_once __DIR__ . '/includes/functions.php';
require_once __DIR__ . '/includes/training_plan_access.php';
require_once __DIR__ . '/includes/training_plan_schema.php';
require_once __DIR__ . '/includes/push_notifications.php';

$isEmailSend = $_SERVER['REQUEST_METHOD'] === 'POST'
    && (string)($_POST['action'] ?? '') === 'email_pdf';
if ($_SERVER['REQUEST_METHOD'] === 'POST' && !$isEmailSend) {
    http_response_code(405);
    exit('Nepodporovaná akce.');
}
if ($isEmailSend && (!isLoggedIn() || (int)getCurrentCoachId() <= 0)) {
    http_response_code(403);
    exit('Tuto akci může provést pouze trenér.');
}
if ($isEmailSend && !verifyCsrf($_POST['csrf_token'] ?? '')) {
    http_response_code(403);
    exit('Neplatný bezpečnostní token.');
}

function trainingPlanPrintEmailRedirect(int $planId, string $returnTo): void
{
    if ($returnTo === 'dashboard') {
        $target = BASE_URL . '/training_plans.php?tab=athletes';
    } elseif ($returnTo === 'external') {
        $target = BASE_URL . '/training_plans.php?tab=external';
    } elseif ($returnTo === 'plans') {
        $target = BASE_URL . '/training_plans.php?tab=plans';
    } elseif ($returnTo === 'registered') {
        $target = BASE_URL . '/training_plans.php?tab=registered';
    } else {
        $target = BASE_URL . '/training_plan_edit.php?id=' . $planId;
    }
    redirect($target);
}

$pdo    = getDB();
trainingPlansEnsureSchema($pdo);
if ($isEmailSend && !trainingPlanAccessIsEnabled($pdo, (int)getCurrentCoachId())) {
    flash('warning', 'Tréninkové plány zatím nemáte zpřístupněné.');
    redirect(BASE_URL . '/dashboard.php');
}
$isPdfExport = $isEmailSend || (string)($_GET['format'] ?? '') === 'pdf';

$planId = $isEmailSend ? intParam($_POST, 'plan_id') : intParam($_GET, 'id');
$emailReturnTo = in_array((string)($_POST['return_to'] ?? ''), ['dashboard', 'editor', 'external', 'plans', 'registered'], true)
    ? (string)$_POST['return_to']
    : 'editor';
$plan   = null;

if (isLoggedIn()) {
    $plan = trainingPlanFetchForCoach($pdo, (int)getCurrentCoachId(), $planId);
} elseif (athleteIsLoggedIn()) {
    $stmt = $pdo->prepare(
        "SELECT p.*,
                (SELECT COUNT(*) FROM training_plan_weeks w WHERE w.plan_id = p.id) AS week_count,
                (SELECT COALESCE(SUM(w.is_complete), 0) FROM training_plan_weeks w WHERE w.plan_id = p.id) AS completed_week_count
         FROM training_plans p
         WHERE p.id = ? AND p.athlete_id = ? AND p.is_template = 0 AND p.sent_at IS NOT NULL AND p.status IN ('active', 'completed')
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

$recipientEmail = '';
$wasPlanAlreadySent = !empty($plan['sent_at']);
if ($isEmailSend) {
    if (
        (int)$plan['is_template'] === 1
        || !in_array((string)$plan['status'], ['draft', 'active', 'completed'], true)
    ) {
        flash('danger', 'E-mailem lze odeslat pouze běžný aktivní nebo připravovaný plán.');
        trainingPlanPrintEmailRedirect($planId, $emailReturnTo);
    }

    $weekProgressStmt = $pdo->prepare(
        'SELECT COUNT(*) AS week_count, COALESCE(SUM(is_complete), 0) AS completed_week_count
         FROM training_plan_weeks
         WHERE plan_id = ?'
    );
    $weekProgressStmt->execute([$planId]);
    $weekProgress = $weekProgressStmt->fetch(PDO::FETCH_ASSOC) ?: [];
    $completionPercent = trainingPlanCompletionProgress(
        $plan['completion_json'] === null ? null : (string)$plan['completion_json'],
        (int)($weekProgress['completed_week_count'] ?? 0),
        (int)($weekProgress['week_count'] ?? 0)
    );
    if ($completionPercent < 100) {
        flash('warning', 'PDF lze e-mailem odeslat až po dokončení všech sekcí a týdnů na 100 %.');
        trainingPlanPrintEmailRedirect($planId, $emailReturnTo);
    }

    $recipientEmail = trim((string)($plan['athlete_email'] ?? ''));
    if ($recipientEmail === '' && (int)($plan['athlete_id'] ?? 0) > 0) {
        $recipientStmt = $pdo->prepare('SELECT email FROM athletes WHERE id = ? AND coach_id = ? LIMIT 1');
        $recipientStmt->execute([(int)$plan['athlete_id'], (int)getCurrentCoachId()]);
        $recipientEmail = trim((string)$recipientStmt->fetchColumn());
    }
    if (!filter_var($recipientEmail, FILTER_VALIDATE_EMAIL)) {
        flash('danger', 'U plánu není uložen platný e-mail sportovce.');
        trainingPlanPrintEmailRedirect($planId, $emailReturnTo);
    }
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
$uploadedExerciseImageBaseUrl = BASE_URL . '/uploads/exercises/';

function tpPrintPhotoUrl(?string $photoPath, string $imageBaseUrl, string $uploadedExerciseImageBaseUrl): string
{
    $photoPath = (string)$photoPath;
    if (preg_match('/^uploads-exercises:([A-Za-z0-9_-]+\.(?:jpe?g|png|gif|webp))$/i', $photoPath, $uploadedMatch)) {
        $localPath = __DIR__ . '/uploads/exercises/' . $uploadedMatch[1];
        if (!is_file($localPath)) {
            return '';
        }

        if (!empty($GLOBALS['isPdfExport'])) {
            $mime = mime_content_type($localPath);
            if (!in_array($mime, ['image/jpeg', 'image/png', 'image/gif', 'image/webp'], true)) {
                return '';
            }
            $image = file_get_contents($localPath);
            return $image !== false ? 'data:' . $mime . ';base64,' . base64_encode($image) : '';
        }

        return $uploadedExerciseImageBaseUrl . rawurlencode($uploadedMatch[1]);
    }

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

function tpPrintCellValue(?string $value): string
{
    $value = trim((string)$value);

    return $value === '' ? '–' : $value;
}

function tpPrintWeightValue(?string $weight): string
{
    $weight = trim((string)$weight);
    if ($weight === '') {
        return '–';
    }

    return preg_match('/[a-zA-Z%]/', $weight) ? $weight : $weight . ' kg';
}

/**
 * Krátké doplňkové parametry cviku (mimo hlavní sloupce tabulky).
 */
function tpPrintExerciseExtras(array $exercise): array
{
    $extras = [];
    if (trim((string)($exercise['duration'] ?? '')) !== '') {
        $extras[] = 'Délka: ' . (preg_match('/[a-zA-Z]/', (string)$exercise['duration']) ? $exercise['duration'] : $exercise['duration'] . ' s');
    }
    if (trim((string)($exercise['distance'] ?? '')) !== '') {
        $extras[] = 'Vzdálenost: ' . $exercise['distance'];
    }
    if (trim((string)($exercise['tempo'] ?? '')) !== '') {
        $extras[] = 'Tempo: ' . $exercise['tempo'];
    }
    if (trim((string)($exercise['rpe'] ?? '')) !== '') {
        $extras[] = 'RPE: ' . $exercise['rpe'];
    }

    return $extras;
}

// ------------------------------------------------------------
// Závěrečná sekce "TECHNIKA PROVEDENÍ CVIKŮ":
// dlouhé instrukce k provedení se sbírají z celého plánu,
// řadí se podle tréninkových dnů a deduplikují podle cviku.
// ------------------------------------------------------------
$techniqueGroups = [];
$techniqueSeen = [];
$techniqueMultiWeek = count($tree) > 1;
foreach ($tree as $techWeek) {
    foreach ($techWeek['days'] as $techDay) {
        if ((int)$techDay['is_rest'] === 1) {
            continue;
        }
        $items = [];
        foreach ($techDay['activities'] as $techActivity) {
            foreach ($techActivity['exercises'] as $techExercise) {
                $instruction = trim((string)($techExercise['description'] ?? ''));
                if ($instruction === '') {
                    continue;
                }
                $dedupeKey = mb_strtolower(trim((string)$techExercise['name'])) . '|' . md5($instruction);
                if (isset($techniqueSeen[$dedupeKey])) {
                    continue;
                }
                $techniqueSeen[$dedupeKey] = true;
                $items[] = [
                    'name' => (string)$techExercise['name'],
                    'text' => $instruction,
                ];
            }
        }
        if ($items) {
            $label = ($techniqueMultiWeek ? (int)$techWeek['position'] . '. týden · ' : '')
                . (TRAINING_PLAN_DAY_NAMES[(int)$techDay['weekday']] ?? '');
            if ((string)$techDay['date_label'] !== '') {
                $label .= ' · ' . $techDay['date_label'];
            }
            $techniqueGroups[] = ['label' => $label, 'items' => $items];
        }
    }
}
unset($techniqueSeen, $techWeek, $techDay, $techActivity, $techExercise);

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
    /* Pozn.: PDF generuje dompdf – nepodporuje flexbox, grid ani var(),
       proto je layout postaven na tabulkách a literálních barvách.
       Barvy TrainerApp: tmavá #1d1d1f, zlatá #c9a227. */
    * { box-sizing: border-box; }
    html, body {
        margin: 0;
        padding: 0;
        background: #e8e8e8;
        font-family: 'DejaVu Sans', 'Segoe UI', Arial, sans-serif;
        color: #222;
        font-size: 9pt;
        line-height: 1.35;
    }
    .toolbar {
        position: sticky;
        top: 0;
        z-index: 50;
        background: #1d1d1f;
        color: #fff;
        padding: 10px 18px;
        display: flex;
        gap: 10px;
        align-items: center;
        flex-wrap: wrap;
    }
    .toolbar .spacer { flex: 1; }
    .toolbar button, .toolbar a {
        background: #c9a227;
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
        margin: 10mm auto;
        background: #fff;
        box-shadow: 0 2px 14px rgba(0,0,0,.25);
        padding: 11mm 12mm 14mm;
    }

    table { border-collapse: collapse; }
    .keep { page-break-inside: avoid; }

    /* ---------- Hlavička dokumentu ---------- */
    .doc-head { width: 100%; }
    .doc-head td { vertical-align: middle; padding: 0; }
    .doc-head .dh-logo { width: 11mm; }
    .doc-head .dh-logo img { width: 9.5mm; height: 9.5mm; border-radius: 2mm; display: block; }
    .doc-head .dh-brand { font-size: 12pt; font-weight: 700; letter-spacing: .14em; color: #1d1d1f; }
    .doc-head .dh-brand span { display: block; font-size: 7pt; font-weight: 400; letter-spacing: .1em; text-transform: uppercase; color: #6c757d; margin-top: .5mm; }
    .doc-head .dh-right { text-align: right; font-size: 7.5pt; color: #6c757d; line-height: 1.45; }
    .gold-rule { height: 1.2mm; background: #c9a227; margin: 2.5mm 0 3.5mm; font-size: 0; line-height: 0; }
    h1.plan-title { font-size: 16.5pt; margin: 0 0 3mm; line-height: 1.15; color: #1d1d1f; }

    .meta-bar { width: 100%; background: #f5f5f3; border: .5pt solid #dcdcdc; margin-bottom: 2.5mm; }
    .meta-bar td { padding: 1.6mm 3mm; border-left: .5pt solid #dcdcdc; vertical-align: top; }
    .meta-bar td:first-child { border-left: none; }
    .meta-bar .label { font-size: 6.5pt; text-transform: uppercase; letter-spacing: .08em; color: #6c757d; }
    .meta-bar .value { font-size: 9pt; font-weight: 700; color: #1d1d1f; margin-top: .4mm; }

    .goals { margin: 0 0 2.5mm; }
    .goals .goals-label { display: inline; font-size: 6.5pt; text-transform: uppercase; letter-spacing: .08em; color: #6c757d; margin-right: 2mm; }
    .goals .goal {
        display: inline-block;
        border: .8pt solid #c9a227;
        border-radius: 999px;
        padding: .6mm 3mm;
        margin: 0 1.5mm 1mm 0;
        font-size: 7.5pt;
        font-weight: 700;
        color: #1d1d1f;
    }
    .intro {
        border-left: 2.5pt solid #c9a227;
        background: #faf9f5;
        padding: 2mm 3mm;
        margin-bottom: 3.5mm;
        font-size: 8.5pt;
    }
    .intro .intro-title { font-size: 7pt; font-weight: 700; text-transform: uppercase; letter-spacing: .08em; color: #6c757d; margin-bottom: 1mm; }

    /* ---------- Týdny ---------- */
    .week-head { width: 100%; background: #1d1d1f; margin: 3.5mm 0 1.6mm; border-left: 2.5mm solid #c9a227; }
    .week-head td { padding: 1.8mm 3mm; color: #fff; }
    .week-head .wh-title { font-size: 10.5pt; font-weight: 700; }
    .week-head .wh-period { font-size: 8pt; font-weight: 400; color: #e2cf8f; }
    .week-head .wh-right { text-align: right; font-size: 7pt; color: #bdbdbd; }
    .week-note { font-style: italic; color: #6c757d; margin: 0 0 1.6mm; font-size: 7.5pt; }

    /* ---------- Dny a cviky ---------- */
    .day-t { width: 100%; margin-bottom: 1.8mm; border: .5pt solid #d5d5d5; }
    .day-t .day-h td {
        background: #ececea;
        border-bottom: .8pt solid #c9a227;
        padding: 1.3mm 2.5mm;
        font-weight: 700;
        font-size: 8.5pt;
        color: #1d1d1f;
    }
    .day-t .day-h .dh-flag { text-align: right; font-size: 7pt; font-weight: 700; letter-spacing: .1em; text-transform: uppercase; color: #8a7417; }
    .day-t .cols th {
        background: #fafaf8;
        border-bottom: .5pt solid #d5d5d5;
        padding: .8mm 1.5mm;
        font-size: 6.5pt;
        font-weight: 700;
        text-transform: uppercase;
        letter-spacing: .06em;
        color: #6c757d;
        text-align: center;
    }
    .day-t .cols th.cvik { text-align: left; padding-left: 2.5mm; }
    .day-t .col-num { width: 13mm; }
    .day-t .col-val { width: 19mm; }
    .day-t td.c { text-align: center; font-size: 8.5pt; padding: 1mm 1mm; border-bottom: .4pt solid #e3e3e3; border-left: .4pt dotted #e0e0e0; font-weight: 700; color: #1d1d1f; }
    .day-t tr.ex td { border-bottom: .4pt solid #e3e3e3; }
    .day-t tr.ex:last-child td { border-bottom: none; }
    .day-t td.exc { padding: .8mm 1.5mm .8mm 2.5mm; border-bottom: .4pt solid #e3e3e3; }
    .exn { width: 100%; }
    .exn td { padding: 0; vertical-align: middle; }
    .exn .img-cell { width: 12mm; padding-right: 1.8mm; }
    .exn img { width: 10.5mm; height: 10.5mm; object-fit: cover; border-radius: 1mm; border: .4pt solid #d5d5d5; display: block; }
    .exn .n { font-weight: 700; font-size: 8.5pt; color: #1d1d1f; }
    .exn .n .num { color: #c9a227; font-weight: 700; }
    .exn .extra { font-size: 7pt; color: #6c757d; margin-top: .4mm; }
    .exn .xnote { font-size: 7pt; font-style: italic; color: #8a7417; margin-top: .3mm; }

    .act td {
        background: #f7f3e6;
        border-bottom: .5pt solid #e4d9b0;
        padding: 1mm 2.5mm;
        font-size: 8pt;
        color: #1d1d1f;
    }
    .act .a-name { font-weight: 700; }
    .act .a-meta { color: #8a7417; font-size: 7pt; }
    .act .a-desc { font-size: 7.5pt; color: #555; margin-top: .4mm; }
    .act .a-note { font-size: 7pt; font-style: italic; color: #8a7417; margin-top: .3mm; }

    .day-t.rest-t { border-color: #e4d9b0; margin-bottom: 1.8mm; }
    .day-t.rest-t td { background: #faf6ea; padding: 1.3mm 2.5mm; font-size: 8.5pt; }
    .day-t.rest-t .r-day { font-weight: 700; color: #1d1d1f; }
    .day-t.rest-t .r-flag { text-align: right; font-weight: 700; letter-spacing: .1em; text-transform: uppercase; color: #8a7417; font-size: 7.5pt; }
    .day-t.rest-t .r-note { font-size: 7.5pt; color: #6b5b1e; border-top: .4pt solid #eee3bd; }
    .empty-note { font-size: 7.5pt; font-style: italic; color: #a0a0a0; padding: 1mm 2.5mm; }

    /* ---------- Technika provedení cviků ---------- */
    h2.tech-title {
        font-size: 12.5pt;
        color: #1d1d1f;
        border-bottom: 1.2pt solid #c9a227;
        padding-bottom: 1mm;
        margin: 5mm 0 1.5mm;
        letter-spacing: .04em;
    }
    .tech-lead { font-size: 7.5pt; color: #6c757d; margin: 0 0 2.5mm; }
    .tech-day {
        background: #ececea;
        border-left: 2mm solid #c9a227;
        padding: 1.2mm 2.5mm;
        font-size: 8.5pt;
        font-weight: 700;
        color: #1d1d1f;
        margin: 2.5mm 0 1.2mm;
    }
    .tech-item { page-break-inside: avoid; margin: 0 0 1.8mm; padding-left: 2.5mm; }
    .tech-item .ti-name { font-weight: 700; font-size: 8.5pt; color: #1d1d1f; }
    .tech-item .ti-text { font-size: 8pt; color: #333; margin-top: .4mm; white-space: pre-line; }

    /* ---------- Závěrečné sekce ---------- */
    .final h2 {
        font-size: 11pt;
        color: #1d1d1f;
        border-bottom: 1pt solid #c9a227;
        padding-bottom: .8mm;
        margin: 4mm 0 1.5mm;
    }
    .final .section { margin-bottom: 2.5mm; font-size: 8.5pt; }
    table.supplements { width: 100%; font-size: 8pt; }
    table.supplements th, table.supplements td { border: .4pt solid #d5d5d5; padding: 1.2mm 2mm; text-align: left; vertical-align: top; }
    table.supplements th { background: #ececea; font-size: 6.5pt; text-transform: uppercase; letter-spacing: .05em; color: #555; }
    .notice { background: #faf6ea; border: .5pt solid #e4d9b0; padding: 2mm 3mm; font-size: 8pt; margin: 0 0 2.5mm; }
    .signature { width: 100%; margin-top: 7mm; page-break-inside: avoid; }
    .signature td { vertical-align: bottom; padding: 0; }
    .signature .sig-block { font-size: 9pt; }
    .signature .sig-line { border-top: .6pt solid #555; padding-top: 1.2mm; width: 55mm; text-align: center; font-size: 7.5pt; color: #6c757d; }

    .doc-footer { margin-top: 6mm; padding-top: 2mm; border-top: .5pt solid #dcdcdc; color: #6c757d; font-size: 7.5pt; }
    .doc-footer table { width: 100%; }
    .doc-footer td { padding: 0; }
    .doc-footer .right { text-align: right; }

    @page { size: A4; margin: 11mm 11mm 15mm; }
    @media print {
        html, body { background: #fff; }
        .toolbar { display: none !important; }
        .sheet {
            width: auto;
            margin: 0;
            box-shadow: none;
            padding: 0;
        }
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

<!-- ==================== KOMPAKTNÍ HLAVIČKA DOKUMENTU ==================== -->
<div class="sheet">

<table class="doc-head">
    <tr>
        <td class="dh-logo"><img src="<?= h($isPdfExport ? tpPrintLocalLogo() : BASE_URL . '/assets/pwa/icon-192.png') ?>" alt="TrainerApp"></td>
        <td class="dh-brand">TRAINERAPP<span>Individuální tréninkový plán</span></td>
        <td class="dh-right">
            Vypracoval: <strong><?= h($coachDisplayName) ?></strong><br>
            Dokument vytvořen <?= h(date('j. n. Y')) ?>
        </td>
    </tr>
</table>
<div class="gold-rule"></div>
<h1 class="plan-title"><?= h($plan['name']) ?></h1>

<?php
$metaItems = [];
if ($athleteName !== '') {
    $metaItems[] = ['Sportovec', $athleteName];
}
$metaItems[] = ['Trenér', $coachDisplayName];
if ($plan['valid_from'] || $plan['valid_to']) {
    $metaItems[] = [
        'Platnost plánu',
        ($plan['valid_from'] ? date('j. n. Y', strtotime($plan['valid_from'])) : '…')
            . ' – '
            . ($plan['valid_to'] ? date('j. n. Y', strtotime($plan['valid_to'])) : '…'),
    ];
}
$metaItems[] = ['Rozsah plánu', count($tree) . ' ' . (count($tree) === 1 ? 'týden' : (count($tree) < 5 ? 'týdny' : 'týdnů'))];
if ($plan['athlete_weight_kg'] !== null) {
    $metaItems[] = ['Aktuální hmotnost', rtrim(rtrim(number_format((float)$plan['athlete_weight_kg'], 1, ',', ' '), '0'), ',') . ' kg'];
}
$athleteContact = implode(' · ', array_filter([trim((string)($plan['athlete_email'] ?? '')), trim((string)($plan['athlete_phone'] ?? ''))]));
if ($athleteContact !== '') {
    $metaItems[] = ['Kontakt sportovce', $athleteContact];
}
?>
<?php foreach (array_chunk($metaItems, 4) as $metaRow): ?>
    <table class="meta-bar">
        <tr>
            <?php $metaWidth = (int)floor(100 / count($metaRow)); ?>
            <?php foreach ($metaRow as $metaItem): ?>
                <td style="width:<?= $metaWidth ?>%">
                    <div class="label"><?= h($metaItem[0]) ?></div>
                    <div class="value"><?= h($metaItem[1]) ?></div>
                </td>
            <?php endforeach; ?>
        </tr>
    </table>
<?php endforeach; ?>

<?php if ($goalNames): ?>
    <div class="goals">
        <span class="goals-label">Cíle plánu:</span>
        <?php foreach ($goalNames as $goalName): ?>
            <span class="goal"><?= h($goalName) ?></span>
        <?php endforeach; ?>
    </div>
<?php endif; ?>

<?php $intro = tpPrintRich($plan['description'] ?? ''); ?>
<?php if ($intro !== ''): ?>
    <div class="intro">
        <div class="intro-title">Slovo trenéra</div>
        <div><?= $intro ?></div>
    </div>
<?php endif; ?>

<!-- ==================== TÝDNY ==================== -->
<?php foreach ($tree as $week): ?>
    <?php
    // Odhad výšky prvního dne (počet řádků) kvůli držení hlavičky týdne u obsahu.
    $firstDay = $week['days'][0] ?? null;
    $firstDayRows = 0;
    if ($firstDay !== null && (int)$firstDay['is_rest'] !== 1) {
        foreach ($firstDay['activities'] as $fdActivity) {
            $firstDayRows += 1 + count($fdActivity['exercises']);
        }
    }
    $keepWeekHeadWithFirstDay = $firstDay !== null && ((int)$firstDay['is_rest'] === 1 || $firstDayRows <= 5);
    ?>
    <?php if ($keepWeekHeadWithFirstDay): ?><div class="keep"><?php endif; ?>
    <table class="week-head">
        <tr>
            <td>
                <span class="wh-title"><?= (int)$week['position'] ?>. týden</span>
                <?php if ($week['period_label'] !== ''): ?><span class="wh-period"> · <?= h($week['period_label']) ?></span><?php endif; ?>
            </td>
            <td class="wh-right"><?= h($plan['name']) ?><?= $athleteName !== '' ? ' · ' . h($athleteName) : '' ?></td>
        </tr>
    </table>
    <?php if (trim((string)($week['note'] ?? '')) !== ''): ?>
        <p class="week-note"><?= h($week['note']) ?></p>
    <?php endif; ?>

    <?php foreach ($week['days'] as $dayIndex => $day): ?>
        <?php $dayTitle = (TRAINING_PLAN_DAY_NAMES[(int)$day['weekday']] ?? '')
            . ($day['date_label'] !== '' ? ' · ' . $day['date_label'] : '')
            . ($day['in_period'] === false ? ' (mimo platnost)' : ''); ?>

        <?php if ((int)$day['is_rest'] === 1): ?>
            <table class="day-t rest-t keep">
                <tr>
                    <td class="r-day" style="width:60%"><?= h($dayTitle) ?></td>
                    <td class="r-flag">Odpočinek</td>
                </tr>
                <?php if (trim((string)($day['rest_note'] ?? '')) !== ''): ?>
                    <tr><td class="r-note" colspan="2"><?= nl2br(h($day['rest_note'])) ?></td></tr>
                <?php endif; ?>
            </table>
        <?php else: ?>
            <?php
            $dayRows = 0;
            foreach ($day['activities'] as $dayActivity) {
                $dayRows += 1 + count($dayActivity['exercises']);
            }
            // Krátké dny držet vcelku, dlouhé nechat plynule zalomit (hlavička tabulky se opakuje).
            $keepDayTogether = $dayRows <= 5;
            ?>
            <table class="day-t<?= $keepDayTogether ? ' keep' : '' ?>">
                <colgroup>
                    <col>
                    <col class="col-num">
                    <col class="col-val">
                    <col class="col-val">
                    <col class="col-num">
                </colgroup>
                <thead>
                    <tr class="day-h">
                        <td colspan="3"><?= h($dayTitle) ?></td>
                        <td colspan="2" class="dh-flag"><?= (int)$week['position'] ?>. týden</td>
                    </tr>
                    <tr class="cols">
                        <th class="cvik">Cvik</th>
                        <th>Série</th>
                        <th>Opakování</th>
                        <th>Váha</th>
                        <th>Pauza</th>
                    </tr>
                </thead>
                <tbody>
                <?php if (empty($day['activities'])): ?>
                    <tr><td colspan="5" class="empty-note">Bez naplánované aktivity</td></tr>
                <?php endif; ?>
                <?php $exerciseNo = 0; ?>
                <?php foreach ($day['activities'] as $activity): ?>
                    <?php
                    $activityMeta = array_filter([
                        $activity['activity_type_name'] ?? null,
                        trim((string)($activity['duration'] ?? '')) !== '' ? $activity['duration'] : null,
                        trim((string)($activity['intensity'] ?? '')) !== '' ? 'intenzita: ' . $activity['intensity'] : null,
                    ]);
                    ?>
                    <tr class="act">
                        <td colspan="5">
                            <span class="a-name"><?= h($activity['name']) ?></span>
                            <?php if ($activityMeta): ?>
                                <span class="a-meta"> · <?= h(implode(' · ', $activityMeta)) ?></span>
                            <?php endif; ?>
                            <?php if (trim((string)($activity['description'] ?? '')) !== ''): ?>
                                <div class="a-desc"><?= nl2br(h($activity['description'])) ?></div>
                            <?php endif; ?>
                            <?php if (trim((string)($activity['note'] ?? '')) !== ''): ?>
                                <div class="a-note">Poznámka trenéra: <?= h($activity['note']) ?></div>
                            <?php endif; ?>
                        </td>
                    </tr>
                    <?php foreach ($activity['exercises'] as $exercise): ?>
                        <?php
                        $exerciseNo++;
                        $exercisePhoto = tpPrintPhotoUrl($exercise['photo_path'] ?? null, $imageBaseUrl, $uploadedExerciseImageBaseUrl);
                        $exerciseExtras = tpPrintExerciseExtras($exercise);
                        ?>
                        <tr class="ex keep">
                            <td class="exc">
                                <table class="exn">
                                    <tr>
                                        <?php if ($exercisePhoto !== ''): ?>
                                            <td class="img-cell"><img src="<?= h($exercisePhoto) ?>" alt=""></td>
                                        <?php endif; ?>
                                        <td>
                                            <div class="n"><span class="num"><?= $exerciseNo ?>.</span> <?= h($exercise['name']) ?></div>
                                            <?php if ($exerciseExtras): ?>
                                                <div class="extra"><?= h(implode(' · ', $exerciseExtras)) ?></div>
                                            <?php endif; ?>
                                            <?php if (trim((string)($exercise['note'] ?? '')) !== ''): ?>
                                                <div class="xnote"><?= h($exercise['note']) ?></div>
                                            <?php endif; ?>
                                        </td>
                                    </tr>
                                </table>
                            </td>
                            <td class="c"><?= h(tpPrintCellValue($exercise['sets'] ?? null)) ?></td>
                            <td class="c"><?= h(tpPrintCellValue($exercise['reps'] ?? null)) ?></td>
                            <td class="c"><?= h(tpPrintWeightValue($exercise['weight'] ?? null)) ?></td>
                            <td class="c"><?= h(tpPrintCellValue($exercise['rest_pause'] ?? null)) ?></td>
                        </tr>
                    <?php endforeach; ?>
                <?php endforeach; ?>
                </tbody>
            </table>
        <?php endif; ?>

        <?php if ($keepWeekHeadWithFirstDay && $dayIndex === 0): ?></div><?php endif; ?>
    <?php endforeach; ?>
    <?php if ($keepWeekHeadWithFirstDay && empty($week['days'])): ?></div><?php endif; ?>
<?php endforeach; ?>

<!-- ==================== TECHNIKA PROVEDENÍ CVIKŮ ==================== -->
<?php if ($techniqueGroups): ?>
    <div class="keep">
        <h2 class="tech-title">TECHNIKA PROVEDENÍ CVIKŮ</h2>
        <p class="tech-lead">Podrobné instrukce k provedení jednotlivých cviků. Cviky jsou řazeny podle tréninkových dnů; opakující se cviky jsou uvedeny pouze u prvního výskytu.</p>
    </div>
    <?php foreach ($techniqueGroups as $techniqueGroup): ?>
        <?php foreach ($techniqueGroup['items'] as $itemIndex => $techniqueItem): ?>
            <?php if ($itemIndex === 0): ?><div class="keep"><div class="tech-day"><?= h($techniqueGroup['label']) ?></div><?php endif; ?>
            <div class="tech-item">
                <div class="ti-name"><?= h($techniqueItem['name']) ?></div>
                <div class="ti-text"><?= h($techniqueItem['text']) ?></div>
            </div>
            <?php if ($itemIndex === 0): ?></div><?php endif; ?>
        <?php endforeach; ?>
    <?php endforeach; ?>
<?php endif; ?>

<!-- ==================== ZÁVĚREČNÉ SEKCE ==================== -->
<?php if ($hasFinalSections): ?>
    <div class="final">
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

        <table class="signature">
            <tr>
                <td class="sig-block"><?= nl2br(h($signature)) ?></td>
                <td style="text-align:right"><div class="sig-line" style="display:inline-block">podpis trenéra</div></td>
            </tr>
        </table>
    </div>
<?php endif; ?>

<?php if (!$isPdfExport): // v PDF patičku kreslí dompdf na každé straně (page_text) ?>
<div class="doc-footer">
    <table>
        <tr>
            <td><?= h($plan['name']) ?><?= $athleteName !== '' ? ' · ' . h($athleteName) : '' ?></td>
            <td class="right">TrainerApp · dokument vytvořen <?= h(date('j. n. Y')) ?></td>
        </tr>
    </table>
</div>
<?php endif; ?>

</div><!-- /.sheet -->

</body>
</html>
<?php
if ($isPdfExport) {
    $autoload = __DIR__ . '/vendor/autoload.php';
    if (!is_file($autoload)) {
        ob_end_clean();
        if ($isEmailSend) {
            flash('danger', 'Odeslání PDF není nakonfigurováno. Na serveru spusťte composer install.');
            trainingPlanPrintEmailRedirect($planId, $emailReturnTo);
        }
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
        $footerFont = $dompdf->getFontMetrics()->getFont('DejaVu Sans', 'normal');
        $dompdf->getCanvas()->page_text(
            31,
            818,
            'TrainerApp · ' . mb_substr((string)$plan['name'], 0, 60),
            $footerFont,
            7.5,
            [0.42, 0.42, 0.42]
        );
        $dompdf->getCanvas()->page_text(
            489,
            818,
            'Strana {PAGE_NUM} / {PAGE_COUNT}',
            $footerFont,
            7.5,
            [0.42, 0.42, 0.42]
        );

        $safeName = iconv('UTF-8', 'ASCII//TRANSLIT//IGNORE', (string)$plan['name']);
        $safeName = preg_replace('/[^A-Za-z0-9_-]+/', '-', (string)$safeName) ?? '';
        $safeName = trim($safeName, '-_');
        if ($safeName === '') {
            $safeName = 'treninkovy-plan';
        }

        if ($isEmailSend) {
            $phpmailerSrc = __DIR__ . '/vendor/phpmailer/phpmailer/src';
            if (!is_file($phpmailerSrc . '/PHPMailer.php')) {
                throw new RuntimeException('PHPMailer is not installed.');
            }
            require_once $phpmailerSrc . '/Exception.php';
            require_once $phpmailerSrc . '/PHPMailer.php';
            require_once $phpmailerSrc . '/SMTP.php';

            $mail = new PHPMailer\PHPMailer\PHPMailer(true);
            _configureMail($mail);
            $mail->addAddress($recipientEmail, $athleteName);
            if (filter_var((string)($coachRow['email'] ?? ''), FILTER_VALIDATE_EMAIL)) {
                $mail->addReplyTo((string)$coachRow['email'], $coachDisplayName);
            }
            $mail->isHTML(true);
            $mail->Subject = 'Tréninkový plán: ' . (string)$plan['name'];
            $greeting = $athleteName !== '' ? 'Dobrý den ' . h($athleteName) . ',' : 'Dobrý den,';
            $mail->Body = '<p>' . $greeting . '</p>'
                . '<p>trenér ' . h($coachDisplayName) . ' Vám posílá tréninkový plán '
                . '<strong>' . h((string)$plan['name']) . '</strong>. PDF najdete v příloze.</p>';
            $mail->AltBody = 'Dobrý den, trenér ' . $coachDisplayName . ' Vám posílá tréninkový plán '
                . (string)$plan['name'] . '. PDF najdete v příloze.';
            $pdfBytes = $dompdf->output();
            if ($pdfBytes === '') {
                throw new RuntimeException('Dompdf returned an empty PDF.');
            }
            $mail->addStringAttachment(
                $pdfBytes,
                $safeName . '.pdf',
                PHPMailer\PHPMailer\PHPMailer::ENCODING_BASE64,
                'application/pdf'
            );
            if (!$mail->send()) {
                throw new RuntimeException('PHPMailer did not confirm delivery.');
            }
            try {
                $pdo->beginTransaction();
                $markSentStmt = $pdo->prepare(
                    "UPDATE training_plans
                     SET status = CASE WHEN status = 'draft' THEN 'active' ELSE status END,
                         sent_at = COALESCE(sent_at, CURRENT_TIMESTAMP)
                     WHERE id = ? AND coach_id = ? AND is_template = 0
                       AND status IN ('draft', 'active', 'completed')"
                );
                $markSentStmt->execute([$planId, (int)getCurrentCoachId()]);
                if (!$wasPlanAlreadySent && $markSentStmt->rowCount() === 0) {
                    throw new RuntimeException('Training plan send state changed before it could be saved.');
                }
                if (!$wasPlanAlreadySent && (int)($plan['athlete_id'] ?? 0) > 0) {
                    trainingPlanNotifyAthlete($pdo, $planId, (int)$plan['athlete_id'], (int)getCurrentCoachId());
                }
                $pdo->commit();
                if (!$wasPlanAlreadySent && (int)($plan['athlete_id'] ?? 0) > 0) {
                    pushNotifyTrainingPlanSent($pdo, $planId, (int)$plan['athlete_id'], (int)getCurrentCoachId());
                }
            } catch (Throwable $stateError) {
                if ($pdo->inTransaction()) {
                    $pdo->rollBack();
                }
                error_log('Training plan email was delivered but sent state could not be saved: ' . $stateError->getMessage());
                flash('warning', 'PDF bylo odesláno e-mailem, ale stav plánu nebo zprávu v profilu sportovce se nepodařilo uložit.');
                trainingPlanPrintEmailRedirect($planId, $emailReturnTo);
            }
            $successMessage = 'PDF tréninkového plánu bylo odesláno sportovci e-mailem.';
            if (!$wasPlanAlreadySent && (int)($plan['athlete_id'] ?? 0) > 0) {
                $successMessage .= ' Důležité informace o plánu najde sportovec také ve zprávách svého profilu.';
            }
            flash('success', $successMessage);
            trainingPlanPrintEmailRedirect($planId, $emailReturnTo);
        }

        $dompdf->stream($safeName . '.pdf', ['Attachment' => true]);
    } catch (Throwable $e) {
        error_log('Training plan PDF generation/email failed: ' . $e->getMessage());
        if ($isEmailSend) {
            flash('danger', 'PDF tréninkového plánu se nepodařilo odeslat e-mailem.');
            trainingPlanPrintEmailRedirect($planId, $emailReturnTo);
        }
        http_response_code(500);
        header('Content-Type: text/plain; charset=UTF-8');
        echo 'PDF se nepodařilo vygenerovat. Zkuste to prosím znovu.';
    }
}
?>
