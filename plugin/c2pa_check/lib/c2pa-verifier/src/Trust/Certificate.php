<?php

declare(strict_types=1);

namespace Provemark\C2paVerifier\Trust;

use Provemark\C2paVerifier\Asn1\Asn1Exception;
use Provemark\C2paVerifier\Asn1\DerReader;
use Provemark\C2paVerifier\Asn1\TagClass;
use Provemark\C2paVerifier\Cbor\CborBytes;
use Provemark\C2paVerifier\Cose\CoseSign1;
use Provemark\C2paVerifier\Cose\PublicKey;
use Provemark\C2paVerifier\Support\Bytes;

/**
 * One X.509 certificate, DER, with what the chain walk (SPEC-014) and the
 * profile check (SPEC-015) need — everything as OpenSSL reports it through
 * openssl_x509_parse() and openssl_pkey_get_details(), nothing parsed by
 * hand: subject and issuer (compared whole), the SHA-256 for the allowed
 * list, version, validity, signature algorithm, key type/size/curve, KU,
 * EKU as OIDs, the two key identifiers, the O and CN, the serial in
 * decimal. One exception: the validity is read from the DER by Der::time()
 * (SPEC-044), because PHP's epoch for it shifts with the host's timezone
 * under php-wasm and misreads a fraction everywhere. signedBy() is
 * openssl_x509_verify() on the issuer's key. What OpenSSL refuses is a
 * TrustException. fromParsed() takes the parse data as given — the seam
 * the SPEC-015 tests use for rules no re-signed file can show.
 *
 * @internal SPEC-025: not part of the public API. It may change, move or be
 * removed in any release; the contract is the nine classes named in the README.
 */
