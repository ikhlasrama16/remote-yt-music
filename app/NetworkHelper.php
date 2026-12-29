<?php

declare(strict_types=1);

namespace App;

final class NetworkHelper
{
    public const DEFAULT_HOSTNAME = 'jdi-pc';

    private static ?array $cachedLocalIps = null;

    public static function sanitizeHostname(string $raw): string
    {
        $stripped = preg_replace('/\.local\.?$/i', '', trim($raw));
        $clean = strtolower((string)preg_replace('/[^A-Za-z0-9-]+/', '-', (string)$stripped));
        $clean = trim((string)preg_replace('/-+/', '-', $clean), '-');
        $clean = substr($clean, 0, 32);
        if ($clean === '' || $clean === 'localhost' || $clean === '127-0-0-1') {
            return '';
        }
        return $clean;
    }

    public static function getOsHostname(): string
    {
        $raw = (string)(@gethostname() ?: getenv('COMPUTERNAME') ?: '');
        $clean = self::sanitizeHostname($raw);
        return $clean !== '' ? trim($raw) : '';
    }

    public static function getHostname(?string $preferred = null): string
    {
        if ($preferred !== null) {
            $cleanPref = self::sanitizeHostname($preferred);
            if ($cleanPref !== '') {
                return $cleanPref;
            }
        }
        return self::DEFAULT_HOSTNAME;
    }

    public static function getLanUrls(string $basePath = '/remote-yt-music/', ?string $preferredHostname = null): array
    {
        $candidates = [];
        $output = [];
        @exec('ipconfig', $output);

        $currentAdapter = '';
        foreach ($output as $line) {
            $trimmed = trim($line);
            if ($trimmed === '') {
                continue;
            }
            if (!str_starts_with($line, ' ') && str_ends_with($trimmed, ':')) {
                $currentAdapter = rtrim($trimmed, ':');
                continue;
            }
            if (preg_match('/IPv4 Address[^:]*:\s*([0-9]+\.[0-9]+\.[0-9]+\.[0-9]+)/i', $line, $m)) {
                $ip = $m[1];
                if ($ip === '127.0.0.1' || str_starts_with($ip, '169.254.')) {
                    continue;
                }

                $lower = strtolower($currentAdapter);
                $isVirtual = (
                    str_contains($lower, 'vethernet') ||
                    str_contains($lower, 'wsl') ||
                    str_contains($lower, 'hyper-v') ||
                    str_contains($lower, 'vmware') ||
                    str_contains($lower, 'virtualbox') ||
                    $ip === '192.168.56.1'
                );

                $priority = 2;
                if ($isVirtual) {
                    $priority = 9;
                } elseif (str_contains($lower, 'wi-fi') || str_contains($lower, 'wireless') || str_contains($lower, 'local area connection*')) {
                    $priority = 0;
                } elseif (str_contains($lower, 'ethernet')) {
                    $priority = 1;
                }

                $candidates[] = [
                    'kind' => 'ip',
                    'adapter' => $currentAdapter !== '' ? $currentAdapter : 'LAN',
                    'ip' => $ip,
                    'url' => 'http://' . $ip . $basePath,
                    'virtual' => $isVirtual,
                    'priority' => $priority,
                ];
            }
        }

        $hostname = self::getHostname($preferredHostname);
        if ($hostname !== '') {
            $mdnsHost = $hostname . '.local';
            array_unshift($candidates, [
                'kind' => 'mdns',
                'adapter' => 'Alamat Tetap mDNS (Anti Ganti IP)',
                'ip' => $mdnsHost,
                'url' => 'http://' . $mdnsHost . $basePath,
                'virtual' => false,
                'priority' => -1,
            ]);
        }

        usort($candidates, static fn(array $a, array $b): int => $a['priority'] <=> $b['priority']);

        return $candidates;
    }

    public static function isLocalhostIp(string $ip): bool
    {
        return $ip === '127.0.0.1' || $ip === '::1';
    }

