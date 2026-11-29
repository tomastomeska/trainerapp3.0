<?php
require_once __DIR__ . '/includes/auth.php';
require_once __DIR__ . '/includes/functions.php';
require_once __DIR__ . '/includes/header.php';

requireLogin();

$coachId = (int)getCurrentCoachId();
$pdo = getDB();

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

function getCoachAppleCaldavBackfillStats(PDO $pdo, int $coachId): array
{
    $stats = [
        'missing_events' => 0,
        'queue_pending' => 0,
        'queue_failed' => 0,
        'queue_processing' => 0,
        'last_queue_error' => null,
        'available' => false,
    ];

    if ($coachId <= 0 || !appleCaldavSyncTablesAvailable()) {
        return $stats;
    }

    $stats['available'] = true;

    $missingStmt = $pdo->prepare(
        'SELECT COUNT(*)
         FROM coach_calendar_events e
         LEFT JOIN coach_apple_caldav_event_links l ON l.coach_id = e.coach_id AND l.event_id = e.id
         WHERE e.coach_id = ?
           AND l.event_id IS NULL'
    );
    $missingStmt->execute([$coachId]);
    $stats['missing_events'] = (int)$missingStmt->fetchColumn();

    $queueStmt = $pdo->prepare(
        'SELECT
            SUM(CASE WHEN status = "pending" THEN 1 ELSE 0 END) AS queue_pending,
            SUM(CASE WHEN status = "failed" THEN 1 ELSE 0 END) AS queue_failed,
            SUM(CASE WHEN status = "processing" THEN 1 ELSE 0 END) AS queue_processing
         FROM coach_apple_caldav_sync_jobs
         WHERE coach_id = ?'
    );
    $queueStmt->execute([$coachId]);
    $queue = $queueStmt->fetch(PDO::FETCH_ASSOC) ?: [];

    $stats['queue_pending'] = (int)($queue['queue_pending'] ?? 0);
    $stats['queue_failed'] = (int)($queue['queue_failed'] ?? 0);
    $stats['queue_processing'] = (int)($queue['queue_processing'] ?? 0);
    $lastErrorStmt = $pdo->prepare(
        'SELECT last_error
         FROM coach_apple_caldav_sync_jobs
         WHERE coach_id = ?
           AND status = "failed"
           AND last_error IS NOT NULL
           AND last_error <> ""
           AND updated_at > COALESCE(
               (SELECT apple_caldav_last_success_at FROM coaches WHERE id = ?),
               "1000-01-01 00:00:00"
           )
         ORDER BY updated_at DESC, id DESC
         LIMIT 1'
    );
    $lastErrorStmt->execute([$coachId, $coachId]);
    $stats['last_queue_error'] = $lastErrorStmt->fetchColumn() ?: null;

    return $stats;
}

$coachStmt = $pdo->prepare('SELECT id, name, apple_calendar_sync_enabled, apple_calendar_token, apple_caldav_sync_enabled, apple_caldav_calendar_url, apple_caldav_username, apple_caldav_app_password, apple_caldav_last_error, apple_caldav_last_success_at, google_calendar_sync_enabled, google_calendar_id, google_oauth_refresh_token FROM coaches WHERE id = ? LIMIT 1');
$coachStmt->execute([$coachId]);
$coach = $coachStmt->fetch();

if (!$coach) {
    session_destroy();
    redirect(BASE_URL . '/login.php');
}

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $action = (string)($_POST['action'] ?? '');
    if (!empty($_POST['run_apple_caldav_backfill'])) {
        $action = 'backfill_apple_caldav_history';
    }
    $actionTab = 'apple';

    if (!verifyCsrf($_POST['csrf_token'] ?? '')) {
        flash('danger', 'Neplatný bezpečnostní token.');
        redirect(BASE_URL . '/calendar.php?tab=' . $actionTab);
    }

    if ($action === 'update_apple_caldav_sync') {
        $syncEnabled = !empty($_POST['apple_caldav_sync_enabled']) ? 1 : 0;
        $previousSyncEnabled = !empty($coach['apple_caldav_sync_enabled']) ? 1 : 0;
        $calendarUrl = trim((string)($_POST['apple_caldav_calendar_url'] ?? ''));
        $username = trim((string)($_POST['apple_caldav_username'] ?? ''));
        $appPassword = trim((string)($_POST['apple_caldav_app_password'] ?? ''));
        $previousCalendarUrl = trim((string)($coach['apple_caldav_calendar_url'] ?? ''));
        $previousUsername = trim((string)($coach['apple_caldav_username'] ?? ''));
        $previousPassword = trim((string)($coach['apple_caldav_app_password'] ?? ''));

        if ($syncEnabled === 1) {
            $discoveryErrorDetail = '';
            if ($username === '' || $appPassword === '') {
                flash('danger', 'Apple CalDAV: vyplňte Apple ID a app-specific heslo.');
                redirect(BASE_URL . '/calendar.php?tab=apple');
            }

            if ($calendarUrl === '') {
                try {
                    $calendarCreated = false;
                    $calendarUrl = ensureAppleCaldavTrainerAppCalendarUrl($username, $appPassword, 'TrainerApp - Trener', $calendarCreated);
                } catch (Throwable $e) {
                    $discoveryErrorDetail = trim((string)$e->getMessage());
                    flash('danger', 'Apple CalDAV: nepodarilo se najit ani vytvorit kalendar "TrainerApp". Detail: ' . mb_substr(preg_replace('/\s+/', ' ', $discoveryErrorDetail), 0, 220, 'UTF-8') . '.');
                    redirect(BASE_URL . '/calendar.php?tab=apple');
                }
            } else {
                try {
                    $urlProbe = appleCaldavProbeCollectionWritable($calendarUrl, $username, $appPassword);
                    if (empty($urlProbe['ok'])) {
                        $calendarCreated = false;
                        $calendarUrl = ensureAppleCaldavTrainerAppCalendarUrl($username, $appPassword, 'TrainerApp - Trener', $calendarCreated);
                    }
                } catch (Throwable $e) {
                    flash('danger', 'Apple CalDAV: zadane URL kalendare se nepodarilo overit ani nahradit spravnym kalendarem. Detail: ' . mb_substr(preg_replace('/\s+/', ' ', trim((string)$e->getMessage())), 0, 220, 'UTF-8') . '.');
                    redirect(BASE_URL . '/calendar.php?tab=apple');
                }
            }

            if (!preg_match('#^https://#i', $calendarUrl)) {
                flash('danger', 'Apple CalDAV: URL kalendare musi zacinat https://');
                redirect(BASE_URL . '/calendar.php?tab=apple');
            }
        }

        $updateStmt = $pdo->prepare(
            'UPDATE coaches
             SET apple_caldav_sync_enabled = ?,
                 apple_caldav_calendar_url = ?,
                 apple_caldav_username = ?,
                 apple_caldav_app_password = ?,
                 apple_caldav_last_error = NULL
             WHERE id = ?'
        );
        $updateStmt->execute([
            $syncEnabled,
            $calendarUrl !== '' ? rtrim($calendarUrl, '/') . '/' : null,
            $username !== '' ? $username : null,
            $appPassword !== '' ? $appPassword : null,
            $coachId,
        ]);

        $normalizedPreviousUrl = $previousCalendarUrl !== '' ? rtrim($previousCalendarUrl, '/') . '/' : '';
        $normalizedCurrentUrl = $calendarUrl !== '' ? rtrim($calendarUrl, '/') . '/' : '';
        if ($normalizedPreviousUrl !== '' && $normalizedCurrentUrl !== '' && $normalizedPreviousUrl !== $normalizedCurrentUrl) {
            try {
                purgeCoachAppleCaldavRemoteEvents(
                    $coachId,
                    $previousUsername !== '' ? $previousUsername : $username,
                    $previousPassword !== '' ? $previousPassword : $appPassword
                );
            } catch (Throwable $e) {
                // Pri cleanup failu zachovame novou konfiguraci.
            }
        }

        if ($syncEnabled === 1 && $previousSyncEnabled === 0) {
            // Inicialni naplneni po prvnim pripojeni: dotahne vsechny chybejici udalosti bez lokalniho CalDAV linku.
            $seedStmt = $pdo->prepare(
                'SELECT e.id
                 FROM coach_calendar_events e
                 LEFT JOIN coach_apple_caldav_event_links l ON l.coach_id = e.coach_id AND l.event_id = e.id
                 WHERE e.coach_id = ?
                   AND l.event_id IS NULL
                 ORDER BY e.starts_at ASC
                 LIMIT 3000'
            );
            $seedStmt->execute([$coachId]);
            $seedIds = $seedStmt->fetchAll(PDO::FETCH_COLUMN) ?: [];

            foreach ($seedIds as $seedEventId) {
                enqueueCoachAppleCaldavSync($coachId, (int)$seedEventId, 'upsert');
            }
        }

        flash('success', 'Apple CalDAV synchronizace byla uložena.');
        redirect(BASE_URL . '/calendar.php?tab=apple');
    }

    if ($action === 'generate_apple_caldav_url') {
        $calendarUrl = '';
        $previousSyncEnabled = !empty($coach['apple_caldav_sync_enabled']) ? 1 : 0;
        $username = trim((string)($_POST['apple_caldav_username'] ?? ''));
        $appPassword = trim((string)($_POST['apple_caldav_app_password'] ?? ''));
        $previousCalendarUrl = trim((string)($coach['apple_caldav_calendar_url'] ?? ''));
        $previousUsername = trim((string)($coach['apple_caldav_username'] ?? ''));
        $previousPassword = trim((string)($coach['apple_caldav_app_password'] ?? ''));

        if ($username === '' || $appPassword === '') {
            flash('danger', 'Apple CalDAV: vyplňte Apple ID a app-specific heslo pro vygenerovani URL.');
            redirect(BASE_URL . '/calendar.php?tab=apple');
        }

        try {
            $calendarCreated = false;
            $calendarUrl = ensureAppleCaldavTrainerAppCalendarUrl($username, $appPassword, 'TrainerApp - Trener', $calendarCreated);
        } catch (Throwable $e) {
            flash('danger', 'Apple CalDAV: URL kalendare TrainerApp se nepodarilo automaticky vygenerovat. Detail: ' . mb_substr(preg_replace('/\s+/', ' ', trim((string)$e->getMessage())), 0, 900, 'UTF-8') . '.');
            redirect(BASE_URL . '/calendar.php?tab=apple');
        }

        $calendarUrl = rtrim($calendarUrl, '/') . '/';
        $updateStmt = $pdo->prepare(
            'UPDATE coaches
             SET apple_caldav_sync_enabled = 1,
                 apple_caldav_calendar_url = ?,
                 apple_caldav_username = ?,
                 apple_caldav_app_password = ?,
                 apple_caldav_last_error = NULL
             WHERE id = ?'
        );
        $updateStmt->execute([$calendarUrl, $username, $appPassword, $coachId]);

        $normalizedPreviousUrl = $previousCalendarUrl !== '' ? rtrim($previousCalendarUrl, '/') . '/' : '';
        if ($normalizedPreviousUrl !== '' && $normalizedPreviousUrl !== $calendarUrl) {
            try {
                purgeCoachAppleCaldavRemoteEvents(
                    $coachId,
                    $previousUsername !== '' ? $previousUsername : $username,
                    $previousPassword !== '' ? $previousPassword : $appPassword
                );
            } catch (Throwable $e) {
                // URL uz je prepnuta na TrainerApp; pripadny cleanup starych zaznamu dobehne pri dalsim cleanup kroku.
            }
        }

        if ($previousSyncEnabled === 0) {
            // Stejne chovani jako po prvnim zapnuti: dotahne vsechny chybejici udalosti bez lokalniho CalDAV linku.
            $seedStmt = $pdo->prepare(
                'SELECT e.id
                 FROM coach_calendar_events e
                 LEFT JOIN coach_apple_caldav_event_links l ON l.coach_id = e.coach_id AND l.event_id = e.id
                 WHERE e.coach_id = ?
                   AND l.event_id IS NULL
                 ORDER BY e.starts_at ASC
                 LIMIT 3000'
            );
            $seedStmt->execute([$coachId]);
            $seedIds = $seedStmt->fetchAll(PDO::FETCH_COLUMN) ?: [];

            foreach ($seedIds as $seedEventId) {
                enqueueCoachAppleCaldavSync($coachId, (int)$seedEventId, 'upsert');
            }
        }

        flash('success', 'Apple CalDAV URL pro kalendar TrainerApp byla nastavena a push synchronizace byla automaticky zapnuta: ' . $calendarUrl);
        redirect(BASE_URL . '/calendar.php?tab=apple');
    }

    if ($action === 'backfill_apple_caldav_history') {
        if (empty($coach['apple_caldav_sync_enabled'])) {
            flash('danger', 'Apple CalDAV push synchronizace neni zapnuta. Nejprve ji zapnete.');
            redirect(BASE_URL . '/calendar.php?tab=apple');
        }

        $username = trim((string)($coach['apple_caldav_username'] ?? ''));
        $appPassword = trim((string)($coach['apple_caldav_app_password'] ?? ''));
        if ($username === '' || $appPassword === '') {
            flash('danger', 'Chybi Apple ID nebo app-specific heslo.');
            redirect(BASE_URL . '/calendar.php?tab=apple');
        }

        $beforeStats = getCoachAppleCaldavBackfillStats($pdo, $coachId);

            $seedStmt = $pdo->prepare(
                'SELECT e.id
                 FROM coach_calendar_events e
                 LEFT JOIN coach_apple_caldav_event_links l ON l.coach_id = e.coach_id AND l.event_id = e.id
                 WHERE e.coach_id = ?
                   AND l.event_id IS NULL
                 ORDER BY e.starts_at ASC
                 LIMIT 5000'
            );
        $seedStmt->execute([$coachId]);
        $seedIds = $seedStmt->fetchAll(PDO::FETCH_COLUMN) ?: [];

        foreach ($seedIds as $seedEventId) {
            enqueueCoachAppleCaldavSync($coachId, (int)$seedEventId, 'upsert');
        }

        $afterStats = getCoachAppleCaldavBackfillStats($pdo, $coachId);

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
        redirect(BASE_URL . '/calendar.php?tab=apple');
    }

    if ($action === 'cleanup_apple_caldav_deleted') {
        $username = trim((string)($coach['apple_caldav_username'] ?? ''));
        $appPassword = trim((string)($coach['apple_caldav_app_password'] ?? ''));
        if ($username === '' || $appPassword === '') {
            flash('danger', 'Chybi Apple ID nebo app-specific heslo.');
            redirect(BASE_URL . '/calendar.php?tab=apple');
        }

        try {
            $cleanup = cleanupCoachAppleCaldavOrphanedRemoteEvents($coachId, $username, $appPassword);
            flash('success', 'Cleanup smazaných Apple událostí dokončen. Nalezeno osiřelých: ' . (int)($cleanup['matched'] ?? 0) . ', smazáno v iCloudu: ' . (int)($cleanup['deleted'] ?? 0) . ', chyby: ' . (int)($cleanup['failed'] ?? 0) . '.');
        } catch (Throwable $e) {
            flash('danger', 'Cleanup smazaných Apple událostí selhal: ' . mb_substr(preg_replace('/\s+/', ' ', trim((string)$e->getMessage())), 0, 260, 'UTF-8') . '.');
        }
        redirect(BASE_URL . '/calendar.php?tab=apple');
    }

    if ($action === 'disconnect_apple_caldav_sync') {
        $previousUsername = trim((string)($coach['apple_caldav_username'] ?? ''));
        $previousPassword = trim((string)($coach['apple_caldav_app_password'] ?? ''));
        try {
            purgeCoachAppleCaldavRemoteEvents($coachId, $previousUsername, $previousPassword);
        } catch (Throwable $e) {
            // I pri chybe cleanupu musi jit ucet odpojit.
        }

        $updateStmt = $pdo->prepare(
            'UPDATE coaches
             SET apple_caldav_sync_enabled = 0,
                 apple_caldav_calendar_url = NULL,
                 apple_caldav_username = NULL,
                 apple_caldav_app_password = NULL,
                 apple_caldav_last_error = NULL
             WHERE id = ?'
        );
        $updateStmt->execute([$coachId]);

        flash('success', 'Apple CalDAV ucet byl odpojen.');
        redirect(BASE_URL . '/calendar.php?tab=apple');
    }

    if ($action === 'update_google_calendar_sync') {
        flash('warning', 'Google Kalendář je dočasně ve vývoji. Záložka je momentálně deaktivovaná.');
        redirect(BASE_URL . '/calendar.php?tab=apple');
    }

    if ($action === 'regenerate_google_calendar_token') {
        flash('warning', 'Google Kalendář je dočasně ve vývoji. Záložka je momentálně deaktivovaná.');
        redirect(BASE_URL . '/calendar.php?tab=apple');
    }
}

$appleCaldavConnected = !empty($coach['apple_caldav_username']) && !empty($coach['apple_caldav_calendar_url']);
$coachAppleCaldavActive = !empty($coach['apple_caldav_sync_enabled']);
$appleBackfillStats = getCoachAppleCaldavBackfillStats($pdo, $coachId);

$googleCalendarConnected = !empty($coach['google_oauth_refresh_token']) && !empty($coach['google_calendar_id']);
$googleCalendarUrl = null;

$activeTab = (string)($_GET['tab'] ?? 'week');
if (!in_array($activeTab, ['week', 'month', 'trainings', 'apple'], true)) {
    $activeTab = 'week';
}

$athleteStmt = $pdo->prepare(
    'SELECT id, first_name, last_name
     FROM athletes
     WHERE coach_id = ?
    ORDER BY first_name, last_name'
);
$athleteStmt->execute([$coachId]);
$athletes = $athleteStmt->fetchAll();

$venues = array_values(array_filter(getTrainingVenuesForCoach($coachId), fn($row) => !empty($row['name'])));

renderHeader('Kalendář', false, true);
?>

<style>
    .calendar-top-actions {
        display: flex;
        gap: .5rem;
        flex-wrap: wrap;
        justify-content: flex-end;
    }

    @keyframes calendarTrainingAlert {
        0%, 100% { opacity: 1; }
        50% { opacity: .45; }
    }

    .calendar-training-alert {
        animation: calendarTrainingAlert 1.2s ease-in-out infinite;
    }

    @media (max-width: 767.98px) {
        .calendar-top-actions {
            justify-content: flex-start;
        }
    }

    .calendar-mobile-week-navigation {
        display: grid;
        grid-template-columns: repeat(3, minmax(0, 1fr));
        gap: .35rem;
    }

    .calendar-mobile-week-navigation .btn {
        padding-inline: .2rem;
        font-size: .75rem;
        white-space: nowrap;
    }

    #lockDeleteChoice {
        width: min(460px, calc(100% - 2rem));
    }

    @media (max-width: 991.98px) {
        html,
        body {
            overflow-x: clip;
        }

        .calendar-mobile-week-navigation {
            position: sticky;
            top: 0;
            z-index: 1010;
            padding: .25rem 0;
            background: #f1f5f9;
        }
    }
</style>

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

#trainingYearFilter {
    width: 82px;
}

#trainingStatusFilter {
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

.calendar-grid thead th.trainerapp-today-header {
    background: #ffedd5;
    color: #9a3412;
}

.calendar-grid thead th.trainerapp-holiday-header {
    background: #fecaca;
    color: #991b1b;
}

.calendar-grid td.slot-cell.trainerapp-holiday-cell {
    background-color: #fdecec;
}

.calendar-grid td.slot-cell.trainerapp-today-cell {
    background-color: #fff1d6;
}

.calendar-grid .trainerapp-current-time-cell {
    position: relative;
}

.calendar-grid .trainerapp-current-time-cell::after {
    content: "";
    position: absolute;
    top: var(--trainer-current-time-offset, 0px);
    left: 0;
    right: 0;
    height: 3px;
    background: #dc2626;
    z-index: 100;
    pointer-events: none;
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

.slot-event {
    display: block;
    width: 100%;
    text-align: left;
    border: 0;
    border-radius: 10px;
    padding: .35rem .45rem;
    background: #0ea5e9;
    color: #fff;
    line-height: 1.15;
    font-size: .78rem;
    font-weight: 700;
}

.slot-event.pending {
    background: #f97316;
    color: #ffffff;
    border: 2px solid #fff7ed;
    animation: pendingPulse .72s ease-in-out infinite alternate;
}

.slot-event.reschedule-origin {
    border: 3px solid rgba(251, 146, 60, .98);
    animation: rescheduleOriginPulse .95s ease-in-out infinite alternate;
}

.slot-event.updated {
    box-shadow: inset 0 0 0 2px rgba(255,255,255,.45);
}

.slot-event.paired {
    padding-top: .25rem;
}

.slot-event .paired-names {
    display: grid;
    grid-template-columns: 1fr 1fr;
    column-gap: .35rem;
    margin-bottom: .2rem;
}

.slot-event .paired-names .name-col {
    font-size: .68rem;
    line-height: 1.08;
    font-weight: 700;
    word-break: break-word;
}

.slot-event .paired-names .name-col:last-child {
    text-align: right;
}

#daypilotCalendar .coach-calendar-pending {
    animation: pendingPulse .72s ease-in-out infinite alternate;
}

#daypilotCalendar .coach-calendar-reschedule-origin {
    animation: rescheduleOriginPulse .95s ease-in-out infinite alternate;
}

