<?php
declare(strict_types=1);

final class HealthController
{
    public function handle(ApiRequest $request): void
    {
        if ($request->method !== 'GET') {
            ApiResponse::error('METHOD_NOT_ALLOWED', 'Method is not allowed for this endpoint.', 405);
        }

        // QA-C1-004: monitoring needs a data-path readiness signal, not liveness only.
        // A failure here is handled by ApiErrorHandler as a sanitized 503 SERVICE_UNAVAILABLE.
        Database::connection()->query('SELECT 1')->fetchColumn();

        $health = ['status' => 'ok'];
        $database = self::testDatabaseName($request);
        if ($database !== null) {
            $health['test_database'] = $database;
        }
        ApiResponse::json($health);
    }

    /**
     * The database name is test-only information. It is shown only to a loopback caller on a local
     * testing setup (APP_ENV=testing and a loopback APP_ORIGIN), so a public deployment that is
     * mistakenly configured as testing never exposes its database name.
     */
    public static function testDatabaseName(ApiRequest $request): ?string
    {
        if (ApiConfig::get('APP_ENV') !== 'testing' || !ApiSecurity::isLocalEnvironment()) {
            return null;
        }
        if (!in_array($request->clientAddress(), ['127.0.0.1', '::1'], true)) {
            return null;
        }
        return ApiConfig::get('DB_NAME');
    }
}
