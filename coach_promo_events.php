<?php
// coach_promo_events.php – správa akcí trenéra (soustředění, workshopy, školení…)
require_once __DIR__ . '/includes/auth.php';
require_once __DIR__ . '/includes/functions.php';
require_once __DIR__ . '/includes/coach_promo_events.php';
require_once __DIR__ . '/includes/header.php';

requireLogin();
$coachId = (int)getCurrentCoachId();
$pdo     = getDB();

coachPromoEventsEnsureSchema($pdo);

$allowedImageExts = ['jpg', 'jpeg', 'png', 'gif', 'webp'];

function coachPromoEventLoadOwn(PDO $pdo, int $coachId, int $eventId): ?array {
    $stmt = $pdo->prepare('SELECT * FROM coach_promo_events WHERE id = ? AND coach_id = ? LIMIT 1');
    $stmt->execute([$eventId, $coachId]);
    $event = $stmt->fetch(PDO::FETCH_ASSOC);
    return $event ?: null;
}

function coachPromoEventDeleteImage(int $coachId, ?string $imagePath): void {
    $imagePath = (string)$imagePath;
    if ($imagePath === '' || str_contains($imagePath, '/') || str_contains($imagePath, '\\')) {
        return;
    }
    $full = coachPromoEventUploadDir($coachId) . $imagePath;
    if (is_file($full)) {
        @unlink($full);
    }
}

function coachPromoEventNormalizeUrl(string $url): ?string {
    $url = trim($url);
    if ($url === '') {
        return null;
    }
    if (!preg_match('~^https?://~i', $url)) {
        $url = 'https://' . $url;
    }
    if (!filter_var($url, FILTER_VALIDATE_URL)) {
        return null;
    }
    return mb_substr($url, 0, 500);
}

