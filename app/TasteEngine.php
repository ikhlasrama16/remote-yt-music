<?php

declare(strict_types=1);

namespace App;

use PDO;

/**
 * Lightweight, SQLite-backed Taste & Reranking Engine.
 * Learns room preferences from playback completion, quick skips, manual requests,
 * Auto-Radio validation, and bans with exponential time-decay.
 */
final class TasteEngine
{
    private Database $db;

    public function __construct(Database $db)
    {
        $this->db = $db;
    }

    public static function extractPrimaryArtist(string $artist): string
    {
        $clean = trim($artist);
        if ($clean === '') {
            return '';
        }
        // Strip metadata suffixes like "Bernadya • 2024" or "Tulus • Monokrom"
        $beforeBullet = trim((string)(explode('•', $clean)[0] ?? ''));
        $lower = function_exists('mb_strtolower')
            ? mb_strtolower($beforeBullet, 'UTF-8')
            : strtolower($beforeBullet);

        $parts = preg_split('/[,&]+|\s+[x×]\s+|\bfeat\.?\b|\bft\.?\b/iu', $lower) ?: [];
        $primary = trim((string)($parts[0] ?? ''));
        $primary = trim((string)(preg_replace('/\s+-\s+topic$/i', '', $primary) ?? $primary));
        $primary = trim((string)(preg_replace('/\s+/', ' ', $primary) ?? $primary));

        if ($primary === '' || in_array($primary, ['youtube music', 'various artists', 'unknown', 'official', 'vevo', 'auto-radio yt music'], true)) {
            return '';
        }
        return $primary;
    }

