<?php

declare(strict_types=1);

namespace C2paCheck\Tests\Unit;

use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

/**
 * SPEC-002: the decision logic of verify-on-upload, with the environment
 * check, the file lookup, the verifier and the database write injected; and
 * the adapter that turns the real verifier's report into a summary.
 *
 * @phpstan-type Summary array{format: string, has_manifest: bool, state: string,
 *     failures: list<array{code: string, url: string}>, version: string,
 *     manifest_findings?: list<array{category: string, where: string, item: string}>}
 * @phpstan-type Row array<string, string|int|null>
 */
#[Group('SPEC-002')]
#[RunTestsInSeparateProcesses]
final class VerificationTest extends TestCase
{
    private const PLUGIN = __DIR__ . '/../../plugin/c2pa_check';
    private const IMAGES = __DIR__ . '/../fixtures/images';
    private const NOW = '2026-12-08 12:00:00';

    /** @var list<array{int, Row}> */
    private array $stored = [];
    private int $verifyCalls = 0;
    /** @var list<string> */
    private array $tempFiles = [];

    protected function setUp(): void
    {
        require_once self::PLUGIN . '/include/verification.php';
    }

    protected function tearDown(): void
    {
        foreach ($this->tempFiles as $file) {
            @unlink($file);
        }
    }

    private function tempFile(string $bytes): string
    {
        $file = (string) tempnam(sys_get_temp_dir(), 'c2pa-check-');
        file_put_contents($file, $bytes);
        $this->tempFiles[] = $file;
        return $file;
    }

    /**
     * Runs the decision logic for resource 7 with the given file and verifier.
     *
     * @param string|false $path
     * @param callable(resource): Summary $verify
     */
    private function verifyResource(string|false $path, callable $verify, bool $operational = true): void
    {
        c2pa_check_verify_resource(
            7,
            static fn (): array => ['operational' => $operational, 'checks' => []],
            static fn (int $ref): string|false => $ref === 7 ? $path : false,
            function ($stream) use ($verify): array {
                $this->verifyCalls++;
                return $verify($stream);
            },
            function (int $ref, array $row): void {
                $this->stored[] = [$ref, $row];
            },
            static fn (): string => self::NOW,
        );
    }

    /**
     * @param list<array{code: string, url: string}> $failures
     * @return callable(resource): Summary
     */
    private static function summary(string $format, bool $hasManifest, string $state, array $failures = []): callable
    {
        return static fn ($stream): array => [
            'format' => $format,
            'has_manifest' => $hasManifest,
            'state' => $state,
            'failures' => $failures,
            'version' => '0.12.1',
        ];
    }

    /** @return Row */
    private function onlyRow(): array
    {
        self::assertCount(1, $this->stored, 'exactly one row written');
        self::assertSame(7, $this->stored[0][0]);
        return $this->stored[0][1];
    }

    // --- Mapping (Scope "Mapping"; AC1-AC5 at unit level) ---

    #[Test]
    public function signedFileIsValidWithFileFacts(): void
    {
        $path = self::IMAGES . '/C-signed.jpg';
        $failure = ['code' => 'signingCredential.untrusted', 'url' => 'self#jumbf=/c2pa/urn:c2pa:x/c2pa.signature'];

        $this->verifyResource($path, self::summary('jpeg', true, 'Valid', [$failure]));

        self::assertSame([
            'status' => 'valid',
            'has_manifest' => 1,
            'format' => 'jpeg',
            'failure_codes' => json_encode([$failure], JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES),
            'error' => null,
            'file_sha256' => hash_file('sha256', $path),
            'file_size' => filesize($path),
            'verifier_version' => '0.12.1',
            'verified_at' => self::NOW,
            // SPEC-013: a summary without time-stamp facts records none
            'timestamp_status' => 'none',
            'signed_at' => null,
            // SPEC-016: a summary without a signer records that there is none
            'signer_organization' => '',
            'signer_name' => '',
            'trust_lists' => '', // SPEC-035: checked without
            'without_lists' => null,
            'parts_only' => 0, // SPEC-001 amendment 6
        ], $this->onlyRow());
    }

    #[Test]
    public function trustedAndInvalidFollowTheVerifierState(): void
    {
        $path = self::IMAGES . '/C-signed.jpg';
        $this->verifyResource($path, self::summary('jpeg', true, 'Trusted'));
        $mismatch = ['code' => 'assertion.dataHash.mismatch', 'url' => 'u'];
        $this->verifyResource($path, self::summary('jpeg', true, 'Invalid', [$mismatch]));

        self::assertSame('trusted', $this->stored[0][1]['status']);
        self::assertSame('invalid', $this->stored[1][1]['status']);
    }

    #[Test]
    public function ac2NoManifestIsNone(): void
    {
        $this->verifyResource(self::IMAGES . '/A-plain.jpg', self::summary('jpeg', false, 'Invalid'));

        $row = $this->onlyRow();
        self::assertSame('none', $row['status']);
        self::assertSame(0, $row['has_manifest']);
        self::assertSame('[]', $row['failure_codes']);
    }

