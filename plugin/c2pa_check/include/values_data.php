<?php

declare(strict_types=1);

/**
 * SPEC-023: who may see the values in a file, and reading them. Nothing
 * read here is stored or logged.
 */

/**
 * AC5: the resource of which the request asks the values, the path of its
 * original (false when there is none) and the SHA-256 of the file that was
 * last checked. Null: refused, and no file was looked for. ResourceSpace has
 * already refused a POST without its CSRF token (include/authenticate.php).
 *
 * @param array<array-key, mixed> $post
 * @return array{ref: int, path: string|false, checked: string|null}|null
 */
function c2pa_check_values_request(bool $active, mixed $method, array $post): ?array
{
    require_once __DIR__ . '/database.php';
    require_once __DIR__ . '/permissions.php';
    require_once __DIR__ . '/upload_hook.php';

    $asked = $post['ref'] ?? null;
    if (
        !$active || $method !== 'POST' || !c2pa_check_may_review()
        || !is_string($asked) || preg_match('/\A[1-9][0-9]{0,9}\z/', $asked) !== 1
    ) {
        return null;
    }
    $ref = (int) $asked;

    $hadMode = array_key_exists('use_error_exception', $GLOBALS);
    $previousMode = $GLOBALS['use_error_exception'] ?? null;
    $GLOBALS['use_error_exception'] = true; // a failed query throws instead of exit()
    try {
        if (!c2pa_check_full_access($ref)) {
            return null;
        }
        $rows = c2pa_check_query(
            'SELECT r.ref, v.file_sha256 FROM resource r'
                . ' LEFT JOIN c2pa_check_verification v ON v.resource = r.ref WHERE r.ref = ?',
            ['i', $ref]
        );
        $row = $rows[0] ?? null;
        if (!is_array($row)) {
            return null;
        }
        $checked = $row['file_sha256'] ?? null;
        return [
            'ref' => $ref,
            'path' => c2pa_check_original_path($ref),
            'checked' => is_string($checked) ? $checked : null,
        ];
    } catch (Throwable) {
        return null;
    } finally {
        if ($hadMode) {
            $GLOBALS['use_error_exception'] = $previousMode;
        } else {
            unset($GLOBALS['use_error_exception']);
        }
    }
}

/** Whether this user has full access to the resource: values come from the original. */
function c2pa_check_full_access(int $ref): bool
{
    return in_array(get_resource_access($ref), [0, '0'], true);
}

/**
 * AC4, AC7: what is found in the file, with the values; whether all of it
 * could be read; and the file's SHA-256 (null: not read).
 *
 * @param callable(string): (array<mixed>|string|null) $exiftool as for c2pa_check_scan_resource()
 * @param callable(resource): (list<array{category: string, where: string, item: string,
 *     values: list<mixed>}>|null) $manifests what is found in the Content Credentials; null: they could not be read
 * @return array{found: list<array{category: string, where: string, item: string, values: list<mixed>}>,
 *     complete: bool, sha256: string|null}
 */
function c2pa_check_read_values(string|false $path, callable $exiftool, callable $manifests): array
{
    require_once __DIR__ . '/privacy.php';
    require_once __DIR__ . '/after_image.php';

    $read = ['found' => [], 'complete' => false, 'sha256' => null];
    $stream = $path !== false && is_file($path) ? @fopen($path, 'rb') : false;
    if ($path === false || $stream === false) {
        return $read;
    }
    $read['complete'] = true;

    try {
        $json = $exiftool($path);
        if (is_array($json)) {
            $read['found'] = c2pa_check_file_found($json);
            if (c2pa_check_file_after_image($path, $json)) {
                $read['found'][]
                    = ['category' => 'after_image', 'where' => 'file', 'item' => 'after_image', 'values' => []];
            }
        } else {
            $read['complete'] = false;
        }
    } catch (Throwable) {
        $read['complete'] = false;
    }

    try {
        $hash = hash_init('sha256');
        hash_update_stream($hash, $stream);
        $read['sha256'] = hash_final($hash);
        $found = rewind($stream) ? $manifests($stream) : null;
        if ($found === null) {
            $read['complete'] = false;
        } else {
            array_push($read['found'], ...$found);
        }
    } catch (Throwable) {
        $read['complete'] = false;
    } finally {
        fclose($stream);
    }
    return $read;
}

/**
 * What is found in the Content Credentials of a file; null when the
 * verifier does not know the kind of file. The verifier's autoloader has
 * been loaded.
 *
 * @param resource $stream
 * @return list<array{category: string, where: string, item: string, values: list<mixed>}>|null
 */
function c2pa_check_manifest_values($stream): ?array
{
    require_once __DIR__ . '/privacy.php';
    require_once __DIR__ . '/verification.php';

    $report = (new Provemark\C2paVerifier\Verifier\Verifier())->verify($stream);
    if (!$report->hasManifest) {
        return $report->format === 'unknown' ? null : [];
    }
    // SPEC-028: as on upload, with the earlier signers and without redacted thumbnails
    return c2pa_check_manifest_found(
        $report->toArray(),
        c2pa_check_signers($report->evidence()),
        c2pa_check_redacted_of($report->toCrJson(...))
    );
}
