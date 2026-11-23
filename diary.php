<?php
require_once __DIR__ . '/includes/auth.php';
require_once __DIR__ . '/includes/functions.php';
require_once __DIR__ . '/includes/header.php';
require_once __DIR__ . '/includes/athlete_header.php';
require_once __DIR__ . '/includes/diary_reminder_helpers.php';

$isAthlete = athleteIsLoggedIn();
if ($isAthlete) {
    requireAthleteLogin();
    $ownerType = 'athlete';
    $ownerId = (int)getCurrentAthleteId();
} else {
    requireLogin();
    $ownerType = 'coach';
    $ownerId = (int)getCurrentCoachId();
}

function diaryRepeatDaysLabel(int $dayMask): string {
    $labels = [1 => 'Po', 2 => 'Út', 3 => 'St', 4 => 'Čt', 5 => 'Pá', 6 => 'So', 7 => 'Ne'];
    $selected = [];
    foreach ($labels as $day => $label) {
        if (($dayMask & (1 << ($day - 1))) !== 0) {
            $selected[] = $label;
        }
    }
    return implode(', ', $selected);
}

$pdo = getDB();
$schemaCheck = $pdo->query(
    "SELECT COUNT(*) FROM information_schema.tables
     WHERE table_schema = DATABASE()
       AND table_name IN ('diary_reminder_types', 'diary_reminders')"
);
$diaryTablesReady = (int)$schemaCheck->fetchColumn() === 2;
$repeatColumnCheck = $pdo->query(
    "SELECT COUNT(*) FROM information_schema.columns
     WHERE table_schema = DATABASE()
       AND table_name = 'diary_reminders'
       AND column_name = 'repeat_daily'"
);
$repeatColumnReady = (int)$repeatColumnCheck->fetchColumn() === 1;
$repeatDaysColumnCheck = $pdo->query(
    "SELECT COUNT(*) FROM information_schema.columns
     WHERE table_schema = DATABASE()
       AND table_name = 'diary_reminders'
       AND column_name = 'repeat_days'"
);
$repeatDaysColumnReady = (int)$repeatDaysColumnCheck->fetchColumn() === 1;
$iconColumnCheck = $pdo->query(
    "SELECT COUNT(*) FROM information_schema.columns
     WHERE table_schema = DATABASE()
       AND table_name = 'diary_reminder_types'
       AND column_name = 'icon_key'"
);
$iconColumnReady = (int)$iconColumnCheck->fetchColumn() === 1;
$schemaReady = $diaryTablesReady && $repeatColumnReady && $repeatDaysColumnReady && $iconColumnReady;
$editReminder = null;
$formValues = [];
$flashMessage = null;
$flashType = 'danger';

