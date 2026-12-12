<?php

declare(strict_types=1);

// SPEC-026: files with personal data of level High that nobody has reviewed,
// and what the resource page says about them.

/**
 * AC1: the setting, "off" for anything that is not "warn" or "block".
 *
 * @return 'off'|'warn'|'block'
 */
function c2pa_check_guard_mode(mixed $setting): string
{
    return $setting === 'warn' || $setting === 'block' ? $setting : 'off';
}

/**
 * Whether a resource is to review: its highest level in $profile is High
 * and no mark counts for it (SPEC-022 AC3). "not_checked" when its findings
 * are not known (AC7): no row, a check that failed, findings that cannot be
 * read. Pure.
 *
 * @param array<array-key, mixed>|null $privacy  status, findings
 * @param array<array-key, mixed>|null $row      status, file_sha256 of c2pa_check_verification
 * @param array<array-key, mixed>|null $resource geo_lat, geo_long
 * @param array<array-key, mixed>|null $mark     the row of c2pa_check_review
 * @return 'clear'|'to_review'|'not_checked'
 */
function c2pa_check_guard_state(?array $privacy, ?array $row, ?array $resource, ?array $mark, string $profile): string
{
    require_once __DIR__ . '/report.php';
    require_once __DIR__ . '/levels.php';
    require_once __DIR__ . '/review.php';

    if ($privacy === null || ($privacy['status'] ?? null) !== 'done') {
        return 'not_checked';
    }
    [$places, $broken] = c2pa_check_report_places($privacy['status'], $privacy['findings'] ?? null);
    if ($broken) {
        return 'not_checked';
    }
    if (c2pa_check_level($profile, array_keys($places)) !== 'high') {
        return 'clear';
    }
    $state = c2pa_check_review_state([
        'status' => $row['status'] ?? null,
        'file_sha256' => $row['file_sha256'] ?? null,
        'pstatus' => $privacy['status'],
        'findings' => $privacy['findings'] ?? null,
        'geo_lat' => $resource['geo_lat'] ?? null,
        'geo_long' => $resource['geo_long'] ?? null,
    ]);
    return $state !== null && $mark !== null && c2pa_check_review_counts($mark, $state) ? 'clear' : 'to_review';
}

/**
 * c2pa_check_guard_state() for a resource, read from the database. Any
 * failure to read is "not_checked" (AC7). While it runs, ResourceSpace's
 * errorhandler() throws instead of calling exit().
 *
 * @return 'clear'|'to_review'|'not_checked'
 */
function c2pa_check_guard_resource(int $ref, string $profile): string
{
    require_once __DIR__ . '/database.php';
    require_once __DIR__ . '/review_data.php';

    $first = static function (array $rows): ?array {
        $row = $rows[0] ?? null;
        return is_array($row) ? $row : null;
    };
    $hadMode = array_key_exists('use_error_exception', $GLOBALS);
    $previousMode = $GLOBALS['use_error_exception'] ?? null;
    $GLOBALS['use_error_exception'] = true;
    try {
        $privacy = $first(c2pa_check_query(
            'SELECT status, findings FROM c2pa_check_privacy WHERE resource = ?',
            ['i', $ref]
        ));
        $row = $first(c2pa_check_query(
            'SELECT status, file_sha256 FROM c2pa_check_verification WHERE resource = ?',
            ['i', $ref]
        ));
        $resource = $first(c2pa_check_query('SELECT geo_lat, geo_long FROM resource WHERE ref = ?', ['i', $ref]));
        $mark = c2pa_check_review_mark($ref);
        return c2pa_check_guard_state($privacy, $row, $resource, $mark, $profile);
    } catch (Throwable) {
        return 'not_checked';
    } finally {
        if ($hadMode) {
            $GLOBALS['use_error_exception'] = $previousMode;
        } else {
            unset($GLOBALS['use_error_exception']);
        }
    }
}

/**
 * AC3: the warning above the download options; empty when the file is
 * clear. Only an administrator reads that the file has not been reviewed.
 *
 * @param array<string, string> $lang
 */
function c2pa_check_render_guard_warning(string $state, bool $administrator, array $lang): string
{
    $key = match ($state) {
        'to_review' => $administrator ? 'c2pa_check_guard_admin' : 'c2pa_check_guard_user',
        'not_checked' => 'c2pa_check_guard_not_checked',
        default => null,
    };
    if ($key === null) {
        return '';
    }
    return '<div class="c2pa-check-download-warning" data-c2pa-download-warning="'
        . ($state === 'to_review' ? 'to-review' : 'not-checked') . '"><p><strong>'
        . htmlspecialchars($lang[$key] ?? $key, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8')
        . '</strong></p></div>';
}
