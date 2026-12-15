<?php

declare(strict_types=1);

// SPEC-001: the plugin's setup page. Administrators only; changes nothing but
// the plugin's own tables when a part is missing (SPEC-018) and the plugin's
// settings, the profile (SPEC-019), unchanged downloads (SPEC-025) and
// warning about downloads (SPEC-026): shows
// whether the plugin can work in this installation, and (SPEC-005) whether
// downloads can break Content Credentials, and (SPEC-006) how many resources
// are not yet checked, and (SPEC-009, SPEC-011) how many are checked or
// read again, and (SPEC-029) whether signing works.

include __DIR__ . '/../../../include/boot.php';
include __DIR__ . '/../../../include/authenticate.php';
require_once __DIR__ . '/../include/database.php';
require_once __DIR__ . '/../include/environment.php';
require_once __DIR__ . '/../include/levels.php';
require_once __DIR__ . '/../include/setup_page.php';
require_once __DIR__ . '/../include/download_risk.php';
require_once __DIR__ . '/../include/report_data.php';
require_once __DIR__ . '/../include/verification.php';
require_once __DIR__ . '/../include/library_scan.php';
require_once __DIR__ . '/../include/privacy.php';
require_once __DIR__ . '/../include/guard.php';
require_once __DIR__ . '/../include/linkability.php';
require_once __DIR__ . '/../include/officer.php';
require_once __DIR__ . '/../include/sign.php';
require_once __DIR__ . '/../include/trust.php';
require_once __DIR__ . '/../include/trust_data.php';

$c2pa_check_lang = c2pa_check_lang_strings($GLOBALS['lang'] ?? []);

if (!checkperm('a')) {
    exit(escape($c2pa_check_lang['error-permissiondenied'] ?? 'Permission denied.'));
}

$c2pa_check_plugins = $GLOBALS['plugins'] ?? [];
$c2pa_check_active = is_array($c2pa_check_plugins) && in_array('c2pa_check', $c2pa_check_plugins, true);
if (!$c2pa_check_active) {
    // Not active: load the plugin's language strings for this page only,
    // as ResourceSpace's bundled plugins do.
    plugin_activate_for_setup('c2pa_check');
    $c2pa_check_lang = c2pa_check_lang_strings($GLOBALS['lang'] ?? []);
}

// SPEC-029 AC2: the paths are set in include/config.php only; the key may not be in ResourceSpace's folder
$c2pa_check_signing = c2pa_check_signing_state(
    c2pa_check_signing_config($GLOBALS),
    dirname(__DIR__, 3),
    get_temp_dir()
);

// SPEC-019 AC9, AC10: ResourceSpace has already refused a POST without its CSRF token (include/authenticate.php).
$c2pa_check_save = c2pa_check_settings_to_save(
    $c2pa_check_active,
    $_SERVER['REQUEST_METHOD'] ?? null,
    $_POST,
    $GLOBALS['c2pa_check_profile'] ?? null,
    $GLOBALS['c2pa_check_unchanged'] ?? null,
    $GLOBALS['c2pa_check_guard'] ?? null,
    $c2pa_check_signing['ok'], // SPEC-029 AC1
    $GLOBALS['c2pa_check_link'] ?? null // SPEC-030 AC1
);
if ($c2pa_check_save !== null) {
    set_plugin_config('c2pa_check', $c2pa_check_save);
    foreach ($c2pa_check_save as $c2pa_check_name => $c2pa_check_value) {
        $GLOBALS[$c2pa_check_name] = $c2pa_check_value; // for this page
    }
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
// SPEC-035 AC7, AC11: while the lists cannot be used nothing is checked again for them
$c2pa_check_lists = $c2pa_check_version === null ? null : c2pa_check_trust_used();
$c2pa_check_trust_outdated = ($c2pa_check_lists['ok'] ?? false)
    ? c2pa_check_scan_trust_outdated_count($c2pa_check_lists['id']) : 0;
$c2pa_check_base = is_string($GLOBALS['baseurl_short'] ?? null) ? $GLOBALS['baseurl_short'] : '/';

$c2pa_check_form = '';
if ($c2pa_check_active) {
    ob_start();
    generateFormToken('c2pa_check_profile');
    $c2pa_check_form = c2pa_check_render_profile(
        c2pa_check_profile($GLOBALS['c2pa_check_profile'] ?? null),
        $c2pa_check_lang,
        $c2pa_check_base . 'plugins/c2pa_check/pages/setup.php',
        (string) ob_get_clean(),
        $c2pa_check_save !== null,
        ($GLOBALS['c2pa_check_unchanged'] ?? null) === 'on',
        in_array('strip', $c2pa_check_downloads ?? [], true), // SPEC-025 AC8
        c2pa_check_guard_mode($GLOBALS['c2pa_check_guard'] ?? null), // SPEC-026 AC1
        $c2pa_check_signing, // SPEC-029 AC1
        ($GLOBALS['c2pa_check_link'] ?? null) === 'on' // SPEC-030 AC1
    );
}

// SPEC-035 AC1: the forms go to pages/trust.php, which sends the user back here
$c2pa_check_trust = '';
if ($c2pa_check_active) {
    ob_start();
    generateFormToken('c2pa_check_trust');
    $c2pa_check_trust = c2pa_check_render_trust(
        c2pa_check_trust_rows(),
        $c2pa_check_lang,
        $c2pa_check_base . 'plugins/c2pa_check/pages/trust.php',
        (string) ob_get_clean(),
        $_GET['c2pa_check_trust'] ?? null,
        time(),
        $c2pa_check_lists['ok'] ?? true
    );
}

include __DIR__ . '/../../../include/header.php';
echo '<div class="BasicsBox">'
    . '<h1>' . escape($c2pa_check_lang['c2pa_check_title'] ?? 'c2pa_check_title') . '</h1>'
    . c2pa_check_render_environment($c2pa_check_result, $c2pa_check_lang)
    . c2pa_check_render_downloads(
        $c2pa_check_downloads,
        $c2pa_check_lang,
        ($GLOBALS['c2pa_check_unchanged'] ?? null) === 'on' // SPEC-026 AC9
    )
    . c2pa_check_render_scan_status(
        $c2pa_check_scope === null ? null : $c2pa_check_scope['not_checked'],
        $c2pa_check_lang,
        $c2pa_check_base . 'plugins/c2pa_check/pages/report.php',
        $c2pa_check_outdated,
        $c2pa_check_exiftool_outdated,
        $c2pa_check_trust_outdated
    )
    // SPEC-032 AC9
    . c2pa_check_render_officer_link($c2pa_check_base . 'plugins/c2pa_check/pages/officer.php', null, $c2pa_check_lang)
    // SPEC-031 AC7: comparing files is off without a usable key
    . c2pa_check_render_link_setup(c2pa_check_link_key($GLOBALS['scramble_key'] ?? null) !== null, $c2pa_check_lang)
    . $c2pa_check_form
    // SPEC-029 AC8: below the choice, whose text speaks of "the certificate below"
    . c2pa_check_render_signing($c2pa_check_signing, $c2pa_check_lang)
    . $c2pa_check_trust
    . '</div>';
include __DIR__ . '/../../../include/footer.php';
