<?php

declare(strict_types=1);

/**
 * SPEC-001: check whether the plugin can work in this installation.
 *
 * Returns one entry per requirement, in a fixed order, and a single verdict.
 * The plugin fails closed: callers must do nothing when `operational` is
 * false. The PHP version is checked before any verifier file is loaded,
 * because the verifier does not parse on PHP < 8.3.
 *
 * Each check: `ok` true (passed), false (failed) or null (not attempted);
 * `reason` a key for the language file; `value` a version found, never a
 * filesystem path.
 *
 * @param callable(string): bool|null         $extensionLoaded default extension_loaded()
 * @param callable(): (string|false)|null     $exiftoolCommand default get_utility_path('exiftool'), which
 *                                                             returns a shell-escaped command, not a path
 * @param callable(string): string|null       $exiftoolVersion default runs `<command> -ver`
 *
 * @return array{operational: bool, checks: list<array{id: string, ok: bool|null, reason: string, value: string}>}
 */
function c2pa_check_environment(
    string $phpVersion = PHP_VERSION,
    ?callable $extensionLoaded = null,
    ?callable $exiftoolCommand = null,
    ?string $libDir = null,
    ?callable $exiftoolVersion = null,
): array {
    $extensionLoaded ??= static fn (string $ext): bool => extension_loaded($ext);
    $exiftoolCommand ??= static fn (): string|false => function_exists('get_utility_path')
        ? (get_utility_path('exiftool') ?: false)
        : false;
    $exiftoolVersion ??= static function (string $command): string {
        // $command is already escaped by ResourceSpace (get_executable_path()).
        $output = [];
        exec($command . ' -ver 2>/dev/null', $output);
        return trim($output[0] ?? '');
    };
    $libDir ??= dirname(__DIR__) . '/lib/c2pa-verifier';

    $phpOk = version_compare($phpVersion, '8.3.0', '>=');
    $checks = [
        c2pa_check_result('php', $phpOk, $phpOk ? 'ok' : 'too_old', $phpVersion),
    ];
    foreach (['openssl', 'mbstring'] as $ext) {
        $loaded = $extensionLoaded($ext);
        $checks[] = c2pa_check_result($ext, $loaded, $loaded ? 'ok' : 'missing', '');
    }
    $checks[] = $phpOk
        ? c2pa_check_verifier($libDir)
        : c2pa_check_result('verifier', null, 'not_attempted', '');
    $checks[] = c2pa_check_exiftool($exiftoolCommand, $exiftoolVersion);

    $operational = true;
    foreach ($checks as $check) {
        $operational = $operational && $check['ok'] === true;
    }

    return ['operational' => $operational, 'checks' => $checks];
}

/** @return array{id: string, ok: bool|null, reason: string, value: string} */
function c2pa_check_result(string $id, ?bool $ok, string $reason, string $value): array
{
    return ['id' => $id, 'ok' => $ok, 'reason' => $reason, 'value' => $value];
}

/**
 * The bundled verifier: present, loaded from the plugin, and of the version
 * named in its VERSION file.
 *
 * @return array{id: string, ok: bool|null, reason: string, value: string}
 */
function c2pa_check_verifier(string $libDir): array
{
    $class = 'Provemark\\C2paVerifier\\Verifier\\Verifier';
    $src = realpath($libDir . '/src');
    $versionFile = $libDir . '/VERSION';

    if ($src === false || !is_file($versionFile)) {
        return c2pa_check_result('verifier', false, 'missing', '');
    }
    $versionText = file_get_contents($versionFile);
    if ($versionText === false || preg_match('/^tag: v?(\S+)$/m', $versionText, $m) !== 1) {
        return c2pa_check_result('verifier', false, 'missing', '');
    }
    $expected = $m[1];

    try {
        if (!class_exists($class, false)) {
            require_once __DIR__ . '/autoload.php';
            c2pa_check_register_autoloader($src);
            if (!class_exists($class)) {
                return c2pa_check_result('verifier', false, 'missing', '');
            }
        }
        $reflection = new ReflectionClass($class);
        $file = $reflection->getFileName();
        if ($file === false || !str_starts_with($file, $src . DIRECTORY_SEPARATOR)) {
            return c2pa_check_result('verifier', false, 'elsewhere', '');
        }
        $found = $reflection->getConstant('VERSION');
    } catch (Throwable) {
        return c2pa_check_result('verifier', false, 'not_loadable', '');
    }
    if (!is_string($found)) {
        return c2pa_check_result('verifier', false, 'not_loadable', '');
    }

    return $found === $expected
        ? c2pa_check_result('verifier', true, 'ok', $found)
        : c2pa_check_result('verifier', false, 'mismatch', $found);
}

/**
 * @param callable(): (string|false) $exiftoolCommand
 * @param callable(string): string   $exiftoolVersion
 * @return array{id: string, ok: bool|null, reason: string, value: string}
 */
function c2pa_check_exiftool(callable $exiftoolCommand, callable $exiftoolVersion): array
{
    $command = $exiftoolCommand();
    if (!is_string($command) || $command === '') {
        return c2pa_check_result('exiftool', false, 'not_found', '');
    }
    $version = $exiftoolVersion($command);
    if (preg_match('/^\d+(\.\d+)*$/', $version) !== 1) {
        return c2pa_check_result('exiftool', false, 'not_working', '');
    }
    return c2pa_check_result('exiftool', true, 'ok', $version);
}
