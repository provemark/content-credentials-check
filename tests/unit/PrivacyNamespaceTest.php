<?php

declare(strict_types=1);

namespace C2paCheck\Tests\Unit;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

/**
 * SPEC-003 amendment 1 (AC11 to AC15): keys of stds.exif and the metadata
 * assertions read by the namespace @context binds, the metadata assertions,
 * rights and credit, and the rules version. Values are fictitious.
 *
 * @phpstan-type Finding array{category: string, where: string, item: string}
 */
#[Group('SPEC-003')]
final class PrivacyNamespaceTest extends TestCase
{
    private const PLUGIN = __DIR__ . '/../../plugin/c2pa_check';
    private const IMAGES = __DIR__ . '/../fixtures/images';

    protected function setUp(): void
    {
        require_once self::PLUGIN . '/include/privacy.php';
    }

    /**
     * @param list<array{label: string, data: mixed}> $assertions
     * @return list<Finding>
     */
    private static function findings(array $assertions): array
    {
        return c2pa_check_manifest_findings([
            'active_manifest' => 'urn:a',
            'manifests' => ['urn:a' => ['assertions' => $assertions]],
        ]);
    }

    /** @return Finding */
    private static function m(string $category, string $item): array
    {
        return ['category' => $category, 'where' => 'manifest', 'item' => $item];
    }

    // --- AC11: keys by namespace ---

    #[Test]
    public function ac11TruepicsUpperCasePrefixAndNamespace(): void
    {
        $data = [
            '@context' => ['EXIF' => 'http://ns.adobe.com/EXIF/1.0/', 'EXIFEX' => 'http://cipa.jp/EXIF/2.32/'],
            'EXIF:GPSLatitude' => '52,24.0N',
            'EXIF:GPSLongitude' => '3,36.0E',
            'EXIF:Make' => 'TestMake',
        ];

        self::assertSame([
            self::m('location', 'stds.exif/exif:GPSLatitude'),
            self::m('location', 'stds.exif/exif:GPSLongitude'),
        ], self::findings([['label' => 'stds.exif', 'data' => $data]]));
    }

    #[Test]
    public function ac11AnyPrefixBoundToTheNamespace(): void
    {
        $data = [
            '@context' => ['ex' => 'http://ns.adobe.com/exif/1.0/', 'c' => 'http://cipa.jp/exif/1.0/exifEX'],
            'ex:GPSLatitude' => '52,24.0N',
            'c:bodyserialnumber' => 'TEST-BODY-0001',
        ];

        self::assertSame([
            self::m('location', 'stds.exif/exif:GPSLatitude'),
            self::m('device_serial', 'stds.exif/exifEX:BodySerialNumber'),
        ], self::findings([['label' => 'stds.exif', 'data' => $data]]));
    }

    #[Test]
    public function ac11AnotherNamespaceOrAnUnlistedNameGivesNothing(): void
    {
        $data = [
            '@context' => ['exif' => 'http://example.org/not-exif/', 'tiff' => 'http://ns.adobe.com/tiff/1.0/'],
            'exif:GPSLatitude' => '52,24.0N',
            'tiff:Make' => 'TestMake',
            'tiff:Artist' => '',
        ];

        self::assertSame([], self::findings([['label' => 'stds.exif', 'data' => $data]]));
    }

    /** @return iterable<string, array{string, string, string, string}> */
    public static function namespaceTable(): iterable
    {
        yield 'exif lat' => ['http://ns.adobe.com/exif/1.0/', 'GPSLatitude', 'location', 'exif:GPSLatitude'];
        yield 'exif lon' => ['http://ns.adobe.com/exif/1.0/', 'GPSLongitude', 'location', 'exif:GPSLongitude'];
        yield 'exifEX 1.0' => ['http://cipa.jp/exif/1.0/', 'BodySerialNumber', 'device_serial',
            'exifEX:BodySerialNumber'];
        yield 'exifEX 2.32' => ['http://cipa.jp/exif/2.32/', 'LensSerialNumber', 'device_serial',
            'exifEX:LensSerialNumber'];
        yield 'exifEX owner' => ['http://cipa.jp/exif/1.0/exifEX', 'CameraOwnerName', 'person_name',
            'exifEX:CameraOwnerName'];
        yield 'aux serial' => ['http://ns.adobe.com/exif/1.0/aux/', 'SerialNumber', 'device_serial',
            'aux:SerialNumber'];
        yield 'aux lens' => ['http://ns.adobe.com/exif/1.0/aux/', 'LensSerialNumber', 'device_serial',
            'aux:LensSerialNumber'];
        yield 'tiff artist' => ['http://ns.adobe.com/tiff/1.0/', 'Artist', 'person_name', 'tiff:Artist'];
        yield 'dc creator' => ['http://purl.org/dc/elements/1.1/', 'creator', 'person_name', 'dc:creator'];
        yield 'dc rights' => ['http://purl.org/dc/elements/1.1/', 'rights', 'rights', 'dc:rights'];
        yield 'photoshop credit' => ['http://ns.adobe.com/photoshop/1.0/', 'Credit', 'rights', 'photoshop:Credit'];
        yield 'iptc contact' => ['http://iptc.org/std/Iptc4xmpCore/1.0/xmlns/', 'CreatorContactInfo', 'contact',
            'Iptc4xmpCore:CreatorContactInfo'];
    }

