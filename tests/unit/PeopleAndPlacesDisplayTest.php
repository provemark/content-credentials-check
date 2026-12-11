<?php

declare(strict_types=1);

namespace C2paCheck\Tests\Unit;

use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

/**
 * SPEC-017 AC4 and AC6 (the pages): the categories place and
 * depicted_person in the panel (English and Dutch, administrators only), the
 * report and the CSV, and no map warning for a place.
 */
#[Group('SPEC-017')]
final class PeopleAndPlacesDisplayTest extends TestCase
{
    private const PLUGIN = __DIR__ . '/../../plugin/c2pa_check';

    protected function setUp(): void
    {
        require_once self::PLUGIN . '/include/panel.php';
        require_once self::PLUGIN . '/include/report.php';
    }

    /** @return array<string, string> */
    private static function lang(string $language = 'en'): array
    {
        $lang = [];
        require self::PLUGIN . '/languages/' . $language . '.php';
        /** @var array<string, string> $lang */
        return $lang;
    }

    /** @return array{status: string, findings: string} */
    private static function privacy(bool $withLocation = false): array
    {
        $findings = [
            ['category' => 'place', 'where' => 'file', 'item' => 'XMP-iptcExt:LocationCreatedGPSLatitude'],
            ['category' => 'depicted_person', 'where' => 'file', 'item' => 'XMP-iptcExt:PersonInImage'],
            ['category' => 'person_name', 'where' => 'file', 'item' => 'IFD0:Artist'],
            ['category' => 'device_serial', 'where' => 'file', 'item' => 'ExifIFD:SerialNumber'],
            ['category' => 'contact', 'where' => 'file', 'item' => 'XMP-iptcCore:CreatorWorkEmail'],
            ['category' => 'place', 'where' => 'manifest', 'item' => 'cawg.metadata/photoshop:City'],
            ['category' => 'depicted_person', 'where' => 'manifest',
                'item' => 'cawg.metadata/Iptc4xmpExt:PersonInImage'],
        ];
        if ($withLocation) {
            $findings[] = ['category' => 'location', 'where' => 'file', 'item' => 'GPS:GPSLatitude'];
        }
        return ['status' => 'done', 'findings' => (string) json_encode($findings)];
    }

    /** @return array<string, string|null> */
    private static function validRow(): array
    {
        return ['status' => 'valid', 'format' => 'jpeg', 'failure_codes' => '[]',
            'error' => null, 'file_sha256' => str_repeat('ab', 32), 'verifier_version' => '0.13.0',
            'verified_at' => '2026-12-10 12:00:00'];
    }

    /** @return array<array-key, mixed> the report over one resource with a map position */
    private static function row(bool $withLocation = false): array
    {
        return ['ref' => '11', 'status' => 'valid', 'pstatus' => 'done',
            'findings' => self::privacy($withLocation)['findings'],
            'geo_lat' => '52.4', 'geo_long' => '3.6', 'verified_at' => '2026-12-10 12:00:00'];
    }

    #[Test]
    public function ac6TheApprovedWording(): void
    {
        $en = self::lang();
        $nl = self::lang('nl');

        self::assertSame('Name of a person in the picture', $en['c2pa_check_category_depicted_person'] ?? null);
        self::assertSame('Naam van een persoon op de foto', $nl['c2pa_check_category_depicted_person'] ?? null);
        self::assertSame('Place name, address or coordinates', $en['c2pa_check_category_place'] ?? null);
        self::assertSame('Plaatsnaam, adres of coördinaten', $nl['c2pa_check_category_place'] ?? null);
    }

    #[Test]
    public function ac6PanelListsBothInOrderWithTheirPlaces(): void
    {
        foreach (['en', 'nl'] as $language) {
            $lang = self::lang($language);
            $html = c2pa_check_render_panel(self::validRow(), $lang, true, self::privacy(true));

            preg_match_all('/data-category="([a-z_]+)"/', $html, $matches);
            self::assertSame(
                ['location', 'depicted_person', 'contact', 'place', 'device_serial', 'person_name'],
                $matches[1]
            );
            foreach (['place', 'depicted_person'] as $category) {
                self::assertStringContainsString('<li data-category="' . $category . '"><strong>'
                    . ($lang['c2pa_check_category_' . $category] ?? '?') . '</strong>: '
                    . $lang['c2pa_check_where_file'] . '; ' . $lang['c2pa_check_where_manifest']
                    . ' <span class="c2pa-check-level"', $html);
            }
            self::assertStringNotContainsString('XMP-', $html);
            self::assertStringNotContainsString('cawg', $html);
        }
    }

    #[Test]
    public function ac6UsersWithoutPermissionASeeNothingOfIt(): void
    {
        $html = c2pa_check_render_panel(self::validRow(), self::lang(), false, self::privacy());

        self::assertStringNotContainsString('data-category', $html);
        self::assertStringNotContainsString('Place name', $html);
    }

    #[Test]
    public function ac6ReportCountsListsAndNamesBoth(): void
    {
        $report = c2pa_check_report_build([self::row()]);

        self::assertSame(['file' => 1, 'credentials' => 1], $report['categories']['place'] ?? null);
        self::assertSame(['file' => 1, 'credentials' => 1], $report['categories']['depicted_person'] ?? null);
        self::assertSame(
            '11,valid,place:file+manifest;device_serial:file;person_name:file;'
                . "depicted_person:file+manifest;contact:file,no,2026-12-10 12:00:00,high,\r\n",
            c2pa_check_report_csv_line($report['list'][0])
        );
        $scope = ['in_scope' => 1, 'checked' => 1, 'not_checked' => 0, 'without_file' => 0];
        foreach (['en', 'nl'] as $language) {
            $lang = self::lang($language);
            $html = c2pa_check_report_summary($scope, $report, $lang);
            foreach (['place', 'depicted_person'] as $category) {
                self::assertStringContainsString('<th>' . ($lang['c2pa_check_category_' . $category] ?? '?')
                    . '</th><td data-count="' . $category . '-file">1</td>', $html);
            }
        }
    }

    // A place with coordinates is not what ResourceSpace made the map position of.
    #[Test]
    public function ac4APlaceGivesNoMapWarning(): void
    {
        $lang = self::lang();
        $geo = ['geo_lat' => '52.4', 'geo_long' => '3.6', 'file_extension' => 'jpg'];
        $warning = htmlspecialchars($lang['c2pa_check_map_warning'], ENT_QUOTES);

        $place = c2pa_check_render_privacy(self::privacy(), $lang, $geo);
        self::assertStringContainsString('data-category="place"', $place);
        self::assertStringNotContainsString($warning, $place);
        self::assertStringContainsString($warning, c2pa_check_render_privacy(self::privacy(true), $lang, $geo));

        self::assertSame(0, c2pa_check_report_build([self::row()])['map']);
        self::assertSame(1, c2pa_check_report_build([self::row(true)])['map']);
    }
}
