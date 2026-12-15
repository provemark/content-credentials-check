<?php

declare(strict_types=1);

// SPEC-029: signing a cleaned copy with the organisation's certificate.
// The paths of c2patool, the certificate chain and the key are set by the
// server administrator in include/config.php, never on a web page. The
// plugin passes the key's path to c2patool and never reads its content.
// Measured: docs/measurements/2026-12-14-signing-a-copy.md.

// The claim generator of every manifest the plugin signs; the version is the plugin's (c2pa_check.yaml).
const C2PA_CHECK_GENERATOR = ['name' => 'c2pa_check', 'version' => '0.1'];

// The oldest c2patool the plugin works with: the only version measured.
const C2PA_CHECK_C2PATOOL_MINIMUM = '0.29.0';

// Extended key usages, as openssl_x509_parse() names them (OpenSSL 3.0 and
// 4.x, measured) or by number. A signer needs one of the first list
// (C2PA 2.2 §14.4.1); one of the second makes it a certificate for another
// purpose (§14.5.1.1: anyExtendedKeyUsage shall not be present; a
// certificate for timeStamping or OCSPSigning is valid for that purpose
// only).
const C2PA_CHECK_EKU_SIGNING = ['1.3.6.1.4.1.62558.2.1', 'E-mail Protection', '1.3.6.1.5.5.7.3.4',
    'Document Signing', '1.3.6.1.5.5.7.3.36'];
const C2PA_CHECK_EKU_OTHER = ['Any Extended Key Usage', '2.5.29.37.0', 'Time Stamping', '1.3.6.1.5.5.7.3.8',
    'OCSP Signing', '1.3.6.1.5.5.7.3.9'];

// A grey JPEG of 16×16 pixels without metadata: what the test signature signs.
const C2PA_CHECK_TEST_JPEG = '/9j/4AAQSkZJRgABAQAAAQABAAD/2wBDABALDA4MChAODQ4SERATGCgaGBYWGDEjJR0oOjM9PDkzODdASFxO'
    . 'QERXRTc4UG1RV19iZ2hnPk1xeXBkeFxlZ2P/wAALCAAQABABAREA/8QAFAABAAAAAAAAAAAAAAAAAAAAAP/EABQQAQAAAAAAAAAAAAAAAAAA'
    . 'AAD/2gAIAQEAAD8AAP/Z';

/**
 * AC2: the three paths from ResourceSpace's globals; null for one that is
 * not a non-empty string.
 *
 * @param array<array-key, mixed> $globals
 * @return array{tool: ?string, chain: ?string, key: ?string}
 */
function c2pa_check_signing_config(array $globals): array
{
    $path = static fn (mixed $value): ?string => is_string($value) && $value !== '' ? $value : null;
    return [
        'tool' => $path($globals['c2pa_check_c2patool'] ?? null),
        'chain' => $path($globals['c2pa_check_sign_chain'] ?? null),
        'key' => $path($globals['c2pa_check_sign_key'] ?? null),
    ];
}

/** Seconds c2patool may take to sign: 30, unless the test-only constant C2PA_CHECK_TEST_SIGN_TIMEOUT is defined. */
function c2pa_check_sign_timeout(): int
{
    require_once __DIR__ . '/process.php';
    return c2pa_check_timeout_constant('C2PA_CHECK_TEST_SIGN_TIMEOUT', 30);
}

/**
 * Runs c2patool with $args (the program first), each escaped: never a
 * shell line put together from a path. Its error output is not kept.
 *
 * @param list<string> $args
 * @return array{status: 'ok'|'failed'|'timeout', exit: int|null, output: string}
 */
function c2pa_check_run_tool(array $args, int $seconds): array
{
    require_once __DIR__ . '/process.php';
    return c2pa_check_run_limited(implode(' ', array_map('escapeshellarg', $args)), $seconds);
}

/**
 * AC2: whether signing works, checked in order; the first check that fails
 * is the reason. What is known by then (the version, the certificate's
 * organisation, name and end date) is kept, for the setup page. Holds no
 * path and nothing of the key.
 *
 * @param array{tool: ?string, chain: ?string, key: ?string} $config
 * @param string $webFolder ResourceSpace's folder; the key may not be in it
 * @param string $tempDir   where the test signature is made and removed
 * @param (Closure(list<string>, int): array{status: string, exit: int|null, output: string})|null $run
 * @param bool $testSignature false for a download, where signing the copy is the test
 * @return array{ok: bool, reason: string, version: ?string, organization: ?string, name: ?string,
 *     until: ?string, alg: ?string}
 */
