<?php

declare(strict_types=1);

// SPEC-023: the personal data in one resource's file, read from it now, for
// someone who may review (SPEC-034) and asks for it. POST only, so that an address in the
// history opens nothing; ResourceSpace refuses a POST without its CSRF token
// (include/authenticate.php). Stores and logs nothing.

include __DIR__ . '/../../../include/boot.php';
include __DIR__ . '/../../../include/authenticate.php';
require_once __DIR__ . '/../include/environment.php';
require_once __DIR__ . '/../include/levels.php';
require_once __DIR__ . '/../include/privacy.php';
require_once __DIR__ . '/../include/setup_page.php';
require_once __DIR__ . '/../include/values.php';
require_once __DIR__ . '/../include/values_data.php';

$c2pa_check_lang = c2pa_check_lang_strings($GLOBALS['lang'] ?? []);
$c2pa_check_plugins = $GLOBALS['plugins'] ?? [];
$c2pa_check_request = c2pa_check_values_request(
    is_array($c2pa_check_plugins) && in_array('c2pa_check', $c2pa_check_plugins, true),
    $_SERVER['REQUEST_METHOD'] ?? null,
    $_POST
);
if ($c2pa_check_request === null) {
    exit(escape($c2pa_check_lang['error-permissiondenied'] ?? 'Permission denied.'));
}

// the check loads the verifier; without it nothing is read
$c2pa_check_ready = c2pa_check_environment()['operational'] === true;
$c2pa_check_command = $c2pa_check_ready ? get_utility_path('exiftool') : false;
$c2pa_check_read = c2pa_check_read_values(
    $c2pa_check_request['path'],
    static fn (string $path): array|string|null => is_string($c2pa_check_command) && $c2pa_check_command !== ''
        ? c2pa_check_run_exiftool($c2pa_check_command, $path) : null,
    /** @param resource $stream */
    static fn ($stream): ?array => $c2pa_check_ready ? c2pa_check_manifest_values($stream) : null
);

header('Cache-Control: no-store');
include __DIR__ . '/../../../include/header.php';
echo c2pa_check_render_values_page(
    $c2pa_check_read,
    $c2pa_check_request['checked'],
    $c2pa_check_lang,
    c2pa_check_profile($GLOBALS['c2pa_check_profile'] ?? null), // SPEC-019 AC9
    (is_string($GLOBALS['baseurl_short'] ?? null) ? $GLOBALS['baseurl_short'] : '/')
        . 'pages/view.php?ref=' . $c2pa_check_request['ref']
);
include __DIR__ . '/../../../include/footer.php';
