<?php

declare(strict_types=1);

/**
 * SPEC-002: verify the stored original of a resource and store the verdict.
 *
 * c2pa_check_verify_resource() is the decision logic; everything it touches
 * (environment check, file lookup, verifier, database) is passed in, so it
 * is tested without ResourceSpace. It stores a status, the format, failure
 * codes with their JUMBF URIs, a fixed error key, the file's hash and size,
 * the verifier version and a time, and one value from the file: the signer's
 * organisation and name (SPEC-016). Exception messages are never stored
 * (they can quote file content).
 *
 * SPEC-013: the verdict `expired` (the only failure is an expired signer
 * certificate) and, with every check, whether a time-stamp shows when the
 * file was signed (`timestamp_status`) and that time (`signed_at`).
 *
 * SPEC-016: the organisation and name in the signer's certificate, for
 * administrators. Nothing confirms them: the verifier has no trust settings.
 *
 * @phpstan-type Summary array{format: string, has_manifest: bool, state: string,
 *     failures: list<array{code: string, url: string}>, version: string,
 *     timestamp_status?: string, signed_at?: string|null,
 *     signer_organization?: string, signer_name?: string, parts_only?: bool}
 * @phpstan-type Row array{status: string, has_manifest: int, format: string|null,
 *     failure_codes: string|null, error: string|null, file_sha256: string|null,
 *     file_size: int|null, verifier_version: string|null, verified_at: string,
 *     timestamp_status: string|null, signed_at: string|null,
 *     signer_organization: string|null, signer_name: string|null, parts_only: int}
 */

/**
 * @param callable(): array{operational: bool, ...}         $environment  the SPEC-001 check
 * @param callable(int): (string|false)                     $originalPath path of the stored original
 * @param callable(resource): array{format: string, has_manifest: bool, state: string,
 *     failures: list<array{code: string, url: string}>, version: string,
 *     timestamp_status?: string, signed_at?: string|null,
 *     signer_organization?: mixed, signer_name?: mixed, without_lists?: string|null, parts_only?: bool,
 *     manifest_findings?: list<array{category: string, where: string, item: string}>,
 *     link_values?: list<array{kind: string, value: string}>} $verify
 * @param callable(int, array<string, string|int|null>): void $store      replace the row for this resource
 * @param callable(): string|null                           $now          'Y-m-d H:i:s'
 * @param string $trustLists SPEC-035: the identity of the trust lists that $verify uses; '' without
 * @return array{format: string, has_manifest: bool, state: string,
 *     failures: list<array{code: string, url: string}>, version: string,
 *     timestamp_status?: string, signed_at?: string|null,
 *     signer_organization?: mixed, signer_name?: mixed, without_lists?: string|null, parts_only?: bool,
 *     manifest_findings?: list<array{category: string, where: string, item: string}>,
 *     link_values?: list<array{kind: string, value: string}>}|null
 *     the summary when the file was verified (trusted, valid, expired, invalid, none), for
 *     the SPEC-003 privacy scan; otherwise null
 */
