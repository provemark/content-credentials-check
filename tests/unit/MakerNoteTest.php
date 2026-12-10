<?php

declare(strict_types=1);

namespace C2paCheck\Tests\Unit;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

/**
 * SPEC-014: maker notes and embedded images in the file. ExifTool's output
 * is given in the shapes measured on the corpus (`-j -G0:1 -a`, ExifTool
 * 12.76), with fictitious values; where a test says so, ExifTool runs for
 * real on the fixtures.
 *
 * @phpstan-type Finding array{category: string, where: string, item: string}
 */
#[Group('SPEC-014')]
#[RunTestsInSeparateProcesses]
final class MakerNoteTest extends TestCase
{
    private const PLUGIN = __DIR__ . '/../../plugin/c2pa_check';
    private const IMAGES = __DIR__ . '/../fixtures/images';
    private const BINARY = '(Binary data 5000 bytes, use -b option to extract)';

    protected function setUp(): void
    {
        require_once self::PLUGIN . '/include/privacy.php';
    }

    /** @return Finding */
    private static function f(string $category, string $item): array
    {
        return ['category' => $category, 'where' => 'file', 'item' => $item];
    }

    /**
     * @param array<array-key, mixed> $tags
     * @return list<Finding>
     */
    private static function findings(array $tags): array
    {
        return c2pa_check_file_findings([['SourceFile' => '/tmp/x.jpg'] + $tags]);
    }

    // --- AC1: the existing rules, read from -G0:1 ---

    #[Test]
    public function ac1ExiftoolIsCalledWithFamilyZeroAndOne(): void
    {
        $code = (string) file_get_contents(self::PLUGIN . '/include/privacy.php');

        self::assertStringContainsString("' -j -G0:1 -a -- '", $code);
        self::assertStringNotContainsString('-G1 ', $code);
    }

    /** @return iterable<string, array{string}> */
    public static function fixtures(): iterable
    {
        foreach (glob(self::IMAGES . '/[A-G]-*') ?: [] as $path) {
            yield basename($path) => [$path];
        }
    }

    #[Test]
    #[DataProvider('fixtures')]
    public function ac1EachFixtureGivesWhatTheGroupOneFormGives(string $path): void
    {
        $new = c2pa_check_run_exiftool(escapeshellarg('exiftool'), $path);
        self::assertIsArray($new, 'ExifTool must be installed to run this test');
        self::assertIsArray($new[0]);
        $keys = array_map('strval', array_keys($new[0]));
        self::assertNotEmpty(preg_grep('/^File:System:FileName$/', $keys), 'family 0 and 1 in the keys');

        exec('exiftool -j -G1 -a -- ' . escapeshellarg($path), $lines, $status);
        self::assertSame(0, $status);
        $old = json_decode(implode("\n", $lines), true);
        self::assertIsArray($old);

        self::assertSame(c2pa_check_file_findings($old), c2pa_check_file_findings($new));
    }

    #[Test]
    public function ac1BothKeyFormsAreRead(): void
    {
        $expected = [
            self::f('location', 'GPS:GPSLatitude'),
            self::f('person_name', 'IFD0:Artist'),
            self::f('rights', 'IPTC:Credit'),
            self::f('rights', 'XMP-dc:Rights'),
        ];

        self::assertSame($expected, self::findings([
            'EXIF:GPS:GPSLatitude' => '52 deg', 'EXIF:IFD0:Artist' => 'Test Person',
            'IPTC:Credit' => 'Test Credit', 'XMP:XMP-dc:Rights' => 'Test Rights',
        ]));
        self::assertSame($expected, self::findings([
            'GPS:GPSLatitude' => '52 deg', 'IFD0:Artist' => 'Test Person',
            'IPTC:Credit' => 'Test Credit', 'XMP-dc:Rights' => 'Test Rights',
        ]));
    }

    // --- AC2: a maker note ---

    #[Test]
    public function ac2AMakerNoteAndItsSerialNumber(): void
    {
        $expected = [self::f('device_serial', 'MakerNotes:SerialNumber'), self::f('maker_note', 'MakerNotes')];

        self::assertSame($expected, self::findings([
            'EXIF:IFD0:Make' => 'TestMake',
            'MakerNotes:Nikon:MakerNoteVersion' => '2.11',
            'MakerNotes:Nikon:SerialNumber' => 'TEST-BODY-0002',
        ]));
        self::assertSame($expected, self::findings([
            'MakerNotes:Nikon:MakerNoteVersion' => '2.11',
            'MakerNotes:Nikon:SerialNumber' => 'TEST-BODY-0002',
            'MakerNotes:NikonCustom:SerialNumber' => 'TEST-BODY-0002',
            'MakerNotes:NikonCustom:Setting' => 'x',
        ]));
    }

