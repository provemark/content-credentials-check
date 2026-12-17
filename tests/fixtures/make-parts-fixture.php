<?php // phpcs:disable PSR1.Files.SideEffects -- a script of its own, never included

declare(strict_types=1);

/*
 * N for SPEC-001 amendment 6 (AC16, AC17): a signed JPEG made of three parts
 * in a row, with the signer's list of them (c2pa.hash.multi-asset, C2PA 2.4
 * §15.12.4): the image, a part that has to be there and a part that is
 * optional. Both extra parts are a line of text.
 *
 *   N-signed-parts.jpg           complete
 *   N-signed-optional-gone.jpg   without its last, optional part
 *   N-signed-required-gone.jpg   without its last two parts
 *
 * Apart from make-fixtures.sh, because c2patool cannot write such a list. The
 * image, the claim and the actions are those of C-signed.jpg; the other
 * assertions are new and the claim is signed again. The root and the signer
 * are new and marked as test certificates; the private keys are deleted when
 * the script ends. The method is that of bin/make-multi-asset-variants.php in
 * provemark/c2pa-verifier, whose classes (installed in the plugin) read C.
 *
 * Requires: openssl, and composer install in plugin/c2pa_check.
 * Usage: php tests/fixtures/make-parts-fixture.php
 */

use Provemark\C2paVerifier\Cbor\CborBytes;
use Provemark\C2paVerifier\Cbor\CborDecoder;
use Provemark\C2paVerifier\Container\JpegManifestStoreExtractor;
use Provemark\C2paVerifier\Cose\CoseSign1;
use Provemark\C2paVerifier\Jumbf\JumbfParser;
use Provemark\C2paVerifier\Jumbf\Superbox;

require __DIR__ . '/../../plugin/c2pa_check/vendor/autoload.php';

function parts_run(string ...$command): void
{
    $lines = [];
    exec(implode(' ', array_map(escapeshellarg(...), $command)) . ' 2>&1', $lines, $code);
    if ($code !== 0) {
        throw new RuntimeException($command[0] . ' ' . $command[1] . " failed:\n" . implode("\n", $lines));
    }
}

function parts_read(string $file): string
{
    $bytes = file_get_contents($file);
    return $bytes !== false ? $bytes : throw new RuntimeException("cannot read $file");
}

function parts_cbor_head(int $major, int $n): string
{
    $major <<= 5;
    return match (true) {
        $n < 24 => pack('C', $major | $n),
        $n < 0x100 => pack('CC', $major | 24, $n),
        $n < 0x10000 => pack('Cn', $major | 25, $n),
        default => pack('CN', $major | 26, $n),
    };
}

/** Whole numbers from 0, text, bytes, booleans, lists, and maps with text keys. */
function parts_cbor(mixed $value): string
{
    if (is_array($value)) {
        $out = parts_cbor_head(array_is_list($value) ? 4 : 5, count($value));
        foreach ($value as $key => $item) {
            $out .= (array_is_list($value) ? '' : parts_cbor((string) $key)) . parts_cbor($item);
        }
        return $out;
    }
    return match (true) {
        $value instanceof CborBytes => parts_cbor_head(2, strlen($value->bytes)) . $value->bytes,
        is_string($value) => parts_cbor_head(3, strlen($value)) . $value,
        is_int($value) && $value >= 0 => parts_cbor_head(0, $value),
        is_bool($value) => $value ? "\xf5" : "\xf4",
        default => throw new RuntimeException('cannot encode ' . get_debug_type($value)),
    };
}

function parts_hash(string $bytes): CborBytes
{
    return new CborBytes(hash('sha256', $bytes, true));
}

function parts_box(string $type, string $payload): string
{
    return pack('N', 8 + strlen($payload)) . $type . $payload;
}

/** The description box of $box, as it is written in $store. */
function parts_description(string $store, Superbox $box): string
{
    $length = unpack('N', $store, $box->offset + 8);
    return substr($store, $box->offset + 8, is_array($length) && is_int($length[1]) ? $length[1] : 0);
}

/** @param array<string, mixed> $map */
function parts_assertion(string $label, array $map): string
{
    $description = hex2bin('63626f7200110010800000aa00389b71') . "\x03" . $label . "\0";
    return parts_box('jumb', parts_box('jumd', $description) . parts_box('cbor', parts_cbor($map)));
}

