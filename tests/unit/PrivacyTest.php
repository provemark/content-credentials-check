<?php

declare(strict_types=1);

namespace C2paCheck\Tests\Unit;

use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

/**
 * SPEC-003: personal data in the file (ExifTool) and in the Content
 * Credentials (the verifier's report), as categories and places only.
 * ExifTool runs for real where a test says so (host and PHP 8.3 image both
 * have it); elsewhere its output is given.
 *
 * @phpstan-type Finding array{category: string, where: string, item: string}
 */
#[Group('SPEC-003')]
#[RunTestsInSeparateProcesses]
final class PrivacyTest extends TestCase
{
    private const PLUGIN = __DIR__ . '/../../plugin/c2pa_check';
    private const IMAGES = __DIR__ . '/../fixtures/images';
    private const NOW = '2026-12-08 12:00:00';
    private const FICTITIOUS = [
        'TEST-BODY-0001', 'TEST-LENS-0001', 'Test Person', '52,24.0N', '52.4', '3,36.0E', '3.6',
        'TestMake', 'TestModel', '52 deg', '3 deg',
    ];

    /** @var list<array{int, array<string, string|int|null>}> */
    private array $stored = [];
    private int $exiftoolCalls = 0;

    protected function setUp(): void
    {
        require_once self::PLUGIN . '/include/privacy.php';
    }

    /** @return list<Finding> */
    private static function bFileFindings(): array
    {
        return [
            ['category' => 'location', 'where' => 'file', 'item' => 'GPS:GPSLatitude'],
            ['category' => 'location', 'where' => 'file', 'item' => 'GPS:GPSLongitude'],
            ['category' => 'device_serial', 'where' => 'file', 'item' => 'ExifIFD:SerialNumber'],
            ['category' => 'device_serial', 'where' => 'file', 'item' => 'ExifIFD:LensSerialNumber'],
            ['category' => 'person_name', 'where' => 'file', 'item' => 'IFD0:Artist'],
        ];
    }

    /** @return list<Finding> */
    private static function dManifestFindings(): array
    {
        return [
            ['category' => 'location', 'where' => 'manifest', 'item' => 'stds.exif/exif:GPSLatitude'],
            ['category' => 'location', 'where' => 'manifest', 'item' => 'stds.exif/exif:GPSLongitude'],
            ['category' => 'device_serial', 'where' => 'manifest', 'item' => 'stds.exif/exifEX:BodySerialNumber'],
        ];
    }

    /** @return array<mixed> ExifTool's JSON for a fixture, from the real ExifTool */
    private static function exiftool(string $path): array
    {
        $json = c2pa_check_run_exiftool(escapeshellarg('exiftool'), $path);
        self::assertIsArray($json, 'ExifTool must be installed to run this test');
        return $json;
    }

    /** @return array<mixed> the verifier's report of a fixture, as toArray() gives it */
    private static function report(string $path): array
    {
        require_once self::PLUGIN . '/include/autoload.php';
        c2pa_check_register_autoloader(self::PLUGIN . '/vendor/provemark/c2pa-verifier/src');
        $stream = fopen($path, 'rb');
        self::assertIsResource($stream);
        try {
            return (new \Provemark\C2paVerifier\Verifier\Verifier())->verify($stream)->toArray();
        } finally {
            fclose($stream);
        }
    }

    // --- File findings ---

    #[Test]
    public function ac1FileFindingsOfB(): void
    {
        $json = self::exiftool(self::IMAGES . '/B-exif-personal.jpg');

        self::assertSame(self::bFileFindings(), c2pa_check_file_findings($json));
    }

    #[Test]
    public function ac2FileFindingsOfDIgnoreTheDecodedManifestGroups(): void
    {
        $json = self::exiftool(self::IMAGES . '/D-signed-personal.jpg');
        self::assertIsArray($json[0]);
        // ExifTool decodes the manifest too; the key differs by version
        // (12.76: JUMBF:JSON:ExifGPSLatitude, 13.55: JUMBF:JSON:Exif_GPSLatitude).
        $decoded = preg_grep('/^JUMBF:JSON:Exif_?GPSLatitude$/', array_map('strval', array_keys($json[0])));
        self::assertNotEmpty($decoded, 'ExifTool decodes the manifest');

        self::assertSame(self::bFileFindings(), c2pa_check_file_findings($json));
    }

    #[Test]
    public function ac3NothingInAAndC(): void
    {
        self::assertSame([], c2pa_check_file_findings(self::exiftool(self::IMAGES . '/A-plain.jpg')));
        self::assertSame([], c2pa_check_file_findings(self::exiftool(self::IMAGES . '/C-signed.jpg')));
    }

