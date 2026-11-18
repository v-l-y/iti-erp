<?php
declare(strict_types=1);

require_once __DIR__ . '/../src/AuthApi.php';

try {
    api_dispatch();
} catch (Throwable $error) {
    error_log(sprintf('[iti-erp-api] %s', $error->getMessage()));
    api_error('INTERNAL_ERROR', 'The request could not be completed.', 500);
}