$errors = [];

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (!verifyCsrf($_POST['csrf_token'] ?? '')) {
        flash('danger', 'Neplatný bezpečnostní token.');
        redirect(BASE_URL . '/coach_promo_events.php');
    }

    $action = (string)($_POST['action'] ?? '');

    if ($action === 'delete') {
        $eventId = intParam($_POST, 'event_id');
        $event = coachPromoEventLoadOwn($pdo, $coachId, $eventId);
        if ($event) {
            coachPromoEventDeleteImage($coachId, $event['image_path'] ?? null);
            $pdo->prepare('DELETE FROM coach_promo_events WHERE id = ? AND coach_id = ?')->execute([$eventId, $coachId]);
            flash('success', 'Akce byla smazána.');
        }
        redirect(BASE_URL . '/coach_promo_events.php');
    }

    if ($action === 'toggle') {
        $eventId = intParam($_POST, 'event_id');
        $event = coachPromoEventLoadOwn($pdo, $coachId, $eventId);
        if ($event) {
            $newState = ((int)$event['is_active']) === 1 ? 0 : 1;
            $pdo->prepare('UPDATE coach_promo_events SET is_active = ? WHERE id = ? AND coach_id = ?')
                ->execute([$newState, $eventId, $coachId]);
            flash('success', $newState === 1 ? 'Akce byla aktivována.' : 'Akce byla skryta.');
        }
        redirect(BASE_URL . '/coach_promo_events.php');
    }

    if ($action === 'save') {
        $eventId = intParam($_POST, 'event_id');
        $editedEvent = $eventId > 0 ? coachPromoEventLoadOwn($pdo, $coachId, $eventId) : null;
        if ($eventId > 0 && !$editedEvent) {
            flash('danger', 'Akce nebyla nalezena.');
            redirect(BASE_URL . '/coach_promo_events.php');
        }

        $title       = mb_substr(trim((string)($_POST['title'] ?? '')), 0, 190);
        $description = trim((string)($_POST['description'] ?? ''));
        $dateFrom    = trim((string)($_POST['date_from'] ?? ''));
        $dateTo      = trim((string)($_POST['date_to'] ?? ''));
        $eventUrlRaw = (string)($_POST['event_url'] ?? '');
        $resUrlRaw   = (string)($_POST['reservation_url'] ?? '');
        $eventLabel  = mb_substr(trim((string)($_POST['event_url_label'] ?? '')), 0, 100);
        $resLabel    = mb_substr(trim((string)($_POST['reservation_url_label'] ?? '')), 0, 100);
        $isActive    = isset($_POST['is_active']) ? 1 : 0;
        $removeImage = isset($_POST['remove_image']);
        $capacityRaw = trim((string)($_POST['capacity'] ?? ''));
        $registeredRaw = trim((string)($_POST['registered_count'] ?? '0'));
        $priceRaw = str_replace(',', '.', trim((string)($_POST['price'] ?? '0')));

        if ($title === '') {
            $errors[] = 'Vyplňte název akce.';
        }

        $capacity = null;
        if ($capacityRaw !== '') {
            $capacityValue = filter_var($capacityRaw, FILTER_VALIDATE_INT, [
                'options' => ['min_range' => 1, 'max_range' => 4294967295],
            ]);
            if ($capacityValue === false) {
                $errors[] = 'Kapacita musí být celé číslo větší než 0.';
            } else {
                $capacity = $capacityValue;
            }
        }

        $registeredValue = filter_var($registeredRaw, FILTER_VALIDATE_INT, [
            'options' => ['min_range' => 0, 'max_range' => 4294967295],
        ]);
        if ($registeredValue === false) {
            $errors[] = 'Počet přihlášených musí být celé číslo 0 nebo vyšší.';
            $registeredValue = 0;
        }

        if ($priceRaw === '') {
            $priceRaw = '0';
        }
        if (!preg_match('/^\d{1,8}(?:\.\d{1,2})?$/D', $priceRaw)) {
            $errors[] = 'Cena musí být nezáporné číslo (nejvýše dvě desetinná místa).';
            $priceValue = '0.00';
        } else {
            $priceValue = number_format((float)$priceRaw, 2, '.', '');
        }

        $validateDate = static function (string $value): ?string {
            if ($value === '') {
                return null;
            }
            $dt = DateTime::createFromFormat('Y-m-d', $value);
            return ($dt && $dt->format('Y-m-d') === $value) ? $value : false;
        };
        $dateFrom = $validateDate($dateFrom);
        $dateTo   = $validateDate($dateTo);
        if ($dateFrom === false || $dateTo === false) {
            $errors[] = 'Neplatný formát data.';
            $dateFrom = $dateFrom === false ? null : $dateFrom;
            $dateTo   = $dateTo === false ? null : $dateTo;
        }
        if ($dateFrom !== null && $dateTo !== null && $dateTo < $dateFrom) {
            $errors[] = 'Datum konce nesmí být před datem začátku.';
        }
        if ($dateFrom === null && $dateTo !== null) {
            $dateFrom = $dateTo;
            $dateTo = null;
        }

        $eventUrl = coachPromoEventNormalizeUrl($eventUrlRaw);
        if (trim($eventUrlRaw) !== '' && $eventUrl === null) {
            $errors[] = 'Odkaz na stránku akce není platná adresa.';
        }
        $reservationUrl = coachPromoEventNormalizeUrl($resUrlRaw);
        if (trim($resUrlRaw) !== '' && $reservationUrl === null) {
            $errors[] = 'Odkaz na rezervaci není platná adresa.';
        }

        // Upload obrázku
        $newImageName = null;
        $imageFile = $_FILES['image'] ?? null;
        if ($imageFile && ($imageFile['error'] ?? UPLOAD_ERR_NO_FILE) !== UPLOAD_ERR_NO_FILE) {
            if ($imageFile['error'] !== UPLOAD_ERR_OK) {
                $errors[] = 'Obrázek se nepodařilo nahrát.';
            } elseif ((int)$imageFile['size'] > 10 * 1024 * 1024) {
                $errors[] = 'Obrázek může mít maximálně 10 MB.';
            } else {
                $ext = strtolower(pathinfo((string)$imageFile['name'], PATHINFO_EXTENSION));
                $mime = @mime_content_type((string)$imageFile['tmp_name']) ?: '';
                if (!in_array($ext, $allowedImageExts, true) || !str_starts_with($mime, 'image/')) {
                    $errors[] = 'Povolené formáty obrázku: JPG, PNG, GIF, WEBP.';
                } else {
                    $uploadDir = coachPromoEventUploadDir($coachId);
                    if (!is_dir($uploadDir)) {
                        mkdir($uploadDir, 0755, true);
                    }
                    $newImageName = time() . '_' . bin2hex(random_bytes(6)) . '.' . $ext;
                    if (!move_uploaded_file((string)$imageFile['tmp_name'], $uploadDir . $newImageName)) {
                        $errors[] = 'Obrázek se nepodařilo uložit.';
                        $newImageName = null;
                    }
                }
            }
        }

        if (empty($errors)) {
            if ($editedEvent) {
                $imagePath = $editedEvent['image_path'];
                if ($newImageName !== null || $removeImage) {
                    coachPromoEventDeleteImage($coachId, $imagePath);
                    $imagePath = $newImageName;
                }
                $pdo->prepare(
                    'UPDATE coach_promo_events
                     SET title = ?, description = ?, date_from = ?, date_to = ?, image_path = ?,
                         capacity = ?, registered_count = ?, price = ?,
                         event_url = ?, event_url_label = ?, reservation_url = ?, reservation_url_label = ?, is_active = ?
                     WHERE id = ? AND coach_id = ?'
                )->execute([
                    $title, $description !== '' ? $description : null, $dateFrom, $dateTo, $imagePath,
                    $capacity, $registeredValue, $priceValue,
                    $eventUrl, $eventLabel !== '' ? $eventLabel : null,
                    $reservationUrl, $resLabel !== '' ? $resLabel : null,
                    $isActive, $eventId, $coachId,
                ]);
                flash('success', 'Akce byla upravena.');
            } else {
                $pdo->prepare(
                    'INSERT INTO coach_promo_events
                        (coach_id, title, description, date_from, date_to, image_path,
                         capacity, registered_count, price,
                         event_url, event_url_label, reservation_url, reservation_url_label, is_active)
                     VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)'
                )->execute([
                    $coachId, $title, $description !== '' ? $description : null, $dateFrom, $dateTo, $newImageName,
                    $capacity, $registeredValue, $priceValue,
                    $eventUrl, $eventLabel !== '' ? $eventLabel : null,
                    $reservationUrl, $resLabel !== '' ? $resLabel : null,
                    $isActive,
                ]);
                flash('success', 'Akce byla vytvořena. Sportovci ji nyní uvidí na svém dashboardu.');
            }
            redirect(BASE_URL . '/coach_promo_events.php');
        }

        // Při chybě zahodíme čerstvě nahraný obrázek, formulář se zobrazí znovu.
        if ($newImageName !== null) {
            coachPromoEventDeleteImage($coachId, $newImageName);
        }
    }
}

