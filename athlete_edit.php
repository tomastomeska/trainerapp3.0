<?php
require_once __DIR__ . '/includes/auth.php';
require_once __DIR__ . '/includes/functions.php';
require_once __DIR__ . '/includes/online_training.php';
require_once __DIR__ . '/includes/header.php';

requireLogin();

$coachId   = getCurrentCoachId();
$athleteId = intParam($_GET, 'id');
$error     = null;
$athleteGenderOptions = [
    'unknown' => 'Neuvedeno',
    'female' => 'Žena',
    'male' => 'Muž',
    'other' => 'Jiné',
    'prefer_not_say' => 'Nechce uvádět',
];

$defaultReturnUrl = BASE_URL . '/athlete_detail.php?id=' . $athleteId;
$returnToRaw = trim((string)($_GET['return_to'] ?? $_POST['return_to'] ?? ''));
$returnTo = $defaultReturnUrl;
if ($returnToRaw !== '' && str_starts_with($returnToRaw, BASE_URL . '/')) {
    $returnTo = $returnToRaw;
}

$pdo  = getDB();
try {
    $onlineRateColumn = $pdo->query("SHOW COLUMNS FROM athletes LIKE 'online_training_rate'");
    if ($onlineRateColumn !== false && !$onlineRateColumn->fetch()) {
        $pdo->exec('ALTER TABLE athletes ADD COLUMN online_training_rate DECIMAL(10,2) NULL AFTER training_rate');
    }
} catch (Throwable $e) {
    // The explicit online training migration remains the source of truth.
}
try {
    $stmtGenderCol = $pdo->query("SHOW COLUMNS FROM athletes LIKE 'gender'");
    if ($stmtGenderCol === false || !$stmtGenderCol->fetch()) {
        $pdo->exec("ALTER TABLE athletes ADD COLUMN gender ENUM('unknown','female','male','other','prefer_not_say') NOT NULL DEFAULT 'unknown' AFTER birth_date");
    }
} catch (Throwable $e) {
    // Central schema upgrade will handle this on installations that disallow runtime ALTERs here.
}
$stmt = $pdo->prepare('SELECT * FROM athletes WHERE id = ? AND coach_id = ?');
$stmt->execute([$athleteId, $coachId]);
$athlete = $stmt->fetch();

if (!$athlete) {
    flash('danger', 'Sportovec nenalezen.');
    redirect(BASE_URL . '/dashboard.php');
}

ensureAthletePairPartnersTable($pdo);

if ($_SERVER['REQUEST_METHOD'] === 'POST' && in_array((string)($_POST['action'] ?? ''), ['add_pair_partner', 'remove_pair_partner'], true)) {
    $pairAction = (string)$_POST['action'];
    $selfEditUrl = BASE_URL . '/athlete_edit.php?id=' . $athleteId . ($returnToRaw !== '' ? '&return_to=' . rawurlencode($returnTo) : '');

    if (!verifyCsrf($_POST['csrf_token'] ?? '')) {
        flash('danger', 'Neplatný bezpečnostní token.');
        redirect($selfEditUrl);
    }

    $partnerId = (int)($_POST['partner_athlete_id'] ?? 0);
    $partnerStmt = $pdo->prepare('SELECT id, first_name, last_name FROM athletes WHERE id = ? AND coach_id = ?');
    $partnerStmt->execute([$partnerId, $coachId]);
    $partner = $partnerStmt->fetch();

    if (!$partner || $partnerId === $athleteId) {
        flash('danger', 'Vybraný sportovec není platný.');
        redirect($selfEditUrl);
    }

    $partnerName = trim((string)$partner['first_name'] . ' ' . (string)$partner['last_name']);

    if ($pairAction === 'add_pair_partner') {
        if (athletesPairAllowed($pdo, (int)$coachId, $athleteId, $partnerId)) {
            flash('warning', 'Tento sportovec už je do páru povolen.');
        } else {
            $insertPair = $pdo->prepare('INSERT INTO athlete_pair_partners (coach_id, athlete_id, partner_athlete_id) VALUES (?, ?, ?)');
            $insertPair->execute([(int)$coachId, $athleteId, $partnerId]);
            flash('success', 'Sportovec ' . $partnerName . ' byl povolen do párového tréninku.');
        }
    } else {
        $deletePair = $pdo->prepare(
            'DELETE FROM athlete_pair_partners
             WHERE coach_id = ?
               AND ((athlete_id = ? AND partner_athlete_id = ?) OR (athlete_id = ? AND partner_athlete_id = ?))'
        );
        $deletePair->execute([(int)$coachId, $athleteId, $partnerId, $partnerId, $athleteId]);
        flash('success', 'Povolení párového tréninku se sportovcem ' . $partnerName . ' bylo odebráno.');
    }

    redirect($selfEditUrl);
}

