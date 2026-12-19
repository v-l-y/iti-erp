<?php
declare(strict_types=1);
// Prepare a separate deployment file; never overwrite the working environment.
$origin = $argv[1] ?? '';
$url = parse_url($origin);
if (!$url || ($url['scheme'] ?? '') !== 'https' || empty($url['host'])
    || isset($url['user']) || isset($url['pass']) || isset($url['query']) || isset($url['fragment'])
    || (isset($url['path']) && $url['path'] !== '')) {
    fwrite(STDERR, "Usage: php backend/bin/prepare-production-env.php https://erp.your-domain.tld\n");exit(2);
}
$path = dirname(__DIR__) . '/.env.production';
$handle = @fopen($path, 'x');
if (!$handle) { fwrite(STDERR, "Production environment file already exists or cannot be created; not overwritten.\n");exit(2); }
$content = "APP_ENV=production\nAPP_ORIGIN={$origin}\nDB_HOST=SET_ON_HOST\nDB_PORT=3306\nDB_NAME=SET_ON_HOST\nDB_USER=SET_ON_HOST\nDB_PASSWORD=SET_ON_HOST\nAUTH_HMAC_KEY=" . bin2hex(random_bytes(32)) . "\nCSRF_SECRET=" . bin2hex(random_bytes(32)) . "\nAADHAAR_ENCRYPTION_KEY=" . bin2hex(random_bytes(32)) . "\nOUTBOX_ENCRYPTION_KEY=" . bin2hex(random_bytes(32)) . "\n";
if (fwrite($handle, $content) !== strlen($content)) { fclose($handle);throw new RuntimeException('Could not write complete environment file.'); }
fclose($handle);
if (PHP_OS_FAMILY !== 'Windows') chmod($path, 0600);
echo "Created backend/.env.production with independent random secrets. Configure database values securely on the host; keep this file outside the public web root. Existing local environment unchanged.\n";

