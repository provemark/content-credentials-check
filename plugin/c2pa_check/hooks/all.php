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
 * include/collections_functions.php), for who may read it. Null, so that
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
    require_once __DIR__ . '/../include/permissions.php';

    $ref = is_array($collection_data) ? ($collection_data['ref'] ?? null) : null;
    if (!is_numeric($ref) || (int) $ref <= 0 || !c2pa_check_may_read()) {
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

/**
 * SPEC-024 AC6: fired by include/search_title_processing.php, which makes
 * the title above the results of a search, in the global $search_title.
 */
function HookC2pa_checkAllAddspecialsearchtitle(): void // phpcs:ignore PSR1.Methods.CamelCapsMethodName
{
    $search = $GLOBALS['search'] ?? null;
    if (!is_string($search) || !str_starts_with(ltrim($search), '!c2pa')) {
        return;
    }
    require_once __DIR__ . '/../include/search.php';
    $lang = is_array($GLOBALS['lang'] ?? null) ? $GLOBALS['lang'] : [];
    $title = c2pa_check_search_allowed() ? c2pa_check_search_title($search, $lang) : null;
    if ($title !== null) {
        $url = is_string($GLOBALS['search_url'] ?? null) ? $GLOBALS['search_url'] : '';
        // as ResourceSpace writes the titles of its own special searches
        $GLOBALS['search_title'] = '<div class="BreadcrumbsBox BreadcrumbsBoxSlim BreadcrumbsBoxTheme">'
            . '<div class="SearchBreadcrumbs"><a href="' . htmlspecialchars($url, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8')
            . '" onClick="return CentralSpaceLoad(this,true);">'
            . htmlspecialchars($title, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8') . '</a></div></div> ';
    }
}

/**
 * SPEC-025: whether files with intact Content Credentials are downloaded
 * unchanged: the plugin's setting. Off unless it was saved as on.
 */
function c2pa_check_unchanged_on(): bool
{
    return ($GLOBALS['c2pa_check_unchanged'] ?? null) === 'on';
}

/**
 * SPEC-025 AC3: fired by pages/download.php just before it decides whether
 * to remove or write metadata, in the copy that it sends. SPEC-026 AC4:
 * first, the original of a file to review is not sent to a visitor who is
 * blocked: HTTP 403, a short page, and the request ends. SPEC-027 AC2: with
 * clean, a checked copy is sent instead when one can be made, with
 * ResourceSpace's writing and removing of metadata off for it.
 */
function HookC2pa_checkAllModifydownloadpath(): void // phpcs:ignore PSR1.Methods.CamelCapsMethodName
{
    require_once __DIR__ . '/../include/guard.php';
    if (c2pa_check_guard_download_blocked($GLOBALS)) {
        // SPEC-029 AC3: with clean and sign, the copy signed; blocked when that fails
        $copy = c2pa_check_guard_cleans(c2pa_check_guard_mode($GLOBALS['c2pa_check_guard'] ?? null))
            ? c2pa_check_guard_clean_download($GLOBALS, c2pa_check_guard_signs()) : null;
        if ($copy !== null) {
            $GLOBALS['path'] = $copy;
            $GLOBALS['exiftool_write'] = false;
            $GLOBALS['exiftool_remove_existing'] = false;
            return;
        }
        require_once __DIR__ . '/../include/setup_page.php';
        http_response_code(403);
        echo c2pa_check_render_blocked(c2pa_check_lang_strings($GLOBALS['lang'] ?? []));
        exit();
    }
    if (!c2pa_check_unchanged_on()) {
        return;
    }
    require_once __DIR__ . '/../include/unchanged.php';
    $ref = c2pa_check_download_original($GLOBALS);
    if ($ref !== null && c2pa_check_credentials_intact($ref)) {
        $GLOBALS['exiftool_write'] = false; // alone, this would switch removing on
        $GLOBALS['exiftool_remove_existing'] = false;
    }
}

/**
 * SPEC-025 AC4: fired by process_collection_download()
 * (include/collections_functions.php) for each file, before metadata is
 * written. SPEC-026 AC5: returns a path where no file is, so that the
 * original of a file to review is left out for a visitor who is blocked;
 * otherwise null: the file is not replaced. SPEC-027 AC5: with clean, a
 * checked copy instead when one can be made; ResourceSpace does not write
 * its fields into it (as SPEC-025 AC4 leaves a file unchanged).
 *
 * @param mixed $resource
 * @param mixed $size
 * @param mixed $extension
 * @param mixed $exists
 */
function HookC2pa_checkAllReplacedownloadfile( // phpcs:ignore PSR1.Methods.CamelCapsMethodName
    $resource,
    $size = null,
    $extension = null,
    $exists = null
): ?string {
    require_once __DIR__ . '/../include/unchanged.php';
    c2pa_check_leave_extension(null);
    require_once __DIR__ . '/../include/guard.php';
    $replacement = c2pa_check_guard_collection_file($resource, $size, $exists);
    if ($replacement !== null) {
        $resourceExtension = is_array($resource) ? ($resource['file_extension'] ?? null) : null;
        if (is_file($replacement) && is_string($resourceExtension)) {
            c2pa_check_leave_extension($resourceExtension); // write_metadata() goes by the resource's extension
        }
        return $replacement;
    }
    if (!c2pa_check_unchanged_on()) {
        return null;
    }
    if (!($GLOBALS['exiftool_write_option'] ?? false)) {
        return null; // nothing would be written
    }
    $original = c2pa_check_collection_original($resource, $size, $extension, $exists);
    if ($original !== null && c2pa_check_credentials_intact($original[0])) {
        c2pa_check_leave_extension($original[1]);
    }
    return null;
}

/**
 * SPEC-026 AC5: fired on pages/collection_download.php with the resources
 * that the visitor may download ($result), before the page or the download
 * is made: those that are not clear are taken out for a visitor who is
 * blocked; with clean (SPEC-027 AC5), those that can be cleaned are kept.
 * When none is left, ResourceSpace says that nothing can be downloaded.
 * Null: $result is left as it is.
 *
 * @return list<mixed>|null
 */
function HookC2pa_checkAllModifycollectiondownload(): ?array // phpcs:ignore PSR1.Methods.CamelCapsMethodName
{
    require_once __DIR__ . '/../include/guard.php';
    c2pa_check_guard_counts(null, true);
    $collection = c2pa_check_guard_ref($GLOBALS['collection'] ?? null);
    if ($collection === 0 || !c2pa_check_guard_blocks()) {
        return null;
    }
    require_once __DIR__ . '/../include/levels.php';
    $filtered = c2pa_check_guard_filter(
        $GLOBALS['result'] ?? null,
        c2pa_check_guard_collection_states($collection, c2pa_check_profile($GLOBALS['c2pa_check_profile'] ?? null)),
        c2pa_check_guard_cleans(c2pa_check_guard_mode($GLOBALS['c2pa_check_guard'] ?? null))
    );
    if ($filtered === null) {
        return null;
    }
    c2pa_check_guard_counts(['left_out' => $filtered[1], 'cleaned' => $filtered[2]]);
    return $filtered[0];
}

/**
 * SPEC-026 AC5: fired on pages/collection_download.php, in the form, before
 * the choice of size: how many files are left out for this visitor, and
 * (SPEC-027 AC5) how many will be cleaned copies.
 */
function HookC2pa_checkAllCollectiondownloadmessage(): void // phpcs:ignore PSR1.Methods.CamelCapsMethodName
{
    require_once __DIR__ . '/../include/guard.php';
    $counts = c2pa_check_guard_counts();
    if ($counts !== null) {
        require_once __DIR__ . '/../include/setup_page.php';
        $lang = c2pa_check_lang_strings($GLOBALS['lang'] ?? []);
        echo c2pa_check_render_cleaned($counts['cleaned'], $lang),
            c2pa_check_render_left_out($counts['left_out'], $lang);
    }
}

/**
 * SPEC-025 AC7, SPEC-027 AC5: fired after metadata was written into a file
 * of a collection. Also fired by pages/download.php, where there is nothing
 * to take back.
 */
function HookC2pa_checkAllModifydownloadfile(): void // phpcs:ignore PSR1.Methods.CamelCapsMethodName
{
    require_once __DIR__ . '/../include/unchanged.php';
    c2pa_check_leave_extension(null);
}

/**
 * SPEC-025 AC7: fired once at the end of every collection, also when its
 * last file was skipped. Returns nothing: the name stays ResourceSpace's.
 */
function HookC2pa_checkAllChangecollectiondownloadname(): void // phpcs:ignore PSR1.Methods.CamelCapsMethodName
{
    HookC2pa_checkAllModifydownloadfile();
}
