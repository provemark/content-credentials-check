<?php

declare(strict_types=1);

namespace C2paCheck\Tests\Unit;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

/**
 * SPEC-017 AC1 to AC9 at unit level: people in the picture, rights owners
 * and places by name, in the file and in the Content Credentials. Keys as
 * ExifTool 12.76 writes them (-j -G0:1 -a); all values are fictitious.
 *
 * @phpstan-type Finding array{category: string, where: string, item: string}
 */
#[Group('SPEC-017')]
final class PeopleAndPlacesTest extends TestCase
{
    private const PLUGIN = __DIR__ . '/../../plugin/c2pa_check';
    private const IMAGES = __DIR__ . '/../fixtures/images';
    private const EXT = 'http://iptc.org/std/Iptc4xmpExt/2008-02-29/';

    protected function setUp(): void
    {
        require_once self::PLUGIN . '/include/privacy.php';
    }

    /** @return Finding */
    private static function f(string $category, string $where, string $item): array
    {
        return ['category' => $category, 'where' => $where, 'item' => $item];
    }

    /**
     * @param array<array-key, mixed> $tags
     * @return list<Finding>
     */
    private static function inFile(array $tags): array
    {
        return c2pa_check_file_findings([['SourceFile' => '/tmp/x.jpg'] + $tags]);
    }

    /**
     * @param array<array-key, mixed> $data of a cawg.metadata assertion
     * @return list<Finding>
     */
    private static function inCredentials(array $data, string $where = 'manifest'): array
    {
        return c2pa_check_manifest_findings([
            'active_manifest' => $where === 'manifest' ? 'urn:b' : 'urn:a',
            'manifests' => [
                'urn:a' => [],
                'urn:b' => ['assertions' => [['label' => 'cawg.metadata', 'data' => $data]]],
            ],
        ]);
    }

    // --- AC1, AC2, AC3: in the file ---

    /** @return iterable<string, array{string, string, string}> */
    public static function fileTags(): iterable
    {
        $rows = [
            ['XMP:XMP-iptcExt:PersonInImage', 'depicted_person', 'XMP-iptcExt:PersonInImage'],
            ['XMP:XMP-iptcExt:PersonInImageName', 'depicted_person', 'XMP-iptcExt:PersonInImageName'],
            ['XMP:XMP-mwg-rs:RegionName', 'depicted_person', 'XMP-mwg-rs:RegionName'],
            ['XMP:XMP-MP:RegionPersonDisplayName', 'depicted_person', 'XMP-MP:RegionPersonDisplayName'],
            ['XMP:XMP-xmpRights:Owner', 'rights', 'XMP-xmpRights:Owner'],
            ['IPTC:Sub-location', 'place', 'IPTC:Sub-location'],
            ['IPTC:City', 'place', 'IPTC:City'],
            ['XMP:XMP-iptcCore:Location', 'place', 'XMP-iptcCore:Location'],
            ['XMP:XMP-photoshop:City', 'place', 'XMP-photoshop:City'],
        ];
        foreach (['LocationCreated', 'LocationShown'] as $location) {
            foreach (['LocationName', 'Sublocation', 'City', 'GPSLatitude', 'GPSLongitude'] as $part) {
                $rows[] = ["XMP:XMP-iptcExt:$location$part", 'place', "XMP-iptcExt:$location$part"];
            }
        }
        foreach ($rows as $row) {
            yield $row[0] => $row;
        }
    }

    #[Test]
    #[DataProvider('fileTags')]
    public function ac1To3EachFileTagGivesItsCategoryOnce(string $key, string $category, string $item): void
    {
        $expected = [self::f($category, 'file', $item)];

        self::assertSame($expected, self::inFile([$key => 'Test (fictitious)']));
        self::assertSame($expected, self::inFile([$key => ['Test One (fictitious)', 'Test Two (fictitious)']]));
        self::assertSame([], self::inFile([$key => ' ']));
        self::assertSame([], self::inFile([$key => []]));
    }