$editId = intParam($_GET, 'edit');
$editingEvent = $editId > 0 ? coachPromoEventLoadOwn($pdo, $coachId, $editId) : null;
$showForm = $editingEvent !== null || isset($_GET['new']) || !empty($errors);

// Hodnoty formuláře (při chybě z POST, jinak z editované akce)
$formValues = [
    'title'                 => (string)($_POST['title'] ?? $editingEvent['title'] ?? ''),
    'description'           => (string)($_POST['description'] ?? $editingEvent['description'] ?? ''),
    'date_from'             => (string)($_POST['date_from'] ?? $editingEvent['date_from'] ?? ''),
    'date_to'               => (string)($_POST['date_to'] ?? $editingEvent['date_to'] ?? ''),
    'capacity'              => (string)($_POST['capacity'] ?? $editingEvent['capacity'] ?? ''),
    'registered_count'      => (string)($_POST['registered_count'] ?? $editingEvent['registered_count'] ?? '0'),
    'price'                 => str_replace(',', '.', (string)($_POST['price'] ?? $editingEvent['price'] ?? '0.00')),
    'event_url'             => (string)($_POST['event_url'] ?? $editingEvent['event_url'] ?? ''),
    'event_url_label'       => (string)($_POST['event_url_label'] ?? $editingEvent['event_url_label'] ?? ''),
    'reservation_url'       => (string)($_POST['reservation_url'] ?? $editingEvent['reservation_url'] ?? ''),
    'reservation_url_label' => (string)($_POST['reservation_url_label'] ?? $editingEvent['reservation_url_label'] ?? ''),
    'is_active'             => $_SERVER['REQUEST_METHOD'] === 'POST'
        ? isset($_POST['is_active'])
        : (int)($editingEvent['is_active'] ?? 1) === 1,
];

$eventsStmt = $pdo->prepare(
    'SELECT * FROM coach_promo_events
     WHERE coach_id = ?
     ORDER BY is_active DESC, (date_from IS NULL) ASC, date_from ASC, id DESC'
);
$eventsStmt->execute([$coachId]);
$events = $eventsStmt->fetchAll(PDO::FETCH_ASSOC);

renderHeader('Moje akce');
?>