    #[Test]
    public function fileFindingsCoverEveryCategoryAndSkipEmptyValues(): void
    {
        $json = [[
            'XMP-exif:GPSLatitude' => 52.4,
            'XMP-aux:LensSerialNumber' => 'x',
            'XMP-dc:Creator' => ['someone'],
            'IPTC:By-line' => '',
            'XMP-exifEX:OwnerName' => '   ',
            'XMP-aux:OwnerName' => [],
            'XMP-iptcCore:CreatorWorkEmail' => 'x',
            'Composite:GPSLatitude' => 52.4,
            'XMP-dc:Title' => 'not personal',
        ]];

        self::assertSame([
            ['category' => 'location', 'where' => 'file', 'item' => 'XMP-exif:GPSLatitude'],
            ['category' => 'device_serial', 'where' => 'file', 'item' => 'XMP-aux:LensSerialNumber'],
            ['category' => 'person_name', 'where' => 'file', 'item' => 'XMP-dc:Creator'],
            ['category' => 'contact', 'where' => 'file', 'item' => 'XMP-iptcCore:CreatorWorkEmail'],
        ], c2pa_check_file_findings($json));
    }

    #[Test]
    public function unexpectedExiftoolShapesGiveNoFindingsAndNoWarnings(): void
    {
        set_error_handler(static function (int $errno, string $errstr): never {
            throw new \ErrorException($errstr, 0, $errno);
        });
        try {
            foreach ([[], ['text'], [['GPS:GPSLatitude' => null]], [[1 => 'x']]] as $json) {
                self::assertSame([], c2pa_check_file_findings($json));
            }
        } finally {
            restore_error_handler();
        }
    }

    // --- Manifest findings ---

    #[Test]
    public function ac2ManifestFindingsOfD(): void
    {
        $report = self::report(self::IMAGES . '/D-signed-personal.jpg');

        self::assertSame(self::dManifestFindings(), c2pa_check_manifest_findings($report));
    }

    #[Test]
    public function ac3NoManifestFindingsInC(): void
    {
        self::assertSame([], c2pa_check_manifest_findings(self::report(self::IMAGES . '/C-signed.jpg')));
    }

    #[Test]
    public function manifestFindingsCoverIngredientsIdentityAndCreativeWork(): void
    {
        $report = [
            'active_manifest' => 'urn:active',
            'manifests' => [
                'urn:ingredient' => ['assertions' => [
                    ['label' => 'stds.exif__1', 'data' => ['exif:GPSLatitude' => '1,2N', 'exif:GPSLongitude' => '']],
                ]],
                'urn:active' => ['assertions' => [
                    ['label' => 'stds.schema-org.CreativeWork', 'data' => ['author' => [['name' => 'x']]]],
                    ['label' => 'cawg.identity', 'data' => ['signer_payload' => []]],
                    ['label' => 'c2pa.actions.v2', 'data' => ['actions' => []]],
                    ['label' => 'stds.exif', 'data' => ['tiff:Artist' => 'x', 'dc:title' => 'not personal']],
                ]],
            ],
        ];

        self::assertSame([
            ['category' => 'person_name', 'where' => 'manifest', 'item' => 'stds.exif/tiff:Artist'],
            ['category' => 'person_name', 'where' => 'manifest', 'item' => 'stds.schema-org.CreativeWork/author'],
            ['category' => 'identity', 'where' => 'manifest', 'item' => 'cawg.identity'],
            ['category' => 'location', 'where' => 'ingredient_manifest', 'item' => 'stds.exif/exif:GPSLatitude'],
        ], c2pa_check_manifest_findings($report));
    }

    #[Test]
    public function unexpectedReportShapesGiveNoFindingsAndNoWarnings(): void
    {
        set_error_handler(static function (int $errno, string $errstr): never {
            throw new \ErrorException($errstr, 0, $errno);
        });
        try {
            $reports = [
                [],
                ['manifests' => 'x'],
                ['manifests' => ['a' => 'x']],
                ['manifests' => ['a' => ['assertions' => 'x']]],
                ['manifests' => ['a' => ['assertions' => [['label' => 7], ['data' => []], 'x']]]],
                ['manifests' => ['a' => ['assertions' => [['label' => 'stds.exif', 'data' => 'x']]]]],
            ];
            foreach ($reports as $report) {
                self::assertSame([], c2pa_check_manifest_findings($report));
            }
        } finally {
            restore_error_handler();
        }
    }

    // --- Running ExifTool ---

    #[Test]
    public function exiftoolFailureOrNonJsonIsNull(): void
    {
        self::assertNull(c2pa_check_run_exiftool(escapeshellarg('false'), self::IMAGES . '/B-exif-personal.jpg'));
        self::assertNull(c2pa_check_run_exiftool(escapeshellarg('echo'), self::IMAGES . '/B-exif-personal.jpg'));
    }