$pairPartners = getAthletePairPartners($pdo, (int)$coachId, $athleteId);
$pairPartnerIds = array_map(static fn(array $row): int => (int)$row['id'], $pairPartners);
$pairCandidatesStmt = $pdo->prepare('SELECT id, first_name, last_name FROM athletes WHERE coach_id = ? AND id <> ? ORDER BY last_name, first_name');
$pairCandidatesStmt->execute([$coachId, $athleteId]);
$pairCandidates = array_values(array_filter(
    $pairCandidatesStmt->fetchAll() ?: [],
    static fn(array $row): bool => !in_array((int)$row['id'], $pairPartnerIds, true)
));

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (!verifyCsrf($_POST['csrf_token'] ?? '')) {
        $error = 'Neplatný bezpečnostní token.';
    } else {
        if (($_POST['action'] ?? '') === 'create_online_subscription') {
            flash('warning', 'Předplatné založte v detailu sportovce.');
            redirect(BASE_URL . '/athlete_detail.php?id=' . $athleteId);
        }
        $firstName = trim($_POST['first_name'] ?? '');
        $lastName  = trim($_POST['last_name']  ?? '');
        $birthDate = trim($_POST['birth_date'] ?? '');
        $gender    = trim((string)($_POST['gender'] ?? 'unknown'));
        $phone     = trim($_POST['phone_contact'] ?? '');
        $email     = trim($_POST['email'] ?? '');
        $trainingRateRaw = trim($_POST['training_rate'] ?? '');
        $pairedTrainingRateRaw = trim($_POST['paired_training_rate'] ?? '');
        $onlineTrainingRateRaw = (string)($athlete['online_training_rate'] ?? '');
        $notes     = trim($_POST['notes'] ?? '');
        $trainingRate = null;
        $pairedTrainingRate = null;
        $onlineTrainingRate = null;

        if ($trainingRateRaw !== '') {
            $normalizedRate = str_replace(',', '.', $trainingRateRaw);
            if (!is_numeric($normalizedRate) || (float)$normalizedRate < 0) {
                $error = 'Zadejte platnou sazbu za trénink.';
            } else {
                $trainingRate = number_format((float)$normalizedRate, 2, '.', '');
            }
        }

        if ($error === null && $pairedTrainingRateRaw !== '') {
            $normalizedPairedRate = str_replace(',', '.', $pairedTrainingRateRaw);
            if (!is_numeric($normalizedPairedRate) || (float)$normalizedPairedRate < 0) {
                $error = 'Zadejte platnou sazbu za párový trénink.';
            } else {
                $pairedTrainingRate = number_format((float)$normalizedPairedRate, 2, '.', '');
            }
        }

        if ($error === null && $onlineTrainingRateRaw !== '') {
            $normalizedOnlineRate = str_replace(',', '.', $onlineTrainingRateRaw);
            if (!is_numeric($normalizedOnlineRate) || (float)$normalizedOnlineRate < 0) {
                $error = 'Zadejte platnou sazbu za online trénink.';
            } else {
                $onlineTrainingRate = number_format((float)$normalizedOnlineRate, 2, '.', '');
            }
        }

        if (!array_key_exists($gender, $athleteGenderOptions)) {
            $gender = 'unknown';
        }

        if ($error === null && ($firstName === '' || $lastName === '')) {
            $error = 'Vyplňte jméno a příjmení.';
        } elseif ($error === null && $birthDate === '') {
            $error = 'Zadejte datum narození.';
        } elseif ($error === null && !DateTime::createFromFormat('Y-m-d', $birthDate)) {
            $error = 'Zadejte platné datum narození.';
        } elseif ($error === null && $email !== '' && !filter_var($email, FILTER_VALIDATE_EMAIL)) {
            $error = 'Zadejte platnou e-mailovou adresu.';
        } elseif ($error === null) {
            $stmt = $pdo->prepare(
                'UPDATE athletes SET first_name=?, last_name=?, birth_date=?, gender=?, phone_contact=?, email=?, training_rate=?, paired_training_rate=?, online_training_rate=?, notes=?, online_only=?
                 WHERE id=? AND coach_id=?'
            );
            $stmt->execute([
                $firstName, $lastName, $birthDate, $gender, $phone ?: null, $email ?: null, $trainingRate, $pairedTrainingRate, $onlineTrainingRate, $notes ?: null, !empty($_POST['online_only']) ? 1 : 0,
                $athleteId, $coachId,
            ]);
            flash('success', 'Údaje sportovce byly aktualizovány.');
            redirect($returnTo);
        }
    }
}

