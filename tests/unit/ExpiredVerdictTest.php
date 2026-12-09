<?php

declare(strict_types=1);

namespace C2paCheck\Tests\Unit;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

/**
 * SPEC-013 AC1-AC3 at unit level: the verdict `expired` and the time-stamp
 * facts stored with every check. The report shapes are those the verifier
 * 0.13.0 gave on 2026-12-09 for the Lightroom, Pixel 10, Amazon and Bing
 * files of its corpus (docs/measurements/2026-12-09-real-world-files.md);
 * fixture F is the neutral file signed with a one-minute test certificate.
 *
 * @phpstan-type Summary array{format: string, has_manifest: bool, state: string,
 *     failures: list<array{code: string, url: string}>, version: string,
 *     timestamp_status?: string, signed_at?: string|null}
 */
#[Group('SPEC-013')]
#[RunTestsInSeparateProcesses]
final class ExpiredVerdictTest extends TestCase
{
    private const PLUGIN = __DIR__ . '/../../plugin/c2pa_check';
    private const IMAGES = __DIR__ . '/../fixtures/images';
    private const EXPIRED = 'signingCredential.expired';
    private const UNTRUSTED = 'signingCredential.untrusted';

    /** @var list<array<string, string|int|null>> */
    private array $stored = [];

    protected function setUp(): void
    {
        require_once self::PLUGIN . '/include/verification.php';
    }

    /**
     * @param list<string> $codes
     * @return list<array{code: string, url: string}>
     */
    private static function failures(array $codes): array
    {
        return array_map(static fn (string $code): array => ['code' => $code, 'url' => 'self#jumbf=/c2pa/x'], $codes);
    }

    /**
     * @param list<string> $codes
     * @return Summary
     */
    private static function summary(
        string $state,
        array $codes,
        string $timestamp = 'none',
        ?string $signedAt = null,
    ): array {
        return [
            'format' => 'jpeg',
            'has_manifest' => true,
            'state' => $state,
            'failures' => self::failures($codes),
            'version' => '0.13.0',
            'timestamp_status' => $timestamp,
            'signed_at' => $signedAt,
        ];
    }

    /**
     * @param Summary $summary
     * @return array<string, string|int|null>
     */
    private function check(array $summary, string $file = 'C-signed.jpg'): array
    {
        $this->stored = [];
        c2pa_check_verify_resource(
            7,
            static fn (): array => ['operational' => true, 'checks' => []],
            static fn (int $ref): string => self::IMAGES . '/' . $file,
            static fn ($stream): array => $summary,
            function (int $ref, array $row): void {
                $this->stored[] = $row;
            },
            static fn (): string => '2026-12-09 12:00:00',
        );
        self::assertCount(1, $this->stored);
        return $this->stored[0];
    }

    // --- AC1: expired, with a time-stamp ---

    #[Test]
    public function ac1ExpiredAndUntrustedWithAnUntrustedTimeStampIsExpired(): void
    {
        $summary = self::summary('Invalid', [self::EXPIRED, self::UNTRUSTED], 'untrusted', '2026-04-25 09:46:07');
        $row = $this->check($summary);

        self::assertSame('expired', $row['status']);
        self::assertSame('untrusted', $row['timestamp_status']);
        self::assertSame('2026-04-25 09:46:07', $row['signed_at']);
        self::assertSame(
            json_encode(self::failures([self::EXPIRED, self::UNTRUSTED]), JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES),
            $row['failure_codes'],
            'the failure codes are stored as before'
        );
    }

    #[Test]
    public function ac1ExpiredAloneIsExpiredToo(): void
    {
        self::assertSame('expired', $this->check(self::summary('Invalid', [self::EXPIRED]))['status']);
        $twice = self::summary('Invalid', [self::EXPIRED, self::EXPIRED, self::UNTRUSTED]);
        self::assertSame('expired', $this->check($twice)['status']);
    }

