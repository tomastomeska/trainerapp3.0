<?php
// admin/email_notifications.php – správa e-mailových notifikací
require_once __DIR__ . '/../includes/admin_auth.php';
require_once __DIR__ . '/header.php';

requireAdminLogin();

$pdo     = getDB();
$error   = null;
$success = null;
$testResult = null;
$cronResult = null;
$queueAvailable = emailNotificationQueueTableAvailable();
$queueJobs = [];
$queueCounts = [];
$queuePageSize = 50;
$queueTotal = 0;
$queuePages = 1;
$queuePage = max(1, (int)($_GET['queue_page'] ?? 1));
$queueFilter = (string)($_GET['queue_filter'] ?? 'active');
if (!in_array($queueFilter, ['active', 'pending', 'processing', 'failed', 'done'], true)) {
    $queueFilter = 'active';
}

ensureEmailNotificationTemplatesTable();

// ── Zpracování formulářů ─────────────────────────────────────────────────────

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (!verifyCsrf($_POST['csrf_token'] ?? '')) {
        $error = 'Neplatný bezpečnostní token.';
    } elseif (isset($_POST['action'])) {
        if ($_POST['action'] === 'save_template') {
            $key = trim((string)($_POST['key'] ?? ''));
            $name = trim((string)($_POST['name'] ?? ''));
            $description = trim((string)($_POST['description'] ?? ''));
            $subject = trim((string)($_POST['subject'] ?? ''));
            $body = trim((string)($_POST['body'] ?? ''));
            $isActive = isset($_POST['is_active']) ? 1 : 0;

            if ($key === '' || $name === '') {
                $error = 'Vyplňte klíč a název šablony.';
            } else {
                $stmt = $pdo->prepare('INSERT INTO `email_notification_templates` (`key`, `name`, `description`, `subject`, `body`, `is_active`) VALUES (?, ?, ?, ?, ?, ?) ON DUPLICATE KEY UPDATE `name` = VALUES(`name`), `description` = VALUES(`description`), `subject` = VALUES(`subject`), `body` = VALUES(`body`), `is_active` = VALUES(`is_active`)');
                $stmt->execute([$key, $name, $description, $subject, $body, $isActive]);
                $success = 'Šablona byla uložena.';
            }
        }

        // Test SMTP
        if ($_POST['action'] === 'test_smtp') {
            $testTo = trim($_POST['test_email'] ?? '');
            if (!filter_var($testTo, FILTER_VALIDATE_EMAIL)) {
                $error = 'Zadejte platnou e-mailovou adresu pro test.';
            } else {
                $res = sendTestEmail($testTo);
                if ($res === 'ok') {
                    $testResult = ['ok' => true, 'email' => $testTo];
                } else {
                    $testResult = ['ok' => false, 'error' => $res];
                }
            }
        }

        // Ruční spuštění narozeninových notifikací
        if ($_POST['action'] === 'run_birthday') {
            $cronResult = processBirthdayNotifications();
        }

        if (in_array($_POST['action'], ['queue_send', 'queue_cancel', 'queue_deactivate_expired'], true)) {
            $token = $_POST['queue_action_token'] ?? null;
            $expectedToken = $_SESSION['email_queue_action_token'] ?? '';
            unset($_SESSION['email_queue_action_token']);
            $jobId = filter_var($_POST['job_id'] ?? null, FILTER_VALIDATE_INT);
            if (!is_string($token) || $expectedToken === '' || !hash_equals($expectedToken, $token)) {
                $error = 'Akce již byla použita nebo vypršela. Obnovte stránku.';
            } elseif (!$queueAvailable) {
                $error = 'Tabulka e-mailové fronty není dostupná.';
            } elseif ($_POST['action'] !== 'queue_deactivate_expired' && (!is_int($jobId) || $jobId <= 0)) {
                $error = 'Neplatné ID e-mailu ve frontě.';
            } else {
                try {
                    if ($_POST['action'] === 'queue_deactivate_expired') {
                        $deactivatedCount = deactivateExpiredEmailNotificationJobs();
                        $success = 'Trvale deaktivováno ' . $deactivatedCount . ' e-mailů starých alespoň 24 hodin. Již je nelze odeslat ani ručně.';
                        error_log('Email queue admin ' . (int)$_SESSION['superadmin_id'] . ' deactivated ' . $deactivatedCount . ' expired jobs');
                    } elseif ($_POST['action'] === 'queue_cancel') {
                        if (cancelEmailNotificationJob($jobId)) {
                            $success = 'Další odesílání položky #' . $jobId . ' bylo zrušeno.';
                            error_log('Email queue admin ' . (int)$_SESSION['superadmin_id'] . ' cancelled job ' . $jobId);
                        } else {
                            $error = 'Položku nelze zrušit: její stav se mohl změnit nebo již byla zpracována.';
                        }
                    } elseif (!isEmailQueueEnabled()) {
                        $error = 'E-mailová fronta je vypnutá; ruční odeslání není možné.';
                    } else {
                        $results = processEmailNotificationQueue(1, null, $jobId);
                        $result = $results[0] ?? null;
                        if ($result && $result['status'] === 'done') {
                            $success = 'E-mail #' . $jobId . ' byl předán k odeslání.';
                        } elseif ($result && $result['status'] === 'expired') {
                            $error = 'E-mail mezitím překročil 24 hodin a byl trvale deaktivován. Jeho odeslání není povoleno.';
                        } elseif ($result) {
                            $error = 'E-mail #' . $jobId . ' se nepodařilo odeslat: ' . ($result['error'] ?? $result['status']);
                        } else {
                            $error = 'Položku nelze odeslat: její stav se mohl změnit, je zrušená nebo není bezpečné ji opakovat.';
                        }
                        error_log('Email queue admin ' . (int)$_SESSION['superadmin_id'] . ' requested job ' . $jobId . ', result=' . ($result['status'] ?? 'not_processed'));
                    }
                } catch (Throwable $e) {
                    error_log('Email queue admin action failed for job ' . $jobId . ': ' . $e->getMessage());
                    $error = 'Akce e-mailové fronty selhala. Stav odeslání ověřte v logu a ve frontě; neopakujte ji naslepo.';
                }
            }
        }
    }
}