function c2pa_check_verify_resource(
    int $ref,
    callable $environment,
    callable $originalPath,
    callable $verify,
    callable $store,
    ?callable $now = null,
    string $trustLists = '',
): ?array {
    $now ??= static fn (): string => date('Y-m-d H:i:s');

    // AC9: fail closed, before any verifier file is loaded.
    $env = $environment();
    if ($env['operational'] !== true) {
        return null;
    }

    $row = [
        'status' => 'error',
        'has_manifest' => 0,
        'format' => null,
        'failure_codes' => null,
        'error' => null,
        'file_sha256' => null,
        'file_size' => null,
        // SPEC-009 AC3: error rows record the installed version too, so the
        // cron scan retries them once per verifier version, not every run.
        'verifier_version' => c2pa_check_installed_verifier_version($env),
        'verified_at' => $now(),
        // SPEC-013: not recorded on an error row
        'timestamp_status' => null,
        'signed_at' => null,
        // SPEC-016: null is not read yet; '' is read, and there is none
        'signer_organization' => null,
        'signer_name' => null,
        // SPEC-035: null is not checked; '' is checked without trust lists
        'trust_lists' => null,
        // SPEC-035 AC10: the verdict for who has no trust lists, where a time-stamp on one can matter
        'without_lists' => null,
        // SPEC-001 amendment 6: 1 when the file as a whole is not as signed and its parts are
        'parts_only' => 0,
    ];

    $path = $originalPath($ref);
    if (!is_string($path) || $path === '' || !is_file($path)) {
        $store($ref, array_replace($row, ['error' => 'file_missing']));
        return null;
    }

    $stream = @fopen($path, 'rb');
    if ($stream === false) {
        $store($ref, array_replace($row, ['error' => 'file_unreadable']));
        return null;
    }

    try {
        $hash = hash_init('sha256');
        $size = hash_update_stream($hash, $stream);
        $row['file_sha256'] = hash_final($hash);
        $row['file_size'] = $size;
        if (!rewind($stream)) {
            $store($ref, array_replace($row, ['error' => 'file_unreadable']));
            return null;
        }

        try {
            $summary = $verify($stream);
            $status = c2pa_check_status($summary);
        } catch (Throwable) {
            $store($ref, array_replace($row, ['error' => 'verifier_exception']));
            return null;
        }
    } finally {
        fclose($stream);
    }

    if ($status === null) {
        $store($ref, array_replace($row, ['error' => 'verifier_exception']));
        return null;
    }

    $failures = array_map(
        static fn (array $failure): array => ['code' => $failure['code'], 'url' => $failure['url']],
        $summary['failures']
    );
    $timestampStatus = in_array($summary['timestamp_status'] ?? null, ['trusted', 'untrusted'], true)
        ? (string) $summary['timestamp_status']
        : 'none';
    $store($ref, array_replace($row, [
        'status' => $status,
        'has_manifest' => $summary['has_manifest'] ? 1 : 0,
        'format' => $summary['format'],
        'failure_codes' => json_encode($failures, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES),
        'verifier_version' => $summary['version'],
        'timestamp_status' => $timestampStatus,
        'signed_at' => $timestampStatus === 'none' ? null : ($summary['signed_at'] ?? null),
        'signer_organization' => c2pa_check_clean_name($summary['signer_organization'] ?? null),
        'signer_name' => c2pa_check_clean_name($summary['signer_name'] ?? null),
        'trust_lists' => $trustLists,
        'without_lists' => $summary['without_lists'] ?? null,
        'parts_only' => ($summary['parts_only'] ?? false) ? 1 : 0,
    ]));

    return in_array($status, ['trusted', 'valid', 'expired', 'invalid', 'none'], true) ? $summary : null;
}

/**
 * SPEC-028: the organisation (O) and the name (CN) in a certificate given as
 * DER, each cleaned as c2pa_check_clean_name(); both empty when it does not
 * parse. Read only to be judged, never stored.
 *
 * @return array{organization: string, name: string}
 */
function c2pa_check_signer_of(string $der): array
{
    $pem = "-----BEGIN CERTIFICATE-----\n" . chunk_split(base64_encode($der), 64, "\n") . "-----END CERTIFICATE-----\n";
    // gives false for what does not parse, and warns about a date it cannot read; ResourceSpace would make that
    // warning an exception, also with @, and the whole file "could not be checked"
    set_error_handler(static fn (): bool => true);
    try {
        $parsed = $der === '' ? false : openssl_x509_parse($pem);
    } finally {
        restore_error_handler();
    }
    $subject = is_array($parsed) && is_array($parsed['subject'] ?? null) ? $parsed['subject'] : [];
    return [
        'organization' => c2pa_check_clean_name($subject['O'] ?? null),
        'name' => c2pa_check_clean_name($subject['CN'] ?? null),
    ];
}

/**
 * SPEC-028: the signer of every manifest the verifier judged, by label, from
 * its evidence() (the leaf certificate first). An entry that is not evidence
 * or has no certificate gives none.
 *
 * @param array<mixed> $evidence
 * @return array<string, array{organization: string, name: string}>
 */
function c2pa_check_signers(array $evidence): array
{
    $signers = [];
    foreach ($evidence as $label => $entry) {
        if (!$entry instanceof Provemark\C2paVerifier\Verifier\ManifestEvidence) {
            continue;
        }
        $leaf = $entry->certificates[0] ?? null;
        if (is_string($leaf) && $leaf !== '') {
            $signers[(string) $label] = c2pa_check_signer_of($leaf);
        }
    }
    return $signers;
}