@keyframes pendingPulse {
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

@keyframes rescheduleOriginPulse {
    0% {
        opacity: 1;
        transform: scale(1);
        filter: saturate(1.02) brightness(1.01);
        box-shadow: 0 0 0 0 rgba(251, 146, 60, .0);
    }
    100% {
        opacity: .9;
        transform: scale(1.025);
        filter: saturate(1.32) brightness(1.1);
        box-shadow: 0 0 0 7px rgba(251, 146, 60, .5);
    }
}

@media (prefers-reduced-motion: reduce) {
    .slot-event.pending,
    .slot-event.reschedule-origin,
    #daypilotCalendar .coach-calendar-pending,
    #daypilotCalendar .coach-calendar-reschedule-origin {
        animation: none;
    }
}

.slot-event .time {
    font-weight: 600;
    font-size: .75rem;
}

.slot-event .where {
    display: block;
    font-size: .68rem;
    opacity: .95;
    margin-top: 2px;
    font-weight: 500;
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

.slot-add-hint {
    color: #9ca3af;
    font-size: .72rem;
    margin-top: .1rem;
    text-align: center;
}

.lock-chip {
    display: inline-block;
    border-radius: 999px;
    padding: .08rem .45rem;
    font-size: .67rem;
    font-weight: 700;
    background: #374151;
    color: #fff;
}

.lock-list-item {
    border: 1px solid #e5e7eb;
    border-radius: 8px;
    padding: .55rem .6rem;
}

.request-banner {
    border-radius: 10px;
    padding: .65rem .8rem;
    background: #fff7ed;
    border: 1px solid #fdba74;
    color: #9a3412;
    font-size: .9rem;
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

    .calendar-grid .day-name {
        display: block;
        font-size: .65rem;
        line-height: 1;
    }

    .calendar-grid .day-date {
        display: block;
        font-size: .68rem;
    }

    .slot-event {
        font-size: .62rem;
        padding: .22rem .3rem;
        border-radius: 8px;
    }

    .slot-event .where {
        font-size: .56rem;
        margin-top: 1px;
    }

    .slot-add-hint {
        font-size: .58rem;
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

    #legacyCalendarGridCard {
        display: none;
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

#daypilotCalendar .trainerapp-holiday-label,
.calendar-grid thead th .trainerapp-holiday-label {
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

    body.calendar-printing #calendarPrintSheet,
    body.calendar-printing #calendarPrintSheet * {
        visibility: visible !important;
    }

    body.calendar-printing #calendarPrintSheet {
        display: block !important;
        position: absolute;
        inset: 0;
        width: 100%;
        padding: 0;
        background: #fff;
        color: #111;
    }

    body.calendar-printing #calendarPrintSheet table {
        width: 100%;
        border-collapse: collapse;
    }

    body.calendar-printing #calendarPrintSheet th,
    body.calendar-printing #calendarPrintSheet td {
        border: 1px solid #999;
        padding: 6px;
        text-align: left;
        vertical-align: top;
    }
}
</style>

<div class="d-flex justify-content-between align-items-center mb-3 flex-wrap gap-2">
    <h2 class="mb-0"><i class="fas fa-calendar-alt me-2 text-warning"></i>Kalendář trenéra</h2>
    <div class="calendar-top-actions">
        <a href="<?= BASE_URL ?>/calendar_replacements.php" class="btn btn-outline-dark btn-sm">
            <i class="fas fa-calendar-check me-1"></i>Náhrady
        </a>
        <a href="<?= BASE_URL ?>/dashboard.php" class="btn btn-outline-secondary btn-sm">
            <i class="fas fa-house me-1"></i>Domů
        </a>
        <button class="btn btn-outline-secondary btn-sm d-none d-lg-inline-block" id="prevWeekBtn">
            <i class="fas fa-chevron-left me-1"></i>Předchozí týden
        </button>
        <button class="btn btn-outline-dark btn-sm d-none d-lg-inline-block" id="todayWeekBtn">
            Tento týden
        </button>
        <button class="btn btn-outline-secondary btn-sm d-none d-lg-inline-block" id="nextWeekBtn">
            Další týden<i class="fas fa-chevron-right ms-1"></i>
        </button>
        <input type="month" class="form-control form-control-sm" id="weekMonthJumpInput" style="max-width: 170px;">
        <select class="form-select form-select-sm" id="weekRangeJumpSelect" style="max-width: 120px;" title="Skok na týden v měsíci">
            <option value="">Týden</option>
        </select>
        <button class="btn btn-warning btn-sm fw-bold" id="quickAddBtn">
            <i class="fas fa-plus me-1"></i>Přidat trénink
        </button>
    </div>
</div>

<ul class="nav nav-tabs mb-3" id="calendarViewTabs" role="tablist">
    <li class="nav-item" role="presentation">
        <button class="nav-link <?= $activeTab === 'week' ? 'active' : '' ?>" id="week-view-tab" data-bs-toggle="tab" data-bs-target="#week-view-pane" type="button" role="tab" aria-controls="week-view-pane" aria-selected="<?= $activeTab === 'week' ? 'true' : 'false' ?>">
            Týdenní kalendář
        </button>
    </li>
    <li class="nav-item" role="presentation">
        <button class="nav-link <?= $activeTab === 'trainings' ? 'active' : '' ?>" id="training-list-tab" data-bs-toggle="tab" data-bs-target="#training-list-pane" type="button" role="tab" aria-controls="training-list-pane" aria-selected="<?= $activeTab === 'trainings' ? 'true' : 'false' ?>">
            Tréninky <span class="badge rounded-pill text-bg-danger ms-1 d-none" id="trainingAlertBadge" aria-live="polite"></span>
        </button>
    </li>
    <li class="nav-item" role="presentation">
        <button class="nav-link <?= $activeTab === 'month' ? 'active' : '' ?>" id="month-list-tab" data-bs-toggle="tab" data-bs-target="#month-list-pane" type="button" role="tab" aria-controls="month-list-pane" aria-selected="<?= $activeTab === 'month' ? 'true' : 'false' ?>">
            Měsíční seznam
        </button>
    </li>
    <li class="nav-item" role="presentation">
        <button class="nav-link <?= $activeTab === 'apple' ? 'active' : '' ?>" id="apple-calendar-tab" data-bs-toggle="tab" data-bs-target="#apple-calendar-pane" type="button" role="tab" aria-controls="apple-calendar-pane" aria-selected="<?= $activeTab === 'apple' ? 'true' : 'false' ?>">
            Apple Kalendář <span class="badge rounded-pill text-bg-warning ms-1 align-middle">Beta</span>
        </button>
    </li>
    <li class="nav-item" role="presentation">
        <button class="nav-link disabled" id="google-calendar-tab" type="button" role="tab" aria-controls="google-calendar-pane" aria-selected="false" aria-disabled="true" tabindex="-1" title="Ve vývoji">
            Google Kalendář <span class="badge rounded-pill text-bg-secondary ms-1 align-middle">Ve vývoji</span>
        </button>
    </li>
</ul>

<div class="alert alert-warning d-none" id="calendarRefreshStatus" role="status">
    Kalendář se nepodařilo obnovit; zobrazené údaje mohou být neaktuální.
    <button type="button" class="btn btn-sm btn-outline-dark ms-2" id="calendarRefreshRetry">Zkusit znovu</button>
</div>

<div class="tab-content">
<div class="tab-pane fade <?= $activeTab === 'week' ? 'show active' : '' ?>" id="week-view-pane" role="tabpanel" aria-labelledby="week-view-tab" tabindex="0">

<div class="card border-0 shadow-sm mb-3">
    <div class="card-body py-3 d-flex justify-content-between align-items-center flex-wrap gap-2">
        <div>
            <div class="fw-bold" id="weekRangeLabel">Načítám týden…</div>
            <div class="text-muted small">Klikněte do slotu pro přidání tréninku nebo uzamčení času.</div>
        </div>
        <div class="d-flex align-items-center gap-2 small flex-wrap calendar-week-legend">
            <span class="badge" style="background:#22c55e;color:#fff">Trénink (1 sportovec)</span>
            <span class="badge" style="background:#0ea5e9;color:#fff">Párový trénink (2 sportovci)</span>
            <span class="badge" style="background:#f97316;color:#fff">Ke schválení</span>
            <span class="icloud-sync-legend"><span class="icloud-sync-mark">☁</span>Synchronizováno do iCloud</span>
            <span class="lock-chip">Uzamčeno</span>
            <button type="button" class="btn btn-sm btn-outline-danger" id="deleteAllLocksBtn">
                <i class="fas fa-unlock me-1"></i>Zrušit všechna uzamčení
            </button>
            <button type="button" class="btn btn-sm btn-outline-primary" id="togglePrintRangeBtn" aria-expanded="false" aria-controls="printRangePanel">
                <i class="fas fa-print me-1"></i>Tisk událostí
            </button>
        </div>
        <div class="w-100 d-none border-top pt-3" id="printRangePanel">
            <div class="d-flex flex-wrap align-items-end gap-2">
                <div>
                    <label class="form-label small mb-1" for="printRangeMode">Období tisku</label>
                    <select class="form-select form-select-sm" id="printRangeMode">
                        <option value="week">Aktuální týden</option>
                        <option value="month">Aktuální měsíc</option>
                        <option value="custom">Vlastní rozsah</option>
                    </select>
                </div>
                <div class="d-none flex-wrap gap-2" id="printCustomDates">
                    <div>
                        <label class="form-label small mb-1" for="printStartDate">Od</label>
                        <input type="date" class="form-control form-control-sm" id="printStartDate">
                    </div>
                    <div>
                        <label class="form-label small mb-1" for="printEndDate">Do</label>
                        <input type="date" class="form-control form-control-sm" id="printEndDate">
                    </div>
                </div>
                <button type="button" class="btn btn-sm btn-primary" id="printEventsBtn">
                    <i class="fas fa-print me-1"></i>Načíst a vytisknout
                </button>
            </div>
        </div>
    </div>
</div>

<section class="calendar-print-sheet" id="calendarPrintSheet" aria-hidden="true"></section>

<details class="calendar-mobile-week-list card border-0 shadow-sm mb-2 d-lg-none">
    <summary class="card-body py-2">Seznam událostí týdne</summary>
    <div class="card-body pt-0" id="calendarMobileWeekList"></div>
</details>
<nav class="calendar-mobile-week-navigation d-lg-none mb-2" aria-label="Přepínání týdnů">
    <button type="button" class="btn btn-outline-secondary btn-sm" id="mobilePrevWeekBtn" aria-label="Předchozí týden">
        <i class="fas fa-chevron-left me-1" aria-hidden="true"></i>Předchozí
    </button>
    <button type="button" class="btn btn-outline-dark btn-sm" id="mobileTodayWeekBtn">Tento týden</button>
    <button type="button" class="btn btn-outline-secondary btn-sm" id="mobileNextWeekBtn" aria-label="Následující týden">
        Další<i class="fas fa-chevron-right ms-1" aria-hidden="true"></i>
    </button>
</nav>
<div class="card border-0 shadow-sm mb-3" id="daypilotCard">
    <div class="card-body p-2 p-md-3">
        <div id="daypilotCalendar"></div>
    </div>
</div>

<div class="card border-0 shadow-sm" id="legacyCalendarGridCard">
    <div class="card-body p-2 p-md-3">
        <div class="calendar-shell">
            <table class="calendar-grid" id="calendarGrid" aria-label="Týdenní kalendář"></table>
        </div>
    </div>
</div>

</div>

<div class="tab-pane fade <?= $activeTab === 'month' ? 'show active' : '' ?>" id="month-list-pane" role="tabpanel" aria-labelledby="month-list-tab" tabindex="0">
    <div class="card border-0 shadow-sm">
        <div class="card-body">
            <div class="d-flex justify-content-between align-items-center flex-wrap gap-2 mb-3">
                <h5 class="mb-0"><i class="fas fa-list me-2 text-warning"></i>Události v měsíci</h5>
                <div class="d-flex align-items-center gap-2">
                    <input type="month" class="form-control form-control-sm" id="monthListMonth" style="max-width: 180px;">
                </div>
            </div>

            <div class="alert alert-warning d-none" id="monthListRefreshStatus" role="status">
                Měsíční seznam se nepodařilo obnovit; zobrazené údaje mohou patřit jinému měsíci nebo být neaktuální.
                <button type="button" class="btn btn-sm btn-outline-dark ms-2" id="monthListRefreshRetry">Zkusit znovu</button>
            </div>

            <div class="table-responsive">
                <table class="table table-sm align-middle mb-0">
                    <thead>
                        <tr>
                            <th>Datum</th>
                            <th>Čas</th>
                            <th>Sportovec</th>
                            <th>Typ události</th>
                            <th>Místo</th>
                            <th>Stav</th>
                            <th>Akce</th>
                        </tr>
                    </thead>
                    <tbody id="monthListBody">
                        <tr><td colspan="7" class="text-muted">Načítám data...</td></tr>
                    </tbody>
                </table>
            </div>

            <div class="text-muted small mt-2 d-none" id="monthListEmpty">V tomto měsíci nejsou žádné události.</div>
        </div>
    </div>
</div>

<div class="tab-pane fade <?= $activeTab === 'trainings' ? 'show active' : '' ?>" id="training-list-pane" role="tabpanel" aria-labelledby="training-list-tab" tabindex="0">
    <div class="card border-0 shadow-sm">
        <div class="card-body">
            <div class="d-flex justify-content-between align-items-center flex-wrap gap-2 mb-3">
                <div>
                    <h5 class="mb-1"><i class="fas fa-dumbbell me-2 text-warning"></i>Tréninky</h5>
                    <div class="small text-muted">Výchozí přehled zobrazuje všechny žádosti čekající na vyřízení napříč kalendářem.</div>
                </div>
                <div class="d-flex gap-2 flex-wrap align-items-center">
                <select class="form-select form-select-sm training-filter-select" id="trainingYearFilter" hidden>
                    <?php for ($trainingYear = (int)date('Y') - 2; $trainingYear <= (int)date('Y') + 1; $trainingYear++): ?><option value="<?= $trainingYear ?>" <?= $trainingYear === (int)date('Y') ? 'selected' : '' ?>><?= $trainingYear ?></option><?php endfor; ?>
                </select>
                <select class="form-select form-select-sm training-filter-select" id="trainingStatusFilter">
                    <option value="actionable" selected>Čeká na schválení / Potvrzení změny</option>
                    <option value="all">Všechny stavy</option>
                    <option value="pending">Čeká na schválení</option>
                    <option value="change">Potvrzení změny</option>
                    <option value="approved">Schválené</option>
                    <option value="planned">Naplánované</option>
                    <option value="completed">Proběhlé</option>
                    <option value="cancelled">Zrušené</option>
                </select>
                <select class="form-select form-select-sm" id="trainingAthleteFilter" style="max-width: 240px">
                    <option value="0">Všichni sportovci</option>
                    <?php foreach ($athletes as $athleteRow): ?>
                        <option value="<?= (int)$athleteRow['id'] ?>"><?= h(trim((string)$athleteRow['last_name'] . ' ' . (string)$athleteRow['first_name'])) ?></option>
                    <?php endforeach; ?>
                </select>
                </div>
            </div>
            <div class="training-month-filter mb-3" role="group" aria-label="Měsíc tréninků" id="trainingMonthFilter">
                <?php foreach (['01'=>'Leden','02'=>'Únor','03'=>'Březen','04'=>'Duben','05'=>'Květen','06'=>'Červen','07'=>'Červenec','08'=>'Srpen','09'=>'Září','10'=>'Říjen','11'=>'Listopad','12'=>'Prosinec'] as $monthValue => $monthLabel): ?><button type="button" class="btn btn-outline-secondary btn-sm" data-month="<?= $monthValue ?>"><?= $monthLabel ?></button><?php endforeach; ?>
            </div>
            <select class="form-select form-select-sm training-filter-select training-month-select mb-3" id="trainingMonthSelect" aria-label="Měsíc tréninků">
                <?php foreach (['01'=>'Leden','02'=>'Únor','03'=>'Březen','04'=>'Duben','05'=>'Květen','06'=>'Červen','07'=>'Červenec','08'=>'Srpen','09'=>'Září','10'=>'Říjen','11'=>'Listopad','12'=>'Prosinec'] as $monthValue => $monthLabel): ?>
                    <option value="<?= $monthValue ?>" <?= $monthValue === date('m') ? 'selected' : '' ?>><?= $monthLabel ?></option>
                <?php endforeach; ?>
            </select>
            <div id="trainingTiles" class="row g-3"><div class="col-12 text-muted">Načítám tréninky...</div></div>
        </div>
    </div>
</div>

<div class="tab-pane fade <?= $activeTab === 'apple' ? 'show active' : '' ?>" id="apple-calendar-pane" role="tabpanel" aria-labelledby="apple-calendar-tab" tabindex="0">
    <div class="card border-0 shadow-sm">
        <div class="card-body">
            <div class="border rounded-3 p-3 mb-3 bg-light">
                <div class="fw-semibold mb-2">Apple rychly sync (CalDAV)</div>
                <div class="small text-muted mb-3">Změny se zařadí do synchronizační fronty. Bez zapnutého inline zpracování je pravidelně odesílá naplánovaný běh cron_apple_caldav_sync.php.</div>

                <form method="post" class="mb-2 js-single-submit" id="appleCaldavForm">
                    <?= csrfField() ?>
                    <input type="hidden" name="action" value="update_apple_caldav_sync">

                    <div class="form-check form-switch mb-3">
                        <input class="form-check-input" type="checkbox" role="switch" id="appleCaldavSyncEnabled" name="apple_caldav_sync_enabled" value="1" <?= !empty($coach['apple_caldav_sync_enabled']) ? 'checked' : '' ?>>
                        <label class="form-check-label fw-semibold" for="appleCaldavSyncEnabled">Zapnout Apple CalDAV push synchronizaci</label>
                    </div>

                    <div class="row g-2">
                        <div class="col-md-12">
                            <label for="appleCaldavCalendarUrl" class="form-label mb-1">CalDAV URL kalendare</label>
                            <input type="url" class="form-control" id="appleCaldavCalendarUrl" name="apple_caldav_calendar_url" value="<?= h((string)($coach['apple_caldav_calendar_url'] ?? '')) ?>" placeholder="https://caldav.icloud.com/.../calendars/.../">
                        </div>
                        <div class="col-md-6">
                            <label for="appleCaldavUsername" class="form-label mb-1">Apple ID (e-mail)</label>
                            <input type="text" class="form-control" id="appleCaldavUsername" name="apple_caldav_username" value="<?= h((string)($coach['apple_caldav_username'] ?? '')) ?>" placeholder="name@example.com">
                        </div>
                        <div class="col-md-6">
                            <label for="appleCaldavAppPassword" class="form-label mb-1">App-specific heslo</label>
                            <input type="password" class="form-control" id="appleCaldavAppPassword" name="apple_caldav_app_password" value="<?= h((string)($coach['apple_caldav_app_password'] ?? '')) ?>" placeholder="xxxx-xxxx-xxxx-xxxx">
                            <div class="form-text text-danger">Nejedna se o heslo k Apple ID. Pouzijte pouze app-specific heslo vygenerovane na appleid.apple.com.</div>
                        </div>
                    </div>

                    <div class="small text-muted mt-2">Na iCloudu vytvorte app-specific heslo: appleid.apple.com > Sign-In and Security > App-Specific Passwords.</div>

                    <div class="apple-caldav-actions mt-3">
                        <button type="submit" class="btn btn-warning fw-semibold"><i class="fas fa-save me-1"></i>Ulozit Apple CalDAV</button>
                        <button type="submit" class="btn btn-outline-secondary fw-semibold" name="action" value="generate_apple_caldav_url"><i class="fas fa-wand-magic-sparkles me-1"></i>Vygenerovat URL TrainerApp</button>
                        <button type="submit" class="btn btn-outline-success fw-semibold" name="run_apple_caldav_backfill" value="1" id="appleBackfillBtn"><i class="fas fa-rotate me-1"></i><span class="js-btn-label">Natáhnout dřívější události</span></button>
                        <button type="submit" class="btn btn-outline-dark fw-semibold" name="action" value="cleanup_apple_caldav_deleted"><i class="fas fa-broom me-1"></i>Smazat staré z iPhonu</button>
                        <button type="submit" class="btn btn-outline-danger" name="action" value="disconnect_apple_caldav_sync" onclick="return confirm('Odpojit Apple CalDAV ucet?')"><i class="fas fa-link-slash me-1"></i>Odpojit ucet</button>
                        <a href="<?= BASE_URL ?>/apple_caldav_mobileconfig.php" class="btn btn-outline-primary"><i class="fas fa-mobile-screen-button me-1"></i>Stahnout Apple profil (.mobileconfig)</a>
                    </div>
                    <?php if (!empty($appleBackfillStats['available']) && !empty($coach['apple_caldav_sync_enabled'])): ?>
                    <div class="alert alert-info py-2 px-3 mt-3 mb-0 small">
                        <strong>Stav přenosu historie:</strong>
                        Zbývá nepřenesených: <strong><?= (int)$appleBackfillStats['missing_events'] ?></strong>,
                        čeká ve frontě: <strong><?= (int)$appleBackfillStats['queue_pending'] ?></strong>,
                        chybových úloh: <strong><?= (int)$appleBackfillStats['queue_failed'] ?></strong>
                        <?php if ((int)$appleBackfillStats['queue_processing'] > 0): ?>
                            , právě se zpracovává: <strong><?= (int)$appleBackfillStats['queue_processing'] ?></strong>
                        <?php endif; ?>.
                        <?php if ((int)$appleBackfillStats['missing_events'] > 0): ?>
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

                <?php if ($appleCaldavConnected): ?>
                <div class="small text-success mt-2"><i class="fas fa-circle-check me-1"></i>Apple CalDAV je nastaveny.</div>
                <div class="small text-muted mt-1">
                    Poslední úspěšný přenos: <?= !empty($coach['apple_caldav_last_success_at']) ? h((string)$coach['apple_caldav_last_success_at']) : 'zatím žádný zaznamenaný' ?>.
                </div>
                <?php $appleCaldavError = trim((string)($appleBackfillStats['last_queue_error'] ?? $coach['apple_caldav_last_error'] ?? '')); ?>
                <?php if ($appleCaldavError !== ''): ?>
                <div class="alert alert-danger py-2 px-3 mt-2 mb-0 small">
                    <strong>Poslední chyba synchronizace:</strong> <?= h($appleCaldavError) ?>
                </div>
                <?php elseif (!empty($coach['apple_caldav_sync_enabled']) && (int)($appleBackfillStats['queue_pending'] ?? 0) > 0): ?>
                <div class="alert alert-warning py-2 px-3 mt-2 mb-0 small">
                    Úlohy čekají ve frontě. Ověřte, že je na serveru pravidelně naplánován cron_apple_caldav_sync.php.
                </div>
                <?php endif; ?>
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
[ ] Pracovni
[ ] Smejensky kalendar
[x] Cviceni   (nechat zapnute)
[ ] Kalendar</pre>
                        </div>
                        <div class="col-md-6">
                            <div class="fw-semibold mb-1">Sekce: iCloud</div>
                            <pre class="bg-light border rounded p-2 mb-0">[x] Domaci