    #[Test]
    public function ac1And3OtherTagsOfTheSameKindGiveNothing(): void
    {
        self::assertSame([], self::inFile([
            'XMP:XMP-mwg-rs:RegionType' => 'Face',
            'XMP:XMP-mwg-rs:RegionAreaX' => 0.5,
            'IPTC:Province-State' => 'x',
            'IPTC:Country-PrimaryLocationName' => 'x',
            'XMP:XMP-photoshop:State' => 'x',
            'XMP:XMP-photoshop:Country' => 'x',
            'XMP:XMP-iptcExt:LocationCreatedCountryName' => 'x',
            'XMP:XMP-iptcExt:LocationCreatedProvinceState' => 'x',
            'XMP:XMP-iptcExt:LocationShownCountryName' => 'x',
        ]));
    }

    // --- AC4: no location, so no map warning ---

    #[Test]
    public function ac4IptcCoordinatesArePlaceAndNotLocation(): void
    {
        $findings = self::inFile([
            'XMP:XMP-iptcExt:LocationCreatedGPSLatitude' => '52 deg 24\' 0.00" N',
            'XMP:XMP-iptcExt:LocationShownGPSLongitude' => '3 deg 36\' 0.00" E',
        ]);

        self::assertSame(['place', 'place'], array_column($findings, 'category'));
    }

    // --- AC5: in the Content Credentials ---

    /** @return iterable<string, array{string, string, string, string}> uri, name, category, item */
    public static function credentialKeys(): iterable
    {
        yield 'person' => [self::EXT, 'PersonInImage', 'depicted_person', 'Iptc4xmpExt:PersonInImage'];
        yield 'person, details' => [self::EXT, 'PersonInImageWDetails', 'depicted_person',
            'Iptc4xmpExt:PersonInImageWDetails'];
        yield 'owner' => ['http://ns.adobe.com/xap/1.0/rights/', 'Owner', 'rights', 'xmpRights:Owner'];
        yield 'location' => ['http://iptc.org/std/Iptc4xmpCore/1.0/xmlns/', 'Location', 'place',
            'Iptc4xmpCore:Location'];
        yield 'city' => ['http://ns.adobe.com/photoshop/1.0/', 'City', 'place', 'photoshop:City'];
        yield 'created' => [self::EXT, 'LocationCreated', 'place', 'Iptc4xmpExt:LocationCreated'];
        yield 'shown' => [self::EXT, 'LocationShown', 'place', 'Iptc4xmpExt:LocationShown'];
    }

    #[Test]
    #[DataProvider('credentialKeys')]
    public function ac5EachKeyByItsNamespace(string $uri, string $name, string $category, string $item): void
    {
        $value = [['x:City' => 'Testcity (fictitious)']];
        foreach (['manifest', 'ingredient_manifest'] as $where) {
            $expected = [self::f($category, $where, 'cawg.metadata/' . $item)];
            $bound = ['@context' => ['p' => $uri], 'p:' . $name => $value];
            self::assertSame($expected, self::inCredentials($bound, $where));
            self::assertSame($expected, self::inCredentials([$item => $value], $where), 'literal, nothing bound');
        }
        $prefix = explode(':', $item)[0];
        $other = ['@context' => [$prefix => 'http://example.test/other/'], $item => $value];
        self::assertSame([], self::inCredentials($other), 'another namespace');
        self::assertSame([], self::inCredentials(['@context' => ['p' => $uri], 'p:' . $name => '']));
    }

    // --- AC6: fixture J, through the real ExifTool and verifier ---