function c2pa_check_signing_state(
    array $config,
    string $webFolder,
    string $tempDir,
    ?Closure $run = null,
    bool $testSignature = true,
): array {
    require_once __DIR__ . '/process.php';
    $run ??= c2pa_check_run_tool(...);
    $state = ['ok' => false, 'reason' => '', 'version' => null, 'organization' => null, 'name' => null,
        'until' => null, 'alg' => null];
    $fail = static function (string $reason) use (&$state): array {
        $state['reason'] = $reason;
        return $state;
    };
    ['tool' => $tool, 'chain' => $chain, 'key' => $key] = $config;
    if ($tool === null && $chain === null && $key === null) {
        return $fail('not_configured');
    }
    if ($tool === null || $chain === null || $key === null) {
        return $fail('incomplete');
    }

    // 1. c2patool runs and gives its version
    $answer = $run([$tool, '--version'], c2pa_check_version_timeout());
    if ($answer['status'] === 'timeout') {
        return $fail('tool_timed_out');
    }
    $first = trim(explode("\n", $answer['output'])[0]);
    if ($answer['status'] !== 'ok' || preg_match('/^c2patool (\d+\.\d+\.\d+)$/D', $first, $m) !== 1) {
        return $fail('tool_not_working');
    }
    if (version_compare($m[1], C2PA_CHECK_C2PATOOL_MINIMUM, '<')) {
        return $fail('tool_too_old');
    }
    $state['version'] = $m[1];

    // 2. the chain can be read; its first certificate is valid today
    $pem = c2pa_check_first_certificate($chain);
    $parsed = $pem === null ? false : openssl_x509_parse($pem);
    if ($pem === null || !is_array($parsed)) {
        return $fail('chain_unreadable');
    }
    require_once __DIR__ . '/verification.php';
    $subject = is_array($parsed['subject'] ?? null) ? $parsed['subject'] : [];
    $state['organization'] = c2pa_check_clean_name($subject['O'] ?? null);
    $state['name'] = c2pa_check_clean_name($subject['CN'] ?? null);
    $from = $parsed['validFrom_time_t'] ?? null;
    $to = $parsed['validTo_time_t'] ?? null;
    if (!is_int($from) || !is_int($to)) {
        return $fail('chain_unreadable');
    }
    $state['until'] = gmdate('Y-m-d', $to);
    if (time() < $from) {
        return $fail('certificate_not_yet_valid');
    }
    if (time() > $to) {
        return $fail('certificate_expired');
    }

    // 3. a certificate for signing
    if (!c2pa_check_signing_purpose($parsed)) {
        return $fail('certificate_purpose');
    }

    // 4. the key: outside the web folder, readable by ResourceSpace, not by everyone
    $real = realpath($key);
    $web = realpath($webFolder);
    if ($real !== false && $web !== false && str_starts_with($real, rtrim($web, '/') . '/')) {
        return $fail('key_in_web_folder');
    }
    if ($real === false || !is_file($real) || !is_readable($real)) {
        return $fail('key_unreadable');
    }
    $mode = fileperms($real);
    if ($mode === false || ($mode & 0o004) !== 0) {
        return $fail('key_readable_by_all');
    }

    // 5. an algorithm for the key type, and a test signature
    $alg = c2pa_check_signing_alg($pem);
    if ($alg === null) {
        return $fail('key_type');
    }
    $state['alg'] = $alg;
    if ($testSignature && !c2pa_check_test_signature($tool, $chain, $real, $alg, $state, $tempDir, $run)) {
        return $fail('test_signature');
    }
    $state['ok'] = true;
    $state['reason'] = 'ok';
    return $state;
}

/** The first certificate of a PEM chain file, as PEM; null when there is none or the file cannot be read. */
function c2pa_check_first_certificate(string $path): ?string
{
    if (!is_file($path) || !is_readable($path)) {
        return null;
    }
    $text = file_get_contents($path, false, null, 0, 1 << 20);
    if (!is_string($text)) {
        return null;
    }
    return preg_match('/-----BEGIN CERTIFICATE-----[A-Za-z0-9+\/=\s]+-----END CERTIFICATE-----/', $text, $m) === 1
        ? $m[0] : null;
}

/**
 * AC2 item 3: the certificate is an end entity's, for digital signatures,
 * with an extended key usage for signing and none for another purpose.
 *
 * @param array<array-key, mixed> $parsed as openssl_x509_parse() gives it
 */
function c2pa_check_signing_purpose(array $parsed): bool
{
    $extensions = is_array($parsed['extensions'] ?? null) ? $parsed['extensions'] : [];
    $list = static fn (mixed $value): array => is_string($value)
        ? array_map('trim', explode(',', $value)) : [];
    $ekus = $list($extensions['extendedKeyUsage'] ?? null);
    $constraints = $list($extensions['basicConstraints'] ?? null);
    return in_array('Digital Signature', $list($extensions['keyUsage'] ?? null), true)
        && !in_array('CA:TRUE', $constraints, true)
        && array_intersect($ekus, C2PA_CHECK_EKU_SIGNING) !== []
        && array_intersect($ekus, C2PA_CHECK_EKU_OTHER) === [];
}

/**
 * AC2 item 5: the algorithm for the key in the first certificate of $pem:
 * EC P-256, P-384, P-521, Ed25519, or RSA of 2048 bits or more (C2PA 2.2
 * §13.2.1 and §14.5.1.1); null for any other.
 */
function c2pa_check_signing_alg(string $pem): ?string
{
    $found = preg_match('/-----BEGIN CERTIFICATE-----[A-Za-z0-9+\/=\s]+-----END CERTIFICATE-----/', $pem, $m);
    if ($found !== 1 || !is_array(openssl_x509_parse($m[0]))) {
        return null;
    }
    $public = openssl_pkey_get_public($m[0]);
    $details = $public === false ? false : openssl_pkey_get_details($public);
    if (!is_array($details)) {
        return null;
    }
    $type = $details['type'] ?? null;
    if ($type === OPENSSL_KEYTYPE_EC) {
        $ec = is_array($details['ec'] ?? null) ? $details['ec'] : [];
        return match ($ec['curve_name'] ?? null) {
            'prime256v1' => 'es256',
            'secp384r1' => 'es384',
            'secp521r1' => 'es512',
            default => null,
        };
    }
    if ($type === OPENSSL_KEYTYPE_RSA) {
        return ($details['bits'] ?? 0) >= 2048 ? 'ps256' : null;
    }
    // Ed25519: PHP 8.3 gives no type for it (measured), so its public key is read instead
    $key = is_string($details['key'] ?? null) ? $details['key'] : '';
    $der = base64_decode((string) preg_replace('/-----[A-Z ]+-----|\s/', '', $key), true);
    return is_string($der) && str_starts_with(bin2hex($der), '302a300506032b6570032100') ? 'ed25519' : null;
}