    /**
     * A stand-in ExifTool: a shell script in a temporary directory.
     *
     * @return array{string, string} [escaped command, directory]
     */
    private static function standIn(string $body): array
    {
        $dir = sys_get_temp_dir() . '/c2pa-check-' . bin2hex(random_bytes(4));
        mkdir($dir);
        file_put_contents($dir . '/exiftool', "#!/bin/sh\n" . $body . "\n");
        chmod($dir . '/exiftool', 0755);
        return [escapeshellarg($dir . '/exiftool'), $dir];
    }

    private static function removeStandIn(string $dir): void
    {
        unlink($dir . '/exiftool');
        rmdir($dir);
    }

    #[Test]
    public function spec007Ac2AnExiftoolThatHangsGivesTimeoutAtTheLimit(): void
    {
        [$command, $dir] = self::standIn('exec sleep 29.471');
        try {
            $start = microtime(true);
            $result = c2pa_check_run_exiftool($command, self::IMAGES . '/B-exif-personal.jpg', 1);
            self::assertSame('timeout', $result);
            self::assertLessThan(3.0, microtime(true) - $start);
        } finally {
            self::removeStandIn($dir);
        }
    }

    #[Test]
    public function spec007Ac5AnExiftoolThatFailsQuicklyIsStillNull(): void
    {
        [$command, $dir] = self::standIn('printf "[{}]"; exit 1');
        try {
            self::assertNull(c2pa_check_run_exiftool($command, self::IMAGES . '/B-exif-personal.jpg', 5));
        } finally {
            self::removeStandIn($dir);
        }
    }

    #[Test]
    public function spec007TheDefaultLimitIs30Seconds(): void
    {
        require_once __DIR__ . '/../../plugin/c2pa_check/include/process.php';

        self::assertSame(30, c2pa_check_exiftool_timeout());
        self::assertSame(10, c2pa_check_version_timeout());
    }

    #[Test]
    public function exiftoolGetsThePathAsOneArgumentAfterDashDash(): void
    {
        $dir = sys_get_temp_dir() . '/c2pa-check-' . bin2hex(random_bytes(4));
        mkdir($dir);
        $path = $dir . "/-name with 'quote' \$(x).jpg";
        copy(self::IMAGES . '/B-exif-personal.jpg', $path);
        try {
            self::assertSame(self::bFileFindings(), c2pa_check_file_findings(self::exiftool($path)));
        } finally {
            unlink($path);
            rmdir($dir);
        }
    }

    // --- Scanning a resource ---

    /**
     * @param list<Finding>|null $manifestFindings
     * @param callable(string): (array<mixed>|string|null) $exiftool
     */
    private function scan(
        string|false $path,
        ?array $manifestFindings,
        callable $exiftool,
        bool $operational = true
    ): void {
        c2pa_check_scan_resource(
            7,
            static fn (): array => [
                'operational' => $operational,
                'checks' => [['id' => 'exiftool', 'ok' => true, 'reason' => 'ok', 'value' => '12.76']],
            ],
            static fn (int $ref): string|false => $ref === 7 ? $path : false,
            function (string $file) use ($exiftool): array|string|null {
                $this->exiftoolCalls++;
                return $exiftool($file);
            },
            $manifestFindings,
            function (int $ref, array $row): void {
                $this->stored[] = [$ref, $row];
            },
            static fn (): string => self::NOW,
        );
    }

    /** @param list<Finding> $findings */
    private static function encoded(array $findings): string
    {
        return json_encode($findings, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES);
    }

    /** @return array<string, string|int|null> */
    private function onlyRow(): array
    {
        self::assertCount(1, $this->stored);
        self::assertSame(7, $this->stored[0][0]);
        return $this->stored[0][1];
    }

    #[Test]
    public function ac1RowForB(): void
    {
        $this->scan(self::IMAGES . '/B-exif-personal.jpg', null, self::exiftool(...));

        self::assertSame([
            'status' => 'done',
            'findings' => self::encoded(self::bFileFindings()),
            'manifest_scanned' => 0,
            'error' => null,
            'exiftool_version' => '12.76',
            'scanned_at' => self::NOW,
            'rules_version' => 8, // SPEC-003 amendment 1, SPEC-014, SPEC-015, SPEC-017, SPEC-021, SPEC-028, SPEC-031
            'link_key' => null, // SPEC-031: nothing given to store the fingerprints
        ], $this->onlyRow());
    }

    #[Test]
    public function ac2RowForDHoldsFileThenManifestFindings(): void
    {
        $this->scan(self::IMAGES . '/D-signed-personal.jpg', self::dManifestFindings(), self::exiftool(...));

        $row = $this->onlyRow();
        self::assertSame(1, $row['manifest_scanned']);
        self::assertSame(
            self::encoded([...self::bFileFindings(), ...self::dManifestFindings()]),
            $row['findings']
        );
    }

