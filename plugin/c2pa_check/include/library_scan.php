<?php

declare(strict_types=1);

// SPEC-006: check the resources that were in the library before the plugin,
// from ResourceSpace's cron job (batch/cron.php, hook "cron"). Each resource
// is checked exactly as an upload is, by c2pa_check_upload_hook(), until none
// are left or the time budget is spent; the next cron run continues.
// SPEC-009: after those, resources whose verification row comes from another
// verifier version are checked again, in the same budget. SPEC-011: last,
// resources read with another ExifTool version have their file read again.

// Seconds per cron run (SPEC-006, decided 2026-12-08).
const C2PA_CHECK_SCAN_BUDGET = 300;

// Resources fetched per query.
const C2PA_CHECK_SCAN_PAGE = 100;

/**
 * The time budget: 300 seconds, unless the test-only constant
 * C2PA_CHECK_TEST_SCAN_BUDGET is defined (tests/integration/library-scan.sh).
 */
function c2pa_check_scan_budget(): int
{
    if (defined('C2PA_CHECK_TEST_SCAN_BUDGET')) {
        $budget = constant('C2PA_CHECK_TEST_SCAN_BUDGET');
        if (is_int($budget) && $budget >= 0) {
            return $budget;
        }
    }
    return C2PA_CHECK_SCAN_BUDGET;
}

/**
 * Checks candidates in ascending ref order until none are left or the budget
 * is spent; never starts a resource after that. A failing check does not stop
 * the run. Pure: every dependency is passed in.
 *
 * @param callable(int, int): (list<int>|null) $candidates refs above the first argument, at most the
 *                                                         second; null: the query failed
 * @param callable(int): void                  $checkOne
 * @param callable(): float                    $now        seconds
 * @return int resources started
 */
function c2pa_check_scan_library(
    callable $candidates,
    callable $checkOne,
    callable $now,
    int $budgetSeconds,
    int $pageSize = C2PA_CHECK_SCAN_PAGE,
): int {
    return c2pa_check_scan_in_order([$candidates], $checkOne, $now, $budgetSeconds, $pageSize);
}

/**
 * As c2pa_check_scan_library(), over several selections in turn (SPEC-009
 * AC4): each from the lowest ref until it is empty or fails, all within one
 * budget. SPEC-011: $checks may give a selection its own check; null or
 * absent means $checkOne.
 *
 * @param list<callable(int, int): (list<int>|null)> $selections
 * @param callable(int): void                        $checkOne
 * @param callable(): float                          $now        seconds
 * @param list<(callable(int): void)|null>           $checks     per selection
 * @return int resources started
 */
function c2pa_check_scan_in_order(
    array $selections,
    callable $checkOne,
    callable $now,
    int $budgetSeconds,
    int $pageSize = C2PA_CHECK_SCAN_PAGE,
    array $checks = [],
): int {
    $start = $now();
    $count = 0;
    foreach ($selections as $index => $candidates) {
        $check = $checks[$index] ?? $checkOne;
        $after = 0;
        while (true) {
            if ($now() - $start >= $budgetSeconds) {
                return $count;
            }
            $page = $candidates($after, $pageSize);
            if ($page === null || $page === []) {
                break;
            }
            foreach ($page as $ref) {
                if ($now() - $start >= $budgetSeconds) {
                    return $count;
                }
                try {
                    $check($ref);
                } catch (Throwable) {
                    // The upload hook catches everything; this is a second net.
                }
                $count++;
                $after = max($after, $ref);
            }
        }
    }
    return $count;
}

/**
 * Refs of resources that still need a check, above $afterRef, at most
 * $limit, ascending: ref > 0, not in $resource_deletion_state, with a file
 * extension, and without a row in one of the plugin's tables. Null when the
 * query fails; while it runs, errorhandler() throws instead of exit().
 *
 * @return list<int>|null
 */
function c2pa_check_scan_candidates(int $afterRef, int $limit): ?array
{
    return c2pa_check_scan_select(
        ' LEFT JOIN c2pa_check_verification v ON v.resource = r.ref'
        . ' LEFT JOIN c2pa_check_privacy p ON p.resource = r.ref',
        ' AND (v.resource IS NULL OR p.resource IS NULL)',
        [],
        $afterRef,
        $limit
    );
}