    /** @return list<Finding> */
    private static function ofFixture(string $path): array
    {
        $json = c2pa_check_run_exiftool(escapeshellarg('exiftool'), $path);
        self::assertIsArray($json, 'ExifTool must be installed to run this test');
        require_once self::PLUGIN . '/include/autoload.php';
        c2pa_check_register_autoloader(self::PLUGIN . '/vendor/provemark/c2pa-verifier/src');
        $stream = fopen($path, 'rb');
        self::assertIsResource($stream);
        try {
            $report = (new \Provemark\C2paVerifier\Verifier\Verifier())->verify($stream)->toArray();
        } finally {
            fclose($stream);
        }
        return [...c2pa_check_file_findings($json), ...c2pa_check_manifest_findings($report)];
    }

    #[Test]
    public function ac6FixtureJ(): void
    {
        self::assertSame([
            self::f('place', 'file', 'IPTC:City'),
            self::f('place', 'file', 'XMP-iptcCore:Location'),
            self::f('place', 'file', 'XMP-iptcExt:LocationCreatedSublocation'),
            self::f('place', 'file', 'XMP-iptcExt:LocationCreatedGPSLatitude'),
            self::f('place', 'file', 'XMP-iptcExt:LocationCreatedGPSLongitude'),
            self::f('depicted_person', 'file', 'XMP-iptcExt:PersonInImage'),
            self::f('depicted_person', 'file', 'XMP-mwg-rs:RegionName'),
            self::f('rights', 'file', 'XMP-xmpRights:Owner'),
            self::f('place', 'manifest', 'cawg.metadata/Iptc4xmpCore:Location'),
            self::f('place', 'manifest', 'cawg.metadata/photoshop:City'),
            self::f('place', 'manifest', 'cawg.metadata/Iptc4xmpExt:LocationCreated'),
            self::f('depicted_person', 'manifest', 'cawg.metadata/Iptc4xmpExt:PersonInImage'),
            self::f('rights', 'manifest', 'cawg.metadata/xmpRights:Owner'),
        ], self::ofFixture(self::IMAGES . '/J-signed-people-places.jpg'));
    }

    // --- AC7: the other fixtures ---

    #[Test]
    public function ac7FixturesAToIGiveNothingNew(): void
    {
        $paths = glob(self::IMAGES . '/[A-I]-*') ?: [];
        self::assertGreaterThanOrEqual(10, count($paths));
        foreach ($paths as $path) {
            foreach (self::ofFixture($path) as $finding) {
                self::assertNotContains($finding['category'], ['place', 'depicted_person'], basename($path));
                self::assertStringNotContainsString('xmpRights', $finding['item'], basename($path));
            }
        }
    }

    // --- AC8: odd values ---

    #[Test]
    public function ac8OddValuesGiveNoWarningAndNoValue(): void
    {
        set_error_handler(static function (int $errno, string $errstr): never {
            throw new \ErrorException($errstr, 0, $errno);
        });
        try {
            foreach ([7, 0.5, true, [[['deep' => 'secret']]], ['a' => ['b' => null]], "se\0cret\xff"] as $odd) {
                self::assertSame(
                    [
                        self::f('place', 'file', 'IPTC:City'),
                        self::f('depicted_person', 'file', 'XMP-mwg-rs:RegionName'),
                    ],
                    self::inFile(['XMP:XMP-mwg-rs:RegionName' => $odd, 'IPTC:City' => $odd])
                );
                self::assertSame(
                    [self::f('place', 'manifest', 'cawg.metadata/Iptc4xmpExt:LocationShown')],
                    self::inCredentials(['Iptc4xmpExt:LocationShown' => $odd])
                );
            }
            foreach ([null, false, '', "\t ", []] as $none) {
                self::assertSame([], self::inFile(['XMP:XMP-mwg-rs:RegionName' => $none, 'IPTC:City' => $none]));
                self::assertSame([], self::inCredentials(['Iptc4xmpExt:LocationShown' => $none]));
            }
        } finally {
            restore_error_handler();
        }
    }

    // --- AC9: the rules version ---

    #[Test]
    public function ac9TheRulesAreVersionFive(): void
    {
        self::assertGreaterThanOrEqual(5, C2PA_CHECK_PRIVACY_RULES); // 6 since SPEC-021
    }
}
