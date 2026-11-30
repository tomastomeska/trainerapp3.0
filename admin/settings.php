<?php
// admin/settings.php – obecná nastavení aplikace (verze apod.)
require_once __DIR__ . '/../includes/admin_auth.php';
require_once __DIR__ . '/header.php';
require_once __DIR__ . '/../includes/login_theme.php';

requireAdminLogin();

$pdo     = getDB();
$error   = null;
$success = null;

$logoSettingKey = 'login_logo_path';
$sublogoSettingKey = 'login_sublogo_path';
$mycoachLogoSettingKey = 'mycoach_logo_path';
$supportBankAccountKey = 'support_bank_account';
$healthQuestionnaireAccessKey = 'athlete_health_questionnaire_enabled';
$loginThemeSettingKey = 'login_theme_schedule';
$loginThemeOptions = loginThemeOptions();
unset($loginThemeOptions['default']);
$logoUploadDir = __DIR__ . '/../uploads/logo';
$logoBasePath = 'uploads/logo';

function normalizeBankAccountInput(?string $raw): string|false|null
{
    $value = strtoupper(str_replace(' ', '', trim((string)$raw)));
    if ($value === '') {
        return null;
    }

    if (preg_match('/^[A-Z]{2}[0-9A-Z]{13,32}$/', $value) === 1) {
        return $value;
    }

    if (
        preg_match('/^[0-9]{1,6}-[0-9]{2,10}\/[0-9]{4}$/', $value) === 1 ||
        preg_match('/^[0-9]{2,10}\/[0-9]{4}$/', $value) === 1
    ) {
        return $value;
    }

    return false;
}