/**
 * AC2 item 5: signs a small grey picture in a folder of its own under
 * $tempDir and verifies it: valid, signed by the configured certificate.
 * The folder is removed in every case.
 *
 * @param array{organization: ?string, name: ?string} $state
 * @param Closure(list<string>, int): array{status: string, exit: int|null, output: string} $run
 */
function c2pa_check_test_signature(
    string $tool,
    string $chain,
    string $key,
    string $alg,
    array $state,
    string $tempDir,
    Closure $run,
): bool {
    if (!is_dir($tempDir) || !is_writable($tempDir)) {
        return false;
    }
    $dir = rtrim($tempDir, '/') . '/c2pa_check_sign_' . bin2hex(random_bytes(8));
    if (!mkdir($dir, 0700)) {
        return false;
    }
    try {
        $in = "$dir/in.jpg";
        $out = "$dir/out.jpg";
        $manifest = c2pa_check_write_definition($dir, $chain, $key, $alg, 'image.jpg');
        $settings = c2pa_check_write_settings($dir);
        $written = file_put_contents($in, (string) base64_decode(C2PA_CHECK_TEST_JPEG, true));
        if ($manifest === null || $settings === null || $written === false) {
            return false;
        }
        $args = [$tool, $in, '-m', $manifest, '-o', $out, '-f', '--settings', $settings];
        $result = $run($args, c2pa_check_sign_timeout());
        if ($result['status'] !== 'ok' || !is_file($out) || filesize($out) === 0) {
            return false;
        }
        return c2pa_check_signed_by($out, $state['organization'], $state['name']);
    } finally {
        foreach ((array) glob($dir . '/*') as $file) {
            if (is_string($file)) {
                unlink($file);
            }
        }
        rmdir($dir);
    }
}

/**
 * The manifest definition c2patool signs with: the algorithm, the paths of
 * the chain and the key, a fixed title (without one c2patool writes the
 * output file's name), and the plugin as the claim generator. SPEC-030 AC3:
 * with $redactions, those assertions of the original's manifests redacted,
 * each with a c2pa.redacted action (reason c2pa.PII.present). Its path, or
 * null when it cannot be written.
 *
 * @param list<string>|null $redactions
 */
function c2pa_check_write_definition(
    string $dir,
    string $chain,
    string $key,
    string $alg,
    string $title,
    ?array $redactions = null,
): ?string {
    $path = "$dir/manifest.json";
    $definition = [
        'alg' => $alg,
        'private_key' => $key,
        'sign_cert' => $chain,
        'title' => $title,
        'claim_generator_info' => [C2PA_CHECK_GENERATOR],
    ];
    if ($redactions !== null && $redactions !== []) {
        $definition['redactions'] = $redactions;
        $definition['assertions'] = [['label' => 'c2pa.actions', 'data' => ['actions' => array_map(
            static fn (string $uri): array => [
                'action' => 'c2pa.redacted',
                'parameters' => ['redacted' => $uri],
                'reason' => 'c2pa.PII.present',
            ],
            $redactions
        )]]];
    }
    $json = json_encode($definition, JSON_UNESCAPED_SLASHES);
    return is_string($json) && file_put_contents($path, $json) !== false ? $path : null;
}

/** c2patool's settings: no thumbnails (a TIFF's would make the file too large for the verifier). */
function c2pa_check_write_settings(string $dir): ?string
{
    $path = "$dir/settings.toml";
    return file_put_contents($path, "[builder.thumbnail]\nenabled = false\n") !== false ? $path : null;
}

/**
 * Whether the verifier finds $path valid (or trusted), signed by the
 * certificate with this organisation and name; false when it cannot be
 * read or the verifier fails.
 */
function c2pa_check_signed_by(string $path, ?string $organization, ?string $name): bool
{
    require_once __DIR__ . '/verification.php';
    require_once __DIR__ . '/environment.php';
    $verifier = c2pa_check_verifier(dirname(__DIR__) . '/vendor');
    $stream = $verifier['ok'] === true ? fopen($path, 'rb') : false;
    if ($stream === false) {
        return false;
    }
    try {
        $summary = c2pa_check_verify_stream($stream);
        return in_array(c2pa_check_status($summary), ['valid', 'trusted'], true)
            && $summary['signer_organization'] === $organization
            && $summary['signer_name'] === $name;
    } catch (Throwable) {
        return false;
    } finally {
        fclose($stream);
    }
}

// AC4 item 5: the part that holds the Content Credentials, per format: a JPEG's APP11 segments, a PNG's
// caBX chunk, a WebP's C2PA chunk, a TIFF's tag 52545 (measured: c2patool adds only these).
const C2PA_CHECK_SIGNED_PART = ['jpeg' => 'EB', 'png' => 'caBX', 'webp' => 'C2PA', 'tiff' => '52545'];

// AC4 item 4: the fixed list of step 1. The claim's fields; the assertions; the ingredient's fields.
const C2PA_CHECK_SIGNED_CLAIM = ['instanceID', 'claim_generator_info', 'signature', 'created_assertions', 'dc:title',
    'alg', 'gathered_assertions', 'redacted_assertions'];
const C2PA_CHECK_SIGNED_ASSERTIONS = ['c2pa.actions.v2', 'c2pa.hash.data', 'c2pa.ingredient.v3'];
const C2PA_CHECK_SIGNED_INGREDIENT = ['dc:format', 'instanceID', 'relationship'];