    #[Test]
    public function ac2TheOtherSerialNumbersAndTheOwnerName(): void
    {
        self::assertSame([
            self::f('device_serial', 'MakerNotes:InternalSerialNumber'),
            self::f('device_serial', 'MakerNotes:LensSerialNumber'),
            self::f('person_name', 'MakerNotes:OwnerName'),
            self::f('maker_note', 'MakerNotes'),
        ], self::findings([
            'MakerNotes:Canon:OwnerName' => 'Test Person',
            'MakerNotes:Canon:LensSerialNumber' => 'TEST-LENS-0002',
            'MakerNotes:Canon:InternalSerialNumber' => 'TEST-BODY-0003',
        ]));
    }

    #[Test]
    public function ac2AnEmptyMakerNoteOrTheGroupOneFormGivesNothing(): void
    {
        self::assertSame([], self::findings([
            'MakerNotes:Nikon:SerialNumber' => '', 'MakerNotes:Nikon:Setting' => '  ',
            'MakerNotes:NikonCustom:Other' => null,
        ]));
        // -G1 names the maker only: no family 0, so no maker note
        self::assertSame([], self::findings(['Nikon:SerialNumber' => 'TEST-BODY-0002']));
    }

    // --- AC3: a maker note in XMP ---

    #[Test]
    public function ac3TheGoogleMakerNoteInEitherSpelling(): void
    {
        $expected = [self::f('maker_note', 'XMP-GCamera:HdrPlusMakernote')];

        self::assertSame($expected, self::findings(['XMP:XMP-GCamera:HdrPlusMakernote' => self::BINARY]));
        self::assertSame($expected, self::findings(['XMP:XMP-GCamera:HDRPlusMakerNote' => self::BINARY]));
        self::assertSame($expected, self::findings([
            'XMP:XMP-GCamera:HdrPlusMakernote' => self::BINARY, 'XMP:XMP-GCamera:HDRPlusMakerNote' => self::BINARY,
        ]));
        self::assertSame([], self::findings(['XMP:XMP-GCamera:HdrPlusMakernote' => '']));
    }

    // --- AC4: embedded images ---

    #[Test]
    public function ac4ThumbnailsAndFurtherImages(): void
    {
        self::assertSame([
            self::f('embedded_image', 'IFD1:ThumbnailImage'),
            self::f('embedded_image', 'Photoshop:PhotoshopThumbnail'),
            self::f('embedded_image', 'MPF:image'),
        ], self::findings([
            'EXIF:IFD1:ThumbnailOffset' => 1234,
            'EXIF:IFD1:ThumbnailLength' => 5000,
            'EXIF:IFD1:ThumbnailImage' => self::BINARY,
            'Photoshop:PhotoshopThumbnail' => self::BINARY,
            'MPF:MPF0:MPFVersion' => '0100',
            'MPF:MPImage1:MPImageType' => 'Baseline MP Primary Image',
            'MPF:MPImage1:MPImageLength' => 400000,
            'MPF:MPImage2:MPImageType' => 'Large Thumbnail (VGA equivalent)',
            'MPF:MPImage2:MPImageLength' => 5000,
            'MPF:MPImage2:PreviewImage' => self::BINARY,
            'MPF:MPImage3:MPImageLength' => 5000,
            'MPF:MPImage3:MPImage3' => self::BINARY,
        ]));
    }

    #[Test]
    public function ac4TheFirstMpfImageAndTheOffsetsGiveNothing(): void
    {
        self::assertSame([], self::findings([
            'EXIF:IFD1:ThumbnailOffset' => 1234,
            'EXIF:IFD1:ThumbnailLength' => 5000,
            'MPF:MPImage1:MPImageType' => 'Baseline MP Primary Image',
            'MPF:MPImage1:MPImage1' => self::BINARY,
            'MPF:MPImage2:MPImageType' => 'Undefined',
            'MPF:MPImage2:MPImageLength' => 5000,
            'MPF:MPImage2:MPImageStart' => 9000,
        ]));
        self::assertSame([self::f('embedded_image', 'MPF:image')], self::findings([
            'MPF:MPImage12:MPImage12' => self::BINARY,
        ]));
    }