<div class="d-flex justify-content-between align-items-center mb-4 flex-wrap gap-2">
    <div class="d-flex align-items-center gap-3">
        <a href="<?= BASE_URL ?>/dashboard.php" class="btn btn-outline-secondary btn-sm">
            <i class="fas fa-arrow-left"></i>
        </a>
        <h2 class="mb-0"><i class="fas fa-bullhorn me-2 text-warning"></i>Moje akce</h2>
    </div>
    <?php if (!$showForm): ?>
    <a href="<?= BASE_URL ?>/coach_promo_events.php?new=1" class="btn btn-warning fw-bold">
        <i class="fas fa-plus me-1"></i>Nová akce
    </a>
    <?php endif; ?>
</div>

<div class="alert alert-light border mb-4">
    <i class="fas fa-lightbulb me-1 text-warning"></i>
    Soustředění, cvičící víkendy, workshopy či školení. Aktivní akce se vašim sportovcům zobrazují
    jako miniatury přímo na jejich dashboardu – po kliknutí uvidí detail akce s popisem a tlačítky.
</div>

<?php if (!empty($errors)): ?>
<div class="alert alert-danger">
    <ul class="mb-0"><?php foreach ($errors as $error): ?><li><?= h($error) ?></li><?php endforeach; ?></ul>
</div>
<?php endif; ?>

