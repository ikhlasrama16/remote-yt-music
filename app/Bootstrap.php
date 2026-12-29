<?php

declare(strict_types=1);

namespace App;

require_once __DIR__ . '/Env.php';
require_once __DIR__ . '/NetworkHelper.php';
require_once __DIR__ . '/Database.php';
require_once __DIR__ . '/YtmBridge.php';
require_once __DIR__ . '/TasteEngine.php';
require_once __DIR__ . '/GroqClient.php';
require_once __DIR__ . '/QueueEngine.php';

Env::load();

final class Bootstrap
{
    public static function baseDir(): string
    {
        return dirname(__DIR__);
    }

    public static function clientIp(): string
    {
        return (string)($_SERVER['REMOTE_ADDR'] ?? '127.0.0.1');
    }

    public static function isHostAuthorized(Database $db): bool
    {
        if (NetworkHelper::isLocalhostIp(self::clientIp())) {
            return true;
        }

        $hash = $db->getRawSetting('host_pin_hash', '');
        if ($hash === '') {
            return false;
        }

        $pin = (string)($_SERVER['HTTP_X_HOST_PIN'] ?? $_COOKIE['rytm_host_pin'] ?? '');
        if ($pin === '') {
            return false;
        }

        return password_verify($pin, $hash);
    }

    public static function jsonResponse(array $data, int $status = 200): never
    {
        http_response_code($status);
        header('Content-Type: application/json; charset=utf-8');
        header('Cache-Control: no-store, no-cache, must-revalidate');
        echo json_encode($data, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        exit;
    }

    public static function jsonInput(): array
    {
        $raw = file_get_contents('php://input');
        if ($raw === false || trim($raw) === '') {
            return $_POST;
        }
        $decoded = json_decode($raw, true);
        return is_array($decoded) ? $decoded : $_POST;
    }

    public static function cleanText(string $value, int $maxLength = 140): string
    {
        $clean = trim(preg_replace('/\s+/u', ' ', $value) ?? '');
        if ($clean === '') {
            return '';
        }
        return mb_substr($clean, 0, $maxLength, 'UTF-8');
    }

    public static function isValidVideoId(string $videoId): bool
    {
        return preg_match('/^[A-Za-z0-9_-]{11}$/', $videoId) === 1;
    }

    public static function isValidPlaylistId(string $playlistId): bool
    {
        return preg_match('/^[A-Za-z0-9_-]{10,80}$/', $playlistId) === 1;
    }
}
