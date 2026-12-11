<?php

declare(strict_types=1);

namespace C2paCheck\Tests\Unit;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

/** SPEC-023 step 1: the values behind the findings, and how they are shown. All values are fictitious. */
#[Group('SPEC-023')]
final class ValuesTest extends TestCase
{
    private const PLUGIN = __DIR__ . '/../../plugin/c2pa_check';
    private const IMAGES = __DIR__ . '/../fixtures/images';

    protected function setUp(): void
    {
        require_once self::PLUGIN . '/vendor/autoload.php';
        require_once self::PLUGIN . '/include/privacy.php';
        require_once self::PLUGIN . '/include/panel.php';
        require_once self::PLUGIN . '/include/values.php';
    }

    /** @return array<string, string> */
    private static function lang(string $language = 'en'): array
    {
        $lang = [];
        require self::PLUGIN . '/languages/' . $language . '.php';
        /** @var array<string, string> $lang */
        return $lang;
    }

    /**
     * @param list<mixed> $values
     * @return array{category: string, where: string, item: string, values: list<mixed>}
     */
    private static function found(
        array $values,
        string $category = 'person_name',
        string $where = 'file',
        string $item = 'IFD0:Artist',
    ): array {
        return ['category' => $category, 'where' => $where, 'item' => $item, 'values' => $values];
    }

    /** @param list<array{category: string, where: string, item: string, values: list<mixed>}> $found */
    private static function html(array $found, string $language = 'en', string $profile = 'general'): string
    {
        return c2pa_check_render_values($found, self::lang($language), $profile);
    }

    /** @return list<string> the values on the page, as a reader sees them */
    private static function shown(string $html): array
    {
        preg_match_all('~<dd><bdi>(.*?)</bdi></dd>~s', $html, $m);
        return array_map(static fn (string $v): string => html_entity_decode($v, ENT_QUOTES), $m[1]);
    }

    /** @return list<array{category: string, where: string, item: string, values: list<mixed>}> */
    private static function read(string $fixture): array
    {
        $path = self::IMAGES . '/' . $fixture;
        $json = c2pa_check_run_exiftool(escapeshellarg('exiftool'), $path);
        self::assertIsArray($json, 'ExifTool must be installed to run this test');
        $stream = fopen($path, 'rb');
        self::assertIsResource($stream);
        $report = (new \Provemark\C2paVerifier\Verifier\Verifier())->verify($stream)->toArray();
        return [...c2pa_check_file_found($json), ...c2pa_check_manifest_found($report)];
    }

    // --- AC1 ---

    /** @return iterable<string, array{string}> */
    public static function fixtures(): iterable
    {
        foreach (glob(self::IMAGES . '/*') ?: [] as $path) {
            yield basename($path) => [basename($path)];
        }
    }

    #[Test]
    #[DataProvider('fixtures')]
    public function ac1ThePageHasTheKindsAndPlacesOfThePanel(string $fixture): void
    {
        $found = self::read($fixture);
        $findings = array_map(static function (array $entry): array {
            unset($entry['values']);
            return $entry;
        }, $found);
        $lang = self::lang();
        foreach (['general', 'source'] as $profile) {
            $privacy = ['status' => 'done', 'findings' => json_encode($findings)];
            $panel = c2pa_check_render_privacy($privacy, $lang, null, false, $profile);
            preg_match_all('~<li data-category="([a-z_]+)"><strong>.*?</strong>: (.*?) <span~', $panel, $m);
            $page = [];
            foreach (explode('<li data-category="', self::html($found, 'en', $profile)) as $i => $part) {
                if ($i > 0) {
                    preg_match_all('~<p data-place="[a-z_]+">(.*?)</p>~', $part, $places);
                    $page[(string) strtok($part, '"')] = implode('; ', $places[1]);
                }
            }
            self::assertSame(array_combine($m[1], $m[2]), $page, $profile);
        }
    }

    #[Test]
    public function ac1TheFindingsAreWhatWasFoundWithoutTheValues(): void
    {
        $json = [['EXIF:IFD0:Artist' => 'Test Person (fictitious)', 'EXIF:IFD0:Model' => 'TestModel']];
        $found = c2pa_check_file_found($json);

        self::assertSame([self::found(['Test Person (fictitious)'])], $found);
        self::assertSame(
            [['category' => 'person_name', 'where' => 'file', 'item' => 'IFD0:Artist']],
            c2pa_check_file_findings($json)
        );
    }