final readonly class Certificate
{
    /** OpenSSL's long names for the EKUs it knows, to the OIDs C2PA 2.4 §14.4.1 talks about. */
    private const EKU_NAMES = [
        'E-mail Protection' => '1.3.6.1.5.5.7.3.4',
        'Time Stamping' => '1.3.6.1.5.5.7.3.8',
        'OCSP Signing' => '1.3.6.1.5.5.7.3.9',
        'Code Signing' => '1.3.6.1.5.5.7.3.3',
        'TLS Web Server Authentication' => '1.3.6.1.5.5.7.3.1',
        'TLS Web Client Authentication' => '1.3.6.1.5.5.7.3.2',
        'Any Extended Key Usage' => '2.5.29.37.0',
        'Document Signing' => '1.3.6.1.5.5.7.3.36',
    ];

    public const EKU_ANY = '2.5.29.37.0';

    public string $sha256;

    /** @var array<string, mixed> */
    public array $subject;

    /** @var array<string, mixed> */
    public array $issuer;

    public bool $isCa;

    /** basicConstraints pathLenConstraint: how many intermediate CAs may follow this one; null when absent (SPEC-014 amendment 4). */
    public ?int $pathLen;

    /** X.509 version, 1-based (OpenSSL reports 0-based). */
    public int $version;

    public int $validFrom;

    public int $validTo;

    /** OpenSSL's long name: ecdsa-with-SHA256, rsassaPss, sha256WithRSAEncryption, ED25519, … */
    public string $signatureAlgorithm;

    /** EC | RSA | Ed25519 | ML-DSA-44 | ML-DSA-65 | ML-DSA-87 | other */
    public string $keyType;

    public int $keyBits;

    public ?string $curve;

    /** An RSA key's publicExponent octets from its subjectPublicKeyInfo; null for another key type, or when an RSA key holds none (SPEC-049) */
    public ?string $rsaExponent;

    /** @var list<string>|null OIDs (an OpenSSL name it knows mapped; an unknown one kept as given) — null when the extension is absent */
    public ?array $extendedKeyUsage;

    /** @var list<string>|null OpenSSL's names — null when the extension is absent */
    public ?array $keyUsage;

    public bool $hasAuthorityKeyIdentifier;

    public bool $hasSubjectKeyIdentifier;

    public ?string $organization;

    public string $serialDecimal;

    /** The serial in lower-case hex without leading zeros, as crJSON writes it (SPEC-076 AC2). */
    public string $serialHex;

    /** RFC 5280 §4.1.2.2: the serial number is a positive integer (SPEC-015 amendment 7). */
    public bool $serialPositive;

    /** The extensions with their critical flag, the subject's RDNs, the e-mail addresses, the name constraints (SPEC-046). */
    public CertificateExtensions $x509;

    private \OpenSSLCertificate $handle;

    /**
     * @param  array<string, mixed>|null  $parsed  openssl_x509_parse()'s array, or null to parse the DER
     * @param  array<string, mixed>|null  $key  openssl_pkey_get_details()'s array, or null to read the DER's key
     */
    private function __construct(public string $der, ?array $parsed = null, ?array $key = null)
    {
        // OpenSSL reports a malformed certificate as a warning as well as a false
        // return; the return is the answer, the warning is noise here
        set_error_handler(static fn (): bool => true);
        try {
            $handle = openssl_x509_read(self::pem($der));
        } finally {
            restore_error_handler();
        }
        if ($handle === false) {
            throw new TrustException(sprintf('a certificate of %d bytes could not be read: %s', strlen($der), self::opensslError()));
        }
        $this->handle = $handle;
        $this->sha256 = hash('sha256', $der, true);

        if ($parsed === null) {
            // SPEC-043 AC4: a warning here means a field was not read as DER defines it (a NUL inside a
            // UTCTime: "Illegal length in timestamp"); c2patool refuses such a certificate, so does this
            $parsed = self::withoutWarnings(static fn (): array|false => openssl_x509_parse($handle), $warning);
            if ($warning !== null) {
                throw new TrustException(sprintf('a certificate of %d bytes could not be parsed: %s', strlen($der), $warning));
            }
        }
        if ($parsed === false || ! is_array($parsed['subject'] ?? null) || ! is_array($parsed['issuer'] ?? null)) {
            throw new TrustException(sprintf('a certificate of %d bytes could not be parsed', strlen($der)));
        }
        if ($key === null) {
            $details = self::withoutWarnings(static function () use ($handle): array|false {
                $public = openssl_pkey_get_public($handle);

                return $public === false ? false : openssl_pkey_get_details($public);
            }, $warning);
            if ($details === false || $warning !== null) {
                throw new TrustException(sprintf('the public key of a certificate of %d bytes could not be read', strlen($der)));
            }
            $key = [];
            foreach ($details as $field => $value) {
                $key[(string) $field] = $value;
            }
        }

        $this->subject = self::name($parsed['subject']);
        $this->issuer = self::name($parsed['issuer']);
        $extensions = is_array($parsed['extensions'] ?? null) ? $parsed['extensions'] : [];
        $this->isCa = is_string($extensions['basicConstraints'] ?? null) && str_contains($extensions['basicConstraints'], 'CA:TRUE');
        $this->pathLen = $this->isCa && is_string($extensions['basicConstraints'] ?? null) && preg_match('/pathlen:(\d+)/', $extensions['basicConstraints'], $m) === 1 ? (int) $m[1] : null;
        $this->version = (is_int($parsed['version'] ?? null) ? $parsed['version'] : 0) + 1;
        [$this->validFrom, $this->validTo] = self::validity($der);
        $this->x509 = CertificateExtensions::fromDer($der);
        $this->signatureAlgorithm = is_string($parsed['signatureTypeLN'] ?? null) ? $parsed['signatureTypeLN'] : '(unknown)';
        [$this->keyType, $this->keyBits, $this->curve] = self::keyFacts($key);
        $this->rsaExponent = $this->keyType === 'RSA' ? self::rsaExponent($key) : null;
        $this->extendedKeyUsage = is_string($extensions['extendedKeyUsage'] ?? null) ? self::ekuOids($extensions['extendedKeyUsage']) : null;
        $this->keyUsage = is_string($extensions['keyUsage'] ?? null) ? self::names($extensions['keyUsage']) : null;
        $this->hasAuthorityKeyIdentifier = array_key_exists('authorityKeyIdentifier', $extensions);
        $this->hasSubjectKeyIdentifier = array_key_exists('subjectKeyIdentifier', $extensions);
        $o = $this->subject['O'] ?? null;
        $this->organization = is_string($o) ? $o : null;
        $serialHex = is_string($parsed['serialNumberHex'] ?? null) ? $parsed['serialNumberHex'] : '0';
        if (Bytes::decimalOctets($serialHex) > Bytes::MAX_DECIMAL_OCTETS) {
            // SPEC-015 amendment 6: a resource bound, not a profile rule — c2patool reads longer serials
            throw new TrustException(sprintf('a certificate serial number of %d octets; this verifier reads at most %d (RFC 5280 allows 20)', Bytes::decimalOctets($serialHex), Bytes::MAX_DECIMAL_OCTETS));
        }
        $this->serialDecimal = self::hexToDecimal($serialHex);
        $this->serialHex = ltrim(strtolower($serialHex), '0') ?: '0';
        $this->serialPositive = $this->serialDecimal !== '0' && ! str_starts_with($this->serialDecimal, '-');
    }

    /**
     * A signature's x5chain as certificates, leaf first, built once per signature, which is
     * immutable: the checks ask for it several times (step 255). A WeakMap forgets it with
     * the signature; a fault is not kept.
     *
     * @return list<self>
     *
     * @throws TrustException when a certificate cannot be read
     */
    public static function chainOf(CoseSign1 $cose): array
    {
        /** @var \WeakMap<CoseSign1, list<self>>|null $built */
        static $built = null;
        $built ??= new \WeakMap;
        $known = $built[$cose] ?? null;
        if (is_array($known)) {
            /** @var list<self> $known only this method fills the map */
            return $known;
        }

        return $built[$cose] = array_map(static fn (CborBytes $c): self => self::fromDer($c->bytes), $cose->chain);
    }

    /**
     * tbsCertificate.validity (RFC 5280 §4.1.2.5) as UTC epochs, by Der::time(), not by
     * openssl_x509_parse()'s *_time_t (SPEC-044): a fraction is dropped, a time that is not DER
     * is a TrustException.
     *
     * @return array{int, int}
     */
    private static function validity(string $der): array
    {
        try {
            // TBSCertificate ::= SEQUENCE { [0] version OPTIONAL, serialNumber, signature, issuer, validity, … }
            $tbs = (new DerReader)->read($der)->element(0);
            $validity = $tbs->element($tbs->element(0)->is(TagClass::ContextSpecific, 0) ? 4 : 3);

            return [$validity->element(0)->time(), $validity->element(1)->time()];
        } catch (Asn1Exception $e) {
            throw new TrustException(sprintf('the validity of a certificate of %d bytes could not be read: %s', strlen($der), $e->getMessage()));
        }
    }

    public static function fromDer(string $der): self
    {
        return new self($der);
    }

    /**
     * The seam for tests: the DER (for signedBy) with parse data as given.
     *
     * @param  array<string, mixed>  $parsed
     * @param  array<string, mixed>  $key
     */
    public static function fromParsed(string $der, array $parsed, array $key): self
    {
        return new self($der, $parsed, $key);
    }

    /** Is this certificate's signature made by $issuer's key? openssl_x509_verify(): 1 yes, 0 no, -1 error — only 1 counts. */
    public function signedBy(self $issuer): bool
    {
        return self::withoutWarnings(function () use ($issuer): bool {
            $key = openssl_pkey_get_public($issuer->handle);

            return $key !== false && openssl_x509_verify($this->handle, $key) === 1;
        }, $warning);
    }

    /**
     * $call with PHP's warnings caught rather than printed (SPEC-043 AC4: a warning on standard output
     * breaks the JSON report); the first one is handed back in $warning, OpenSSL's queue is left as is.
     *
     * @template T
     *
     * @param  callable(): T  $call
     *
     * @param-out  string|null  $warning
     *
     * @return T
     */
    private static function withoutWarnings(callable $call, ?string &$warning = null): mixed
    {
        $warning = null;
        set_error_handler(static function (int $severity, string $message) use (&$warning): bool {
            $warning ??= preg_replace('/^openssl_[a-z0-9_]+\(\): /', '', $message);

            return true;
        });
        try {
            return $call();
        } finally {
            restore_error_handler();
        }
    }

    public function sameAs(self $other): bool
    {
        return hash_equals($this->der, $other->der);
    }

    /**
     * The EKUs as OpenSSL named them, for messages.
     *
     * @return list<string>
     */
    public function extendedKeyUsageNames(): array
    {
        $names = array_flip(self::EKU_NAMES);

        return array_map(static fn (string $oid): string => $names[$oid] ?? $oid, $this->extendedKeyUsage ?? []);
    }

    public function subjectCn(): string
    {
        $cn = $this->subject['CN'] ?? null;

        return is_string($cn) ? $cn : '(no CN)';
    }

    public function issuerCn(): string
    {
        $cn = $this->issuer['CN'] ?? null;

        return is_string($cn) ? $cn : '(no CN)';
    }

    public static function pem(string $der): string
    {
        return "-----BEGIN CERTIFICATE-----\n".chunk_split(base64_encode($der), 64, "\n")."-----END CERTIFICATE-----\n";
    }

    /**
     * A distinguished name as OpenSSL renders it, its keys as strings.
     *
     * @param  array<mixed, mixed>  $name
     * @return array<string, mixed>
     */
    private static function name(array $name): array
    {
        $typed = [];
        foreach ($name as $attribute => $value) {
            $typed[(string) $attribute] = $value;
        }

        return $typed;
    }

    /**
     * The exponent from the key's own subjectPublicKeyInfo, which openssl_pkey_get_details() hands back
     * as `key` for every key type, the id-RSASSA-PSS ones it gives no RSA details for included
     * (SPEC-049 amendment 3).
     *
     * @param  array<string, mixed>  $key
     */
    private static function rsaExponent(array $key): ?string
    {
        if (! is_string($key['key'] ?? null)) {
            return null;
        }
        $spki = base64_decode(preg_replace('/-----[^-]+-----|\s/', '', $key['key']) ?? '', true);

        return $spki === false ? null : RsaExponent::fromSubjectPublicKeyInfo($spki);
    }

    /** 'ML-DSA-44' / '-65' / '-87' when the SubjectPublicKeyInfo's algorithm is id-ml-dsa-* (RFC 9881 §3), else null. */
    private static function mlDsaKeyType(string $spki): ?string
    {
        try {
            $oid = (new DerReader)->read($spki)->element(0)->element(0)->oid();
        } catch (Asn1Exception) {
            return null;
        }
        $set = PublicKey::ML_DSA[$oid][0] ?? null;

        return $set === null ? null : 'ML-DSA-'.$set;
    }

    /**
     * @param  array<string, mixed>  $key
     * @return array{0: string, 1: int, 2: ?string}
     */
    private static function keyFacts(array $key): array
    {
        $bits = is_int($key['bits'] ?? null) ? $key['bits'] : 0;
        if (($key['type'] ?? null) === OPENSSL_KEYTYPE_EC || is_array($key['ec'] ?? null)) {
            $ec = is_array($key['ec'] ?? null) ? $key['ec'] : [];
            $curve = $ec['curve_name'] ?? null;

            return ['EC', $bits, is_string($curve) ? $curve : null];
        }
        if (($key['type'] ?? null) === OPENSSL_KEYTYPE_RSA || is_array($key['rsa'] ?? null)) {
            return ['RSA', $bits, null];
        }
        // The algorithm OID in the public key's DER says what the key is where PHP's own type does
        // not: an RSASSA-PSS key (1.2.840.113549.1.1.10) is type -1 on every version, and an Ed25519
        // key (1.3.101.112) has no `ed25519` details before PHP 8.4 — measured on 8.3, where every
        // Ed25519-signed file was `signingCredential.invalid` ("key of type other") until this read
        // it from the DER instead (SPEC-015 amendment 5). PHP 8.4 and later do report `ed25519`
        // details, and the branch that read them is gone (step 65b): mutation testing showed no test
        // can tell the two apart, because this OID read answers identically on every version. One
        // path for one question; CI on 8.4 is what proves it, since that is where the details exist.
        if (is_string($key['key'] ?? null)) {
            $spki = base64_decode(preg_replace('/-----[^-]+-----|\s/', '', $key['key']) ?? '', true);
            // SPEC-092: an ML-DSA key by its OID, read as the AlgorithmIdentifier's field (as PublicKey reads it)
            $mlDsa = $spki === false ? null : self::mlDsaKeyType($spki);
            if ($mlDsa !== null) {
                return [$mlDsa, $bits, null];
            }
            if ($spki !== false && str_contains(substr($spki, 0, 32), "\x06\x03\x2b\x65\x70")) {
                return ['Ed25519', $bits === 0 ? 256 : $bits, null];
            }
            if ($spki !== false && (str_contains($spki, "\x06\x09\x2a\x86\x48\x86\xf7\x0d\x01\x01\x0a") || str_contains($spki, "\x06\x09\x2a\x86\x48\x86\xf7\x0d\x01\x01\x01"))) {
                return ['RSA', $bits, null];
            }
        }

        return ['other', $bits, null];
    }

    /** @return list<string> */
    private static function names(string $list): array
    {
        return array_values(array_filter(array_map(trim(...), explode(',', $list)), static fn (string $n): bool => $n !== ''));
    }

    /** @return list<string> */
    private static function ekuOids(string $list): array
    {
        return array_map(static fn (string $name): string => self::EKU_NAMES[$name] ?? $name, self::names($list));
    }

    /** Base 16 → base 10 on strings (SPEC-015); the routine lives in Support\Bytes since SPEC-016 shares it. */
    public static function hexToDecimal(string $hex): string
    {
        return Bytes::hexToDecimal($hex);
    }

    private static function opensslError(): string
    {
        $last = '';
        while (($message = openssl_error_string()) !== false) {
            $last = $message;
        }

        return $last === '' ? 'OpenSSL gave no reason' : $last;
    }
}
