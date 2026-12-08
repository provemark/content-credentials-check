<?php

declare(strict_types=1);

/**
 * SPEC-001: PSR-4 autoloader for the bundled verifier only.
 *
 * Maps Provemark\C2paVerifier\ to the given src/ directory. Any other class
 * name is left to other autoloaders. Callers register it only when the
 * verifier class is not loaded yet (see c2pa_check_verifier()).
 */
function c2pa_check_register_autoloader(string $srcDir): void
{
    $base = realpath($srcDir);
    if ($base === false) {
        return;
    }

    spl_autoload_register(static function (string $class) use ($base): void {
        $prefix = 'Provemark\\C2paVerifier\\';
        if (!str_starts_with($class, $prefix)) {
            return;
        }
        $relative = substr($class, strlen($prefix));
        if ($relative === '' || preg_match('/^[A-Za-z0-9_\\\\]+$/', $relative) !== 1) {
            return;
        }
        $file = $base . '/' . str_replace('\\', '/', $relative) . '.php';
        if (is_file($file)) {
            require $file;
        }
    });
}
