<?php
require_once __DIR__ . '/includes/auth.php';
require_once __DIR__ . '/includes/functions.php';
require_once __DIR__ . '/includes/athlete_header.php';

requireAthleteLogin();

$athleteId = (int)getCurrentAthleteId();
$pdo = getDB();
$athleteStmt = $pdo->prepare(
    'SELECT a.id,
            a.coach_id,
            a.first_name,
            a.last_name,
            a.email,
            a.apple_calendar_sync_enabled,
            a.apple_calendar_token,
            a.apple_caldav_sync_enabled,
            a.apple_caldav_calendar_url,
            a.apple_caldav_username,
            a.apple_caldav_app_password,
                 a.apple_caldav_last_error,
                 a.apple_caldav_last_success_at,
            c.name AS coach_name
     FROM athletes a
     JOIN coaches c ON c.id = a.coach_id
     WHERE a.id = ?
     LIMIT 1'
);
$athleteStmt->execute([$athleteId]);
$athlete = $athleteStmt->fetch();

if (!$athlete) {
    session_destroy();
    redirect(BASE_URL . '/login.php');
}

function generateCalendarSubscriptionToken(): string
{
    return bin2hex(random_bytes(32));
}

function buildAbsoluteAppUrl(string $path): string
{
    $isHttps = (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off') || (($_SERVER['SERVER_PORT'] ?? '') === '443');
    $scheme = $isHttps ? 'https' : 'http';
    $host = trim((string)($_SERVER['HTTP_HOST'] ?? ''));

    return $scheme . '://' . $host . BASE_URL . $path;
}

function getAthleteAppleCaldavBackfillStats(PDO $pdo, int $athleteId): array
{
    $stats = [
        'missing_events' => 0,
        'queue_pending' => 0,
        'queue_processing' => 0,
        'available' => false,
    ];

    if ($athleteId <= 0 || !athleteAppleCaldavSyncTablesAvailable()) {
        return $stats;
    }

    $stats['available'] = true;

    $missingStmt = $pdo->prepare(
        'SELECT COUNT(*)
         FROM coach_calendar_events e
         LEFT JOIN athlete_apple_caldav_event_links l ON l.athlete_id = ? AND l.event_id = e.id
         WHERE (e.athlete_id = ? OR e.second_athlete_id = ?)
           AND l.event_id IS NULL'
    );
    $missingStmt->execute([$athleteId, $athleteId, $athleteId]);
    $stats['missing_events'] = (int)$missingStmt->fetchColumn();

    $queueStmt = $pdo->prepare(
        'SELECT
            SUM(CASE WHEN status IN ("pending", "failed") THEN 1 ELSE 0 END) AS queue_pending,
            SUM(CASE WHEN status = "processing" THEN 1 ELSE 0 END) AS queue_processing
         FROM athlete_apple_caldav_sync_jobs
         WHERE athlete_id = ?'
    );
    $queueStmt->execute([$athleteId]);
    $queue = $queueStmt->fetch(PDO::FETCH_ASSOC) ?: [];

    $stats['queue_pending'] = (int)($queue['queue_pending'] ?? 0);
    $stats['queue_processing'] = (int)($queue['queue_processing'] ?? 0);

    return $stats;
}

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $action = (string)($_POST['action'] ?? '');
    if (!empty($_POST['run_apple_caldav_backfill'])) {
        $action = 'backfill_apple_caldav_history';
    }
    $actionTab = 'apple';

    if (!verifyCsrf($_POST['csrf_token'] ?? '')) {
        flash('danger', 'Neplatný bezpečnostní token.');
        redirect(BASE_URL . '/athlete_calendar.php?tab=' . $actionTab);
    }

    if ($action === 'update_apple_caldav_sync') {
        $syncEnabled = !empty($_POST['apple_caldav_sync_enabled']) ? 1 : 0;
        $previousSyncEnabled = !empty($athlete['apple_caldav_sync_enabled']) ? 1 : 0;
        $calendarUrl = trim((string)($_POST['apple_caldav_calendar_url'] ?? ''));
        $username = trim((string)($_POST['apple_caldav_username'] ?? ''));
        $appPassword = trim((string)($_POST['apple_caldav_app_password'] ?? ''));
        $previousCalendarUrl = trim((string)($athlete['apple_caldav_calendar_url'] ?? ''));
        $previousUsername = trim((string)($athlete['apple_caldav_username'] ?? ''));
        $previousPassword = trim((string)($athlete['apple_caldav_app_password'] ?? ''));

        if ($syncEnabled === 1) {
            $discoveryErrorDetail = '';
            if ($username === '' || $appPassword === '') {
                flash('danger', 'Apple CalDAV: vyplňte Apple ID a app-specific heslo.');
                redirect(BASE_URL . '/athlete_calendar.php?tab=apple');
            }

            if ($calendarUrl === '') {
                try {
                    $calendarCreated = false;
                    $calendarUrl = ensureAppleCaldavTrainerAppCalendarUrl($username, $appPassword, 'TrainerApp - Sportovec', $calendarCreated);
                } catch (Throwable $e) {
                    $discoveryErrorDetail = trim((string)$e->getMessage());
                    flash('danger', 'Apple CalDAV: nepodarilo se najit ani vytvorit kalendar "TrainerApp". Detail: ' . mb_substr(preg_replace('/\s+/', ' ', $discoveryErrorDetail), 0, 220, 'UTF-8') . '.');
                    redirect(BASE_URL . '/athlete_calendar.php?tab=apple');
                }
            } else {
                try {
                    $urlProbe = appleCaldavProbeCollectionWritable($calendarUrl, $username, $appPassword);
                    if (empty($urlProbe['ok'])) {
                        $calendarCreated = false;
                        $calendarUrl = ensureAppleCaldavTrainerAppCalendarUrl($username, $appPassword, 'TrainerApp - Sportovec', $calendarCreated);
                    }
                } catch (Throwable $e) {
                    flash('danger', 'Apple CalDAV: zadane URL kalendare se nepodarilo overit ani nahradit spravnym kalendarem. Detail: ' . mb_substr(preg_replace('/\s+/', ' ', trim((string)$e->getMessage())), 0, 220, 'UTF-8') . '.');
                    redirect(BASE_URL . '/athlete_calendar.php?tab=apple');
                }
            }

            if (!preg_match('#^https://#i', $calendarUrl)) {
                flash('danger', 'Apple CalDAV: URL kalendare musi zacinat https://');
                redirect(BASE_URL . '/athlete_calendar.php?tab=apple');
            }
        }

        $updateStmt = $pdo->prepare(
            'UPDATE athletes
             SET apple_caldav_sync_enabled = ?,
                 apple_caldav_calendar_url = ?,
                 apple_caldav_username = ?,
                 apple_caldav_app_password = ?,
                 apple_caldav_last_error = NULL,
                 apple_caldav_last_success_at = NULL
             WHERE id = ?'
        );
        $updateStmt->execute([
            $syncEnabled,
            $calendarUrl !== '' ? rtrim($calendarUrl, '/') . '/' : null,
            $username !== '' ? $username : null,
            $appPassword !== '' ? $appPassword : null,
            $athleteId,
        ]);

        $normalizedPreviousUrl = $previousCalendarUrl !== '' ? rtrim($previousCalendarUrl, '/') . '/' : '';
        $normalizedCurrentUrl = $calendarUrl !== '' ? rtrim($calendarUrl, '/') . '/' : '';
        if ($normalizedPreviousUrl !== '' && $normalizedCurrentUrl !== '' && $normalizedPreviousUrl !== $normalizedCurrentUrl) {
            try {
                purgeAthleteAppleCaldavRemoteEvents(
                    $athleteId,
                    $previousUsername !== '' ? $previousUsername : $username,
                    $previousPassword !== '' ? $previousPassword : $appPassword
                );
            } catch (Throwable $e) {
                // Pri cleanup failu zachovame novou konfiguraci a nechame dalsi seed sync pokracovat.
            }
        }

        if ($syncEnabled === 1 && $previousSyncEnabled === 0) {
            // Inicialni naplneni po pripojeni: dotahne vsechny chybejici udalosti sportovce bez lokalniho CalDAV linku.
            $seedStmt = $pdo->prepare(
                'SELECT e.id
                 FROM coach_calendar_events e
                 LEFT JOIN athlete_apple_caldav_event_links l ON l.athlete_id = ? AND l.event_id = e.id
                 WHERE (e.athlete_id = ? OR e.second_athlete_id = ?)
                   AND l.event_id IS NULL
                 ORDER BY e.starts_at ASC
                 LIMIT 3000'
            );
            $seedStmt->execute([$athleteId, $athleteId, $athleteId]);
            $seedIds = $seedStmt->fetchAll(PDO::FETCH_COLUMN) ?: [];

            foreach ($seedIds as $seedEventId) {
                enqueueAthleteAppleCaldavSync($athleteId, (int)$seedEventId, 'upsert');
            }
        }

        $saveMessage = 'Apple CalDAV synchronizace byla uložena.';
        if ($syncEnabled === 1) {
            $saveStats = getAthleteAppleCaldavBackfillStats($pdo, $athleteId);
            if (!empty($saveStats['available'])) {
                $saveRemaining = (int)($saveStats['missing_events'] ?? 0);
                $savePending = (int)($saveStats['queue_pending'] ?? 0);
                $saveProcessing = (int)($saveStats['queue_processing'] ?? 0);
                $saveMessage .= ' Stav prenosu historie: zbyva neprenesenych ' . $saveRemaining . ', ceka ve fronte ' . $savePending;
                if ($saveProcessing > 0) {
                    $saveMessage .= ', prave se zpracovava ' . $saveProcessing;
                }
                $saveMessage .= '.';
                if ($saveRemaining > 0) {
                    $saveMessage .= ' Pro dorovnani historie kliknete na Natáhnout dřívější události.';
                }
            }
        }

        flash('success', $saveMessage);
        redirect(BASE_URL . '/athlete_calendar.php?tab=apple');
    }

    if ($action === 'generate_apple_caldav_url') {
        $calendarUrl = '';
        $previousSyncEnabled = !empty($athlete['apple_caldav_sync_enabled']) ? 1 : 0;
        $username = trim((string)($_POST['apple_caldav_username'] ?? ''));
        $appPassword = trim((string)($_POST['apple_caldav_app_password'] ?? ''));
        $previousCalendarUrl = trim((string)($athlete['apple_caldav_calendar_url'] ?? ''));
        $previousUsername = trim((string)($athlete['apple_caldav_username'] ?? ''));
        $previousPassword = trim((string)($athlete['apple_caldav_app_password'] ?? ''));

        if ($username === '' || $appPassword === '') {
            flash('danger', 'Apple CalDAV: vyplňte Apple ID a app-specific heslo pro vygenerovani URL.');
            redirect(BASE_URL . '/athlete_calendar.php?tab=apple');
        }

        try {
            $calendarCreated = false;
            $calendarUrl = ensureAppleCaldavTrainerAppCalendarUrl($username, $appPassword, 'TrainerApp - Sportovec', $calendarCreated);
        } catch (Throwable $e) {
            flash('danger', 'Apple CalDAV: URL kalendare TrainerApp se nepodarilo automaticky vygenerovat. Detail: ' . mb_substr(preg_replace('/\s+/', ' ', trim((string)$e->getMessage())), 0, 900, 'UTF-8') . '.');
            redirect(BASE_URL . '/athlete_calendar.php?tab=apple');
        }

        $calendarUrl = rtrim($calendarUrl, '/') . '/';
        $updateStmt = $pdo->prepare(
            'UPDATE athletes
             SET apple_caldav_sync_enabled = 1,
                 apple_caldav_calendar_url = ?,
                 apple_caldav_username = ?,
                 apple_caldav_app_password = ?,
                 apple_caldav_last_error = NULL,
                 apple_caldav_last_success_at = NULL
             WHERE id = ?'
        );
        $updateStmt->execute([$calendarUrl, $username, $appPassword, $athleteId]);

        $normalizedPreviousUrl = $previousCalendarUrl !== '' ? rtrim($previousCalendarUrl, '/') . '/' : '';
        if ($normalizedPreviousUrl !== '' && $normalizedPreviousUrl !== $calendarUrl) {
            try {
                purgeAthleteAppleCaldavRemoteEvents(
                    $athleteId,
                    $previousUsername !== '' ? $previousUsername : $username,
                    $previousPassword !== '' ? $previousPassword : $appPassword
                );
            } catch (Throwable $e) {
                // URL uz je prepnuta na TrainerApp; pripadny cleanup starych zaznamu dobehne az pri dalsim odpojeni nebo zmene.
            }
        }

        if ($previousSyncEnabled === 0) {
            // Stejne chovani jako po prvnim zapnuti: dotahne vsechny chybejici udalosti sportovce bez lokalniho CalDAV linku.
            $seedStmt = $pdo->prepare(
                'SELECT e.id
                 FROM coach_calendar_events e
                 LEFT JOIN athlete_apple_caldav_event_links l ON l.athlete_id = ? AND l.event_id = e.id
                 WHERE (e.athlete_id = ? OR e.second_athlete_id = ?)
                   AND l.event_id IS NULL
                 ORDER BY e.starts_at ASC
                 LIMIT 3000'
            );
            $seedStmt->execute([$athleteId, $athleteId, $athleteId]);
            $seedIds = $seedStmt->fetchAll(PDO::FETCH_COLUMN) ?: [];

            foreach ($seedIds as $seedEventId) {
                enqueueAthleteAppleCaldavSync($athleteId, (int)$seedEventId, 'upsert');
            }
        }

        flash('success', 'Apple CalDAV URL pro kalendar TrainerApp byla nastavena a push synchronizace byla automaticky zapnuta: ' . $calendarUrl);
        redirect(BASE_URL . '/athlete_calendar.php?tab=apple');
    }

    if ($action === 'backfill_apple_caldav_history') {
        if (empty($athlete['apple_caldav_sync_enabled'])) {
            flash('danger', 'Apple CalDAV push synchronizace neni zapnuta. Nejprve ji zapnete.');
            redirect(BASE_URL . '/athlete_calendar.php?tab=apple');
        }

        $username = trim((string)($athlete['apple_caldav_username'] ?? ''));
        $appPassword = trim((string)($athlete['apple_caldav_app_password'] ?? ''));
        if ($username === '' || $appPassword === '') {
            flash('danger', 'Chybi Apple ID nebo app-specific heslo.');
            redirect(BASE_URL . '/athlete_calendar.php?tab=apple');
        }

        $beforeStats = getAthleteAppleCaldavBackfillStats($pdo, $athleteId);

            $seedStmt = $pdo->prepare(
                'SELECT e.id
                 FROM coach_calendar_events e
                 LEFT JOIN athlete_apple_caldav_event_links l ON l.athlete_id = ? AND l.event_id = e.id
                 WHERE (e.athlete_id = ? OR e.second_athlete_id = ?)
                   AND l.event_id IS NULL
                 ORDER BY e.starts_at ASC
                 LIMIT 5000'
            );
            $seedStmt->execute([$athleteId, $athleteId, $athleteId]);
        $seedIds = $seedStmt->fetchAll(PDO::FETCH_COLUMN) ?: [];

        foreach ($seedIds as $seedEventId) {
            enqueueAthleteAppleCaldavSync($athleteId, (int)$seedEventId, 'upsert');
        }

        $afterStats = getAthleteAppleCaldavBackfillStats($pdo, $athleteId);

        $remaining = (int)($afterStats['missing_events'] ?? 0);
        $queuePending = (int)($afterStats['queue_pending'] ?? 0);
        $queueProcessing = (int)($afterStats['queue_processing'] ?? 0);
        $beforeMissing = (int)($beforeStats['missing_events'] ?? 0);
        $transferredNow = max(0, $beforeMissing - $remaining);

        $message = 'Dohistoreni Apple CalDAV spusteno. Pred: ' . $beforeMissing
            . ', preneseno nyni: ' . $transferredNow
            . ', zarazeno do fronty: ' . count($seedIds)
            . ', zbyva nepreneseno: ' . $remaining
            . ', ceka ve fronte: ' . $queuePending;
        if ($queueProcessing > 0) {
            $message .= ', prave se zpracovava: ' . $queueProcessing;
        }
        if ($remaining > 0) {
            $message .= '. Pro dalsi varku kliknete znovu na Natáhnout dřívější události.';
        }

        flash('success', $message);
        redirect(BASE_URL . '/athlete_calendar.php?tab=apple');
    }

    if ($action === 'cleanup_apple_caldav_deleted') {
        $username = trim((string)($athlete['apple_caldav_username'] ?? ''));
        $appPassword = trim((string)($athlete['apple_caldav_app_password'] ?? ''));
        if ($username === '' || $appPassword === '') {
            flash('danger', 'Chybi Apple ID nebo app-specific heslo.');
            redirect(BASE_URL . '/athlete_calendar.php?tab=apple');
        }

        try {
            $cleanup = cleanupAthleteAppleCaldavOrphanedRemoteEvents($athleteId, $username, $appPassword);
            flash('success', 'Cleanup smazaných Apple událostí dokončen. Nalezeno osiřelých: ' . (int)($cleanup['matched'] ?? 0) . ', smazáno v iCloudu: ' . (int)($cleanup['deleted'] ?? 0) . ', chyby: ' . (int)($cleanup['failed'] ?? 0) . '.');
        } catch (Throwable $e) {
            flash('danger', 'Cleanup smazaných Apple událostí selhal: ' . mb_substr(preg_replace('/\s+/', ' ', trim((string)$e->getMessage())), 0, 260, 'UTF-8') . '.');
        }
        redirect(BASE_URL . '/athlete_calendar.php?tab=apple');
    }

    if ($action === 'disconnect_apple_caldav_sync') {
        $previousUsername = trim((string)($athlete['apple_caldav_username'] ?? ''));
        $previousPassword = trim((string)($athlete['apple_caldav_app_password'] ?? ''));
        try {
            purgeAthleteAppleCaldavRemoteEvents($athleteId, $previousUsername, $previousPassword);
        } catch (Throwable $e) {
            // I pri chybe cleanupu musi jit ucet odpojit.
        }

        $updateStmt = $pdo->prepare(
            'UPDATE athletes
             SET apple_caldav_sync_enabled = 0,
                 apple_caldav_calendar_url = NULL,
                 apple_caldav_username = NULL,
                 apple_caldav_app_password = NULL,
                 apple_caldav_last_error = NULL,
                 apple_caldav_last_success_at = NULL
             WHERE id = ?'
        );
        $updateStmt->execute([$athleteId]);

        flash('success', 'Apple CalDAV ucet byl odpojen.');
        redirect(BASE_URL . '/athlete_calendar.php?tab=apple');
    }

    if ($action === 'update_google_calendar_sync') {
        flash('warning', 'Google Kalendář je dočasně ve vývoji. Záložka je momentálně deaktivovaná.');
        redirect(BASE_URL . '/athlete_calendar.php?tab=apple');
    }

    if ($action === 'regenerate_google_calendar_token') {
        flash('warning', 'Google Kalendář je dočasně ve vývoji. Záložka je momentálně deaktivovaná.');
        redirect(BASE_URL . '/athlete_calendar.php?tab=apple');
    }
}

