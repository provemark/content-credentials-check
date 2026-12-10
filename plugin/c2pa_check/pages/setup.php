<?php

declare(strict_types=1);

// SPEC-001: the plugin's setup page. Administrators only; changes nothing but
// the plugin's own tables when a part is missing (SPEC-018): shows
// whether the plugin can work in this installation, and (SPEC-005) whether
// downloads can break Content Credentials, and (SPEC-006) how many resources
// are not yet checked, and (SPEC-009, SPEC-011) how many are checked or
// read again. No settings yet.

include __DIR__ . '/../../../include/boot.php';
include __DIR__ . '/../../../include/authenticate.php';
require_once __DIR__ . '/../include/database.php';
require_once __DIR__ . '/../include/environment.php';
require_once __DIR__ . '/../include/setup_page.php';
require_once __DIR__ . '/../include/download_risk.php';
require_once __DIR__ . '/../include/report_data.php';
require_once __DIR__ . '/../include/verification.php';
require_once __DIR__ . '/../include/library_scan.php';
require_once __DIR__ . '/../include/privacy.php';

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

// SPEC-018: before the counts below, which need the tables.
$c2pa_check_result = c2pa_check_with_tables(c2pa_check_environment(), c2pa_check_tables_ready());
$c2pa_check_downloads = c2pa_check_download_causes(
    c2pa_check_download_settings(),
    null,
    c2pa_check_writable_mapped_fields()
);
$c2pa_check_scope = c2pa_check_report_scope();
$c2pa_check_version = c2pa_check_installed_verifier_version($c2pa_check_result);
// SPEC-009 AC6: without an installed version nothing is checked again, so no line.
$c2pa_check_outdated = $c2pa_check_version === null ? 0 : c2pa_check_scan_outdated_count($c2pa_check_version);
// SPEC-011 AC6: likewise for ExifTool; the cron scan reads again only with both versions known.
$c2pa_check_exiftool = c2pa_check_installed_exiftool_version($c2pa_check_result);
$c2pa_check_exiftool_outdated = $c2pa_check_version === null || $c2pa_check_exiftool === null
    ? 0 : c2pa_check_scan_exiftool_outdated_count($c2pa_check_exiftool);
$c2pa_check_base = is_string($GLOBALS['baseurl_short'] ?? null) ? $GLOBALS['baseurl_short'] : '/';

include __DIR__ . '/../../../include/header.php';
echo '<div class="BasicsBox">'
    . '<h1>' . escape($c2pa_check_lang['c2pa_check_title'] ?? 'c2pa_check_title') . '</h1>'
    . c2pa_check_render_environment($c2pa_check_result, $c2pa_check_lang)
    . c2pa_check_render_downloads($c2pa_check_downloads, $c2pa_check_lang)
    . c2pa_check_render_scan_status(
        $c2pa_check_scope === null ? null : $c2pa_check_scope['not_checked'],
        $c2pa_check_lang,
        $c2pa_check_base . 'plugins/c2pa_check/pages/report.php',
        $c2pa_check_outdated,
        $c2pa_check_exiftool_outdated
    )
    . '</div>';
include __DIR__ . '/../../../include/footer.php';
