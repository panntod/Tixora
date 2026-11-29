<?php
declare(strict_types=1);

/** Structured server-side logger. It deliberately excludes exception messages and secrets. */
final class AppLogger
{
    public static function error(string $module, string $action, ?Throwable $exception = null, array $context = []): void
    {
        if (!isset($context['request_id']) && isset($GLOBALS['tixora_request_id'])) {
            $context['request_id'] = $GLOBALS['tixora_request_id'];
        }
        $safeContext = [];
        foreach (['request_id', 'resource_id', 'actor_id', 'http_status', 'method', 'route', 'duration_ms'] as $key) {
            if (isset($context[$key]) && is_scalar($context[$key])) {
                $value = (string) $context[$key];
                $safeContext[$key] = substr($value, 0, 128);
            }
        }
        $entry = [
            'level' => 'error',
            'timestamp' => date(DATE_ATOM),
            'module' => substr($module, 0, 64),
            'action' => substr($action, 0, 96),
            'exception' => $exception ? get_class($exception) : null,
            'exception_code' => $exception ? (string) $exception->getCode() : null,
            'context' => $safeContext,
        ];
        error_log('[TIXORA] ' . json_encode($entry, JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE));
    }
    public static function slowRequest(string $requestId, string $method, string $route, int $status, int $durationMs): void
    {
        $entry = [
            'level' => 'warning', 'timestamp' => date(DATE_ATOM), 'module' => 'api_request',
            'action' => 'slow_or_failed_request', 'context' => [
                'request_id' => $requestId, 'method' => substr($method, 0, 10),
                'route' => substr($route, 0, 80), 'http_status' => $status, 'duration_ms' => $durationMs,
            ],
        ];
        error_log('[TIXORA] ' . json_encode($entry, JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE));
    }

}
