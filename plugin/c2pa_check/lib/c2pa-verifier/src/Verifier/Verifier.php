<?php

declare(strict_types=1);

namespace Provemark\C2paVerifier\Verifier;

use Provemark\C2paVerifier\Cbor\CborException;
use Provemark\C2paVerifier\Container\AviManifestStoreExtractor;
use Provemark\C2paVerifier\Container\ContainerException;
use Provemark\C2paVerifier\Container\FormatDetector;
use Provemark\C2paVerifier\Container\GifManifestStoreExtractor;
use Provemark\C2paVerifier\Container\Id3ManifestStoreExtractor;
use Provemark\C2paVerifier\Container\IsobmffManifestStoreExtractor;
use Provemark\C2paVerifier\Container\JpegManifestStoreExtractor;
use Provemark\C2paVerifier\Container\ManifestStoreBytes;
use Provemark\C2paVerifier\Container\PlainTextManifestStoreExtractor;
use Provemark\C2paVerifier\Container\PngManifestStoreExtractor;
use Provemark\C2paVerifier\Container\RemoteManifestDetector;
use Provemark\C2paVerifier\Container\WavManifestStoreExtractor;
use Provemark\C2paVerifier\Container\WebpManifestStoreExtractor;
use Provemark\C2paVerifier\Cose\ClaimSignatureCheck;
use Provemark\C2paVerifier\Cose\CoseException;
use Provemark\C2paVerifier\Cose\CoseSign1;
use Provemark\C2paVerifier\Hash\AlternativeContentCheck;
use Provemark\C2paVerifier\Hash\BmffHashCheck;
use Provemark\C2paVerifier\Hash\BoxHashCheck;
use Provemark\C2paVerifier\Hash\DataHashCheck;
use Provemark\C2paVerifier\Hash\ExclusionAllowance;
use Provemark\C2paVerifier\Hash\HardBindings;
use Provemark\C2paVerifier\Hash\HashedUriCheck;
use Provemark\C2paVerifier\Hash\JpegExclusionAllowance;
use Provemark\C2paVerifier\Hash\NoExclusionAllowance;
use Provemark\C2paVerifier\Jumbf\JumbfException;
use Provemark\C2paVerifier\Jumbf\JumbfParser;
use Provemark\C2paVerifier\Manifest\ActionsCheck;
use Provemark\C2paVerifier\Manifest\CloudDataCheck;
use Provemark\C2paVerifier\Manifest\ExternalReferenceCheck;
use Provemark\C2paVerifier\Manifest\HashedUri;
use Provemark\C2paVerifier\Manifest\IconReferenceCheck;
use Provemark\C2paVerifier\Manifest\Manifest;
use Provemark\C2paVerifier\Manifest\ManifestException;
use Provemark\C2paVerifier\Manifest\ManifestGraph;
use Provemark\C2paVerifier\Manifest\ManifestStore;
use Provemark\C2paVerifier\Manifest\UpdateManifestCheck;
use Provemark\C2paVerifier\Report\StatusCode;
use Provemark\C2paVerifier\Report\ValidationResult;
use Provemark\C2paVerifier\Report\ValidationStatus;
use Provemark\C2paVerifier\Support\Bytes;
use Provemark\C2paVerifier\Timestamp\TimestampAssertions;
use Provemark\C2paVerifier\Timestamp\TimestampCheck;
use Provemark\C2paVerifier\Timestamp\TimestampResult;
use Provemark\C2paVerifier\Trust\Certificate;
use Provemark\C2paVerifier\Trust\CertificateProfileCheck;
use Provemark\C2paVerifier\Trust\ChainCheck;
use Provemark\C2paVerifier\Trust\NoRevocationSource;
use Provemark\C2paVerifier\Trust\OcspCheck;
use Provemark\C2paVerifier\Trust\RememberedRevocationSource;
use Provemark\C2paVerifier\Trust\RevocationSource;
use Provemark\C2paVerifier\Trust\TrustAnchorSet;
use Provemark\C2paVerifier\Trust\TrustException;
use Provemark\C2paVerifier\Trust\TrustListIdentity;
use Provemark\C2paVerifier\Trust\TrustSettings;

