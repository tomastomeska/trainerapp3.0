<?php
require_once __DIR__ . '/support_widget.php';
require_once __DIR__ . '/dashboard_layout.php';
require_once __DIR__ . '/payment_access.php';

function renderAthleteHeader(string $title = '', bool $withCharts = false, bool $compactNav = false, ?bool $sidebarNav = null): void {
    $athlete = getCurrentAthlete();
    $athletePaymentsEnabled = $athlete
        ? paymentAccessIsEnabled(getDB(), (int)$athlete['id'], (int)$athlete['coach_id'])
        : false;
    $sidebarNav = $sidebarNav ?? (bool)$athlete;
    if ($sidebarNav) {
        $compactNav = true;
    }
    $flash = getFlash();
    $fullTitle = $title !== '' ? ($title . ' - ' . APP_NAME) : APP_NAME;
    $unread = 0;
    $unreadInfo = 0;
    $unreadGallery = 0;
    $onlineTrainingCount = 0;
    $hasPendingAgreement = false;

    if ($athlete) {
        try {
            $pdo = getDB();
            $stmt = $pdo->prepare('SELECT COUNT(*) FROM athlete_notifications WHERE athlete_id = ? AND read_at IS NULL');
            $stmt->execute([(int)$athlete['id']]);
            $unread = (int)$stmt->fetchColumn();

                        $galleryUnreadStmt = $pdo->prepare(
                                "SELECT COUNT(*) FROM athlete_notifications
                                 WHERE athlete_id = ? AND read_at IS NULL
                                     AND subject = 'Nový soubor v galerii od administrátora'"
                        );
                        $galleryUnreadStmt->execute([(int)$athlete['id']]);
                        $unreadGallery = (int)$galleryUnreadStmt->fetchColumn();

            $infoUnreadStmt = $pdo->prepare("\n                SELECT COUNT(*)\n                FROM info_articles ia\n                JOIN info_categories ic ON ic.id = ia.category_id\n                LEFT JOIN info_article_reads_athlete ir ON ir.article_id = ia.id AND ir.athlete_id = ?\n                WHERE ia.is_active = 1\n                  AND ia.published_at <= NOW()\n                  AND ia.target_audience IN ('all', 'athlete')\n                  AND ic.is_active = 1\n                  AND ic.audience IN ('all', 'athlete')\n                  AND ir.article_id IS NULL\n            ");
            $infoUnreadStmt->execute([(int)$athlete['id']]);
            $unreadInfo = (int)$infoUnreadStmt->fetchColumn();

            $onlineTrainingStmt = $pdo->prepare("SELECT COUNT(*) FROM online_trainings WHERE athlete_id = ? AND status IN ('sent', 'in_progress')");
            $onlineTrainingStmt->execute([(int)$athlete['id']]);
            $onlineTrainingCount = (int)$onlineTrainingStmt->fetchColumn();

            $agreementAlertStmt = $pdo->prepare(
                "SELECT COUNT(*)
                 FROM coach_athlete_agreements ca
                 LEFT JOIN coach_athlete_agreement_responses car
                   ON car.agreement_id = ca.id
                  AND car.athlete_id = ?
                 WHERE ca.coach_id = ?
                   AND ca.is_active = 1
                   AND car.id IS NULL"
            );
            $agreementAlertStmt->execute([(int)$athlete['id'], (int)$athlete['coach_id']]);
            $hasPendingAgreement = ((int)$agreementAlertStmt->fetchColumn()) > 0;

            $adminChatTable = $pdo->query("SHOW TABLES LIKE 'admin_athlete_chat_messages'");
            if ($adminChatTable !== false && (bool)$adminChatTable->fetchColumn()) {
                $adminChatUnreadStmt = $pdo->prepare("SELECT COUNT(*) FROM admin_athlete_chat_messages WHERE athlete_id = ? AND sender = 'admin' AND athlete_read_at IS NULL");
                $adminChatUnreadStmt->execute([(int)$athlete['id']]);
                $unread += (int)$adminChatUnreadStmt->fetchColumn();
            }

            $coachChatTable = $pdo->query("SHOW TABLES LIKE 'coach_athlete_chat_messages'");
            if ($coachChatTable !== false && (bool)$coachChatTable->fetchColumn()) {
                $coachChatUnreadStmt = $pdo->prepare("SELECT COUNT(*) FROM coach_athlete_chat_messages WHERE athlete_id = ? AND sender = 'coach' AND athlete_read_at IS NULL");
                $coachChatUnreadStmt->execute([(int)$athlete['id']]);
                $unread += (int)$coachChatUnreadStmt->fetchColumn();
            }
        } catch (Throwable $e) {
            $unread = 0;
            $unreadInfo = 0;
            $unreadGallery = 0;
            $onlineTrainingCount = 0;
            $hasPendingAgreement = false;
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
    <link rel="stylesheet" href="<?= BASE_URL ?>/assets/css/medals.css">
    <style>
        .athlete-compact-topbar {
            display: flex !important;
        }

        .athlete-navbar .nav-link {
            white-space: nowrap;
        }

        @media (min-width: 992px) {
            .athlete-navbar .navbar-collapse {
                flex-wrap: wrap;
                min-width: 0;
            }

            .athlete-navbar .navbar-nav {
                flex-wrap: wrap;
            }

            .athlete-navbar .navbar-nav:last-child {
                flex-direction: row;
                align-items: center;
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
<body<?= $sidebarNav ? ' class="' . h(dashboardSidebarBodyClass('athlete', (int)$athlete['id'])) . '"' : '' ?>>
<?php if ($sidebarNav) renderDashboardSidebarToggle('athlete', (int)$athlete['id']); ?>
<?php if (!$compactNav || $sidebarNav): ?>
<nav<?= $sidebarNav ? ' id="dashboard-sidebar-navigation"' : '' ?> aria-label="Hlavní navigace" class="navbar navbar-expand-lg navbar-dark bg-dark shadow-sm sticky-top athlete-navbar<?= $sidebarNav ? ' dashboard-sidebar' : '' ?>">
    <div class="container-fluid px-4">
        <a class="navbar-brand fw-bold text-warning" href="<?= BASE_URL ?>/athlete_dashboard.php">
            <i class="fas fa-dumbbell me-2"></i><?= h(APP_NAME) ?>
        </a>
        <button class="navbar-toggler" type="button" data-bs-toggle="collapse" data-bs-target="#athleteNav">
            <span class="navbar-toggler-icon"></span>
        </button>
        <div class="collapse navbar-collapse" id="athleteNav">
            <ul class="navbar-nav me-auto mb-2 mb-lg-0">
                <li class="nav-item"><a class="nav-link" href="<?= BASE_URL ?>/athlete_dashboard.php"><i class="fas fa-user me-1"></i>Profil</a></li>
                <li class="nav-item"><a class="nav-link" href="<?= BASE_URL ?>/athlete_medals.php"><i class="fas fa-medal me-1"></i>Moje ocenění</a></li>
                <li class="nav-item"><a class="nav-link" href="<?= BASE_URL ?>/athlete_calendar.php"><i class="fas fa-calendar-alt me-1"></i>Kalendář</a></li>
                <li class="nav-item"><a class="nav-link" href="<?= BASE_URL ?>/diary.php"><i class="fas fa-bell me-1"></i>Diář</a></li>
                <li class="nav-item"><a class="nav-link" href="<?= BASE_URL ?>/athlete_special_training.php"><i class="fas fa-flag-checkered me-1"></i>Events</a></li>
                <li class="nav-item"><a class="nav-link d-inline-flex align-items-center" href="<?= BASE_URL ?>/online_training.php"><i class="fas fa-laptop me-1"></i>Online tréninky<?php if ($onlineTrainingCount > 0): ?><span class="badge rounded-pill bg-danger ms-1" style="font-size:.65rem"><?= $onlineTrainingCount ?></span><?php endif; ?></a></li>
                <li class="nav-item"><a class="nav-link" href="<?= BASE_URL ?>/athlete_training_plans.php"><i class="fas fa-clipboard-list me-1"></i>Tréninkové plány</a></li>
                <?php if ($athlete && calculatorAppVisibleForUser('athlete', (int)$athlete['id'])): ?>
                <li class="nav-item"><a class="nav-link" href="<?= BASE_URL ?>/calculators.php" title="Kalkulačky jsou ve vývoji"><i class="fas fa-calculator me-1"></i>Kalkulačky <span class="badge rounded-pill bg-secondary ms-1">Ve vývoji</span></a></li>
                <?php endif; ?>
                <?php if (mycoachAppEnabled()): ?>
                <li class="nav-item"><a class="nav-link" href="<?= BASE_URL ?>/athlete_mycoach.php"><i class="fas fa-brain me-1"></i>MYCoach</a></li>
                <?php endif; ?>
                <li class="nav-item">
                    <a
                        class="nav-link<?= $athletePaymentsEnabled ? '' : ' text-secondary opacity-50' ?>"
                        href="<?= BASE_URL ?>/athlete_payments.php"
                        title="<?= $athletePaymentsEnabled ? 'Platby' : 'Platby jsou vypnuté. Kliknutím zobrazíte informace.' ?>"
                    >
                        <i class="fas fa-wallet me-1"></i>Platby
                        <?php if (!$athletePaymentsEnabled): ?><span class="badge rounded-pill bg-secondary ms-1">Vypnuto</span><?php endif; ?>
                    </a>
                </li>
                <li class="nav-item"><a class="nav-link" href="<?= BASE_URL ?>/athlete_mealplans.php"><i class="fas fa-utensils me-1"></i>Jídelníčky</a></li>
                <li class="nav-item"><a class="nav-link" href="<?= BASE_URL ?>/athlete_food_diary.php"><i class="fas fa-bowl-food me-1"></i>Strava</a></li>
                <li class="nav-item"><a class="nav-link" href="<?= BASE_URL ?>/athlete_graphs.php"><i class="fas fa-chart-line me-1"></i>Grafy</a></li>
                <li class="nav-item"><a class="nav-link d-inline-flex align-items-center" href="<?= BASE_URL ?>/athlete_gallery.php"><i class="fas fa-images me-1"></i>Galerie
                    <?php if ($unreadGallery > 0): ?>
                    <span class="badge rounded-pill bg-danger ms-1" style="font-size:.65rem"><?= $unreadGallery ?></span>
                    <?php endif; ?>
                </a></li>
                <li class="nav-item"><a class="nav-link" href="<?= BASE_URL ?>/athlete_videos.php"><i class="fas fa-video me-1"></i>Videa</a></li>
                <li class="nav-item"><a class="nav-link" href="<?= BASE_URL ?>/athlete_manual.php"><i class="fas fa-circle-question me-1"></i>Návod</a></li>
                <li class="nav-item"><a class="nav-link d-inline-flex align-items-center" href="<?= BASE_URL ?>/athlete_terms.php"><i class="fas fa-file-contract me-1"></i>Podmínky
                    <?php if ($hasPendingAgreement): ?>
                    <span class="badge rounded-pill bg-danger ms-1" title="Čeká na potvrzení dohody s trenérem" style="font-size:.65rem">Akce</span>
                    <?php endif; ?>
                </a></li>
                <li class="nav-item"><a class="nav-link d-inline-flex align-items-center" href="<?= BASE_URL ?>/athlete_zpravy.php"><i class="fas fa-envelope me-1"></i>Zprávy
                    <?php if ($unread > 0): ?>
                    <span class="badge rounded-pill bg-danger ms-1" style="font-size:.65rem"><?= $unread ?></span>
                    <?php endif; ?>
                </a></li>
            </ul>
            <div class="navbar-nav">
                <a class="nav-link d-inline-flex align-items-center" href="<?= BASE_URL ?>/athlete_infokanal.php" title="Infokanál" aria-label="Infokanál"><i class="fas fa-lightbulb" style="font-size:1.1rem"></i>
                    <?php if ($sidebarNav): ?><span class="ms-2">Infokanál</span><?php endif; ?>
                    <?php if ($unreadInfo > 0): ?>
                    <span class="badge rounded-pill bg-danger ms-1" style="font-size:.65rem"><?= $unreadInfo ?></span>
                    <?php endif; ?>
                </a>
                <?php if ($athlete): ?>
                <a class="nav-link text-secondary" href="<?= BASE_URL ?>/athlete_dashboard.php#athlete-dashboard-details" title="Otevřít profil"><i class="fas fa-user me-1"></i><?= h(trim((string)$athlete['first_name'] . ' ' . (string)$athlete['last_name'])) ?></a>
                <a class="nav-link" href="<?= BASE_URL ?>/athlete_dashboard.php"><i class="fas fa-house me-1"></i>Domů</a>
                <?php endif; ?>
                <a class="nav-link text-danger" href="<?= BASE_URL ?>/logout.php"><i class="fas fa-sign-out-alt me-1"></i>Odhlásit</a>
            </div>
        </div>
    </div>
</nav>
<?php endif; ?>

<div class="container-fluid px-3 px-md-4 py-3 py-md-4">
<?php if ($flash): ?>
<div class="alert alert-<?= h($flash['type']) ?> alert-dismissible fade show" role="alert">
    <?= h($flash['message']) ?>
    <button type="button" class="btn-close" data-bs-dismiss="alert"></button>
</div>
<?php endif; ?>
<?php if ($compactNav && $athlete): ?>
<div class="d-flex athlete-compact-topbar justify-content-between align-items-center gap-2 flex-wrap mb-3">
    <div class="fw-bold fs-5"><?= h($title !== '' ? $title : 'Přehled') ?></div>
    <div class="d-flex align-items-center gap-2 flex-wrap">
        <a href="<?= BASE_URL ?>/athlete_dashboard.php" class="btn athlete-topbar-action fw-bold">
            <i class="fas fa-house me-1"></i>Domů
        </a>
        <a href="<?= BASE_URL ?>/logout.php" class="btn athlete-topbar-action athlete-topbar-action--logout fw-bold">
            <i class="fas fa-sign-out-alt me-1"></i>Odhlásit
        </a>
    </div>
</div>
<?php endif; ?>
<?php
}

function renderAthleteFooter(): void {
    ?>
</div>
<footer class="footer mt-auto py-3 bg-dark text-center text-secondary">
    <small><?= h(APP_NAME) ?> &copy; <?= date('Y') ?></small>
</footer>
<script src="https://cdn.jsdelivr.net/npm/bootstrap@5.3.2/dist/js/bootstrap.bundle.min.js"></script>
<script src="<?= BASE_URL ?>/assets/js/mycoach-theme.js"></script>
<script src="<?= BASE_URL ?>/assets/js/app.js"></script>
<script src="<?= BASE_URL ?>/assets/js/pwa.js?v=3" data-push-csrf="<?= h(csrfToken()) ?>" defer></script>
<?php renderSupportWidget('athlete'); ?>
</body>
</html>
<?php
}
