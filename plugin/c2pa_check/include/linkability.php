<?php

declare(strict_types=1);

// SPEC-031: keyed fingerprints of the values that can tie files to one
// camera or one signer, so that two files can be compared without keeping
// the values. Pure; the scan stores the rows (include/upload_hook.php).
//
// The key is derived from ResourceSpace's $scramble_key as ResourceSpace
// derives its own keys from it (include/encryption_functions.php,
// rsEncrypt()), so it is not in the database: a copy of the database alone
// cannot be tested against guessed serial numbers. A plain hash could.

// SPEC-031 AC7: the value include/config.default.php gives $scramble_key; no key.
const C2PA_CHECK_LINK_DEFAULT_SCRAMBLE_KEY = 'abcdef123';

/** SPEC-031: the kinds of value, as stored. Body and lens are one kind to an administrator. */
const C2PA_CHECK_LINK_KINDS = ['serial_body', 'serial_lens', 'signer_certificate'];

/**
 * SPEC-031 AC7: the key, and an id of it that tells keys apart without
 * revealing one; null without a usable $scramble_key (unset, blank, or
 * ResourceSpace's default).
 *
 * @return array{key: string, id: string}|null
 */
function c2pa_check_link_key(mixed $scrambleKey): ?array
{
    if (
        !is_string($scrambleKey) || trim($scrambleKey) === ''
        || $scrambleKey === C2PA_CHECK_LINK_DEFAULT_SCRAMBLE_KEY
    ) {
        return null;
    }
    $key = hash_hmac('sha256', 'c2pa_check linkability', $scrambleKey, true);
    return ['key' => $key, 'id' => substr(hash_hmac('sha256', 'c2pa_check key id', $key), 0, 8)];
}

/**
 * SPEC-031 AC2, AC3: a serial number written one way (upper case, without
 * white space), or null for what links nothing: not a string or a number,
 * not UTF-8, only zeros, or without a letter or a digit. A number that
 * starts with zeros is a number (measured: docs/measurements/2026-12-14-linkability.md).
 */
function c2pa_check_link_serial(mixed $value): ?string
{
    if (!is_string($value) && !is_int($value) && !is_float($value)) {
        return null;
    }
    $text = preg_replace('/\s+/u', '', (string) $value);
    if (!is_string($text) || !preg_match('/[\p{L}\p{N}]/u', $text) || preg_match('/^0+$/D', $text)) {
        return null;
    }
    return mb_strtoupper($text, 'UTF-8');
}

/**
 * SPEC-031 AC1: the serial numbers among the scan's findings with their
 * values (c2pa_check_file_found(), c2pa_check_manifest_found()), in the
 * file and in any manifest; a lens number when its item names a lens,
 * otherwise a body number.
 *
 * @param array<mixed> $found
 * @return list<array{kind: string, value: string}>
 */
function c2pa_check_link_values(array $found): array
{
    $values = [];
    foreach ($found as $finding) {
        if (
            !is_array($finding) || ($finding['category'] ?? null) !== 'device_serial'
            || !is_string($finding['item'] ?? null) || !is_array($finding['values'] ?? null)
        ) {
            continue;
        }
        $kind = stripos($finding['item'], 'lens') !== false ? 'serial_lens' : 'serial_body';
        foreach ($finding['values'] as $value) {
            $serial = c2pa_check_link_serial($value);
            if ($serial !== null) {
                $values[] = ['kind' => $kind, 'value' => $serial];
            }
        }
    }
    return $values;
}

/**
 * SPEC-031 AC1: the leaf certificate (DER) of every manifest the verifier
 * judged, from its evidence(), active and earlier.
 *
 * @param array<mixed> $evidence
 * @return list<array{kind: string, value: string}>
 */
function c2pa_check_link_certificates(array $evidence): array
{
    $values = [];
    foreach ($evidence as $entry) {
        if (!$entry instanceof Provemark\C2paVerifier\Verifier\ManifestEvidence) {
            continue;
        }
        $leaf = $entry->certificates[0] ?? null;
        if (is_string($leaf) && $leaf !== '') {
            $values[] = ['kind' => 'signer_certificate', 'value' => $leaf];
        }
    }
    return $values;
}

/**
 * SPEC-031 AC1, AC2: the rows to store: per kind and value an HMAC-SHA-256
 * of the kind and the value under the key, once, in a fixed order. The
 * values themselves are not in them.
 *
 * @param array<mixed>                   $values
 * @param array{key: string, id: string} $key
 * @return list<array{kind: string, hash: string, key_id: string}>
 */
function c2pa_check_link_rows(array $values, array $key): array
{
    $rows = [];
    foreach ($values as $value) {
        $kind = is_array($value) ? ($value['kind'] ?? null) : null;
        $text = is_array($value) ? ($value['value'] ?? null) : null;
        if (!in_array($kind, C2PA_CHECK_LINK_KINDS, true) || !is_string($text) || $text === '') {
            continue;
        }
        $hash = hash_hmac('sha256', $kind . "\n" . $text, $key['key']);
        $rows["$kind $hash"] = ['kind' => $kind, 'hash' => $hash, 'key_id' => $key['id']];
    }
    ksort($rows, SORT_STRING);
    return array_values($rows);
}