if ($schemaReady && $_SERVER['REQUEST_METHOD'] === 'POST') {
    if (!verifyCsrf($_POST['csrf_token'] ?? '')) {
        $flashMessage = 'Formulář vypršel. Obnovte stránku a zkuste to znovu.';
    } else {
        $action = (string)($_POST['action'] ?? '');
        $reminderId = (int)($_POST['reminder_id'] ?? 0);

        try {
            if ($action === 'delete' || $action === 'toggle_completed') {
                if ($reminderId <= 0) {
                    throw new InvalidArgumentException('Neplatná připomínka.');
                }

                if ($action === 'delete') {
                    $stmt = $pdo->prepare(
                        'DELETE FROM diary_reminders WHERE id = ? AND owner_type = ? AND owner_id = ?'
                    );
                    $stmt->execute([$reminderId, $ownerType, $ownerId]);
                } else {
                    $stmt = $pdo->prepare(
                        'UPDATE diary_reminders
                         SET completed_at = IF(completed_at IS NULL, NOW(), NULL)
                         WHERE id = ? AND owner_type = ? AND owner_id = ?'
                    );
                    $stmt->execute([$reminderId, $ownerType, $ownerId]);
                }

                if ($stmt->rowCount() < 1) {
                    throw new RuntimeException('Připomínka nebyla nalezena.');
                }
                $flashMessage = $action === 'delete' ? 'Připomínka byla smazána.' : 'Stav připomínky byl změněn.';
                $flashType = 'success';
            } elseif ($action === 'save') {
                $title = trim((string)($_POST['title'] ?? ''));
                $dateInput = trim((string)($_POST['remind_date'] ?? ''));
                $timeInput = trim((string)($_POST['remind_time'] ?? ''));
                $dateTimeInput = $dateInput . 'T' . $timeInput;
                $typeId = (int)($_POST['type_id'] ?? 0);
                $quantity = trim((string)($_POST['quantity'] ?? ''));
                $location = trim((string)($_POST['location'] ?? ''));
                $notes = trim((string)($_POST['notes'] ?? ''));
                $repeatMode = (string)($_POST['repeat_mode'] ?? 'none');
                $postedDays = $_POST['repeat_days'] ?? [];
                $postedDays = is_array($postedDays) ? $postedDays : [];
                $selectedDays = [];
                foreach ($postedDays as $postedDay) {
                    $day = filter_var($postedDay, FILTER_VALIDATE_INT);
                    if ($day !== false && $day >= 1 && $day <= 7) {
                        $selectedDays[] = $day;
                    }
                }
                $selectedDays = array_values(array_unique($selectedDays));
                $repeatDaily = $repeatMode === 'daily' ? 1 : 0;
                $repeatDays = 0;
                if ($repeatMode === 'weekdays') {
                    foreach ($selectedDays as $day) {
                        $repeatDays |= 1 << ($day - 1);
                    }
                }
                $formValues = [
                    'title' => $title,
                    'remind_date' => $dateInput,
                    'remind_time' => $timeInput,
                    'type_id' => $typeId,
                    'quantity' => $quantity,
                    'location' => $location,
                    'notes' => $notes,
                    'repeat_mode' => $repeatMode,
                    'repeat_days' => $selectedDays,
                ];
                $parsedDate = DateTimeImmutable::createFromFormat('!Y-m-d\TH:i', $dateTimeInput);
                $dateErrors = DateTimeImmutable::getLastErrors();

                if ($title === '' || strlen($title) > 720) {
                    throw new InvalidArgumentException('Zadejte název připomínky (maximálně 180 znaků).');
                }
                if (!in_array($repeatMode, ['none', 'daily', 'weekdays'], true)) {
                    throw new InvalidArgumentException('Vyberte platné opakování připomínky.');
                }
                if ($repeatMode === 'weekdays' && !$selectedDays) {
                    throw new InvalidArgumentException('Pro opakování vyberte alespoň jeden den.');
                }
                if (!$parsedDate
                    || $parsedDate->format('Y-m-d\TH:i') !== $dateTimeInput
                    || (is_array($dateErrors) && ($dateErrors['warning_count'] > 0 || $dateErrors['error_count'] > 0))) {
                    throw new InvalidArgumentException('Zadejte platné datum a čas připomínky.');
                }
                if (strlen($quantity) > 400 || strlen($location) > 1020 || strlen($notes) > 12000) {
                    throw new InvalidArgumentException('Množství, místo nebo poznámka jsou příliš dlouhé.');
                }

                $typeValue = null;
                if ($typeId > 0) {
                    $typeStmt = $pdo->prepare('SELECT id, is_active FROM diary_reminder_types WHERE id = ?');
                    $typeStmt->execute([$typeId]);
                    $typeRow = $typeStmt->fetch(PDO::FETCH_ASSOC);
                    $isRetainedInactiveType = false;
                    if ($typeRow && (int)$typeRow['is_active'] !== 1 && $reminderId > 0) {
                        $retainedTypeStmt = $pdo->prepare(
                            'SELECT 1 FROM diary_reminders
                             WHERE id = ? AND owner_type = ? AND owner_id = ? AND type_id = ?'
                        );
                        $retainedTypeStmt->execute([$reminderId, $ownerType, $ownerId, $typeId]);
                        $isRetainedInactiveType = (bool)$retainedTypeStmt->fetchColumn();
                    }
                    if (!$typeRow || ((int)$typeRow['is_active'] !== 1 && !$isRetainedInactiveType)) {
                        throw new InvalidArgumentException('Vybraný druh připomínky již není dostupný.');
                    }
                    $typeValue = (int)$typeRow['id'];
                }

                $values = [
                    $typeValue,
                    $title,
                    $parsedDate->format('Y-m-d H:i:s'),
                    $quantity !== '' ? $quantity : null,
                    $location !== '' ? $location : null,
                    $notes !== '' ? $notes : null,
                    $repeatDaily,
                    $repeatDays,
                ];

                if ($reminderId > 0) {
                    $stmt = $pdo->prepare(
                        'UPDATE diary_reminders
                         SET type_id = ?, title = ?, remind_at = ?, quantity = ?, location = ?, notes = ?, repeat_daily = ?, repeat_days = ?
                         WHERE id = ? AND owner_type = ? AND owner_id = ?'
                    );
                    $stmt->execute(array_merge($values, [$reminderId, $ownerType, $ownerId]));
                    if ($stmt->rowCount() < 1) {
                        $existsStmt = $pdo->prepare(
                            'SELECT 1 FROM diary_reminders WHERE id = ? AND owner_type = ? AND owner_id = ?'
                        );
                        $existsStmt->execute([$reminderId, $ownerType, $ownerId]);
                        if (!$existsStmt->fetchColumn()) {
                            throw new RuntimeException('Připomínka nebyla nalezena.');
                        }
                    }
                    $flashMessage = 'Připomínka byla upravena.';
                } else {
                    $stmt = $pdo->prepare(
                        'INSERT INTO diary_reminders
                            (owner_type, owner_id, type_id, title, remind_at, quantity, location, notes, repeat_daily, repeat_days)
                         VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?)'
                    );
                    $stmt->execute(array_merge([$ownerType, $ownerId], $values));
                    $flashMessage = 'Připomínka byla přidána do diáře.';
                }
                $flashType = 'success';
            } else {
                throw new InvalidArgumentException('Neznámá akce.');
            }
        } catch (InvalidArgumentException $e) {
            $flashMessage = $e->getMessage();
        } catch (Throwable $e) {
            error_log('Diary reminder save failed: ' . get_class($e) . ': ' . $e->getMessage());
            $flashMessage = 'Připomínku se nepodařilo uložit. Zkuste to prosím znovu.';
        }
    }

    if ($flashMessage !== null && $flashType === 'success') {
        flash($flashType, $flashMessage);
        redirect(BASE_URL . '/diary.php');
    }
}

