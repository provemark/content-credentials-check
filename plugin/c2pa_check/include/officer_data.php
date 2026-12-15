<?php

declare(strict_types=1);

// SPEC-032: what the privacy officer's page reads that the report does not.

/**
 * AC3: the full names of the users $refs, as ResourceSpace shows them; an
 * empty string for a user without one. A user that is not there (a removed
 * account) is not in the result. Throws when the table cannot be read.
 *
 * @param list<int> $refs
 * @return array<int, string>
 */
function c2pa_check_officer_names(array $refs): array
{
    require_once __DIR__ . '/database.php';

    if ($refs === []) {
        return [];
    }
    $parameters = [];
    foreach ($refs as $ref) {
        array_push($parameters, 'i', $ref);
    }
    $names = [];
    $rows = c2pa_check_query(
        'SELECT ref, fullname FROM user WHERE ref IN (' . implode(', ', array_fill(0, count($refs), '?')) . ')',
        $parameters
    );
    foreach ($rows as $row) {
        if (is_array($row) && is_numeric($row['ref'] ?? null)) {
            $names[(int) $row['ref']] = is_string($row['fullname'] ?? null) ? $row['fullname'] : '';
        }
    }
    return $names;
}

/**
 * AC4: the resources in scope with a file that are not checked yet (no row
 * in c2pa_check_verification or in c2pa_check_privacy), as report rows with
 * their extension; SPEC-026 acts on them too. Null when they cannot be read.
 *
 * @return list<array<array-key, mixed>>|null
 */
function c2pa_check_officer_unchecked_rows(?int $collection): ?array
{
    require_once __DIR__ . '/report_data.php';

    [$where, $parameters] = c2pa_check_report_scope_where($collection);
    $sql = 'SELECT r.ref, v.status, p.status pstatus, p.findings, r.geo_lat, r.geo_long, v.file_sha256,'
        . ' r.file_extension FROM resource r'
        . ' LEFT JOIN c2pa_check_verification v ON v.resource = r.ref'
        . ' LEFT JOIN c2pa_check_privacy p ON p.resource = r.ref'
        . ' WHERE ' . $where . " AND TRIM(IFNULL(r.file_extension, '')) <> ''"
        . ' AND (v.resource IS NULL OR p.resource IS NULL)';
    $rows = c2pa_check_report_query(static fn (): mixed => c2pa_check_query($sql, $parameters));
    return is_array($rows) ? array_values(array_filter($rows, 'is_array')) : null;
}
