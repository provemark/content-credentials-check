<?php

declare(strict_types=1);

namespace C2paCheck\Tests\Unit;

use C2paCheck\Tests\Unit\Fixtures\FakeResourceSpace;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Provemark\C2paVerifier\Verifier\ManifestEvidence;

/**
 * SPEC-031 step 2: the key, the values, their fingerprints, and where the
 * scan stores them, with ResourceSpace's functions replaced by fakes. The
 * real upload and cron run are tested by tests/integration/link-fingerprints.sh.
 */
#[Group('SPEC-031')]
#[RunTestsInSeparateProcesses]
final class LinkFingerprintTest extends TestCase
{
    private const PLUGIN = __DIR__ . '/../../plugin/c2pa_check';
    private const IMAGES = __DIR__ . '/../fixtures/images';
    private const SCRAMBLE = 'a-test-scramble-key-of-this-installation-0123456789';

    protected function setUp(): void
    {
        require_once __DIR__ . '/fixtures/resourcespace/FakeResourceSpace.php';
        require_once __DIR__ . '/fixtures/resourcespace/fakes.php';
        require_once self::PLUGIN . '/include/autoload.php';
        c2pa_check_register_autoloader(self::PLUGIN . '/vendor/provemark/c2pa-verifier/src');
        require_once self::PLUGIN . '/include/linkability.php';
        require_once self::PLUGIN . '/include/privacy.php';
        require_once self::PLUGIN . '/include/verification.php';
        require_once self::PLUGIN . '/include/upload_hook.php';
        require_once self::PLUGIN . '/include/library_scan.php';
        FakeResourceSpace::reset(self::IMAGES . '/D-signed-personal.jpg');
    }

    /** @return array{key: string, id: string} */
    private static function key(): array
    {
        $key = c2pa_check_link_key(self::SCRAMBLE);
        self::assertIsArray($key);
        return $key;
    }

    // --- AC7: the key ---

    #[Test]
    public function ac7TheKeyIsDerivedFromTheScrambleKeyAsResourceSpaceDerivesItsOwn(): void
    {
        $key = self::key();
        self::assertSame(hash_hmac('sha256', 'c2pa_check linkability', self::SCRAMBLE, true), $key['key']);
        self::assertSame(substr(hash_hmac('sha256', 'c2pa_check key id', $key['key']), 0, 8), $key['id']);
        self::assertMatchesRegularExpression('/^[0-9a-f]{8}$/D', $key['id']);
        self::assertSame($key, c2pa_check_link_key(self::SCRAMBLE), 'the same key every time');
        $other = c2pa_check_link_key(self::SCRAMBLE . 'x');
        self::assertIsArray($other);
        self::assertNotSame($key['key'], $other['key']);
        self::assertNotSame($key['id'], $other['id']);
    }

    /** @return iterable<string, array{mixed}> */
    public static function noKeys(): iterable
    {
        yield 'not set' => [null];
        yield 'empty' => [''];
        yield 'blank' => ['   '];
        yield "ResourceSpace's default" => ['abcdef123'];
        yield 'not a string' => [123456789];
        yield 'an array' => [['abc']];
    }

    #[Test]
    #[DataProvider('noKeys')]
    public function ac7WithoutAUsableScrambleKeyThereIsNoKey(mixed $scramble): void
    {
        self::assertNull(c2pa_check_link_key($scramble));
    }

    // --- AC2, AC3: the values ---

    /** @return iterable<string, array{mixed, string|null}> */
    public static function serials(): iterable
    {
        yield 'as it is' => ['AB12345', 'AB12345'];
        yield 'lower case and a space' => ['ab 12345', 'AB12345'];
        yield 'tabs and new lines' => ["\tab12\n345 ", 'AB12345'];
        yield 'a number' => [12345, '12345'];
        yield 'zeros in front' => ['0012345678', '0012345678'];
        yield 'a dash inside' => ['TEST-BODY-0001', 'TEST-BODY-0001'];
        yield 'only zeros' => ['0000000000', null];
        yield 'only zeros, spaced' => ['00 00', null];
        yield 'the number 0' => [0, null];
        yield 'empty' => ['', null];
        yield 'blank' => ['   ', null];
        yield 'a dash' => ['-', null];
        yield 'only signs' => ['--/..', null];
        yield 'true' => [true, null];
        yield 'an array' => [['AB12345'], null];
        yield 'not UTF-8' => ["AB\xff12", null];
    }