    public static function isOwnHostIp(string $ip): bool
    {
        $clean = preg_replace('/%\S+$/', '', trim($ip));
        if ($clean === '') {
            return false;
        }
        if (str_starts_with(strtolower($clean), '::ffff:')) {
            $clean = substr($clean, 7);
        }
        if (self::isLocalhostIp($clean)) {
            return true;
        }
        $serverAddr = trim((string)($_SERVER['SERVER_ADDR'] ?? ''));
        if ($serverAddr !== '' && strcasecmp($clean, $serverAddr) === 0) {
            return true;
        }
        if (self::$cachedLocalIps === null) {
            self::$cachedLocalIps = [];
            $out = [];
            @exec('ipconfig', $out);
            foreach ($out as $line) {
                if (preg_match('/(?:IPv4|IPv6)\s+Address[^:]*:\s*([^\s(]+)/i', $line, $m)) {
                    $addr = preg_replace('/%\S+$/', '', trim($m[1]));
                    if ($addr !== '') {
                        self::$cachedLocalIps[strtolower($addr)] = true;
                    }
                }
            }
        }
        return isset(self::$cachedLocalIps[strtolower($clean)]);
    }

    public static function formatIpSuffix(string $ip): string
    {
        $clean = preg_replace('/%\S+$/', '', trim($ip));
        if (str_starts_with(strtolower($clean), '::ffff:')) {
            $clean = substr($clean, 7);
        }
        $parts = explode('.', $clean);
        if (count($parts) === 4) {
            return '.' . $parts[3];
        }
        if (str_contains($clean, ':')) {
            $segs = array_values(array_filter(explode(':', $clean), static fn(string $s): bool => $s !== ''));
            $tail = (string)end($segs);
            if ($tail !== '') {
                return '.' . $tail;
            }
        }
        return $clean !== '' ? substr($clean, -6) : 'LAN';
    }

    /**
     * Extract a clean OS or hardware model label from browser HTTP headers (privacy-safe fallback).
     */
    public static function parseDeviceLabelFromHeaders(array $server): string
    {
        $chModel = trim((string)($server['HTTP_SEC_CH_UA_MODEL'] ?? ''), " \t\n\r\0\x0B\"'");
        if ($chModel === 'K' || strlen($chModel) < 2) {
            $chModel = '';
        }

        $ua = (string)($server['HTTP_USER_AGENT'] ?? '');
        if ($ua === '') {
            return $chModel !== '' ? Bootstrap::cleanText($chModel, 20) : 'Device';
        }

        if (stripos($ua, 'Android') !== false) {
            if ($chModel !== '') {
                return Bootstrap::cleanText($chModel, 20) ?: 'Android';
            }
            if (preg_match('/Android\s+[^;)]+;\s*([^);]+)/i', $ua, $m)) {
                $cand = trim(preg_replace('/\s+Build\/.*$/i', '', $m[1]));
                $low = strtolower($cand);
                if (
                    $cand !== ''
                    && $cand !== 'K'
                    && $low !== 'u'
                    && $low !== 'wv'
                    && $low !== 'mobile'
                    && $low !== 'android'
                    && $low !== 'linux'
                    && strlen($cand) >= 2
                ) {
                    $cleaned = Bootstrap::cleanText($cand, 20);
                    if ($cleaned !== '') {
                        return $cleaned;
                    }
                }
            }
            return 'Android';
        }

        if (stripos($ua, 'iPhone') !== false) {
            return 'iPhone';
        }
        if (stripos($ua, 'iPad') !== false) {
            return 'iPad';
        }
        if (stripos($ua, 'Macintosh') !== false || stripos($ua, 'Mac OS X') !== false) {
            return 'Mac';
        }
        if (stripos($ua, 'Windows') !== false) {
            return 'Windows PC';
        }
        if (stripos($ua, 'Linux') !== false) {
            return 'Linux PC';
        }

        return $chModel !== '' ? (Bootstrap::cleanText($chModel, 20) ?: 'Device') : 'Device';
    }

    /**
     * Combine resolved LAN hostname (if available) with HTTP User-Agent fallback.
     */
    public static function composeDeviceDisplayName(string $ip, string $lanName = '', string $uaLabel = '', ?string $hostAlias = null): string
    {
        if ($ip === '' || self::isOwnHostIp($ip)) {
            return self::getHostname($hostAlias) ?: 'Host PC';
        }

        $cleanLan = Bootstrap::cleanText(preg_replace('/\.local\.?$/i', '', trim($lanName)), 32);
        if ($cleanLan !== '' && strcasecmp($cleanLan, 'teman') !== 0 && strcasecmp($cleanLan, 'localhost') !== 0) {
            return $cleanLan;
        }

        $base = Bootstrap::cleanText($uaLabel, 20);
        if ($base === '' || strcasecmp($base, 'teman') === 0) {
            $base = 'Device';
        }
        $suffix = ' (' . self::formatIpSuffix($ip) . ')';
        $maxBase = max(4, 32 - strlen($suffix));
        return Bootstrap::cleanText($base, $maxBase) . $suffix;
    }
}
