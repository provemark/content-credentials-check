<?php

declare(strict_types=1);

namespace C2paCheck\Tests\Unit;

use C2paCheck\Tests\Unit\Fixtures\FakeResourceSpace;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

/**
 * SPEC-023 step 2: the button and the page, with ResourceSpace's functions
 * replaced by fakes. The real page is tested by tests/integration/values.sh.
 */
#[Group('SPEC-023')]
#[RunTestsInSeparateProcesses]
final class ValuesPageTest extends TestCase
{
    private const PLUGIN = __DIR__ . '/../../plugin/c2pa_check';
    private const FILE = __DIR__ . '/../fixtures/images/D-signed-personal.jpg';
    private const SHA = 'aaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaa';

    protected function setUp(): void
    {
        require_once __DIR__ . '/fixtures/resourcespace/FakeResourceSpace.php';
        require_once __DIR__ . '/fixtures/resourcespace/fakes.php';
        require_once self::PLUGIN . '/hooks/view.php';
        require_once self::PLUGIN . '/include/privacy.php';
        require_once self::PLUGIN . '/include/values.php';
        require_once self::PLUGIN . '/include/values_data.php';
        FakeResourceSpace::reset('/a/file.jpg');
        FakeResourceSpace::$permissions = ['a'];
        FakeResourceSpace::$resourceRows = [['ref' => '38', 'file_sha256' => self::SHA]];
        $GLOBALS['lang'] = self::lang();
        $GLOBALS['ref'] = '38';
        $GLOBALS['k'] = '';
        $GLOBALS['baseurl_short'] = '/rs/';
    }

    /** @return array<string, string> */
    private static function lang(string $language = 'en'): array
    {
        $lang = [];
        require self::PLUGIN . '/languages/' . $language . '.php';
        /** @var array<string, string> $lang */
        return $lang;
    }

    // --- the approved wording ---

    #[Test]
    public function ac1TheApprovedWording(): void
    {
        $strings = [
            'button' => ['Show the values', 'Waarden bekijken'],
            'title' => ['Personal data in this file', 'Persoonsgegevens in dit bestand'],
            'note' => ['Read from the file just now. Nothing on this page is kept.',
                'Zojuist uit het bestand gelezen. Niets op deze pagina wordt bewaard.'],
            'changed' => ['The file has changed since the last check.',
                'Het bestand is gewijzigd sinds de laatste controle.'],
            'incomplete' => ['The values could not all be read.', 'Niet alle waarden konden worden gelezen.'],
            'none' => ['No personal data was found in this file.',
                'In dit bestand zijn geen persoonsgegevens gevonden.'],
            'back' => ['Back to the resource', 'Terug naar de bron'],
        ];
        $en = self::lang();
        $nl = self::lang('nl');
        foreach ($strings as $key => $texts) {
            $key = 'c2pa_check_values_' . $key;
            self::assertSame($texts, [$en[$key] ?? null, $nl[$key] ?? null]);
        }
    }

    // --- the button ---

    private static function view(string $findings = '[{"category":"location","where":"file","item":"x"}]'): string
    {
        FakeResourceSpace::$selectRows = [['status' => 'valid', 'format' => 'jpeg', 'failure_codes' => '[]',
            'error' => null, 'file_sha256' => self::SHA, 'verifier_version' => '0.13.0',
            'verified_at' => '2026-12-11 12:00:00']];
        FakeResourceSpace::$privacyRows = [['status' => 'done', 'findings' => $findings]];
        FakeResourceSpace::$resourceRows = [['geo_lat' => null, 'geo_long' => null, 'file_extension' => 'jpg']];
        ob_start();
        try {
            HookC2pa_checkViewCustompanels();
        } finally {
            $html = (string) ob_get_clean();
        }
        return $html;
    }

