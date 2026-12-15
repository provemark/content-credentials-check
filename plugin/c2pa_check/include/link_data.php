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
