<?php

declare(strict_types=1);

// Included by ResourceSpace on pages/user/user_home.php while the plugin is
// active (register_plugin()). Defines hook functions only.

/**
 * SPEC-034 AC7: the report in the menu under the user's own name, for who may
 * read it. They cannot open the setup page, which links to it, and need not
 * have the team menu. Nothing for anyone else.
 */
function HookC2pa_checkUser_homeUser_home_additional_links(): void // phpcs:ignore PSR1.Methods.CamelCapsMethodName
{
    require_once __DIR__ . '/../include/permissions.php';
    require_once __DIR__ . '/../include/setup_page.php';

    if (!c2pa_check_may_read()) {
        return;
    }
    $lang = c2pa_check_lang_strings($GLOBALS['lang'] ?? []);
    $e = static fn (string $value): string => htmlspecialchars($value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
    $base = is_string($GLOBALS['baseurl_short'] ?? null) ? $GLOBALS['baseurl_short'] : '/';
    echo '<li data-c2pa-menu><a href="' . $e($base . 'plugins/c2pa_check/pages/report.php') . '"'
        . ' onClick="return CentralSpaceLoad(this,true);"><i aria-hidden="true" class="icon-shield-check"></i><br />'
        . $e($lang['c2pa_check_report_title'] ?? 'c2pa_check_report_title') . '</a></li>';
}
