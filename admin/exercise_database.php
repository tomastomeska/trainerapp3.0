<?php
require_once __DIR__ . '/../config/database.php';
require_once __DIR__ . '/../includes/admin_auth.php';
require_once __DIR__ . '/../includes/functions.php';
require_once __DIR__ . '/../includes/exercise_database_access.php';
require_once __DIR__ . '/header.php';

requireAdminLogin();

$pdo = getDB();
exerciseDatabaseAccessEnsureSchema($pdo);

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (!verifyCsrf($_POST['csrf_token'] ?? '')) {
        flash('danger', 'Neplatný bezpečnostní token.');
        redirect(BASE_URL . '/admin/exercise_database.php');
    }

    $coachId = intParam($_POST, 'coach_id');
    $accessMode = (string)($_POST['access_mode'] ?? '');
    $accessUntil = null;
    if ($coachId <= 0 || !in_array($accessMode, ['disabled', 'forever', 'until'], true)) {
        flash('danger', 'Neplatné nastavení přístupu.');
        redirect(BASE_URL . '/admin/exercise_database.php');
    }

    if ($accessMode === 'until') {
        $dateInput = trim((string)($_POST['access_until'] ?? ''));
        $parsedDate = DateTime::createFromFormat('!Y-m-d', $dateInput);
        $dateErrors = DateTime::getLastErrors();
        if (
            $parsedDate === false
            || ($dateErrors !== false && ($dateErrors['warning_count'] > 0 || $dateErrors['error_count'] > 0))
            || $parsedDate->format('Y-m-d') !== $dateInput
            || $dateInput < date('Y-m-d')
        ) {
            flash('danger', 'Zadejte platné datum přístupu, které není v minulosti.');
            redirect(BASE_URL . '/admin/exercise_database.php');
        }
        $accessUntil = $dateInput;
    }

    $coachStmt = $pdo->prepare('SELECT id FROM coaches WHERE id = ? LIMIT 1');
    $coachStmt->execute([$coachId]);
    if (!$coachStmt->fetchColumn()) {
        flash('danger', 'Trenér nebyl nalezen.');
        redirect(BASE_URL . '/admin/exercise_database.php');
    }

    $pdo->prepare(
        'INSERT INTO exercise_database_access (coach_id, enabled, access_until)
         VALUES (?, ?, ?)
         ON DUPLICATE KEY UPDATE enabled = VALUES(enabled), access_until = VALUES(access_until)'
    )->execute([$coachId, $accessMode === 'disabled' ? 0 : 1, $accessUntil]);

    flash('success', 'Přístup do databáze cviků byl uložen.');
    redirect(BASE_URL . '/admin/exercise_database.php');
}

$coaches = $pdo->query(
    'SELECT c.id, c.name, c.username, c.email, c.is_active,
            COALESCE(a.enabled, 0) AS access_enabled, a.access_until
     FROM coaches c
     LEFT JOIN exercise_database_access a ON a.coach_id = c.id
     ORDER BY c.is_active DESC, c.name ASC, c.username ASC'
)->fetchAll();

renderAdminHeader('Přístupy k databázi cviků');
?>

<div class="d-flex align-items-center justify-content-between mb-4">
    <div>
        <h4 class="mb-0 fw-bold"><i class="fas fa-dumbbell me-2" style="color:#7c3aed"></i>Databáze cviků</h4>
        <p class="text-muted small mb-0">Správa přístupů trenérů do samostatné aplikace Databáze cviků</p>
    </div>
</div>

<ul class="nav nav-tabs mb-4">
    <li class="nav-item"><a class="nav-link active" href="<?= h(BASE_URL . '/admin/exercise_database.php') ?>">Přístupy trenérů</a></li>
    <li class="nav-item"><a class="nav-link" href="<?= h(BASE_URL . '/admin/exercise_database_catalog.php') ?>">Správa cviků</a></li>
</ul>

<div class="card border-0 shadow-sm">
    <div class="card-header bg-dark text-white fw-semibold">Přístupy trenérů</div>
    <div class="table-responsive">
        <table class="table table-hover align-middle mb-0">
            <thead class="table-light">
                <tr>
                    <th>Trenér</th>
                    <th>Stav přístupu</th>
                    <th style="min-width:340px">Nastavení</th>
                </tr>
            </thead>
            <tbody>
                <?php foreach ($coaches as $coach): ?>
                    <?php
                    $enabled = (int)$coach['access_enabled'] === 1;
                    $accessUntil = $coach['access_until'];
                    $isExpired = $enabled && $accessUntil !== null && $accessUntil < date('Y-m-d');
                    $selectedMode = !$enabled ? 'disabled' : ($accessUntil === null ? 'forever' : 'until');
                    ?>
                    <tr>
                        <td>
                            <strong><?= h($coach['name'] ?: $coach['username']) ?></strong>
                            <?php if ((int)$coach['is_active'] !== 1): ?>
                                <span class="badge bg-secondary ms-1">Neaktivní účet</span>
                            <?php endif; ?>
                            <div class="small text-muted"><?= h($coach['email'] ?? '') ?></div>
                        </td>
                        <td>
                            <?php if (!$enabled): ?>
                                <span class="badge bg-secondary">Zakázán</span>
                            <?php elseif ($isExpired): ?>
                                <span class="badge bg-danger">Vypršel <?= h(formatDate($accessUntil)) ?></span>
                            <?php elseif ($accessUntil === null): ?>
                                <span class="badge bg-success">Navždy</span>
                            <?php else: ?>
                                <span class="badge bg-success">Do <?= h(formatDate($accessUntil)) ?></span>
                            <?php endif; ?>
                        </td>
                        <td>
                            <form method="post" class="d-flex flex-wrap gap-2 align-items-center">
                                <?= csrfField() ?>
                                <input type="hidden" name="coach_id" value="<?= (int)$coach['id'] ?>">
                                <select class="form-select form-select-sm js-exercise-access-mode" name="access_mode" aria-label="Nastavení přístupu">
                                    <option value="disabled" <?= $selectedMode === 'disabled' ? 'selected' : '' ?>>Zakázat</option>
                                    <option value="forever" <?= $selectedMode === 'forever' ? 'selected' : '' ?>>Navždy</option>
                                    <option value="until" <?= $selectedMode === 'until' ? 'selected' : '' ?>>Do určitého data</option>
                                </select>
                                <input type="date" class="form-control form-control-sm js-exercise-access-date"
                                       name="access_until" value="<?= h((string)$accessUntil) ?>"
                                       min="<?= h(date('Y-m-d')) ?>" aria-label="Datum platnosti přístupu"
                                       <?= $selectedMode === 'until' ? 'required' : 'disabled' ?>>
                                <button type="submit" class="btn btn-sm btn-primary">Uložit</button>
                            </form>
                        </td>
                    </tr>
                <?php endforeach; ?>
                <?php if (!$coaches): ?>
                    <tr><td colspan="3" class="text-center text-muted py-4">Zatím nejsou vytvořeni žádní trenéři.</td></tr>
                <?php endif; ?>
            </tbody>
        </table>
    </div>
</div>

<script>
document.querySelectorAll('.js-exercise-access-mode').forEach(function(select) {
    var dateInput = select.closest('form').querySelector('.js-exercise-access-date');
    select.addEventListener('change', function() {
        var requiresDate = select.value === 'until';
        dateInput.disabled = !requiresDate;
        dateInput.required = requiresDate;
    });
});
</script>

<?php renderAdminFooter(); ?>
