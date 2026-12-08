<?php

declare(strict_types=1);

// SPEC-001: the plugin's setup page. Administrators only; read-only: shows
// whether the plugin can work in this installation, and (SPEC-005) whether
// downloads can break Content Credentials, and (SPEC-006) how many resources
// are not yet checked. No settings yet.

include __DIR__ . '/../../../include/boot.php';
include __DIR__ . '/../../../include/authenticate.php';
require_once __DIR__ . '/../include/environment.php';
require_once __DIR__ . '/../include/setup_page.php';
require_once __DIR__ . '/../include/download_risk.php';
require_once __DIR__ . '/../include/report_data.php';

$c2pa_check_lang = c2pa_check_lang_strings($GLOBALS['lang'] ?? []);

if (!checkperm('a')) {
    exit(escape($c2pa_check_lang['error-permissiondenied'] ?? 'Permission denied.'));
}

$c2pa_check_plugins = $GLOBALS['plugins'] ?? [];
if (!is_array($c2pa_check_plugins) || !in_array('c2pa_check', $c2pa_check_plugins, true)) {
    // Not active: load the plugin's language strings for this page only,
    // as ResourceSpace's bundled plugins do.
    plugin_activate_for_setup('c2pa_check');
    $c2pa_check_lang = c2pa_check_lang_strings($GLOBALS['lang'] ?? []);
}

$c2pa_check_result = c2pa_check_environment();
$c2pa_check_downloads = c2pa_check_download_causes(
    c2pa_check_download_settings(),
    null,
    c2pa_check_writable_mapped_fields()
);
$c2pa_check_scope = c2pa_check_report_scope();
$c2pa_check_base = is_string($GLOBALS['baseurl_short'] ?? null) ? $GLOBALS['baseurl_short'] : '/';

include __DIR__ . '/../../../include/header.php';
echo '<div class="BasicsBox">'
    . '<h1>' . escape($c2pa_check_lang['c2pa_check_title'] ?? 'c2pa_check_title') . '</h1>'
    . c2pa_check_render_environment($c2pa_check_result, $c2pa_check_lang)
    . c2pa_check_render_downloads($c2pa_check_downloads, $c2pa_check_lang)
    . c2pa_check_render_scan_status(
        $c2pa_check_scope === null ? null : $c2pa_check_scope['not_checked'],
        $c2pa_check_lang,
        $c2pa_check_base . 'plugins/c2pa_check/pages/report.php'
    )
    . '</div>';
include __DIR__ . '/../../../include/footer.php';