/**
 * One call from file to verdict (SPEC-013), in the order C2PA 2.4 §15.3
 * prescribes: the format from the magic bytes, the store from the
 * container, the manifest from the boxes, then the claim signature, its
 * certificate's profile (SPEC-015), the trust of its chain (SPEC-014 —
 * untrusted without settings, as c2patool), the hashed URIs, and the data
 * hash — the last only when the claim's hashed
 * URI for c2pa.hash.data matched (SPEC-011 decision 1): a hash read from
 * an assertion the claim does not vouch for proves nothing. Every fault a
 * layer throws becomes a status with its code; nothing escapes, nothing
 * is guessed. checks_performed says what was done; the absence of a check
 * is the statement that it was not.
 */
final readonly class Verifier
{
    public const STORE_URL = 'self#jumbf=/c2pa';

    /** This package's version, SemVer 2.0, for crJSON's jsonGenerator (SPEC-075); the release commit sets it. */
    public const string VERSION = '0.12.1';

    public function __construct(
        private FormatDetector $formats = new FormatDetector,
        private JpegManifestStoreExtractor $jpeg = new JpegManifestStoreExtractor,
        private PngManifestStoreExtractor $png = new PngManifestStoreExtractor,
        private WebpManifestStoreExtractor $webp = new WebpManifestStoreExtractor,
        private IsobmffManifestStoreExtractor $isobmff = new IsobmffManifestStoreExtractor,
        private BmffHashCheck $bmffHash = new BmffHashCheck,
        private JumbfParser $jumbf = new JumbfParser,
        private ClaimSignatureCheck $signature = new ClaimSignatureCheck,
        private HashedUriCheck $hashedUris = new HashedUriCheck,
        private DataHashCheck $dataHash = new DataHashCheck,
        private ChainCheck $trust = new ChainCheck,
        private CertificateProfileCheck $certificate = new CertificateProfileCheck,
        private TimestampCheck $timestamp = new TimestampCheck,
        private OcspCheck $revocation = new OcspCheck,
        private RemoteManifestDetector $remote = new RemoteManifestDetector,
        private ActionsCheck $actions = new ActionsCheck,
        private IngredientManifestCheck $ingredients = new IngredientManifestCheck,
        private UpdateManifestCheck $updateManifests = new UpdateManifestCheck,
        // SPEC-055: last, so that a caller passing the others by position since 0.2 is not moved
        private WavManifestStoreExtractor $wav = new WavManifestStoreExtractor,
        // SPEC-056: last, for the same reason
        private Id3ManifestStoreExtractor $mp3 = new Id3ManifestStoreExtractor,
        // SPEC-058: last, for the same reason
        private AviManifestStoreExtractor $avi = new AviManifestStoreExtractor,
        // SPEC-059: last, for the same reason
        private GifManifestStoreExtractor $gif = new GifManifestStoreExtractor,
        // SPEC-060: last, for the same reason; null is text off, the default (open question 1)
        private ?PlainTextManifestStoreExtractor $text = null,
        // SPEC-086: last, for the same reason; the default asks nothing (ADR-0007), and is the only spelling of "no
        // source" (amendment 5)
        private RevocationSource $revocationSource = new NoRevocationSource,
        // SPEC-090: last, for the same reason as SPEC-055's
        private BoxHashCheck $boxHash = new BoxHashCheck,
        // SPEC-092: last, for the same reason; off is c2patool's answer (algorithm.unsupported). On, ML-DSA claim
        // signatures (C2PA 2.5 §12.3.1) are verified, and the profile and the chain accept ML-DSA certificates;
        // time-stamps are not affected. Not measured against c2patool, which does not verify ML-DSA yet.
        private bool $mlDsa = false,
    ) {}

    /**
     * @param  resource  $stream  the asset, readable and seekable
     * @param  TrustSettings|null  $settings  with settings the trust check runs (SPEC-014); without, the report says so in checks_performed
     * @param  \DateTimeInterface|null  $validationTime  the time to judge at where no trusted timestamp gives one; null is now (SPEC-073)
     *
     * @throws \InvalidArgumentException when the time's UTC year lies outside 0001–9999 (SPEC-073 amendment 3)
     */
    public function verify($stream, ?TrustSettings $settings = null, ?\DateTimeInterface $validationTime = null): VerificationReport
    {
        // SPEC-073 amendment 3: crJSON writes the time as RFC 3339, which has four digits for the year; refused
        // before the clock or the stream is touched, as the command line refuses it (amendment 2)
        if ($validationTime !== null) {
            $seconds = $validationTime->getTimestamp();
            $year = (int) gmdate('Y', $seconds);
            if ($year < 1 || $year > 9999) {
                throw new \InvalidArgumentException('The validation time '.gmdate('Y-m-d\TH:i:s\Z', $seconds).' cannot be written as RFC 3339: its UTC year must lie within 0001–9999.');
            }
        }

        // SPEC-075: the report keeps the time it judged at, the given one or the clock; the clock is read
        // once, so that every check and the record agree (SPEC-073 amendment 1)
        $clock = time();
        $judgedAt = new \DateTimeImmutable('@'.($validationTime?->getTimestamp() ?? $clock));
        $report = $this->inspect($stream, $settings, $validationTime, $clock);

        // SPEC-081: the lists given, named, whether or not the verdict came to need them
        $lists = array_values(array_filter(array_map(static fn (TrustAnchorSet $set): ?TrustListIdentity => $set->identity, $settings->anchorSets ?? [])));

        return new VerificationReport($report->format, $report->hasManifest, $report->store, $report->result, $report->signatureInfo, $report->remoteManifestUrl, $judgedAt, $lists, $report->evidence());
    }

    /**
     * verify() without the time it judged at.
     *
     * @param  resource  $stream
     */
    private function inspect(mixed $stream, ?TrustSettings $settings, ?\DateTimeInterface $validationTime, int $clock): VerificationReport
    {
        $now = $validationTime?->getTimestamp();   // SPEC-073: whole seconds, a fraction rounded down

        // 1. the format
        $format = $this->formats->detect($stream);
        if ($format === null && $this->text?->isText($stream) === true) {
            $format = 'text';   // SPEC-060: with text on, a stream no other format claims and that is valid UTF-8
        }
        if ($format === null) {
            $head = $this->formats->head($stream);

            return new VerificationReport('unknown', false, null, ValidationResult::fromStatuses([
                new ValidationStatus(StatusCode::GeneralError, self::STORE_URL, sprintf('unsupported file type: the file starts with %s, not a JPEG, PNG, GIF, WebP, WAV, AVI, MP3, FLAC or ISOBMFF signature%s', Bytes::hex($head), $this->text === null ? '' : ', and it is not UTF-8 text')),   // SPEC-060 amendment 2 E
            ], []));
        }

        // 2. the store
        try {
            $store = match ($format) {
                'jpeg' => $this->jpeg->extract($stream),
                'png' => $this->png->extract($stream),
                'gif' => $this->gif->extract($stream),   // SPEC-059
                'text' => $this->text->extract($stream),   // SPEC-060: only reached with text on
                'webp' => $this->webp->extract($stream),
                'wav' => $this->wav->extract($stream),   // SPEC-055
                'avi' => $this->avi->extract($stream),   // SPEC-058
                'mp3' => $this->mp3->extract($stream),   // SPEC-056
                'flac' => $this->mp3->extract($stream),   // SPEC-057: the same ID3 tag, in front of the FLAC stream
                // SPEC-026: the container only. There is no BMFF hard-binding check yet,
                // so the data hash finds no `c2pa.hash.data` and says
                // claim.hardBindings.missing — Invalid, named, and never a silent Valid.
                'isobmff' => $this->isobmff->extract($stream),
            };
        } catch (ContainerException $e) {
            // a manifest only when the extractor had reached the store (SPEC-013 amendment 16)
            return new VerificationReport($format, $e->storeReached, null, ValidationResult::fromStatuses([
                new ValidationStatus(($e->statusCode === null ? null : StatusCode::tryFrom($e->statusCode)) ?? StatusCode::GeneralError, self::STORE_URL, $e->getMessage()),
            ], []));
        }
        if ($store === null) {
            // no store in the file: say whether one is declared by URL (never fetched; SPEC-013 amendment 9)
            return new VerificationReport($format, false, null, ValidationResult::fromStatuses([], []), null, $this->remote->detect($stream));
        }

        // 3. the manifest
        try {
            $manifestStore = ManifestStore::fromTree($this->jumbf->parse($store->bytes));
        } catch (JumbfException|CborException $e) {
            return new VerificationReport($format, true, null, ValidationResult::fromStatuses([
                new ValidationStatus(StatusCode::GeneralError, self::STORE_URL, $e->getMessage()),
            ], []));
        } catch (ManifestException $e) {
            return new VerificationReport($format, true, null, ValidationResult::fromStatuses([
                new ValidationStatus($e->status, $e->url ?? self::STORE_URL, $e->getMessage()),
            ], []));
        }

        // the ingredient graph: what the assertions say about the other manifests in the store, and
        // what needs no cryptography to judge — unknown provenance, a malformed assertion, a
        // reference to a manifest that is not here (SPEC-020). Validating those manifests is SPEC-021.
        try {
            $graph = ManifestGraph::fromStore($manifestStore);
            $graphStatuses = $graph->statuses;
        } catch (ManifestException $e) {
            $graph = null;
            $graphStatuses = [new ValidationStatus($e->status, $e->url ?? self::STORE_URL, $e->getMessage())];
        }

        // the header's token, else a time-stamp assertion's from any manifest of the store (SPEC-064)
        $timestamp = $this->timestamp->forManifest($manifestStore->active, $settings, TimestampAssertions::collect($manifestStore));
        $evidence = [];
        $result = $this->check($manifestStore, $stream, $store, $settings, $timestamp, $graphStatuses, $graph, $format, $now, $clock, $evidence);
        $refusals = [];
        // a CAWG identity assertion carries a credential of its own that c2pa-rs validates; this verifier
        // does not yet, and will not call Trusted what it has not looked at (SPEC-013 amendment 7). Known by its
        // base label, an `__n` instance included (amendment 24), in the active manifest and in every manifest the
        // graph reaches (SPEC-021 amendment 8); never scoped to an ingredient, so no record acknowledges it away
        $reached = [$manifestStore->active, ...array_map(static fn (int|string $label): ?Manifest => $manifestStore->manifests[(string) $label] ?? null, array_keys($graph->referenced ?? []))];
        foreach (array_filter($reached) as $manifest) {
            foreach (array_keys($manifest->assertions) as $label) {
                $base = (string) preg_replace('/__\d+\z/', '', (string) $label);
                if ($base === 'cawg.identity' || str_starts_with($base, 'cawg.identity.')) {
                    $refusals[] = new ValidationStatus(StatusCode::GeneralError, sprintf('self#jumbf=/c2pa/%s/c2pa.assertions/%s', $manifest->label, $label), sprintf('the assertion %s carries an identity credential of its own that this verifier does not validate yet; refused rather than trusted unseen', $label));
                }
            }
        }
        if ($refusals !== []) {
            $result = ValidationResult::fromStatuses([...$result->statuses, ...$refusals], $result->checksPerformed);
        }

        return new VerificationReport($format, true, $manifestStore, $result, $this->signatureInfo($manifestStore, $timestamp), evidence: $evidence);
    }

    /**
     * The active manifest's signer as c2patool prints it: the COSE alg's
     * name, the leaf's O as "issuer", its CN, its serial in decimal
     * (SPEC-015). Null when the chain cannot be read — the checks say why.
     *
     * With `time` — the timestamp's genTime as c2patool renders it — when the
     * token validated (SPEC-017).
     *
     * @return array{alg: string, issuer: ?string, common_name: string, cert_serial_number: string, time?: string}|null
     */
    private function signatureInfo(ManifestStore $manifestStore, TimestampResult $timestamp): ?array
    {
        try {
            $cose = CoseSign1::ofManifest($manifestStore->active);
            if ($cose->chain === []) {
                return null;
            }
            $leaf = Certificate::fromDer($cose->chain[0]->bytes);
        } catch (CoseException|TrustException) {
            return null;
        }
        $alg = match ($cose->alg) {
            -7 => 'Es256', -35 => 'Es384', -36 => 'Es512',
            -37 => 'Ps256', -38 => 'Ps384', -39 => 'Ps512',
            -8 => 'Ed25519',
            default => sprintf('alg %d', $cose->alg),
        };

        $info = ['alg' => $alg, 'issuer' => $leaf->organization, 'common_name' => $leaf->subjectCn(), 'cert_serial_number' => $leaf->serialDecimal];
        $time = $timestamp->timeIso();
        if ($time !== null) {
            $info['time'] = $time;
        }

        return $info;
    }

    /**
     * SPEC-069: where an exclusion beyond the manifest store may lie. Only JPEG has a measured writer
     * that makes one (the Pixel 10's Exif and XMP payloads); every other format allows none.
     */
    private static function exclusionAllowance(string $format): ExclusionAllowance
    {
        return $format === 'jpeg' ? new JpegExclusionAllowance : new NoExclusionAllowance(match ($format) {
            'png' => 'PNG', 'webp' => 'WebP', 'gif' => 'GIF', 'wav' => 'WAV', 'avi' => 'AVI', 'mp3' => 'MP3', 'flac' => 'FLAC', 'text' => 'plain text',
            default => $format,
        });
    }

    /**
     * Steps 4–6 on the active manifest: the signature, the hashed URIs, and
     * the data hash — always, unless its assertion is declared and its hashed
     * URI failed (SPEC-013 amendment 10).
     *
     * @param  resource  $stream
     * @param  list<ValidationStatus>  $graphStatuses  the ingredient graph's, each scoped (SPEC-020)
     * @param  array<int|string, ManifestEvidence>  $evidence  filled: the active manifest's, then each ingredient manifest's (SPEC-082)
     * @param  ManifestGraph|null  $graph  null when the graph could not be built (a bound was exceeded)
     * @param  string  $format  the detected format, which says where an exclusion beyond the store may lie (SPEC-069)
     * @param  int|null  $now  the given validation time, or null for the clock (SPEC-073)
     * @param  int  $clock  the clock as verify() read it, once (SPEC-073 amendment 1)
     */
    private function check(ManifestStore $manifestStore, $stream, ManifestStoreBytes $store, ?TrustSettings $settings, TimestampResult $timestamp, array $graphStatuses, ?ManifestGraph $graph, string $format, ?int $now, int $clock, array &$evidence = []): ValidationResult
    {
        $manifest = $manifestStore->active;
        // one per verification, so that each certificate and issuer is asked once, whichever manifest needs it (SPEC-086 amendment 6)
        $source = $this->source();
        $source = $source === null ? null : new RememberedRevocationSource($source);
        // the timestamp first, as c2patool lists it; informational only, but it supplies the time below (SPEC-017)
        $statuses = [];
        $checks = [];
        if ($timestamp->present) {
            $statuses = $timestamp->statuses;
            $checks[] = 'timestamp';
        }
        $statuses = [...$statuses, ...($this->mlDsa ? $this->signature->withMlDsa() : $this->signature)->check($manifest)];
        $checks[] = 'signature';

        // the certificate's profile, always: it is the signature's, not the operator's (SPEC-015);
        // validity at a validated, trusted timestamp's time, else at now (C2PA 2.4 §15.8.2);
        // a given validation time stands in for now, never for the timestamp's (SPEC-073)
        $trusted = $timestamp->trustedTime();
        $at = $trusted ?? $now ?? $clock;
        $reason = match (true) {
            $trusted !== null => 'from the trusted timestamp',
            ! $timestamp->present => 'no timestamp',
            $timestamp->time === null => 'the timestamp did not validate',
            default => "the timestamp's TSA is not trusted",
        };
        $profile = ($this->mlDsa ? $this->certificate->withMlDsa() : $this->certificate)->check($manifest, $settings, $at, $reason, $trusted === null ? ($now !== null ? 'the given validation time' : 'now') : null);
        $statuses = [...$statuses, ...$profile];
        $checks[] = 'certificate';
        $statuses = ClaimSignatureCheck::withinValidity($statuses);   // SPEC-039 amendment 3: not inside beside expired

        // trust: without settings there are no anchors and the answer is untrusted, as c2patool's;
        // only verify_trust false keeps quiet (SPEC-014 amendment 1)
        $trustSettings = $settings ?? new TrustSettings([], []);
        $anchor = null;
        $issuer = null;
        if ($trustSettings->verifyTrust) {
            [$trust, $anchor, $issuer] = ($this->mlDsa ? $this->trust->withMlDsa() : $this->trust)->checkWithAnchor($manifest, $trustSettings, $at, $source);   // SPEC-087: the source for the CAs of the path
            $statuses = [...$statuses, ...$trust];
            $checks[] = 'trust';
        }
        // revocation: the OCSP responses the signer stapled into its own signature (SPEC-030), then
        // the store's certificate-status assertions (SPEC-066), then — for a trusted signer only — the
        // caller's revocation source (SPEC-086). It runs after the chain, which supplies the issuer,
        // and after the timestamp, which supplies the judged time. It speaks on every file, including
        // those with nothing stapled: what was not checked has to be visible, or a caller cannot tell
        // silence from a clean answer.
        [$revocation, $ocsp] = $this->revocation->checkWithEvidence(
            $this->unprotectedHeader($manifest),
            $this->chainOf($manifest),
            $at,
            sprintf('self#jumbf=/c2pa/%s/c2pa.signature', $manifest->label),
            OcspCheck::assertionResponses($manifestStore),   // SPEC-066: certificate-status assertions of the store
            $anchor !== null ? $source : null,   // the walk hands out an anchor exactly when it trusts the signer
            $issuer,   // SPEC-086 amendment 2: the issuer the walk verified
            $anchor !== null,   // SPEC-030 amendment 5: the stored responses read against it too
            IngredientManifestCheck::anchored($anchor),   // SPEC-030 amendment 6: a good from it only when an anchor binds it
        );
        $statuses = [...$statuses, ...$revocation];
        $checks[] = 'revocation';
        $statuses = ClaimSignatureCheck::withRefusals($statuses);   // SPEC-010 amendment 7: no validated beside a refusal
        $statuses = ChainCheck::withoutRefused($statuses, $profile);   // SPEC-014 amendment 11: no trusted beside a profile fault or a revocation
        // SPEC-082: what this verdict rests on, from the checks themselves
        $evidence[$manifest->label] = IngredientManifestCheck::evidenceOf($manifest, $at, $timestamp, $now !== null, ChainCheck::trustedIn($statuses, sprintf('self#jumbf=/c2pa/%s/c2pa.signature', $manifest->label)) ? $anchor : null, $ocsp);

        $hashedUris = $this->hashedUris->check($manifest);
        $statuses = [...$statuses, ...$hashedUris];
        $checks[] = 'hashedUris';

        // the actions assertion (SPEC-018): read only where the claim vouched for it — an assertion whose
        // hashed URI mismatched is not what the signer saw, and the file is already refused
        $unreadable = [];
        foreach ($hashedUris as $status) {
            if ($status->code === StatusCode::AssertionHashedUriMismatch) {
                $unreadable[] = $status->url;
            }
        }
        $statuses = [...$statuses, ...$this->actions->check($manifest, $unreadable, ActionsCheck::claimLabels($manifestStore->manifests))];
        $checks[] = 'actions';
        // SPEC-032 rule B: named only where the claim carries an external reference
        if (ExternalReferenceCheck::present($manifest)) {
            $statuses = [...$statuses, ...(new ExternalReferenceCheck)->check($manifest, $unreadable)];
            $checks[] = 'externalReferences';
        }
        // SPEC-063: named only where the claim carries cloud data
        if (CloudDataCheck::present($manifest)) {
            $statuses = [...$statuses, ...(new CloudDataCheck)->check($manifest, $unreadable)];
            $checks[] = 'cloudData';
        }
        // SPEC-065: named only where the claim carries an alternative content representation
        if (AlternativeContentCheck::present($manifest)) {
            $statuses = [...$statuses, ...(new AlternativeContentCheck)->check($manifest, true, $unreadable)];
            $checks[] = 'alternativeContent';
        }
        // SPEC-034: icon references, named only where the manifest carries an icon
        if (IconReferenceCheck::present($manifest)) {
            $statuses = [...$statuses, ...(new IconReferenceCheck)->check($manifest)];
            $checks[] = 'icons';
        }

        // an update manifest lives under §11.2.3's rules, and a standard manifest under §15.10.1.2's
        // one-parent rule — both need the graph's ingredients, and neither is applied to a manifest the
        // walk never reaches (SPEC-022 amendment 8)
        if ($graph !== null) {
            $scopes = [];
            foreach ($graph->referenced as $referenced => $urls) {
                $scopes[$referenced] = $urls[0];
            }
            $statuses = [...$statuses, ...$this->updateManifests->check($manifestStore, $graph->ingredients, $scopes, $graph->unreferenced)];
        }

        // the manifests the graph found: their box hash and everything the active manifest gets
        // except the data hash, scoped to the assertion that named them (SPEC-021)
        if ($graph !== null && $graph->referenced !== []) {
            $statuses = [...$statuses, ...($this->mlDsa ? $this->ingredients->withMlDsa() : $this->ingredients)->check($manifestStore, $graph, $settings, $now, $clock, $evidence, $source)];
            $checks[] = 'ingredients';
        }

        // the data hash runs unless the claim declares a c2pa.hash.data whose hashed URI failed — then the
        // assertion is not what the signer saw and hashedURI.mismatch already refuses the file. With no
        // c2pa.hash.data at all it runs and says claim.hardBindings.missing: a signed manifest without a
        // hard binding was Valid here until step 47 (SPEC-013 amendment 10)
        $dataHashUrl = sprintf('self#jumbf=/c2pa/%s/c2pa.assertions/%s', $manifest->label, DataHashCheck::LABEL);
        $declaredAndFailed = false;
        foreach ($hashedUris as $status) {
            if ($status->url === $dataHashUrl && $status->code === StatusCode::AssertionHashedUriMismatch) {
                $declaredAndFailed = true;
            }
        }
        if (! $declaredAndFailed) {
            // the binding covers the asset's bytes, and it lives in the active manifest unless that is an
            // update manifest — then it is found up the parentOf chain (§15.12). The exclusion it carries
            // was written before the update manifest was appended, so it is adjusted to the store's
            // current range (§15.12.1.1) — see DataHashCheck.
            //
            // SPEC-022 amendment 6: a standard manifest without a hard binding of its own is also followed up
            // parentOf, as c2pa-rs does, but its exclusion is adjusted only for an active update manifest.
            // A stale exclusion then fails the cover rule, so the borrowed binding cannot make it Valid;
            // with no binding up the chain, the manifest's own missing binding is reported as before.
            $binding = self::bindingOf($manifest, $manifestStore, $graph);
            $gatheredOnly = $binding === null ? null : self::hardBindingGatheredOnly($binding);
            if ($binding === null) {
                $statuses[] = new ValidationStatus(StatusCode::ClaimHardBindingsMissing, sprintf('self#jumbf=/c2pa/%s/%s', $manifest->label, $manifest->claim->version === 2 ? 'c2pa.claim.v2' : 'c2pa.claim'), 'the active manifest is an update manifest and no manifest up its parentOf chain carries a hard binding (C2PA 2.4 §15.12)');
            } elseif ($gatheredOnly !== null) {
                // SPEC-013 amendment 13: a hard binding the signer lists only among gathered assertions is not
                // one the claim makes (§10.2.2); c2pa 0.91.0 refuses such a file outright. It is not read.
                $statuses[] = new ValidationStatus(StatusCode::ClaimHardBindingsMissing, sprintf('self#jumbf=/c2pa/%s', $binding->label), sprintf('the hard binding %s is listed only in gathered_assertions; created_assertions "shall contain, at minimum, a reference to an assertion that represents a hard binding" (C2PA 2.4 §10.2.2), so the manifest has none of its own', $gatheredOnly));
            } elseif (count($hard = HardBindings::in($binding)) > 1) {
                // SPEC-012 amendment 9: counted before either check is chosen, every kind and instance
                // label together, so that the BMFF route cannot pass over a second binding either
                $statuses[] = new ValidationStatus(StatusCode::AssertionMultipleHardBindings, sprintf('self#jumbf=/c2pa/%s', $binding->label), sprintf('the manifest has %d hard bindings (%s); a standard manifest has exactly one (C2PA 2.4 §15.10.1.2)', count($hard), HardBindings::describe(...$hard)));
            } else {
                // SPEC-027: ISOBMFF binds through c2pa.hash.bmff.v3, whose exclusions are
                // box paths rather than byte ranges. Which check runs follows the assertion
                // the manifest actually carries, not the container it arrived in — except the
                // box hash, verified for JPEG only (SPEC-090): in any other container it reaches
                // DataHashCheck, which refuses it by name
                $statuses = [...$statuses, ...match (true) {
                    BmffHashCheck::labelOf($binding) !== null => $this->bmffHash->check($binding, $stream),
                    $format === 'jpeg' && BoxHashCheck::labelOf($binding) !== null => $this->boxHash->check($binding, $stream, $store),
                    default => $this->dataHash->check($binding, $stream, $store, $manifest->isUpdateManifest, self::exclusionAllowance($format)),
                }];
            }
            // SPEC-027 amendment 1: `checks_performed` says which hard binding ran, so
            // that a caller reading it cannot mistake a BMFF file for one whose data hash
            // was verified. Naming both `dataHash` would be shorter and untrue. With no
            // binding manifest at all, nothing ran and the name stays the older one.
            $checks[] = match (true) {
                $binding !== null && BmffHashCheck::labelOf($binding) !== null => 'bmffHash',
                $binding !== null && $format === 'jpeg' && BoxHashCheck::labelOf($binding) !== null => 'boxHash',
                default => 'dataHash',
            };
        }

        // the graph's statuses last: they are scoped to their ingredient assertions and render
        // under `ingredientDeltas`, so their place in this list does not change the report.
        // Every scoped status — the graph's and the ingredient manifests' — is then weighed against
        // what the store's ingredient assertions recorded: a fault a writer acknowledged is not
        // re-reported, unless it names the active manifest (SPEC-021, CAI-12751)
        $statuses = [...$statuses, ...$graphStatuses];
        // what the active manifest and the manifests the graph reaches recorded, never an unreached
        // manifest, and never a failure of the manifest that binds an update manifest's asset
        // (SPEC-021 amendment 6)
        if ($graph !== null) {
            $borrowed = self::bindingOf($manifest, $manifestStore, $graph);
            $bindingLabel = $borrowed === null || $borrowed === $manifest ? null : $borrowed->label;
            $statuses = $this->ingredients->acknowledge($statuses, IngredientManifestCheck::recordedInStore($graph), $manifestStore->active->label, $bindingLabel);
        }

        return ValidationResult::fromStatuses($statuses, $checks);
    }

    /**
     * The manifest whose hard binding covers the asset (C2PA 2.4 §15.12): the active manifest when it
     * is a standard manifest with a hard binding of its own, else the first manifest up its parentOf
     * chain that has one. A standard manifest with nothing up the chain answers for itself, so that its
     * missing binding is reported as it always was; an update manifest with nothing answers null.
     */
    private static function bindingOf(Manifest $manifest, ManifestStore $manifestStore, ?ManifestGraph $graph): ?Manifest
    {
        if ($graph === null || (! $manifest->isUpdateManifest && self::hasOwnHardBinding($manifest))) {
            return $manifest;
        }
        $found = UpdateManifestCheck::bindingManifest($manifestStore, $graph->ingredients);

        return $found ?? ($manifest->isUpdateManifest ? null : $manifest);
    }

    /**
     * Whether the manifest carries any hard-binding assertion, supported or not: one that is not
     * supported is then refused on this manifest rather than replaced by a parent's.
     */
    private static function hasOwnHardBinding(Manifest $manifest): bool
    {
        foreach (array_keys($manifest->assertions) as $label) {
            foreach (['c2pa.hash.data', 'c2pa.hash.bmff', 'c2pa.hash.boxes', 'c2pa.hash.collection.data'] as $prefix) {
                if (str_starts_with((string) $label, $prefix)) {
                    return true;
                }
            }
        }

        return false;
    }

    /**
     * The label of the manifest's hard binding when the claim references it
     * only from `gathered_assertions` and never from `created_assertions`,
     * else null (SPEC-013 amendment 13; C2PA 2.4 §10.2.2). A v1 claim has one
     * list, read as created, so it never answers here.
     */
    private static function hardBindingGatheredOnly(Manifest $manifest): ?string
    {
        $isBinding = static fn (string $label): bool => in_array(HardBindings::baseLabel($label), [DataHashCheck::LABEL, ...BmffHashCheck::LABELS], true);
        $labelOf = static function (HashedUri $reference) use ($manifest): ?string {
            try {
                return $manifest->resolve($reference->url)->description->label;
            } catch (ManifestException) {
                return null;   // an unresolvable reference has already failed as assertion.missing
            }
        };
        foreach ($manifest->claim->createdAssertions as $reference) {
            $label = $labelOf($reference);
            if ($label !== null && $isBinding($label)) {
                return null;
            }
        }
        foreach ($manifest->claim->gatheredAssertions as $reference) {
            $label = $labelOf($reference);
            if ($label !== null && $isBinding($label)) {
                return $label;
            }
        }

        return null;
    }

    /** The caller's revocation source, or null for the default, which is never asked (SPEC-086). */
    private function source(): ?RevocationSource
    {
        return $this->revocationSource instanceof NoRevocationSource ? null : $this->revocationSource;
    }

    /**
     * The signature's unprotected header, or an empty one when it cannot be read.
     *
     * A signature this verifier cannot parse has already failed elsewhere, with its
     * own status; there is nothing for revocation to add to that (SPEC-030).
     *
     * @return array<int|string, mixed>
     */
    private function unprotectedHeader(Manifest $manifest): array
    {
        try {
            return CoseSign1::ofManifest($manifest)->unprotected;
        } catch (CoseException|ManifestException) {
            return [];
        }
    }

    /** @return list<Certificate> the signer's chain, leaf first; empty when it cannot be read */
    private function chainOf(Manifest $manifest): array
    {
        try {
            return Certificate::chainOf(CoseSign1::ofManifest($manifest));
        } catch (CoseException|ManifestException|TrustException) {
            return [];
        }
    }
}
