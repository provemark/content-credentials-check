<?php

declare(strict_types=1);

namespace C2paCheck\Tests\Unit;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

/**
 * SPEC-021: data after the end of the image. The small files are put
 * together here byte by byte; the photos are the fixtures.
 */
#[Group('SPEC-021')]
final class AfterImageTest extends TestCase
{
    private const PLUGIN = __DIR__ . '/../../plugin/c2pa_check';
    private const IMAGES = __DIR__ . '/../fixtures/images';

    protected function setUp(): void
    {
        require_once self::PLUGIN . '/include/privacy.php';
        require_once self::PLUGIN . '/include/after_image.php';
    }

    /** @return resource */
    private static function stream(string $bytes)
    {
        $stream = fopen('php://temp/maxmemory:4194304', 'w+');
        self::assertIsResource($stream);
        fwrite($stream, $bytes);
        fseek($stream, 5); // the position is not relied on
        return $stream;
    }

    private static function end(string $bytes): ?int
    {
        return c2pa_check_image_end(self::stream($bytes));
    }

    /** @param list<array{int, int}> $announced */
    private static function after(string $bytes, array $announced = []): bool
    {
        return c2pa_check_after_image(self::stream($bytes), $announced);
    }

    private static function segment(int $marker, string $data): string
    {
        return "\xFF" . chr($marker) . pack('n', strlen($data) + 2) . $data;
    }

    private static function scan(string $data): string
    {
        return self::segment(0xDA, "\x01\x01\x00\x00\x3F\x00") . $data;
    }

    /** A JPEG in structure only, with $scans as everything from the first scan. */
    private static function jpeg(?string $scans = null): string
    {
        return "\xFF\xD8" . self::segment(0xE0, "JFIF\0") . ($scans ?? self::scan("\x12\x34")) . "\xFF\xD9";
    }

    private static function chunk(string $type, string $data): string
    {
        return pack('N', strlen($data)) . $type . $data . 'crc!';
    }

    private static function png(): string
    {
        return "\x89PNG\r\n\x1A\n" . self::chunk('IHDR', str_repeat("\0", 13)) . self::chunk('IDAT', 'IEND')
            . self::chunk('IEND', '');
    }

    private static function webp(string $data = 'data'): string
    {
        return 'RIFF' . pack('V', 4 + 8 + strlen($data)) . 'WEBPVP8 ' . pack('V', strlen($data)) . $data;
    }

    /** @return array<string, array{string}> */
    public static function jpegs(): array
    {
        $thumbnail = self::jpeg();
        return [
            'plain' => [self::jpeg()],
            'a whole JPEG in the metadata' => [
                "\xFF\xD8" . self::segment(0xE1, $thumbnail) . self::scan('x') . "\xFF\xD9",
            ],
            'several scans with tables between' => [
                self::jpeg(self::scan("\x01") . self::segment(0xC4, "\xFF\xD9") . self::scan("\x02")),
            ],
            'stuffed bytes and restart markers' => [
                self::jpeg(self::scan("a\xFF\x00b\xFF\xD0c\xFF\xD7\xFF\x00")),
            ],
            'fill bytes before a marker' => [
                "\xFF\xD8\xFF" . self::segment(0xE0, 'x') . self::scan("ab\xFF\xFF") . "\xFF\xD9",
            ],
            'markers without a length' => ["\xFF\xD8\xFF\x01" . self::scan('x') . "\xFF\xD9"],
            'nothing in the scan' => [self::jpeg(self::scan(''))],
        ];
    }

    // --- AC1 ---

    #[Test]
    #[DataProvider('jpegs')]
    public function ac1TheEndOfAJpeg(string $jpeg): void
    {
        self::assertSame(strlen($jpeg), self::end($jpeg));
        self::assertSame(strlen($jpeg), self::end($jpeg . "\xFF\xD9 more \xFF\xD9"));
        self::assertFalse(self::after($jpeg));
        self::assertTrue(self::after($jpeg . 'x'));
    }

