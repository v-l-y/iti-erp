<?php
declare(strict_types=1);

final class ApiErrorHandler
{
    private static ?string $requestId = null;

    public static function register(): void
    {
        self::$requestId = bin2hex(random_bytes(8));
        header('X-Request-Id: ' . self::$requestId);

        set_error_handler(static function (int $severity, string $message, string $file, int $line): bool {
            if (!(error_reporting() & $severity)) {
                return false;
            }
            throw new ErrorException($message, 0, $severity, $file, $line);
        });

        set_exception_handler(static function (Throwable $error): void {
            self::respond($error);
        });

        register_shutdown_function(static function (): void {
            $error = error_get_last();
            if ($error === null || !in_array($error['type'], [E_ERROR, E_PARSE, E_CORE_ERROR, E_COMPILE_ERROR, E_USER_ERROR], true)) {
                return;
            }
            self::respond(new ErrorException($error['message'], 0, $error['type'], $error['file'], $error['line']));
        });
    }

    public static function requestId(): ?string
    {
        return self::$requestId;
    }

    public static function respond(Throwable $error): never
    {
        $requestId = self::$requestId ?? 'unavailable';
        error_log(sprintf(
            '[iti-erp-api][%s] %s: %s in %s:%d',
            $requestId,
            get_class($error),
            $error->getMessage(),
            $error->getFile(),
            $error->getLine(),
        ));

        if (headers_sent()) {
            exit;
        }

        if ($error instanceof PDOException) {
            $sqlState = (string) $error->getCode();
            $driverCode = (int) ($error->errorInfo[1] ?? 0);
            if (str_starts_with($sqlState, '08') || in_array($driverCode, [2002, 2003, 2006, 2013], true)) {
                ApiResponse::json([
                    'error' => ['code' => 'SERVICE_UNAVAILABLE', 'message' => 'The data service is temporarily unavailable.'],
                    'request_id' => $requestId,
                ], 503);
            }
            if ($sqlState === '23000') {
                ApiResponse::json([
                    'error' => ['code' => 'DATA_CONFLICT', 'message' => 'The request conflicts with existing data.'],
                    'request_id' => $requestId,
                ], 409);
            }
        }

        ApiResponse::json([
            'error' => ['code' => 'INTERNAL_ERROR', 'message' => 'The request could not be completed.'],
            'request_id' => $requestId,
        ], 500);
    }
}