$currentVersion = getAppSetting('app_version', APP_VERSION);
$currentLogoPath = trim(getAppSetting($logoSettingKey, ''));
$currentSublogoPath = trim(getAppSetting($sublogoSettingKey, ''));
$currentMyCoachLogoPath = trim(getAppSetting($mycoachLogoSettingKey, ''));
$currentSupportBankAccount = trim(getAppSetting($supportBankAccountKey, ''));
$currentHealthQuestionnaireAccessEnabled = trim(getAppSetting($healthQuestionnaireAccessKey, '1')) !== '0';
$storedLoginThemeSchedule = json_decode(getAppSetting($loginThemeSettingKey, ''), true);
$storedLoginThemeSchedule = is_array($storedLoginThemeSchedule) ? $storedLoginThemeSchedule : [];
$currentLoginThemeSchedule = [];
foreach ($loginThemeOptions as $themeValue => $_themeLabel) {
    $period = $storedLoginThemeSchedule[$themeValue] ?? [];
    $currentLoginThemeSchedule[$themeValue] = [
        'enabled' => is_array($period) && !empty($period['enabled']),
        'start' => is_array($period) ? formatLoginThemeAnnualDate((string)($period['start'] ?? '')) : '',
        'end' => is_array($period) ? formatLoginThemeAnnualDate((string)($period['end'] ?? '')) : '',
    ];
}

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (!verifyCsrf($_POST['csrf_token'] ?? '')) {
        $error = 'Neplatný bezpečnostní token.';
    } else {
        $action = trim((string)($_POST['action'] ?? 'save_version'));

        if ($action === 'upload_login_logo') {
            if (empty($_FILES['login_logo']['tmp_name']) || (int)($_FILES['login_logo']['error'] ?? UPLOAD_ERR_NO_FILE) !== UPLOAD_ERR_OK) {
                $error = 'Vyberte prosím soubor loga.';
            } else {
                $allowedExt = ['png', 'jpg', 'jpeg', 'webp', 'svg'];
                $originalName = (string)($_FILES['login_logo']['name'] ?? '');
                $tmpName = (string)($_FILES['login_logo']['tmp_name'] ?? '');
                $fileSize = (int)($_FILES['login_logo']['size'] ?? 0);
                $ext = strtolower(pathinfo($originalName, PATHINFO_EXTENSION));

                if (!in_array($ext, $allowedExt, true)) {
                    $error = 'Nepodporovaný formát loga. Povolené: png, jpg, jpeg, webp, svg.';
                } elseif ($fileSize <= 0 || $fileSize > 5 * 1024 * 1024) {
                    $error = 'Soubor loga musí mít velikost 1 B až 5 MB.';
                } else {
                    if (!is_dir($logoUploadDir) && !mkdir($logoUploadDir, 0775, true) && !is_dir($logoUploadDir)) {
                        $error = 'Nepodařilo se vytvořit složku pro logo.';
                    } else {
                        $newName = 'login_logo_' . date('Ymd_His') . '_' . bin2hex(random_bytes(4)) . '.' . $ext;
                        $targetPath = $logoUploadDir . '/' . $newName;

                        if (!move_uploaded_file($tmpName, $targetPath)) {
                            $error = 'Soubor loga se nepodařilo nahrát.';
                        } else {
                            if ($currentLogoPath !== '') {
                                $oldPath = __DIR__ . '/../' . ltrim($currentLogoPath, '/');
                                if (is_file($oldPath)) {
                                    @unlink($oldPath);
                                }
                            }

                            $newRelativePath = $logoBasePath . '/' . $newName;
                            $pdo->prepare(
                                'INSERT INTO app_settings (`key`, `value`) VALUES (?, ?)
                                 ON DUPLICATE KEY UPDATE `value` = VALUES(`value`)'
                            )->execute([$logoSettingKey, $newRelativePath]);

                            $currentLogoPath = $newRelativePath;
                            $success = 'Logo přihlášení bylo úspěšně nahráno.';
                        }
                    }
                }
            }
        } elseif ($action === 'upload_login_sublogo') {
            if (empty($_FILES['login_sublogo']['tmp_name']) || (int)($_FILES['login_sublogo']['error'] ?? UPLOAD_ERR_NO_FILE) !== UPLOAD_ERR_OK) {
                $error = 'Vyberte prosím soubor podloga.';
            } else {
                $allowedExt = ['png', 'jpg', 'jpeg', 'webp', 'svg'];
                $originalName = (string)($_FILES['login_sublogo']['name'] ?? '');
                $tmpName = (string)($_FILES['login_sublogo']['tmp_name'] ?? '');
                $fileSize = (int)($_FILES['login_sublogo']['size'] ?? 0);
                $ext = strtolower(pathinfo($originalName, PATHINFO_EXTENSION));

                if (!in_array($ext, $allowedExt, true)) {
                    $error = 'Nepodporovaný formát podloga. Povolené: png, jpg, jpeg, webp, svg.';
                } elseif ($fileSize <= 0 || $fileSize > 5 * 1024 * 1024) {
                    $error = 'Soubor podloga musí mít velikost 1 B až 5 MB.';
                } else {
                    if (!is_dir($logoUploadDir) && !mkdir($logoUploadDir, 0775, true) && !is_dir($logoUploadDir)) {
                        $error = 'Nepodařilo se vytvořit složku pro podlogo.';
                    } else {
                        $newName = 'login_sublogo_' . date('Ymd_His') . '_' . bin2hex(random_bytes(4)) . '.' . $ext;
                        $targetPath = $logoUploadDir . '/' . $newName;

                        if (!move_uploaded_file($tmpName, $targetPath)) {
                            $error = 'Soubor podloga se nepodařilo nahrát.';
                        } else {
                            if ($currentSublogoPath !== '') {
                                $oldPath = __DIR__ . '/../' . ltrim($currentSublogoPath, '/');
                                if (is_file($oldPath)) {
                                    @unlink($oldPath);
                                }
                            }

                            $newRelativePath = $logoBasePath . '/' . $newName;
                            $pdo->prepare(
                                'INSERT INTO app_settings (`key`, `value`) VALUES (?, ?)
                                 ON DUPLICATE KEY UPDATE `value` = VALUES(`value`)'
                            )->execute([$sublogoSettingKey, $newRelativePath]);

                            $currentSublogoPath = $newRelativePath;
                            $success = 'Podlogo přihlášení bylo úspěšně nahráno.';
                        }
                    }
                }
            }
        } elseif ($action === 'remove_login_logo') {
            if ($currentLogoPath !== '') {
                $oldPath = __DIR__ . '/../' . ltrim($currentLogoPath, '/');
                if (is_file($oldPath)) {
                    @unlink($oldPath);
                }
            }

            $pdo->prepare(
                'INSERT INTO app_settings (`key`, `value`) VALUES (?, ?)
                 ON DUPLICATE KEY UPDATE `value` = VALUES(`value`)'
            )->execute([$logoSettingKey, '']);

            $currentLogoPath = '';
            $success = 'Logo přihlášení bylo odebráno.';
        } elseif ($action === 'remove_login_sublogo') {
            if ($currentSublogoPath !== '') {
                $oldPath = __DIR__ . '/../' . ltrim($currentSublogoPath, '/');
                if (is_file($oldPath)) {
                    @unlink($oldPath);
                }
            }

            $pdo->prepare(
                'INSERT INTO app_settings (`key`, `value`) VALUES (?, ?)
                 ON DUPLICATE KEY UPDATE `value` = VALUES(`value`)'
            )->execute([$sublogoSettingKey, '']);

            $currentSublogoPath = '';
            $success = 'Podlogo přihlášení bylo odebráno.';
        } elseif ($action === 'upload_mycoach_logo') {
            if (empty($_FILES['mycoach_logo']['tmp_name']) || (int)($_FILES['mycoach_logo']['error'] ?? UPLOAD_ERR_NO_FILE) !== UPLOAD_ERR_OK) {
                $error = 'Vyberte prosím soubor MyCoach loga.';
            } else {
                $allowedExt = ['png', 'jpg', 'jpeg', 'webp', 'svg'];
                $originalName = (string)($_FILES['mycoach_logo']['name'] ?? '');
                $tmpName = (string)($_FILES['mycoach_logo']['tmp_name'] ?? '');
                $fileSize = (int)($_FILES['mycoach_logo']['size'] ?? 0);
                $ext = strtolower(pathinfo($originalName, PATHINFO_EXTENSION));

                if (!in_array($ext, $allowedExt, true)) {
                    $error = 'Nepodporovaný formát MyCoach loga. Povolené: png, jpg, jpeg, webp, svg.';
                } elseif ($fileSize <= 0 || $fileSize > 5 * 1024 * 1024) {
                    $error = 'Soubor MyCoach loga musí mít velikost 1 B až 5 MB.';
                } else {
                    if (!is_dir($logoUploadDir) && !mkdir($logoUploadDir, 0775, true) && !is_dir($logoUploadDir)) {
                        $error = 'Nepodařilo se vytvořit složku pro MyCoach logo.';
                    } else {
                        $newName = 'mycoach_logo_' . date('Ymd_His') . '_' . bin2hex(random_bytes(4)) . '.' . $ext;
                        $targetPath = $logoUploadDir . '/' . $newName;

                        if (!move_uploaded_file($tmpName, $targetPath)) {
                            $error = 'Soubor MyCoach loga se nepodařilo nahrát.';
                        } else {
                            if ($currentMyCoachLogoPath !== '') {
                                $oldPath = __DIR__ . '/../' . ltrim($currentMyCoachLogoPath, '/');
                                if (is_file($oldPath)) {
                                    @unlink($oldPath);
                                }
                            }

                            $newRelativePath = $logoBasePath . '/' . $newName;
                            $pdo->prepare(
                                'INSERT INTO app_settings (`key`, `value`) VALUES (?, ?)
                                 ON DUPLICATE KEY UPDATE `value` = VALUES(`value`)'
                            )->execute([$mycoachLogoSettingKey, $newRelativePath]);

                            $currentMyCoachLogoPath = $newRelativePath;
                            $success = 'MyCoach logo bylo úspěšně nahráno.';
                        }
                    }
                }
            }
        } elseif ($action === 'remove_mycoach_logo') {
            if ($currentMyCoachLogoPath !== '') {
                $oldPath = __DIR__ . '/../' . ltrim($currentMyCoachLogoPath, '/');
                if (is_file($oldPath)) {
                    @unlink($oldPath);
                }
            }

            $pdo->prepare(
                'INSERT INTO app_settings (`key`, `value`) VALUES (?, ?)
                 ON DUPLICATE KEY UPDATE `value` = VALUES(`value`)'
            )->execute([$mycoachLogoSettingKey, '']);

            $currentMyCoachLogoPath = '';
            $success = 'MyCoach logo bylo odebráno.';
        } elseif ($action === 'save_support_bank_account') {
            $bankAccount = normalizeBankAccountInput($_POST['support_bank_account'] ?? '');

            if ($bankAccount === false) {
                $error = 'Zadejte platné číslo účtu (např. 123456789/0800 nebo IBAN).';
            } else {
                $pdo->prepare(
                    'INSERT INTO app_settings (`key`, `value`) VALUES (?, ?)
                     ON DUPLICATE KEY UPDATE `value` = VALUES(`value`)'
                )->execute([$supportBankAccountKey, $bankAccount ?? '']);
                $currentSupportBankAccount = $bankAccount ?? '';
                $success = $bankAccount !== null
                    ? 'Číslo účtu pro dobrovolné příspěvky bylo uloženo.'
                    : 'Číslo účtu pro dobrovolné příspěvky bylo vymazáno.';
            }
        } elseif ($action === 'save_login_theme_schedule') {
            $postedThemes = is_array($_POST['themes'] ?? null) ? $_POST['themes'] : [];
            $newLoginThemeSchedule = [];
            $enabledPeriods = [];

            foreach ($loginThemeOptions as $themeValue => $themeLabel) {
                $postedPeriod = is_array($postedThemes[$themeValue] ?? null) ? $postedThemes[$themeValue] : [];
                $enabled = (string)($postedPeriod['enabled'] ?? '') === '1';
                $startInput = trim((string)($postedPeriod['start'] ?? ''));
                $endInput = trim((string)($postedPeriod['end'] ?? ''));
                $start = normalizeLoginThemeAnnualDate($startInput);
                $end = normalizeLoginThemeAnnualDate($endInput);

                $currentLoginThemeSchedule[$themeValue] = [
                    'enabled' => $enabled,
                    'start' => $startInput,
                    'end' => $endInput,
                ];
                $newLoginThemeSchedule[$themeValue] = [
                    'enabled' => $enabled,
                    'start' => $start ?? '',
                    'end' => $end ?? '',
                ];

                if ($enabled && ($start === null || $end === null)) {
                    $error = 'U motivu „' . $themeLabel . '“ zadejte platné datum začátku i konce ve formátu DD.MM.';
                    break;
                }

                if ($enabled) {
                    $enabledPeriods[$themeValue] = ['start' => $start, 'end' => $end];
                }
            }

            if ($error === null) {
                $enabledThemeValues = array_keys($enabledPeriods);
                for ($i = 0; $i < count($enabledThemeValues); $i++) {
                    for ($j = $i + 1; $j < count($enabledThemeValues); $j++) {
                        $themeA = $enabledThemeValues[$i];
                        $themeB = $enabledThemeValues[$j];
                        if (loginThemeAnnualPeriodsOverlap(
                            $enabledPeriods[$themeA]['start'],
                            $enabledPeriods[$themeA]['end'],
                            $enabledPeriods[$themeB]['start'],
                            $enabledPeriods[$themeB]['end']
                        )) {
                            $error = 'Období motivů „' . $loginThemeOptions[$themeA] . '“ a „' . $loginThemeOptions[$themeB] . '“ se překrývají.';
                            break 2;
                        }
                    }
                }
            }

            if ($error === null) {
                $pdo->prepare(
                    'INSERT INTO app_settings (`key`, `value`) VALUES (?, ?)
                     ON DUPLICATE KEY UPDATE `value` = VALUES(`value`)'
                )->execute([
                    $loginThemeSettingKey,
                    json_encode($newLoginThemeSchedule, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR),
                ]);
                $success = 'Plán sezonních motivů byl uložen.';
            }
        } elseif ($action === 'save_health_questionnaire_access') {
            $enabledValue = (string)($_POST['health_questionnaire_enabled'] ?? '0');
            $isEnabled = $enabledValue === '1';

            $pdo->prepare(
                'INSERT INTO app_settings (`key`, `value`) VALUES (?, ?)
                 ON DUPLICATE KEY UPDATE `value` = VALUES(`value`)'
            )->execute([$healthQuestionnaireAccessKey, $isEnabled ? '1' : '0']);

            $currentHealthQuestionnaireAccessEnabled = $isEnabled;
            $success = $isEnabled
                ? 'Přístup sportovců ke zdravotnímu dotazníku byl povolen.'
                : 'Přístup sportovců ke zdravotnímu dotazníku byl dočasně deaktivován.';
        } else {
            $version = trim($_POST['app_version'] ?? '');
            if ($version === '') {
                $error = 'Číslo verze nesmí být prázdné.';
            } elseif (!preg_match('/^[\w.\-]+$/', $version)) {
                $error = 'Číslo verze obsahuje nepovolené znaky. Povoleno: písmena, číslice, tečka, pomlčka.';
            } else {
                $pdo->prepare(
                    'INSERT INTO app_settings (`key`, `value`) VALUES (?, ?)
                     ON DUPLICATE KEY UPDATE `value` = VALUES(`value`)'
                )->execute(['app_version', $version]);
                $currentVersion = $version;
                $success = 'Verze aplikace byla nastavena na "' . $version . '".';
            }
        }
    }
}

