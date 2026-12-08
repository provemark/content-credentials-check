<?php

declare(strict_types=1);

namespace Provemark\C2paVerifier\Manifest;

use Provemark\C2paVerifier\Cbor\CborBudget;
use Provemark\C2paVerifier\Cbor\CborBytes;
use Provemark\C2paVerifier\Cbor\CborDecoder;
use Provemark\C2paVerifier\Cbor\CborException;
use Provemark\C2paVerifier\Jumbf\ContentBox;
use Provemark\C2paVerifier\Jumbf\JumbfParser;
use Provemark\C2paVerifier\Jumbf\Superbox;
use Provemark\C2paVerifier\Jumbf\UnknownBox;
use Provemark\C2paVerifier\Report\StatusCode;

/**
 * One C2PA manifest (SPEC-007): its claim, its assertions decoded by
 * content type, and the boxes M3 and M4 will work on. Built from the
 * manifest superbox; every reference the claim makes is resolved here and
 * refused if it points nowhere, outside the assertion store, or at an
 * unknown box.
 *
 * @internal SPEC-025: not part of the public API. It may change, move or be
 * removed in any release; the contract is the nine classes named in the README.
 */
final readonly class Manifest
{
    /** The deprecated form (C2PA 2.4 Appendix C): urn:uuid:<UUID>, optionally after a claim generator's prefix, as in claim version 1. */
    private const UUID_URN = '/^(?:[\x21-\x39\x3B-\x7E]{1,64}:)?urn:uuid:[0-9A-Fa-f]{8}-[0-9A-Fa-f]{4}-[0-9A-Fa-f]{4}-[0-9A-Fa-f]{4}-[0-9A-Fa-f]{12}$/D';

    /** The ABNF of C2PA 2.4 §8.1: a UUID, then an optional generator of up to 32 visible ASCII characters, then an optional version and reason. */
    private const C2PA_URN = '/^urn:c2pa:[0-9A-Fa-f]{8}-[0-9A-Fa-f]{4}-[0-9A-Fa-f]{4}-[0-9A-Fa-f]{4}-[0-9A-Fa-f]{12}(?::[\x21-\x39\x3B-\x7E]{0,32}(?::[0-9]+_[0-9]+)?)?$/D';

    private const URI_PREFIX = 'self#jumbf=';

    /** The C2PA Redaction UUID, CAA98EEE-9D4D-F80E-86AD-4DFFCA263973 (C2PA 2.5 §14.10.3), as its sixteen bytes. */
    private const REDACTION_UUID = "\xCA\xA9\x8E\xEE\x9D\x4D\xF8\x0E\x86\xAD\x4D\xFF\xCA\x26\x39\x73";

    /** The largest JSON content box decoded (SPEC-045 AC1): 128 times the largest measured, 2,031 bytes. */
    public const int MAX_JSON_BYTES = 262144;

    /**
     * @param  array<int|string, Assertion>  $assertions  by label, in store order (PHP makes a label of digits only an int key: read it back with (string), SPEC-007 amendment 10); $assertionStore is the superbox itself, unknown boxes included (SPEC-007 amendment 2, for SPEC-011)
     */
    private function __construct(
        public string $label,
        public Claim $claim,
        public array $assertions,
        public Superbox $box,
        public Superbox $assertionStore,
        private Superbox $claimBox,
        private Superbox $signatureBox,
        /** A c2um box: it adds assertions without touching the content, and its rules differ (SPEC-022, C2PA 2.4 §11.2.3). */
        public bool $isUpdateManifest = false,
        /**
         * The absolute URIs of this manifest's assertions that a claim in the store redacts with effect:
         * declared by a manifest above this one in the ingredient graph (SPEC-035; amendment 6; C2PA 2.4
         * §6.8). A reference among them may name a box that is gone.
         *
         * @var list<string>
         */
        public array $redacted = [],
        /**
         * Every absolute URI of this manifest's assertions that a reached claim declares redacted, in
         * effect or not: what is checked for a box still holding content (`assertion.notRedacted`, as
         * c2pa-rs reports it; SPEC-035 AC5).
         *
         * @var list<string>
         */
        public array $declared = [],
    ) {}

    /** One manifest on its own: the redactions its own claim declares are the only ones it knows. */
    public static function fromBox(Superbox $box): self
    {
        $manifest = self::read($box);

        return $manifest->withRedactions(self::redactionsOf([$manifest]));
    }

    /**
     * Every absolute entry of the claims' `redacted_assertions`, in order and once each. A relative
     * entry names no manifest; c2pa-rs neither resolves it nor lets it excuse a missing box
     * (SPEC-035 amendment 2), and neither does this reader.
     *
     * @param  list<self>  $manifests
     * @return list<string>
     */
    public static function redactionsOf(array $manifests): array
    {
        $redactions = [];
        foreach ($manifests as $manifest) {
            $entries = $manifest->claim->other['redacted_assertions'] ?? [];
            foreach (is_array($entries) ? $entries : [] as $entry) {
                if (is_string($entry) && str_starts_with($entry, self::URI_PREFIX.'/c2pa/')) {
                    $redactions[] = $entry;
                }
            }
        }

        return array_values(array_unique($redactions));
    }

    /**
     * This manifest with the store's redactions that name it, its references checked against those in
     * effect.
     *
     * @param  list<string>  $redactions  the entries in effect (SPEC-035 amendment 6)
     * @param  list<string>|null  $declared  every entry a reached claim declares; null: the same as $redactions
     */
    public function withRedactions(array $redactions, ?array $declared = null): self
    {
        $prefix = sprintf('%s/c2pa/%s/', self::URI_PREFIX, $this->label);
        $redacted = self::naming($redactions, $prefix);
        [$assertions, $box, $assertionStore] = $this->withoutPlaceholders($redacted, $prefix);
        $manifest = new self($this->label, $this->claim, $assertions, $box, $assertionStore, $this->claimBox, $this->signatureBox, $this->isUpdateManifest, $redacted, self::naming($declared ?? $redactions, $prefix));
        $manifest->checkReferences();

        return $manifest;
    }

    /**
     * The assertions, the manifest box and the assertion store with every redacted placeholder set
     * aside, so that each is read as a removed box: not hashed, not `assertion.notRedacted`, not
     * undeclared, not read as the assertion its label names (SPEC-035 amendment 8; C2PA 2.5 §14.10.3).
     * Only the box a reference resolves to, the first with its label, is a candidate.
     *
     * @param  list<string>  $redacted  this manifest's assertions redacted with effect
     * @return array{0: array<int|string, Assertion>, 1: Superbox, 2: Superbox}
     */
    private function withoutPlaceholders(array $redacted, string $prefix): array
    {
        $aside = [];
        foreach ($redacted as $uri) {
            $path = substr($uri, strlen($prefix));
            if (! str_starts_with($path, 'c2pa.assertions/')) {
                continue;
            }
            $label = substr($path, strlen('c2pa.assertions/'));
            $box = $this->assertionStore->child($label);
            if ($box !== null && self::isPlaceholder($box)) {
                $aside[] = $box;
            }
        }
        if ($aside === []) {
            return [$this->assertions, $this->box, $this->assertionStore];
        }

        $assertionStore = $this->assertionStore->withChildren(array_values(array_filter($this->assertionStore->children, static fn ($child): bool => ! in_array($child, $aside, true))));
        $old = $this->assertionStore;
        $box = $this->box->withChildren(array_map(static fn ($child) => $child === $old ? $assertionStore : $child, $this->box->children));
        $assertions = array_filter($this->assertions, static fn (Assertion $assertion): bool => ! in_array($assertion->box, $aside, true));

        return [$assertions, $box, $assertionStore];
    }

    /**
     * C2PA 2.5 §14.10.3: the assertion's content boxes replaced by a single UUID content box whose ID is
     * the C2PA Redaction UUID and whose data is zero or more 0x00 bytes; a padding box beside it holds
     * only zeros. Any other ID, a second content box or any other box is not a placeholder (amendment 8,
     * open question 5: the letter of 2.5, stricter than c2pa-rs).
     */
    private static function isPlaceholder(Superbox $box): bool
    {
        $uuids = 0;
        foreach ($box->children as $child) {
            if ($child instanceof ContentBox && $child->type === 'uuid' && strlen($child->data) >= 16
                && substr($child->data, 0, 16) === self::REDACTION_UUID && trim(substr($child->data, 16), "\0") === '') {
                $uuids++;
            } elseif (! ($child instanceof UnknownBox && $child->type === 'free' && trim(substr($child->bytes, 8), "\0") === '')) {
                return false;
            }
        }

        return $uuids === 1;
    }

    /**
     * The entries that name an assertion of the manifest with this prefix.
     *
     * @param  list<string>  $uris
     * @return list<string>
     */
    private static function naming(array $uris, string $prefix): array
    {
        $mine = [];
        foreach ($uris as $uri) {
            if (str_starts_with($uri, $prefix)) {
                $mine[] = $uri;
            }
        }

        return $mine;
    }

    /**
     * c2pa-rs's to_normalized_uri: a path written `c2pa/…`, without the leading slash, is read from the
     * store's root (the form of C2PA 1.0–2.1's examples and of Bing Image Creator; SPEC-042, ADR-0005).
     */
    private static function normalized(string $uri): string
    {
        return str_starts_with($uri, self::URI_PREFIX.'c2pa/') ? self::URI_PREFIX.'/'.substr($uri, strlen(self::URI_PREFIX)) : $uri;
    }

    /** A URI of this manifest in its absolute form: a relative one is read against this manifest (§14.2). */
    public function absoluteUri(string $uri): string
    {
        $uri = self::normalized($uri);
        if (! str_starts_with($uri, self::URI_PREFIX) || str_starts_with($uri, self::URI_PREFIX.'/')) {
            return $uri;
        }

        return sprintf('%s/c2pa/%s/%s', self::URI_PREFIX, $this->label, substr($uri, strlen(self::URI_PREFIX)));
    }

    /** Whether a reference names an assertion the store declares redacted. */
    public function isRedacted(string $uri): bool
    {
        return in_array($this->absoluteUri($uri), $this->redacted, true);
    }

    /** The manifest as read, its references not yet checked: ManifestStore needs every claim before it can check any. */
    public static function read(Superbox $box, ?CborBudget $budget = null): self
    {
        $budget ??= new CborBudget;
        $label = $box->description->label;
        $manifestUrl = sprintf('self#jumbf=/c2pa/%s', $label);
        $assertionStore = self::theOne($box, JumbfParser::UUID_ASSERTION_STORE, 'c2pa.assertions', 'assertion store', 'assertion stores', $label, StatusCode::ClaimMalformed, $manifestUrl);
        $claims = array_values(array_filter($box->superboxes(), static fn (Superbox $child): bool => $child->description->uuid === JumbfParser::UUID_CLAIM));
        if (count($claims) !== 1) {
            throw new ManifestException(
                sprintf('manifest %s: %d claim boxes, expected one', $label, count($claims)),
                count($claims) === 0 ? StatusCode::ClaimMissing : StatusCode::ClaimMultiple,
                null,
                count($claims) === 0 ? $manifestUrl : sprintf('%s/%s', $manifestUrl, $claims[0]->description->label),
            );
        }
        $claimBox = $claims[0];
        $claimUrl = sprintf('%s/%s', $manifestUrl, $claimBox->description->label);
        $signatureUrl = sprintf('%s/c2pa.signature', $manifestUrl);
        $signatureBox = self::theOne($box, JumbfParser::UUID_CLAIM_SIGNATURE, 'c2pa.signature', 'signature box', 'signature boxes', $label, StatusCode::ClaimSignatureMissing, $signatureUrl);

        $claim = self::at($claimUrl, static function () use ($claimBox, $label, $budget): Claim {
            $version = match ($claimBox->description->label) {
                'c2pa.claim' => 1,
                'c2pa.claim.v2' => 2,
                default => throw new ManifestException(sprintf(
                    'claim label %s at offset %d is neither c2pa.claim nor c2pa.claim.v2',
                    $claimBox->description->label,
                    $claimBox->description->offset,
                ), StatusCode::ClaimMalformed),
            };
            $claimData = self::singleCbor($claimBox, 'claim box', $label, StatusCode::ClaimMalformed);
            $claimMap = self::decodeCbor($claimData, sprintf('manifest %s: the claim', $label), $budget, StatusCode::ClaimCborInvalid);
            if (! is_array($claimMap) || array_is_list($claimMap)) {
                throw new ManifestException(sprintf('manifest %s: the claim is not a CBOR map', $label), StatusCode::ClaimCborInvalid);
            }

            return Claim::fromMap($version, $claimMap);
        });
        self::at($signatureUrl, static fn (): string => self::singleCbor($signatureBox, 'signature box', $label, StatusCode::ClaimSignatureMissing));
        // a version 2 manifest is labelled with a C2PA URN, or the urn:uuid form Appendix C deprecates and validators
        // are encouraged to accept, as c2pa-rs accepts it (C2PA 2.4 §8.1, C.1; SPEC-007 amendments 7 and 8)
        if ($claim->version === 2 && preg_match(self::C2PA_URN, $label) !== 1 && preg_match(self::UUID_URN, $label) !== 1) {
            throw new ManifestException(sprintf('manifest label %s is neither a C2PA URN (urn:c2pa:<UUID>[:<generator>[:<version>_<reason>]], C2PA 2.4 §8.1) nor the deprecated urn:uuid form', $label), StatusCode::ClaimMalformed, null, $manifestUrl);
        }

        $assertions = [];
        foreach ($assertionStore->superboxes() as $assertionBox) {
            $assertionLabel = $assertionBox->description->label;
            if (isset($assertions[$assertionLabel])) {
                // a second box with one label: a reference resolves to the first (resolve()), so every check
                // reads that one; HashedUriCheck reports this one as undeclared (SPEC-007 amendment 9)
                continue;
            }
            $data = self::at(sprintf('%s/c2pa.assertions/%s', $manifestUrl, $assertionLabel), static fn (): mixed => self::assertionData($assertionBox, $budget));
            $assertions[$assertionLabel] = new Assertion($assertionLabel, $assertionBox, $data);
        }

        return new self($label, $claim, $assertions, $box, $assertionStore, $claimBox, $signatureBox, $box->description->uuid === JumbfParser::UUID_UPDATE_MANIFEST);
    }

    /** The bytes of the claim's cbor box: what the signature covers (M3). */
    public function claimBytes(): string
    {
        return $this->claimBox->contentBoxes()[0]->data;
    }

    /** The bytes of the signature's cbor box: the COSE_Sign1 (M3). */
    public function signatureBytes(): string
    {
        return $this->signatureBox->contentBoxes()[0]->data;
    }

    /**
     * The superbox a JUMBF URI names: `self#jumbf=/c2pa/<manifest>/…` from
     * the store's root, anything else relative to this manifest; each
     * segment a superbox label.
     */
    public function resolve(string $uri): Superbox
    {
        if (! str_starts_with($uri, self::URI_PREFIX)) {
            throw new ManifestException(sprintf('URI %s does not start with %s', $uri, self::URI_PREFIX), StatusCode::AssertionMissing);
        }
        $path = substr(self::normalized($uri), strlen(self::URI_PREFIX));   // messages keep the URI as written
        if (str_starts_with($path, '/c2pa/')) {
            $segments = explode('/', substr($path, strlen('/c2pa/')));
            $first = array_shift($segments);
            if ($first !== $this->label) {
                throw new ManifestException(sprintf('URI %s refers to another manifest (%s); cross-manifest references are not supported yet', $uri, (string) $first), StatusCode::AssertionMissing);
            }
        } else {
            $segments = explode('/', $path);
        }

        $box = $this->box;
        foreach ($segments as $segment) {
            $next = $box->child($segment);
            if ($next === null) {
                foreach ($box->children as $child) {
                    if ($child instanceof UnknownBox && $child->label === $segment) {
                        throw new ManifestException(sprintf('URI %s resolves to an unknown box (UUID %s)', $uri, (string) $child->uuid), StatusCode::AssertionMissing);
                    }
                }
                throw new ManifestException(sprintf('URI %s does not resolve to a box (no %s)', $uri, $segment), StatusCode::AssertionMissing);
            }
            $box = $next;
        }

        return $box;
    }

    /** Every reference in the claim must land where the spec says (SPEC-007 AC4, AC10). */
    private function checkReferences(): void
    {
        try {
            $signatureTarget = $this->resolve($this->claim->signatureUri);
        } catch (ManifestException $e) {
            throw new ManifestException($e->getMessage(), StatusCode::ClaimSignatureMissing, $e);
        }
        if ($signatureTarget !== $this->signatureBox) {
            throw new ManifestException(sprintf('manifest %s: signature URI %s does not name the signature box', $this->label, $this->claim->signatureUri), StatusCode::ClaimSignatureMissing);
        }
        foreach ([...$this->claim->createdAssertions, ...$this->claim->gatheredAssertions] as $reference) {
            // SPEC-040: an entry naming another manifest's assertion store (C2PA 2.4 §15.10.3.1), whether
            // or not that manifest is in the store, on the entry as written — as c2pa-rs's assertion loop;
            // a slash-less entry read as c2pa-rs normalises it first (SPEC-042)
            if (preg_match('#\A'.preg_quote(self::URI_PREFIX, '#').'/c2pa/([^/]+)/#', self::normalized($reference->url), $m) === 1 && $m[1] !== $this->label) {
                throw new ManifestException(sprintf('assertion reference to external assertion store: %s', $reference->url), StatusCode::AssertionOutsideManifest, null, $reference->url);
            }
            try {
                $target = $this->resolve($reference->url);
            } catch (ManifestException $e) {
                if ($this->isRedacted($reference->url)) {
                    continue;   // redacted and removed: a valid form of redaction (SPEC-035; §15.11.3.3.1)
                }
                throw $e;
            }
            if (! in_array($target, $this->assertionStore->superboxes(), true)) {
                throw new ManifestException(sprintf('URI %s is not in the assertion store', $reference->url), StatusCode::AssertionMissing);
            }
        }
    }

    /**
     * Runs $build; a ManifestException thrown inside leaves with the URI of the
     * box being read, unless it already names one (SPEC-007 amendment 3).
     *
     * @template T
     *
     * @param  callable(): T  $build
     * @return T
     */
    private static function at(string $url, callable $build): mixed
    {
        try {
            return $build();
        } catch (ManifestException $e) {
            throw $e->at($url);
        }
    }

    /** The one child superbox with this UUID and label. */
    private static function theOne(Superbox $box, string $uuid, string $label, string $what, string $whats, string $manifestLabel, StatusCode $status, string $url): Superbox
    {
        $matches = array_values(array_filter(
            $box->superboxes(),
            static fn (Superbox $child): bool => $child->description->uuid === $uuid && $child->description->label === $label,
        ));
        if (count($matches) === 0) {
            throw new ManifestException(sprintf('manifest %s: no %s (%s)', $manifestLabel, $what, $label), $status, null, $url);
        }
        if (count($matches) > 1) {
            throw new ManifestException(sprintf('manifest %s: %d %s (%s), expected one', $manifestLabel, count($matches), $whats, $label), $status, null, $url);
        }

        return $matches[0];
    }

    /** The data of a superbox that must hold exactly one cbor content box (C2PA 2.4 §11.1.4.4). */
    private static function singleCbor(Superbox $box, string $what, string $manifestLabel, StatusCode $status): string
    {
        $content = $box->contentBoxes();
        if (count($content) !== 1 || $content[0]->type !== 'cbor') {
            throw new ManifestException(sprintf(
                'manifest %s: the %s holds %d content boxes, expected one cbor box',
                $manifestLabel,
                $what,
                count($content),
            ), $status);
        }

        return $content[0]->data;
    }

    private static function decodeCbor(string $data, string $what, CborBudget $budget, StatusCode $status = StatusCode::GeneralError): mixed
    {
        try {
            return (new CborDecoder)->decode($data, $budget);
        } catch (CborException $e) {
            // SPEC-088 amendment 1: a limit or an item outside the subset is not invalid CBOR; it stays general.error
            // where the caller's code is assertion.cbor.invalid (the claim keeps claim.cbor.invalid, SPEC-013)
            if ($e->getCode() === CborException::LIMIT && $status === StatusCode::AssertionCborInvalid) {
                throw new ManifestException(sprintf('%s: CBOR beyond what this verifier decodes: %s', $what, $e->getMessage()), StatusCode::GeneralError, $e);
            }

            throw new ManifestException(sprintf('%s: invalid CBOR: %s', $what, $e->getMessage()), $status, $e);
        }
    }

    /** An assertion's data by the kind of content box it holds: one kind, one box. */
    private static function assertionData(Superbox $box, CborBudget $budget): mixed
    {
        $label = $box->description->label;
        $byType = [];
        foreach ($box->contentBoxes() as $content) {
            $byType[$content->type][] = $content;
        }
        $kinds = array_keys($byType);
        if ($kinds === ['cbor']) {
            return self::decodeCbor(self::only($byType['cbor'], $label), sprintf('assertion %s', $label), $budget, StatusCode::AssertionCborInvalid);   // SPEC-088
        }
        if ($kinds === ['json']) {
            $json = self::only($byType['json'], $label);
            if (strlen($json) > self::MAX_JSON_BYTES) {
                throw new ManifestException(sprintf('assertion %s: the JSON is %d bytes; this verifier decodes at most %d (SPEC-045)', $label, strlen($json), self::MAX_JSON_BYTES), StatusCode::AssertionJsonInvalid);
            }
            try {
                $data = json_decode($json, true, 64, JSON_THROW_ON_ERROR);
            } catch (\JsonException $e) {
                throw new ManifestException(sprintf('assertion %s: invalid JSON: %s', $label, $e->getMessage()), StatusCode::AssertionJsonInvalid, $e);
            }
            try {
                self::charge($data, $budget);
            } catch (CborException $e) {
                throw new ManifestException(sprintf('assertion %s: its JSON goes beyond the limit of %d CBOR items for this manifest store (SPEC-043, SPEC-045)', $label, $budget->items), StatusCode::GeneralError, $e);
            }

            return $data;
        }
        if ($kinds === ['bfdb', 'bidb']) {
            return new EmbeddedFile(self::mediaType(self::only($byType['bfdb'], $label), $label), self::only($byType['bidb'], $label));
        }
        if ($kinds === ['uuid']) {
            return new CborBytes(self::only($byType['uuid'], $label));
        }
        throw new ManifestException(sprintf('assertion %s: content boxes of kind %s are not a known assertion shape', $label, $kinds === [] ? '(none)' : implode('+', $kinds)));
    }

    /** @param list<ContentBox> $boxes */
    private static function only(array $boxes, string $label): string
    {
        if (count($boxes) !== 1) {
            throw new ManifestException(sprintf('assertion %s: %d %s boxes, expected one', $label, count($boxes), $boxes[0]->type));
        }

        return $boxes[0]->data;
    }

    /**
     * Every key, value, array and object of decoded JSON, charged to the store's budget as a CBOR item
     * is (SPEC-045 AC1): JSON and CBOR share one budget.
     */
    private static function charge(mixed $data, CborBudget $budget): void
    {
        $budget->take(0);
        if (! is_array($data)) {
            return;
        }
        $keyed = ! array_is_list($data);
        foreach ($data as $value) {
            if ($keyed) {
                $budget->take(0);
            }
            self::charge($value, $budget);
        }
    }

    /** The media type of an embedded-file description box: a toggles byte, then the type, NUL-terminated. */
    private static function mediaType(string $bfdb, string $label): string
    {
        // the length first: strpos() throws ValueError on an offset past the end (SPEC-045 AC4)
        $end = strlen($bfdb) < 2 ? false : strpos($bfdb, "\0", 1);
        if ($end === false) {
            throw new ManifestException(sprintf('assertion %s: the embedded-file description has no media type', $label));
        }

        $type = substr($bfdb, 1, $end - 1);

        // SPEC-043 AC3: a media type that is not UTF-8 reads as empty, as c2patool renders it; it goes
        // into the report, which is JSON, and it binds nothing (the assertion's hash covers the box)
        return mb_check_encoding($type, 'UTF-8') ? $type : '';
    }
}
