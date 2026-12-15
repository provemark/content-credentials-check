<?php

declare(strict_types=1);

// SPEC-031: what the plugin's fingerprints say about one resource, from the
// database. Read-only. The fingerprints themselves are never returned.

// The rows of c2pa_check_link (o) that have a fingerprint of resource "?"
// under key "?" (m). o includes m itself.
const C2PA_CHECK_LINK_SAME = 'FROM c2pa_check_link m'
    . ' JOIN c2pa_check_link o ON o.kind = m.kind AND o.hash = m.hash AND o.key_id = m.key_id'
    . ' WHERE m.resource = ? AND m.key_id = ?';

/**
 * AC4: how many other resources share a serial number (of body or lens) and
 * how many a signer certificate with $ref, under the key $keyId; with a
 * certificate, the organisations that SPEC-016 stored for the signers of the
 * resources that share it, this one included: at most three. Throws when the
 * tables cannot be read; the caller sets $use_error_exception.
 *
 * @return array{serial: int, certificate: int, organizations: list<string>}
 */
function c2pa_check_link_shared(int $ref, string $keyId): array
{
    require_once __DIR__ . '/database.php';

    $shared = ['serial' => 0, 'certificate' => 0, 'organizations' => []];
    $rows = c2pa_check_query(
        "SELECT IF(o.kind = 'signer_certificate', 'certificate', 'serial') what,"
            . ' COUNT(DISTINCT o.resource) shared ' . C2PA_CHECK_LINK_SAME
            . ' AND o.resource <> m.resource GROUP BY what',
        ['i', $ref, 's', $keyId]
    );
    foreach ($rows as $row) {
        $what = is_array($row) ? ($row['what'] ?? null) : null;
        if (($what === 'serial' || $what === 'certificate') && is_numeric($row['shared'] ?? null)) {
            $shared[$what] = (int) $row['shared'];
        }
    }
    if ($shared['certificate'] > 0) {
        $rows = c2pa_check_query(
            'SELECT DISTINCT v.signer_organization organization ' . str_replace(
                ' WHERE ',
                ' JOIN c2pa_check_verification v ON v.resource = o.resource WHERE ',
                C2PA_CHECK_LINK_SAME
            ) . " AND m.kind = 'signer_certificate' AND v.signer_organization <> '' ORDER BY organization LIMIT 3",
            ['i', $ref, 's', $keyId]
        );
        foreach ($rows as $row) {
            $organization = is_array($row) ? ($row['organization'] ?? null) : null;
            if (is_string($organization) && $organization !== '') {
                $shared['organizations'][] = $organization;
            }
        }
    }
    return $shared;
}

/**
 * AC6: the resources in scope (the library, or $collection) as rows of
 * c2pa_check_link under the key $keyId, and the groups among them: the
 * fingerprints that more than one resource in scope has.
 *
 * @return array{string, string, list<int|string>} in scope, groups, the parameters of either
 */
function c2pa_check_link_scope_sql(?int $collection, string $keyId): array
{
    require_once __DIR__ . '/report_data.php';

    [$where, $parameters] = c2pa_check_report_scope_where($collection);
    $inScope = 'SELECT l.resource, l.kind, l.hash FROM c2pa_check_link l JOIN resource r ON r.ref = l.resource'
        . ' WHERE ' . $where . ' AND l.key_id = ?';
    $groups = 'SELECT kind, hash, COUNT(DISTINCT resource) n FROM (' . $inScope . ') s'
        . ' GROUP BY kind, hash HAVING n > 1';
    return [$inScope, $groups, [...$parameters, 's', $keyId]];
}

/**
 * AC6: per resource in scope that shares a fingerprint with another
 * resource in scope, the kinds it shares, in alphabetical order. Throws when
 * the tables cannot be read; the caller sets $use_error_exception.
 *
 * @return array<int, list<string>>
 */
function c2pa_check_link_scope_shares(?int $collection, string $keyId): array
{
    require_once __DIR__ . '/database.php';
    require_once __DIR__ . '/linkability.php';

    [$inScope, $groups, $parameters] = c2pa_check_link_scope_sql($collection, $keyId);
    $rows = c2pa_check_query(
        "SELECT s.resource, GROUP_CONCAT(DISTINCT s.kind ORDER BY s.kind SEPARATOR ' ') kinds FROM ($inScope) s"
            . " JOIN ($groups) g ON g.kind = s.kind AND g.hash = s.hash GROUP BY s.resource",
        [...$parameters, ...$parameters]
    );
    $shares = [];
    foreach ($rows as $row) {
        if (!is_array($row) || !is_numeric($row['resource'] ?? null) || !is_string($row['kinds'] ?? null)) {
            continue;
        }
        $kinds = array_values(array_intersect(explode(' ', $row['kinds']), C2PA_CHECK_LINK_KINDS));
        if ($kinds !== []) {
            $shares[(int) $row['resource']] = $kinds;
        }
    }
    return $shares;
}

/**
 * AC6: the largest group in scope, per kind: serial numbers of body and
 * lens as one. Throws when the tables cannot be read.
 *
 * @return array{serial: int, certificate: int}
 */
function c2pa_check_link_scope_largest(?int $collection, string $keyId): array
{
    require_once __DIR__ . '/database.php';

    [, $groups, $parameters] = c2pa_check_link_scope_sql($collection, $keyId);
    $rows = c2pa_check_query(
        "SELECT IF(kind = 'signer_certificate', 'certificate', 'serial') what, MAX(n) largest"
            . " FROM ($groups) g GROUP BY what",
        $parameters
    );
    $largest = ['serial' => 0, 'certificate' => 0];
    foreach ($rows as $row) {
        $what = is_array($row) ? ($row['what'] ?? null) : null;
        if (($what === 'serial' || $what === 'certificate') && is_numeric($row['largest'] ?? null)) {
            $largest[$what] = (int) $row['largest'];
        }
    }
    return $largest;
}
