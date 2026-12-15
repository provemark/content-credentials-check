<?php

declare(strict_types=1);

// SPEC-035: adds or removes a trust list, for the forms on the setup page.
// Administrators only; POST only, and ResourceSpace refuses a POST without
// its CSRF token (include/authenticate.php). Shows nothing: sends the user
// back to the setup page.

include __DIR__ . '/../../../include/boot.php';
include __DIR__ . '/../../../include/authenticate.php';
require_once __DIR__ . '/../include/setup_page.php';
require_once __DIR__ . '/../include/trust_data.php';

$c2pa_check_plugins = $GLOBALS['plugins'] ?? [];
$c2pa_check_outcome = c2pa_check_trust_post(
    is_array($c2pa_check_plugins) && in_array('c2pa_check', $c2pa_check_plugins, true),
    $_SERVER['REQUEST_METHOD'] ?? null,
    $_POST,
    $_FILES,
    $GLOBALS['userref'] ?? null
);
if ($c2pa_check_outcome === null) {
    $c2pa_check_lang = c2pa_check_lang_strings($GLOBALS['lang'] ?? []);
    exit(escape($c2pa_check_lang['error-permissiondenied'] ?? 'Permission denied.'));
}

redirect('plugins/c2pa_check/pages/setup.php?c2pa_check_trust=' . $c2pa_check_outcome);