    #[Test]
    public function ac1TheEndAnywhereInAPieceThatIsRead(): void
    {
        foreach ([65536, 131072] as $piece) {
            for ($n = $piece - 40; $n <= $piece + 4; $n++) {
                $jpeg = self::jpeg(self::scan(str_repeat("\xFF\x00", 8) . str_repeat('a', $n)));
                self::assertSame(strlen($jpeg), self::end($jpeg . 'xyz'), (string) $n);
                $stuffed = self::jpeg(self::scan(str_repeat('a', $n) . "\xFF\x00\xFF\xD3"));
                self::assertSame(strlen($stuffed), self::end($stuffed . 'xyz'), (string) $n);
            }
        }
    }

    /** @return iterable<string, array{string}> */
    public static function fixtures(): iterable
    {
        foreach (glob(self::IMAGES . '/*') ?: [] as $path) {
            // SPEC-001 amendment 6: these two have parts behind the image on purpose
            if (!in_array(basename($path), ['N-signed-parts.jpg', 'N-signed-optional-gone.jpg'], true)) {
                yield basename($path) => [$path];
            }
        }
    }

    #[Test]
    #[DataProvider('fixtures')]
    public function ac1TheFixturesHaveNothingAfterTheImage(string $path): void
    {
        $bytes = (string) file_get_contents($path);
        self::assertFalse(c2pa_check_file_after_image($path, [[]]));
        if (str_ends_with($path, '.jpg')) {
            self::assertSame(strlen($bytes), self::end($bytes));
        }
    }

    #[Test]
    public function ac1AFixtureWithSomethingAfterIt(): void
    {
        $path = (string) tempnam(sys_get_temp_dir(), 'c2pa');
        $image = (string) file_get_contents(self::IMAGES . '/A-plain.jpg');
        try {
            foreach (['text', "PK\x03\x04", "\0\0\0\x18ftypmp42"] as $data) {
                file_put_contents($path, $image . $data);
                self::assertTrue(c2pa_check_file_after_image($path, [[]]));
                self::assertSame($this->row($path)['findings'], json_encode([
                    ['category' => 'person_name', 'where' => 'file', 'item' => 'IFD0:Artist'],
                    ['category' => 'after_image', 'where' => 'file', 'item' => 'after_image'],
                    ['category' => 'identity', 'where' => 'manifest', 'item' => 'm'],
                ]));
            }
            $announced = [['MPF:MPImage2:MPImageStart' => strlen($image), 'MPF:MPImage2:MPImageLength' => 12]];
            self::assertFalse(c2pa_check_file_after_image($path, $announced), 'the 12 bytes are an announced image');
            file_put_contents($path, $image);
            self::assertStringNotContainsString('after_image', (string) $this->row($path)['findings']);
        } finally {
            unlink($path);
        }
    }

    /** @return array<string, string|int|null> the row that the scan of $path stores */
    private function row(string $path): array
    {
        $stored = null;
        c2pa_check_scan_resource(
            1,
            static fn (): array => ['operational' => true, 'checks' => []],
            static fn (): string => $path,
            static fn (): array => [['EXIF:IFD0:Artist' => 'Test']],
            [['category' => 'identity', 'where' => 'manifest', 'item' => 'm']],
            static function (int $ref, array $row) use (&$stored): void {
                $stored = $row;
            }
        );
        self::assertIsArray($stored);
        self::assertSame('done', $stored['status']);
        /** @var array<string, string|int|null> $stored */
        return $stored;
    }

    // --- AC2 ---

    #[Test]
    public function ac2Png(): void
    {
        $png = self::png();
        self::assertSame(strlen($png), self::end($png));
        self::assertSame(strlen($png), self::end($png . self::chunk('IEND', '')));
        self::assertFalse(self::after($png));
        self::assertTrue(self::after($png . 'x'));
    }