// SPEC-030 AC3, measured in step 1: what may not be redacted (actions and hard bindings, by the specification;
// ingredients, by c2patool); the linked copy's ingredient fields; what the plugin may still find in it.
const C2PA_CHECK_NOT_REDACTABLE = '/^c2pa\\.(actions|ingredient|hash)/';
const C2PA_CHECK_LINKED_INGREDIENT = ['activeManifest', 'claimSignature', 'dc:format', 'instanceID', 'relationship',
    'validationResults'];
const C2PA_CHECK_LINKED_FINDINGS = ['earlier_signer', 'file_name'];

/**
 * AC4 and AC5: SPEC-027's cleaned copy, signed with the configured
 * certificate, in $folder; null when it cannot be signed or the signed copy
 * fails a check of AC4. The copy is only read. The manifest definition and
 * the settings are written in a folder of their own, removed in every case,
 * and so is a signed copy that fails. Nothing c2patool writes to its error
 * output is kept. While it runs, ResourceSpace's errorhandler() throws, as
 * in c2pa_check_clean_copy(), so that any warning ends in null.
 *
 * @param array{tool: ?string, chain: ?string, key: ?string} $config
 * @param string $exiftool escaped command, as get_utility_path() gives it
 * @param string $identify escaped command, as get_utility_path() gives it
 * @param (Closure(list<string>, int): array{status: string, exit: int|null, output: string})|null $run
 * @param int|null $seconds each run of ExifTool or ImageMagick; SPEC-007's limit when null
 */
function c2pa_check_sign_copy(
    string $copy,
    string $extension,
    string $folder,
    array $config,
    string $exiftool,
    string $identify,
    ?Closure $run = null,
    ?int $seconds = null,
): ?string {
    $result = c2pa_check_sign_run($copy, $extension, $folder, $config, $exiftool, $identify, $run, $seconds, null);
    return $result['status'] === 'ok' ? $result['path'] : null;
}

/**
 * SPEC-030 AC2, AC5: the signed copy for a download: with $original, linked
 * to it when it can be (c2pa_check_sign_linked()); when it cannot,
 * SPEC-029's signed copy; null when signing fails, also when a linked copy
 * failed (no unlinked copy instead, so that a fault is seen).
 *
 * @param array{tool: ?string, chain: ?string, key: ?string} $config
 * @param (Closure(list<string>, int): array{status: string, exit: int|null, output: string})|null $run
 */
function c2pa_check_sign_download(
    string $copy,
    string $extension,
    ?string $original,
    string $folder,
    array $config,
    string $exiftool,
    string $identify,
    ?Closure $run = null,
): ?string {
    if ($original !== null) {
        $linked = c2pa_check_sign_linked($copy, $extension, $original, $folder, $config, $exiftool, $identify, $run);
        if ($linked['status'] !== 'unlinkable') {
            return $linked['path'];
        }
    }
    return c2pa_check_sign_copy($copy, $extension, $folder, $config, $exiftool, $identify, $run);
}

/**
 * SPEC-030 AC2 to AC5: as c2pa_check_sign_copy(), with $original, only read,
 * as the parent ingredient and every assertion of its manifests redacted
 * that may be. 'linked' with the path when the result passes AC4;
 * 'unlinkable' when the original's Content Credentials are not valid or
 * trusted, or when the plugin finds more in what stays of them than earlier
 * signers and titles (the caller then signs without the link); 'failed'
 * otherwise. Nothing is left but a linked copy.
 *
 * @param array{tool: ?string, chain: ?string, key: ?string} $config
 * @param (Closure(list<string>, int): array{status: string, exit: int|null, output: string})|null $run
 * @return array{status: 'linked'|'unlinkable'|'failed', path: string|null}
 */
function c2pa_check_sign_linked(
    string $copy,
    string $extension,
    string $original,
    string $folder,
    array $config,
    string $exiftool,
    string $identify,
    ?Closure $run = null,
    ?int $seconds = null,
): array {
    $link = c2pa_check_original_link($original);
    if ($link === null) {
        return ['status' => 'unlinkable', 'path' => null];
    }
    $result = c2pa_check_sign_run($copy, $extension, $folder, $config, $exiftool, $identify, $run, $seconds, $link);
    return match ($result['status']) {
        'ok' => ['status' => 'linked', 'path' => $result['path']],
        'findings' => ['status' => 'unlinkable', 'path' => null],
        default => ['status' => 'failed', 'path' => null],
    };
}

/**
 * SPEC-030 AC2: what linking to $original needs: the assertions to redact
 * and the number of its manifests; null when its Content Credentials are
 * not valid or trusted, also for who has no trust lists (SPEC-035 AC10), or
 * it cannot be read.
 *
 * @return array{original: string, redactions: list<string>, manifests: int}|null
 */
function c2pa_check_original_link(string $original): ?array
{
    require_once __DIR__ . '/environment.php';
    require_once __DIR__ . '/verification.php';
    require_once __DIR__ . '/trust_data.php';
    $verifier = c2pa_check_verifier(dirname(__DIR__) . '/vendor');
    $stream = $verifier['ok'] === true && is_file($original) ? fopen($original, 'rb') : false;
    if ($stream === false) {
        return null;
    }
    try {
        $settings = c2pa_check_trust_used()['settings']; // SPEC-035 AC10: as the stored verdict
        $report = (new Provemark\C2paVerifier\Verifier\Verifier())->verify($stream, $settings);
        $summary = c2pa_check_verification_summary($report);
        $withoutLists = c2pa_check_without_lists($stream, $summary, $settings);
        $crJson = json_decode($report->toCrJson(), true);
    } catch (Throwable) {
        return null;
    } finally {
        fclose($stream);
    }
    if (!is_array($crJson) || !c2pa_check_linkable_status(c2pa_check_status($summary), $withoutLists)) {
        return null;
    }
    $manifests = is_array($crJson['manifests'] ?? null) ? $crJson['manifests'] : [];
    return ['original' => $original, 'redactions' => c2pa_check_redactable($crJson), 'manifests' => count($manifests)];
}

