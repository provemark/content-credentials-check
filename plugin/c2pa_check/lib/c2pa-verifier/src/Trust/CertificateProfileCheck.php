<?php

declare(strict_types=1);

namespace Provemark\C2paVerifier\Trust;

use Provemark\C2paVerifier\Cose\CoseException;
use Provemark\C2paVerifier\Cose\CoseSign1;
use Provemark\C2paVerifier\Manifest\Manifest;
use Provemark\C2paVerifier\Report\StatusCode;
use Provemark\C2paVerifier\Report\ValidationStatus;

/**
 * The certificate profile as a list of statuses (SPEC-015; C2PA 2.4 §14.5):
 * is the leaf of the x5chain a C2PA signing certificate? End-entity, v3,
 * within its validity at the signing time (now, until M6 hands over the
 * timestamp), an allowed signature algorithm and key, a KeyUsage that
 * permits signing, an ExtendedKeyUsage from the accepted list — the
 * built-in six plus what the settings add, never fewer (ADR-0003) — and an
 * AuthorityKeyIdentifier. Every fault is its own signingCredential.invalid;
 * validity is signingCredential.expired, as c2pa-rs names it (a code of
 * the C2PA 1.0–2.1 tables; 2.4 says claimSignature.outsideValidity). The
 * rules are c2pa-rs's certificate_profile.rs, read to the end in step 33,
 * on what ext-openssl reports, and, from the certificate's own DER, no
 * critical extension it does not process (SPEC-046).
 *
 * @internal SPEC-025: not part of the public API. It may change, move or be
 * removed in any release; the contract is the nine classes named in the README.
 */
