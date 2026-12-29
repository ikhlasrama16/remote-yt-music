<?php

declare(strict_types=1);

require_once __DIR__ . '/app/Bootstrap.php';

use App\Bootstrap;
use App\Database;
use App\NetworkHelper;
use App\QueueEngine;
use App\YtmBridge;

$baseDir = Bootstrap::baseDir();
$db = new Database($baseDir);
$ytm = new YtmBridge($baseDir);
$queue = new QueueEngine($db, $ytm);

$action = (string)($_GET['action'] ?? '');
$method = strtoupper((string)($_SERVER['REQUEST_METHOD'] ?? 'GET'));
$clientIp = Bootstrap::clientIp();

function requireHost(Database $db): void
{
    if (!Bootstrap::isHostAuthorized($db)) {
        Bootstrap::jsonResponse([
            'ok' => false,
            'error' => 'Akses khusus Host PC (buka dari localhost atau masukkan Host PIN).',
        ], 403);
    }
}

function requirePost(string $method): void
{
    if ($method !== 'POST') {
        Bootstrap::jsonResponse(['ok' => false, 'error' => 'Method not allowed'], 405);
    }
}

function activeVideoIdMap(Database $db): array
{
    $rows = $db->pdo()->query("SELECT video_id, status FROM queue_items WHERE status IN ('playing', 'pending')")->fetchAll();
    $map = [];
    foreach ($rows as $r) {
        $map[(string)$r['video_id']] = (string)$r['status'];
    }
    return $map;
}

function annotateQueueStatus(array $items, array $activeMap, ?QueueEngine $queue = null): array
{
    $bannedSets = $queue ? $queue->loadBannedSets() : ['video_ids' => [], 'song_keys' => []];
    foreach ($items as &$item) {
        $vid = (string)($item['videoId'] ?? $item['video_id'] ?? '');
        $title = (string)($item['title'] ?? '');
        $artist = (string)($item['artist'] ?? '');
        $status = $vid !== '' ? ($activeMap[$vid] ?? null) : null;
        if ($status === null && $vid !== '') {
            $banKey = QueueEngine::buildBanKey($title, $artist);
            if (isset($bannedSets['video_ids'][$vid]) || ($banKey !== '' && isset($bannedSets['song_keys'][$banKey]))) {
                $status = 'banned';
            }
        }
        $item['queue_status'] = $status;
    }
    unset($item);
    return $items;
}

function resolveDetectedDeviceName(Database $db, YtmBridge $ytm, string $clientIp, array $server): string
{
    $hostAlias = NetworkHelper::getHostname($db->getRawSetting('mdns_hostname', NetworkHelper::DEFAULT_HOSTNAME));
    if ($clientIp === '' || NetworkHelper::isOwnHostIp($clientIp)) {
        return $hostAlias;
    }

    $uaLabel = NetworkHelper::parseDeviceLabelFromHeaders($server);
    $cached = $db->getClientDevice($clientIp);
    $now = time();

    $lanName = $cached ? (string)$cached['lan_name'] : '';
    $resolvedAt = $cached ? (int)$cached['resolved_at'] : 0;
    $ttl = $lanName !== '' ? 1800 : 180;
    $needProbe = ($cached === null) || (($now - $resolvedAt) >= $ttl);

    if ($needProbe) {
        $probe = $ytm->resolveDeviceName($clientIp);
        if ($probe !== null) {
            $lanName = (string)($probe['name'] ?? '');
            $resolvedAt = $now;
        } elseif ($cached === null) {
            // Avoid retrying on every 2.2s poll if Node service is temporarily offline.
            $resolvedAt = $now - 150;
        }
    }

    if ($uaLabel === 'Device' && $cached !== null && !empty($cached['ua_label']) && $cached['ua_label'] !== 'Device') {
        $uaLabel = (string)$cached['ua_label'];
    }

    $display = NetworkHelper::composeDeviceDisplayName($clientIp, $lanName, $uaLabel, $hostAlias);
    $prevDisp = $cached ? (string)$cached['display_name'] : '';
    $prevUa = $cached ? (string)$cached['ua_label'] : '';
    if ($needProbe || $display !== $prevDisp || $uaLabel !== $prevUa) {
        $db->upsertClientDevice($clientIp, $lanName, $uaLabel, $display, $resolvedAt);
    }

    return $display;
}

function resolveActorName(Database $db, YtmBridge $ytm, string $rawInput, string $clientIp, array $server, bool $isHostAction = false): string
{
    $clean = Bootstrap::cleanText($rawInput, 32);
    if ($clean !== '' && strcasecmp($clean, 'Teman') !== 0) {
        return $clean;
    }
    if ($isHostAction && ($clientIp === '' || NetworkHelper::isLocalhostIp($clientIp))) {
        return 'Host';
    }
    return resolveDetectedDeviceName($db, $ytm, $clientIp, $server);
}

