<?php

declare(strict_types=1);

namespace App;

final class YtmBridge
{
    public const SERVICE_HOST = '127.0.0.1';
    public const SERVICE_PORT = 47831;

    private string $baseDir;
    private string $serviceDir;

    public function __construct(string $baseDir)
    {
        $this->baseDir = rtrim($baseDir, '/\\');
        $this->serviceDir = $this->baseDir . DIRECTORY_SEPARATOR . 'service';
    }

    public function getHealth(): ?array
    {
        return $this->request('GET', '/health', 2);
    }

    public function ensureRunning(string $mdnsHost = 'jdi-pc'): array
    {
        $cleanMdns = NetworkHelper::sanitizeHostname($mdnsHost);
        $health = $this->getHealth();
        if ($health !== null && ($health['ok'] ?? false)) {
            if ($cleanMdns !== '' && array_key_exists('mdns_host', $health) && $health['mdns_host'] !== $cleanMdns) {
                $this->syncMdnsHostname($cleanMdns);
                $health['mdns_host'] = $cleanMdns;
            }
            return $health;
        }

        $lockPath = $this->baseDir . DIRECTORY_SEPARATOR . 'storage' . DIRECTORY_SEPARATOR . 'service.lock';
        $lockFp = @fopen($lockPath, 'c+');
        if ($lockFp !== false) {
            @flock($lockFp, LOCK_EX);
            $health = $this->getHealth();
            if ($health !== null && ($health['ok'] ?? false)) {
                @flock($lockFp, LOCK_UN);
                @fclose($lockFp);
                return $health;
            }
        }

        try {
            $scriptPath = $this->serviceDir . DIRECTORY_SEPARATOR . 'server.mjs';
            if (!is_file($scriptPath)) {
                throw new \RuntimeException('File service/server.mjs belum tersedia.');
            }
            if (!is_dir($this->serviceDir . DIRECTORY_SEPARATOR . 'node_modules' . DIRECTORY_SEPARATOR . 'youtubei.js')) {
                throw new \RuntimeException('Dependensi Node.js youtubei.js belum terpasang di folder service/.');
            }

            $nodeExe = $this->findNodeExecutable();
            $logFile = $this->baseDir . DIRECTORY_SEPARATOR . 'storage' . DIRECTORY_SEPARATOR . 'service.log';

            $errFile = $this->baseDir . DIRECTORY_SEPARATOR . 'storage' . DIRECTORY_SEPARATOR . 'service.err.log';
            $mdnsArg = $cleanMdns !== '' ? ('--mdns-host=' . $cleanMdns) : '--mdns-host=jdi-pc';
            $psCmd = sprintf(
                'Start-Process -FilePath %s -ArgumentList %s,%s,%s -WorkingDirectory %s -WindowStyle Hidden -RedirectStandardOutput %s -RedirectStandardError %s',
                escapeshellarg($nodeExe),
                escapeshellarg($scriptPath),
                escapeshellarg('--port=' . self::SERVICE_PORT),
                escapeshellarg($mdnsArg),
                escapeshellarg($this->serviceDir),
                escapeshellarg($logFile),
                escapeshellarg($errFile)
            );
            $fullCmd = 'powershell -NoProfile -NonInteractive -WindowStyle Hidden -Command ' . escapeshellarg($psCmd);
            $proc = @proc_open($fullCmd, [
                0 => ['file', 'NUL', 'r'],
                1 => ['file', 'NUL', 'w'],
                2 => ['file', 'NUL', 'w'],
            ], $pipes, $this->serviceDir, null, ['bypass_shell' => true]);
            if (is_resource($proc)) {
                @proc_close($proc);
            } else {
                @exec($fullCmd);
            }

            $deadline = microtime(true) + 9.0;
            while (microtime(true) < $deadline) {
                usleep(200000);
                $health = $this->getHealth();
                if ($health !== null && ($health['ok'] ?? false) && ($health['innertube_ready'] ?? false)) {
                    return $health;
                }
            }

            throw new \RuntimeException('Gagal menyalakan Node YT Music service pada port ' . self::SERVICE_PORT . '.');
        } finally {
            if ($lockFp !== false) {
                @flock($lockFp, LOCK_UN);
                @fclose($lockFp);
            }
        }
    }

    public function restart(string $mdnsHost = NetworkHelper::DEFAULT_HOSTNAME): array
    {
        $health = $this->getHealth();
        if ($health !== null) {
            $this->request('POST', '/shutdown', 2);
            usleep(350000);
        }
        return $this->ensureRunning($mdnsHost);
    }

