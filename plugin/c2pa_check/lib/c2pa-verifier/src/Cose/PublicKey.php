<?php

declare(strict_types=1);

namespace Provemark\C2paVerifier\Cose;

use Provemark\C2paVerifier\Asn1\Asn1Exception;
use Provemark\C2paVerifier\Asn1\DerReader;
use Provemark\C2paVerifier\Report\StatusCode;

/**
 * The public key of a DER certificate, classified by the algorithm
 * identifier of its SubjectPublicKeyInfo — not by PHP's key-type constants,
 * which do not name RSA-PSS and, before PHP 8.4, not Ed25519 either
 * (SPEC-009).
 *
 * @internal SPEC-025: not part of the public API. It may change, move or be
 * removed in any release; the contract is the nine classes named in the README.
 */
final readonly class PublicKey
{
    public const KIND_EC = 'ec';

    public const KIND_RSA = 'rsa';

    public const KIND_RSA_PSS = 'rsa-pss';

    public const KIND_ED25519 = 'ed25519';

    /** SPEC-092: an ML-DSA key; $parameterSet says which (44, 65, 87). */
    public const KIND_ML_DSA = 'ml-dsa';

    /**
     * id-ml-dsa-44/65/87 (RFC 9881 §3) => [parameter set, public key length in bytes (FIPS 204 Table 2)].
     */
    public const ML_DSA = [
        '2.16.840.1.101.3.4.3.17' => [44, 1312],
        '2.16.840.1.101.3.4.3.18' => [65, 1952],
        '2.16.840.1.101.3.4.3.19' => [87, 2592],
    ];

    private const OID_EC = '1.2.840.10045.2.1';

    private const OID_RSA = '1.2.840.113549.1.1.1';

    private const OID_RSA_PSS = '1.2.840.113549.1.1.10';

    private const OID_ED25519 = '1.3.101.112';

    /** rsaEncryption's OID as DER, for the AlgorithmIdentifier asRsaEncryption() writes. */
    private const OID_RSA_DER = "\x06\x09\x2a\x86\x48\x86\xf7\x0d\x01\x01\x01";

    private function __construct(
        public string $kind,
        public ?string $curve,
        public int $bits,
        public \OpenSSLAsymmetricKey $key,
        public string $spki,
        public ?int $parameterSet = null,
    ) {}

    /** @throws CoseException when the certificate or its key cannot be read, or the key is of no known kind */
    public static function fromCertificateDer(string $der): self
    {
        $pem = "-----BEGIN CERTIFICATE-----\n".chunk_split(base64_encode($der), 64, "\n")."-----END CERTIFICATE-----\n";
        $key = OpenSsl::quiet(static fn () => openssl_pkey_get_public($pem));
        if ($key === false) {
            throw new CoseException('the leaf certificate\'s public key cannot be read', StatusCode::SigningCredentialInvalid);
        }

        return self::classify($key);
    }

    /**
     * A bare SubjectPublicKeyInfo (DER), as test vectors give a key (SPEC-092 AC3).
     *
     * @throws CoseException when the key cannot be read, or is of no known kind
     */
    public static function fromSubjectPublicKeyInfo(string $der): self
    {
        $pem = "-----BEGIN PUBLIC KEY-----\n".chunk_split(base64_encode($der), 64, "\n")."-----END PUBLIC KEY-----\n";
        $key = OpenSsl::quiet(static fn () => openssl_pkey_get_public($pem));
        if ($key === false) {
            throw new CoseException('the public key cannot be read', StatusCode::SigningCredentialInvalid);
        }

        return self::classify($key);
    }

    /** @throws CoseException */
    private static function classify(\OpenSSLAsymmetricKey $key): self
    {
        $details = OpenSsl::quiet(static fn () => openssl_pkey_get_details($key));
        if ($details === false || ! is_string($details['key']) || ! is_int($details['bits'])) {
            throw new CoseException('the leaf certificate\'s public key has no readable details', StatusCode::SigningCredentialInvalid);
        }
        $spki = base64_decode((string) preg_replace('/-----[^-]+-----|\s/', '', $details['key']), true);
        if ($spki === false) {
            throw new CoseException('the leaf certificate\'s public key is not DER', StatusCode::SigningCredentialInvalid);
        }
        // The kind is the SPKI's AlgorithmIdentifier, read as a field (RFC 5280 §4.1.2.7): searched for
        // as bytes, an EC key whose X began with Ed25519's OID was read as Ed25519 (SPEC-009 amendment 7).
        try {
            $info = (new DerReader)->read($spki);
            $algorithm = $info->element(0)->element(0)->oid();
        } catch (Asn1Exception $e) {
            throw new CoseException('the leaf certificate\'s SubjectPublicKeyInfo names no algorithm: '.$e->getMessage(), StatusCode::SigningCredentialInvalid);
        }
        if (isset(self::ML_DSA[$algorithm])) {
            // SPEC-092 AC6: parameters absent (RFC 9881 §3), and the key its set's length (§4; FIPS 204 Table 2),
            // read from the DER OpenSSL gives back, so that nothing it tolerated passes unseen
            [$set, $length] = self::ML_DSA[$algorithm];
            try {
                $parameters = count($info->element(0)->sequence()) - 1;
                $bits = $info->element(1)->contents();
            } catch (Asn1Exception $e) {
                throw new CoseException('the ML-DSA SubjectPublicKeyInfo cannot be read: '.$e->getMessage(), StatusCode::SigningCredentialInvalid);
            }
            if ($parameters !== 0) {
                throw new CoseException(sprintf('the ML-DSA-%d key\'s algorithm identifier carries parameters, which RFC 9881 §3 says must be absent', $set), StatusCode::SigningCredentialInvalid);
            }
            if (strlen($bits) !== $length + 1 || $bits[0] !== "\0") {
                throw new CoseException(sprintf('the ML-DSA-%d key is %d bytes, not %d (FIPS 204)', $set, strlen($bits) - 1, $length), StatusCode::SigningCredentialInvalid);
            }

            return new self(self::KIND_ML_DSA, null, $details['bits'], $key, $spki, $set);
        }
        if ($algorithm === self::OID_RSA_PSS) {
            return new self(self::KIND_RSA_PSS, null, $details['bits'], $key, $spki);
        }
        if ($algorithm === self::OID_RSA) {
            return new self(self::KIND_RSA, null, $details['bits'], $key, $spki);
        }
        if ($algorithm === self::OID_ED25519) {
            return new self(self::KIND_ED25519, null, $details['bits'], $key, $spki);
        }
        if ($algorithm === self::OID_EC) {
            $ec = $details['ec'] ?? null;
            $curve = is_array($ec) ? ($ec['curve_name'] ?? null) : null;
            if (! is_string($curve)) {
                throw new CoseException('the leaf certificate\'s EC key names no curve', StatusCode::SigningCredentialInvalid);
            }

            return new self(self::KIND_EC, $curve, $details['bits'], $key, $spki);
        }
        throw new CoseException('the leaf certificate\'s public key is of no kind this verifier knows (not EC, RSA, RSA-PSS, Ed25519 or ML-DSA)', StatusCode::SigningCredentialInvalid);
    }

    /**
     * The raw 32-byte Ed25519 key: the last 32 bytes of the 44-byte SPKI (RFC 8410).
     *
     * @return non-empty-string
     */
    public function rawEd25519(): string
    {
        $raw = substr($this->spki, -32);
        if (strlen($raw) !== 32) {
            throw new CoseException(sprintf('the Ed25519 SubjectPublicKeyInfo is %d bytes, expected 44', strlen($this->spki)), StatusCode::SigningCredentialInvalid);
        }

        return $raw;
    }

    /**
     * The same RSA public key read as rsaEncryption (SPEC-009 AC12): an id-RSASSA-PSS key's
     * SubjectPublicKeyInfo with its algorithm identifier replaced and its key bits unchanged.
     * PHP gives no modulus for an RSA-PSS key and refuses raw RSA on it; read this way, the
     * EMSA-PSS check with the salt RFC 8230 §2 fixes can run on it.
     *
     * @throws CoseException when the key is not RSA-PSS or its SubjectPublicKeyInfo is not as OpenSSL writes it
     */
    public function asRsaEncryption(): \OpenSSLAsymmetricKey
    {
        if ($this->kind !== self::KIND_RSA_PSS) {
            throw new CoseException(sprintf('only an RSA-PSS key is read as rsaEncryption, not an %s', $this->describe()), StatusCode::SigningCredentialInvalid);
        }
        // SubjectPublicKeyInfo ::= SEQUENCE { algorithm AlgorithmIdentifier, subjectPublicKey BIT STRING }
        [$outerLength, $at] = self::header($this->spki, 0, 0x30);
        if ($at + $outerLength !== strlen($this->spki)) {
            throw new CoseException('the RSA-PSS SubjectPublicKeyInfo does not end where its length says', StatusCode::SigningCredentialInvalid);
        }
        [$algorithmLength, $algorithmAt] = self::header($this->spki, $at, 0x30);
        $bitsAt = $algorithmAt + $algorithmLength;
        [$bitsLength, $bitsContent] = self::header($this->spki, $bitsAt, 0x03);
        if ($bitsContent + $bitsLength !== strlen($this->spki)) {
            throw new CoseException('the RSA-PSS SubjectPublicKeyInfo holds more than its algorithm and key', StatusCode::SigningCredentialInvalid);
        }
        $body = "\x30\x0d".self::OID_RSA_DER."\x05\x00".substr($this->spki, $bitsAt);
        $der = "\x30".self::length(strlen($body)).$body;
        $pem = "-----BEGIN PUBLIC KEY-----\n".chunk_split(base64_encode($der), 64, "\n")."-----END PUBLIC KEY-----\n";
        $key = OpenSsl::quiet(static fn () => openssl_pkey_get_public($pem));
        $details = $key === false ? false : OpenSsl::quiet(static fn () => openssl_pkey_get_details($key));
        if ($key === false || $details === false || $details['type'] !== OPENSSL_KEYTYPE_RSA || $details['bits'] !== $this->bits) {
            throw new CoseException('the RSA-PSS key cannot be read as an RSA key of the same size', StatusCode::SigningCredentialInvalid);
        }

        return $key;
    }

    /**
     * The tag at $at must be $tag; returns its content length and where the content starts.
     *
     * @return array{int, int}
     */
    private static function header(string $der, int $at, int $tag): array
    {
        if (! isset($der[$at + 1]) || ord($der[$at]) !== $tag) {
            throw new CoseException(sprintf('the RSA-PSS SubjectPublicKeyInfo has no tag 0x%02x at offset %d', $tag, $at), StatusCode::SigningCredentialInvalid);
        }
        $first = ord($der[$at + 1]);
        if ($first < 0x80) {
            return [$first, $at + 2];
        }
        $count = $first & 0x7F;
        if ($count < 1 || $count > 2 || ! isset($der[$at + 1 + $count])) {
            throw new CoseException(sprintf('the RSA-PSS SubjectPublicKeyInfo has a length of %d bytes at offset %d', $count, $at), StatusCode::SigningCredentialInvalid);
        }
        $length = 0;
        for ($i = 0; $i < $count; $i++) {
            $length = ($length << 8) | ord($der[$at + 2 + $i]);
        }

        return [$length, $at + 2 + $count];
    }

    /** A DER length of at most two bytes: an RSA key of up to 16,384 bits fits (SPEC-009). */
    private static function length(int $n): string
    {
        if ($n < 0 || $n > 0xFFFF) {
            throw new CoseException(sprintf('an RSA SubjectPublicKeyInfo of %d bytes is beyond what this verifier reads', $n), StatusCode::SigningCredentialInvalid);
        }

        return $n < 0x80 ? chr($n) : ($n < 0x100 ? "\x81".chr($n) : "\x82".chr(($n >> 8) & 0xFF).chr($n & 0xFF));
    }

    public function describe(): string
    {
        return match ($this->kind) {
            self::KIND_EC => sprintf('EC key on %s', (string) $this->curve),
            self::KIND_RSA => sprintf('RSA key of %d bits', $this->bits),
            self::KIND_RSA_PSS => sprintf('RSA-PSS key of %d bits', $this->bits),
            self::KIND_ML_DSA => sprintf('ML-DSA-%d key', (int) $this->parameterSet),
            default => 'Ed25519 key',
        };
    }
}