$activeTypes = [];
$upcomingReminders = [];
$pastReminders = [];
if ($schemaReady) {
    $activeTypes = $pdo->query(
        'SELECT id, name, icon_key, is_active FROM diary_reminder_types WHERE is_active = 1 ORDER BY sort_order, name'
    )->fetchAll(PDO::FETCH_ASSOC);
    $reminderStmt = $pdo->prepare(
        'SELECT r.*, t.name AS type_name, t.icon_key AS type_icon_key, t.is_active AS type_active,
                COALESCE(next_occurrence.occurrence_at, r.remind_at) AS occurrence_at
         FROM diary_reminders r
         LEFT JOIN diary_reminder_types t ON t.id = r.type_id
         ' . diaryUpcomingReminderJoinSql() . '
         WHERE r.owner_type = ? AND r.owner_id = ?
           AND ' . diaryUpcomingReminderWhereSql() . '
         ORDER BY COALESCE(next_occurrence.occurrence_at, r.remind_at) ASC
         LIMIT 100'
    );
    $reminderStmt->execute([$ownerType, $ownerId, $ownerType, $ownerId]);
    $upcomingReminders = $reminderStmt->fetchAll(PDO::FETCH_ASSOC);

    $pastStmt = $pdo->prepare(
        'SELECT r.*, t.name AS type_name, t.icon_key AS type_icon_key, t.is_active AS type_active,
                r.remind_at AS occurrence_at
         FROM diary_reminders r
         LEFT JOIN diary_reminder_types t ON t.id = r.type_id
         WHERE r.owner_type = ? AND r.owner_id = ?
           AND r.repeat_daily = 0
           AND r.repeat_days = 0
           AND (r.completed_at IS NOT NULL OR r.remind_at < NOW())
         ORDER BY COALESCE(r.completed_at, r.remind_at) DESC
         LIMIT 30'
    );
    $pastStmt->execute([$ownerType, $ownerId]);
    $pastReminders = $pastStmt->fetchAll(PDO::FETCH_ASSOC);

    $editId = (int)($_GET['edit'] ?? 0);
    if ($editId > 0) {
        $editStmt = $pdo->prepare(
            'SELECT * FROM diary_reminders WHERE id = ? AND owner_type = ? AND owner_id = ? LIMIT 1'
        );
        $editStmt->execute([$editId, $ownerType, $ownerId]);
        $editReminder = $editStmt->fetch(PDO::FETCH_ASSOC) ?: null;
        if ($editReminder && !empty($editReminder['type_id'])) {
            $currentTypeIsActive = false;
            foreach ($activeTypes as $type) {
                if ((int)$type['id'] === (int)$editReminder['type_id']) {
                    $currentTypeIsActive = true;
                    break;
                }
            }
            if (!$currentTypeIsActive) {
                $inactiveTypeStmt = $pdo->prepare(
                    'SELECT id, name FROM diary_reminder_types WHERE id = ? AND is_active = 0'
                );
                $inactiveTypeStmt->execute([(int)$editReminder['type_id']]);
                $inactiveType = $inactiveTypeStmt->fetch(PDO::FETCH_ASSOC);
                if ($inactiveType) {
                    $activeTypes[] = $inactiveType;
                }
            }
        }
    }
}