function parts_child(Superbox $box, string $label): Superbox
{
    return $box->child($label) ?? throw new RuntimeException("C-signed.jpg has no $label");
}

/** A COSE_Sign1 over the claim: ES256, with the certificates in the protected header. */
function parts_sign(string $claim, string $work): string
{
    $chain = [];
    foreach (['signer', 'root'] as $name) {
        $pem = preg_replace('/-----[^-]+-----|\s/', '', parts_read("$work/$name.pem"));
        $chain[] = new CborBytes((string) base64_decode((string) $pem, true));
    }
    $protected = "\xa2\x01\x26\x18\x21" . parts_cbor($chain);
    $unsigned = "\xd2\x84" . parts_cbor(new CborBytes($protected)) . "\xa1\x63pad\x40\xf6";
    $empty = $unsigned . parts_cbor(new CborBytes(str_repeat("\0", 64)));
    file_put_contents("$work/tbs", CoseSign1::fromBytes($empty)->sigStructure($claim));
    parts_run('openssl', 'dgst', '-sha256', '-sign', "$work/signer.key", '-out', "$work/sig", "$work/tbs");
    // DER, SEQUENCE of two INTEGERs, to the 2 x 32 bytes that COSE has
    $der = parts_read("$work/sig");
    $raw = '';
    for ($i = 0, $at = 2; $i < 2; $i++) {
        $length = ord($der[$at + 1]);
        $raw .= str_pad(ltrim(substr($der, $at + 2, $length), "\0"), 32, "\0", STR_PAD_LEFT);
        $at += 2 + $length;
    }
    return $unsigned . parts_cbor(new CborBytes($raw));
}

$images = __DIR__ . '/images';
$work = sys_get_temp_dir() . '/c2pa-parts-' . bin2hex(random_bytes(6));
mkdir($work, 0700);
register_shutdown_function(static function () use ($work): void {
    array_map(unlink(...), glob("$work/*") ?: []);
    rmdir($work);
});

// --- The root and the signer ---
file_put_contents("$work/ext.cnf", <<<'CNF'
    [req]
    distinguished_name = dn
    [dn]
    [root]
    basicConstraints = critical, CA:TRUE
    keyUsage = critical, keyCertSign, cRLSign
    subjectKeyIdentifier = hash
    [signer]
    basicConstraints = critical, CA:FALSE
    keyUsage = critical, digitalSignature
    extendedKeyUsage = emailProtection
    subjectKeyIdentifier = hash
    authorityKeyIdentifier = keyid:always
    CNF);
$name = '/O=C2PA_ResourceSpace TEST/CN=TEST ';
foreach (['root', 'signer'] as $key) {
    parts_run('openssl', 'ecparam', '-name', 'prime256v1', '-genkey', '-noout', '-out', "$work/$key.key");
}
parts_run(
    ...['openssl', 'req', '-new', '-x509', '-key', "$work/root.key", '-subj', $name . 'Root CA for N - not trusted'],
    ...['-config', "$work/ext.cnf", '-extensions', 'root', '-days', '3650', '-sha256', '-out', "$work/root.pem"],
);
parts_run(
    ...['openssl', 'req', '-new', '-key', "$work/signer.key", '-subj', $name . 'Signer for N - not trusted'],
    ...['-config', "$work/ext.cnf", '-out', "$work/signer.csr"],
);
parts_run(
    ...['openssl', 'x509', '-req', '-in', "$work/signer.csr", '-CA', "$work/root.pem", '-CAkey', "$work/root.key"],
    ...['-CAcreateserial', '-extfile', "$work/ext.cnf", '-extensions', 'signer', '-days', '3650', '-sha256'],
    ...['-out', "$work/signer.pem"],
);

