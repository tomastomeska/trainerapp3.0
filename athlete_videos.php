<?php
// athlete_videos.php – videosekce pro prihlaseneho sportovce (prohlizeni)
require_once __DIR__ . '/includes/auth.php';
require_once __DIR__ . '/includes/functions.php';
require_once __DIR__ . '/includes/athlete_header.php';

requireAthleteLogin();
$athleteId = getCurrentAthleteId();
$pdo = getDB();

$athlete = $pdo->prepare('SELECT a.*, c.id AS coach_id FROM athletes a JOIN coaches c ON c.id = a.coach_id WHERE a.id = ?');
$athlete->execute([$athleteId]);
$athlete = $athlete->fetch();
if (!$athlete) {
    redirect(BASE_URL . '/athlete_dashboard.php');
}

$coachId = (int)$athlete['coach_id'];

$files = $pdo->prepare(
    "SELECT vf.*
     FROM video_files vf
     WHERE vf.coach_id = ?
      AND vf.archived_at IS NULL
       AND (
           vf.visibility = 'all_athletes'
           OR (
               vf.visibility = 'specific_athletes'
               AND EXISTS (
                   SELECT 1
                   FROM video_file_athletes vfa
                   WHERE vfa.file_id = vf.id
                     AND vfa.athlete_id = ?
               )
           )
       )
     ORDER BY vf.created_at DESC"
);
$files->execute([$coachId, $athleteId]);
$sharedFiles = $files->fetchAll();

$sharedFiles = array_values(array_filter($sharedFiles, static function (array $f) use ($coachId): bool {
    $relative = (string)($f['file_path'] ?? '');
    if ($relative === '') {
        return false;
    }

    $full = __DIR__ . '/uploads/movie/coach_' . $coachId . '/' . $relative;
    if (is_file($full)) {
        return true;
    }

    $legacy = __DIR__ . '/uploads/videos/coach_' . $coachId . '/' . $relative;
    return is_file($legacy);
}));

$adminVideoRecipientsEnabled = (bool)$pdo->query("SHOW TABLES LIKE 'admin_gallery_file_athletes'")->fetch();
$specificAdminVideoCondition = $adminVideoRecipientsEnabled
    ? "OR (
           agf.visibility = 'specific_athletes'
           AND EXISTS (
               SELECT 1
               FROM admin_gallery_file_athletes agfa
               WHERE agfa.file_id = agf.id
                 AND agfa.athlete_id = ?
           )
       )"
    : '';
$adminVideosStmt = $pdo->prepare(
    "SELECT agf.*
     FROM admin_gallery_files agf
     WHERE agf.file_type = 'video'
       AND (
           agf.visibility IN ('all_athletes', 'all_users')
           $specificAdminVideoCondition
       )
     ORDER BY agf.created_at DESC"
);
$adminVideosStmt->execute($adminVideoRecipientsEnabled ? [$athleteId] : []);
$adminVideos = array_values(array_filter($adminVideosStmt->fetchAll(), static function (array $file): bool {
    $filePath = (string)($file['file_path'] ?? '');
    return $filePath !== '' && is_file(__DIR__ . '/uploads/gallery/admin/' . $filePath);
}));
foreach ($adminVideos as &$adminVideo) {
    $adminVideo['_source'] = 'admin';
}
unset($adminVideo);
foreach ($sharedFiles as &$sharedFile) {
    $sharedFile['_source'] = 'coach';
}
unset($sharedFile);

$pdo->prepare(
    "UPDATE athlete_notifications
     SET read_at = COALESCE(read_at, NOW())
     WHERE athlete_id = ?
       AND read_at IS NULL
       AND subject = 'Nové video od administrátora'"
)->execute([$athleteId]);

function buildVideoSignature(array $files): string
{
    $parts = [];
    foreach ($files as $f) {
        $parts[] = implode('|', [
            (string)($f['id'] ?? ''),
            (string)($f['file_path'] ?? ''),
            (string)($f['created_at'] ?? ''),
            (string)($f['visibility'] ?? ''),
            (string)($f['title'] ?? ''),
            (string)($f['description'] ?? ''),
            (string)($f['_source'] ?? ''),
        ]);
    }
    return sha1(implode(';', $parts));
}