    #[Test]
    public function ac1TheValuesInAFile(): void
    {
        $html = self::html(self::read('D-signed-personal.jpg'));

        self::assertStringContainsString('<dt>IFD0:Artist</dt><dd><bdi>Test Person (fictitious)</bdi></dd>', $html);
        self::assertStringContainsString('<dt>ExifIFD:SerialNumber</dt><dd><bdi>TEST-BODY-0001</bdi></dd>', $html);
        self::assertStringContainsString(
            '<dt>stds.exif/exifEX:BodySerialNumber</dt><dd><bdi>TEST-BODY-0001</bdi></dd>',
            $html
        );
        self::assertStringContainsString('<dt>stds.exif/exif:GPSLatitude</dt><dd><bdi>52,24.0N</bdi></dd>', $html);
        self::assertStringNotContainsString('TestModel', $html, 'not a finding');
        self::assertStringNotContainsString('created', $html, 'not a finding');
        self::assertSame(1, substr_count($html, 'TEST-LENS-0001'));
    }

    #[Test]
    public function ac1TheValuesInTheCredentials(): void
    {
        $html = self::html(self::read('G-signed-metadata.jpg'));
        self::assertStringContainsString(
            '<dt>cawg.metadata/dc:creator</dt><dd><bdi>Test Person (fictitious)</bdi></dd>',
            $html
        );
        self::assertStringContainsString(
            '<dt>stds.schema-org.CreativeWork/copyrightHolder</dt><dd><bdi>Test Rights Holder (fictitious)</bdi></dd>',
            $html
        );

        $html = self::html(self::read('J-signed-people-places.jpg'));
        self::assertStringContainsString(
            '<dt>cawg.metadata/Iptc4xmpExt:LocationCreated</dt><dd><bdi>ext:City: Testcity (fictitious)</bdi></dd>',
            $html
        );
        self::assertStringNotContainsString('Testland', $html, 'a country is not a finding');

        $html = self::html(self::read('I-signed-ingredient.jpg'));
        self::assertStringContainsString(
            '<dt>claim.title</dt><dd><bdi>portrait-test-person-fictitious.jpg</bdi></dd>',
            $html
        );
        self::assertStringNotContainsString('I-signed-ingredient.jpg', $html, 'the file itself');
    }

    #[Test]
    public function ac1TheTitleOfAnIngredientAndEveryEarlierVersion(): void
    {
        $manifest = static fn (string $title, array $ingredients = []): array => ['title' => $title,
            'ingredients' => $ingredients, 'assertions' => [
                ['label' => 'stds.exif', 'data' => ['tiff:Artist' => "Artist of $title"]],
                ['label' => 'stds.exif__1', 'data' => ['tiff:Artist' => "Second of $title"]],
            ]];
        $found = c2pa_check_manifest_found(['active_manifest' => 'a', 'manifests' => [
            'b' => $manifest('b.jpg'),
            'a' => $manifest('a.jpg', [['title' => 'b.jpg'], ['title' => 'x.jpg'], ['title' => ' ']]),
            'c' => $manifest('c.jpg'),
        ]]);

        self::assertSame([
            self::found(['Artist of a.jpg', 'Second of a.jpg'], 'person_name', 'manifest', 'stds.exif/tiff:Artist'),
            self::found(['b.jpg', 'x.jpg'], 'file_name', 'manifest', 'ingredient.title'),
            self::found(
                ['Artist of b.jpg', 'Second of b.jpg', 'Artist of c.jpg', 'Second of c.jpg'],
                'person_name',
                'ingredient_manifest',
                'stds.exif/tiff:Artist'
            ),
            self::found(['b.jpg', 'c.jpg'], 'file_name', 'ingredient_manifest', 'claim.title'),
        ], $found);
    }

    #[Test]
    public function ac1ANumberOfMakersWithTheSameField(): void
    {
        $found = c2pa_check_file_found([[
            'MakerNotes:Canon:SerialNumber' => 12345678,
            'MakerNotes:Nikon:SerialNumber' => 'TEST-2',
        ]]);
        self::assertSame(['device_serial', 'maker_note'], array_column($found, 'category'));
        self::assertSame([12345678, 'TEST-2'], $found[0]['values']);
        self::assertSame(['12345678', 'TEST-2'], self::shown(self::html($found)));
    }

    // --- AC2 ---

    #[Test]
    public function ac2SomeKindsAreOnlySaidToBeThere(): void
    {
        foreach (['en' => 'Present; not shown here.', 'nl' => 'Aanwezig; wordt hier niet getoond.'] as $l => $text) {
            foreach (['maker_note', 'embedded_image', 'after_image', 'identity'] as $category) {
                $html = self::html([self::found(['TEST-SECRET'], $category)], $l);
                self::assertStringContainsString("<p>$text</p>", $html);
                self::assertStringNotContainsString('TEST-SECRET', $html);
                self::assertStringNotContainsString('<dl', $html);
            }
            self::assertStringNotContainsString($text, self::html([self::found(['x'])], $l));
        }
    }