    public function search(string $query, string $type = 'song', int $limit = 20): array
    {
        $this->ensureRunning();
        $qs = http_build_query([
            'q' => $query,
            'type' => $type,
            'limit' => $limit,
        ]);
        $res = $this->request('GET', '/search?' . $qs, 15);
        if ($res === null || !($res['ok'] ?? false)) {
            throw new \RuntimeException($res['error'] ?? 'Gagal mencari di YouTube Music.');
        }
        return $res;
    }

    public function searchByLyrics(string $query, int $limit = 16): array
    {
        $qs = http_build_query([
            'q' => $query,
            'limit' => $limit,
        ]);
        return $this->requestWithReload('/search_by_lyrics?' . $qs, 18, 'Gagal mencari lagu berdasarkan lirik.');
    }

    public function explore(array $seedVideoIds = [], string $mood = 'for_you'): array
    {
        $params = ['mood' => $mood ?: 'for_you'];
        $cleanSeeds = array_values(array_filter(array_map('strval', $seedVideoIds), static fn(string $v): bool => Bootstrap::isValidVideoId($v)));
        if (!empty($cleanSeeds)) {
            $params['seeds'] = implode(',', array_slice($cleanSeeds, 0, 2));
        }
        return $this->requestWithReload('/explore?' . http_build_query($params), 18, 'Gagal memuat Explore YouTube Music.');
    }

    public function getPlaylist(string $playlistId, int $limit = 50): array
    {
        $this->ensureRunning();
        $qs = http_build_query([
            'id' => $playlistId,
            'limit' => $limit,
        ]);
        $res = $this->request('GET', '/playlist?' . $qs, 18);
        if ($res === null || !($res['ok'] ?? false)) {
            throw new \RuntimeException($res['error'] ?? 'Gagal memuat playlist YouTube Music.');
        }
        return $res;
    }

    public function getTrackInfo(string $videoId): array
    {
        $this->ensureRunning();
        $qs = http_build_query(['videoId' => $videoId]);
        $res = $this->request('GET', '/track?' . $qs, 12);
        if ($res === null || !($res['ok'] ?? false)) {
            throw new \RuntimeException($res['error'] ?? 'Gagal memuat metadata lagu.');
        }
        return $res;
    }

    public function getRadio(string $videoId, string $playlistId = '', int $limit = 30, string $mode = 'same_vibe'): array
    {
        $this->ensureRunning();
        $params = [
            'videoId' => $videoId,
            'limit' => $limit,
            'mode' => $mode,
        ];
        if ($playlistId !== '') {
            $params['playlistId'] = $playlistId;
        }
        $res = $this->request('GET', '/radio?' . http_build_query($params), 18);
        if ($res === null || !($res['ok'] ?? false)) {
            throw new \RuntimeException($res['error'] ?? 'Gagal mengambil Auto-Radio dari YouTube Music.');
        }
        return $res;
    }

    public function findAlternative(string $title, string $artist, array $excludeIds = []): array
    {
        $this->ensureRunning();
        $qs = http_build_query([
            'title' => $title,
            'artist' => $artist,
            'exclude' => implode(',', $excludeIds),
        ]);
        $res = $this->request('GET', '/alternative?' . $qs, 15);
        if ($res === null || !($res['ok'] ?? false)) {
            return ['ok' => false, 'track' => null];
        }
        return $res;
    }

    public function getLyrics(string $videoId, string $title = '', string $artist = '', int $durationSec = 0): array
    {
        $qs = http_build_query([
            'videoId' => $videoId,
            'title' => $title,
            'artist' => $artist,
            'durationSec' => max(0, $durationSec),
        ]);
        return $this->requestWithReload('/lyrics?' . $qs, 15, 'Gagal memuat lirik lagu.');
    }

    public function searchLyrics(string $query): array
    {
        return $this->requestWithReload('/lyrics_search?' . http_build_query(['q' => $query]), 15, 'Gagal mencari lirik lagu.');
    }

    public function pickLyrics(string $kind, string $targetVideoId, int $lrclibId = 0, string $ytmVid = ''): array
    {
        $qs = http_build_query([
            'kind' => $kind,
            'targetVideoId' => $targetVideoId,
            'lrclibId' => $lrclibId,
            'ytmVid' => $ytmVid,
        ]);
        return $this->requestWithReload('/lyrics_pick?' . $qs, 15, 'Gagal memilih lirik lagu.');
    }

    private function requestWithReload(string $path, int $timeoutSec, string $fallbackError): array
    {
        $this->ensureRunning();
        $res = $this->request('GET', $path, $timeoutSec);
        if ($res !== null && ($res['error'] ?? '') === 'Not found') {
            $this->restart();
            $res = $this->request('GET', $path, $timeoutSec);
        }
        if ($res === null || !($res['ok'] ?? false)) {
            throw new \RuntimeException($res['error'] ?? $fallbackError);
        }
        return $res;
    }