$logoPreviewUrl = null;
if ($currentLogoPath !== '') {
    $logoAbsolutePath = __DIR__ . '/../' . ltrim($currentLogoPath, '/');
    if (is_file($logoAbsolutePath)) {
        $logoPreviewUrl = BASE_URL . '/' . ltrim($currentLogoPath, '/');
    }
}

$sublogoPreviewUrl = null;
if ($currentSublogoPath !== '') {
    $sublogoAbsolutePath = __DIR__ . '/../' . ltrim($currentSublogoPath, '/');
    if (is_file($sublogoAbsolutePath)) {
        $sublogoPreviewUrl = BASE_URL . '/' . ltrim($currentSublogoPath, '/');
    }
}

$mycoachLogoPreviewUrl = null;
if ($currentMyCoachLogoPath !== '') {
    $mycoachLogoAbsolutePath = __DIR__ . '/../' . ltrim($currentMyCoachLogoPath, '/');
    if (is_file($mycoachLogoAbsolutePath)) {
        $mycoachLogoPreviewUrl = BASE_URL . '/' . ltrim($currentMyCoachLogoPath, '/');
    }
}

renderAdminHeader('Nastavení aplikace');
?>

<div class="d-flex justify-content-between align-items-center mb-4">
    <h4 class="fw-bold mb-0">
        <i class="fas fa-sliders me-2" style="color:#a78bfa"></i>Nastavení aplikace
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