    #[Test]
    public function ac1TheButton(): void
    {
        self::assertStringContainsString(
            '<form method="post" action="/rs/plugins/c2pa_check/pages/values.php" class="c2pa-check-values-form">'
                . '<input type="hidden" name="CSRFToken" value="fake"><input type="hidden" name="ref" value="38">'
                . '<input type="submit" value="Show the values"></form>',
            self::view()
        );
    }

    #[Test]
    public function ac5NoButton(): void
    {
        self::assertStringNotContainsString('values.php', self::view('[]'), 'nothing found');
        self::assertStringNotContainsString('values.php', self::view('[{"category":"x","where":"y"}]'));
        self::assertStringNotContainsString('values.php', self::view('broken'));
        foreach ([1, 2, '1', false, null] as $access) {
            FakeResourceSpace::$access = $access;
            $html = self::view();
            self::assertStringNotContainsString('values.php', $html, var_export($access, true));
            self::assertStringContainsString('data-category="location"', $html);
        }
        FakeResourceSpace::$access = 0;
        FakeResourceSpace::$accessThrows = true;
        $html = self::view();
        self::assertStringNotContainsString('values.php', $html);
        self::assertStringContainsString('data-category="location"', $html, 'the panel itself');
        FakeResourceSpace::$accessThrows = false;
        FakeResourceSpace::$permissions = [];
        self::assertStringNotContainsString('values.php', self::view());
        FakeResourceSpace::$permissions = ['a'];
        $GLOBALS['k'] = 'abc';
        self::assertSame('', self::view(), 'a share link');
    }

    // --- AC5: who may ---

    #[Test]
    public function ac5AnAdministratorWhoAsks(): void
    {
        $GLOBALS['use_error_exception'] = 'before';
        foreach ([0, '0'] as $access) {
            FakeResourceSpace::$access = $access;
            self::assertSame(
                ['ref' => 38, 'path' => '/a/file.jpg', 'checked' => self::SHA],
                c2pa_check_values_request(true, 'POST', ['ref' => '38'])
            );
        }
        self::assertSame('before', $GLOBALS['use_error_exception']);
        self::assertTrue(FakeResourceSpace::$queries[0]['exceptionMode']);
        FakeResourceSpace::$resourceRows = [['ref' => '38', 'file_sha256' => null]];
        FakeResourceSpace::$path = '';
        self::assertSame(
            ['ref' => 38, 'path' => false, 'checked' => null],
            c2pa_check_values_request(true, 'POST', ['ref' => '38'])
        );
    }

    #[Test]
    public function ac5RefusedWithoutReading(): void
    {
        $post = ['ref' => '38'];
        $refused = [[false, 'POST', $post], [true, 'GET', $post], [true, null, $post], [true, 'POST', []]];
        foreach (['', '0', '-38', '38x', '+38', '038', "38\n", '99999999999', 38, ['38'], null] as $ref) {
            $refused[] = [true, 'POST', ['ref' => $ref]];
        }
        foreach ($refused as $i => $arguments) {
            self::assertNull(c2pa_check_values_request(...$arguments), "case $i");
        }
        FakeResourceSpace::$permissions = [];
        self::assertNull(c2pa_check_values_request(true, 'POST', $post));
        FakeResourceSpace::$permissions = ['a'];
        foreach ([1, 2, 99, '1', false, null] as $access) {
            FakeResourceSpace::$access = $access;
            self::assertNull(c2pa_check_values_request(true, 'POST', $post));
        }
        FakeResourceSpace::$accessThrows = true;
        self::assertNull(c2pa_check_values_request(true, 'POST', $post));
        self::assertSame([], FakeResourceSpace::$queries);
        self::assertSame([], FakeResourceSpace::$paths);
    }

    #[Test]
    public function ac5AResourceThatIsNotThereIsRefusedTheSameWay(): void
    {
        FakeResourceSpace::$resourceRows = [];
        self::assertNull(c2pa_check_values_request(true, 'POST', ['ref' => '38']));
        FakeResourceSpace::$queryThrows = true;
        self::assertNull(c2pa_check_values_request(true, 'POST', ['ref' => '38']));
        self::assertSame([], FakeResourceSpace::$paths);
    }

