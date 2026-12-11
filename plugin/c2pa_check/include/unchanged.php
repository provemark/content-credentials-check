<?php

declare(strict_types=1);

// SPEC-025: which files are downloaded as they are, and how ResourceSpace is
// told so. Only ResourceSpace's settings in memory are changed, never a file.

/**
 * Whether the stored verdict says that the resource's original has intact
 * Content Credentials. False when that is not known. Never throws.
 */
function c2pa_check_credentials_intact(int $ref): bool
{
    require_once __DIR__ . '/database.php';

    try {
        $rows = c2pa_check_query('SELECT status FROM c2pa_check_verification WHERE resource = ?', ['i', $ref]);
    } catch (Throwable) {
        return false;
    }
    $status = is_array($rows[0] ?? null) ? ($rows[0]['status'] ?? null) : null;
    return in_array($status, ['trusted', 'valid', 'expired'], true);
}

/**
 * The resource of which pages/download.php is about to send the original as
 * a download; null for anything else. $page holds that page's variables.
 *
 * Its $nowmpath is the resource's own file. Another $path is a watermarked
 * file, or one that another plugin chose.
 *
 * @param array<mixed> $page
 */
function c2pa_check_download_original(array $page): ?int
{
    $number = static fn (string $name): int => is_numeric($page[$name] ?? null) ? (int) $page[$name] : 0;
    $resource = $page['resource_data'] ?? null;
    $extension = is_array($resource) ? ($resource['file_extension'] ?? null) : null;
    $asked = $page['ext'] ?? null;
    $path = $page['path'] ?? null;

    $original = $number('ref') > 0
        && ($page['size'] ?? null) === ''
        && $number('alternative') === -1
        && $number('page') === 1
        && ($page['noattach'] ?? null) === false
        && is_string($extension) && is_string($asked) && strtolower($asked) === strtolower($extension)
        && is_string($path) && $path === ($page['nowmpath'] ?? null);
    return $original ? $number('ref') : null;
}

/**
 * The resource and extension of a file of a collection of which
 * ResourceSpace may use the original; null for anything else. When the size
 * that was asked for is not there, ResourceSpace can use the original.
 *
 * @return array{int, string}|null
 */
function c2pa_check_collection_original(mixed $resource, mixed $size, mixed $extension, mixed $exists): ?array
{
    $ref = is_array($resource) ? ($resource['ref'] ?? null) : null;
    $own = is_array($resource) ? ($resource['file_extension'] ?? null) : null;
    if (!is_numeric($ref) || (int) $ref <= 0 || !is_string($own) || $own === '') {
        return null;
    }
    $original = $size === '' && is_string($extension) && strtolower($extension) === strtolower($own);
    return $original || $exists === false ? [(int) $ref, $own] : null;
}

/**
 * Lets ResourceSpace write no metadata into files with this extension, by
 * $exiftool_no_process, until the next call, which first takes that back;
 * null: only takes back. What ResourceSpace itself changed meanwhile stays.
 *
 * Not by $exiftool_write_option: what that was is not known any more in a
 * later collection, and without PHP's zip extension it decides between
 * copying and renaming a file (docs/measurements/2026-12-11-original-unchanged.md).
 */
function c2pa_check_leave_extension(?string $extension): void
{
    /** @var array{before: array<mixed>, set: array<mixed>}|null $changed */
    static $changed = null;

    if ($changed !== null && ($GLOBALS['exiftool_no_process'] ?? null) === $changed['set']) {
        $GLOBALS['exiftool_no_process'] = $changed['before'];
    }
    $changed = null;

    $before = $GLOBALS['exiftool_no_process'] ?? null;
    if ($extension !== null && is_array($before)) {
        $changed = ['before' => $before, 'set' => [...$before, $extension]];
        $GLOBALS['exiftool_no_process'] = $changed['set'];
    }
}
