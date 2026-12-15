<?php

declare(strict_types=1);

/**
 * SPEC-002 and SPEC-003, wired to ResourceSpace: verify the stored original
 * and store the verdict, then scan it for personal data and store the
 * findings. Never lets anything reach the upload (SPEC-002 AC8): every
 * Throwable is caught, and while it runs ResourceSpace's errorhandler() is
 * told to throw ($use_error_exception) instead of printing the error or, for
 * a failed query, calling exit(). A failure in one part does not stop the
 * other.
 *
 * @param mixed                                          $resourceRef
 * @param (callable(): array{operational: bool, ...})|null $environment default c2pa_check_environment()
 * @param array{settings: Provemark\C2paVerifier\Trust\TrustSettings|null, id: string, ok: bool}|null $trust
 *     SPEC-035: the trust lists; default c2pa_check_trust_used()
 */
function c2pa_check_upload_hook($resourceRef, ?callable $environment = null, ?array $trust = null): void
{
    require_once __DIR__ . '/database.php';
    require_once __DIR__ . '/environment.php';
    require_once __DIR__ . '/verification.php';
    require_once __DIR__ . '/privacy.php';
    require_once __DIR__ . '/trust_data.php';

    $hadMode = array_key_exists('use_error_exception', $GLOBALS);
    $previousMode = $GLOBALS['use_error_exception'] ?? null;
    $GLOBALS['use_error_exception'] = true;
    try {
        $ref = is_numeric($resourceRef) ? (int) $resourceRef : 0;
        $env = $environment !== null ? $environment() : c2pa_check_environment();
        $once = static fn (): array => $env; // the check runs once per upload
        if ($env['operational'] !== true || !c2pa_check_tables_ready()) {
            return; // SPEC-018 AC1: without its tables the plugin does nothing
        }

        $trust ??= c2pa_check_trust_used();
        try {
            $summary = c2pa_check_verify_resource(
                $ref,
                $once,
                'c2pa_check_original_path',
                static fn ($stream): array => c2pa_check_verify_stream($stream, $trust['settings']),
                'c2pa_check_store_row',
                null,
                $trust['id'],
            );
        } catch (Throwable) {
            $summary = null;
        }

        // SPEC-003 AC1/AC7: manifest findings only when a manifest was read.
        $manifestFindings = null;
        $manifestLinks = [];
        if ($summary !== null && $summary['has_manifest']) {
            $manifestFindings = $summary['manifest_findings'] ?? [];
            $manifestLinks = $summary['link_values'] ?? []; // SPEC-031
        }
        $command = get_utility_path('exiftool');
        c2pa_check_scan_resource(
            $ref,
            $once,
            'c2pa_check_original_path',
            static fn (string $path): array|string|null => is_string($command) && $command !== ''
                ? c2pa_check_run_exiftool($command, $path)
                : null,
            $manifestFindings,
            'c2pa_check_store_privacy_row',
            null,
            'c2pa_check_store_links',
            $manifestLinks,
        );
    } catch (Throwable) {
        // Nothing to report to the uploader; the rows, if any, say what went wrong.
    } finally {
        if ($hadMode) {
            $GLOBALS['use_error_exception'] = $previousMode;
        } else {
            unset($GLOBALS['use_error_exception']);
        }
    }
}

/**
 * SPEC-011: read the file of a resource again after an ExifTool update,
 * keeping its stored manifest findings; the whole check, as on upload, when
 * the stored privacy row has nothing to take over. Never throws.
 *
 * @param callable(): array{operational: bool, ...} $environment
 */
function c2pa_check_rescan_resource(int $ref, callable $environment): void
{
    require_once __DIR__ . '/database.php';
    require_once __DIR__ . '/privacy.php';

    $hadMode = array_key_exists('use_error_exception', $GLOBALS);
    $previousMode = $GLOBALS['use_error_exception'] ?? null;
    $GLOBALS['use_error_exception'] = true;
    try {
        if (!c2pa_check_tables_ready()) {
            return; // SPEC-018 AC1
        }
        $command = get_utility_path('exiftool');
        $done = c2pa_check_rescan_file(
            $ref,
            $environment,
            'c2pa_check_original_path',
            static fn (string $path): array|string|null => is_string($command) && $command !== ''
                ? c2pa_check_run_exiftool($command, $path)
                : null,
            static function (int $ref): ?array {
                $rows = c2pa_check_query(
                    'SELECT status, findings, manifest_scanned, rules_version, link_key'
                        . ' FROM c2pa_check_privacy WHERE resource = ?',
                    ['i', $ref]
                );
                return is_array($rows[0] ?? null) ? $rows[0] : null;
            },
            'c2pa_check_store_privacy_row',
        );
    } catch (Throwable) {
        $done = true; // a failed read is retried after the next ExifTool update
    } finally {
        if ($hadMode) {
            $GLOBALS['use_error_exception'] = $previousMode;
        } else {
            unset($GLOBALS['use_error_exception']);
        }
    }
    if (!$done) {
        c2pa_check_upload_hook($ref, $environment);
    }
}

