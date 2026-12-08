<?php

declare(strict_types=1);

namespace C2paCheck\Tests\Unit;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

/**
 * SPEC-003 AC8 and AC9: the personal-data part of the panel, rendered
 * without ResourceSpace. Rows as ps_query() returns them.
 */
#[Group('SPEC-003')]
final class PanelPrivacyTest extends TestCase
{
    protected function setUp(): void
    {
        require_once __DIR__ . '/../../plugin/c2pa_check/include/panel.php';
    }

    /** @return array<string, string> */
    private static function lang(): array
    {
        $lang = [];
        require __DIR__ . '/../../plugin/c2pa_check/languages/en.php';
        /** @var array<string, string> $lang */
        return $lang;
    }

    private static function t(string $key): string
    {
        return htmlspecialchars(self::lang()[$key], ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
    }

    /** @return array<string, string|null> */
    private static function verdict(): array
    {
        return [
            'status' => 'valid', 'format' => 'jpeg', 'failure_codes' => '[]', 'error' => null,
            'file_sha256' => str_repeat('ab', 32), 'verifier_version' => '0.12.1',
            'verified_at' => '2026-12-08 11:04:47',
        ];
    }

    /**
     * @param list<array{string, string, string}> $findings [category, where, item]
     * @return array<string, string|null>
     */
    private static function privacy(array $findings, string $status = 'done'): array
    {
        $list = array_map(
            static fn (array $f): array => ['category' => $f[0], 'where' => $f[1], 'item' => $f[2]],
            $findings
        );
        return [
            'status' => $status,
            'findings' => $status === 'done' ? json_encode($list, JSON_THROW_ON_ERROR) : null,
            'manifest_scanned' => '1',
            'error' => $status === 'done' ? null : 'exiftool_failed',
        ];
    }

    /** @return list<array{string, string, string}> */
    private static function dFindings(): array
    {
        return [
            ['location', 'file', 'GPS:GPSLatitude'],
            ['location', 'file', 'GPS:GPSLongitude'],
            ['device_serial', 'file', 'ExifIFD:SerialNumber'],
            ['device_serial', 'file', 'ExifIFD:LensSerialNumber'],
            ['person_name', 'file', 'IFD0:Artist'],
            ['location', 'manifest', 'stds.exif/exif:GPSLatitude'],
            ['location', 'manifest', 'stds.exif/exif:GPSLongitude'],
            ['device_serial', 'manifest', 'stds.exif/exifEX:BodySerialNumber'],
        ];
    }

    /** @param array<string, string|null>|null $privacy */
    private static function render(?array $privacy, bool $admin = true): string
    {
        return c2pa_check_render_panel(self::verdict(), self::lang(), $admin, $privacy);
    }

    /** The text of one category's line. */
    private static function line(string $html, string $category): string
    {
        self::assertSame(1, preg_match('~<li data-category="' . $category . '">(.*?)</li>~s', $html, $m), $category);
        return $m[1];
    }

    #[Test]
    public function ac9DListsThreeCategoriesWithTheirPlacesAndTheWarning(): void
    {
        $html = self::render(self::privacy(self::dFindings()));

        self::assertStringContainsString('data-c2pa-privacy="done"', $html);
        self::assertSame(3, substr_count($html, '<li data-category='));
        $location = self::line($html, 'location');
        self::assertStringContainsString(self::t('c2pa_check_category_location'), $location);
        self::assertStringContainsString(self::t('c2pa_check_where_file'), $location);
        self::assertStringContainsString(self::t('c2pa_check_where_manifest'), $location);
        self::assertStringContainsString(self::t('c2pa_check_where_manifest'), self::line($html, 'device_serial'));
        $person = self::line($html, 'person_name');
        self::assertStringContainsString(self::t('c2pa_check_where_file'), $person);
        self::assertStringNotContainsString(self::t('c2pa_check_where_manifest'), $person);
        self::assertSame(1, substr_count($html, self::t('c2pa_check_privacy_warning')));
    }

    #[Test]
    public function ac9BHasNoWarning(): void
    {
        $b = array_slice(self::dFindings(), 0, 5);

        $html = self::render(self::privacy($b));

        self::assertSame(3, substr_count($html, '<li data-category='));
        self::assertStringNotContainsString(self::t('c2pa_check_where_manifest'), $html);
        self::assertStringNotContainsString(self::t('c2pa_check_privacy_warning'), $html);
    }

    #[Test]
    public function ac9IngredientManifestHasItsOwnPlaceAndTheWarning(): void
    {
        $html = self::render(self::privacy([['identity', 'ingredient_manifest', 'cawg.identity']]));

        $line = self::line($html, 'identity');
        self::assertStringContainsString(self::t('c2pa_check_where_ingredient_manifest'), $line);
        self::assertStringContainsString(self::t('c2pa_check_privacy_warning'), $html);
    }

    #[Test]
    public function ac9NonAdministratorSeesNothingOfIt(): void
    {
        $html = self::render(self::privacy(self::dFindings()), admin: false);

        self::assertStringNotContainsString('data-c2pa-privacy', $html);
        self::assertStringNotContainsString(self::t('c2pa_check_privacy_title'), $html);
        self::assertStringNotContainsString(self::t('c2pa_check_privacy_warning'), $html);
    }

    #[Test]
    public function nothingFoundSaysSo(): void
    {
        $html = self::render(self::privacy([]));

        self::assertStringContainsString('data-c2pa-privacy="done"', $html);
        self::assertStringContainsString(self::t('c2pa_check_privacy_none'), $html);
        self::assertStringNotContainsString('<li data-category=', $html);
    }

    #[Test]
    public function aScanErrorSaysSo(): void
    {
        $html = self::render(self::privacy([], 'error'));

        self::assertStringContainsString('data-c2pa-privacy="error"', $html);
        self::assertStringContainsString(self::t('c2pa_check_privacy_error'), $html);
    }

    #[Test]
    public function noPrivacyRowShowsNoPrivacyPart(): void
    {
        self::assertStringNotContainsString('data-c2pa-privacy', self::render(null));
    }

    /** @return iterable<string, array{array<string, string|null>}> */
    public static function brokenRows(): iterable
    {
        yield 'findings not JSON' => [['status' => 'done', 'findings' => '{x']];
        yield 'findings not a list' => [['status' => 'done', 'findings' => '{"a":1}']];
        yield 'unknown status' => [['status' => 'maybe', 'findings' => '[]']];
        yield 'everything null' => [['status' => null, 'findings' => null]];
    }

    /** @param array<string, string|null> $row */
    #[Test]
    #[DataProvider('brokenRows')]
    public function aBrokenRowShowsTheErrorSentenceWithoutWarnings(array $row): void
    {
        set_error_handler(static function (int $errno, string $errstr): never {
            throw new \ErrorException($errstr, 0, $errno);
        });
        try {
            $html = self::render($row);
        } finally {
            restore_error_handler();
        }

        self::assertStringContainsString('data-c2pa-privacy="error"', $html);
    }

    #[Test]
    public function ac8UnknownOrHostileEntriesAreNotShown(): void
    {
        $evil = '<script>alert("x")</script>';
        $row = ['status' => 'done', 'findings' => json_encode([
            ['category' => $evil, 'where' => 'file', 'item' => $evil],
            ['category' => 'location', 'where' => $evil, 'item' => $evil],
            ['category' => 'location', 'where' => 'file', 'item' => $evil],
            'not an entry',
        ], JSON_THROW_ON_ERROR)];

        $html = self::render($row);

        self::assertStringNotContainsString('script', $html);
        self::assertSame(1, substr_count($html, '<li data-category='), 'only the known category and place');
        self::assertStringContainsString(self::t('c2pa_check_where_file'), self::line($html, 'location'));
    }

    // --- SPEC-005 AC7: map warning ---

    /**
     * @param array<string, string|null>|null $privacy
     * @param array<string, string|null>|null $resource
     */
    private static function renderWithResource(?array $privacy, ?array $resource, bool $admin = true): string
    {
        return c2pa_check_render_panel(self::verdict(), self::lang(), $admin, $privacy, $resource);
    }

    /** @return array<string, string|null> */
    private static function mapped(?string $lat = '52.4', ?string $long = '3.6'): array
    {
        return ['geo_lat' => $lat, 'geo_long' => $long, 'file_extension' => 'jpg'];
    }

    #[Test]
    public function spec005Ac7FileLocationAndMapPositionGiveTheWarning(): void
    {
        $html = self::renderWithResource(self::privacy(self::dFindings()), self::mapped());

        self::assertStringContainsString('data-c2pa-map-warning', $html);
        self::assertSame(1, substr_count($html, self::t('c2pa_check_map_warning')));
    }

    /** @return iterable<string, array{list<array{string, string, string}>, array<string, string|null>|null}> */
    public static function noMapWarning(): iterable
    {
        yield 'no map position' => [self::dFindings(), self::mapped(null, null)];
        yield 'only latitude' => [self::dFindings(), self::mapped('52.4', null)];
        yield 'empty strings' => [self::dFindings(), self::mapped('', '')];
        yield 'no resource row' => [self::dFindings(), null];
        yield 'location only in the manifest' =>
            [[['location', 'manifest', 'stds.exif/exif:GPSLatitude']], self::mapped()];
        yield 'file findings without location' => [[['device_serial', 'file', 'ExifIFD:SerialNumber']], self::mapped()];
        yield 'nothing found' => [[], self::mapped()];
    }

    /**
     * @param list<array{string, string, string}> $findings
     * @param array<string, string|null>|null     $resource
     */
    #[Test]
    #[DataProvider('noMapWarning')]
    public function spec005Ac7NoWarningOtherwise(array $findings, ?array $resource): void
    {
        $html = self::renderWithResource(self::privacy($findings), $resource);

        self::assertStringNotContainsString('data-c2pa-map-warning', $html);
        self::assertStringNotContainsString(self::t('c2pa_check_map_warning'), $html);
    }

    // --- SPEC-005 AC9, AC10: the short line about downloads ---

    /** @param array<string, string|null> $verdict */
    private static function renderLine(
        array $verdict,
        ?string $downloads,
        bool $admin = true,
        string $url = '/s',
    ): string {
        return c2pa_check_render_panel($verdict, self::lang(), $admin, null, null, $downloads, $url);
    }

    #[Test]
    public function spec005Ac9ValidOrTrustedWithACauseShowsTheLineAndTheLink(): void
    {
        foreach (['valid', 'trusted'] as $status) {
            $url = '/plugins/c2pa_check/pages/setup.php';
            $html = self::renderLine(['status' => $status] + self::verdict(), 'can-break', url: $url);

            self::assertStringContainsString('data-c2pa-download-line="can-break"', $html, $status);
            self::assertSame(1, substr_count($html, self::t('c2pa_check_download_line')), $status);
            self::assertStringContainsString('href="/plugins/c2pa_check/pages/setup.php"', $html, $status);
        }
    }

    #[Test]
    public function spec005Ac9SettingsThatCannotBeReadSaySo(): void
    {
        $html = self::renderLine(self::verdict(), 'unknown');

        self::assertStringContainsString('data-c2pa-download-line="unknown"', $html);
        self::assertStringContainsString(self::t('c2pa_check_download_line_unknown'), $html);
        self::assertStringNotContainsString(self::t('c2pa_check_download_line') . '<', $html);
    }

    /** @return iterable<string, array{string|null, string|null, bool}> */
    public static function noDownloadLine(): iterable
    {
        foreach (['invalid', 'none', 'unsupported', 'error', 'maybe'] as $status) {
            yield "verdict $status" => [$status, 'can-break', true];
        }
        yield 'not checked' => [null, 'can-break', true];
        yield 'no cause' => ['valid', null, true];
        yield 'unknown state word' => ['valid', 'perhaps', true];
        yield 'not an administrator' => ['valid', 'can-break', false];
        yield 'not an administrator, unknown' => ['valid', 'unknown', false];
    }

    #[Test]
    #[DataProvider('noDownloadLine')]
    public function spec005Ac9NoLineOtherwise(?string $status, ?string $downloads, bool $admin): void
    {
        $html = $status === null
            ? c2pa_check_render_panel(null, self::lang(), $admin, null, null, $downloads, '/s')
            : self::renderLine(['status' => $status] + self::verdict(), $downloads, $admin);

        self::assertStringNotContainsString('data-c2pa-download-line', $html);
        self::assertStringNotContainsString(self::t('c2pa_check_download_line'), $html);
    }

    #[Test]
    public function spec005Ac10TheLinkIsEscaped(): void
    {
        $html = self::renderLine(self::verdict(), 'can-break', url: '/s"><script>');

        self::assertStringNotContainsString('"><script>', $html);
    }

    #[Test]
    public function spec005Ac7NoWarningForAnErrorRowOrNoRowOrANonAdministrator(): void
    {
        $none = self::renderWithResource(self::privacy([], 'error'), self::mapped())
            . self::renderWithResource(null, self::mapped())
            . self::renderWithResource(['status' => 'done', 'findings' => '{x'], self::mapped())
            . self::renderWithResource(self::privacy(self::dFindings()), self::mapped(), admin: false);

        self::assertStringNotContainsString('data-c2pa-map-warning', $none);
    }
}
