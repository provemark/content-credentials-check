<?php

declare(strict_types=1);

/**
 * SPEC-002: verify the stored original after an upload and store the verdict,
 * wired to ResourceSpace. Never lets anything reach the upload (AC8): every
 * Throwable is caught, and while it runs ResourceSpace's errorhandler() is
 * told to throw ($use_error_exception) instead of printing the error or, for
 * a failed query, calling exit().
 *
 * @param mixed                                          $resourceRef
 * @param (callable(): array{operational: bool, ...})|null $environment default c2pa_check_environment()
 */
function c2pa_check_upload_hook($resourceRef, ?callable $environment = null): void
{
    require_once __DIR__ . '/environment.php';
    require_once __DIR__ . '/verification.php';

    $hadMode = array_key_exists('use_error_exception', $GLOBALS);
    $previousMode = $GLOBALS['use_error_exception'] ?? null;
    $GLOBALS['use_error_exception'] = true;
    try {
        c2pa_check_verify_resource(
            is_numeric($resourceRef) ? (int) $resourceRef : 0,
            $environment ?? static fn (): array => c2pa_check_environment(),
            'c2pa_check_original_path',
            'c2pa_check_verify_stream',
            'c2pa_check_store_row',
        );
    } catch (Throwable) {
        // Nothing to report to the uploader; the row, if any, says what went wrong.
    } finally {
        if ($hadMode) {
            $GLOBALS['use_error_exception'] = $previousMode;
        } else {
            unset($GLOBALS['use_error_exception']);
        }
    }
}

/**
 * Path of the stored original, or false. Read from the resource row, not the
 * get_resource_data() cache, which can be stale after a file replacement in
 * the same request. generate=false: create no folders.
 */
function c2pa_check_original_path(int $ref): string|false
{
    if ($ref <= 0) {
        return false;
    }
    $extension = ps_value('SELECT file_extension value FROM resource WHERE ref = ?', ['i', $ref], '');
    if (!is_string($extension) || $extension === '') {
        return false;
    }
    $path = get_resource_path($ref, true, '', false, $extension);
    return $path === '' ? false : $path;
}

/**
 * Replaces the resource's row in c2pa_check_verification. The plugin's only
 * database write (SPEC-002 AC10). ResourceSpace creates the table from
 * dbstruct/ on first use.
 *
 * @param array<string, string|int|null> $row
 */
function c2pa_check_store_row(int $ref, array $row): void
{
    $columns = ['resource'];
    $parameters = ['i', $ref];
    foreach ($row as $column => $value) {
        $columns[] = $column;
        $parameters[] = is_int($value) ? 'i' : 's';
        $parameters[] = $value;
    }
    ps_query(
        'REPLACE INTO c2pa_check_verification (' . implode(', ', $columns) . ') VALUES ('
            . implode(', ', array_fill(0, count($columns), '?')) . ')',
        $parameters
    );
}