    #[Test]
    public function ac4ImagesInAMakerNote(): void
    {
        self::assertSame([
            self::f('maker_note', 'MakerNotes'),
            self::f('embedded_image', 'MakerNotes:PreviewImage'),
            self::f('embedded_image', 'MakerNotes:ThumbnailImage'),
            self::f('embedded_image', 'MakerNotes:JpgFromRaw'),
            self::f('embedded_image', 'MakerNotes:OtherImage'),
        ], self::findings([
            'MakerNotes:Olympus:OtherImage' => self::BINARY,
            'MakerNotes:Olympus:JpgFromRaw' => self::BINARY,
            'MakerNotes:Olympus:ThumbnailImage' => self::BINARY,
            'MakerNotes:Olympus:PreviewImage' => self::BINARY,
        ]));
    }

    // --- AC5: fixture H, read by the real ExifTool ---

    #[Test]
    public function ac5FixtureH(): void
    {
        $json = c2pa_check_run_exiftool(escapeshellarg('exiftool'), self::IMAGES . '/H-maker-note.jpg');
        self::assertIsArray($json, 'ExifTool must be installed to run this test');

        self::assertSame([
            self::f('device_serial', 'MakerNotes:SerialNumber'),
            self::f('maker_note', 'MakerNotes'),
            self::f('embedded_image', 'IFD1:ThumbnailImage'),
            self::f('embedded_image', 'Photoshop:PhotoshopThumbnail'),
        ], c2pa_check_file_findings($json));
    }

    // --- AC6: odd output ---

    #[Test]
    public function ac6OddKeysAndValuesGiveNothingAndNoWarning(): void
    {
        set_error_handler(static function (int $errno, string $errstr): never {
            throw new \ErrorException($errstr, 0, $errno);
        });
        try {
            self::assertSame([], self::findings([
                'Artist' => 'Test Person',
                'A:EXIF:IFD0:Artist' => 'Test Person',
                ':IFD0:Artist' => 'Test Person',
                'EXIF::Artist' => 'Test Person',
                'EXIF:IFD0:' => 'Test Person',
                'IFD0:' => 'Test Person',
                ':Artist' => 'Test Person',
                'MakerNotes::SerialNumber' => 'TEST-BODY-0002',
                'MakerNotes:Nikon:' => 'x',
                ':Nikon:SerialNumber' => 'TEST-BODY-0002',
                'MPF:MPImage:MPImage' => self::BINARY,
                'MPF:MPImage0:PreviewImage' => self::BINARY,
                'MPF:MPImageX:PreviewImage' => self::BINARY,
                'XMP:MPImage2:PreviewImage' => self::BINARY,
                'EXIF:IFD0:PrintIM' => self::BINARY,
                'ICC_Profile:ICC-header:ProfileCMMType' => self::BINARY,
                'XMP:XMP-x:Thumbnail' => self::BINARY,
                'MakerNotes:Nikon:Setting' => false,
                7 => 'x',
            ]));
            // a non-string value is still a value
            self::assertSame(
                [self::f('device_serial', 'MakerNotes:SerialNumber'), self::f('maker_note', 'MakerNotes')],
                self::findings(['MakerNotes:Canon:SerialNumber' => 12345678])
            );
        } finally {
            restore_error_handler();
        }
    }

    #[Test]
    public function ac6TheRowIsDoneAndHoldsNoValue(): void
    {
        $rows = [];
        c2pa_check_scan_resource(
            1,
            static fn (): array => ['operational' => true, 'checks' => []],
            static fn (): string => self::IMAGES . '/A-plain.jpg',
            static fn (): array => [[
                'MakerNotes:Nikon:SerialNumber' => 'TEST-BODY-0002',
                'MakerNotes:Nikon:Setting' => ['nested' => 'x'],
                'EXIF:IFD1:ThumbnailImage' => self::BINARY,
                'A:B:C:D' => 'x',
            ]],
            null,
            static function (int $ref, array $row) use (&$rows): void {
                $rows[] = $row;
            }
        );

        self::assertCount(1, $rows);
        self::assertSame('done', $rows[0]['status']);
        self::assertSame(C2PA_CHECK_PRIVACY_RULES, $rows[0]['rules_version']);
        $stored = (string) $rows[0]['findings'];
        foreach (['TEST-BODY-0002', 'Nikon', '5000', 'nested'] as $value) {
            self::assertStringNotContainsString($value, $stored);
        }
    }

    // --- AC7: rows from before ---

    #[Test]
    public function ac7TheRulesAreAtLeastVersionThree(): void
    {
        self::assertGreaterThanOrEqual(3, C2PA_CHECK_PRIVACY_RULES); // 4 since SPEC-015
    }
}