    #[Test]
    public function ac3RowWithNothingFoundHasAnEmptyList(): void
    {
        $this->scan(self::IMAGES . '/A-plain.jpg', [], self::exiftool(...));

        self::assertSame('done', $this->onlyRow()['status']);
        self::assertSame('[]', $this->onlyRow()['findings']);
    }

    #[Test]
    public function ac4NoValueIsStored(): void
    {
        $this->scan(self::IMAGES . '/D-signed-personal.jpg', self::dManifestFindings(), self::exiftool(...));

        $row = (string) json_encode($this->onlyRow(), JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
        foreach (self::FICTITIOUS as $value) {
            self::assertStringNotContainsString($value, $row);
        }
        self::assertStringNotContainsString('urn:', $row, 'no manifest label');
    }

    #[Test]
    public function ac6ExiftoolFailureIsAnError(): void
    {
        $failing = static fn (string $f): ?array => null;
        $this->scan(self::IMAGES . '/B-exif-personal.jpg', self::dManifestFindings(), $failing);

        $row = $this->onlyRow();
        self::assertSame('error', $row['status']);
        self::assertSame('exiftool_failed', $row['error']);
        self::assertNull($row['findings']);
    }

    #[Test]
    public function spec007Ac2ExiftoolTimeoutIsItsOwnError(): void
    {
        $timesOut = static fn (string $f): string => 'timeout';
        $this->scan(self::IMAGES . '/B-exif-personal.jpg', self::dManifestFindings(), $timesOut);

        $row = $this->onlyRow();
        self::assertSame('error', $row['status']);
        self::assertSame('exiftool_timeout', $row['error']);
        self::assertNull($row['findings']);
    }

    #[Test]
    public function ac6ExiftoolThrowingIsAnError(): void
    {
        $this->scan(self::IMAGES . '/B-exif-personal.jpg', null, static function (string $f): ?array {
            throw new \RuntimeException('Test Person (fictitious)');
        });

        self::assertSame('exiftool_failed', $this->onlyRow()['error']);
        self::assertStringNotContainsString('Test Person', (string) json_encode($this->onlyRow()));
    }

    #[Test]
    public function missingFileIsAnError(): void
    {
        $this->scan(false, null, self::exiftool(...));

        self::assertSame('file_missing', $this->onlyRow()['error']);
        self::assertSame(0, $this->exiftoolCalls);
    }

    #[Test]
    public function ac7ManifestNotAvailableStillScansTheFile(): void
    {
        $this->scan(self::IMAGES . '/D-signed-personal.jpg', null, self::exiftool(...));

        $row = $this->onlyRow();
        self::assertSame(0, $row['manifest_scanned']);
        self::assertSame(self::encoded(self::bFileFindings()), $row['findings']);
    }

    #[Test]
    public function ac8HostileValuesAreNeverStored(): void
    {
        $evil = '<script>alert("x")</script>\'' . str_repeat('A', 100000);
        $this->scan(self::IMAGES . '/A-plain.jpg', null, static fn (string $f): array => [[
            'GPS:GPSLatitude' => $evil,
            'IFD0:Artist' => $evil,
            $evil => $evil,
        ]]);

        $row = (string) json_encode($this->onlyRow());
        self::assertStringNotContainsString('script', $row);
        self::assertStringNotContainsString('AAAA', $row);
        self::assertLessThan(500, strlen($row));
    }

    #[Test]
    public function ac10NotOperationalDoesNothing(): void
    {
        $this->scan(self::IMAGES . '/B-exif-personal.jpg', null, self::exiftool(...), operational: false);

        self::assertSame([], $this->stored);
        self::assertSame(0, $this->exiftoolCalls);
    }

    #[Test]
    public function ac10ExiftoolIsRunReadOnly(): void
    {
        $code = (string) file_get_contents(self::PLUGIN . '/include/privacy.php');

        self::assertStringContainsString("' -j -G0:1 -a -- '", $code);
        foreach (['-o ', '-overwrite_original', '-tagsFromFile', '-all='] as $writeOption) {
            self::assertStringNotContainsString($writeOption, $code);
        }
    }

    #[Test]
    public function dbstructColumnsMatchTheRow(): void
    {
        $this->scan(self::IMAGES . '/A-plain.jpg', [], self::exiftool(...));
        $file = self::PLUGIN . '/dbstruct/table_c2pa_check_privacy.txt';
        $lines = file($file, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES);
        self::assertIsArray($lines);

        $columns = array_map(static fn (string $line): string => explode(',', $line)[0], $lines);

        self::assertSame(['resource', ...array_keys($this->onlyRow())], $columns);
        self::assertSame('resource,int(11),NO,PRI,,', $lines[0]);
    }
}