    // --- AC4, AC7: reading ---

    /** @return array{category: string, where: string, item: string, values: list<mixed>} */
    private static function found(string $category = 'person_name', string $where = 'manifest'): array
    {
        return ['category' => $category, 'where' => $where, 'item' => 'an/item', 'values' => ['Fictitious']];
    }

    /** @return list<mixed> */
    private static function exiftool(): array
    {
        return [['EXIF:IFD0:Artist' => 'Test Person (fictitious)']];
    }

    #[Test]
    public function ac4TheFileIsRead(): void
    {
        $read = c2pa_check_read_values(
            self::FILE,
            static fn (string $path): array => $path === self::FILE ? self::exiftool() : [],
            /** @param resource $stream */
            static fn ($stream): array => str_starts_with((string) fread($stream, 2), "\xFF\xD8")
                ? [self::found()] : [], // not at the start of the file
        );

        self::assertTrue($read['complete']);
        self::assertSame(hash_file('sha256', self::FILE), $read['sha256']);
        self::assertSame(['file', 'manifest'], array_column($read['found'], 'where'));
        self::assertSame(['IFD0:Artist', 'an/item'], array_column($read['found'], 'item'));
    }

    #[Test]
    public function ac1DataAfterTheImageAreFound(): void
    {
        $path = (string) tempnam(sys_get_temp_dir(), 'c2pa');
        file_put_contents($path, file_get_contents(dirname(self::FILE) . '/A-plain.jpg') . 'fictitious data');
        try {
            $read = c2pa_check_read_values($path, static fn (): array => [[]], static fn (): array => []);
        } finally {
            unlink($path);
        }
        self::assertSame(
            [['category' => 'after_image', 'where' => 'file', 'item' => 'after_image', 'values' => []]],
            $read['found']
        );
        self::assertTrue($read['complete']);
    }

    #[Test]
    public function ac7ThePartThatCouldBeRead(): void
    {
        $ok = static fn (): array => self::exiftool();
        $manifests = static fn (): array => [self::found()];
        $throws = static function (): never {
            throw new \RuntimeException('fictitious');
        };
        foreach ([static fn (): ?array => null, static fn (): string => 'timeout', $throws] as $exiftool) {
            $read = c2pa_check_read_values(self::FILE, $exiftool, $manifests);
            self::assertFalse($read['complete']);
            self::assertSame(['an/item'], array_column($read['found'], 'item'));
        }
        foreach ([static fn (): ?array => null, $throws] as $fails) {
            $read = c2pa_check_read_values(self::FILE, $ok, $fails);
            self::assertFalse($read['complete']);
            self::assertSame(['IFD0:Artist'], array_column($read['found'], 'item'));
            self::assertNotNull($read['sha256']);
        }
        foreach ([false, '', '/does/not/exist.jpg', sys_get_temp_dir()] as $path) {
            self::assertSame(
                ['found' => [], 'complete' => false, 'sha256' => null],
                c2pa_check_read_values($path, $ok, $manifests)
            );
        }
    }

    #[Test]
    public function ac7TheCredentialsOfAFile(): void
    {
        require_once self::PLUGIN . '/vendor/autoload.php';
        $read = static function (string $bytes): ?array {
            $stream = fopen('php://memory', 'w+');
            self::assertIsResource($stream);
            fwrite($stream, $bytes);
            rewind($stream);
            return c2pa_check_manifest_values($stream);
        };
        $found = $read((string) file_get_contents(self::FILE));
        self::assertNotNull($found);
        self::assertSame(['stds.exif/exif:GPSLatitude', 'stds.exif/exif:GPSLongitude',
            'stds.exif/exifEX:BodySerialNumber'], array_column($found, 'item'));
        self::assertSame([], $read((string) file_get_contents(dirname(self::FILE) . '/A-plain.jpg')));
        self::assertNull($read('a text, which the verifier does not read'));
    }

