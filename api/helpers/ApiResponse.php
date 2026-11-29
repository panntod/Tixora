<?php
declare(strict_types=1);

/** Backward-compatible JSON response envelope for API v1. */
final class ApiResponse
{
    public static function success(string $message, mixed $data = null, ?array $meta = null, int $status = 200): never
    {
        self::send(['success' => true, 'message' => $message, 'data' => $data, 'meta' => $meta], $status);
    }

    public static function error(string $message, string $code = 'REQUEST_FAILED', mixed $details = null, int $status = 400): never
    {
        self::send([
            'success' => false,
            'message' => $message,
            'error' => ['code' => $code, 'details' => $details],
        ], $status);
    }

    public static function paginated(string $message, array $data, int $page, int $perPage, int $total, int $status = 200): never
    {
        $perPage = max(1, $perPage);
        self::success($message, $data, [
            'page' => max(1, $page),
            'per_page' => $perPage,
            'total' => max(0, $total),
            'total_pages' => max(1, (int) ceil(max(0, $total) / $perPage)),
        ], $status);
    }

    public static function send(array $payload, int $status = 200): never
    {
        http_response_code($status);
        if (!headers_sent()) {
            header('Content-Type: application/json; charset=UTF-8');
        }
        $json = json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE);
        echo $json === false ? '{"success":false,"message":"Gagal membentuk response JSON."}' : $json;
        exit;
    }
}