/**
 * SPEC-028: the URIs of the redacted assertions, from every claim of a
 * verifier report's crJSON (`toCrJson()`). What cannot be read gives
 * nothing, so its thumbnails are reported as before.
 *
 * @return list<string>
 */
function c2pa_check_redacted(string $crJson): array
{
    $document = json_decode($crJson, true);
    $manifests = is_array($document) ? ($document['manifests'] ?? null) : null;
    $redacted = [];
    foreach (is_array($manifests) ? $manifests : [] as $manifest) {
        foreach (['claim.v2', 'claim'] as $key) {
            $claim = is_array($manifest) ? ($manifest[$key] ?? null) : null;
            $list = is_array($claim) ? ($claim['redacted_assertions'] ?? null) : null;
            foreach (is_array($list) && array_is_list($list) ? $list : [] as $uri) {
                if (is_string($uri)) {
                    $redacted[] = $uri;
                }
            }
        }
    }
    return array_values(array_unique($redacted));
}

/**
 * SPEC-028: c2pa_check_redacted() of the crJSON that $crJson gives; nothing
 * when the verifier cannot write it (`toCrJson()` throws a JsonException),
 * so that the verdict still stands and thumbnails are reported as before.
 *
 * @param Closure(): string $crJson
 * @return list<string>
 */
function c2pa_check_redacted_of(Closure $crJson): array
{
    try {
        return c2pa_check_redacted($crJson());
    } catch (JsonException) {
        return [];
    }
}

/** SPEC-016: the most characters of a signer's name that are stored (the columns' length). */
const C2PA_CHECK_NAME_LENGTH = 200;

/**
 * SPEC-016: a name from a certificate, safe to store: without control and
 * invisible formatting characters (Unicode category C) and without white
 * space around it, at most C2PA_CHECK_NAME_LENGTH characters. Empty when
 * there is none: not a string, not UTF-8, or the verifier's text for a
 * missing common name. The database is in strict mode, so a longer value
 * would fail the write and lose the verdict.
 */
function c2pa_check_clean_name(mixed $value): string
{
    if (!is_string($value) || $value === '(no CN)') {
        return '';
    }
    // preg_replace() gives null for invalid UTF-8
    $trim = static fn (string $name): string => (string) preg_replace('/^[\s\p{Z}]+|[\s\p{Z}]+$/Du', '', $name);
    $name = $trim((string) preg_replace('/\p{C}+/u', '', $value));
    return $trim((string) preg_replace('/^(.{' . C2PA_CHECK_NAME_LENGTH . '}).*$/Dsu', '$1', $name));
}

/**
 * The installed verifier version as the environment check found it
 * (SPEC-001 AC6), or null when that check did not pass or has no version
 * (SPEC-009).
 *
 * @param array<mixed> $environment the result of c2pa_check_environment()
 */
function c2pa_check_installed_verifier_version(array $environment): ?string
{
    $checks = is_array($environment['checks'] ?? null) ? $environment['checks'] : [];
    foreach ($checks as $check) {
        if (!is_array($check) || ($check['id'] ?? null) !== 'verifier') {
            continue;
        }
        $value = $check['value'] ?? null;
        return ($check['ok'] ?? null) === true && is_string($value) && $value !== '' ? $value : null;
    }
    return null;
}

/**
 * The plugin's status for a verifier summary (SPEC-002 Scope, "Mapping");
 * null for a verifier state this plugin does not know. SPEC-013: `Invalid`
 * whose only failure is an expired signer certificate (optionally with an
 * untrusted one) is `expired`.
 *
 * @param array{format: string, has_manifest: bool, state: string,
 *     failures?: list<array{code: string, url: string}>} $summary
 */
function c2pa_check_status(array $summary): ?string
{
    if (!$summary['has_manifest']) {
        return $summary['format'] === 'unknown' ? 'unsupported' : 'none';
    }
    return match ($summary['state']) {
        'Trusted' => 'trusted',
        'Valid' => 'valid',
        'Invalid' => c2pa_check_only_expired($summary['failures'] ?? []) ? 'expired' : 'invalid',
        default => null,
    };
}