// ── Načtení dat ──────────────────────────────────────────────────────────────

if ($queueAvailable) {
    try {
        foreach ($pdo->query('SELECT status, COUNT(*) AS total FROM email_notification_jobs GROUP BY status')->fetchAll() as $row) {
            $queueCounts[$row['status']] = (int)$row['total'];
        }
        $queueWhere = $queueFilter === 'active'
            ? '(status = "processing" OR (status IN ("pending", "failed") AND attempt_count < ' . EMAIL_QUEUE_MAX_ATTEMPTS . '))'
            : 'status = ' . $pdo->quote($queueFilter);
        $queueTotal = (int)$pdo->query('SELECT COUNT(*) FROM email_notification_jobs WHERE ' . $queueWhere)->fetchColumn();
        $queuePages = max(1, (int)ceil($queueTotal / $queuePageSize));
        $queuePage = min($queuePage, $queuePages);
        $queueOffset = ($queuePage - 1) * $queuePageSize;
        $queueJobs = $pdo->query(
            'SELECT id, template_key, recipient_email, subject, payload_json, status, attempt_count,
                    next_attempt_at, last_error, created_at, updated_at, processed_at,
                    created_at <= DATE_SUB(NOW(), INTERVAL 24 HOUR) AS is_expired
             FROM email_notification_jobs WHERE ' . $queueWhere . '
             ORDER BY id DESC LIMIT ' . $queuePageSize . ' OFFSET ' . $queueOffset
        )->fetchAll();
    } catch (Throwable $e) {
        error_log('Email queue admin listing failed: ' . $e->getMessage());
        $queueAvailable = false;
        $error = 'E-mailovou frontu se nepodařilo načíst. Zkontrolujte chybový log.';
    }
}
$_SESSION['email_queue_action_token'] = bin2hex(random_bytes(32));

// Posledních 30 odeslaných narozeninových notifikací
$recentNotifs = $pdo->query(
    "SELECT bn.*, a.first_name, a.last_name, a.birth_date,
            c.name AS coach_name, c.username AS coach_username, c.email AS coach_email
     FROM birthday_notifications bn
     JOIN athletes a ON a.id = bn.athlete_id
     JOIN coaches  c ON c.id = a.coach_id
     ORDER BY bn.sent_at DESC
     LIMIT 30"
)->fetchAll();

// Nadcházející narozeniny (příštích 14 dní)
$upcomingBirthdays = $pdo->query(
    "SELECT a.first_name, a.last_name, a.birth_date,
            c.name AS coach_name, c.username AS coach_username, c.email AS coach_email,
            DATEDIFF(
                DATE(CONCAT(YEAR(CURDATE()), '-', DATE_FORMAT(a.birth_date, '%m-%d'))),
                CURDATE()
            ) AS days_left
     FROM athletes a
     JOIN coaches c ON c.id = a.coach_id
     WHERE a.birth_date IS NOT NULL
       AND DATEDIFF(
               DATE(CONCAT(YEAR(CURDATE()), '-', DATE_FORMAT(a.birth_date, '%m-%d'))),
               CURDATE()
           ) BETWEEN 0 AND 14
     ORDER BY days_left ASC
     LIMIT 20"
)->fetchAll();