    #[Test]
    public function ac2Webp(): void
    {
        $webp = self::webp();
        self::assertSame(strlen($webp), self::end($webp . 'xyz'));
        self::assertFalse(self::after($webp));
        self::assertTrue(self::after($webp . 'x'));

        $odd = self::webp('odd');
        self::assertFalse(self::after($odd), 'without the padding byte');
        self::assertFalse(self::after($odd . 'P'), 'with it');
        self::assertTrue(self::after($odd . 'Px'));
    }

    // --- AC3 ---

    #[Test]
    public function ac3ZerosAndAnnouncedImages(): void
    {
        $jpeg = self::jpeg();
        $end = strlen($jpeg);
        $zeros = str_repeat("\0", 70000);

        self::assertFalse(self::after($jpeg . $zeros));
        self::assertTrue(self::after($jpeg . $zeros . "\x01"));
        self::assertTrue(self::after($jpeg . "\x01" . $zeros));

        // zeros, image of 4, zeros, image of 3, zeros
        $bytes = $jpeg . "\0\0" . 'IMG2' . "\0" . 'IM3' . "\0\0";
        $two = [[$end + 2, 4], [$end + 7, 3]];
        self::assertFalse(self::after($bytes, $two));
        self::assertFalse(self::after($bytes, array_reverse($two)), 'in any order');
        self::assertTrue(self::after($bytes, [$two[0]]));
        self::assertTrue(self::after($bytes, [$two[1]]));
        self::assertTrue(self::after($bytes . 'x', $two));
        self::assertTrue(self::after($jpeg . 'x' . substr($bytes, $end + 1), $two));
        self::assertTrue(self::after(substr_replace($bytes, 'x', $end + 6, 1), $two));
        // overlapping, inside one another, before the end, past the end, none
        self::assertFalse(self::after($bytes, [[$end + 2, 8], [$end + 3, 2], [0, 5]]));
        self::assertFalse(self::after($bytes, [[0, 99999]]));
        self::assertTrue(self::after($bytes, [[$end + 2, 0], [$end + 99999, 4]]));
        self::assertTrue(self::after($bytes, [[$end + 2, -4], [-5, 3]]));
    }

    #[Test]
    public function ac3TheAnnouncedImagesInExiftoolsOutput(): void
    {
        $json = [[
            'MPF:MPImage1:MPImageStart' => 0,
            'MPF:MPImage1:MPImageLength' => 900,
            'MPF:MPImage2:MPImageStart' => 1000,
            'MPF:MPImage2:MPImageLength' => '40',
            'MPF:MPImage3:MPImageLength' => 50,
            'MPF:MPImage3:MPImageStart' => 2000,
            'MPF:MPImage4:MPImageStart' => 3000,
            'MPF:MPImage5:MPImageLength' => 60,
            'MPF:MPImage6:MPImageStart' => 'odd',
            'MPF:MPImage6:MPImageLength' => ['x'],
            'XMP:MPImage7:MPImageStart' => 4000,
            'XMP:MPImage7:MPImageLength' => 10,
        ]];
        self::assertSame([[1000, 40], [2000, 50]], c2pa_check_announced_images($json));
        self::assertSame([], c2pa_check_announced_images([]));
        self::assertSame([], c2pa_check_announced_images(['x']));
    }

    // --- AC4 ---