/**
 * SPEC-013: true when the failure codes are signingCredential.expired,
 * optionally with signingCredential.untrusted, and nothing else.
 *
 * @param list<array{code: string, url: string}> $failures
 */
function c2pa_check_only_expired(array $failures): bool
{
    $codes = array_unique(array_column($failures, 'code'));
    return in_array('signingCredential.expired', $codes, true)
        && array_diff($codes, ['signingCredential.expired', 'signingCredential.untrusted']) === [];
}

/**
 * SPEC-013: whether the active manifest's time-stamp shows when the file was
 * signed. `trusted` with timeStamp.trusted; `untrusted` with
 * timeStamp.validated and timeStamp.untrusted; `none` otherwise, also when
 * any timeStamp.* code is a failure. Codes are compared exactly.
 *
 * @param array<mixed> $success
 * @param array<mixed> $informational
 * @param array<mixed> $failure
 */
function c2pa_check_timestamp_status(array $success, array $informational, array $failure): string
{
    $strings = static fn (array $codes): array => array_values(array_filter($codes, 'is_string'));
    $failing = array_filter($strings($failure), static fn (string $code): bool => str_starts_with($code, 'timeStamp.'));
    if ($failing !== []) {
        return 'none';
    }
    $codes = [...$strings($success), ...$strings($informational)];
    if (in_array('timeStamp.trusted', $codes, true)) {
        return 'trusted';
    }
    return in_array('timeStamp.validated', $codes, true) && in_array('timeStamp.untrusted', $codes, true)
        ? 'untrusted'
        : 'none';
}

/**
 * SPEC-013: the signing time as 'Y-m-d H:i:s' in UTC, from the verifier's
 * signature time, only for a time-stamp that is trusted or untrusted; null
 * when there is none or the time is not a valid ISO 8601 date and time.
 */
function c2pa_check_signed_at(string $timestampStatus, mixed $time): ?string
{
    if (!in_array($timestampStatus, ['trusted', 'untrusted'], true) || !is_string($time)) {
        return null;
    }
    $parsed = DateTimeImmutable::createFromFormat('Y-m-d\TH:i:sP', $time);
    $errors = DateTimeImmutable::getLastErrors();
    if ($parsed === false || ($errors !== false && ($errors['warning_count'] > 0 || $errors['error_count'] > 0))) {
        return null;
    }
    return $parsed->setTimezone(new DateTimeZone('UTC'))->format('Y-m-d H:i:s');
}

/**
 * Verifies a stream with the installed verifier, with $settings (SPEC-035;
 * null: without trust settings), and
 * keeps only what SPEC-002 stores: format, manifest presence, state, and the
 * active manifest's failure codes with their URIs (no explanations); and
 * the signer's organisation and name (SPEC-016).
 * The verifier must be loadable: call only when the environment check passed.
 *
 * @param resource $stream
 * @return array{format: string, has_manifest: bool, state: string,
 *     failures: list<array{code: string, url: string}>, version: string,
 *     timestamp_status: string, signed_at: string|null,
 *     signer_organization: string, signer_name: string, parts_only: bool,
 *     manifest_findings: list<array{category: string, where: string, item: string}>,
 *     link_values: list<array{kind: string, value: string}>,
 *     without_lists: string|null}
 */
function c2pa_check_verify_stream($stream, ?Provemark\C2paVerifier\Trust\TrustSettings $settings = null): array
{
    $verifier = new Provemark\C2paVerifier\Verifier\Verifier();
    $summary = c2pa_check_verification_summary($verifier->verify($stream, $settings));
    return $summary + ['without_lists' => c2pa_check_without_lists($stream, $summary, $settings)];
}

/**
 * SPEC-035 AC10: the verdict on $stream for who has no trust lists, when it
 * can be another than valid: with $settings it is valid or trusted, and has
 * a time-stamp that is trusted. An expired certificate is then no fault
 * here, and is one for everyone else. Null: not determined, because without
 * the lists a valid or trusted file is valid.
 *
 * @param resource $stream
 * @param array{format: string, has_manifest: bool, state: string, timestamp_status: string,
 *     failures: list<array{code: string, url: string}>, ...} $summary of $stream with $settings
 */
