<?php

declare(strict_types=1);

namespace App;

use PDO;

final class Database
{
    private PDO $pdo;
    private string $storageDir;

    public function __construct(string $baseDir)
    {
        $this->storageDir = rtrim($baseDir, '/\\') . DIRECTORY_SEPARATOR . 'storage';
        if (!is_dir($this->storageDir)) {
            mkdir($this->storageDir, 0775, true);
        }

        $dbPath = $this->storageDir . DIRECTORY_SEPARATOR . 'ytmusic.sqlite';
        $this->pdo = new PDO('sqlite:' . $dbPath, null, null, [
            PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
            PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
        ]);

        $this->pdo->exec('PRAGMA journal_mode = WAL;');
        $this->pdo->exec('PRAGMA busy_timeout = 3000;');
        $this->migrate();
        $this->seedDefaults();
    }

    public function pdo(): PDO
    {
        return $this->pdo;
    }

    public function storageDir(): string
    {
        return $this->storageDir;
    }

    private function migrate(): void
    {
        $this->pdo->exec("
            CREATE TABLE IF NOT EXISTS queue_items (
                id INTEGER PRIMARY KEY AUTOINCREMENT,
                video_id TEXT NOT NULL,
                title TEXT NOT NULL,
                artist TEXT NOT NULL DEFAULT '',
                album TEXT NOT NULL DEFAULT '',
                duration_text TEXT NOT NULL DEFAULT '',
                duration_sec INTEGER NOT NULL DEFAULT 0,
                thumbnail_url TEXT NOT NULL DEFAULT '',
                source_type TEXT NOT NULL DEFAULT 'request',
                playlist_id TEXT NOT NULL DEFAULT '',
                seed_video_id TEXT NOT NULL DEFAULT '',
                status TEXT NOT NULL DEFAULT 'pending',
                priority_order INTEGER DEFAULT NULL,
                retry_count INTEGER NOT NULL DEFAULT 0,
                error_note TEXT NOT NULL DEFAULT '',
                requested_by TEXT NOT NULL DEFAULT 'Teman',
                requested_ip TEXT NOT NULL DEFAULT '127.0.0.1',
                created_at TEXT NOT NULL,
                played_at TEXT DEFAULT NULL
            );
        ");

        $this->pdo->exec('CREATE INDEX IF NOT EXISTS idx_queue_status_order ON queue_items (status, source_type, priority_order, id);');
        $this->pdo->exec('CREATE INDEX IF NOT EXISTS idx_queue_video_status ON queue_items (video_id, status);');

        $this->pdo->exec("
            CREATE TABLE IF NOT EXISTS player_state (
                id INTEGER PRIMARY KEY CHECK (id = 1),
                current_queue_id INTEGER DEFAULT NULL,
                is_playing INTEGER NOT NULL DEFAULT 0,
                playback_time REAL NOT NULL DEFAULT 0,
                updated_at_ms INTEGER NOT NULL DEFAULT 0,
                shuffle_mode INTEGER NOT NULL DEFAULT 0,
                repeat_mode TEXT NOT NULL DEFAULT 'off',
                autoradio_enabled INTEGER NOT NULL DEFAULT 1,
                autoradio_mode TEXT NOT NULL DEFAULT 'smart',
                autoradio_seed_video_id TEXT NOT NULL DEFAULT '',
                autoradio_seed_label TEXT NOT NULL DEFAULT '',
                command_seq INTEGER NOT NULL DEFAULT 0,
                last_command TEXT NOT NULL DEFAULT '',
                last_error TEXT NOT NULL DEFAULT '',
                host_heartbeat_ms INTEGER NOT NULL DEFAULT 0
            );
        ");

        $cols = $this->pdo->query('PRAGMA table_info(player_state)')->fetchAll();
        $hasHb = false;
        foreach ($cols as $col) {
            if (($col['name'] ?? '') === 'host_heartbeat_ms') {
                $hasHb = true;
                break;
            }
        }
        if (!$hasHb) {
            $this->pdo->exec('ALTER TABLE player_state ADD COLUMN host_heartbeat_ms INTEGER NOT NULL DEFAULT 0');
        }

        $this->pdo->exec("
            CREATE TABLE IF NOT EXISTS settings (
                key TEXT PRIMARY KEY,
                value TEXT NOT NULL
            );
        ");

        $this->pdo->exec("
            CREATE TABLE IF NOT EXISTS rate_limits (
                client_key TEXT PRIMARY KEY,
                last_action_ms INTEGER NOT NULL
            );
        ");

        $this->pdo->exec("
            CREATE TABLE IF NOT EXISTS activity_logs (
                id INTEGER PRIMARY KEY AUTOINCREMENT,
                actor_name TEXT NOT NULL DEFAULT 'Teman',
                actor_ip TEXT NOT NULL DEFAULT '',
                action_type TEXT NOT NULL DEFAULT 'enqueue',
                track_title TEXT NOT NULL,
                detail TEXT NOT NULL DEFAULT '',
                created_at TEXT NOT NULL
            );
        ");

        $this->pdo->exec("
            CREATE TABLE IF NOT EXISTS vote_skips (
                queue_item_id INTEGER NOT NULL,
                client_ip TEXT NOT NULL,
                created_at TEXT NOT NULL,
                PRIMARY KEY (queue_item_id, client_ip)
            );
        ");

        $this->pdo->exec("
            CREATE TABLE IF NOT EXISTS api_cache (
                cache_key TEXT PRIMARY KEY,
                payload_json TEXT NOT NULL,
                expires_at INTEGER NOT NULL
            );
        ");

        $this->pdo->exec("
            CREATE TABLE IF NOT EXISTS playback_history (
                id INTEGER PRIMARY KEY AUTOINCREMENT,
                queue_item_id INTEGER DEFAULT NULL,
                video_id TEXT NOT NULL,
                title TEXT NOT NULL,
                artist TEXT NOT NULL DEFAULT '',
                album TEXT NOT NULL DEFAULT '',
                duration_sec INTEGER NOT NULL DEFAULT 0,
                thumbnail_url TEXT NOT NULL DEFAULT '',
                source_type TEXT NOT NULL DEFAULT 'request',
                outcome TEXT NOT NULL DEFAULT 'played',
                requested_by TEXT NOT NULL DEFAULT 'Teman',
                requested_ip TEXT NOT NULL DEFAULT '127.0.0.1',
                played_at TEXT NOT NULL
            );
        ");
        $this->pdo->exec('CREATE INDEX IF NOT EXISTS idx_playback_history_played_at ON playback_history (played_at);');
        $this->pdo->exec('CREATE INDEX IF NOT EXISTS idx_playback_history_video_outcome ON playback_history (video_id, outcome);');

        $phCols = [];
        foreach ($this->pdo->query('PRAGMA table_info(playback_history)')->fetchAll() as $col) {
            $phCols[(string)($col['name'] ?? '')] = true;
        }
        if (!isset($phCols['listened_sec'])) {
            $this->pdo->exec('ALTER TABLE playback_history ADD COLUMN listened_sec INTEGER DEFAULT NULL');
        }
        if (!isset($phCols['completion_pct'])) {
            $this->pdo->exec('ALTER TABLE playback_history ADD COLUMN completion_pct INTEGER DEFAULT NULL');
        }

        $this->pdo->exec("
            CREATE TABLE IF NOT EXISTS banned_songs (
                id INTEGER PRIMARY KEY AUTOINCREMENT,
                video_id TEXT NOT NULL UNIQUE,
                song_key TEXT NOT NULL DEFAULT '',
                title TEXT NOT NULL,
                artist TEXT NOT NULL DEFAULT '',
                thumbnail_url TEXT NOT NULL DEFAULT '',
                reason TEXT NOT NULL DEFAULT '',
                banned_by TEXT NOT NULL DEFAULT 'Host',
                created_at TEXT NOT NULL
            );
        ");
        $this->pdo->exec('CREATE INDEX IF NOT EXISTS idx_banned_songs_key ON banned_songs (song_key);');

        $this->pdo->exec("
            CREATE TABLE IF NOT EXISTS client_devices (
                ip TEXT PRIMARY KEY,
                lan_name TEXT NOT NULL DEFAULT '',
                ua_label TEXT NOT NULL DEFAULT '',
                display_name TEXT NOT NULL DEFAULT '',
                resolved_at INTEGER NOT NULL DEFAULT 0,
                updated_at TEXT NOT NULL
            );
        ");
    }

    private function seedDefaults(): void
    {
        $nowMs = (int)floor(microtime(true) * 1000);
        $this->pdo->prepare('
            INSERT OR IGNORE INTO player_state (
                id, current_queue_id, is_playing, playback_time, updated_at_ms,
                shuffle_mode, repeat_mode, autoradio_enabled, autoradio_mode,
                autoradio_seed_video_id, autoradio_seed_label, command_seq, last_command, last_error
            ) VALUES (
                1, NULL, 0, 0, :now_ms,
                0, "off", 1, "same_vibe",
                "", "", 0, "", ""
            )
        ')->execute([':now_ms' => $nowMs]);

        $defaults = [
            'master_volume' => '0.85',
            'muted' => '0',
            'cooldown_seconds' => '0',
            'cooldown_scope' => 'per_ip',
            'max_pending_per_ip' => '15',
            'max_playlist_import' => '25',
            'autoradio_buffer_size' => '3',
            'history_dedupe_limit' => '40',
            'allow_guest_skip' => '0',
            'allow_guest_controls' => '0',
            'allow_guest_playlist' => '1',
            'allow_guest_reorder' => '1',
            'queue_sfx_enabled' => '1',
            'vote_skip_threshold' => '2',
            'host_pin_hash' => '',
            'mdns_hostname' => 'jdi-pc',
            'pear_enabled' => '0',
            'pear_api_url' => 'http://127.0.0.1:26538',
        ];

        $stmt = $this->pdo->prepare('INSERT OR IGNORE INTO settings (key, value) VALUES (:k, :v)');
        foreach ($defaults as $k => $v) {
            $stmt->execute([':k' => $k, ':v' => $v]);
        }

        // Upgrade legacy preset-based radio states to smart same-vibe continuation.
        if ($this->getRawSetting('radio_schema_version', '1') === '1') {
            $ps = $this->pdo->query('SELECT autoradio_mode, autoradio_seed_video_id FROM player_state WHERE id = 1')->fetch();
            $legacyPresets = ['jfKfPfyJRdk', '5qap5aO4i9A', 'dQw4w9WgXcQ', 'kTJczUoc26U', 'fJ9rUzIMcZQ'];
            $curMode = (string)($ps['autoradio_mode'] ?? '');
            $curSeed = (string)($ps['autoradio_seed_video_id'] ?? '');

            $newMode = $curMode === 'last_track' ? 'last_request' : 'same_vibe';
            if (in_array($curMode, ['preset', 'smart', 'session_mix', 'last_track', ''], true)) {
                $clearSeed = in_array($curSeed, $legacyPresets, true) || $curMode !== 'preset';
                $upd = $this->pdo->prepare('
                    UPDATE player_state
                    SET autoradio_mode = :mode,
                        autoradio_seed_video_id = CASE WHEN :clr = 1 THEN "" ELSE autoradio_seed_video_id END,
                        autoradio_seed_label = CASE WHEN :clr = 1 THEN "" ELSE autoradio_seed_label END
                    WHERE id = 1
                ');
                $upd->execute([':mode' => $newMode, ':clr' => $clearSeed ? 1 : 0]);
                if ($clearSeed) {
                    $this->pdo->exec("DELETE FROM queue_items WHERE status = 'pending' AND source_type = 'autoradio'");
                }
            }
            $this->setSetting('radio_schema_version', '2');
        }

        // One-time backfill of historical played/skipped queue items into persistent playback_history.
        if ($this->getRawSetting('recap_history_backfilled_v1', '0') !== '1') {
            $this->pdo->exec("
                INSERT INTO playback_history (
                    queue_item_id, video_id, title, artist, album, duration_sec, thumbnail_url,
                    source_type, outcome, requested_by, requested_ip, played_at
                )
                SELECT
                    id, video_id, title, artist, album, duration_sec, thumbnail_url,
                    source_type, status, requested_by, requested_ip,
                    COALESCE(NULLIF(played_at, ''), created_at)
                FROM queue_items
                WHERE status IN ('played', 'skipped', 'error')
                  AND NOT EXISTS (
                      SELECT 1 FROM playback_history ph WHERE ph.queue_item_id = queue_items.id
                  )
                ORDER BY COALESCE(NULLIF(played_at, ''), created_at) ASC, id ASC
            ");
            $this->setSetting('recap_history_backfilled_v1', '1');
        }
    }

    public function getSettings(): array
    {
        $rows = $this->pdo->query('SELECT key, value FROM settings')->fetchAll();
        $map = [];
        foreach ($rows as $row) {
            $map[$row['key']] = $row['value'];
        }

        return [
            'master_volume' => max(0.0, min(1.0, (float)($map['master_volume'] ?? 0.85))),
            'muted' => ($map['muted'] ?? '0') === '1',
            'cooldown_seconds' => max(0, (int)($map['cooldown_seconds'] ?? 0)),
            'cooldown_scope' => ($map['cooldown_scope'] ?? 'per_ip') === 'global' ? 'global' : 'per_ip',
            'max_pending_per_ip' => max(1, (int)($map['max_pending_per_ip'] ?? 15)),
            'max_playlist_import' => max(1, min(100, (int)($map['max_playlist_import'] ?? 25))),
            'autoradio_buffer_size' => max(1, min(10, (int)($map['autoradio_buffer_size'] ?? 3))),
            'history_dedupe_limit' => max(5, min(200, (int)($map['history_dedupe_limit'] ?? 40))),
            'allow_guest_skip' => ($map['allow_guest_skip'] ?? '0') === '1',
            'allow_guest_controls' => ($map['allow_guest_controls'] ?? '0') === '1',
            'allow_guest_playlist' => ($map['allow_guest_playlist'] ?? '1') === '1',
            'allow_guest_reorder' => ($map['allow_guest_reorder'] ?? '1') === '1',
            'queue_sfx_enabled' => ($map['queue_sfx_enabled'] ?? '1') === '1',
            'vote_skip_threshold' => max(1, min(20, (int)($map['vote_skip_threshold'] ?? 2))),
            'has_host_pin' => ($map['host_pin_hash'] ?? '') !== '',
            'mdns_hostname' => NetworkHelper::sanitizeHostname((string)($map['mdns_hostname'] ?? 'jdi-pc')) ?: 'jdi-pc',
            'pear_enabled' => ($map['pear_enabled'] ?? '0') === '1',
            'pear_api_url' => (string)($map['pear_api_url'] ?? 'http://127.0.0.1:26538'),
        ];
    }

    public function getRawSetting(string $key, string $default = ''): string
    {
        $stmt = $this->pdo->prepare('SELECT value FROM settings WHERE key = :k');
        $stmt->execute([':k' => $key]);
        $val = $stmt->fetchColumn();
        return $val === false ? $default : (string)$val;
    }

    public function setSetting(string $key, string $value): void
    {
        $stmt = $this->pdo->prepare('
            INSERT INTO settings (key, value) VALUES (:k, :v)
            ON CONFLICT(key) DO UPDATE SET value = excluded.value
        ');
        $stmt->execute([':k' => $key, ':v' => $value]);
    }

    public function getPlayerState(): array
    {
        $row = $this->pdo->query('SELECT * FROM player_state WHERE id = 1')->fetch();
        if (!$row) {
            return [];
        }

        return [
            'current_queue_id' => $row['current_queue_id'] !== null ? (int)$row['current_queue_id'] : null,
            'is_playing' => ((int)$row['is_playing']) === 1,
            'playback_time' => (float)$row['playback_time'],
            'updated_at_ms' => (int)$row['updated_at_ms'],
            'server_now_ms' => (int)floor(microtime(true) * 1000),
            'shuffle_mode' => ((int)$row['shuffle_mode']) === 1,
            'repeat_mode' => (string)$row['repeat_mode'],
            'autoradio_enabled' => ((int)$row['autoradio_enabled']) === 1,
            'autoradio_mode' => (string)$row['autoradio_mode'],
            'autoradio_seed_video_id' => (string)$row['autoradio_seed_video_id'],
            'autoradio_seed_label' => (string)$row['autoradio_seed_label'],
            'command_seq' => (int)$row['command_seq'],
            'last_command' => (string)$row['last_command'],
            'last_error' => (string)$row['last_error'],
            'host_heartbeat_ms' => (int)($row['host_heartbeat_ms'] ?? 0),
        ];
    }

    public function touchHostHeartbeat(): void
    {
        $nowMs = (int)floor(microtime(true) * 1000);
        $this->pdo->prepare('UPDATE player_state SET host_heartbeat_ms = :ms WHERE id = 1')
            ->execute([':ms' => $nowMs]);
    }

    public function getRemainingCooldownMs(string $clientIp, int $cooldownSeconds, string $scope): int
    {
        if ($cooldownSeconds <= 0) {
            return 0;
        }
        $key = $scope === 'global' ? 'global' : 'ip:' . $clientIp;
        $stmt = $this->pdo->prepare('SELECT last_action_ms FROM rate_limits WHERE client_key = :k');
        $stmt->execute([':k' => $key]);
        $last = $stmt->fetchColumn();
        if ($last === false) {
            return 0;
        }
        $nowMs = (int)floor(microtime(true) * 1000);
        $rem = ($cooldownSeconds * 1000) - ($nowMs - (int)$last);
        return max(0, $rem);
    }

    public function checkAndConsumeCooldown(string $clientIp, int $cooldownSeconds, string $scope): int
    {
        if ($cooldownSeconds <= 0) {
            return 0;
        }
        $key = $scope === 'global' ? 'global' : 'ip:' . $clientIp;
        $nowMs = (int)floor(microtime(true) * 1000);
        $cooldownMs = $cooldownSeconds * 1000;

        $this->pdo->beginTransaction();
        try {
            $stmt = $this->pdo->prepare('SELECT last_action_ms FROM rate_limits WHERE client_key = :k');
            $stmt->execute([':k' => $key]);
            $last = $stmt->fetchColumn();
            if ($last !== false) {
                $elapsed = $nowMs - (int)$last;
                if ($elapsed < $cooldownMs) {
                    $this->pdo->commit();
                    return $cooldownMs - $elapsed;
                }
            }

            $up = $this->pdo->prepare('
                INSERT INTO rate_limits (client_key, last_action_ms)
                VALUES (:k, :ms)
                ON CONFLICT(client_key) DO UPDATE SET last_action_ms = excluded.last_action_ms
            ');
            $up->execute([':k' => $key, ':ms' => $nowMs]);
            $this->pdo->commit();
            return 0;
        } catch (\Throwable $e) {
            if ($this->pdo->inTransaction()) {
                $this->pdo->rollBack();
            }
            throw $e;
        }
    }

    public function logActivity(string $actorName, string $actorIp, string $actionType, string $trackTitle, string $detail = ''): void
    {
        $stmt = $this->pdo->prepare('
            INSERT INTO activity_logs (actor_name, actor_ip, action_type, track_title, detail, created_at)
            VALUES (:name, :ip, :type, :title, :detail, :at)
        ');
        $stmt->execute([
            ':name' => mb_substr($actorName !== '' ? $actorName : 'Device', 0, 32, 'UTF-8'),
            ':ip' => $actorIp,
            ':type' => $actionType,
            ':title' => mb_substr($trackTitle, 0, 140, 'UTF-8'),
            ':detail' => mb_substr($detail, 0, 180, 'UTF-8'),
            ':at' => date('c'),
        ]);

        // Keep the activity log lean.
        $this->pdo->exec('
            DELETE FROM activity_logs
            WHERE id NOT IN (SELECT id FROM activity_logs ORDER BY id DESC LIMIT 120)
        ');
    }

    public function getRecentLogs(int $limit = 15): array
    {
        $limit = max(1, min(50, $limit));
        $stmt = $this->pdo->prepare('
            SELECT id, actor_name, actor_ip, action_type, track_title, detail, created_at
            FROM activity_logs
            ORDER BY id DESC
            LIMIT :lim
        ');
        $stmt->bindValue(':lim', $limit, PDO::PARAM_INT);
        $stmt->execute();
        return $stmt->fetchAll();
    }

    public function getCachedApi(string $cacheKey): ?array
    {
        $stmt = $this->pdo->prepare('SELECT payload_json, expires_at FROM api_cache WHERE cache_key = :k');
        $stmt->execute([':k' => $cacheKey]);
        $row = $stmt->fetch();
        if (!$row || (int)$row['expires_at'] < time()) {
            return null;
        }
        $decoded = json_decode((string)$row['payload_json'], true);
        return is_array($decoded) ? $decoded : null;
    }

    public function putCachedApi(string $cacheKey, array $payload, int $ttlSeconds = 300): void
    {
        $stmt = $this->pdo->prepare('
            INSERT INTO api_cache (cache_key, payload_json, expires_at)
            VALUES (:k, :json, :exp)
            ON CONFLICT(cache_key) DO UPDATE SET payload_json = excluded.payload_json, expires_at = excluded.expires_at
        ');
        $stmt->execute([
            ':k' => $cacheKey,
            ':json' => json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES),
            ':exp' => time() + $ttlSeconds,
        ]);

        // Periodically prune expired cache rows.
        $this->pdo->exec('DELETE FROM api_cache WHERE expires_at < ' . (time() - 60));
    }

    public function getClientDevice(string $ip): ?array
    {
        $stmt = $this->pdo->prepare('SELECT ip, lan_name, ua_label, display_name, resolved_at, updated_at FROM client_devices WHERE ip = :ip LIMIT 1');
        $stmt->execute([':ip' => $ip]);
        $row = $stmt->fetch();
        return is_array($row) ? $row : null;
    }

    public function upsertClientDevice(string $ip, string $lanName, string $uaLabel, string $displayName, int $resolvedAt): void
    {
        $stmt = $this->pdo->prepare('
            INSERT INTO client_devices (ip, lan_name, ua_label, display_name, resolved_at, updated_at)
            VALUES (:ip, :lan, :ua, :disp, :res_at, :upd)
            ON CONFLICT(ip) DO UPDATE SET
                lan_name = excluded.lan_name,
                ua_label = excluded.ua_label,
                display_name = excluded.display_name,
                resolved_at = excluded.resolved_at,
                updated_at = excluded.updated_at
        ');
        $stmt->execute([
            ':ip' => $ip,
            ':lan' => mb_substr($lanName, 0, 32, 'UTF-8'),
            ':ua' => mb_substr($uaLabel, 0, 24, 'UTF-8'),
            ':disp' => mb_substr($displayName, 0, 32, 'UTF-8'),
            ':res_at' => $resolvedAt,
            ':upd' => date('c'),
        ]);
    }

    public function getAllClientDeviceNames(): array
    {
        $rows = $this->pdo->query("SELECT ip, display_name FROM client_devices WHERE display_name != ''")->fetchAll();
        $map = [];
        foreach ($rows as $row) {
            $map[(string)$row['ip']] = (string)$row['display_name'];
        }
        return $map;
    }
}
