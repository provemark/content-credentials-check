<?php

declare(strict_types=1);

// SPEC-006: the queries behind the report and the setup page line. Read-only.
// While a query runs, errorhandler() throws instead of exit(), so a failure
// gives null and the page still renders.

/**
 * Runs $query with the exception mode set; restores the mode afterwards.
 *
 * @template T
 * @param callable(): T $query
 * @return T|null
 */
function c2pa_check_report_query(callable $query): mixed
{
    require_once __DIR__ . '/database.php';

    $hadMode = array_key_exists('use_error_exception', $GLOBALS);
    $previousMode = $GLOBALS['use_error_exception'] ?? null;
    $GLOBALS['use_error_exception'] = true;
    try {
        return $query();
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
 * The WHERE clause and parameters for resources in scope: ref > 0 and not
 * in $resource_deletion_state.
 *
 * @return array{string, list<int|string>}
 */
function c2pa_check_report_scope_where(): array
{
    $deletedState = $GLOBALS['resource_deletion_state'] ?? null;
    if (is_int($deletedState)) {
        return ['r.ref > 0 AND r.archive <> ?', ['i', $deletedState]];
    }
    return ['r.ref > 0', []];
}

/**
 * Resources in scope, checked, not yet checked and without a file.
 *
 * @return array{in_scope: int, checked: int, not_checked: int, without_file: int}|null
 */
function c2pa_check_report_scope(): ?array
{
    [$where, $parameters] = c2pa_check_report_scope_where();
    $noFile = "TRIM(IFNULL(r.file_extension, '')) = ''";
    $sql = 'SELECT COUNT(*) in_scope,'
        . " IFNULL(SUM($noFile), 0) without_file,"
        . " IFNULL(SUM(NOT $noFile AND v.resource IS NOT NULL AND p.resource IS NOT NULL), 0) checked,"
        . " IFNULL(SUM(NOT $noFile AND (v.resource IS NULL OR p.resource IS NULL)), 0) not_checked"
        . ' FROM resource r'
        . ' LEFT JOIN c2pa_check_verification v ON v.resource = r.ref'
        . ' LEFT JOIN c2pa_check_privacy p ON p.resource = r.ref'
        . ' WHERE ' . $where;

    $rows = c2pa_check_report_query(static fn (): mixed => c2pa_check_query($sql, $parameters));
    $row = is_array($rows) ? ($rows[0] ?? null) : null;
    if (!is_array($row)) {
        return null;
    }
    $scope = [];
    foreach (['in_scope', 'checked', 'not_checked', 'without_file'] as $key) {
        $value = $row[$key] ?? null;
        if (!is_numeric($value)) {
            return null;
        }
        $scope[$key] = (int) $value;
    }
    return $scope;
}

/**
 * The rows of every checked resource in scope, ascending, for
 * c2pa_check_report_build(). Null when the query fails.
 *
 * @return list<mixed>|null
 */
function c2pa_check_report_rows_data(): ?array
{
    // Kept for the SPEC-006 measurement; the report page reads in pages
    // (SPEC-010, c2pa_check_report_rows_page()).
    [$where, $parameters] = c2pa_check_report_scope_where();
    $sql = 'SELECT r.ref, v.status, p.status pstatus, p.findings, r.geo_lat, r.geo_long, v.verified_at'
        . ' FROM resource r'
        . ' JOIN c2pa_check_verification v ON v.resource = r.ref'
        . ' JOIN c2pa_check_privacy p ON p.resource = r.ref'
        . ' WHERE ' . $where . " AND TRIM(IFNULL(r.file_extension, '')) <> ''"
        . ' ORDER BY r.ref';

    $rows = c2pa_check_report_query(static fn (): mixed => c2pa_check_query($sql, $parameters));
    return is_array($rows) ? array_values($rows) : null;
}

/**
 * SPEC-010: one page of the checked resources' rows, ref above $afterRef,
 * ascending, at most $limit: the columns and conditions of
 * c2pa_check_report_rows_data(). Null when the query fails.
 *
 * @return array<mixed>|null
 */
function c2pa_check_report_rows_page(int $afterRef, int $limit): ?array
{
    [$where, $parameters] = c2pa_check_report_scope_where();
    $sql = 'SELECT r.ref, v.status, p.status pstatus, p.findings, r.geo_lat, r.geo_long, v.verified_at'
        . ' FROM resource r'
        . ' JOIN c2pa_check_verification v ON v.resource = r.ref'
        . ' JOIN c2pa_check_privacy p ON p.resource = r.ref'
        . ' WHERE ' . $where . " AND TRIM(IFNULL(r.file_extension, '')) <> ''"
        . ' AND r.ref > ?'
        . ' ORDER BY r.ref LIMIT ?';
    array_push($parameters, 'i', max($afterRef, 0), 'i', max($limit, 1));

    $rows = c2pa_check_report_query(static fn (): mixed => c2pa_check_query($sql, $parameters));
    return is_array($rows) ? $rows : null;
}