/**
 * Refs of resources whose verification row comes from another verifier
 * version than $version, or from none (SPEC-009 AC2), with the same paging
 * and the same conditions as c2pa_check_scan_candidates(). Null when the
 * query fails.
 *
 * @return list<int>|null
 */
function c2pa_check_scan_outdated(int $afterRef, int $limit, string $version): ?array
{
    return c2pa_check_scan_select(
        ' JOIN c2pa_check_verification v ON v.resource = r.ref',
        ' AND (v.verifier_version IS NULL OR v.verifier_version <> ?)',
        ['s', $version],
        $afterRef,
        $limit
    );
}

/**
 * The shared query of both selections: ref > $afterRef (at least 0), a
 * file extension, not in $resource_deletion_state, ascending, at most
 * $limit. While it runs, errorhandler() throws instead of exit(); null when
 * it fails.
 *
 * @param list<int|string> $joinParameters type and value pairs for $condition
 * @return list<int>|null
 */
function c2pa_check_scan_select(
    string $join,
    string $condition,
    array $joinParameters,
    int $afterRef,
    int $limit,
): ?array {
    $deletedState = $GLOBALS['resource_deletion_state'] ?? null;
    $sql = 'SELECT r.ref value FROM resource r' . $join
        . ' WHERE r.ref > ?'
        . " AND TRIM(IFNULL(r.file_extension, '')) <> ''"
        . $condition;
    $parameters = array_merge(['i', max($afterRef, 0)], $joinParameters);
    if (is_int($deletedState)) {
        $sql .= ' AND r.archive <> ?';
        array_push($parameters, 'i', $deletedState);
    }
    $sql .= ' ORDER BY r.ref LIMIT ?';
    array_push($parameters, 'i', $limit);

    $rows = c2pa_check_scan_query($sql, $parameters);
    if ($rows === null) {
        return null;
    }
    $refs = [];
    foreach ($rows as $row) {
        $value = is_array($row) ? ($row['value'] ?? null) : null;
        if (is_numeric($value) && (int) $value > 0) {
            $refs[] = (int) $value;
        }
    }
    return $refs;
}

/**
 * Refs of resources whose privacy row was read with another ExifTool
 * version than $version, or with none (SPEC-011 AC2), with the paging and
 * conditions of c2pa_check_scan_candidates(). Null when the query fails.
 *
 * @return list<int>|null
 */
function c2pa_check_scan_exiftool_outdated(int $afterRef, int $limit, string $version): ?array
{
    return c2pa_check_scan_select(
        ' JOIN c2pa_check_privacy p ON p.resource = r.ref',
        ' AND (p.exiftool_version IS NULL OR p.exiftool_version <> ?)',
        ['s', $version],
        $afterRef,
        $limit
    );
}

/**
 * SPEC-013 AC6: refs of resources whose row was stored before SPEC-013 with
 * the verdict invalid and signingCredential.expired among its codes (also
 * with other codes). A check stores timestamp_status (never NULL outside
 * error rows), so a row is selected once, also when it stays invalid.
 *
 * @return list<int>|null
 */
function c2pa_check_scan_expired_before(int $afterRef, int $limit): ?array
{
    return c2pa_check_scan_select(
        ' JOIN c2pa_check_verification v ON v.resource = r.ref',
        " AND v.status = 'invalid' AND v.timestamp_status IS NULL AND v.failure_codes LIKE ?",
        ['s', '%"signingCredential.expired"%'],
        $afterRef,
        $limit
    );
}

/**
 * SPEC-003 amendment 1, AC16: refs of resources whose privacy row was
 * scanned with older rules than $rules (NULL: before the amendment). Every
 * scan stores the current rules version, so a row is selected once.
 *
 * @return list<int>|null
 */
function c2pa_check_scan_rules_outdated(int $afterRef, int $limit, int $rules): ?array
{
    return c2pa_check_scan_select(
        ' JOIN c2pa_check_privacy p ON p.resource = r.ref',
        ' AND (p.rules_version IS NULL OR p.rules_version < ?)',
        ['i', $rules],
        $afterRef,
        $limit
    );
}

/**
 * SPEC-031 AC8: refs of resources whose privacy row was scanned under
 * another key than $keyId, or none (NULL: before SPEC-031, or the
 * fingerprints could not be stored). Every whole check stores the key's
 * id, '' without a key, so a row is selected once.
 *
 * @return list<int>|null
 */