    #[Test]
    #[DataProvider('serials')]
    public function ac2Ac3ASerialNumberIsWrittenOneWayAndPlaceholdersAreDropped(mixed $value, ?string $expected): void
    {
        self::assertSame($expected, c2pa_check_link_serial($value));
    }

    #[Test]
    public function ac1TheValuesAreTheSerialNumbersTheScanFoundAnywhereBodyOrLensByTheirItem(): void
    {
        $found = [
            ['category' => 'device_serial', 'where' => 'file', 'item' => 'ExifIFD:SerialNumber', 'values' => ['zq 1']],
            ['category' => 'device_serial', 'where' => 'file', 'item' => 'ExifIFD:LensSerialNumber',
                'values' => ['ZQ2']],
            ['category' => 'device_serial', 'where' => 'file', 'item' => 'MakerNotes:InternalSerialNumber',
                'values' => ['ZQ3', '0000']],
            ['category' => 'device_serial', 'where' => 'manifest', 'item' => 'c2pa.metadata/exifEX:BodySerialNumber',
                'values' => ['ZQ1']],
            ['category' => 'device_serial', 'where' => 'ingredient_manifest',
                'item' => 'stds.exif/exifEX:LensSerialNumber', 'values' => ['ZQ4']],
            ['category' => 'person_name', 'where' => 'file', 'item' => 'IFD0:Artist', 'values' => ['ZQ5']],
            ['category' => 'location', 'where' => 'manifest', 'item' => 'c2pa.metadata/exif:GPSLatitude',
                'values' => ['52']],
        ];

        self::assertSame([
            ['kind' => 'serial_body', 'value' => 'ZQ1'],
            ['kind' => 'serial_lens', 'value' => 'ZQ2'],
            ['kind' => 'serial_body', 'value' => 'ZQ3'],
            ['kind' => 'serial_body', 'value' => 'ZQ1'],
            ['kind' => 'serial_lens', 'value' => 'ZQ4'],
        ], c2pa_check_link_values($found));
        self::assertSame([], c2pa_check_link_values([['category' => 'device_serial']]), 'what is not a finding');
    }

    #[Test]
    public function ac1TheCertificatesAreTheLeafOfEveryManifestJudged(): void
    {
        $evidence = [
            'urn:one' => new ManifestEvidence('urn:one', 1, ManifestEvidence::CLOCK, null, null, ["leaf-1", "ca-1"]),
            'urn:two' => new ManifestEvidence('urn:two', 1, ManifestEvidence::CLOCK, null, null, ["leaf-2"]),
            'urn:three' => new ManifestEvidence('urn:three', 1, ManifestEvidence::CLOCK, null, null, []),
            'urn:four' => 'not evidence',
        ];

        self::assertSame([
            ['kind' => 'signer_certificate', 'value' => 'leaf-1'],
            ['kind' => 'signer_certificate', 'value' => 'leaf-2'],
        ], c2pa_check_link_certificates($evidence));
    }

    #[Test]
    public function ac1TheVerifiersSummaryGivesTheManifestsValuesOfAFile(): void
    {
        $stream = fopen(self::IMAGES . '/D-signed-personal.jpg', 'rb');
        self::assertIsResource($stream);
        $report = (new \Provemark\C2paVerifier\Verifier\Verifier())->verify($stream);
        $summary = c2pa_check_verification_summary($report);

        $values = $summary['link_values'];
        self::assertSame(['serial_body', 'signer_certificate'], array_column($values, 'kind'));
        self::assertSame('TEST-BODY-0001', $values[0]['value']);
        $evidence = $report->evidence()[array_key_first($report->evidence())] ?? null;
        self::assertInstanceOf(ManifestEvidence::class, $evidence);
        self::assertSame($evidence->certificates[0] ?? null, $values[1]['value']);
    }