    /** @return array<string, array{string}> */
    public static function noEnd(): array
    {
        $jpeg = self::jpeg();
        $png = self::png();
        return [
            'empty' => [''],
            'one byte' => ["\xFF"],
            'text' => ['just text, and then more'],
            'TIFF' => ["II*\0" . str_repeat('x', 100)],
            'GIF' => ['GIF89a' . str_repeat('x', 100)],
            'WAV' => ['RIFF' . pack('V', 12) . 'WAVEfmt 1234'],
            'JPEG: no end' => [substr($jpeg, 0, -2)],
            'JPEG: half an end' => [substr($jpeg, 0, -1)],
            'JPEG: ends in a segment' => ["\xFF\xD8\xFF\xE0\xFF\xFFabc\xFF\xD9"],
            'JPEG: ends in a length' => ["\xFF\xD8\xFF\xE0\x00"],
            'JPEG: no image' => ["\xFF\xD8" . self::segment(0xE0, 'x') . "\xFF\xD9 and more"],
            'JPEG: no marker' => ["\xFF\xD8 no marker \xFF\xD9 and more"],
            'JPEG: a length below 2' => ["\xFF\xD8\xFF\xE0\x00\x01" . self::scan('x') . "\xFF\xD9 and more"],
            'JPEG: starts again' => ["\xFF\xD8" . self::scan('x') . $jpeg . ' and more'],
            'JPEG: a second start' => ["\xFF\xD8" . self::scan('x') . "\xFF\xD8\x00\x02\xFF\xD9 and more"],
            'JPEG: a restart outside the scan' => [
                "\xFF\xD8\xFF\xD0\x00\x02" . self::scan('x') . "\xFF\xD9 and more",
            ],
            'PNG: no end' => [substr($png, 0, -12)],
            'PNG: ends in the last chunk' => [substr($png, 0, -1)],
            'PNG: a chunk longer than the file' => [substr($png, 0, 8) . "\x7F\xFF\xFF\xFFIDATx"],
            'WebP: longer than the file' => [substr(self::webp(), 0, -1)],
            'WebP: no length' => ['RIFF' . pack('V', 0) . 'WEBP and more'],
        ];
    }

    #[Test]
    #[DataProvider('noEnd')]
    public function ac4NoEnd(string $bytes): void
    {
        self::assertNull(self::end($bytes));
        self::assertFalse(self::after($bytes));
    }

    #[Test]
    public function ac4AFileMadeToTakeLongIsGivenUp(): void
    {
        $jpeg = "\xFF\xD8" . str_repeat(self::segment(0xE0, ''), 100000) . self::scan('x') . "\xFF\xD9 and more";
        self::assertNull(self::end($jpeg));
        $fill = "\xFF\xD8" . str_repeat("\xFF", 100000) . "\xE0\x00\x02" . self::scan('x') . "\xFF\xD9 and more";
        self::assertNull(self::end($fill));
        $scans = "\xFF\xD8" . str_repeat(self::scan(''), 100000) . "\xFF\xD9 and more";
        self::assertNull(self::end($scans));
        $png = substr(self::png(), 0, 8) . str_repeat(self::chunk('IDAT', ''), 200000) . substr(self::png(), -12) . 'x';
        self::assertNull(self::end($png));
        // an ordinary large file is not
        $jpeg = "\xFF\xD8" . str_repeat(self::segment(0xE2, 'x'), 1000) . self::scan('x') . "\xFF\xD9";
        self::assertSame(strlen($jpeg), self::end($jpeg));
        $png = substr(self::png(), 0, 8) . str_repeat(self::chunk('IDAT', 'x'), 20000) . substr(self::png(), -12);
        self::assertSame(strlen($png), self::end($png));
    }

    #[Test]
    public function ac4AFileThatCannotBeOpenedGivesNothing(): void
    {
        self::assertFalse(c2pa_check_file_after_image(self::IMAGES . '/no-such-file.jpg', [[]]));
        self::assertFalse(c2pa_check_file_after_image(self::IMAGES, [[]]));
    }

    // --- step 2, AC5 to AC7 ---

    private const WORDING = [
        'en' => [
            'category' => 'Data after the image (may be a video or another file)',
            'advice' => 'Check what this is; the picture does not show it.',
        ],
        'nl' => [
            'category' => 'Gegevens achter de afbeelding (kan een filmpje of ander bestand zijn)',
            'advice' => 'Controleer wat dit is; op de afbeelding is het niet te zien.',
        ],
    ];

    /** Amendment 1. */
    private const IN_THE_FILE = ['en' => 'in the file', 'nl' => 'in het bestand'];

