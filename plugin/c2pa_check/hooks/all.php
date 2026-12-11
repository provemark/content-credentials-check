<?php

declare(strict_types=1);

// Included by ResourceSpace on every page, API call and offline job while the
// plugin is active (register_plugin()). Defines hook functions only.

/**
 * SPEC-002: fired at the end of upload_file() (include/image_processing.php).
 * hook() passes ['resource_ref' => $ref] by name, so the parameter name is
 * part of the contract.
 *
 * @param mixed $resource_ref
 */
function HookC2pa_checkAllUploadfilesuccess($resource_ref): void // phpcs:ignore PSR1.Methods.CamelCapsMethodName
{
    require_once __DIR__ . '/../include/upload_hook.php';
    c2pa_check_upload_hook($resource_ref);
}

/**
 * SPEC-001 amendment 2: fired by delete_resource()
 * (include/resource_functions.php) just before a resource is removed from
 * the database, not when it is moved to the deleted state. hook() passes
 * array($ref) by position. Returns false so ResourceSpace carries on.
 *
 * @param mixed $ref
 */
function HookC2pa_checkAllBeforedeleteresourcefromdb($ref): bool // phpcs:ignore PSR1.Methods.CamelCapsMethodName
{
    require_once __DIR__ . '/../include/delete_hook.php';
    c2pa_check_delete_hook($ref);
    return false;
}

/**
 * SPEC-006: fired by ResourceSpace's cron job (batch/cron.php, after its own
 * jobs). Checks resources that were there before the plugin, within a time
 * budget. Never lets anything reach the cron run.
 */
function HookC2pa_checkAllCron(): void // phpcs:ignore PSR1.Methods.CamelCapsMethodName
{
    try {
        require_once __DIR__ . '/../include/library_scan.php';
        c2pa_check_cron_scan();
    } catch (Throwable) {
        // The rows, if any, say what went wrong.
    }
}

/**
 * SPEC-020 AC7: adds the report of a collection to ResourceSpace's menu with
 * the actions of that collection (compile_collection_actions() in
 * include/collections_functions.php), for administrators. Null, so that
 * nothing changes, for anyone else and for an external share link ($k).
 *
 * @param mixed $top_actions
 * @param mixed $options
 * @param mixed $collection_data
 * @param mixed $urlparams
 * @return array<array-key, mixed>|null
 */
function HookC2pa_checkAllRender_actions_add_collection_option( // phpcs:ignore PSR1.Methods.CamelCapsMethodName
    $top_actions,
    $options,
    $collection_data,
    $urlparams = []
): ?array {
    $shareKey = $GLOBALS['k'] ?? '';
    $ref = is_array($collection_data) ? ($collection_data['ref'] ?? null) : null;
    if ($shareKey !== '' || !is_numeric($ref) || (int) $ref <= 0 || !checkperm('a')) {
        return null;
    }
    // What other plugins added; ResourceSpace keeps it here while it calls them one by one.
    $added = $GLOBALS['hook_return_value'] ?? null;
    $all = is_array($added) ? $added : (is_array($options) ? $options : []);
    $base = is_string($GLOBALS['baseurl_short'] ?? null) ? $GLOBALS['baseurl_short'] : '/';
    $lang = is_array($GLOBALS['lang'] ?? null) ? $GLOBALS['lang'] : [];
    $all[] = [
        'value' => 'c2pa_check_report',
        'label' => $lang['c2pa_check_report_title'] ?? 'c2pa_check_report_title',
        'data_attr' => ['url' => $base . 'plugins/c2pa_check/pages/report.php?collection=' . (int) $ref],
        'category' => ACTIONGROUP_ADVANCED,
    ];
    return $all;
}

/**
 * SPEC-024: fired by search_special() (include/search_functions.php) for
 * every search, after ResourceSpace's own special searches. Null, so that
 * nothing changes, for a search that does not start with "!c2pa".
 *
 * @param mixed $search
 */
function HookC2pa_checkAllAddspecialsearch( // phpcs:ignore PSR1.Methods.CamelCapsMethodName
    $search,
    PreparedStatementQuery $select,
    PreparedStatementQuery $sql_join,
    PreparedStatementQuery $sql_filter
): ?PreparedStatementQuery {
    if (!is_string($search) || strncasecmp(ltrim($search), '!c2pa', 5) !== 0) {
        return null;
    }
    require_once __DIR__ . '/../include/search.php';
    return c2pa_check_search_query($search, $select, $sql_join, $sql_filter);
}