/**
 * Path of the stored original, or false. Read from the resource row, not the
 * get_resource_data() cache, which can be stale after a file replacement in
 * the same request. generate=false: create no folders.
 */
function c2pa_check_original_path(int $ref): string|false
{
    require_once __DIR__ . '/database.php';

    if ($ref <= 0) {
        return false;
    }
    $rows = c2pa_check_query('SELECT file_extension value FROM resource WHERE ref = ?', ['i', $ref]);
    $extension = is_array($rows[0] ?? null) ? ($rows[0]['value'] ?? null) : null;
    if (!is_string($extension) || $extension === '') {
        return false;
    }
    $path = get_resource_path($ref, true, '', false, $extension);
    return $path === '' ? false : $path;
}

/**
 * Replaces the resource's row in c2pa_check_verification (SPEC-002).
 * c2pa_check_tables_ready() creates the table from dbstruct/ (SPEC-018).
 *
 * SPEC-016 AC4: the signer's names come from the certificate, so from whoever
 * made the file, and must never cost the verdict. When the database refuses
 * the row (a connection that is not utf8mb4 refuses a four-byte character),
 * it is stored without the names.
 *
 * @param array<string, string|int|null> $row
 */
function c2pa_check_store_row(int $ref, array $row): void
{
    try {
        c2pa_check_replace_verification_row($ref, $row);
    } catch (Throwable $e) {
        if (($row['signer_organization'] ?? '') === '' && ($row['signer_name'] ?? '') === '') {
            throw $e;
        }
        $row = array_replace($row, ['signer_organization' => '', 'signer_name' => '']);
        c2pa_check_replace_verification_row($ref, $row);
    }
}

/** @param array<string, string|int|null> $row */
function c2pa_check_replace_verification_row(int $ref, array $row): void
{
    require_once __DIR__ . '/database.php';

    [$columns, $placeholders, $parameters] = c2pa_check_replace_parts($ref, $row);
    c2pa_check_query("REPLACE INTO c2pa_check_verification ($columns) VALUES ($placeholders)", $parameters);
}

/**
 * Replaces the resource's row in c2pa_check_privacy (SPEC-003). With
 * c2pa_check_store_row() the plugin's only database writes (AC10).
 *
 * @param array<string, string|int|null> $row
 */
function c2pa_check_store_privacy_row(int $ref, array $row): void
{
    require_once __DIR__ . '/database.php';

    [$columns, $placeholders, $parameters] = c2pa_check_replace_parts($ref, $row);
    c2pa_check_query("REPLACE INTO c2pa_check_privacy ($columns) VALUES ($placeholders)", $parameters);
}

/**
 * SPEC-031 AC1, AC7: replaces the resource's fingerprints in c2pa_check_link
 * with those of $values under the key derived from $scramble_key, and gives
 * the key's id; without a usable key it only deletes them and gives ''.
 * The values are not written anywhere.
 *
 * @param array<mixed> $values as c2pa_check_link_rows() takes them
 */
function c2pa_check_store_links(int $ref, array $values): string
{
    require_once __DIR__ . '/database.php';
    require_once __DIR__ . '/linkability.php';

    $key = c2pa_check_link_key($GLOBALS['scramble_key'] ?? null);
    $rows = $key === null ? [] : c2pa_check_link_rows($values, $key);
    c2pa_check_query('DELETE FROM c2pa_check_link WHERE resource = ?', ['i', $ref]);
    if ($rows !== []) {
        $parameters = [];
        foreach ($rows as $row) {
            array_push($parameters, 'i', $ref, 's', $row['kind'], 's', $row['hash'], 's', $row['key_id']);
        }
        c2pa_check_query(
            'INSERT INTO c2pa_check_link (resource, kind, hash, key_id) VALUES '
                . implode(', ', array_fill(0, count($rows), '(?, ?, ?, ?)')),
            $parameters
        );
    }
    return $key === null ? '' : $key['id'];
}

/**
 * Column list, placeholders and c2pa_check_query() parameters for one row. Column
 * names are the plugin's own row keys, never input.
 *
 * @param array<string, string|int|null> $row
 * @return array{string, string, list<int|string|null>}
 */
function c2pa_check_replace_parts(int $ref, array $row): array
{
    $columns = ['resource'];
    $parameters = ['i', $ref];
    foreach ($row as $column => $value) {
        $columns[] = $column;
        $parameters[] = is_int($value) ? 'i' : 's';
        $parameters[] = $value;
    }
    return [implode(', ', $columns), implode(', ', array_fill(0, count($columns), '?')), $parameters];
}