<?php if ($showForm): ?>
<div class="card border-0 shadow-sm mb-4">
    <div class="card-header bg-dark text-white fw-bold">
        <i class="fas fa-<?= $editingEvent ? 'pen' : 'plus' ?> me-2 text-warning"></i>
        <?= $editingEvent ? 'Upravit akci' : 'Nová akce' ?>
    </div>
    <div class="card-body p-4">
        <form method="post" enctype="multipart/form-data">
            <input type="hidden" name="csrf_token" value="<?= csrfToken() ?>">
            <input type="hidden" name="action" value="save">
            <?php if ($editingEvent): ?>
            <input type="hidden" name="event_id" value="<?= (int)$editingEvent['id'] ?>">
            <?php endif; ?>

            <div class="mb-3">
                <label class="form-label fw-semibold">Název akce *</label>
                <input type="text" name="title" class="form-control" maxlength="190" required
                       value="<?= h($formValues['title']) ?>" placeholder="např. Letní soustředění Lipno 2026">
            </div>

            <div class="row g-3 mb-3">
                <div class="col-sm-6">
                    <label class="form-label fw-semibold">Datum od <small class="text-muted">(nebo jediný den)</small></label>
                    <input type="date" name="date_from" class="form-control" value="<?= h($formValues['date_from']) ?>">
                </div>
                <div class="col-sm-6">
                    <label class="form-label fw-semibold">Datum do <small class="text-muted">(volitelné)</small></label>
                    <input type="date" name="date_to" class="form-control" value="<?= h($formValues['date_to']) ?>">
                </div>
            </div>

            <div class="row g-3 mb-3">
                <div class="col-sm-4">
                    <label class="form-label fw-semibold">Kapacita <small class="text-muted">(volitelné)</small></label>
                    <input type="number" name="capacity" class="form-control" min="1" max="4294967295" step="1"
                           value="<?= h($formValues['capacity']) ?>" placeholder="např. 35">
                    <div class="form-text">Prázdné pole znamená, že kapacita není sledována.</div>
                </div>
                <div class="col-sm-4">
                    <label class="form-label fw-semibold">Přihlášeno</label>
                    <input type="number" name="registered_count" class="form-control" min="0" max="4294967295" step="1"
                           value="<?= h($formValues['registered_count']) ?>">
                    <div class="form-text">Počet upravujete ručně podle registrací.</div>
                </div>
                <div class="col-sm-4">
                    <label class="form-label fw-semibold">Cena</label>
                    <div class="input-group">
                        <input type="number" name="price" class="form-control" min="0" max="99999999.99" step="0.01"
                               value="<?= h($formValues['price']) ?>">
                        <span class="input-group-text">Kč</span>
                    </div>
                    <div class="form-text">Cena 0 Kč se zobrazí jako Zdarma.</div>
                </div>
            </div>

            <div class="mb-3">
                <label class="form-label fw-semibold">Popis akce</label>
                <textarea name="description" class="form-control" rows="5" maxlength="5000"
                          placeholder="Co účastníky čeká, pro koho je akce určená, cena, místo…"><?= h($formValues['description']) ?></textarea>
            </div>

            <div class="mb-3">
                <label class="form-label fw-semibold">Obrázek akce <small class="text-muted">(volitelný, JPG/PNG/GIF/WEBP, max 10 MB)</small></label>
                <?php $currentImageUrl = $editingEvent ? coachPromoEventImageUrl($editingEvent) : null; ?>
                <?php if ($currentImageUrl): ?>
                <div class="d-flex align-items-center gap-3 mb-2">
                    <img src="<?= $currentImageUrl ?>" alt="Obrázek akce"
                         style="width:90px;height:90px;object-fit:cover;border-radius:.5rem">
                    <div class="form-check">
                        <input class="form-check-input" type="checkbox" name="remove_image" id="removeImage">
                        <label class="form-check-label" for="removeImage">Odstranit stávající obrázek</label>
                    </div>
                </div>
                <?php endif; ?>
                <input type="file" name="image" class="form-control" accept="image/jpeg,image/png,image/gif,image/webp">
            </div>

            <hr>
            <div class="fw-bold mb-2"><i class="fas fa-link me-1 text-warning"></i>Volitelná tlačítka</div>

            <div class="row g-3 mb-3">
                <div class="col-md-7">
                    <label class="form-label fw-semibold">Odkaz na stránku akce</label>
                    <input type="url" name="event_url" class="form-control" maxlength="500"
                           value="<?= h($formValues['event_url']) ?>" placeholder="https://…">
                </div>
                <div class="col-md-5">
                    <label class="form-label fw-semibold">Text tlačítka</label>
                    <input type="text" name="event_url_label" class="form-control" maxlength="100"
                           value="<?= h($formValues['event_url_label']) ?>" placeholder="Více informací">
                </div>
            </div>

            <div class="row g-3 mb-3">
                <div class="col-md-7">
                    <label class="form-label fw-semibold">Odkaz na rezervaci</label>
                    <input type="url" name="reservation_url" class="form-control" maxlength="500"
                           value="<?= h($formValues['reservation_url']) ?>" placeholder="https://…">
                </div>
                <div class="col-md-5">
                    <label class="form-label fw-semibold">Text tlačítka</label>
                    <input type="text" name="reservation_url_label" class="form-control" maxlength="100"
                           value="<?= h($formValues['reservation_url_label']) ?>" placeholder="Rezervovat místo">
                </div>
            </div>

            <div class="form-check form-switch mb-4">
                <input class="form-check-input" type="checkbox" role="switch" name="is_active" id="isActive"
                       <?= $formValues['is_active'] ? 'checked' : '' ?>>
                <label class="form-check-label fw-semibold" for="isActive">Zobrazit sportovcům na dashboardu</label>
            </div>

            <div class="d-flex gap-2">
                <button type="submit" class="btn btn-warning fw-bold px-4">
                    <i class="fas fa-save me-1"></i><?= $editingEvent ? 'Uložit změny' : 'Vytvořit akci' ?>
                </button>
                <a href="<?= BASE_URL ?>/coach_promo_events.php" class="btn btn-outline-secondary">Zrušit</a>
            </div>
        </form>
    </div>
</div>
<?php endif; ?>

<?php if (empty($events)): ?>
    <?php if (!$showForm): ?>
    <div class="alert alert-light border text-center py-5">
        <i class="fas fa-bullhorn fa-3x text-muted mb-3 d-block"></i>
        <p class="text-muted mb-3">Zatím nemáte žádnou akci.</p>
        <a href="<?= BASE_URL ?>/coach_promo_events.php?new=1" class="btn btn-warning fw-bold">
            <i class="fas fa-plus me-1"></i>Vytvořit první akci
        </a>
    </div>
    <?php endif; ?>
