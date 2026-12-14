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
 * output file's name), and the plugin as the claim generator. Its path, or
 * null when it cannot be written.
 */
function c2pa_check_write_definition(string $dir, string $chain, string $key, string $alg, string $title): ?string
{
    $path = "$dir/manifest.json";
    $json = json_encode([
        'alg' => $alg,
        'private_key' => $key,
        'sign_cert' => $chain,
        'title' => $title,
        'claim_generator_info' => [C2PA_CHECK_GENERATOR],
    ], JSON_UNESCAPED_SLASHES);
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
    require_once __DIR__ . '/clean.php';
    require_once __DIR__ . '/process.php';
    $format = c2pa_check_clean_format($extension);
    ['tool' => $tool, 'chain' => $chain, 'key' => $key] = $config;
    if (
        $format === null || $tool === null || $chain === null || $key === null
        || !is_file($copy) || !is_dir($folder)
    ) {
        return null;
    }
    $pem = c2pa_check_first_certificate($chain);
    $alg = $pem === null ? null : c2pa_check_signing_alg($pem);
    $realKey = realpath($key);
    if ($pem === null || $alg === null || $realKey === false) {
        return null;
    }
    $run ??= c2pa_check_run_tool(...);
    $seconds ??= c2pa_check_exiftool_timeout();
    $extension = strtolower($extension);
    $work = $folder . '/c2pa_check_sign_' . bin2hex(random_bytes(8));
    $signed = $folder . '/c2pa_check_signed_' . bin2hex(random_bytes(12)) . '.' . $extension;
    $passed = false;
    $hadMode = array_key_exists('use_error_exception', $GLOBALS);
    $previousMode = $GLOBALS['use_error_exception'] ?? null;
    $GLOBALS['use_error_exception'] = true;
    try {
        if (!mkdir($work, 0700)) {
            return null;
        }
        $manifest = c2pa_check_write_definition($work, $chain, $realKey, $alg, 'image.' . $extension);
        $settings = c2pa_check_write_settings($work);
        if ($manifest === null || $settings === null) {
            return null;
        }
        $args = [$tool, $copy, '-m', $manifest, '-o', $signed, '-f', '--settings', $settings];
        $result = $run($args, c2pa_check_sign_timeout());
        $passed = $result['status'] === 'ok' && is_file($signed) && filesize($signed) > 0 // item 1
            && c2pa_check_signed_passes($signed, $copy, $format, $extension, $pem, $exiftool, $identify, $seconds);
        return $passed ? $signed : null;
    } catch (Throwable) {
        $passed = false;
        return null;
    } finally {
        if (is_dir($work)) {
            foreach ((array) scandir($work) as $name) {
                if (is_string($name) && $name !== '.' && $name !== '..') {
                    unlink($work . '/' . $name);
                }
            }
            rmdir($work);
        }
        if (!$passed && is_file($signed)) {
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
    require_once __DIR__ . '/environment.php';
    require_once __DIR__ . '/verification.php';
    require_once __DIR__ . '/privacy.php';
    require_once __DIR__ . '/after_image.php';
    $verifier = c2pa_check_verifier(dirname(__DIR__) . '/vendor');
    $stream = $verifier['ok'] === true ? fopen($signed, 'rb') : false;
    if ($stream === false) {
        return false;
    }
    try {
        $report = (new Provemark\C2paVerifier\Verifier\Verifier())->verify($stream);
    } finally {
        fclose($stream);
    }
    $summary = c2pa_check_verification_summary($report);
    $crJson = json_decode($report->toCrJson(), true);
    $manifests = is_array($crJson) && is_array($crJson['manifests'] ?? null) ? $crJson['manifests'] : [];
    // item 2: exactly one manifest, valid; at most untrusted
    if (
        !in_array(c2pa_check_status($summary), ['valid', 'trusted'], true) || count($manifests) !== 1
        || array_diff(array_column($summary['failures'], 'code'), ['signingCredential.untrusted']) !== []
    ) {
        return false;
    }
    // item 3: signed by the configured certificate
    $evidence = $report->evidence();
    $first = reset($evidence);
    $leaf = $first instanceof Provemark\C2paVerifier\Verifier\ManifestEvidence
        ? ($first->certificates[0] ?? null) : null;
    $der = base64_decode((string) preg_replace('/-----[A-Z ]+-----|\s/', '', $pem), true);
    if (!is_string($leaf) || $leaf === '' || $leaf !== $der) {
        return false;
    }
    // item 4: the fixed list, and nothing the plugin's checks find in the manifest or the file
    $manifest = reset($manifests);
    if (
        !is_array($manifest) || !c2pa_check_manifest_fixed($manifest, $extension)
        || $summary['manifest_findings'] !== []
    ) {
        return false;
    }
    $json = c2pa_check_run_exiftool($exiftool, $signed, $seconds);
    if (!is_array($json) || c2pa_check_file_findings($json) !== [] || c2pa_check_file_after_image($signed, $json)) {
        return false;
    }
    // item 5: the copy's parts, and the part with the Content Credentials; decoded, the same pixels
    $before = c2pa_check_parts($copy, $format);
    $after = c2pa_check_parts($signed, $format);
    $part = C2PA_CHECK_SIGNED_PART[$format] ?? '';
    if (
        $before === null || $after === null || !in_array($part, $after, true)
        || array_values(array_filter($after, static fn (string $kind): bool => $kind !== $part)) !== $before
    ) {
        return false;
    }
    $pixels = static fn (string $path): array => c2pa_check_run_limited(
        $identify . ' -format ' . escapeshellarg('%#') . ' ' . escapeshellarg($path),
        $seconds
    );
    $was = $pixels($copy);
    $is = $pixels($signed);
    return $was['status'] === 'ok' && $is['status'] === 'ok'
        && preg_match('/^[0-9a-f]{64}$/D', trim($was['output'])) === 1
        && trim($is['output']) === trim($was['output']);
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
        !is_array($claim) || !is_array($assertions)
        || array_diff(array_keys($claim), C2PA_CHECK_SIGNED_CLAIM) !== []
        || ($claim['gathered_assertions'] ?? []) !== [] || ($claim['redacted_assertions'] ?? []) !== []
        || ($claim['dc:title'] ?? null) !== 'image.' . strtolower($extension)
    ) {
        return false;
    }
    $generator = $claim['claim_generator_info'] ?? null;
    if (
        !is_array($generator)
        || array_diff(array_keys($generator), ['name', 'version', 'org.contentauth.c2pa_rs']) !== []
        || ($generator['name'] ?? null) !== C2PA_CHECK_GENERATOR['name']
        || ($generator['version'] ?? null) !== C2PA_CHECK_GENERATOR['version']
    ) {
        return false;
    }
    $names = array_keys($assertions);
    sort($names);
    $created = is_array($claim['created_assertions'] ?? null) ? $claim['created_assertions'] : [];
    $urls = array_map(static fn (mixed $link): mixed => is_array($link) ? ($link['url'] ?? null) : null, $created);
    sort($urls);
    if (
        $names !== C2PA_CHECK_SIGNED_ASSERTIONS
        || $urls !== array_map(static fn (string $name): string => 'self#jumbf=c2pa.assertions/' . $name, $names)
    ) {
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
    $actions = $assertions['c2pa.actions.v2'];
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