    #[Test]
    public function ac1TheTimeStampStatusFromTheMeasuredCodes(): void
    {
        // Lightroom, Pixel 10, Amazon and Bing: validated, untrusted.
        self::assertSame('untrusted', c2pa_check_timestamp_status(
            ['timeStamp.validated', 'assertion.hashedURI.match', 'assertion.dataHash.match'],
            ['timeStamp.untrusted', 'signingCredential.ocsp.skipped'],
            [self::EXPIRED, self::UNTRUSTED],
        ));
        // Nikon and fixture F: no time-stamp code.
        self::assertSame('none', c2pa_check_timestamp_status(
            ['assertion.hashedURI.match', 'assertion.dataHash.match'],
            ['signingCredential.ocsp.skipped'],
            [self::EXPIRED, self::UNTRUSTED],
        ));
        self::assertSame('trusted', c2pa_check_timestamp_status(['timeStamp.validated'], ['timeStamp.trusted'], []));
        self::assertSame('trusted', c2pa_check_timestamp_status(['timeStamp.trusted'], [], []));
    }

    #[Test]
    public function ac1TheSigningTimeInUtc(): void
    {
        self::assertSame('2026-04-25 09:46:07', c2pa_check_signed_at('untrusted', '2026-04-25T09:46:07+00:00'));
        self::assertSame('2026-04-25 07:46:07', c2pa_check_signed_at('trusted', '2026-04-25T09:46:07+02:00'));
        self::assertSame('2025-09-19 21:57:51', c2pa_check_signed_at('untrusted', '2025-09-19T21:57:51Z'));
        self::assertNull(c2pa_check_signed_at('none', '2026-04-25T09:46:07+00:00'), 'no time without a time-stamp');
        self::assertNull(c2pa_check_signed_at('untrusted', null));
        self::assertNull(c2pa_check_signed_at('untrusted', 'yesterday'));
        self::assertNull(c2pa_check_signed_at('untrusted', '2026-02-30T10:00:00+00:00'), 'not a real date');
        self::assertNull(c2pa_check_signed_at('untrusted', 12345));
    }

    // --- AC2 at unit level: fixture F through the real verifier ---

    #[Test]
    public function ac2FixtureFIsExpiredWithoutATimeStamp(): void
    {
        require_once self::PLUGIN . '/include/autoload.php';
        c2pa_check_register_autoloader(self::PLUGIN . '/vendor/provemark/c2pa-verifier/src');
        $stream = fopen(self::IMAGES . '/F-signed-expired.jpg', 'rb');
        self::assertIsResource($stream);
        try {
            $summary = c2pa_check_verify_stream($stream);
        } finally {
            fclose($stream);
        }

        self::assertSame('Invalid', $summary['state']);
        $codes = array_column($summary['failures'], 'code');
        sort($codes);
        self::assertSame([self::EXPIRED, self::UNTRUSTED], $codes);
        self::assertSame('none', $summary['timestamp_status']);
        self::assertNull($summary['signed_at']);

        $row = $this->check($summary, 'F-signed-expired.jpg');
        self::assertSame('expired', $row['status']);
        self::assertSame('none', $row['timestamp_status']);
        self::assertNull($row['signed_at']);
    }

    #[Test]
    public function ac2TheSignedFixtureCHasNoTimeStamp(): void
    {
        require_once self::PLUGIN . '/include/autoload.php';
        c2pa_check_register_autoloader(self::PLUGIN . '/vendor/provemark/c2pa-verifier/src');
        $stream = fopen(self::IMAGES . '/C-signed.jpg', 'rb');
        self::assertIsResource($stream);
        try {
            $summary = c2pa_check_verify_stream($stream);
        } finally {
            fclose($stream);
        }

        self::assertSame('none', $summary['timestamp_status']);
        self::assertNull($summary['signed_at']);
    }

    // --- AC3: everything else stays as it was ---

    /** @return iterable<string, array{string, list<string>, string}> */
    public static function notExpired(): iterable
    {
        yield 'Truepic: content changed too' => [
            'Invalid', [self::EXPIRED, self::UNTRUSTED, 'assertion.dataHash.mismatch'], 'invalid',
        ];
        yield 'E-changed: no expired code' => ['Invalid', [self::UNTRUSTED, 'assertion.dataHash.mismatch'], 'invalid'];
        yield 'signature broken' => ['Invalid', [self::EXPIRED, 'claimSignature.mismatch'], 'invalid'];
        yield 'untrusted only, Invalid' => ['Invalid', [self::UNTRUSTED], 'invalid'];
        yield 'no failure codes, Invalid' => ['Invalid', [], 'invalid'];
        yield 'general error' => ['Invalid', [self::EXPIRED, 'general.error'], 'invalid'];
        yield 'Valid with expired listed' => ['Valid', [self::EXPIRED, self::UNTRUSTED], 'valid'];
        yield 'Trusted' => ['Trusted', [self::EXPIRED], 'trusted'];
    }