<div class="card border-0 shadow-sm" style="max-width:480px">
    <div class="card-header fw-bold" style="background:#1e1e2e;color:#fff">
        <i class="fas fa-tag me-2"></i>Číslo verze aplikace
    </div>
    <div class="card-body">
        <form method="post">
            <?= csrfField() ?>
            <input type="hidden" name="action" value="save_version">
            <div class="mb-3">
                <label for="versionInput" class="form-label fw-semibold">Aktuální verze</label>
                <input type="text" name="app_version" id="versionInput"
                       class="form-control form-control-lg fw-bold"
                       value="<?= h($currentVersion) ?>"
                       placeholder="např. 1.2.0"
                       required>
                <div class="form-text">
                    Zobrazuje se pod přihlašovacím formulářem. Povolený formát: <code>1.0.0</code>, <code>2.1.3-beta</code> apod.
                </div>
            </div>
            <button type="submit" class="btn fw-bold"
                    style="background:#7c3aed;color:#fff;border:none">
                <i class="fas fa-save me-1"></i>Uložit verzi
            </button>
        </form>
    </div>
</div>

<div class="card border-0 shadow-sm mt-4" style="max-width:760px">
    <div class="card-header fw-bold" style="background:#1e1e2e;color:#fff">
        <i class="fas fa-heart me-2"></i>Dobrovolný příspěvek na provoz aplikace
    </div>
    <div class="card-body">
        <p class="text-muted mb-3">Toto číslo účtu se zobrazí sportovcům i trenérům v modulu podpory. Příspěvek je čistě dobrovolný, aplikace zůstává bezplatná.</p>
        <form method="post" class="row g-3 align-items-end">
            <?= csrfField() ?>
            <input type="hidden" name="action" value="save_support_bank_account">
            <div class="col-md-9">
                <label for="supportBankAccountInput" class="form-label fw-semibold">Číslo účtu pro příspěvky</label>
                <input type="text" name="support_bank_account" id="supportBankAccountInput" class="form-control form-control-lg" value="<?= h($currentSupportBankAccount) ?>" placeholder="Např. 123456789/0800 nebo CZ...">
                <div class="form-text">Použije se v QR platbě jako cílový účet pro podporu vývoje, provozu webhostingu a placených nástrojů.</div>
            </div>
            <div class="col-md-3">
                <button type="submit" class="btn fw-bold w-100" style="background:#7c3aed;color:#fff;border:none">
                    <i class="fas fa-save me-1"></i>Uložit účet
                </button>
            </div>
        </form>
    </div>