    #[Test]
    #[DataProvider('namespaceTable')]
    public function ac11EveryRowOfTheTable(string $uri, string $name, string $category, string $item): void
    {
        $data = ['@context' => ['p' => $uri], 'p:' . $name => ['x']];

        self::assertSame(
            [self::m($category, 'cawg.metadata/' . $item)],
            self::findings([['label' => 'cawg.metadata', 'data' => $data]])
        );
    }

    // --- AC12: metadata assertions ---

    #[Test]
    public function ac12MetadataAssertionsAndTheirStoredNames(): void
    {
        $gps = ['@context' => ['e' => 'http://ns.adobe.com/exif/1.0/'], 'e:GPSLatitude' => '1,2N'];

        self::assertSame([
            self::m('location', 'c2pa.metadata/exif:GPSLatitude'),
            self::m('location', 'cawg.metadata/exif:GPSLatitude'),
            self::m('location', 'entity.metadata/exif:GPSLatitude'),
        ], self::findings([
            ['label' => 'com.example.metadata', 'data' => $gps],
            ['label' => 'c2pa.metadata.ingredient', 'data' => $gps],
            ['label' => 'cawg.metadata__1', 'data' => $gps],
            ['label' => 'c2pa.metadatax', 'data' => $gps],
            ['label' => 'metadata', 'data' => $gps],
            ['label' => '.metadata', 'data' => $gps],
        ]));
    }

    #[Test]
    public function ac12NoStringFromTheAssertionIsStored(): void
    {
        $data = [
            '@context' => ['<script>' => 'http://ns.adobe.com/exif/1.0/'],
            '<script>:GPSLatitude' => '<script>alert(1)</script>',
        ];
        $findings = self::findings([['label' => 'org.<b>evil</b>.metadata', 'data' => $data]]);

        self::assertSame([self::m('location', 'entity.metadata/exif:GPSLatitude')], $findings);
        $json = json_encode($findings, JSON_THROW_ON_ERROR);
        self::assertStringNotContainsString('script', $json);
        self::assertStringNotContainsString('evil', $json);
    }

    #[Test]
    public function ac12OddShapesGiveNothingAndNoWarning(): void
    {
        set_error_handler(static function (int $errno, string $errstr): never {
            throw new \ErrorException($errstr, 0, $errno);
        });
        try {
            self::assertSame([], self::findings([
                ['label' => 'c2pa.metadata', 'data' => ['@context' => ['e' => 7], 'e:GPSLatitude' => '1']],
                // bound, but not to a URI: not compared literally either
                ['label' => 'stds.exif', 'data' => ['@context' => ['exif' => ['x']], 'exif:GPSLatitude' => '1']],
                ['label' => 'c2pa.metadata', 'data' => ['@context' => ['e' => 'http://ns.adobe.com/exif/1.0/'],
                    'e:' => '1', ':GPSLatitude' => '1', 'GPSLatitude' => '1', 0 => '1']],
                ['label' => 'cawg.metadata', 'data' => 'not a map'],
                ['label' => 'stds.schema-org.CreativeWork', 'data' => [5 => 'x']],
            ]));
        } finally {
            restore_error_handler();
        }
    }

    // --- AC13: rights and credit ---

    #[Test]
    public function ac13FileTagsForRightsAndTheWorkUrl(): void
    {
        $tags = ['IFD0:Copyright' => 'x', 'IPTC:CopyrightNotice' => 'x', 'IPTC:Credit' => 'x',
            'XMP-dc:Rights' => ['x'], 'XMP-photoshop:Credit' => 'x', 'XMP-iptcCore:CreatorWorkURL' => 'x',
            'XMP-dc:Title' => 'not personal'];

        $findings = c2pa_check_file_findings([$tags]);

        $file = static fn (string $c, string $i): array => ['category' => $c, 'where' => 'file', 'item' => $i];
        self::assertSame([
            $file('contact', 'XMP-iptcCore:CreatorWorkURL'),
            $file('rights', 'IFD0:Copyright'),
            $file('rights', 'IPTC:CopyrightNotice'),
            $file('rights', 'IPTC:Credit'),
            $file('rights', 'XMP-dc:Rights'),
            $file('rights', 'XMP-photoshop:Credit'),
        ], $findings);
    }

    #[Test]
    public function ac13CreativeWorkKeysInAnyCase(): void
    {
        self::assertSame([
            self::m('person_name', 'stds.schema-org.CreativeWork/author'),
            self::m('rights', 'stds.schema-org.CreativeWork/copyrightHolder'),
            self::m('rights', 'stds.schema-org.CreativeWork/copyrightNotice'),
        ], self::findings([['label' => 'stds.schema-org.CreativeWork', 'data' => [
            '@context' => 'http://schema.org/',
            'Author' => [['name' => 'x']],
            'CopyrightHolder' => 'x',
            'copyrightNotice' => 'x',
            'copyrightYear' => 2026,
        ]]]));
    }

