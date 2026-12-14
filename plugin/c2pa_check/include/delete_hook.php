<?php

declare(strict_types=1);

/**
 * SPEC-001 amendment 2: when ResourceSpace removes a resource from the
 * database, delete the resource's rows from the plugin's own tables.
 * A resource moved to the deleted state is not removed and keeps its rows.
 *
 * Never lets anything reach ResourceSpace's deletion: each delete is caught
 * on its own, so a failure in one still runs the others, and while it runs
 * errorhandler() is told to throw ($use_error_exception) instead of calling
 * exit() on a failed query.
 */
function c2pa_check_delete_hook(mixed $resourceRef): void
{
    require_once __DIR__ . '/database.php';

    $ref = match (true) {
        is_int($resourceRef) => $resourceRef,
        is_string($resourceRef) && ctype_digit($resourceRef) => (int) $resourceRef,
        default => 0,
    };
    if ($ref <= 0) {
        return;
    }

    $hadMode = array_key_exists('use_error_exception', $GLOBALS);
    $previousMode = $GLOBALS['use_error_exception'] ?? null;
    $GLOBALS['use_error_exception'] = true;
    try {
        foreach (
            [
                'DELETE FROM c2pa_check_verification WHERE resource = ?',
                'DELETE FROM c2pa_check_privacy WHERE resource = ?',
                'DELETE FROM c2pa_check_review WHERE resource = ?', // SPEC-022 AC8
                'DELETE FROM c2pa_check_link WHERE resource = ?', // SPEC-031 AC8
            ] as $sql
        ) {
            try {
                c2pa_check_query($sql, ['i', $ref]);
            } catch (Throwable) {
                // The row stays; the resource is deleted all the same.
            }
        }
    } finally {
        if ($hadMode) {
            $GLOBALS['use_error_exception'] = $previousMode;
        } else {
            unset($GLOBALS['use_error_exception']);
        }
    }
}