function renderAdminSharedVideosSection(array $adminVideos): string
{
    if ($adminVideos === []) {
        return '';
    }

    ob_start();
    ?>
<section class="card athlete-page-card mb-4">
    <div class="card-header d-flex align-items-center justify-content-between gap-2">
        <h2><i class="fas fa-user-shield me-2 text-warning"></i>Od administrátora</h2>
        <span class="badge rounded-pill text-bg-warning"><?= count($adminVideos) ?></span>
    </div>
    <div class="card-body p-2 p-md-3">
        <div class="row g-3">
            <?php foreach ($adminVideos as $video): ?>
            <?php
            $videoSrc = BASE_URL . '/uploads/gallery/admin/' . rawurlencode((string)$video['file_path']);
            $videoTitle = trim((string)($video['title'] ?? '')) ?: (string)$video['original_name'];
            ?>
            <div class="col-12 col-md-6" data-admin-video="<?= (int)$video['id'] ?>">
                <div class="card border-0 shadow-sm h-100">
                    <video controls playsinline preload="metadata" class="w-100 bg-dark rounded-top">
                        <source src="<?= h($videoSrc) ?>" type="<?= h((string)($video['mime_type'] ?: 'video/mp4')) ?>">
                        Váš prohlížeč nepodporuje přehrávání videa.
                    </video>
                    <div class="card-body">
                        <h3 class="h6 fw-semibold"><?= h($videoTitle) ?></h3>
                        <?php if (!empty($video['description'])): ?>
                        <div class="text-break" style="white-space:pre-wrap"><?= h((string)$video['description']) ?></div>
                        <?php endif; ?>
                        <div class="small text-muted mt-2"><?= date('d.m.Y', strtotime((string)$video['created_at'])) ?></div>
                    </div>
                </div>
            </div>
            <?php endforeach; ?>
        </div>
    </div>
</section>
<?php
    return (string)ob_get_clean();
}

function renderSharedVideosSection(array $sharedFiles): string
{
    ob_start();
    ?>
<section class="card athlete-page-card mb-4">
    <div class="card-header d-flex align-items-center justify-content-between gap-2">
        <h2><i class="fas fa-circle-play me-2 text-warning"></i>Od trenéra</h2>
        <?php if (!empty($sharedFiles)): ?><span class="badge rounded-pill text-bg-warning"><?= count($sharedFiles) ?></span><?php endif; ?>
    </div>
    <div class="card-body p-2 p-md-3">
    <?php if (empty($sharedFiles)): ?>
    <div class="alert alert-light border text-center py-4 mb-0">
        <i class="fas fa-video fa-2x text-muted mb-2 d-block"></i>
        <p class="text-muted mb-0">Zatím zde nejsou žádná sdílená videa.</p>
    </div>
    <?php else: ?>
<?php
    $first = $sharedFiles[0];
    $firstSrc = BASE_URL . '/video_stream.php?id=' . (int)$first['id'];
    $firstMime = (string)($first['mime_type'] ?: 'video/mp4');
?>
    <div class="video-player-shell card border-0 shadow-sm mx-auto mb-4">
        <div class="video-stage">
            <video id="athleteMainVideo" controls playsinline disablePictureInPicture controlsList="nodownload noplaybackrate" oncontextmenu="return false;" class="w-100" preload="metadata">
                <source id="athleteMainVideoSource" src="<?= h($firstSrc) ?>" type="<?= h($firstMime) ?>">
                Vas prohlizec nepodporuje prehravani videa.
            </video>
        </div>
        <div class="p-3 p-md-4 border-top">
            <div id="athleteMainVideoTitle" class="fw-semibold fs-5 text-break"><?= h($first['original_name']) ?></div>
            <div class="small text-muted mt-1" id="athleteMainVideoMeta">
                <?= date('d.m.Y', strtotime($first['created_at'])) ?>
                <?php if (!empty($first['description'])): ?>
                | <?= h(mb_strimwidth((string)$first['description'], 0, 150, '...')) ?>
                <?php endif; ?>
            </div>
        </div>
    </div>

    <div class="row g-3" id="athleteVideoPlaylist">
        <?php foreach ($sharedFiles as $idx => $f): ?>
        <?php
            $videoSrc = BASE_URL . '/video_stream.php?id=' . (int)$f['id'];
            $videoMime = (string)($f['mime_type'] ?: 'video/mp4');
            $meta = date('d.m.Y', strtotime($f['created_at']));
            if (!empty($f['description'])) {
                $meta .= ' | ' . mb_strimwidth((string)$f['description'], 0, 100, '...');
            }
        ?>
        <div class="col-12 col-sm-6 col-lg-4 col-xl-3">
            <button type="button"
                    class="video-playlist-item w-100 text-start<?= $idx === 0 ? ' is-active' : '' ?>"
                    data-video-select="1"
                    data-coach-video="<?= (int)$f['id'] ?>"
                    data-src="<?= h($videoSrc) ?>"
                    data-mime="<?= h($videoMime) ?>"
                    data-title="<?= h($f['original_name']) ?>"
                    data-meta="<?= h($meta) ?>">
                <div class="video-thumb-wrap position-relative overflow-hidden">
                    <video class="playlist-preview" preload="metadata" muted playsinline disablePictureInPicture controlsList="nodownload" oncontextmenu="return false;" data-preview>
                        <source src="<?= h($videoSrc) ?>" type="<?= h($videoMime) ?>">
                    </video>
                    <div class="video-overlay"><i class="fas fa-play-circle"></i></div>
                </div>
                <div class="p-2">
                    <div class="small fw-semibold text-truncate"><?= h($f['original_name']) ?></div>
                    <div class="text-muted" style="font-size:.72rem"><?= date('d.m.Y', strtotime($f['created_at'])) ?></div>
                </div>
            </button>
        </div>
        <?php endforeach; ?>
    </div>
    <?php endif; ?>
</div>
</section>
<?php
    return (string)ob_get_clean();
}