    // --- AC1, AC2: the fingerprints ---

    #[Test]
    public function ac1Ac2AFingerprintIsAKeyedHashOfTheKindAndTheValue(): void
    {
        $key = self::key();
        $rows = c2pa_check_link_rows([
            ['kind' => 'serial_body', 'value' => 'ZQ1'],
            ['kind' => 'serial_lens', 'value' => 'ZQ1'],
            ['kind' => 'serial_body', 'value' => 'ZQ1'],
            ['kind' => 'signer_certificate', 'value' => "\x30\x82der"],
        ], $key);

        $hash = static fn (string $kind, string $value): string
            => hash_hmac('sha256', $kind . "\n" . $value, $key['key']);
        $expected = [
            ['kind' => 'serial_body', 'hash' => $hash('serial_body', 'ZQ1'), 'key_id' => $key['id']],
            ['kind' => 'serial_lens', 'hash' => $hash('serial_lens', 'ZQ1'), 'key_id' => $key['id']],
            ['kind' => 'signer_certificate', 'hash' => $hash('signer_certificate', "\x30\x82der"),
                'key_id' => $key['id']],
        ];
        usort($expected, static fn (array $a, array $b): int => [$a['kind'], $a['hash']] <=> [$b['kind'], $b['hash']]);
        self::assertSame($expected, $rows, 'one row per kind and fingerprint, in a fixed order');
        self::assertNotSame($rows[0]['hash'], $rows[1]['hash'], 'a lens number is not a body number');
        self::assertNotSame(hash('sha256', 'ZQ1'), $rows[0]['hash'], 'not a plain hash');

        $other = c2pa_check_link_key('another installation');
        self::assertIsArray($other);
        self::assertNotSame($rows, c2pa_check_link_rows([['kind' => 'serial_body', 'value' => 'ZQ1']], $other));
    }

    #[Test]
    public function ac1WhatIsNotAKindOrAValueGivesNoRow(): void
    {
        self::assertSame([], c2pa_check_link_rows([
            ['kind' => 'person_name', 'value' => 'ZQ1'],
            ['kind' => 'serial_body', 'value' => ''],
            ['kind' => 'serial_body'],
            'ZQ1',
        ], self::key()));
    }

    // --- AC1, AC7, AC8: storing them ---

    #[Test]
    public function ac1StoringReplacesTheResourcesRowsAndGivesTheKeysId(): void
    {
        $GLOBALS['scramble_key'] = self::SCRAMBLE;
        $values = [['kind' => 'serial_body', 'value' => 'ZQ1'], ['kind' => 'serial_lens', 'value' => 'ZQ2']];

        self::assertSame(self::key()['id'], c2pa_check_store_links(42, $values));

        $rows = c2pa_check_link_rows($values, self::key());
        self::assertSame([
            ['DELETE FROM c2pa_check_link WHERE resource = ?', ['i', 42]],
            ['INSERT INTO c2pa_check_link (resource, kind, hash, key_id) VALUES (?, ?, ?, ?), (?, ?, ?, ?)', [
                'i', 42, 's', $rows[0]['kind'], 's', $rows[0]['hash'], 's', $rows[0]['key_id'],
                'i', 42, 's', $rows[1]['kind'], 's', $rows[1]['hash'], 's', $rows[1]['key_id'],
            ]],
        ], array_map(static fn (array $q): array => [$q['sql'], $q['parameters']], FakeResourceSpace::$queries));
        self::assertTrue(FakeResourceSpace::$queries[1]['exceptionMode']);
    }