final readonly class CertificateProfileCheck
{
    /** c2pa-rs's valid_eku_oids.cfg: emailProtection, documentSigning, timeStamping, OCSPSigning, MS C2PA Signing, C2PA Signing. */
    public const BUILT_IN_EKUS = ['1.3.6.1.5.5.7.3.4', '1.3.6.1.5.5.7.3.36', '1.3.6.1.5.5.7.3.8', '1.3.6.1.5.5.7.3.9', '1.3.6.1.4.1.311.76.59.1.9', '1.3.6.1.4.1.62558.2.1'];

    public const SIGNATURE_ALGORITHMS = ['sha256WithRSAEncryption', 'sha384WithRSAEncryption', 'sha512WithRSAEncryption', 'ecdsa-with-SHA256', 'ecdsa-with-SHA384', 'ecdsa-with-SHA512', 'ED25519', 'rsassaPss'];

    /** SPEC-092: C2PA 2.5 §13.5.1.1's ML-DSA signature algorithms, by OpenSSL's long name; accepted only with ML-DSA on. */
    public const ML_DSA_SIGNATURE_ALGORITHMS = ['ML-DSA-44', 'ML-DSA-65', 'ML-DSA-87'];

    public const CURVES = ['prime256v1', 'secp384r1', 'secp521r1'];

    private const EKU_TIME_STAMPING = '1.3.6.1.5.5.7.3.8';

    private const EKU_OCSP_SIGNING = '1.3.6.1.5.5.7.3.9';

    /** @param  bool  $mlDsa  SPEC-092: accept ML-DSA keys and ML-DSA certificate signatures */
    public function __construct(
        public bool $mlDsa = false,
    ) {}

    /** The same check with ML-DSA on (SPEC-092). */
    public function withMlDsa(): self
    {
        return new self(true);
    }

    /**
     * The certificate signature algorithms this profile accepts: SIGNATURE_ALGORITHMS, and with ML-DSA on its three.
     *
     * @return list<string>
     */
    public static function signatureAlgorithms(bool $mlDsa): array
    {
        return $mlDsa ? [...self::SIGNATURE_ALGORITHMS, ...self::ML_DSA_SIGNATURE_ALGORITHMS] : self::SIGNATURE_ALGORITHMS;
    }

    /**
     * @param  int|null  $at  the epoch to judge validity at — a trusted timestamp's time (SPEC-017); null = now
     * @param  string|null  $reason  why $at is what it is, for the `.expired` message ("no timestamp", "the timestamp's TSA is not trusted", …)
     * @param  string|null  $timeName  what $at is, for the same message, where it is neither now nor a timestamp's (SPEC-073)
     * @return list<ValidationStatus>
     */
    public function check(Manifest $manifest, ?TrustSettings $settings = null, ?int $at = null, ?string $reason = null, ?string $timeName = null): array
    {
        $url = sprintf('self#jumbf=/c2pa/%s/c2pa.signature', $manifest->label);
        try {
            $certificates = Certificate::chainOf(CoseSign1::ofManifest($manifest));   // built once per signature (step 255)
            if ($certificates === []) {
                return [new ValidationStatus(StatusCode::SigningCredentialInvalid, $url, 'x5chain holds no certificate')];
            }
            $leaf = $certificates[0];
        } catch (CoseException $e) {
            return [new ValidationStatus($e->status, $url, $e->getMessage())];
        } catch (TrustException $e) {
            return [new ValidationStatus(StatusCode::SigningCredentialInvalid, $url, sprintf('the signing certificate could not be read: %s', $e->getMessage()))];
        }

        return $this->checkLeaf($leaf, $settings, $at, $url, $this->acceptedEkus($certificates, $settings, $at), $reason, timeName: $timeName);
    }

    /**
     * The EKUs accepted for this chain: the built-in list, the top-level
     * `trust_config`, and the `trust_config` of every "manifest" entry the
     * chain reaches — never another entry's (C2PA 2.4 §14.4.1; SPEC-031 AC8). Reached as the trust
     * check reaches it: at $at, with the entry's dates (SPEC-079 amendment 2).
     *
     * @param  non-empty-list<Certificate>  $chain
     * @param  int|null  $at  null = now
     * @return list<string>
     */
    public function acceptedEkus(array $chain, ?TrustSettings $settings, ?int $at = null): array
    {
        $accepted = [...self::BUILT_IN_EKUS, ...($settings === null ? [] : $settings->trustConfig)];
        foreach ($settings === null ? [] : $settings->anchorSets as $set) {
            if ($set->kind !== TrustAnchorSet::MANIFEST || $set->trustConfig === []) {
                continue;
            }
            if (ChainCheck::reaches($chain, $set, $at)) {
                $accepted = [...$accepted, ...$set->trustConfig];
            }
        }

        return array_values(array_unique($accepted));
    }

    /**
     * The profile on one certificate — the seam for the rules no re-signed file can show (SPEC-015 AC4, AC6).
     *
     * @param  list<string>|null  $ekus  non-null replaces the accepted EKU list (built-in + trust_config) — SPEC-017: a TSA needs timeStamping alone
     * @param  string|null  $reason  why $at is what it is, for the `.expired` message
     * @param  bool  $manifestSigner  false for a TSA: §14.5.1.1 asks digitalSignature of a manifest signer only
     * @param  string|null  $timeName  what $at is, where it is neither now nor a timestamp's (SPEC-073)
     * @return list<ValidationStatus>
     */
    public function checkLeaf(Certificate $leaf, ?TrustSettings $settings, ?int $at, string $url, ?array $ekus = null, ?string $reason = null, bool $manifestSigner = true, ?string $timeName = null): array
    {
        $faults = [];
        $invalid = static fn (string $reason): ValidationStatus => new ValidationStatus(StatusCode::SigningCredentialInvalid, $url, 'signing certificate invalid: '.$reason);

        // 1. an end-entity
        if ($leaf->isCa) {
            $faults[] = $invalid(sprintf('%s is a CA certificate (basicConstraints CA:TRUE); a C2PA signing certificate is an end-entity', $leaf->subjectCn()));
        }
        // 2. X.509 v3
        if ($leaf->version !== 3) {
            $faults[] = $invalid(sprintf('X.509 version %d; a C2PA signing certificate is version 3', $leaf->version));
        }
        if (! $leaf->serialPositive) {
            // SPEC-015 amendment 7: stricter than c2patool, which reads such a serial; the DER reader refuses it (an OCSP CertID)
            $faults[] = $invalid(sprintf('serial number %s is not a positive integer (RFC 5280 §4.1.2.2)', $leaf->serialDecimal));
        }
        // 3. validity at the signing time: a trusted timestamp's time, else now (C2PA 2.4 §15.8.2; SPEC-017)
        $time = $at ?? time();
        if ($time < $leaf->validFrom || $time > $leaf->validTo) {
            $faults[] = new ValidationStatus(StatusCode::SigningCredentialExpired, $url, sprintf(
                'signing certificate %s at %s: valid from %s to %s, checked at %s (%s)',
                $time < $leaf->validFrom ? 'not yet valid' : 'expired',
                gmdate('Y-m-d\TH:i:s\Z', $time),
                gmdate('Y-m-d\TH:i:s\Z', $leaf->validFrom),
                gmdate('Y-m-d\TH:i:s\Z', $leaf->validTo),
                $timeName ?? ($at === null ? 'now' : "the timestamp's time"),
                $reason ?? ($at === null ? 'no timestamp' : 'from a trusted timestamp'),
            ));
        }
        // 4. the signature algorithm
        if (! in_array($leaf->signatureAlgorithm, self::signatureAlgorithms($this->mlDsa), true)) {
            $faults[] = $invalid(sprintf('signature algorithm %s is not one of %s (C2PA 2.4 §14.5)', $leaf->signatureAlgorithm, implode(', ', self::signatureAlgorithms($this->mlDsa))));
        }
        // … and RSASSA-PSS by its hash: over SHA-1 or MD5, explicit or by default, it is weak (SPEC-048)
        if ($leaf->signatureAlgorithm === 'rsassaPss' && $leaf->x509->weakHash() !== null) {
            $faults[] = $invalid(sprintf('the signature is %s (C2PA 2.4 §14.5 allows SHA-256, SHA-384 and SHA-512; RFC 4055 makes SHA-1 the default)', $leaf->x509->weakHash()));
        }
        // 5. the key
        // SPEC-015 amendment 9: no unique IDs (C2PA 2.4 §14.5.1.1, RFC 5280 §4.1.2.8), as c2pa-rs refuses them
        foreach ($leaf->x509->uniqueIds as $field) {
            $faults[] = $invalid(sprintf('the tbsCertificate carries %s, which C2PA 2.4 §14.5.1.1 does not allow', $field));
        }
        // SPEC-015 amendment 8: the RSASSA-PSS hash and its MGF1, and the two copies of the algorithm agreeing
        $faults = [...$faults, ...array_map($invalid, $leaf->x509->algorithmFaults())];
        // SPEC-015 amendment 11: id-Ed25519 without parameters (RFC 8410 §3), on the manifest signer only, as c2pa-rs
        if ($manifestSigner && $leaf->x509->ed25519Parameters) {
            $faults[] = $invalid('the signature is id-Ed25519 with parameters, which RFC 8410 §3 says must be absent (C2PA 2.4 §14.5.1.1)');
        }
        $faults = [...$faults, ...array_map($invalid, $this->keyFaults($leaf))];
        // 6. KeyUsage: digitalSignature asserted (C2PA 2.4 §14.5.1.1; SPEC-015 amendment 10, stricter than c2pa-rs,
        // which also takes Non Repudiation alone), and never beside Certificate Sign on an end-entity
        if ($leaf->keyUsage === null) {
            $faults[] = $invalid('no KeyUsage extension; a C2PA signing certificate carries one with digitalSignature');
        } else {
            $digital = in_array('Digital Signature', $leaf->keyUsage, true);
            $certSign = in_array('Certificate Sign', $leaf->keyUsage, true);
            if ($digital && $certSign && ! $leaf->isCa) {
                $faults[] = $invalid('KeyUsage carries Digital Signature together with Certificate Sign on an end-entity certificate');
            } elseif ($manifestSigner && ! $digital) {
                $faults[] = $invalid(sprintf('KeyUsage (%s) does not assert Digital Signature, which C2PA 2.4 §14.5.1.1 requires of a certificate that signs C2PA manifests', implode(', ', $leaf->keyUsage)));
            } elseif (! $digital && ! $certSign && ! in_array('Non Repudiation', $leaf->keyUsage, true)) {
                $faults[] = $invalid(sprintf('KeyUsage (%s) permits no signing: neither Digital Signature nor Non Repudiation', implode(', ', $leaf->keyUsage)));
            }
        }
        // 7. ExtendedKeyUsage
        $faults = [...$faults, ...array_map($invalid, $this->ekuFaults($leaf, $settings, $ekus))];
        // 8. AuthorityKeyIdentifier
        if (! $leaf->hasAuthorityKeyIdentifier) {
            $faults[] = $invalid('no AuthorityKeyIdentifier extension');
        }
        // 9. no critical extension this verifier does not process (SPEC-046; RFC 5280 §4.2), as c2pa-rs's profile
        foreach ($leaf->x509->unknownCritical() as $oid) {
            $faults[] = $invalid(sprintf('the critical extension %s is not one this verifier processes (RFC 5280 §4.2)', $oid));
        }

        return $faults;
    }

    /** @return list<string> */
    private function keyFaults(Certificate $leaf): array
    {
        return match ($leaf->keyType) {
            'EC' => in_array($leaf->curve, self::CURVES, true) ? [] : [sprintf('EC key on %s; C2PA 2.4 §14.5 allows %s', $leaf->curve ?? '(unknown curve)', implode(', ', self::CURVES))],
            // the modulus by C2PA 2.4 §14.5, and the exponent, which §14.5 leaves open, by RFC 8017 §3.1 (SPEC-049)
            'RSA' => array_values(array_filter([
                $leaf->keyBits >= 2048 ? null : sprintf('RSA key of %d bits; C2PA 2.4 §14.5 requires at least 2048', $leaf->keyBits),
                RsaExponent::fault($leaf->rsaExponent),
            ], is_string(...))),
            'Ed25519' => [],
            // SPEC-092: C2PA 2.5 §13.5.1.1, with ML-DSA on; the key's own form is PublicKey's (AC6)
            'ML-DSA-44', 'ML-DSA-65', 'ML-DSA-87' => $this->mlDsa ? [] : [sprintf('key of type %s; ML-DSA (C2PA 2.5) is accepted only when turned on (SPEC-092)', $leaf->keyType)],
            default => [sprintf('key of type %s (%d bits); C2PA 2.4 §14.5 allows EC on P-256/384/521, RSA of 2048 bits or more, Ed25519', $leaf->keyType, $leaf->keyBits)],
        };
    }

    /**
     * @param  list<string>|null  $override  the accepted list when given (SPEC-017: the TSA's)
     * @return list<string>
     */
    private function ekuFaults(Certificate $leaf, ?TrustSettings $settings, ?array $override = null): array
    {
        $ekus = $leaf->extendedKeyUsage;
        if ($ekus === null) {
            return $leaf->isCa ? [] : ['no ExtendedKeyUsage extension on an end-entity certificate'];
        }
        if (in_array(Certificate::EKU_ANY, $ekus, true)) {
            return ['ExtendedKeyUsage carries anyExtendedKeyUsage, which C2PA 2.4 §14.5 forbids'];
        }
        $accepted = $override ?? [...self::BUILT_IN_EKUS, ...($settings === null ? [] : $settings->trustConfig)];
        if (array_intersect($ekus, $accepted) === []) {
            return [sprintf('ExtendedKeyUsage (%s) holds none of the accepted values (%s)', implode(', ', $leaf->extendedKeyUsageNames()), implode(', ', $accepted))];
        }
        $timeStamping = in_array(self::EKU_TIME_STAMPING, $ekus, true);
        $ocsp = in_array(self::EKU_OCSP_SIGNING, $ekus, true);
        if ($timeStamping && $ocsp) {
            return ['ExtendedKeyUsage carries both OCSP Signing and Time Stamping'];
        }
        if ($timeStamping || $ocsp) {
            $others = array_values(array_filter($ekus, static fn (string $oid): bool => $oid !== self::EKU_TIME_STAMPING && $oid !== self::EKU_OCSP_SIGNING));
            if ($others !== []) {
                return [sprintf('ExtendedKeyUsage combines %s with %s; a time-stamping or OCSP certificate carries nothing else', $timeStamping ? 'Time Stamping' : 'OCSP Signing', implode(', ', $leaf->extendedKeyUsageNames()))];
            }
        }

        return [];
    }
}