[x] Pracovni
[x] Smejensky kalendar
[ ] Cviceni   (vypnout, jinak duplicita)
[x] Kalendar</pre>
                        </div>
                    </div>
                    <div class="mt-2">Postup v iPhonu: Kalendar -> Kalendare. Stejny kalendar (napr. Cviceni) nesmi byt zapnuty v obou sekcich zaroven; nechte ho zapnuty jen v jedne sekci.</div>
                </div>
                <?php endif; ?>
            </div>

            <div class="row g-3 mt-1 small">
                <div class="col-lg-4">
                    <div class="border rounded-3 bg-light p-3 h-100">
                        <div class="fw-semibold mb-2">1. Vytvoření hesla u Apple</div>
                        <ol class="mb-0 ps-3">
                            <li>Otevřete <a href="https://appleid.apple.com" target="_blank" rel="noopener">appleid.apple.com</a> a přihlaste se svým Apple ID.</li>
                            <li>V sekci Sign-In and Security otevřete App-Specific Passwords.</li>
                            <li>Klikněte na Generate an app-specific password.</li>
                            <li>Zadejte název třeba TrainerApp.</li>
                            <li>Zkopírujte vygenerované heslo a hned ho vložte do pole App-specific heslo tady v aplikaci.</li>
                        </ol>
                    </div>
                </div>
                <div class="col-lg-4">
                    <div class="border rounded-3 bg-light p-3 h-100">
                        <div class="fw-semibold mb-2">2. Doporučený kalendář (jen bez .mobileconfig)</div>
                        <ol class="mb-0 ps-3">
                            <li>Tento postup od bodu 2 platí pouze pokud jste nepoužili nastavovací soubor .mobileconfig.</li>
                            <li>Neni potreba predem rucne vytvaret kalendar TrainerApp v mobilu.</li>
                            <li>Pokud nechate CalDAV URL prazdnou, system hleda cilovy kalendar TrainerApp a kdyz chybi, pokusi se ho vytvorit automaticky.</li>
                            <li>Když se události zapisují do jiného kalendáře, vložte sem ručně URL správného kalendáře a znovu uložte.</li>
                        </ol>
                    </div>
                </div>
                <div class="col-lg-4">
                    <div class="border rounded-3 bg-light p-3 h-100">
                        <div class="fw-semibold mb-2">3. Co se děje po uložení</div>
                        <ol class="mb-0 ps-3">
                            <li>Pred instalaci profilu musi byt v iPhonu zapnuto: Nastaveni > [tvoje jmeno] > iCloud > Kalendare.</li>
                            <li>Po stazeni .mobileconfig otevrete aplikaci Nastaveni a klepnete na polozku Profil byl stazen.</li>
                            <li>Nové, upravené i smazané termíny se posílají přímo do iCloudu.</li>
                            <li>Změny se obvykle projeví v mobilu během několika sekund až minut.</li>
                            <li>Po instalaci .mobileconfig otevřete v iPhonu aplikaci Kalendář > Kalendáře a stejné kalendáře nenechávejte zapnuté v obou sekcích zároveň.</li>
                            <li>Pokud používáte starý odebíraný Apple kalendář, vypněte ho, ať nevidíte duplicitní události.</li>
                        </ol>
                    </div>
                </div>
            </div>
        </div>
    </div>
</div>

<div class="tab-pane fade <?= $activeTab === 'google' ? 'show active' : '' ?>" id="google-calendar-pane" role="tabpanel" aria-labelledby="google-calendar-tab" tabindex="0">
    <div class="card border-0 shadow-sm">
        <div class="card-body">
            <form method="post" class="mb-3 js-single-submit">
                <?= csrfField() ?>
                <input type="hidden" name="action" value="update_google_calendar_sync">

                <div class="form-check form-switch mb-3">
                    <input class="form-check-input" type="checkbox" role="switch" id="googleCalendarSyncEnabled" name="google_calendar_sync_enabled" value="1" <?= !empty($coach['google_calendar_sync_enabled']) ? 'checked' : '' ?>>
                    <label class="form-check-label fw-semibold" for="googleCalendarSyncEnabled">Synchronizovat události do Google Kalendáře</label>
                </div>
                <div class="form-text mb-3">
                    Push synchronizace přes Google Calendar API. Změny se odesílají při vytvoření, úpravě i smazání termínu.
                </div>

                <button type="submit" class="btn btn-warning fw-semibold">
                    <i class="fas fa-save me-1"></i>Uložit nastavení
                </button>
            </form>

            <div class="border rounded-3 p-3 mb-3 bg-light">
                <div class="fw-semibold mb-2">Propojení Google účtu</div>
                <?php if ($googleCalendarConnected): ?>
                <div class="small text-success mb-2"><i class="fas fa-circle-check me-1"></i>Google účet je propojený. Kalendář: <?= h((string)($coach['google_calendar_id'] ?? 'primary')) ?></div>
                <?php else: ?>
                <div class="small text-muted mb-2">Nejdřív propojte Google účet trenéra. Bez propojení se události nebudou odesílat.</div>
                <?php endif; ?>
                <a href="<?= BASE_URL ?>/google_calendar_connect.php" class="btn btn-outline-dark btn-sm">
                    <i class="fab fa-google me-1"></i><?= $googleCalendarConnected ? 'Propojit znovu' : 'Propojit Google účet' ?>
                </a>
            </div>

            <?php if ($googleCalendarUrl !== null): ?>
            <div class="alert alert-info py-2 small mb-3">
                Postup je stejný: 1) zkopírujte odkaz níže, 2) vložte ho v Google Kalendáři do Přidat kalendář podle URL, 3) potvrďte přidání. Další změny v TrainerApp se budou průběžně synchronizovat.
            </div>
            <label class="form-label fw-semibold">Soukromý Google kalendář odkaz (ICS)</label>
            <div class="input-group mb-2">
                <input type="text" id="googleCalendarUrlField" class="form-control" value="<?= h($googleCalendarUrl) ?>" readonly onclick="this.select();">
                <button type="button" class="btn btn-outline-secondary" id="copyGoogleCalendarUrlBtn">Kopírovat odkaz</button>
            </div>
            <div class="d-flex flex-wrap gap-2 align-items-center mb-3">
                <a href="https://calendar.google.com/calendar/u/0/r/settings/addbyurl?cid=<?= rawurlencode($googleCalendarUrl) ?>" target="_blank" rel="noopener" class="btn btn-outline-dark btn-sm">Otevřít Přidat podle URL</a>
                <span class="small text-muted" id="copyGoogleCalendarUrlStatus" aria-live="polite"></span>
            </div>
            <div class="alert alert-warning py-2 small mb-3">
                Na mobilu se nový odběr v aplikaci Google Kalendář často projeví se zpožděním. Pokud už kalendář vidíte na počítači, je to v pořádku a na mobil se obvykle doplní automaticky později.
            </div>
            <div class="row g-3 small">
                <div class="col-md-6">
                    <div class="border rounded-3 bg-light p-3 h-100">
                        <div class="fw-semibold mb-2">Postup na webu Google Kalendáře</div>
                        <ol class="mb-0 ps-3">
                            <li>Otevřete Google Kalendář v prohlížeči.</li>
                            <li>V levém panelu klikněte na plus u "Další kalendáře".</li>
                            <li>Zvolte možnost "Z URL".</li>
                            <li>Vložte soukromý odkaz z pole výše.</li>
                            <li>Potvrďte tlačítkem "Přidat kalendář".</li>
                        </ol>
                    </div>
                </div>
                <div class="col-md-6">
                    <div class="border rounded-3 bg-light p-3 h-100">
                        <div class="fw-semibold mb-2">Postup na mobilu (Android/iPhone)</div>
                        <ol class="mb-0 ps-3">
                            <li>Otevřete v mobilním prohlížeči stránku Google Kalendáře (ne aplikaci): <a href="https://calendar.google.com/calendar/u/0/r/settings/addbyurl" target="_blank" rel="noopener">https://calendar.google.com/calendar/u/0/r/settings/addbyurl</a>.</li>
                            <li>Přihlaste se stejným Google účtem jako v mobilní aplikaci.</li>
                            <li>Otevřete Přidat kalendář podle URL a vložte soukromý ICS odkaz.</li>
                            <li>Potvrďte přidání a počkejte na první synchronizaci.</li>
                            <li>V aplikaci Google Kalendář zkontrolujte, že je nový kalendář zapnutý.</li>
                        </ol>
                    </div>
                </div>
                <div class="col-12">
                    <div class="border rounded-3 bg-light p-3 h-100">
                        <div class="fw-semibold mb-2">Důležité poznámky</div>
                        <ul class="mb-0 ps-3">
                            <li>Google Kalendář načítá změny periodicky, ne vždy okamžitě.</li>
                            <li>První synchronizace po přidání může trvat déle než na webu.</li>
                            <li>URL je soukromá a obsahuje bezpečnostní token, nesdílejte ji.</li>
                            <li>Obnovu odkazu používejte jen při podezření na únik odkazu nebo při technickém problému.</li>
                        </ul>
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
            <div class="small text-muted">Push synchronizace je připravená. Dokončete propojení Google účtu tlačítkem výše.</div>
            <?php endif; ?>
        </div>
    </div>
</div>
</div>

<style>
#eventModal .modal-dialog { height: calc(100dvh - 1rem); max-height: calc(100dvh - 1rem); margin-top: .5rem; margin-bottom: .5rem; }
#eventModal .modal-content { max-height: 100%; }
#eventModal .modal-content form { display: flex; flex-direction: column; min-height: 0; height: 100%; }
#eventModal .modal-header,
#eventModal .modal-footer { flex: 0 0 auto; }
#eventModal .modal-body { flex: 1 1 auto; min-height: 0; overflow-y: auto; padding: 1rem; -webkit-overflow-scrolling: touch; }
.event-type-grid { display: grid; grid-template-columns: 1fr 1fr; gap: .55rem .75rem; }
.event-advanced { border: 1px solid #d9dee5; border-radius: 6px; background: #f8f9fa; }
.event-advanced summary { cursor: pointer; list-style: none; padding: .75rem; font-weight: 700; color: #374151; }
.event-advanced summary::-webkit-details-marker { display: none; }
.event-advanced summary::after { content: '\f078'; float: right; font-family: 'Font Awesome 6 Free'; font-weight: 900; transition: transform .15s ease; }
.event-advanced[open] summary::after { transform: rotate(180deg); }
.event-advanced-body { border-top: 1px solid #d9dee5; padding: .85rem; }
.calendar-slot-actions { display: grid; gap: .5rem; }
@media (max-width: 420px) {
    .event-type-grid { grid-template-columns: 1fr; gap: .4rem; }
}
#eventModal .event-modal-actions {
    display: grid;
    grid-template-columns: repeat(2, minmax(0, 1fr));
    align-items: stretch;
    gap: .5rem;
}
#eventModal .event-modal-actions > .btn {
    width: 100%;
    min-width: 0;
    margin: 0 !important;
}
#eventModal .event-modal-actions > button[data-bs-dismiss="modal"] {
    grid-column: 1;
}
#eventModal .event-modal-actions > button[type="submit"] {
    grid-column: 2;
}
@media (max-width: 575.98px) {
    #eventModal .event-modal-actions > .btn { min-height: 44px; }
}
</style>

<div class="modal fade" id="eventPreviewModal" tabindex="-1" aria-labelledby="eventPreviewHeading" aria-hidden="true">
    <div class="modal-dialog modal-dialog-centered">
        <div class="modal-content">
            <div class="modal-header bg-dark text-white">
                <h5 class="modal-title" id="eventPreviewHeading"><i class="fas fa-calendar-day me-2 text-warning"></i>Detail události</h5>
                <button type="button" class="btn-close btn-close-white" data-bs-dismiss="modal" aria-label="Zavřít"></button>
            </div>
            <div class="modal-body">
                <div class="mb-3"><div class="small text-muted">Jméno nebo název</div><div class="fw-semibold" id="eventPreviewTitle"></div></div>
                <div class="mb-3"><div class="small text-muted">Místo konání</div><div class="fw-semibold" id="eventPreviewLocation"></div></div>
                <div><div class="small text-muted">Termín</div><div class="fw-semibold" id="eventPreviewWhen"></div></div>
            </div>
            <div class="modal-footer">
                <button type="button" class="btn btn-outline-secondary" data-bs-dismiss="modal">Zavřít</button>
                <button type="button" class="btn btn-warning fw-semibold" id="eventPreviewEditBtn"><i class="fas fa-pen me-1"></i>Editovat</button>
            </div>
        </div>
    </div>
</div>

<div class="modal fade" id="calendarSlotModal" tabindex="-1" aria-labelledby="calendarSlotHeading" aria-hidden="true">
    <div class="modal-dialog modal-dialog-centered">
        <div class="modal-content">
            <div class="modal-header bg-dark text-white">
                <h5 class="modal-title" id="calendarSlotHeading"></h5>
                <button type="button" class="btn-close btn-close-white" data-bs-dismiss="modal" aria-label="Zavřít"></button>
            </div>
            <div class="modal-body">
                <div class="mb-3"><div class="small text-muted">Termín</div><div class="fw-semibold" id="calendarSlotWhen"></div></div>
                <div class="mb-3 d-none" id="calendarSlotNoteRow"><div class="small text-muted">Poznámka</div><div class="fw-semibold" id="calendarSlotNote"></div></div>
                <div class="calendar-slot-actions">
                    <button type="button" class="btn btn-warning fw-semibold" id="calendarSlotAddEvent"><i class="fas fa-calendar-plus me-1"></i>Přidat událost</button>
                    <button type="button" class="btn btn-outline-dark fw-semibold" id="calendarSlotAddLock"><i class="fas fa-lock me-1"></i>Uzamknout čas</button>
                    <button type="button" class="btn btn-warning fw-semibold" id="calendarSlotEditLock"><i class="fas fa-pen me-1"></i>Editovat / odemknout</button>
                    <button type="button" class="btn btn-warning fw-semibold" id="calendarSlotUnlock"><i class="fas fa-lock-open me-1"></i>Odemknout vybraný interval</button>
                </div>
            </div>
            <div class="modal-footer"><button type="button" class="btn btn-outline-secondary" data-bs-dismiss="modal">Zavřít</button></div>
        </div>
    </div>
</div>

