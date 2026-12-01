<?php
// admin/header.php – sdílená hlavička pro admin panel
function renderAdminHeader(string $title = ''): void {
	$admin   = getCurrentAdmin();
	$flash   = getFlash();
	$appName = APP_NAME . ' Admin';
	$fullTitle = $title ? "$title – $appName" : $appName;
	$supportNewCount = 0;
	$athleteChatUnreadTotal = 0;
	try {
		$pdo = getDB();
		$supportNewCount = (int)$pdo->query("SELECT COUNT(*) FROM support_tickets WHERE status = 'new'")->fetchColumn();
	} catch (Throwable $e) {
		$supportNewCount = 0;
	}
	try {
		$pdo = getDB();
		$chatTableCheck = $pdo->query("SHOW TABLES LIKE 'admin_athlete_chat_messages'");
		if ($chatTableCheck !== false && (bool)$chatTableCheck->fetchColumn()) {
			$athleteChatUnreadTotal = (int)$pdo->query("SELECT COUNT(*) FROM admin_athlete_chat_messages WHERE sender = 'athlete' AND admin_read_at IS NULL")->fetchColumn();
		}
	} catch (Throwable $e) {
		$athleteChatUnreadTotal = 0;
	}
	$coachChatUnreadTotal = 0;
	try {
		$pdo = getDB();
		$coachChatTableCheck = $pdo->query("SHOW TABLES LIKE 'admin_coach_chat_messages'");
		if ($coachChatTableCheck !== false && (bool)$coachChatTableCheck->fetchColumn()) {
			$coachChatUnreadTotal = (int)$pdo->query("SELECT COUNT(*) FROM admin_coach_chat_messages WHERE sender = 'coach' AND admin_read_at IS NULL")->fetchColumn();
		}
	} catch (Throwable $e) {
		$coachChatUnreadTotal = 0;
	}
	?>
<!DOCTYPE html>
<html lang="cs">
<head>
	<meta charset="UTF-8">
	<meta name="viewport" content="width=device-width, initial-scale=1">
	<title><?= h($fullTitle) ?></title>
	<link rel="preconnect" href="https://fonts.googleapis.com">
	<link rel="preconnect" href="https://fonts.gstatic.com" crossorigin>
	<link href="https://fonts.googleapis.com/css2?family=Inter:wght@400;500;600;700;800&display=swap" rel="stylesheet">
	<link rel="stylesheet" href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.2/dist/css/bootstrap.min.css">
	<link rel="stylesheet" href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.5.0/css/all.min.css">
	<link rel="stylesheet" href="<?= BASE_URL ?>/assets/css/style.css">
	<link rel="stylesheet" href="<?= BASE_URL ?>/assets/css/medals.css">
	<link rel="stylesheet" href="<?= BASE_URL ?>/assets/css/admin.css?v=<?= @filemtime(__DIR__ . '/../assets/css/admin.css') ?: '1' ?>">
</head>
<body class="admin-layout">
<script>try { if (localStorage.getItem('adminSidebarCollapsed') === '1') { document.body.classList.add('admin-sidebar-collapsed'); } } catch (e) { /* ignore */ }</script>

	<?php
	// ---- Datově řízené menu: skupiny s rozklikávacími podsekcemi ----
	$currentPage     = basename($_SERVER['PHP_SELF']);
	$currentPlatform = (string)($_GET['platform'] ?? '');
	$adminUrl        = BASE_URL . '/admin/';

	$adminMenu = [
		// ---- PŘEHLED ----
		[
			'type' => 'link', 'label' => 'Dashboard', 'icon' => 'fa-gauge-high',
			'href' => 'dashboard.php', 'match' => ['dashboard.php'],
		],
		// ---- UŽIVATELÉ ----
		[
			'type' => 'group', 'id' => 'users', 'label' => 'Uživatelé', 'icon' => 'fa-users',
			'items' => [
				['label' => 'Trenéři', 'icon' => 'fa-user-tie', 'href' => 'coaches.php', 'match' => ['coaches.php', 'coach_add.php', 'coach_edit.php', 'coach_delete.php', 'coach_deleted_trainings.php', 'coach_athletes.php', 'coach_export.php']],
				['label' => 'Sportovci', 'icon' => 'fa-person-running', 'href' => 'athletes.php', 'match' => ['athletes.php', 'athlete_add.php', 'athlete_edit.php', 'athlete_delete.php', 'athlete_detail.php']],
				['label' => 'Zálohy trenérů', 'icon' => 'fa-box-archive', 'href' => 'coach_backups.php', 'match' => ['coach_backups.php', 'coach_backup_download.php']],
				['label' => 'Migrace účtů trenérů', 'icon' => 'fa-database', 'href' => 'coach_account_migration.php', 'match' => ['coach_account_migration.php']],
				['label' => 'Import sportovců', 'icon' => 'fa-file-import', 'href' => 'athlete_import.php', 'match' => ['athlete_import.php']],
			],
		],
		// ---- TRÉNINKY ----
		[
			'type' => 'group', 'id' => 'trainings', 'label' => 'Tréninky', 'icon' => 'fa-dumbbell',
			'items' => [
				['label' => 'Přidat trénink', 'icon' => 'fa-calendar-plus', 'href' => 'training_add.php', 'match' => ['training_add.php']],
				['label' => 'Online tréninky', 'icon' => 'fa-laptop', 'href' => 'online_trainings.php', 'match' => ['online_trainings.php']],
				['label' => 'Vyúčtování online', 'icon' => 'fa-file-invoice-dollar', 'href' => 'online_training_billing.php', 'match' => ['online_training_billing.php']],
				['label' => 'Tréninkové plány', 'icon' => 'fa-clipboard-list', 'href' => 'training_plans.php', 'match' => ['training_plans.php']],
				['label' => 'Sportoviště', 'icon' => 'fa-map-location-dot', 'href' => 'venues.php', 'match' => ['venues.php']],
				['label' => 'Events', 'icon' => 'fa-flag-checkered', 'href' => 'events.php', 'match' => ['events.php']],
				['label' => 'Import tréninků CSV', 'icon' => 'fa-file-csv', 'href' => 'training_bulk.php', 'match' => ['training_bulk.php']],
			],
		],
		// ---- OBSAH A DATABÁZE ----
		[
			'type' => 'group', 'id' => 'library', 'label' => 'Obsah a databáze', 'icon' => 'fa-layer-group',
			'items' => [
				['label' => 'Cviky', 'icon' => 'fa-globe', 'href' => 'exercises.php', 'match' => ['exercises.php', 'exercise_export.php', 'exercise_import.php']],
				['label' => 'TrainerApp sady', 'icon' => 'fa-boxes-stacked', 'href' => 'global_workout_sets.php', 'match' => ['global_workout_sets.php']],
				['label' => 'Jídla', 'icon' => 'fa-utensils', 'href' => 'meals.php', 'match' => ['meals.php']],
				['label' => 'Medaile', 'icon' => 'fa-medal', 'href' => 'medals.php', 'match' => ['medals.php']],
				['label' => 'Galerie', 'icon' => 'fa-images', 'href' => 'gallery.php', 'match' => ['gallery.php']],
				['label' => 'Videa', 'icon' => 'fa-video', 'href' => 'videos.php', 'match' => ['videos.php']],
				['label' => 'Přístupy trenérů', 'icon' => 'fa-key', 'href' => 'exercise_database.php', 'match' => ['exercise_database.php']],
				['label' => 'Správa cviků', 'icon' => 'fa-list-check', 'href' => 'exercise_database_catalog.php', 'match' => ['exercise_database_catalog.php']],
			],
		],
		// ---- MYCOACH ----
		[
			'type' => 'group', 'id' => 'mycoach', 'label' => 'MyCoach', 'icon' => 'fa-brain',
			'items' => [
				['label' => 'Administrace', 'icon' => 'fa-gears', 'href' => 'mycoach.php', 'match' => ['mycoach.php']],
				['label' => 'Obsah', 'icon' => 'fa-folder-open', 'href' => 'mycoach_content.php', 'match' => ['mycoach_content.php']],
			],
		],
		// ---- DOTAZNÍKY ----
		[
			'type' => 'group', 'id' => 'forms', 'label' => 'Dotazníky', 'icon' => 'fa-clipboard-question',
			'items' => [
				['label' => 'Zdravotní dotazník', 'icon' => 'fa-heart-pulse', 'href' => 'health_questionnaire.php', 'match' => ['health_questionnaire.php']],
				['label' => 'Vstupní dotazník', 'icon' => 'fa-clipboard-list', 'href' => 'intake_questionnaire.php', 'match' => ['intake_questionnaire.php']],
				['label' => 'Ankety a dotazníky', 'icon' => 'fa-square-poll-vertical', 'href' => 'surveys.php', 'match' => ['surveys.php']],
			],
		],
		// ---- KOMUNIKACE ----
		[
			'type' => 'group', 'id' => 'comms', 'label' => 'Komunikace', 'icon' => 'fa-comments',
			'items' => [
				['label' => 'Zprávy trenérům', 'icon' => 'fa-user-tie', 'href' => 'zpravy.php', 'match' => ['zpravy.php', 'zprava_nova.php', 'zprava_detail.php', 'zprava_trener_chat.php'], 'badge' => $coachChatUnreadTotal],
				['label' => 'Zprávy sportovcům', 'icon' => 'fa-bullhorn', 'href' => 'zprava_sportovci.php', 'match' => ['zprava_sportovci.php', 'zprava_sportovci_detail.php', 'zprava_sportovec_chat.php'], 'badge' => $athleteChatUnreadTotal],
				['label' => 'Podpora', 'icon' => 'fa-life-ring', 'href' => 'podpora.php', 'match' => ['podpora.php'], 'badge' => $supportNewCount],
				['label' => 'Infokanál', 'icon' => 'fa-lightbulb', 'href' => 'infokanal.php', 'match' => ['infokanal.php']],
				['label' => 'Hláška po přihlášení', 'icon' => 'fa-bell', 'href' => 'login_message.php', 'match' => ['login_message.php']],
				['label' => 'E-mailové notifikace', 'icon' => 'fa-envelope', 'href' => 'email_notifications.php', 'match' => ['email_notifications.php']],
				['label' => 'Šablony push oznámení', 'icon' => 'fa-bell', 'href' => 'push_notification_templates.php', 'match' => ['push_notification_templates.php']],
			],
		],
		// ---- APLIKACE ----
		[
			'type' => 'group', 'id' => 'apps', 'label' => 'Aplikace', 'icon' => 'fa-mobile-screen',
			'items' => [
				['label' => 'Android', 'icon' => 'fa-android', 'brand' => true, 'href' => 'apps.php?platform=android', 'match' => [], 'active' => $currentPage === 'apps.php' && $currentPlatform !== 'ios'],
				['label' => 'Apple', 'icon' => 'fa-apple', 'brand' => true, 'href' => 'apps.php?platform=ios', 'match' => [], 'active' => $currentPage === 'apps.php' && $currentPlatform === 'ios'],
			],
		],
		// ---- NÁSTROJE ----
		[
			'type' => 'group', 'id' => 'tools', 'label' => 'Nástroje', 'icon' => 'fa-screwdriver-wrench',
			'items' => [
				['label' => 'Příprava tréninkových sad a tréninků', 'icon' => 'fa-database', 'href' => 'workout_set_name_migration.php', 'match' => ['workout_set_name_migration.php']],
				['label' => 'Druhy připomínek', 'icon' => 'fa-bell', 'href' => 'diary.php', 'match' => ['diary.php']],
				['label' => 'Kalkulačky', 'icon' => 'fa-calculator', 'href' => 'calculators.php', 'match' => ['calculators.php'], 'tag' => 'Ve vývoji'],
				['label' => 'Návod', 'icon' => 'fa-book-open', 'href' => 'manual.php', 'match' => ['manual.php']],
				['label' => 'Errorlog', 'icon' => 'fa-triangle-exclamation', 'href' => 'errorlog.php', 'match' => ['errorlog.php', 'errorlog_user.php']],
			],
		],
		// ---- NASTAVENÍ ----
		[
			'type' => 'link', 'label' => 'Nastavení', 'icon' => 'fa-sliders',
			'href' => 'settings.php', 'match' => ['settings.php'],
		],
	];

	// ---- Drobečková navigace: aktivní skupina + položka ----
	$breadcrumbTrail = [];
	foreach ($adminMenu as $menuEntry) {
		if ($menuEntry['type'] === 'link') {
			if (in_array($currentPage, $menuEntry['match'], true)) {
				$breadcrumbTrail = [$menuEntry['label']];
				break;
			}
		} else {
			foreach ($menuEntry['items'] as $menuItem) {
				$itemActive = $menuItem['active'] ?? in_array($currentPage, $menuItem['match'], true);
				if ($itemActive) {
					$breadcrumbTrail = [$menuEntry['label'], $menuItem['label']];
					break 2;
				}
			}
		}
	}
	if (!$breadcrumbTrail) {
		$breadcrumbTrail = [$title !== '' ? $title : 'Administrace'];
	}

	// ---- Iniciály administrátora pro avatar ----
	$adminDisplayName = '';
	$adminInitials    = 'SA';
	if ($admin) {
		$adminDisplayName = trim((string)($admin['name'] ?: $admin['username']));
		$initialsSource   = preg_split('/\s+/u', $adminDisplayName) ?: [];
		$initials         = '';
		foreach (array_slice($initialsSource, 0, 2) as $namePart) {
			$initials .= function_exists('mb_substr')
				? mb_strtoupper(mb_substr($namePart, 0, 1, 'UTF-8'), 'UTF-8')
				: strtoupper(substr($namePart, 0, 1));
		}
		if ($initials !== '') {
			$adminInitials = $initials;
		}
	}
	$notifTotal = $supportNewCount + $coachChatUnreadTotal + $athleteChatUnreadTotal;
	?>
<div class="admin-shell">
	<!-- Sidebar -->
	<aside class="admin-sidebar" id="adminSidebar">
		<a class="admin-sidebar-brand" href="<?= BASE_URL ?>/admin/dashboard.php">
			<span class="admin-brand-logo"><i class="fas fa-dumbbell"></i></span>
			<span class="admin-brand-text">
				<span class="admin-brand-name">TrainerApp</span>
				<span class="admin-brand-role">Superadministrace</span>
			</span>
		</a>
		<nav class="admin-nav">
				<?php foreach ($adminMenu as $menuEntry): ?>
					<?php if ($menuEntry['type'] === 'link'): ?>
						<?php $entryActive = in_array($currentPage, $menuEntry['match'], true); ?>
				<a href="<?= $adminUrl . $menuEntry['href'] ?>" class="admin-nav-link<?= $entryActive ? ' active' : '' ?>">
					<i class="fas <?= $menuEntry['icon'] ?>"></i><span class="admin-nav-label"><?= h($menuEntry['label']) ?></span>
				</a>
					<?php else: ?>
						<?php
						$groupActive = false;
						$groupBadge  = 0;
						foreach ($menuEntry['items'] as $menuItem) {
							$itemActive = $menuItem['active'] ?? in_array($currentPage, $menuItem['match'], true);
							if ($itemActive) { $groupActive = true; }
							$groupBadge += (int)($menuItem['badge'] ?? 0);
						}
						?>
				<div class="admin-nav-group<?= $groupActive ? ' is-open is-active' : '' ?>" data-group="<?= h($menuEntry['id']) ?>">
					<button type="button" class="admin-nav-toggle" aria-expanded="<?= $groupActive ? 'true' : 'false' ?>">
						<i class="fas <?= $menuEntry['icon'] ?>"></i><span class="admin-nav-label"><?= h($menuEntry['label']) ?></span>
						<?php if ($groupBadge > 0): ?><span class="admin-nav-badge"><?= $groupBadge ?></span><?php endif; ?>
						<i class="fas fa-chevron-down admin-nav-chevron"></i>
					</button>
					<div class="admin-nav-items">
						<div class="admin-nav-items-inner">
							<?php foreach ($menuEntry['items'] as $menuItem): ?>
								<?php $itemActive = $menuItem['active'] ?? in_array($currentPage, $menuItem['match'], true); ?>
							<a href="<?= $adminUrl . $menuItem['href'] ?>" class="admin-nav-sublink<?= $itemActive ? ' active' : '' ?>">
								<i class="<?= !empty($menuItem['brand']) ? 'fab' : 'fas' ?> <?= $menuItem['icon'] ?>"></i><span class="admin-nav-label"><?= h($menuItem['label']) ?></span>
								<?php if (!empty($menuItem['tag'])): ?><span class="admin-nav-tag"><?= h($menuItem['tag']) ?></span><?php endif; ?>
								<?php if (!empty($menuItem['badge'])): ?><span class="admin-nav-badge"><?= (int)$menuItem['badge'] ?></span><?php endif; ?>
							</a>
							<?php endforeach; ?>
						</div>
					</div>
				</div>
					<?php endif; ?>
				<?php endforeach; ?>
			</nav>
		<div class="admin-sidebar-foot">
			<button type="button" class="admin-collapse-btn" id="adminCollapseBtn" aria-label="Sbalit menu">
				<i class="fas fa-angles-left"></i><span class="admin-nav-label">Sbalit menu</span>
			</button>
		</div>
	</aside>
	<div class="admin-sidebar-backdrop" id="adminSidebarBackdrop"></div>

	<!-- Hlavní sloupec: topbar + obsah -->
	<div class="admin-main">
		<header class="admin-topbar">
			<button class="admin-sidebar-toggle" id="sidebarToggle" aria-label="Otevřít menu" aria-expanded="false">
				<i class="fas fa-bars"></i>
			</button>
			<a class="admin-topbar-brand" href="<?= BASE_URL ?>/admin/dashboard.php">
				<span class="admin-brand-logo"><i class="fas fa-dumbbell"></i></span>
				<span>TrainerApp</span>
			</a>
			<div class="admin-breadcrumb">
				<span class="crumb">Superadministrace</span>
				<?php foreach ($breadcrumbTrail as $crumbIndex => $crumbLabel): ?>
				<i class="fas fa-chevron-right crumb-sep"></i>
				<span class="crumb<?= $crumbIndex === count($breadcrumbTrail) - 1 ? ' crumb-current' : '' ?>"><?= h($crumbLabel) ?></span>
				<?php endforeach; ?>
			</div>
			<?php if ($admin): ?>
			<div class="admin-topbar-actions">
				<div class="dropdown">
					<button type="button" class="admin-icon-btn" data-bs-toggle="dropdown" aria-expanded="false" title="Notifikace">
						<i class="far fa-bell"></i>
						<?php if ($notifTotal > 0): ?>
						<span class="admin-count-badge"><?= $notifTotal > 99 ? '99+' : $notifTotal ?></span>
						<?php endif; ?>
					</button>
					<ul class="dropdown-menu dropdown-menu-end admin-dropdown">
						<li><h6 class="dropdown-header">Notifikace</h6></li>
						<?php if ($notifTotal > 0): ?>
							<?php if ($supportNewCount > 0): ?>
						<li><a class="dropdown-item admin-notif-item" href="<?= BASE_URL ?>/admin/podpora.php">
							<i class="fas fa-life-ring"></i>Nové požadavky podpory
							<span class="admin-notif-count"><?= $supportNewCount ?></span>
						</a></li>
							<?php endif; ?>
							<?php if ($coachChatUnreadTotal > 0): ?>
						<li><a class="dropdown-item admin-notif-item" href="<?= BASE_URL ?>/admin/zpravy.php">
							<i class="fas fa-user-tie"></i>Zprávy od trenérů
							<span class="admin-notif-count"><?= $coachChatUnreadTotal ?></span>
						</a></li>
							<?php endif; ?>
							<?php if ($athleteChatUnreadTotal > 0): ?>
						<li><a class="dropdown-item admin-notif-item" href="<?= BASE_URL ?>/admin/zprava_sportovci.php">
							<i class="fas fa-person-running"></i>Zprávy od sportovců
							<span class="admin-notif-count"><?= $athleteChatUnreadTotal ?></span>
						</a></li>
							<?php endif; ?>
						<?php else: ?>
						<li><div class="admin-notif-empty"><i class="far fa-bell-slash me-1"></i>Žádné nové notifikace</div></li>
						<?php endif; ?>
					</ul>
				</div>
				<div class="dropdown">
					<button type="button" class="admin-user-btn" data-bs-toggle="dropdown" aria-expanded="false">
						<span class="admin-avatar"><?= h($adminInitials) ?></span>
						<span class="admin-user-meta">
							<span class="admin-user-name"><?= h($adminDisplayName) ?></span>
							<span class="admin-user-role">Superadministrátor</span>
						</span>
						<i class="fas fa-chevron-down admin-user-caret"></i>
					</button>
					<ul class="dropdown-menu dropdown-menu-end admin-dropdown">
						<li><h6 class="dropdown-header"><?= h($adminDisplayName) ?><?php if (!empty($admin['email'])): ?><br><span class="text-lowercase fw-normal"><?= h($admin['email']) ?></span><?php endif; ?></h6></li>
						<li><a class="dropdown-item" href="<?= BASE_URL ?>/admin/settings.php"><i class="fas fa-sliders"></i>Nastavení</a></li>
						<li><hr class="dropdown-divider"></li>
						<li><a class="dropdown-item text-danger" href="<?= BASE_URL ?>/logout_admin.php"><i class="fas fa-arrow-right-from-bracket"></i>Odhlásit se</a></li>
					</ul>
				</div>
			</div>
			<?php endif; ?>
		</header>

		<!-- Hlavní obsah -->
		<main class="admin-content">
<?php if ($flash): ?>
<div class="alert alert-<?= h($flash['type']) ?> alert-dismissible fade show admin-flash" role="alert">
	<?= $flash['message'] ?>
	<button type="button" class="btn-close" data-bs-dismiss="alert"></button>
</div>
<?php endif; ?>
<?php if ($athleteChatUnreadTotal > 0 && basename($_SERVER['PHP_SELF']) !== 'zprava_sportovec_chat.php'): ?>
<div class="alert alert-info alert-dismissible fade show d-flex align-items-center justify-content-between flex-wrap gap-2" role="alert">
	<span><i class="fas fa-comment-dots me-2"></i><strong>Nová zpráva v chatu:</strong> máte <?= $athleteChatUnreadTotal ?> nepřečten<?= $athleteChatUnreadTotal === 1 ? 'ou zprávu' : ($athleteChatUnreadTotal < 5 ? 'é zprávy' : 'ých zpráv') ?> od sportovc<?= $athleteChatUnreadTotal === 1 ? 'e' : 'ů' ?>.</span>
	<a href="<?= BASE_URL ?>/admin/zprava_sportovci.php" class="btn btn-sm btn-primary">Otevřít chat</a>
	<button type="button" class="btn-close" data-bs-dismiss="alert"></button>
</div>
<?php endif; ?>
<?php if ($coachChatUnreadTotal > 0 && basename($_SERVER['PHP_SELF']) !== 'zprava_trener_chat.php'): ?>
<div class="alert alert-info alert-dismissible fade show d-flex align-items-center justify-content-between flex-wrap gap-2" role="alert">
	<span><i class="fas fa-comment-dots me-2"></i><strong>Nová zpráva v chatu:</strong> máte <?= $coachChatUnreadTotal ?> nepřečten<?= $coachChatUnreadTotal === 1 ? 'ou zprávu' : ($coachChatUnreadTotal < 5 ? 'é zprávy' : 'ých zpráv') ?> od trenér<?= $coachChatUnreadTotal === 1 ? 'a' : 'ů' ?>.</span>
	<a href="<?= BASE_URL ?>/admin/zpravy.php" class="btn btn-sm btn-primary">Otevřít chat</a>
	<button type="button" class="btn-close" data-bs-dismiss="alert"></button>
</div>
<?php endif; ?>

<?php $adminChatWidgetTotal = $athleteChatUnreadTotal + $coachChatUnreadTotal; ?>
<button type="button" class="admin-chat-fab" id="adminHubChatFab" title="Zprávy">
	<i class="fas fa-comment-dots"></i>
	<span class="admin-chat-fab-badge<?= $adminChatWidgetTotal > 0 ? '' : ' d-none' ?>" id="adminHubChatBadge"><?= $adminChatWidgetTotal ?></span>
</button>
<div class="admin-chat-panel d-none" id="adminHubChatPanel">
	<div class="admin-chat-panel-header">
		<button type="button" class="admin-chat-back-btn d-none" id="adminHubChatBackBtn" aria-label="Zpět"><i class="fas fa-arrow-left"></i></button>
		<span id="adminHubChatTitle">Zprávy</span>
		<button type="button" class="btn-close btn-close-white" id="adminHubChatCloseBtn" aria-label="Zavřít"></button>
	</div>
	<div class="admin-chat-panel-body" id="adminHubChatHub">
		<div class="text-muted text-center small py-3">Načítám…</div>
	</div>
	<div class="admin-chat-panel-body d-none" id="adminHubChatBody"></div>
	<form class="admin-chat-panel-footer d-none" id="adminHubChatForm" data-chat-composer>
		<input type="text" class="form-control" id="adminHubChatInput" name="body" data-chat-input maxlength="4000" placeholder="Napište zprávu…" autocomplete="off">
		<button type="submit" class="btn btn-primary" id="adminHubChatSendBtn" data-chat-send><i class="fas fa-paper-plane"></i></button>
		<span class="chat-send-error" data-chat-error role="status"></span>
	</form>
</div>

<script>
(function () {
	const fab = document.getElementById('adminHubChatFab');
	const panel = document.getElementById('adminHubChatPanel');
	const badge = document.getElementById('adminHubChatBadge');
	const hub = document.getElementById('adminHubChatHub');
	const body = document.getElementById('adminHubChatBody');
	const form = document.getElementById('adminHubChatForm');
	const input = document.getElementById('adminHubChatInput');
	const closeBtn = document.getElementById('adminHubChatCloseBtn');
	const backBtn = document.getElementById('adminHubChatBackBtn');
	const title = document.getElementById('adminHubChatTitle');

	if (!fab || !panel || !hub || !body || !form || !input || !closeBtn) { return; }

	const apiUrl = <?= json_encode(BASE_URL . '/admin/api/chat.php') ?>;
	const csrfToken = <?= json_encode(csrfToken()) ?>;
	let isOpen = false;
	let currentThread = null;
	let lastId = 0;
	let lastDeletionId = 0;
	let fastPollTimer = null;
	let slowPollTimer = null;

	const escapeHtml = (str) => String(str).replace(/[&<>"']/g, (c) => ({
		'&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;'
	}[c]));

	const updateBadge = (count) => {
		if (count > 0) {
			badge.textContent = count > 99 ? '99+' : String(count);
			badge.classList.remove('d-none');
		} else {
			badge.classList.add('d-none');
		}
	};

	const renderMessage = (m, existingRow = null) => {
		if (!existingRow) {
			existingRow = body.querySelector('[data-message-id="' + Number(m.id) + '"]');
		}
		const row = document.createElement('div');
		const isMine = m.sender === 'admin';
		row.className = 'admin-chat-bubble-row from-' + (isMine ? 'admin' : 'user');
		row.dataset.messageId = String(m.id);
		let html = '<div class="admin-chat-bubble">' + escapeHtml(m.body).replace(/\n/g, '<br>');
		if (m.attachment_url) {
			if (m.attachment_type && m.attachment_type.indexOf('image/') === 0) {
				html += '<div class="mt-1"><a href="' + escapeHtml(m.attachment_url) + '" target="_blank" rel="noopener">'
					+ '<img class="admin-chat-bubble-attachment" src="' + escapeHtml(m.attachment_url) + '" alt="' + escapeHtml(m.attachment_name || 'Obrázek') + '"></a></div>';
			} else if (m.attachment_type && m.attachment_type.indexOf('video/') === 0) {
				html += '<div class="mt-1"><div class="admin-chat-video-preview" data-chat-video-preview>'
					+ '<video class="admin-chat-bubble-attachment" preload="metadata" playsinline><source src="' + escapeHtml(m.attachment_url) + '" type="' + escapeHtml(m.attachment_type) + '"></video>'
					+ '<img class="admin-chat-video-poster" alt="" aria-hidden="true">'
					+ '<button type="button" class="admin-chat-video-play" aria-label="Přehrát video"><i class="fas fa-play" aria-hidden="true"></i></button>'
					+ '</div></div>';
			} else {
				html += '<div class="mt-1"><a href="' + escapeHtml(m.attachment_url) + '" target="_blank" rel="noopener"><i class="fas fa-paperclip"></i> ' + escapeHtml(m.attachment_name || 'Příloha') + '</a></div>';
			}
		}
		html += '<span class="admin-chat-bubble-time">' + escapeHtml(m.created_at)
			+ (isMine ? '<span class="admin-chat-read-status' + (m.read_at ? ' is-read' : '') + '" title="' + (m.read_at ? 'Přečteno' : 'Odesláno') + '">' + (m.read_at ? '✓✓' : '✓') + '</span>' : '')
			+ '</span></div>';
		html = html.slice(0, -6);
		html += '<button type="button" class="chat-message-more" data-chat-message-menu-toggle aria-label="Možnosti zprávy" title="Možnosti zprávy"><i class="fas fa-ellipsis-v" aria-hidden="true"></i></button>'
			+ '<div class="chat-message-menu" data-chat-message-menu hidden>'
			+ '<button type="button" data-chat-delete-scope="me">Odstranit pro mě</button>'
			+ (isMine && !m.deleted_for_everyone ? '<button type="button" data-chat-delete-scope="everyone">Odstranit pro všechny</button>' : '')
			+ '</div></div>';
		row.innerHTML = html;
		if (existingRow) existingRow.replaceWith(row);
		else body.appendChild(row);
		if (Number(m.id) > lastId) { lastId = Number(m.id); }
		lastDeletionId = Math.max(lastDeletionId, Number(m.deleted_event_id) || 0);
	};

	body.addEventListener('click', async (event) => {
		const target = event.target instanceof Element ? event.target : null;
		if (!target) return;
		const toggle = target.closest('[data-chat-message-menu-toggle]');
		if (toggle) {
			const menu = toggle.parentElement.querySelector('[data-chat-message-menu]');
			body.querySelectorAll('[data-chat-message-menu]').forEach((item) => {
				if (item !== menu) item.hidden = true;
			});
			menu.hidden = !menu.hidden;
			return;
		}

		const deleteButton = target.closest('[data-chat-delete-scope]');
		if (!deleteButton) {
			if (!target.closest('[data-chat-message-menu]')) {
				body.querySelectorAll('[data-chat-message-menu]').forEach((item) => { item.hidden = true; });
			}
			return;
		}
		const row = deleteButton.closest('.admin-chat-bubble-row');
		const scope = deleteButton.dataset.chatDeleteScope;
		if (!row || !currentThread) return;
		if (scope === 'everyone' && !window.confirm('Opravdu chcete odstranit tuto zprávu pro všechny účastníky?')) return;

		const formData = new FormData();
		formData.append('message_id', row.dataset.messageId);
		formData.append('scope', scope);
		formData.append('csrf_token', csrfToken);
		try {
			const response = await fetch(apiUrl + '?action=delete&type=' + currentThread.type + '&target_id=' + currentThread.id, {
				method: 'POST',
				body: formData,
				credentials: 'same-origin'
			});
			const data = await response.json();
			if (!response.ok || !data || !data.ok) {
				throw new Error(data && data.error ? data.error : 'Zprávu se nepodařilo odstranit.');
			}
			if (scope === 'me') {
				row.remove();
			} else if (data.message) {
				renderMessage(data.message, row);
			} else {
				row.remove();
			}
			if (data.warning) window.alert(data.warning);
		} catch (error) {
			window.alert(error && error.message ? error.message : 'Zprávu se nepodařilo odstranit.');
		}
	});

	const scrollToBottom = () => { body.scrollTop = body.scrollHeight; };

	const showHub = () => {
		currentThread = null;
		if (fastPollTimer) { clearInterval(fastPollTimer); fastPollTimer = null; }
		title.textContent = 'Zprávy';
		backBtn.classList.add('d-none');
		hub.classList.remove('d-none');
		body.classList.add('d-none');
		form.classList.add('d-none');
		loadHub();
	};

	const openThread = (type, id, name) => {
		currentThread = { type, id, label: name };
		lastId = 0;
		lastDeletionId = 0;
		title.innerHTML = '<i class="' + (type === 'coach' ? 'fas fa-user-tie' : 'fas fa-person-running') + ' me-2"></i>' + escapeHtml(name);
		backBtn.classList.remove('d-none');
		hub.classList.add('d-none');
		body.classList.remove('d-none');
		form.classList.remove('d-none');
		loadThread();
	};

	const loadHub = async () => {
		hub.innerHTML = '<div class="text-muted text-center small py-3">Načítám…</div>';
		try {
			const res = await fetch(apiUrl + '?action=list', { credentials: 'same-origin' });
			const data = await res.json();
			if (!data || !data.ok || data.items.length === 0) {
				hub.innerHTML = '<div class="text-muted text-center small py-3">Zatím nejsou dostupné žádné konverzace.</div>';
				updateBadge(0);
				return;
			}
			let total = 0;
			hub.innerHTML = data.items.map((it) => {
				total += it.unread_count || 0;
				const icon = it.type === 'coach' ? 'fas fa-user-tie' : 'fas fa-person-running';
				return '<div class="admin-chat-hub-item" data-type="' + it.type + '" data-id="' + it.id + '" data-name="' + escapeHtml(it.name) + '">'
					+ '<div><div class="name"><i class="' + icon + '"></i>' + escapeHtml(it.name) + '</div>'
					+ (it.last_body ? '<div class="preview">' + escapeHtml(it.last_body) + '</div>' : '<div class="preview text-muted">Zatím žádná zpráva</div>')
					+ '</div>'
					+ (it.unread_count > 0 ? '<span class="admin-chat-hub-badge">' + it.unread_count + '</span>' : '')
					+ '</div>';
			}).join('');
			updateBadge(total);
			hub.querySelectorAll('.admin-chat-hub-item').forEach((el) => {
				el.addEventListener('click', () => {
					openThread(el.getAttribute('data-type'), el.getAttribute('data-id'), el.getAttribute('data-name'));
				});
			});
		} catch (e) {
			hub.innerHTML = '<div class="text-danger text-center small py-3">Seznam se nepodařilo načíst.</div>';
		}
	};

	const pollNewMessages = async () => {
		if (!currentThread) { return; }
		try {
			const res = await fetch(apiUrl + '?action=poll&type=' + currentThread.type + '&target_id=' + currentThread.id + '&since_id=' + lastId + '&since_deletion_id=' + lastDeletionId, { credentials: 'same-origin' });
			const data = await res.json();
			if (data && data.ok && data.messages.length > 0) {
				data.messages.forEach(renderMessage);
				scrollToBottom();
			}
		} catch (e) { /* tichy fail */ }
	};

	const loadThread = async () => {
		if (!currentThread) { return; }
		body.innerHTML = '<div class="text-muted text-center small py-3">Načítám zprávy…</div>';
		try {
			const res = await fetch(apiUrl + '?action=thread&type=' + currentThread.type + '&target_id=' + currentThread.id, { credentials: 'same-origin' });
			const data = await res.json();
			body.innerHTML = '';
			if (data && data.ok) {
				if (data.messages.length === 0) {
					body.innerHTML = '<div class="text-muted text-center small py-3">Zatím žádné zprávy.</div>';
				} else {
					data.messages.forEach(renderMessage);
				}
				scrollToBottom();
			}
			if (fastPollTimer) { clearInterval(fastPollTimer); }
			fastPollTimer = setInterval(pollNewMessages, 5000);
			input.focus();
		} catch (e) {
			body.innerHTML = '<div class="text-danger text-center small py-3">Zprávy se nepodařilo načíst.</div>';
		}
	};

	const pollUnreadForBadgeOnly = () => {
		fetch(apiUrl + '?action=unread_count', { credentials: 'same-origin' })
			.then((r) => r.json())
			.then((data) => { if (data && data.ok) { updateBadge(data.unread_count); } })
			.catch(() => {});
	};

	const openPanel = () => {
		isOpen = true;
		panel.classList.remove('d-none');
		if (slowPollTimer) { clearInterval(slowPollTimer); slowPollTimer = null; }
		showHub();
	};

	const closePanel = () => {
		isOpen = false;
		panel.classList.add('d-none');
		if (fastPollTimer) { clearInterval(fastPollTimer); fastPollTimer = null; }
		slowPollTimer = setInterval(pollUnreadForBadgeOnly, 20000);
	};

	fab.addEventListener('click', () => { isOpen ? closePanel() : openPanel(); });
	closeBtn.addEventListener('click', closePanel);
	backBtn.addEventListener('click', showHub);

	form.addEventListener('submit', async function (e) {
		e.preventDefault();
		const text = input.value.trim();
		const fileInput = form.querySelector('input[type="file"]');
		const cameraInput = form.querySelector('input[name="camera_attachment"]');
		const hasAttachment = Boolean((fileInput && fileInput.files.length) || (cameraInput && cameraInput.files.length));
		const errorMessage = form.querySelector('[data-chat-error]');
		if (errorMessage) errorMessage.textContent = '';
		if ((text === '' && !hasAttachment) || !currentThread) { return; }

		const sendBtn = document.getElementById('adminHubChatSendBtn');
		sendBtn.disabled = true;
		try {
			const formData = new FormData(form);
			formData.append('action', 'send');
			formData.append('type', currentThread.type);
			formData.append('target_id', currentThread.id);
			formData.append('csrf_token', csrfToken);

			const res = await fetch(apiUrl, { method: 'POST', body: formData, credentials: 'same-origin' });
			const data = await res.json();
			if (data && data.ok) {
				input.value = '';
				form.reset();
				const attachmentPreview = form.querySelector('.chat-attachment-preview');
				if (attachmentPreview) attachmentPreview.hidden = true;
				await pollNewMessages();
			} else if (errorMessage) {
				errorMessage.textContent = data.error || 'Zprávu se nepodařilo odeslat.';
			}
		} catch (e) {
			if (errorMessage) errorMessage.textContent = 'Zprávu se nepodařilo odeslat. Zkontrolujte připojení a zkuste to znovu.';
			console.error('Odeslání zprávy selhalo:', e);
		} finally {
			sendBtn.disabled = false;
			sendBtn.removeAttribute('aria-busy');
			input.focus();
		}
	});

	slowPollTimer = setInterval(pollUnreadForBadgeOnly, 20000);
})();
</script>
<?php
}

