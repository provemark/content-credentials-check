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
 * @param callable(string): (string|false)|null $exiftoolVersion default c2pa_check_exiftool_version(); false:
 *                                                              no answer in time (SPEC-007)
 *
 * @return array{operational: bool, checks: list<array{id: string, ok: bool|null, reason: string, value: string}>}
 */
function c2pa_check_environment(
    string $phpVersion = PHP_VERSION,
    ?callable $extensionLoaded = null,
    ?callable $exiftoolCommand = null,
    ?string $vendorDir = null,
    ?callable $exiftoolVersion = null,
): array {
    $extensionLoaded ??= static fn (string $ext): bool => extension_loaded($ext);
    $exiftoolCommand ??= static fn (): string|false => function_exists('get_utility_path')
        ? (get_utility_path('exiftool') ?: false)
        : false;
    $exiftoolVersion ??= static fn (string $command): string|false => c2pa_check_exiftool_version($command);
    $vendorDir ??= dirname(__DIR__) . '/vendor';

    $phpOk = version_compare($phpVersion, '8.3.0', '>=');
    $checks = [
        c2pa_check_result('php', $phpOk, $phpOk ? 'ok' : 'too_old', $phpVersion),
    ];
    foreach (['openssl', 'mbstring'] as $ext) {
        $loaded = $extensionLoaded($ext);
        $checks[] = c2pa_check_result($ext, $loaded, $loaded ? 'ok' : 'missing', '');
    }
    $checks[] = $phpOk
        ? c2pa_check_verifier($vendorDir)
        : c2pa_check_result('verifier', null, 'not_attempted', '');
    $checks[] = c2pa_check_exiftool($exiftoolCommand, $exiftoolVersion);

    $operational = true;
    foreach ($checks as $check) {
        $operational = $operational && $check['ok'] === true;
    }

    return ['operational' => $operational, 'checks' => $checks];
}

/**
 * SPEC-018 AC5: the sixth requirement, for the setup page: the plugin's
 * tables are complete ($ready, from c2pa_check_tables_ready()).
 *
 * @param array{
 *     operational: bool,
 *     checks: list<array{id: string, ok: bool|null, reason: string, value: string}>
 * } $result
 * @return array{operational: bool, checks: list<array{id: string, ok: bool|null, reason: string, value: string}>}
 */
function c2pa_check_with_tables(array $result, bool $ready): array
{
    $result['checks'][] = c2pa_check_result('tables', $ready, $ready ? 'ok' : 'tables_incomplete', '');
    $result['operational'] = $result['operational'] && $ready;
    return $result;
}

/** @return array{id: string, ok: bool|null, reason: string, value: string} */
function c2pa_check_result(string $id, ?bool $ok, string $reason, string $value): array
{
    return ['id' => $id, 'ok' => $ok, 'reason' => $reason, 'value' => $value];
}

/**
 * The verifier installed by Composer in the plugin's vendor/ (SPEC-001
 * amendment 1): present, loaded from there, and of the version Composer
 * recorded in vendor/composer/installed.json.
 *
 * @return array{id: string, ok: bool|null, reason: string, value: string}
 */
function c2pa_check_verifier(string $vendorDir): array
{
    $class = 'Provemark\\C2paVerifier\\Verifier\\Verifier';
    $src = realpath($vendorDir . '/provemark/c2pa-verifier/src');
    $expected = c2pa_check_installed_version($vendorDir . '/composer/installed.json', 'provemark/c2pa-verifier');

    if ($src === false || $expected === null) {
        return c2pa_check_result('verifier', false, 'missing', '');
    }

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
 * The version of a package as Composer recorded it in installed.json, without
 * a leading "v"; null if the file is missing, not JSON, or does not list it.
 * Reads data only: installed.php, which is code, is never included.
 */
function c2pa_check_installed_version(string $installedJson, string $package): ?string
{
    $text = is_file($installedJson) ? file_get_contents($installedJson) : false;
    if ($text === false) {
        return null;
    }
    $data = json_decode($text, true);
    $packages = is_array($data) ? ($data['packages'] ?? null) : null;
    if (!is_array($packages)) {
        return null;
    }
    foreach ($packages as $entry) {
        if (is_array($entry) && ($entry['name'] ?? null) === $package && is_string($entry['version'] ?? null)) {
            return ltrim($entry['version'], 'v');
        }
    }
    return null;
}

/**
 * @param callable(): (string|false) $exiftoolCommand
 * @param callable(string): (string|false) $exiftoolVersion false: no answer in time
 * @return array{id: string, ok: bool|null, reason: string, value: string}
 */
function c2pa_check_exiftool(callable $exiftoolCommand, callable $exiftoolVersion): array
{
    $command = $exiftoolCommand();
    if (!is_string($command) || $command === '') {
        return c2pa_check_result('exiftool', false, 'not_found', '');
    }
    $version = $exiftoolVersion($command);
    if ($version === false) {
        return c2pa_check_result('exiftool', false, 'timed_out', '');
    }
    if (preg_match('/^\d+(\.\d+)*$/', $version) !== 1) {
        return c2pa_check_result('exiftool', false, 'not_working', '');
    }
    return c2pa_check_result('exiftool', true, 'ok', $version);
}

/**
 * The first line of `<command> -ver` (trimmed; '' when it fails), or false
 * when ExifTool does not answer within the limit (SPEC-007: 10 seconds).
 * $command is already escaped by ResourceSpace (get_utility_path()).
 */
function c2pa_check_exiftool_version(string $command, ?int $seconds = null): string|false
{
    require_once __DIR__ . '/process.php';
    $result = c2pa_check_run_limited($command . ' -ver', $seconds ?? c2pa_check_version_timeout());
    if ($result['status'] === 'timeout') {
        return false;
    }
    if ($result['status'] !== 'ok') {
        return '';
    }
    return trim(explode("\n", $result['output'])[0]);
}