/**
 * SPEC-030 AC3: the URIs of the assertions of the manifests in $crJson that
 * may be redacted: all that the claims list, except actions, ingredients
 * and hard bindings, and except what a claim already redacted.
 *
 * @param array<mixed> $crJson
 * @return list<string>
 */
function c2pa_check_redactable(array $crJson): array
{
    $manifests = is_array($crJson['manifests'] ?? null) ? $crJson['manifests'] : [];
    $claims = [];
    $done = [];
    foreach ($manifests as $manifest) {
        $claim = is_array($manifest) ? ($manifest['claim.v2'] ?? $manifest['claim'] ?? null) : null;
        if (!is_array($claim)) {
            continue;
        }
        foreach (is_array($claim['redacted_assertions'] ?? null) ? $claim['redacted_assertions'] : [] as $uri) {
            $done[] = $uri;
        }
        if (is_string($manifest['label'] ?? null) && $manifest['label'] !== '') {
            $claims[] = [$manifest['label'], $claim];
        }
    }
    $uris = [];
    foreach ($claims as [$label, $claim]) {
        foreach (['created_assertions', 'gathered_assertions', 'assertions'] as $list) {
            foreach (is_array($claim[$list] ?? null) ? $claim[$list] : [] as $link) {
                $url = is_array($link) ? ($link['url'] ?? null) : null;
                $name = is_string($url) ? substr($url, (int) strrpos($url, '/') + 1) : '';
                $uri = "self#jumbf=/c2pa/$label/c2pa.assertions/$name";
                if (
                    $name !== '' && preg_match(C2PA_CHECK_NOT_REDACTABLE, $name) !== 1
                    && !in_array($uri, $done, true) && !in_array($uri, $uris, true)
                ) {
                    $uris[] = $uri;
                }
            }
        }
    }
    return $uris;
}

/**
 * The signing of c2pa_check_sign_copy() and c2pa_check_sign_linked(): with
 * $link, the original as the parent ingredient and the redactions. 'ok' with
 * the path; 'findings' when only the findings in the original's manifests
 * are more than SPEC-030 allows; 'failed' otherwise.
 *
 * @param array{tool: ?string, chain: ?string, key: ?string} $config
 * @param (Closure(list<string>, int): array{status: string, exit: int|null, output: string})|null $run
 * @param array{original: string, redactions: list<string>, manifests: int}|null $link
 * @return array{status: 'ok'|'findings'|'failed', path: string|null}
 */
function c2pa_check_sign_run(
    string $copy,
    string $extension,
    string $folder,
    array $config,
    string $exiftool,
    string $identify,
    ?Closure $run,
    ?int $seconds,
    ?array $link,
): array {
    $failed = ['status' => 'failed', 'path' => null];
    require_once __DIR__ . '/clean.php';
    require_once __DIR__ . '/process.php';
    $format = c2pa_check_clean_format($extension);
    ['tool' => $tool, 'chain' => $chain, 'key' => $key] = $config;
    if (
        $format === null || $tool === null || $chain === null || $key === null
        || !is_file($copy) || !is_dir($folder)
    ) {
        return $failed;
    }
    $pem = c2pa_check_first_certificate($chain);
    $alg = $pem === null ? null : c2pa_check_signing_alg($pem);
    $realKey = realpath($key);
    if ($pem === null || $alg === null || $realKey === false) {
        return $failed;
    }
    $run ??= c2pa_check_run_tool(...);
    $seconds ??= c2pa_check_exiftool_timeout();
    $extension = strtolower($extension);
    $work = $folder . '/c2pa_check_sign_' . bin2hex(random_bytes(8));
    $signed = $folder . '/c2pa_check_signed_' . bin2hex(random_bytes(12)) . '.' . $extension;
    $outcome = 'failed';
    $hadMode = array_key_exists('use_error_exception', $GLOBALS);
    $previousMode = $GLOBALS['use_error_exception'] ?? null;
    $GLOBALS['use_error_exception'] = true;
    try {
        if (!mkdir($work, 0700)) {
            return $failed;
        }
        $title = 'image.' . $extension;
        $manifest = c2pa_check_write_definition($work, $chain, $realKey, $alg, $title, $link['redactions'] ?? null);
        $settings = c2pa_check_write_settings($work);
        if ($manifest === null || $settings === null) {
            return $failed;
        }
        $args = [$tool, $copy, '-m', $manifest, '-o', $signed, '-f', '--settings', $settings];
        if ($link !== null) {
            $args = [...$args, '-p', $link['original']]; // SPEC-030 AC3: only read
        }
        $result = $run($args, c2pa_check_sign_timeout());
        $outcome = $result['status'] === 'ok' && is_file($signed) && filesize($signed) > 0 // item 1
            ? c2pa_check_signed_result($signed, $copy, $format, $extension, $pem, $exiftool, $identify, $seconds, $link)
            : 'failed';
        return $outcome === 'ok' ? ['status' => 'ok', 'path' => $signed] : ['status' => $outcome, 'path' => null];
    } catch (Throwable) {
        $outcome = 'failed';
        return $failed;
    } finally {
        if (is_dir($work)) {
            foreach ((array) scandir($work) as $name) {
                if (is_string($name) && $name !== '.' && $name !== '..') {
                    unlink($work . '/' . $name);
                }
            }
            rmdir($work);
        }
        if ($outcome !== 'ok' && is_file($signed)) {
            unlink($signed);
        }
        if ($hadMode) {
            $GLOBALS['use_error_exception'] = $previousMode;
        } else {
            unset($GLOBALS['use_error_exception']);
        }
    }
}

