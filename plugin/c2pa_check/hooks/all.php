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