    // --- AC14: unchanged where nothing is bound ---

    #[Test]
    public function ac14WithoutAMapContextTheKeysAreLiteral(): void
    {
        foreach ([null, 'http://ns.adobe.com/exif/1.0/', ['http://ns.adobe.com/exif/1.0/']] as $context) {
            $data = ['exif:GPSLatitude' => '1,2N', 'EXIF:GPSLongitude' => '3,4E', 'ex:GPSLongitude' => '3,4E'];
            if ($context !== null) {
                $data['@context'] = $context;
            }
            self::assertSame(
                [self::m('location', 'stds.exif/exif:GPSLatitude')],
                self::findings([['label' => 'stds.exif', 'data' => $data]]),
                (string) json_encode($context)
            );
        }
    }

    #[Test]
    public function ac14AnUnboundPrefixIsLiteral(): void
    {
        $data = ['@context' => ['dc' => 'http://purl.org/dc/elements/1.1/'], 'tiff:Artist' => 'x',
            'Tiff:Artist' => 'x'];

        self::assertSame(
            [self::m('person_name', 'stds.exif/tiff:Artist')],
            self::findings([['label' => 'stds.exif', 'data' => $data]])
        );
    }

    // --- AC15: fixture G and the rules version ---

    #[Test]
    public function ac15FixtureG(): void
    {
        $json = c2pa_check_run_exiftool(escapeshellarg('exiftool'), self::IMAGES . '/G-signed-metadata.jpg');
        self::assertIsArray($json, 'ExifTool must be installed to run this test');
        require_once self::PLUGIN . '/include/autoload.php';
        c2pa_check_register_autoloader(self::PLUGIN . '/vendor/provemark/c2pa-verifier/src');
        $stream = fopen(self::IMAGES . '/G-signed-metadata.jpg', 'rb');
        self::assertIsResource($stream);
        try {
            $report = (new \Provemark\C2paVerifier\Verifier\Verifier())->verify($stream)->toArray();
        } finally {
            fclose($stream);
        }

        $found = [...c2pa_check_file_findings($json), ...c2pa_check_manifest_findings($report)];
        self::assertSame(self::gFindings(), $found);
    }

    /** @return list<Finding> */
    public static function gFindings(): array
    {
        $file = static fn (string $c, string $i): array => ['category' => $c, 'where' => 'file', 'item' => $i];
        return [
            $file('rights', 'IFD0:Copyright'),
            $file('rights', 'IPTC:Credit'),
            $file('rights', 'XMP-dc:Rights'),
            self::m('location', 'stds.exif/exif:GPSLatitude'),
            self::m('location', 'stds.exif/exif:GPSLongitude'),
            self::m('location', 'c2pa.metadata/exif:GPSLatitude'),
            self::m('location', 'c2pa.metadata/exif:GPSLongitude'),
            self::m('device_serial', 'c2pa.metadata/exifEX:BodySerialNumber'),
            self::m('person_name', 'cawg.metadata/dc:creator'),
            self::m('rights', 'cawg.metadata/dc:rights'),
            self::m('rights', 'cawg.metadata/photoshop:Credit'),
            self::m('rights', 'stds.schema-org.CreativeWork/copyrightHolder'),
        ];
    }

    #[Test]
    public function ac15EveryRowRecordsTheRulesVersion(): void
    {
        $rows = [];
        $store = static function (int $ref, array $row) use (&$rows): void {
            $rows[] = $row;
        };
        $env = static fn (): array => ['operational' => true, 'checks' => []];

        c2pa_check_scan_resource(
            1,
            $env,
            static fn (): string => self::IMAGES . '/A-plain.jpg',
            static fn (): array => [[]],
            null,
            $store
        );
        c2pa_check_scan_resource(2, $env, static fn (): false => false, static fn (): array => [[]], null, $store);

        self::assertSame(8, C2PA_CHECK_PRIVACY_RULES); // SPEC-014, SPEC-015, SPEC-017, SPEC-021, SPEC-028, SPEC-031
        self::assertSame([8, 8], array_column($rows, 'rules_version'));
    }

    #[Test]
    public function ac15AFileRescanDoesNotTakeOverFindingsOfOlderRules(): void
    {
        $env = static fn (): array => ['operational' => true, 'checks' => []];
        $stored = ['status' => 'done', 'findings' => '[]', 'manifest_scanned' => 1];
        $written = 0;
        $store = static function () use (&$written): void {
            $written++;
        };
        $path = static fn (): string => self::IMAGES . '/A-plain.jpg';
        $exif = static fn (): array => [[]];

        foreach ([null, '1', 1, '2', 2, '3', 3, '4', 4, '5', 5, '6', 6, '7', 7] as $version) {
            $row = $stored + ['rules_version' => $version];
            self::assertFalse(c2pa_check_rescan_file(1, $env, $path, $exif, static fn (): array => $row, $store));
        }
        self::assertSame(0, $written);
        $row = $stored + ['rules_version' => '8'];
        self::assertTrue(c2pa_check_rescan_file(1, $env, $path, $exif, static fn (): array => $row, $store));
    }
}
