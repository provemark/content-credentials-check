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
