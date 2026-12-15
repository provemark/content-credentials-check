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
 * in $resource_deletion_state; SPEC-020: with $collection, only those in it.
 *
 * @return array{string, list<int|string>}
 */
function c2pa_check_report_scope_where(?int $collection = null): array
{
    $where = 'r.ref > 0';
    $parameters = [];
    $deletedState = $GLOBALS['resource_deletion_state'] ?? null;
    if (is_int($deletedState)) {
        $where .= ' AND r.archive <> ?';
        array_push($parameters, 'i', $deletedState);
    }
    if ($collection !== null) {
        // a resource can be in a collection more than once; IN counts it once
        $where .= ' AND r.ref IN (SELECT resource FROM collection_resource WHERE collection = ?)';
        array_push($parameters, 'i', $collection);
    }
    return [$where, $parameters];
}

/**
 * SPEC-020 AC4: the collection asked for; null when $value is not a positive
 * whole number, there is no such collection, this user may not open it in
 * ResourceSpace, or that cannot be read.
 *
 * @return array{ref: int, name: string}|null
 */
function c2pa_check_report_collection(mixed $value): ?array
{
    if (!is_string($value) || preg_match('/\A[1-9][0-9]{0,9}\z/', $value) !== 1) {
        return null;
    }
    $ref = (int) $value;
    return c2pa_check_report_query(static function () use ($ref): ?array {
        if (!collection_readable($ref)) {
            return null;
        }
        $collection = get_collection($ref, true);
        if (!is_array($collection)) {
            return null;
        }
        // as ResourceSpace shows it; it gives HTML, and the page escapes the name itself
        $name = i18n_get_collection_name($collection);
        return ['ref' => $ref, 'name' => htmlspecialchars_decode($name, ENT_QUOTES)];
    });
}

/**
 * Resources in scope, checked, not yet checked and without a file; with
 * $collection, of those in it (SPEC-020).
 *
 * @return array{in_scope: int, checked: int, not_checked: int, without_file: int}|null
 */
function c2pa_check_report_scope(?int $collection = null): ?array
{
    [$where, $parameters] = c2pa_check_report_scope_where($collection);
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
 * c2pa_check_report_rows_data(), and file_sha256 (SPEC-022). Null when the query fails. With
 * $collection, only the resources in it (SPEC-020). With $extension, also
 * file_extension (SPEC-032 AC4) and without_lists (SPEC-035 AC10).
 *
 * @return array<mixed>|null
 */
function c2pa_check_report_rows_page(
    int $afterRef,
    int $limit,
    ?int $collection = null,
    bool $extension = false,
): ?array {
    [$where, $parameters] = c2pa_check_report_scope_where($collection);
    $sql = 'SELECT r.ref, v.status, p.status pstatus, p.findings, r.geo_lat, r.geo_long, v.verified_at,'
        . ' v.file_sha256' . ($extension ? ', v.without_lists, r.file_extension' : '')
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

/**
 * SPEC-022 AC6: $rows, with 'reviewed_at' in those that have a mark that
 * counts. Reads the marks of the resources that the report lists. Null when
 * they cannot be read. With $who, also 'reviewed_by', the user who made the
 * mark (SPEC-032 AC3), and 'together', with how many (SPEC-033 AC8); the
 * report itself does not ask for them.
 *
 * @param array<mixed> $rows
 * @return array<mixed>|null
 */
function c2pa_check_report_rows_marked(array $rows, bool $who = false): ?array
{
    require_once __DIR__ . '/review.php';

    $listed = [];
    $parameters = [];
    foreach ($rows as $key => $row) {
        if (!is_array($row) || !is_numeric($row['ref'] ?? null)) {
            continue;
        }
        $ref = $row['ref'];
        $state = c2pa_check_review_state($row);
        if ($state !== null) {
            $listed[(int) $ref] = [$key, $row, $state];
            array_push($parameters, 'i', (int) $ref);
        }
    }
    if ($listed === []) {
        return $rows;
    }
    // *: the column "together" can be missing until c2pa_check_tables_ready() has run
    $sql = 'SELECT ' . ($who ? '*' : 'resource, file_sha256, places, map_copied, verdict, reviewed_at')
        . ' FROM c2pa_check_review'
        . ' WHERE resource IN (' . implode(', ', array_fill(0, count($listed), '?')) . ')';
    $marks = c2pa_check_report_query(static fn (): mixed => c2pa_check_query($sql, $parameters));
    if (!is_array($marks)) {
        return null;
    }
    foreach ($marks as $mark) {
        if (!is_array($mark) || !is_numeric($mark['resource'] ?? null)) {
            continue;
        }
        [$key, $row, $state] = $listed[(int) $mark['resource']] ?? [null, [], null];
        if ($state !== null && c2pa_check_review_counts($mark, $state)) {
            $rows[$key] = ['reviewed_at' => $mark['reviewed_at'] ?? null]
                + ($who ? ['reviewed_by' => $mark['reviewed_by'] ?? null, 'together' => $mark['together'] ?? null] : [])
                + $row;
        }
    }
    return $rows;
}