    #[Test]
    public function ac7WithoutAKeyStoringOnlyClearsTheResourcesRows(): void
    {
        $GLOBALS['scramble_key'] = 'abcdef123';

        self::assertSame('', c2pa_check_store_links(42, [['kind' => 'serial_body', 'value' => 'ZQ1']]));

        self::assertCount(1, FakeResourceSpace::$queries);
        self::assertSame('DELETE FROM c2pa_check_link WHERE resource = ?', FakeResourceSpace::$queries[0]['sql']);
    }

    #[Test]
    public function ac1NothingFoundOnlyClearsTheResourcesRows(): void
    {
        $GLOBALS['scramble_key'] = self::SCRAMBLE;

        self::assertSame(self::key()['id'], c2pa_check_store_links(42, []));

        self::assertCount(1, FakeResourceSpace::$queries);
    }

    /** @return array{operational: bool, checks: list<mixed>} */
    private static function operational(): array
    {
        return ['operational' => true, 'checks' => [['id' => 'exiftool', 'ok' => true, 'value' => '13.55']]];
    }

    /**
     * c2pa_check_scan_resource() with $storeLinks recording what it gets.
     *
     * @param list<array{kind: string, value: string}> $manifestLinks
     * @param array<mixed>|string|null $exiftool
     * @return array{list<array<string, mixed>>, list<array<mixed>>}
     */
    private static function scan(
        array|string|null $exiftool,
        array $manifestLinks,
        ?\Closure $storeLinks = null,
        string|false $path = self::IMAGES . '/D-signed-personal.jpg',
    ): array {
        $rows = [];
        $given = [];
        c2pa_check_scan_resource(
            42,
            self::operational(...),
            static fn (int $ref): string|false => $path,
            static fn (string $p): array|string|null => $exiftool,
            [],
            static function (int $ref, array $row) use (&$rows): void {
                $rows[] = $row;
            },
            static fn (): string => '2026-12-14 12:00:00',
            $storeLinks ?? static function (int $ref, array $values) use (&$given): string {
                $given[] = $values;
                return 'abcd1234';
            },
            $manifestLinks,
        );
        return [$rows, $given];
    }

    #[Test]
    public function ac1TheScanStoresTheFilesAndTheManifestsValuesAndTheKeysId(): void
    {
        $exiftool = [['ExifIFD:SerialNumber' => 'zq 1', 'ExifIFD:LensSerialNumber' => 'ZQ2', 'IFD0:Artist' => 'ZQ5']];
        $manifest = [['kind' => 'signer_certificate', 'value' => 'leaf']];

        [$rows, $given] = self::scan($exiftool, $manifest);

        self::assertSame([[
            ['kind' => 'signer_certificate', 'value' => 'leaf'],
            ['kind' => 'serial_body', 'value' => 'ZQ1'],
            ['kind' => 'serial_lens', 'value' => 'ZQ2'],
        ]], $given);
        self::assertSame('done', $rows[0]['status']);
        self::assertSame('abcd1234', $rows[0]['link_key']);
        self::assertSame(8, $rows[0]['rules_version'], 'SPEC-031: every resource is scanned once more');
        self::assertIsString($rows[0]['findings']);
        self::assertStringNotContainsString('ZQ', $rows[0]['findings'], 'no value in the findings');
    }

    #[Test]
    public function ac1WhenExiftoolFailsTheManifestsValuesAreStillStored(): void
    {
        $manifest = [['kind' => 'signer_certificate', 'value' => 'leaf']];

        [$rows, $given] = self::scan(null, $manifest);
        self::assertSame([$manifest], $given);
        self::assertSame('exiftool_failed', $rows[0]['error']);
        self::assertSame('abcd1234', $rows[0]['link_key']);

        [$rows, $given] = self::scan('timeout', $manifest);
        self::assertSame([$manifest], $given);
        self::assertSame('abcd1234', $rows[0]['link_key']);

        [$rows, $given] = self::scan([[]], $manifest, null, false);
        self::assertSame([[]], $given, 'no file: nothing to compare');
        self::assertSame('file_missing', $rows[0]['error']);
    }