$athleteCaldavConnected = !empty($athlete['apple_caldav_username']) && !empty($athlete['apple_caldav_calendar_url']);
$athleteAppleCaldavActive = !empty($athlete['apple_caldav_sync_enabled']);
$athleteBackfillStats = getAthleteAppleCaldavBackfillStats($pdo, $athleteId);

$athleteGoogleCalendarUrl = null;
if (!empty($athlete['apple_calendar_sync_enabled']) && !empty($athlete['apple_calendar_token'])) {
    $athleteGoogleCalendarUrl = buildAbsoluteAppUrl('/athlete_calendar_feed.php/' . rawurlencode((string)$athlete['apple_calendar_token']) . '/trainerapp-calendar.ics');
}

$activeTab = (string)($_GET['tab'] ?? 'week');
if (!in_array($activeTab, ['week', 'month', 'trainings', 'apple'], true)) {
    $activeTab = 'week';
}

$venues = array_values(array_filter(getTrainingVenues(), fn($row) => !empty($row['name'])));
$pairPartners = getAthletePairPartners($pdo, (int)$athlete['coach_id'], $athleteId);
renderAthleteHeader('Můj kalendář', false, true);
?>

<style>
.calendar-shell {
    overflow-x: auto;
    border-radius: 12px;
}

.training-month-filter {
    display: grid;
    grid-template-columns: repeat(6, minmax(0, 1fr));
    gap: .35rem;
}

.training-month-filter .btn {
    border-radius: .5rem !important;
    white-space: nowrap;
}

.training-filter-select {
    height: 30px;
    min-height: 30px;
    padding: .2rem 1.9rem .2rem .5rem;
    font-size: .78rem;
    line-height: 1.2;
}

.training-month-select {
    display: none;
}

.calendar-toolbar-card {
    overflow: hidden;
    border: 1px solid #e2e8f0;
    border-radius: 14px;
}

.calendar-toolbar-card > .card-header {
    padding: .8rem 1rem;
    border: 0;
    background: #212529;
    color: #fff;
}

.calendar-toolbar-card > .card-header h2 {
    font-size: 1.05rem;
    font-weight: 800;
}

.calendar-toolbar-controls {
    display: flex;
    align-items: center;
    justify-content: space-between;
    flex-wrap: wrap;
    width: 100%;
    gap: .75rem;
}

.calendar-week-navigation,
.calendar-date-navigation {
    display: flex;
    align-items: center;
    width: 100%;
    gap: .5rem;
}

.calendar-week-navigation .calendar-toolbar-button {
    flex: 1 1 0;
    width: 100%;
    min-width: 0;
}

.calendar-toolbar-button {
    min-height: 38px;
    border: 1px solid #e2e8f0;
    border-radius: 10px;
    background: linear-gradient(145deg, #fff 0%, #f8fafc 100%);
    color: #273449;
    font-weight: 600;
    white-space: nowrap;
    box-shadow: 0 2px 6px rgba(15, 23, 42, .045);
    transition: background-color 160ms ease, border-color 160ms ease, box-shadow 160ms ease, transform 160ms ease;
}

.calendar-toolbar-button:hover,
.calendar-toolbar-button:focus-visible {
    border-color: #e8c34f;
    background: #fffaf0;
    color: #1f2937;
    box-shadow: 0 7px 16px rgba(120, 90, 0, .11);
    transform: translateY(-1px);
}

.calendar-toolbar-button:focus-visible {
    outline: 3px solid rgba(232, 195, 79, .55);
    outline-offset: 2px;
}

.calendar-toolbar-button--today {
    border-color: #efd477;
    background: #fff3c9;
    color: #765900;
}

.calendar-date-navigation .form-control,
.calendar-date-navigation .form-select {
    min-height: 38px;
    border-color: #e2e8f0;
    border-radius: 10px;
}

.calendar-print-controls {
    display: flex;
    align-items: flex-end;
    flex-wrap: wrap;
    gap: .65rem;
}

.calendar-print-range {
    display: flex;
    flex-direction: column;
    gap: .25rem;
}

.calendar-print-range .form-select,
.calendar-print-date-field .form-control {
    min-height: 38px;
    border-radius: 10px;
}

.calendar-print-range .form-select {
    width: 190px;
}

.calendar-print-date-field {
    flex: 1 1 130px;
    min-width: 0;
}

.calendar-toolbar-button--print {
    border-color: #efd477;
    background: linear-gradient(145deg, #fff3c9 0%, #ffedab 100%);
    color: #765900;
}

.calendar-nav-compact {
    display: none;
}

#athleteCalendarTabs .nav-link {
    color: #273449;
}

#athleteCalendarTabs .nav-link.active {
    border-color: #efd477 #efd477 #fff;
    background: #fff3c9;
    color: #765900;
    font-weight: 700;
}

#athleteTrainingYearFilter {
    width: 82px;
}

#athleteTrainingStatusFilter {
    width: 170px;
}

@media (min-width: 992px) {
    .training-month-filter {
        grid-template-columns: repeat(12, minmax(0, 1fr));
    }
}
@media (max-width: 529.98px) {
    .training-month-filter {
        display: none;
    }

    .training-month-select {
        display: block;
    }
}

@media (max-width: 575.98px) {
    .athlete-compact-topbar {
        padding: .55rem .65rem;
        border: 1px solid #e2e8f0;
        border-radius: 12px;
        background: #fff;
    }

    .athlete-compact-topbar > .fw-bold {
        font-size: 1rem !important;
        white-space: nowrap;
    }

    .calendar-toolbar-card > .card-body {
        padding: .75rem;
    }

    .calendar-toolbar-controls {
        display: grid;
        width: 100%;
        gap: .65rem;
    }

    .calendar-week-navigation {
        display: grid;
        grid-template-columns: repeat(3, minmax(0, 1fr));
        width: 100%;
        min-width: 100%;
        gap: .4rem;
    }

    .calendar-week-navigation .calendar-toolbar-button {
        width: 100%;
        min-width: 0;
        padding: .4rem .25rem;
        font-size: .78rem;
    }

    .calendar-nav-full {
        display: none;
    }

    .calendar-nav-compact {
        display: inline;
    }

    .calendar-date-navigation {
        display: grid;
        grid-template-columns: minmax(0, 1.3fr) minmax(0, .8fr);
        width: 100%;
        gap: .45rem;
    }

    .calendar-print-controls {
        display: grid;
        gap: .65rem;
    }

    .calendar-print-range .form-select {
        width: 100%;
        max-width: none !important;
    }

    .calendar-print-controls > .calendar-toolbar-button {
        width: 100%;
    }

    .calendar-print-date-field .form-control {
        width: 100%;
    }

    #athleteWeekMonthJumpInput,
    #athleteWeekRangeJumpSelect {
        width: 100%;
        max-width: none !important;
        min-width: 0;
        font-size: .82rem;
    }

    #athleteCalendarTabs {
        display: grid;
        grid-template-columns: repeat(2, minmax(0, 1fr));
        gap: .4rem;
        border-bottom: 0;
    }

    #athleteCalendarTabs .nav-item:last-child {
        grid-column: 1 / -1;
    }

    #athleteCalendarTabs .nav-link {
        display: flex;
        align-items: center;
        justify-content: center;
        gap: .25rem;
        width: 100%;
        min-height: 40px;
        padding: .4rem .5rem;
        border: 1px solid #e2e8f0;
        border-radius: 10px;
        background: linear-gradient(145deg, #fff 0%, #f8fafc 100%);
        font-size: .82rem;
        white-space: nowrap;
    }

    #athleteCalendarTabs .nav-link.active {
        border-color: #efd477;
        background: #fff3c9;
    }

    #athleteCalendarTabs .nav-link.disabled {
        background: #f1f5f9;
        color: #94a3b8;
    }
}

.training-month-filter[hidden],
.training-month-select[hidden] {
    display: none !important;
}

.calendar-grid {
    width: 100%;
    table-layout: fixed;
    border-collapse: separate;
    border-spacing: 0;
    min-width: 100%;
}

.calendar-grid th,
.calendar-grid td {
    border: 1px solid #e5e7eb;
    vertical-align: top;
    padding: .35rem;
}

.calendar-grid thead th {
    background: #111827;
    color: #f9fafb;
    position: sticky;
    top: 0;
    z-index: 2;
}

.icloud-sync-mark {
    display: inline-flex;
    align-items: center;
    justify-content: center;
    width: 1rem;
    height: 1rem;
    border-radius: 999px;
    background: rgba(255, 255, 255, 0.24);
    border: 1px solid rgba(255, 255, 255, 0.7);
    font-size: .66rem;
    margin-right: .28rem;
}

.icloud-sync-legend {
    display: inline-flex;
    align-items: center;
    gap: .3rem;
    font-size: .78rem;
    color: #374151;
    background: #eef2ff;
    border: 1px solid #c7d2fe;
    border-radius: 999px;
    padding: .18rem .55rem;
}

.ios-add-disabled {
    pointer-events: none;
    opacity: .55;
}

.calendar-grid .time-col {
    width: 72px;
    min-width: 72px;
    text-align: center;
    font-weight: 700;
    background: #f8fafc;
    color: #374151;
}

.calendar-grid .slot-cell {
    height: 64px;
    cursor: pointer;
    background: #ffffff;
    transition: background .12s ease-in-out;
}

.calendar-grid .slot-cell:hover {
    background: #fffbeb;
}

.calendar-grid .slot-cell.is-locked {
    background: repeating-linear-gradient(
        45deg,
        #f3f4f6,
        #f3f4f6 8px,
        #e5e7eb 8px,
        #e5e7eb 16px
    );
    cursor: not-allowed;
}

#daypilotCalendar .coach-calendar-pending {
    animation: athletePendingPulse .72s ease-in-out infinite alternate;
}

#daypilotCalendar .athlete-event-non-cancelable {
    filter: grayscale(.35) brightness(.9);
    opacity: .82;
    cursor: not-allowed;
    box-shadow: inset 0 0 0 2px rgba(17, 24, 39, .28);
}

@keyframes athletePendingPulse {
    0% {
        opacity: 1;
        transform: scale(1);
        filter: saturate(1) brightness(1);
        box-shadow: 0 0 0 0 rgba(249, 115, 22, .0);
    }
    100% {
        opacity: .9;
        transform: scale(1.03);
        filter: saturate(1.35) brightness(1.08);
        box-shadow: 0 0 0 6px rgba(249, 115, 22, .45);
    }
}

@media (prefers-reduced-motion: reduce) {
    #daypilotCalendar .coach-calendar-pending {
        animation: none;
    }
}

@media (max-width: 991.98px) {
    .calendar-grid th,
    .calendar-grid td {
        padding: .22rem;
    }

    .calendar-grid .time-col {
        width: 52px;
        min-width: 52px;
        font-size: .68rem;
    }

    .calendar-grid .slot-cell {
        height: 52px;
    }

    #daypilotCard .card-body {
        overflow-x: hidden;
        overflow-y: auto;
        max-height: calc(100vh - 170px);
        max-height: calc(100dvh - 170px);
        -webkit-overflow-scrolling: touch;
    }

    #daypilotCalendar {
        min-width: 0;
        width: 100%;
    }
}

#daypilotCalendar > div:first-child {
    position: sticky;
    top: 0;
    z-index: 150;
    background: #fff;
}

#daypilotCalendar .calendar_default_colheader_inner {
    display: flex;
    flex-direction: column;
    align-items: center;
    justify-content: center;
}

#daypilotCalendar .trainerapp-holiday-header {
    color: #991b1b !important;
    font-weight: 700;
}

#daypilotCalendar .trainerapp-holiday-header .calendar_default_colheader_inner {
    background: #fecaca !important;
}

#daypilotCalendar .trainerapp-holiday-label {
    display: block;
    font-size: .68rem;
    font-weight: 700;
    text-transform: uppercase;
    letter-spacing: .05em;
    line-height: 1.1;
    margin-top: 1px;
}

#daypilotCalendar .trainerapp-today-cell {
    box-shadow: inset 2px 0 #fed7aa, inset -2px 0 #fed7aa;
}

#daypilotCalendar .trainerapp-today-header {
    color: #7c2d12 !important;
    font-weight: 700;
}

#daypilotCalendar .trainerapp-today-header .calendar_default_colheader_inner {
    background: #fed7aa !important;
}

#daypilotCalendar .trainerapp-current-time-cell {
    position: relative;
}

#daypilotCalendar .trainerapp-current-time-cell::after {
    content: "";
    position: absolute;
    top: var(--trainer-current-time-offset, 0px);
    left: 0;
    right: 0;
    height: 3px;
    background: #dc2626;
    box-shadow: 0 0 0 1px #fff;
    z-index: 100;
    pointer-events: none;
}

.calendar-print-sheet {
    display: none;
}

@media print {
    body.calendar-printing * {
        visibility: hidden !important;
    }

    body.calendar-printing #athleteCalendarPrintSheet,
    body.calendar-printing #athleteCalendarPrintSheet * {
        visibility: visible !important;
    }

    body.calendar-printing #athleteCalendarPrintSheet {
        display: block !important;
        position: absolute;
        inset: 0;
        width: 100%;
        padding: 0;
        background: #fff;
        color: #111;
    }

    body.calendar-printing #athleteCalendarPrintSheet table {
        width: 100%;
        border-collapse: collapse;
    }

    body.calendar-printing #athleteCalendarPrintSheet th,
    body.calendar-printing #athleteCalendarPrintSheet td {
        border: 1px solid #999;
        padding: 6px;
        text-align: left;
        vertical-align: top;
    }
}
</style>

<section class="card shadow-sm mb-3 calendar-toolbar-card">
    <div class="card-header">
        <h2 class="mb-0"><i class="fas fa-calendar-alt me-2 text-warning"></i>Kalendář</h2>
    </div>
    <div class="card-body">
        <div class="calendar-toolbar-controls">
            <div class="calendar-week-navigation">
                <button class="btn btn-sm calendar-toolbar-button" id="prevWeekBtn">
                    <i class="fas fa-chevron-left me-1" aria-hidden="true"></i><span class="calendar-nav-full">Předchozí týden</span><span class="calendar-nav-compact">Předchozí</span>
                </button>
                <button class="btn btn-sm calendar-toolbar-button calendar-toolbar-button--today" id="todayWeekBtn">Tento týden</button>
                <button class="btn btn-sm calendar-toolbar-button" id="nextWeekBtn">
                    <span class="calendar-nav-full">Další týden</span><span class="calendar-nav-compact">Další</span><i class="fas fa-chevron-right ms-1" aria-hidden="true"></i>
                </button>
            </div>
            <div class="calendar-date-navigation">
                <input type="month" class="form-control form-control-sm" id="athleteWeekMonthJumpInput" style="max-width: 170px;">
                <select class="form-select form-select-sm" id="athleteWeekRangeJumpSelect" style="max-width: 120px;" title="Skok na týden v měsíci">
                    <option value="">Týden</option>
                </select>
            </div>
        </div>
    </div>
</section>

<ul class="nav nav-tabs mb-3" id="athleteCalendarTabs" role="tablist">
    <li class="nav-item" role="presentation">
        <button class="nav-link <?= $activeTab === 'week' ? 'active' : '' ?>" id="athlete-week-tab" data-bs-toggle="tab" data-bs-target="#athlete-week-pane" type="button" role="tab" aria-controls="athlete-week-pane" aria-selected="<?= $activeTab === 'week' ? 'true' : 'false' ?>">
            <span class="d-none d-sm-inline">Týdenní kalendář</span><span class="d-sm-none">Týden</span>
        </button>
    </li>
    <li class="nav-item" role="presentation">
        <button class="nav-link <?= $activeTab === 'month' ? 'active' : '' ?>" id="athlete-month-tab" data-bs-toggle="tab" data-bs-target="#athlete-month-pane" type="button" role="tab" aria-controls="athlete-month-pane" aria-selected="<?= $activeTab === 'month' ? 'true' : 'false' ?>">
            <span class="d-none d-sm-inline">Měsíční seznam</span><span class="d-sm-none">Měsíc</span>
        </button>
    </li>
    <li class="nav-item" role="presentation">
        <button class="nav-link <?= $activeTab === 'trainings' ? 'active' : '' ?>" id="athlete-training-tab" data-bs-toggle="tab" data-bs-target="#athlete-training-pane" type="button" role="tab" aria-controls="athlete-training-pane" aria-selected="<?= $activeTab === 'trainings' ? 'true' : 'false' ?>">
            Tréninky
        </button>
    </li>
    <li class="nav-item" role="presentation">
        <button class="nav-link <?= $activeTab === 'apple' ? 'active' : '' ?>" id="athlete-apple-tab" data-bs-toggle="tab" data-bs-target="#athlete-apple-pane" type="button" role="tab" aria-controls="athlete-apple-pane" aria-selected="<?= $activeTab === 'apple' ? 'true' : 'false' ?>">
            <span class="d-none d-sm-inline">Apple Kalendář</span><span class="d-sm-none">Apple</span> <span class="badge rounded-pill text-bg-warning ms-1 align-middle">Beta</span>
        </button>
    </li>
    <li class="nav-item" role="presentation">
        <button class="nav-link disabled" id="athlete-google-tab" type="button" role="tab" aria-controls="athlete-google-pane" aria-selected="false" aria-disabled="true" tabindex="-1" title="Ve vývoji">
            <span class="d-none d-sm-inline">Google Kalendář</span><span class="d-sm-none">Google</span> <span class="badge rounded-pill text-bg-secondary ms-1 align-middle">Ve vývoji</span>
        </button>
    </li>
</ul>

<div class="alert alert-warning d-none" id="athleteCalendarRefreshStatus" role="status">
    Kalendář se nepodařilo obnovit; zobrazené údaje mohou být neaktuální.
    <span id="athleteCalendarRefreshError"></span>
    <button type="button" class="btn btn-sm btn-outline-dark ms-2" id="athleteCalendarRefreshRetry">Zkusit znovu</button>
</div>

<div class="tab-content">
<div class="tab-pane fade <?= $activeTab === 'week' ? 'show active' : '' ?>" id="athlete-week-pane" role="tabpanel" aria-labelledby="athlete-week-tab" tabindex="0">

