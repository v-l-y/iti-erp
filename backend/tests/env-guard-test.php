<?php
declare(strict_types=1);

// Local-only environment guard checks. No database or web server is needed.
//   php backend/tests/env-guard-test.php
//
// The insecure session cookie and the /api/health test_database field are meant for local development
// and testing only. A production deployment set to APP_ENV=testing on a public origin must stay strict.
if (PHP_SAPI !== 'cli') {
    fwrite(STDERR, "CLI only.\n");
    exit(2);
}

require_once __DIR__ . '/../src/Core/bootstrap.php';
require_once __DIR__ . '/../src/Controllers/HealthController.php';

$passed = 0;
$failed = 0;
$check = static function (bool $ok, string $label, string $detail = '') use (&$passed, &$failed): void {
    if ($ok) {
        $passed++;
        echo "  PASS {$label}\n";
    } else {
        $failed++;
        echo "  FAIL {$label}" . ($detail !== '' ? " — {$detail}" : '') . "\n";
    }
};
$setEnv = static function (string $env, string $origin): void {
    putenv('APP_ENV=' . $env);
    putenv('APP_ORIGIN=' . $origin);
};
$requestFrom = static fn(?string $address): ApiRequest => new ApiRequest(
    'GET', '/api/health', null, [], [], [], '', $address
);

// Fixed first values, so the .env file loader never overrides this test's variables.
putenv('DB_NAME=iti_erp_test_env_guard');
putenv('AUTH_HMAC_KEY=env-guard-test-hmac-key-minimum-32-characters');
putenv('CSRF_SECRET=env-guard-test-csrf-secret-minimum-32-characters');

$security = new ApiSecurity($requestFrom('127.0.0.1'));

// --- Session cookie strictness ---------------------------------------------------------------
$setEnv('production', 'http://127.0.0.1:5173');
$check(ApiSecurity::isLocalEnvironment() === false, 'production on a loopback origin stays strict');
$check($security->cookieName() === '__Host-iti_session', 'production keeps the __Host- cookie name');

$setEnv('testing', 'https://iti-erp.in');
$check(ApiSecurity::isLocalEnvironment() === false, 'testing on a public origin stays strict');
$check($security->cookieName() === '__Host-iti_session', 'testing on a public origin keeps the __Host- cookie name');

$setEnv('testing', '');
$check(ApiSecurity::isLocalEnvironment() === false, 'testing without APP_ORIGIN stays strict');

$setEnv('testing', 'http://192.168.1.10:5173');
$check(ApiSecurity::isLocalEnvironment() === false, 'testing on a private LAN origin stays strict');

$setEnv('testing', 'http://127.0.0.1.evil.example');
$check(ApiSecurity::isLocalEnvironment() === false, 'a host that only starts with 127.0.0.1 is not loopback');

$setEnv('testing', 'http://127.0.0.1:5173');
$check(ApiSecurity::isLocalEnvironment() === true, 'testing on 127.0.0.1 is local');
$check($security->cookieName() === 'iti_session', 'local testing uses the non-Secure cookie name');

$setEnv('development', 'http://localhost:5173');
$check(ApiSecurity::isLocalEnvironment() === true, 'development on localhost is local');
$check($security->cookieName() === 'iti_session', 'local development uses the non-Secure cookie name');

$setEnv('testing', 'http://[::1]:5173');
$check(ApiSecurity::isLocalEnvironment() === true, 'testing on [::1] is local');

$setEnv('', 'http://127.0.0.1:5173');
$check(ApiSecurity::isLocalEnvironment() === false, 'missing APP_ENV stays strict');

// --- Health test_database exposure ------------------------------------------------------------
$setEnv('testing', 'http://127.0.0.1:5173');
$check(
    HealthController::testDatabaseName($requestFrom('127.0.0.1')) === 'iti_erp_test_env_guard',
    'loopback caller on local testing sees test_database'
);
$check(
    HealthController::testDatabaseName($requestFrom('::1')) === 'iti_erp_test_env_guard',
    'IPv6 loopback caller on local testing sees test_database'
);
$check(
    HealthController::testDatabaseName($requestFrom('203.0.113.9')) === null,
    'remote caller never sees test_database'
);
$check(
    HealthController::testDatabaseName($requestFrom(null)) === null,
    'unknown caller address never sees test_database'
);

$setEnv('testing', 'https://iti-erp.in');
$check(
    HealthController::testDatabaseName($requestFrom('127.0.0.1')) === null,
    'testing on a public origin hides test_database even from loopback'
);

$setEnv('production', 'http://127.0.0.1:5173');
$check(
    HealthController::testDatabaseName($requestFrom('127.0.0.1')) === null,
    'production never exposes test_database'
);

echo "\nEnvironment guard checks: {$passed} passed, {$failed} failed.\n";
exit($failed > 0 ? 1 : 0);