</div>

<div id="health-questionnaire-access" class="card border-0 shadow-sm mt-4" style="max-width:760px">
    <div class="card-header fw-bold" style="background:#1e1e2e;color:#fff">
        <i class="fas fa-heart-pulse me-2"></i>Zdravotní dotazník sportovce
    </div>
    <div class="card-body">
        <p class="text-muted mb-3">Globální přepínač pro celý systém. Po vypnutí nebude mít žádný sportovec přístup na stránku zdravotního dotazníku.</p>
        <form method="post">
            <?= csrfField() ?>
            <input type="hidden" name="action" value="save_health_questionnaire_access">
            <input type="hidden" name="health_questionnaire_enabled" value="0">

            <div class="form-check form-switch mb-3">
                <input class="form-check-input" type="checkbox" role="switch" id="healthQuestionnaireAccessSwitch" name="health_questionnaire_enabled" value="1" <?= $currentHealthQuestionnaireAccessEnabled ? 'checked' : '' ?>>
                <label class="form-check-label fw-semibold" for="healthQuestionnaireAccessSwitch">
                    Povolit sportovcům přístup ke zdravotnímu dotazníku
                </label>
            </div>

            <div class="small text-muted mb-3">
                Aktuální stav:
                <?php if ($currentHealthQuestionnaireAccessEnabled): ?>
                    <span class="badge bg-success">Povoleno</span>
                <?php else: ?>
                    <span class="badge bg-secondary">Dočasně vypnuto</span>
                <?php endif; ?>
            </div>

            <button type="submit" class="btn fw-bold" style="background:#7c3aed;color:#fff;border:none">
                <i class="fas fa-save me-1"></i>Uložit nastavení
            </button>
        </form>
    </div>
