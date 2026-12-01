<?php
declare(strict_types=1);

// Compares the deployed site with the package manifest and removes files the package no longer contains.
// Runs from public_html/api/public/internal on the server (a one-shot hPanel cron job or SSH).
//   php deploy-sync.php           report only: files that differ, extra files, missing files
//   php deploy-sync.php --apply   also delete the extra files and then-empty folders
// Never touched: the live .env and anything listed in KEEP. Files outside public_html are never looked at.
if (PHP_SAPI !== 'cli') {
    exit(1);
}

const KEEP = ['api/public/internal/.env'];

$root = dirname(__DIR__, 3);
$manifestFile = __DIR__ . '/deploy-manifest.txt';
$apply = in_array('--apply', $argv, true);
if (!is_file($manifestFile) || basename($root) !== 'public_html') {
    fwrite(STDERR, "deploy-sync: manifest missing or unexpected location ({$root}); nothing done.\n");
    exit(2);
}

$expected = [];
foreach (file($manifestFile, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES) as $line) {
    [$hash, $path] = explode('  ', $line, 2);
    $expected[$path] = $hash;
}

$actual = [];
$items = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($root, FilesystemIterator::SKIP_DOTS));
foreach ($items as $item) {
    if ($item->isFile()) {
        $actual[str_replace('\\', '/', substr($item->getPathname(), strlen($root) + 1))] = md5_file($item->getPathname());
    }
}

$differ = $missing = $extra = [];
foreach ($expected as $path => $hash) {
    if (!isset($actual[$path])) {
        $missing[] = $path;
    } elseif ($actual[$path] !== $hash) {
        $differ[] = $path;
    }
}
foreach (array_keys($actual) as $path) {
    if (!isset($expected[$path]) && !in_array($path, KEEP, true) && $path !== 'api/public/internal/deploy-manifest.txt') {
        $extra[] = $path;
    }
}
sort($extra);

printf("deploy-sync: %d files on server, %d in package, env kept: %s\n", count($actual), count($expected), isset($actual[KEEP[0]]) ? 'yes' : 'MISSING');
foreach (['differ' => $differ, 'missing' => $missing, 'extra' => $extra] as $label => $list) {
    printf("%s: %d%s\n", $label, count($list), $list ? "\n  " . implode("\n  ", $list) : '');
}

if ($apply && $extra) {
    foreach ($extra as $path) {
        unlink($root . '/' . $path);
        echo "deleted {$path}\n";
    }
    // Remove folders the deletions left empty, deepest first.
    foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator($root, FilesystemIterator::SKIP_DOTS), RecursiveIteratorIterator::CHILD_FIRST) as $item) {
        if ($item->isDir() && count(scandir($item->getPathname())) === 2) {
            rmdir($item->getPathname());
            echo 'removed empty folder ' . substr($item->getPathname(), strlen($root) + 1) . "\n";
        }
    }
}
exit($differ || $missing ? 1 : 0);