<div class="card border-0 shadow-sm mb-3">
    <div class="card-body py-3 d-flex justify-content-between align-items-center flex-wrap gap-2">
        <div>
            <div class="fw-bold" id="weekRangeLabel">Načítám týden...</div>
            <div class="text-muted small">Klikněte do volného slotu pro vytvoření rezervace.</div>
        </div>
        <div class="d-flex align-items-center gap-2 small flex-wrap">
            <span class="badge" style="background:#16a34a;color:#fff">Schváleno</span>
            <span class="badge" style="background:#f97316;color:#fff">Ke schválení</span>
            <span class="badge" style="background:#374151;color:#fff">Obsazeno</span>
            <span class="badge" style="background:#9ca3af;color:#111827">Nelze zrušit</span>
            <span class="icloud-sync-legend"><span class="icloud-sync-mark">☁</span>Synchronizováno do iCloud</span>
            <span class="badge text-bg-secondary">Uzamčeno</span>
        </div>
    </div>
</div>

<section class="card shadow-sm mb-3 calendar-toolbar-card">
    <div class="card-header">
        <h2 class="mb-0"><i class="fas fa-print me-2 text-warning"></i>Tisk událostí</h2>
    </div>
    <div class="card-body">
        <div class="calendar-print-controls">
            <div class="calendar-print-range">
                <label class="small fw-semibold" for="athletePrintRangeMode">Období</label>
                <select class="form-select form-select-sm" id="athletePrintRangeMode" style="max-width: 190px;">
                    <option value="week">Aktuální týden</option>
                    <option value="month">Aktuální měsíc</option>
                    <option value="custom">Vlastní rozsah</option>
                </select>
            </div>
            <div class="d-none flex-wrap gap-2" id="athletePrintCustomDates">
                <div class="calendar-print-date-field">
                    <label class="form-label small mb-1" for="athletePrintStartDate">Od</label>
                    <input type="date" class="form-control form-control-sm" id="athletePrintStartDate">
                </div>
                <div class="calendar-print-date-field">
                    <label class="form-label small mb-1" for="athletePrintEndDate">Do</label>
                    <input type="date" class="form-control form-control-sm" id="athletePrintEndDate">
                </div>
            </div>
            <button type="button" class="btn calendar-toolbar-button calendar-toolbar-button--print" id="athletePrintEventsBtn">
                <i class="fas fa-print me-1"></i>Načíst a vytisknout
            </button>
        </div>
    </div>
</section>
<section class="calendar-print-sheet" id="athleteCalendarPrintSheet" aria-hidden="true"></section>

<details class="calendar-mobile-week-list card border-0 shadow-sm mb-2 d-lg-none">
    <summary class="card-body py-2">Seznam událostí týdne</summary>
    <div class="card-body pt-0" id="calendarMobileWeekList"></div>
</details>
<div class="card border-0 shadow-sm" id="daypilotCard">
    <div class="card-body p-2 p-md-3">
        <div id="daypilotCalendar"></div>
    </div>
</div>

</div>

<div class="tab-pane fade <?= $activeTab === 'month' ? 'show active' : '' ?>" id="athlete-month-pane" role="tabpanel" aria-labelledby="athlete-month-tab" tabindex="0">
    <div class="card border-0 shadow-sm">
        <div class="card-body">
            <div class="d-flex justify-content-between align-items-center flex-wrap gap-2 mb-3">
                <h5 class="mb-0"><i class="fas fa-list me-2 text-warning"></i>Moje události v měsíci</h5>
                <div class="d-flex align-items-center gap-2">
                    <input type="month" class="form-control form-control-sm" id="athleteMonthInput" style="max-width: 180px;">
                </div>
            </div>

            <div class="table-responsive">
                <table class="table table-sm align-middle mb-0">
                    <thead>
                        <tr>
                            <th>Typ události</th>
                            <th>Datum</th>
                            <th>Čas</th>
                            <th>Místo</th>
                            <th>Stav</th>
                        </tr>
                    </thead>
                    <tbody id="athleteMonthListBody">
                        <tr><td colspan="5" class="text-muted">Načítám data...</td></tr>
                    </tbody>
                </table>
            </div>

            <div class="text-muted small mt-2 d-none" id="athleteMonthListEmpty">V tomto měsíci nemáte žádné události.</div>
        </div>
    </div>
</div>

<div class="tab-pane fade <?= $activeTab === 'trainings' ? 'show active' : '' ?>" id="athlete-training-pane" role="tabpanel" aria-labelledby="athlete-training-tab" tabindex="0">
    <div class="card border-0 shadow-sm">
        <div class="card-body">
            <div class="d-flex justify-content-between align-items-center flex-wrap gap-2 mb-3"><div><h5 class="mb-1"><i class="fas fa-dumbbell me-2 text-warning"></i>Moje tréninky</h5><div class="small text-muted">Kompletní přehled zvoleného měsíce.</div></div><div class="d-flex gap-2"><select class="form-select form-select-sm training-filter-select" id="athleteTrainingYearFilter"><?php for ($trainingYear = (int)date('Y') - 2; $trainingYear <= (int)date('Y') + 1; $trainingYear++): ?><option value="<?= $trainingYear ?>" <?= $trainingYear === (int)date('Y') ? 'selected' : '' ?>><?= $trainingYear ?></option><?php endfor; ?></select><select class="form-select form-select-sm training-filter-select" id="athleteTrainingStatusFilter"><option value="approved" selected>Schválené a proběhlé</option><option value="planned">Naplánované</option><option value="completed">Proběhlé</option><option value="change_pending">Čeká na změnu</option></select><button type="button" class="btn btn-outline-secondary btn-sm" id="athleteShowCancelledBtn"><i class="fas fa-ban me-1"></i>Ukázat zrušené</button></div></div>
            <div class="training-month-filter mb-3" role="group" aria-label="Měsíc tréninků" id="athleteTrainingMonthFilter"><?php foreach (['01'=>'Leden','02'=>'Únor','03'=>'Březen','04'=>'Duben','05'=>'Květen','06'=>'Červen','07'=>'Červenec','08'=>'Srpen','09'=>'Září','10'=>'Říjen','11'=>'Listopad','12'=>'Prosinec'] as $monthValue => $monthLabel): ?><button type="button" class="btn btn-outline-secondary btn-sm" data-month="<?= $monthValue ?>"><?= $monthLabel ?></button><?php endforeach; ?></div>
            <select class="form-select form-select-sm training-filter-select training-month-select mb-3" id="athleteTrainingMonthSelect" aria-label="Měsíc tréninků">
                <?php foreach (['01'=>'Leden','02'=>'Únor','03'=>'Březen','04'=>'Duben','05'=>'Květen','06'=>'Červen','07'=>'Červenec','08'=>'Srpen','09'=>'Září','10'=>'Říjen','11'=>'Listopad','12'=>'Prosinec'] as $monthValue => $monthLabel): ?>
                    <option value="<?= $monthValue ?>" <?= $monthValue === date('m') ? 'selected' : '' ?>><?= $monthLabel ?></option>
                <?php endforeach; ?>
            </select>
            <div id="athleteTrainingTiles" class="row g-3"><div class="col-12 text-muted">Načítám tréninky...</div></div>
        </div>
    </div>
</div>

<div class="tab-pane fade <?= $activeTab === 'apple' ? 'show active' : '' ?>" id="athlete-apple-pane" role="tabpanel" aria-labelledby="athlete-apple-tab" tabindex="0">
    <div class="card border-0 shadow-sm">
        <div class="card-body">
            <div class="d-flex align-items-center justify-content-between flex-wrap gap-2 mb-2">
                <h5 class="mb-0">Apple rychlý sync (CalDAV)</h5>
                <?php if ($athleteCaldavConnected): ?>
                <span class="badge text-bg-success">Připojeno</span>
                <?php else: ?>
                <span class="badge text-bg-secondary">Nepřipojeno</span>
                <?php endif; ?>
            </div>
            <div class="form-text mb-3">
                Přímý zápis do vašeho iCloud kalendáře bez čekání na obnovu ICS odběru.
            </div>

            <?php if (!empty($athlete['apple_caldav_sync_enabled']) && !empty($athlete['apple_caldav_last_error'])): ?>
            <div class="alert alert-danger py-2 px-3 small">
                <div class="fw-semibold mb-1"><i class="fas fa-circle-exclamation me-1"></i>Poslední chyba synchronizace</div>
                <div><?= h((string)$athlete['apple_caldav_last_error']) ?></div>
            </div>
            <?php elseif (!empty($athlete['apple_caldav_sync_enabled']) && !empty($athlete['apple_caldav_last_success_at'])): ?>
            <div class="alert alert-success py-2 px-3 small">
                Poslední úspěšná synchronizace: <?= h((string)$athlete['apple_caldav_last_success_at']) ?>
            </div>
            <?php endif; ?>

            <form method="post" class="mb-3 js-single-submit" id="athleteAppleCaldavForm">
                <?= csrfField() ?>
                <input type="hidden" name="action" value="update_apple_caldav_sync">

                <div class="form-check form-switch mb-3">
                    <input class="form-check-input" type="checkbox" role="switch" id="athleteAppleCaldavSyncEnabled" name="apple_caldav_sync_enabled" value="1" <?= !empty($athlete['apple_caldav_sync_enabled']) ? 'checked' : '' ?>>
                    <label class="form-check-label fw-semibold" for="athleteAppleCaldavSyncEnabled">Zapnout Apple CalDAV push synchronizaci</label>
                </div>

                <div class="row g-3">
                    <div class="col-12">
                        <label class="form-label fw-semibold" for="athleteAppleCaldavCalendarUrl">CalDAV URL kalendáře (volitelné)</label>
                        <input type="url" class="form-control" id="athleteAppleCaldavCalendarUrl" name="apple_caldav_calendar_url" placeholder="https://caldav.icloud.com/..." value="<?= h((string)($athlete['apple_caldav_calendar_url'] ?? '')) ?>">
                        <div class="form-text">Když necháte prázdné, systém hledá pouze kalendář s názvem TrainerApp.</div>
                    </div>
                    <div class="col-md-6">
                        <label class="form-label fw-semibold" for="athleteAppleCaldavUsername">Apple ID</label>
                        <input type="text" class="form-control" id="athleteAppleCaldavUsername" name="apple_caldav_username" value="<?= h((string)($athlete['apple_caldav_username'] ?? '')) ?>" autocomplete="username">
                    </div>
                    <div class="col-md-6">
                        <label class="form-label fw-semibold" for="athleteAppleCaldavAppPassword">App-specific heslo</label>
                        <input type="password" class="form-control" id="athleteAppleCaldavAppPassword" name="apple_caldav_app_password" value="<?= h((string)($athlete['apple_caldav_app_password'] ?? '')) ?>" autocomplete="new-password">
                        <div class="form-text text-danger">Nejedna se o heslo k Apple ID. Pouzijte pouze app-specific heslo vygenerovane na appleid.apple.com.</div>
                    </div>
                </div>

                <div class="apple-caldav-actions mt-3">
                    <button type="submit" class="btn btn-dark fw-semibold">
                        <i class="fas fa-bolt me-1"></i>Uložit CalDAV sync
                    </button>
                    <button type="submit" class="btn btn-outline-secondary fw-semibold" name="action" value="generate_apple_caldav_url">
                        <i class="fas fa-wand-magic-sparkles me-1"></i>Vygenerovat URL TrainerApp
                    </button>
                    <button type="submit" class="btn btn-outline-success fw-semibold" name="run_apple_caldav_backfill" value="1" id="athleteBackfillBtn">
                        <i class="fas fa-rotate me-1"></i><span class="js-btn-label">Natáhnout dřívější události</span>
                    </button>
                    <button type="submit" class="btn btn-outline-dark fw-semibold" name="action" value="cleanup_apple_caldav_deleted">
                        <i class="fas fa-broom me-1"></i>Smazat staré z iPhonu
                    </button>
                    <a href="<?= BASE_URL ?>/athlete_apple_caldav_mobileconfig.php" class="btn btn-outline-primary">
                        <i class="fas fa-mobile-screen-button me-1"></i>Stahnout Apple profil (.mobileconfig)
                    </a>
                    <?php if ($athleteCaldavConnected): ?>
                    <button type="submit" class="btn btn-outline-danger" name="action" value="disconnect_apple_caldav_sync" onclick="return confirm('Odpojit Apple CalDAV účet?');">
                        <i class="fas fa-link-slash me-1"></i>Odpojit účet
                    </button>
                    <?php endif; ?>
                </div>
                <?php if (!empty($athleteBackfillStats['available']) && !empty($athlete['apple_caldav_sync_enabled'])): ?>
                <div class="alert alert-info py-2 px-3 mt-3 mb-0 small">
                    <strong>Stav přenosu historie:</strong>
                    Zbývá nepřenesených: <strong><?= (int)$athleteBackfillStats['missing_events'] ?></strong>,
                    čeká ve frontě: <strong><?= (int)$athleteBackfillStats['queue_pending'] ?></strong>
                    <?php if ((int)$athleteBackfillStats['queue_processing'] > 0): ?>
                        , právě se zpracovává: <strong><?= (int)$athleteBackfillStats['queue_processing'] ?></strong>
                    <?php endif; ?>.
                    <?php if ((int)$athleteBackfillStats['missing_events'] > 0): ?>
                        Pokud číslo "Zbývá nepřenesených" neklesne na 0, klikněte znovu na <strong>Natáhnout dřívější události</strong>.
                    <?php else: ?>
                        Historie je kompletně přenesená.
                    <?php endif; ?>
                </div>
                <?php endif; ?>
                <div class="alert alert-warning py-2 px-3 mt-3 mb-0 small">
                    <strong>Dulezite:</strong> Po kliknuti na <strong>Vygenerovat URL TrainerApp</strong> se URL navaze a Apple CalDAV push synchronizace se zapne automaticky.
                    Neni potreba dalsi klik na Ulozit.
                </div>
            </form>

            <?php if ($athleteCaldavConnected): ?>
            <div class="alert alert-danger py-2 px-3 mt-2 mb-0 small">
                <div class="fw-semibold"><i class="fas fa-triangle-exclamation me-1"></i>Pozor na zdvojeni po instalaci profilu</div>
                <div>iOS po instalaci .mobileconfig prida vsechny kalendare Apple uctu. V aplikaci Kalendar nechte v sekci TrainerApp zapnuty pouze cilovy kalendar pro TrainerApp, ostatni odskrtnete.</div>
            </div>

            <div class="border border-danger rounded-3 p-3 mt-3 bg-white small">
                <div class="fw-semibold mb-2">Ukazkovy navod (co zapnout a co skryt)</div>
                <div class="row g-3">
                    <div class="col-md-6">
                        <div class="fw-semibold mb-1">Sekce: TrainerApp Sportovec</div>
                        <pre class="bg-light border rounded p-2 mb-0">[ ] Domaci
[ ] Pracovní kalendář
[ ] Kalendář 1
[x] TrainerApp   (nechat zapnute)
[ ] Kalendar</pre>
                    </div>
                    <div class="col-md-6">
                        <div class="fw-semibold mb-1">Sekce: iCloud</div>
                        <pre class="bg-light border rounded p-2 mb-0">[x] Domaci
[x] Pracovni kalendář
[x] Kalendář 1
[ ] TrainerApp   (vypnout, jinak duplicita)
[x] Kalendar</pre>
                    </div>
                </div>
                <div class="mt-2">Postup v iPhonu: Kalendar -> Kalendare. Stejny kalendar (napr. Cviceni) nesmi byt zapnuty v obou sekcich zaroven; nechte ho zapnuty jen v jedne sekci.</div>
            </div>
            <?php endif; ?>

            <div class="row g-3 small mt-1">
                <div class="col-lg-4">
                    <div class="border rounded-3 bg-light p-3 h-100">
                        <div class="fw-semibold mb-2">1. Vytvoření hesla u Apple</div>
                        <ol class="mb-0 ps-3">
                            <li>Otevřete <a href="https://appleid.apple.com" target="_blank" rel="noopener">appleid.apple.com</a> a přihlaste se svým Apple ID.</li>
                            <li>V sekci Sign-In and Security otevřete App-Specific Passwords.</li>
                            <li>Klikněte na Generate an app-specific password.</li>
                            <li>Napište název třeba TrainerApp.</li>
                            <li>Zkopírujte heslo a vložte ho do pole App-specific heslo zde v aplikaci.</li>
                        </ol>
                    </div>
                </div>
                <div class="col-lg-4">
                    <div class="border rounded-3 bg-light p-3 h-100">
                        <div class="fw-semibold mb-2">2. Doporučený kalendář (jen bez .mobileconfig)</div>
                        <ol class="mb-0 ps-3">
                            <li>Tento postup od bodu 2 platí pouze pokud jste nepoužili nastavovací soubor .mobileconfig.</li>
                            <li>Neni potreba predem rucne vytvaret kalendar TrainerApp v mobilu.</li>
                            <li>Kdyz nechate CalDAV URL prazdnou, system hleda cilovy kalendar TrainerApp a kdyz chybi, pokusi se ho vytvorit automaticky.</li>
                            <li>Když se termíny zapisují jinam, vložte sem ručně URL správného kalendáře a znovu uložte.</li>
                        </ol>
                    </div>
                </div>
                <div class="col-lg-4">
                    <div class="border rounded-3 bg-light p-3 h-100">
                        <div class="fw-semibold mb-2">3. Co se děje po uložení</div>
                        <ol class="mb-0 ps-3">
                            <li>Pred instalaci profilu musi byt v iPhonu zapnuto: Nastaveni > [tvoje jmeno] > iCloud > Kalendare.</li>
                            <li>Po stazeni .mobileconfig otevrete aplikaci Nastaveni a klepnete na polozku Profil byl stazen.</li>
                            <li>Vaše tréninky se zapisují přímo do iCloudu bez čekání na obnovu odběru.</li>
                            <li>Nové a změněné termíny se většinou projeví během několika sekund až minut.</li>
                            <li>Po instalaci .mobileconfig otevřete v iPhonu aplikaci Kalendář > Kalendáře a stejné kalendáře nenechávejte zapnuté v obou sekcích zároveň.</li>
                            <li>Pokud máte starý odebíraný Apple kalendář, vypněte ho, ať nevidíte duplicity.</li>
                        </ol>
                    </div>
                </div>
            </div>
        </div>
    </div>
</div>