    #[Test]
    public function ac5UnknownFormatIsUnsupported(): void
    {
        $path = $this->tempFile("plain text, no credentials\n");

        $generalError = ['code' => 'general.error', 'url' => ''];
        $this->verifyResource($path, self::summary('unknown', false, 'Invalid', [$generalError]));

        $row = $this->onlyRow();
        self::assertSame('unsupported', $row['status']);
        self::assertSame(0, $row['has_manifest']);
    }

    #[Test]
    public function anUnexpectedVerifierStateIsAnError(): void
    {
        $this->verifyResource(self::IMAGES . '/C-signed.jpg', self::summary('jpeg', true, 'Maybe'));

        $row = $this->onlyRow();
        self::assertSame('error', $row['status']);
        self::assertSame('verifier_exception', $row['error']);
    }

    // --- AC8: the plugin cannot finish ---

    #[Test]
    public function ac8MissingFileIsStoredAsError(): void
    {
        $missing = sys_get_temp_dir() . '/c2pa-check-no-such-file-' . bin2hex(random_bytes(4));
        $this->verifyResource($missing, self::summary('jpeg', true, 'Valid'));

        $row = $this->onlyRow();
        self::assertSame('error', $row['status']);
        self::assertSame('file_missing', $row['error']);
        self::assertNull($row['file_sha256']);
        self::assertSame(0, $this->verifyCalls);
    }

    #[Test]
    public function ac8NoPathIsStoredAsFileMissing(): void
    {
        $this->verifyResource(false, self::summary('jpeg', true, 'Valid'));

        self::assertSame('file_missing', $this->onlyRow()['error']);
        self::assertSame(0, $this->verifyCalls);
    }

    #[Test]
    public function ac8UnreadableFileIsStoredAsError(): void
    {
        if (function_exists('posix_geteuid') && posix_geteuid() === 0) {
            self::markTestSkipped('root can read a file without read permission');
        }
        $path = $this->tempFile('bytes');
        chmod($path, 0000);

        $this->verifyResource($path, self::summary('jpeg', true, 'Valid'));

        $row = $this->onlyRow();
        self::assertSame('error', $row['status']);
        self::assertSame('file_unreadable', $row['error']);
        self::assertSame(0, $this->verifyCalls);
    }

    #[Test]
    public function ac8VerifierExceptionIsStoredAsErrorWithFileFacts(): void
    {
        $path = self::IMAGES . '/C-signed.jpg';

        $this->verifyResource($path, static function ($stream): array {
            throw new \RuntimeException('boom: Test Person (fictitious)');
        });

        $row = $this->onlyRow();
        self::assertSame('error', $row['status']);
        self::assertSame('verifier_exception', $row['error']);
        self::assertSame(hash_file('sha256', $path), $row['file_sha256']);
        self::assertStringNotContainsString('boom', (string) json_encode($row));
    }

    // --- AC9: not operational ---

    #[Test]
    public function ac9NotOperationalDoesNothing(): void
    {
        $this->verifyResource(self::IMAGES . '/C-signed.jpg', self::summary('jpeg', true, 'Valid'), operational: false);

        self::assertSame(0, $this->verifyCalls);
        self::assertSame([], $this->stored);
        self::assertFalse(class_exists('Provemark\\C2paVerifier\\Verifier\\Verifier', false));
    }

    // --- The adapter, against the real verifier ---

    /** @return Summary */
    private static function realSummary(string $path): array
    {
        require_once self::PLUGIN . '/include/autoload.php';
        c2pa_check_register_autoloader(self::PLUGIN . '/vendor/provemark/c2pa-verifier/src');
        $stream = fopen($path, 'rb');
        self::assertIsResource($stream);
        try {
            return c2pa_check_verify_stream($stream);
        } finally {
            fclose($stream);
        }
    }

    /**
     * @param Summary $summary
     * @return list<string>
     */
    private static function codes(array $summary): array
    {
        return array_column($summary['failures'], 'code');
    }

    #[Test]
    public function adapterReadsTheSignedFixture(): void
    {
        $summary = self::realSummary(self::IMAGES . '/C-signed.jpg');

        self::assertSame('jpeg', $summary['format']);
        self::assertTrue($summary['has_manifest']);
        self::assertSame('Valid', $summary['state']);
        self::assertSame(['signingCredential.untrusted'], self::codes($summary));
        require_once __DIR__ . '/LockedVerifier.php';
        self::assertSame(LockedVerifier::version(), $summary['version']);
    }

    #[Test]
    public function adapterReadsAFileWithoutManifest(): void
    {
        $summary = self::realSummary(self::IMAGES . '/A-plain.jpg');

        self::assertSame('jpeg', $summary['format']);
        self::assertFalse($summary['has_manifest']);
        self::assertSame([], $summary['failures']);
    }

