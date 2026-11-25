<?php
// ============================================================
// Autentizace a sessions
// ============================================================

if (ob_get_level() === 0) {
    ob_start();
}

require_once __DIR__ . '/../config/config.php';
require_once __DIR__ . '/../config/database.php';
require_once __DIR__ . '/app_monitor.php';
require_once __DIR__ . '/remembered_devices.php';

if (php_sapi_name() !== 'cli' && !headers_sent()) {
    $hostHeader = trim((string)($_SERVER['HTTP_HOST'] ?? ''));
    $host = strtolower((string)preg_replace('/:\\d+$/', '', $hostHeader));
    if ($host === 'reservio.online') {
        $requestUri = (string)($_SERVER['REQUEST_URI'] ?? '/');
        header('Location: https://www.reservio.online' . $requestUri, true, 302);
        exit;
    }
}

if (!headers_sent()) {
    header('X-Content-Type-Options: nosniff');
    header('X-Frame-Options: SAMEORIGIN');
    header('Referrer-Policy: strict-origin-when-cross-origin');
    header('Permissions-Policy: geolocation=(), microphone=(), camera=()');
    if ((defined('SESSION_SECURE') && SESSION_SECURE) || (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off')) {
        header('Strict-Transport-Security: max-age=31536000; includeSubDomains');
    }
}

if (session_status() === PHP_SESSION_NONE) {
    $cookiePath = (defined('BASE_URL') && BASE_URL !== '') ? BASE_URL : '/';
    if (!headers_sent()) {
        session_name(SESSION_NAME);
        session_set_cookie_params([
            'lifetime' => 0,
            'path'     => $cookiePath,
            'secure'   => (defined('SESSION_SECURE') && SESSION_SECURE)
                || (!empty($_SERVER['HTTPS']) && strtolower((string)$_SERVER['HTTPS']) !== 'off')
                || (isset($_SERVER['HTTP_X_FORWARDED_PROTO']) && strtolower(trim((string)$_SERVER['HTTP_X_FORWARDED_PROTO'])) === 'https')
                || (isset($_SERVER['SERVER_PORT']) && (int)$_SERVER['SERVER_PORT'] === 443),
            'httponly' => true,
            'samesite' => 'Lax',
        ]);
    }
    @session_start();
    unset($cookiePath);
}

if (PHP_SAPI !== 'cli' && session_status() === PHP_SESSION_ACTIVE
    && empty($_SESSION['superadmin_id']) && empty($_SESSION['impersonating_admin_id'])
    && empty($_SESSION['pending_superadmin_id'])) {
    try {
        if (!empty($_SESSION['remember_selector'])) {
            rememberValidateSession(getDB());
        } elseif (empty($_SESSION['coach_id']) && empty($_SESSION['athlete_id'])
            && isset($_COOKIE[REMEMBER_COOKIE])) {
            rememberRestoreSession(getDB());
            if (!empty($_SESSION['remember_selector'])) rememberValidateSession(getDB());
        }
    } catch (Throwable $e) {
        error_log('Persistent authentication failed: ' . get_class($e));
        http_response_code(503);
        exit('Přihlášení se nyní nepodařilo ověřit. Zkuste to prosím později.');
    }
}

// Prubezna evidence posledni aktivity (diky 30dennimu prihlaseni se last_login aktualizuje jen zridka).
// Throttluje se pres session, aby se nezapisovalo do DB pri kazdem requestu.
if (PHP_SAPI !== 'cli' && session_status() === PHP_SESSION_ACTIVE
    && empty($_SESSION['superadmin_id']) && empty($_SESSION['impersonating_admin_id'])) {
    $activityThrottle = 300; // 5 minut
    $activityLastSync = (int)($_SESSION['last_activity_synced_at'] ?? 0);
    if (time() - $activityLastSync >= $activityThrottle
        && (!empty($_SESSION['coach_id']) || !empty($_SESSION['athlete_id']))) {
        $_SESSION['last_activity_synced_at'] = time();
        try {
            if (!empty($_SESSION['coach_id'])) {
                getDB()->prepare('UPDATE coaches SET last_activity_at = NOW() WHERE id = ?')
                    ->execute([(int)$_SESSION['coach_id']]);
            } else {
                getDB()->prepare('UPDATE athletes SET last_activity_at = NOW() WHERE id = ?')
                    ->execute([(int)$_SESSION['athlete_id']]);
            }
        } catch (Throwable $e) {
            error_log('Last activity tracking failed: ' . get_class($e));
        }
    }
    unset($activityThrottle, $activityLastSync);
}

if (!function_exists('trainerAppShouldReleaseSessionLock')) {
    function trainerAppShouldReleaseSessionLock(): bool {
        if (php_sapi_name() === 'cli' || session_status() !== PHP_SESSION_ACTIVE) {
            return false;
        }

        $script = str_replace('\\', '/', (string)($_SERVER['SCRIPT_NAME'] ?? ''));
        if ($script === '') {
            return false;
        }

        return (bool)preg_match('#/(api|admin/api)/[^/]+\.php$#', $script);
    }
}

if (trainerAppShouldReleaseSessionLock()) {
    session_write_close();
}

function isLoggedIn(): bool {
    return !empty($_SESSION['coach_id']);
}

function athleteIsLoggedIn(): bool {
    return !empty($_SESSION['athlete_id']);
}

function requireLogin(): void {
    if (!isLoggedIn()) {
        $script = str_replace('\\', '/', $_SERVER['SCRIPT_NAME'] ?? '');
        $adminPrefix = '';
        if ($script !== '' && preg_match('#^(.*)/admin/[^/]+\\.php$#', $script, $m)) {
            $adminPrefix = rtrim(($m[1] ?? ''), '/');
        }

        if ($adminPrefix !== '') {
            header('Location: ' . $adminPrefix . '/login_admin.php');
        } elseif (strpos($script, '/admin/') === 0) {
            header('Location: ' . BASE_URL . '/login_admin.php');
        } else {
            header('Location: ' . BASE_URL . '/login.php');
        }
        exit;
    }

    $pdo = getDB();
    $coachStmt = $pdo->prepare('SELECT is_active FROM coaches WHERE id = ? LIMIT 1');
    $coachStmt->execute([(int)$_SESSION['coach_id']]);
    $coachActive = $coachStmt->fetchColumn();
    if ($coachActive === false || (int)$coachActive !== 1) {
        unset($_SESSION['coach_id'], $_SESSION['coach_name'], $_SESSION['coach_force_password_change']);
        flash('danger', 'Váš účet již není aktivní. Kontaktujte podporu.');
        header('Location: ' . BASE_URL . '/login.php');
        exit;
    }

    if (!empty($_SESSION['coach_force_password_change'])) {
        $script = basename((string)($_SERVER['SCRIPT_NAME'] ?? ''));
        if ($script !== 'dashboard.php' && $script !== 'logout.php') {
            header('Location: ' . BASE_URL . '/dashboard.php');
            exit;
        }
    }
}

function requireAthleteLogin(bool $enforcePasswordChange = true): void {
    if (!athleteIsLoggedIn()) {
        header('Location: ' . BASE_URL . '/login.php');
        exit;
    }

    $pdo = getDB();
    $athleteStmt = $pdo->prepare(
        'SELECT 1
         FROM athletes a
         JOIN coaches c ON c.id = a.coach_id
         WHERE a.id = ?
         LIMIT 1'
    );
    $athleteStmt->execute([(int)$_SESSION['athlete_id']]);
    if (!$athleteStmt->fetchColumn()) {
        unset($_SESSION['athlete_id'], $_SESSION['athlete_name'], $_SESSION['athlete_coach_id'], $_SESSION['athlete_force_password_change']);
        flash('danger', 'Účet sportovce již není dostupný. Kontaktujte podporu.');
        header('Location: ' . BASE_URL . '/login.php');
        exit;
    }

    if ($enforcePasswordChange && !empty($_SESSION['athlete_force_password_change'])) {
        $script = basename((string)($_SERVER['SCRIPT_NAME'] ?? ''));
        if ($script !== 'athlete_change_password.php' && $script !== 'logout.php') {
            header('Location: ' . BASE_URL . '/athlete_change_password.php');
            exit;
        }
    }
}

function getCurrentCoachId(): ?int {
    return $_SESSION['coach_id'] ?? null;
}

function getCurrentAthleteId(): ?int {
    return $_SESSION['athlete_id'] ?? null;
}

function getCurrentCoach(): ?array {
    if (!isLoggedIn()) return null;
    $pdo  = getDB();
    $stmt = $pdo->prepare('SELECT id, username, name, email FROM coaches WHERE id = ?');
    $stmt->execute([$_SESSION['coach_id']]);
    return $stmt->fetch() ?: null;
}

function getCurrentAthlete(): ?array {
    if (!athleteIsLoggedIn()) {
        return null;
    }

    $pdo  = getDB();
    $stmt = $pdo->prepare(
        'SELECT a.id, a.coach_id, a.first_name, a.last_name, a.email, c.name AS coach_name
         FROM athletes a
         JOIN coaches c ON c.id = a.coach_id
         WHERE a.id = ?'
    );
    $stmt->execute([$_SESSION['athlete_id']]);

    return $stmt->fetch() ?: null;
}

// CSRF ochrana
function csrfToken(): string {
    if (empty($_SESSION['csrf_token'])) {
        $_SESSION['csrf_token'] = bin2hex(random_bytes(32));
    }
    return $_SESSION['csrf_token'];
}

function verifyCsrf(string $token): bool {
    return isset($_SESSION['csrf_token']) && hash_equals($_SESSION['csrf_token'], $token);
}

function csrfField(): string {
    return '<input type="hidden" name="csrf_token" value="' . htmlspecialchars(csrfToken(), ENT_QUOTES, 'UTF-8') . '">';
}

// Flash zprávy
function flash(string $type, string $message, bool $html = false): void {
    $_SESSION['flash'] = compact('type', 'message', 'html');
}

function getFlash(): ?array {
    if (!empty($_SESSION['flash'])) {
        $f = $_SESSION['flash'];
        unset($_SESSION['flash']);
        return $f;
    }
    return null;
}