try {
    switch ($action) {
        case 'state': {
                $settings = $db->getSettings();
                $snapshot = $queue->getQueueSnapshot($clientIp, true);
                $health = $ytm->getHealth();
                $remCooldown = $db->getRemainingCooldownMs(
                    $clientIp,
                    $settings['cooldown_seconds'],
                    $settings['cooldown_scope']
                );
                $ps = $snapshot['player_state'] ?? [];
                $hbAgeMs = ((int)($ps['server_now_ms'] ?? 0)) - ((int)($ps['host_heartbeat_ms'] ?? 0));
                $hostOnline = ((int)($ps['host_heartbeat_ms'] ?? 0) > 0) && $hbAgeMs >= 0 && $hbAgeMs < 9000;

                $detectedDevice = resolveDetectedDeviceName($db, $ytm, $clientIp, $_SERVER);

                Bootstrap::jsonResponse([
                    'ok' => true,
                    'client_ip' => $clientIp,
                    'detected_device_name' => $detectedDevice,
                    'is_host' => Bootstrap::isHostAuthorized($db),
                    'host_online' => $hostOnline,
                    'ai_enabled' => $queue->groqClient()->isConfigured(),
                    'ai_model' => $queue->groqClient()->model(),
                    'service' => $health ?? ['ok' => false, 'innertube_ready' => false],
                    'settings' => $settings,
                    'remaining_cooldown_ms' => $remCooldown,
                    'queue' => $snapshot,
                    'recent_logs' => $db->getRecentLogs(15),
                ]);
            }

        case 'search': {
                $q = trim((string)($_GET['q'] ?? ''));
                $type = strtolower(trim((string)($_GET['type'] ?? 'song')));
                if (!in_array($type, ['song', 'video', 'playlist', 'lyrics', 'ai', 'all'], true)) {
                    $type = 'song';
                }
                $limit = max(5, min(30, (int)($_GET['limit'] ?? 20)));

                if ($q === '') {
                    Bootstrap::jsonResponse(['ok' => true, 'mode' => 'empty', 'items' => []]);
                }

                $parsed = QueueEngine::parseYouTubeInput($q);
                $activeMap = activeVideoIdMap($db);

                if ($type === 'ai' && $parsed['kind'] === 'search') {
                    $aiLimit = max(5, min(10, $limit));
                    $cacheKey = 'ai_dj:v1:' . md5(strtolower($q)) . ':' . $aiLimit;
                    $cachedAi = $db->getCachedApi($cacheKey);
                    if ($cachedAi === null) {
                        $tasteInsights = $queue->tasteEngine()->getInsights($queue->tasteEngine()->buildProfile(), 6);
                        $bannedRows = $queue->listBannedSongs();
                        $bannedTitles = array_map(
                            static fn(array $b): string => trim((string)($b['title'] ?? '')) . (!empty($b['artist']) ? (' - ' . $b['artist']) : ''),
                            array_slice($bannedRows, 0, 10)
                        );
                        $localHour = (int)gmdate('G', time() + 420 * 60);
                        $aiRes = $queue->groqClient()->suggestFromPrompt($q, $tasteInsights, $bannedTitles, $aiLimit, $localHour);
                        $resolved = $ytm->resolveTracks($aiRes['tracks']);
                        $cachedAi = [
                            'ai_mode' => $aiRes['mode'],
                            'summary' => $aiRes['summary'],
                            'items' => $resolved['items'] ?? [],
                        ];
                        if (!empty($cachedAi['items'])) {
                            $db->putCachedApi($cacheKey, $cachedAi, 600);
                        }
                    }

                    Bootstrap::jsonResponse([
                        'ok' => true,
                        'mode' => 'ai_dj',
                        'type' => 'ai',
                        'ai_mode' => $cachedAi['ai_mode'] ?? 'mood',
                        'summary' => $cachedAi['summary'] ?? '',
                        'items' => annotateQueueStatus($cachedAi['items'] ?? [], $activeMap, $queue),
                    ]);
                }

                if ($parsed['kind'] === 'playlist') {
                    $plId = (string)$parsed['playlist_id'];
                    $cacheKey = 'playlist:' . $plId;
                    $plData = $db->getCachedApi($cacheKey);
                    if ($plData === null) {
                        $plData = $ytm->getPlaylist($plId, 50);
                        if (!empty($plData['items'])) {
                            $db->putCachedApi($cacheKey, $plData, 600);
                        }
                    }
                    Bootstrap::jsonResponse([
                        'ok' => true,
                        'mode' => 'url_playlist',
                        'playlist' => [
                            'playlistId' => $plId,
                            'title' => $plData['title'] ?? $plId,
                            'author' => $plData['author'] ?? '',
                            'thumbnail' => $plData['thumbnail'] ?? '',
                            'trackCount' => count($plData['items'] ?? []),
                            'items' => annotateQueueStatus($plData['items'] ?? [], $activeMap, $queue),
                        ],
                    ]);
                }

                if ($parsed['kind'] === 'video') {
                    $vid = (string)$parsed['video_id'];
                    $cacheKey = 'track:' . $vid;
                    $trData = $db->getCachedApi($cacheKey);
                    if ($trData === null) {
                        $trData = $ytm->getTrackInfo($vid);
                        if (!empty($trData['track'])) {
                            $db->putCachedApi($cacheKey, $trData, 900);
                        }
                    }
                    $track = $trData['track'] ?? [
                        'videoId' => $vid,
                        'title' => 'YouTube Track (' . $vid . ')',
                        'artist' => '',
                        'durationText' => '',
                        'durationSec' => 0,
                        'thumbnail' => 'https://i.ytimg.com/vi/' . $vid . '/hqdefault.jpg',
                    ];
                    $annotated = annotateQueueStatus([$track], $activeMap, $queue);
                    $track = $annotated[0];

                    Bootstrap::jsonResponse([
                        'ok' => true,
                        'mode' => 'url_video',
                        'track' => $track,
                        'playlist_id' => $parsed['playlist_id'] ?? '',
                    ]);
                }

                $cacheKey = 'search:' . $type . ':v1:' . md5(strtolower($q)) . ':' . $limit;
                $res = $db->getCachedApi($cacheKey);
                if ($res === null) {
                    $res = $type === 'lyrics'
                        ? $ytm->searchByLyrics($q, $limit)
                        : $ytm->search($q, $type, $limit);
                    if (!empty($res['items'])) {
                        $db->putCachedApi($cacheKey, $res, 300);
                    }
                }

                Bootstrap::jsonResponse([
                    'ok' => true,
                    'mode' => 'search',
                    'type' => $type,
                    'items' => annotateQueueStatus($res['items'] ?? [], $activeMap, $queue),
                ]);
            }

        case 'explore': {
                $mood = strtolower(trim((string)($_GET['mood'] ?? 'for_you')));
                if (!preg_match('/^[a-z0-9_]{2,24}$/', $mood)) {
                    $mood = 'for_you';
                }
                $refresh = !empty($_GET['refresh']);
                $seedVids = $mood === 'for_you' ? $queue->getExploreSeedVideoIds() : [];
                $cacheKey = 'explore:v2:' . $mood . ':' . md5(implode(',', $seedVids));

                $res = !$refresh ? $db->getCachedApi($cacheKey) : null;
                if ($res === null) {
                    $res = $ytm->explore($seedVids, $mood);
                    if (!empty($res['sections'])) {
                        $db->putCachedApi($cacheKey, $res, 300);
                    }
                }

                $activeMap = activeVideoIdMap($db);
                $sections = $res['sections'] ?? [];
                $tasteProfile = ($mood === 'for_you') ? $queue->tasteEngine()->buildProfile() : null;
                foreach ($sections as &$sec) {
                    $secItems = $sec['items'] ?? [];
                    if ($tasteProfile !== null && !empty($secItems)) {
                        $hasSongs = false;
                        foreach ($secItems as $it) {
                            if (!empty($it['videoId'])) {
                                $hasSongs = true;
                                break;
                            }
                        }
                        if ($hasSongs) {
                            $secItems = $queue->tasteEngine()->rankCandidates($secItems, $tasteProfile, [
                                'mode' => 'explore',
                                'limit' => count($secItems),
                            ]);
                        }
                    }
                    $sec['items'] = annotateQueueStatus($secItems, $activeMap, $queue);
                }
                unset($sec);

                Bootstrap::jsonResponse([
                    'ok' => true,
                    'mood' => $res['mood'] ?? $mood,
                    'seeds' => $seedVids,
                    'sections' => $sections,
                ]);
            }

        case 'taste_profile': {
                $profile = $queue->tasteEngine()->buildProfile();
                Bootstrap::jsonResponse([
                    'ok' => true,
                    'profile' => $queue->tasteEngine()->getInsights($profile, 10),
                ]);
            }

        case 'inspect_playlist': {
                $rawId = trim((string)($_GET['id'] ?? $_GET['url'] ?? ''));
                $parsed = QueueEngine::parseYouTubeInput($rawId);
                $plId = $parsed['kind'] === 'playlist'
                    ? (string)$parsed['playlist_id']
                    : ($parsed['playlist_id'] ?? $rawId);

                if (!Bootstrap::isValidPlaylistId($plId)) {
                    Bootstrap::jsonResponse(['ok' => false, 'error' => 'Playlist ID atau link tidak valid.'], 400);
                }

                $cacheKey = 'playlist:' . $plId;
                $plData = $db->getCachedApi($cacheKey);
                if ($plData === null) {
                    $plData = $ytm->getPlaylist($plId, 50);
                    if (!empty($plData['items'])) {
                        $db->putCachedApi($cacheKey, $plData, 600);
                    }
                }

                $activeMap = activeVideoIdMap($db);
                Bootstrap::jsonResponse([
                    'ok' => true,
                    'playlistId' => $plId,
                    'title' => $plData['title'] ?? $plId,
                    'author' => $plData['author'] ?? '',
                    'thumbnail' => $plData['thumbnail'] ?? '',
                    'items' => annotateQueueStatus($plData['items'] ?? [], $activeMap, $queue),
                ]);
            }

        case 'enqueue_track': {
                requirePost($method);
                $in = Bootstrap::jsonInput();
                $isHost = Bootstrap::isHostAuthorized($db);
                $actorName = resolveActorName($db, $ytm, (string)($in['client_name'] ?? ''), $clientIp, $_SERVER);

                $videoId = trim((string)($in['video_id'] ?? $in['videoId'] ?? ''));
                $rawUrl = trim((string)($in['url'] ?? ''));
                if ($videoId === '' && $rawUrl !== '') {
                    $parsed = QueueEngine::parseYouTubeInput($rawUrl);
                    if ($parsed['kind'] === 'playlist') {
                        Bootstrap::jsonResponse(['ok' => false, 'error' => 'Link ini adalah playlist, gunakan import playlist.'], 400);
                    }
                    if ($parsed['kind'] !== 'video') {
                        Bootstrap::jsonResponse(['ok' => false, 'error' => 'Link YouTube tidak dikenali.'], 400);
                    }
                    $videoId = (string)$parsed['video_id'];
                }

                if (!Bootstrap::isValidVideoId($videoId)) {
                    Bootstrap::jsonResponse(['ok' => false, 'error' => 'Video ID YouTube tidak valid.'], 400);
                }

                $title = trim((string)($in['title'] ?? ''));
                $artist = trim((string)($in['artist'] ?? ''));
                $album = trim((string)($in['album'] ?? ''));
                $durationText = trim((string)($in['duration_text'] ?? $in['durationText'] ?? ''));
                $durationSec = (int)($in['duration_sec'] ?? $in['durationSec'] ?? 0);
                $thumbnail = trim((string)($in['thumbnail'] ?? $in['thumbnail_url'] ?? ''));

                if ($title === '') {
                    $info = $ytm->getTrackInfo($videoId);
                    $tr = $info['track'] ?? [];
                    $title = (string)($tr['title'] ?? 'YouTube Track');
                    $artist = (string)($tr['artist'] ?? '');
                    $album = (string)($tr['album'] ?? '');
                    $durationText = (string)($tr['durationText'] ?? '');
                    $durationSec = (int)($tr['durationSec'] ?? 0);
                    $thumbnail = (string)($tr['thumbnail'] ?? '');
                }

                $res = $queue->enqueueTrack([
                    'videoId' => $videoId,
                    'title' => $title,
                    'artist' => $artist,
                    'album' => $album,
                    'durationText' => $durationText,
                    'durationSec' => $durationSec,
                    'thumbnail' => $thumbnail,
                ], 'request', $actorName, $clientIp, !$isHost);

                $settings = $db->getSettings();
                if ($settings['pear_enabled']) {
                    $ytm->pushToPearDesktop($settings['pear_api_url'], $videoId);
                }

                Bootstrap::jsonResponse([
                    'ok' => true,
                    'promoted' => $res['promoted'],
                    'item' => $res['item'],
                    'queue' => $queue->getQueueSnapshot($clientIp, true),
                ]);
            }

        case 'enqueue_playlist': {
                requirePost($method);
                $in = Bootstrap::jsonInput();
                $isHost = Bootstrap::isHostAuthorized($db);
                $actorName = resolveActorName($db, $ytm, (string)($in['client_name'] ?? ''), $clientIp, $_SERVER);

                $raw = trim((string)($in['playlist_id'] ?? $in['url'] ?? ''));
                $parsed = QueueEngine::parseYouTubeInput($raw);
                $plId = $parsed['kind'] === 'playlist'
                    ? (string)$parsed['playlist_id']
                    : ($parsed['playlist_id'] ?? $raw);

                $selectedIds = is_array($in['video_ids'] ?? null) ? array_values(array_filter(array_map('strval', $in['video_ids']))) : [];

                $res = $queue->enqueuePlaylist($plId, $selectedIds, $actorName, $clientIp, $isHost);
                Bootstrap::jsonResponse(array_merge([
                    'ok' => true,
                    'queue' => $queue->getQueueSnapshot($clientIp, true),
                ], $res));
            }

        case 'vote_skip': {
                requirePost($method);
                $in = Bootstrap::jsonInput();
                $actorName = resolveActorName($db, $ytm, (string)($in['client_name'] ?? ''), $clientIp, $_SERVER);
                $isHost = Bootstrap::isHostAuthorized($db);
                $settings = $db->getSettings();
                $state = $db->getPlayerState();
                $currentId = $state['current_queue_id'];

                if ($currentId === null) {
                    Bootstrap::jsonResponse(['ok' => false, 'error' => 'Tidak ada lagu yang sedang diputar.'], 400);
                }

                $pdo = $db->pdo();
                if ($isHost || $settings['allow_guest_skip']) {
                    $next = $queue->advanceNext(true, 'skipped', $currentId);
                    $db->logActivity($actorName, $clientIp, 'skip', $next ? ('Lanjut ke ' . $next['title']) : 'Antrean selesai');
                    Bootstrap::jsonResponse([
                        'ok' => true,
                        'skipped' => true,
                        'queue' => $queue->getQueueSnapshot($clientIp, true),
                    ]);
                }

                $pdo->prepare('INSERT OR IGNORE INTO vote_skips (queue_item_id, client_ip, created_at) VALUES (:qid, :ip, :at)')
                    ->execute([':qid' => $currentId, ':ip' => $clientIp, ':at' => date('c')]);

                $vStmt = $pdo->prepare('SELECT COUNT(*) FROM vote_skips WHERE queue_item_id = :qid');
                $vStmt->execute([':qid' => $currentId]);
                $count = (int)$vStmt->fetchColumn();

                $skipped = false;
                if ($count >= $settings['vote_skip_threshold']) {
                    $queue->advanceNext(true, 'skipped', $currentId);
                    $skipped = true;
                    $db->logActivity($actorName, $clientIp, 'skip', 'Vote skip tercapai (' . $count . ' suara)');
                } else {
                    $db->logActivity($actorName, $clientIp, 'vote_skip', 'Vote skip (' . $count . '/' . $settings['vote_skip_threshold'] . ')');
                }

                Bootstrap::jsonResponse([
                    'ok' => true,
                    'skipped' => $skipped,
                    'vote_count' => $count,
                    'threshold' => $settings['vote_skip_threshold'],
                    'queue' => $queue->getQueueSnapshot($clientIp, true),
                ]);
            }

        case 'guest_playback': {
                requirePost($method);
                $isHost = Bootstrap::isHostAuthorized($db);
                $settings = $db->getSettings();
                if (!$isHost && !$settings['allow_guest_controls']) {
                    Bootstrap::jsonResponse(['ok' => false, 'error' => 'Kontrol play/pause khusus Host PC.'], 403);
                }

                $in = Bootstrap::jsonInput();
                $op = (string)($in['op'] ?? '');
                $actorName = resolveActorName($db, $ytm, (string)($in['client_name'] ?? ''), $clientIp, $_SERVER);

                if ($op === 'next') {
                    $state = $db->getPlayerState();
                    $queue->advanceNext(true, 'skipped', $state['current_queue_id']);
                    $db->logActivity($actorName, $clientIp, 'skip', 'Skip lagu');
                } elseif ($op === 'prev') {
                    $queue->playPrevious();
                    $db->logActivity($actorName, $clientIp, 'prev', 'Lagu sebelumnya');
                } elseif ($op === 'toggle') {
                    $state = $db->getPlayerState();
                    $newPlaying = $state['is_playing'] ? 0 : 1;
                    $nowMs = (int)floor(microtime(true) * 1000);
                    $db->pdo()->prepare('
                    UPDATE player_state
                    SET is_playing = :p, updated_at_ms = :ms, command_seq = command_seq + 1, last_command = :cmd
                    WHERE id = 1
                ')->execute([
                        ':p' => $newPlaying,
                        ':ms' => $nowMs,
                        ':cmd' => $newPlaying ? 'play' : 'pause',
                    ]);
                    $db->logActivity($actorName, $clientIp, 'toggle', $newPlaying ? 'Play' : 'Pause');
                } else {
                    Bootstrap::jsonResponse(['ok' => false, 'error' => 'Operasi tidak dikenal.'], 400);
                }

                Bootstrap::jsonResponse(['ok' => true, 'queue' => $queue->getQueueSnapshot($clientIp, true)]);
            }

        case 'host_auth': {
                requirePost($method);
                $in = Bootstrap::jsonInput();
                $pin = (string)($in['pin'] ?? '');
                $hash = $db->getRawSetting('host_pin_hash', '');

                if ($hash === '' || !password_verify($pin, $hash)) {
                    Bootstrap::jsonResponse(['ok' => false, 'error' => 'PIN Host salah.'], 403);
                }

                setcookie('rytm_host_pin', $pin, [
                    'expires' => time() + 86400 * 7,
                    'path' => '/',
                    'httponly' => true,
                    'samesite' => 'Lax',
                ]);

                Bootstrap::jsonResponse(['ok' => true]);
            }

        case 'host_info': {
                requireHost($db);
                $db->touchHostHeartbeat();
                $settings = $db->getSettings();
                try {
                    $health = $ytm->ensureRunning((string)($settings['mdns_hostname'] ?? NetworkHelper::DEFAULT_HOSTNAME));
                } catch (\Throwable) {
                    $health = $ytm->getHealth();
                }
                Bootstrap::jsonResponse([
                    'ok' => true,
                    'lan_urls' => NetworkHelper::getLanUrls('/remote-yt-music/', (string)($settings['mdns_hostname'] ?? NetworkHelper::DEFAULT_HOSTNAME)),
                    'ai_enabled' => $queue->groqClient()->isConfigured(),
                    'ai_model' => $queue->groqClient()->model(),
                    'service' => $health ?? ['ok' => false, 'innertube_ready' => false],
                    'settings' => $settings,
                    'queue' => $queue->getQueueSnapshot($clientIp, true),
                    'banned_songs' => $queue->listBannedSongs(),
                    'recent_logs' => $db->getRecentLogs(25),
                ]);
            }

        case 'player_sync': {
                requireHost($db);
                requirePost($method);
                $in = Bootstrap::jsonInput();
                $queueId = isset($in['queue_id']) ? (int)$in['queue_id'] : 0;
                $isPlaying = !empty($in['is_playing']) ? 1 : 0;
                $playbackTime = max(0.0, (float)($in['playback_time'] ?? 0));
                $durationSec = max(0, (int)($in['duration_sec'] ?? 0));

                $db->touchHostHeartbeat();
                $state = $db->getPlayerState();
                if ($queueId > 0 && $state['current_queue_id'] === $queueId) {
                    $nowMs = (int)floor(microtime(true) * 1000);
                    $db->pdo()->prepare('
                    UPDATE player_state
                    SET is_playing = :p, playback_time = :t, updated_at_ms = :ms
                    WHERE id = 1
                ')->execute([
                        ':p' => $isPlaying,
                        ':t' => $playbackTime,
                        ':ms' => $nowMs,
                    ]);
                    if ($durationSec > 0) {
                        $mins = intdiv($durationSec, 60);
                        $secs = $durationSec % 60;
                        $durText = $mins . ':' . ($secs < 10 ? '0' : '') . $secs;
                        $db->pdo()->prepare('
                        UPDATE queue_items
                        SET duration_sec = :dsec,
                            duration_text = CASE WHEN duration_text = "" THEN :dtxt ELSE duration_text END
                        WHERE id = :id AND duration_sec = 0
                    ')->execute([
                            ':dsec' => $durationSec,
                            ':dtxt' => $durText,
                            ':id' => $queueId,
                        ]);
                    }
                }

                Bootstrap::jsonResponse([
                    'ok' => true,
                    'queue' => $queue->getQueueSnapshot($clientIp, true),
                ]);
            }

        case 'player_next': {
                requireHost($db);
                requirePost($method);
                $in = Bootstrap::jsonInput();
                $expectedId = isset($in['expected_queue_id']) ? (int)$in['expected_queue_id'] : null;
                $fromEnd = !empty($in['from_natural_end']);
                $next = $queue->advanceNext(true, $fromEnd ? 'played' : 'skipped', $expectedId, $fromEnd);

                Bootstrap::jsonResponse([
                    'ok' => true,
                    'next' => $next,
                    'queue' => $queue->getQueueSnapshot($clientIp, true),
                ]);
            }

        case 'player_prev': {
                requireHost($db);
                requirePost($method);
                $prev = $queue->playPrevious();
                Bootstrap::jsonResponse([
                    'ok' => true,
                    'prev' => $prev,
                    'queue' => $queue->getQueueSnapshot($clientIp, true),
                ]);
            }

        case 'player_toggle': {
                requireHost($db);
                requirePost($method);
                $in = Bootstrap::jsonInput();
                $state = $db->getPlayerState();
                $newPlaying = array_key_exists('is_playing', $in)
                    ? (!empty($in['is_playing']) ? 1 : 0)
                    : ($state['is_playing'] ? 0 : 1);

                $nowMs = (int)floor(microtime(true) * 1000);
                $db->pdo()->prepare('
                UPDATE player_state
                SET is_playing = :p, updated_at_ms = :ms, command_seq = command_seq + 1, last_command = :cmd
                WHERE id = 1
            ')->execute([
                    ':p' => $newPlaying,
                    ':ms' => $nowMs,
                    ':cmd' => $newPlaying ? 'play' : 'pause',
                ]);

                Bootstrap::jsonResponse([
                    'ok' => true,
                    'queue' => $queue->getQueueSnapshot($clientIp, false),
                ]);
            }

        case 'player_seek': {
                requireHost($db);
                requirePost($method);
                $in = Bootstrap::jsonInput();
                $time = max(0.0, (float)($in['playback_time'] ?? 0));
                $nowMs = (int)floor(microtime(true) * 1000);

                $db->pdo()->prepare('
                UPDATE player_state
                SET playback_time = :t, updated_at_ms = :ms, command_seq = command_seq + 1, last_command = "seek"
                WHERE id = 1
            ')->execute([':t' => $time, ':ms' => $nowMs]);

                Bootstrap::jsonResponse([
                    'ok' => true,
                    'queue' => $queue->getQueueSnapshot($clientIp, false),
                ]);
            }

        case 'player_error': {
                requireHost($db);
                requirePost($method);
                $in = Bootstrap::jsonInput();
                $queueId = (int)($in['queue_id'] ?? 0);
                $errorCode = (int)($in['error_code'] ?? 0);
                $note = (string)($in['note'] ?? '');

                $res = $queue->handlePlaybackError($queueId, $errorCode, $note);
                Bootstrap::jsonResponse(array_merge([
                    'ok' => true,
                    'queue' => $queue->getQueueSnapshot($clientIp, true),
                ], $res));
            }

        case 'queue_play_now': {
                requireHost($db);
                requirePost($method);
                $in = Bootstrap::jsonInput();
                $id = (int)($in['id'] ?? 0);
                $item = $queue->playSpecific($id);
                Bootstrap::jsonResponse([
                    'ok' => true,
                    'item' => $item,
                    'queue' => $queue->getQueueSnapshot($clientIp, false),
                ]);
            }

        case 'queue_move_next': {
                requireHost($db);
                requirePost($method);
                $in = Bootstrap::jsonInput();
                $id = (int)($in['id'] ?? 0);
                $queue->moveToNext($id);
                Bootstrap::jsonResponse([
                    'ok' => true,
                    'queue' => $queue->getQueueSnapshot($clientIp, false),
                ]);
            }

        case 'queue_reorder': {
                requirePost($method);
                $isHost = Bootstrap::isHostAuthorized($db);
                $settings = $db->getSettings();
                if (!$isHost && !$settings['allow_guest_reorder']) {
                    Bootstrap::jsonResponse(['ok' => false, 'error' => 'Pengaturan urutan antrean khusus Host PC.'], 403);
                }

                $in = Bootstrap::jsonInput();
                $orderedIds = is_array($in['ordered_ids'] ?? null) ? $in['ordered_ids'] : [];
                $movedId = isset($in['moved_id']) ? (int)$in['moved_id'] : null;
                if ($movedId !== null && $movedId <= 0) {
                    $movedId = null;
                }
                $actorName = resolveActorName($db, $ytm, (string)($in['client_name'] ?? ''), $clientIp, $_SERVER, $isHost);

                $changed = $queue->reorderRequests($orderedIds, $actorName, $clientIp, $movedId);
                Bootstrap::jsonResponse([
                    'ok' => true,
                    'changed' => $changed,
                    'queue' => $queue->getQueueSnapshot($clientIp, false),
                ]);
            }

        case 'queue_remove': {
                requireHost($db);
                requirePost($method);
                $in = Bootstrap::jsonInput();
                $id = (int)($in['id'] ?? 0);
                $state = $db->getPlayerState();
                if ($state['current_queue_id'] === $id) {
                    $queue->advanceNext(true, 'skipped', $id);
                } else {
                    $db->pdo()->prepare('DELETE FROM queue_items WHERE id = :id')->execute([':id' => $id]);
                }
                Bootstrap::jsonResponse([
                    'ok' => true,
                    'queue' => $queue->getQueueSnapshot($clientIp, true),
                ]);
            }

        case 'banned_list': {
                requireHost($db);
                Bootstrap::jsonResponse([
                    'ok' => true,
                    'banned_songs' => $queue->listBannedSongs(),
                ]);
            }

        case 'ban_song': {
                requireHost($db);
                requirePost($method);
                $in = Bootstrap::jsonInput();
                $queueId = isset($in['queue_id']) ? (int)$in['queue_id'] : 0;
                $reason = trim((string)($in['reason'] ?? ''));

                if ($queueId > 0) {
                    $st = $db->pdo()->prepare('SELECT * FROM queue_items WHERE id = :id LIMIT 1');
                    $st->execute([':id' => $queueId]);
                    $track = $st->fetch();
                    if (!$track) {
                        Bootstrap::jsonResponse(['ok' => false, 'error' => 'Item lagu tidak ditemukan di antrean.'], 404);
                    }
                } else {
                    $videoId = trim((string)($in['video_id'] ?? $in['videoId'] ?? ''));
                    $rawUrl = trim((string)($in['url'] ?? ''));
                    if ($videoId === '' && $rawUrl !== '') {
                        $parsed = QueueEngine::parseYouTubeInput($rawUrl);
                        if ($parsed['kind'] === 'playlist') {
                            Bootstrap::jsonResponse(['ok' => false, 'error' => 'Masukkan link lagu atau Video ID (bukan playlist).'], 400);
                        }
                        if ($parsed['kind'] !== 'video') {
                            Bootstrap::jsonResponse(['ok' => false, 'error' => 'Link YouTube atau Video ID tidak dikenali.'], 400);
                        }
                        $videoId = (string)$parsed['video_id'];
                    }
                    if (!Bootstrap::isValidVideoId($videoId)) {
                        Bootstrap::jsonResponse(['ok' => false, 'error' => 'Video ID YouTube tidak valid.'], 400);
                    }
                    $track = [
                        'videoId' => $videoId,
                        'title' => trim((string)($in['title'] ?? '')),
                        'artist' => trim((string)($in['artist'] ?? '')),
                        'thumbnail' => trim((string)($in['thumbnail'] ?? '')),
                    ];
                }

                $banned = $queue->banSong($track, $reason, 'Host', $clientIp);
                Bootstrap::jsonResponse([
                    'ok' => true,
                    'banned' => $banned,
                    'banned_songs' => $queue->listBannedSongs(),
                    'queue' => $queue->getQueueSnapshot($clientIp, true),
                ]);
            }

        case 'unban_song': {
                requireHost($db);
                requirePost($method);
                $in = Bootstrap::jsonInput();
                $id = (int)($in['id'] ?? 0);
                if ($id <= 0 || !$queue->unbanSong($id, 'Host', $clientIp)) {
                    Bootstrap::jsonResponse(['ok' => false, 'error' => 'Data lagu ter-ban tidak ditemukan.'], 404);
                }
                Bootstrap::jsonResponse([
                    'ok' => true,
                    'banned_songs' => $queue->listBannedSongs(),
                    'queue' => $queue->getQueueSnapshot($clientIp, false),
                ]);
            }

        case 'queue_clear': {
                requireHost($db);
                requirePost($method);
                $in = Bootstrap::jsonInput();
                $scope = (string)($in['scope'] ?? 'requests');
                $pdo = $db->pdo();

                if ($scope === 'all') {
                    $pdo->exec('DELETE FROM vote_skips');
                    $pdo->exec('DELETE FROM queue_items');
                    $nowMs = (int)floor(microtime(true) * 1000);
                    $pdo->prepare('
                    UPDATE player_state
                    SET current_queue_id = NULL, is_playing = 0, playback_time = 0, updated_at_ms = :ms,
                        command_seq = command_seq + 1, last_command = "stop"
                    WHERE id = 1
                ')->execute([':ms' => $nowMs]);
                } elseif ($scope === 'autoradio') {
                    $pdo->exec("DELETE FROM queue_items WHERE status = 'pending' AND source_type = 'autoradio'");
                } else {
                    $pdo->exec("DELETE FROM queue_items WHERE status = 'pending' AND source_type IN ('request', 'playlist')");
                }

                Bootstrap::jsonResponse([
                    'ok' => true,
                    'queue' => $queue->getQueueSnapshot($clientIp, false),
                ]);
            }

        case 'radio_refresh': {
                requireHost($db);
                requirePost($method);
                $inserted = $queue->replenishAutoRadioBuffer(true);
                Bootstrap::jsonResponse([
                    'ok' => true,
                    'added' => count($inserted),
                    'queue' => $queue->getQueueSnapshot($clientIp, true),
                ]);
            }

        case 'save_settings': {
                requireHost($db);
                requirePost($method);
                $in = Bootstrap::jsonInput();

                if (isset($in['master_volume'])) {
                    $vol = max(0.0, min(1.0, (float)$in['master_volume']));
                    $db->setSetting('master_volume', (string)round($vol, 2));
                }
                if (array_key_exists('muted', $in)) {
                    $db->setSetting('muted', !empty($in['muted']) ? '1' : '0');
                }
                if (isset($in['cooldown_seconds'])) {
                    $cd = max(0, min(60, (int)$in['cooldown_seconds']));
                    $db->setSetting('cooldown_seconds', (string)$cd);
                }
                if (isset($in['cooldown_scope'])) {
                    $db->setSetting('cooldown_scope', $in['cooldown_scope'] === 'global' ? 'global' : 'per_ip');
                }
                if (isset($in['max_pending_per_ip'])) {
                    $db->setSetting('max_pending_per_ip', (string)max(1, min(50, (int)$in['max_pending_per_ip'])));
                }
                if (isset($in['max_playlist_import'])) {
                    $db->setSetting('max_playlist_import', (string)max(1, min(50, (int)$in['max_playlist_import'])));
                }
                if (isset($in['autoradio_buffer_size'])) {
                    $db->setSetting('autoradio_buffer_size', (string)max(1, min(10, (int)$in['autoradio_buffer_size'])));
                }
                if (isset($in['history_dedupe_limit'])) {
                    $db->setSetting('history_dedupe_limit', (string)max(5, min(200, (int)$in['history_dedupe_limit'])));
                }
                if (array_key_exists('allow_guest_skip', $in)) {
                    $db->setSetting('allow_guest_skip', !empty($in['allow_guest_skip']) ? '1' : '0');
                }
                if (array_key_exists('allow_guest_controls', $in)) {
                    $db->setSetting('allow_guest_controls', !empty($in['allow_guest_controls']) ? '1' : '0');
                }
                if (array_key_exists('allow_guest_playlist', $in)) {
                    $db->setSetting('allow_guest_playlist', !empty($in['allow_guest_playlist']) ? '1' : '0');
                }
                if (array_key_exists('allow_guest_reorder', $in)) {
                    $db->setSetting('allow_guest_reorder', !empty($in['allow_guest_reorder']) ? '1' : '0');
                }
                if (array_key_exists('queue_sfx_enabled', $in)) {
                    $db->setSetting('queue_sfx_enabled', !empty($in['queue_sfx_enabled']) ? '1' : '0');
                }
                if (isset($in['vote_skip_threshold'])) {
                    $db->setSetting('vote_skip_threshold', (string)max(1, min(20, (int)$in['vote_skip_threshold'])));
                }
                if (array_key_exists('pear_enabled', $in)) {
                    $db->setSetting('pear_enabled', !empty($in['pear_enabled']) ? '1' : '0');
                }
                if (isset($in['pear_api_url'])) {
                    $db->setSetting('pear_api_url', trim((string)$in['pear_api_url']));
                }
                if (array_key_exists('mdns_hostname', $in)) {
                    $cleanHost = NetworkHelper::sanitizeHostname((string)$in['mdns_hostname']) ?: NetworkHelper::DEFAULT_HOSTNAME;
                    $db->setSetting('mdns_hostname', $cleanHost);
                    $ytm->syncMdnsHostname($cleanHost);
                }

                // Player state mode flags
                $psUpdates = [];
                $psParams = [];
                if (array_key_exists('shuffle_mode', $in)) {
                    $psUpdates[] = 'shuffle_mode = :shuf';
                    $psParams[':shuf'] = !empty($in['shuffle_mode']) ? 1 : 0;
                }
                if (isset($in['repeat_mode']) && in_array($in['repeat_mode'], ['off', 'all', 'one'], true)) {
                    $psUpdates[] = 'repeat_mode = :rep';
                    $psParams[':rep'] = $in['repeat_mode'];
                }
                $radioConfigChanged = false;
                if (array_key_exists('autoradio_enabled', $in)) {
                    $psUpdates[] = 'autoradio_enabled = :ar_en';
                    $psParams[':ar_en'] = !empty($in['autoradio_enabled']) ? 1 : 0;
                }
                if (isset($in['autoradio_mode'])) {
                    $reqMode = (string)$in['autoradio_mode'];
                    $modeMap = [
                        'smart' => 'same_vibe',
                        'last_track' => 'last_request',
                        'session_mix' => 'same_vibe',
                        'preset' => 'locked',
                    ];
                    $normMode = $modeMap[$reqMode] ?? $reqMode;
                    if (in_array($normMode, ['same_vibe', 'last_request', 'artist_radio', 'ai_curator', 'locked'], true)) {
                        $psUpdates[] = 'autoradio_mode = :ar_mode';
                        $psParams[':ar_mode'] = $normMode;
                        $radioConfigChanged = true;
                        if ($normMode !== 'locked') {
                            $psUpdates[] = 'autoradio_seed_video_id = ""';
                            $psUpdates[] = 'autoradio_seed_label = ""';
                        }
                    }
                }
                if (isset($in['autoradio_seed_video_id'])) {
                    $seedVid = trim((string)$in['autoradio_seed_video_id']);
                    if ($seedVid === '') {
                        $psUpdates[] = 'autoradio_seed_video_id = ""';
                        $psUpdates[] = 'autoradio_seed_label = ""';
                        $radioConfigChanged = true;
                    } elseif (Bootstrap::isValidVideoId($seedVid)) {
                        $psUpdates[] = 'autoradio_seed_video_id = :ar_seed';
                        $psParams[':ar_seed'] = $seedVid;
                        $radioConfigChanged = true;
                    }
                }
                if (isset($in['autoradio_seed_label'])) {
                    $psUpdates[] = 'autoradio_seed_label = :ar_lbl';
                    $psParams[':ar_lbl'] = Bootstrap::cleanText((string)$in['autoradio_seed_label'], 80);
                }
                if (!empty($psUpdates)) {
                    $sql = 'UPDATE player_state SET ' . implode(', ', $psUpdates) . ' WHERE id = 1';
                    $db->pdo()->prepare($sql)->execute($psParams);
                }
                if ($radioConfigChanged) {
                    try {
                        $queue->replenishAutoRadioBuffer(true);
                    } catch (\Throwable $e) {
                        // Non-fatal; snapshot will retry if needed.
                    }
                }

                $updatedSettings = $db->getSettings();
                Bootstrap::jsonResponse([
                    'ok' => true,
                    'settings' => $updatedSettings,
                    'lan_urls' => NetworkHelper::getLanUrls('/remote-yt-music/', (string)($updatedSettings['mdns_hostname'] ?? NetworkHelper::DEFAULT_HOSTNAME)),
                    'queue' => $queue->getQueueSnapshot($clientIp, true),
                ]);
            }

        case 'set_pin': {
                requireHost($db);
                requirePost($method);
                $in = Bootstrap::jsonInput();
                $pin = trim((string)($in['pin'] ?? ''));
                if ($pin === '') {
                    $db->setSetting('host_pin_hash', '');
                } else {
                    if (strlen($pin) < 4) {
                        Bootstrap::jsonResponse(['ok' => false, 'error' => 'PIN minimal 4 karakter.'], 400);
                    }
                    $db->setSetting('host_pin_hash', password_hash($pin, PASSWORD_DEFAULT));
                }
                Bootstrap::jsonResponse(['ok' => true, 'has_host_pin' => $pin !== '']);
            }

        case 'service_restart': {
                requireHost($db);
                requirePost($method);
                $health = $ytm->restart((string)($db->getSettings()['mdns_hostname'] ?? NetworkHelper::DEFAULT_HOSTNAME));
                Bootstrap::jsonResponse(['ok' => true, 'service' => $health]);
            }

        case 'recap': {
                $month = trim((string)($_GET['month'] ?? ''));
                $tzOffset = isset($_GET['tz_offset']) ? (int)$_GET['tz_offset'] : 420;
                $activeMap = activeVideoIdMap($db);
                $recap = $queue->getRecap($month !== '' ? $month : null, $tzOffset, $activeMap);

                if ($queue->groqClient()->isConfigured() && (int)($recap['summary']['total_plays'] ?? 0) >= 5) {
                    $playBucket = (int)floor((int)($recap['summary']['total_plays'] ?? 0) / 5);
                    $topSig = md5(json_encode(array_slice($recap['top_songs'] ?? [], 0, 3)));
                    $aiRecapKey = 'ai_recap:v1:' . ($recap['selected_month'] ?? 'all') . ':' . $playBucket . ':' . $topSig;
                    $aiVibe = $db->getCachedApi($aiRecapKey);
                    if ($aiVibe === null) {
                        $aiVibe = $queue->groqClient()->generateRecapPersona($recap);
                        if (is_array($aiVibe)) {
                            $db->putCachedApi($aiRecapKey, $aiVibe, 86400);
                        }
                    }
                    if (is_array($aiVibe) && !empty($aiVibe['title'])) {
                        $recap['summary']['vibe'] = $aiVibe;
                    }
                }

                Bootstrap::jsonResponse([
                    'ok' => true,
                    'recap' => $recap,
                ]);
            }

        case 'thumb_proxy': {
                $vid = trim((string)($_GET['vid'] ?? ''));
                if (!Bootstrap::isValidVideoId($vid)) {
                    http_response_code(400);
                    exit;
                }
                $hi = !empty($_GET['hi']);

                $stmt = $db->pdo()->prepare("
                SELECT thumbnail_url FROM playback_history
                WHERE video_id = :vid AND thumbnail_url != ''
                ORDER BY id DESC LIMIT 1
            ");
                $stmt->execute([':vid' => $vid]);
                $dbThumb = (string)($stmt->fetchColumn() ?: '');
                if ($dbThumb === '') {
                    $stmt2 = $db->pdo()->prepare("
                    SELECT thumbnail_url FROM queue_items
                    WHERE video_id = :vid AND thumbnail_url != ''
                    ORDER BY id DESC LIMIT 1
                ");
                    $stmt2->execute([':vid' => $vid]);
                    $dbThumb = (string)($stmt2->fetchColumn() ?: '');
                }

                $allowedHosts = [
                    'i.ytimg.com',
                    'i9.ytimg.com',
                    'yt3.googleusercontent.com',
                    'lh3.googleusercontent.com',
                    'yt3.ggpht.com',
                ];
                $isAllowedThumb = static function (string $url) use ($allowedHosts): bool {
                    $parts = @parse_url($url);
                    if (!is_array($parts)) return false;
                    $scheme = strtolower((string)($parts['scheme'] ?? ''));
                    $host = strtolower((string)($parts['host'] ?? ''));
                    return $scheme === 'https' && in_array($host, $allowedHosts, true);
                };

                $candidates = [];
                if ($dbThumb !== '' && $isAllowedThumb($dbThumb)) {
                    if ($hi) {
                        $upgraded = preg_replace('/=w\d+-h\d+[^&\s]*/', '=w600-h600-l90-rj', $dbThumb);
                        if (is_string($upgraded) && $upgraded !== $dbThumb && $isAllowedThumb($upgraded)) {
                            $candidates[] = $upgraded;
                        }
                    }
                    $candidates[] = $dbThumb;
                }
                $candidates[] = 'https://i.ytimg.com/vi/' . $vid . '/hqdefault.jpg';
                $candidates = array_values(array_unique($candidates));

                foreach ($candidates as $url) {
                    if (!function_exists('curl_init')) {
                        break;
                    }
                    $ch = curl_init($url);
                    curl_setopt_array($ch, [
                        CURLOPT_RETURNTRANSFER => true,
                        CURLOPT_FOLLOWLOCATION => false,
                        CURLOPT_CONNECTTIMEOUT => 3,
                        CURLOPT_TIMEOUT => 5,
                        CURLOPT_USERAGENT => 'Mozilla/5.0',
                    ]);
                    $body = curl_exec($ch);
                    $status = (int)curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
                    $ctype = strtolower((string)curl_getinfo($ch, CURLINFO_CONTENT_TYPE));
                    curl_close($ch);

                    if ($status === 200 && is_string($body) && strlen($body) > 100 && str_starts_with($ctype, 'image/')) {
                        $mime = explode(';', $ctype)[0];
                        if (!in_array($mime, ['image/jpeg', 'image/png', 'image/webp', 'image/gif'], true)) {
                            $mime = 'image/jpeg';
                        }
                        header('Content-Type: ' . $mime);
                        header('Cache-Control: public, max-age=86400');
                        echo $body;
                        exit;
                    }
                }

                http_response_code(404);
                exit;
            }

        case 'lyrics': {
                $videoId = trim((string)($_GET['video_id'] ?? $_GET['videoId'] ?? ''));
                $title = trim((string)($_GET['title'] ?? ''));
                $artist = trim((string)($_GET['artist'] ?? ''));
                $durationSec = max(0, (int)($_GET['duration_sec'] ?? $_GET['durationSec'] ?? 0));
                $refresh = !empty($_GET['refresh']);

                if ($videoId === '') {
                    $st = $db->getPlayerState();
                    if (!empty($st['current_queue_id'])) {
                        $qRow = $db->pdo()->prepare('SELECT video_id, title, artist, duration_sec FROM queue_items WHERE id = :id LIMIT 1');
                        $qRow->execute([':id' => $st['current_queue_id']]);
                        $cur = $qRow->fetch();
                        if ($cur) {
                            $videoId = (string)$cur['video_id'];
                            if ($title === '') $title = (string)$cur['title'];
                            if ($artist === '') $artist = (string)$cur['artist'];
                            if ($durationSec === 0) $durationSec = (int)$cur['duration_sec'];
                        }
                    }
                }

                if ($videoId === '') {
                    Bootstrap::jsonResponse([
                        'ok' => true,
                        'found' => false,
                        'synced' => false,
                        'videoId' => '',
                        'lines' => [],
                        'plainLines' => [],
                        'source' => '',
                    ]);
                }

                if (!Bootstrap::isValidVideoId($videoId)) {
                    Bootstrap::jsonResponse(['ok' => false, 'error' => 'Video ID tidak valid.'], 400);
                }

                if ($title === '' || $artist === '' || $durationSec === 0) {
                    $mRow = $db->pdo()->prepare('
                    SELECT title, artist, duration_sec FROM queue_items
                    WHERE video_id = :vid
                    ORDER BY id DESC LIMIT 1
                ');
                    $mRow->execute([':vid' => $videoId]);
                    $meta = $mRow->fetch();
                    if ($meta) {
                        if ($title === '') $title = (string)$meta['title'];
                        if ($artist === '') $artist = (string)$meta['artist'];
                        if ($durationSec === 0) $durationSec = (int)$meta['duration_sec'];
                    }
                }

                $cacheKey = 'lyrics:v2:' . $videoId;
                $res = !$refresh ? $db->getCachedApi($cacheKey) : null;
                if ($res === null) {
                    $res = $ytm->getLyrics($videoId, $title, $artist, $durationSec);
                    $ttl = !empty($res['found']) ? 86400 : 180;
                    $db->putCachedApi($cacheKey, $res, $ttl);
                }

                Bootstrap::jsonResponse(array_merge([
                    'ok' => true,
                    'videoId' => $videoId,
                    'title' => $title,
                    'artist' => $artist,
                ], $res));
            }

        case 'lyrics_search': {
                $q = trim((string)($_GET['q'] ?? ''));
                if ($q === '') {
                    Bootstrap::jsonResponse(['ok' => true, 'items' => []]);
                }
                $res = $ytm->searchLyrics($q);
                Bootstrap::jsonResponse([
                    'ok' => true,
                    'items' => $res['items'] ?? [],
                ]);
            }

        case 'lyrics_pick': {
                requirePost($method);
                $in = Bootstrap::jsonInput();
                $targetVid = trim((string)($in['video_id'] ?? $in['videoId'] ?? ''));
                if (!Bootstrap::isValidVideoId($targetVid)) {
                    Bootstrap::jsonResponse(['ok' => false, 'error' => 'Video ID target tidak valid.'], 400);
                }
                $kind = trim((string)($in['kind'] ?? ''));
                $lrclibId = (int)($in['lrclib_id'] ?? 0);
                $ytmVid = trim((string)($in['ytm_vid'] ?? ''));

                $res = $ytm->pickLyrics($kind, $targetVid, $lrclibId, $ytmVid);
                $db->putCachedApi('lyrics:v2:' . $targetVid, $res, 86400);

                Bootstrap::jsonResponse(array_merge([
                    'ok' => true,
                    'videoId' => $targetVid,
                ], $res));
            }

        default:
            Bootstrap::jsonResponse(['ok' => false, 'error' => 'Unknown action: ' . $action], 404);
    }
} catch (\Throwable $e) {
    Bootstrap::jsonResponse([
        'ok' => false,
        'error' => $e->getMessage(),
    ], 400);
}