<div class="modal fade" id="eventModal" tabindex="-1" aria-hidden="true">
    <div class="modal-dialog modal-dialog-scrollable">
        <div class="modal-content">
            <form id="eventForm">
                <div class="modal-header bg-dark text-white">
                    <h5 class="modal-title" id="eventModalTitle"><i class="fas fa-calendar-plus me-2 text-warning"></i>Trénink</h5>
                    <button type="button" class="btn-close btn-close-white" data-bs-dismiss="modal"></button>
                </div>
                <div class="modal-body">
                    <input type="hidden" id="eventId" value="">
                    <input type="hidden" id="lockId" value="">

                    <div class="form-check form-switch mb-3">
                        <input class="form-check-input" type="checkbox" role="switch" id="eventIsLock">
                        <label class="form-check-label fw-semibold" for="eventIsLock">Uzamknout časy (místo tréninku)</label>
                    </div>

                    <div id="eventTrainingFields">

                    <div id="eventAthleteFields">
                    <div class="mb-3">
                        <label for="eventAthlete" class="form-label fw-semibold">Sportovec</label>
                        <select id="eventAthlete" class="form-select">
                            <option value="">-- Bez sportovce --</option>
                            <?php foreach ($athletes as $a): ?>
                            <option value="<?= (int)$a['id'] ?>">
                                <?= h($a['last_name'] . ' ' . $a['first_name']) ?>
                            </option>
                            <?php endforeach; ?>
                        </select>
                        <div class="form-text">Vyberte svého sportovce, nebo níže napište vlastní název.</div>
                    </div>
                    </div>

                    <div class="mb-3">
                        <label class="form-label fw-semibold d-block">Typ události</label>
                        <div class="event-type-grid">
                            <div class="form-check">
                                <input class="form-check-input" type="radio" name="eventTitleType" id="eventTitleTraining" value="training" checked>
                                <label class="form-check-label" for="eventTitleTraining">Trénink</label>
                            </div>
                            <div class="form-check">
                                <input class="form-check-input" type="radio" name="eventTitleType" id="eventTitleConsultation" value="consultation">
                                <label class="form-check-label" for="eventTitleConsultation">Konzultační hodina</label>
                            </div>
                            <div class="form-check">
                                <input class="form-check-input" type="radio" name="eventTitleType" id="eventTitleOther" value="other">
                                <label class="form-check-label" for="eventTitleOther">Jiné</label>
                            </div>
                            <div class="form-check">
                                <input class="form-check-input" type="radio" name="eventTitleType" id="eventTitleGroupLesson" value="group_lesson">
                                <label class="form-check-label" for="eventTitleGroupLesson">Skupinová lekce</label>
                            </div>
                        </div>
                    </div>

                    <div class="mb-3">
                        <label for="eventCustomTitle" class="form-label fw-semibold">Název vlastní</label>
                        <input type="text" id="eventCustomTitle" class="form-control" maxlength="140" placeholder="Např. Konzultace / regenerace / soukromý trénink">
                        <div class="form-text">Vlastní název je volitelný a přepíše zvolený typ události.</div>
                    </div>

                    <div class="mb-3">
                        <label for="eventLocationMode" class="form-label fw-semibold">Místo konání</label>
                        <div class="input-group">
                            <select id="eventLocationMode" class="form-select" style="flex: 0 0 140px">
                                <option value="custom">Napsat sám</option>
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
                            <input type="text" id="eventLocation" class="form-control" maxlength="255" placeholder="Např. Stadion, fitko, hala, venku...">
                        </div>
                        <div class="small text-muted mt-1" id="eventLocationHint"></div>
                    </div>

                    <div class="mb-2">
                        <label for="eventDate" class="form-label fw-semibold">Čas začátku</label>
                        <div class="row g-2">
                            <div class="col-6">
                                <input type="date" id="eventDate" class="form-control" required>
                            </div>
                            <div class="col-3">
                                <select id="eventHour" class="form-select" required></select>
                            </div>
                            <div class="col-3">
                                <select id="eventMinute" class="form-select" required>
                                    <option value="00">00</option>
                                    <option value="15">15</option>
                                    <option value="30">30</option>
                                    <option value="45">45</option>
                                </select>
                            </div>
                        </div>
                        <input type="hidden" id="eventStart" value="">
                        <div class="form-text" id="eventDurationHint">Délka je vždy 60 minut.</div>
                    </div>

                    <div class="mb-2 d-none" id="eventDurationWrap">
                        <label for="eventDuration" class="form-label fw-semibold">Délka události</label>
                        <select id="eventDuration" class="form-select">
                            <option value="15">15 minut</option>
                            <option value="30">30 minut</option>
                            <option value="45">45 minut</option>
                            <option value="60" selected>60 minut</option>
                        </select>
                    </div>

                    <details class="event-advanced mt-3" id="eventAdvanced">
                    <summary><i class="fas fa-sliders me-2"></i>Další nastavení</summary>
                    <div class="event-advanced-body">
                    <div class="mb-3" id="eventSecondAthleteWrap">
                        <label for="eventSecondAthlete" class="form-label fw-semibold">Druhý sportovec</label>
                        <select id="eventSecondAthlete" class="form-select">
                            <option value="">-- Bez druhého sportovce --</option>
                            <?php foreach ($athletes as $a): ?>
                            <option value="<?= (int)$a['id'] ?>">
                                <?= h($a['last_name'] . ' ' . $a['first_name']) ?>
                            </option>
                            <?php endforeach; ?>
                        </select>
                        <div class="form-text">Pro párový trénink vyberte druhého účastníka.</div>
                    </div>

                    <div class="mb-3">
                        <label for="eventColor" class="form-label fw-semibold">Barva události</label>
                        <select id="eventColor" class="form-select">
                            <option value="blue">Modrá</option>
                            <option value="green" selected>Zelená</option>
                            <option value="red">Červená</option>
                            <option value="orange">Oranžová</option>
                            <option value="teal">Tyrkysová</option>
                            <option value="yellow">Žlutá</option>
                            <option value="purple">Fialová</option>
                            <option value="gray">Šedá</option>
                        </select>
                    </div>

                    <div>
                        <label for="eventRepeatMode" class="form-label fw-semibold">Opakování</label>
                        <select id="eventRepeatMode" class="form-select">
                            <option value="none">Neopakovat</option>
                            <option value="weekly_until_date">Každý týden do data</option>
                            <option value="weekly_end_of_next_month">Každý týden do konce příštího měsíce</option>
                            <option value="weekly_end_of_year">Každý týden do konce roku</option>
                        </select>
                    </div>

                    <div class="mt-2 d-none" id="eventRepeatUntilWrap">
                        <label for="eventRepeatUntil" class="form-label fw-semibold">Opakovat do</label>
                        <input type="date" id="eventRepeatUntil" class="form-control">
                    </div>

                    <div class="small text-muted mt-1" id="eventRepeatHint"></div>
                    <div class="small text-muted mt-1">
                        U jednorázové události lze opakování doplnit i dodatečně. Vytvoří se navazující termíny od tohoto data dál.
                    </div>

                    <div class="mt-3">
                        <div class="form-check form-switch mb-2">
                            <input class="form-check-input" type="checkbox" role="switch" id="eventIsMakeup">
                            <label class="form-check-label fw-semibold" for="eventIsMakeup">Náhradní termín</label>
                        </div>
                        <div class="small text-muted">Náhradu lze použít pouze ke konkrétnímu stornu v platné 14denní lhůtě.</div>
                    </div>

                    <div class="mt-3">
                        <div class="form-check form-switch mb-2">
                            <input class="form-check-input" type="checkbox" role="switch" id="eventIsFree">
                            <label class="form-check-label fw-semibold" for="eventIsFree">Trénink ZDARMA</label>
                        </div>
                        <div class="small text-muted">Trénink se nebude účtovat. V platbách a na účtence se zobrazí s cenou 0 Kč a poznámkou ZDARMA.</div>
                    </div>
                    </div>
                    </details>

                    <div class="alert alert-warning mt-3 mb-0 d-none" id="eventMakeupSuggestion">
                        <div class="fw-semibold mb-1"><i class="fas fa-circle-exclamation me-1"></i>Aktivní nárok na náhradu</div>
                        <div class="small" id="eventMakeupSuggestionText"></div>
                        <button type="button" class="btn btn-sm btn-outline-dark mt-2" id="eventUseMakeupBtn">
                            <i class="fas fa-check me-1"></i>Označit tento termín jako náhradu
                        </button>
                    </div>

                    </div>

                    <div id="lockFields" class="d-none">
                        <div class="form-check form-switch mb-3">
                            <input class="form-check-input" type="checkbox" role="switch" id="lockUnlockMode">
                            <label class="form-check-label fw-semibold" for="lockUnlockMode">Odemknout vybraný interval</label>
                        </div>

                        <div class="mb-3">
                            <label for="lockNoteInline" class="form-label fw-semibold">Poznámka (volitelně)</label>
                            <input type="text" id="lockNoteInline" class="form-control" maxlength="255" placeholder="Např. Mimo práci / dovolená / administrativa">
                        </div>

                        <div class="mb-3">
                            <label for="lockStartDate" class="form-label fw-semibold">Od</label>
                            <div class="row g-2">
                                <div class="col-6 col-sm-7">
                                    <input type="date" id="lockStartDate" class="form-control">
                                </div>
                                <div class="col-3 col-sm-3">
                                    <select id="lockStartHour" class="form-select"></select>
                                </div>
                                <div class="col-3 col-sm-2">
                                    <select id="lockStartMinute" class="form-select">
                                        <option value="00">00</option>
                                        <option value="15">15</option>
                                        <option value="30">30</option>
                                        <option value="45">45</option>
                                    </select>
                                </div>
                            </div>
                        </div>

                        <div class="mb-3">
                            <label for="lockDuration" class="form-label fw-semibold">Délka uzamčení</label>
                            <select id="lockDuration" class="form-select">
                                <option value="15">15 minut</option>
                                <option value="30">30 minut</option>
                                <option value="45">45 minut</option>
                                <option value="60" selected>60 minut</option>
                                <option value="custom">Vlastní (zadám „Do“)</option>
                            </select>
                        </div>

                        <div class="mb-2">
                            <label for="lockEndDate" class="form-label fw-semibold">Do</label>
                            <div class="row g-2">
                                <div class="col-6 col-sm-7">
                                    <input type="date" id="lockEndDate" class="form-control">
                                </div>
                                <div class="col-3 col-sm-3">
                                    <select id="lockEndHour" class="form-select"></select>
                                </div>
                                <div class="col-3 col-sm-2">
                                    <select id="lockEndMinute" class="form-select">
                                        <option value="00">00</option>
                                        <option value="15">15</option>
                                        <option value="30">30</option>
                                        <option value="45">45</option>
                                    </select>
                                </div>
                            </div>
                        </div>
                        <input type="hidden" id="lockRangeStart" value="">
                        <input type="hidden" id="lockRangeEnd" value="">

                        <div class="mt-3">
                            <label for="lockRepeatMode" class="form-label fw-semibold">Opakování uzamčení</label>
                            <select id="lockRepeatMode" class="form-select">
                                <option value="none">Neopakovat</option>
                                <option value="weekly_until_date">Každý týden do data</option>
                                <option value="weekly_end_of_next_month">Každý týden do konce příštího měsíce</option>
                                <option value="weekly_end_of_year">Každý týden do konce roku</option>
                            </select>
                        </div>

                        <div class="mt-2 d-none" id="lockRepeatUntilWrap">
                            <label for="lockRepeatUntil" class="form-label fw-semibold">Uzamykat do</label>
                            <input type="date" id="lockRepeatUntil" class="form-control">
                        </div>

                        <div class="small text-muted mt-1" id="lockRepeatHint"></div>
                    </div>

                    <div id="eventError" class="alert alert-danger py-2 px-3 mt-3 mb-0 d-none"></div>
                    <div id="paymentInfo" class="alert alert-success py-2 px-3 mt-3 mb-0 d-none"></div>
                    <div id="requestInfo" class="request-banner mt-3 d-none"></div>
                </div>
                <div class="modal-footer justify-content-between event-modal-actions">
                    <button type="button" class="btn btn-outline-danger me-auto d-none" id="deleteEventBtn">
                        <i class="fas fa-trash me-1"></i>Smazat
                    </button>
                    <button type="button" class="btn btn-success d-none" id="approveEventBtn">
                        <i class="fas fa-check me-1"></i>Schválit
                    </button>
                    <a href="#" class="btn btn-outline-primary d-none" id="eventAddToIosBtn" target="_blank" rel="noopener">
                        <i class="fas fa-mobile-screen-button me-1"></i>Přidat do iOS kalendáře
                    </a>
                    <button type="button" class="btn btn-secondary" data-bs-dismiss="modal">Zrušit</button>
                    <button type="submit" class="btn btn-warning fw-bold">
                        <i class="fas fa-save me-1"></i>Uložit
                    </button>
                </div>
            </form>
        </div>
    </div>
    <dialog id="lockDeleteChoice" class="border-0 rounded shadow p-0" aria-labelledby="lockDeleteChoiceTitle" aria-describedby="lockDeleteChoiceDescription">
        <form method="dialog">
            <div class="modal-header">
                <h5 class="modal-title" id="lockDeleteChoiceTitle">Smazat uzamčení</h5>
            </div>
            <div class="modal-body" id="lockDeleteChoiceDescription">
                Toto uzamčení se opakuje. Tlačítko OK smaže celé uzamčení včetně všech opakování. Tlačítko Pouze toto smaže uzamčení jen v tomto dni; ostatní týdny zůstanou uzamčené.
            </div>
            <div class="modal-footer">
                <button type="submit" class="btn btn-danger" value="series">OK</button>
                <button type="submit" class="btn btn-outline-danger" value="single">Pouze toto</button>
                <button type="submit" class="btn btn-secondary" value="cancel" autofocus>Zrušit</button>
            </div>
        </form>
    </dialog>
</div>

<script src="https://unpkg.com/@daypilot/daypilot-lite-javascript@5.6.0/daypilot-javascript.min.js"></script>
<script src="<?= BASE_URL ?>/assets/js/calendar-mobile-week.js?v=<?= (int)@filemtime(__DIR__ . '/assets/js/calendar-mobile-week.js') ?>"></script>
<script src="<?= BASE_URL ?>/assets/js/calendar-replacement-choice.js"></script>