<div class="tab-pane fade <?= $activeTab === 'google' ? 'show active' : '' ?>" id="athlete-google-pane" role="tabpanel" aria-labelledby="athlete-google-tab" tabindex="0">
    <div class="card border-0 shadow-sm">
        <div class="card-body">
            <form method="post" class="mb-3 js-single-submit">
                <?= csrfField() ?>
                <input type="hidden" name="action" value="update_google_calendar_sync">

                <div class="form-check form-switch mb-3">
                    <input class="form-check-input" type="checkbox" role="switch" id="athleteGoogleCalendarSyncEnabled" name="google_calendar_sync_enabled" value="1" <?= !empty($athlete['apple_calendar_sync_enabled']) ? 'checked' : '' ?>>
                    <label class="form-check-label fw-semibold" for="athleteGoogleCalendarSyncEnabled">Synchronizovat moje tréninky do Google Kalendáře</label>
                </div>

                <div class="form-text mb-3">
                    Synchronizují se stejné události jako do Apple Kalendáře. Neschválené termíny trenérem se v kalendáři zobrazí jako čekající na schválení.
                </div>

                <button type="submit" class="btn btn-warning fw-semibold">
                    <i class="fas fa-save me-1"></i>Uložit nastavení
                </button>
            </form>

            <?php if ($athleteGoogleCalendarUrl !== null): ?>
            <div class="alert alert-info py-2 small mb-3">
                Postup: 1) zkopírujte odkaz níže, 2) v Google Kalendáři zvolte Přidat kalendář podle URL, 3) potvrďte přidání. Budou se synchronizovat jen vaše tréninky.
            </div>
            <label class="form-label fw-semibold">Soukromý Google kalendář odkaz (ICS)</label>
            <div class="input-group mb-2">
                <input type="text" id="athleteGoogleCalendarUrlField" class="form-control" value="<?= h($athleteGoogleCalendarUrl) ?>" readonly onclick="this.select();">
                <button type="button" class="btn btn-outline-secondary" id="copyAthleteGoogleCalendarUrlBtn">Kopírovat odkaz</button>
            </div>
            <div class="d-flex flex-wrap gap-2 align-items-center mb-3">
                <a href="https://calendar.google.com/calendar/u/0/r/settings/addbyurl?cid=<?= rawurlencode($athleteGoogleCalendarUrl) ?>" target="_blank" rel="noopener" class="btn btn-outline-dark btn-sm">Otevřít Přidat podle URL</a>
                <span class="small text-muted" id="copyAthleteGoogleCalendarUrlStatus" aria-live="polite"></span>
            </div>
            <div class="alert alert-warning py-2 small mb-3">
                Na mobilu se nový odběr v aplikaci Google Kalendář často projeví se zpožděním. Pokud už kalendář vidíte na počítači, je to v pořádku a na mobil se obvykle doplní automaticky později.
            </div>
            <div class="row g-3 small mb-2">
                <div class="col-md-6">
                    <div class="border rounded-3 bg-light p-3 h-100">
                        <div class="fw-semibold mb-2">Postup na webu Google Kalendáře</div>
                        <ol class="mb-0 ps-3">
                            <li>Otevřete Google Kalendář v prohlížeči.</li>
                            <li>V levém panelu klikněte na plus u Další kalendáře.</li>
                            <li>Zvolte Z URL a vložte soukromý ICS odkaz.</li>
                            <li>Potvrďte Přidat kalendář.</li>
                        </ol>
                    </div>
                </div>
                <div class="col-md-6">
                    <div class="border rounded-3 bg-light p-3 h-100">
                        <div class="fw-semibold mb-2">Postup na mobilu (Android/iPhone)</div>
                        <ol class="mb-0 ps-3">
                            <li>Otevřete Google Kalendář v mobilním prohlížeči, ne v aplikaci: <a href="https://calendar.google.com/calendar/u/0/r/settings/addbyurl" target="_blank" rel="noopener">https://calendar.google.com/calendar/u/0/r/settings/addbyurl</a>.</li>
                            <li>Přihlaste se stejným Google účtem jako v aplikaci.</li>
                            <li>Vložte URL přes Přidat kalendář podle URL.</li>
                            <li>Počkejte na první synchronizaci a v aplikaci zkontrolujte, že je kalendář zapnutý.</li>
                        </ol>
                    </div>
                </div>
            </div>
            <details class="mt-3">
                <summary class="small text-muted" style="cursor:pointer;">Pokročilé: bezpečnost soukromého odkazu</summary>
                <div class="small text-muted mt-2">
                    Obnovení soukromého odkazu okamžitě zneplatní původní URL. Použijte pouze tehdy, pokud se domníváte, že byl odkaz sdílen nepovolané osobě nebo pokud potřebujete vynutit nový odběr.
                </div>
                <form method="post" class="mt-2 js-single-submit">
                    <?= csrfField() ?>
                    <input type="hidden" name="action" value="regenerate_google_calendar_token">
                    <button type="submit" class="btn btn-outline-danger btn-sm" onclick="return confirm('Opravdu obnovit soukromý odkaz? Tímto okamžitě přestanou fungovat všechny stávající Google odběry a bude nutné přidat nový odkaz.');">
                        <i class="fas fa-rotate-right me-1"></i>Obnovit soukromý odkaz
                    </button>
                </form>
            </details>
            <?php else: ?>
            <div class="small text-muted">Po zapnutí a uložení se zde zobrazí váš soukromý odkaz pro Google Kalendář.</div>
            <?php endif; ?>
        </div>
    </div>
</div>
</div>

<div class="modal fade" id="eventDetailModal" tabindex="-1" aria-hidden="true">
    <div class="modal-dialog modal-dialog-centered">
        <div class="modal-content">
            <div class="modal-header bg-dark text-white">
                <h5 class="modal-title"><i class="fas fa-calendar-day me-2 text-warning"></i>Detail události</h5>
                <button type="button" class="btn-close btn-close-white" data-bs-dismiss="modal"></button>
            </div>
            <div class="modal-body">
                <div class="mb-2">
                    <div class="small text-muted">Název</div>
                    <div class="fw-semibold" id="eventDetailTitle">-</div>
                </div>
                <div class="mb-2 d-none" id="eventDetailPairRow">
                    <div class="small text-muted">Ve dvojici s</div>
                    <div class="fw-semibold" id="eventDetailPair">-</div>
                </div>
                <div class="mb-2">
                    <div class="small text-muted">Termín</div>
                    <div class="fw-semibold" id="eventDetailWhen">-</div>
                </div>
                <div class="mb-2">
                    <div class="small text-muted">Místo</div>
                    <div class="fw-semibold" id="eventDetailLocation">-</div>
                </div>
                <div class="mb-1">
                    <div class="small text-muted">Stav</div>
                    <div class="fw-semibold" id="eventDetailStatus">-</div>
                </div>
                <div class="alert alert-success border mt-3 mb-0 py-2 d-none" id="eventDetailPaymentInfo"></div>
                <div class="alert alert-warning border mt-3 mb-0 py-2 d-none" id="eventDetailRescheduleInfo"></div>
                <div class="alert alert-light border mt-3 mb-0 py-2" id="eventDetailCancelInfo">Tento termín lze zrušit.</div>
            </div>
            <div class="modal-footer">
                <a href="#" class="btn btn-outline-primary" id="eventDetailAddToIosBtn" target="_blank" rel="noopener">
                    <i class="fas fa-mobile-screen-button me-1"></i>Přidat do iOS kalendáře
                </a>
                <button type="button" class="btn btn-outline-warning d-none" id="eventDetailPrimaryActionBtn">
                    <i class="fas fa-pen me-1"></i><span id="eventDetailPrimaryActionLabel">Upravit termín</span>
                </button>
                <button type="button" class="btn btn-outline-secondary" data-bs-dismiss="modal">Zavřít</button>
                <button type="button" class="btn btn-danger" id="eventDetailCancelBtn">
                    <i class="fas fa-trash-alt me-1"></i><span id="eventDetailCancelLabel">Zrušit událost</span>
                </button>
            </div>
        </div>
    </div>
</div>

<div class="modal fade" id="reserveModal" tabindex="-1" aria-hidden="true">
    <div class="modal-dialog">
        <div class="modal-content">
            <form id="reserveForm">
                <div class="modal-header bg-dark text-white">
                    <h5 class="modal-title" id="reserveModalTitle"><i class="fas fa-calendar-plus me-2 text-warning"></i>Rezervovat termín</h5>
                    <button type="button" class="btn-close btn-close-white" data-bs-dismiss="modal"></button>
                </div>
                <div class="modal-body">
                    <input type="hidden" id="reserveStart" value="">
                    <input type="hidden" id="reserveEventId" value="">
                    <input type="hidden" id="reserveMode" value="create">
                    <input type="hidden" id="reserveRequestChangeForEventId" value="">

                    <div class="mb-2">
                        <label class="form-label fw-semibold">Čas začátku</label>
                        <div class="row g-2">
                            <div class="col-md-7">
                                <input type="date" class="form-control" id="reserveDate" required>
                            </div>
                            <div class="col-3 col-md-3">
                                <select id="reserveHour" class="form-select" required></select>
                            </div>
                            <div class="col-3 col-md-2">
                                <select id="reserveMinute" class="form-select" required>
                                    <option value="00">00</option>
                                    <option value="15">15</option>
                                    <option value="30">30</option>
                                    <option value="45">45</option>
                                </select>
                            </div>
                        </div>
                        <div class="small text-muted mt-1" id="reserveDurationHint">Délka je vždy pevně 60 minut.</div>
                    </div>

                    <div class="mb-2">
                        <label class="form-label fw-semibold d-block">Typ události</label>
                        <div class="d-flex flex-column gap-2">
                            <div class="form-check">
                                <input class="form-check-input" type="radio" name="reserveTitleType" id="reserveTitleTraining" value="training" checked>
                                <label class="form-check-label" for="reserveTitleTraining">Trénink</label>
                            </div>
                            <div class="form-check">
                                <input class="form-check-input" type="radio" name="reserveTitleType" id="reserveTitleConsultation" value="consultation">
                                <label class="form-check-label" for="reserveTitleConsultation">Konzultační hodina</label>
                            </div>
                            <div class="form-check">
                                <input class="form-check-input" type="radio" name="reserveTitleType" id="reserveTitleOther" value="other">
                                <label class="form-check-label" for="reserveTitleOther">Jiné</label>
                            </div>
                        </div>
                    </div>

                    <?php if (!empty($pairPartners)): ?>
                    <div class="mb-2 d-none" id="reservePairWrap">
                        <label for="reservePairAthlete" class="form-label fw-semibold">Párový trénink</label>
                        <select id="reservePairAthlete" class="form-select">
                            <option value="">-- Bez páru (běžný trénink) --</option>
                            <?php foreach ($pairPartners as $pairPartner): ?>
                            <option value="<?= (int)$pairPartner['id'] ?>"><?= h($pairPartner['last_name'] . ' ' . $pairPartner['first_name']) ?></option>
                            <?php endforeach; ?>
                        </select>
                        <div class="small text-muted mt-1">Můžete přidat do páru sportovce, kterého trenér povolil. Oba obdržíte potvrzení požadavku.</div>
                    </div>
                    <?php endif; ?>

                    <div class="mb-2 d-none" id="reserveDurationWrap">
                        <label for="reserveDuration" class="form-label fw-semibold">Délka události</label>
                        <select id="reserveDuration" class="form-select">
                            <option value="15">15 minut</option>
                            <option value="30">30 minut</option>
                            <option value="45">45 minut</option>
                            <option value="60" selected>60 minut</option>
                        </select>
                    </div>

                    <div>
                        <label class="form-label fw-semibold">Místo</label>
                        <div class="input-group">
                            <select id="reserveLocation" class="form-select">
                                <option value="">Vyberte místo</option>
                                <?php foreach ($venues as $venue): ?>
                                <option value="<?= h((string)$venue['name']) ?>"
                                        data-address="<?= h((string)($venue['address'] ?? '')) ?>"
                                        data-note="<?= h((string)($venue['note'] ?? '')) ?>">
                                    <?= h((string)$venue['name']) ?>
                                    <?php if (!empty($venue['address'])): ?>
                                    - <?= h((string)$venue['address']) ?>
                                    <?php endif; ?>
                                </option>
                                <?php endforeach; ?>
                            </select>
                        </div>
                        <div class="small text-muted mt-1" id="reserveLocationHint"></div>
                    </div>

                    <div class="alert alert-warning mt-3 mb-0 d-none" id="reserveMakeupSuggestion">
                        <div class="fw-semibold mb-1"><i class="fas fa-circle-exclamation me-1"></i>Aktivní storno s nárokem na náhradu</div>
                        <div class="small" id="reserveMakeupSuggestionText"></div>
                        <div class="form-check mt-2">
                            <input class="form-check-input" type="checkbox" id="reserveUseMakeup">
                            <label class="form-check-label fw-semibold" for="reserveUseMakeup">Rezervovat tento termín jako náhradu</label>
                        </div>
                        <div class="small text-muted mt-2">Rezervace bude navázaná na konkrétní storno a započítá se pouze jednou.</div>
                    </div>
                </div>
                <div class="modal-footer">
                    <button type="button" class="btn btn-outline-secondary" data-bs-dismiss="modal">Zrušit</button>
                    <button type="submit" class="btn btn-warning fw-bold" id="reserveSubmitBtn">Rezervovat</button>
                </div>
            </form>
        </div>
    </div>
</div>

<script src="https://unpkg.com/@daypilot/daypilot-lite-javascript@5.6.0/daypilot-javascript.min.js"></script>
<script src="<?= BASE_URL ?>/assets/js/calendar-mobile-week.js?v=<?= (int)@filemtime(__DIR__ . '/assets/js/calendar-mobile-week.js') ?>"></script>

