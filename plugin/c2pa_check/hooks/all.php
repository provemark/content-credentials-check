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