/** AC4 items 2 to 5 on a signed copy that c2patool wrote without an error. */
function c2pa_check_signed_passes(
    string $signed,
    string $copy,
    string $format,
    string $extension,
    string $pem,
    string $exiftool,
    string $identify,
    int $seconds,
): bool {
    return c2pa_check_signed_result($signed, $copy, $format, $extension, $pem, $exiftool, $identify, $seconds) === 'ok';
}

/**
 * SPEC-029 AC4 items 2 to 5, and with $link SPEC-030 AC4: the original's
 * manifests as well, the new manifest as c2pa_check_manifest_linked() says,
 * and in the original's manifests only earlier signers and titles. 'ok';
 * 'findings' when only that last part fails; 'failed' otherwise.
 *
 * @param array{original: string, redactions: list<string>, manifests: int}|null $link
 * @return 'ok'|'findings'|'failed'
 */
function c2pa_check_signed_result(
    string $signed,
    string $copy,
    string $format,
    string $extension,
    string $pem,
    string $exiftool,
    string $identify,
    int $seconds,
    ?array $link = null,
): string {
    require_once __DIR__ . '/environment.php';
    require_once __DIR__ . '/verification.php';
    require_once __DIR__ . '/privacy.php';
    require_once __DIR__ . '/after_image.php';
    $verifier = c2pa_check_verifier(dirname(__DIR__) . '/vendor');
    $stream = $verifier['ok'] === true ? fopen($signed, 'rb') : false;
    if ($stream === false) {
        return 'failed';
    }
    try {
        $report = (new Provemark\C2paVerifier\Verifier\Verifier())->verify($stream);
    } finally {
        fclose($stream);
    }
    $summary = c2pa_check_verification_summary($report);
    $crJson = json_decode($report->toCrJson(), true);
    $manifests = is_array($crJson) && is_array($crJson['manifests'] ?? null) ? $crJson['manifests'] : [];
    // item 2: exactly one manifest (SPEC-030: and the original's), valid; at most untrusted
    if (
        !in_array(c2pa_check_status($summary), ['valid', 'trusted'], true)
        || count($manifests) !== 1 + ($link['manifests'] ?? 0)
        || array_diff(array_column($summary['failures'], 'code'), ['signingCredential.untrusted']) !== []
    ) {
        return 'failed';
    }
    // item 3: signed by the configured certificate
    $evidence = $report->evidence();
    $first = reset($evidence);
    $leaf = $first instanceof Provemark\C2paVerifier\Verifier\ManifestEvidence
        ? ($first->certificates[0] ?? null) : null;
    $der = base64_decode((string) preg_replace('/-----[A-Z ]+-----|\s/', '', $pem), true);
    if (!is_string($leaf) || $leaf === '' || $leaf !== $der) {
        return 'failed';
    }
    // item 4: the fixed list (SPEC-030: of a linked copy), and nothing the plugin's checks find in the file
    $manifest = reset($manifests);
    if (
        !is_array($manifest) || !($link === null
            ? c2pa_check_manifest_fixed($manifest, $extension)
            : c2pa_check_manifest_linked($manifest, $extension, $link['redactions']))
    ) {
        return 'failed';
    }
    $json = c2pa_check_run_exiftool($exiftool, $signed, $seconds);
    if (!is_array($json) || c2pa_check_file_findings($json) !== [] || c2pa_check_file_after_image($signed, $json)) {
        return 'failed';
    }
    // item 5: the copy's parts, and the part with the Content Credentials; decoded, the same pixels
    $before = c2pa_check_parts($copy, $format);
    $after = c2pa_check_parts($signed, $format);
    $part = C2PA_CHECK_SIGNED_PART[$format] ?? '';
    if (
        $before === null || $after === null || !in_array($part, $after, true)
        || array_values(array_filter($after, static fn (string $kind): bool => $kind !== $part)) !== $before
    ) {
        return 'failed';
    }
    $pixels = static fn (string $path): array => c2pa_check_run_limited(
        $identify . ' -format ' . escapeshellarg('%#') . ' ' . escapeshellarg($path),
        $seconds
    );
    $was = $pixels($copy);
    $is = $pixels($signed);
    if (
        $was['status'] !== 'ok' || $is['status'] !== 'ok'
        || preg_match('/^[0-9a-f]{64}$/D', trim($was['output'])) !== 1
        || trim($is['output']) !== trim($was['output'])
    ) {
        return 'failed';
    }
    // item 4, last: what the plugin's checks find in the manifests; in a linked copy, only in the original's
    // manifests, and only earlier signers and titles (SPEC-030 AC3)
    foreach ($summary['manifest_findings'] as $finding) {
        if ($link === null || $finding['where'] !== 'ingredient_manifest') {
            return 'failed';
        }
        if (!in_array($finding['category'], C2PA_CHECK_LINKED_FINDINGS, true)) {
            return 'findings';
        }
    }
    return 'ok';
}

/**
 * AC4 item 4: the manifest, as crJSON, holds only the fixed list of step 1:
 * the claim's fields, the plugin as the claim generator (with the version
 * of c2pa-rs that c2patool adds), the title image.<ext>, nothing gathered
 * or redacted, and the assertions c2pa.opened, its ingredient (format,
 * instance ID, relationship) and the hard binding.
 *
 * @param array<mixed> $manifest
 */
