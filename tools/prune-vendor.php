<?php

declare(strict_types=1);

/*
 * SPEC-001 amendment 2: leave only src/, LICENSE and composer.json in the
 * verifier's package directory, because a ResourceSpace plugin directory is
 * served by the web server and the package's other files (bin/ scripts,
 * documentation) must not be. Amendment 5: also remove vendor/bin/, where
 * Composer writes a proxy for the package's command-line tool, which the
 * pruning above removes (the plugin has no other dependency).
 *
 * Usage: php tools/prune-vendor.php <dir>/vendor/provemark/c2pa-verifier
 * Run by Composer after install and update (plugin/c2pa_check/composer.json).
 *
 * Refuses (exit 1, nothing deleted) any directory not named
 * vendor/provemark/c2pa-verifier, a link, or a package without src/. Links
 * inside, and a vendor/bin that is a link, are removed, never followed.
 * Running it twice changes nothing.
 */

const C2PA_PRUNE_KEEP = ['src', 'LICENSE', 'composer.json'];

function c2pa_prune_refuse(string $reason): never
{
    fwrite(STDERR, "prune-vendor: refused: $reason\n");
    exit(1);
}

function c2pa_prune_remove(string $path): void
{
    if (is_link($path) || !is_dir($path)) {
        if (!unlink($path)) {
            throw new RuntimeException("cannot delete $path");
        }
        return;
    }
    foreach (array_diff((array) scandir($path), ['.', '..']) as $entry) {
        c2pa_prune_remove($path . DIRECTORY_SEPARATOR . $entry);
    }
    if (!rmdir($path)) {
        throw new RuntimeException("cannot delete $path");
    }
}

$given = $argv[1] ?? '';
if ($given === '' || count($argv) !== 2) {
    c2pa_prune_refuse('give exactly one directory');
}
if (is_link(rtrim($given, '/\\'))) {
    c2pa_prune_refuse("$given is a link");
}
$dir = realpath($given);
if ($dir === false || !is_dir($dir)) {
    c2pa_prune_refuse("$given is not a directory");
}
$parts = explode(DIRECTORY_SEPARATOR, $dir);
if (array_slice($parts, -3) !== ['vendor', 'provemark', 'c2pa-verifier']) {
    c2pa_prune_refuse("$given is not a vendor/provemark/c2pa-verifier directory");
}
if (is_link($dir . '/src') || !is_dir($dir . '/src')) {
    c2pa_prune_refuse("$given has no src/ directory");
}

$removed = 0;
foreach (array_diff((array) scandir($dir), ['.', '..']) as $entry) {
    if (!in_array($entry, C2PA_PRUNE_KEEP, true)) {
        c2pa_prune_remove($dir . DIRECTORY_SEPARATOR . $entry);
        $removed++;
    }
}
$bin = dirname($dir, 2) . DIRECTORY_SEPARATOR . 'bin';
$binRemoved = is_link($bin) || file_exists($bin);
if ($binRemoved) {
    c2pa_prune_remove($bin);
}
echo "prune-vendor: kept " . implode(', ', C2PA_PRUNE_KEEP) . "; removed $removed entries"
    . ($binRemoved ? '; removed vendor/bin' : '') . "\n";