if ($isAthlete) {
    renderAthleteHeader('Diář');
} else {
    renderHeader('Diář');
}
$repeatModeForForm = (string)($formValues['repeat_mode'] ?? (
    !empty($editReminder['repeat_daily'])
        ? 'daily'
        : ((int)($editReminder['repeat_days'] ?? 0) > 0 ? 'weekdays' : 'none')
));
$selectedDaysForForm = $formValues['repeat_days'] ?? [];
if (!$formValues && (int)($editReminder['repeat_days'] ?? 0) > 0) {
    for ($day = 1; $day <= 7; $day++) {
        if (((int)$editReminder['repeat_days'] & (1 << ($day - 1))) !== 0) {
            $selectedDaysForForm[] = $day;
        }
    }
}
$defaultReminderDateTime = time() + 3600;
$reminderDateValue = (string)($formValues['remind_date'] ?? (
    $editReminder
        ? date('Y-m-d', strtotime((string)$editReminder['remind_at']))
        : date('Y-m-d', $defaultReminderDateTime)
));
$reminderTimeValue = (string)($formValues['remind_time'] ?? (
    $editReminder
        ? date('H:i', strtotime((string)$editReminder['remind_at']))
        : date('H:i', $defaultReminderDateTime)
));
?>
<style>
.diary-shell { max-width: 1180px; margin: 0 auto; }
.diary-hero {
    display: flex;
    justify-content: space-between;
    align-items: center;
    gap: 1.5rem;
    padding: clamp(1.25rem, 3vw, 2rem);
    margin-bottom: 1.75rem;
    border: 1px solid #334155;
    border-radius: 20px;
    background: linear-gradient(120deg, #1f2937 0%, #334155 72%, #3e4b5e 100%);
    color: #fff;
    box-shadow: 0 12px 30px rgba(15, 23, 42, .14);
}
.diary-hero__identity { min-width: 0; }
.diary-hero__eyebrow {
    display: inline-block;
    margin-bottom: .55rem;
    color: #f5ca55;
    font-size: .72rem;
    font-weight: 800;
    letter-spacing: .12em;
    text-transform: uppercase;
}
.diary-hero h1 {
    display: flex;
    align-items: center;
    gap: .75rem;
    margin: 0;
    font-size: clamp(1.55rem, 3vw, 2.1rem);
    font-weight: 800;
    letter-spacing: -.025em;
}
.diary-hero__icon {
    display: grid;
    flex: 0 0 2.8rem;
    width: 2.8rem;
    height: 2.8rem;
    place-items: center;
    border: 1px solid rgba(255,255,255,.2);
    border-radius: 14px;
    background: rgba(255,255,255,.09);
    color: #f5ca55;
    font-size: 1.2rem;
}
.diary-hero p { max-width: 620px; margin: .55rem 0 0; color: #cbd5e1; }
.diary-hero__actions { display: flex; flex: 0 0 auto; align-items: center; gap: 1rem; }
.diary-hero__count {
    display: flex;
    min-width: 88px;
    flex-direction: column;
    align-items: center;
    padding: .5rem .85rem;
    border: 1px solid rgba(255,255,255,.14);
    border-radius: 14px;
    background: rgba(255,255,255,.07);
}
.diary-hero__count strong { color: #f5ca55; font-size: 1.35rem; line-height: 1.2; }
.diary-hero__count span { color: #cbd5e1; font-size: .68rem; white-space: nowrap; }
.diary-create-button {
    min-height: 44px;
    padding: .65rem 1rem;
    border: 1px solid #f4cf67;
    border-radius: 12px;
    background: #ffefbd;
    color: #5b470d;
    font-weight: 800;
    box-shadow: 0 5px 14px rgba(0,0,0,.12);
}
.diary-create-button:hover,
.diary-create-button:focus-visible { border-color: #ffe08a; background: #ffe79d; color: #4a3907; }
.diary-form-card { overflow: hidden; border: 1px solid #dce3eb; border-radius: 16px; }
.diary-form-card > .card-header {
    padding: .9rem 1.15rem;
    border: 0;
    background: #212a36;
    color: #fff;
    font-weight: 800;
}
.diary-form-card > .card-body { padding: clamp(1rem, 2.5vw, 1.5rem); }
.diary-form-card .form-label { margin-bottom: .4rem; color: #344256; font-size: .9rem; font-weight: 700; }
.diary-section-heading { display: flex; justify-content: space-between; align-items: center; gap: .75rem; margin-bottom: 1rem; }
.diary-section-heading h2 { margin: 0; font-size: 1.2rem; font-weight: 800; color: #263445; }
.diary-section-heading__icon { margin-right: .55rem; color: #d7a821; }
.diary-reminder-card {
    height: 100%;
    overflow: hidden;
    border: 1px solid #e1e7ee;
    border-radius: 16px;
    background: #fff;
    box-shadow: 0 5px 16px rgba(31, 41, 55, .055);
    transition: transform .16s ease, box-shadow .16s ease;
}
.diary-reminder-card:hover { transform: translateY(-2px); box-shadow: 0 10px 24px rgba(31, 41, 55, .1); }
.diary-reminder-card__main { display: flex; align-items: flex-start; gap: 1rem; padding: 1.15rem; }
.diary-reminder-date {
    display: flex;
    flex: 0 0 76px;
    min-height: 76px;
    flex-direction: column;
    justify-content: center;
    align-items: center;
    border: 1px solid #f2df9e;
    border-radius: 14px;
    background: #fff8df;
    color: #5f4b10;
    font-variant-numeric: tabular-nums;
}
.diary-reminder-date strong { font-size: 1rem; line-height: 1.3; }
.diary-reminder-date span { font-size: 1.2rem; font-weight: 800; line-height: 1.25; }
.diary-reminder-card__content { min-width: 0; flex: 1; }
.diary-reminder-type { margin-bottom: .3rem; color: #9a7410; font-size: .7rem; font-weight: 800; letter-spacing: .07em; text-transform: uppercase; }
.diary-reminder-type i { font-size: .95rem; vertical-align: -0.08em; }
.diary-reminder-card__content h3 { margin: 0 0 .55rem; color: #263445; font-size: 1.05rem; font-weight: 800; overflow-wrap: anywhere; }
.diary-reminder-detail { margin-top: .3rem; color: #566579; font-size: .88rem; overflow-wrap: anywhere; }
.diary-reminder-detail i { width: 1rem; color: #8793a3; text-align: center; }
.diary-reminder-card__actions { display: flex; flex-direction: row; flex-wrap: nowrap; gap: .45rem; padding: .75rem 1.15rem; border-top: 1px solid #edf0f4; background: #fbfcfd; }
.diary-reminder-card__actions > a,
.diary-reminder-card__actions > form { flex: 1 1 0; min-width: 0; }
.diary-reminder-card__actions form { margin: 0; }
.diary-reminder-card__actions .btn { width: 100%; min-width: 0; white-space: normal; }
.diary-reminder-delete { border-color: #dce3eb; background: #fff; color: #5f4b10; }
.diary-reminder-delete:hover,
.diary-reminder-delete:focus-visible { border-color: #dc3545; background: #fff5f5; color: #a61e2d; }
.diary-empty-state { padding: 2rem 1rem; border: 1px dashed #d7dee7; border-radius: 16px; background: rgba(255,255,255,.72); text-align: center; }
.diary-empty-state__icon { display: grid; width: 52px; height: 52px; place-items: center; margin: 0 auto .8rem; border-radius: 16px; background: #fff5d5; color: #c99a17; font-size: 1.25rem; }
.diary-history { overflow: hidden; border: 1px solid #e1e7ee; border-radius: 14px; background: #fff; }
.diary-history > summary { padding: .9rem 1rem; color: #344256; font-weight: 800; cursor: pointer; list-style: none; }
.diary-history > summary::-webkit-details-marker { display: none; }
.diary-history__content { border-top: 1px solid #edf0f4; }
.diary-repeat-days { display: flex; flex-wrap: wrap; gap: 1rem; }
.diary-repeat-days[hidden] { display: none !important; }
@media (max-width: 767.98px) {
    .diary-hero { align-items: stretch; flex-direction: column; gap: 1rem; border-radius: 16px; }
    .diary-hero__actions { justify-content: space-between; }
    .diary-create-button { flex: 1; }
    .diary-reminder-card__main { gap: .75rem; padding: .9rem; }
    .diary-reminder-date { flex-basis: 68px; min-height: 68px; }
    .diary-reminder-card__actions { padding: .65rem .9rem; }
}
</style>

<main class="diary-shell py-3 py-md-4">
    <header class="diary-hero">
        <div class="diary-hero__identity">
            <div class="diary-hero__eyebrow">Osobní diář</div>
            <h1><span class="diary-hero__icon"><i class="fas fa-bell" aria-hidden="true"></i></span>Diář připomínek</h1>
            <p>Léky, suplementy, návštěvy i další věci, na které nechcete zapomenout.</p>
        </div>
        <?php if ($schemaReady): ?>
        <div class="diary-hero__actions">
            <div class="diary-hero__count"><strong><?= count($upcomingReminders) ?></strong><span>naplánováno</span></div>
            <button class="btn diary-create-button" type="button" data-bs-toggle="collapse" data-bs-target="#reminderFormPanel" aria-controls="reminderFormPanel" aria-expanded="<?= $editReminder || $formValues ? 'true' : 'false' ?>">
                <i class="fas fa-plus me-1"></i><?= $editReminder ? 'Upravit připomínku' : 'Nová připomínka' ?>
            </button>
        </div>
        <?php endif; ?>
    </header>

    <?php if (!$schemaReady): ?>
    <div class="alert alert-warning">
        <strong>Diář ještě není připravený.</strong>
        <?php if (!$diaryTablesReady): ?>
        Správce musí nejdříve spustit soubor <code>sql/diary.sql</code> v databázi.
        <?php elseif (!$repeatColumnReady): ?>
        Správce musí spustit soubory <code>sql/diary_daily_repeat.sql</code> a následně <code>sql/diary_weekdays.sql</code>.
        <?php elseif (!$repeatDaysColumnReady): ?>
        Správce musí nejdříve spustit soubor <code>sql/diary_weekdays.sql</code> v databázi.
        <?php elseif (!$iconColumnReady): ?>
        Správce musí nejdříve spustit soubor <code>sql/diary_type_icons.sql</code> v databázi.
        <?php else: ?>
        Diář není v databázi správně připravený.
        <?php endif; ?>
    </div>
    <?php else: ?>
    <?php if ($flashMessage !== null): ?>
    <div class="alert alert-<?= h($flashType) ?>"><?= h($flashMessage) ?></div>
    <?php endif; ?>

    <section class="mb-4" id="reminder-form">
        <div id="reminderFormPanel" class="collapse<?= $editReminder || $formValues ? ' show' : '' ?>">
            <div class="card diary-form-card shadow-sm">
                <div class="card-header">
                    <i class="fas fa-<?= $editReminder ? 'pen' : 'calendar-plus' ?> me-2 text-warning"></i><?= $editReminder ? 'Upravit připomínku' : 'Přidat připomínku' ?>
                </div>
                <div class="card-body">
                    <form method="post" class="row g-3">
                <?= csrfField() ?>
                <input type="hidden" name="action" value="save">
                <input type="hidden" name="reminder_id" value="<?= (int)($editReminder['id'] ?? 0) ?>">
                <div class="col-12 col-md-5">
                    <label class="form-label" for="reminderTitle">Co si mám připomenout?</label>
                    <input class="form-control" id="reminderTitle" name="title" maxlength="180" required
                           placeholder="Např. vzít si creatin nebo návštěva lékaře"
                           value="<?= h((string)($formValues['title'] ?? $editReminder['title'] ?? '')) ?>">
                </div>
                <div class="col-12 col-md-3">
                    <label class="form-label" for="reminderType">Druh připomínky</label>
                    <select class="form-select" id="reminderType" name="type_id">
                        <option value="0">Bez zařazení</option>
                        <?php foreach ($activeTypes as $type): ?>
                        <option value="<?= (int)$type['id'] ?>" <?= (int)($formValues['type_id'] ?? $editReminder['type_id'] ?? 0) === (int)$type['id'] ? 'selected' : '' ?>><?= h((string)$type['name']) ?><?= empty($type['is_active']) ? ' (neaktivní)' : '' ?></option>
                        <?php endforeach; ?>
                    </select>
                </div>
                <div class="col-12 col-md-2">
                    <label class="form-label" for="reminderDate">První datum</label>
                    <input class="form-control" type="date" id="reminderDate" name="remind_date" required value="<?= h($reminderDateValue) ?>">
                </div>
                <div class="col-12 col-md-2">
                    <label class="form-label" for="reminderTime">Čas upozornění</label>
                    <input class="form-control" type="time" id="reminderTime" name="remind_time" required value="<?= h($reminderTimeValue) ?>">
                </div>
                <div class="col-12 col-md-4">
                    <label class="form-label" for="reminderQuantity">Množství / dávka</label>
                    <input class="form-control" id="reminderQuantity" name="quantity" maxlength="100"
                           placeholder="Např. 5 mg, 1 tableta"
                           value="<?= h((string)($formValues['quantity'] ?? $editReminder['quantity'] ?? '')) ?>">
                </div>
                <div class="col-12 col-md-4">
                    <label class="form-label" for="reminderLocation">Místo</label>
                    <input class="form-control" id="reminderLocation" name="location" maxlength="255"
                           placeholder="Např. ordinace, adresa"
                           value="<?= h((string)($formValues['location'] ?? $editReminder['location'] ?? '')) ?>">
                </div>
                <div class="col-12 col-md-4">
                    <label class="form-label" for="reminderNotes">Poznámka</label>
                    <textarea class="form-control" id="reminderNotes" name="notes" maxlength="3000" rows="2"
                              placeholder="Volitelné podrobnosti"><?= h((string)($formValues['notes'] ?? $editReminder['notes'] ?? '')) ?></textarea>
                </div>
                <div class="col-12">
                    <fieldset>
                        <legend class="form-label">Opakování</legend>
                        <div class="d-flex flex-wrap gap-3">
                            <div class="form-check">
                                <input class="form-check-input" type="radio" id="repeatNone" name="repeat_mode" value="none" <?= $repeatModeForForm === 'none' ? 'checked' : '' ?>>
                                <label class="form-check-label" for="repeatNone">Bez opakování</label>
                            </div>
                            <div class="form-check">
                                <input class="form-check-input" type="radio" id="repeatDaily" name="repeat_mode" value="daily" <?= $repeatModeForForm === 'daily' ? 'checked' : '' ?>>
                                <label class="form-check-label" for="repeatDaily">Každý den</label>
                            </div>
                            <div class="form-check">
                                <input class="form-check-input" type="radio" id="repeatWeekdays" name="repeat_mode" value="weekdays" <?= $repeatModeForForm === 'weekdays' ? 'checked' : '' ?>>
                                <label class="form-check-label" for="repeatWeekdays">Vybrané dny</label>
                            </div>
                        </div>
                        <div id="repeatWeekdayChoices" class="diary-repeat-days mt-3" <?= $repeatModeForForm === 'weekdays' ? '' : 'hidden' ?>>
                            <?php foreach ([1 => 'Pondělí', 2 => 'Úterý', 3 => 'Středa', 4 => 'Čtvrtek', 5 => 'Pátek', 6 => 'Sobota', 7 => 'Neděle'] as $day => $label): ?>
                            <div class="form-check">
                                <input class="form-check-input" type="checkbox" id="repeatDay<?= $day ?>" name="repeat_days[]" value="<?= $day ?>" <?= in_array($day, $selectedDaysForForm, true) ? 'checked' : '' ?>>
                                <label class="form-check-label" for="repeatDay<?= $day ?>"><?= $label ?></label>
                            </div>
                            <?php endforeach; ?>
                        </div>
                        <div class="form-text">Vyberte den nebo dny. Opakování začne od prvního data a pokračuje, dokud ho nevypnete nebo připomínku nesmažete.</div>
                    </fieldset>
                </div>
                <div class="col-12 d-flex gap-2">
                    <button class="btn btn-warning fw-bold" type="submit"><i class="fas fa-save me-1"></i><?= $editReminder ? 'Uložit změny' : 'Přidat do diáře' ?></button>
                    <?php if ($editReminder): ?><a href="<?= BASE_URL ?>/diary.php" class="btn btn-outline-secondary">Zrušit úpravu</a><?php endif; ?>
                    <button class="btn btn-outline-secondary" type="button" data-bs-toggle="collapse" data-bs-target="#reminderFormPanel" aria-controls="reminderFormPanel">Zavřít</button>
                </div>
            </form>
                </div>
            </div>
        </div>
    </section>

    <section class="mb-4">
        <div class="diary-section-heading">
            <h2><i class="fas fa-clock diary-section-heading__icon" aria-hidden="true"></i>Aktivní připomínky</h2>
            <span class="badge rounded-pill text-bg-light border"><?= count($upcomingReminders) ?></span>
        </div>
        <?php if (!$upcomingReminders): ?>
        <div class="diary-empty-state">
            <span class="diary-empty-state__icon"><i class="fas fa-calendar-check" aria-hidden="true"></i></span>
            <div class="fw-bold mb-1">Zatím tu nic není</div>
            <p class="text-muted mb-3">Přidejte si první připomínku a mějte důležité věci na jednom místě.</p>
            <button class="btn btn-sm btn-outline-warning fw-bold" type="button" data-bs-toggle="collapse" data-bs-target="#reminderFormPanel" aria-controls="reminderFormPanel">Vytvořit připomínku</button>
        </div>
        <?php else: ?>
        <div class="row g-3">
            <?php foreach ($upcomingReminders as $reminder): ?>
            <div class="col-12 col-lg-6">
                <article class="diary-reminder-card">
                    <div class="diary-reminder-card__main">
                        <time class="diary-reminder-date" datetime="<?= h(date('Y-m-d\TH:i:s', strtotime((string)$reminder['occurrence_at']))) ?>">
                            <strong><?= h(date('d.m.', strtotime((string)$reminder['occurrence_at']))) ?></strong>
                            <span><?= h(date('H:i', strtotime((string)$reminder['occurrence_at']))) ?></span>
                        </time>
                        <div class="diary-reminder-card__content">
                            <div class="diary-reminder-type"><i class="fas <?= h(diaryReminderIconClass((string)($reminder['type_icon_key'] ?? 'bell'))) ?> me-1" aria-hidden="true"></i><?= h((string)($reminder['type_name'] ?? 'Bez zařazení')) ?></div>
                            <h3><?= h((string)$reminder['title']) ?></h3>
                            <?php if ((int)$reminder['repeat_daily'] === 1): ?>
                            <span class="badge rounded-pill text-bg-light border mb-1"><i class="fas fa-repeat me-1"></i>Každý den</span>
                            <?php elseif ((int)$reminder['repeat_days'] > 0): ?>
                            <span class="badge rounded-pill text-bg-light border mb-1"><i class="fas fa-repeat me-1"></i><?= h(diaryRepeatDaysLabel((int)$reminder['repeat_days'])) ?></span>
                            <?php endif; ?>
                            <?php if (!empty($reminder['quantity'])): ?><div class="diary-reminder-detail"><i class="fas fa-hashtag me-2"></i><?= h((string)$reminder['quantity']) ?></div><?php endif; ?>
                            <?php if (!empty($reminder['location'])): ?><div class="diary-reminder-detail"><i class="fas fa-location-dot me-2"></i><?= h((string)$reminder['location']) ?></div><?php endif; ?>
                            <?php if (!empty($reminder['notes'])): ?><div class="diary-reminder-detail mt-2"><?= nl2br(h((string)$reminder['notes'])) ?></div><?php endif; ?>
                        </div>
                    </div>
                    <div class="diary-reminder-card__actions">
                        <a class="btn btn-sm btn-outline-primary" href="<?= BASE_URL ?>/diary.php?edit=<?= (int)$reminder['id'] ?>#reminder-form"><i class="fas fa-pen me-1"></i>Upravit</a>
                        <form method="post">
                            <?= csrfField() ?><input type="hidden" name="action" value="toggle_completed"><input type="hidden" name="reminder_id" value="<?= (int)$reminder['id'] ?>">
                            <button class="btn btn-sm btn-outline-success" type="submit" title="<?= ((int)$reminder['repeat_daily'] === 1 || (int)$reminder['repeat_days'] > 0) ? 'Označí tento výskyt jako splněný; připomínka se objeví při dalším opakování.' : 'Označí připomínku jako splněnou a přesune ji do části Prošlé.' ?>">
                                <i class="fas fa-check me-1"></i>Hotovo
                            </button>
                        </form>
                        <form method="post" onsubmit="return confirm('Opravdu smazat tuto připomínku?');">
                            <?= csrfField() ?><input type="hidden" name="action" value="delete"><input type="hidden" name="reminder_id" value="<?= (int)$reminder['id'] ?>">
                            <button class="btn btn-sm diary-reminder-delete" type="submit" aria-label="Smazat připomínku" title="Smazat připomínku">
                                <i class="fas fa-trash me-1"></i>Smazat
                            </button>
                        </form>
                    </div>
                </article>
            </div>
            <?php endforeach; ?>
        </div>
        <?php endif; ?>
    </section>

    <?php if ($pastReminders): ?>
    <section class="mt-4">
        <details class="diary-history">
            <summary><i class="fas fa-clipboard-check me-2 text-success"></i>Prošlé <span class="badge rounded-pill text-bg-light border ms-1"><?= count($pastReminders) ?></span></summary>
            <div class="diary-history__content list-group list-group-flush">
            <?php foreach ($pastReminders as $reminder): ?>
            <div class="list-group-item d-flex justify-content-between align-items-center flex-wrap gap-2 py-3 <?= !empty($reminder['completed_at']) ? 'text-muted' : '' ?>">
                <div>
                    <strong><i class="fas <?= h(diaryReminderIconClass((string)($reminder['type_icon_key'] ?? 'bell'))) ?> me-1" aria-hidden="true"></i><?= h((string)$reminder['title']) ?></strong>
                    <span class="small ms-2"><?= h(date('d.m.Y H:i', strtotime((string)$reminder['occurrence_at']))) ?></span>
                    <?php if ((int)$reminder['repeat_daily'] === 1): ?>
                    <span class="badge text-bg-light border ms-2"><i class="fas fa-repeat me-1"></i>Každý den</span>
                    <?php elseif ((int)$reminder['repeat_days'] > 0): ?>
                    <span class="badge text-bg-light border ms-2"><i class="fas fa-repeat me-1"></i><?= h(diaryRepeatDaysLabel((int)$reminder['repeat_days'])) ?></span>
                    <?php endif; ?>
                    <?php if (!empty($reminder['completed_at'])): ?><span class="badge text-bg-success ms-2">Splněno</span><?php else: ?><span class="badge text-bg-secondary ms-2">Zmeškáno</span><?php endif; ?>
                </div>
                <div class="d-flex gap-2">
                    <form method="post">
                        <?= csrfField() ?><input type="hidden" name="action" value="toggle_completed"><input type="hidden" name="reminder_id" value="<?= (int)$reminder['id'] ?>">
                        <button class="btn btn-sm btn-outline-secondary" type="submit"><?= !empty($reminder['completed_at']) ? 'Vrátit mezi plánované' : 'Označit jako hotové' ?></button>
                    </form>
                    <form method="post" onsubmit="return confirm('Opravdu smazat tuto připomínku?');">
                        <?= csrfField() ?><input type="hidden" name="action" value="delete"><input type="hidden" name="reminder_id" value="<?= (int)$reminder['id'] ?>">
                        <button class="btn btn-sm btn-outline-danger" type="submit" aria-label="Smazat připomínku"><i class="fas fa-trash"></i></button>
                    </form>
                </div>
            </div>
            <?php endforeach; ?>
            </div>
        </details>
    </section>
    <?php endif; ?>
    <?php endif; ?>
</main>
<script>
(function () {
    var modeOptions = document.querySelectorAll('input[name="repeat_mode"]');
    var weekdayChoices = document.getElementById('repeatWeekdayChoices');
    if (!weekdayChoices || !modeOptions.length) {
        return;
    }

    function updateWeekdayVisibility() {
        var selectedMode = document.querySelector('input[name="repeat_mode"]:checked');
        weekdayChoices.hidden = !selectedMode || selectedMode.value !== 'weekdays';
    }

    modeOptions.forEach(function (option) {
        option.addEventListener('change', updateWeekdayVisibility);
    });
    updateWeekdayVisibility();
}());
</script>
<?php
if ($isAthlete) {
    renderAthleteFooter();
} else {
    renderFooter();
}