    /** @return array<string, string> */
    private static function lang(string $language): array
    {
        $lang = [];
        require self::PLUGIN . '/languages/' . $language . '.php';
        /** @var array<string, string> $lang */
        return $lang;
    }

    /** @return array{status: string, findings: string} */
    private static function privacy(): array
    {
        return ['status' => 'done', 'findings' => (string) json_encode([
            ['category' => 'file_name', 'where' => 'manifest', 'item' => 'ingredient.title'],
            ['category' => 'after_image', 'where' => 'file', 'item' => 'after_image'],
            ['category' => 'embedded_image', 'where' => 'file', 'item' => 'IFD1:ThumbnailImage'],
        ])];
    }

    #[Test]
    public function ac5ThePanel(): void
    {
        require_once self::PLUGIN . '/include/panel.php';
        foreach (self::WORDING as $language => $wording) {
            $lang = self::lang($language);
            foreach (['general' => 'medium', 'source' => 'high'] as $profile => $level) {
                $html = c2pa_check_render_panel(null, $lang, true, self::privacy(), null, null, '', $profile);
                self::assertStringContainsString(
                    '<li data-category="after_image"><strong>' . $wording['category'] . '</strong>: '
                        . self::IN_THE_FILE[$language]
                        . ' <span class="c2pa-check-level" data-c2pa-level="' . $level . '">',
                    $html
                );
                self::assertStringContainsString($wording['advice'], $html);
            }
            self::assertStringNotContainsString(
                'after_image',
                c2pa_check_render_panel(null, $lang, false, self::privacy())
            );
        }
        // within a level after the embedded image
        self::assertMatchesRegularExpression(
            '/data-category="embedded_image".*data-category="after_image".*data-category="file_name"/s',
            c2pa_check_render_panel(null, self::lang('en'), true, self::privacy())
        );
    }

    #[Test]
    public function ac5TheReportAndTheCsv(): void
    {
        require_once self::PLUGIN . '/include/report.php';
        $report = c2pa_check_report_build([['ref' => '9', 'status' => 'none', 'pstatus' => 'done',
            'findings' => self::privacy()['findings'], 'geo_lat' => null, 'geo_long' => null,
            'verified_at' => '2026-12-11 12:00:00']]);

        self::assertSame(['file' => 1, 'credentials' => 0], $report['categories']['after_image'] ?? null);
        self::assertSame(
            "9,none,embedded_image:file;after_image:file;file_name:manifest,no,2026-12-11 12:00:00,medium,\r\n",
            c2pa_check_report_csv_line($report['list'][0])
        );
        foreach (self::WORDING as $language => $wording) {
            $summary = c2pa_check_report_summary(null, $report, self::lang($language));
            self::assertStringContainsString(
                '<th>' . $wording['category'] . '</th><td data-count="after_image-file">1</td>',
                $summary
            );
        }
    }

    #[Test]
    public function ac5TheListOfTheReport(): void
    {
        require_once self::PLUGIN . '/include/report.php';
        $report = c2pa_check_report_build([['ref' => '9', 'status' => 'none', 'pstatus' => 'done',
            'findings' => self::privacy()['findings'], 'geo_lat' => null, 'geo_long' => null,
            'verified_at' => '2026-12-11 12:00:00']]);
        foreach (self::WORDING as $language => $wording) {
            $lang = self::lang($language);
            $html = c2pa_check_report_rows($report['list'], $lang, 10, '/v?ref=', '/c');
            self::assertStringContainsString($wording['category'] . ': ' . self::IN_THE_FILE[$language] . '<', $html);
            self::assertStringContainsString(
                $lang['c2pa_check_category_embedded_image'] . ': ' . $lang['c2pa_check_where_file'] . '<',
                $html,
                'the other kinds as they were'
            );
        }
    }

    #[Test]
    public function ac6TheRulesAreAtLeastVersionSix(): void
    {
        self::assertGreaterThanOrEqual(6, C2PA_CHECK_PRIVACY_RULES); // 7 since SPEC-028
    }
}