// Pro zobrazení ve formuláři – při chybě POST data, jinak DB data
$d = ($_SERVER['REQUEST_METHOD'] === 'POST' && $error) ? $_POST : $athlete;

renderHeader('Upravit sportovce');
?>

<div class="row justify-content-center">
    <div class="col-lg-6">
        <div class="d-flex align-items-center mb-4">
            <a href="<?= h($returnTo) ?>"
               class="btn btn-outline-secondary btn-sm me-3">
                <i class="fas fa-arrow-left"></i>
            </a>
            <h2 class="mb-0">
                <i class="fas fa-user-edit me-2 text-warning"></i>
                Upravit sportovce
            </h2>
        </div>

        <?php if ($error): ?>
        <div class="alert alert-danger"><?= h($error) ?></div>
        <?php endif; ?>

        <div class="card border-0 shadow-sm">
            <div class="card-body p-4">
                <form method="post" novalidate>
                    <?= csrfField() ?>
                    <input type="hidden" name="return_to" value="<?= h($returnTo) ?>">
                    <div class="form-check form-switch mb-3"><input class="form-check-input" type="checkbox" id="onlineOnly" name="online_only" value="1" <?= !empty($d['online_only']) ? 'checked' : '' ?>><label class="form-check-label fw-bold" for="onlineOnly">Pouze ONLINE</label><div class="form-text">Nový klasický trénink nepůjde zahájit; rozpracovaný lze dokončit.</div></div>
                    <div class="row g-3 mb-3">
                        <div class="col-sm-6">
                            <label class="form-label fw-semibold">Jméno <span class="text-danger">*</span></label>
                            <input type="text" name="first_name" class="form-control"
                                   value="<?= h($d['first_name'] ?? '') ?>" required>
                        </div>
                        <div class="col-sm-6">
                            <label class="form-label fw-semibold">Příjmení <span class="text-danger">*</span></label>
                            <input type="text" name="last_name" class="form-control"
                                   value="<?= h($d['last_name'] ?? '') ?>" required>
                        </div>
                    </div>
                    <div class="row g-3 mb-3">
                        <div class="col-sm-4">
                            <label class="form-label fw-semibold">Datum narození <span class="text-danger">*</span></label>
                            <input type="date" name="birth_date" class="form-control"
                                   value="<?= h($d['birth_date'] ?? '') ?>" max="<?= date('Y-m-d') ?>" required>
                        </div>
                        <div class="col-sm-4">
                            <label class="form-label fw-semibold">Pohlaví</label>
                            <select name="gender" class="form-select">
                                <?php foreach ($athleteGenderOptions as $genderKey => $genderLabel): ?>
                                <option value="<?= h($genderKey) ?>" <?= (string)($d['gender'] ?? 'unknown') === $genderKey ? 'selected' : '' ?>><?= h($genderLabel) ?></option>
                                <?php endforeach; ?>
                            </select>
                        </div>
                        <div class="col-sm-4">
                            <label class="form-label fw-semibold">Tel. kontakt</label>
                            <input type="tel" name="phone_contact" class="form-control"
                                   value="<?= h($d['phone_contact'] ?? '') ?>">
                        </div>
                        <div class="col-sm-12">
                            <label class="form-label fw-semibold">E-mail</label>
                            <input type="email" name="email" class="form-control"
                                   value="<?= h($d['email'] ?? '') ?>">
                        </div>
                    </div>
                    <div class="mb-3">
                        <label class="form-label fw-semibold">Sazba za trénink</label>
                        <div class="input-group">
                            <input type="number" name="training_rate" class="form-control"
                                   value="<?= h($d['training_rate'] ?? '') ?>"
                                   min="0" step="0.01" placeholder="Např. 750">
                            <span class="input-group-text">Kč</span>
                        </div>
                        <div class="form-text">Částka se používá na stránce Platby pro měsíční výpočet.</div>
                    </div>
                    <div class="mb-3">
                        <label class="form-label fw-semibold">Sazba za párový trénink</label>
                        <div class="input-group">
                            <input type="number" name="paired_training_rate" class="form-control"
                                   value="<?= h($d['paired_training_rate'] ?? '') ?>"
                                   min="0" step="0.01" placeholder="Např. 450">
                            <span class="input-group-text">Kč</span>
                        </div>
                        <div class="form-text">Volitelné. Pokud je prázdné, používá se základní sazba za trénink.</div>
                    </div>
                    <p><a href="<?= BASE_URL ?>/athlete_detail.php?id=<?= $athleteId ?>">Spravovat online předplatné v profilu sportovce</a></p>
                    <div class="mb-4">
                        <label class="form-label fw-semibold">Poznámky</label>
                        <textarea name="notes" class="form-control" rows="3"><?= h($d['notes'] ?? '') ?></textarea>
                    </div>
                    <div class="d-flex gap-2">
                        <button type="submit" class="btn btn-warning fw-bold px-4">
                            <i class="fas fa-save me-1"></i>Uložit změny
                        </button>
                        <a href="<?= h($returnTo) ?>"
                           class="btn btn-outline-secondary">Zrušit</a>
                    </div>
                </form>
            </div>
        </div>

        <div class="card border-0 shadow-sm mt-4">
            <div class="card-body p-4">
                <h5 class="fw-bold mb-1"><i class="fas fa-user-group me-2 text-warning"></i>Párový trénink – povolení sportovci</h5>
                <p class="text-muted small mb-3">Sportovec si může při rezervaci termínu přidat do páru jen sportovce, které zde povolíte. Povolení platí oběma směry.</p>

                <?php if (empty($pairPartners)): ?>
                <p class="text-muted mb-3"><i class="fas fa-circle-info me-1"></i>Zatím není povolen žádný sportovec do páru.</p>
                <?php else: ?>
                <ul class="list-group mb-3">
                    <?php foreach ($pairPartners as $pairPartner): ?>
                    <li class="list-group-item d-flex justify-content-between align-items-center">
                        <span><i class="fas fa-user me-2 text-muted"></i><?= h($pairPartner['last_name'] . ' ' . $pairPartner['first_name']) ?></span>
                        <form method="post" class="mb-0" onsubmit="return confirm('Opravdu odebrat povolení párového tréninku?');">
                            <?= csrfField() ?>
                            <input type="hidden" name="action" value="remove_pair_partner">
                            <input type="hidden" name="partner_athlete_id" value="<?= (int)$pairPartner['id'] ?>">
                            <input type="hidden" name="return_to" value="<?= h($returnTo) ?>">
                            <button type="submit" class="btn btn-sm btn-outline-danger"><i class="fas fa-xmark me-1"></i>Odebrat</button>
                        </form>
                    </li>
                    <?php endforeach; ?>
                </ul>
                <?php endif; ?>

                <?php if (!empty($pairCandidates)): ?>
                <form method="post" class="d-flex gap-2">
                    <?= csrfField() ?>
                    <input type="hidden" name="action" value="add_pair_partner">
                    <input type="hidden" name="return_to" value="<?= h($returnTo) ?>">
                    <select name="partner_athlete_id" class="form-select" required>
                        <option value="">-- Vyberte sportovce --</option>
                        <?php foreach ($pairCandidates as $pairCandidate): ?>
                        <option value="<?= (int)$pairCandidate['id'] ?>"><?= h($pairCandidate['last_name'] . ' ' . $pairCandidate['first_name']) ?></option>
                        <?php endforeach; ?>
                    </select>
                    <button type="submit" class="btn btn-warning fw-bold text-nowrap"><i class="fas fa-plus me-1"></i>Povolit do páru</button>
                </form>
                <?php else: ?>
                <p class="text-muted small mb-0">Žádní další sportovci k povolení.</p>
                <?php endif; ?>
            </div>
        </div>
    </div>
</div>

<?php renderFooter(); ?>
