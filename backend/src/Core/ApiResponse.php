<?php
declare(strict_types=1);

final class ApiResponse
{
    public static function json(array $data, int $status = 200): never
    {
        http_response_code($status);
        header('Content-Type: application/json; charset=utf-8');
        header('Cache-Control: no-store');
        echo json_encode($data, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE);
        exit;
    }

    public static function error(string $code, string $message, int $status, array $details = []): never
    {
        $payload = ['error' => ['code' => $code, 'message' => $message]];
        if ($details !== []) {
            $payload['error']['details'] = $details;
        }
        $requestId = ApiErrorHandler::requestId();
        if ($requestId !== null) {
            $payload['request_id'] = $requestId;
        }
        self::json($payload, $status);
    }
}