function c2pa_check_scan_link_key_outdated(int $afterRef, int $limit, string $keyId): ?array
{
    return c2pa_check_scan_select(
        ' JOIN c2pa_check_privacy p ON p.resource = r.ref',
        ' AND (p.link_key IS NULL OR p.link_key <> ?)',
        ['s', $keyId],
        $afterRef,
        $limit
    );
}

/**
 * SPEC-016 AC5: refs of resources with Content Credentials whose row was
 * stored before SPEC-016, without the signer. A check stores an empty name
 * when there is none, so a row is selected once.
 *
 * @return list<int>|null
 */
function c2pa_check_scan_signer_missing(int $afterRef, int $limit): ?array
{
    return c2pa_check_scan_select(
        ' JOIN c2pa_check_verification v ON v.resource = r.ref',
        ' AND v.has_manifest = 1 AND v.signer_name IS NULL',
        [],
        $afterRef,
        $limit
    );
}

/** SPEC-035 AC7: Content Credentials checked with other trust lists than these; NULL: before SPEC-035, so without. */
const C2PA_CHECK_SCAN_TRUST = " AND v.has_manifest = 1 AND IFNULL(v.trust_lists, '') <> ?";

/**
 * SPEC-035 AC7: refs of resources with Content Credentials whose row was
 * stored with other trust lists than $trustLists, the identity of those
 * there are now ('' for none). A check stores that identity, so a row is
 * selected once.
 *
 * @return list<int>|null
 */
function c2pa_check_scan_trust_outdated(int $afterRef, int $limit, string $trustLists): ?array
{
    return c2pa_check_scan_select(
        ' JOIN c2pa_check_verification v ON v.resource = r.ref',
        C2PA_CHECK_SCAN_TRUST,
        ['s', $trustLists],
        $afterRef,
        $limit
    );
}

/**
 * The check per cron selection for c2pa_check_scan_in_order(): null is the
 * whole check. With an ExifTool version the third selection (SPEC-011) reads
 * the file again; the last three (SPEC-013, SPEC-003 amendment 1, SPEC-016)
 * are always a whole check, and with a key so is SPEC-031's after them.
 * SPEC-035's comes last and is not here: without an entry it is a whole check.
 *
 * @param callable(int): void $rescan
 * @return list<(callable(int): void)|null>
 */
function c2pa_check_cron_checks(bool $exiftool, callable $rescan, bool $key = false): array
{
    $checks = $exiftool ? [null, null, $rescan, null, null, null] : [null, null, null, null, null];
    if ($key) {
        $checks[] = null;
    }
    return $checks;
}

/**
 * How many resources c2pa_check_scan_outdated() would select in all, for the
 * setup page (SPEC-009 AC6). Null when the query fails or gives no number.
 */
function c2pa_check_scan_outdated_count(string $version): ?int
{
    return c2pa_check_scan_count(
        ' JOIN c2pa_check_verification v ON v.resource = r.ref',
        ' AND (v.verifier_version IS NULL OR v.verifier_version <> ?)',
        $version
    );
}

/**
 * How many resources c2pa_check_scan_exiftool_outdated() would select in
 * all, for the setup page (SPEC-011 AC6). Null when the query fails or gives
 * no number.
 */
function c2pa_check_scan_exiftool_outdated_count(string $version): ?int
{
    return c2pa_check_scan_count(
        ' JOIN c2pa_check_privacy p ON p.resource = r.ref',
        ' AND (p.exiftool_version IS NULL OR p.exiftool_version <> ?)',
        $version
    );
}

/**
 * How many resources c2pa_check_scan_trust_outdated() would select in all,
 * for the setup page (SPEC-035 AC7). Null when the query fails or gives no
 * number.
 */
function c2pa_check_scan_trust_outdated_count(string $trustLists): ?int
{
    return c2pa_check_scan_count(
        ' JOIN c2pa_check_verification v ON v.resource = r.ref',
        C2PA_CHECK_SCAN_TRUST,
        $trustLists
    );
}

/**
 * The count behind these setup page lines: the conditions of the selections,
 * without paging.
 */
