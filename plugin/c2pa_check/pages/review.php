<?php

declare(strict_types=1);

// SPEC-022: marks a resource as reviewed, or takes the mark away, for the
// form on the resource's page. Only for who may review (SPEC-034); POST
// only, and ResourceSpace refuses a POST without its CSRF token
// (include/authenticate.php). Shows nothing: sends the user back.

include __DIR__ . '/../../../include/boot.php';
include __DIR__ . '/../../../include/authenticate.php';
require_once __DIR__ . '/../include/setup_page.php';
require_once __DIR__ . '/../include/review_data.php';

$c2pa_check_plugins = $GLOBALS['plugins'] ?? [];
$c2pa_check_result = c2pa_check_review_post(
    is_array($c2pa_check_plugins) && in_array('c2pa_check', $c2pa_check_plugins, true),
    $_SERVER['REQUEST_METHOD'] ?? null,
    $_POST,
    $GLOBALS['userref'] ?? null
);
if ($c2pa_check_result === null) {
    $c2pa_check_lang = c2pa_check_lang_strings($GLOBALS['lang'] ?? []);
    exit(escape($c2pa_check_lang['error-permissiondenied'] ?? 'Permission denied.'));
}

redirect('pages/view.php?ref=' . $c2pa_check_result['ref']
    . ($c2pa_check_result['outcome'] === 'done' ? '' : '&c2pa_check_review=' . $c2pa_check_result['outcome']));