</div>

<div id="calculator-access" class="card border-0 shadow-sm mt-4" style="max-width:760px">
    <div class="card-header fw-bold" style="background:#1e1e2e;color:#fff">
        <i class="fas fa-calculator me-2"></i>Kalkulačky
    </div>
    <div class="card-body">
        <p class="text-muted mb-3">Nastavení aplikace Kalkulačky (včetně přístupu pro všechny uživatele) bylo přesunuto do samostatné administrace.</p>
        <a href="<?= BASE_URL ?>/admin/calculators.php" class="btn fw-bold" style="background:#7c3aed;color:#fff;border:none">
            <i class="fas fa-arrow-right me-1"></i>Otevřít administraci Kalkulaček
        </a>
    </div>
</div>

<div class="card border-0 shadow-sm mt-4" style="max-width:760px">
    <div class="card-header fw-bold" style="background:#1e1e2e;color:#fff">
        <i class="fas fa-brain me-2"></i>MyCoach administrace
    </div>
    <div class="card-body">
        <p class="text-muted mb-3">Správa MyCoach režimu a výběru konkrétních uživatelů byla přesunuta do samostatné administrace.</p>
        <a href="<?= BASE_URL ?>/admin/mycoach.php" class="btn fw-bold" style="background:#7c3aed;color:#fff;border:none">
            <i class="fas fa-arrow-right me-1"></i>Otevřít MyCoach administraci
        </a>
    </div>
</div>

