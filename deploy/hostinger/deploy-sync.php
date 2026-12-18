<?php
declare(strict_types=1);

// Compares the deployed site with the package manifest and removes files the package no longer contains.
// Runs from api/ on the server (a one-shot hPanel cron job or SSH):
//   cd ~/domains/<domain>/api && php deploy-sync.php           report only
//   cd ~/domains/<domain>/api && php deploy-sync.php --apply   also delete extra files and empty folders
// It looks only at public_html/ and api/ in the domain folder. Never touched: the live api/.env and
// anything listed in KEEP. Other folders of the domain (mail, logs) are never looked at.
if (PHP_SAPI !== 'cli') {
    exit(1);
}

const KEEP = ['api/.env'];
const MANIFEST = 'api/deploy-manifest.txt';

$root = dirname(__DIR__);
$manifestFile = __DIR__ . '/deploy-manifest.txt';
$apply = in_array('--apply', $argv, true);
if (!is_file($manifestFile) || !is_dir($root . '/public_html') || !is_dir($root . '/api')) {
    fwrite(STDERR, "deploy-sync: manifest missing or unexpected location ({$root}); nothing done.\n");
    exit(2);
}

$expected = [];
foreach (file($manifestFile, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES) as $line) {
    [$hash, $path] = explode('  ', $line, 2);
    $expected[$path] = $hash;
}

$actual = [];
foreach (['public_html', 'api'] as $tree) {
    $items = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($root . '/' . $tree, FilesystemIterator::SKIP_DOTS));
    foreach ($items as $item) {
        if ($item->isFile()) {
            $actual[str_replace('\\', '/', substr($item->getPathname(), strlen($root) + 1))] = md5_file($item->getPathname());
        }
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
    if (!isset($expected[$path]) && !in_array($path, KEEP, true) && $path !== MANIFEST) {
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
        // Only ever delete inside the two package folders.
        if (!str_starts_with($path, 'public_html/') && !str_starts_with($path, 'api/')) {
            continue;
        }
        unlink($root . '/' . $path);
        echo "deleted {$path}\n";
    }
    // Remove folders the deletions left empty, deepest first.
    foreach (['public_html', 'api'] as $tree) {
        $dirs = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($root . '/' . $tree, FilesystemIterator::SKIP_DOTS), RecursiveIteratorIterator::CHILD_FIRST);
        foreach ($dirs as $item) {
            if ($item->isDir() && count(scandir($item->getPathname())) === 2) {
                rmdir($item->getPathname());
                echo 'removed empty folder ' . substr($item->getPathname(), strlen($root) + 1) . "\n";
            }
        }
    }
}
exit($differ || $missing ? 1 : 0);