function renderAdminFooter(): void {
	?>
		</main><!-- /admin-content -->
	</div><!-- /admin-main -->
</div><!-- /admin-shell -->

<script src="https://cdn.jsdelivr.net/npm/bootstrap@5.3.2/dist/js/bootstrap.bundle.min.js"></script>
<script src="<?= BASE_URL ?>/assets/js/app.js"></script>
<link rel="stylesheet" href="<?= BASE_URL ?>/assets/css/chat-composer.css?v=7">
<script src="<?= BASE_URL ?>/assets/js/chat-composer.js?v=6"></script>
<script>
// Admin menu – rozbalovací skupiny, sbalený (úzký) režim + mobilní off-canvas sidebar
document.addEventListener('DOMContentLoaded', function () {
	// --- Rozbalovací skupiny menu (stav se pamatuje v localStorage) ---
	var STORAGE_KEY = 'adminNavOpenGroups';
	var COLLAPSE_KEY = 'adminSidebarCollapsed';
	var openGroups = [];
	try { openGroups = JSON.parse(localStorage.getItem(STORAGE_KEY) || '[]'); } catch (e) { openGroups = []; }
	if (!Array.isArray(openGroups)) { openGroups = []; }

	function isCollapsed() {
		return document.body.classList.contains('admin-sidebar-collapsed') && window.innerWidth >= 768;
	}

	document.querySelectorAll('.admin-nav-group').forEach(function (group) {
		var id = group.getAttribute('data-group');
		if (openGroups.indexOf(id) !== -1) { group.classList.add('is-open'); }
		var toggle = group.querySelector('.admin-nav-toggle');
		if (!toggle) { return; }
		toggle.addEventListener('click', function () {
			// V úzkém režimu klik na skupinu nejdřív rozbalí sidebar
			if (isCollapsed()) {
				setCollapsed(false);
				if (!group.classList.contains('is-open')) {
					group.classList.add('is-open');
					toggle.setAttribute('aria-expanded', 'true');
					if (openGroups.indexOf(id) === -1) { openGroups.push(id); }
					try { localStorage.setItem(STORAGE_KEY, JSON.stringify(openGroups)); } catch (e) { /* ignore */ }
				}
				return;
			}
			var isOpen = group.classList.toggle('is-open');
			toggle.setAttribute('aria-expanded', isOpen ? 'true' : 'false');
			var idx = openGroups.indexOf(id);
			if (isOpen && idx === -1) { openGroups.push(id); }
			if (!isOpen && idx !== -1) { openGroups.splice(idx, 1); }
			try { localStorage.setItem(STORAGE_KEY, JSON.stringify(openGroups)); } catch (e) { /* ignore */ }
		});
	});

	// --- Sbalený (úzký) režim sidebaru – jen desktop, stav v localStorage ---
	var collapseBtn = document.getElementById('adminCollapseBtn');

	function applyTooltips(collapsed) {
		document.querySelectorAll('.admin-nav-link, .admin-nav-toggle, .admin-collapse-btn').forEach(function (el) {
			var label = el.querySelector('.admin-nav-label');
			if (!label) { return; }
			if (collapsed) {
				el.setAttribute('title', label.textContent.trim());
			} else {
				el.removeAttribute('title');
			}
		});
	}

	function setCollapsed(collapsed) {
		document.body.classList.toggle('admin-sidebar-collapsed', collapsed);
		try { localStorage.setItem(COLLAPSE_KEY, collapsed ? '1' : '0'); } catch (e) { /* ignore */ }
		applyTooltips(collapsed);
		if (collapseBtn) {
			collapseBtn.setAttribute('aria-label', collapsed ? 'Rozbalit menu' : 'Sbalit menu');
		}
	}

	if (collapseBtn) {
		collapseBtn.addEventListener('click', function () {
			setCollapsed(!document.body.classList.contains('admin-sidebar-collapsed'));
		});
	}

	// Tooltips při načtení stránky ve sbaleném stavu
	applyTooltips(document.body.classList.contains('admin-sidebar-collapsed'));

	// --- Mobilní sidebar: off-canvas + backdrop + zámek scrollu ---
	var sidebarToggle = document.getElementById('sidebarToggle');
	var sidebar = document.getElementById('adminSidebar');
	var backdrop = document.getElementById('adminSidebarBackdrop');

	function setSidebar(open) {
		if (!sidebar) { return; }
		sidebar.classList.toggle('sidebar-open', open);
		if (backdrop) { backdrop.classList.toggle('show', open); }
		document.body.classList.toggle('admin-nav-open', open);
		if (sidebarToggle) {
			sidebarToggle.innerHTML = open ? '<i class="fas fa-times"></i>' : '<i class="fas fa-bars"></i>';
			sidebarToggle.setAttribute('aria-expanded', open ? 'true' : 'false');
		}
	}

	if (sidebarToggle && sidebar) {
		sidebarToggle.addEventListener('click', function () {
			setSidebar(!sidebar.classList.contains('sidebar-open'));
		});
	}

	if (backdrop) {
		backdrop.addEventListener('click', function () { setSidebar(false); });
	}

	// Zavřít menu po kliknutí na odkaz (mobil)
	if (sidebar) {
		sidebar.querySelectorAll('.admin-nav-link, .admin-nav-sublink').forEach(function (link) {
			link.addEventListener('click', function () {
				if (window.innerWidth < 768) { setSidebar(false); }
			});
		});
	}

	// Reset při přechodu na desktop
	window.addEventListener('resize', function () {
		if (window.innerWidth >= 768 && sidebar && sidebar.classList.contains('sidebar-open')) {
			setSidebar(false);
		}
	});
});
</script>
</body>
</html>
<?php
}