<div class="card border-0 shadow-sm mt-4" style="max-width:760px">
    <div class="card-header fw-bold" style="background:#1e1e2e;color:#fff">
        <i class="fas fa-palette me-2"></i>Sezonní obrázek přihlášení
    </div>
    <div class="card-body">
        <p class="text-muted mb-3">Nastavte každoročně opakované období pro jednotlivé motivy. Během aktivního období se změní pouze horní obrázek přihlášení. Zadané dny jsou včetně začátku i konce; období může přecházet přes konec roku. Pokud není aktivní žádný motiv, zobrazí se výchozí obrázek.</p>
        <form method="post">
            <?= csrfField() ?>
            <input type="hidden" name="action" value="save_login_theme_schedule">
            <div class="table-responsive">
                <table class="table align-middle">
                    <thead>
                        <tr>
                            <th>Motiv</th>
                            <th>Zapnout od</th>
                            <th>Vypnout po</th>
                            <th class="text-center">Aktivní</th>
                        </tr>
                    </thead>
                    <tbody>
                    <?php foreach ($loginThemeOptions as $themeValue => $themeLabel): ?>
                        <?php $period = $currentLoginThemeSchedule[$themeValue]; ?>
                        <tr>
                            <th scope="row"><?= h($themeLabel) ?></th>
                            <td>
                                <input type="text" inputmode="numeric" maxlength="6" pattern="\d{1,2}\.\d{1,2}\.?" placeholder="24.12." aria-label="<?= h($themeLabel) ?> – zapnout od" name="themes[<?= h($themeValue) ?>][start]" value="<?= h($period['start']) ?>" class="form-control">
                            </td>
                            <td>
                                <input type="text" inputmode="numeric" maxlength="6" pattern="\d{1,2}\.\d{1,2}\.?" placeholder="02.01." aria-label="<?= h($themeLabel) ?> – vypnout po" name="themes[<?= h($themeValue) ?>][end]" value="<?= h($period['end']) ?>" class="form-control">
                            </td>
                            <td class="text-center">
                                <input type="checkbox" class="form-check-input" name="themes[<?= h($themeValue) ?>][enabled]" value="1" aria-label="Aktivovat motiv <?= h($themeLabel) ?>" <?= $period['enabled'] ? 'checked' : '' ?>>
                            </td>
                        </tr>
                    <?php endforeach; ?>
                    </tbody>
                </table>
            </div>
            <div class="form-text mb-3">Příklad: Vánoce od 24.12. do 02.01. Motiv se automaticky zapne i přes přelom roku. Překrývající se aktivní období nelze uložit.</div>
            <button type="submit" class="btn fw-bold" style="background:#7c3aed;color:#fff;border:none">
                <i class="fas fa-save me-1"></i>Uložit plán motivů
            </button>
        </form>
    </div>
</div>

<div class="card border-0 shadow-sm mt-4" style="max-width:760px">
    <div class="card-header fw-bold" style="background:#1e1e2e;color:#fff">
        <i class="fas fa-image me-2"></i>Logo přihlášení
    </div>
    <div class="card-body">
        <?php if ($logoPreviewUrl): ?>
        <div class="mb-3">
            <div class="small text-muted mb-2">Aktuální logo</div>
            <img src="<?= h($logoPreviewUrl) ?>" alt="Login logo" style="max-width:320px;width:100%;height:auto;border:1px solid #ddd;border-radius:10px;padding:8px;background:#fff;">
        </div>
        <?php else: ?>
        <div class="alert alert-light border mb-3">Momentálně není nastavené žádné vlastní logo. Použije se text názvu aplikace.</div>
        <?php endif; ?>

        <?php if ($sublogoPreviewUrl): ?>
        <div class="mb-3">
            <div class="small text-muted mb-2">Aktuální podlogo</div>
            <img src="<?= h($sublogoPreviewUrl) ?>" alt="Login podlogo" style="max-width:320px;width:100%;height:auto;border:1px solid #ddd;border-radius:10px;padding:8px;background:#fff;">
        </div>
        <?php else: ?>
        <div class="alert alert-light border mb-3">Momentálně není nastavené žádné podlogo mezi logem a formulářem.</div>
        <?php endif; ?>

        <form method="post" enctype="multipart/form-data" class="mb-3">
            <?= csrfField() ?>
            <input type="hidden" name="action" value="upload_login_logo">
            <div class="row g-3 align-items-end">
                <div class="col-md-9">
                    <label for="loginLogoInput" class="form-label fw-semibold">Nahrát nové logo</label>
                    <input type="file" name="login_logo" id="loginLogoInput" class="form-control" accept=".png,.jpg,.jpeg,.webp,.svg,image/png,image/jpeg,image/webp,image/svg+xml" required>
                    <div class="form-text">Povolené formáty: png, jpg, jpeg, webp, svg. Maximálně 5 MB.</div>
                </div>
                <div class="col-md-3">
                    <button type="submit" class="btn fw-bold w-100" style="background:#7c3aed;color:#fff;border:none">
                        <i class="fas fa-upload me-1"></i>Nahrát logo
                    </button>
                </div>
            </div>
        </form>

        <form method="post" enctype="multipart/form-data" class="mb-3">
            <?= csrfField() ?>
            <input type="hidden" name="action" value="upload_login_sublogo">
            <div class="row g-3 align-items-end">
                <div class="col-md-9">
                    <label for="loginSublogoInput" class="form-label fw-semibold">Nahrát podlogo (mezi logo a formulář)</label>
                    <input type="file" name="login_sublogo" id="loginSublogoInput" class="form-control" accept=".png,.jpg,.jpeg,.webp,.svg,image/png,image/jpeg,image/webp,image/svg+xml" required>
                    <div class="form-text">Povolené formáty: png, jpg, jpeg, webp, svg. Maximálně 5 MB.</div>
                </div>
                <div class="col-md-3">
                    <button type="submit" class="btn fw-bold w-100" style="background:#7c3aed;color:#fff;border:none">
                        <i class="fas fa-upload me-1"></i>Nahrát podlogo
                    </button>
                </div>
            </div>
        </form>

        <?php if ($logoPreviewUrl): ?>
        <form method="post" onsubmit="return confirm('Odebrat aktuální logo přihlášení?');">
            <?= csrfField() ?>
            <input type="hidden" name="action" value="remove_login_logo">
            <button type="submit" class="btn btn-outline-danger fw-semibold">
                <i class="fas fa-trash me-1"></i>Odebrat logo
            </button>
        </form>
        <?php endif; ?>

        <?php if ($sublogoPreviewUrl): ?>
        <form method="post" class="mt-2" onsubmit="return confirm('Odebrat aktuální podlogo přihlášení?');">
            <?= csrfField() ?>
            <input type="hidden" name="action" value="remove_login_sublogo">
            <button type="submit" class="btn btn-outline-danger fw-semibold">
                <i class="fas fa-trash me-1"></i>Odebrat podlogo
            </button>
        </form>
        <?php endif; ?>
    </div>