// --- C without its Content Credentials, and what is kept of them ---
$stream = fopen("$images/C-signed.jpg", 'rb');
$found = $stream !== false ? (new JpegManifestStoreExtractor())->extract($stream) : null;
if ($found === null || count($found->ranges) !== 1) {
    throw new RuntimeException('C-signed.jpg: expected Content Credentials in one piece');
}
$store = $found->bytes;
$at = $found->ranges[0]['start'];
$signed = parts_read("$images/C-signed.jpg");
$image = substr($signed, 0, $at) . substr($signed, $at + $found->ranges[0]['length']);
$tree = (new JumbfParser())->parse($store);
$manifest = $tree->superboxes()[0];
$label = $manifest->description->label;
$assertions = parts_child($manifest, 'c2pa.assertions');
$claimBox = parts_child($manifest, 'c2pa.claim.v2');
$signature = parts_child($manifest, 'c2pa.signature');
$actions = parts_child($assertions, 'c2pa.actions.v2');
$claim = (new CborDecoder())->decode($claimBox->contentBoxes()[0]->data);
if (!is_array($claim)) {
    throw new RuntimeException('C-signed.jpg: the claim is no map');
}
$claim['dc:title'] = 'N-signed-parts.jpg';
unset($claim['gathered_assertions']);

$parts = [$image, "TEST: the second part, which has to be there.\n", "TEST: the last part, which is optional.\n"];

// The manifest says how long it is itself, so it is built until that agrees.
$size = 4000;
for ($round = 0, $file = null; $file === null; $round++) {
    if ($round > 10) {
        throw new RuntimeException('the size does not settle');
    }
    $excluded = ['exclusions' => [['start' => $at, 'length' => $size]]];
    $hash = static fn (string $bytes): array =>
        ['alg' => 'sha256', 'hash' => parts_hash($bytes), 'pad' => new CborBytes('')];
    $boxes = ['c2pa.hash.data' => parts_assertion('c2pa.hash.data', $excluded + $hash(implode('', $parts)))];
    $list = [];
    $offset = 0;
    foreach ($parts as $i => $bytes) {
        $partLabel = 'c2pa.hash.data.part' . ($i > 0 ? "__$i" : '');
        $boxes[$partLabel] = parts_assertion($partLabel, ($i === 0 ? $excluded : []) + $hash($bytes));
        $length = strlen($bytes) + ($i === 0 ? $size : 0);
        $list[] = [
            'location' => ['byteOffset' => $offset, 'length' => $length],
            'hashAssertion' => [
                'url' => "self#jumbf=/c2pa/$label/c2pa.assertions/$partLabel",
                'alg' => 'sha256',
                'hash' => parts_hash(substr($boxes[$partLabel], 8)),
            ],
            'optional' => $i === count($parts) - 1,
        ];
        $offset += $length;
    }
    $boxes['c2pa.hash.multi-asset'] = parts_assertion('c2pa.hash.multi-asset', ['parts' => $list]);
    $boxes['c2pa.actions.v2'] = substr($store, $actions->offset, $actions->length);

    $claim['created_assertions'] = [];
    foreach ($boxes as $boxLabel => $box) {
        $claim['created_assertions'][] =
            ['url' => "self#jumbf=c2pa.assertions/$boxLabel", 'hash' => parts_hash(substr($box, 8))];
    }
    $claimBytes = parts_cbor($claim);
    $new = parts_box('jumb', parts_description($store, $tree) . parts_box(
        'jumb',
        parts_description($store, $manifest)
        . parts_box('jumb', parts_description($store, $assertions) . implode('', $boxes))
        . parts_box('jumb', parts_description($store, $claimBox) . parts_box('cbor', $claimBytes))
        . parts_box('jumb', parts_description($store, $signature)
            . parts_box('cbor', parts_sign($claimBytes, $work)))
    ));
    $segment = "JP\x02\x11" . pack('N', 1) . $new; // one APP11 segment: far below 64 kB
    $segment = "\xff\xeb" . pack('n', 2 + strlen($segment)) . $segment;
    if (strlen($segment) === $size) {
        $file = substr($image, 0, $at) . $segment . substr($image, $at);
    }
    $size = strlen($segment);
}

file_put_contents("$images/N-signed-parts.jpg", $file . $parts[1] . $parts[2]);
file_put_contents("$images/N-signed-optional-gone.jpg", $file . $parts[1]);
file_put_contents("$images/N-signed-required-gone.jpg", $file);
copy("$work/root.pem", __DIR__ . '/certs/test-n-root-ca.pem');
echo "N written to $images\n";
