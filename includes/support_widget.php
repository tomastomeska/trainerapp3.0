<?php

function renderSupportWidget(string $userType = 'coach'): void {
    $userType = $userType === 'athlete' ? 'athlete' : 'coach';
    $csrf = csrfToken();
    $apiUrl = BASE_URL . '/api/support_ticket_create.php';
    $supportBankAccount = trim(getAppSetting('support_bank_account', ''));
    $supportBankAccountForQr = accountForSpd($supportBankAccount);

    $supportContributorName = '';
    if ($userType === 'athlete' && function_exists('getCurrentAthlete')) {
        $athlete = getCurrentAthlete();
        if (is_array($athlete)) {
            $supportContributorName = trim((string)($athlete['first_name'] ?? '') . ' ' . (string)($athlete['last_name'] ?? ''));
            if ($supportContributorName === '') {
                $supportContributorName = trim((string)($athlete['email'] ?? ''));
            }
        }
    }
    if ($supportContributorName === '' && function_exists('getCurrentCoach')) {
        $coach = getCurrentCoach();
        if (is_array($coach)) {
            $supportContributorName = trim((string)($coach['name'] ?? ''));
            if ($supportContributorName === '') {
                $supportContributorName = trim((string)($coach['username'] ?? ''));
            }
        }
    }
    if ($supportContributorName === '') {
        $supportContributorName = $userType === 'athlete' ? 'sportovec' : 'trener';
    }
    $supportQrNote = paymentAsciiText('Podpora TrainerApp - ' . $supportContributorName);

    $showAdminChat = false;
    $adminChatUnreadInitial = 0;
    $adminChatApiPath = '/api/athlete_chat_admin.php';
    $showPeerChat = false;
    $peerChatApiPath = '';
    $peerChatLabel = '';
    $peerChatUnreadInitial = 0;

    $ensurePeerChatTable = static function (PDO $pdo): bool {
        try {
            $check = $pdo->query("SHOW TABLES LIKE 'coach_athlete_chat_messages'");
            $found = $check !== false && (bool)$check->fetchColumn();
            if (!$found) {
                $pdo->exec("
                    CREATE TABLE IF NOT EXISTS `coach_athlete_chat_messages` (
                        `id`              INT AUTO_INCREMENT PRIMARY KEY,
                        `coach_id`        INT NOT NULL,
                        `athlete_id`      INT NOT NULL,
                        `sender`          ENUM('coach','athlete') NOT NULL,
                        `body`            TEXT NOT NULL,
                        `attachment_path` VARCHAR(500) NULL,
                        `attachment_name` VARCHAR(255) NULL,
                        `coach_read_at`   DATETIME NULL,
                        `athlete_read_at` DATETIME NULL,
                        `coach_notified_at`   DATETIME NULL,
                        `athlete_notified_at` DATETIME NULL,
                        `created_at`      TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
                        KEY `idx_coach_athlete_chat_coach` (`coach_id`, `created_at`),
                        KEY `idx_coach_athlete_chat_athlete` (`athlete_id`, `created_at`),
                        CONSTRAINT `fk_coach_athlete_chat_coach`
                            FOREIGN KEY (`coach_id`) REFERENCES `coaches`(`id`) ON DELETE CASCADE,
                        CONSTRAINT `fk_coach_athlete_chat_athlete`
                            FOREIGN KEY (`athlete_id`) REFERENCES `athletes`(`id`) ON DELETE CASCADE
                    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4
                ");
                $found = true;
            }
            return $found;
        } catch (Throwable $e) {
            error_log('renderSupportWidget peer chat table check/create error: ' . $e->getMessage());
            return false;
        }
    };

    if ($userType === 'athlete' && function_exists('athleteIsLoggedIn') && athleteIsLoggedIn()) {
        try {
            $chatAthleteId = (int)getCurrentAthleteId();
            $pdo = getDB();
            $tableCheck = $pdo->query("SHOW TABLES LIKE 'admin_athlete_chat_messages'");
            $tableFound = $tableCheck !== false && (bool)$tableCheck->fetchColumn();
            if (!$tableFound) {
                $pdo->exec("
                    CREATE TABLE IF NOT EXISTS `admin_athlete_chat_messages` (
                        `id`              INT AUTO_INCREMENT PRIMARY KEY,
                        `athlete_id`      INT NOT NULL,
                        `sender`          ENUM('admin','athlete') NOT NULL,
                        `body`            TEXT NOT NULL,
                        `attachment_path` VARCHAR(500) NULL,
                        `attachment_name` VARCHAR(255) NULL,
                        `admin_read_at`   DATETIME NULL,
                        `athlete_read_at` DATETIME NULL,
                        `admin_notified_at` DATETIME NULL,
                        `created_at`      TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
                        KEY `idx_admin_athlete_chat_athlete` (`athlete_id`, `created_at`),
                        CONSTRAINT `fk_admin_athlete_chat_athlete`
                            FOREIGN KEY (`athlete_id`) REFERENCES `athletes`(`id`) ON DELETE CASCADE
                    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4
                ");
                $tableFound = true;
            }
            if ($tableFound) {
                $showAdminChat = true;
                $adminChatApiPath = '/api/athlete_chat_admin.php';
                $unreadStmt = $pdo->prepare("SELECT COUNT(*) FROM admin_athlete_chat_messages WHERE athlete_id = ? AND sender = 'admin' AND athlete_read_at IS NULL");
                $unreadStmt->execute([$chatAthleteId]);
                $adminChatUnreadInitial = (int)$unreadStmt->fetchColumn();
            }

            $athleteRow = getCurrentAthlete();
            $athleteCoachId = (int)($athleteRow['coach_id'] ?? 0);
            if ($athleteCoachId > 0 && $ensurePeerChatTable($pdo)) {
                $coachRowStmt = $pdo->prepare('SELECT name, username FROM coaches WHERE id = ? LIMIT 1');
                $coachRowStmt->execute([$athleteCoachId]);
                $coachRow = $coachRowStmt->fetch();
                if ($coachRow) {
                    $showPeerChat = true;
                    $peerChatApiPath = '/api/athlete_coach_chat.php';
                    $peerChatLabel = ($coachRow['name'] ?? '') !== '' ? (string)$coachRow['name'] : (string)($coachRow['username'] ?? 'Trenér');
                    $peerUnreadStmt = $pdo->prepare("SELECT COUNT(*) FROM coach_athlete_chat_messages WHERE athlete_id = ? AND sender = 'coach' AND athlete_read_at IS NULL");
                    $peerUnreadStmt->execute([$chatAthleteId]);
                    $peerChatUnreadInitial = (int)$peerUnreadStmt->fetchColumn();
                }
            }
        } catch (Throwable $e) {
            error_log('renderSupportWidget athlete chat table check/create error: ' . $e->getMessage());
            $showAdminChat = false;
        }
    } elseif ($userType === 'coach' && function_exists('isLoggedIn') && isLoggedIn()) {
        try {
            $chatCoachId = (int)getCurrentCoachId();
            $pdo = getDB();
            $tableCheck = $pdo->query("SHOW TABLES LIKE 'admin_coach_chat_messages'");
            $tableFound = $tableCheck !== false && (bool)$tableCheck->fetchColumn();
            if (!$tableFound) {
                $pdo->exec("
                    CREATE TABLE IF NOT EXISTS `admin_coach_chat_messages` (
                        `id`              INT AUTO_INCREMENT PRIMARY KEY,
                        `coach_id`        INT NOT NULL,
                        `sender`          ENUM('admin','coach') NOT NULL,
                        `body`            TEXT NOT NULL,
                        `attachment_path` VARCHAR(500) NULL,
                        `attachment_name` VARCHAR(255) NULL,
                        `admin_read_at`   DATETIME NULL,
                        `coach_read_at`   DATETIME NULL,
                        `admin_notified_at` DATETIME NULL,
                        `created_at`      TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
                        KEY `idx_admin_coach_chat_coach` (`coach_id`, `created_at`),
                        CONSTRAINT `fk_admin_coach_chat_coach`
                            FOREIGN KEY (`coach_id`) REFERENCES `coaches`(`id`) ON DELETE CASCADE
                    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4
                ");
                $tableFound = true;
            }
            if ($tableFound) {
                $showAdminChat = true;
                $adminChatApiPath = '/api/coach_chat_admin.php';
                $unreadStmt = $pdo->prepare("SELECT COUNT(*) FROM admin_coach_chat_messages WHERE coach_id = ? AND sender = 'admin' AND coach_read_at IS NULL");
                $unreadStmt->execute([$chatCoachId]);
                $adminChatUnreadInitial = (int)$unreadStmt->fetchColumn();
            }

            if ($ensurePeerChatTable($pdo)) {
                $showPeerChat = true;
                $peerChatApiPath = '/api/coach_athlete_chat.php';
                $peerChatLabel = 'Sportovci';
                $peerUnreadStmt = $pdo->prepare("SELECT COUNT(*) FROM coach_athlete_chat_messages WHERE coach_id = ? AND sender = 'athlete' AND coach_read_at IS NULL");
                $peerUnreadStmt->execute([$chatCoachId]);
                $peerChatUnreadInitial = (int)$peerUnreadStmt->fetchColumn();
            }
        } catch (Throwable $e) {
            error_log('renderSupportWidget coach chat table check/create error: ' . $e->getMessage());
            $showAdminChat = false;
        }
    }

    $showChatWidget = $showAdminChat || $showPeerChat;
    $chatWidgetUnreadInitial = $adminChatUnreadInitial + $peerChatUnreadInitial;
    ?>
<div id="supportWidgetRoot">
    <div class="support-fab-stack">
        <div class="support-fab-actions" id="supportFabActions">
            <?php if ($showChatWidget): ?>
            <button type="button" class="support-fab support-fab-chat" id="adminChatFab" title="Zprávy">
                <i class="fas fa-comment-dots"></i>
                <span class="support-fab-badge<?= $chatWidgetUnreadInitial > 0 ? '' : ' d-none' ?>" id="adminChatBadge"><?= $chatWidgetUnreadInitial > 99 ? '99+' : $chatWidgetUnreadInitial ?></span>
            </button>
            <?php endif; ?>
            <button type="button" class="support-fab support-fab-gift" id="supportGiftFab" title="Dobrovolná podpora provozu">
                <span aria-hidden="true">🎁</span>
            </button>
            <button type="button" class="support-fab support-fab-help" id="supportFab" title="Nahlásit problém">
                <i class="fas fa-question"></i>
            </button>
        </div>
        <button type="button" class="support-fab support-fab-menu-toggle" id="supportFabMenuToggle"
                aria-label="Zobrazit rychlé akce" aria-expanded="false" aria-controls="supportFabActions"
                <?php if ($showChatWidget): ?>aria-describedby="supportFabMenuBadge"<?php endif; ?>
                title="Zobrazit rychlé akce">
            <i class="fas fa-ellipsis"></i>
            <?php if ($showChatWidget): ?>
            <span class="support-fab-badge<?= $chatWidgetUnreadInitial > 0 ? '' : ' d-none' ?>" id="supportFabMenuBadge" aria-label="Nepřečtené zprávy: <?= $chatWidgetUnreadInitial ?>"><?= $chatWidgetUnreadInitial > 99 ? '99+' : $chatWidgetUnreadInitial ?></span>
            <?php endif; ?>
        </button>
    </div>

    <?php if ($showChatWidget): ?>
    <div class="admin-chat-panel d-none" id="adminChatPanel">
        <div class="admin-chat-panel-header">
            <button type="button" class="btn-link text-white d-none" id="adminChatBackBtn" aria-label="Zpět" style="border:none;background:none;padding:0 8px 0 0;font-size:16px"><i class="fas fa-arrow-left"></i></button>
            <span id="adminChatPanelTitle"><i class="fas fa-comment-dots me-2"></i>Zprávy</span>
            <button type="button" class="btn-close btn-close-white" id="adminChatCloseBtn" aria-label="Zavřít"></button>
        </div>
        <div class="admin-chat-panel-body" id="adminChatHub">
            <div class="text-muted text-center small py-3">Načítám…</div>
        </div>
        <div class="admin-chat-panel-body d-none" id="adminChatBody"></div>
        <form class="admin-chat-panel-footer d-none" id="adminChatForm" data-chat-composer>
            <input type="text" class="form-control" id="adminChatInput" name="body" data-chat-input maxlength="4000" placeholder="Napište zprávu…" autocomplete="off">
            <button type="submit" class="btn btn-primary" id="adminChatSendBtn" data-chat-send><i class="fas fa-paper-plane"></i></button>
            <span class="chat-send-error" data-chat-error role="status"></span>
        </form>
    </div>
    <?php endif; ?>

    <div class="modal fade" id="supportContributionGlobalModal" tabindex="-1" aria-labelledby="supportContributionGlobalModalLabel" aria-hidden="true">
        <div class="modal-dialog modal-dialog-centered">
            <div class="modal-content border-0 shadow">
                <div class="modal-header bg-dark text-white">
                    <h5 class="modal-title" id="supportContributionGlobalModalLabel"><i class="fas fa-heart me-2 text-warning"></i>Dobrovolná podpora provozu</h5>
                    <button type="button" class="btn-close btn-close-white" data-bs-dismiss="modal" aria-label="Zavřít"></button>
                </div>
                <div class="modal-body">
                    <p class="small text-muted mb-2">Jde jen o volitelnou podporu provozu aplikace. Aplikace zůstává zdarma a nic není potřeba platit.</p>
                    <?php if ($supportBankAccountForQr === null): ?>
                    <div class="alert alert-warning mb-3">Pro tento účet zatím není v administraci nastavené číslo účtu.</div>
                    <?php else: ?>
                    <div class="mb-3">
                        <label for="supportContributionGlobalAmount" class="form-label fw-semibold">Částka</label>
                        <input type="number" min="1" step="1" class="form-control form-control-lg" id="supportContributionGlobalAmount" placeholder="Např. 100">
                    </div>
                    <div class="border rounded-3 p-3 bg-light mb-3">
                        <img id="supportContributionGlobalQrImage" src="" alt="QR kód pro příspěvek" class="img-fluid border rounded p-2 bg-white d-none" style="max-width:220px;">
                        <div id="supportContributionGlobalQrEmpty" class="text-muted small">Zadejte částku a QR kód se zobrazí automaticky.</div>
                    </div>
                    <div class="small"><strong>Účet:</strong> <span><?= h($supportBankAccount) ?></span></div>
                    <div class="small"><strong>Odesílatel:</strong> <span><?= h($supportContributorName) ?></span></div>
                    <div class="small"><strong>Poznámka:</strong> <span><?= h($supportQrNote) ?></span></div>
                    <?php endif; ?>
                </div>
                <div class="modal-footer justify-content-between flex-wrap gap-2">
                    <div class="small text-muted">Aplikace zůstává bezplatná. Příspěvek je pouze dobrovolná pomoc s provozem.</div>
                    <button type="button" class="btn btn-outline-secondary" data-bs-dismiss="modal">Zavřít</button>
                </div>
            </div>
        </div>
    </div>

    <div class="modal fade" id="supportModal" tabindex="-1" aria-hidden="true">
        <div class="modal-dialog modal-dialog-centered">
            <div class="modal-content">
                <div class="modal-header">
                    <h5 class="modal-title">
                        <i class="fas fa-life-ring me-2 text-primary"></i>Kontaktovat podporu
                    </h5>
                    <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Zavřít"></button>
                </div>
                <form id="supportForm" enctype="multipart/form-data">
                    <div class="modal-body">
                        <div class="alert d-none" id="supportAlert" role="alert"></div>

                        <div class="mb-3">
                            <label for="supportSubject" class="form-label fw-semibold">Předmět</label>
                            <input type="text" class="form-control" id="supportSubject" name="subject" maxlength="255" required>
                        </div>

                        <div class="mb-3">
                            <label for="supportIssueType" class="form-label fw-semibold">O jaký problém jde?</label>
                            <select class="form-select" id="supportIssueType" name="issue_type" required>
                                <option value="" selected disabled>Vyberte typ problému</option>
                                <option value="Technický problém">Technický problém</option>
                                <option value="Nejasné chování aplikace">Nejasné chování aplikace</option>
                                <option value="Chyba v datech">Chyba v datech</option>
                                <option value="Platby">Platby</option>
                                <option value="Jiné">Jiné</option>
                            </select>
                        </div>

                        <div class="mb-3">
                            <label for="supportDescription" class="form-label fw-semibold">Popis problému</label>
                            <textarea class="form-control" id="supportDescription" name="description" rows="5" maxlength="5000" required></textarea>
                        </div>

                        <div>
                            <label for="supportScreenshot" class="form-label fw-semibold">Screenshot (volitelné)</label>
                            <input type="file" class="form-control" id="supportScreenshot" name="screenshot" accept="image/jpeg,image/png,image/gif,image/webp">
                            <div class="form-text">Maximální velikost je 8 MB.</div>
                        </div>
                    </div>
                    <div class="modal-footer">
                        <button type="button" class="btn btn-outline-secondary" data-bs-dismiss="modal">Zrušit</button>
                        <button type="submit" class="btn btn-primary" id="supportSubmitBtn">
                            <i class="fas fa-paper-plane me-1"></i>Odeslat
                        </button>
                    </div>
                </form>
            </div>
        </div>
    </div>
</div>

<style>
.support-fab-stack {
    position: fixed;
    right: 18px;
    bottom: 18px;
    display: flex;
    flex-direction: column;
    gap: 8px;
    z-index: 1080;
}
.support-fab-actions {
    display: none;
    flex-direction: column;
    gap: 10px;
}
.support-fab-stack.is-open .support-fab-actions {
    display: flex;
}
.support-fab {
    width: 54px;
    height: 54px;
    border: none;
    border-radius: 50%;
    color: #fff;
    font-size: 22px;
    display: inline-flex;
    align-items: center;
    justify-content: center;
    transition: transform .15s ease, box-shadow .2s ease;
}
.support-fab.support-fab-menu-toggle {
    display: inline-flex;
    position: relative;
    background: linear-gradient(135deg, #ffca2c, #ffc107);
    color: #212529;
    box-shadow: 0 10px 24px rgba(240, 173, 0, .38);
}
.support-fab-help {
    background: linear-gradient(135deg, #0d6efd, #0b5ed7);
    box-shadow: 0 10px 24px rgba(13, 110, 253, 0.35);
}
.support-fab-gift {
    background: linear-gradient(135deg, #fecaca, #fda4af);
    color: #7f1d1d;
    box-shadow: 0 10px 24px rgba(244, 114, 182, 0.28);
    font-size: 24px;
}
.support-fab:hover {
    transform: translateY(-2px);
}
.support-fab-help:hover {
    box-shadow: 0 12px 28px rgba(13, 110, 253, 0.4);
}
.support-fab-gift:hover {
    box-shadow: 0 12px 28px rgba(244, 114, 182, 0.36);
}
.support-fab:active {
    transform: translateY(0);
}
@media (max-width: 768px) {
    body {
        padding-bottom: calc(74px + env(safe-area-inset-bottom, 0px));
    }
    .support-fab-stack {
        right: 12px;
        bottom: calc(12px + env(safe-area-inset-bottom, 0px));
        gap: 8px;
    }
    .support-fab-actions {
        gap: 8px;
    }
    .support-fab {
        width: 50px;
        height: 50px;
        font-size: 20px;
    }
    .support-fab-gift {
        font-size: 22px;
    }
    body.calendar-editor-open #supportWidgetRoot .support-fab-stack,
    body.calendar-editor-open #supportWidgetRoot .admin-chat-panel {
        display: none !important;
    }
}
.support-fab-chat {
    background: linear-gradient(135deg, #25d366, #128c7e);
    box-shadow: 0 10px 24px rgba(37, 211, 102, 0.35);
    position: relative;
}
.support-fab-chat:hover {
    box-shadow: 0 12px 28px rgba(37, 211, 102, 0.42);
}
.support-fab-badge {
    position: absolute;
    top: -4px;
    right: -4px;
    min-width: 20px;
    height: 20px;
    padding: 0 5px;
    border-radius: 10px;
    background: #dc3545;
    color: #fff;
    font-size: 11px;
    font-weight: 700;
    display: inline-flex;
    align-items: center;
    justify-content: center;
    line-height: 1;
}
.support-fab-stack.is-open #supportFabMenuBadge {
    display: none;
}
.admin-chat-panel {
    position: fixed;
    right: 18px;
    bottom: 90px;
    width: min(480px, calc(100vw - 36px));
    max-width: calc(100vw - 24px);
    height: min(72vh, 760px);
    min-height: min(440px, calc(100vh - 120px));
    max-height: calc(100vh - 120px);
    background: #fff;
    border-radius: 14px;
    box-shadow: 0 16px 40px rgba(0,0,0,0.25);
    display: flex;
    flex-direction: column;
    overflow: hidden;
    z-index: 1085;
}
.admin-chat-panel-header {
    background: linear-gradient(135deg, #128c7e, #075e54);
    color: #fff;
    padding: 12px 14px;
    font-weight: 600;
    display: flex;
    align-items: center;
    gap: 4px;
}
.admin-chat-panel-header #adminChatPanelTitle {
    flex: 1;
    overflow: hidden;
    text-overflow: ellipsis;
    white-space: nowrap;
}
.admin-chat-panel-body {
    flex: 1;
    overflow-y: auto;
    padding: 12px;
    background: #ece5dd;
}
#adminChatHub {
    padding: 0;
    background: #fff;
}
.admin-chat-hub-item {
    display: flex;
    align-items: center;
    justify-content: space-between;
    gap: 8px;
    padding: 12px 14px;
    border-bottom: 1px solid #eee;
    cursor: pointer;
    color: #111;
    background: #fff;
}
.admin-chat-hub-item:hover {
    background: #f7f7f7;
}
.admin-chat-hub-item .name {
    font-weight: 600;
    font-size: 14px;
}
.admin-chat-hub-item .name i {
    margin-right: 6px;
    color: #128c7e;
}
.admin-chat-hub-item .preview {
    font-size: 12px;
    color: #667781;
    margin-top: 2px;
    max-width: 190px;
    overflow: hidden;
    text-overflow: ellipsis;
    white-space: nowrap;
}
.admin-chat-hub-badge {
    display: inline-block;
    min-width: 18px;
    height: 18px;
    padding: 0 5px;
    border-radius: 9px;
    background: #dc3545;
    color: #fff;
    font-size: 10.5px;
    font-weight: 700;
    line-height: 18px;
    text-align: center;
}
.admin-chat-bubble-row {
    display: flex;
    margin-bottom: 8px;
}
.admin-chat-bubble-row.from-athlete {
    justify-content: flex-end;
}
.admin-chat-bubble {
    max-width: 78%;
    padding: 8px 11px;
    border-radius: 10px;
    font-size: 14px;
    line-height: 1.4;
    white-space: pre-wrap;
    word-wrap: break-word;
    box-shadow: 0 1px 1px rgba(0,0,0,0.08);
}
.admin-chat-bubble-row.from-admin .admin-chat-bubble {
    background: #fff;
}
.admin-chat-bubble-row.from-athlete .admin-chat-bubble {
    background: #dcf8c6;
}
.admin-chat-bubble-time {
    display: block;
    margin-top: 3px;
    font-size: 10.5px;
    color: #667781;
    text-align: right;
}
.admin-chat-read-status {
    margin-left: 4px;
    font-weight: 700;
    letter-spacing: -1px;
}
.admin-chat-read-status.is-read {
    color: #128c7e;
}
.admin-chat-panel-footer {
    display: flex;
    gap: 8px;
    padding: 10px;
    background: #f0f0f0;
    border-top: 1px solid #ddd;
    flex-wrap: wrap;
}
.admin-chat-panel-footer .chat-composer-wrap {
    display: flex;
    align-items: center;
}
.admin-chat-panel-footer .chat-composer-wrap > input {
    border-radius: 20px;
    padding: 10px 14px;
}
.chat-send-error {
    flex-basis: 100%;
    color: #b02a37;
    font-size: 12px;
}
.chat-send-error:empty {
    display: none;
}
.admin-chat-bubble-attachment {
    display: block;
    max-width: 100%;
    max-height: 220px;
    border-radius: 8px;
}
.admin-chat-bubble video.admin-chat-bubble-attachment {
    width: 100%;
}
@media (max-width: 768px) {
    .admin-chat-panel {
        inset: 0;
        width: auto;
        height: auto;
        max-width: none;
        max-height: none;
        border-radius: 0;
    }
    .admin-chat-panel-header {
        padding-top: calc(12px + env(safe-area-inset-top, 0px));
    }
    .admin-chat-panel-footer {
        padding-bottom: calc(10px + env(safe-area-inset-bottom, 0px));
    }
}
</style>

<script>
(function () {
    const supportFabStack = document.querySelector('.support-fab-stack');
    const supportFabMenuToggle = document.getElementById('supportFabMenuToggle');
    if (supportFabStack && supportFabMenuToggle) {
        const toggleIcon = supportFabMenuToggle.querySelector('i');
        const closeActions = () => {
            supportFabStack.classList.remove('is-open');
            supportFabMenuToggle.setAttribute('aria-expanded', 'false');
            supportFabMenuToggle.setAttribute('aria-label', 'Zobrazit rychlé akce');
            supportFabMenuToggle.title = 'Zobrazit rychlé akce';
            if (toggleIcon) {
                toggleIcon.classList.replace('fa-times', 'fa-ellipsis');
            }
        };
        supportFabMenuToggle.addEventListener('click', () => {
            const isOpen = supportFabStack.classList.toggle('is-open');
            supportFabMenuToggle.setAttribute('aria-expanded', String(isOpen));
            supportFabMenuToggle.setAttribute('aria-label', isOpen ? 'Skrýt rychlé akce' : 'Zobrazit rychlé akce');
            supportFabMenuToggle.title = isOpen ? 'Skrýt rychlé akce' : 'Zobrazit rychlé akce';
            if (toggleIcon) {
                toggleIcon.classList.toggle('fa-ellipsis', !isOpen);
                toggleIcon.classList.toggle('fa-times', isOpen);
            }
        });
        supportFabStack.querySelectorAll('.support-fab-actions .support-fab').forEach(button => {
            button.addEventListener('click', closeActions);
        });
        document.addEventListener('click', event => {
            if (window.matchMedia('(max-width: 768px)').matches
                && supportFabStack.classList.contains('is-open')
                && !supportFabStack.contains(event.target)) {
                closeActions();
            }
        });
        document.addEventListener('keydown', event => {
            if (event.key === 'Escape') {
                closeActions();
            }
        });
        window.addEventListener('resize', () => {
            if (!window.matchMedia('(max-width: 768px)').matches) {
                closeActions();
            }
        });
    }

    const supportFab = document.getElementById('supportFab');
    const supportGiftFab = document.getElementById('supportGiftFab');
    const supportModalEl = document.getElementById('supportModal');
    const supportContributionGlobalModalEl = document.getElementById('supportContributionGlobalModal');
    const supportForm = document.getElementById('supportForm');
    const supportAlert = document.getElementById('supportAlert');
    const supportSubmitBtn = document.getElementById('supportSubmitBtn');

    if (!supportFab || !supportGiftFab || !supportModalEl || !supportContributionGlobalModalEl || !supportForm || !supportAlert || !supportSubmitBtn) {
        return;
    }

    const supportModal = new bootstrap.Modal(supportModalEl);
    const supportContributionGlobalModal = new bootstrap.Modal(supportContributionGlobalModalEl);

    const supportBankAccount = <?= json_encode($supportBankAccountForQr, JSON_UNESCAPED_UNICODE) ?>;
    const supportQrNote = <?= json_encode($supportQrNote, JSON_UNESCAPED_UNICODE) ?>;
    const contributionAmountInput = document.getElementById('supportContributionGlobalAmount');
    const contributionQrImage = document.getElementById('supportContributionGlobalQrImage');
    const contributionQrEmpty = document.getElementById('supportContributionGlobalQrEmpty');

    supportFab.addEventListener('click', function () {
        supportAlert.className = 'alert d-none';
        supportAlert.textContent = '';
        supportModal.show();
    });

    supportGiftFab.addEventListener('click', function () {
        supportContributionGlobalModal.show();
    });

    if (contributionAmountInput && contributionQrImage && contributionQrEmpty && supportBankAccount !== null) {
        const buildQrUrl = (amount) => {
            const spd = [
                'SPD*1.0',
                'ACC:' + supportBankAccount,
                'CC:CZK',
                'AM:' + amount.toFixed(2),
                'MSG:' + supportQrNote,
            ].join('*');

            return 'https://quickchart.io/qr?size=220&text=' + encodeURIComponent(spd);
        };

        const updateContributionQr = () => {
            const amount = parseFloat(String(contributionAmountInput.value || '').replace(',', '.'));
            if (!Number.isFinite(amount) || amount <= 0) {
                contributionQrImage.classList.add('d-none');
                contributionQrEmpty.classList.remove('d-none');
                contributionQrImage.removeAttribute('src');
                return;
            }

            contributionQrImage.src = buildQrUrl(amount);
            contributionQrImage.classList.remove('d-none');
            contributionQrEmpty.classList.add('d-none');
        };

        contributionAmountInput.addEventListener('input', updateContributionQr);
        contributionAmountInput.addEventListener('change', updateContributionQr);
    }

    supportForm.addEventListener('submit', async function (e) {
        e.preventDefault();

        supportSubmitBtn.disabled = true;
        const originalHtml = supportSubmitBtn.innerHTML;
        supportSubmitBtn.innerHTML = '<span class="spinner-border spinner-border-sm me-2" role="status" aria-hidden="true"></span>Odesílám...';

        const formData = new FormData(supportForm);
        formData.append('csrf_token', <?= json_encode($csrf) ?>);
        formData.append('page_url', window.location.href);
        formData.append('portal', <?= json_encode($userType) ?>);

        try {
            const response = await fetch(<?= json_encode($apiUrl) ?>, {
                method: 'POST',
                body: formData,
                credentials: 'same-origin'
            });

            const data = await response.json().catch(() => ({ ok: false, error: 'Neočekávaná odpověď serveru.' }));

            if (!response.ok || !data.ok) {
                throw new Error(data.error || 'Odeslání ticketu se nepodařilo.');
            }

            supportAlert.className = 'alert alert-success';
            supportAlert.textContent = 'Děkujeme, požadavek na podporu byl odeslán.';
            supportForm.reset();

            setTimeout(function () {
                supportModal.hide();
            }, 1200);
        } catch (err) {
            supportAlert.className = 'alert alert-danger';
            supportAlert.textContent = err && err.message ? err.message : 'Odeslání ticketu se nepodařilo.';
        } finally {
            supportSubmitBtn.disabled = false;
            supportSubmitBtn.innerHTML = originalHtml;
        }
    });
})();

(function () {
    const chatFab = document.getElementById('adminChatFab');
    const chatPanel = document.getElementById('adminChatPanel');
    const chatBadge = document.getElementById('adminChatBadge');
    const menuBadge = document.getElementById('supportFabMenuBadge');
    const chatHub = document.getElementById('adminChatHub');
    const chatBody = document.getElementById('adminChatBody');
    const chatForm = document.getElementById('adminChatForm');
    const chatInput = document.getElementById('adminChatInput');
    const chatCloseBtn = document.getElementById('adminChatCloseBtn');
    const chatBackBtn = document.getElementById('adminChatBackBtn');
    const chatTitle = document.getElementById('adminChatPanelTitle');

    if (!chatFab || !chatPanel || !chatHub || !chatBody || !chatForm || !chatInput || !chatCloseBtn) {
        return;
    }

    const csrfToken = <?= json_encode($csrf) ?>;
    const showAdminChat = <?= json_encode($showAdminChat) ?>;
    const showPeerChat = <?= json_encode($showPeerChat) ?>;
    const peerChatLabel = <?= json_encode($peerChatLabel) ?>;
    const isCoach = <?= json_encode($userType === 'coach') ?>;
    const adminApiUrl = <?= json_encode(BASE_URL . $adminChatApiPath) ?>;
    const peerApiUrl = <?= json_encode(BASE_URL . $peerChatApiPath) ?>;

    let isOpen = false;
    let view = 'hub'; // 'hub' | 'thread'
    let currentThread = null; // { apiUrl, extraQuery, label }
    let lastId = 0;
    let lastDeletionId = 0;
    let fastPollTimer = null;
    const unreadByKey = {
        admin: <?= (int)$adminChatUnreadInitial ?>,
        peer: <?= (int)$peerChatUnreadInitial ?>,
    };

    const escapeHtml = (str) => String(str).replace(/[&<>"']/g, (c) => ({
        '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;'
    }[c]));

    const totalUnread = () => Object.values(unreadByKey).reduce((sum, n) => sum + (n || 0), 0);

    const updateBadge = () => {
        const count = totalUnread();
        [chatBadge, menuBadge].forEach((badge) => {
            if (!badge) return;
            badge.textContent = count > 99 ? '99+' : String(count);
            badge.classList.toggle('d-none', count <= 0);
        });
        if (menuBadge) menuBadge.setAttribute('aria-label', 'Nepřečtené zprávy: ' + count);
    };

    const messageIsMine = (m) => {
        if (!currentThread) { return false; }
        if (currentThread.key === 'admin') { return m.sender !== 'admin'; }
        return m.sender === (isCoach ? 'coach' : 'athlete');
    };

    const renderMessage = (m, existingRow = null) => {
        if (!existingRow) {
            existingRow = chatBody.querySelector('[data-message-id="' + Number(m.id) + '"]');
        }
        const row = document.createElement('div');
        const isMine = messageIsMine(m);
        row.className = 'admin-chat-bubble-row from-' + (isMine ? 'athlete' : 'admin');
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
                html += '<div class="mt-1"><a href="' + escapeHtml(m.attachment_url) + '" target="_blank" rel="noopener">'
                    + '<i class="fas fa-paperclip"></i> ' + escapeHtml(m.attachment_name || 'Příloha') + '</a></div>';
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
        else chatBody.appendChild(row);
        if (Number(m.id) > lastId) {
            lastId = Number(m.id);
        }
        lastDeletionId = Math.max(lastDeletionId, Number(m.deleted_event_id) || 0);
    };

    chatBody.addEventListener('click', async (event) => {
        const target = event.target instanceof Element ? event.target : null;
        if (!target) return;
        const toggle = target.closest('[data-chat-message-menu-toggle]');
        if (toggle) {
            const menu = toggle.parentElement.querySelector('[data-chat-message-menu]');
            chatBody.querySelectorAll('[data-chat-message-menu]').forEach((item) => {
                if (item !== menu) item.hidden = true;
            });
            menu.hidden = !menu.hidden;
            return;
        }

        const deleteButton = target.closest('[data-chat-delete-scope]');
        if (!deleteButton) {
            if (!target.closest('[data-chat-message-menu]')) {
                chatBody.querySelectorAll('[data-chat-message-menu]').forEach((item) => { item.hidden = true; });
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
            const response = await fetch(currentThread.apiUrl + '?action=delete' + currentThread.extraQuery, {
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

    const scrollToBottom = () => {
        chatBody.scrollTop = chatBody.scrollHeight;
    };

    const showHub = () => {
        view = 'hub';
        currentThread = null;
        if (fastPollTimer) { clearInterval(fastPollTimer); fastPollTimer = null; }
        chatTitle.innerHTML = '<i class="fas fa-comment-dots me-2"></i>Zprávy';
        chatBackBtn.classList.add('d-none');
        chatHub.classList.remove('d-none');
        chatBody.classList.add('d-none');
        chatForm.classList.add('d-none');
        loadHub();
    };

    const openThread = (key, apiUrl, extraQuery, label, iconClass) => {
        view = 'thread';
        currentThread = { key, apiUrl, extraQuery: extraQuery || '', label };
        lastId = 0;
        lastDeletionId = 0;
        chatTitle.innerHTML = '<i class="' + (iconClass || 'fas fa-comment-dots') + ' me-2"></i>' + escapeHtml(label);
        chatBackBtn.classList.remove('d-none');
        chatHub.classList.add('d-none');
        chatBody.classList.remove('d-none');
        chatForm.classList.remove('d-none');
        loadThread();
    };

    const hubItemHtml = (key, name, iconClass, unread, preview) => {
        return '<div class="admin-chat-hub-item" data-key="' + key + '">'
            + '<div><div class="name"><i class="' + iconClass + '"></i>' + escapeHtml(name) + '</div>'
            + (preview ? '<div class="preview">' + escapeHtml(preview) + '</div>' : '')
            + '</div>'
            + (unread > 0 ? '<span class="admin-chat-hub-badge">' + unread + '</span>' : '')
            + '</div>';
    };

    const bindHubClicks = () => {
        chatHub.querySelectorAll('.admin-chat-hub-item').forEach((el) => {
            el.addEventListener('click', () => {
                const key = el.getAttribute('data-key');
                if (key === 'admin') {
                    openThread('admin', adminApiUrl, '', 'Administrátor', 'fas fa-user-shield');
                } else if (key === 'peer') {
                    openThread('peer', peerApiUrl, '', peerChatLabel, 'fas fa-user-tie');
                } else if (key.indexOf('athlete:') === 0) {
                    const athleteId = key.split(':')[1];
                    const name = el.getAttribute('data-name') || 'Sportovec';
                    openThread('athlete:' + athleteId, peerApiUrl, '&athlete_id=' + athleteId, name, 'fas fa-person-running');
                }
            });
        });
    };

    const loadHub = async () => {
        chatHub.innerHTML = '<div class="text-muted text-center small py-3">Načítám…</div>';
        const items = [];

        if (showAdminChat) {
            try {
                const res = await fetch(adminApiUrl + '?action=unread_count', { credentials: 'same-origin' });
                const data = await res.json();
                unreadByKey.admin = (data && data.ok) ? (data.unread_count || 0) : 0;
            } catch (e) { unreadByKey.admin = unreadByKey.admin || 0; }
            items.push({ html: hubItemHtml('admin', 'Administrátor', 'fas fa-user-shield', unreadByKey.admin, null) });
        }

        if (showPeerChat && !isCoach) {
            try {
                const res = await fetch(peerApiUrl + '?action=unread_count', { credentials: 'same-origin' });
                const data = await res.json();
                unreadByKey.peer = (data && data.ok) ? (data.unread_count || 0) : 0;
            } catch (e) { unreadByKey.peer = unreadByKey.peer || 0; }
            items.push({ html: hubItemHtml('peer', peerChatLabel, 'fas fa-user-tie', unreadByKey.peer, null) });
        }

        if (showPeerChat && isCoach) {
            try {
                const res = await fetch(peerApiUrl + '?action=list', { credentials: 'same-origin' });
                const data = await res.json();
                if (data && data.ok) {
                    let athleteTotal = 0;
                    data.athletes.forEach((a) => {
                        athleteTotal += a.unread_count || 0;
                        items.push({
                            html: hubItemHtml('athlete:' + a.id, a.name, 'fas fa-person-running', a.unread_count, a.last_body),
                            name: a.name,
                            key: 'athlete:' + a.id
                        });
                    });
                    unreadByKey.peer = athleteTotal;
                }
            } catch (e) { /* tichy fail */ }
        }

        updateBadge();

        if (items.length === 0) {
            chatHub.innerHTML = '<div class="text-muted text-center small py-3">Zatím nejsou dostupné žádné konverzace.</div>';
            return;
        }

        chatHub.innerHTML = items.map((it) => it.html).join('');
        items.forEach((it) => {
            if (it.key) {
                const el = chatHub.querySelector('.admin-chat-hub-item[data-key="' + it.key + '"]');
                if (el) { el.setAttribute('data-name', it.name); }
            }
        });
        bindHubClicks();
    };

    const pollUnreadForBadgeOnly = () => {
        if (showAdminChat) {
            fetch(adminApiUrl + '?action=unread_count', { credentials: 'same-origin' })
                .then((r) => r.json())
                .then((data) => {
                    if (!data || !data.ok) throw new Error('Admin unread count is unavailable.');
                    unreadByKey.admin = data.unread_count || 0;
                    updateBadge();
                })
                .catch((error) => console.error('Načtení počtu zpráv administrátora selhalo:', error));
        }
        if (showPeerChat) {
            fetch(peerApiUrl + '?action=unread_count', { credentials: 'same-origin' })
                .then((r) => r.json())
                .then((data) => {
                    if (!data || !data.ok) throw new Error('Peer unread count is unavailable.');
                    unreadByKey.peer = data.unread_count || 0;
                    updateBadge();
                })
                .catch((error) => console.error('Načtení počtu zpráv trenéra a sportovce selhalo:', error));
        }
    };

    const pollNewMessages = async () => {
        if (!currentThread || document.hidden) { return; }
        try {
            const res = await fetch(currentThread.apiUrl + '?action=poll&since_id=' + lastId + '&since_deletion_id=' + lastDeletionId + currentThread.extraQuery, { credentials: 'same-origin' });
            const data = await res.json();
            if (data && data.ok && data.messages.length > 0) {
                data.messages.forEach((m) => renderMessage(m));
                scrollToBottom();
                pollUnreadForBadgeOnly();
            }
        } catch (e) { /* tichy fail */ }
    };

    const loadThread = async () => {
        if (!currentThread) { return; }
        chatBody.innerHTML = '<div class="text-muted text-center small py-3">Načítám zprávy…</div>';
        try {
            const res = await fetch(currentThread.apiUrl + '?action=thread' + currentThread.extraQuery, { credentials: 'same-origin' });
            const data = await res.json();
            chatBody.innerHTML = '';
            if (data && data.ok) {
                if (data.messages.length === 0) {
                    chatBody.innerHTML = '<div class="text-muted text-center small py-3">Zatím žádné zprávy. Napište první zprávu.</div>';
                } else {
                    data.messages.forEach((m) => renderMessage(m));
                }
                scrollToBottom();
                pollUnreadForBadgeOnly();
            }
            if (fastPollTimer) { clearInterval(fastPollTimer); }
            fastPollTimer = setInterval(pollNewMessages, 5000);
            chatInput.focus();
        } catch (e) {
            chatBody.innerHTML = '<div class="text-danger text-center small py-3">Zprávy se nepodařilo načíst.</div>';
        }
    };

    const openPanel = () => {
        isOpen = true;
        chatPanel.classList.remove('d-none');
        showHub();
    };

    const closePanel = () => {
        isOpen = false;
        chatPanel.classList.add('d-none');
        if (fastPollTimer) { clearInterval(fastPollTimer); fastPollTimer = null; }
        pollUnreadForBadgeOnly();
    };

    chatFab.addEventListener('click', function () {
        if (isOpen) {
            closePanel();
        } else {
            openPanel();
        }
    });

    chatCloseBtn.addEventListener('click', closePanel);
    chatBackBtn.addEventListener('click', showHub);

    chatForm.addEventListener('submit', async function (e) {
        e.preventDefault();
        const body = chatInput.value.trim();
        const attachment = chatForm.querySelector('input[type="file"]');
        const cameraAttachment = chatForm.querySelector('input[name="camera_attachment"]');
        const hasAttachment = Boolean((attachment && attachment.files.length) || (cameraAttachment && cameraAttachment.files.length));
        const errorMessage = chatForm.querySelector('[data-chat-error]');
        if (errorMessage) errorMessage.textContent = '';
        if ((body === '' && !hasAttachment) || !currentThread) {
            return;
        }

        const sendBtn = document.getElementById('adminChatSendBtn');
        sendBtn.disabled = true;

        try {
            const formData = new FormData(chatForm);
            formData.append('action', 'send');
            formData.append('csrf_token', csrfToken);
            if (currentThread.key.indexOf('athlete:') === 0) {
                formData.append('athlete_id', currentThread.key.split(':')[1]);
            }

            const res = await fetch(currentThread.apiUrl, { method: 'POST', body: formData, credentials: 'same-origin' });
            const data = await res.json();
            if (data && data.ok) {
                chatInput.value = '';
                chatForm.reset();
                const attachmentPreview = chatForm.querySelector('.chat-attachment-preview');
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
            chatInput.focus();
        }
    });

    pollUnreadForBadgeOnly();
    setInterval(pollUnreadForBadgeOnly, 20000);
    document.addEventListener('visibilitychange', () => {
        if (!document.hidden) pollUnreadForBadgeOnly();
    });
})();

(function () {
    const calendarModalIds = new Set(['eventModal', 'eventDetailModal', 'reserveModal']);
    const isMobile = () => window.matchMedia('(max-width: 768px)').matches;

    document.addEventListener('show.bs.modal', function (event) {
        const modalId = event.target instanceof Element ? event.target.id : '';
        if (!calendarModalIds.has(modalId)) return;

        document.body.classList.add('calendar-editor-open');
        if (!isMobile()) return;

        const chatPanel = document.getElementById('adminChatPanel');
        if (chatPanel && !chatPanel.classList.contains('d-none')) {
            document.getElementById('adminChatCloseBtn')?.click();
        }
    });

    document.addEventListener('hidden.bs.modal', function (event) {
        const modalId = event.target instanceof Element ? event.target.id : '';
        if (!calendarModalIds.has(modalId)) return;

        const anotherCalendarModalIsOpen = Array.from(calendarModalIds).some((id) => {
            return document.getElementById(id)?.classList.contains('show');
        });
        if (!anotherCalendarModalIsOpen) {
            document.body.classList.remove('calendar-editor-open');
        }
    });
})();
</script>
<link rel="stylesheet" href="<?= BASE_URL ?>/assets/css/chat-composer.css?v=7">
<script src="<?= BASE_URL ?>/assets/js/chat-composer.js?v=6"></script>
<?php
}
