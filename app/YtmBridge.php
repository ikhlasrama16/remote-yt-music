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

    public function ensureRunning(): array
    {
        $health = $this->getHealth();
        if ($health !== null && ($health['ok'] ?? false)) {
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
            $launcherErrFile = $this->baseDir . DIRECTORY_SEPARATOR . 'storage' . DIRECTORY_SEPARATOR . 'service-launcher.err.log';

            // Launch node.exe directly via proc_open (bypass_shell + command
            // array). The previous PowerShell `Start-Process` detour failed in
            // layers under Apache/php-cgi: nested escapeshellarg() quotes were
            // stripped (paths with spaces split into two arguments), the
            // bare `powershell`/`node` names did not resolve in the service
            // PATH, and findNodeExecutable() only probed a hard-coded
            // D:\Aplikasi\laragon path that does not exist on this machine.
            // proc_open with bypass_shell hands CreateProcess the exact
            // executable + argument array, needs no shell/PATH lookup, and
            // redirects the child's stdout/stderr straight to the log files.
            $command = [
                $nodeExe,
                $scriptPath,
                '--port=' . self::SERVICE_PORT,
            ];
            $proc = @proc_open($command, [
                0 => ['file', 'NUL', 'r'],
                1 => ['file', $logFile, 'w'],
                2 => ['file', $errFile, 'w'],
            ], $pipes, $this->serviceDir, null, ['bypass_shell' => true]);
            if (is_resource($proc)) {
                // Do NOT proc_close() here: on Windows it blocks until the
                // child exits, and the Node service is meant to keep running.
                // The descriptors point at files/NUL (not pipes we read), so
                // we simply release the handle; PHP cleans it up at request
                // end without waiting, and the detached service stays alive.
                foreach ($pipes ?? [] as $pipe) {
                    if (is_resource($pipe)) {
                        @fclose($pipe);
                    }
                }
            } else {
                @file_put_contents(
                    $launcherErrFile,
                    'proc_open gagal menjalankan: ' . implode(' ', $command) . PHP_EOL
                );
            }

            $deadline = microtime(true) + 9.0;
            while (microtime(true) < $deadline) {
                usleep(200000);
                $health = $this->getHealth();
                if ($health !== null && ($health['ok'] ?? false) && ($health['innertube_ready'] ?? false)) {
                    return $health;
                }
            }

            $detail = '';
            foreach ([$launcherErrFile, $errFile] as $candidateLog) {
                if (is_file($candidateLog)) {
                    $tail = trim((string)@file_get_contents($candidateLog));
                    if ($tail !== '') {
                        $lines = explode("\n", trim($tail));
                        $detail = ' Log terakhir: ' . implode(' ', array_slice($lines, -2));
                        break;
                    }
                }
            }
            throw new \RuntimeException('Gagal menyalakan Node YT Music service pada port ' . self::SERVICE_PORT . '.' . $detail);
        } finally {
            if ($lockFp !== false) {
                @flock($lockFp, LOCK_UN);
                @fclose($lockFp);
            }
        }
    }

    public function restart(): array
    {
        $health = $this->getHealth();
        if ($health !== null) {
            $this->request('POST', '/shutdown', 2);
            usleep(350000);
        }
        return $this->ensureRunning();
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

        // Well-known install locations first. Under Apache/php-cgi the PATH
        // is unreliable (no APPDATA/USERPROFILE, nvm shims unresolved), so
        // absolute paths are the dependable source.
        $programFiles = getenv('ProgramFiles') ?: 'C:\\Program Files';
        $candidates[] = $programFiles . '\\nodejs\\node.exe';

        $appData = getenv('APPDATA');
        if ($appData !== false && $appData !== '') {
            foreach (glob(rtrim($appData, '\\/') . '\\nvm\\*\\node.exe') ?: [] as $p) {
                $candidates[] = $p;
            }
        }

        foreach (glob('C:\\laragon\\bin\\nodejs\\*\\node.exe') ?: [] as $p) {
            $candidates[] = $p;
        }
        if (is_file('C:\\laragon\\bin\\nodejs\\node.exe')) {
            $candidates[] = 'C:\\laragon\\bin\\nodejs\\node.exe';
        }

        $whereOut = [];
        @exec('where node 2>NUL', $whereOut);
        foreach ($whereOut as $line) {
            $p = trim($line);
            if ($p !== '' && is_file($p)) {
                $candidates[] = $p;
            }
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

    private function request(string $method, string $path, int $timeoutSec = 10): ?array
    {
        $url = 'http://' . self::SERVICE_HOST . ':' . self::SERVICE_PORT . $path;
        $ch = curl_init($url);
        curl_setopt_array($ch, [
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_CUSTOMREQUEST => $method,
            CURLOPT_CONNECTTIMEOUT => 2,
            CURLOPT_TIMEOUT => $timeoutSec,
        ]);
        if ($method === 'POST') {
            curl_setopt($ch, CURLOPT_POSTFIELDS, '{}');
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
