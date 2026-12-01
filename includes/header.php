<?php
// includes/header.php
// Volá se: renderHeader('Název stránky');
require_once __DIR__ . '/support_widget.php';
require_once __DIR__ . '/dashboard_layout.php';
require_once __DIR__ . '/exercise_database_access.php';
require_once __DIR__ . '/training_plan_access.php';

function renderHeader(string $title = '', bool $withCharts = false, bool $compactNav = false, ?bool $sidebarNav = null): void {
    if (!isLoggedIn() && athleteIsLoggedIn() && ($sidebarNav ?? true)) {
        require_once __DIR__ . '/athlete_header.php';
        renderAthleteHeader($title, $withCharts, $compactNav, true);
        return;
    }
    $coach   = getCurrentCoach();
    $exerciseDatabaseEnabled = $coach
        ? exerciseDatabaseAccessIsEnabled(getDB(), (int)$coach['id'])
        : false;
    $trainingPlansEnabled = $coach
        ? trainingPlanAccessIsEnabled(getDB(), (int)$coach['id'])
        : false;
    $sidebarNav = $sidebarNav ?? (bool)$coach;
    if ($sidebarNav) {
        $compactNav = true;
    }
    $flash   = getFlash();
    $appName = APP_NAME;
    $fullTitle = $title ? "$title – $appName" : $appName;
    $openTrainingAlerts = [];
    if ($coach) {
        try {
            $openTrainingStmt = getDB()->prepare(
                'SELECT ts.id, ts.paired_session_id, ts.started_at, a.first_name, a.last_name
                 FROM training_sessions ts
                 JOIN athletes a ON a.id = ts.athlete_id
                 WHERE a.coach_id = ?
                   AND ts.completed_at IS NULL
                   AND ts.deleted_by_coach_at IS NULL
                 ORDER BY ts.started_at ASC'
            );
            $openTrainingStmt->execute([(int)$coach['id']]);
            $openTrainingAlerts = $openTrainingStmt->fetchAll();
        } catch (Throwable $e) {
            $openTrainingAlerts = [];
        }
    }
    ?>
<!DOCTYPE html>
<html lang="cs">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <meta name="theme-color" content="#243143">
    <meta name="apple-mobile-web-app-capable" content="yes">
    <meta name="apple-mobile-web-app-status-bar-style" content="black-translucent">
    <title><?= h($fullTitle) ?></title>
    <link rel="manifest" href="<?= BASE_URL ?>/manifest.webmanifest?v=2">
    <link rel="icon" type="image/png" sizes="192x192" href="<?= BASE_URL ?>/assets/pwa/icon-192.png?v=2">
    <link rel="apple-touch-icon" sizes="180x180" href="<?= BASE_URL ?>/assets/pwa/icon-180.png?v=2">
    <link rel="stylesheet" href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.2/dist/css/bootstrap.min.css">
    <link rel="stylesheet" href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.5.0/css/all.min.css">
    <link rel="stylesheet" href="<?= BASE_URL ?>/assets/css/style.css?v=<?= (int)@filemtime(__DIR__ . '/../assets/css/style.css') ?>">
    <style>
        .coach-navbar .nav-link {
            white-space: nowrap;
        }

        .coach-navbar .top-badge {
            font-size: .6rem !important;
            line-height: 1;
            padding: .3em .48em;
        }

        .coach-navbar .profile-link {
            display: inline-block;
            max-width: 165px;
            overflow: hidden;
            text-overflow: ellipsis;
            vertical-align: bottom;
        }

        @media (min-width: 992px) {
            .coach-navbar .navbar-collapse {
                flex-wrap: wrap;
                min-width: 0;
            }

            .coach-navbar .navbar-collapse > .navbar-nav:first-child {
                flex-wrap: wrap;
            }

            .coach-navbar .navbar-collapse > .navbar-nav:last-child {
                flex-direction: row;
                flex-wrap: wrap;
                align-items: center;
            }
        }

        @media (min-width: 1600px) {
            .coach-navbar .navbar-collapse {
                display: flex !important;
                align-items: center;
                min-width: 0;
            }

            .coach-navbar .navbar-collapse > .navbar-nav:first-child {
                flex: 0 1 auto;
                min-width: 0;
                margin-right: 0 !important;
                margin-bottom: 0 !important;
                justify-content: center;
                overflow: visible;
            }

            .coach-navbar .navbar-collapse > .navbar-nav:last-child {
                flex: 0 0 auto;
                margin-left: .5rem;
                margin-bottom: 0 !important;
            }

            .coach-navbar .navbar-collapse > .navbar-nav:first-child .nav-link {
                padding-left: .38rem;
                padding-right: .38rem;
                font-size: .82rem;
            }
        }

        @media (max-width: 1399.98px) {
            .coach-navbar .nav-link {
                padding-left: .45rem;
                padding-right: .45rem;
                font-size: .92rem;
            }

            .coach-navbar .profile-link {
                max-width: 125px;
            }
        }

        .coach-compact-topbar {
            display: none !important;
        }

        .impersonation-banner {
            background: #7c3aed;
            color: #fff;
            padding: 8px 20px;
            display: flex;
            align-items: center;
            gap: 12px;
            flex-wrap: wrap;
            position: sticky;
            top: 56px;
            z-index: 1029;
            font-size: .9rem;
        }

        @media (max-width: 1427.98px) {
            .coach-navbar.coach-navbar-compact-mobile {
                display: none;
            }

            .coach-compact-topbar {
                display: flex !important;
            }

            .impersonation-banner.impersonation-banner-compact {
                top: 0;
            }
        }
    </style>
    <?php if ($sidebarNav): ?>
    <link rel="stylesheet" href="<?= BASE_URL ?>/assets/css/dashboard-sidebar.css?v=7">
    <script src="<?= BASE_URL ?>/assets/js/dashboard-sidebar.js?v=3" defer></script>
    <?php endif; ?>
    <?php if ($withCharts): ?>
    <script src="https://cdn.jsdelivr.net/npm/chart.js@4.4.1/dist/chart.umd.min.js"></script>
    <?php endif; ?>
</head>
<body<?= $sidebarNav ? ' class="' . h(dashboardSidebarBodyClass('coach', (int)$coach['id'])) . '"' : '' ?>>
<?php if ($sidebarNav) renderDashboardSidebarToggle('coach', (int)$coach['id']); ?>

<?php
$unreadMsgCount = 0;
$pendingCalendarCount = 0;
$unreadInfoCount = 0;
$unreadGalleryCount = 0;
$onlineTrainingCount = 0;
$pendingOnlineInvoiceCount = 0;
if ($coach) {
    try {
        $pdo = getDB();
        $unreadStmt = $pdo->prepare("
            SELECT COUNT(*) FROM admin_message_recipients
            WHERE coach_id = ? AND read_at IS NULL
        ");
        $unreadStmt->execute([$coach['id']]);
        $unreadMsgCount = (int)$unreadStmt->fetchColumn();

                $galleryUnreadStmt = $pdo->prepare("
                        SELECT COUNT(*)
                        FROM admin_message_recipients r
                        JOIN admin_messages m ON m.id = r.message_id
                        WHERE r.coach_id = ?
                            AND r.read_at IS NULL
                            AND m.subject = 'Nový soubor v galerii od administrátora'
                ");
                $galleryUnreadStmt->execute([$coach['id']]);
                $unreadGalleryCount = (int)$galleryUnreadStmt->fetchColumn();

        $pendingCalendarStmt = $pdo->prepare("
            SELECT COUNT(*)
            FROM coach_calendar_events
            WHERE coach_id = ?
              AND approval_status = 'pending'
              AND requested_by_athlete_id IS NOT NULL
        ");
        $pendingCalendarStmt->execute([$coach['id']]);
        $pendingCalendarCount = (int)$pendingCalendarStmt->fetchColumn();

        $infoUnreadStmt = $pdo->prepare("\n            SELECT COUNT(*)\n            FROM info_articles ia\n            JOIN info_categories ic ON ic.id = ia.category_id\n            LEFT JOIN info_article_reads_coach ir ON ir.article_id = ia.id AND ir.coach_id = ?\n            WHERE ia.is_active = 1\n              AND ia.published_at <= NOW()\n              AND ia.target_audience IN ('all', 'coach')\n              AND ic.is_active = 1\n              AND ic.audience IN ('all', 'coach')\n              AND ir.article_id IS NULL\n        ");
        $infoUnreadStmt->execute([(int)$coach['id']]);
        $unreadInfoCount = (int)$infoUnreadStmt->fetchColumn();

        $onlineTrainingStmt = $pdo->prepare("SELECT COUNT(*) FROM online_trainings WHERE trainer_id = ? AND status = 'completed' AND (trainer_reviewed_at IS NULL OR coach_reaction IS NULL OR TRIM(coach_reaction) = '')");
        $onlineTrainingStmt->execute([(int)$coach['id']]);
        $onlineTrainingCount = (int)$onlineTrainingStmt->fetchColumn();

        $onlineInvoiceTable = $pdo->query("SHOW TABLES LIKE 'admin_online_training_invoices'");
        if ($onlineInvoiceTable !== false && $onlineInvoiceTable->fetchColumn()) {
            $onlineInvoiceViewedColumn = $pdo->query("SHOW COLUMNS FROM admin_online_training_invoices LIKE 'viewed_at'");
            if ($onlineInvoiceViewedColumn !== false && $onlineInvoiceViewedColumn->fetch()) {
                $pendingOnlineInvoiceStmt = $pdo->prepare(
                    "SELECT COUNT(*) FROM admin_online_training_invoices
                     WHERE coach_id = ? AND status = 'pending' AND viewed_at IS NULL"
                );
                $pendingOnlineInvoiceStmt->execute([(int)$coach['id']]);
                $pendingOnlineInvoiceCount = (int)$pendingOnlineInvoiceStmt->fetchColumn();
            }
        }

        $coachChatTable = $pdo->query("SHOW TABLES LIKE 'admin_coach_chat_messages'");
        if ($coachChatTable !== false && (bool)$coachChatTable->fetchColumn()) {
            $coachChatUnreadStmt = $pdo->prepare("SELECT COUNT(*) FROM admin_coach_chat_messages WHERE coach_id = ? AND sender = 'admin' AND coach_read_at IS NULL");
            $coachChatUnreadStmt->execute([(int)$coach['id']]);
            $unreadMsgCount += (int)$coachChatUnreadStmt->fetchColumn();
        }

        $athleteChatTable = $pdo->query("SHOW TABLES LIKE 'coach_athlete_chat_messages'");
        if ($athleteChatTable !== false && (bool)$athleteChatTable->fetchColumn()) {
            $athleteChatUnreadStmt = $pdo->prepare("SELECT COUNT(*) FROM coach_athlete_chat_messages WHERE coach_id = ? AND sender = 'athlete' AND coach_read_at IS NULL");
            $athleteChatUnreadStmt->execute([(int)$coach['id']]);
            $unreadMsgCount += (int)$athleteChatUnreadStmt->fetchColumn();
        }
    } catch (Throwable $e) {
        $unreadMsgCount = 0;
        $pendingCalendarCount = 0;
        $unreadInfoCount = 0;
        $unreadGalleryCount = 0;
        $onlineTrainingCount = 0;
        $pendingOnlineInvoiceCount = 0;
    }
}
?>

<nav<?= $sidebarNav ? ' id="dashboard-sidebar-navigation"' : '' ?> aria-label="Hlavní navigace" class="navbar navbar-expand-lg navbar-dark bg-dark shadow-sm sticky-top coach-navbar<?= $compactNav ? ' coach-navbar-compact-mobile' : '' ?><?= $sidebarNav ? ' dashboard-sidebar' : '' ?>">
    <div class="container-fluid px-4">
        <a class="navbar-brand fw-bold text-warning" href="<?= BASE_URL ?>/dashboard.php">
            <i class="fas fa-dumbbell me-2"></i><?= h($appName) ?>
        </a>
        <button class="navbar-toggler" type="button" data-bs-toggle="collapse" data-bs-target="#mainNav">
            <span class="navbar-toggler-icon"></span>
        </button>
        <div class="collapse navbar-collapse" id="mainNav">
            <ul class="navbar-nav me-auto mb-2 mb-lg-0">
                <li class="nav-item">
                    <a class="nav-link" href="<?= BASE_URL ?>/dashboard.php">
                        <i class="fas fa-users me-1"></i>Sportovci
                    </a>
                </li>
                <li class="nav-item">
                    <a class="nav-link" href="<?= BASE_URL ?>/exercises.php">
                        <i class="fas fa-list me-1"></i>Cviky
                    </a>
                </li>
                <li class="nav-item">
                    <?php if ($exerciseDatabaseEnabled): ?>
                    <a class="nav-link d-inline-flex align-items-center" href="<?= BASE_URL ?>/exercise_database.php">
                        <i class="fas fa-dumbbell me-1"></i>Databáze cviků
                    </a>
                    <?php else: ?>
                    <span class="nav-link disabled d-inline-flex align-items-center" aria-disabled="true" tabindex="-1">
                        <i class="fas fa-dumbbell me-1"></i>Databáze cviků
                        <span class="badge rounded-pill bg-secondary ms-1">Připravujeme</span>
                    </span>
                    <?php endif; ?>
                </li>
                <li class="nav-item">
                    <a class="nav-link" href="<?= BASE_URL ?>/sady.php">
                        <i class="fas fa-layer-group me-1"></i>Tréninkové sady
                    </a>
                </li>
                <li class="nav-item">
                    <?php if ($trainingPlansEnabled): ?>
                    <a class="nav-link" href="<?= BASE_URL ?>/training_plans.php">
                        <i class="fas fa-clipboard-list me-1"></i>Tréninkové plány
                    </a>
                    <?php else: ?>
                    <span class="nav-link disabled d-inline-flex align-items-center" aria-disabled="true" tabindex="-1">
                        <i class="fas fa-clipboard-list me-1"></i>Tréninkové plány
                        <span class="badge rounded-pill bg-secondary ms-1">Připravujeme</span>
                    </span>
                    <?php endif; ?>
                </li>
                <li class="nav-item">
                    <a class="nav-link d-inline-flex align-items-center" href="<?= BASE_URL ?>/calendar.php">
                        <i class="fas fa-calendar-alt me-1"></i>Kalendář
                        <?php if ($pendingCalendarCount > 0): ?>
                        <span class="badge rounded-pill bg-warning text-dark ms-1" style="font-size:.65rem">
                            <?= $pendingCalendarCount ?>
                        </span>
                        <?php endif; ?>
                    </a>
                </li>
                <li class="nav-item">
                    <a class="nav-link" href="<?= BASE_URL ?>/diary.php">
                        <i class="fas fa-bell me-1"></i>Diář
                    </a>
                </li>
                <li class="nav-item">
                    <a class="nav-link" href="<?= BASE_URL ?>/coach_promo_events.php">
                        <i class="fas fa-bullhorn me-1"></i>Moje akce
                    </a>
                </li>
                <li class="nav-item"><a class="nav-link" href="<?= BASE_URL ?>/special_training.php"><i class="fas fa-flag-checkered me-1"></i>Events</a></li>
                <li class="nav-item"><a class="nav-link" href="<?= BASE_URL ?>/calendar_replacements.php"><i class="fas fa-calendar-check me-1"></i>Náhrady</a></li>
                <li class="nav-item"><a class="nav-link d-inline-flex align-items-center" href="<?= BASE_URL ?>/online_training.php"><i class="fas fa-laptop me-1"></i>Online tréninky<?php if ($onlineTrainingCount > 0): ?><span class="badge rounded-pill bg-warning text-dark ms-1 top-badge"><?= $onlineTrainingCount ?></span><?php endif; ?></a></li>
                <li class="nav-item"><a class="nav-link" href="<?= BASE_URL ?>/online_subscriptions.php"><i class="fas fa-calendar-check me-1"></i>Online předplatná</a></li>
                <?php if (calculatorAppVisibleForUser('coach', (int)($coach['id'] ?? 0))): ?>
                <li class="nav-item"><a class="nav-link" href="<?= BASE_URL ?>/calculators.php" title="Kalkulačky jsou ve vývoji"><i class="fas fa-calculator me-1"></i>Kalkulačky <span class="badge rounded-pill bg-secondary ms-1">Ve vývoji</span></a></li>
                <?php endif; ?>
                <?php if (mycoachAppEnabled()): ?>
                <li class="nav-item"><a class="nav-link" href="<?= BASE_URL ?>/mycoach.php"><i class="fas fa-brain me-1"></i>MYCoach</a></li>
                <?php endif; ?>
                <li class="nav-item">
                    <a class="nav-link d-inline-flex align-items-center" href="<?= BASE_URL ?>/payments.php">
                        <i class="fas fa-wallet me-1"></i>Platby
                        <?php if ($pendingOnlineInvoiceCount > 0): ?><span class="badge rounded-pill bg-danger ms-1 top-badge"><?= $pendingOnlineInvoiceCount ?></span><?php endif; ?>
                    </a>
                </li>
                <li class="nav-item">
                    <a class="nav-link" href="<?= BASE_URL ?>/meal_plans.php">
                        <i class="fas fa-utensils me-1"></i>Jídelníčky
                    </a>
                </li>
                <li class="nav-item">
                    <a class="nav-link d-inline-flex align-items-center" href="<?= BASE_URL ?>/gallery.php">
                        <i class="fas fa-images me-1"></i>Galerie
                        <?php if ($unreadGalleryCount > 0): ?>
                        <span class="badge rounded-pill bg-danger ms-1 top-badge"><?= $unreadGalleryCount ?></span>
                        <?php endif; ?>
                    </a>
                </li>
                <li class="nav-item">
                    <a class="nav-link" href="<?= BASE_URL ?>/videos.php">
                        <i class="fas fa-video me-1"></i>Videa
                    </a>
                </li>
                <li class="nav-item">
                    <a class="nav-link" href="<?= BASE_URL ?>/coach_manual.php">
                        <i class="fas fa-circle-question me-1"></i>Návod
                    </a>
                </li>
                <li class="nav-item">
                    <a class="nav-link" href="<?= BASE_URL ?>/coach_terms.php">
                        <i class="fas fa-file-contract me-1"></i>Podmínky
                    </a>
                </li>
            </ul>
            <?php if ($coach): ?>
            <div class="navbar-nav">
                <a class="nav-link d-inline-flex align-items-center" href="<?= BASE_URL ?>/zpravy.php" title="Zprávy">
                    <i class="fas fa-envelope me-1"></i><span class="d-none d-xl-inline">Zprávy</span>
                    <?php if ($unreadMsgCount > 0): ?>
                    <span class="badge rounded-pill bg-danger ms-1 top-badge">
                        <?= $unreadMsgCount ?>
                    </span>
                    <?php endif; ?>
                </a>
                <a class="nav-link d-inline-flex align-items-center" href="<?= BASE_URL ?>/infokanal.php" title="Infokanál" aria-label="Infokanál">
                    <i class="fas fa-lightbulb" style="font-size:1.1rem"></i>
                    <?php if ($sidebarNav): ?><span class="ms-2">Infokanál</span><?php endif; ?>
                    <?php if ($unreadInfoCount > 0): ?>
                    <span class="badge rounded-pill bg-danger ms-1 top-badge">
                        <?= $unreadInfoCount ?>
                    </span>
                    <?php endif; ?>
                </a>
                <a class="nav-link text-secondary" href="<?= BASE_URL ?>/profile.php">
                    <i class="fas fa-user-tie me-1"></i><span class="profile-link"><?= h($coach['name'] ?: $coach['username']) ?></span>
                </a>
                <a class="nav-link" href="<?= BASE_URL ?>/dashboard.php"><i class="fas fa-house me-1"></i>Domů</a>
                <a class="nav-link text-danger" href="<?= BASE_URL ?>/logout.php">
                    <i class="fas fa-sign-out-alt me-1"></i>Odhlásit
                </a>
            </div>
            <?php elseif (athleteIsLoggedIn()): ?>
            <div class="navbar-nav">
                <a class="nav-link" href="<?= BASE_URL ?>/athlete_dashboard.php"><i class="fas fa-house me-1"></i>Domů</a>
                <a class="nav-link text-danger" href="<?= BASE_URL ?>/logout.php"><i class="fas fa-sign-out-alt me-1"></i>Odhlásit</a>
            </div>
            <?php endif; ?>
        </div>
    </div>
</nav>

<?php if (!empty($_SESSION['impersonating_admin_id'])): ?>
<div class="impersonation-banner<?= $compactNav ? ' impersonation-banner-compact' : '' ?>">
    <span>
        <i class="fas fa-user-secret me-2"></i>
        Prohlížíte profil trenéra <strong><?= h($_SESSION['coach_name'] ?? '') ?></strong> jako administrátor.
    </span>
    <a href="<?= BASE_URL ?>/admin/end_impersonate.php"
       class="btn btn-sm ms-auto fw-bold"
       style="background:#fff;color:#7c3aed;border:none;white-space:nowrap">
        <i class="fas fa-arrow-left me-1"></i>Zpět do admin panelu
    </a>
</div>
<?php endif; ?>

<div class="container-fluid px-3 px-md-4 py-3 py-md-4">
<?php if (!empty($openTrainingAlerts)): ?>
<div class="modal fade" id="unfinishedTrainingModal" tabindex="-1" aria-labelledby="unfinishedTrainingModalLabel" aria-hidden="true" data-bs-backdrop="static">
    <div class="modal-dialog modal-dialog-centered">
        <div class="modal-content border-0 shadow-lg">
            <div class="modal-header bg-warning text-dark">
                <h5 class="modal-title fw-bold" id="unfinishedTrainingModalLabel">
                    <i class="fas fa-clock me-2"></i>Trénink stále není ukončený
                </h5>
            </div>
            <div class="modal-body">
                <p class="mb-3">U některého tréninku uplynulo od zahájení 120 minut. Zkontrolujte prosím, zda jste ho nezapomněli ukončit.</p>
                <div class="list-group">
                <?php foreach ($openTrainingAlerts as $openTraining): ?>
                    <?php $openTrainingName = trim((string)$openTraining['first_name'] . ' ' . (string)$openTraining['last_name']); ?>
                    <div class="list-group-item d-flex justify-content-between align-items-center gap-3" data-training-start="<?= h((string)$openTraining['started_at']) ?>">
                        <span class="fw-semibold"><?= h($openTrainingName) ?></span>
                        <span class="text-muted text-nowrap"><?= h(formatDateTime((string)$openTraining['started_at'])) ?></span>
                    </div>
                <?php endforeach; ?>
                </div>
            </div>
            <div class="modal-footer">
                <button type="button" class="btn btn-outline-secondary" data-bs-dismiss="modal">Později</button>
                <a href="#" class="btn btn-warning fw-bold" id="unfinishedTrainingOpenBtn">
                    <i class="fas fa-flag-checkered me-1"></i>Přejít k ukončení
                </a>
            </div>
        </div>
    </div>
</div>
<script>
document.addEventListener('DOMContentLoaded', function () {
    var unfinishedTrainingModal = document.getElementById('unfinishedTrainingModal');
    if (!unfinishedTrainingModal || typeof bootstrap === 'undefined') return;

    var openTrainings = <?= json_encode(array_map(static function (array $training): array {
        return [
            'id' => (int)$training['id'],
            'paired_session_id' => $training['paired_session_id'] !== null ? (int)$training['paired_session_id'] : null,
            'started_at' => (string)$training['started_at'],
        ];
    }, $openTrainingAlerts), JSON_UNESCAPED_SLASHES) ?>;
    var warningDelay = 120 * 60 * 1000;
    var now = Date.now();
    var overdueTraining = openTrainings.find(function (training) {
        return now - new Date(training.started_at.replace(' ', 'T')).getTime() >= warningDelay;
    });
    if (!overdueTraining) return;

    if (new URLSearchParams(window.location.search).get('finish_training') === '1') {
        var completeModal = document.getElementById('completeModal');
        if (completeModal) new bootstrap.Modal(completeModal).show();
        return;
    }

    unfinishedTrainingModal.querySelectorAll('[data-training-start]').forEach(function (item) {
        var startedAt = new Date(item.dataset.trainingStart.replace(' ', 'T')).getTime();
        item.classList.toggle('d-none', now - startedAt < warningDelay);
    });

    var target = overdueTraining.paired_session_id
        ? '<?= BASE_URL ?>/training_paired_session.php?id=' + overdueTraining.paired_session_id + '&finish_training=1'
        : '<?= BASE_URL ?>/training_session.php?id=' + overdueTraining.id + '&finish_training=1';
    document.getElementById('unfinishedTrainingOpenBtn').href = target;

    var modal = new bootstrap.Modal(unfinishedTrainingModal);
    var remaining = warningDelay - (now - new Date(overdueTraining.started_at.replace(' ', 'T')).getTime());
    window.setTimeout(function () { modal.show(); }, Math.max(0, remaining));
});
</script>
<?php endif; ?>
<?php if ($flash): ?>
<div class="alert alert-<?= h($flash['type']) ?> alert-dismissible fade show" role="alert">
    <?= !empty($flash['html']) ? $flash['message'] : h($flash['message']) ?>
    <button type="button" class="btn-close" data-bs-dismiss="alert"></button>
</div>
<?php endif; ?>

<?php if ($compactNav && $coach): ?>
<div class="d-flex coach-compact-topbar justify-content-between align-items-center gap-2 flex-wrap mb-3">
    <div class="fw-bold fs-5"><?= h($title ?: 'Přehled') ?></div>
    <div class="d-flex align-items-center gap-2 flex-wrap">
        <a href="<?= BASE_URL ?>/dashboard.php" class="btn coach-topbar-action fw-bold">
            <i class="fas fa-house me-1"></i>Domů
        </a>
        <a href="<?= BASE_URL ?>/logout.php" class="btn coach-topbar-action coach-topbar-action--logout fw-bold">
            <i class="fas fa-sign-out-alt me-1"></i>Odhlásit
        </a>
    </div>
</div>
<?php endif; ?>

<?php
// Hláška po přihlášení: zobrazit jen pokud existuje zpráva, trenér ji trvale neskryl
// a v této session ještě nebyla zobrazena (= jednou za přihlášení)
$_loginMsg = null;
if ($coach && empty($_SESSION['login_msg_shown'])) {
    $_pdo2 = getDB();
    $_lm   = $_pdo2->query('SELECT * FROM login_message ORDER BY id DESC LIMIT 1')->fetch();
    if ($_lm) {
        $_seen = $_pdo2->prepare(
            'SELECT 1 FROM coach_message_seen WHERE coach_id = ? AND message_version = ?'
        );
        $_seen->execute([$coach['id'], $_lm['version']]);
        if (!$_seen->fetch()) {
            $_loginMsg = $_lm;
            $_SESSION['login_msg_shown'] = true; // nezobrazovat víckrát ve stejné session
        }
    }
}
if ($_loginMsg):
    // Rozdělit zprávu: první řádek = nadpis (tučně), zbytek = tělo
    $_lmLines = explode("\n", $_loginMsg['message'], 2);
    $_lmTitle = trim($_lmLines[0]);
    $_lmBody  = isset($_lmLines[1]) ? trim($_lmLines[1]) : '';
?>
<!-- Modal: hláška po přihlášení -->
<div class="modal fade" id="loginMessageModal" tabindex="-1" data-bs-backdrop="static" data-bs-keyboard="false">
    <div class="modal-dialog modal-dialog-centered">
        <div class="modal-content border-0 shadow-lg">
            <div class="modal-header" style="background:#1e1e2e;border-bottom:2px solid #f59e0b">
                <span style="font-size:1.1rem;font-weight:700;color:#f59e0b">
                    <i class="fas fa-triangle-exclamation me-2"></i>Důležité upozornění
                </span>
            </div>
            <div class="modal-body">
                <?php if ($_lmTitle !== ''): ?>
                <p class="fw-bold mb-2" style="font-size:1rem"><?= h($_lmTitle) ?></p>
                <?php endif; ?>
                <?php if ($_lmBody !== ''): ?>
                <p class="mb-0" style="white-space:pre-wrap;color:#374151"><?= h($_lmBody) ?></p>
                <?php endif; ?>
            </div>
            <div class="modal-footer flex-column align-items-start gap-2">
                <div class="form-check mb-1">
                    <input class="form-check-input" type="checkbox" id="loginMsgDismiss">
                    <label class="form-check-label text-muted" for="loginMsgDismiss">
                        Příště nezobrazovat
                    </label>
                </div>
                <button type="button" class="btn btn-warning w-100 fw-bold" id="loginMsgOk">
                    <i class="fas fa-check me-1"></i>Rozumím
                </button>
            </div>
        </div>
    </div>
</div>
<script>
document.addEventListener('DOMContentLoaded', function () {
    var modal   = new bootstrap.Modal(document.getElementById('loginMessageModal'));
    var version = <?= (int)$_loginMsg['version'] ?>;
    var csrfToken = <?= json_encode(csrfToken()) ?>;

    modal.show();

    document.getElementById('loginMsgOk').addEventListener('click', function () {
        var dismiss = document.getElementById('loginMsgDismiss').checked;
        if (dismiss) {
            // Trvale uložit do DB, pak zavřít
            var fd = new FormData();
            fd.append('csrf_token', csrfToken);
            fd.append('message_version', version);
            fetch('<?= BASE_URL ?>/api/dismiss_login_message.php', {
                method: 'POST',
                body: fd,
                credentials: 'same-origin'
            }).finally(function () { modal.hide(); });
        } else {
            modal.hide();
        }
    });
});
</script>
<?php endif; ?>
    <?php
}

function renderFooter(): void {
    if (!isLoggedIn() && athleteIsLoggedIn()) {
        require_once __DIR__ . '/athlete_header.php';
        renderAthleteFooter();
        return;
    }
    $appName = APP_NAME;
    ?>
</div><!-- /container-fluid -->

<footer class="footer mt-auto py-3 bg-dark text-center text-secondary">
    <small><?= h($appName) ?> &copy; <?= date('Y') ?></small>
</footer>

<div class="modal fade" id="modalMyCoachComingSoon" tabindex="-1" aria-labelledby="modalMyCoachComingSoonLabel" aria-hidden="true">
  <div class="modal-dialog modal-dialog-centered">
    <div class="modal-content border-0" style="background:linear-gradient(135deg,#1a1a1a 0%,#2a2a2a 100%);border:1px solid #f7941d !important;border-radius:12px;">
      <div class="modal-header border-0 pb-0">
        <h5 class="modal-title fw-bold" id="modalMyCoachComingSoonLabel" style="color:#f7941d;">
          <i class="fas fa-brain me-2"></i>MyCoach
        </h5>
        <button type="button" class="btn-close btn-close-white" data-bs-dismiss="modal" aria-label="Zavřít"></button>
      </div>
      <div class="modal-body text-center py-4">
        <div class="mb-3" style="font-size:3rem;line-height:1;">⚙️</div>
        <h4 class="fw-bold mb-2" style="color:#fff;">Aplikace je ve vývoji</h4>
        <p class="mb-0" style="color:#bbb;">Pracujeme na platformě MyCoach – videocvičení, tréninky, encyklopedie cviků a mnoho dalšího.<br><br><strong style="color:#f7941d;">O spuštění vás budeme včas informovat.</strong></p>
      </div>
      <div class="modal-footer border-0 pt-0 justify-content-center">
        <button type="button" class="btn btn-outline-warning px-4 fw-semibold" data-bs-dismiss="modal">Rozumím</button>
      </div>
    </div>
  </div>
</div>

<script src="https://cdn.jsdelivr.net/npm/bootstrap@5.3.2/dist/js/bootstrap.bundle.min.js"></script>
<script src="<?= BASE_URL ?>/assets/js/mycoach-theme.js"></script>
<script src="<?= BASE_URL ?>/assets/js/app.js"></script>
<script src="<?= BASE_URL ?>/assets/js/pwa.js?v=3" data-push-csrf="<?= h(csrfToken()) ?>" defer></script>
<?php renderSupportWidget('coach'); ?>
</body>
</html>
<?php
}