function c2pa_check_manifest_fixed(array $manifest, string $extension): bool
{
    $claim = $manifest['claim.v2'] ?? null;
    $assertions = $manifest['assertions'] ?? null;
    if (
        !is_array($claim) || !is_array($assertions) || !c2pa_check_claim_fixed($claim, $extension)
        || ($claim['gathered_assertions'] ?? []) !== [] || ($claim['redacted_assertions'] ?? []) !== []
    ) {
        return false;
    }
    $names = array_keys($assertions);
    sort($names);
    if ($names !== C2PA_CHECK_SIGNED_ASSERTIONS || c2pa_check_claim_urls($claim, 'created_assertions') !== $names) {
        return false;
    }
    $ingredient = $assertions['c2pa.ingredient.v3'];
    $fields = is_array($ingredient) ? array_keys($ingredient) : [];
    sort($fields);
    if (
        $fields !== C2PA_CHECK_SIGNED_INGREDIENT || !is_array($ingredient)
        || ($ingredient['relationship'] ?? null) !== 'parentOf'
    ) {
        return false;
    }
    return c2pa_check_opened_fixed($assertions['c2pa.actions.v2']);
}

/**
 * SPEC-030 AC3 and AC4: the new manifest of a linked copy, as crJSON: the
 * claim as SPEC-029's (title, generator, fields); exactly $redactions
 * redacted; created the opening, the ingredient and the hard binding, and
 * gathered only the actions that record the redactions, one c2pa.redacted
 * action per redaction with the reason c2pa.PII.present; the ingredient
 * the original, parentOf, without a thumbnail, its validation failing at
 * most on an untrusted signer.
 *
 * @param array<mixed> $manifest
 * @param list<string> $redactions
 */
function c2pa_check_manifest_linked(array $manifest, string $extension, array $redactions): bool
{
    $claim = $manifest['claim.v2'] ?? null;
    $assertions = $manifest['assertions'] ?? null;
    if (!is_array($claim) || !is_array($assertions) || !c2pa_check_claim_fixed($claim, $extension)) {
        return false;
    }
    sort($redactions);
    $redacted = is_array($claim['redacted_assertions'] ?? null) ? $claim['redacted_assertions'] : [];
    sort($redacted);
    $gathered = $redactions === [] ? [] : ['c2pa.actions.v2__1'];
    $names = array_keys($assertions);
    sort($names);
    $expected = [...C2PA_CHECK_SIGNED_ASSERTIONS, ...$gathered];
    sort($expected);
    if (
        $redacted !== $redactions || $names !== $expected
        || c2pa_check_claim_urls($claim, 'created_assertions') !== C2PA_CHECK_SIGNED_ASSERTIONS
        || c2pa_check_claim_urls($claim, 'gathered_assertions') !== $gathered
        || !c2pa_check_opened_fixed($assertions['c2pa.actions.v2'])
    ) {
        return false;
    }
    $ingredient = $assertions['c2pa.ingredient.v3'];
    $fields = is_array($ingredient) ? array_keys($ingredient) : [];
    sort($fields);
    $results = is_array($ingredient) ? ($ingredient['validationResults'] ?? null) : null;
    $active = is_array($results) ? ($results['activeManifest'] ?? null) : null;
    $failures = is_array($active) && is_array($active['failure'] ?? null) ? $active['failure'] : [];
    $codes = array_map(
        static fn (mixed $f): string => is_array($f) && is_string($f['code'] ?? null) ? $f['code'] : '',
        $failures
    );
    if (
        $fields !== C2PA_CHECK_LINKED_INGREDIENT || !is_array($ingredient)
        || ($ingredient['relationship'] ?? null) !== 'parentOf' || !is_array($active)
        || array_diff($codes, ['signingCredential.untrusted']) !== []
    ) {
        return false;
    }
    if ($redactions === []) {
        return true;
    }
    $actions = $assertions['c2pa.actions.v2__1'];
    $list = is_array($actions) && array_keys($actions) === ['actions'] && is_array($actions['actions'])
        ? $actions['actions'] : [];
    $uris = [];
    foreach ($list as $action) {
        $keys = is_array($action) ? array_keys($action) : [];
        sort($keys);
        $parameters = is_array($action) ? ($action['parameters'] ?? null) : null;
        if (
            !is_array($action) || $keys !== ['action', 'parameters', 'reason']
            || $action['action'] !== 'c2pa.redacted' || $action['reason'] !== 'c2pa.PII.present'
            || !is_array($parameters) || array_keys($parameters) !== ['redacted']
        ) {
            return false;
        }
        $uris[] = $parameters['redacted'];
    }
    sort($uris);
    return $uris === $redactions;
}

/**
 * SPEC-029 AC4 item 4, the claim: only the fixed fields, the title
 * image.<ext>, and the plugin as the claim generator (with the version of
 * c2pa-rs that c2patool adds).
 *
 * @param array<mixed> $claim
 */
function c2pa_check_claim_fixed(array $claim, string $extension): bool
{
    $generator = $claim['claim_generator_info'] ?? null;
    return array_diff(array_keys($claim), C2PA_CHECK_SIGNED_CLAIM) === []
        && ($claim['dc:title'] ?? null) === 'image.' . strtolower($extension)
        && is_array($generator)
        && array_diff(array_keys($generator), ['name', 'version', 'org.contentauth.c2pa_rs']) === []
        && ($generator['name'] ?? null) === C2PA_CHECK_GENERATOR['name']
        && ($generator['version'] ?? null) === C2PA_CHECK_GENERATOR['version'];
}

/**
 * The names of the assertions that a claim lists in $list, sorted; a name
 * for each link, null for one that is not an assertion of this manifest.
 *
 * @param array<mixed> $claim
 * @return list<string|null>
 */
