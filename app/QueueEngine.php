<?php

declare(strict_types=1);

namespace App;

use PDO;

final class QueueEngine
{
    private Database $db;
    private YtmBridge $ytm;
    private TasteEngine $taste;
    private GroqClient $groq;

    public function __construct(Database $db, YtmBridge $ytm)
    {
        $this->db = $db;
        $this->ytm = $ytm;
        $this->taste = new TasteEngine($db);
        $this->groq = new GroqClient();
    }

    public function tasteEngine(): TasteEngine
    {
        return $this->taste;
    }

    public function groqClient(): GroqClient
    {
        return $this->groq;
    }

    public static function parseYouTubeInput(string $input): array
    {
        $raw = trim($input);
        if ($raw === '') {
            return ['kind' => 'search', 'query' => ''];
        }

        if (Bootstrap::isValidVideoId($raw)) {
            return ['kind' => 'video', 'video_id' => $raw, 'playlist_id' => ''];
        }

        if (!preg_match('#^https?://#i', $raw) && preg_match('#^(?:www\.|m\.|music\.)?(?:youtube\.com|youtu\.be)/#i', $raw)) {
            $raw = 'https://' . $raw;
        }

        $parts = @parse_url($raw);
        if (!is_array($parts) || empty($parts['host'])) {
            return ['kind' => 'search', 'query' => $raw];
        }

        $host = strtolower((string)$parts['host']);
        $isYtHost = str_contains($host, 'youtube.com') || str_contains($host, 'youtu.be') || str_contains($host, 'youtube-nocookie.com');
        if (!$isYtHost) {
            return ['kind' => 'search', 'query' => $raw];
        }

        $query = [];
        if (!empty($parts['query'])) {
            parse_str((string)$parts['query'], $query);
        }

        $videoId = '';
        $playlistId = '';

        if (!empty($query['v']) && is_string($query['v']) && Bootstrap::isValidVideoId($query['v'])) {
            $videoId = $query['v'];
        }
        if (!empty($query['list']) && is_string($query['list']) && Bootstrap::isValidPlaylistId($query['list'])) {
            $playlistId = $query['list'];
        }

        $path = trim((string)($parts['path'] ?? ''), '/');
        if ($videoId === '' && str_contains($host, 'youtu.be') && $path !== '') {
            $firstSeg = explode('/', $path)[0];
            if (Bootstrap::isValidVideoId($firstSeg)) {
                $videoId = $firstSeg;
            }
        }
        if ($videoId === '' && preg_match('#^(?:embed|v|shorts|live)/([A-Za-z0-9_-]{11})#', $path, $m)) {
            $videoId = $m[1];
        }

        if ($playlistId !== '' && ($videoId === '' || str_starts_with($path, 'playlist'))) {
            return ['kind' => 'playlist', 'video_id' => '', 'playlist_id' => $playlistId];
        }
        if ($videoId !== '') {
            return ['kind' => 'video', 'video_id' => $videoId, 'playlist_id' => $playlistId];
        }
        if ($playlistId !== '') {
            return ['kind' => 'playlist', 'video_id' => '', 'playlist_id' => $playlistId];
        }

        return ['kind' => 'search', 'query' => $raw];
    }