<script>
document.addEventListener('DOMContentLoaded', () => {
    const csrfToken = <?= json_encode(csrfToken(), JSON_UNESCAPED_UNICODE) ?>;
    const currentAthleteId = <?= (int)$athleteId ?>;
    const weekRangeLabel = document.getElementById('weekRangeLabel');
    const daypilotCalendarEl = document.getElementById('daypilotCalendar');
    window.TrainerCalendarMobileWeek.observeTitles(daypilotCalendarEl);
    const eventDetailModalEl = document.getElementById('eventDetailModal');
    const eventDetailModal = new bootstrap.Modal(eventDetailModalEl);
    let eventDetailModalActive = false;
    eventDetailModalEl.addEventListener('show.bs.modal', () => { eventDetailModalActive = true; });
    eventDetailModalEl.addEventListener('hidden.bs.modal', () => { eventDetailModalActive = false; });
    const reserveModalEl = document.getElementById('reserveModal');
    const reserveModal = new bootstrap.Modal(reserveModalEl);
    const reserveLocationInput = document.getElementById('reserveLocation');
    const reserveLocationHint = document.getElementById('reserveLocationHint');
    const reserveDateInput = document.getElementById('reserveDate');
    const reserveHourInput = document.getElementById('reserveHour');
    const reserveMinuteInput = document.getElementById('reserveMinute');
    const reserveStartInput = document.getElementById('reserveStart');
    const reserveEventIdInput = document.getElementById('reserveEventId');
    const reserveModeInput = document.getElementById('reserveMode');
    const reserveRequestChangeForEventIdInput = document.getElementById('reserveRequestChangeForEventId');
    const reserveDurationWrap = document.getElementById('reserveDurationWrap');
    const reserveDurationInput = document.getElementById('reserveDuration');
    const reserveDurationHint = document.getElementById('reserveDurationHint');
    const reservePairWrap = document.getElementById('reservePairWrap');
    const reservePairAthleteInput = document.getElementById('reservePairAthlete');
    const reserveModalTitleEl = document.getElementById('reserveModalTitle');
    const reserveSubmitBtn = document.getElementById('reserveSubmitBtn');
    const reserveMakeupSuggestion = document.getElementById('reserveMakeupSuggestion');
    const reserveMakeupSuggestionText = document.getElementById('reserveMakeupSuggestionText');
    const reserveUseMakeupInput = document.getElementById('reserveUseMakeup');
    const eventDetailTitleEl = document.getElementById('eventDetailTitle');
    const eventDetailWhenEl = document.getElementById('eventDetailWhen');
    const eventDetailLocationEl = document.getElementById('eventDetailLocation');
    const eventDetailStatusEl = document.getElementById('eventDetailStatus');
    const eventDetailPaymentInfoEl = document.getElementById('eventDetailPaymentInfo');
    const eventDetailCancelInfoEl = document.getElementById('eventDetailCancelInfo');
    const eventDetailAddToIosBtn = document.getElementById('eventDetailAddToIosBtn');
    const eventDetailPrimaryActionBtn = document.getElementById('eventDetailPrimaryActionBtn');
    const eventDetailPrimaryActionLabel = document.getElementById('eventDetailPrimaryActionLabel');
    const eventDetailCancelBtn = document.getElementById('eventDetailCancelBtn');
    const athleteMonthInput = document.getElementById('athleteMonthInput');
    const athleteMonthListBody = document.getElementById('athleteMonthListBody');
    const athleteMonthListEmpty = document.getElementById('athleteMonthListEmpty');
    const athleteTrainingTiles = document.getElementById('athleteTrainingTiles');
    const athleteTrainingYearFilter = document.getElementById('athleteTrainingYearFilter');
    const athleteTrainingStatusFilter = document.getElementById('athleteTrainingStatusFilter');
    const athleteShowCancelledBtn = document.getElementById('athleteShowCancelledBtn');
    const athleteTrainingMonthFilter = document.getElementById('athleteTrainingMonthFilter');
    const athleteTrainingMonthSelect = document.getElementById('athleteTrainingMonthSelect');
    let athleteTrainingMonth = String(new Date().getMonth() + 1).padStart(2, '0');
    let athleteShowingCancelled = false;
    const athleteWeekMonthJumpInput = document.getElementById('athleteWeekMonthJumpInput');
    const athleteWeekRangeJumpSelect = document.getElementById('athleteWeekRangeJumpSelect');
    const athleteAppleCaldavForm = document.getElementById('athleteAppleCaldavForm');
    const reserveForm = document.getElementById('reserveForm');
    const athleteAppleCaldavActive = <?= !empty($athleteAppleCaldavActive) ? 'true' : 'false' ?>;
    let dayPilotLoadPromise = null;

    function getSubmitControls(form) {
        return Array.from(form.querySelectorAll('button[type="submit"], input[type="submit"]'));
    }

    function setButtonBusy(button, busyText = 'Zpracovávám...') {
        const originalHtml = button.innerHTML;
        if (!button.style.minWidth) {
            button.style.minWidth = `${Math.ceil(button.offsetWidth)}px`;
        }
        button.disabled = true;
        button.classList.add('disabled');
        button.setAttribute('aria-disabled', 'true');
        button.setAttribute('aria-busy', 'true');
        button.innerHTML = `<span class="spinner-border spinner-border-sm me-2" role="status" aria-hidden="true"></span>${busyText}`;

        return () => {
            button.disabled = false;
            button.classList.remove('disabled');
            button.removeAttribute('aria-disabled');
            button.removeAttribute('aria-busy');
            button.innerHTML = originalHtml;
        };
    }

    function beginAsyncFormSubmit(form, submitter, busyText = 'Zpracovávám...') {
        if (!form || form.dataset.submitting === '1') {
            return null;
        }

        form.dataset.submitting = '1';
        const controls = getSubmitControls(form);
        const originalStates = controls.map((control) => ({
            control,
            disabled: control.disabled,
        }));
        controls.forEach((control) => {
            control.disabled = true;
            control.classList.add('disabled');
            control.setAttribute('aria-disabled', 'true');
        });

        const restoreBusy = submitter ? setButtonBusy(submitter, busyText) : null;

        return () => {
            form.dataset.submitting = '0';
            if (restoreBusy) {
                restoreBusy();
            }
            originalStates.forEach(({ control, disabled }) => {
                control.disabled = disabled;
                control.classList.toggle('disabled', disabled);
                if (disabled) {
                    control.setAttribute('aria-disabled', 'true');
                } else {
                    control.removeAttribute('aria-disabled');
                }
            });
        };
    }

    function beginBusyButton(button, busyText) {
        if (!button || button.dataset.submitting === '1') {
            return null;
        }
        button.dataset.submitting = '1';
        const restore = setButtonBusy(button, busyText);
        return () => {
            button.dataset.submitting = '0';
            restore();
        };
    }

    document.querySelectorAll('form.js-single-submit').forEach((form) => {
        form.addEventListener('submit', (event) => {
            if (form.dataset.submitting === '1') {
                event.preventDefault();
                return;
            }

            const submitter = event.submitter || form.querySelector('button[type="submit"], input[type="submit"]');
            const controls = getSubmitControls(form);
            controls.forEach((control) => {
                control.disabled = true;
                control.classList.add('disabled');
                control.setAttribute('aria-disabled', 'true');
            });

            if (submitter) {
                setButtonBusy(submitter, 'Zpracovávám...');
            }
            form.dataset.submitting = '1';
        });
    });

    const calendarUrlParams = new URLSearchParams(window.location.search);
    const focusDateParam = (calendarUrlParams.get('focus_date') || '').trim();
    let pendingFocusEventId = Number(calendarUrlParams.get('focus_event') || 0);
    let currentWeekStart = getMonday(new Date());
    if (/^\d{4}-\d{2}-\d{2}$/.test(focusDateParam)) {
        const focusDate = new Date(`${focusDateParam}T00:00:00`);
        if (!Number.isNaN(focusDate.getTime()) && toDateKey(focusDate) === focusDateParam) {
            currentWeekStart = getMonday(focusDate);
        }
    }
    let weekDataRequestSeq = 0;
    let events = [];
    let locks = [];
    let dayPilotCalendar = null;
    let currentTimeSlotKey = '';
    let selectedEventForDetail = null;
    const reserveMakeupSuggestionCache = new Map();
    const hourStart = 5;
    const hourEnd = 22;
    const calendarCompactMedia = window.matchMedia('(max-width: 991.98px)');
    let calendarCellHeight = calendarCompactMedia.matches ? 56 : 68;
    calendarCompactMedia.addEventListener('change', () => {
        calendarCellHeight = calendarCompactMedia.matches ? 56 : 68;
        if (dayPilotCalendar) renderDayPilotCalendar();
    });
    const eventColorSchemes = {
        blue: { backColor: '#0ea5e9', barColor: '#0284c7', fontColor: '#ffffff' },
        green: { backColor: '#22c55e', barColor: '#16a34a', fontColor: '#ffffff' },
        red: { backColor: '#ef4444', barColor: '#dc2626', fontColor: '#ffffff' },
        orange: { backColor: '#f97316', barColor: '#ea580c', fontColor: '#ffffff' },
        teal: { backColor: '#14b8a6', barColor: '#0f766e', fontColor: '#ffffff' },
        yellow: { backColor: '#facc15', barColor: '#ca8a04', fontColor: '#111827' },
        purple: { backColor: '#8b5cf6', barColor: '#7c3aed', fontColor: '#ffffff' },
        gray: { backColor: '#6b7280', barColor: '#4b5563', fontColor: '#ffffff' },
    };

    function normalizeColorKey(colorKey) {
        if (typeof colorKey !== 'string') {
            return 'blue';
        }
        return Object.prototype.hasOwnProperty.call(eventColorSchemes, colorKey) ? colorKey : 'blue';
    }

    function getEventColorScheme(event) {
        if (event.is_foreign) {
            return { backColor: '#1f2937', barColor: '#111827', fontColor: '#ffffff' };
        }

        if ((event.approval_status || 'approved') === 'pending') {
            return { backColor: '#f97316', barColor: '#ea580c', fontColor: '#ffffff' };
        }

        return eventColorSchemes.green;
    }

    function getEventStatusMeta(event) {
        if ((event.approval_status || 'approved') === 'approved' && Number(event.reschedule_request_id || 0) > 0) {
            return {
                label: 'Čeká na změnu',
                className: 'reschedule-origin',
            };
        }

        if ((event.approval_status || 'approved') === 'pending') {
            return {
                label: 'Ke schválení',
                className: 'pending',
            };
        }

        if (event.coach_modified_at) {
            return {
                label: 'Upraveno trenérem',
                className: 'updated',
            };
        }

        return {
            label: '',
            className: '',
        };
    }

    function getRescheduleRequestForOrigin(event) {
        if (!event || Number(event.reschedule_request_id || 0) <= 0) {
            return null;
        }

        return {
            starts_at: event.reschedule_request_starts_at,
            ends_at: event.reschedule_request_ends_at,
        };
    }

    function getReserveTitleTypeFromEvent(event) {
        const title = String(event && event.custom_title ? event.custom_title : '').trim().toLowerCase();
        if (title === 'konzultační hodina' || title === 'konzultacni hodina') {
            return 'consultation';
        }
        if (title === 'jiné' || title === 'jine') {
            return 'other';
        }
        return 'training';
    }

    function getSelectedReserveTitleType() {
        return document.querySelector('input[name="reserveTitleType"]:checked')?.value || 'training';
    }

    function reserveTitleTypeAllowsCustomDuration(type) {
        return type === 'consultation' || type === 'other';
    }

    function getSelectedReserveDuration() {
        if (!reserveTitleTypeAllowsCustomDuration(getSelectedReserveTitleType())) {
            return 60;
        }
        const value = Number(reserveDurationInput?.value || 60);
        return [15, 30, 45, 60].includes(value) ? value : 60;
    }

    function updateReserveDurationVisibility() {
        const canChooseDuration = reserveTitleTypeAllowsCustomDuration(getSelectedReserveTitleType());
        if (reserveDurationWrap) {
            reserveDurationWrap.classList.toggle('d-none', !canChooseDuration);
        }
        if (reserveDurationHint) {
            reserveDurationHint.classList.toggle('d-none', canChooseDuration);
        }
        if (!canChooseDuration && reserveDurationInput) {
            reserveDurationInput.value = '60';
        }
    }

    function updateReservePairVisibility() {
        if (!reservePairWrap || !reservePairAthleteInput) {
            return;
        }
        const mode = reserveModeInput.value || 'create';
        const canChoosePair = getSelectedReserveTitleType() === 'training' && (mode === 'create' || mode === 'edit');
        reservePairWrap.classList.toggle('d-none', !canChoosePair);
        if (!canChoosePair) {
            reservePairAthleteInput.value = '';
        }
    }

    function getSelectedReservePairAthleteId() {
        if (!reservePairAthleteInput || reservePairWrap.classList.contains('d-none')) {
            return 0;
        }
        return Number(reservePairAthleteInput.value || 0);
    }

    function setReserveDurationFromEvent(event) {
        if (!reserveDurationInput) {
            return;
        }
        let duration = 60;
        if (event) {
            const startDate = fromSqlDateTime(event.starts_at);
            const endDate = fromSqlDateTime(event.ends_at);
            const diff = Math.round((endDate - startDate) / 60000);
            if ([15, 30, 45, 60].includes(diff)) {
                duration = diff;
            }
        }
        reserveDurationInput.value = String(duration);
    }

    function getPairPartnerLabel(event) {
        if (!event || event.is_foreign) {
            return '';
        }
        const primaryId = Number(event.athlete_id || 0);
        const secondId = Number(event.second_athlete_id || 0);
        if (!primaryId || !secondId) {
            return '';
        }
        if (secondId === currentAthleteId) {
            return [event.first_name, event.last_name].filter(Boolean).join(' ').trim();
        }
        return [event.second_first_name, event.second_last_name].filter(Boolean).join(' ').trim();
    }

    function getEventTitle(event) {
        if (event.is_foreign) {
            return 'Obsazeno';
        }

        if (event.second_athlete_id) {
            return 'Párový trénink';
        }

        if (event.custom_title) {
            return event.custom_title;
        }
        if (event.athlete_id) {
            return 'Trénink';
        }
        return 'Rezervace';
    }

    function getMonday(date) {
        const d = new Date(date);
        d.setHours(0, 0, 0, 0);
        const day = d.getDay();
        const diff = d.getDate() - (day === 0 ? 6 : day - 1);
        d.setDate(diff);
        return d;
    }

    function addDays(date, days) {
        const d = new Date(date);
        d.setDate(d.getDate() + days);
        return d;
    }

    function toDateKey(date) {
        const y = date.getFullYear();
        const m = String(date.getMonth() + 1).padStart(2, '0');
        const d = String(date.getDate()).padStart(2, '0');
        return `${y}-${m}-${d}`;
    }

    const czechDayNamesFull = ['Neděle', 'Pondělí', 'Úterý', 'Středa', 'Čtvrtek', 'Pátek', 'Sobota'];
    const czechHolidayCache = {};

    function getCzechHolidaysForYear(year) {
        if (czechHolidayCache[year]) {
            return czechHolidayCache[year];
        }
        const pad = (n) => String(n).padStart(2, '0');
        const holidays = {};
        [
            [1, 1, 'Nový rok / Den obnovy samostatného českého státu'],
            [5, 1, 'Svátek práce'],
            [5, 8, 'Den vítězství'],
            [7, 5, 'Den slovanských věrozvěstů Cyrila a Metoděje'],
            [7, 6, 'Den upálení mistra Jana Husa'],
            [9, 28, 'Den české státnosti'],
            [10, 28, 'Den vzniku samostatného československého státu'],
            [11, 17, 'Den boje za svobodu a demokracii'],
            [12, 24, 'Štědrý den'],
            [12, 25, '1. svátek vánoční'],
            [12, 26, '2. svátek vánoční'],
        ].forEach(([month, day, name]) => {
            holidays[`${year}-${pad(month)}-${pad(day)}`] = name;
        });

        // Gregoriánský výpočet Velikonoční neděle (anonymní algoritmus) → Velký pátek a Velikonoční pondělí
        const a = year % 19;
        const b = Math.floor(year / 100);
        const c = year % 100;
        const d = Math.floor(b / 4);
        const e = b % 4;
        const f = Math.floor((b + 8) / 25);
        const g = Math.floor((b - f + 1) / 3);
        const h = (19 * a + b - d - g + 15) % 30;
        const i = Math.floor(c / 4);
        const k = c % 4;
        const l = (32 + 2 * e + 2 * i - h - k) % 7;
        const m = Math.floor((a + 11 * h + 22 * l) / 451);
        const easterMonth = Math.floor((h + l - 7 * m + 114) / 31);
        const easterDay = ((h + l - 7 * m + 114) % 31) + 1;
        const easterSunday = new Date(year, easterMonth - 1, easterDay);
        const goodFriday = new Date(easterSunday);
        goodFriday.setDate(goodFriday.getDate() - 2);
        const easterMonday = new Date(easterSunday);
        easterMonday.setDate(easterMonday.getDate() + 1);
        holidays[toDateKey(goodFriday)] = 'Velký pátek';
        holidays[toDateKey(easterMonday)] = 'Velikonoční pondělí';

        czechHolidayCache[year] = holidays;
        return holidays;
    }

    function getCzechHolidayName(dateKey) {
        const year = Number(String(dateKey).slice(0, 4));
        if (!year) {
            return null;
        }
        return getCzechHolidaysForYear(year)[dateKey] || null;
    }

    function toDateTimeInputValue(date) {
        const y = date.getFullYear();
        const m = String(date.getMonth() + 1).padStart(2, '0');
        const d = String(date.getDate()).padStart(2, '0');
        const h = String(date.getHours()).padStart(2, '0');
        const min = String(date.getMinutes()).padStart(2, '0');
        return `${y}-${m}-${d}T${h}:${min}`;
    }

    function toMonthKey(date) {
        const y = date.getFullYear();
        const m = String(date.getMonth() + 1).padStart(2, '0');
        return `${y}-${m}`;
    }

    function toDateTimeSecondsValue(date) {
        return `${toDateTimeInputValue(date)}:00`;
    }

    function fromSqlDateTime(value) {
        return new Date(String(value).replace(' ', 'T'));
    }

    function escapeHtml(value) {
        return String(value)
            .replace(/&/g, '&amp;')
            .replace(/</g, '&lt;')
            .replace(/>/g, '&gt;')
            .replace(/"/g, '&quot;')
            .replace(/'/g, '&#39;');
    }

    function getIcloudSyncBadgeHtml(event, dark = false) {
        if (!event || !event.is_caldav_synced) {
            return '';
        }
        const style = dark
            ? 'background:rgba(17,24,39,.14);border-color:rgba(17,24,39,.35);color:#111827;'
            : '';
        return `<span class="icloud-sync-mark" title="Synchronizováno do iCloud" aria-label="Synchronizováno do iCloud" style="${style}">☁</span>`;
    }

    function dayPilotDateToJs(value) {
        if (!value) return null;
        const raw = typeof value.toString === 'function' ? value.toString() : String(value);
        return new Date(raw.replace(' ', 'T'));
    }

    function formatDateCs(date) {
        return `${String(date.getDate()).padStart(2, '0')}.${String(date.getMonth() + 1).padStart(2, '0')}.${date.getFullYear()}`;
    }

    function formatTimeCs(date) {
        return `${String(date.getHours()).padStart(2, '0')}:${String(date.getMinutes()).padStart(2, '0')}`;
    }

    function snapDateToQuarterHour(date) {
        const d = new Date(date);
        d.setSeconds(0, 0);
        const minutes = d.getMinutes();
        const snappedMinutes = Math.round(minutes / 15) * 15;
        if (snappedMinutes >= 60) {
            d.setHours(d.getHours() + 1, 0, 0, 0);
        } else {
            d.setMinutes(snappedMinutes, 0, 0);
        }
        return d;
    }

    function populateReserveHourOptions() {
        reserveHourInput.innerHTML = '';
        for (let hour = hourStart; hour < hourEnd; hour++) {
            const value = String(hour).padStart(2, '0');
            const option = document.createElement('option');
            option.value = value;
            option.textContent = value;
            reserveHourInput.appendChild(option);
        }
    }

    function syncReserveStartFromControls() {
        const date = reserveDateInput.value;
        const hour = reserveHourInput.value;
        const minute = reserveMinuteInput.value;
        if (!date || !hour || !minute) {
            reserveStartInput.value = '';
            return null;
        }
        reserveStartInput.value = `${date}T${hour}:${minute}`;
        return new Date(`${date}T${hour}:${minute}`);
    }

    function setReserveStartControls(date) {
        const snapped = snapDateToQuarterHour(date);
        const minute = String(snapped.getMinutes()).padStart(2, '0');
        reserveDateInput.value = toDateKey(snapped);
        reserveHourInput.value = String(snapped.getHours()).padStart(2, '0');
        reserveMinuteInput.value = ['00', '15', '30', '45'].includes(minute) ? minute : '00';
        syncReserveStartFromControls();
    }

    function canCancelEventByTime(event) {
        if (!event || !event.starts_at) return false;
        const startDate = fromSqlDateTime(event.starts_at);
        if (!(startDate instanceof Date) || Number.isNaN(startDate.getTime())) return false;
        return startDate > new Date();
    }

    function getWeekRangeLabel() {
        const start = new Date(currentWeekStart);
        const end = addDays(start, 6);
        return `${formatDateCs(start)} - ${formatDateCs(end)}`;
    }

    function isRangeLocked(start, end) {
        return locks.some((lock) => {
            const lockStart = fromSqlDateTime(lock.starts_at);
            const lockEnd = fromSqlDateTime(lock.ends_at);
            return lockStart < end && lockEnd > start;
        });
    }

    function isRangeOccupied(start, end) {
        return events.some((event) => {
            const eventStart = fromSqlDateTime(event.starts_at);
            const eventEnd = fromSqlDateTime(event.ends_at);
            return eventStart < end && eventEnd > start;
        });
    }

    function toDayPilotEvent(event) {
        const startDate = fromSqlDateTime(event.starts_at);
        const endDate = fromSqlDateTime(event.ends_at);
        const title = getEventTitle(event);
        const statusMeta = getEventStatusMeta(event);
        const rescheduleRequest = getRescheduleRequestForOrigin(event);
        const pairPartnerLabel = getPairPartnerLabel(event);
        const timeLabel = `${formatTimeCs(startDate)} - ${formatTimeCs(endDate)}`;
        const replacementSourceStart = event.replacement_for_starts_at
            ? fromSqlDateTime(event.replacement_for_starts_at)
            : null;
        const replacementLabel = replacementSourceStart
            ? `Náhrada za ${formatDateCs(replacementSourceStart)}`
            : '';
        const detailLine = event.is_foreign
            ? timeLabel
            : [pairPartnerLabel ? `S: ${pairPartnerLabel}` : '', event.location ? `Místo: ${event.location}` : 'Místo: -', timeLabel].filter(Boolean).join('\n');
        const place = event.is_foreign ? '' : (event.location ? `\nMísto: ${event.location}` : '');
        const pairLine = (!event.is_foreign && pairPartnerLabel) ? `\nVe dvojici s: ${pairPartnerLabel}` : '';
        const time = `\nČas: ${formatTimeCs(startDate)} - ${formatTimeCs(endDate)}`;
        const color = getEventColorScheme(event);
        const statusLine = (!event.is_foreign && statusMeta.label) ? `\nStav: ${statusMeta.label}` : '';
        const paymentPaid = String(event.payment_status || '') === 'paid';
        const paymentLabel = paymentPaid ? 'Uhrazeno' : '';
        const ownedByAthlete = Boolean(event.is_mine || event.is_requested_by_me);
        const canCancel = Boolean(event.can_cancel ?? ownedByAthlete);
        const nonCancelableOwnedEvent = ownedByAthlete && !canCancel;
        const isForeign = Boolean(event.is_foreign);
        const syncBadgeHtml = getIcloudSyncBadgeHtml(event);
        const rescheduleLabel = rescheduleRequest ? 'Čeká na změnu' : '';

        return {
            id: String(event.id),
            text: [title, detailLine].filter(Boolean).join('\n'),
            html: isForeign
                ? `<div style="font-weight:700;line-height:1.15;font-size:12px;">${escapeHtml(title)}</div><div style="font-size:11px;line-height:1.15;margin-top:2px;">${escapeHtml(timeLabel)}</div>`
                : `<div style="display:flex;align-items:center;font-weight:700;line-height:1.15;font-size:12px;">${syncBadgeHtml}<span class="calendar-event-title">${window.TrainerCalendarMobileWeek.titleHtml(title, escapeHtml)}</span></div>${pairPartnerLabel ? `<div style="font-size:11px;line-height:1.15;margin-top:2px;font-weight:600;">${escapeHtml('s ' + pairPartnerLabel)}</div>` : ''}<div style="font-size:11px;line-height:1.15;margin-top:2px;">${escapeHtml(event.location || 'Bez místa')}</div><div style="font-size:11px;line-height:1.15;margin-top:2px;">${escapeHtml(timeLabel)}</div>${replacementLabel ? `<div style="font-size:10px;line-height:1.1;margin-top:3px;font-weight:700;">${escapeHtml(replacementLabel)}</div>` : ''}${rescheduleLabel ? `<div style="font-size:10px;line-height:1.1;margin-top:3px;font-weight:700;">${escapeHtml(rescheduleLabel)}</div>` : ''}`,
            toolTip: isForeign
                ? `${title}${time}`
                : `${title}${pairLine}${time}${place}${statusLine}${rescheduleRequest ? `\nPožádáno o změnu na ${formatDateCs(fromSqlDateTime(rescheduleRequest.starts_at))} v ${formatTimeCs(fromSqlDateTime(rescheduleRequest.starts_at))}` : ''}`
                + (replacementSourceStart ? `\nNáhrada za ${formatDateCs(replacementSourceStart)} v ${formatTimeCs(replacementSourceStart)}` : '')
                + (paymentLabel ? `\nStav úhrady: ${paymentLabel}` : '')
                + (nonCancelableOwnedEvent ? '\nPoznámka: Tento termín už nelze zrušit.' : '')
                + (event.is_caldav_synced ? '\nSynchronizováno do iCloud' : ''),
            start: toDateTimeSecondsValue(startDate),
            end: toDateTimeSecondsValue(endDate),
            backColor: color.backColor,
            barColor: color.barColor,
            fontColor: color.fontColor,
            cssClass: [
                statusMeta.className === 'pending' ? 'coach-calendar-pending' : '',
                nonCancelableOwnedEvent ? 'athlete-event-non-cancelable' : '',
                isForeign ? 'calendar-mobile-busy' : '',
            ].filter(Boolean).join(' '),
            moveDisabled: true,
            resizeDisabled: true,
            clickDisabled: isForeign,
            mine: canCancel,
            data: {
                mine: canCancel,
                is_foreign: isForeign,
            },
        };
    }

    function openEventDetailModal(event) {
        if (!event) return;

        const title = getEventTitle(event);
        const startDate = fromSqlDateTime(event.starts_at);
        const endDate = fromSqlDateTime(event.ends_at);
        const statusMeta = getEventStatusMeta(event);
        const rescheduleRequest = getRescheduleRequestForOrigin(event);
        const canCancel = Boolean(event.can_cancel ?? (event.is_mine || event.is_requested_by_me));
        selectedEventForDetail = event;
        eventDetailTitleEl.textContent = title;
        eventDetailWhenEl.textContent = `${formatDateCs(startDate)} ${formatTimeCs(startDate)} - ${formatTimeCs(endDate)}`;
        eventDetailLocationEl.textContent = event.location || '-';
        eventDetailStatusEl.textContent = statusMeta.label || 'Schváleno';

        const pairRowEl = document.getElementById('eventDetailPairRow');
        const pairValueEl = document.getElementById('eventDetailPair');
        if (pairRowEl && pairValueEl) {
            const pairPartnerLabel = getPairPartnerLabel(event);
            pairValueEl.textContent = pairPartnerLabel || '-';
            pairRowEl.classList.toggle('d-none', !pairPartnerLabel);
        }

        const rescheduleInfoEl = document.getElementById('eventDetailRescheduleInfo');
        if (rescheduleInfoEl && rescheduleRequest) {
            const targetDate = fromSqlDateTime(rescheduleRequest.starts_at);
            rescheduleInfoEl.textContent = `Požádáno o změnu termínu na ${formatDateCs(targetDate)} v ${formatTimeCs(targetDate)}.`;
            rescheduleInfoEl.classList.remove('d-none');
        } else if (rescheduleInfoEl) {
            rescheduleInfoEl.textContent = '';
            rescheduleInfoEl.classList.add('d-none');
        }

        if (eventDetailAddToIosBtn) {
            if (athleteAppleCaldavActive) {
                eventDetailAddToIosBtn.classList.add('ios-add-disabled');
                eventDetailAddToIosBtn.setAttribute('aria-disabled', 'true');
                eventDetailAddToIosBtn.setAttribute('title', 'Ruční přidání je vypnuté, protože máte aktivní Apple CalDAV synchronizaci.');
                eventDetailAddToIosBtn.href = '#';
            } else {
                eventDetailAddToIosBtn.classList.remove('ios-add-disabled');
                eventDetailAddToIosBtn.removeAttribute('aria-disabled');
                eventDetailAddToIosBtn.removeAttribute('title');
                eventDetailAddToIosBtn.href = `<?= BASE_URL ?>/api/athlete_calendar_event_ics.php?event_id=${encodeURIComponent(String(event.id || ''))}`;
            }
        }

        if (event.replacement_for_starts_at) {
            const originalStart = fromSqlDateTime(event.replacement_for_starts_at);
            const isPendingReplacement = (event.approval_status || 'approved') === 'pending';
            const wasPaidReplacement = String(event.replacement_payment_status || '') === 'paid';
            const prefix = isPendingReplacement ? 'Po schválení bude tento slot náhradou' : 'Tento trénink je náhradou';
            const paidText = wasPaidReplacement ? ' Původní termín byl uhrazen; náhrada nebude účtována znovu.' : '';
            eventDetailPaymentInfoEl.textContent = `${prefix} za zrušený termín ${formatDateCs(originalStart)} v ${formatTimeCs(originalStart)}.${paidText}`;
            eventDetailPaymentInfoEl.classList.toggle('alert-warning', isPendingReplacement);
            eventDetailPaymentInfoEl.classList.toggle('alert-success', !isPendingReplacement);
            eventDetailPaymentInfoEl.classList.remove('d-none');
        } else if (String(event.payment_status || '') === 'paid') {
            eventDetailPaymentInfoEl.classList.remove('alert-warning');
            eventDetailPaymentInfoEl.classList.add('alert-success');
            eventDetailPaymentInfoEl.textContent = 'Tato událost patří do již uhrazeného období.';
            eventDetailPaymentInfoEl.classList.remove('d-none');
        } else {
            eventDetailPaymentInfoEl.textContent = '';
            eventDetailPaymentInfoEl.classList.add('d-none');
        }

        const canEdit = Boolean(event.can_edit ?? false);
        const canRequestChange = Boolean(event.can_request_change ?? false);
        const isRescheduleRequest = (event.approval_status || 'approved') === 'pending'
            && /^reschedule:\d+$/.test(String(event.series_id || ''));
        const eventDetailCancelLabel = document.getElementById('eventDetailCancelLabel');
        if (eventDetailCancelLabel) {
            eventDetailCancelLabel.textContent = isRescheduleRequest ? 'Zrušit žádost' : 'Zrušit událost';
        }

        if (eventDetailPrimaryActionBtn && eventDetailPrimaryActionLabel) {
            if (canEdit || canRequestChange) {
                eventDetailPrimaryActionBtn.classList.remove('d-none');
                eventDetailPrimaryActionBtn.disabled = false;
                eventDetailPrimaryActionBtn.dataset.mode = canEdit ? 'edit' : 'request_change';
                eventDetailPrimaryActionLabel.textContent = canEdit ? 'Upravit požadavek' : 'Požádat o změnu';
            } else {
                eventDetailPrimaryActionBtn.classList.add('d-none');
                eventDetailPrimaryActionBtn.dataset.mode = '';
            }
        }

        if (canEdit && !isRescheduleRequest) {
            eventDetailCancelBtn.classList.add('d-none');
            eventDetailCancelInfoEl.className = 'alert alert-secondary mt-3 mb-0 py-2';
            eventDetailCancelInfoEl.textContent = 'Tento čekající požadavek můžete upravit bez zrušení.';
        } else if (isRescheduleRequest && canCancel) {
            eventDetailCancelBtn.classList.remove('d-none');
            eventDetailCancelBtn.disabled = false;
            eventDetailCancelInfoEl.className = 'alert alert-warning mt-3 mb-0 py-2';
            eventDetailCancelInfoEl.textContent = 'Tímto zrušíte pouze žádost o změnu. Původní schválený termín zůstane zachovaný.';
        } else if (canCancel) {
            eventDetailCancelBtn.classList.remove('d-none');
            eventDetailCancelBtn.disabled = false;
            eventDetailCancelInfoEl.className = 'alert alert-light border mt-3 mb-0 py-2';
            eventDetailCancelInfoEl.textContent = canRequestChange
                ? 'Při zrušení tréninku máte 14 kalendářních dní od termínu na výběr náhrady. Můžete také požádat o změnu času, místa či data.'
                : 'Při zrušení tréninku máte 14 kalendářních dní od termínu na výběr náhrady.';
        } else {
            eventDetailCancelBtn.classList.add('d-none');
            eventDetailCancelInfoEl.className = 'alert alert-secondary mt-3 mb-0 py-2';
            if (canRequestChange) {
                eventDetailCancelInfoEl.textContent = 'Můžete požádat o změnu času, místa nebo data bez zrušení tréninku.';
            } else {
                eventDetailCancelInfoEl.textContent = canCancelEventByTime(event)
                    ? 'Tento termín nelze zrušit, protože není přiřazený tobě.'
                    : 'Minulé nebo právě probíhající termíny nelze rušit.';
            }
        }

        eventDetailModal.show();
    }

    function toDayPilotLockEvent(lock) {
        const startDate = fromSqlDateTime(lock.starts_at);
        const endDate = fromSqlDateTime(lock.ends_at);
        const note = lock.note ? `\nPoznámka: ${lock.note}` : '';

        return {
            id: `lock-${lock.id}`,
            text: 'Uzamčeno',
            toolTip: `Uzamčeno\nČas: ${formatTimeCs(startDate)} - ${formatTimeCs(endDate)}${note}`,
            start: toDateTimeSecondsValue(startDate),
            end: toDateTimeSecondsValue(endDate),
            backColor: '#9ca3af',
            barColor: '#6b7280',
            fontColor: '#111827',
            cssClass: 'calendar-mobile-busy',
            moveDisabled: true,
            resizeDisabled: true,
            clickDisabled: true,
        };
    }

    function updateReserveLocationHint() {
        const selectedOption = reserveLocationInput.options[reserveLocationInput.selectedIndex] || null;

        if (!selectedOption || !reserveLocationInput.value) {
            reserveLocationHint.textContent = 'Vyberte existující místo z databáze.';
            return;
        }

        const address = selectedOption.dataset.address || '';
        const note = selectedOption.dataset.note || '';
        const parts = [];

        if (address) parts.push(address);
        if (note) parts.push(note);

        reserveLocationHint.textContent = parts.length ? parts.join(' • ') : 'Místo je načtené z katalogu training_venues.';
    }

    function clearReserveMakeupSuggestion() {
        reserveMakeupSuggestion.classList.add('d-none');
        reserveMakeupSuggestionText.textContent = '';
        reserveUseMakeupInput.checked = false;
    }

    function invalidateReserveMakeupSuggestionCache(monthKey = null) {
        if (!monthKey) {
            reserveMakeupSuggestionCache.clear();
            return;
        }
        reserveMakeupSuggestionCache.delete(monthKey);
    }

    function renderReserveMakeupSuggestion(payload, startDate) {
        if (!payload || !payload.success || !payload.has_required_replacement) {
            clearReserveMakeupSuggestion();
            return;
        }

        const lines = [];
        const count = Number(payload.required_replacement_count || 0);
        const deadlineRaw = payload.required_replacement_deadline_at || '';
        const deadlineText = deadlineRaw ? new Date(String(deadlineRaw).replace(' ', 'T')).toLocaleDateString('cs-CZ') : '';
        const originalStart = payload.required_replacement_original_starts_at
            ? fromSqlDateTime(payload.required_replacement_original_starts_at)
            : null;
        if (originalStart) {
            lines.push(`Tento slot nahradí původní trénink ${formatDateCs(originalStart)} v ${formatTimeCs(originalStart)}.`);
        }
        if (payload.required_replacement_payment_status === 'paid') {
            lines.push('Původní trénink byl uhrazen; náhrada nebude účtována znovu.');
        }
        lines.push(
            count > 1
                ? `Máte ${count} zrušené termíny, které je potřeba nahradit.`
                : 'Máte zrušený termín, který je potřeba nahradit.'
        );
        if (deadlineText) {
            lines.push(`Náhradní rezervaci vytvořte nejpozději do ${deadlineText}; potom nárok zaniká.`);
        }

        reserveMakeupSuggestionText.textContent = lines.join(' ');
        reserveMakeupSuggestion.classList.remove('d-none');
        reserveUseMakeupInput.checked = true;
    }

    async function refreshReserveMakeupSuggestion(startDate) {
        clearReserveMakeupSuggestion();
        if (!(startDate instanceof Date) || Number.isNaN(startDate.getTime())) {
            return;
        }

        const monthKey = toMonthKey(startDate);
        if (reserveMakeupSuggestionCache.has(monthKey)) {
            renderReserveMakeupSuggestion(reserveMakeupSuggestionCache.get(monthKey), startDate);
            return;
        }

        const payload = await fetch('<?= BASE_URL ?>/api/athlete_calendar_makeup_hint.php', {
            method: 'POST',
            credentials: 'same-origin',
            headers: { 'Content-Type': 'application/json' },
            body: JSON.stringify({
                csrf_token: csrfToken,
                starts_at: toDateTimeInputValue(startDate),
            }),
        }).then((response) => response.json());

        if (!payload.success) {
            return;
        }

        reserveMakeupSuggestionCache.set(monthKey, payload);
        renderReserveMakeupSuggestion(payload, startDate);
    }

    function openReserveModal(startDate, mode = 'create') {
        populateReserveHourOptions();
        setReserveStartControls(startDate);
        reserveLocationInput.value = '';
        reserveEventIdInput.value = '';
        reserveModeInput.value = mode;
        reserveRequestChangeForEventIdInput.value = '';
        setReserveDurationFromEvent(null);
        updateReserveDurationVisibility();
        if (reservePairAthleteInput) {
            reservePairAthleteInput.value = '';
        }
        updateReservePairVisibility();
        if (reserveModalTitleEl) {
            reserveModalTitleEl.innerHTML = '<i class="fas fa-calendar-plus me-2 text-warning"></i>Rezervovat termín';
        }
        if (reserveSubmitBtn) {
            reserveSubmitBtn.textContent = 'Rezervovat';
        }
        updateReserveLocationHint();
        clearReserveMakeupSuggestion();
        if (mode === 'create') {
            refreshReserveMakeupSuggestion(startDate);
        }
        reserveModal.show();
    }

    function openReserveModalFromEvent(event, mode = 'edit') {
        if (!event) {
            return;
        }

        const startDate = fromSqlDateTime(event.starts_at);
        openReserveModal(startDate, mode);

        reserveEventIdInput.value = mode === 'edit' ? String(event.id || '') : '';
        reserveModeInput.value = mode;
        reserveRequestChangeForEventIdInput.value = mode === 'request_change' ? String(event.id || '') : '';
        reserveLocationInput.value = event.location || '';
        updateReserveLocationHint();

        const titleType = getReserveTitleTypeFromEvent(event);
        const titleRadio = document.querySelector(`input[name="reserveTitleType"][value="${titleType}"]`);
        if (titleRadio) {
            titleRadio.checked = true;
        }
        setReserveDurationFromEvent(event);
        updateReserveDurationVisibility();
        updateReservePairVisibility();
        if (reservePairAthleteInput && mode === 'edit') {
            const pairValue = String(event.second_athlete_id || '');
            const pairOption = Array.from(reservePairAthleteInput.options).find((option) => option.value === pairValue);
            reservePairAthleteInput.value = pairOption ? pairValue : '';
        }

        clearReserveMakeupSuggestion();

        if (reserveModalTitleEl && reserveSubmitBtn) {
            if (mode === 'request_change') {
                reserveModalTitleEl.innerHTML = '<i class="fas fa-calendar-day me-2 text-warning"></i>Požádat o změnu termínu';
                reserveSubmitBtn.textContent = 'Odeslat požadavek';
            } else {
                reserveModalTitleEl.innerHTML = '<i class="fas fa-calendar-plus me-2 text-warning"></i>Upravit požadavek';
                reserveSubmitBtn.textContent = 'Uložit změny';
            }
        }
    }

    function closeEventDetailModal() {
        if (!eventDetailModalActive && !eventDetailModalEl.classList.contains('show')) {
            return Promise.resolve();
        }
        return new Promise((resolve, reject) => {
            const cleanup = () => {
                clearTimeout(timeout);
                eventDetailModalEl.removeEventListener('hidden.bs.modal', onHidden);
                eventDetailModalEl.removeEventListener('shown.bs.modal', onShown);
            };
            const onHidden = () => {
                cleanup();
                resolve();
            };
            const onShown = () => eventDetailModal.hide();
            const timeout = setTimeout(() => {
                cleanup();
                reject(new Error('Calendar detail modal did not close.'));
            }, 5000);
            eventDetailModalEl.addEventListener('hidden.bs.modal', onHidden);
            eventDetailModalEl.addEventListener('shown.bs.modal', onShown);
            eventDetailModal.hide();
        });
    }

    async function cancelMyEvent(eventId, onSuccess = null) {
        let payload;
        try {
            const response = await fetch('<?= BASE_URL ?>/api/athlete_calendar_delete_event.php', {
                method: 'POST',
                credentials: 'same-origin',
                headers: { 'Content-Type': 'application/json' },
                body: JSON.stringify({
                    csrf_token: csrfToken,
                    event_id: Number(eventId),
                }),
            });
            payload = await response.json();
        } catch (error) {
            console.error('Ověření zrušení termínu selhalo:', error);
            alert('Nepodařilo se ověřit zrušení. Obnovte stránku a zkontrolujte, zda termín ještě existuje.');
            return;
        }
        if (!payload.success) {
            alert(payload.error || 'Termín se nepodařilo zrušit.');
            return;
        }
        if (onSuccess) {
            try {
                await onSuccess();
            } catch (error) {
                console.error('Zavření detailu po zrušení selhalo:', error);
                alert('Termín byl zrušen, ale okno se nepodařilo zavřít. Zavřete jej prosím ručně.');
            }
        }
        if (payload.message) {
            alert(payload.message);
        }
        invalidateReserveMakeupSuggestionCache();
        try {
            await loadWeekData();
        } catch (error) {
            console.error('Obnovení kalendáře po zrušení selhalo:', error);
            alert('Termín byl zrušen, ale kalendář se nepodařilo obnovit. Obnovte prosím stránku.');
        }
    }

    function renderDayPilotCalendar() {
        if (!window.DayPilot || typeof window.DayPilot.Calendar !== 'function' || !daypilotCalendarEl) {
            return false;
        }

        if (!dayPilotCalendar) {
            dayPilotCalendar = new DayPilot.Calendar('daypilotCalendar', {
                locale: 'cs-cz',
                viewType: 'Week',
                weekStarts: 1,
                startDate: toDateKey(currentWeekStart),
                cellDuration: 60,
                cellHeight: calendarCellHeight,
                hourWidth: calendarCompactMedia.matches ? 38 : 45,
                eventArrangement: 'SideBySide',
                useEventBoxes: 'Never',
                showNonBusiness: false,
                businessWeekends: true,
                heightSpec: 'BusinessHoursNoScroll',
                businessBeginsHour: hourStart,
                businessEndsHour: hourEnd,
                headerHeight: 56,
                onBeforeHeaderRender: (args) => {
                    const headerDate = dayPilotDateToJs(args.header.start);
                    const dayKey = args.header.start.getDatePart().toString().slice(0, 10);
                    const holidayName = getCzechHolidayName(dayKey);
                    if (headerDate) {
                        const titleAttr = holidayName ? ` title="${escapeHtml(holidayName)}"` : '';
                        const holidayLine = holidayName && !calendarCompactMedia.matches ? '<span class="trainerapp-holiday-label">Svátek</span>' : '';
                        const label = calendarCompactMedia.matches
                            ? `${headerDate.getDate()}.<br>${['Ne', 'Po', 'Út', 'St', 'Čt', 'Pá', 'So'][headerDate.getDay()]}`
                            : `${czechDayNamesFull[headerDate.getDay()]}<br>${headerDate.getDate()}. ${headerDate.getMonth() + 1}. ${headerDate.getFullYear()}`;
                        args.header.html = `<span${titleAttr}>${label}${holidayLine}</span>`;
                    }
                    const today = new DayPilot.Date().getDatePart().toString();
                    if (args.header.start.getDatePart().toString() === today) {
                        args.header.cssClass = 'trainerapp-today-header';
                    } else if (holidayName) {
                        args.header.cssClass = 'trainerapp-holiday-header';
                    }
                },
                onBeforeCellRender: (args) => {
                    const now = DayPilot.Date.now();
                    const today = now.getDatePart().toString();
                    const isToday = args.cell.start.getDatePart().toString() === today;
                    const dayKey = args.cell.start.getDatePart().toString().slice(0, 10);
                    const classes = [];
                    if (isToday) {
                        args.cell.properties.backColor = '#fff1d6';
                        classes.push('trainerapp-today-cell');
                    } else if (getCzechHolidayName(dayKey)) {
                        args.cell.properties.backColor = '#fdecec';
                    }
                    const cellStart = dayPilotDateToJs(args.cell.start);
                    if (cellStart && cellStart.getHours() === new Date().getHours()) {
                        classes.push('trainerapp-current-time-cell');
                    }
                    if (classes.length) {
                        args.cell.properties.cssClass = classes.join(' ');
                    }
                },
                durationBarVisible: true,
                bubble: null,
                eventMoveHandling: 'Disabled',
                eventResizeHandling: 'Disabled',
                eventDeleteHandling: 'Disabled',
                timeRangeSelectedHandling: 'JavaScript',
                onTimeRangeSelected: (args) => {
                    const start = dayPilotDateToJs(args.start);
                    const end = dayPilotDateToJs(args.end);
                    dayPilotCalendar.clearSelection();

                    if (!start || !end) return;

                    // Najdeme první volnou čtvrthodinu v kliknutém rozsahu, aby šel využít i zbytek hodiny po kratší události.
                    let freeStart = null;
                    for (let cursor = new Date(start); cursor < end; cursor = new Date(cursor.getTime() + 15 * 60000)) {
                        const probeEnd = new Date(cursor.getTime() + 15 * 60000);
                        if (!isRangeLocked(cursor, probeEnd) && !isRangeOccupied(cursor, probeEnd)) {
                            freeStart = cursor;
                            break;
                        }
                    }

                    if (!freeStart) {
                        alert(isRangeLocked(start, end) ? 'Vybraný čas je uzamčený.' : 'Vybraný čas je obsazený.');
                        return;
                    }

                    openReserveModal(freeStart);
                },
                onEventClick: async (args) => {
                    const eventId = String(args.e.id());
                    const srcEvent = events.find((item) => String(item.id) === eventId) || null;
                    if (!srcEvent) return;
                    if (srcEvent.is_foreign) return;
                    openEventDetailModal(srcEvent);
                },
            });

            dayPilotCalendar.init();
        }

        dayPilotCalendar.update({
            startDate: toDateKey(currentWeekStart),
            hourWidth: calendarCompactMedia.matches ? 38 : 45,
            cellHeight: calendarCellHeight,
            events: [...locks.map(toDayPilotLockEvent), ...events.map(toDayPilotEvent)],
        });
        window.TrainerCalendarMobileWeek.fitTitles(daypilotCalendarEl);
        window.TrainerCalendarMobileWeek.renderList(document.getElementById('calendarMobileWeekList'), [
            ...events.map((event) => ({
                start: fromSqlDateTime(event.starts_at),
                end: fromSqlDateTime(event.ends_at),
                label: [getEventTitle(event), event.is_foreign ? '' : event.location].filter(Boolean).join(' · '),
                open: event.is_foreign ? null : () => openEventDetailModal(event),
            })),
            ...locks.map((lock) => ({
                start: fromSqlDateTime(lock.starts_at),
                end: fromSqlDateTime(lock.ends_at),
                label: 'Uzamčeno',
                open: null,
            })),
        ], formatDateCs, formatTimeCs);
        const now = new Date();
        currentTimeSlotKey = `${toDateKey(now)}-${now.getHours()}`;
        daypilotCalendarEl.style.setProperty('--trainer-current-time-offset', `${calendarCellHeight * now.getMinutes() / 60}px`);
        return true;
    }

    function ensureDayPilotLoaded() {
        if (window.DayPilot && typeof window.DayPilot.Calendar === 'function') {
            return Promise.resolve(true);
        }

        if (dayPilotLoadPromise) {
            return dayPilotLoadPromise;
        }

        dayPilotLoadPromise = new Promise((resolve) => {
            const fallbackScript = document.createElement('script');
            fallbackScript.src = 'https://cdn.jsdelivr.net/npm/@daypilot/daypilot-lite-javascript@5.6.0/daypilot-javascript.min.js';
            fallbackScript.async = true;
            fallbackScript.onload = () => {
                const loaded = Boolean(window.DayPilot && typeof window.DayPilot.Calendar === 'function');
                if (!loaded) dayPilotLoadPromise = null;
                resolve(loaded);
            };
            fallbackScript.onerror = () => {
                dayPilotLoadPromise = null;
                resolve(false);
            };
            document.head.appendChild(fallbackScript);
        });

        return dayPilotLoadPromise;
    }

    async function loadWeekData() {
        const requestId = ++weekDataRequestSeq;
        const params = new URLSearchParams({ week_start: toDateKey(currentWeekStart) });
        try {
            const response = await fetch(`<?= BASE_URL ?>/api/athlete_calendar_data.php?${params.toString()}`, {
                credentials: 'same-origin',
                cache: 'no-store',
            });
            const payload = await response.json();

            if (requestId !== weekDataRequestSeq) {
                return false;
            }
            if (!response.ok || !payload.success) {
                throw new Error(payload.error || 'Nepodařilo se načíst kalendář.');
            }

            const currentMonthValue = `${currentWeekStart.getFullYear()}-${String(currentWeekStart.getMonth() + 1).padStart(2, '0')}`;
            if (athleteWeekMonthJumpInput) {
                athleteWeekMonthJumpInput.value = currentMonthValue;
            }
            syncAthleteWeekRangeSelectWithCurrentWeek();

            events = payload.events || [];
            locks = payload.locks || [];

            if (!renderDayPilotCalendar()) {
                const loaded = await ensureDayPilotLoaded();
                if (requestId !== weekDataRequestSeq) {
                    return false;
                }
                if (!loaded) {
                    throw new Error('Knihovnu kalendáře se nepodařilo načíst. Zkontrolujte připojení nebo blokování CDN.');
                }
                if (!renderDayPilotCalendar()) {
                    throw new Error('Knihovnu kalendáře se nepodařilo inicializovat ani po opakovaném načtení.');
                }
            }

            if (!dayPilotCalendar) {
                throw new Error('Nepodařilo se inicializovat zobrazení kalendáře.');
            }
            weekRangeLabel.textContent = getWeekRangeLabel();
            document.getElementById('athleteCalendarRefreshStatus').classList.add('d-none');

            if (pendingFocusEventId > 0) {
                const focusEvent = events.find((event) => Number(event.id || 0) === pendingFocusEventId);
                if (focusEvent && !focusEvent.is_foreign) {
                    openEventDetailModal(focusEvent);
                }
                pendingFocusEventId = 0;
            }

            await loadAthleteMonthList();
            await loadAthleteTrainingTiles();
            return requestId === weekDataRequestSeq;
        } catch (error) {
            if (requestId !== weekDataRequestSeq) return false;
            throw error;
        }
    }

    function shiftMonthValue(monthValue, offset) {
        const parsed = new Date(`${monthValue}-01T00:00:00`);
        if (Number.isNaN(parsed.getTime())) {
            return monthValue;
        }
        parsed.setMonth(parsed.getMonth() + offset);
        return `${parsed.getFullYear()}-${String(parsed.getMonth() + 1).padStart(2, '0')}`;
    }

    function bindImmediateMonthPicker(input, onSelect) {
        if (!input) {
            return;
        }

        let lastHandledValue = input.value || '';
        const handleSelection = () => {
            const nextValue = input.value || '';
            if (!nextValue || nextValue === lastHandledValue) {
                return;
            }
            lastHandledValue = nextValue;
            onSelect(nextValue);
        };

        input.addEventListener('input', handleSelection);
        input.addEventListener('change', handleSelection);
    }

    function buildAthleteWeekRangeOptionsForMonth(monthValue) {
        if (!athleteWeekRangeJumpSelect) {
            return;
        }

        const parsed = new Date(`${monthValue}-01T00:00:00`);
        if (Number.isNaN(parsed.getTime())) {
            athleteWeekRangeJumpSelect.innerHTML = '<option value="">Týden</option>';
            return;
        }

        const year = parsed.getFullYear();
        const monthIndex = parsed.getMonth();
        const monthStart = new Date(year, monthIndex, 1);
        const monthEnd = new Date(year, monthIndex + 1, 0);
        const selectedValueBefore = athleteWeekRangeJumpSelect.value;

        athleteWeekRangeJumpSelect.innerHTML = '';
        let weekCursor = getMonday(monthStart);
        while (weekCursor <= monthEnd) {
            const weekStart = new Date(weekCursor);
            const weekEnd = addDays(weekStart, 6);
            const rangeStart = weekStart < monthStart ? monthStart : weekStart;
            const rangeEnd = weekEnd > monthEnd ? monthEnd : weekEnd;
            const option = document.createElement('option');
            option.value = toDateKey(weekStart);
            option.textContent = `${rangeStart.getDate()}-${rangeEnd.getDate()}`;
            athleteWeekRangeJumpSelect.appendChild(option);

            weekCursor = addDays(weekCursor, 7);
        }

        if (selectedValueBefore && athleteWeekRangeJumpSelect.querySelector(`option[value="${selectedValueBefore}"]`)) {
            athleteWeekRangeJumpSelect.value = selectedValueBefore;
        }
    }

    function syncAthleteWeekRangeSelectWithCurrentWeek() {
        if (!athleteWeekRangeJumpSelect) {
            return;
        }

        const currentMonthValue = `${currentWeekStart.getFullYear()}-${String(currentWeekStart.getMonth() + 1).padStart(2, '0')}`;
        if (!athleteWeekMonthJumpInput || athleteWeekMonthJumpInput.value !== currentMonthValue || athleteWeekRangeJumpSelect.options.length === 0) {
            buildAthleteWeekRangeOptionsForMonth(currentMonthValue);
            if (athleteWeekMonthJumpInput) {
                athleteWeekMonthJumpInput.value = currentMonthValue;
            }
        }

        const currentWeekKey = toDateKey(currentWeekStart);
        if (athleteWeekRangeJumpSelect.querySelector(`option[value="${currentWeekKey}"]`)) {
            athleteWeekRangeJumpSelect.value = currentWeekKey;
        }
    }

    function jumpToAthleteMonthWeek(monthValue) {
        const parsed = new Date(`${monthValue}-01T00:00:00`);
        if (Number.isNaN(parsed.getTime())) {
            return;
        }

        currentWeekStart = getMonday(parsed);
        if (athleteWeekMonthJumpInput) {
            athleteWeekMonthJumpInput.value = monthValue;
        }
        buildAthleteWeekRangeOptionsForMonth(monthValue);
        requestWeekRefresh();
    }

    function jumpToAthleteWeekRangeInMonth(monthValue, weekStartKey) {
        const parsed = new Date(`${monthValue}-01T00:00:00`);
        if (Number.isNaN(parsed.getTime())) {
            return;
        }

        const anchor = new Date(`${weekStartKey}T00:00:00`);
        if (Number.isNaN(anchor.getTime())) {
            return;
        }

        currentWeekStart = getMonday(anchor);
        if (athleteWeekMonthJumpInput) {
            athleteWeekMonthJumpInput.value = monthValue;
        }
        buildAthleteWeekRangeOptionsForMonth(monthValue);
        if (athleteWeekRangeJumpSelect) {
            athleteWeekRangeJumpSelect.value = toDateKey(currentWeekStart);
        }
        requestWeekRefresh();
    }

    function getStatusBadge(statusClass, statusLabel) {
        const classMap = {
            success: 'bg-success',
            warning: 'bg-warning text-dark',
            danger: 'bg-danger',
            info: 'bg-info text-dark',
            secondary: 'bg-secondary',
        };
        const css = classMap[statusClass] || 'bg-secondary';
        return `<span class="badge ${css}">${escapeHtml(statusLabel)}</span>`;
    }

    function renderAthleteMonthList(items) {
        athleteMonthListBody.innerHTML = '';
        if (!Array.isArray(items) || items.length === 0) {
            athleteMonthListBody.innerHTML = '<tr><td colspan="5" class="text-muted">V tomto měsíci nemáte žádné události.</td></tr>';
            athleteMonthListEmpty.classList.remove('d-none');
            return;
        }

        athleteMonthListEmpty.classList.add('d-none');
        items.forEach((item) => {
            const tr = document.createElement('tr');
            const monthSyncBadge = item.is_caldav_synced
                ? '<span class="icloud-sync-mark" style="background:#e0e7ff;border-color:#c7d2fe;color:#1e3a8a;" title="Synchronizováno do iCloud">☁</span>'
                : '';
            tr.innerHTML = `
                <td>${monthSyncBadge}${escapeHtml(item.type_label || '-')}</td>
                <td>${escapeHtml(item.date_label || '-')}</td>
                <td>${escapeHtml(item.time_label || '-')}</td>
                <td>${escapeHtml(item.location_label || '-')}</td>
                <td>${getStatusBadge(item.status_class || 'secondary', item.status_label || 'Bez stavu')}</td>
            `;
            athleteMonthListBody.appendChild(tr);
        });
    }

    function renderAthleteTrainingTiles(items) {
        athleteTrainingTiles.innerHTML = '';
        if (!Array.isArray(items) || items.length === 0) {
            athleteTrainingTiles.innerHTML = '<div class="col-12 text-muted">Nemáte žádné nadcházející schválené tréninky.</div>';
            return;
        }
        items.forEach((item) => {
            const col = document.createElement('div');
            col.className = 'col-12 col-lg-6';
            const isPendingChange = item.status === 'change_pending';
            const isCancelled = item.status === 'cancelled';
            const isCompleted = item.status === 'approved' && new Date(item.starts_at.replace(' ', 'T')) < new Date();
            const requestedChangeHtml = item.requested_change
                ? `<div class="alert alert-warning border mt-2 mb-0 py-2 small"><i class="fas fa-calendar-day me-1"></i>Požádáno o změnu na <strong>${escapeHtml(item.requested_change.date_label)} ${escapeHtml(item.requested_change.time_label)}</strong></div>`
                : '';
            const actionHtml = `${item.can_request_change ? '<button type="button" class="btn btn-sm btn-outline-warning js-athlete-training-change"><i class="fas fa-calendar-day me-1"></i>Požádat o změnu</button>' : ''}${item.can_cancel ? `<button type="button" class="btn btn-sm btn-outline-danger js-athlete-training-cancel"><i class="fas fa-ban me-1"></i>${isPendingChange ? 'Zrušit žádost' : 'Zrušit'}</button>` : ''}`;
            const sourceHtml = isPendingChange && item.source
                ? `<div class="small mt-2 p-2 bg-light rounded"><span class="badge text-bg-secondary me-1">Původní termín</span>${escapeHtml(item.source.date_label)} ${escapeHtml(item.source.time_label)}${item.source.location ? ` · ${escapeHtml(item.source.location)}` : ''}</div>`
                : '';
            col.innerHTML = `<article class="card h-100 border-2 ${isCancelled || isCompleted ? 'border-secondary' : (isPendingChange ? 'border-warning' : 'border-success')} shadow-sm"><div class="card-body"><div class="d-flex justify-content-between gap-2"><div><div class="fw-bold">${escapeHtml(item.date_label)} · ${escapeHtml(item.time_label)}</div><div class="mt-1">${escapeHtml(item.title)}</div></div><span class="badge ${isCancelled || isCompleted ? 'text-bg-secondary' : (isPendingChange ? 'text-bg-warning' : 'text-bg-success')}">${isCancelled ? 'Zrušeno' : (isPendingChange ? 'Čeká na potvrzení změny' : (isCompleted ? 'Proběhlo' : 'Naplánováno'))}</span></div><div class="small text-muted mt-2">${item.location ? `<i class="fas fa-location-dot me-1"></i>${escapeHtml(item.location)}` : 'Místo není uvedeno'}</div>${requestedChangeHtml}${sourceHtml}${isCancelled ? '' : (actionHtml ? `<div class="d-flex gap-2 flex-wrap mt-3" data-event-id="${Number(item.id || 0)}">${actionHtml}</div>` : '')}</div></article>`;
            const actionWrap = col.querySelector('[data-event-id]');
            if (actionWrap) {
                actionWrap.dataset.event = JSON.stringify(item);
            }
            athleteTrainingTiles.appendChild(col);
        });
    }

    async function loadAthleteTrainingTiles() {
        const query = new URLSearchParams({
            month: `${athleteTrainingYearFilter ? athleteTrainingYearFilter.value : new Date().getFullYear()}-${athleteTrainingMonth}`,
            status: athleteShowingCancelled ? 'cancelled' : (athleteTrainingStatusFilter ? athleteTrainingStatusFilter.value : 'approved'),
        });
        try {
            const response = await fetch(`<?= BASE_URL ?>/api/athlete_calendar_training_list.php?${query.toString()}`, { credentials: 'same-origin', cache: 'no-store' });
            const payload = await response.json();
            if (!response.ok || !payload.success) {
                throw new Error(payload.error || 'Načtení tréninků selhalo.');
            }
            renderAthleteTrainingTiles(payload.items || []);
        } catch (error) {
            console.error('Načtení seznamu tréninků selhalo:', error);
            athleteTrainingTiles.innerHTML = '<div class="col-12 text-danger">Načtení tréninků selhalo. Obnovte prosím stránku.</div>';
        }
    }

    athleteTrainingTiles.addEventListener('click', async (event) => {
        const changeButton = event.target.closest('.js-athlete-training-change');
        const cancelButton = event.target.closest('.js-athlete-training-cancel');
        const actionWrap = event.target.closest('[data-event-id]');
        if (!actionWrap || (!changeButton && !cancelButton)) return;

        const training = JSON.parse(actionWrap.dataset.event || '{}');
        if (changeButton) {
            openReserveModalFromEvent(training, 'request_change');
            return;
        }

        if (cancelButton && confirm('Opravdu chcete tento trénink zrušit?')) {
            await cancelMyEvent(Number(training.id || 0));
            await loadAthleteTrainingTiles();
        }
    });
    if (athleteTrainingYearFilter) athleteTrainingYearFilter.addEventListener('change', loadAthleteTrainingTiles);
    if (athleteTrainingStatusFilter) athleteTrainingStatusFilter.addEventListener('change', () => {
        athleteShowingCancelled = false;
        if (athleteShowCancelledBtn) athleteShowCancelledBtn.innerHTML = '<i class="fas fa-ban me-1"></i>Ukázat zrušené';
        loadAthleteTrainingTiles();
    });
    if (athleteShowCancelledBtn) athleteShowCancelledBtn.addEventListener('click', () => {
        athleteShowingCancelled = !athleteShowingCancelled;
        athleteShowCancelledBtn.innerHTML = athleteShowingCancelled ? '<i class="fas fa-eye-slash me-1"></i>Skrýt zrušené' : '<i class="fas fa-ban me-1"></i>Ukázat zrušené';
        loadAthleteTrainingTiles();
    });
    if (athleteTrainingMonthFilter) athleteTrainingMonthFilter.addEventListener('click', (event) => {
        const button = event.target.closest('[data-month]');
        if (!button) return;
        athleteTrainingMonth = button.dataset.month;
        if (athleteTrainingMonthSelect) athleteTrainingMonthSelect.value = athleteTrainingMonth;
        athleteTrainingMonthFilter.querySelectorAll('[data-month]').forEach((item) => item.classList.toggle('active', item === button));
        loadAthleteTrainingTiles();
    });
    if (athleteTrainingMonthSelect) athleteTrainingMonthSelect.addEventListener('change', () => {
        athleteTrainingMonth = athleteTrainingMonthSelect.value;
        if (athleteTrainingMonthFilter) {
            athleteTrainingMonthFilter.querySelectorAll('[data-month]').forEach((item) => item.classList.toggle('active', item.dataset.month === athleteTrainingMonth));
        }
        loadAthleteTrainingTiles();
    });
    if (athleteTrainingMonthFilter) {
        const currentMonthButton = athleteTrainingMonthFilter.querySelector(`[data-month="${athleteTrainingMonth}"]`);
        if (currentMonthButton) currentMonthButton.classList.add('active');
    }
    if (athleteTrainingMonthSelect) athleteTrainingMonthSelect.value = athleteTrainingMonth;

    async function loadAthleteMonthList() {
        if (!athleteMonthInput || !athleteMonthInput.value) {
            return;
        }

        const params = new URLSearchParams({ month: athleteMonthInput.value });
        try {
            const response = await fetch(`<?= BASE_URL ?>/api/athlete_calendar_month_list.php?${params.toString()}`, {
                credentials: 'same-origin',
                cache: 'no-store',
            });
            const payload = await response.json();
            if (!response.ok || !payload.success) {
                throw new Error(payload.error || 'Načtení měsíčního seznamu selhalo.');
            }
            renderAthleteMonthList(payload.items || []);
        } catch (error) {
            console.error('Načtení měsíčního seznamu selhalo:', error);
            athleteMonthListBody.innerHTML = '<tr><td colspan="5" class="text-danger">Načtení měsíčního seznamu selhalo. Obnovte prosím stránku.</td></tr>';
            athleteMonthListEmpty.classList.add('d-none');
        }
    }

    reserveLocationInput.addEventListener('change', () => {
        updateReserveLocationHint();
    });

    document.querySelectorAll('input[name="reserveTitleType"]').forEach((input) => {
        input.addEventListener('change', () => {
            updateReserveDurationVisibility();
            updateReservePairVisibility();
        });
    });

    [reserveDateInput, reserveHourInput, reserveMinuteInput].forEach((input) => {
        input.addEventListener('change', () => {
            const startDate = syncReserveStartFromControls();
            if (startDate instanceof Date && !Number.isNaN(startDate.getTime())) {
                refreshReserveMakeupSuggestion(startDate);
            }
        });
    });

    eventDetailCancelBtn.addEventListener('click', async () => {
        if (!selectedEventForDetail) {
            return;
        }

        const ok = confirm('Opravdu chcete zrušit tuto událost? Pokud je součástí vystavené výzvy k platbě, bude potřeba vybrat náhradu do 14 kalendářních dní.');
        if (!ok) {
            return;
        }

        const eventId = Number(selectedEventForDetail.id || 0);
        if (!eventId) {
            return;
        }

        const finishCancel = beginBusyButton(eventDetailCancelBtn, 'Rusim...');
        if (!finishCancel) {
            return;
        }

        try {
            await cancelMyEvent(eventId, closeEventDetailModal);
        } finally {
            finishCancel();
        }
    });

    if (eventDetailPrimaryActionBtn) {
        eventDetailPrimaryActionBtn.addEventListener('click', () => {
            if (!selectedEventForDetail) {
                return;
            }

            const mode = eventDetailPrimaryActionBtn.dataset.mode || 'edit';
            openReserveModalFromEvent(selectedEventForDetail, mode);
            eventDetailModal.hide();
        });
    }

    reserveForm.addEventListener('submit', async (event) => {
        event.preventDefault();

        const submitter = event.submitter || reserveSubmitBtn;
        const finishSubmit = beginAsyncFormSubmit(reserveForm, submitter, 'Rezervuji...');
        if (!finishSubmit) {
            return;
        }

        try {

        const mode = reserveModeInput.value || 'create';
        const payload = {
            csrf_token: csrfToken,
            mode,
            starts_at: reserveStartInput.value,
            title_type: document.querySelector('input[name="reserveTitleType"]:checked')?.value || 'training',
            duration_minutes: getSelectedReserveDuration(),
            pair_athlete_id: getSelectedReservePairAthleteId(),
            location: reserveLocationInput.value.trim(),
            is_makeup_session: reserveUseMakeupInput.checked ? 1 : 0,
        };

        if (mode === 'edit' && reserveEventIdInput.value) {
            payload.event_id = Number(reserveEventIdInput.value);
        }

        if (mode === 'request_change' && reserveRequestChangeForEventIdInput.value) {
            payload.request_change_for_event_id = Number(reserveRequestChangeForEventIdInput.value);
        }

        const response = await fetch('<?= BASE_URL ?>/api/athlete_calendar_save_event.php', {
            method: 'POST',
            credentials: 'same-origin',
            headers: { 'Content-Type': 'application/json' },
            body: JSON.stringify(payload),
        });

        const result = await response.json();
        if (!result.success) {
            alert(result.error || 'Nepodařilo se uložit požadavek.');
            return;
        }

        if (result.athlete_apple_sync_ok === false) {
            alert('Událost byla uložena, ale okamžitý Apple sync sportovce selhal. Otevřete prosím záložku Apple Kalendář a zkontrolujte poslední chybu synchronizace.');
        }

        invalidateReserveMakeupSuggestionCache();
        reserveModal.hide();
        const refreshRequest = loadWeekData();
        const refreshRequestId = weekDataRequestSeq;
        try {
            await refreshRequest;
        } catch (error) {
            if (refreshRequestId === weekDataRequestSeq) reportWeekRefreshError(error);
        }
        } finally {
            finishSubmit();
        }
    });

    document.getElementById('prevWeekBtn').addEventListener('click', () => {
        currentWeekStart = addDays(currentWeekStart, -7);
        requestWeekRefresh();
    });

    document.getElementById('nextWeekBtn').addEventListener('click', () => {
        currentWeekStart = addDays(currentWeekStart, 7);
        requestWeekRefresh();
    });

    document.getElementById('todayWeekBtn').addEventListener('click', () => {
        currentWeekStart = getMonday(new Date());
        requestWeekRefresh();
    });

    bindImmediateMonthPicker(athleteWeekMonthJumpInput, (monthValue) => {
        jumpToAthleteMonthWeek(monthValue);
    });

    if (athleteWeekRangeJumpSelect) {
        athleteWeekRangeJumpSelect.addEventListener('change', () => {
            if (!athleteWeekRangeJumpSelect.value) {
                return;
            }
            const monthValue = (athleteWeekMonthJumpInput && athleteWeekMonthJumpInput.value)
                ? athleteWeekMonthJumpInput.value
                : `${currentWeekStart.getFullYear()}-${String(currentWeekStart.getMonth() + 1).padStart(2, '0')}`;
            jumpToAthleteWeekRangeInMonth(monthValue, athleteWeekRangeJumpSelect.value);
        });
    }

    athleteMonthInput.value = `${currentWeekStart.getFullYear()}-${String(currentWeekStart.getMonth() + 1).padStart(2, '0')}`;
    if (athleteWeekMonthJumpInput) {
        athleteWeekMonthJumpInput.value = athleteMonthInput.value;
    }
    if (athleteWeekRangeJumpSelect) {
        buildAthleteWeekRangeOptionsForMonth(athleteMonthInput.value);
        syncAthleteWeekRangeSelectWithCurrentWeek();
    }
    bindImmediateMonthPicker(athleteMonthInput, () => {
        loadAthleteMonthList();
    });

    const printRangeMode = document.getElementById('athletePrintRangeMode');
    const printCustomDates = document.getElementById('athletePrintCustomDates');
    const printStartDate = document.getElementById('athletePrintStartDate');
    const printEndDate = document.getElementById('athletePrintEndDate');
    const printEventsBtn = document.getElementById('athletePrintEventsBtn');
    const printSheet = document.getElementById('athleteCalendarPrintSheet');

    printRangeMode.addEventListener('change', () => {
        const useCustomRange = printRangeMode.value === 'custom';
        printCustomDates.classList.toggle('d-none', !useCustomRange);
        printCustomDates.classList.toggle('d-flex', useCustomRange);
        if (useCustomRange) {
            const today = toDateKey(new Date());
            printStartDate.value = printStartDate.value || today;
            printEndDate.value = printEndDate.value || today;
        }
    });

    printEventsBtn.addEventListener('click', async () => {
        const today = new Date();
        let rangeStart;
        let rangeEnd;
        if (printRangeMode.value === 'week') {
            rangeStart = getMonday(today);
            rangeEnd = addDays(rangeStart, 6);
        } else if (printRangeMode.value === 'month') {
            rangeStart = new Date(today.getFullYear(), today.getMonth(), 1);
            rangeEnd = new Date(today.getFullYear(), today.getMonth() + 1, 0);
        } else {
            rangeStart = new Date(`${printStartDate.value}T00:00:00`);
            rangeEnd = new Date(`${printEndDate.value}T00:00:00`);
            if (!printStartDate.value || !printEndDate.value || Number.isNaN(rangeStart.getTime()) || Number.isNaN(rangeEnd.getTime()) || rangeEnd < rangeStart) {
                alert('Zadejte platné datum začátku a konce rozsahu.');
                return;
            }
        }

        printEventsBtn.disabled = true;
        try {
            const params = new URLSearchParams({
                start_date: toDateKey(rangeStart),
                end_date: toDateKey(rangeEnd),
            });
            const response = await fetch(`<?= BASE_URL ?>/api/athlete_calendar_data.php?${params.toString()}`, { credentials: 'same-origin' });
            const payload = await response.json();
            if (!response.ok || !payload.success) {
                throw new Error(payload.error || 'Události se nepodařilo načíst.');
            }

            printSheet.replaceChildren();
            const title = document.createElement('h1');
            title.textContent = `Moje události: ${formatDateCs(rangeStart)} – ${formatDateCs(rangeEnd)}`;
            printSheet.appendChild(title);

            const table = document.createElement('table');
            const head = document.createElement('thead');
            const headRow = document.createElement('tr');
            ['Datum', 'Čas', 'Událost', 'Místo', 'Stav'].forEach((label) => {
                const cell = document.createElement('th');
                cell.textContent = label;
                headRow.appendChild(cell);
            });
            head.appendChild(headRow);
            table.appendChild(head);

            const body = document.createElement('tbody');
            (payload.events || []).forEach((event) => {
                const start = fromSqlDateTime(event.starts_at);
                const end = fromSqlDateTime(event.ends_at);
                const row = document.createElement('tr');
                const status = event.is_foreign
                    ? 'Obsazeno'
                    : event.approval_status === 'pending'
                        ? 'Ke schválení'
                        : event.coach_modified_at
                            ? 'Upraveno trenérem'
                            : '';
                [
                    formatDateCs(start),
                    `${start.toLocaleTimeString('cs-CZ', { hour: '2-digit', minute: '2-digit' })}–${end.toLocaleTimeString('cs-CZ', { hour: '2-digit', minute: '2-digit' })}`,
                    getEventTitle(event),
                    event.location || '',
                    status,
                ].forEach((value) => {
                    const cell = document.createElement('td');
                    cell.textContent = value;
                    row.appendChild(cell);
                });
                body.appendChild(row);
            });
            table.appendChild(body);
            printSheet.appendChild(table);
            if (!payload.events || payload.events.length === 0) {
                const emptyMessage = document.createElement('p');
                emptyMessage.textContent = 'V tomto období nemáte žádné události.';
                printSheet.appendChild(emptyMessage);
            }

            printSheet.setAttribute('aria-hidden', 'false');
            document.body.classList.add('calendar-printing');
            window.print();
        } catch (error) {
            alert(error.message || 'Tisk událostí se nepodařil.');
        } finally {
            printEventsBtn.disabled = false;
        }
    });

    window.addEventListener('afterprint', () => {
        document.body.classList.remove('calendar-printing');
        printSheet.setAttribute('aria-hidden', 'true');
    });

    function refreshCurrentTimeLine() {
        if (!dayPilotCalendar) {
            return;
        }
        const now = new Date();
        daypilotCalendarEl.style.setProperty('--trainer-current-time-offset', `${calendarCellHeight * now.getMinutes() / 60}px`);
        const slotKey = `${toDateKey(now)}-${now.getHours()}`;
        if (slotKey !== currentTimeSlotKey) {
            currentTimeSlotKey = slotKey;
            dayPilotCalendar.update({
                startDate: toDateKey(currentWeekStart),
                events: [...locks.map(toDayPilotLockEvent), ...events.map(toDayPilotEvent)],
            });
            window.TrainerCalendarMobileWeek.fitTitles(daypilotCalendarEl);
        }
    }

    window.setInterval(refreshCurrentTimeLine, 30000);

    function setupCalendarUrlCopy(buttonId, inputId, statusId) {
        const copyButton = document.getElementById(buttonId);
        const copyInput = document.getElementById(inputId);
        const copyStatus = document.getElementById(statusId);
        if (!copyButton || !copyInput) {
            return;
        }

        copyButton.addEventListener('click', async () => {
            copyInput.focus();
            copyInput.select();

            try {
                if (navigator.clipboard && window.isSecureContext) {
                    await navigator.clipboard.writeText(copyInput.value);
                } else {
                    document.execCommand('copy');
                }

                if (copyStatus) {
                    copyStatus.textContent = 'Odkaz zkopírován.';
                }
            } catch (error) {
                if (copyStatus) {
                    copyStatus.textContent = 'Kopírování se nepodařilo, zkopírujte odkaz ručně.';
                }
            }
        });
    }

    setupCalendarUrlCopy('copyAthleteGoogleCalendarUrlBtn', 'athleteGoogleCalendarUrlField', 'copyAthleteGoogleCalendarUrlStatus');

    function reportWeekRefreshError(error) {
        console.error('Obnovení kalendáře sportovce selhalo:', error);
        const detail = error && typeof error.message === 'string' ? error.message : '';
        document.getElementById('athleteCalendarRefreshError').textContent = detail ? `Podrobnosti: ${detail.slice(0, 200)}` : '';
        document.getElementById('athleteCalendarRefreshStatus').classList.remove('d-none');
    }

    function requestWeekRefresh(retryOnce = false) {
        const request = loadWeekData();
        const requestId = weekDataRequestSeq;
        request.catch((error) => {
            if (requestId !== weekDataRequestSeq) return;
            reportWeekRefreshError(error);
            if (retryOnce) {
                window.setTimeout(() => {
                    if (requestId === weekDataRequestSeq && document.visibilityState === 'visible') {
                        requestWeekRefresh();
                    }
                }, 1200);
            }
        });
    }

    function refreshVisibleCalendar() {
        if (document.visibilityState !== 'visible') return;
        requestWeekRefresh(true);
    }
    document.getElementById('athleteCalendarRefreshRetry').addEventListener('click', () => requestWeekRefresh());
    document.addEventListener('visibilitychange', refreshVisibleCalendar);
    if ('serviceWorker' in navigator) {
        navigator.serviceWorker.addEventListener('message', (event) => {
            if (event.data && event.data.type === 'trainerapp-notification-click') refreshVisibleCalendar();
        });
    }

    populateReserveHourOptions();
    updateReserveLocationHint();
    requestWeekRefresh(true);
});
</script>

<?php renderAthleteFooter();