    #[Test]
    public function ac8AFailureToStoreThemNeverCostsThePrivacyRow(): void
    {
        [$rows] = self::scan([[]], [], static function (): string {
            throw new \ErrorException('fake database failure');
        });

        self::assertSame('done', $rows[0]['status']);
        self::assertNull($rows[0]['link_key'], 'tried again by cron');
    }

    #[Test]
    public function ac8AScanWithoutStoringThemKeepsTheStoredKeysId(): void
    {
        $rows = [];
        $store = static function (int $ref, array $row) use (&$rows): void {
            $rows[] = $row;
        };
        $exiftool = static fn (string $p): array => [[]];
        $env = self::operational(...);
        $path = static fn (int $r): string => self::IMAGES . '/D-signed-personal.jpg';
        // SPEC-011: after an ExifTool update the file is read again, the manifest is not
        $stored = static fn (int $r): array => ['status' => 'done', 'findings' => '[]', 'manifest_scanned' => 1,
            'rules_version' => 8, 'link_key' => 'abcd1234'];

        self::assertTrue(c2pa_check_rescan_file(42, $env, $path, $exiftool, $stored, $store));

        self::assertSame('abcd1234', $rows[0]['link_key']);
        $sql = (string) file_get_contents(self::PLUGIN . '/include/upload_hook.php');
        self::assertStringContainsString('SELECT status, findings, manifest_scanned, rules_version, link_key', $sql);
    }

    // --- AC8: cron ---

    #[Test]
    public function ac8CronSelectsResourcesScannedUnderAnotherKeyOrNone(): void
    {
        $GLOBALS['resource_deletion_state'] = 3;
        FakeResourceSpace::$resourceRows = [['value' => '7']];

        self::assertSame([7], c2pa_check_scan_link_key_outdated(4, 50, 'abcd1234'));

        $query = FakeResourceSpace::$queries[0];
        $sql = (string) preg_replace('/\s+/', ' ', $query['sql']);
        self::assertStringContainsString('JOIN c2pa_check_privacy p ON p.resource = r.ref', $sql);
        self::assertStringContainsString('(p.link_key IS NULL OR p.link_key <> ?)', $sql);
        self::assertSame(['i', 4, 's', 'abcd1234', 'i', 3, 'i', 50], $query['parameters']);
    }

    /** @return array{operational: bool, checks: list<array<string, mixed>>} */
    private static function cronEnvironment(): array
    {
        return ['operational' => true, 'checks' => [
            ['id' => 'verifier', 'ok' => true, 'reason' => 'ok', 'value' => '0.13.0'],
            ['id' => 'exiftool', 'ok' => true, 'reason' => 'ok', 'value' => '13.55'],
        ]];
    }

    #[Test]
    public function ac8WithAKeyTheCronScanAsksForThemSeventhAsAWholeCheck(): void
    {
        $GLOBALS['scramble_key'] = self::SCRAMBLE;

        c2pa_check_cron_scan(self::cronEnvironment(...));

        self::assertCount(8, FakeResourceSpace::$queries); // SPEC-035 comes after it
        self::assertStringContainsString('p.link_key', FakeResourceSpace::$queries[6]['sql']);
        self::assertContains(self::key()['id'], FakeResourceSpace::$queries[6]['parameters']);
        self::assertCount(7, c2pa_check_cron_checks(true, static function (int $ref): void {
        }, true));
        self::assertNull(c2pa_check_cron_checks(true, static function (int $ref): void {
        }, true)[6], 'a whole check');
    }

    #[Test]
    public function ac7WithoutAKeyTheCronScanDoesNotAskForThem(): void
    {
        $GLOBALS['scramble_key'] = 'abcdef123';

        c2pa_check_cron_scan(self::cronEnvironment(...));

        self::assertCount(7, FakeResourceSpace::$queries);
        foreach (FakeResourceSpace::$queries as $query) {
            self::assertStringNotContainsString('link_key', $query['sql']);
        }
    }
}
