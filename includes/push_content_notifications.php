<?php

require_once __DIR__ . '/push_reminder_templates.php';

function pushContentLoad(PDO $pdo, string $kind, int $id): ?array
{
    if ($id < 1) {
        throw new InvalidArgumentException('Invalid push content ID.');
    }
    $queries = [
        'survey' => "SELECT id, title, survey_type, audience FROM surveys
                     WHERE id = ? AND status = 'published'
                       AND (expires_at IS NULL OR expires_at >= NOW())",
        'info_article' => "SELECT ia.id, ia.title, ia.target_audience, ic.audience AS category_audience
                           FROM info_articles ia JOIN info_categories ic ON ic.id = ia.category_id
                           WHERE ia.id = ? AND ia.is_active = 1 AND ia.published_at <= NOW()
                             AND ic.is_active = 1",
        'admin_gallery' => 'SELECT id, title, visibility, file_type FROM admin_gallery_files WHERE id = ?',
        'coach_gallery' => 'SELECT id, original_name AS title, visibility, coach_id FROM gallery_files WHERE id = ?',
        'coach_video' => "SELECT vf.id, vf.original_name AS title, vf.visibility, vf.coach_id,
                                 COALESCE(NULLIF(c.name, ''), c.username) AS coach_name
                          FROM video_files vf
                          JOIN coaches c ON c.id = vf.coach_id
                          WHERE vf.id = ? AND vf.archived_at IS NULL",
    ];
    if (!isset($queries[$kind])) {
        throw new InvalidArgumentException('Invalid push content kind.');
    }
    $stmt = $pdo->prepare($queries[$kind]);
    $stmt->execute([$id]);
    $row = $stmt->fetch(PDO::FETCH_ASSOC);
    return is_array($row) ? $row : null;
}

function pushContentRoles(string $kind, ?array $row): array
{
    if ($row === null) return [];
    if ($kind === 'survey') {
        return match ($row['audience']) {
            'all' => ['coach', 'athlete'],
            'coaches' => ['coach'],
            'athletes' => ['athlete'],
            default => throw new UnexpectedValueException('Invalid survey audience.'),
        };
    }
    if ($kind === 'info_article') {
        if (!in_array($row['target_audience'], ['all', 'coach', 'athlete'], true)
            || !in_array($row['category_audience'], ['all', 'coach', 'athlete'], true)) {
            throw new UnexpectedValueException('Invalid info article audience.');
        }
        $roles = [];
        foreach (['coach', 'athlete'] as $role) {
            if (in_array($row['target_audience'], ['all', $role], true)
                && in_array($row['category_audience'], ['all', $role], true)) {
                $roles[] = $role;
            }
        }
        return $roles;
    }
    if ($kind === 'admin_gallery') {
        return match ($row['visibility']) {
            'all_users' => ['coach', 'athlete'],
            'all_coaches', 'specific_coaches' => ['coach'],
            'all_athletes', 'specific_athletes' => ['athlete'],
            default => throw new UnexpectedValueException('Invalid admin gallery visibility.'),
        };
    }
    if ($kind === 'coach_gallery') {
        return match ($row['visibility']) {
            'all_athletes', 'specific_athletes' => ['athlete'],
            'private' => [],
            default => throw new UnexpectedValueException('Invalid coach gallery visibility.'),
        };
    }
    if ($kind === 'coach_video') {
        return match ($row['visibility']) {
            'all_athletes', 'specific_athletes' => ['athlete'],
            'private' => [],
            default => throw new UnexpectedValueException('Invalid coach video visibility.'),
        };
    }
    throw new InvalidArgumentException('Invalid push content kind.');
}