function c2pa_check_scan_count(string $join, string $condition, string $version): ?int
{
    $deletedState = $GLOBALS['resource_deletion_state'] ?? null;
    $sql = 'SELECT COUNT(*) value FROM resource r' . $join
        . ' WHERE r.ref > ?'
        . " AND TRIM(IFNULL(r.file_extension, '')) <> ''"
        . $condition;
    $parameters = ['i', 0, 's', $version];
    if (is_int($deletedState)) {
        $sql .= ' AND r.archive <> ?';
        array_push($parameters, 'i', $deletedState);
    }

    $rows = c2pa_check_scan_query($sql, $parameters);
    $value = is_array($rows) && is_array($rows[0] ?? null) ? ($rows[0]['value'] ?? null) : null;
    return is_numeric($value) ? (int) $value : null;
}

/**
 * ps_query() with errorhandler() throwing instead of exit() while it runs;
 * null when it fails.
 *
 * @param list<int|string> $parameters
 * @return array<mixed>|null
 */
function c2pa_check_scan_query(string $sql, array $parameters): ?array
{
    require_once __DIR__ . '/database.php';

    $hadMode = array_key_exists('use_error_exception', $GLOBALS);
    $previousMode = $GLOBALS['use_error_exception'] ?? null;
    $GLOBALS['use_error_exception'] = true;
    try {
        return c2pa_check_query($sql, $parameters);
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

/**
 * One cron run: the environment check once, then the scan. Nothing when the
 * plugin is not operational.
 *
 * @param (callable(): array{operational: bool, ...})|null $environment default c2pa_check_environment()
 * @return int resources started
 */
function c2pa_check_cron_scan(?callable $environment = null): int
{
    require_once __DIR__ . '/database.php';
    require_once __DIR__ . '/environment.php';
    require_once __DIR__ . '/upload_hook.php';
    require_once __DIR__ . '/verification.php';
    require_once __DIR__ . '/privacy.php';

    $env = $environment !== null ? $environment() : c2pa_check_environment();
    $version = c2pa_check_installed_verifier_version($env);
    if ($env['operational'] !== true || $version === null) {
        return 0;
    }
    if (!c2pa_check_tables_ready()) {
        return 0; // SPEC-018 AC1
    }
    $once = static fn (): array => $env;

    $selections = [
        'c2pa_check_scan_candidates',
        static fn (int $after, int $limit): ?array => c2pa_check_scan_outdated($after, $limit, $version),
    ];
    $exiftool = c2pa_check_installed_exiftool_version($env);
    if ($exiftool !== null) {
        $selections[] = static fn (int $after, int $limit): ?array
            => c2pa_check_scan_exiftool_outdated($after, $limit, $exiftool);
    }
    $selections[] = 'c2pa_check_scan_expired_before'; // SPEC-013 AC6
    $selections[] = static fn (int $after, int $limit): ?array // SPEC-003 amendment 1, AC16
        => c2pa_check_scan_rules_outdated($after, $limit, C2PA_CHECK_PRIVACY_RULES);
    $selections[] = 'c2pa_check_scan_signer_missing'; // SPEC-016 AC5
    require_once __DIR__ . '/linkability.php';
    $key = c2pa_check_link_key($GLOBALS['scramble_key'] ?? null);
    if ($key !== null) { // SPEC-031 AC8; without a key there is nothing to make anew (AC7)
        $selections[] = static fn (int $after, int $limit): ?array
            => c2pa_check_scan_link_key_outdated($after, $limit, $key['id']);
    }
    require_once __DIR__ . '/trust_data.php';
    $trust = c2pa_check_trust_used(); // once per run: every check in it uses the same
    if ($trust['ok']) { // SPEC-035 AC7; AC11: lists that cannot be used change no verdict by themselves
        $selections[] = static fn (int $after, int $limit): ?array
            => c2pa_check_scan_trust_outdated($after, $limit, $trust['id']);
    }
    $checks = c2pa_check_cron_checks($exiftool !== null, static function (int $ref) use ($once): void {
        c2pa_check_rescan_resource($ref, $once);
    }, $key !== null);

    return c2pa_check_scan_in_order(
        $selections,
        static function (int $ref) use ($once, $trust): void {
            c2pa_check_upload_hook($ref, $once, $trust);
        },
        static fn (): float => microtime(true),
        c2pa_check_scan_budget(),
        C2PA_CHECK_SCAN_PAGE,
        $checks
    );
}