    // --- the page ---

    /** @param array{found?: list<mixed>, complete?: bool, sha256?: string|null} $read */
    private static function page(array $read, ?string $checked = self::SHA): string
    {
        /** @var array{found: list<array{category: string, where: string, item: string, values: list<mixed>}>,
         *     complete: bool, sha256: string|null} $read */
        $read += ['found' => [self::found()], 'complete' => true, 'sha256' => self::SHA];
        return c2pa_check_render_values_page($read, $checked, self::lang(), 'general', '/rs/pages/view.php?ref=38');
    }

    #[Test]
    public function ac4ThePage(): void
    {
        $html = self::page([]);

        self::assertStringContainsString('<h1>Personal data in this file</h1>', $html);
        self::assertStringContainsString('<a href="/rs/pages/view.php?ref=38">Back to the resource</a>', $html);
        self::assertStringContainsString('Read from the file just now. Nothing on this page is kept.', $html);
        self::assertStringContainsString('<bdi>Fictitious</bdi>', $html);
        foreach (['has changed', 'could not all', 'No personal data'] as $other) {
            self::assertStringNotContainsString($other, $html);
        }
    }

    #[Test]
    public function ac4TheFileHasChanged(): void
    {
        $text = 'The file has changed since the last check.';
        self::assertStringContainsString($text, self::page(['sha256' => str_repeat('b', 64)]));
        self::assertStringNotContainsString($text, self::page(['sha256' => null]));
        self::assertStringNotContainsString($text, self::page([], null));
    }

    #[Test]
    public function ac7WhatCouldNotBeReadAndWhatIsNotThere(): void
    {
        $incomplete = 'The values could not all be read.';
        $none = 'No personal data was found in this file.';

        $html = self::page(['complete' => false]);
        self::assertStringContainsString($incomplete, $html);
        self::assertStringContainsString('<bdi>Fictitious</bdi>', $html);
        $html = self::page(['complete' => false, 'found' => []]);
        self::assertStringContainsString($incomplete, $html);
        self::assertStringNotContainsString($none, $html);
        $html = self::page(['found' => []]);
        self::assertStringNotContainsString($incomplete, $html);
        self::assertStringContainsString($none, $html);
    }

    // --- AC9 (amendment 1) ---

    #[Test]
    public function ac9WhereOnEarth(): void
    {
        $values = static fn (array $tags): array => array_column(c2pa_check_file_found([$tags]), 'values', 'item');

        self::assertSame(
            ['GPS:GPSLatitude' => ['33 deg 55\' 0.00" South'], 'GPS:GPSLongitude' => ['18.5 East']],
            $values([
                'EXIF:GPS:GPSLatitudeRef' => 'South', 'EXIF:GPS:GPSLatitude' => '33 deg 55\' 0.00"',
                'EXIF:GPS:GPSLongitudeRef' => 'East', 'EXIF:GPS:GPSLongitude' => 18.5,
            ])
        );
        self::assertSame(['GPS:GPSLatitude' => ['33']], $values(['EXIF:GPS:GPSLatitude' => '33']));
        self::assertSame(
            ['GPS:GPSLatitude' => [['33']]],
            $values(['EXIF:GPS:GPSLatitude' => ['33'], 'EXIF:GPS:GPSLatitudeRef' => 'South'])
        );
        self::assertSame(
            ['GPS:GPSLatitude' => ['33']],
            $values(['EXIF:GPS:GPSLatitude' => '33', 'EXIF:GPS:GPSLatitudeRef' => ['South']])
        );
        self::assertSame([], $values(['EXIF:GPS:GPSLatitudeRef' => 'South']), 'not a finding of its own');
    }
}