function pushContentRecipients(PDO $pdo, string $kind, array $row, string $role, ?int $subscriptionId = null): array
{
    if (!in_array($role, pushContentRoles($kind, $row), true)) return [];
    $params = [];
    if ($role === 'coach') {
        $sql = "SELECT DISTINCT s.coach_id FROM push_subscriptions s
                JOIN coaches c ON c.id = s.coach_id
                WHERE s.status = 'active' AND s.athlete_id IS NULL AND c.is_active = 1";
    } else {
        $sql = "SELECT DISTINCT s.athlete_id FROM push_subscriptions s
                JOIN athletes a ON a.id = s.athlete_id
                JOIN coaches c ON c.id = a.coach_id
                WHERE s.status = 'active' AND s.coach_id IS NULL AND a.login_enabled = 1 AND c.is_active = 1";
    }
    if ($kind === 'admin_gallery' && $row['visibility'] === 'specific_coaches') {
        $sql .= ' AND EXISTS (SELECT 1 FROM admin_gallery_file_coaches x WHERE x.file_id = ? AND x.coach_id = s.coach_id)';
        $params[] = (int)$row['id'];
    } elseif ($kind === 'admin_gallery' && $row['visibility'] === 'specific_athletes') {
        $sql .= ' AND EXISTS (SELECT 1 FROM admin_gallery_file_athletes x WHERE x.file_id = ? AND x.athlete_id = s.athlete_id)';
        $params[] = (int)$row['id'];
    } elseif ($kind === 'coach_gallery' || $kind === 'coach_video') {
        $sql .= ' AND a.coach_id = ?';
        $params[] = (int)$row['coach_id'];
        if ($row['visibility'] === 'specific_athletes') {
            $recipientTable = $kind === 'coach_video' ? 'video_file_athletes' : 'gallery_file_athletes';
            $sql .= ' AND EXISTS (SELECT 1 FROM ' . $recipientTable . ' x WHERE x.file_id = ? AND x.athlete_id = s.athlete_id)';
            $params[] = (int)$row['id'];
        }
    }
    if ($subscriptionId !== null) {
        $sql .= ' AND s.id = ?';
        $params[] = $subscriptionId;
    }
    $stmt = $pdo->prepare($sql);
    $stmt->execute($params);
    return array_map('intval', $stmt->fetchAll(PDO::FETCH_COLUMN));
}

function pushContentTarget(string $kind, string $role, int $id, ?array $row = null): string
{
    if ($kind === 'admin_gallery' && ($row['file_type'] ?? '') === 'video') {
        return ($role === 'coach' ? '/videos.php?admin_video=' : '/athlete_videos.php?admin_video=') . $id;
    }
    return match ($kind) {
        'survey' => ($role === 'coach' ? '/surveys.php?id=' : '/athlete_surveys.php?id=') . $id,
        'info_article' => ($role === 'coach' ? '/infokanal.php?article=' : '/athlete_infokanal.php?article=') . $id,
        'admin_gallery' => ($role === 'coach' ? '/gallery.php?admin_file=' : '/athlete_gallery.php?admin_file=') . $id,
        'coach_gallery' => '/athlete_gallery.php?coach_file=' . $id,
        'coach_video' => '/athlete_videos.php?coach_video=' . $id,
        default => throw new InvalidArgumentException('Invalid push content kind.'),
    };
}

function pushContentBody(
    string $kind,
    array $row,
    ?array $templates = null,
    ?string $role = null
): string
{
    if ($templates === null) {
        $templates = pushReminderTemplateDefaults();
    }
    if ($kind === 'coach_video') {
        return pushRenderReminderTemplate(
            $templates['video_coach_athlete_body'],
            [
                'coach_name' => (string)($row['coach_name'] ?? 'Trenér'),
                'video_title' => (string)($row['title'] ?? ''),
            ],
            240,
            'Trenér vám sdílel video.'
        );
    }
    if ($kind === 'admin_gallery' && ($row['file_type'] ?? '') === 'video') {
        $templateKey = $role === 'coach' ? 'video_admin_coach_body' : 'video_admin_athlete_body';
        return pushRenderReminderTemplate(
            $templates[$templateKey],
            ['video_title' => (string)($row['title'] ?? '')],
            240,
            'Nové video od administrátora.'
        );
    }

    $name = trim((string)$row['title']);
    if ($name === '' || preg_match('//u', $name) !== 1) {
        throw new UnexpectedValueException('Push content title is invalid.');
    }
    $name = trim((string)preg_replace('/[\x00-\x1f\x7f]+/u', ' ', $name));
    if ($name === '') throw new UnexpectedValueException('Push content title is empty.');
    $prefix = match ($kind) {
        'survey' => match ($row['survey_type']) {
            'poll' => 'Nová anketa: ',
            'questionnaire' => 'Nový dotazník: ',
            default => throw new UnexpectedValueException('Invalid survey type.'),
        },
        'info_article' => 'Nový článek v Infokanálu: ',
        'admin_gallery' => 'Nový příspěvek v galerii: ',
        'coach_gallery' => 'Trenér sdílel soubor: ',
        default => throw new InvalidArgumentException('Invalid push content kind.'),
    };
    $limit = 240 - mb_strlen($prefix, 'UTF-8');
    if (mb_strlen($name, 'UTF-8') > $limit) {
        $name = mb_substr($name, 0, $limit - 1, 'UTF-8') . '…';
    }
    return $prefix . $name;
}

