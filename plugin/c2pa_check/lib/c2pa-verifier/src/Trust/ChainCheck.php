<?php

declare(strict_types=1);

namespace Provemark\C2paVerifier\Trust;

use Provemark\C2paVerifier\Cose\CoseException;
use Provemark\C2paVerifier\Cose\CoseSign1;
use Provemark\C2paVerifier\Manifest\Manifest;
use Provemark\C2paVerifier\Report\StatusCode;
use Provemark\C2paVerifier\Report\ValidationStatus;

/**
 * The trust check as a list of statuses (SPEC-014; C2PA 2.4 §14.4.1,
 * §15.7): the leaf certificate of the COSE x5chain is trusted when its
 * SHA-256 is on the allowed list, or when the chain walks — issuer name
 * matching and openssl_x509_verify() on every link — to a certificate that
 * is an anchor or is signed by one (c2pa-rs's PARTIAL_CHAIN). Everything
 * else is signingCredential.untrusted with the step that failed. Never by
 * name alone: two of the test roots share one subject and differ in key.
 *
 * @internal SPEC-025: not part of the public API. It may change, move or be
 * removed in any release; the contract is the nine classes named in the README.
 */
final readonly class ChainCheck
{
    private const EKU_TIME_STAMPING = '1.3.6.1.5.5.7.3.8';

    /** @param  bool  $mlDsa  SPEC-092: certificates above the leaf may be signed with, and hold, ML-DSA */
    public function __construct(
        public bool $mlDsa = false,
    ) {}

    /** The same check with ML-DSA on (SPEC-092). */
    public function withMlDsa(): self
    {
        return new self(true);
    }

    /** @return list<ValidationStatus> */
    public function check(Manifest $manifest, TrustSettings $settings, ?int $at = null): array
    {
        return $this->checkWithAnchor($manifest, $settings, $at)[0];
    }

    /**
     * The trust check and, when it trusted the signer, what made it so (SPEC-082): handed out by the
     * walk itself, so that the evidence cannot drift from the verdict.
     *
     * @return array{0: list<ValidationStatus>, 1: AnchorEvidence|null, 2: Certificate|null}
     */
    public function checkWithAnchor(Manifest $manifest, TrustSettings $settings, ?int $at = null, ?RevocationSource $source = null): array
    {
        if (! $settings->verifyTrust) {
            return [[], null, null];
        }
        $url = sprintf('self#jumbf=/c2pa/%s/c2pa.signature', $manifest->label);

        try {
            $cose = CoseSign1::ofManifest($manifest);
            $chain = Certificate::chainOf($cose);   // built once per signature (step 255)
        } catch (CoseException $e) {
            return [[new ValidationStatus($e->status, $url, $e->getMessage())], null, null];
        } catch (TrustException $e) {
            return [[new ValidationStatus(StatusCode::SigningCredentialInvalid, $url, sprintf('a certificate in x5chain could not be read: %s', $e->getMessage()))], null, null];
        }
        if ($chain === []) {
            return [[new ValidationStatus(StatusCode::SigningCredentialInvalid, $url, 'x5chain holds no certificate')], null, null];
        }

        [$statuses, $anchor, $issuer] = $this->walk($chain, $settings, $url, $at, $cose->unprotected, $source);
        [$statuses, $anchor, $issuer] = $this->timeStampingSigner($chain, $settings, $url, $at, $statuses, $anchor, $issuer, $cose->unprotected, $source);
        $note = self::kindNote($settings, TrustAnchorSet::MANIFEST, $chain, $at);
        if ($note === '') {
            return [$statuses, $anchor, $issuer];
        }

        // an untrusted signer, with entries of another kind configured: say they were not used, and why (SPEC-031 AC6)
        return [array_map(static fn (ValidationStatus $s): ValidationStatus => $s->code === StatusCode::SigningCredentialUntrusted
            ? new ValidationStatus($s->code, $s->url, $s->explanation.$note)
            : $s, $statuses), $anchor, $issuer];
    }

    /**
     * A signer whose only EKU is Time Stamping is trusted only by what vouches for signers alone
     * (SPEC-031 amendment 3): a "manifest" entry or an allowed list, never the legacy
     * `trust_anchors`, which anchor signers and time-stamping authorities alike. Otherwise whoever
     * holds a TSA key under such a list signs manifests that come out Trusted, as c2pa-rs allows.
     * Time Stamping beside another EKU is already a profile fault (SPEC-015), so it is left alone.
     *
     * @param  non-empty-list<Certificate>  $chain
     *                                              The second walk checks the CAs of its own path as the first does: a stapled response about one (SPEC-066
     *                                              amendment 3), then the caller's source (SPEC-087 amendment 1); its outcome is the one kept.
     * @param  list<ValidationStatus>  $statuses  the outcome under the whole settings
     * @param  array<int|string, mixed>  $unprotected
     * @return array{0: list<ValidationStatus>, 1: AnchorEvidence|null, 2: Certificate|null}
     */
    private function timeStampingSigner(array $chain, TrustSettings $settings, string $url, ?int $at, array $statuses, ?AnchorEvidence $anchor, ?Certificate $issuer, array $unprotected, ?RevocationSource $source): array
    {
        // the set of purposes, each counted once: a certificate may write one twice (SPEC-031 amendment 5)
        if ($anchor === null || $settings->trustAnchors === [] || array_values(array_unique($chain[0]->extendedKeyUsage ?? [])) !== [self::EKU_TIME_STAMPING]) {
            return [$statuses, $anchor, $issuer];
        }
        $signersOnly = new TrustSettings([], $settings->allowedList, $settings->trustConfig, $settings->verifyTrust, $settings->anchorSets);
        [$without, $anchor, $issuer] = $this->walk($chain, $signersOnly, $url, $at, $unprotected, $source);
        if ($anchor !== null) {   // the walk hands out an anchor exactly when it trusts
            return [$without, $anchor, $issuer];
        }

        return [[new ValidationStatus(StatusCode::SigningCredentialUntrusted, $url, sprintf('signing certificate untrusted: %s carries only the Time Stamping EKU and reaches only the legacy trust_anchors, which anchor time-stamping authorities as well as signers; a "manifest" entry of trust.anchors or the allowed list must vouch for it as a signer; without the legacy anchors: %s', $chain[0]->subjectCn(), preg_replace('/^signing certificate untrusted: /', '', $without[0]->explanation ?? '') ?? ''))], null, null];
    }

    /**
     * The allowed list, then the walk, on a chain given as certificates, leaf
     * first — the seam SPEC-017 uses for a TSA's certificates (SPEC-014
     * amendment 2). `verify_trust` is the caller's to honour.
     *
     * Every certificate that issues another in the walk must be allowed to
     * (SPEC-014 amendment 4) and valid at the time the leaf is judged
     * (amendments 4 and 5): an x5chain intermediate and an anchor alike.
     * $at is that time (a trusted timestamp's genTime), or null for now.
     *
     * @param  non-empty-list<Certificate>  $chain
     * @param  array<int|string, mixed>  $unprotected  the signature's unprotected header, for stapled responses about a CA (SPEC-066)
     * @return list<ValidationStatus>
     */
    public function checkCertificates(array $chain, TrustSettings $settings, string $url, ?int $at = null, array $unprotected = []): array
    {
        return $this->walk($chain, $settings, $url, $at, $unprotected)[0];
    }

    /**
     * checkCertificates(), and what made a trusted outcome trusted (SPEC-082): the anchor reached, or the
     * leaf on the allowed list, with the list that made it count; and the certificate the walk verified as the
     * leaf's issuer, which a revocation source is told about (SPEC-086 amendment 2). Null for every other outcome.
     *
     * With a revocation source (SPEC-087), each CA of the path found is asked about after the stored responses.
     *
     * @param  non-empty-list<Certificate>  $chain
     * @param  array<int|string, mixed>  $unprotected
     * @return array{0: list<ValidationStatus>, 1: AnchorEvidence|null, 2: Certificate|null}
     */
    public function walk(array $chain, TrustSettings $settings, string $url, ?int $at = null, array $unprotected = [], ?RevocationSource $source = null): array
    {
        $leaf = $chain[0];

        // the allowed list first: a listed end-entity certificate needs no chain (c2pa-rs: EndEntity)
        $anchors = self::anchorsOf($settings);
        foreach (self::allowedListOf($settings) as $allowed) {
            if (hash_equals($allowed->sha256, $leaf->sha256)) {
                return [[new ValidationStatus(StatusCode::SigningCredentialTrusted, $url, sprintf('signing certificate trusted: %s is on the allowed list (sha256 %s)', $leaf->subjectCn(), bin2hex($leaf->sha256)))], new AnchorEvidence(AnchorEvidence::ALLOWED_LIST, bin2hex($leaf->sha256), 0, self::allowingList($settings, $leaf), null, null), self::provenIssuer($chain)];
            }
        }
        if ($anchors === []) {
            return [[new ValidationStatus(StatusCode::SigningCredentialUntrusted, $url, sprintf('signing certificate untrusted: %s is not on the allowed list and no trust anchors are configured', $leaf->subjectCn()))], null, null];
        }

        // the walk, from the leaf, through the chain the signer supplied
        $at ??= time();
        $current = $leaf;
        $anchorFault = null;
        foreach ($chain as $depth => $_) {
            foreach ($anchors as $anchor) {
                // depth = links walked from the leaf to the anchor: the leaf itself an anchor is 0, the leaf signed by one is 1
                if ($current->sameAs($anchor)) {
                    $path = array_reverse(array_slice($chain, 0, $depth + 1));
                    $fault = self::listedFault($settings, $anchor, $at) ?? self::pathFault($path, $this->mlDsa) ?? (new OcspCheck)->revokedCa($unprotected, $path, $at) ?? (new OcspCheck)->fetchedCaRevocation($source, $path, $at);
                    if ($fault !== null) {
                        return [[new ValidationStatus(StatusCode::SigningCredentialUntrusted, $url, sprintf('signing certificate untrusted: %s', $fault))], null, null];
                    }

                    return [[new ValidationStatus(StatusCode::SigningCredentialTrusted, $url, sprintf('signing certificate trusted: %s is itself a trust anchor (depth %d)', $current->subjectCn(), $depth))], self::reached($settings, $anchor, $depth, $at), $depth >= 1 ? $chain[1] : self::provenIssuer($chain)];
                }
                if ($current->issuer === $anchor->subject && $current->signedBy($anchor)) {
                    // the anchor issued $current: $depth intermediates lie between it and the leaf
                    $fault = self::issuerFault($anchor, $current, $depth, $at, 'trust anchor') ?? self::listedFault($settings, $anchor, $at);
                    if ($fault !== null) {
                        $anchorFault ??= $fault;

                        continue;
                    }
                    // the path, then a stapled OCSP response about a CA of it (SPEC-066), then the caller's source (SPEC-087)
                    $path = [$anchor, ...array_reverse(array_slice($chain, 0, $depth + 1))];
                    $fault = self::pathFault($path, $this->mlDsa) ?? (new OcspCheck)->revokedCa($unprotected, $path, $at) ?? (new OcspCheck)->fetchedCaRevocation($source, $path, $at);
                    if ($fault !== null) {
                        return [[new ValidationStatus(StatusCode::SigningCredentialUntrusted, $url, sprintf('signing certificate untrusted: %s', $fault))], null, null];
                    }

                    return [[new ValidationStatus(StatusCode::SigningCredentialTrusted, $url, sprintf('signing certificate trusted: the chain reaches the trust anchor %s at depth %d (%s)', $anchor->subjectCn(), $depth + 1, implode(' → ', [...array_map(static fn (Certificate $c): string => $c->subjectCn(), array_slice($chain, 0, $depth + 1)), $anchor->subjectCn()])))], self::reached($settings, $anchor, $depth + 1, $at), $depth === 0 ? $anchor : $chain[1]];
                }
            }
            $next = $chain[$depth + 1] ?? null;
            if ($next === null) {
                if ($anchorFault !== null) {
                    return [[new ValidationStatus(StatusCode::SigningCredentialUntrusted, $url, sprintf('signing certificate untrusted: %s', $anchorFault))], null, null];
                }
                $nameMatch = $this->anchorWithSubject($settings, $current->issuer);

                return [[new ValidationStatus(StatusCode::SigningCredentialUntrusted, $url, $nameMatch === null
                    ? sprintf('signing certificate untrusted: the chain ends at %s (depth %d), issued by %s, which the chain does not carry and no trust anchor signs', $current->subjectCn(), $depth, $current->issuerCn())
                    : sprintf('signing certificate untrusted: the chain ends at %s (depth %d); a trust anchor carries the issuer name %s but its key did not make the signature — a name is not a proof', $current->subjectCn(), $depth, $current->issuerCn()),
                )], null, null];
            }
            if ($current->issuer !== $next->subject) {
                return [[new ValidationStatus(StatusCode::SigningCredentialUntrusted, $url, sprintf('signing certificate untrusted: %s (depth %d) is issued by %s, but the next certificate in x5chain is %s', $current->subjectCn(), $depth, $current->issuerCn(), $next->subjectCn()))], null, null];
            }
            if (! $current->signedBy($next)) {
                return [[new ValidationStatus(StatusCode::SigningCredentialUntrusted, $url, sprintf('signing certificate untrusted: the signature of %s (depth %d) does not verify under %s', $current->subjectCn(), $depth, $next->subjectCn()))], null, null];
            }
            $fault = self::issuerFault($next, $current, $depth, $at, 'intermediate');
            if ($fault !== null) {
                return [[new ValidationStatus(StatusCode::SigningCredentialUntrusted, $url, sprintf('signing certificate untrusted: %s', $fault))], null, null];
            }
            $current = $next;
        }

        return [[new ValidationStatus(StatusCode::SigningCredentialUntrusted, $url, sprintf('signing certificate untrusted: %d certificates walked, none an anchor or signed by one', count($chain)))], null, null];
    }

    /**
     * The certificate x5chain carries second, when it demonstrably issued the leaf: its subject is the leaf's
     * issuer and its key verifies the leaf's signature (SPEC-086 amendment 2, option b). For a leaf the walk
     * vouched for without a certificate above it — on the allowed list, or itself an anchor.
     *
     * @param  non-empty-list<Certificate>  $chain
     */
    private static function provenIssuer(array $chain): ?Certificate
    {
        $next = $chain[1] ?? null;

        return $next !== null && $chain[0]->issuer === $next->subject && $chain[0]->signedBy($next) ? $next : null;
    }

    /**
     * The anchors a signer's chain may reach: the legacy list and every
     * "manifest" entry's (SPEC-031 AC6).
     *
     * @return list<Certificate>
     */
    public static function anchorsOf(TrustSettings $settings): array
    {
        return [...$settings->trustAnchors, ...array_merge(...array_map(static fn (TrustAnchorSet $set): array => $set->kind === TrustAnchorSet::MANIFEST ? $set->anchors : [], $settings->anchorSets))];
    }

    /**
     * The end-entity certificates trusted without a chain: the legacy list
     * (reachable only through the constructor since SPEC-031) and every
     * "manifest" entry's.
     *
     * @return list<Certificate>
     */
    public static function allowedListOf(TrustSettings $settings): array
    {
        return [...$settings->allowedList, ...array_merge(...array_map(static fn (TrustAnchorSet $set): array => $set->allowedList, $settings->anchorSets))];
    }

    /**
     * The anchors a time-stamping authority's chain may reach: the legacy
     * list and every "tsa" entry's (C2PA 2.4 §14.4.2; SPEC-031 AC6).
     *
     * @return list<Certificate>
     */
    public static function tsaAnchorsOf(TrustSettings $settings): array
    {
        return [...$settings->trustAnchors, ...array_merge(...array_map(static fn (TrustAnchorSet $set): array => $set->kind === TrustAnchorSet::TSA ? $set->anchors : [], $settings->anchorSets))];
    }

    /**
     * A reached anchor as evidence (SPEC-082): the list that made it count and the stretch of its dates
     * that held $at, consulted in listedFault()'s order — the legacy list first (no identity, no dates),
     * then each "manifest" entry holding it, the first without dates for this anchor or with a stretch
     * around $at. Only called where listedFault() found none, so one of them answers.
     */
    private static function reached(TrustSettings $settings, Certificate $anchor, int $depth, int $at): AnchorEvidence
    {
        $hash = bin2hex($anchor->sha256);
        foreach ($settings->trustAnchors as $legacy) {
            if (hash_equals($legacy->sha256, $anchor->sha256)) {
                return new AnchorEvidence(AnchorEvidence::ANCHOR, $hash, $depth, null, null, null);
            }
        }
        foreach ($settings->anchorSets as $set) {
            if ($set->kind !== TrustAnchorSet::MANIFEST || array_filter($set->anchors, static fn (Certificate $a): bool => hash_equals($a->sha256, $anchor->sha256)) === []) {
                continue;
            }
            if (! array_key_exists($hash, $set->windows)) {
                return new AnchorEvidence(AnchorEvidence::ANCHOR, $hash, $depth, $set->identity, null, null);
            }
            foreach ($set->windows[$hash] as $window) {
                if ($at >= $window['from'] && ($window['until'] === null || $at < $window['until'])) {
                    return new AnchorEvidence(AnchorEvidence::ANCHOR, $hash, $depth, $set->identity, $window['from'] === PHP_INT_MIN ? null : $window['from'], $window['until']);
                }
            }
        }

        throw new \LogicException(sprintf('the anchor %s counted, but no list holds it at %d', $hash, $at));   // unreachable while listedFault() agrees
    }

    /** The list whose allowed list holds the leaf, in allowedListOf()'s order: the legacy one (null) first. */
    private static function allowingList(TrustSettings $settings, Certificate $leaf): ?TrustListIdentity
    {
        if (self::holds($settings->allowedList, $leaf)) {
            return null;
        }
        foreach ($settings->anchorSets as $set) {
            if (self::holds($set->allowedList, $leaf)) {
                return $set->identity;
            }
        }

        return null;
    }

    /** @param  list<Certificate>  $list */
    private static function holds(array $list, Certificate $certificate): bool
    {
        return array_filter($list, static fn (Certificate $c): bool => hash_equals($c->sha256, $certificate->sha256)) !== [];
    }

    /**
     * Why a reached anchor does not count at $at under its list's dates (C2PA 2.4 §14.4.1, §15.7;
     * SPEC-079), or null when it counts: an entry without dates (a PEM bundle, the legacy list), or a
     * dated entry with a trusted stretch around $at.
     */
    private static function listedFault(TrustSettings $settings, Certificate $anchor, int $at): ?string
    {
        foreach ($settings->trustAnchors as $legacy) {
            if (hash_equals($legacy->sha256, $anchor->sha256)) {
                return null;
            }
        }
        $hash = bin2hex($anchor->sha256);
        $dated = false;
        $stretches = [];
        $reason = null;
        foreach ($settings->anchorSets as $set) {
            if ($set->kind !== TrustAnchorSet::MANIFEST || array_filter($set->anchors, static fn (Certificate $a): bool => hash_equals($a->sha256, $anchor->sha256)) === []) {
                continue;
            }
            if (! array_key_exists($hash, $set->windows)) {
                return null;
            }
            foreach ($set->windows[$hash] as $window) {
                if ($at >= $window['from'] && ($window['until'] === null || $at < $window['until'])) {
                    return null;
                }
            }
            $dated = true;
            $stretches = [...$stretches, ...$set->windows[$hash]];
            $reason ??= $set->reasons[$hash] ?? null;
        }
        if (! $dated) {
            return null;
        }
        $when = static fn (int $t): string => gmdate('Y-m-d\TH:i:s\Z', $t);

        return sprintf(
            'the trust list does not trust the anchor %s at %s: %s (C2PA 2.4 §14.4.1)',
            $anchor->subjectCn(),
            $when($at),
            $reason ?? 'it is trusted '.implode(', and ', array_map(static fn (array $w): string => ($w['from'] === PHP_INT_MIN ? '' : 'from '.$when($w['from']).' ').($w['until'] === null ? 'on' : 'until '.$when($w['until'])), $stretches)).' and untrusted otherwise',
        );
    }

    /**
     * Whether the chain reaches one entry as the trust check would reach it: at $at, with the entry's
     * allowed list and its dates (SPEC-079 amendment 2), whatever the entry's kind.
     *
     * @param  non-empty-list<Certificate>  $chain  leaf first
     * @param  int|null  $at  null = now
     */
    public static function reaches(array $chain, TrustAnchorSet $set, ?int $at): bool
    {
        $alone = new TrustAnchorSet(TrustAnchorSet::MANIFEST, $set->anchors, $set->allowedList, windows: $set->windows, reasons: $set->reasons);
        $outcome = (new self)->checkCertificates($chain, new TrustSettings([], [], [], true, [$alone]), '', $at);

        return ($outcome[0] ?? null)?->code === StatusCode::SigningCredentialTrusted;
    }

    /**
     * For an untrusted outcome: a sentence naming the entries of another
     * kind that this chain *would* have reached, which were deliberately not
     * used — or '' when no such entry exists (SPEC-031 AC6).
     *
     * @param  non-empty-list<Certificate>  $chain  leaf first
     * @param  int|null  $at  the time the trust check used; null = now
     */
    public static function kindNote(TrustSettings $settings, string $kind, array $chain, ?int $at = null): string
    {
        $reached = [];
        foreach ($settings->anchorSets as $i => $set) {
            if ($set->kind === $kind) {
                continue;
            }
            if (self::reaches($chain, $set, $at)) {
                $reached[] = sprintf('trust.anchors[%d] ("%s")', $i, $set->kind);
            }
        }
        if ($reached === []) {
            return '';
        }

        return sprintf(
            '; the chain reaches an anchor in %s, which is not used here: every entry counts only for its own trust_kind (C2PA 2.4 §14.4.2)',
            implode(', ', $reached),
        );
    }

    /**
     * Why $issuer may not have issued $issued, or null when it may (SPEC-014
     * amendment 4; RFC 5280 §4.2.1.9, §4.2.1.3, §6.1.4): it must be a CA, carry
     * keyCertSign when keyUsage is present, allow $below intermediates under it,
     * and, when $at is given (an x5chain intermediate, not an anchor), be valid then.
     */
    /** The first way a certificate above the leaf falls outside §14.5.1.1's profile, or null. */
    private static function profileFault(Certificate $certificate, bool $mlDsa): ?string
    {
        if ($certificate->version !== 3) {
            return sprintf('X.509 version %d, not 3', $certificate->version);
        }
        if (! in_array($certificate->signatureAlgorithm, CertificateProfileCheck::signatureAlgorithms($mlDsa), true)) {
            return sprintf('signature algorithm %s is not one of %s', $certificate->signatureAlgorithm, implode(', ', CertificateProfileCheck::signatureAlgorithms($mlDsa)));
        }
        $pss = $certificate->x509->algorithmFaults();
        if ($pss !== []) {
            return $pss[0];
        }
        $key = match ($certificate->keyType) {
            'EC' => in_array($certificate->curve, CertificateProfileCheck::CURVES, true) ? null : sprintf('EC key on %s; the profile allows %s', $certificate->curve ?? '(unknown curve)', implode(', ', CertificateProfileCheck::CURVES)),
            'RSA' => $certificate->keyBits >= 2048 ? null : sprintf('RSA key of %d bits; the profile requires at least 2048', $certificate->keyBits),
            'Ed25519' => null,
            'ML-DSA-44', 'ML-DSA-65', 'ML-DSA-87' => $mlDsa ? null : sprintf('key of type %s; ML-DSA (C2PA 2.5) is accepted only when turned on (SPEC-092)', $certificate->keyType),
            default => sprintf('key of type %s; the profile allows EC on P-256/384/521, RSA of 2048 bits or more, Ed25519', $certificate->keyType),
        };
        if ($key !== null) {
            return $key;
        }
        if (! $certificate->hasAuthorityKeyIdentifier && $certificate->subject !== $certificate->issuer) {
            return 'no AuthorityKeyIdentifier, and it is not self-signed';
        }

        return null;
    }

    /**
     * What RFC 5280 path processing refuses in a path that reached an anchor (SPEC-046): a critical
     * extension this verifier does not understand, in any certificate of the path (§4.2), and a name
     * outside the constraints of a CA above it (§6.1.3 (b), (c)); and, stricter than RFC 5280, an
     * intermediate signed over MD5 or SHA-1 (SPEC-048), and any certificate above the leaf outside the
     * profile of C2PA 2.4 §14.5.1.1 (SPEC-014 amendment 8). A self-issued intermediate's own
     * subject is exempt, as §6.1.3 (b) says; the leaf's never is.
     *
     * @param  list<Certificate>  $path  the anchor or the first certificate first, the leaf last
     */
    private static function pathFault(array $path, bool $mlDsa): ?string
    {
        foreach ($path as $certificate) {
            $unknown = $certificate->x509->unknownCritical();
            if ($unknown !== []) {
                return sprintf('%s carries the critical extension %s, which this verifier does not process (RFC 5280 §4.2)', $certificate->subjectCn(), implode(', ', $unknown));
            }
        }
        $last = count($path) - 1;
        // every certificate above the leaf has a positive serial (SPEC-015 amendment 7; RFC 5280 §4.1.2.2); the leaf's is the profile's
        for ($i = 0; $i < $last; $i++) {
            if (! $path[$i]->serialPositive) {
                return sprintf('%s has serial number %s, which is not a positive integer (RFC 5280 §4.1.2.2)', $path[$i]->subjectCn(), $path[$i]->serialDecimal);
            }
        }
        // no signature over MD5 or SHA-1 between the anchor and the leaf (SPEC-048): the anchor is trusted by
        // configuration, and the leaf's algorithm is SPEC-015's
        for ($i = 1; $i < $last; $i++) {
            $weak = $path[$i]->x509->weakHash();
            if ($weak !== null) {
                return sprintf('%s is signed with %s, a hash that collisions have broken; this verifier does not trust a certificate path through it (SPEC-048)', $path[$i]->subjectCn(), $weak);
            }
        }
        // an RSA key with no real public exponent between the anchor and the leaf (SPEC-049): with e = 1 anyone can
        // sign as that certificate without its key, so it could issue anything; the leaf's exponent is the profile's
        for ($i = 1; $i < $last; $i++) {
            if ($path[$i]->keyType === 'RSA') {
                $fault = RsaExponent::fault($path[$i]->rsaExponent);
                if ($fault !== null) {
                    return sprintf('%s has an RSA key this verifier does not trust a certificate path through: %s', $path[$i]->subjectCn(), $fault);
                }
            }
        }
        // C2PA 2.4 §14.5.1.1: "All certificates shall fulfill" the profile, the anchor included (SPEC-014
        // amendment 8, stricter than c2pa-rs, which holds only the leaf to it); the leaf's is SPEC-015's
        for ($i = 0; $i < $last; $i++) {
            $fault = self::profileFault($path[$i], $mlDsa);
            if ($fault !== null) {
                return sprintf('%s does not meet the certificate profile of C2PA 2.4 §14.5.1.1: %s', $path[$i]->subjectCn(), $fault);
            }
        }
        foreach ($path as $i => $constraining) {
            $constraints = $constraining->x509->nameConstraints;
            if ($constraints === null) {
                continue;
            }
            for ($j = $i + 1; $j <= $last; $j++) {
                if ($j < $last && $path[$j]->subject === $path[$j]->issuer) {
                    continue;
                }
                $violation = $constraints->violation($path[$j]);
                if ($violation !== null) {
                    return sprintf('%s: %s (RFC 5280 §4.2.1.10)', $constraining->subjectCn(), $violation);
                }
            }
        }

        return null;
    }

    /** $role names the issuer in the explanation: an x5chain intermediate, or a trust anchor (SPEC-014 amendment 5). */
    private static function issuerFault(Certificate $issuer, Certificate $issued, int $below, int $at, string $role): ?string
    {
        if (! $issuer->isCa) {
            return sprintf('%s issued %s but is not a certificate authority (basicConstraints lacks CA:TRUE)', $issuer->subjectCn(), $issued->subjectCn());
        }
        // a CA that signs certificates must carry keyUsage (RFC 5280 §4.2.1.3), as c2pa-rs's strict OpenSSL check asks (amendment 7)
        if ($issuer->keyUsage === null) {
            return sprintf('%s issued %s but carries no keyUsage extension, so it does not say it may sign certificates', $issuer->subjectCn(), $issued->subjectCn());
        }
        if (! in_array('Certificate Sign', $issuer->keyUsage, true)) {
            return sprintf('%s issued %s but its keyUsage lacks keyCertSign', $issuer->subjectCn(), $issued->subjectCn());
        }
        if ($issuer->pathLen !== null && $below > $issuer->pathLen) {
            return sprintf('%s allows a path length of %d, but %d intermediate certificate(s) follow it', $issuer->subjectCn(), $issuer->pathLen, $below);
        }
        if ($at < $issuer->validFrom || $at > $issuer->validTo) {
            return sprintf('the %s %s is not valid at %s (valid from %s to %s)', $role, $issuer->subjectCn(), gmdate('Y-m-d\TH:i:s\Z', $at), gmdate('Y-m-d\TH:i:s\Z', $issuer->validFrom), gmdate('Y-m-d\TH:i:s\Z', $issuer->validTo));
        }

        return null;
    }

    /** @param  array<string, mixed>  $subject */
    private function anchorWithSubject(TrustSettings $settings, array $subject): ?Certificate
    {
        foreach (self::anchorsOf($settings) as $anchor) {
            if ($anchor->subject === $subject) {
                return $anchor;
            }
        }

        return null;
    }

    /**
     * SPEC-014 amendment 11: signingCredential.trusted is withdrawn on a signature whose certificate failed the
     * profile, or whose signer is revoked (signingCredential.ocsp.revoked), as c2pa 0.92.0 does even when the
     * chain reaches an anchor. Only the profile's own faults count, as there: a signingCredential.invalid from
     * another check takes nothing away.
     *
     * Amendment 12: where the profile's fault is signingCredential.expired, the leaf was outside its validity at
     * the time judged, and c2pa's chain check refuses such a leaf; the trusted status is then replaced in place
     * by signingCredential.untrusted. The walk itself leaves the leaf's validity to the profile check.
     *
     * @param  list<ValidationStatus>  $statuses  every status so far, after the revocation check
     * @param  list<ValidationStatus>  $profile  what CertificateProfileCheck reported
     * @return list<ValidationStatus>
     */
    public static function withoutRefused(array $statuses, array $profile): array
    {
        $refused = [];
        $expired = [];
        foreach ($profile as $status) {
            if ($status->code->isFailure()) {
                $refused[$status->url] = true;
            }
            if ($status->code === StatusCode::SigningCredentialExpired) {
                $expired[$status->url] = true;
            }
        }
        foreach ($statuses as $status) {
            if ($status->code === StatusCode::SigningCredentialOcspRevoked) {
                $refused[$status->url] = true;
            }
        }
        if ($refused === []) {
            return $statuses;
        }

        $out = [];
        foreach ($statuses as $status) {
            if ($status->code !== StatusCode::SigningCredentialTrusted || ! isset($refused[$status->url])) {
                $out[] = $status;
            } elseif (isset($expired[$status->url])) {
                $out[] = new ValidationStatus(StatusCode::SigningCredentialUntrusted, $status->url, 'signing certificate untrusted: the leaf certificate is outside its validity period at the time judged (signingCredential.expired), so the chain is not trusted although it reaches an anchor');
            }
        }

        return $out;
    }

    /**
     * Whether signingCredential.trusted still stands on the signature at $url once withoutRefused() has run:
     * the evidence names the signer's anchor only then, so that it never claims a trust the report does not
     * (SPEC-082 AC7, SPEC-014 amendment 11).
     *
     * @param  list<ValidationStatus>  $statuses
     */
    public static function trustedIn(array $statuses, string $url): bool
    {
        foreach ($statuses as $status) {
            if ($status->code === StatusCode::SigningCredentialTrusted && $status->url === $url) {
                return true;
            }
        }

        return false;
    }
}