    #[Test]
    public function ac2TheSerialNumberInMakerNotesIsShown(): void
    {
        $html = self::html(self::read('H-maker-note.jpg'));

        self::assertSame(['0012345678'], self::shown($html));
        self::assertStringNotContainsString('Binary data', $html);
    }

    #[Test]
    public function ac2AValueThatIsNoTextIsSaidToBeThere(): void
    {
        foreach ([[new \stdClass()], ["\u{202E}"], []] as $values) {
            $html = self::html([self::found($values)]);
            self::assertSame([], self::shown($html));
            self::assertStringContainsString('Present; not shown here.', $html);
        }
    }

    // --- AC3 ---

    #[Test]
    public function ac3AValueIsText(): void
    {
        $value = '<a href="https://example.test">x</a><script>alert("1")</script> \' &amp;';
        $html = self::html([self::found([$value])]);

        self::assertSame([$value], self::shown($html));
        self::assertStringNotContainsString('<a', $html);
        self::assertStringNotContainsString('<script', $html);
        self::assertStringNotContainsString('<a', self::html([self::found(['https://example.test'])]), 'no link');
    }

    /** @return iterable<string, array{mixed, list<string>}> */
    public static function values(): iterable
    {
        yield 'control characters' => ["a\x00b\x1Bc\x7Fd\u{85}e", ['a b c d e']];
        yield 'lines' => ["Street 1\r\n  Town\tX", ['Street 1 Town X']];
        yield 'direction' => ["a\u{202E}b\u{2066}c\u{200F}d\u{061C}e\u{200E}f\u{2069}g\u{202A}", ['abcdefg']];
        yield 'what a script needs stays' => ["می\u{200C}خواهم", ["می\u{200C}خواهم"]];
        yield 'not UTF-8' => ["a\xFFb", ['a?b']];
        yield 'a number' => [12.5, ['12.5']];
        yield 'true' => [true, ['true']];
        yield 'a list' => [['x', 'y', ' ', null], ['x', 'y']];
        yield 'named parts' => [['name' => 'N', 'geo' => ['lat' => 1, 'list' => ['p', 'q']]],
            ['name: N', 'geo/lat: 1', 'geo/list: p', 'geo/list: q']];
        yield 'a hostile part name' => [["\u{202E}<b>" => 'N'], ['<b>: N']];
        yield '500' => [str_repeat('é', 500), [str_repeat('é', 500)]];
        yield '501' => [str_repeat('é', 501), [str_repeat('é', 500) . '…']];
    }

    /** @param list<string> $expected */
    #[Test]
    #[DataProvider('values')]
    public function ac3AValueIsCleaned(mixed $value, array $expected): void
    {
        self::assertSame($expected, self::shown(self::html([self::found([$value])])));
    }

    #[Test]
    public function ac3NoMoreThanAHundredPerKindAndPlace(): void
    {
        $many = array_map('strval', range(1, 101));
        $texts = [
            'en' => 'There are more; the first 100 are shown.',
            'nl' => 'Er zijn er meer; de eerste 100 worden getoond.',
        ];
        foreach ($texts as $language => $text) {
            $html = self::html([
                self::found(array_slice($many, 0, 60)),
                self::found(array_slice($many, 60), 'person_name', 'file', 'XMP-dc:Creator'),
                self::found(array_slice($many, 0, 100), 'person_name', 'manifest'),
                self::found([$many], 'contact'),
            ], $language);
            self::assertCount(300, self::shown($html));
            self::assertSame(2, substr_count($html, $text), 'contact, and the names in the file');
        }
    }

    #[Test]
    public function ac3ManyValuesDoNotTakeMuchTime(): void
    {
        $deep = 'x';
        for ($i = 0; $i < 400; $i++) {
            $deep = ['part' => $deep];
        }
        $start = hrtime(true);
        $html = self::html([self::found([$deep, array_fill(0, 300000, 'x'), str_repeat('x', 5000000)])]);
        self::assertLessThan(2, (hrtime(true) - $start) / 1e9);
        self::assertCount(100, self::shown($html));
        self::assertLessThan(200000, strlen($html));
    }

    #[Test]
    public function ac1DataAfterTheImageAreInTheFileAndNotInItsMetadata(): void
    {
        $html = self::html([self::found([], 'after_image', 'file', 'after_image')]);

        self::assertStringContainsString('<p data-place="file">in the file</p>', $html);
    }

    #[Test]
    public function ac1NothingFoundGivesNothing(): void
    {
        self::assertSame('', self::html([]));
    }
}