<?php else: ?>
<div class="row g-3">
    <?php foreach ($events as $event): ?>
    <?php
        $imageUrl = coachPromoEventImageUrl($event);
        $isActive = (int)$event['is_active'] === 1;
        $dateLabel = coachPromoEventDateLabel($event['date_from'] ?? null, $event['date_to'] ?? null);
        $capacityInfo = coachPromoEventCapacityInfo($event);
        $priceLabel = coachPromoEventPriceLabel($event);
        $isPast = (!empty($event['date_to']) && $event['date_to'] < date('Y-m-d'))
            || (empty($event['date_to']) && !empty($event['date_from']) && $event['date_from'] < date('Y-m-d'));
    ?>
    <div class="col-md-6 col-xl-4">
        <div class="card border-0 shadow-sm h-100 <?= $isActive ? '' : 'opacity-75' ?>">
            <?php if ($imageUrl): ?>
            <img src="<?= $imageUrl ?>" alt="<?= h((string)$event['title']) ?>"
                 style="width:100%;height:150px;object-fit:cover;border-radius:.375rem .375rem 0 0">
            <?php else: ?>
            <div class="d-flex align-items-center justify-content-center bg-dark"
                 style="height:150px;border-radius:.375rem .375rem 0 0">
                <i class="fas fa-bullhorn text-warning" style="font-size:2.5rem"></i>
            </div>
            <?php endif; ?>
            <div class="card-body p-3">
                <div class="d-flex justify-content-between align-items-start gap-2 mb-1">
                    <div class="fw-bold"><?= h((string)$event['title']) ?></div>
                    <?php if (!$isActive): ?>
                    <span class="badge bg-secondary">Skryto</span>
                    <?php elseif ($isPast): ?>
                    <span class="badge bg-dark">Proběhlo</span>
                    <?php else: ?>
                    <span class="badge bg-success">Zobrazuje se</span>
                    <?php endif; ?>
                </div>
                <div class="small text-muted mb-2">
                    <i class="far fa-calendar me-1"></i><?= h($dateLabel) ?>
                </div>
                <div class="d-flex flex-wrap gap-1 mb-2">
                    <span class="badge bg-warning-subtle text-dark border"><?= h($priceLabel) ?></span>
                    <?php if ($capacityInfo !== null): ?>
                    <span class="badge <?= $capacityInfo['is_full'] ? 'bg-danger' : 'bg-success' ?>">
                        <?= $capacityInfo['is_full']
                            ? 'Vyprodáno · ' . (int)$capacityInfo['registered'] . '/' . (int)$capacityInfo['capacity']
                            : 'Volná místa: ' . (int)$capacityInfo['remaining'] . ' · ' . (int)$capacityInfo['registered'] . '/' . (int)$capacityInfo['capacity'] ?>
                    </span>
                    <?php endif; ?>
                </div>
                <?php if (!empty($event['description'])): ?>
                <div class="small text-muted mb-2"><?= h(mb_strimwidth((string)$event['description'], 0, 120, '…')) ?></div>
                <?php endif; ?>
                <div class="d-flex flex-wrap gap-1 small mb-2">
                    <?php if (!empty($event['event_url'])): ?>
                    <span class="badge bg-light text-dark border"><i class="fas fa-link me-1"></i>Stránka akce</span>
                    <?php endif; ?>
                    <?php if (!empty($event['reservation_url'])): ?>
                    <span class="badge bg-light text-dark border"><i class="fas fa-ticket me-1"></i>Rezervace</span>
                    <?php endif; ?>
                </div>
                <div class="d-flex flex-wrap gap-2">
                    <a href="<?= BASE_URL ?>/coach_promo_events.php?edit=<?= (int)$event['id'] ?>" class="btn btn-sm btn-outline-primary">
                        <i class="fas fa-pen me-1"></i>Upravit
                    </a>
                    <form method="post" class="d-inline">
                        <input type="hidden" name="csrf_token" value="<?= csrfToken() ?>">
                        <input type="hidden" name="action" value="toggle">
                        <input type="hidden" name="event_id" value="<?= (int)$event['id'] ?>">
                        <button type="submit" class="btn btn-sm btn-outline-secondary">
                            <i class="fas fa-eye<?= $isActive ? '-slash' : '' ?> me-1"></i><?= $isActive ? 'Skrýt' : 'Aktivovat' ?>
                        </button>
                    </form>
                    <form method="post" class="d-inline" onsubmit="return confirm('Opravdu smazat tuto akci?');">
                        <input type="hidden" name="csrf_token" value="<?= csrfToken() ?>">
                        <input type="hidden" name="action" value="delete">
                        <input type="hidden" name="event_id" value="<?= (int)$event['id'] ?>">
                        <button type="submit" class="btn btn-sm btn-outline-danger">
                            <i class="fas fa-trash me-1"></i>Smazat
                        </button>
                    </form>
                </div>
            </div>
        </div>
    </div>
    <?php endforeach; ?>
</div>
<?php endif; ?>

<?php renderFooter(); ?>