function c2pa_check_claim_urls(array $claim, string $list): array
{
    $links = is_array($claim[$list] ?? null) ? $claim[$list] : [];
    $names = array_values(array_map(static function (mixed $link): ?string {
        $url = is_array($link) ? ($link['url'] ?? null) : null;
        return is_string($url) && str_starts_with($url, 'self#jumbf=c2pa.assertions/')
            ? substr($url, strlen('self#jumbf=c2pa.assertions/')) : null;
    }, $links));
    sort($names);
    return $names;
}

/**
 * SPEC-029 AC4 item 4: an actions assertion with one c2pa.opened action, its
 * one parameter one ingredient.
 */
function c2pa_check_opened_fixed(mixed $actions): bool
{
    $list = is_array($actions) && array_keys($actions) === ['actions'] && is_array($actions['actions'])
        ? $actions['actions'] : [];
    $action = count($list) === 1 ? reset($list) : null;
    $parameters = is_array($action) ? ($action['parameters'] ?? null) : null;
    return is_array($action) && array_diff(array_keys($action), ['action', 'parameters']) === []
        && ($action['action'] ?? null) === 'c2pa.opened'
        && is_array($parameters) && array_keys($parameters) === ['ingredients']
        && is_array($parameters['ingredients']) && count($parameters['ingredients']) === 1;
}

/**
 * AC4 item 5: the kinds of the file's parts, in order: a JPEG's markers (two
 * hexadecimal digits), a PNG's or WebP's chunks, a TIFF's tags in its first
 * directory (as numbers); null when the file cannot be read as its format.
 *
 * @return list<string>|null
 */
function c2pa_check_parts(string $path, string $format): ?array
{
    require_once __DIR__ . '/after_image.php';
    $stream = is_file($path) ? fopen($path, 'rb') : false;
    if ($stream === false) {
        return null;
    }
    try {
        return match ($format) {
            'jpeg' => c2pa_check_jpeg_parts($stream),
            'png' => c2pa_check_png_parts($stream),
            'webp' => c2pa_check_webp_parts($stream),
            'tiff' => c2pa_check_tiff_parts($stream),
            default => null,
        };
    } finally {
        fclose($stream);
    }
}

/**
 * @param resource $stream
 * @return list<string>|null
 */
function c2pa_check_jpeg_parts($stream): ?array
{
    if (c2pa_check_read($stream, 0, 2) !== "\xFF\xD8") {
        return null;
    }
    $parts = [];
    $position = 2;
    for ($part = 0; $part < C2PA_CHECK_JPEG_PARTS; $part++) {
        $head = c2pa_check_read($stream, $position, 4);
        if (strlen($head) < 2 || $head[0] !== "\xFF") {
            return null;
        }
        $parts[] = sprintf('%02X', ord($head[1]));
        if ($head[1] === "\xD9") {
            return $parts;
        }
        if (strlen($head) < 4) {
            return null;
        }
        $position += 2 + c2pa_check_number('n', substr($head, 2));
        if ($head[1] === "\xDA") {
            $next = c2pa_check_jpeg_next_marker($stream, $position);
            if ($next === null) {
                return null;
            }
            $position = $next;
        }
    }
    return null;
}

/**
 * @param resource $stream
 * @return list<string>|null
 */
function c2pa_check_png_parts($stream): ?array
{
    if (c2pa_check_read($stream, 0, 8) !== "\x89PNG\r\n\x1A\n") {
        return null;
    }
    $parts = [];
    $position = 8;
    for ($chunk = 0; $chunk < C2PA_CHECK_PNG_CHUNKS; $chunk++) {
        $head = c2pa_check_read($stream, $position, 8);
        if (strlen($head) < 8) {
            return null;
        }
        $parts[] = substr($head, 4);
        if (substr($head, 4) === 'IEND') {
            return $parts;
        }
        $position += 12 + c2pa_check_number('N', substr($head, 0, 4));
    }
    return null;
}

/**
 * @param resource $stream
 * @return list<string>|null
 */
function c2pa_check_webp_parts($stream): ?array
{
    $start = c2pa_check_read($stream, 0, 12);
    if (strlen($start) < 12 || !str_starts_with($start, 'RIFF') || substr($start, 8) !== 'WEBP') {
        return null;
    }
    $size = c2pa_check_stream_size($stream);
    $parts = [];
    $position = 12;
    for ($chunk = 0; $chunk < C2PA_CHECK_PNG_CHUNKS && $position + 8 <= $size; $chunk++) {
        $head = c2pa_check_read($stream, $position, 8);
        $parts[] = substr($head, 0, 4);
        $length = c2pa_check_number('V', substr($head, 4));
        $position += 8 + $length + $length % 2;
    }
    return $position === $size ? $parts : null;
}

/**
 * @param resource $stream
 * @return list<string>|null
 */
function c2pa_check_tiff_parts($stream): ?array
{
    $head = c2pa_check_read($stream, 0, 8);
    $order = match (substr($head, 0, 2)) {
        'II' => 'v',
        'MM' => 'n',
        default => null,
    };
    if ($order === null || strlen($head) < 8) {
        return null;
    }
    $directory = c2pa_check_number($order === 'v' ? 'V' : 'N', substr($head, 4, 4));
    $count = c2pa_check_read($stream, $directory, 2);
    if ($directory < 8 || strlen($count) < 2) {
        return null;
    }
    $entries = c2pa_check_number($order, $count);
    $tags = c2pa_check_read($stream, $directory + 2, 12 * $entries);
    if (strlen($tags) < 12 * $entries) {
        return null;
    }
    $parts = [];
    for ($entry = 0; $entry < $entries; $entry++) {
        $parts[] = (string) c2pa_check_number($order, substr($tags, 12 * $entry, 2));
    }
    return $parts;
}