    #[Test]
    public function adapterReadsAnUnknownFormat(): void
    {
        $summary = self::realSummary($this->tempFile("plain text, no credentials\n"));

        self::assertSame('unknown', $summary['format']);
        self::assertFalse($summary['has_manifest']);
    }

    #[Test]
    public function adapterReadsADamagedSignature(): void
    {
        $bytes = (string) file_get_contents(self::IMAGES . '/C-signed.jpg');
        $at = strpos($bytes, 'c2pa.signature');
        self::assertIsInt($at);
        $bytes[$at + 200] = chr(ord($bytes[$at + 200]) ^ 0xFF);

        $summary = self::realSummary($this->tempFile($bytes));

        self::assertSame('Invalid', $summary['state']);
        self::assertContains('claimSignature.mismatch', self::codes($summary));
    }

    #[Test]
    public function ac11RowOfThePersonalFixtureHoldsNoPersonalValues(): void
    {
        require_once self::PLUGIN . '/include/autoload.php';
        c2pa_check_register_autoloader(self::PLUGIN . '/vendor/provemark/c2pa-verifier/src');

        $this->verifyResource(self::IMAGES . '/D-signed-personal.jpg', c2pa_check_verify_stream(...));

        // SPEC-016 stores the signer in its own two columns, and nowhere else
        $columns = array_diff_key($this->onlyRow(), ['signer_organization' => 0, 'signer_name' => 0]);
        $row = (string) json_encode($columns, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
        self::assertStringContainsString('"status":"valid"', $row);
        $fictitious = ['TEST-BODY-0001', 'TEST-LENS-0001', 'Test Person', '52,24.0N', '52.4', '3,36.0E', '3.6'];
        foreach ([...$fictitious, 'TEST Signer'] as $value) {
            self::assertStringNotContainsString($value, $row);
        }
    }

    // --- The table definition matches the row ---

    #[Test]
    public function dbstructColumnsMatchTheRow(): void
    {
        $this->verifyResource(self::IMAGES . '/A-plain.jpg', self::summary('jpeg', false, 'Invalid'));
        $file = self::PLUGIN . '/dbstruct/table_c2pa_check_verification.txt';
        $lines = file($file, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES);
        self::assertIsArray($lines, $file);

        $columns = array_map(static fn (string $line): string => explode(',', $line)[0], $lines);

        self::assertSame(array_merge(['resource'], array_keys($this->onlyRow())), $columns);
        self::assertSame('resource,int(11),NO,PRI,,', $lines[0]);
    }

    // --- SPEC-003: what verification hands on to the privacy scan ---

    #[Test]
    public function spec003ReturnsTheSummaryWhenAReportExists(): void
    {
        $result = c2pa_check_verify_resource(
            7,
            static fn (): array => ['operational' => true, 'checks' => []],
            static fn (int $ref): string => self::IMAGES . '/C-signed.jpg',
            self::summary('jpeg', true, 'Valid'),
            static function (int $ref, array $row): void {
            },
        );

        self::assertIsArray($result);
        self::assertTrue($result['has_manifest']);
    }

    #[Test]
    public function spec003ReturnsNullForUnsupportedErrorAndNotOperational(): void
    {
        $store = static function (int $ref, array $row): void {
        };
        $path = static fn (int $ref): string => self::IMAGES . '/C-signed.jpg';
        $on = static fn (): array => ['operational' => true, 'checks' => []];

        self::assertNull(c2pa_check_verify_resource(7, $on, $path, self::summary('unknown', false, 'Invalid'), $store));
        self::assertNull(c2pa_check_verify_resource(7, $on, $path, self::summary('jpeg', true, 'Maybe'), $store));
        $noPath = static fn (int $ref): false => false;
        self::assertNull(c2pa_check_verify_resource(7, $on, $noPath, self::summary('jpeg', true, 'Valid'), $store));
        $off = static fn (): array => ['operational' => false, 'checks' => []];
        self::assertNull(c2pa_check_verify_resource(7, $off, $path, self::summary('jpeg', true, 'Valid'), $store));
    }

    #[Test]
    public function spec003AdapterGivesTheManifestFindingsOfD(): void
    {
        $summary = self::realSummary(self::IMAGES . '/D-signed-personal.jpg');

        self::assertSame([
            ['category' => 'location', 'where' => 'manifest', 'item' => 'stds.exif/exif:GPSLatitude'],
            ['category' => 'location', 'where' => 'manifest', 'item' => 'stds.exif/exif:GPSLongitude'],
            ['category' => 'device_serial', 'where' => 'manifest', 'item' => 'stds.exif/exifEX:BodySerialNumber'],
        ], $summary['manifest_findings'] ?? null);
        self::assertSame([], self::realSummary(self::IMAGES . '/C-signed.jpg')['manifest_findings'] ?? null);
    }
}
