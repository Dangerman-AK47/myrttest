<?php

declare(strict_types=1);

final class EnvLoader
{
    /**
     * Load environment variables from the primary .env path or fallback path.
     */
    public static function load(string $primaryPath, ?string $fallbackPath = null): void
    {
        $targetPath = null;
        if (is_file($primaryPath) && is_readable($primaryPath)) {
            $targetPath = $primaryPath;
        } elseif ($fallbackPath !== null && is_file($fallbackPath) && is_readable($fallbackPath)) {
            $targetPath = $fallbackPath;
        }

        if ($targetPath === null) {
            return;
        }

        $lines = file($targetPath, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES);
        if ($lines === false) {
            return;
        }

        foreach ($lines as $line) {
            $trimmed = trim($line);
            if ($trimmed === '' || str_starts_with($trimmed, '#')) {
                continue;
            }

            if (str_starts_with($trimmed, 'export ')) {
                $trimmed = trim(substr($trimmed, 7));
            }

            $parts = explode('=', $trimmed, 2);
            if (count($parts) !== 2) {
                continue;
            }

            $key = trim($parts[0]);
            $value = trim($parts[1]);

            if ($key === '') {
                continue;
            }

            $value = self::stripQuotes($value);

            if (getenv($key) === false && !array_key_exists($key, $_ENV)) {
                putenv("{$key}={$value}");
                $_ENV[$key] = $value;
                $_SERVER[$key] = $value;
            }
        }
    }

    /**
     * Get an environment variable value or a default.
     */
    public static function get(string $key, ?string $default = null): ?string
    {
        $value = $_ENV[$key] ?? $_SERVER[$key] ?? getenv($key);
        if ($value === false || $value === null) {
            return $default;
        }

        return (string) $value;
    }

    private static function stripQuotes(string $value): string
    {
        $len = strlen($value);
        if ($len >= 2) {
            $first = $value[0];
            $last = $value[$len - 1];
            if (($first === '"' && $last === '"') || ($first === "'" && $last === "'")) {
                return substr($value, 1, -1);
            }
        }

        return $value;
    }
}