function c2pa_check_without_lists(
    $stream,
    array $summary,
    ?Provemark\C2paVerifier\Trust\TrustSettings $settings,
): ?string {
    if (
        $settings === null || $summary['timestamp_status'] !== 'trusted'
        || !in_array(c2pa_check_status($summary), ['valid', 'trusted'], true) || !rewind($stream)
    ) {
        return null;
    }
    $verifier = new Provemark\C2paVerifier\Verifier\Verifier();
    return c2pa_check_status(c2pa_check_verification_summary($verifier->verify($stream)));
}

/**
 * SPEC-030 AC2, SPEC-035 AC10: whether a file with this verdict, and this
 * one without trust lists (null: the same or valid), can be the original of
 * a linked copy. c2patool writes its own verdict on the original in the
 * copy, and has none of the lists; nor has who receives it.
 */
function c2pa_check_linkable_status(mixed $status, mixed $withoutLists): bool
{
    return in_array($status, ['valid', 'trusted'], true) && in_array($withoutLists, [null, 'valid'], true);
}

/**
 * The summary of c2pa_check_verify_stream() of a report the verifier gave.
 *
 * @return array{format: string, has_manifest: bool, state: string,
 *     failures: list<array{code: string, url: string}>, version: string,
 *     timestamp_status: string, signed_at: string|null,
 *     signer_organization: string, signer_name: string, parts_only: bool,
 *     manifest_findings: list<array{category: string, where: string, item: string}>,
 *     link_values: list<array{kind: string, value: string}>}
 */
function c2pa_check_verification_summary(Provemark\C2paVerifier\Verifier\VerificationReport $report): array
{
    $results = $report->result->toArray()['validation_results'] ?? null;
    $active = is_array($results) ? ($results['activeManifest'] ?? null) : null;
    $codesOf = static function (mixed $active, string $kind): array {
        $list = is_array($active) && is_array($active[$kind] ?? null) ? $active[$kind] : [];
        return array_map(
            static fn (mixed $status): mixed => is_array($status) ? ($status['code'] ?? null) : null,
            $list
        );
    };
    $timestampStatus = c2pa_check_timestamp_status(
        $codesOf($active, 'success'),
        $codesOf($active, 'informational'),
        $codesOf($active, 'failure'),
    );
    $failures = [];
    foreach (is_array($active) && is_array($active['failure'] ?? null) ? $active['failure'] : [] as $failure) {
        if (is_array($failure) && is_string($failure['code'] ?? null)) {
            $failures[] = [
                'code' => $failure['code'],
                'url' => is_string($failure['url'] ?? null) ? $failure['url'] : '',
            ];
        }
    }

    require_once __DIR__ . '/privacy.php';
    require_once __DIR__ . '/linkability.php';

    $evidence = $report->evidence();
    $found = c2pa_check_manifest_found(
        $report->toArray(),
        c2pa_check_signers($evidence),
        c2pa_check_redacted_of($report->toCrJson(...))
    );

    return [
        'format' => $report->format,
        'has_manifest' => $report->hasManifest,
        'state' => $report->result->state->value,
        'failures' => $failures,
        'version' => Provemark\C2paVerifier\Verifier\Verifier::VERSION,
        // SPEC-013: whether a time-stamp shows when the file was signed
        'timestamp_status' => $timestampStatus,
        'signed_at' => c2pa_check_signed_at($timestampStatus, $report->signatureInfo['time'] ?? null),
        // SPEC-016: what the verifier calls "issuer" is the organisation in the signer's certificate
        'signer_organization' => c2pa_check_clean_name($report->signatureInfo['issuer'] ?? null),
        'signer_name' => c2pa_check_clean_name($report->signatureInfo['common_name'] ?? null),
        // SPEC-001 amendment 6: the verifier reads the signer's list of parts only after the hash of the whole
        // file failed (C2PA 2.4 §15.12.4), so this success says that the file is not as it was signed
        'parts_only' => in_array('assertion.multiAssetHash.match', $codesOf($active, 'success'), true),
        // SPEC-003: from the same report, so the file is verified once
        // SPEC-028: with the signers of the earlier versions, without redacted thumbnails
        'manifest_findings' => c2pa_check_without_values($found),
        // SPEC-031: the values to compare, in memory only; the scan stores their fingerprints
        'link_values' => [...c2pa_check_link_values($found), ...c2pa_check_link_certificates($evidence)],
    ];
}