/**
 * AC4: the lines on the panel: per kind that $ref shares with other
 * resources, how many, with a link to the search of AC5; for a certificate
 * also the organisations of $shared (at most three). Empty when it shares
 * nothing. Pure.
 *
 * @param array{serial: int, certificate: int, organizations: list<string>} $shared
 * @param array<string, string> $lang
 * @param string $searchUrl ResourceSpace's pages/search.php
 */
function c2pa_check_render_link_shared(int $ref, array $shared, array $lang, string $searchUrl): string
{
    $e = static fn (string $value): string => htmlspecialchars($value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
    $t = static fn (string $key): string => $lang[$key] ?? $key;
    $link = ' <a href="' . $e($searchUrl . '?search=' . rawurlencode('!c2pasame:' . $ref))
        . '" onClick="return CentralSpaceLoad(this,true);">' . $e($t('c2pa_check_same_show')) . '</a>';
    $html = '';
    foreach (['serial', 'certificate'] as $what) {
        $count = $shared[$what];
        if ($count <= 0) {
            continue;
        }
        $text = $e(str_replace('%d', (string) $count, $t('c2pa_check_same_' . $what . ($count === 1 ? '_one' : ''))));
        $organizations = array_slice($shared['organizations'], 0, 3);
        if ($what === 'certificate' && $organizations !== []) {
            // bdi: a name written from right to left does not turn the text around it
            $names = implode(', ', array_map(
                static fn (string $name): string => '<bdi>' . $e($name) . '</bdi>',
                $organizations
            ));
            $text .= ' ' . str_replace(
                '%s',
                $names,
                $e($t(count($organizations) === 1 ? 'c2pa_check_same_organization' : 'c2pa_check_same_organizations'))
            );
        }
        $html .= '<p data-c2pa-same="' . $what . '">' . $text . $link . '</p>';
    }
    return $html;
}

/**
 * AC6: per kind (serial numbers of body and lens as one), how many
 * resources share one with another resource in scope, and the largest group.
 * Pure.
 *
 * @param array<int, list<string>> $shares from c2pa_check_link_scope_shares()
 * @param array{serial: int, certificate: int} $largest from c2pa_check_link_scope_largest()
 * @return array{serial: array{resources: int, largest: int}, certificate: array{resources: int, largest: int}}
 */
function c2pa_check_link_scope_summary(array $shares, array $largest): array
{
    $resources = ['serial' => 0, 'certificate' => 0];
    foreach ($shares as $kinds) {
        if (array_intersect($kinds, ['serial_body', 'serial_lens']) !== []) {
            $resources['serial']++;
        }
        if (in_array('signer_certificate', $kinds, true)) {
            $resources['certificate']++;
        }
    }
    return [
        'serial' => ['resources' => $resources['serial'], 'largest' => $largest['serial']],
        'certificate' => ['resources' => $resources['certificate'], 'largest' => $largest['certificate']],
    ];
}

/**
 * AC6: the report's section on shared serial numbers and certificates; null
 * $summary: it could not be read (AC8). Pure.
 *
 * @param array{serial: array{resources: int, largest: int},
 *     certificate: array{resources: int, largest: int}}|null $summary
 * @param array<array-key, mixed> $lang
 */
function c2pa_check_render_link_report(?array $summary, bool $collection, array $lang): string
{
    $t = static fn (string $key): string => htmlspecialchars(
        is_string($lang[$key] ?? null) ? $lang[$key] : $key,
        ENT_QUOTES | ENT_SUBSTITUTE,
        'UTF-8'
    );
    $html = '<div class="c2pa-check-report-same" data-c2pa-same-report="' . ($summary === null ? 'unreadable' : 'ok')
        . '"><h2>' . $t('c2pa_check_report_same') . '</h2>';
    if ($summary === null) {
        return $html . '<p>' . $t('c2pa_check_report_same_unreadable') . '</p></div>';
    }
    $html .= '<p>' . $t($collection ? 'c2pa_check_report_same_collection' : 'c2pa_check_report_same_library') . '</p>'
        . '<table class="InfoTable"><tr><th></th><th>' . $t('c2pa_check_report_same_resources') . '</th>'
        . '<th>' . $t('c2pa_check_report_same_largest') . '</th></tr>';
    foreach (['serial', 'certificate'] as $what) {
        $html .= '<tr><th>' . $t('c2pa_check_report_same_' . $what) . '</th>'
            . '<td data-count="same-' . $what . '">' . $summary[$what]['resources'] . '</td>'
            . '<td data-count="same-' . $what . '-largest">' . $summary[$what]['largest'] . '</td></tr>';
    }
    return $html . '</table></div>';
}

/**
 * AC7: the setup page's sentence that comparing is off, and why; nothing
 * while there is a usable key. Pure.
 *
 * @param array<array-key, mixed> $lang
 */
function c2pa_check_render_link_setup(bool $usable, array $lang): string
{
    if ($usable) {
        return '';
    }
    $text = $lang['c2pa_check_setup_same_off'] ?? 'c2pa_check_setup_same_off';
    return '<p data-c2pa-same-off>'
        . htmlspecialchars(is_string($text) ? $text : '', ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8') . '</p>';
}