$sharedSignature = buildVideoSignature(array_merge($adminVideos, $sharedFiles));
$sharedHtml = renderAdminSharedVideosSection($adminVideos) . renderSharedVideosSection($sharedFiles);

if (isset($_GET['ajax']) && $_GET['ajax'] === '1') {
    header('Content-Type: application/json; charset=UTF-8');
    echo json_encode([
        'ok' => true,
        'signature' => $sharedSignature,
        'html' => $sharedHtml,
    ], JSON_UNESCAPED_UNICODE);
    exit;
}

renderAthleteHeader('Videa', false, true);
?>

<div id="athleteVideosSharedSection"><?= $sharedHtml ?></div>
<div class="alert alert-warning d-none" id="adminVideoFocusStatus" role="status">Toto video již není dostupné.</div>

<style>
.video-player-shell {
    max-width: 920px;
    border-radius: 14px;
    overflow: hidden;
}

.video-stage {
    background: radial-gradient(circle at 10% 10%, #2b3035 0, #121417 60%, #0b0c0e 100%);
    padding: 10px;
}

.video-stage video {
    border-radius: 10px;
    max-height: min(72vh, 620px);
    background: #000;
}

.video-playlist-item {
    border: 1px solid #d9dee5;
    border-radius: 12px;
    overflow: hidden;
    background: #fff;
    padding: 0;
    transition: transform .15s, box-shadow .15s, border-color .15s;
}

.video-playlist-item:hover {
    transform: translateY(-2px);
    box-shadow: 0 .4rem .9rem rgba(0,0,0,.12);
    border-color: #e8c34f;
}

.video-playlist-item.is-active {
    border-color: #efd477;
    background: #fffbeb;
    box-shadow: 0 .35rem .9rem rgba(120,90,0,.14);
}

.video-playlist-item:focus-visible {
    outline: 3px solid rgba(232,195,79,.55);
    outline-offset: 2px;
}

.video-thumb-wrap video {
    width: 100%;
    height: 130px;
    object-fit: cover;
    display: block;
    transition: transform .25s ease;
}
.video-playlist-item:hover .video-thumb-wrap video { transform: scale(1.04); }

.video-overlay {
    position: absolute;
    inset: 0;
    display: flex;
    align-items: center;
    justify-content: center;
    color: rgba(255,255,255,.92);
    font-size: 2rem;
    background: linear-gradient(180deg, rgba(0,0,0,.08) 0%, rgba(0,0,0,.42) 100%);
    pointer-events: none;
}

@media (max-width: 576px) {
    .video-stage { padding: 6px; }
    .video-stage video { border-radius: 8px; }
}
</style>

<script>
let videoSignature = <?= json_encode($sharedSignature) ?>;

document.addEventListener('DOMContentLoaded', function () {
    const params = new URLSearchParams(window.location.search);
    const adminVideoId = params.get('admin_video');
    if (/^[1-9]\d*$/.test(adminVideoId || '')) {
        const adminVideo = document.querySelector(`[data-admin-video="${adminVideoId}"]`);
        if (adminVideo) {
            adminVideo.scrollIntoView({ behavior: 'smooth', block: 'center' });
        } else {
            document.getElementById('adminVideoFocusStatus')?.classList.remove('d-none');
        }
    }

    const coachVideoId = params.get('coach_video');
    if (/^[1-9]\d*$/.test(coachVideoId || '')) {
        const coachVideoButton = document.querySelector(`[data-coach-video="${coachVideoId}"]`);
        if (coachVideoButton) {
            coachVideoButton.scrollIntoView({ behavior: 'smooth', block: 'center' });
            selectPlaylistVideo(coachVideoButton);
        } else {
            document.getElementById('adminVideoFocusStatus')?.classList.remove('d-none');
        }
    }
});

function selectPlaylistVideo(button) {
    if (!button) return;

    const section = document.getElementById('athleteVideosSharedSection');
    const player = section?.querySelector('#athleteMainVideo');
    const source = section?.querySelector('#athleteMainVideoSource');
    const title = section?.querySelector('#athleteMainVideoTitle');
    const meta = section?.querySelector('#athleteMainVideoMeta');
    if (!player || !source || !title || !meta) return;

    const src = button.dataset.src || '';
    const mime = button.dataset.mime || 'video/mp4';
    const label = button.dataset.title || 'Video';
    const metaText = button.dataset.meta || '';
    if (!src) return;

    section.querySelectorAll('.video-playlist-item.is-active').forEach(function (item) {
        item.classList.remove('is-active');
    });
    button.classList.add('is-active');

    source.src = src;
    source.type = mime;
    title.textContent = label;
    meta.textContent = metaText;
    player.load();

    const playPromise = player.play();
    if (playPromise && typeof playPromise.then === 'function') {
        playPromise.catch(function () {});
    }
}

document.addEventListener('click', function (e) {
    const button = e.target.closest('[data-video-select="1"]');
    if (!button) return;
    selectPlaylistVideo(button);
});

(function () {
    const isHoverDevice = window.matchMedia('(hover: hover)').matches;
    if (!isHoverDevice) return;

    document.addEventListener('mouseenter', function (e) {
        const card = e.target.closest('.video-playlist-item');
        if (!card) return;
        const video = card.querySelector('[data-preview]');
        if (!video) return;

        video.currentTime = 0;
        const p = video.play();
        if (p && typeof p.then === 'function') p.catch(function () {});

        setTimeout(function () {
            if (!video.paused) {
                video.pause();
                video.currentTime = 0;
            }
        }, 2500);
    }, true);

    document.addEventListener('mouseleave', function (e) {
        const card = e.target.closest('.video-playlist-item');
        if (!card) return;
        const video = card.querySelector('[data-preview]');
        if (!video) return;

        video.pause();
        video.currentTime = 0;
    }, true);
})();

async function pollAthleteVideos() {
    try {
        const response = await fetch('<?= BASE_URL ?>/athlete_videos.php?ajax=1&t=' + Date.now(), {
            method: 'GET',
            credentials: 'same-origin',
            cache: 'no-store',
            headers: { 'X-Requested-With': 'XMLHttpRequest' },
        });
        if (!response.ok) return;

        const data = await response.json();
        if (!data || !data.ok || !data.signature) return;

        if (data.signature !== videoSignature) {
            const section = document.getElementById('athleteVideosSharedSection');
            if (!section) return;
            section.innerHTML = data.html || '';
            videoSignature = data.signature;
        }
    } catch (e) {
        // Silent fail; next poll retries.
    }
}

setInterval(pollAthleteVideos, 10000);
</script>

<?php renderAthleteFooter(); ?>
