<?php

declare(strict_types=1);

// Included by ResourceSpace on pages/admin/admin_group_permissions.php while
// the plugin is active (register_plugin()). Defines hook functions only.

/**
 * SPEC-034 AC1: the plugin's two permissions on the page with a user group's
 * permissions, which asks for permission "a" itself. DrawOption() draws a box,
 * and the page stores it. In a group with "a" both are ticked and fixed, as
 * ResourceSpace's own plugins do.
 */
function HookC2pa_checkAdmin_group_permissionsAdditionalperms(): void // phpcs:ignore PSR1.Methods.CamelCapsMethodName
{
    require_once __DIR__ . '/../include/setup_page.php';

    $lang = c2pa_check_lang_strings($GLOBALS['lang'] ?? []);
    $permissions = $GLOBALS['permissions'] ?? null;
    $fixed = is_array($permissions) && in_array('a', $permissions, true);

    echo '<tr class="ListviewTitleStyle"><th colspan="3" class="permheader">'
        . htmlspecialchars(
            $lang['c2pa_check_permissions_title'] ?? 'c2pa_check_permissions_title',
            ENT_QUOTES | ENT_SUBSTITUTE,
            'UTF-8'
        ) . '</th></tr>';
    foreach (['c2pa_report', 'c2pa_review'] as $permission) {
        $key = 'c2pa_check_permission_' . substr($permission, strlen('c2pa_'));
        DrawOption($permission, $lang[$key] ?? $key, false, false, $fixed);
    }
}
