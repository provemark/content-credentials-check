<?php

declare(strict_types=1);

// SPEC-006: check the resources that were in the library before the plugin,
// from ResourceSpace's cron job (batch/cron.php, hook "cron"). Each resource
// is checked exactly as an upload is, by c2pa_check_upload_hook(), until none
// are left or the time budget is spent; the next cron run continues.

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
    $start = $now();
    $after = 0;
    $count = 0;
    while (true) {
        if ($now() - $start >= $budgetSeconds) {
            return $count;
        }
        $page = $candidates($after, $pageSize);
        if ($page === null || $page === []) {
            return $count;
        }
        foreach ($page as $ref) {
            if ($now() - $start >= $budgetSeconds) {
                return $count;
            }
            try {
                $checkOne($ref);
            } catch (Throwable) {
                // The upload hook catches everything; this is a second net.
            }
            $count++;
            $after = max($after, $ref);
        }
    }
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
    $deletedState = $GLOBALS['resource_deletion_state'] ?? null;
    $sql = 'SELECT r.ref value FROM resource r'
        . ' LEFT JOIN c2pa_check_verification v ON v.resource = r.ref'
        . ' LEFT JOIN c2pa_check_privacy p ON p.resource = r.ref'
        . ' WHERE r.ref > ?'
        . " AND TRIM(IFNULL(r.file_extension, '')) <> ''"
        . ' AND (v.resource IS NULL OR p.resource IS NULL)';
    $parameters = ['i', max($afterRef, 0)];
    if (is_int($deletedState)) {
        $sql .= ' AND r.archive <> ?';
        array_push($parameters, 'i', $deletedState);
    }
    $sql .= ' ORDER BY r.ref LIMIT ?';
    array_push($parameters, 'i', $limit);

    $hadMode = array_key_exists('use_error_exception', $GLOBALS);
    $previousMode = $GLOBALS['use_error_exception'] ?? null;
    $GLOBALS['use_error_exception'] = true;
    try {
        $refs = [];
        foreach (ps_query($sql, $parameters) as $row) {
            $value = is_array($row) ? ($row['value'] ?? null) : null;
            if (is_numeric($value) && (int) $value > 0) {
                $refs[] = (int) $value;
            }
        }
        return $refs;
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
    require_once __DIR__ . '/environment.php';
    require_once __DIR__ . '/upload_hook.php';

    $env = $environment !== null ? $environment() : c2pa_check_environment();
    if ($env['operational'] !== true) {
        return 0;
    }
    $once = static fn (): array => $env;

    return c2pa_check_scan_library(
        'c2pa_check_scan_candidates',
        static function (int $ref) use ($once): void {
            c2pa_check_upload_hook($ref, $once);
        },
        static fn (): float => microtime(true),
        c2pa_check_scan_budget()
    );
}