</div>

<div class="card border-0 shadow-sm mt-4" style="max-width:760px">
    <div class="card-header fw-bold" style="background:#1e1e2e;color:#fff">
        <i class="fas fa-bullseye me-2"></i>MyCoach logo aplikace
    </div>
    <div class="card-body">
        <p class="text-muted mb-3">Logo se zobrazí nad hlavičkou na všech stránkách a podstránkách MyCoach modulu (trenér i sportovec).</p>

        <?php if ($mycoachLogoPreviewUrl): ?>
        <div class="mb-3">
            <div class="small text-muted mb-2">Aktuální MyCoach logo</div>
            <img src="<?= h($mycoachLogoPreviewUrl) ?>" alt="MyCoach logo" style="max-width:420px;width:100%;height:auto;border:1px solid #ddd;border-radius:10px;padding:8px;background:#fff;">
        </div>
        <?php else: ?>
        <div class="alert alert-light border mb-3">Momentálně není nastavené vlastní MyCoach logo.</div>
        <?php endif; ?>

        <form method="post" enctype="multipart/form-data" class="mb-3">
            <?= csrfField() ?>
            <input type="hidden" name="action" value="upload_mycoach_logo">
            <div class="row g-3 align-items-end">
                <div class="col-md-9">
                    <label for="mycoachLogoInput" class="form-label fw-semibold">Nahrát nové MyCoach logo</label>
                    <input type="file" name="mycoach_logo" id="mycoachLogoInput" class="form-control" accept=".png,.jpg,.jpeg,.webp,.svg,image/png,image/jpeg,image/webp,image/svg+xml" required>
                    <div class="form-text">Povolené formáty: png, jpg, jpeg, webp, svg. Maximálně 5 MB.</div>
                </div>
                <div class="col-md-3">
                    <button type="submit" class="btn fw-bold w-100" style="background:#7c3aed;color:#fff;border:none">
                        <i class="fas fa-upload me-1"></i>Nahrát logo
                    </button>
                </div>
            </div>
        </form>

        <?php if ($mycoachLogoPreviewUrl): ?>
        <form method="post" onsubmit="return confirm('Odebrat aktuální MyCoach logo?');">
            <?= csrfField() ?>
            <input type="hidden" name="action" value="remove_mycoach_logo">
            <button type="submit" class="btn btn-outline-danger fw-semibold">
                <i class="fas fa-trash me-1"></i>Odebrat logo
            </button>
        </form>
        <?php endif; ?>
    </div>
</div>

<?php
echo '</div></div></div>';
echo '<script src="https://cdn.jsdelivr.net/npm/bootstrap@5.3.2/dist/js/bootstrap.bundle.min.js"></script>';
echo '</body></html>';
?>