function notifyAthleteVideo(
    int $athleteId,
    int $coachId,
    string $fileName,
    PDO $pdo,
    int $videoId,
    ?array $templates = null
): void
{
    try {
        $coach = $pdo->prepare('SELECT name, username FROM coaches WHERE id = ?');
        $coach->execute([$coachId]);
        $coach = $coach->fetch();
        $coachName = $coach ? ((string)($coach['name'] ?: $coach['username'])) : 'Trenér';
        $video = $pdo->prepare(
            "SELECT vf.id, vf.original_name AS title, vf.visibility, vf.coach_id,
                    COALESCE(NULLIF(c.name, ''), c.username) AS coach_name
             FROM video_files vf
             JOIN coaches c ON c.id = vf.coach_id
             WHERE vf.id = ? AND vf.coach_id = ?"
        );
        $video->execute([$videoId, $coachId]);
        $video = $video->fetch(PDO::FETCH_ASSOC);
        $body = is_array($video)
            ? pushContentBody('coach_video', $video, $templates ?? pushReminderTemplateDefaults(), 'athlete')
            : 'Trener ' . $coachName . ' sdilel video "' . mb_substr($fileName, 0, 100) . '".';
        $pdo->prepare('INSERT INTO athlete_notifications (athlete_id, subject, body) VALUES (?, ?, ?)')
            ->execute([
                $athleteId,
                'Nove video',
                $body,
            ]);
    } catch (Throwable $e) {
        error_log('notifyAthleteVideo error: ' . get_class($e) . ': ' . $e->getMessage());
    }
}

function pushContentNotify(
    PDO $pdo,
    string $kind,
    int $id,
    array $excludeRoles = [],
    ?array $onlyRecipientIds = null,
    ?string $eventSuffix = null
): void
{
    try {
        if ($pdo->inTransaction()) throw new LogicException('Content push requires a committed event.');
        $row = pushContentLoad($pdo, $kind, $id);
        if ($row === null) return;
        $category = match ($kind) {
            'survey' => 'surveys',
            'info_article' => 'info_channel',
            'admin_gallery', 'coach_gallery', 'coach_video' => 'gallery',
            default => throw new InvalidArgumentException('Invalid push content kind.'),
        };
        $isVideo = $kind === 'coach_video' || ($kind === 'admin_gallery' && ($row['file_type'] ?? '') === 'video');
        $templates = $isVideo ? pushLoadReminderTemplates($pdo) : null;
        $queued = 0;
        foreach (array_diff(pushContentRoles($kind, $row), $excludeRoles) as $role) {
            $body = pushContentBody($kind, $row, $templates, $role);
            foreach (pushContentRecipients($pdo, $kind, $row, $role) as $ownerId) {
                if ($onlyRecipientIds !== null && !in_array($ownerId, $onlyRecipientIds, true)) {
                    continue;
                }
                try {
                    $queued += pushEnqueueNotification(
                        $pdo, $role, $ownerId, 'TrainerApp', $body,
                        pushContentTarget($kind, $role, $id, $row), 'content_' . $kind,
                        $category, 'content:' . $kind . ':' . $id . ($eventSuffix !== null ? ':' . $eventSuffix : '')
                    );
                } catch (Throwable $e) {
                    error_log('Content push recipient enqueue failed: ' . $kind . ' ' . get_class($e));
                }
            }
        }
        if ($queued > 0 && !pushDispatchAfterResponse($pdo)) {
            error_log('Content push remains queued; after-response dispatch is unavailable.');
        }
    } catch (Throwable $e) {
        error_log('Content push enqueue failed: ' . $kind . ' ' . get_class($e));
    }
}

function pushContentDeliveryAllowed(PDO $pdo, array $delivery): bool
{
    $types = [
        'content_survey' => ['survey', 'id'],
        'content_info_article' => ['info_article', 'article'],
        'content_admin_gallery' => ['admin_gallery', 'admin_file'],
        'content_coach_gallery' => ['coach_gallery', 'coach_file'],
        'content_coach_video' => ['coach_video', 'coach_video'],
    ];
    $type = (string)$delivery['notification_type'];
    if (!isset($types[$type])) return true;
    [$kind, $key] = $types[$type];
    $role = $delivery['coach_id'] !== null ? 'coach' : 'athlete';
    $url = (string)$delivery['target_url'];
    $query = parse_url($url, PHP_URL_QUERY);
    if (!is_string($query)) return false;
    parse_str($query, $parameters);
    $rawId = $parameters[$key]
        ?? ($kind === 'admin_gallery' ? ($parameters['admin_video'] ?? null) : null);
    if (!is_string($rawId) || !preg_match('/^[1-9][0-9]*$/D', $rawId)) return false;
    $id = (int)$rawId;
    $row = pushContentLoad($pdo, $kind, $id);
    if ($row === null) return false;
    if ($id < 1 || pushContentTarget($kind, $role, $id, $row) !== $url) return false;
    $subscriptionId = (int)($delivery['subscription_id'] ?? 0);
    if ($subscriptionId < 1) return false;
    return pushContentRecipients($pdo, $kind, $row, $role, $subscriptionId) !== [];
}