    public function syncMdnsHostname(string $host): ?array
    {
        $clean = NetworkHelper::sanitizeHostname($host);
        if ($clean === '') {
            return null;
        }
        return $this->request('GET', '/set_mdns?host=' . rawurlencode($clean), 2, 250);
    }

    public function resolveTracks(array $tracks): array
    {
        if (empty($tracks)) {
            return ['ok' => true, 'items' => []];
        }
        $this->ensureRunning();
        $payload = ['tracks' => array_slice(array_values($tracks), 0, 12)];
        $res = $this->request('POST', '/resolve_tracks', 18, 2000, $payload);
        if ($res !== null && ($res['error'] ?? '') === 'Not found') {
            $this->restart();
            $res = $this->request('POST', '/resolve_tracks', 18, 2000, $payload);
        }
        if ($res === null || !($res['ok'] ?? false)) {
            throw new \RuntimeException($res['error'] ?? 'Gagal mencocokkan lagu AI di YouTube Music.');
        }
        return $res;
    }

    public function resolveDeviceName(string $ip): ?array
    {
        $clean = preg_replace('/%\S+$/', '', trim($ip));
        if ($clean === '' || !filter_var($clean, FILTER_VALIDATE_IP)) {
            return null;
        }
        $res = $this->request('GET', '/resolve_device?ip=' . rawurlencode($clean), 3, 250);
        if ($res === null || !($res['ok'] ?? false)) {
            return null;
        }
        return [
            'name' => trim((string)($res['name'] ?? '')),
            'source' => trim((string)($res['source'] ?? '')),
        ];
    }

    public function pushToPearDesktop(string $pearBaseUrl, string $videoId): bool
    {
        $base = rtrim($pearBaseUrl, '/');
        if ($base === '') {
            return false;
        }
        $ch = curl_init($base . '/api/v1/queue');
        curl_setopt_array($ch, [
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_POST => true,
            CURLOPT_TIMEOUT => 2,
            CURLOPT_CONNECTTIMEOUT => 1,
            CURLOPT_HTTPHEADER => ['Content-Type: application/json'],
            CURLOPT_POSTFIELDS => json_encode(['videoId' => $videoId]),
        ]);
        $raw = curl_exec($ch);
        $code = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE);
        curl_close($ch);
        return $raw !== false && $code >= 200 && $code < 300;
    }

    private function findNodeExecutable(): string
    {
        $candidates = [];
        $whereOut = [];
        @exec('where node 2>NUL', $whereOut);
        foreach ($whereOut as $line) {
            $p = trim($line);
            if ($p !== '' && is_file($p)) {
                $candidates[] = $p;
            }
        }

        $glob = glob('D:\\Aplikasi\\laragon\\bin\\nodejs\\*\\node.exe') ?: [];
        rsort($glob);
        foreach ($glob as $p) {
            if (is_file($p)) {
                $candidates[] = $p;
            }
        }

        $direct = 'D:\\Aplikasi\\laragon\\bin\\nodejs\\node.exe';
        if (is_file($direct)) {
            $candidates[] = $direct;
        }

        $bestPath = '';
        $bestMajor = -1;
        foreach (array_values(array_unique($candidates)) as $path) {
            $verOut = [];
            @exec(escapeshellarg($path) . ' -v 2>NUL', $verOut);
            $verStr = trim((string)($verOut[0] ?? ''));
            if (preg_match('/^v?(\d+)\./', $verStr, $m)) {
                $major = (int)$m[1];
                if ($major >= 20) {
                    return $path;
                }
                if ($major > $bestMajor) {
                    $bestMajor = $major;
                    $bestPath = $path;
                }
            }
        }

        return $bestPath !== '' ? $bestPath : 'node';
    }

    private function request(string $method, string $path, int $timeoutSec = 10, int $connectTimeoutMs = 2000, ?array $jsonBody = null): ?array
    {
        $url = 'http://' . self::SERVICE_HOST . ':' . self::SERVICE_PORT . $path;
        $ch = curl_init($url);
        curl_setopt_array($ch, [
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_CUSTOMREQUEST => $method,
            CURLOPT_CONNECTTIMEOUT_MS => max(50, $connectTimeoutMs),
            CURLOPT_TIMEOUT => $timeoutSec,
        ]);
        if ($method === 'POST') {
            $encoded = $jsonBody !== null
                ? json_encode($jsonBody, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES)
                : '{}';
            curl_setopt($ch, CURLOPT_POSTFIELDS, $encoded ?: '{}');
            curl_setopt($ch, CURLOPT_HTTPHEADER, ['Content-Type: application/json']);
        }

        $raw = curl_exec($ch);
        $errno = curl_errno($ch);
        curl_close($ch);

        if ($errno !== 0 || $raw === false || $raw === '') {
            return null;
        }

        $decoded = json_decode((string)$raw, true);
        return is_array($decoded) ? $decoded : null;
    }
}