<script>
document.addEventListener('DOMContentLoaded', () => {
    let csrfToken = <?= json_encode(csrfToken(), JSON_UNESCAPED_UNICODE) ?>;
    const calendarGrid = document.getElementById('calendarGrid');
    const weekRangeLabel = document.getElementById('weekRangeLabel');

    const eventModalEl = document.getElementById('eventModal');
    const eventModal = new bootstrap.Modal(eventModalEl);
    const lockDeleteChoice = document.getElementById('lockDeleteChoice');
    lockDeleteChoice.addEventListener('keydown', (event) => {
        if (event.key === 'Escape') event.stopPropagation();
    });
    const eventModalTitle = document.getElementById('eventModalTitle');
    const eventPreviewModalEl = document.getElementById('eventPreviewModal');
    const eventPreviewModal = new bootstrap.Modal(eventPreviewModalEl);
    const eventPreviewEditBtn = document.getElementById('eventPreviewEditBtn');
    let previewEvent = null;
    const calendarSlotModalEl = document.getElementById('calendarSlotModal');
    const calendarSlotModal = new bootstrap.Modal(calendarSlotModalEl);
    const calendarSlotAddEvent = document.getElementById('calendarSlotAddEvent');
    const calendarSlotAddLock = document.getElementById('calendarSlotAddLock');
    const calendarSlotEditLock = document.getElementById('calendarSlotEditLock');
    const calendarSlotUnlock = document.getElementById('calendarSlotUnlock');
    const calendarSlotButtons = [calendarSlotAddEvent, calendarSlotAddLock, calendarSlotEditLock, calendarSlotUnlock];
    let selectedCalendarSlot = null;

    const eventForm = document.getElementById('eventForm');
    const eventIdInput = document.getElementById('eventId');
    const lockIdInput = document.getElementById('lockId');
    const eventIsLockInput = document.getElementById('eventIsLock');
    const eventTrainingFields = document.getElementById('eventTrainingFields');
    const lockFields = document.getElementById('lockFields');
    const eventAthleteInput = document.getElementById('eventAthlete');
    const eventSecondAthleteInput = document.getElementById('eventSecondAthlete');
    const eventSecondAthleteWrap = document.getElementById('eventSecondAthleteWrap');
    const eventAdvanced = document.getElementById('eventAdvanced');
    const eventAthleteFields = document.getElementById('eventAthleteFields');
    const eventCustomTitleInput = document.getElementById('eventCustomTitle');
    const eventLocationModeInput = document.getElementById('eventLocationMode');
    const eventLocationInput = document.getElementById('eventLocation');
    const eventLocationHint = document.getElementById('eventLocationHint');
    const eventColorInput = document.getElementById('eventColor');
    const eventDateInput = document.getElementById('eventDate');
    const eventHourInput = document.getElementById('eventHour');
    const eventMinuteInput = document.getElementById('eventMinute');
    const eventStartInput = document.getElementById('eventStart');
    const eventDurationWrap = document.getElementById('eventDurationWrap');
    const eventDurationInput = document.getElementById('eventDuration');
    const eventDurationHint = document.getElementById('eventDurationHint');
    const eventRepeatModeInput = document.getElementById('eventRepeatMode');
    const eventRepeatUntilWrap = document.getElementById('eventRepeatUntilWrap');
    const eventRepeatUntilInput = document.getElementById('eventRepeatUntil');
    const eventRepeatHint = document.getElementById('eventRepeatHint');
    const eventIsMakeupInput = document.getElementById('eventIsMakeup');
    const eventIsFreeInput = document.getElementById('eventIsFree');
    const eventMakeupSuggestion = document.getElementById('eventMakeupSuggestion');
    const eventMakeupSuggestionText = document.getElementById('eventMakeupSuggestionText');
    const eventUseMakeupBtn = document.getElementById('eventUseMakeupBtn');
    const lockUnlockModeInput = document.getElementById('lockUnlockMode');
    const lockNoteInlineInput = document.getElementById('lockNoteInline');
    const lockStartDateInput = document.getElementById('lockStartDate');
    const lockStartHourInput = document.getElementById('lockStartHour');
    const lockStartMinuteInput = document.getElementById('lockStartMinute');
    const lockDurationInput = document.getElementById('lockDuration');
    const lockEndDateInput = document.getElementById('lockEndDate');
    const lockEndHourInput = document.getElementById('lockEndHour');
    const lockEndMinuteInput = document.getElementById('lockEndMinute');
    const lockRangeStartInput = document.getElementById('lockRangeStart');
    const lockRangeEndInput = document.getElementById('lockRangeEnd');
    const lockRepeatModeInput = document.getElementById('lockRepeatMode');
    const lockRepeatUntilWrap = document.getElementById('lockRepeatUntilWrap');
    const lockRepeatUntilInput = document.getElementById('lockRepeatUntil');
    const lockRepeatHint = document.getElementById('lockRepeatHint');
    const eventError = document.getElementById('eventError');
    const paymentInfo = document.getElementById('paymentInfo');
    const requestInfo = document.getElementById('requestInfo');
    const deleteEventBtn = document.getElementById('deleteEventBtn');
    const deleteAllLocksBtn = document.getElementById('deleteAllLocksBtn');
    const approveEventBtn = document.getElementById('approveEventBtn');
    const daypilotCalendarEl = document.getElementById('daypilotCalendar');
    window.TrainerCalendarMobileWeek.observeTitles(daypilotCalendarEl);
    const daypilotCard = document.getElementById('daypilotCard');
    const monthListMonthInput = document.getElementById('monthListMonth');
    const monthListBody = document.getElementById('monthListBody');
    const monthListEmpty = document.getElementById('monthListEmpty');
    const trainingStatusFilter = document.getElementById('trainingStatusFilter');
    const trainingAthleteFilter = document.getElementById('trainingAthleteFilter');
    const trainingYearFilter = document.getElementById('trainingYearFilter');
    const trainingMonthFilter = document.getElementById('trainingMonthFilter');
    const trainingMonthSelect = document.getElementById('trainingMonthSelect');
    const trainingAlertBadge = document.getElementById('trainingAlertBadge');
    const trainingTiles = document.getElementById('trainingTiles');
    let trainingMonth = String(new Date().getMonth() + 1).padStart(2, '0');
    const weekMonthJumpInput = document.getElementById('weekMonthJumpInput');
    const weekRangeJumpSelect = document.getElementById('weekRangeJumpSelect');
    const eventAddToIosBtn = document.getElementById('eventAddToIosBtn');
    const coachAppleCaldavActive = <?= !empty($coachAppleCaldavActive) ? 'true' : 'false' ?>;
    const eventModalSubmitBtn = eventForm ? eventForm.querySelector('button[type="submit"]') : null;
    const prevWeekBtn = document.getElementById('prevWeekBtn');
    const nextWeekBtn = document.getElementById('nextWeekBtn');
    const todayWeekBtn = document.getElementById('todayWeekBtn');
    const mobilePrevWeekBtn = document.getElementById('mobilePrevWeekBtn');
    const mobileNextWeekBtn = document.getElementById('mobileNextWeekBtn');
    const mobileTodayWeekBtn = document.getElementById('mobileTodayWeekBtn');
    const urlParams = new URLSearchParams(window.location.search);
    const focusDateParam = (urlParams.get('focus_date') || '').trim();
    let pendingFocusEventId = Number(urlParams.get('focus_event') || 0);
    let activeLockSeriesId = '';
    let weekDataRequestSeq = 0;
    let monthListRequestSeq = 0;
    let trainingTilesRequestSeq = 0;
    let navigationMonthValue = '';

    function setCalendarNavBusy(isBusy) {
        [
            prevWeekBtn,
            nextWeekBtn,
            todayWeekBtn,
            mobilePrevWeekBtn,
            mobileNextWeekBtn,
            mobileTodayWeekBtn,
            weekMonthJumpInput,
            weekRangeJumpSelect,
            monthListMonthInput,
        ].forEach((control) => {
            if (!control) {
                return;
            }
            control.disabled = isBusy;
        });
    }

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

    const czechDayShort = ['Po', 'Út', 'St', 'Čt', 'Pá', 'So', 'Ne'];
    const hourStart = 5;
    const hourEnd = 22;
    const calendarCompactMedia = window.matchMedia('(max-width: 991.98px)');
    let calendarCellHeight = calendarCompactMedia.matches ? 62 : 84;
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
    const titleTypeLabels = {
        training: 'Trénink',
        consultation: 'Konzultační hodina',
        other: 'Jiné',
        group_lesson: 'Skupinová lekce',
    };

    let currentWeekStart = getMonday(new Date());
    if (/^\d{4}-\d{2}-\d{2}$/.test(focusDateParam)) {
        const focusDate = new Date(`${focusDateParam}T00:00:00`);
        if (!Number.isNaN(focusDate.getTime())) {
            currentWeekStart = getMonday(focusDate);
        }
    }
    navigationMonthValue = `${currentWeekStart.getFullYear()}-${String(currentWeekStart.getMonth() + 1).padStart(2, '0')}`;
    let events = [];
    let locks = [];
    let dayPilotCalendar = null;
    calendarCompactMedia.addEventListener('change', () => {
        calendarCellHeight = calendarCompactMedia.matches ? 62 : 84;
        if (dayPilotCalendar) renderDayPilotCalendar();
    });
    let currentTimeSlotKey = '';
    let activeEvent = null;
    let rescheduleOriginEventIds = new Set();
    let currentMakeupSuggestion = null;
    const makeupSuggestionCache = new Map();

    function normalizeColorKey(colorKey) {
        if (typeof colorKey !== 'string') {
            return 'green';
        }
        return Object.prototype.hasOwnProperty.call(eventColorSchemes, colorKey) ? colorKey : 'green';
    }

    function getEventColorScheme(event) {
        if ((event.approval_status || 'approved') === 'pending') {
            return { backColor: '#f97316', barColor: '#ea580c', fontColor: '#ffffff' };
        }

        const isPairedTraining = Number(event.athlete_id || 0) > 0 && Number(event.second_athlete_id || 0) > 0;
        const isSingleAthleteTraining = Number(event.athlete_id || 0) > 0 && Number(event.second_athlete_id || 0) === 0;

        if (isPairedTraining) {
            return eventColorSchemes.blue;
        }

        if (isSingleAthleteTraining) {
            return eventColorSchemes.green;
        }

        return eventColorSchemes[normalizeColorKey(event.color_key)];
    }

    function isRescheduleRequestEvent(event) {
        if (!event) {
            return false;
        }
        const seriesId = String(event.series_id || '').trim();
        return /^reschedule:\d+$/.test(seriesId);
    }

    function getRescheduleSourceEventId(event) {
        if (!event) {
            return 0;
        }
        const seriesId = String(event.series_id || '').trim();
        const match = seriesId.match(/^reschedule:(\d+)$/);
        return match ? Number(match[1] || 0) : 0;
    }

    function getRescheduleRequestForOrigin(event) {
        const sourceEventId = Number(event?.id || 0);
        if (sourceEventId <= 0) {
            return null;
        }

        if (Number(event.reschedule_request_id || 0) > 0) {
            return {
                id: Number(event.reschedule_request_id),
                starts_at: event.reschedule_request_starts_at,
                ends_at: event.reschedule_request_ends_at,
            };
        }

        return events.find((candidate) => (
            (candidate.approval_status || 'approved') === 'pending'
            && isRescheduleRequestEvent(candidate)
            && getRescheduleSourceEventId(candidate) === sourceEventId
        )) || null;
    }

    function getRescheduleTargetLabel(event) {
        const request = getRescheduleRequestForOrigin(event);
        if (!request) {
            return '';
        }

        const targetDate = fromSqlDateTime(request.starts_at);
        return `Změna na ${formatDateCs(targetDate)} ${formatTimeCs(targetDate)}`;
    }

    function rebuildRescheduleOriginEventIds() {
        const next = new Set();

        events.forEach((event) => {
            const isPending = (event.approval_status || 'approved') === 'pending';
            const requestedByAthleteId = Number(event.requested_by_athlete_id || 0);
            if (!isPending || requestedByAthleteId <= 0) {
                return;
            }

            const sourceEventId = getRescheduleSourceEventId(event);
            if (sourceEventId > 0) {
                next.add(sourceEventId);
            }
        });

        rescheduleOriginEventIds = next;
    }

    function isRescheduleOriginEvent(event) {
        if (!event) {
            return false;
        }

        if ((event.approval_status || 'approved') !== 'approved') {
            return false;
        }

        const eventId = Number(event.id || 0);
        if (eventId <= 0) {
            return false;
        }

        return rescheduleOriginEventIds.has(eventId) || Number(event.reschedule_request_id || 0) > 0;
    }

    function getEventStatusMeta(event) {
        if ((event.approval_status || 'approved') === 'pending') {
            return {
                label: isRescheduleRequestEvent(event) ? 'Žádost o změnu' : 'Ke schválení',
                className: 'pending',
            };
        }

        if (isRescheduleOriginEvent(event)) {
            return {
                label: 'Čeká na změnu',
                className: 'reschedule-origin',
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

    function toMonthKey(date) {
        const y = date.getFullYear();
        const m = String(date.getMonth() + 1).padStart(2, '0');
        return `${y}-${m}`;
    }

    function toDateTimeInputValue(date) {
        const y = date.getFullYear();
        const m = String(date.getMonth() + 1).padStart(2, '0');
        const d = String(date.getDate()).padStart(2, '0');
        const h = String(date.getHours()).padStart(2, '0');
        const min = String(date.getMinutes()).padStart(2, '0');
        return `${y}-${m}-${d}T${h}:${min}`;
    }

    function toDateTimeSecondsValue(date) {
        const y = date.getFullYear();
        const m = String(date.getMonth() + 1).padStart(2, '0');
        const d = String(date.getDate()).padStart(2, '0');
        const h = String(date.getHours()).padStart(2, '0');
        const min = String(date.getMinutes()).padStart(2, '0');
        return `${y}-${m}-${d}T${h}:${min}:00`;
    }

    function dayPilotDateToJs(value) {
        if (!value) {
            return null;
        }
        const raw = typeof value.toString === 'function' ? value.toString() : String(value);
        return new Date(raw.replace(' ', 'T'));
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

    function isRangeLocked(start, end) {
        return locks.some((lock) => {
            const lockStart = fromSqlDateTime(lock.starts_at);
            const lockEnd = fromSqlDateTime(lock.ends_at);
            return lockStart < end && lockEnd > start;
        });
    }

    function toDayPilotEvent(event) {
        const startDate = fromSqlDateTime(event.starts_at);
        const endDate = fromSqlDateTime(event.ends_at);
        const title = getEventTitle(event);
        const timeLabel = `${formatTimeCs(startDate)} - ${formatTimeCs(endDate)}`;
        const athleteLabel = getEventAthletesLabel(event);
        const athleteNames = athleteLabel ? athleteLabel.split(' + ') : [];
        const isPairedTraining = athleteNames.length === 2;
        const place = event.location ? `\nMísto: ${event.location}` : '';
        const time = `\nČas: ${formatTimeCs(startDate)} - ${formatTimeCs(endDate)}`;
        const color = getEventColorScheme(event);
        const statusMeta = getEventStatusMeta(event);
        const rescheduleTargetLabel = getRescheduleTargetLabel(event);
        const replacementSourceStart = event.replacement_for_starts_at
            ? fromSqlDateTime(event.replacement_for_starts_at)
            : null;
        const replacementLabel = replacementSourceStart
            ? `Náhrada za ${formatDateCs(replacementSourceStart)}`
            : '';
        const athleteInfo = athleteLabel && title !== athleteLabel ? `\nSportovci: ${athleteLabel}` : '';
        const statusLine = statusMeta.label ? `\nStav: ${statusMeta.label}` : '';
        const rescheduleLine = rescheduleTargetLabel ? `\n${rescheduleTargetLabel}` : '';
        const paymentPaid = String(event.payment_status || '') === 'paid';
        const paymentLabel = paymentPaid ? 'Uhrazeno' : '';
        const detailLine = [timeLabel, event.location || '', statusMeta.label, replacementLabel, rescheduleTargetLabel, paymentLabel].filter(Boolean).join(' | ');
        const badgeHtml = [
            statusMeta.label ? `<span class="badge text-bg-warning text-dark me-1">${escapeHtml(statusMeta.label)}</span>` : '',
            replacementLabel ? `<span class="badge text-bg-info me-1">${escapeHtml(replacementLabel)}</span>` : '',
            paymentPaid ? '<span class="badge bg-success">Uhrazeno</span>' : '',
        ].filter(Boolean).join(' ');
        const syncBadgeHtml = getIcloudSyncBadgeHtml(event);

        return {
            id: String(event.id),
            text: isPairedTraining
                ? [athleteLabel || 'Párový trénink', event.location || 'Bez místa', timeLabel, statusMeta.label, replacementLabel, paymentLabel].filter(Boolean).join('\n')
                : [title, event.location || 'Bez místa', detailLine].filter(Boolean).join('\n'),
            html: isPairedTraining
                ? `<div style="display:grid;grid-template-columns:1fr 1fr;column-gap:8px;font-weight:700;line-height:1.1;font-size:12px;margin-bottom:4px;"><div><span class="calendar-event-title">${window.TrainerCalendarMobileWeek.titleHtml(athleteNames[0], escapeHtml)}</span></div><div style="text-align:right;"><span class="calendar-event-title">${window.TrainerCalendarMobileWeek.titleHtml(athleteNames[1], escapeHtml)}</span></div></div><div style="display:flex;align-items:center;justify-content:center;font-weight:600;line-height:1.2;">${syncBadgeHtml}<span>${escapeHtml(event.location || 'Bez místa')}</span></div><div style="text-align:center;font-weight:600;line-height:1.2;">${escapeHtml(timeLabel)}</div><div style="text-align:center;line-height:1.1;margin-top:3px;">${badgeHtml}</div>`
                : `<div style="display:flex;align-items:center;font-weight:700;line-height:1.15;font-size:12px;">${syncBadgeHtml}<span class="calendar-event-title">${window.TrainerCalendarMobileWeek.titleHtml(title, escapeHtml)}</span></div><div style="font-size:11px;line-height:1.15;margin-top:2px;">${escapeHtml(event.location || 'Bez místa')}</div><div style="font-size:11px;line-height:1.15;margin-top:2px;">${escapeHtml(timeLabel)}</div><div style="margin-top:3px;">${badgeHtml}</div>`,
            toolTip: `${title}${time}${place}${athleteInfo}${statusLine}${replacementSourceStart ? `\nNáhrada za ${formatDateCs(replacementSourceStart)} v ${formatTimeCs(replacementSourceStart)}` : ''}${rescheduleLine}${paymentLabel ? `\nStav úhrady: ${paymentLabel}` : ''}${event.is_caldav_synced ? '\nSynchronizováno do iCloud' : ''}`,
            start: toDateTimeSecondsValue(startDate),
            end: toDateTimeSecondsValue(endDate),
            backColor: color.backColor,
            barColor: color.barColor,
            fontColor: color.fontColor,
            cssClass: [
                statusMeta.className === 'pending' ? 'coach-calendar-pending' : '',
                statusMeta.className === 'reschedule-origin' ? 'coach-calendar-reschedule-origin' : '',
                isPairedTraining ? 'coach-calendar-paired' : '',
                event.is_foreign ? 'calendar-mobile-busy' : '',
            ].filter(Boolean).join(' '),
        };
    }

    function getSelectedEventTitleType() {
        return document.querySelector('input[name="eventTitleType"]:checked')?.value || 'training';
    }

    function titleTypeAllowsCustomDuration(type) {
        return type === 'consultation' || type === 'other';
    }

    function getSelectedEventDuration() {
        if (!titleTypeAllowsCustomDuration(getSelectedEventTitleType())) {
            return 60;
        }
        const value = Number(eventDurationInput?.value || 60);
        return [15, 30, 45, 60].includes(value) ? value : 60;
    }

    function setEventDurationFromEvent(event) {
        if (!eventDurationInput) {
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
        eventDurationInput.value = String(duration);
    }

    function setSelectedEventTitleType(type) {
        const target = document.querySelector(`input[name="eventTitleType"][value="${type}"]`) || document.querySelector('input[name="eventTitleType"][value="training"]');
        if (target) {
            target.checked = true;
        }
    }

    function inferTitleTypeFromEvent(event) {
        const storedTitleType = String(event?.title_type || '');
        if (Object.prototype.hasOwnProperty.call(titleTypeLabels, storedTitleType)) {
            return storedTitleType;
        }

        const normalizedTitle = String(event?.custom_title || '').trim().toLowerCase();
        if (normalizedTitle === titleTypeLabels.consultation.toLowerCase()) {
            return 'consultation';
        }
        if (normalizedTitle === titleTypeLabels.other.toLowerCase()) {
            return 'other';
        }
        if (
            normalizedTitle === titleTypeLabels.group_lesson.toLowerCase()
            || (Number(event?.athlete_id || 0) === 0 && Number(event?.second_athlete_id || 0) === 0 && normalizedTitle !== '')
        ) {
            return 'group_lesson';
        }
        return 'training';
    }

    function updateEventLocationHint() {
        const selectedOption = eventLocationModeInput.options[eventLocationModeInput.selectedIndex] || null;

        if (!selectedOption || eventLocationModeInput.value === 'custom') {
            eventLocationHint.textContent = 'Můžete napsat vlastní místo nebo vybrat ze sportovišť.';
            return;
        }

        const address = selectedOption.dataset.address || '';
        const note = selectedOption.dataset.note || '';
        const parts = [];

        if (address) parts.push(address);
        if (note) parts.push(note);

        eventLocationHint.textContent = parts.length ? parts.join(' • ') : 'Místo je načtené ze sportovišť.';
    }

    function syncSecondAthleteOptions() {
        const primaryValue = eventAthleteInput.value;
        Array.from(eventSecondAthleteInput.options).forEach((option) => {
            if (!option.value) {
                option.disabled = false;
                return;
            }
            option.disabled = option.value === primaryValue;
        });

        if (eventSecondAthleteInput.value && eventSecondAthleteInput.value === primaryValue) {
            eventSecondAthleteInput.value = '';
        }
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
        };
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

    function normalizeEventStartInputToQuarterHour() {
        if (!eventStartInput.value) {
            return;
        }

        const parsed = new Date(eventStartInput.value);
        if (Number.isNaN(parsed.getTime())) {
            return;
        }

        eventStartInput.value = toDateTimeInputValue(snapDateToQuarterHour(parsed));
    }

    function populateEventHourOptions() {
        eventHourInput.innerHTML = '';
        for (let hour = hourStart; hour < hourEnd; hour++) {
            const value = String(hour).padStart(2, '0');
            const option = document.createElement('option');
            option.value = value;
            option.textContent = value;
            eventHourInput.appendChild(option);
        }
    }

    function populateLockHourOptions(targetSelect) {
        targetSelect.innerHTML = '';
        for (let hour = 0; hour < 24; hour++) {
            const value = String(hour).padStart(2, '0');
            const option = document.createElement('option');
            option.value = value;
            option.textContent = value;
            targetSelect.appendChild(option);
        }
    }

    function syncEventStartFromControls() {
        const date = eventDateInput.value;
        const hour = eventHourInput.value;
        const minute = eventMinuteInput.value;

        if (!date || !hour || !minute) {
            eventStartInput.value = '';
            return;
        }

        eventStartInput.value = `${date}T${hour}:${minute}`;
    }

    function setEventStartControls(date) {
        const snapped = snapDateToQuarterHour(date);
        const minute = String(snapped.getMinutes()).padStart(2, '0');

        eventDateInput.value = toDateKey(snapped);
        eventHourInput.value = String(snapped.getHours()).padStart(2, '0');
        eventMinuteInput.value = ['00', '15', '30', '45'].includes(minute) ? minute : '00';

        syncEventStartFromControls();
    }

    function syncLockRangeFromControls() {
        const startDate = lockStartDateInput.value;
        const startHour = lockStartHourInput.value;
        const startMinute = lockStartMinuteInput.value;
        const endDate = lockEndDateInput.value;
        const endHour = lockEndHourInput.value;
        const endMinute = lockEndMinuteInput.value;

        if (!startDate || !startHour || !startMinute) {
            lockRangeStartInput.value = '';
        } else {
            lockRangeStartInput.value = `${startDate}T${startHour}:${startMinute}`;
        }

        if (!endDate || !endHour || !endMinute) {
            lockRangeEndInput.value = '';
        } else {
            lockRangeEndInput.value = `${endDate}T${endHour}:${endMinute}`;
        }
    }

    function updateLockDurationFromControls() {
        if (!lockDurationInput) {
            return;
        }
        const start = lockRangeStartInput.value ? new Date(lockRangeStartInput.value) : null;
        const end = lockRangeEndInput.value ? new Date(lockRangeEndInput.value) : null;
        if (!start || !end || Number.isNaN(start.getTime()) || Number.isNaN(end.getTime())) {
            lockDurationInput.value = 'custom';
            return;
        }
        const diff = Math.round((end - start) / 60000);
        lockDurationInput.value = [15, 30, 45, 60].includes(diff) ? String(diff) : 'custom';
    }

    function applyLockDurationToEnd() {
        if (!lockDurationInput || lockDurationInput.value === 'custom') {
            return;
        }
        syncLockRangeFromControls();
        if (!lockRangeStartInput.value) {
            return;
        }
        const start = new Date(lockRangeStartInput.value);
        if (Number.isNaN(start.getTime())) {
            return;
        }
        const end = new Date(start.getTime() + Number(lockDurationInput.value) * 60000);
        lockEndDateInput.value = toDateKey(end);
        lockEndHourInput.value = String(end.getHours()).padStart(2, '0');
        lockEndMinuteInput.value = String(end.getMinutes()).padStart(2, '0');
        syncLockRangeFromControls();
    }

    function setLockRangeControls(startDate, endDate) {
        const snappedStart = snapDateToQuarterHour(startDate);
        let snappedEnd = snapDateToQuarterHour(endDate);

        if (snappedEnd <= snappedStart) {
            snappedEnd = new Date(snappedStart);
            snappedEnd.setMinutes(snappedEnd.getMinutes() + 60);
        }

        lockStartDateInput.value = toDateKey(snappedStart);
        lockStartHourInput.value = String(snappedStart.getHours()).padStart(2, '0');
        lockStartMinuteInput.value = String(snappedStart.getMinutes()).padStart(2, '0');

        lockEndDateInput.value = toDateKey(snappedEnd);
        lockEndHourInput.value = String(snappedEnd.getHours()).padStart(2, '0');
        lockEndMinuteInput.value = String(snappedEnd.getMinutes()).padStart(2, '0');

        if (!['00', '15', '30', '45'].includes(lockStartMinuteInput.value)) {
            lockStartMinuteInput.value = '00';
        }
        if (!['00', '15', '30', '45'].includes(lockEndMinuteInput.value)) {
            lockEndMinuteInput.value = '00';
        }

        syncLockRangeFromControls();
        updateLockDurationFromControls();
    }

    function setRepeatControlsEnabled(enabled) {
        eventRepeatModeInput.disabled = !enabled;
        eventRepeatUntilInput.disabled = !enabled;
    }

    function updateRepeatControls() {
        const mode = eventRepeatModeInput.value;
        const showUntilDate = mode === 'weekly_until_date' && !eventRepeatModeInput.disabled;

        eventRepeatUntilWrap.classList.toggle('d-none', !showUntilDate);

        if (eventRepeatModeInput.disabled) {
            eventRepeatHint.textContent = 'Tuto událost už nelze převést na nové opakování (je součástí série).';
        } else if (mode === 'none') {
            eventRepeatHint.textContent = '';
        } else {
            eventRepeatHint.textContent = 'Vytvoří se samostatné události, které můžete později mazat po jedné nebo od určitého data dál.';
        }
    }

    function clearMakeupSuggestion() {
        currentMakeupSuggestion = null;
        eventMakeupSuggestion.classList.add('d-none');
        eventMakeupSuggestionText.textContent = '';
        eventUseMakeupBtn.classList.add('d-none');
    }

    function getSelectedStartMonth() {
        const date = eventDateInput.value;
        if (!date) {
            return '';
        }
        const parsed = new Date(`${date}T00:00`);
        if (Number.isNaN(parsed.getTime())) {
            return '';
        }
        return toMonthKey(parsed);
    }

    function renderMakeupSuggestion(payload) {
        if (!payload || !payload.success || !payload.has_required_replacement) {
            clearMakeupSuggestion();
            return;
        }

        currentMakeupSuggestion = payload;
        const deadline = payload.required_replacement_deadline_at
            ? new Date(String(payload.required_replacement_deadline_at).replace(' ', 'T')).toLocaleDateString('cs-CZ')
            : '';
        eventMakeupSuggestionText.textContent = `Sportovec má aktivní storno s nárokem na náhradu${deadline ? ` do ${deadline}` : ''}. Tento termín můžete přiřadit jako náhradu.`;
        eventMakeupSuggestion.classList.remove('d-none');
        eventUseMakeupBtn.classList.toggle('d-none', eventIsMakeupInput.checked);
    }

    async function refreshMakeupSuggestion() {
        const isNewEvent = !eventIdInput.value;
        const isLockMode = eventIsLockInput.checked;
        const athleteId = eventAthleteInput.value ? Number(eventAthleteInput.value) : 0;
        const startsAt = eventStartInput.value;

        if (!isNewEvent || isLockMode || athleteId <= 0 || !startsAt) {
            clearMakeupSuggestion();
            return;
        }

        const monthKey = getSelectedStartMonth();
        if (!monthKey) {
            clearMakeupSuggestion();
            return;
        }

        const cacheKey = `${athleteId}|${monthKey}`;
        if (makeupSuggestionCache.has(cacheKey)) {
            renderMakeupSuggestion(makeupSuggestionCache.get(cacheKey));
            return;
        }

        const payload = await fetchJson('<?= BASE_URL ?>/api/calendar_makeup_hint.php', {
            method: 'POST',
            headers: { 'Content-Type': 'application/json' },
            credentials: 'same-origin',
            body: JSON.stringify({
                csrf_token: csrfToken,
                athlete_id: athleteId,
                starts_at: startsAt,
            }),
        });

        if (!payload.success) {
            clearMakeupSuggestion();
            return;
        }

        makeupSuggestionCache.set(cacheKey, payload);
        renderMakeupSuggestion(payload);
    }

    function updateLockRepeatControls() {
        const mode = lockRepeatModeInput.value;
        const unlockMode = lockUnlockModeInput.checked;
        const showUntilDate = mode === 'weekly_until_date' && !unlockMode;

        lockRepeatUntilWrap.classList.toggle('d-none', !showUntilDate);
        lockRepeatModeInput.disabled = unlockMode;
        lockRepeatUntilInput.disabled = unlockMode;

        if (unlockMode) {
            lockRepeatHint.textContent = 'Odemknutí se provede jen pro zadaný interval.';
            lockRepeatUntilInput.value = '';
            return;
        }

        if (mode === 'none') {
            lockRepeatHint.textContent = '';
        } else {
            lockRepeatHint.textContent = 'Uzamčení se uloží po týdnech až do zvoleného termínu.';
        }
    }

    function updateModeUI() {
        const lockMode = eventIsLockInput.checked;
        const selectedType = getSelectedEventTitleType();
        const isGroupLesson = selectedType === 'group_lesson';

        [eventDateInput, eventHourInput, eventMinuteInput].forEach((control) => {
            control.required = !lockMode;
        });

        eventTrainingFields.classList.toggle('d-none', lockMode);
        lockFields.classList.toggle('d-none', !lockMode);

        const canChooseDuration = !lockMode && titleTypeAllowsCustomDuration(selectedType);
        if (eventDurationWrap) {
            eventDurationWrap.classList.toggle('d-none', !canChooseDuration);
        }
        if (eventDurationHint) {
            eventDurationHint.classList.toggle('d-none', lockMode || canChooseDuration);
        }
        if (!canChooseDuration && eventDurationInput) {
            eventDurationInput.value = '60';
        }

        if (eventAthleteFields) {
            eventAthleteFields.classList.toggle('d-none', lockMode || isGroupLesson);
        }
        if (eventSecondAthleteWrap) {
            eventSecondAthleteWrap.classList.toggle('d-none', lockMode || isGroupLesson);
        }

        if (!lockMode && isGroupLesson) {
            eventAthleteInput.value = '';
            eventSecondAthleteInput.value = '';
            eventIsMakeupInput.checked = false;
        }

        if (lockMode) {
            eventModalTitle.innerHTML = '<i class="fas fa-lock me-2 text-warning"></i>Uzamčení času';
            deleteEventBtn.innerHTML = '<i class="fas fa-trash me-1"></i>Smazat uzamčení';
            clearMakeupSuggestion();
        } else {
            eventModalTitle.innerHTML = '<i class="fas fa-calendar-plus me-2 text-warning"></i>Trénink';
            deleteEventBtn.innerHTML = '<i class="fas fa-trash me-1"></i>Smazat';
            lockUnlockModeInput.checked = false;
        }

        updateLockRepeatControls();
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
                eventMoveHandling: 'Disabled',
                eventResizeHandling: 'Disabled',
                eventDeleteHandling: 'Disabled',
                timeRangeSelectedHandling: 'JavaScript',
                onTimeRangeSelected: (args) => {
                    const rangeStart = dayPilotDateToJs(args.start);
                    const rangeEnd = dayPilotDateToJs(args.end);
                    dayPilotCalendar.clearSelection();

                    if (!rangeStart || !rangeEnd) {
                        return;
                    }

                    openCalendarRange(rangeStart, rangeEnd, isRangeLocked(rangeStart, rangeEnd));
                },
                onEventClick: (args) => {
                    const clickedId = String(args.e.id());
                    if (clickedId.startsWith('lock-')) {
                        const lockId = Number(clickedId.replace('lock-', ''));
                        const lock = locks.find((item) => Number(item.id) === lockId);
                        if (lock) {
                            openCalendarLock(lock);
                        }
                        return;
                    }

                    const event = events.find((item) => String(item.id) === clickedId);
                    if (event) {
                        openCalendarEvent(event);
                    }
                },
                onBeforeCellRender: (args) => {
                    const now = DayPilot.Date.now();
                    const today = now.getDatePart().toString();
                    const isToday = args.cell.start.getDatePart().toString() === today;
                    const start = dayPilotDateToJs(args.cell.start);
                    const end = dayPilotDateToJs(args.cell.end);
                    const isLocked = start && end && isRangeLocked(start, end);
                    const dayKey = args.cell.start.getDatePart().toString().slice(0, 10);
                    const classes = [];
                    if (isToday) {
                        classes.push('trainerapp-today-cell');
                        if (!isLocked) {
                            args.cell.properties.backColor = '#fff1d6';
                        }
                    } else if (!isLocked && getCzechHolidayName(dayKey)) {
                        args.cell.properties.backColor = '#fdecec';
                    }
                    if (start && start.getHours() === new Date().getHours()) {
                        classes.push('trainerapp-current-time-cell');
                    }
                    if (isLocked) {
                        args.cell.properties.backColor = '#e5e7eb';
                    }
                    if (classes.length) {
                        args.cell.properties.cssClass = classes.join(' ');
                    }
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
                open: () => openCalendarEvent(event),
            })),
            ...locks.map((lock) => ({
                start: fromSqlDateTime(lock.starts_at),
                end: fromSqlDateTime(lock.ends_at),
                label: lock.note ? `Uzamčeno · ${lock.note}` : 'Uzamčeno',
                open: () => openCalendarLock(lock),
            })),
        ], formatDateCs, formatTimeCs);
        const now = new Date();
        currentTimeSlotKey = `${toDateKey(now)}-${now.getHours()}`;
        daypilotCalendarEl.style.setProperty('--trainer-current-time-offset', `${calendarCellHeight * now.getMinutes() / 60}px`);
        if (calendarGrid && calendarGrid.closest('.card')) {
            calendarGrid.closest('.card').classList.add('d-none');
        }
        if (daypilotCard) {
            daypilotCard.classList.remove('d-none');
        }

        return true;
    }

    function fromSqlDateTime(sqlDateTime) {
        return new Date(sqlDateTime.replace(' ', 'T'));
    }

    function formatDateCs(date) {
        return new Intl.DateTimeFormat('cs-CZ', { day: '2-digit', month: '2-digit', year: 'numeric' }).format(date);
    }

    function formatTimeCs(date) {
        return new Intl.DateTimeFormat('cs-CZ', { hour: '2-digit', minute: '2-digit' }).format(date);
    }

    function showError(el, text) {
        el.textContent = text;
        el.classList.remove('d-none');
    }

    function clearError(el) {
        el.textContent = '';
        el.classList.add('d-none');
    }

    function setWeekRangeLabel() {
        const end = addDays(currentWeekStart, 6);
        weekRangeLabel.textContent = `${formatDateCs(currentWeekStart)} - ${formatDateCs(end)}`;
    }

    function isSlotLocked(slotStart) {
        const slotEnd = new Date(slotStart);
        slotEnd.setHours(slotEnd.getHours() + 1);
        return locks.some((lock) => {
            const lockStart = fromSqlDateTime(lock.starts_at);
            const lockEnd = fromSqlDateTime(lock.ends_at);
            return lockStart < slotEnd && lockEnd > slotStart;
        });
    }

    function getEventsForSlot(slotStart) {
        const slotStartMs = slotStart.getTime();
        return events.filter((event) => {
            const start = fromSqlDateTime(event.starts_at);
            return start.getTime() === slotStartMs;
        });
    }

    function getEventAthletesLabel(event) {
        const names = [];
        if (event.athlete_id && event.first_name && event.last_name) {
            names.push(`${event.last_name} ${event.first_name}`);
        }
        if (event.second_athlete_id && event.second_first_name && event.second_last_name) {
            names.push(`${event.second_last_name} ${event.second_first_name}`);
        }
        return names.join(' + ');
    }

    function getEventTitle(event) {
        if (event.is_foreign) {
            return 'Obsazeno';
        }

        if (event.second_athlete_id) {
            return getEventAthletesLabel(event) || 'Párový trénink';
        }

        const athletesLabel = getEventAthletesLabel(event);
        if (athletesLabel) {
            return athletesLabel;
        }

        if (event.custom_title) {
            return event.custom_title;
        }
        return 'Trénink';
    }

    function renderCalendar() {
        setWeekRangeLabel();

        if (renderDayPilotCalendar()) {
            return;
        }

        const dayDates = Array.from({ length: 7 }, (_, i) => addDays(currentWeekStart, i));

        const thead = document.createElement('thead');
        const headRow = document.createElement('tr');

        const headTime = document.createElement('th');
        headTime.className = 'time-col';
        headTime.textContent = 'Čas';
        headRow.appendChild(headTime);

        dayDates.forEach((dayDate, idx) => {
            const th = document.createElement('th');
            const headHoliday = getCzechHolidayName(toDateKey(dayDate));
            if (toDateKey(dayDate) === toDateKey(new Date())) {
                th.classList.add('trainerapp-today-header');
            } else if (headHoliday) {
                th.classList.add('trainerapp-holiday-header');
            }
            if (headHoliday) {
                th.title = headHoliday;
            }
            th.innerHTML = `<span class="day-name">${czechDayShort[idx]}</span><span class="day-date">${formatDateCs(dayDate)}</span>${headHoliday ? '<span class="trainerapp-holiday-label">Svátek</span>' : ''}`;
            headRow.appendChild(th);
        });
        thead.appendChild(headRow);

        const tbody = document.createElement('tbody');

        for (let hour = hourStart; hour < hourEnd; hour++) {
            const tr = document.createElement('tr');

            const timeTd = document.createElement('td');
            timeTd.className = 'time-col';
            timeTd.textContent = `${String(hour).padStart(2, '0')}:00`;
            tr.appendChild(timeTd);

            dayDates.forEach((dayDate) => {
                const slotStart = new Date(dayDate);
                slotStart.setHours(hour, 0, 0, 0);

                const td = document.createElement('td');
                td.className = 'slot-cell';
                td.dataset.slot = toDateTimeInputValue(slotStart);
                if (toDateKey(slotStart) === toDateKey(new Date())) {
                    td.classList.add('trainerapp-today-cell');
                } else if (getCzechHolidayName(toDateKey(slotStart))) {
                    td.classList.add('trainerapp-holiday-cell');
                }

                const locked = isSlotLocked(slotStart);
                if (locked) {
                    td.classList.add('is-locked');
                }

                const slotEvents = getEventsForSlot(slotStart);
                if (slotEvents.length > 0) {
                    slotEvents.forEach((event) => {
                        const btn = document.createElement('button');
                        btn.type = 'button';
                        btn.className = 'slot-event';
                        const color = getEventColorScheme(event);
                        const statusMeta = getEventStatusMeta(event);
                        btn.style.background = color.backColor;
                        btn.style.borderColor = color.barColor;
                        btn.style.color = color.fontColor;
                        if (statusMeta.className) {
                            btn.classList.add(statusMeta.className);
                        }
                        
                        const eventStart = fromSqlDateTime(event.starts_at);
                        const eventEnd = fromSqlDateTime(event.ends_at);
                        
                        // Formát času s minutami
                        const startTime = eventStart.toLocaleTimeString('cs-CZ', { hour: '2-digit', minute: '2-digit' });
                        const endTime = eventEnd.toLocaleTimeString('cs-CZ', { hour: '2-digit', minute: '2-digit' });
                        
                        const title = getEventTitle(event);
                        const athletesLabel = getEventAthletesLabel(event);
                        const athleteNames = athletesLabel ? athletesLabel.split(' + ') : [];
                        const isPairedTraining = athleteNames.length === 2;
                        const statusSuffix = statusMeta.label ? ` • ${statusMeta.label}` : '';
                        const paymentPaid = String(event.payment_status || '') === 'paid';
                        const paymentSuffix = paymentPaid ? ' • Uhrazeno' : '';
                        const locationLine = event.location ? `<span class="where">${escapeHtml(event.location)}</span>` : '<span class="where">Bez místa</span>';
                        const syncMark = getIcloudSyncBadgeHtml(event, true);
                        if (isPairedTraining) {
                            btn.classList.add('paired');
                            btn.innerHTML = `<span class="paired-names"><span class="name-col">${escapeHtml(athleteNames[0])}</span><span class="name-col">${escapeHtml(athleteNames[1])}</span></span>${locationLine}<span class="time">${startTime}-${endTime}${paymentSuffix}</span>${syncMark}`;
                        } else {
                            btn.innerHTML = `<div class="fw-semibold">${syncMark}${escapeHtml(title)}${statusSuffix}</div>${locationLine}<span class="time">${startTime}-${endTime}${paymentSuffix}</span>`;
                        }
                        btn.addEventListener('click', (e) => {
                            e.stopPropagation();
                            openCalendarEvent(event);
                        });
                        td.appendChild(btn);
                    });
                } else if (locked) {
                    const lockInfo = document.createElement('div');
                    lockInfo.className = 'slot-add-hint';
                    lockInfo.textContent = 'Uzamčeno';
                    td.appendChild(lockInfo);
                } else {
                    const hint = document.createElement('div');
                    hint.className = 'slot-add-hint';
                    hint.innerHTML = '<i class="fas fa-plus"></i>';
                    td.appendChild(hint);
                }

                td.addEventListener('click', () => {
                    const slotEnd = new Date(slotStart);
                    slotEnd.setHours(slotEnd.getHours() + 1);
                    openCalendarRange(slotStart, slotEnd, locked);
                });

                tr.appendChild(td);
            });

            tbody.appendChild(tr);
        }

        calendarGrid.innerHTML = '';
        calendarGrid.appendChild(thead);
        calendarGrid.appendChild(tbody);
    }

    async function fetchJson(url, options = {}) {
        const response = await fetch(url, options);
        let payload;
        try {
            payload = await response.json();
        } catch (e) {
            payload = { success: false, error: 'Neplatná odpověď serveru' };
        }
        return payload;
    }

    async function loadWeekData(automatic = false) {
        const requestId = ++weekDataRequestSeq;
        setCalendarNavBusy(true);
        const query = new URLSearchParams({ week_start: toDateKey(currentWeekStart) });
        try {
            const payload = await fetchJson(`<?= BASE_URL ?>/api/calendar_data.php?${query.toString()}`, { cache: 'no-store' });

            // Ignore stale responses from older clicks to avoid UI flicker/jumps.
            if (requestId !== weekDataRequestSeq) {
                return false;
            }

            if (!payload.success) {
                if (automatic) throw new Error(payload.error || 'Nepodařilo se načíst kalendář.');
                alert(payload.error || 'Nepodařilo se načíst kalendář');
                return false;
            }

            const currentMonthValue = `${currentWeekStart.getFullYear()}-${String(currentWeekStart.getMonth() + 1).padStart(2, '0')}`;
            const effectiveMonthValue = navigationMonthValue || currentMonthValue;
            if (weekMonthJumpInput) {
                weekMonthJumpInput.value = effectiveMonthValue;
            }
            if (monthListMonthInput) {
                monthListMonthInput.value = effectiveMonthValue;
            }
            syncWeekRangeSelectWithCurrentWeek(effectiveMonthValue);

            events = payload.events || [];
            locks = payload.locks || [];
            rebuildRescheduleOriginEventIds();
            renderCalendar();
            document.getElementById('calendarRefreshStatus').classList.add('d-none');
            if (pendingFocusEventId > 0) {
                const focusEvent = events.find((event) => Number(event.id || 0) === pendingFocusEventId);
                if (focusEvent) openEventModal(focusEvent);
                pendingFocusEventId = 0;
            }
            void loadMonthListData();
            return requestId === weekDataRequestSeq;
        } catch (error) {
            if (requestId !== weekDataRequestSeq) return false;
            throw error;
        } finally {
            if (requestId === weekDataRequestSeq) {
                setCalendarNavBusy(false);
            }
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
        const handleSelection = async () => {
            const nextValue = input.value || '';
            if (!nextValue || nextValue === lastHandledValue) {
                return;
            }
            lastHandledValue = nextValue;
            await onSelect(nextValue);
        };

        input.addEventListener('input', handleSelection);
        input.addEventListener('change', handleSelection);
    }

    async function jumpToMonthWeek(monthValue) {
        const parsed = new Date(`${monthValue}-01T00:00:00`);
        if (Number.isNaN(parsed.getTime())) {
            return;
        }

        navigationMonthValue = monthValue;
        currentWeekStart = getMonday(parsed);
        if (weekMonthJumpInput) {
            weekMonthJumpInput.value = monthValue;
        }
        if (monthListMonthInput) {
            monthListMonthInput.value = monthValue;
        }
        buildWeekRangeOptionsForMonth(monthValue);
        await loadWeekData();
    }

    function buildWeekRangeOptionsForMonth(monthValue) {
        if (!weekRangeJumpSelect) {
            return;
        }

        const parsed = new Date(`${monthValue}-01T00:00:00`);
        if (Number.isNaN(parsed.getTime())) {
            weekRangeJumpSelect.innerHTML = '<option value="">Týden</option>';
            return;
        }

        const year = parsed.getFullYear();
        const monthIndex = parsed.getMonth();
        const monthStart = new Date(year, monthIndex, 1);
        const monthEnd = new Date(year, monthIndex + 1, 0);
        const selectedValueBefore = weekRangeJumpSelect.value;

        weekRangeJumpSelect.innerHTML = '';
        let weekCursor = getMonday(monthStart);
        while (weekCursor <= monthEnd) {
            const weekStart = new Date(weekCursor);
            const weekEnd = addDays(weekStart, 6);
            const rangeStart = weekStart < monthStart ? monthStart : weekStart;
            const rangeEnd = weekEnd > monthEnd ? monthEnd : weekEnd;
            const option = document.createElement('option');
            option.value = toDateKey(weekStart);
            option.textContent = `${rangeStart.getDate()}-${rangeEnd.getDate()}`;
            weekRangeJumpSelect.appendChild(option);

            weekCursor = addDays(weekCursor, 7);
        }

        if (selectedValueBefore && weekRangeJumpSelect.querySelector(`option[value="${selectedValueBefore}"]`)) {
            weekRangeJumpSelect.value = selectedValueBefore;
        }
    }

    function syncWeekRangeSelectWithCurrentWeek(monthValue = '') {
        if (!weekRangeJumpSelect) {
            return;
        }

        const currentMonthValue = `${currentWeekStart.getFullYear()}-${String(currentWeekStart.getMonth() + 1).padStart(2, '0')}`;
        const activeMonthValue = monthValue || (weekMonthJumpInput && weekMonthJumpInput.value ? weekMonthJumpInput.value : currentMonthValue);

        if (!weekMonthJumpInput || weekMonthJumpInput.value !== activeMonthValue || weekRangeJumpSelect.options.length === 0) {
            buildWeekRangeOptionsForMonth(activeMonthValue);
        }

        if (weekMonthJumpInput) {
            weekMonthJumpInput.value = activeMonthValue;
        }
        if (monthListMonthInput) {
            monthListMonthInput.value = activeMonthValue;
        }

        const currentWeekKey = toDateKey(currentWeekStart);
        if (weekRangeJumpSelect.querySelector(`option[value="${currentWeekKey}"]`)) {
            weekRangeJumpSelect.value = currentWeekKey;
        } else if (weekRangeJumpSelect.options.length > 0) {
            weekRangeJumpSelect.selectedIndex = 0;
        }
    }

    async function jumpToWeekRangeInMonth(monthValue, weekStartKey) {
        const parsed = new Date(`${monthValue}-01T00:00:00`);
        if (Number.isNaN(parsed.getTime())) {
            return;
        }

        const anchor = new Date(`${weekStartKey}T00:00:00`);
        if (Number.isNaN(anchor.getTime())) {
            return;
        }

        navigationMonthValue = monthValue;
        currentWeekStart = getMonday(anchor);
        if (weekMonthJumpInput) {
            weekMonthJumpInput.value = monthValue;
        }
        if (monthListMonthInput) {
            monthListMonthInput.value = monthValue;
        }
        buildWeekRangeOptionsForMonth(monthValue);
        if (weekRangeJumpSelect) {
            weekRangeJumpSelect.value = toDateKey(currentWeekStart);
        }
        await loadWeekData();
    }

    function getMonthStatusBadge(statusClass, statusLabel) {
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

    setupCalendarUrlCopy('copyGoogleCalendarUrlBtn', 'googleCalendarUrlField', 'copyGoogleCalendarUrlStatus');

    function renderMonthList(items) {
        monthListBody.innerHTML = '';
        if (!Array.isArray(items) || items.length === 0) {
            monthListBody.innerHTML = '<tr><td colspan="7" class="text-muted">V tomto měsíci nejsou žádné události.</td></tr>';
            monthListEmpty.classList.remove('d-none');
            return;
        }

        monthListEmpty.classList.add('d-none');
        items.forEach((item) => {
            const tr = document.createElement('tr');
            const canApprove = !!item.can_approve;
            const monthSyncBadge = item.is_caldav_synced
                ? '<span class="icloud-sync-mark" style="background:#e0e7ff;border-color:#c7d2fe;color:#1e3a8a;" title="Synchronizováno do iCloud">☁</span>'
                : '';
            const actionHtml = canApprove
                ? `<button type="button" class="btn btn-sm btn-success js-approve-month-item" data-event-id="${Number(item.id || 0)}"><i class="fas fa-check me-1"></i>Schválit</button>`
                : '<span class="text-muted small">-</span>';
            tr.innerHTML = `
                <td>${escapeHtml(item.date_label || '-')}</td>
                <td>${escapeHtml(item.time_label || '-')}</td>
                <td>${escapeHtml(item.athlete_label || '-')}</td>
                <td>${monthSyncBadge}${escapeHtml(item.type_label || '-')}</td>
                <td>${escapeHtml(item.location_label || '-')}</td>
                <td>${getMonthStatusBadge(item.status_class || 'secondary', item.status_label || 'Bez stavu')}</td>
                <td>${actionHtml}</td>
            `;
            monthListBody.appendChild(tr);
        });
    }

    async function loadMonthListData() {
        if (!monthListMonthInput || !monthListMonthInput.value) {
            return;
        }

        const requestId = ++monthListRequestSeq;
        const query = new URLSearchParams({ month: monthListMonthInput.value });
        try {
            const payload = await fetchJson(`<?= BASE_URL ?>/api/calendar_month_list.php?${query.toString()}`, { cache: 'no-store' });
            if (requestId !== monthListRequestSeq) return;
            if (!payload.success) throw new Error(payload.error || 'Načtení měsíčního seznamu selhalo.');
            renderMonthList(payload.items || []);
            document.getElementById('monthListRefreshStatus').classList.add('d-none');
        } catch (error) {
            if (requestId !== monthListRequestSeq) return;
            console.error('Načtení měsíčního seznamu selhalo:', error);
            document.getElementById('monthListRefreshStatus').classList.remove('d-none');
        }
    }

    function renderTrainingTiles(items) {
        trainingTiles.innerHTML = '';
        if (!Array.isArray(items) || items.length === 0) {
            trainingTiles.innerHTML = '<div class="col-12 text-muted">Žádné nadcházející tréninky.</div>';
            return;
        }
        items.forEach((item) => {
            const isApproved = item.status === 'approved';
            const isChange = item.status === 'change';
            const isCancelled = item.status === 'cancelled';
            const isCompleted = isApproved && new Date(item.starts_at.replace(' ', 'T')) < new Date();
            const statusLabel = isCancelled ? 'Zrušený' : (isCompleted ? 'Proběhlý' : (isApproved ? 'Naplánovaný' : (isChange ? 'Potvrzení změny' : 'Čeká na schválení')));
            const statusClass = isCancelled || isCompleted ? 'border-secondary' : (isApproved ? 'border-success' : 'border-warning');
            const focusDate = encodeURIComponent(String(item.starts_at || '').slice(0, 10));
            const calendarLink = `<?= BASE_URL ?>/calendar.php?tab=week&focus_date=${focusDate}`;
            const actionHtml = item.can_approve
                ? `<button type="button" class="btn btn-sm btn-success js-training-approve" data-event-id="${Number(item.id || 0)}"><i class="fas fa-check me-1"></i>Schválit</button><button type="button" class="btn btn-sm btn-outline-danger js-training-cancel" data-event-id="${Number(item.id || 0)}" data-pending-request="${item.is_pending_request ? '1' : '0'}" data-has-athlete="${item.has_athlete ? '1' : '0'}" data-title-type="${escapeHtml(item.title_type || 'training')}"><i class="fas fa-ban me-1"></i>${item.is_pending_request ? 'Zamítnout' : 'Zrušit'}</button>`
                : `<button type="button" class="btn btn-sm btn-outline-danger js-training-cancel" data-event-id="${Number(item.id || 0)}" data-pending-request="${item.is_pending_request ? '1' : '0'}" data-has-athlete="${item.has_athlete ? '1' : '0'}" data-title-type="${escapeHtml(item.title_type || 'training')}"><i class="fas fa-ban me-1"></i>Zrušit</button>`;
            const sourceHtml = item.source
                ? `<div class="small mt-2 p-2 bg-light rounded"><span class="badge text-bg-secondary me-1">Původní</span>${escapeHtml(item.source.date_label)} ${escapeHtml(item.source.time_label)}${item.source.location ? ` · ${escapeHtml(item.source.location)}` : ''}</div>`
                : '';
            const col = document.createElement('div');
            col.className = 'col-12 col-lg-6';
            col.innerHTML = `<article class="card h-100 border-2 ${statusClass} shadow-sm"><div class="card-body"><div class="d-flex justify-content-between gap-2"><div><div class="fw-bold">${escapeHtml(item.date_label)} · ${escapeHtml(item.time_label)}</div><div class="mt-1">${escapeHtml(item.title)}</div></div><span class="badge ${isCancelled || isCompleted ? 'text-bg-secondary' : (isApproved ? 'text-bg-success' : 'text-bg-warning')}">${statusLabel}</span></div><div class="small text-muted mt-2"><i class="fas fa-user me-1"></i>${escapeHtml(item.athlete_label || 'Bez sportovce')}${item.location ? ` · <i class="fas fa-location-dot ms-2 me-1"></i>${escapeHtml(item.location)}` : ''}</div>${sourceHtml}${isCancelled ? '' : `<div class="d-flex gap-2 mt-3 flex-wrap"><a class="btn btn-sm btn-outline-primary" href="${calendarLink}"><i class="fas fa-calendar-day me-1"></i>Přejít do kalendáře</a>${actionHtml}</div>`}</div></article>`;
            trainingTiles.appendChild(col);
        });
    }

    async function loadTrainingTiles() {
        if (!trainingTiles) return;
        const requestId = ++trainingTilesRequestSeq;
        const showDateFilters = !trainingStatusFilter || trainingStatusFilter.value !== 'actionable';
        if (trainingYearFilter) trainingYearFilter.hidden = !showDateFilters;
        if (trainingMonthFilter) trainingMonthFilter.hidden = !showDateFilters;
        if (trainingMonthSelect) trainingMonthSelect.hidden = !showDateFilters;
        trainingTiles.innerHTML = '<div class="col-12 text-muted">Načítám tréninky...</div>';
        const query = new URLSearchParams({
            athlete_id: trainingAthleteFilter ? trainingAthleteFilter.value : '0',
            status: trainingStatusFilter ? trainingStatusFilter.value : 'all',
            month: `${trainingYearFilter ? trainingYearFilter.value : new Date().getFullYear()}-${trainingMonth}`,
        });
        let payload;
        try {
            payload = await fetchJson(`<?= BASE_URL ?>/api/calendar_training_list.php?${query.toString()}`, { cache: 'no-store' });
        } catch (error) {
            if (requestId !== trainingTilesRequestSeq) return;
            console.error('Načtení tréninků selhalo.', error);
            trainingTiles.innerHTML = '<div class="col-12 text-danger">Tréninky se nepodařilo načíst. Zkuste záložku otevřít znovu.</div>';
            return;
        }
        if (requestId !== trainingTilesRequestSeq) return;
        const actionCount = Number(payload.action_count || 0);
        if (trainingAlertBadge) {
            trainingAlertBadge.textContent = actionCount > 99 ? '99+' : String(actionCount);
            trainingAlertBadge.classList.toggle('d-none', actionCount === 0);
            trainingAlertBadge.classList.toggle('calendar-training-alert', actionCount > 0);
            trainingAlertBadge.title = actionCount > 0 ? `${actionCount} akcí čeká na vyřízení` : '';
        }
        renderTrainingTiles(payload.success ? (payload.items || []) : []);
        if (!payload.success) trainingTiles.innerHTML = `<div class="col-12 text-danger">${escapeHtml(payload.error || 'Načtení tréninků selhalo.')}</div>`;
    }

    function calendarRangeLabel(start, end) {
        const endDate = toDateKey(start) === toDateKey(end) ? '' : `${formatDateCs(end)} `;
        return `${formatDateCs(start)} ${formatTimeCs(start)} – ${endDate}${formatTimeCs(end)}`;
    }

    function switchCalendarModal(modalEl, modal, buttons, openNext) {
        if (buttons.some((button) => button.disabled)) return;
        buttons.forEach((button) => { button.disabled = true; });
        const onShown = () => modal.hide();
        modalEl.addEventListener('shown.bs.modal', onShown);
        modalEl.addEventListener('hidden.bs.modal', () => {
            modalEl.removeEventListener('shown.bs.modal', onShown);
            buttons.forEach((button) => { button.disabled = false; });
            openNext();
        }, { once: true });
        modal.hide();
    }

    function openCalendarEvent(event) {
        if (!calendarCompactMedia.matches) {
            openEventModal(event);
            return;
        }

        const start = fromSqlDateTime(event.starts_at);
        const end = fromSqlDateTime(event.ends_at);
        previewEvent = event;
        eventPreviewEditBtn.disabled = false;
        document.getElementById('eventPreviewTitle').textContent = getEventTitle(event);
        document.getElementById('eventPreviewLocation').textContent = event.location || 'Bez místa';
        document.getElementById('eventPreviewWhen').textContent = calendarRangeLabel(start, end);
        eventPreviewModal.show();
    }

    function editPreviewEvent() {
        if (!previewEvent) return;
        const event = previewEvent;
        switchCalendarModal(eventPreviewModalEl, eventPreviewModal, [eventPreviewEditBtn], () => openEventModal(event));
    }

    eventPreviewEditBtn.addEventListener('click', editPreviewEvent);

    function openCalendarSlotPreview(start, end, lock, lockedRange) {
        selectedCalendarSlot = { start, end, lock, lockedRange };
        const isLock = Boolean(lock);
        document.getElementById('calendarSlotHeading').textContent = isLock || lockedRange ? 'Uzamčený čas' : 'Volný termín';
        document.getElementById('calendarSlotWhen').textContent = calendarRangeLabel(start, end);
        document.getElementById('calendarSlotNote').textContent = lock && lock.note ? lock.note : '';
        document.getElementById('calendarSlotNoteRow').classList.toggle('d-none', !lock || !lock.note);
        calendarSlotButtons.forEach((button) => { button.disabled = false; });
        calendarSlotAddEvent.classList.toggle('d-none', isLock || lockedRange);
        calendarSlotAddLock.classList.toggle('d-none', isLock || lockedRange);
        calendarSlotEditLock.classList.toggle('d-none', !isLock);
        calendarSlotUnlock.classList.toggle('d-none', isLock || !lockedRange);
        calendarSlotModal.show();
    }

    function openCalendarLock(lock) {
        if (!calendarCompactMedia.matches) {
            openEventModal(null, null, lock);
            return;
        }
        openCalendarSlotPreview(fromSqlDateTime(lock.starts_at), fromSqlDateTime(lock.ends_at), lock, false);
    }

    function openCalendarRange(start, end, lockedRange) {
        if (calendarCompactMedia.matches) {
            openCalendarSlotPreview(start, end, null, lockedRange);
            return;
        }
        openEventModal(null, start);
        if (lockedRange) {
            eventIsLockInput.checked = true;
            lockUnlockModeInput.checked = true;
            setLockRangeControls(start, end);
            updateModeUI();
        }
    }

    function openSlotEditor(mode) {
        if (!selectedCalendarSlot) return;
        const { start, end, lock } = selectedCalendarSlot;
        switchCalendarModal(calendarSlotModalEl, calendarSlotModal, calendarSlotButtons, () => {
            if (mode === 'edit') {
                openEventModal(null, null, lock);
                return;
            }
            openEventModal(null, start);
            if (mode === 'lock' || mode === 'unlock') {
                eventIsLockInput.checked = true;
                lockUnlockModeInput.checked = mode === 'unlock';
                setLockRangeControls(start, end);
                updateModeUI();
            }
        });
    }

    calendarSlotAddEvent.addEventListener('click', () => openSlotEditor('event'));
    calendarSlotAddLock.addEventListener('click', () => openSlotEditor('lock'));
    calendarSlotEditLock.addEventListener('click', () => openSlotEditor('edit'));
    calendarSlotUnlock.addEventListener('click', () => openSlotEditor('unlock'));

    function openEventModal(event = null, slotDate = null, lock = null) {
        clearError(eventError);
        paymentInfo.textContent = '';
        paymentInfo.classList.add('d-none');
        requestInfo.textContent = '';
        requestInfo.classList.add('d-none');
        approveEventBtn.classList.add('d-none');
        if (eventAddToIosBtn) {
            eventAddToIosBtn.classList.add('d-none');
            eventAddToIosBtn.classList.remove('ios-add-disabled');
            eventAddToIosBtn.removeAttribute('aria-disabled');
            eventAddToIosBtn.removeAttribute('title');
            eventAddToIosBtn.href = '#';
        }
        activeEvent = event;

        if (lock) {
            eventIsLockInput.checked = true;
            eventIsLockInput.disabled = true;
            lockIdInput.value = String(lock.id);
            activeLockSeriesId = String(lock.series_id || '');
            eventIdInput.value = '';

            lockUnlockModeInput.checked = false;
            lockNoteInlineInput.value = lock.note || '';
            setLockRangeControls(fromSqlDateTime(lock.starts_at), fromSqlDateTime(lock.ends_at));
            lockRepeatModeInput.value = 'none';
            lockRepeatUntilInput.value = '';

            deleteEventBtn.classList.remove('d-none');
            clearMakeupSuggestion();
        } else if (event) {
            eventIsLockInput.checked = false;
            eventIsLockInput.disabled = true;
            lockIdInput.value = '';
            activeLockSeriesId = '';
            eventIdInput.value = event.id;
            setSelectedEventTitleType(inferTitleTypeFromEvent(event));
            setEventDurationFromEvent(event);
            eventAthleteInput.value = event.athlete_id ? String(event.athlete_id) : '';
            eventSecondAthleteInput.value = event.second_athlete_id ? String(event.second_athlete_id) : '';
            eventCustomTitleInput.value = event.custom_title || '';
            const hasLocationOption = !!Array.from(eventLocationModeInput.options).find((option) => option.value === String(event.location || ''));
            eventLocationModeInput.value = hasLocationOption ? String(event.location) : 'custom';
            eventLocationInput.value = event.location || '';
            eventColorInput.value = normalizeColorKey(event.color_key);
            setEventStartControls(fromSqlDateTime(event.starts_at));
            eventRepeatModeInput.value = 'none';
            eventRepeatUntilInput.value = '';
            eventIsMakeupInput.checked = Number(event.is_makeup_session || 0) === 1;
            eventIsFreeInput.checked = Number(event.is_free_session || 0) === 1;
            eventAdvanced.open = Boolean(
                event.second_athlete_id
                || normalizeColorKey(event.color_key) !== 'green'
                || event.series_id
                || Number(event.is_makeup_session || 0) === 1
                || Number(event.is_free_session || 0) === 1
            );
            setRepeatControlsEnabled(!event.series_id);
            updateRepeatControls();
            deleteEventBtn.classList.remove('d-none');
            clearMakeupSuggestion();

            if (String(event.payment_status || '') === 'paid') {
                paymentInfo.textContent = 'Tato událost patří do již uhrazeného období.';
                paymentInfo.classList.remove('d-none');
            }

            const isPendingRequest = (event.approval_status || 'approved') === 'pending' && Number(event.requested_by_athlete_id || 0) > 0;
            if (isPendingRequest) {
                requestInfo.textContent = isRescheduleRequestEvent(event)
                    ? 'Sportovec požádal o změnu existujícího termínu. Schválení nebo uložení změn přesune původní termín na tento slot; zamítnutí žádost zruší.'
                    : 'Toto je nový požadavek sportovce. Můžete jej schválit, zamítnout nebo upravit. Uložení změn požadavek automaticky schválí.';
                requestInfo.classList.remove('d-none');
                approveEventBtn.classList.remove('d-none');
                deleteEventBtn.innerHTML = '<i class="fas fa-xmark me-1"></i>Zamítnout';
            } else {
                const rescheduleRequest = getRescheduleRequestForOrigin(event);
                if (rescheduleRequest) {
                    const targetDate = fromSqlDateTime(rescheduleRequest.starts_at);
                    requestInfo.textContent = `Sportovec požádal o změnu tohoto termínu na ${formatDateCs(targetDate)} v ${formatTimeCs(targetDate)}. Žádost najdete v navrženém termínu označeném jako „Žádost o změnu“.`;
                    requestInfo.classList.remove('d-none');
                }
                deleteEventBtn.innerHTML = '<i class="fas fa-trash me-1"></i>Smazat';
            }

            if (eventAddToIosBtn) {
                eventAddToIosBtn.classList.remove('d-none');
                if (coachAppleCaldavActive) {
                    eventAddToIosBtn.classList.add('ios-add-disabled');
                    eventAddToIosBtn.setAttribute('aria-disabled', 'true');
                    eventAddToIosBtn.setAttribute('title', 'Ruční přidání je vypnuté, protože máte aktivní Apple CalDAV synchronizaci.');
                    eventAddToIosBtn.href = '#';
                } else {
                    eventAddToIosBtn.href = `<?= BASE_URL ?>/api/calendar_event_ics.php?event_id=${encodeURIComponent(String(event.id || ''))}`;
                }
            }
        } else {
            eventIsLockInput.checked = false;
            eventIsLockInput.disabled = false;
            lockIdInput.value = '';
            activeLockSeriesId = '';
            eventIdInput.value = '';
            setSelectedEventTitleType('training');
            setEventDurationFromEvent(null);
            eventAthleteInput.value = '';
            eventSecondAthleteInput.value = '';
            eventCustomTitleInput.value = '';
            eventLocationModeInput.value = 'custom';
            eventLocationInput.value = '';
            eventColorInput.value = 'green';

            const base = slotDate ? new Date(slotDate) : new Date();
            base.setMinutes(0, 0, 0);
            if (!slotDate && base.getHours() < hourStart) {
                base.setHours(hourStart);
            }
            if (!slotDate && base.getHours() >= hourEnd) {
                base.setDate(base.getDate() + 1);
                base.setHours(hourStart);
            }
            setEventStartControls(base);

            const lockStart = new Date(base);
            lockStart.setMinutes(0, 0, 0);
            const lockEnd = new Date(lockStart);
            lockEnd.setHours(lockEnd.getHours() + 1);
            lockUnlockModeInput.checked = false;
            lockNoteInlineInput.value = '';
            setLockRangeControls(lockStart, lockEnd);
            lockRepeatModeInput.value = 'none';
            lockRepeatUntilInput.value = '';

            eventRepeatModeInput.value = 'none';
            eventRepeatUntilInput.value = '';
            eventIsMakeupInput.checked = false;
            eventIsFreeInput.checked = false;
            eventAdvanced.open = false;
            setRepeatControlsEnabled(true);
            updateRepeatControls();
            deleteEventBtn.classList.add('d-none');
            deleteEventBtn.innerHTML = '<i class="fas fa-trash me-1"></i>Smazat';
            clearMakeupSuggestion();
        }

    syncSecondAthleteOptions();
        updateEventLocationHint();
        updateModeUI();
        refreshMakeupSuggestion();

        eventModal.show();
    }

    eventLocationModeInput.addEventListener('change', (e) => {
        if (e.target.value !== 'custom') {
            eventLocationInput.value = e.target.value;
        }
        updateEventLocationHint();
    });
    eventLocationInput.addEventListener('input', updateEventLocationHint);
    eventAthleteInput.addEventListener('change', () => {
        syncSecondAthleteOptions();
        refreshMakeupSuggestion();
    });

    eventDateInput.addEventListener('change', () => {
        syncEventStartFromControls();
        refreshMakeupSuggestion();
    });
    eventHourInput.addEventListener('change', () => {
        syncEventStartFromControls();
        refreshMakeupSuggestion();
    });
    eventMinuteInput.addEventListener('change', () => {
        syncEventStartFromControls();
        refreshMakeupSuggestion();
    });
    lockStartDateInput.addEventListener('change', () => { syncLockRangeFromControls(); applyLockDurationToEnd(); });
    lockStartHourInput.addEventListener('change', () => { syncLockRangeFromControls(); applyLockDurationToEnd(); });
    lockStartMinuteInput.addEventListener('change', () => { syncLockRangeFromControls(); applyLockDurationToEnd(); });
    lockEndDateInput.addEventListener('change', () => { syncLockRangeFromControls(); updateLockDurationFromControls(); });
    lockEndHourInput.addEventListener('change', () => { syncLockRangeFromControls(); updateLockDurationFromControls(); });
    lockEndMinuteInput.addEventListener('change', () => { syncLockRangeFromControls(); updateLockDurationFromControls(); });
    if (lockDurationInput) {
        lockDurationInput.addEventListener('change', applyLockDurationToEnd);
    }
    eventRepeatModeInput.addEventListener('change', updateRepeatControls);
    eventIsMakeupInput.addEventListener('change', () => {
        if (eventIsMakeupInput.checked) {
            eventIsFreeInput.checked = false;
            eventUseMakeupBtn.classList.add('d-none');
        } else if (currentMakeupSuggestion && currentMakeupSuggestion.has_required_replacement) {
            eventUseMakeupBtn.classList.remove('d-none');
        }
    });
    eventIsFreeInput.addEventListener('change', () => {
        if (eventIsFreeInput.checked && eventIsMakeupInput.checked) {
            eventIsMakeupInput.checked = false;
            if (currentMakeupSuggestion && currentMakeupSuggestion.has_required_replacement) {
                eventUseMakeupBtn.classList.remove('d-none');
            }
        }
    });
    eventIsLockInput.addEventListener('change', () => {
        updateModeUI();
        refreshMakeupSuggestion();
    });
    document.querySelectorAll('input[name="eventTitleType"]').forEach((input) => {
        input.addEventListener('change', () => {
            updateModeUI();
            refreshMakeupSuggestion();
        });
    });
    lockUnlockModeInput.addEventListener('change', updateModeUI);
    lockRepeatModeInput.addEventListener('change', updateLockRepeatControls);

    eventUseMakeupBtn.addEventListener('click', () => {
        eventIsMakeupInput.checked = true;
        eventIsFreeInput.checked = false;
        eventAdvanced.open = true;
        eventUseMakeupBtn.classList.add('d-none');
    });

    function askBillingChoice(choice) {
        const monthDate = new Date(`${choice.billing_month}T12:00:00`);
        const formattedMonth = new Intl.DateTimeFormat('cs-CZ', { month: 'long', year: 'numeric' }).format(monthDate);
        const monthLabel = formattedMonth.charAt(0).toLocaleUpperCase('cs-CZ') + formattedMonth.slice(1);
        const nextMonthDate = new Date(`${choice.next_month}T12:00:00`);
        const nextMonthLabel = new Intl.DateTimeFormat('cs-CZ', { month: 'long', year: 'numeric' }).format(nextMonthDate);
        const monthNames = ['leden', 'únor', 'březen', 'duben', 'květen', 'červen', 'červenec', 'srpen', 'září', 'říjen', 'listopad', 'prosinec'];
        const monthForms = ['lednové', 'únorové', 'březnové', 'dubnové', 'květnové', 'červnové', 'červencové', 'srpnové', 'zářijové', 'říjnové', 'listopadové', 'prosincové'];
        const money = (value) => new Intl.NumberFormat('cs-CZ', { maximumFractionDigits: 0 }).format(Number(value || 0));
        const isPending = choice.kind === 'pending';
        const modalElement = document.createElement('div');
        modalElement.className = 'modal fade';
        modalElement.tabIndex = -1;
        const dialog = document.createElement('div');
        dialog.className = 'modal-dialog modal-dialog-centered';
        const content = document.createElement('div');
        content.className = 'modal-content';
        const header = document.createElement('div');
        header.className = 'modal-header';
        const title = document.createElement('h5');
        title.className = 'modal-title';
        title.textContent = 'Zařazení tréninku do výzvy';
        header.appendChild(title);
        const body = document.createElement('div');
        body.className = 'modal-body';
        const message = document.createElement('p');
        message.className = 'mb-0';
        message.textContent = isPending
            ? `${monthLabel} už má vystavenou výzvu na ${money(choice.current_amount)} Kč za ${Number(choice.current_sessions || 0)} tréninky. Tento trénink v ní není. Částka bude ${money(choice.next_amount)} Kč.`
            : `${monthLabel} už je uhrazená výzva na ${money(choice.current_amount)} Kč. Tento trénink v ní není. Dodatečná výzva bude na ${money(choice.next_amount)} Kč.`;
        body.appendChild(message);
        const footer = document.createElement('div');
        footer.className = 'modal-footer';
        const firstButton = document.createElement('button');
        firstButton.type = 'button';
        firstButton.className = 'btn btn-primary';
        firstButton.textContent = isPending
            ? `Přidat do ${monthForms[monthDate.getMonth()]} výzvy`
            : `Vystavit dodatečnou výzvu za ${monthNames[monthDate.getMonth()]}`;
        const secondButton = document.createElement('button');
        secondButton.type = 'button';
        secondButton.className = 'btn btn-outline-secondary';
        secondButton.textContent = isPending
            ? 'Účtovat v dalším otevřeném měsíci'
            : `Přesunout k výzvě za ${nextMonthLabel}`;
        footer.append(firstButton, secondButton);
        content.append(header, body, footer);
        dialog.appendChild(content);
        modalElement.appendChild(dialog);
        document.body.appendChild(modalElement);

        return new Promise((resolve) => {
            const modal = new bootstrap.Modal(modalElement, { backdrop: 'static', keyboard: false });
            const closeWith = (decision) => {
                modalElement.addEventListener('hidden.bs.modal', () => {
                    modal.dispose();
                    modalElement.remove();
                    resolve(decision);
                }, { once: true });
                modal.hide();
            };
            firstButton.addEventListener('click', () => closeWith(isPending ? 'include' : 'additional'), { once: true });
            secondButton.addEventListener('click', () => closeWith('defer'), { once: true });
            modal.show();
        });
    }

    async function postCalendarWithBillingChoice(url, body) {
        const request = () => fetchJson(url, {
            method: 'POST',
            headers: { 'Content-Type': 'application/json' },
            credentials: 'same-origin',
            body: JSON.stringify(body),
        });
        let payload = await request();
        if (!payload.success && payload.error === 'Neplatný CSRF token' && typeof payload.csrf_token === 'string') {
            csrfToken = payload.csrf_token;
            body.csrf_token = csrfToken;
            payload = await request();
        }
        while (payload.billing_choice_required) {
            body.billing_decisions = body.billing_decisions || {};
            for (const choice of (payload.billing_choices || [payload.billing_choice])) {
                if (!choice) continue;
                const decision = await askBillingChoice(choice);
                body.billing_decisions[choice.billing_month] = decision;
                body.billing_decision = decision;
            }
            payload = await request();
        }
        return payload;
    }

    async function saveCalendarEvent(body) {
        return postCalendarWithBillingChoice('<?= BASE_URL ?>/api/calendar_save_event.php', body);
    }

    eventForm.addEventListener('submit', async (e) => {
        e.preventDefault();
        clearError(eventError);
        const submitter = e.submitter || eventModalSubmitBtn;

        if (eventIsLockInput.checked) {
            syncLockRangeFromControls();
            const lockStartsAt = lockRangeStartInput.value;
            const lockEndsAt = lockRangeEndInput.value;
            const lockRepeatMode = lockUnlockModeInput.checked ? 'none' : lockRepeatModeInput.value;
            const lockRepeatUntil = lockRepeatUntilInput.value;

            if (!lockStartsAt || !lockEndsAt) {
                showError(eventError, 'Vyberte interval uzamčení od-do.');
                return;
            }

            if (!lockUnlockModeInput.checked && lockRepeatMode === 'weekly_until_date' && !lockRepeatUntil) {
                showError(eventError, 'Vyberte datum, do kterého se má uzamčení opakovat.');
                return;
            }

            const finishSubmit = beginAsyncFormSubmit(eventForm, submitter, 'Ukládám...');
            if (!finishSubmit) {
                return;
            }

            try {
                const payload = await fetchJson('<?= BASE_URL ?>/api/calendar_save_lock.php', {
                    method: 'POST',
                    headers: { 'Content-Type': 'application/json' },
                    credentials: 'same-origin',
                    body: JSON.stringify({
                        csrf_token: csrfToken,
                        lock_id: lockIdInput.value ? Number(lockIdInput.value) : 0,
                        update_scope: activeLockSeriesId && !lockUnlockModeInput.checked
                            ? (confirm('Toto uzamčení je součástí opakované série. Chcete změnu použít pro celou sérii?\n\nOK = celá série\nStorno = pouze tento termín') ? 'series' : 'single')
                            : 'single',
                        starts_at: lockStartsAt,
                        ends_at: lockEndsAt,
                        note: lockNoteInlineInput.value.trim(),
                        mode: lockUnlockModeInput.checked ? 'unlock' : 'lock',
                        repeat_mode: lockRepeatMode,
                        repeat_until: lockRepeatUntil,
                    }),
                });

                if (!payload.success) {
                    showError(eventError, payload.error || 'Uložení uzamčení se nepodařilo.');
                    return;
                }

                eventModal.hide();
                await loadWeekData();
                return;
            } finally {
                finishSubmit();
            }
        }

        syncEventStartFromControls();

        const startsAt = eventStartInput.value;
        const athleteId = eventAthleteInput.value ? Number(eventAthleteInput.value) : 0;
        const secondAthleteId = eventSecondAthleteInput.value ? Number(eventSecondAthleteInput.value) : 0;
        const customTitle = eventCustomTitleInput.value.trim();
        const titleType = getSelectedEventTitleType();
        const repeatMode = eventRepeatModeInput.disabled ? 'none' : eventRepeatModeInput.value;
        const repeatUntil = eventRepeatUntilInput.value;

        if (!startsAt) {
            showError(eventError, 'Vyberte datum a čas začátku tréninku.');
            return;
        }

        if (repeatMode === 'weekly_until_date' && !repeatUntil) {
            showError(eventError, 'Vyberte datum, do kterého se má trénink opakovat.');
            return;
        }

        if (titleType === 'group_lesson') {
            if (!customTitle) {
                showError(eventError, 'U skupinové lekce vyplňte název.');
                return;
            }
            if (!eventLocationInput.value.trim()) {
                showError(eventError, 'U skupinové lekce vyberte nebo vyplňte místo konání.');
                return;
            }
        }

        if (titleType === 'training' && !athleteId && !customTitle) {
            showError(eventError, 'Vyberte sportovce nebo vyplňte vlastní název.');
            return;
        }

        if (athleteId > 0 && secondAthleteId > 0 && athleteId === secondAthleteId) {
            showError(eventError, 'Párový trénink vyžaduje dva různé sportovce.');
            return;
        }

        const finishSubmit = beginAsyncFormSubmit(eventForm, submitter, 'Ukládám...');
        if (!finishSubmit) {
            return;
        }

        try {
            const isMakeupSession = eventIsMakeupInput.checked;
            const payload = await saveCalendarEvent({
                csrf_token: csrfToken,
                event_id: eventIdInput.value ? Number(eventIdInput.value) : 0,
                athlete_id: athleteId,
                second_athlete_id: secondAthleteId,
                title_type: titleType,
                custom_title: customTitle,
                location: eventLocationInput.value.trim(),
                color_key: normalizeColorKey(eventColorInput.value),
                starts_at: startsAt,
                duration_minutes: getSelectedEventDuration(),
                is_makeup_session: isMakeupSession,
                is_free_session: eventIsFreeInput.checked,
                repeat_mode: repeatMode,
                repeat_until: repeatUntil,
            });

            if (!payload.success) {
                showError(eventError, payload.error || 'Uložení se nepodařilo.');
                return;
            }

            eventModal.hide();
            await loadWeekData();
        } finally {
            finishSubmit();
        }
    });

    approveEventBtn.addEventListener('click', async () => {
        const eventId = Number(eventIdInput.value || 0);
        if (!eventId) {
            return;
        }

        const finishApprove = beginBusyButton(approveEventBtn, 'Schvaluji...');
        if (!finishApprove) {
            return;
        }

        try {
            syncEventStartFromControls();

            const payload = await saveCalendarEvent({
                csrf_token: csrfToken,
                event_id: eventId,
                athlete_id: eventAthleteInput.value ? Number(eventAthleteInput.value) : 0,
                second_athlete_id: eventSecondAthleteInput.value ? Number(eventSecondAthleteInput.value) : 0,
                title_type: getSelectedEventTitleType(),
                custom_title: eventCustomTitleInput.value.trim(),
                location: eventLocationInput.value.trim(),
                color_key: normalizeColorKey(eventColorInput.value),
                starts_at: eventStartInput.value,
                duration_minutes: getSelectedEventDuration(),
                is_makeup_session: eventIsMakeupInput.checked,
                is_free_session: eventIsFreeInput.checked,
                repeat_mode: 'none',
                repeat_until: '',
                approval_action: 'approve',
            });

            if (!payload.success) {
                showError(eventError, payload.error || 'Schválení se nepodařilo.');
                return;
            }

            eventModal.hide();
            await loadWeekData();
        } finally {
            finishApprove();
        }
    });

    monthListBody.addEventListener('click', async (e) => {
        const approveBtn = e.target.closest('.js-approve-month-item');
        if (!approveBtn) {
            return;
        }

        const eventId = Number(approveBtn.dataset.eventId || 0);
        if (!eventId) {
            return;
        }

        approveBtn.disabled = true;
        const originalHtml = approveBtn.innerHTML;
        approveBtn.innerHTML = '<i class="fas fa-spinner fa-spin me-1"></i>Schvaluji';

        const payload = await postCalendarWithBillingChoice('<?= BASE_URL ?>/api/calendar_approve_event.php', {
                csrf_token: csrfToken,
                event_id: eventId,
            });

        if (!payload.success) {
            alert(payload.error || 'Schválení se nepodařilo.');
            approveBtn.disabled = false;
            approveBtn.innerHTML = originalHtml;
            return;
        }

        await loadWeekData();
    });

    trainingTiles.addEventListener('click', async (e) => {
        const approveBtn = e.target.closest('.js-training-approve');
        const cancelBtn = e.target.closest('.js-training-cancel');
        const eventId = Number((approveBtn || cancelBtn)?.dataset.eventId || 0);
        if (!eventId) return;

        const canceledEvent = events.find((event) => Number(event.id) === eventId);
        const isPendingRequest = cancelBtn && cancelBtn.dataset.pendingRequest === '1';
        if (cancelBtn && !confirm(isPendingRequest ? 'Opravdu chcete žádost zamítnout a smazat?' : 'Opravdu chcete tento trénink zrušit?')) return;
        const body = { csrf_token: csrfToken, event_id: eventId };
        if (cancelBtn) {
            body.delete_scope = 'single';
            const hasAthlete = cancelBtn.dataset.hasAthlete === '1'
                || Number(canceledEvent?.athlete_id || 0) > 0
                || Number(canceledEvent?.second_athlete_id || 0) > 0;
            const titleType = cancelBtn.dataset.titleType || canceledEvent?.title_type || 'training';
            body.replacement_mode = !isPendingRequest && hasAthlete && titleType === 'training'
                ? await askCalendarReplacementChoice()
                : 'none';
            if (body.replacement_mode === null) return;
        }
        const payload = approveBtn
            ? await postCalendarWithBillingChoice('<?= BASE_URL ?>/api/calendar_approve_event.php', body)
            : await fetchJson('<?= BASE_URL ?>/api/calendar_delete_event.php', {
                method: 'POST',
                headers: { 'Content-Type': 'application/json' },
                credentials: 'same-origin',
                body: JSON.stringify(body),
            });
        if (!payload.success) {
            alert(payload.error || 'Akci se nepodařilo provést.');
            return;
        }
        await loadTrainingTiles();
        await loadWeekData();
    });

    if (trainingAthleteFilter) {
        trainingAthleteFilter.addEventListener('change', loadTrainingTiles);
    }
    const trainingListTab = document.getElementById('training-list-tab');
    if (trainingListTab) {
        trainingListTab.addEventListener('shown.bs.tab', loadTrainingTiles);
    }
    if (trainingStatusFilter) {
        trainingStatusFilter.addEventListener('change', loadTrainingTiles);
    }
    if (trainingYearFilter) trainingYearFilter.addEventListener('change', loadTrainingTiles);
    if (trainingMonthFilter) trainingMonthFilter.addEventListener('click', (event) => {
        const button = event.target.closest('[data-month]');
        if (!button) return;
        trainingMonth = button.dataset.month;
        if (trainingMonthSelect) trainingMonthSelect.value = trainingMonth;
        trainingMonthFilter.querySelectorAll('[data-month]').forEach((item) => item.classList.toggle('active', item === button));
        loadTrainingTiles();
    });
    if (trainingMonthSelect) trainingMonthSelect.addEventListener('change', () => {
        trainingMonth = trainingMonthSelect.value;
        if (trainingMonthFilter) {
            trainingMonthFilter.querySelectorAll('[data-month]').forEach((item) => item.classList.toggle('active', item.dataset.month === trainingMonth));
        }
        loadTrainingTiles();
    });
    if (trainingMonthFilter) {
        const currentMonthButton = trainingMonthFilter.querySelector(`[data-month="${trainingMonth}"]`);
        if (currentMonthButton) currentMonthButton.classList.add('active');
    }
    if (trainingMonthSelect) trainingMonthSelect.value = trainingMonth;

    function askLockDeleteScope() {
        return new Promise((resolve) => {
            lockDeleteChoice.returnValue = '';
            lockDeleteChoice.addEventListener('close', () => resolve(lockDeleteChoice.returnValue), { once: true });
            lockDeleteChoice.showModal();
        });
    }

    deleteEventBtn.addEventListener('click', async () => {
        const finishDelete = beginBusyButton(deleteEventBtn, 'Mazu...');
        if (!finishDelete) {
            return;
        }

        try {
        if (eventIsLockInput.checked) {
            const lockId = Number(lockIdInput.value || 0);
            if (!lockId) {
                return;
            }

            let deleteScope = 'single';
            if (activeLockSeriesId) {
                deleteScope = await askLockDeleteScope();
                if (deleteScope !== 'series' && deleteScope !== 'single') {
                    return;
                }
            } else if (!confirm('Opravdu chcete toto uzamčení smazat?')) {
                return;
            }

            const payload = await fetchJson('<?= BASE_URL ?>/api/calendar_delete_lock.php', {
                method: 'POST',
                headers: { 'Content-Type': 'application/json' },
                credentials: 'same-origin',
                body: JSON.stringify({
                    csrf_token: csrfToken,
                    lock_id: lockId,
                    delete_scope: deleteScope,
                }),
            });

            if (!payload.success) {
                showError(eventError, payload.error || 'Smazání uzamčení se nepodařilo.');
                return;
            }

            eventModal.hide();
            await loadWeekData();
            return;
        }

        const eventId = Number(eventIdInput.value || 0);
        if (!eventId) {
            return;
        }

        let deleteScope = 'single';
        if (activeEvent && activeEvent.series_id && !isRescheduleRequestEvent(activeEvent)) {
            const deleteFuture = confirm('Smazat tento trénink i všechny budoucí ve stejné sérii?\n\nOK = Ano (tento + budoucí)\nStorno = Vybrat jen tento');
            if (deleteFuture) {
                deleteScope = 'future';
            } else {
                const deleteSingle = confirm('Smazat jen tento trénink?');
                if (!deleteSingle) {
                    return;
                }
            }
        } else {
            if (!confirm('Opravdu chcete tento trénink smazat?')) {
                return;
            }
        }

        const isPendingRequest = activeEvent
            && (activeEvent.approval_status || 'approved') === 'pending'
            && Number(activeEvent.requested_by_athlete_id || 0) > 0;
        const payload = await fetchJson('<?= BASE_URL ?>/api/calendar_delete_event.php', {
            method: 'POST',
            headers: { 'Content-Type': 'application/json' },
            credentials: 'same-origin',
            body: JSON.stringify({
                csrf_token: csrfToken,
                event_id: eventId,
                delete_scope: deleteScope,
                remove_only: !isPendingRequest,
            }),
        });

        if (!payload.success) {
            showError(eventError, payload.error || 'Smazání se nepodařilo.');
            return;
        }

        if (payload.message && Number(payload.paid_affected_count || 0) > 0) {
            alert(payload.message);
        }

        eventModal.hide();
        await loadWeekData();
        } finally {
            finishDelete();
        }
    });

    if (deleteAllLocksBtn) {
        deleteAllLocksBtn.addEventListener('click', async () => {
            if (!confirm('Opravdu chcete zrušit všechna uzamčení v celém kalendáři? Tato akce se týká pouze uzamčení, ne tréninků.')) {
                return;
            }
            const finishDelete = beginBusyButton(deleteAllLocksBtn, 'Ruším...');
            if (!finishDelete) return;
            try {
                const payload = await fetchJson('<?= BASE_URL ?>/api/calendar_delete_all_locks.php', {
                    method: 'POST',
                    headers: { 'Content-Type': 'application/json' },
                    credentials: 'same-origin',
                    body: JSON.stringify({ csrf_token: csrfToken }),
                });
                if (!payload.success) {
                    alert(payload.error || 'Uzamčení se nepodařilo zrušit.');
                    return;
                }
                await loadWeekData();
            } finally {
                finishDelete();
            }
        });
    }

    prevWeekBtn.addEventListener('click', async () => {
        currentWeekStart = addDays(currentWeekStart, -7);
        navigationMonthValue = `${currentWeekStart.getFullYear()}-${String(currentWeekStart.getMonth() + 1).padStart(2, '0')}`;
        await loadWeekData();
    });

    nextWeekBtn.addEventListener('click', async () => {
        currentWeekStart = addDays(currentWeekStart, 7);
        navigationMonthValue = `${currentWeekStart.getFullYear()}-${String(currentWeekStart.getMonth() + 1).padStart(2, '0')}`;
        await loadWeekData();
    });

    todayWeekBtn.addEventListener('click', async () => {
        currentWeekStart = getMonday(new Date());
        navigationMonthValue = `${currentWeekStart.getFullYear()}-${String(currentWeekStart.getMonth() + 1).padStart(2, '0')}`;
        await loadWeekData();
    });

    mobilePrevWeekBtn.addEventListener('click', () => prevWeekBtn.click());
    mobileTodayWeekBtn.addEventListener('click', () => todayWeekBtn.click());
    mobileNextWeekBtn.addEventListener('click', () => nextWeekBtn.click());

    bindImmediateMonthPicker(weekMonthJumpInput, async (monthValue) => {
        navigationMonthValue = monthValue;
        await jumpToMonthWeek(monthValue);
    });

    if (weekRangeJumpSelect) {
        weekRangeJumpSelect.addEventListener('change', async () => {
            if (!weekRangeJumpSelect.value) {
                return;
            }
            const monthValue = navigationMonthValue
                ? navigationMonthValue
                : `${currentWeekStart.getFullYear()}-${String(currentWeekStart.getMonth() + 1).padStart(2, '0')}`;
            await jumpToWeekRangeInMonth(monthValue, weekRangeJumpSelect.value);
        });
    }

    document.getElementById('quickAddBtn').addEventListener('click', () => {
        openEventModal();
    });

    monthListMonthInput.value = `${currentWeekStart.getFullYear()}-${String(currentWeekStart.getMonth() + 1).padStart(2, '0')}`;
    navigationMonthValue = monthListMonthInput.value;
    if (weekMonthJumpInput) {
        weekMonthJumpInput.value = monthListMonthInput.value;
    }
    if (weekRangeJumpSelect) {
        buildWeekRangeOptionsForMonth(monthListMonthInput.value);
        syncWeekRangeSelectWithCurrentWeek();
    }
    bindImmediateMonthPicker(monthListMonthInput, async (monthValue) => {
        await jumpToMonthWeek(monthValue);
    });

    const printRangeToggleBtn = document.getElementById('togglePrintRangeBtn');
    const printRangePanel = document.getElementById('printRangePanel');
    const printRangeMode = document.getElementById('printRangeMode');
    const printCustomDates = document.getElementById('printCustomDates');
    const printStartDate = document.getElementById('printStartDate');
    const printEndDate = document.getElementById('printEndDate');
    const printEventsBtn = document.getElementById('printEventsBtn');
    const printSheet = document.getElementById('calendarPrintSheet');

    printRangeToggleBtn.addEventListener('click', () => {
        const isHidden = printRangePanel.classList.toggle('d-none');
        printRangeToggleBtn.setAttribute('aria-expanded', String(!isHidden));
    });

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
            const response = await fetch(`<?= BASE_URL ?>/api/calendar_data.php?${params.toString()}`, { credentials: 'same-origin' });
            const payload = await response.json();
            if (!response.ok || !payload.success) {
                throw new Error(payload.error || 'Události se nepodařilo načíst.');
            }

            printSheet.replaceChildren();
            const title = document.createElement('h1');
            title.textContent = `Události: ${formatDateCs(rangeStart)} – ${formatDateCs(rangeEnd)}`;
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
                const values = [
                    formatDateCs(start),
                    `${start.toLocaleTimeString('cs-CZ', { hour: '2-digit', minute: '2-digit' })}–${end.toLocaleTimeString('cs-CZ', { hour: '2-digit', minute: '2-digit' })}`,
                    getEventTitle(event),
                    event.location || '',
                    getEventStatusMeta(event).label,
                ];
                values.forEach((value) => {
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
                emptyMessage.textContent = 'V tomto období nejsou žádné události.';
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
        const now = new Date();
        daypilotCalendarEl.style.setProperty('--trainer-current-time-offset', `${calendarCellHeight * now.getMinutes() / 60}px`);
        if (dayPilotCalendar) {
            const slotKey = `${toDateKey(now)}-${now.getHours()}`;
            if (slotKey !== currentTimeSlotKey) {
                currentTimeSlotKey = slotKey;
                dayPilotCalendar.update({
                    startDate: toDateKey(currentWeekStart),
                    events: [...locks.map(toDayPilotLockEvent), ...events.map(toDayPilotEvent)],
                });
                window.TrainerCalendarMobileWeek.fitTitles(daypilotCalendarEl);
            }
        } else if (calendarGrid) {
            calendarGrid.querySelectorAll('.slot-cell').forEach((cell) => {
                const slotStart = new Date(cell.dataset.slot);
                const isCurrentHour = toDateKey(slotStart) === toDateKey(now) && slotStart.getHours() === now.getHours();
                cell.classList.toggle('trainerapp-current-time-cell', isCurrentHour);
                if (isCurrentHour) {
                    cell.style.setProperty('--trainer-current-time-offset', `${64 * now.getMinutes() / 60}px`);
                }
            });
        }
    }

    refreshCurrentTimeLine();
    window.setInterval(refreshCurrentTimeLine, 30000);

    populateEventHourOptions();
    populateLockHourOptions(lockStartHourInput);
    populateLockHourOptions(lockEndHourInput);
    syncSecondAthleteOptions();
    updateEventLocationHint();
    updateModeUI();

    function refreshVisibleCalendar() {
        if (document.visibilityState !== 'visible') return;
        const request = loadWeekData(true);
        const requestId = weekDataRequestSeq;
        request.catch((error) => {
            if (requestId !== weekDataRequestSeq) return;
            console.error('Obnovení kalendáře selhalo:', error);
            document.getElementById('calendarRefreshStatus').classList.remove('d-none');
        });
    }
    document.getElementById('calendarRefreshRetry').addEventListener('click', refreshVisibleCalendar);
    document.getElementById('monthListRefreshRetry').addEventListener('click', loadMonthListData);
    document.addEventListener('visibilitychange', refreshVisibleCalendar);
    if ('serviceWorker' in navigator) {
        navigator.serviceWorker.addEventListener('message', (event) => {
            if (event.data && event.data.type === 'trainerapp-notification-click') refreshVisibleCalendar();
        });
    }

    (async () => {
        await Promise.all([loadWeekData(), loadTrainingTiles()]);
    })();
});
</script>

<?php renderFooter();
