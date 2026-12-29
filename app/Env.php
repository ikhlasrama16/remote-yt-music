<?php

declare(strict_types=1);

namespace App;

/**
 * Minimal zero-dependency .env loader for local configuration secrets.
 */
final class Env
{
    private static ?array $vars = null;

    public static function load(?string $envPath = null): void
    {
        if (self::$vars !== null && $envPath === null) {
            return;
        }
        $path = $envPath ?? (dirname(__DIR__) . DIRECTORY_SEPARATOR . '.env');
        $loaded = [];

        if (is_file($path) && is_readable($path)) {
            $lines = @file($path, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES) ?: [];
            foreach ($lines as $line) {
                $trimmed = trim($line);
                if ($trimmed === '' || str_starts_with($trimmed, '#')) {
                    continue;
                }
                if (str_starts_with($trimmed, 'export ')) {
                    $trimmed = trim(substr($trimmed, 7));
                }
                $eqPos = strpos($trimmed, '=');
                if ($eqPos === false || $eqPos === 0) {
                    continue;
                }
                $key = trim(substr($trimmed, 0, $eqPos));
                $val = trim(substr($trimmed, $eqPos + 1));
                if ($key === '' || preg_match('/^[A-Za-z0-9_]+$/', $key) !== 1) {
                    continue;
                }
                if (
                    (str_starts_with($val, '"') && str_ends_with($val, '"') && strlen($val) >= 2)
                    || (str_starts_with($val, "'") && str_ends_with($val, "'") && strlen($val) >= 2)
                ) {
                    $val = substr($val, 1, -1);
                } else {
                    // Strip inline comment preceded by whitespace
                    $hashPos = strpos($val, ' #');
                    if ($hashPos !== false) {
                        $val = trim(substr($val, 0, $hashPos));
                    }
                }
                $loaded[$key] = $val;
            }
        }

        self::$vars = $loaded;
    }

    public static function get(string $key, string $default = ''): string
    {
        if (self::$vars === null) {
            self::load();
        }
        if (isset(self::$vars[$key]) && self::$vars[$key] !== '') {
            return (string)self::$vars[$key];
        }
        $sys = getenv($key);
        if ($sys !== false && trim((string)$sys) !== '') {
            return trim((string)$sys);
        }
        if (isset($_ENV[$key]) && trim((string)$_ENV[$key]) !== '') {
            return trim((string)$_ENV[$key]);
        }
        return $default;
    }

    public static function has(string $key): bool
    {
        return self::get($key, '') !== '';
    }

    public static function reset(): void
    {
        self::$vars = null;
    }
}