// Cron URL
$cronSecret = getCronSecret();
$isHttps    = (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off')
    || (($_SERVER['SERVER_PORT'] ?? '') === '443');
$scheme     = $isHttps ? 'https' : 'http';
$host       = trim((string)($_SERVER['HTTP_HOST'] ?? ($_SERVER['SERVER_NAME'] ?? '')));
$cronUrl    = $scheme . '://' . $host . BASE_URL . '/cron_birthday.php?secret=' . $cronSecret;

// SMTP info
$smtpHost = defined('SMTP_HOST') ? SMTP_HOST : '–';
$smtpPort = defined('SMTP_PORT') ? SMTP_PORT : '–';
$smtpUser = defined('SMTP_USER') ? SMTP_USER : '–';
$smtpFrom = defined('SMTP_FROM') ? SMTP_FROM : '–';
$templates = getEmailNotificationTemplates();

renderAdminHeader('E-mailové notifikace');
?>

<div class="d-flex justify-content-between align-items-center mb-4">
    <h4 class="fw-bold mb-0">
        <i class="fas fa-envelope me-2" style="color:#a78bfa"></i>E-mailové notifikace
    </h4>
</div>

<?php if ($error): ?>
<div class="alert alert-danger alert-dismissible fade show">
    <i class="fas fa-exclamation-circle me-1"></i><?= h($error) ?>
    <button type="button" class="btn-close" data-bs-dismiss="alert"></button>
</div>
<?php endif; ?>
<?php if ($success): ?>
<div class="alert alert-success alert-dismissible fade show">
    <i class="fas fa-check-circle me-1"></i><?= h($success) ?>
    <button type="button" class="btn-close" data-bs-dismiss="alert"></button>
</div>
<?php endif; ?>

<div class="row g-4">

    <div class="col-12" id="email-queue">
        <div class="card border-0 shadow-sm">
            <div class="card-header fw-bold" style="background:#1e1e2e;color:#fff">
                <i class="fas fa-envelope-open-text me-2"></i>Fronta e-mailových notifikací
            </div>
            <div class="card-body">
                <?php if (!$queueAvailable): ?>
                    <div class="alert alert-warning mb-0">Tabulka e-mailové fronty není dostupná. Prověřte databázi a migraci fronty.</div>
                <?php else: ?>
                    <p class="small text-muted">
                        Čeká: <?= (int)($queueCounts['pending'] ?? 0) ?> · Zpracovává se: <?= (int)($queueCounts['processing'] ?? 0) ?> ·
                        Neúspěšné / vypršelé / zrušené: <?= (int)($queueCounts['failed'] ?? 0) ?> · Odeslané: <?= (int)($queueCounts['done'] ?? 0) ?>
                    </p>
                    <div class="alert alert-warning small">
                        Zprávy staré alespoň 24 hodin jsou trvale blokované. Nelze je odeslat automaticky ani ručně.
                        Hromadná deaktivace je vyřadí z aktivní fronty; zůstanou pouze v historii neúspěšných / vyřazených.
                        Zrušení zastaví pouze budoucí odeslání, nikoli zprávu, která se již odesílá nebo byla doručena.
                        Po přerušeném odesílání není výsledek znám a opakování není povoleno.
                    </div>
                    <form method="post" class="mb-3" onsubmit="return confirm('Trvale deaktivovat všechny dosud aktivní e-maily staré alespoň 24 hodin v celé frontě? Žádný se při této akci neodešle.');">
                        <?= csrfField() ?>
                        <input type="hidden" name="queue_action_token" value="<?= h($_SESSION['email_queue_action_token']) ?>">
                        <input type="hidden" name="action" value="queue_deactivate_expired">
                        <button class="btn btn-danger" type="submit">Trvale deaktivovat všechny e-maily starší 24 hodin</button>
                        <div class="form-text">Platí pro celou frontu, nejen tuto stránku nebo zvolený filtr. Právě odesílané zprávy se nemění.</div>
                    </form>
                    <?php if (!isEmailQueueEnabled()): ?>
                        <div class="alert alert-danger small">E-mailová fronta je vypnutá; ruční odesílání není dostupné.</div>
                    <?php endif; ?>
                    <form method="get" action="#email-queue" class="d-flex gap-2 align-items-center mb-3">
                        <label for="queueFilter" class="form-label mb-0">Zobrazit</label>
                        <select id="queueFilter" name="queue_filter" class="form-select form-select-sm" style="max-width:250px">
                            <?php foreach (['active' => 'Neodeslané a zpracovávané', 'pending' => 'Čekající', 'processing' => 'Zpracovávané', 'failed' => 'Neúspěšné / vyřazené', 'done' => 'Odeslané'] as $value => $label): ?>
                                <option value="<?= h($value) ?>" <?= $queueFilter === $value ? 'selected' : '' ?>><?= h($label) ?></option>
                            <?php endforeach; ?>
                        </select>
                        <button class="btn btn-sm btn-outline-secondary" type="submit">Zobrazit / obnovit</button>
                    </form>
                    <?php if (!$queueJobs): ?>
                        <p class="text-muted mb-0">Žádné položky ve zvoleném přehledu.</p>
                    <?php else: ?>
                    <div class="table-responsive">
                        <table class="table table-sm table-hover align-middle">
                            <thead><tr><th>E-mail</th><th>Zařazeno / stav</th><th>Další pokus / chyba</th><th>Akce</th></tr></thead>
                            <tbody>
                            <?php foreach ($queueJobs as $job): ?>
                                <?php
                                $expiredReason = in_array($job['last_error'], [EMAIL_QUEUE_EXPIRED_ERROR, EMAIL_QUEUE_LEGACY_EXPIRED_ERROR], true);
                                $canAct = in_array($job['status'], ['pending', 'failed'], true)
                                    && ((int)$job['attempt_count'] < EMAIL_QUEUE_MAX_ATTEMPTS || ($job['status'] === 'failed' && $expiredReason));
                                $isExpired = (int)$job['is_expired'] === 1;
                                $queueStatus = $job['status'] === 'failed' && $job['last_error'] === EMAIL_QUEUE_CANCELLED_ERROR
                                    ? 'Zrušeno'
                                    : ($job['status'] === 'failed' && $expiredReason ? 'Deaktivováno (vypršelo)' : (['pending' => 'Čeká', 'processing' => 'Zpracovává se', 'failed' => 'Neúspěšné', 'done' => 'Odesláno'][$job['status']] ?? $job['status']));
                                $decodedPayload = json_decode((string)$job['payload_json'], true);
                                $payloadDisplay = is_array($decodedPayload)
                                    ? json_encode($decodedPayload, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES)
                                    : (string)$job['payload_json'];
                                ?>
                                <tr>
                                    <td>
                                        <strong><?= h($job['subject']) ?></strong><br>
                                        <span class="small"><?= h($job['recipient_email']) ?></span><br>
                                        <span class="text-muted small">#<?= (int)$job['id'] ?> · <?= h($job['template_key']) ?></span>
                                        <details class="small mt-1">
                                            <summary>Data zprávy</summary>
                                            <pre class="small text-wrap mb-0"><?= h((string)$payloadDisplay) ?></pre>
                                        </details>
                                    </td>
                                    <td class="small">
                                        <?= h($job['created_at']) ?><br>
                                        <strong><?= h($queueStatus) ?></strong>
                                        <?php if ($isExpired && $job['status'] !== 'done'): ?><span class="badge bg-warning text-dark">starší než 24 h</span><?php endif; ?>
                                        <br>Pokusů: <?= (int)$job['attempt_count'] ?>
                                    </td>
                                    <td class="small">
                                        <?php if (!$isExpired && in_array($job['status'], ['pending', 'failed'], true) && (int)$job['attempt_count'] < EMAIL_QUEUE_MAX_ATTEMPTS): ?>
                                            <?= h($job['next_attempt_at']) ?><br>
                                        <?php endif; ?>
                                        <?php if ($job['last_error']): ?><span class="text-danger"><?= h($job['last_error']) ?></span><?php endif; ?>
                                        <?php if ($job['status'] === 'done' && $job['processed_at']): ?><?= h($job['processed_at']) ?><?php endif; ?>
                                    </td>
                                    <td>
                                        <?php if ($canAct): ?>
                                            <?php if (isEmailQueueEnabled() && !$isExpired): ?>
                                            <form method="post" class="mb-2" onsubmit="return confirm('Opravdu ihned odeslat tento konkrétní e-mail?');">
                                                <?= csrfField() ?>
                                                <input type="hidden" name="queue_action_token" value="<?= h($_SESSION['email_queue_action_token']) ?>">
                                                <input type="hidden" name="action" value="queue_send">
                                                <input type="hidden" name="job_id" value="<?= (int)$job['id'] ?>">
                                                <button class="btn btn-sm btn-outline-primary" type="submit">Odeslat nyní</button>
                                            </form>
                                            <?php endif; ?>
                                            <form method="post" onsubmit="return confirm('Zrušit další odesílání této položky?');">
                                                <?= csrfField() ?>
                                                <input type="hidden" name="queue_action_token" value="<?= h($_SESSION['email_queue_action_token']) ?>">
                                                <input type="hidden" name="action" value="queue_cancel">
                                                <input type="hidden" name="job_id" value="<?= (int)$job['id'] ?>">
                                                <button class="btn btn-sm btn-outline-danger" type="submit">Zrušit odeslání</button>
                                            </form>
                                        <?php else: ?>
                                            <span class="small text-muted">Bez dostupné akce</span>
                                        <?php endif; ?>
                                    </td>
                                </tr>
                            <?php endforeach; ?>
                            </tbody>
                        </table>
                    </div>
                    <?php endif; ?>
                    <div class="d-flex gap-3 align-items-center mt-3 small">
                        <span>Strana <?= $queuePage ?> z <?= $queuePages ?> · <?= $queueTotal ?> položek</span>
                        <?php if ($queuePage > 1): ?><a href="?queue_filter=<?= h($queueFilter) ?>&amp;queue_page=<?= $queuePage - 1 ?>#email-queue">Předchozí</a><?php endif; ?>
                        <?php if ($queuePage < $queuePages): ?><a href="?queue_filter=<?= h($queueFilter) ?>&amp;queue_page=<?= $queuePage + 1 ?>#email-queue">Další</a><?php endif; ?>
                    </div>
                <?php endif; ?>
            </div>
        </div>
    </div>

    <!-- ── Karta: SMTP nastavení ── -->
    <div class="col-lg-6">
        <div class="card border-0 shadow-sm h-100">
            <div class="card-header fw-bold" style="background:#1e1e2e;color:#fff">
                <i class="fas fa-server me-2"></i>SMTP konfigurace
            </div>
            <div class="card-body p-4">
                <table class="table table-sm mb-0">
                    <tbody>
                        <tr>
                            <td class="text-muted" style="width:140px">Server</td>
                            <td><code><?= h((string)$smtpHost) ?></code></td>
                        </tr>
                        <tr>
                            <td class="text-muted">Port</td>
                            <td><code><?= h((string)$smtpPort) ?></code> (STARTTLS)</td>
                        </tr>
                        <tr>
                            <td class="text-muted">Uživatel</td>
                            <td><code><?= h((string)$smtpUser) ?></code></td>
                        </tr>
                        <tr>
                            <td class="text-muted">Odesílatel</td>
                            <td><code><?= h((string)$smtpFrom) ?></code></td>
                        </tr>
                        <tr>
                            <td class="text-muted">Šifrování</td>
                            <td><span class="badge bg-success">STARTTLS</span></td>
                        </tr>
                    </tbody>
                </table>
                <div class="alert alert-info mt-3 mb-0 small">
                    <i class="fas fa-info-circle me-1"></i>
                    SMTP nastavení se mění v souboru <code>config/env.php</code>.
                </div>
            </div>
        </div>
    </div>

    <!-- ── Karta: Test SMTP ── -->
    <div class="col-lg-6">
        <div class="card border-0 shadow-sm h-100">
            <div class="card-header fw-bold" style="background:#1e1e2e;color:#fff">
                <i class="fas fa-paper-plane me-2"></i>Test odeslání e-mailu
            </div>
            <div class="card-body p-4">
                <?php if ($testResult !== null): ?>
                    <?php if ($testResult['ok']): ?>
                    <div class="alert alert-success">
                        <i class="fas fa-check-circle me-1"></i>
                        Test e-mail byl úspěšně odeslán na <strong><?= h($testResult['email']) ?></strong>.
                        Zkontrolujte doručenou poštu (nebo spam).
                    </div>
                    <?php else: ?>
                    <div class="alert alert-danger">
                        <i class="fas fa-exclamation-triangle me-1"></i>
                        <strong>Chyba při odesílání:</strong><br>
                        <code><?= h($testResult['error']) ?></code>
                    </div>
                    <?php endif; ?>
                <?php endif; ?>

                <p class="text-muted small mb-3">
                    Odesílá jednoduchý testovací e-mail, kterým ověříte, zda SMTP funguje správně.
                    Tuto funkci použijte také k ověření, proč trenérovi nepřichází uvítací e-mail.
                </p>
                <form method="post">
                    <?= csrfField() ?>
                    <input type="hidden" name="action" value="test_smtp">
                    <div class="input-group">
                        <input type="email" name="test_email" class="form-control"
                               placeholder="Cílová e-mailová adresa" required
                               value="<?= h($_POST['test_email'] ?? $smtpUser) ?>">
                        <button type="submit" class="btn fw-semibold" style="background:#7c3aed;color:#fff;border:none">
                            <i class="fas fa-paper-plane me-1"></i>Odeslat test
                        </button>
                    </div>
                </form>
            </div>
        </div>
    </div>

    <!-- ── Karta: Šablony a e-mailové akce ── -->
    <div class="col-12">
        <div class="card border-0 shadow-sm">
            <div class="card-header fw-bold" style="background:#1e1e2e;color:#fff">
                <i class="fas fa-bell me-2"></i>Šablony a e-mailové akce
            </div>
            <div class="card-body p-0">
                <div class="table-responsive">
                    <table class="table table-hover mb-0 align-middle">
                        <thead class="table-light">
                            <tr>
                                <th>Typ notifikace</th>
                                <th>Klíč</th>
                                <th>Popis</th>
                                <th>Stav</th>
                                <th>Akce</th>
                            </tr>
                        </thead>
                        <tbody>
                            <?php foreach ($templates as $template): ?>
                                <tr>
                                    <td><strong><?= h($template['name']) ?></strong></td>
                                    <td><code><?= h($template['key']) ?></code></td>
                                    <td class="small text-muted"><?= h($template['description']) ?: '—' ?></td>
                                    <td>
                                        <?php if ((int)$template['is_active'] === 1): ?>
                                            <span class="badge bg-success">Zapnuto</span>
                                        <?php else: ?>
                                            <span class="badge bg-secondary">Vypnuto</span>
                                        <?php endif; ?>
                                    </td>
                                    <td>
                                        <button type="button" class="btn btn-sm btn-outline-primary" data-bs-toggle="modal" data-bs-target="#templateModal" data-key="<?= h($template['key']) ?>" data-name="<?= h($template['name']) ?>" data-description="<?= h($template['description']) ?>" data-subject="<?= h($template['subject']) ?>" data-body="<?= h($template['body']) ?>" data-active="<?= (int)$template['is_active'] ?>">
                                            Upravit
                                        </button>
                                    </td>
                                </tr>
                            <?php endforeach; ?>
                        </tbody>
                    </table>
                </div>
            </div>
        </div>
    </div>

    <!-- ── Karta: Narozeninové notifikace – cron ── -->
    <div class="col-lg-7">
        <div class="card border-0 shadow-sm">
            <div class="card-header fw-bold" style="background:#1e1e2e;color:#fff">
                <i class="fas fa-cake-candles me-2"></i>Narozeninové notifikace – automatizace
            </div>
            <div class="card-body p-4">

                <?php if ($cronResult !== null): ?>
                    <?php
                    $sentCount = count(array_filter($cronResult, function ($r) { return $r['sent']; }));
                    $total     = count($cronResult);
                    ?>
                    <div class="alert alert-<?= $total === 0 ? 'info' : ($sentCount === $total ? 'success' : 'warning') ?> mb-4">
                        <?php if ($total === 0): ?>
                            <i class="fas fa-info-circle me-1"></i>
                            Žádné notifikace k odeslání (žádné narozeniny dnes ani za 4 dny, nebo již odeslány).
                        <?php else: ?>
                            <i class="fas fa-check-circle me-1"></i>
                            Zpracováno: <strong><?= $total ?></strong> notifikací,
                            odesláno: <strong><?= $sentCount ?></strong>,
                            chyby: <strong><?= $total - $sentCount ?></strong>.
                        <?php endif; ?>
                    </div>
                    <?php if (!empty($cronResult)): ?>
                    <div class="table-responsive mb-4">
                        <table class="table table-sm">
                            <thead class="table-light">
                                <tr><th>Sportovec</th><th>Typ</th><th>Trenér (e-mail)</th><th>Výsledek</th></tr>
                            </thead>
                            <tbody>
                            <?php foreach ($cronResult as $r): ?>
                                <tr>
                                    <td><?= h($r['athlete']) ?><?= isset($r['age']) ? ' <span class="text-muted small">(' . $r['age'] . ' let)</span>' : '' ?></td>
                                    <td>
                                        <?php if ($r['type'] === 'birthday'): ?>
                                            <span class="badge" style="background:#f59e0b">Narozeniny dnes</span>
                                        <?php else: ?>
                                            <span class="badge bg-secondary">Za 4 dny</span>
                                        <?php endif; ?>
                                    </td>
                                    <td><?= h($r['coach_email']) ?></td>
                                    <td>
                                        <?php if ($r['sent']): ?>
                                            <i class="fas fa-check-circle text-success"></i> Odesláno
                                        <?php else: ?>
                                            <i class="fas fa-times-circle text-danger"></i> Chyba
                                        <?php endif; ?>
                                    </td>
                                </tr>
                            <?php endforeach; ?>
                            </tbody>
                        </table>
                    </div>
                    <?php endif; ?>
                <?php endif; ?>

                <h6 class="fw-bold mb-3">Nastavení cronu</h6>
                <p class="text-muted small mb-2">
                    Narozeninové e-maily se odesílají automaticky jednou denně přes cron.
                    Nastavte cron u vašeho hostingu (Wedos → Správa cronů):
                </p>

                <div class="mb-3">
                    <label class="form-label fw-semibold small">Příkaz (CLI cron – doporučeno):</label>
                    <div class="input-group">
                        <input type="text" class="form-control form-control-sm font-monospace"
                               id="cronCmd"
                               value="php <?= h(str_replace('\\', '/', realpath(__DIR__ . '/../cron_birthday.php'))) ?>"
                               readonly>
                        <button class="btn btn-outline-secondary btn-sm" type="button"
                                onclick="copyText('cronCmd')">
                            <i class="fas fa-copy"></i>
                        </button>
                    </div>
                    <div class="form-text">Spouštět každý den – ideálně v 6:00 ráno.</div>
                </div>

                <div class="mb-4">
                    <label class="form-label fw-semibold small">URL cron (HTTP – alternativa):</label>
                    <div class="input-group">
                        <input type="text" class="form-control form-control-sm font-monospace"
                               id="cronUrl"
                               value="<?= h($cronUrl) ?>"
                               readonly>
                        <button class="btn btn-outline-secondary btn-sm" type="button"
                                onclick="copyText('cronUrl')">
                            <i class="fas fa-copy"></i>
                        </button>
                    </div>
                    <div class="form-text text-warning">
                        <i class="fas fa-shield-alt me-1"></i>
                        URL obsahuje secret token – nikomu ji nezveřejňujte!
                    </div>
                </div>

                <hr>
                <h6 class="fw-bold mb-3">Ruční spuštění</h6>
                <p class="text-muted small mb-3">
                    Kliknutím spustíte notifikace ihned. Duplicity jsou hlídány – pokud byl email pro
                    daného sportovce letos již odeslán, odesílat se nebude znovu.
                </p>
                <form method="post">
                    <?= csrfField() ?>
                    <input type="hidden" name="action" value="run_birthday">
                    <button type="submit" class="btn fw-semibold"
                            style="background:#7c3aed;color:#fff;border:none"
                            onclick="return confirm('Spustit narozeninové notifikace nyní?')">
                        <i class="fas fa-play me-1"></i>Spustit notifikace nyní
                    </button>
                </form>
            </div>
        </div>
    </div>

    <!-- ── Karta: Nadcházející narozeniny ── -->
    <div class="col-lg-5">
        <div class="card border-0 shadow-sm">
            <div class="card-header fw-bold" style="background:#1e1e2e;color:#fff">
                <i class="fas fa-calendar-days me-2"></i>Nadcházející narozeniny (14 dní)
            </div>
            <div class="card-body p-0">
                <?php if (empty($upcomingBirthdays)): ?>
                <div class="p-4 text-muted text-center small">
                    <i class="fas fa-calendar-xmark fa-2x mb-2 d-block"></i>
                    Žádné narozeniny v příštích 14 dnech.
                </div>
                <?php else: ?>
                <div class="list-group list-group-flush">
                    <?php foreach ($upcomingBirthdays as $b): ?>
                    <?php
                        $days    = (int)$b['days_left'];
                        $bdFmt   = (new DateTime($b['birth_date']))->format('d.m.');
                        $coach   = $b['coach_name'] ?: $b['coach_username'];
                        $hasEmail = !empty($b['coach_email']);
                        if ($days === 0) {
                            $dayLabel = '<span class="badge" style="background:#ef4444">Dnes!</span>';
                        } elseif ($days <= 4) {
                            $dayLabel = '<span class="badge bg-warning text-dark">Za ' . $days . ' dní</span>';
                        } else {
                            $dayLabel = '<span class="badge bg-secondary">Za ' . $days . ' dní</span>';
                        }
                    ?>
                    <div class="list-group-item px-4 py-3">
                        <div class="d-flex justify-content-between align-items-start">
                            <div>
                                <strong><?= h($b['first_name'] . ' ' . $b['last_name']) ?></strong>
                                <span class="text-muted small ms-1">(<?= h($bdFmt) ?>)</span><br>
                                <span class="text-muted small">
                                    <i class="fas fa-user-tie me-1"></i><?= h($coach) ?>
                                    <?php if (!$hasEmail): ?>
                                    <span class="badge bg-danger ms-1" title="Trenér nemá e-mail – notifikace nepůjde odeslat">bez e-mailu</span>
                                    <?php endif; ?>
                                </span>
                            </div>
                            <div><?= $dayLabel ?></div>
                        </div>
                    </div>
                    <?php endforeach; ?>
                </div>
                <?php endif; ?>
            </div>
        </div>
    </div>

    <!-- ── Karta: Log odeslaných notifikací ── -->
    <div class="col-12">
        <div class="card border-0 shadow-sm">
            <div class="card-header fw-bold" style="background:#1e1e2e;color:#fff">
                <i class="fas fa-history me-2"></i>Log odeslaných narozeninových notifikací
                <span class="badge bg-secondary ms-2"><?= count($recentNotifs) ?></span>
            </div>
            <?php if (empty($recentNotifs)): ?>
            <div class="card-body text-muted text-center py-4 small">
                <i class="fas fa-inbox fa-2x mb-2 d-block"></i>
                Zatím nebyly odeslány žádné narozeninové notifikace.
            </div>
            <?php else: ?>
            <div class="table-responsive">
                <table class="table table-hover mb-0">
                    <thead class="table-light">
                        <tr>
                            <th>Odesláno</th>
                            <th>Typ</th>
                            <th>Sportovec</th>
                            <th>Trenér</th>
                            <th>E-mail trenéra</th>
                        </tr>
                    </thead>
                    <tbody>
                    <?php foreach ($recentNotifs as $n): ?>
                    <tr>
                        <td class="text-muted small"><?= h(formatDateTime($n['sent_at'])) ?></td>
                        <td>
                            <?php if ($n['notification_type'] === 'birthday'): ?>
                                <span class="badge" style="background:#f59e0b">
                                    <i class="fas fa-birthday-cake me-1"></i>Narozeniny
                                </span>
                            <?php else: ?>
                                <span class="badge bg-secondary">
                                    <i class="fas fa-bell me-1"></i>Upozornění (4 dny)
                                </span>
                            <?php endif; ?>
                        </td>
                        <td>
                            <?= h($n['first_name'] . ' ' . $n['last_name']) ?>
                            <?php if (!empty($n['birth_date'])): ?>
                            <span class="text-muted small">(<?= h((new DateTime($n['birth_date']))->format('d.m.Y')) ?>)</span>
                            <?php endif; ?>
                        </td>
                        <td><?= h($n['coach_name'] ?: $n['coach_username']) ?></td>
                        <td class="text-muted small"><?= h($n['coach_email'] ?? '–') ?></td>
                    </tr>
                    <?php endforeach; ?>
                    </tbody>
                </table>
            </div>
            <?php endif; ?>
        </div>
    </div>

</div><!-- /.row -->

<div class="modal fade" id="templateModal" tabindex="-1" aria-labelledby="templateModalLabel" aria-hidden="true">
    <div class="modal-dialog modal-xl modal-dialog-scrollable">
        <div class="modal-content">
            <form method="post">
                <?= csrfField() ?>
                <input type="hidden" name="action" value="save_template">
                <div class="modal-header">
                    <h5 class="modal-title" id="templateModalLabel">Upravit šablonu</h5>
                    <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Close"></button>
                </div>
                <div class="modal-body">
                    <div class="row g-3">
                        <div class="col-md-4">
                            <label class="form-label">Klíč</label>
                            <input type="text" name="key" id="templateKey" class="form-control" readonly>
                        </div>
                        <div class="col-md-8">
                            <label class="form-label">Název</label>
                            <input type="text" name="name" id="templateName" class="form-control" required>
                        </div>
                        <div class="col-12">
                            <label class="form-label">Popis</label>
                            <textarea name="description" id="templateDescription" class="form-control" rows="2"></textarea>
                        </div>
                        <div class="col-12">
                            <label class="form-label">Předmět</label>
                            <input type="text" name="subject" id="templateSubject" class="form-control">
                        </div>
                        <div class="col-12">
                            <label class="form-label">Text e-mailu</label>
                            <textarea name="body" id="templateBody" class="form-control" rows="12" placeholder="Např. {athlete_name}, {coach_name}, {login_url}"></textarea>
                        </div>
                        <div class="col-12">
                            <div class="form-check form-switch">
                                <input class="form-check-input" type="checkbox" name="is_active" id="templateActive" checked>
                                <label class="form-check-label" for="templateActive">E-mail je aktivní</label>
                            </div>
                        </div>
                    </div>
                </div>
                <div class="modal-footer">
                    <button type="button" class="btn btn-secondary" data-bs-dismiss="modal">Zavřít</button>
                    <button type="submit" class="btn btn-primary">Uložit šablonu</button>
                </div>
            </form>
        </div>
    </div>
</div>

<script>
const templateModal = document.getElementById('templateModal');
if (templateModal) {
  templateModal.addEventListener('show.bs.modal', function (event) {
    const trigger = event.relatedTarget;
    document.getElementById('templateKey').value = trigger.dataset.key || '';
    document.getElementById('templateName').value = trigger.dataset.name || '';
    document.getElementById('templateDescription').value = trigger.dataset.description || '';
    document.getElementById('templateSubject').value = trigger.dataset.subject || '';
    document.getElementById('templateBody').value = trigger.dataset.body || '';
    document.getElementById('templateActive').checked = Number(trigger.dataset.active || 0) === 1;
  });
}

function copyText(id) {
    var el = document.getElementById(id);
    el.select();
    el.setSelectionRange(0, 99999);
    try {
        document.execCommand('copy');
        el.blur();
    } catch (e) {}
}
</script>

<?php renderAdminFooter(); ?>
