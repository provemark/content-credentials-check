<?php

declare(strict_types=1);

/**
 * SPEC-005: whether downloads of originals can change files, and so break
 * their Content Credentials, with this installation's settings. Read from
 * release 11.0 r30336 and checked against real downloads
 * (docs/measurements/2026-12-08-four-consequences.md):
 *
 * - pages/download.php strips without writing when
 *   $exiftool_remove_existing && !$exiftool_write, for every extension;
 * - write_metadata() runs when $exiftool_write && $exiftool_write_option and
 *   the extension is not in $exiftool_no_process; it strips first when
 *   $exiftool_remove_existing, then writes every mapped field that is not
 *   read-only;
 * - users can switch $exiftool_write_option on themselves (preferences,
 *   collection download) unless $force_exiftool_write_metadata.
 *
 * Pure: settings are passed in. Null when a setting cannot be read, so a
 * caller never mistakes "unknown" for "unchanged".
 *
 * @param array<string, mixed> $settings       the five globals, by name
 * @param string|null          $extension      the file's extension; null: any (the setup page)
 * @param int|null             $writableFields mapped fields that are not read-only; null: unknown
 * @return list<'strip'|'write_forced'|'write_optional'>|null
 */
function c2pa_check_download_causes(array $settings, ?string $extension, ?int $writableFields): ?array
{
    $flags = [];
    $names = ['exiftool_write', 'exiftool_write_option', 'force_exiftool_write_metadata', 'exiftool_remove_existing'];
    foreach ($names as $name) {
        if (!is_bool($settings[$name] ?? null)) {
            return null;
        }
        $flags[$name] = $settings[$name];
    }
    $noProcess = $settings['exiftool_no_process'] ?? null;
    $extensions = [];
    foreach (is_array($noProcess) ? $noProcess : [null] as $entry) {
        if (!is_string($entry)) {
            return null;
        }
        $extensions[] = strtolower($entry);
    }
    if ($writableFields === null || $writableFields < 0) {
        return null;
    }

    $processed = $extension === null
        || !in_array(strtolower($extension), $extensions, true);
    $usersCanWrite = !$flags['force_exiftool_write_metadata'] || $flags['exiftool_write_option'];
    $writeRuns = $flags['exiftool_write'] && $usersCanWrite && $processed;

    $causes = [];
    if ($flags['exiftool_remove_existing'] && (!$flags['exiftool_write'] || $writeRuns)) {
        $causes[] = 'strip';
    }
    if ($writeRuns && $writableFields > 0) {
        $causes[] = $flags['force_exiftool_write_metadata'] ? 'write_forced' : 'write_optional';
    }
    return $causes;
}

/**
 * The five globals c2pa_check_download_causes() reads, as ResourceSpace set
 * them (include/config.default.php, overridden by include/config.php).
 *
 * @return array<string, mixed>
 */
function c2pa_check_download_settings(): array
{
    $settings = [];
    foreach (
        ['exiftool_write', 'exiftool_write_option', 'force_exiftool_write_metadata',
        'exiftool_remove_existing', 'exiftool_no_process'] as $name
    ) {
        $settings[$name] = $GLOBALS[$name] ?? null;
    }
    return $settings;
}

/**
 * Number of metadata fields with an ExifTool mapping that are not read-only
 * (table resource_type_field), or null when the query fails. While it runs,
 * ResourceSpace's errorhandler() throws instead of calling exit().
 */
function c2pa_check_writable_mapped_fields(): ?int
{
    require_once __DIR__ . '/database.php';

    $hadMode = array_key_exists('use_error_exception', $GLOBALS);
    $previousMode = $GLOBALS['use_error_exception'] ?? null;
    $GLOBALS['use_error_exception'] = true;
    try {
        $rows = c2pa_check_query(
            'SELECT COUNT(*) value FROM resource_type_field'
                . " WHERE TRIM(IFNULL(exiftool_field, '')) <> '' AND read_only = 0"
        );
        $count = is_array($rows[0] ?? null) ? ($rows[0]['value'] ?? null) : null;
        return is_numeric($count) ? (int) $count : null;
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