    public function getQueueSnapshot(string $clientIp, bool $autoStartIfIdle = true): array
    {
        $pdo = $this->db->pdo();
        $state = $this->db->getPlayerState();

        $current = null;
        if (!empty($state['current_queue_id'])) {
            $stmt = $pdo->prepare('SELECT * FROM queue_items WHERE id = :id');
            $stmt->execute([':id' => $state['current_queue_id']]);
            $row = $stmt->fetch();
            if ($row && $row['status'] === 'playing') {
                $current = $row;
            } else {
                $pdo->exec('UPDATE player_state SET current_queue_id = NULL, is_playing = 0, playback_time = 0 WHERE id = 1');
                $state = $this->db->getPlayerState();
            }
        }

        if ($current === null && $autoStartIfIdle) {
            $hasPending = (int)$pdo->query("SELECT COUNT(*) FROM queue_items WHERE status = 'pending'")->fetchColumn() > 0;
            if ($hasPending) {
                $current = $this->advanceNext(false);
                $state = $this->db->getPlayerState();
            }
        }

        $activeSeed = $this->resolveActiveSeedInfo($state, $current ? (string)$current['video_id'] : '');

        // Top up Auto-Radio preview buffer when enabled and manual requests are empty.
        if (!empty($state['autoradio_enabled'])) {
            $manualCount = (int)$pdo->query("SELECT COUNT(*) FROM queue_items WHERE status = 'pending' AND source_type IN ('request','playlist')")->fetchColumn();
            $pendingRadios = $pdo->query("SELECT id, seed_video_id FROM queue_items WHERE status = 'pending' AND source_type = 'autoradio' ORDER BY id ASC")->fetchAll();
            $radioCount = count($pendingRadios);
            $targetBuffer = $this->db->getSettings()['autoradio_buffer_size'];

            $seedDrifted = false;
            if ($radioCount > 0 && $activeSeed['video_id'] !== '') {
                $firstBufSeed = (string)($pendingRadios[0]['seed_video_id'] ?? '');
                if (($state['autoradio_mode'] ?? 'same_vibe') === 'locked') {
                    $seedDrifted = $firstBufSeed !== $activeSeed['video_id'];
                } elseif ($current !== null && ($current['source_type'] ?? '') !== 'autoradio') {
                    // When a manual song is playing with no queued requests after it, preview must match THIS song.
                    $seedDrifted = $firstBufSeed !== (string)$current['video_id'];
                }
            }

            if ($manualCount === 0 && ($seedDrifted || ($radioCount < $targetBuffer && ($current !== null || $radioCount > 0 || $activeSeed['video_id'] !== '')))) {
                try {
                    $this->replenishAutoRadioBuffer($seedDrifted, $activeSeed['video_id']);
                } catch (\Throwable $e) {
                    // Non-fatal during polling; player will retry on advance.
                }
            }
        }

        $requests = $pdo->query("
            SELECT * FROM queue_items
            WHERE status = 'pending' AND source_type IN ('request', 'playlist')
            ORDER BY COALESCE(priority_order, 999999) ASC, id ASC
        ")->fetchAll();

        $autoradio = $pdo->query("
            SELECT * FROM queue_items
            WHERE status = 'pending' AND source_type = 'autoradio'
            ORDER BY id ASC
        ")->fetchAll();

        $history = $pdo->query("
            SELECT * FROM queue_items
            WHERE status IN ('played', 'skipped', 'error')
            ORDER BY COALESCE(played_at, created_at) DESC, id DESC
            LIMIT 25
        ")->fetchAll();

        $bannedSets = $this->loadBannedSets();
        foreach ($history as &$histRow) {
            $histRow['is_banned'] = $this->matchesBannedSets(
                $bannedSets,
                (string)$histRow['video_id'],
                (string)$histRow['title'],
                (string)$histRow['artist']
            );
        }
        unset($histRow);

        $voteCount = 0;
        $hasVoted = false;
        if ($current !== null) {
            $vStmt = $pdo->prepare('SELECT COUNT(*) FROM vote_skips WHERE queue_item_id = :qid');
            $vStmt->execute([':qid' => $current['id']]);
            $voteCount = (int)$vStmt->fetchColumn();

            $myVote = $pdo->prepare('SELECT 1 FROM vote_skips WHERE queue_item_id = :qid AND client_ip = :ip');
            $myVote->execute([':qid' => $current['id'], ':ip' => $clientIp]);
            $hasVoted = $myVote->fetchColumn() !== false;
        }

        return [
            'player_state' => $state,
            'autoradio_seed' => $activeSeed,
            'current' => $current,
            'requests' => $requests,
            'autoradio' => $autoradio,
            'history' => $history,
            'vote_skip' => [
                'count' => $voteCount,
                'has_voted' => $hasVoted,
                'threshold' => $this->db->getSettings()['vote_skip_threshold'],
            ],
        ];
    }

    public function enqueueTrack(
        array $track,
        string $sourceType,
        string $actorName,
        string $actorIp,
        bool $enforceGuestRules = true
    ): array {
        $videoId = trim((string)($track['video_id'] ?? $track['videoId'] ?? ''));
        if (!Bootstrap::isValidVideoId($videoId)) {
            throw new \InvalidArgumentException('Video ID YouTube tidak valid.');
        }

        $title = Bootstrap::cleanText((string)($track['title'] ?? 'Untitled Track'), 140);
        if ($title === '') {
            $title = 'YouTube Track (' . $videoId . ')';
        }
        $artist = Bootstrap::cleanText((string)($track['artist'] ?? ''), 100);
        $album = Bootstrap::cleanText((string)($track['album'] ?? ''), 100);
        $durationText = Bootstrap::cleanText((string)($track['duration_text'] ?? $track['durationText'] ?? ''), 20);
        $durationSec = max(0, (int)($track['duration_sec'] ?? $track['durationSec'] ?? 0));
        $thumbnail = trim((string)($track['thumbnail_url'] ?? $track['thumbnail'] ?? ''));
        if ($thumbnail === '') {
            $thumbnail = 'https://i.ytimg.com/vi/' . $videoId . '/hqdefault.jpg';
        }
        $playlistId = trim((string)($track['playlist_id'] ?? $track['playlistId'] ?? ''));

        $pdo = $this->db->pdo();
        $settings = $this->db->getSettings();

        $banned = $this->findBannedMatch($videoId, $title, $artist);
        if ($banned !== null) {
            $reasonSuffix = !empty($banned['reason']) ? ' (' . $banned['reason'] . ')' : '';
            throw new \RuntimeException('Lagu "' . $banned['title'] . '" sedang di-ban oleh Host' . $reasonSuffix . '.');
        }

        // Check active duplicates (playing or pending).
        $dupStmt = $pdo->prepare("
            SELECT * FROM queue_items
            WHERE video_id = :vid AND status IN ('playing', 'pending')
            LIMIT 1
        ");
        $dupStmt->execute([':vid' => $videoId]);
        $existing = $dupStmt->fetch();

        if ($existing) {
            if ($existing['status'] === 'pending' && $existing['source_type'] === 'autoradio') {
                if ($enforceGuestRules) {
                    $this->assertGuestQuotaAndCooldown($actorIp, $settings);
                }
                $pdo->prepare("
                    UPDATE queue_items
                    SET source_type = :stype, requested_by = :rby, requested_ip = :rip, created_at = :at
                    WHERE id = :id
                ")->execute([
                    ':stype' => $sourceType,
                    ':rby' => Bootstrap::cleanText($actorName, 32) ?: 'Device',
                    ':rip' => $actorIp,
                    ':at' => date('c'),
                    ':id' => $existing['id'],
                ]);
                $this->db->logActivity($actorName, $actorIp, 'enqueue', $title, 'Dipromosikan dari Auto-Radio');
                $state = $this->db->getPlayerState();
                if (empty($state['current_queue_id'])) {
                    $this->advanceNext(false);
                }
                $updated = $pdo->query('SELECT * FROM queue_items WHERE id = ' . (int)$existing['id'])->fetch();
                return ['item' => $updated, 'promoted' => true];
            }

            throw new \RuntimeException('Lagu "' . $existing['title'] . '" sudah ada di antrean atau sedang diputar.');
        }

        if ($enforceGuestRules) {
            $this->assertGuestQuotaAndCooldown($actorIp, $settings);
        }

        $ins = $pdo->prepare('
            INSERT INTO queue_items (
                video_id, title, artist, album, duration_text, duration_sec, thumbnail_url,
                source_type, playlist_id, seed_video_id, status, requested_by, requested_ip, created_at
            ) VALUES (
                :vid, :title, :artist, :album, :dtext, :dsec, :thumb,
                :stype, :pid, "", "pending", :rby, :rip, :at
            )
        ');
        $ins->execute([
            ':vid' => $videoId,
            ':title' => $title,
            ':artist' => $artist,
            ':album' => $album,
            ':dtext' => $durationText,
            ':dsec' => $durationSec,
            ':thumb' => $thumbnail,
            ':stype' => in_array($sourceType, ['request', 'playlist'], true) ? $sourceType : 'request',
            ':pid' => $playlistId,
            ':rby' => Bootstrap::cleanText($actorName, 32) ?: 'Device',
            ':rip' => $actorIp,
            ':at' => date('c'),
        ]);

        $newId = (int)$pdo->lastInsertId();
        // Manual queue changed: clear stale Auto-Radio preview so future Auto-Radio follows the new last track.
        $pdo->exec("DELETE FROM queue_items WHERE status = 'pending' AND source_type = 'autoradio'");
        $this->db->logActivity($actorName, $actorIp, 'enqueue', $title, $artist);

        // If player is idle (nothing playing), start immediately.
        $state = $this->db->getPlayerState();
        if (empty($state['current_queue_id'])) {
            $this->advanceNext(false);
        }

        $item = (array)$pdo->query('SELECT * FROM queue_items WHERE id = ' . $newId)->fetch();
        return ['item' => $item, 'promoted' => false];
    }

    public function enqueuePlaylist(
        string $playlistId,
        array $selectedVideoIds,
        string $actorName,
        string $actorIp,
        bool $isHost
    ): array {
        if (!Bootstrap::isValidPlaylistId($playlistId)) {
            throw new \InvalidArgumentException('Playlist ID tidak valid.');
        }

        $settings = $this->db->getSettings();
        if (!$isHost && !$settings['allow_guest_playlist']) {
            throw new \RuntimeException('Import playlist dinonaktifkan oleh Host.');
        }

        if (!$isHost) {
            $remMs = $this->db->checkAndConsumeCooldown($actorIp, $settings['cooldown_seconds'], $settings['cooldown_scope']);
            if ($remMs > 0) {
                $sec = number_format($remMs / 1000, 1);
                throw new \RuntimeException("Tunggu {$sec} detik sebelum menambahkan lagu lagi.");
            }
        }

        $cacheKey = 'playlist:' . $playlistId;
        $plData = $this->db->getCachedApi($cacheKey);
        if ($plData === null) {
            $plData = $this->ytm->getPlaylist($playlistId, 50);
            if (!empty($plData['items'])) {
                $this->db->putCachedApi($cacheKey, $plData, 600);
            }
        }

        $tracks = $plData['items'] ?? [];
        if (empty($tracks)) {
            throw new \RuntimeException('Playlist kosong atau tidak ditemukan.');
        }

        $filterMap = !empty($selectedVideoIds) ? array_flip($selectedVideoIds) : null;
        $maxImport = $isHost ? 50 : $settings['max_playlist_import'];

        $added = [];
        $skippedDup = 0;
        $skippedBanned = 0;

        foreach ($tracks as $track) {
            if (count($added) >= $maxImport) {
                break;
            }
            $vid = (string)($track['videoId'] ?? '');
            if ($vid === '' || ($filterMap !== null && !isset($filterMap[$vid]))) {
                continue;
            }
            if ($this->isBanned($vid, (string)($track['title'] ?? ''), (string)($track['artist'] ?? ''))) {
                $skippedBanned++;
                continue;
            }
            $track['playlist_id'] = $playlistId;
            try {
                $res = $this->enqueueTrack($track, 'playlist', $actorName, $actorIp, false);
                $added[] = $res['item'];
            } catch (\Throwable $e) {
                $skippedDup++;
            }
        }

        if (empty($added)) {
            if ($skippedBanned > 0 && $skippedDup === 0) {
                throw new \RuntimeException('Semua lagu pilihan dari playlist tersebut sedang di-ban oleh Host.');
            }
            if ($skippedBanned > 0) {
                throw new \RuntimeException('Semua lagu pilihan sudah ada di antrean atau sedang di-ban oleh Host.');
            }
            throw new \RuntimeException('Semua lagu dari playlist tersebut sudah ada di antrean.');
        }

        $plTitle = Bootstrap::cleanText((string)($plData['title'] ?? $playlistId), 80);
        $this->db->logActivity($actorName, $actorIp, 'playlist', $plTitle, count($added) . ' lagu ditambahkan');

        return [
            'playlist_title' => $plTitle,
            'added_count' => count($added),
            'skipped_duplicates' => $skippedDup,
            'skipped_banned' => $skippedBanned,
            'items' => $added,
        ];
    }

    public function advanceNext(bool $markCurrentDone = true, string $doneStatus = 'played', ?int $expectedQueueId = null, bool $fromNaturalEnd = false): ?array
    {
        $pdo = $this->db->pdo();
        $state = $this->db->getPlayerState();
        $currentId = $state['current_queue_id'];

        if ($expectedQueueId !== null && $currentId !== $expectedQueueId) {
            // Already advanced by another call/client; return current track safely.
            if ($currentId !== null) {
                $cur = $pdo->prepare("SELECT * FROM queue_items WHERE id = :id AND status = 'playing'");
                $cur->execute([':id' => $currentId]);
                return $cur->fetch() ?: null;
            }
            return null;
        }

        // Repeat One handling when track finishes naturally.
        if ($fromNaturalEnd && $state['repeat_mode'] === 'one' && $currentId !== null) {
            $nowMs = (int)floor(microtime(true) * 1000);
            $pdo->prepare('
                UPDATE player_state
                SET is_playing = 1, playback_time = 0, updated_at_ms = :ms, command_seq = command_seq + 1, last_command = "replay"
                WHERE id = 1
            ')->execute([':ms' => $nowMs]);
            $cur = $pdo->prepare('SELECT * FROM queue_items WHERE id = :id');
            $cur->execute([':id' => $currentId]);
            $curRow = $cur->fetch() ?: null;
            if ($curRow) {
                $prog = $this->estimatePlaybackProgress($state, $curRow, 'played', true);
                $this->recordPlaybackHistory($curRow, 'played', date('c'), $prog['listened_sec'], $prog['completion_pct']);
            }
            return $curRow;
        }

        $lastSeedVideoId = '';
        if ($markCurrentDone && $currentId !== null) {
            $curRow = $pdo->prepare('SELECT * FROM queue_items WHERE id = :id');
            $curRow->execute([':id' => $currentId]);
            $curInfo = $curRow->fetch();

            $validDone = in_array($doneStatus, ['played', 'skipped', 'error'], true) ? $doneStatus : 'played';
            $prog = $curInfo
                ? $this->estimatePlaybackProgress($state, $curInfo, $validDone, $fromNaturalEnd)
                : ['listened_sec' => null, 'completion_pct' => null];

            // Only seed Auto-Radio from songs that were actually enjoyed (played full or late-skipped >= 75%)
            if ($curInfo && ($validDone === 'played' || ($validDone === 'skipped' && $prog['completion_pct'] !== null && $prog['completion_pct'] >= 75))) {
                $lastSeedVideoId = (string)$curInfo['video_id'];
            }

            $playedAt = date('c');
            $pdo->prepare('
                UPDATE queue_items
                SET status = :st, priority_order = NULL, played_at = :at
                WHERE id = :id
            ')->execute([
                ':st' => $validDone,
                ':at' => $playedAt,
                ':id' => $currentId,
            ]);
            if ($curInfo) {
                $this->recordPlaybackHistory($curInfo, $validDone, $playedAt, $prog['listened_sec'], $prog['completion_pct']);
            }
            $pdo->prepare('DELETE FROM vote_skips WHERE queue_item_id = :id')->execute([':id' => $currentId]);
        }

        // 1. Always prioritize manual user requests & playlists.
        $next = $this->pickNextManualTrack((bool)$state['shuffle_mode']);

        // 2. If manual queue is empty and Auto-Radio is enabled -> pull YT Music Auto-Radio!
        if ($next === null && !empty($state['autoradio_enabled'])) {
            $next = $pdo->query("
                SELECT * FROM queue_items
                WHERE status = 'pending' AND source_type = 'autoradio'
                ORDER BY id ASC
                LIMIT 1
            ")->fetch() ?: null;

            if ($next === null) {
                $this->replenishAutoRadioBuffer(false, $lastSeedVideoId);
                $next = $pdo->query("
                    SELECT * FROM queue_items
                    WHERE status = 'pending' AND source_type = 'autoradio'
                    ORDER BY id ASC
                    LIMIT 1
                ")->fetch() ?: null;
            }
        }

        // 3. Repeat All fallback if Auto-Radio is disabled.
        if ($next === null && $state['repeat_mode'] === 'all') {
            $pdo->exec("
                UPDATE queue_items
                SET status = 'pending'
                WHERE status IN ('played', 'skipped')
                  AND source_type IN ('request', 'playlist')
                  AND video_id NOT IN (SELECT video_id FROM banned_songs)
            ");
            $next = $this->pickNextManualTrack((bool)$state['shuffle_mode']);
        }

        $nowMs = (int)floor(microtime(true) * 1000);
        if ($next !== null) {
            if ($next['source_type'] !== 'autoradio') {
                // New manual song started: clear old Auto-Radio preview so next Auto-Radio follows this track's vibe.
                $pdo->exec("DELETE FROM queue_items WHERE status = 'pending' AND source_type = 'autoradio'");
            }
            $pdo->prepare("UPDATE queue_items SET status = 'playing', priority_order = NULL, played_at = :at WHERE id = :id")
                ->execute([':at' => date('c'), ':id' => $next['id']]);

            $pdo->prepare('
                UPDATE player_state
                SET current_queue_id = :qid, is_playing = 1, playback_time = 0, updated_at_ms = :ms,
                    command_seq = command_seq + 1, last_command = "load", last_error = ""
                WHERE id = 1
            ')->execute([':qid' => $next['id'], ':ms' => $nowMs]);

            // Keep Auto-Radio buffer topped up when playing Auto-Radio (only if no manual requests waiting).
            if ($next['source_type'] === 'autoradio' && !empty($state['autoradio_enabled'])) {
                try {
                    $this->replenishAutoRadioBuffer(false, (string)$next['video_id']);
                } catch (\Throwable $e) {
                    // Ignore non-fatal prefetch failures.
                }
            }

            if ($next['source_type'] === 'autoradio') {
                $this->db->logActivity('Auto-Radio', '127.0.0.1', 'autoradio', (string)$next['title'], (string)$next['artist']);
            }

            $fresh = $pdo->prepare('SELECT * FROM queue_items WHERE id = :id');
            $fresh->execute([':id' => $next['id']]);
            return $fresh->fetch() ?: null;
        }

        $pdo->prepare('
            UPDATE player_state
            SET current_queue_id = NULL, is_playing = 0, playback_time = 0, updated_at_ms = :ms,
                command_seq = command_seq + 1, last_command = "stop"
            WHERE id = 1
        ')->execute([':ms' => $nowMs]);

        return null;
    }

    public function replenishAutoRadioBuffer(bool $forceRegenerate = false, string $preferredSeedVideoId = ''): array
    {
        $pdo = $this->db->pdo();
        $state = $this->db->getPlayerState();
        $settings = $this->db->getSettings();

        if ($forceRegenerate) {
            $pdo->exec("DELETE FROM queue_items WHERE status = 'pending' AND source_type = 'autoradio'");
        }

        $existingCount = (int)$pdo->query("SELECT COUNT(*) FROM queue_items WHERE status = 'pending' AND source_type = 'autoradio'")->fetchColumn();
        $targetCount = $settings['autoradio_buffer_size'];
        if (!$forceRegenerate && $existingCount >= $targetCount) {
            return [];
        }

        $needed = max(1, $targetCount - $existingCount);
        $mode = (string)($state['autoradio_mode'] ?? 'same_vibe');
        $radioApiMode = $mode === 'artist_radio' ? 'artist_radio' : 'same_vibe';
        $profile = $this->taste->buildProfile();
        $seedCandidates = $this->chooseSeedCandidates($state, $preferredSeedVideoId, $profile);
        $exclusions = $this->buildExclusionSet($settings['history_dedupe_limit']);
        $excludeIds = $exclusions['video_ids'];
        $excludeSongKeys = $exclusions['song_keys'];

        $recentArtists = $pdo->query("
            SELECT artist FROM queue_items
            WHERE status IN ('playing', 'pending', 'played') AND artist != ''
            ORDER BY CASE WHEN status = 'playing' THEN 0 WHEN status = 'pending' THEN 1 ELSE 2 END,
                     COALESCE(played_at, created_at) DESC, id DESC
            LIMIT 4
        ")->fetchAll(PDO::FETCH_COLUMN);

        $pool = [];
        $poolSeenVids = [];
        $poolSeenKeys = [];

        if ($mode === 'ai_curator' && $this->groq->isConfigured()) {
            try {
                $recentRows = $pdo->query("
                    SELECT title, artist FROM queue_items
                    WHERE status IN ('playing', 'played')
                    ORDER BY CASE WHEN status = 'playing' THEN 0 ELSE 1 END,
                             COALESCE(played_at, created_at) DESC, id DESC
                    LIMIT 6
                ")->fetchAll();
                $recentTitles = array_values(array_filter(array_map(static fn(array $r): string => trim((string)($r['title'] ?? '')), $recentRows)));
                $localHour = (int)gmdate('G', time() + 420 * 60);
                $aiPicks = $this->groq->curateAutoRadio(
                    $recentRows,
                    $this->taste->getInsights($profile, 6),
                    $recentTitles,
                    $localHour,
                    max(5, $needed + 3)
                );
                if (!empty($aiPicks)) {
                    $resolvedAi = $this->ytm->resolveTracks($aiPicks);
                    foreach ($resolvedAi['items'] ?? [] as $track) {
                        $vid = trim((string)($track['videoId'] ?? ''));
                        if (!Bootstrap::isValidVideoId($vid) || isset($excludeIds[$vid]) || isset($poolSeenVids[$vid])) {
                            continue;
                        }
                        $title = Bootstrap::cleanText((string)($track['title'] ?? 'YT Music Track'), 140);
                        $artist = Bootstrap::cleanText((string)($track['artist'] ?? ''), 100);
                        $songKey = self::normalizeSongKey($title, $artist);
                        if ($songKey !== '' && (isset($excludeSongKeys[$songKey]) || isset($poolSeenKeys[$songKey]))) {
                            continue;
                        }
                        $poolSeenVids[$vid] = true;
                        if ($songKey !== '') {
                            $poolSeenKeys[$songKey] = true;
                        }
                        $track['_seed_vid'] = $seedCandidates[0] ?? '';
                        $pool[] = $track;
                    }
                }
            } catch (\Throwable) {
                // Gracefully fall back to standard YT Music Radio below.
            }
        }

        foreach ($seedCandidates as $seedVid) {
            if (count($pool) >= max(18, $needed * 6) || ($mode === 'ai_curator' && count($pool) >= $needed)) {
                break;
            }
            if (!Bootstrap::isValidVideoId($seedVid)) {
                continue;
            }

            $cacheKey = 'radio_v3:' . $radioApiMode . ':' . $seedVid;
            $radioRes = $this->db->getCachedApi($cacheKey);
            if ($radioRes === null) {
                $radioRes = $this->ytm->getRadio($seedVid, '', 30, $radioApiMode);
                if (!empty($radioRes['items'])) {
                    $this->db->putCachedApi($cacheKey, $radioRes, 600);
                }
            }

            $tracks = $radioRes['items'] ?? [];
            if (empty($tracks)) {
                continue;
            }

            foreach ($tracks as $track) {
                $vid = trim((string)($track['videoId'] ?? ''));
                if (!Bootstrap::isValidVideoId($vid) || $vid === $seedVid || isset($excludeIds[$vid]) || isset($poolSeenVids[$vid])) {
                    continue;
                }
                $title = Bootstrap::cleanText((string)($track['title'] ?? 'YT Music Track'), 140);
                $artist = Bootstrap::cleanText((string)($track['artist'] ?? ''), 100);
                $songKey = self::normalizeSongKey($title, $artist);
                if ($songKey !== '' && (isset($excludeSongKeys[$songKey]) || isset($poolSeenKeys[$songKey]))) {
                    continue;
                }
                $poolSeenVids[$vid] = true;
                if ($songKey !== '') {
                    $poolSeenKeys[$songKey] = true;
                }
                $track['_seed_vid'] = $seedVid;
                $pool[] = $track;
            }
        }

        if (empty($pool)) {
            return [];
        }

        $ranked = $this->taste->rankCandidates($pool, $profile, [
            'mode' => 'autoradio',
            'recent_artists' => $recentArtists,
            'limit' => $needed,
        ]);

        $ins = $pdo->prepare('
            INSERT INTO queue_items (
                video_id, title, artist, album, duration_text, duration_sec, thumbnail_url,
                source_type, playlist_id, seed_video_id, status, requested_by, requested_ip, created_at
            ) VALUES (
                :vid, :title, :artist, :album, :dtext, :dsec, :thumb,
                "autoradio", "", :seed, "pending", "Auto-Radio YT Music", "127.0.0.1", :at
            )
        ');

        $inserted = [];
        foreach ($ranked as $track) {
            if (count($inserted) >= $needed) {
                break;
            }
            $vid = trim((string)($track['videoId'] ?? ''));
            $title = Bootstrap::cleanText((string)($track['title'] ?? 'YT Music Track'), 140);
            $artist = Bootstrap::cleanText((string)($track['artist'] ?? ''), 100);
            $album = Bootstrap::cleanText((string)($track['album'] ?? ''), 100);
            $dtext = Bootstrap::cleanText((string)($track['durationText'] ?? ''), 20);
            $dsec = max(0, (int)($track['durationSec'] ?? 0));
            $thumb = trim((string)($track['thumbnail'] ?? ''));
            if ($thumb === '') {
                $thumb = 'https://i.ytimg.com/vi/' . $vid . '/hqdefault.jpg';
            }

            $ins->execute([
                ':vid' => $vid,
                ':title' => $title !== '' ? $title : 'Track ' . $vid,
                ':artist' => $artist,
                ':album' => $album,
                ':dtext' => $dtext,
                ':dsec' => $dsec,
                ':thumb' => $thumb,
                ':seed' => (string)($track['_seed_vid'] ?? ''),
                ':at' => date('c'),
            ]);

            $inserted[] = (array)$pdo->query('SELECT * FROM queue_items WHERE id = ' . (int)$pdo->lastInsertId())->fetch();
        }

        return $inserted;
    }

    public function handlePlaybackError(int $queueItemId, int $errorCode, string $note = ''): array
    {
        $pdo = $this->db->pdo();
        $stmt = $pdo->prepare('SELECT * FROM queue_items WHERE id = :id');
        $stmt->execute([':id' => $queueItemId]);
        $item = $stmt->fetch();

        if (!$item) {
            return ['recovered' => false, 'next' => $this->advanceNext(false)];
        }

        $isEmbedBlocked = in_array($errorCode, [101, 150, 153, 2, 5], true);
        if ($isEmbedBlocked && (int)$item['retry_count'] < 1) {
            try {
                $exclude = [$item['video_id']];
                $alt = $this->ytm->findAlternative((string)$item['title'], (string)$item['artist'], $exclude);
                $altTrack = $alt['track'] ?? null;
                if (is_array($altTrack) && !empty($altTrack['videoId']) && Bootstrap::isValidVideoId((string)$altTrack['videoId'])) {
                    $altVid = (string)$altTrack['videoId'];
                    $nowMs = (int)floor(microtime(true) * 1000);
                    $pdo->prepare('
                        UPDATE queue_items
                        SET video_id = :vid, retry_count = retry_count + 1, error_note = :note,
                            thumbnail_url = :thumb
                        WHERE id = :id
                    ')->execute([
                        ':vid' => $altVid,
                        ':note' => 'Auto-fallback dari ' . $item['video_id'] . ' (Error ' . $errorCode . ')',
                        ':thumb' => (string)($altTrack['thumbnail'] ?? ('https://i.ytimg.com/vi/' . $altVid . '/hqdefault.jpg')),
                        ':id' => $queueItemId,
                    ]);

                    $pdo->prepare('
                        UPDATE player_state
                        SET is_playing = 1, playback_time = 0, updated_at_ms = :ms,
                            command_seq = command_seq + 1, last_command = "load",
                            last_error = :err
                        WHERE id = 1
                    ')->execute([
                        ':ms' => $nowMs,
                        ':err' => 'Embed diblokir (' . $errorCode . '), dialihkan ke versi alternatif.',
                    ]);

                    $this->db->logActivity('Sistem', '127.0.0.1', 'fallback', (string)$item['title'], 'Dialihkan dari Error ' . $errorCode);
                    $updated = $pdo->query('SELECT * FROM queue_items WHERE id = ' . $queueItemId)->fetch();
                    return ['recovered' => true, 'item' => $updated];
                }
            } catch (\Throwable $e) {
                // Fall through to mark as error and advance.
            }
        }

        $pdo->prepare('UPDATE queue_items SET error_note = :note WHERE id = :id')->execute([
            ':note' => Bootstrap::cleanText($note !== '' ? $note : ('YouTube Player Error ' . $errorCode), 160),
            ':id' => $queueItemId,
        ]);
        $this->db->logActivity('Sistem', '127.0.0.1', 'error', (string)$item['title'], 'Skip otomatis (Error ' . $errorCode . ')');

        $next = $this->advanceNext(true, 'error', $queueItemId);
        return ['recovered' => false, 'next' => $next];
    }

    public function playSpecific(int $queueItemId): ?array
    {
        $pdo = $this->db->pdo();
        $stmt = $pdo->prepare('SELECT * FROM queue_items WHERE id = :id');
        $stmt->execute([':id' => $queueItemId]);
        $target = $stmt->fetch();
        if (!$target) {
            throw new \RuntimeException('Item antrean tidak ditemukan.');
        }

        $state = $this->db->getPlayerState();
        if (!empty($state['current_queue_id']) && (int)$state['current_queue_id'] !== $queueItemId) {
            $prevStmt = $pdo->prepare("SELECT * FROM queue_items WHERE id = :id AND status = 'playing'");
            $prevStmt->execute([':id' => $state['current_queue_id']]);
            $prevRow = $prevStmt->fetch();
            $playedAt = date('c');
            if ($prevRow) {
                $prog = $this->estimatePlaybackProgress($state, $prevRow, 'played', false);
                $prevOutcome = ($prog['completion_pct'] !== null && $prog['completion_pct'] < 65) ? 'skipped' : 'played';
                $pdo->prepare("UPDATE queue_items SET status = :st, played_at = :at WHERE id = :id AND status = 'playing'")
                    ->execute([':st' => $prevOutcome, ':at' => $playedAt, ':id' => $state['current_queue_id']]);
                $this->recordPlaybackHistory($prevRow, $prevOutcome, $playedAt, $prog['listened_sec'], $prog['completion_pct']);
            } else {
                $pdo->prepare("UPDATE queue_items SET status = 'played', played_at = :at WHERE id = :id AND status = 'playing'")
                    ->execute([':at' => $playedAt, ':id' => $state['current_queue_id']]);
            }
            $pdo->prepare('DELETE FROM vote_skips WHERE queue_item_id = :id')->execute([':id' => $state['current_queue_id']]);
        }

        $nowMs = (int)floor(microtime(true) * 1000);
        if (($target['source_type'] ?? '') !== 'autoradio') {
            $pdo->exec("DELETE FROM queue_items WHERE status = 'pending' AND source_type = 'autoradio'");
        }
        $pdo->prepare("UPDATE queue_items SET status = 'playing', priority_order = NULL, played_at = :at WHERE id = :id")
            ->execute([':at' => date('c'), ':id' => $queueItemId]);

        $pdo->prepare('
            UPDATE player_state
            SET current_queue_id = :qid, is_playing = 1, playback_time = 0, updated_at_ms = :ms,
                command_seq = command_seq + 1, last_command = "load", last_error = ""
            WHERE id = 1
        ')->execute([':qid' => $queueItemId, ':ms' => $nowMs]);

        return $pdo->query('SELECT * FROM queue_items WHERE id = ' . $queueItemId)->fetch() ?: null;
    }

    public function moveToNext(int $queueItemId): void
    {
        $pdo = $this->db->pdo();
        $stmt = $pdo->prepare('SELECT id, status, source_type FROM queue_items WHERE id = :id');
        $stmt->execute([':id' => $queueItemId]);
        $row = $stmt->fetch();
        if (!$row || $row['status'] !== 'pending') {
            throw new \RuntimeException('Hanya lagu berstatus pending yang bisa dinaikkan ke antrean berikutnya.');
        }

        $minOrder = (int)$pdo->query("
            SELECT COALESCE(MIN(priority_order), 0)
            FROM queue_items
            WHERE status = 'pending' AND priority_order IS NOT NULL
        ")->fetchColumn();

        $pdo->prepare("
            UPDATE queue_items
            SET priority_order = :ord,
                source_type = CASE WHEN source_type = 'autoradio' THEN 'request' ELSE source_type END
            WHERE id = :id
        ")->execute([
            ':ord' => $minOrder - 1,
            ':id' => $queueItemId,
        ]);
    }

    /**
     * Reorder pending manual requests according to the given queue item ID sequence.
     */
    public function reorderRequests(
        array $orderedIds,
        string $actorName = 'Device',
        string $actorIp = '127.0.0.1',
        ?int $movedId = null
    ): bool {
        $pdo = $this->db->pdo();

        $pdo->beginTransaction();
        try {
            $rows = $pdo->query("
                SELECT id, title FROM queue_items
                WHERE status = 'pending' AND source_type IN ('request', 'playlist')
                ORDER BY COALESCE(priority_order, 999999) ASC, id ASC
            ")->fetchAll();

            if (count($rows) < 2) {
                $pdo->commit();
                return false;
            }

            $currentIds = [];
            $titlesById = [];
            foreach ($rows as $row) {
                $id = (int)$row['id'];
                $currentIds[] = $id;
                $titlesById[$id] = (string)$row['title'];
            }

            $validSet = array_flip($currentIds);
            $finalOrder = [];
            $seen = [];

            foreach ($orderedIds as $rawId) {
                $id = (int)$rawId;
                if ($id > 0 && isset($validSet[$id]) && !isset($seen[$id])) {
                    $finalOrder[] = $id;
                    $seen[$id] = true;
                }
            }

            // Append any newly added requests that were not in the client's snapshot at drop time.
            foreach ($currentIds as $id) {
                if (!isset($seen[$id])) {
                    $finalOrder[] = $id;
                    $seen[$id] = true;
                }
            }

            if ($finalOrder === $currentIds) {
                $pdo->commit();
                return false;
            }

            $upd = $pdo->prepare('UPDATE queue_items SET priority_order = :ord WHERE id = :id');
            foreach ($finalOrder as $idx => $id) {
                $upd->execute([
                    ':ord' => $idx + 1,
                    ':id' => $id,
                ]);
            }

            $pdo->commit();
        } catch (\Throwable $e) {
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }
            throw $e;
        }

        if ($movedId !== null && isset($titlesById[$movedId])) {
            $newPos = array_search($movedId, $finalOrder, true);
            $posLabel = $newPos !== false ? ('Geser ke urutan #' . ($newPos + 1)) : 'Urutan diperbarui';
            $this->db->logActivity($actorName, $actorIp, 'reorder', $titlesById[$movedId], $posLabel);
        } else {
            $this->db->logActivity($actorName, $actorIp, 'reorder', 'Antrean Request', 'Urutan diperbarui');
        }

        return true;
    }

    public function playPrevious(): ?array
    {
        $pdo = $this->db->pdo();
        $state = $this->db->getPlayerState();
        $currentId = $state['current_queue_id'];

        $candidates = $pdo->query("
            SELECT * FROM queue_items
            WHERE status IN ('played', 'skipped')
              AND video_id NOT IN (SELECT video_id FROM banned_songs)
            ORDER BY COALESCE(played_at, created_at) DESC, id DESC
            LIMIT 25
        ")->fetchAll();

        $prev = null;
        foreach ($candidates as $cand) {
            if (!$this->isBanned((string)$cand['video_id'], (string)$cand['title'], (string)$cand['artist'])) {
                $prev = $cand;
                break;
            }
        }

        if (!$prev) {
            return null;
        }

        if ($currentId !== null) {
            $pdo->prepare("UPDATE queue_items SET status = 'pending', priority_order = -99999 WHERE id = :id")
                ->execute([':id' => $currentId]);
        }

        return $this->playSpecific((int)$prev['id']);
    }

    private function pickNextManualTrack(bool $shuffle): ?array
    {
        $pdo = $this->db->pdo();

        // Explicit "Mark as Next" items always override shuffle.
        $prio = $pdo->query("
            SELECT * FROM queue_items
            WHERE status = 'pending' AND source_type IN ('request', 'playlist') AND priority_order IS NOT NULL
            ORDER BY priority_order ASC, id ASC
            LIMIT 1
        ")->fetch();

        if ($prio) {
            return $prio;
        }

        $orderSql = $shuffle ? 'RANDOM()' : 'id ASC';
        return $pdo->query("
            SELECT * FROM queue_items
            WHERE status = 'pending' AND source_type IN ('request', 'playlist')
            ORDER BY {$orderSql}
            LIMIT 1
        ")->fetch() ?: null;
    }

    private function assertGuestQuotaAndCooldown(string $actorIp, array $settings): void
    {
        $cntStmt = $this->db->pdo()->prepare("
            SELECT COUNT(*) FROM queue_items
            WHERE status = 'pending' AND source_type IN ('request', 'playlist') AND requested_ip = :ip
        ");
        $cntStmt->execute([':ip' => $actorIp]);
        $pendingByIp = (int)$cntStmt->fetchColumn();
        if ($pendingByIp >= $settings['max_pending_per_ip']) {
            throw new \RuntimeException('Antreanmu sudah mencapai batas (' . $settings['max_pending_per_ip'] . ' lagu menunggu). Tunggu giliran selesai dulu ya.');
        }

        $remMs = $this->db->checkAndConsumeCooldown($actorIp, $settings['cooldown_seconds'], $settings['cooldown_scope']);
        if ($remMs > 0) {
            $sec = number_format($remMs / 1000, 1);
            throw new \RuntimeException("Tunggu {$sec} detik sebelum menambahkan lagu lagi.");
        }
    }

    private function resolveActiveSeedInfo(array $state, string $preferredSeedVideoId = ''): array
    {
        $pdo = $this->db->pdo();
        $mode = (string)($state['autoradio_mode'] ?? 'same_vibe');
        $lockedSeed = trim((string)($state['autoradio_seed_video_id'] ?? ''));
        $lockedLabel = trim((string)($state['autoradio_seed_label'] ?? ''));

        $pickByVideoId = function (string $vid) use ($pdo): ?array {
            if (!Bootstrap::isValidVideoId($vid)) {
                return null;
            }
            $st = $pdo->prepare('SELECT video_id, title, artist FROM queue_items WHERE video_id = :vid ORDER BY id DESC LIMIT 1');
            $st->execute([':vid' => $vid]);
            $row = $st->fetch();
            return $row ? [
                'video_id' => (string)$row['video_id'],
                'title' => (string)$row['title'],
                'artist' => (string)$row['artist'],
            ] : [
                'video_id' => $vid,
                'title' => $vid,
                'artist' => '',
            ];
        };

        $resolved = null;

        if ($mode === 'locked' && Bootstrap::isValidVideoId($lockedSeed)) {
            $resolved = $pickByVideoId($lockedSeed);
            if ($resolved && $lockedLabel !== '' && $resolved['title'] === $lockedSeed) {
                $resolved['title'] = $lockedLabel;
            }
        } elseif ($mode === 'last_request') {
            $row = $pdo->query("
                SELECT video_id, title, artist FROM queue_items
                WHERE source_type IN ('request', 'playlist') AND status IN ('playing', 'played', 'skipped')
                ORDER BY CASE WHEN status = 'playing' THEN 0 ELSE 1 END, COALESCE(played_at, created_at) DESC, id DESC
                LIMIT 1
            ")->fetch();
            if ($row) {
                $resolved = [
                    'video_id' => (string)$row['video_id'],
                    'title' => (string)$row['title'],
                    'artist' => (string)$row['artist'],
                ];
            }
        }

        if ($resolved === null && $preferredSeedVideoId !== '') {
            $resolved = $pickByVideoId($preferredSeedVideoId);
        }

        if ($resolved === null) {
            $row = $pdo->query("SELECT video_id, title, artist FROM queue_items WHERE status = 'playing' LIMIT 1")->fetch();
            if ($row) {
                $resolved = [
                    'video_id' => (string)$row['video_id'],
                    'title' => (string)$row['title'],
                    'artist' => (string)$row['artist'],
                ];
            }
        }

        if ($resolved === null) {
            $row = $pdo->query("
                SELECT video_id, title, artist FROM queue_items
                WHERE status IN ('played', 'skipped')
                ORDER BY COALESCE(played_at, created_at) DESC, id DESC LIMIT 1
            ")->fetch();
            if ($row) {
                $resolved = [
                    'video_id' => (string)$row['video_id'],
                    'title' => (string)$row['title'],
                    'artist' => (string)$row['artist'],
                ];
            }
        }

        if ($resolved === null) {
            $row = $pdo->query("
                SELECT video_id, title, artist FROM queue_items
                WHERE source_type IN ('request', 'playlist') AND status != 'error'
                ORDER BY id DESC LIMIT 1
            ")->fetch();
            if ($row) {
                $resolved = [
                    'video_id' => (string)$row['video_id'],
                    'title' => (string)$row['title'],
                    'artist' => (string)$row['artist'],
                ];
            }
        }

        return [
            'video_id' => $resolved['video_id'] ?? '',
            'title' => $resolved['title'] ?? '',
            'artist' => $resolved['artist'] ?? '',
            'mode' => $mode,
            'locked' => $mode === 'locked' && Bootstrap::isValidVideoId($lockedSeed),
        ];
    }

    private function chooseSeedCandidates(array $state, string $preferredSeedVideoId, ?array $profile = null): array
    {
        $pdo = $this->db->pdo();
        $mode = (string)($state['autoradio_mode'] ?? 'same_vibe');
        $lockedSeed = (string)($state['autoradio_seed_video_id'] ?? '');
        $suppressedVids = $profile['suppressed_video_ids'] ?? [];

        $candidates = [];

        if ($mode === 'locked' && Bootstrap::isValidVideoId($lockedSeed)) {
            $candidates[] = $lockedSeed;
        } elseif ($mode === 'last_request') {
            $lastHuman = $pdo->query("
                SELECT video_id FROM queue_items
                WHERE source_type IN ('request', 'playlist') AND status IN ('playing', 'played')
                ORDER BY CASE WHEN status = 'playing' THEN 0 ELSE 1 END, COALESCE(played_at, created_at) DESC, id DESC
                LIMIT 3
            ")->fetchAll(PDO::FETCH_COLUMN);
            foreach ($lastHuman as $vid) {
                $candidates[] = (string)$vid;
            }
        }

        // Primary continuity: preferred track (track that just finished or is playing now) -> playing -> most recent played (excluding skipped).
        if ($preferredSeedVideoId !== '' && !isset($suppressedVids[$preferredSeedVideoId])) {
            $candidates[] = $preferredSeedVideoId;
        }

        $playingVid = $pdo->query("SELECT video_id FROM queue_items WHERE status = 'playing' LIMIT 1")->fetchColumn();
        if ($playingVid && !isset($suppressedVids[(string)$playingVid])) {
            $candidates[] = (string)$playingVid;
        }

        $recentPlayed = $pdo->query("
            SELECT video_id FROM queue_items
            WHERE status = 'played'
            ORDER BY COALESCE(played_at, created_at) DESC, id DESC
            LIMIT 4
        ")->fetchAll(PDO::FETCH_COLUMN);
        foreach ($recentPlayed as $vid) {
            if (!isset($suppressedVids[(string)$vid])) {
                $candidates[] = (string)$vid;
            }
        }

        $lastReq = $pdo->query("
            SELECT video_id FROM queue_items
            WHERE source_type IN ('request', 'playlist') AND status IN ('playing', 'played', 'pending')
            ORDER BY id DESC LIMIT 2
        ")->fetchAll(PDO::FETCH_COLUMN);
        foreach ($lastReq as $vid) {
            if (!isset($suppressedVids[(string)$vid])) {
                $candidates[] = (string)$vid;
            }
        }

        if ($profile !== null) {
            $favSeeds = $this->taste->pickFavoriteSeedVideoIds($profile, $candidates, [], 2);
            foreach ($favSeeds as $vid) {
                $candidates[] = $vid;
            }
        }

        $candidates = array_values(array_unique(array_filter($candidates, static fn(string $v): bool => Bootstrap::isValidVideoId($v))));

        // Only if the entire queue/history DB is completely empty, bootstrap dynamically from YT Music Explore.
        if (empty($candidates)) {
            try {
                $explore = $this->ytm->explore();
                foreach ($explore['sections'] ?? [] as $sec) {
                    foreach ($sec['items'] ?? [] as $it) {
                        $vid = (string)($it['videoId'] ?? '');
                        if (Bootstrap::isValidVideoId($vid)) {
                            $candidates[] = $vid;
                            break 2;
                        }
                    }
                }
            } catch (\Throwable $e) {
                // Ignore explore fallback failure.
            }
        }

        return $candidates;
    }

    public static function normalizeSongKey(string $title, string $artist, bool $requireArtist = false): string
    {
        $cleanTitle = strtolower($title);
        $cleanTitle = preg_replace('/\([^)]*\)|\[[^\]]*\]/', ' ', $cleanTitle) ?? $cleanTitle;
        $cleanTitle = preg_replace('/\b(official|music|video|lyric|lyrics|audio|hd|4k|remastered|live)\b/', ' ', $cleanTitle) ?? $cleanTitle;
        $cleanTitle = trim(preg_replace('/[^a-z0-9]+/', ' ', $cleanTitle) ?? '');
        if ($cleanTitle === '') {
            return '';
        }
        $artistParts = preg_split('/[,&•]+|\s+[x×]\s+|\bfeat\.?\b|\bft\.?\b/i', strtolower($artist)) ?: [];
        $primaryArtist = trim((string)($artistParts[0] ?? ''));
        if ($requireArtist && $primaryArtist === '') {
            return '';
        }
        return $cleanTitle . '::' . $primaryArtist;
    }

    public static function buildBanKey(string $title, string $artist): string
    {
        return self::normalizeSongKey($title, $artist, true);
    }

    private function buildExclusionSet(int $historyLimit): array
    {
        $pdo = $this->db->pdo();
        $videoIds = [];
        $songKeys = [];

        $active = $pdo->query("SELECT video_id, title, artist FROM queue_items WHERE status IN ('pending', 'playing')")->fetchAll();
        foreach ($active as $row) {
            $videoIds[(string)$row['video_id']] = true;
            $sk = self::normalizeSongKey((string)$row['title'], (string)$row['artist']);
            if ($sk !== '') {
                $songKeys[$sk] = true;
            }
        }

        $bannedRows = $pdo->query('SELECT video_id, song_key, title, artist FROM banned_songs')->fetchAll();
        foreach ($bannedRows as $row) {
            $videoIds[(string)$row['video_id']] = true;
            $sk = trim((string)($row['song_key'] ?? ''));
            if ($sk === '') {
                $sk = self::normalizeSongKey((string)$row['title'], (string)$row['artist']);
            }
            if ($sk !== '') {
                $songKeys[$sk] = true;
            }
        }

        $stmt = $pdo->prepare("
            SELECT video_id, title, artist FROM queue_items
            WHERE status IN ('played', 'skipped', 'error')
            ORDER BY COALESCE(played_at, created_at) DESC, id DESC
            LIMIT :lim
        ");
        $stmt->bindValue(':lim', $historyLimit, PDO::PARAM_INT);
        $stmt->execute();
        foreach ($stmt->fetchAll() as $row) {
            $videoIds[(string)$row['video_id']] = true;
            $sk = self::normalizeSongKey((string)$row['title'], (string)$row['artist']);
            if ($sk !== '') {
                $songKeys[$sk] = true;
            }
        }

        return ['video_ids' => $videoIds, 'song_keys' => $songKeys];
    }

    /**
     * Build monthly or all-time Recap statistics from persistent playback_history.
     */
    public function getRecap(?string $month = null, int $tzOffsetMinutes = 420, array $activeMap = []): array
    {
        $pdo = $this->db->pdo();
        $tzOffsetMinutes = max(-720, min(840, $tzOffsetMinutes));
        $tzMod = ($tzOffsetMinutes >= 0 ? '+' : '') . $tzOffsetMinutes . ' minutes';
        $currentMonthKey = gmdate('Y-m', time() + ($tzOffsetMinutes * 60));

        $monthStmt = $pdo->prepare("
            SELECT strftime('%Y-%m', played_at, :tz) AS ym,
                   SUM(CASE WHEN outcome = 'played' THEN 1 ELSE 0 END) AS plays,
                   COUNT(*) AS total
            FROM playback_history
            WHERE played_at != ''
            GROUP BY ym
            HAVING ym IS NOT NULL
            ORDER BY ym DESC
        ");
        $monthStmt->execute([':tz' => $tzMod]);
        $rawMonths = $monthStmt->fetchAll();

        $months = [];
        $hasCurrentMonthPlays = false;
        foreach ($rawMonths as $mr) {
            $ym = (string)$mr['ym'];
            $plays = (int)$mr['plays'];
            if ($ym === $currentMonthKey && $plays > 0) {
                $hasCurrentMonthPlays = true;
            }
            $months[] = [
                'key' => $ym,
                'label' => self::formatMonthLabel($ym),
                'plays' => $plays,
                'total' => (int)$mr['total'],
            ];
        }

        $requestedMonth = trim((string)$month);
        if ($requestedMonth === 'all') {
            $selectedMonth = 'all';
        } elseif (preg_match('/^\d{4}-\d{2}$/', $requestedMonth) === 1) {
            $selectedMonth = $requestedMonth;
        } elseif ($hasCurrentMonthPlays || empty($months)) {
            $selectedMonth = $currentMonthKey;
        } else {
            $selectedMonth = $months[0]['key'];
        }

        if ($selectedMonth === 'all') {
            $stmt = $pdo->prepare("
                SELECT video_id, title, artist, duration_sec, thumbnail_url,
                       source_type, outcome, requested_by, requested_ip, played_at,
                       strftime('%Y-%m-%d', played_at, :tz) AS local_day,
                       CAST(strftime('%H', played_at, :tz) AS INTEGER) AS local_hour
                FROM playback_history
                WHERE played_at != ''
                ORDER BY played_at ASC, id ASC
            ");
            $stmt->execute([':tz' => $tzMod]);
        } else {
            $stmt = $pdo->prepare("
                SELECT video_id, title, artist, duration_sec, thumbnail_url,
                       source_type, outcome, requested_by, requested_ip, played_at,
                       strftime('%Y-%m-%d', played_at, :tz) AS local_day,
                       CAST(strftime('%H', played_at, :tz) AS INTEGER) AS local_hour
                FROM playback_history
                WHERE played_at != '' AND strftime('%Y-%m', played_at, :tz) = :ym
                ORDER BY played_at ASC, id ASC
            ");
            $stmt->execute([':tz' => $tzMod, ':ym' => $selectedMonth]);
        }

        $rows = $stmt->fetchAll();
        $deviceNames = $this->db->getAllClientDeviceNames();

        $totalPlays = 0;
        $totalSkips = 0;
        $totalErrors = 0;
        $knownDurationSec = 0;
        $durationTrackedPlays = 0;
        $requestPlays = 0;
        $autoradioPlays = 0;
        $songsMap = [];
        $artistsMap = [];
        $requestersMap = [];
        $skippedMap = [];
        $dayPlayCounts = [];
        $hourlyCounts = array_fill(0, 24, 0);

        foreach ($rows as $row) {
            $vid = (string)$row['video_id'];
            $title = (string)$row['title'];
            $artist = trim((string)$row['artist']);
            $dur = max(0, (int)$row['duration_sec']);
            $thumb = trim((string)$row['thumbnail_url']);
            if ($thumb === '' && $vid !== '') {
                $thumb = 'https://i.ytimg.com/vi/' . $vid . '/hqdefault.jpg';
            }
            $sourceType = (string)$row['source_type'];
            $outcome = (string)$row['outcome'];
            $reqBy = trim((string)$row['requested_by']);
            $reqIp = trim((string)$row['requested_ip']);
            $localDay = (string)($row['local_day'] ?? '');
            $localHour = max(0, min(23, (int)($row['local_hour'] ?? 0)));

            if ($outcome === 'played') {
                $totalPlays++;
                if ($dur > 0) {
                    $knownDurationSec += $dur;
                    $durationTrackedPlays++;
                }
                if ($sourceType === 'autoradio') {
                    $autoradioPlays++;
                } else {
                    $requestPlays++;
                }
                if ($localDay !== '') {
                    $dayPlayCounts[$localDay] = ($dayPlayCounts[$localDay] ?? 0) + 1;
                }
                $hourlyCounts[$localHour]++;

                if (!isset($songsMap[$vid])) {
                    $songsMap[$vid] = [
                        'video_id' => $vid,
                        'title' => $title,
                        'artist' => $artist,
                        'thumbnail_url' => $thumb,
                        'plays' => 0,
                        'total_duration_sec' => 0,
                    ];
                }
                $songsMap[$vid]['plays']++;
                $songsMap[$vid]['total_duration_sec'] += $dur;
                if ($songsMap[$vid]['artist'] === '' && $artist !== '') {
                    $songsMap[$vid]['artist'] = $artist;
                }
                if ($thumb !== '') {
                    $songsMap[$vid]['thumbnail_url'] = $thumb;
                }

                if ($artist !== '') {
                    $artistKey = function_exists('mb_strtolower') ? mb_strtolower($artist, 'UTF-8') : strtolower($artist);
                    if (!isset($artistsMap[$artistKey])) {
                        $artistsMap[$artistKey] = [
                            'artist' => $artist,
                            'plays' => 0,
                            'track_counts' => [],
                            'thumbnail_url' => $thumb,
                            'sample_video_id' => $vid,
                        ];
                    }
                    $artistsMap[$artistKey]['plays']++;
                    $artistsMap[$artistKey]['track_counts'][$title] = ($artistsMap[$artistKey]['track_counts'][$title] ?? 0) + 1;
                    if ($artistsMap[$artistKey]['thumbnail_url'] === '' && $thumb !== '') {
                        $artistsMap[$artistKey]['thumbnail_url'] = $thumb;
                        $artistsMap[$artistKey]['sample_video_id'] = $vid;
                    }
                }
            } elseif ($outcome === 'skipped') {
                $totalSkips++;
                if (!isset($skippedMap[$vid])) {
                    $skippedMap[$vid] = [
                        'video_id' => $vid,
                        'title' => $title,
                        'artist' => $artist,
                        'thumbnail_url' => $thumb,
                        'skips' => 0,
                    ];
                }
                $skippedMap[$vid]['skips']++;
            } elseif ($outcome === 'error') {
                $totalErrors++;
            }

            if ($sourceType !== 'autoradio' && $reqBy !== 'Auto-Radio YT Music' && ($outcome === 'played' || $outcome === 'skipped')) {
                [$actorKey, $actorLabel] = self::resolveRecapActor($reqBy, $reqIp, (string)($deviceNames[$reqIp] ?? ''));
                if (!isset($requestersMap[$actorKey])) {
                    $requestersMap[$actorKey] = [
                        'label' => $actorLabel,
                        'ip' => $reqIp,
                        'requests' => 0,
                        'played' => 0,
                        'skipped' => 0,
                        'track_counts' => [],
                    ];
                }
                $requestersMap[$actorKey]['requests']++;
                if ($outcome === 'played') {
                    $requestersMap[$actorKey]['played']++;
                } else {
                    $requestersMap[$actorKey]['skipped']++;
                }
                $requestersMap[$actorKey]['track_counts'][$title] = ($requestersMap[$actorKey]['track_counts'][$title] ?? 0) + 1;
            }
        }

        $topSongs = array_values($songsMap);
        usort($topSongs, static function (array $a, array $b): int {
            return ($b['plays'] <=> $a['plays']) ?: ($b['total_duration_sec'] <=> $a['total_duration_sec']) ?: strcmp($a['title'], $b['title']);
        });
        $topSongs = array_slice($topSongs, 0, 10);
        $bannedSets = $this->loadBannedSets();
        foreach ($topSongs as &$ts) {
            $st = $activeMap[$ts['video_id']] ?? null;
            if ($st === null && $this->matchesBannedSets($bannedSets, (string)$ts['video_id'], (string)$ts['title'], (string)$ts['artist'])) {
                $st = 'banned';
            }
            $ts['queue_status'] = $st;
        }
        unset($ts);

        $topArtists = [];
        foreach ($artistsMap as $ar) {
            arsort($ar['track_counts']);
            $topSongTitle = (string)(array_key_first($ar['track_counts']) ?? '');
            $topArtists[] = [
                'artist' => $ar['artist'],
                'plays' => $ar['plays'],
                'unique_tracks' => count($ar['track_counts']),
                'top_song' => $topSongTitle,
                'thumbnail_url' => $ar['thumbnail_url'],
                'sample_video_id' => $ar['sample_video_id'],
            ];
        }
        usort($topArtists, static function (array $a, array $b): int {
            return ($b['plays'] <=> $a['plays']) ?: ($b['unique_tracks'] <=> $a['unique_tracks']) ?: strcmp($a['artist'], $b['artist']);
        });
        $topArtists = array_slice($topArtists, 0, 6);

        $topRequesters = [];
        foreach ($requestersMap as $rq) {
            arsort($rq['track_counts']);
            $topReqTrack = (string)(array_key_first($rq['track_counts']) ?? '');
            $topRequesters[] = [
                'label' => $rq['label'],
                'requests' => $rq['requests'],
                'played' => $rq['played'],
                'skipped' => $rq['skipped'],
                'top_song' => $topReqTrack,
            ];
        }
        usort($topRequesters, static function (array $a, array $b): int {
            return ($b['requests'] <=> $a['requests']) ?: ($b['played'] <=> $a['played']) ?: strcmp($a['label'], $b['label']);
        });
        $topRequesters = array_slice($topRequesters, 0, 6);

        $topSkipped = array_values($skippedMap);
        usort($topSkipped, static function (array $a, array $b): int {
            return ($b['skips'] <=> $a['skips']) ?: strcmp($a['title'], $b['title']);
        });
        $topSkipped = array_slice($topSkipped, 0, 3);

        $peakHour = null;
        $peakHourCount = 0;
        if ($totalPlays > 0) {
            foreach ($hourlyCounts as $hr => $cnt) {
                if ($cnt > $peakHourCount) {
                    $peakHourCount = $cnt;
                    $peakHour = $hr;
                }
            }
        }

        $peakDay = null;
        if (!empty($dayPlayCounts)) {
            arsort($dayPlayCounts);
            $bestDate = (string)array_key_first($dayPlayCounts);
            $peakDay = [
                'date' => $bestDate,
                'label' => self::formatDateLabel($bestDate),
                'plays' => (int)$dayPlayCounts[$bestDate],
            ];
        }

        $totalOutcomes = $totalPlays + $totalSkips;
        $skipRate = $totalOutcomes > 0 ? (int)round(($totalSkips / $totalOutcomes) * 100) : 0;
        $uniqueSongs = count($songsMap);
        $uniqueArtists = count($artistsMap);
        $topSongPlays = !empty($topSongs) ? (int)$topSongs[0]['plays'] : 0;

        $vibe = self::computeRecapVibe(
            $totalPlays,
            $uniqueSongs,
            $uniqueArtists,
            $requestPlays,
            $autoradioPlays,
            $skipRate,
            $topSongPlays,
            $peakHour
        );

        return [
            'selected_month' => $selectedMonth,
            'selected_month_label' => $selectedMonth === 'all' ? 'Semua Waktu' : self::formatMonthLabel($selectedMonth),
            'current_month' => $currentMonthKey,
            'months' => $months,
            'summary' => [
                'total_plays' => $totalPlays,
                'total_skips' => $totalSkips,
                'total_errors' => $totalErrors,
                'unique_songs' => $uniqueSongs,
                'unique_artists' => $uniqueArtists,
                'known_duration_sec' => $knownDurationSec,
                'duration_tracked_plays' => $durationTrackedPlays,
                'request_plays' => $requestPlays,
                'autoradio_plays' => $autoradioPlays,
                'skip_rate' => $skipRate,
                'active_days' => count($dayPlayCounts),
                'peak_hour' => $peakHour,
                'peak_hour_count' => $peakHourCount,
                'peak_day' => $peakDay,
                'vibe' => $vibe,
            ],
            'top_songs' => $topSongs,
            'top_artists' => $topArtists,
            'top_requesters' => $topRequesters,
            'top_skipped' => $topSkipped,
            'hourly_counts' => $hourlyCounts,
        ];
    }

    private function estimatePlaybackProgress(array $state, array $item, string $outcome, bool $fromNaturalEnd): array
    {
        $dur = max(0, (int)($item['duration_sec'] ?? 0));
        if ($outcome === 'error') {
            return ['listened_sec' => 0, 'completion_pct' => 0];
        }
        if ($fromNaturalEnd && $outcome === 'played') {
            return [
                'listened_sec' => $dur > 0 ? $dur : null,
                'completion_pct' => 100,
            ];
        }

        $rawTime = max(0.0, (float)($state['playback_time'] ?? 0.0));
        $updatedMs = (int)($state['updated_at_ms'] ?? 0);
        if (!empty($state['is_playing']) && $updatedMs > 0) {
            $nowMs = (int)floor(microtime(true) * 1000);
            $driftSec = ($nowMs - $updatedMs) / 1000.0;
            if ($driftSec > 0.0 && $driftSec < 15.0) {
                $rawTime += $driftSec;
            }
        }

        if ($outcome === 'played' && $rawTime <= 0.0) {
            return [
                'listened_sec' => $dur > 0 ? $dur : null,
                'completion_pct' => 100,
            ];
        }

        $listened = (int)round($rawTime);
        if ($dur > 0 && $listened > $dur) {
            $listened = $dur;
        }
        $pct = $dur > 0 ? max(0, min(100, (int)round(($listened / $dur) * 100))) : null;
        return [
            'listened_sec' => max(0, $listened),
            'completion_pct' => $pct,
        ];
    }

    private function recordPlaybackHistory(
        array $item,
        string $outcome,
        string $playedAt,
        ?int $listenedSec = null,
        ?int $completionPct = null
    ): void {
        $vid = trim((string)($item['video_id'] ?? ''));
        if ($vid === '') {
            return;
        }
        $validOutcome = in_array($outcome, ['played', 'skipped', 'error'], true) ? $outcome : 'played';
        $this->db->pdo()->prepare('
            INSERT INTO playback_history (
                queue_item_id, video_id, title, artist, album, duration_sec, thumbnail_url,
                source_type, outcome, requested_by, requested_ip, played_at, listened_sec, completion_pct
            ) VALUES (
                :qid, :vid, :title, :artist, :album, :dsec, :thumb,
                :stype, :outcome, :rby, :rip, :pat, :lsec, :cpct
            )
        ')->execute([
            ':qid' => isset($item['id']) ? (int)$item['id'] : null,
            ':vid' => $vid,
            ':title' => (string)($item['title'] ?? 'Untitled Track'),
            ':artist' => (string)($item['artist'] ?? ''),
            ':album' => (string)($item['album'] ?? ''),
            ':dsec' => max(0, (int)($item['duration_sec'] ?? 0)),
            ':thumb' => (string)($item['thumbnail_url'] ?? ''),
            ':stype' => (string)($item['source_type'] ?? 'request'),
            ':outcome' => $validOutcome,
            ':rby' => (string)($item['requested_by'] ?? 'Device'),
            ':rip' => (string)($item['requested_ip'] ?? '127.0.0.1'),
            ':pat' => $playedAt !== '' ? $playedAt : date('c'),
            ':lsec' => $listenedSec,
            ':cpct' => $completionPct,
        ]);
    }

    private static function formatMonthLabel(string $ym): string
    {
        if (preg_match('/^(\d{4})-(\d{2})$/', $ym, $m) !== 1) {
            return $ym;
        }
        $names = [
            '01' => 'Januari', '02' => 'Februari', '03' => 'Maret', '04' => 'April',
            '05' => 'Mei', '06' => 'Juni', '07' => 'Juli', '08' => 'Agustus',
            '09' => 'September', '10' => 'Oktober', '11' => 'November', '12' => 'Desember',
        ];
        return ($names[$m[2]] ?? $m[2]) . ' ' . $m[1];
    }

    private static function formatDateLabel(string $ymd): string
    {
        if (preg_match('/^(\d{4})-(\d{2})-(\d{2})$/', $ymd, $m) !== 1) {
            return $ymd;
        }
        $names = [
            '01' => 'Jan', '02' => 'Feb', '03' => 'Mar', '04' => 'Apr',
            '05' => 'Mei', '06' => 'Jun', '07' => 'Jul', '08' => 'Agu',
            '09' => 'Sep', '10' => 'Okt', '11' => 'Nov', '12' => 'Des',
        ];
        return ltrim($m[3], '0') . ' ' . ($names[$m[2]] ?? $m[2]) . ' ' . $m[1];
    }

    private static function resolveRecapActor(string $requestedBy, string $requestedIp, string $detectedDeviceName = ''): array
    {
        $cleanName = trim($requestedBy);
        $lowerName = function_exists('mb_strtolower') ? mb_strtolower($cleanName, 'UTF-8') : strtolower($cleanName);
        if ($cleanName !== '' && $lowerName !== 'teman') {
            return ['nick:' . $lowerName, $cleanName];
        }
        if ($requestedIp === '' || NetworkHelper::isLocalhostIp($requestedIp)) {
            return ['ip:host', 'Host PC'];
        }
        $cleanDev = trim($detectedDeviceName);
        if ($cleanDev !== '') {
            if (!str_contains($cleanDev, ' (.')) {
                $devLower = function_exists('mb_strtolower') ? mb_strtolower($cleanDev, 'UTF-8') : strtolower($cleanDev);
                return ['nick:' . $devLower, $cleanDev];
            }
            return ['ip:' . $requestedIp, $cleanDev];
        }
        return ['ip:' . $requestedIp, 'Device (' . NetworkHelper::formatIpSuffix($requestedIp) . ')'];
    }

    private static function computeRecapVibe(
        int $totalPlays,
        int $uniqueSongs,
        int $uniqueArtists,
        int $requestPlays,
        int $autoradioPlays,
        int $skipRate,
        int $topSongPlays,
        ?int $peakHour
    ): array {
        if ($totalPlays === 0) {
            return [
                'badge' => 'Standby',
                'title' => 'Belum Ada Jejak Musik',
                'desc' => 'Putar atau antrekan lagu dulu untuk membuka Recap periode ini.',
            ];
        }
        if ($topSongPlays >= 4 && ($topSongPlays / $totalPlays) >= 0.08) {
            return [
                'badge' => 'Replay Addict',
                'title' => 'Lagu Andalan Satu Ruangan',
                'desc' => 'Ada lagu favorit yang terus diputar ulang (' . $topSongPlays . 'x) dan jadi anthem sesi kalian.',
            ];
        }
        if ($autoradioPlays > $requestPlays * 1.5) {
            return [
                'badge' => 'Auto-Radio Explorer',
                'title' => 'Mengalir Bareng YT Music',
                'desc' => 'Sebagian besar lagu berasal dari kurasi otomatis Auto-Radio yang nyambung terus.',
            ];
        }
        if ($skipRate <= 12 && $totalPlays >= 15) {
            return [
                'badge' => 'Crowd Pleaser',
                'title' => 'Selera Satu Frekuensi',
                'desc' => 'Skip rate cuma ' . $skipRate . '% — hampir semua lagu yang masuk disukai bareng-bareng!',
            ];
        }
        if ($peakHour !== null && ($peakHour >= 22 || $peakHour <= 4)) {
            return [
                'badge' => 'Night Owl',
                'title' => 'Sesi Larut Malam',
                'desc' => 'Puncak putar lagu terjadi tengah malam di sekitar pukul ' . str_pad((string)$peakHour, 2, '0', STR_PAD_LEFT) . ':00.',
            ];
        }
        if ($uniqueArtists >= 15 && ($uniqueSongs / $totalPlays) >= 0.75) {
            return [
                'badge' => 'Genre Hopper',
                'title' => 'Penjelajah Lintas Artis',
                'desc' => $uniqueArtists . ' artis berbeda diputar — playlist ruangan penuh variasi dan kejutan!',
            ];
        }
        return [
            'badge' => 'LAN Party DJ',
            'title' => 'Panggung Request Teman',
            'desc' => 'Ruangan aktif diisi antrean pilihan bersama dan vibe musik tanpa henti.',
        ];
    }

    public function listBannedSongs(): array
    {
        return $this->db->pdo()->query('SELECT * FROM banned_songs ORDER BY id DESC')->fetchAll();
    }

    public function findBannedMatch(string $videoId, string $title = '', string $artist = ''): ?array
    {
        $pdo = $this->db->pdo();
        if ($videoId !== '') {
            $st = $pdo->prepare('SELECT * FROM banned_songs WHERE video_id = :vid LIMIT 1');
            $st->execute([':vid' => $videoId]);
            $row = $st->fetch();
            if ($row) {
                return $row;
            }
        }

        $banKey = self::buildBanKey($title, $artist);
        if ($banKey !== '') {
            $st2 = $pdo->prepare('SELECT * FROM banned_songs WHERE song_key = :sk AND song_key != "" LIMIT 1');
            $st2->execute([':sk' => $banKey]);
            $row2 = $st2->fetch();
            if ($row2) {
                return $row2;
            }
        }

        return null;
    }

    public function isBanned(string $videoId, string $title = '', string $artist = ''): bool
    {
        return $this->findBannedMatch($videoId, $title, $artist) !== null;
    }

    public function loadBannedSets(): array
    {
        $rows = $this->db->pdo()->query('SELECT video_id, song_key FROM banned_songs')->fetchAll();
        $videoIds = [];
        $songKeys = [];
        foreach ($rows as $row) {
            $vid = (string)($row['video_id'] ?? '');
            $sk = (string)($row['song_key'] ?? '');
            if ($vid !== '') {
                $videoIds[$vid] = true;
            }
            if ($sk !== '') {
                $songKeys[$sk] = true;
            }
        }
        return ['video_ids' => $videoIds, 'song_keys' => $songKeys];
    }

    private function matchesBannedSets(array $bannedSets, string $videoId, string $title = '', string $artist = ''): bool
    {
        if ($videoId !== '' && isset($bannedSets['video_ids'][$videoId])) {
            return true;
        }
        $banKey = self::buildBanKey($title, $artist);
        return $banKey !== '' && isset($bannedSets['song_keys'][$banKey]);
    }

    public function banSong(
        array $track,
        string $reason = '',
        string $actorName = 'Host',
        string $actorIp = '127.0.0.1'
    ): array {
        $videoId = trim((string)($track['video_id'] ?? $track['videoId'] ?? ''));
        if (!Bootstrap::isValidVideoId($videoId)) {
            throw new \InvalidArgumentException('Video ID YouTube tidak valid.');
        }

        $title = Bootstrap::cleanText((string)($track['title'] ?? ''), 140);
        $artist = Bootstrap::cleanText((string)($track['artist'] ?? ''), 100);
        $thumbnail = trim((string)($track['thumbnail_url'] ?? $track['thumbnail'] ?? ''));
        $cleanReason = Bootstrap::cleanText($reason, 120);

        $pdo = $this->db->pdo();

        // Fill missing metadata from local history if available before calling YouTube.
        if ($title === '') {
            $mStmt = $pdo->prepare('
                SELECT title, artist, thumbnail_url FROM queue_items
                WHERE video_id = :vid AND title != ""
                ORDER BY id DESC LIMIT 1
            ');
            $mStmt->execute([':vid' => $videoId]);
            $localMeta = $mStmt->fetch();
            if (!$localMeta) {
                $mStmt2 = $pdo->prepare('
                    SELECT title, artist, thumbnail_url FROM playback_history
                    WHERE video_id = :vid AND title != ""
                    ORDER BY id DESC LIMIT 1
                ');
                $mStmt2->execute([':vid' => $videoId]);
                $localMeta = $mStmt2->fetch();
            }
            if ($localMeta) {
                $title = Bootstrap::cleanText((string)$localMeta['title'], 140);
                $artist = Bootstrap::cleanText((string)$localMeta['artist'], 100);
                $thumbnail = trim((string)$localMeta['thumbnail_url']);
            }
        }

        if ($title === '') {
            try {
                $info = $this->ytm->getTrackInfo($videoId);
                $tr = $info['track'] ?? [];
                $title = Bootstrap::cleanText((string)($tr['title'] ?? ''), 140);
                $artist = Bootstrap::cleanText((string)($tr['artist'] ?? ''), 100);
                $thumbnail = trim((string)($tr['thumbnail'] ?? ''));
            } catch (\Throwable $e) {
                // Non-fatal; fallback title below.
            }
        }

        if ($title === '') {
            $title = 'YouTube Track (' . $videoId . ')';
        }
        if ($thumbnail === '') {
            $thumbnail = 'https://i.ytimg.com/vi/' . $videoId . '/hqdefault.jpg';
        }

        $songKey = self::buildBanKey($title, $artist);

        $pdo->prepare('
            INSERT INTO banned_songs (video_id, song_key, title, artist, thumbnail_url, reason, banned_by, created_at)
            VALUES (:vid, :sk, :title, :artist, :thumb, :reason, :by, :at)
            ON CONFLICT(video_id) DO UPDATE SET
                song_key = excluded.song_key,
                title = excluded.title,
                artist = CASE WHEN excluded.artist != "" THEN excluded.artist ELSE banned_songs.artist END,
                thumbnail_url = CASE WHEN excluded.thumbnail_url != "" THEN excluded.thumbnail_url ELSE banned_songs.thumbnail_url END,
                reason = excluded.reason,
                banned_by = excluded.banned_by,
                created_at = excluded.created_at
        ')->execute([
            ':vid' => $videoId,
            ':sk' => $songKey,
            ':title' => $title,
            ':artist' => $artist,
            ':thumb' => $thumbnail,
            ':reason' => $cleanReason,
            ':by' => Bootstrap::cleanText($actorName, 32) ?: 'Host',
            ':at' => date('c'),
        ]);

        // Skip immediately if a matching track is currently playing.
        $state = $this->db->getPlayerState();
        if (!empty($state['current_queue_id'])) {
            $curStmt = $pdo->prepare('SELECT id, video_id, title, artist FROM queue_items WHERE id = :id');
            $curStmt->execute([':id' => $state['current_queue_id']]);
            $cur = $curStmt->fetch();
            if ($cur) {
                $curMatches = (string)$cur['video_id'] === $videoId
                    || ($songKey !== '' && self::buildBanKey((string)$cur['title'], (string)$cur['artist']) === $songKey);
                if ($curMatches) {
                    $this->advanceNext(true, 'skipped', (int)$state['current_queue_id']);
                }
            }
        }

        // Purge matching pending items (both exact video_id and song_key variants).
        $pdo->prepare("DELETE FROM queue_items WHERE status = 'pending' AND video_id = :vid")
            ->execute([':vid' => $videoId]);
        if ($songKey !== '') {
            $pendingRows = $pdo->query("SELECT id, title, artist FROM queue_items WHERE status = 'pending'")->fetchAll();
            $delIds = [];
            foreach ($pendingRows as $pr) {
                if (self::buildBanKey((string)$pr['title'], (string)$pr['artist']) === $songKey) {
                    $delIds[] = (int)$pr['id'];
                }
            }
            if (!empty($delIds)) {
                $placeholders = implode(',', array_fill(0, count($delIds), '?'));
                $pdo->prepare("DELETE FROM queue_items WHERE id IN ({$placeholders})")->execute($delIds);
            }
        }

        $this->db->logActivity($actorName, $actorIp, 'ban', $title, $cleanReason !== '' ? $cleanReason : 'Lagu di-ban oleh Host');

        $out = $pdo->prepare('SELECT * FROM banned_songs WHERE video_id = :vid LIMIT 1');
        $out->execute([':vid' => $videoId]);
        return (array)($out->fetch() ?: []);
    }

    /**
     * Pick up to 2 distinct non-banned seed video IDs representing the room's current & recent taste.
     */
    public function getExploreSeedVideoIds(): array
    {
        $pdo = $this->db->pdo();
        $banned = $this->loadBannedSets();
        $profile = $this->taste->buildProfile();
        $suppressedVids = $profile['suppressed_video_ids'] ?? [];
        $tracksProfile = $profile['tracks'] ?? [];
        $seeds = [];
        $seenVids = [];
        $seenArtists = [];

        $consider = function (array $row) use (&$seeds, &$seenVids, &$seenArtists, $banned, $suppressedVids, $tracksProfile): bool {
            $vid = trim((string)($row['video_id'] ?? ''));
            $title = (string)($row['title'] ?? '');
            $artist = (string)($row['artist'] ?? '');
            if (!Bootstrap::isValidVideoId($vid) || isset($seenVids[$vid]) || isset($suppressedVids[$vid])) {
                return false;
            }
            if ($this->matchesBannedSets($banned, $vid, $title, $artist)) {
                return false;
            }
            if (isset($tracksProfile[$vid]) && (float)$tracksProfile[$vid]['score'] < -0.5) {
                return false;
            }
            $artistNorm = TasteEngine::extractPrimaryArtist($artist);
            if (count($seeds) >= 1 && $artistNorm !== '' && isset($seenArtists[$artistNorm])) {
                return false;
            }
            $seeds[] = $vid;
            $seenVids[$vid] = true;
            if ($artistNorm !== '') {
                $seenArtists[$artistNorm] = true;
            }
            return count($seeds) >= 2;
        };

        $state = $this->db->getPlayerState();
        if (!empty($state['current_queue_id'])) {
            $curStmt = $pdo->prepare('SELECT video_id, title, artist FROM queue_items WHERE id = :id LIMIT 1');
            $curStmt->execute([':id' => $state['current_queue_id']]);
            $cur = $curStmt->fetch();
            if ($cur && $consider($cur)) {
                return $seeds;
            }
        }

        $recentQueue = $pdo->query("
            SELECT video_id, title, artist FROM queue_items
            WHERE source_type IN ('request', 'playlist') AND status IN ('pending', 'playing', 'played')
            ORDER BY CASE WHEN status = 'pending' THEN 0 ELSE 1 END, id DESC
            LIMIT 15
        ")->fetchAll();
        foreach ($recentQueue as $row) {
            if ($consider($row)) {
                return $seeds;
            }
        }

        // Fill remaining seed slot with room's top time-decayed favorite track from a distinct artist
        $favSeeds = $this->taste->pickFavoriteSeedVideoIds($profile, array_keys($seenVids), array_keys($seenArtists), 2 - count($seeds));
        foreach ($favSeeds as $fvid) {
            if (!isset($banned['video_ids'][$fvid])) {
                $seeds[] = $fvid;
                $seenVids[$fvid] = true;
                if (count($seeds) >= 2) {
                    return $seeds;
                }
            }
        }

        $recentHist = $pdo->query("
            SELECT video_id, title, artist FROM playback_history
            WHERE outcome = 'played'
            ORDER BY id DESC
            LIMIT 15
        ")->fetchAll();
        foreach ($recentHist as $row) {
            if ($consider($row)) {
                return $seeds;
            }
        }

        return $seeds;
    }

    public function unbanSong(int $banId, string $actorName = 'Host', string $actorIp = '127.0.0.1'): bool
    {
        $pdo = $this->db->pdo();
        $stmt = $pdo->prepare('SELECT * FROM banned_songs WHERE id = :id');
        $stmt->execute([':id' => $banId]);
        $row = $stmt->fetch();
        if (!$row) {
            return false;
        }
        $pdo->prepare('DELETE FROM banned_songs WHERE id = :id')->execute([':id' => $banId]);
        $this->db->logActivity($actorName, $actorIp, 'unban', (string)$row['title'], 'Lagu dibuka kembali dari ban');
        return true;
    }
}