    /**
     * Build a time-decayed taste profile from persistent playback_history + banned_songs.
     */
    public function buildProfile(int $tzOffsetMinutes = 420, int $maxRows = 1500): array
    {
        $pdo = $this->db->pdo();
        $stmt = $pdo->prepare('
            SELECT video_id, title, artist, duration_sec, source_type, outcome,
                   played_at, listened_sec, completion_pct
            FROM playback_history
            ORDER BY id DESC
            LIMIT :lim
        ');
        $stmt->bindValue(':lim', max(50, min(4000, $maxRows)), PDO::PARAM_INT);
        $stmt->execute();
        $rows = $stmt->fetchAll();

        $nowTs = time();
        $tracks = [];
        $songKeys = [];
        $artists = [];
        $hourlyArtists = [];
        $totalEvents = 0;

        foreach ($rows as $row) {
            $vid = trim((string)($row['video_id'] ?? ''));
            if ($vid === '') {
                continue;
            }
            $totalEvents++;
            $title = trim((string)($row['title'] ?? ''));
            $artistRaw = trim((string)($row['artist'] ?? ''));
            $artistKey = self::extractPrimaryArtist($artistRaw);
            $songKey = QueueEngine::normalizeSongKey($title, $artistRaw);
            $sourceType = (string)($row['source_type'] ?? 'request');
            $outcome = (string)($row['outcome'] ?? 'played');
            $playedAt = (string)($row['played_at'] ?? '');
            $ts = $playedAt !== '' ? (@strtotime($playedAt) ?: $nowTs) : $nowTs;
            $ageDays = max(0.0, ($nowTs - $ts) / 86400.0);
            // Exponential time-decay with 21-day half-life, floored at 0.15
            $decay = max(0.15, exp(-0.69314718 * $ageDays / 21.0));
            $localHour = (int)gmdate('G', $ts + ($tzOffsetMinutes * 60));

            $listened = ($row['listened_sec'] !== null && $row['listened_sec'] !== '') ? max(0, (int)$row['listened_sec']) : null;
            $comp = ($row['completion_pct'] !== null && $row['completion_pct'] !== '') ? max(0, min(100, (int)$row['completion_pct'])) : null;

            $isHuman = ($sourceType === 'request' || $sourceType === 'playlist');
            $isAuto = ($sourceType === 'autoradio');

            $trackDelta = 0.0;
            $artistDelta = 0.0;
            $isPlay = false;
            $isSkip = false;
            $isQuickSkip = false;

            if ($outcome === 'played') {
                if ($comp !== null && $comp < 50) {
                    $base = $isHuman ? 0.6 : 0.25;
                } else {
                    $base = $isHuman ? 2.2 : 1.35;
                }
                $trackDelta = $base * $decay;
                $artistDelta = $base * $decay;
                $isPlay = true;
            } elseif ($outcome === 'skipped') {
                if ($comp !== null && $comp >= 75) {
                    // Late skip near outro: treat as mild positive, not dislike
                    $trackDelta = 0.45 * $decay;
                    $artistDelta = 0.45 * $decay;
                    $isPlay = true;
                } elseif ($comp !== null && $comp >= 30) {
                    $base = $isAuto ? -1.0 : -0.6;
                    $trackDelta = $base * $decay;
                    $artistDelta = $base * 0.8 * $decay;
                    $isSkip = true;
                } elseif ($comp !== null || $listened !== null) {
                    // Quick skip (<30% or <25s): strong negative signal
                    $base = $isAuto ? -2.6 : -1.6;
                    $trackDelta = $base * $decay;
                    $artistDelta = $base * 0.85 * $decay;
                    $isSkip = true;
                    $isQuickSkip = true;
                } else {
                    // Legacy pre-duration skip
                    $base = $isAuto ? -1.9 : -1.1;
                    $trackDelta = $base * $decay;
                    $artistDelta = $base * 0.75 * $decay;
                    $isSkip = true;
                }
            } elseif ($outcome === 'error') {
                // Embed failure shouldn't penalize the artist
                $trackDelta = -0.6 * $decay;
            }

            if (!isset($tracks[$vid])) {
                $tracks[$vid] = [
                    'video_id' => $vid,
                    'title' => $title,
                    'artist' => $artistRaw,
                    'artist_key' => $artistKey,
                    'score' => 0.0,
                    'plays' => 0,
                    'skips' => 0,
                    'quick_skips' => 0,
                    'requests' => 0,
                    'last_ts' => $ts,
                ];
            }
            $tracks[$vid]['score'] += $trackDelta;
            if ($isPlay) {
                $tracks[$vid]['plays']++;
            }
            if ($isSkip) {
                $tracks[$vid]['skips']++;
            }
            if ($isQuickSkip) {
                $tracks[$vid]['quick_skips']++;
            }
            if ($isHuman) {
                $tracks[$vid]['requests']++;
            }
            if ($ts > $tracks[$vid]['last_ts']) {
                $tracks[$vid]['last_ts'] = $ts;
            }

            if ($songKey !== '') {
                if (!isset($songKeys[$songKey])) {
                    $songKeys[$songKey] = [
                        'score' => 0.0,
                        'plays' => 0,
                        'skips' => 0,
                        'quick_skips' => 0,
                        'last_ts' => $ts,
                    ];
                }
                $songKeys[$songKey]['score'] += $trackDelta;
                if ($isPlay) {
                    $songKeys[$songKey]['plays']++;
                }
                if ($isSkip) {
                    $songKeys[$songKey]['skips']++;
                }
                if ($isQuickSkip) {
                    $songKeys[$songKey]['quick_skips']++;
                }
                if ($ts > $songKeys[$songKey]['last_ts']) {
                    $songKeys[$songKey]['last_ts'] = $ts;
                }
            }

            if ($artistKey !== '') {
                if (!isset($artists[$artistKey])) {
                    $artists[$artistKey] = [
                        'artist_key' => $artistKey,
                        'label' => trim((string)(explode('•', $artistRaw)[0] ?? $artistRaw)),
                        'score' => 0.0,
                        'plays' => 0,
                        'skips' => 0,
                        'quick_skips' => 0,
                        'requests' => 0,
                        'top_video_id' => $vid,
                        'top_track_score' => -999.0,
                    ];
                }
                $artists[$artistKey]['score'] += $artistDelta;
                if ($isPlay) {
                    $artists[$artistKey]['plays']++;
                }
                if ($isSkip) {
                    $artists[$artistKey]['skips']++;
                }
                if ($isQuickSkip) {
                    $artists[$artistKey]['quick_skips']++;
                }
                if ($isHuman) {
                    $artists[$artistKey]['requests']++;
                }
                if ($tracks[$vid]['score'] > $artists[$artistKey]['top_track_score']) {
                    $artists[$artistKey]['top_track_score'] = $tracks[$vid]['score'];
                    $artists[$artistKey]['top_video_id'] = $vid;
                }
                if ($artistDelta > 0) {
                    $hourlyArtists[$localHour][$artistKey] = ($hourlyArtists[$localHour][$artistKey] ?? 0.0) + $artistDelta;
                }
            }
        }

        // Factor banned songs into artist penalties & exclusion tracking
        $bannedRows = $pdo->query('SELECT video_id, song_key, title, artist FROM banned_songs')->fetchAll();
        $bannedArtistPenalties = [];
        foreach ($bannedRows as $bRow) {
            $ak = self::extractPrimaryArtist((string)($bRow['artist'] ?? ''));
            if ($ak === '') {
                continue;
            }
            $bannedArtistPenalties[$ak] = min(5.4, ($bannedArtistPenalties[$ak] ?? 0.0) + 1.8);
        }
        foreach ($bannedArtistPenalties as $ak => $pen) {
            if (!isset($artists[$ak])) {
                $artists[$ak] = [
                    'artist_key' => $ak,
                    'label' => ucwords($ak),
                    'score' => 0.0,
                    'plays' => 0,
                    'skips' => 0,
                    'quick_skips' => 0,
                    'requests' => 0,
                    'top_video_id' => '',
                    'top_track_score' => -999.0,
                ];
            }
            $artists[$ak]['score'] -= $pen;
        }

        // Build suppressed sets (tracks repeatedly skipped or freshly quick-skipped with 0 plays)
        $suppressedVids = [];
        $suppressedSongKeys = [];
        foreach ($tracks as $vid => $st) {
            $ageDays = max(0.0, ($nowTs - (int)$st['last_ts']) / 86400.0);
            if (
                ($st['skips'] >= 2 && $st['score'] <= -1.8)
                || ($st['quick_skips'] >= 1 && $st['plays'] === 0 && $ageDays <= 14.0)
            ) {
                $suppressedVids[$vid] = true;
            }
        }
        foreach ($songKeys as $sk => $st) {
            $ageDays = max(0.0, ($nowTs - (int)$st['last_ts']) / 86400.0);
            if (
                ($st['skips'] >= 2 && $st['score'] <= -1.8)
                || ($st['quick_skips'] >= 1 && $st['plays'] === 0 && $ageDays <= 14.0)
            ) {
                $suppressedSongKeys[$sk] = true;
            }
        }

        return [
            'total_events' => $totalEvents,
            'tracks' => $tracks,
            'song_keys' => $songKeys,
            'artists' => $artists,
            'hourly_artists' => $hourlyArtists,
            'suppressed_video_ids' => $suppressedVids,
            'suppressed_song_keys' => $suppressedSongKeys,
        ];
    }

    /**
     * Rerank candidate tracks (from YT Music Radio or Explore) using the room's taste profile
     * while preserving acoustic relevance and enforcing artist diversity + discovery.
     */
    public function rankCandidates(array $candidates, array $profile, array $options = []): array
    {
        if (count($candidates) <= 1) {
            return $candidates;
        }

        $mode = (string)($options['mode'] ?? 'autoradio');
        $limit = max(1, (int)($options['limit'] ?? count($candidates)));
        $recentArtists = array_flip(array_values(array_filter(array_map(
            static fn($a): string => self::extractPrimaryArtist((string)$a),
            (array)($options['recent_artists'] ?? [])
        ))));
        $tzOffsetMinutes = (int)($options['tz_offset_minutes'] ?? 420);
        $hour = isset($options['hour']) ? (int)$options['hour'] : (int)gmdate('G', time() + ($tzOffsetMinutes * 60));

        $tracksMap = $profile['tracks'] ?? [];
        $songKeysMap = $profile['song_keys'] ?? [];
        $artistsMap = $profile['artists'] ?? [];
        $hourlyMap = $profile['hourly_artists'] ?? [];
        $suppressedVids = $profile['suppressed_video_ids'] ?? [];
        $suppressedKeys = $profile['suppressed_song_keys'] ?? [];

        $scored = [];
        foreach (array_values($candidates) as $idx => $item) {
            if (!is_array($item)) {
                continue;
            }
            $vid = trim((string)($item['videoId'] ?? $item['video_id'] ?? ''));
            $title = trim((string)($item['title'] ?? ''));
            $artistRaw = trim((string)($item['artist'] ?? ''));
            $artistKey = self::extractPrimaryArtist($artistRaw);
            $songKey = QueueEngine::normalizeSongKey($title, $artistRaw);

            // Preserve YT Music similarity ordering as baseline
            $baseRel = max(0.0, 1.8 - ($idx * 0.06));

            $aStat = $artistKey !== '' ? ($artistsMap[$artistKey] ?? null) : null;
            $artistScore = $aStat ? (float)$aStat['score'] : 0.0;
            $artistAffinity = tanh($artistScore / 8.0) * 2.2;

            $tStat = ($vid !== '' && isset($tracksMap[$vid]))
                ? $tracksMap[$vid]
                : ($songKey !== '' && isset($songKeysMap[$songKey]) ? $songKeysMap[$songKey] : null);
            $trackScore = $tStat ? (float)$tStat['score'] : 0.0;
            $trackAffinity = tanh($trackScore / 4.0) * ($mode === 'autoradio' ? 1.8 : 1.4);

            // Time-of-day affinity (±1 hour window)
            $hourWeight = 0.0;
            if ($artistKey !== '') {
                foreach ([$hour, ($hour + 23) % 24, ($hour + 1) % 24] as $h) {
                    $hourWeight += (float)($hourlyMap[$h][$artistKey] ?? 0.0);
                }
            }
            $hourBonus = $hourWeight >= 1.5 ? min(0.45, tanh($hourWeight / 6.0) * 0.45) : 0.0;

            // Keep ~25-30% fresh discovery for unseen tracks from non-disliked artists
            $isUnseen = ($tStat === null);
            $exploreBonus = ($isUnseen && $artistScore >= -0.5) ? 0.35 : 0.0;

            // Avoid repeating an artist that was just played/queued
            $recentPenalty = ($artistKey !== '' && isset($recentArtists[$artistKey]))
                ? ($mode === 'autoradio' ? -1.6 : -0.4)
                : 0.0;

            $isSuppressed = ($vid !== '' && isset($suppressedVids[$vid]))
                || ($songKey !== '' && isset($suppressedKeys[$songKey]));
            $suppressPenalty = $isSuppressed ? ($mode === 'autoradio' ? -8.0 : -4.5) : 0.0;

            $total = $baseRel + $artistAffinity + $trackAffinity + $hourBonus + $exploreBonus + $recentPenalty + $suppressPenalty;

            if ($mode === 'explore') {
                if (!$isSuppressed && ($artistScore >= 4.0 || $trackScore >= 3.0)) {
                    $item['taste_reason'] = 'Favorit Ruangan';
                } elseif (!$isSuppressed && $isUnseen && $artistScore >= 1.2) {
                    $item['taste_reason'] = 'Cocok dengan Seleramu';
                }
            }

            $scored[] = [
                'item' => $item,
                'artist_key' => $artistKey,
                'score' => $total,
                'idx' => $idx,
                'suppressed' => $isSuppressed,
            ];
        }

        // Greedy diversity-aware selection (MMR-lite): prevents consecutive same-artist spam
        $selected = [];
        $artistPickedCounts = [];
        $lastArtistKey = '';
        $remaining = $scored;

        while (count($selected) < $limit && !empty($remaining)) {
            $bestPos = 0;
            $bestVal = -INF;
            foreach ($remaining as $pos => $cand) {
                $ak = $cand['artist_key'];
                $divPenalty = 0.0;
                if ($ak !== '') {
                    if ($ak === $lastArtistKey) {
                        $divPenalty += 2.0;
                    }
                    $prevCnt = $artistPickedCounts[$ak] ?? 0;
                    if ($prevCnt > 0) {
                        $divPenalty += 0.9 * $prevCnt;
                    }
                }
                $val = $cand['score'] - $divPenalty;
                if ($val > $bestVal) {
                    $bestVal = $val;
                    $bestPos = $pos;
                }
            }

            $picked = $remaining[$bestPos];
            array_splice($remaining, $bestPos, 1);
            $selected[] = $picked['item'];

            $ak = $picked['artist_key'];
            if ($ak !== '') {
                $lastArtistKey = $ak;
                $artistPickedCounts[$ak] = ($artistPickedCounts[$ak] ?? 0) + 1;
            }
        }

        return $selected;
    }

    /**
     * Pick top positive-scoring favorite track video_ids from distinct artists (for fallback seeding).
     */
    public function pickFavoriteSeedVideoIds(array $profile, array $excludeVids = [], array $excludeArtists = [], int $limit = 2): array
    {
        $tracks = array_values($profile['tracks'] ?? []);
        usort($tracks, static fn(array $a, array $b): int => $b['score'] <=> $a['score']);

        $exclV = array_flip($excludeVids);
        $exclA = array_flip(array_values(array_filter(array_map(
            static fn($a): string => self::extractPrimaryArtist((string)$a),
            $excludeArtists
        ))));
        $suppressed = $profile['suppressed_video_ids'] ?? [];

        $out = [];
        foreach ($tracks as $tr) {
            if (count($out) >= $limit) {
                break;
            }
            $vid = (string)($tr['video_id'] ?? '');
            $ak = (string)($tr['artist_key'] ?? '');
            if (!Bootstrap::isValidVideoId($vid) || isset($exclV[$vid]) || isset($suppressed[$vid])) {
                continue;
            }
            if ((float)($tr['score'] ?? 0) < 1.0) {
                break;
            }
            if ($ak !== '' && isset($exclA[$ak])) {
                continue;
            }
            $out[] = $vid;
            $exclV[$vid] = true;
            if ($ak !== '') {
                $exclA[$ak] = true;
            }
        }
        return $out;
    }

    /**
     * Summarize room taste insights for API / debugging / Recap UI.
     */
    public function getInsights(array $profile, int $limit = 8): array
    {
        $artists = array_values($profile['artists'] ?? []);

        $loved = array_values(array_filter($artists, static fn(array $a): bool => (float)$a['score'] > 1.0 && (int)$a['plays'] >= 2));
        usort($loved, static fn(array $a, array $b): int => $b['score'] <=> $a['score']);
        $loved = array_slice($loved, 0, $limit);

        $avoided = array_values(array_filter($artists, static fn(array $a): bool => (float)$a['score'] < -0.8 && (int)$a['skips'] >= 1));
        usort($avoided, static fn(array $a, array $b): int => $a['score'] <=> $b['score']);
        $avoided = array_slice($avoided, 0, $limit);

        $format = static function (array $a): array {
            $tot = max(1, (int)$a['plays'] + (int)$a['skips']);
            return [
                'artist' => (string)$a['label'],
                'score' => round((float)$a['score'], 2),
                'plays' => (int)$a['plays'],
                'skips' => (int)$a['skips'],
                'quick_skips' => (int)$a['quick_skips'],
                'skip_rate' => (int)round(((int)$a['skips'] / $tot) * 100),
            ];
        };

        return [
            'total_events' => (int)($profile['total_events'] ?? 0),
            'unique_artists' => count($artists),
            'suppressed_tracks_count' => count($profile['suppressed_video_ids'] ?? []),
            'loved_artists' => array_map($format, $loved),
            'avoided_artists' => array_map($format, $avoided),
        ];
    }
}
