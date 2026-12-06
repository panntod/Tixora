<?php
declare(strict_types=1);

/**
 * Loader file .env untuk PHP native/CLI (saat environment tidak disuntikkan oleh Docker/server).
 * Variabel environment yang sudah terdefinisi di sistem/server tidak pernah ditimpa.
 */
class EnvHelper
{
    /** @var array<string,bool> */
    private static array $loadedPaths = [];

    public static function load(?string $filePath = null): void
    {
        $file = $filePath ?? (dirname(__DIR__, 2) . '/.env');
        $resolved = realpath($file) ?: $file;
        if (isset(self::$loadedPaths[$resolved])) {
            return;
        }
        self::$loadedPaths[$resolved] = true;

        if (!is_file($resolved) || !is_readable($resolved)) {
            return;
        }

        $lines = file($resolved, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES);
        if (!is_array($lines)) {
            return;
        }

        foreach ($lines as $rawLine) {
            $line = trim($rawLine);
            if ($line === '' || $line[0] === '#') {
                continue;
            }
            if (str_starts_with($line, 'export ')) {
                $line = ltrim(substr($line, 7));
            }
            if (!str_contains($line, '=')) {
                continue;
            }

            [$rawKey, $rawValue] = explode('=', $line, 2);
            $key = trim($rawKey);
            if ($key === '' || !preg_match('/^[A-Za-z_][A-Za-z0-9_]*$/', $key)) {
                continue;
            }

            if (self::hasNonEmptyEnv($key)) {
                continue;
            }

            $value = self::parseValue($rawValue);
            putenv($key . '=' . $value);
            $_ENV[$key] = $value;
            $_SERVER[$key] = $value;
        }
    }

    public static function get(string $key, string $default = ''): string
    {
        self::load();

        $value = getenv($key);
        if ($value === false || $value === '') {
            $value = $_ENV[$key] ?? $_SERVER[$key] ?? '';
        }
        $value = is_string($value) ? trim($value) : '';
        return $value === '' ? $default : $value;
    }

    private static function hasNonEmptyEnv(string $key): bool
    {
        $env = getenv($key);
        if ($env !== false && $env !== '') {
            return true;
        }
        if (isset($_ENV[$key]) && (string) $_ENV[$key] !== '') {
            putenv($key . '=' . (string) $_ENV[$key]);
            return true;
        }
        if (isset($_SERVER[$key]) && (string) $_SERVER[$key] !== '') {
            putenv($key . '=' . (string) $_SERVER[$key]);
            return true;
        }
        return false;
    }

    private static function parseValue(string $rawValue): string
    {
        $value = trim($rawValue);
        $len = strlen($value);
        if ($len >= 2 && ($value[0] === '"' || $value[0] === "'") && $value[$len - 1] === $value[0]) {
            $quote = $value[0];
            $inner = substr($value, 1, -1);
            if ($quote === '"') {
                $inner = str_replace(['\\n', '\\r', '\\t', '\\"', '\\\\'], ["\n", "\r", "\t", '"', '\\'], $inner);
            }
            return $inner;
        }
        $stripped = preg_replace('/\s+#.*$/', '', $value);
        return $stripped !== null ? trim($stripped) : $value;
    }
}