    /** @param list<string> $codes */
    #[Test]
    #[DataProvider('notExpired')]
    public function ac3EverythingElseKeepsItsSpec002Verdict(string $state, array $codes, string $expected): void
    {
        $row = $this->check(self::summary($state, $codes, 'untrusted', '2026-04-25 09:46:07'));

        self::assertSame($expected, $row['status']);
        self::assertSame('untrusted', $row['timestamp_status'], 'still recorded');
    }

    #[Test]
    public function ac3UnknownOrMalformedTimeStampCodesAreNoneNeverTrusted(): void
    {
        $none = static fn (array $success, array $info, array $failure): string
            => c2pa_check_timestamp_status($success, $info, $failure);
        $v = 'timeStamp.validated';
        $u = 'timeStamp.untrusted';
        self::assertSame('none', $none([], [], []));
        self::assertSame('none', $none([$v], [], []), 'validated alone says nothing about trust');
        self::assertSame('none', $none([], [$u], []), 'untrusted without validated');
        self::assertSame('none', $none(['timeStamp.Trusted', 'TIMESTAMP.VALIDATED'], [$u . ' '], []));
        self::assertSame('none', $none([$v], ['timeStamp.trusted'], ['timeStamp.mismatch']), 'a failing time-stamp');
        self::assertSame('none', $none([$v], [$u], ['timeStamp.malformed']));
        self::assertSame('none', $none([$v], [$u], ['timeStamp.outsideValidity']));
        self::assertSame('none', c2pa_check_timestamp_status([1, null, ['timeStamp.trusted']], [false], []));
    }

    #[Test]
    public function ac3ASummaryWithoutTimeStampFactsRecordsNone(): void
    {
        $summary = self::summary('Invalid', [self::EXPIRED]);
        unset($summary['timestamp_status'], $summary['signed_at']);

        $row = $this->check($summary);

        self::assertSame('expired', $row['status']);
        self::assertSame('none', $row['timestamp_status']);
        self::assertNull($row['signed_at']);
    }

    #[Test]
    public function ac3NoSigningTimeWithoutATimeStampAndUnknownStatusIsNone(): void
    {
        $row = $this->check(self::summary('Invalid', [self::EXPIRED], 'none', '2026-04-25 09:46:07'));
        self::assertSame('none', $row['timestamp_status']);
        self::assertNull($row['signed_at'], 'a time only with a time-stamp');

        $row = $this->check(self::summary('Invalid', [self::EXPIRED], 'maybe', '2026-04-25 09:46:07'));
        self::assertSame('none', $row['timestamp_status'], 'an unknown status is none');
        self::assertNull($row['signed_at']);
    }

    #[Test]
    public function ac3ErrorRowsLeaveTheTimeStampFactsEmpty(): void
    {
        $this->stored = [];
        c2pa_check_verify_resource(
            7,
            static fn (): array => ['operational' => true, 'checks' => []],
            static fn (int $ref): bool => false,
            static fn ($stream): array => self::summary('Valid', []),
            function (int $ref, array $row): void {
                $this->stored[] = $row;
            },
        );

        self::assertSame('error', $this->stored[0]['status']);
        self::assertArrayHasKey('timestamp_status', $this->stored[0]);
        self::assertNull($this->stored[0]['timestamp_status']);
        self::assertNull($this->stored[0]['signed_at']);
    }

    #[Test]
    public function ac3AnExpiredVerdictIsHandedToThePrivacyScan(): void
    {
        $result = c2pa_check_verify_resource(
            7,
            static fn (): array => ['operational' => true, 'checks' => []],
            static fn (int $ref): string => self::IMAGES . '/C-signed.jpg',
            static fn ($stream): array => self::summary('Invalid', [self::EXPIRED, self::UNTRUSTED]),
            static function (int $ref, array $row): void {
            },
        );

        self::assertIsArray($result, 'SPEC-003 scans the manifest of an expired file too');
    }
}
