<?php

declare(strict_types=1);

namespace C2paCheck\Tests\Unit;

use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

/**
 * SPEC-014, AC5 (the pages): the categories maker_note and embedded_image in
 * the panel (English and Dutch, administrators only), the report and the CSV.
 */
#[Group('SPEC-014')]
final class MakerNoteDisplayTest extends TestCase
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

    /** @return array{status: string, findings: string} fixture H's findings */
    private static function hPrivacy(): array
    {
        return ['status' => 'done', 'findings' => (string) json_encode([
            ['category' => 'device_serial', 'where' => 'file', 'item' => 'MakerNotes:SerialNumber'],
            ['category' => 'maker_note', 'where' => 'file', 'item' => 'MakerNotes'],
            ['category' => 'embedded_image', 'where' => 'file', 'item' => 'IFD1:ThumbnailImage'],
            ['category' => 'embedded_image', 'where' => 'file', 'item' => 'Photoshop:PhotoshopThumbnail'],
        ])];
    }

    /** @return array<string, string|null> */
    private static function noneRow(): array
    {
        return ['status' => 'none', 'format' => 'jpeg', 'failure_codes' => '[]', 'error' => null,
            'file_sha256' => str_repeat('ab', 32), 'verifier_version' => '0.13.0',
            'verified_at' => '2026-12-09 12:00:00'];
    }

    #[Test]
    public function ac5TheApprovedWording(): void
    {
        $en = self::lang();
        $nl = self::lang('nl');

        self::assertSame(
            "Camera maker's data (may hold serial numbers or names)",
            $en['c2pa_check_category_maker_note']
        );
        self::assertSame(
            'Embedded image (may show the picture before it was cropped or edited)',
            $en['c2pa_check_category_embedded_image']
        );
        self::assertSame(
            'Gegevens van de cameramaker (kan serienummers of namen bevatten)',
            $nl['c2pa_check_category_maker_note']
        );
        self::assertSame(
            'Ingesloten afbeelding (kan de foto tonen van vóór bijsnijden of bewerken)',
            $nl['c2pa_check_category_embedded_image']
        );
    }

    #[Test]
    public function ac5PanelListsBothAfterRightsInTheFile(): void
    {
        foreach (['en', 'nl'] as $language) {
            $lang = self::lang($language);
            $html = c2pa_check_render_panel(self::noneRow(), $lang, true, self::hPrivacy());

            self::assertMatchesRegularExpression(
                '/data-category="device_serial".*data-category="embedded_image".*data-category="maker_note"/s',
                $html
            );
            $file = htmlspecialchars($lang['c2pa_check_where_file'], ENT_QUOTES);
            foreach (['maker_note', 'embedded_image'] as $category) {
                $name = htmlspecialchars($lang['c2pa_check_category_' . $category], ENT_QUOTES);
                self::assertStringContainsString(
                    '<li data-category="' . $category . '"><strong>' . $name . '</strong>: ' . $file
                        . ' <span class="c2pa-check-level"',
                    $html
                );
            }
            self::assertStringNotContainsString('MakerNotes', $html);
            self::assertStringNotContainsString('Thumbnail', $html);
        }
    }

    #[Test]
    public function ac5UsersWithoutPermissionASeeNothingOfIt(): void
    {
        $html = c2pa_check_render_panel(self::noneRow(), self::lang(), false, self::hPrivacy());

        self::assertStringNotContainsString('data-category', $html);
        self::assertStringNotContainsString(self::lang()['c2pa_check_category_maker_note'], $html);
    }

    #[Test]
    public function ac5ReportCountsListsAndNamesBoth(): void
    {
        $rows = [['ref' => '9', 'status' => 'none', 'pstatus' => 'done', 'findings' => self::hPrivacy()['findings'],
            'geo_lat' => null, 'geo_long' => null, 'verified_at' => '2026-12-09 12:00:00']];

        $report = c2pa_check_report_build($rows);

        self::assertSame(['file' => 1, 'credentials' => 0], $report['categories']['maker_note']);
        self::assertSame(['file' => 1, 'credentials' => 0], $report['categories']['embedded_image']);
        self::assertSame(
            "9,none,device_serial:file;maker_note:file;embedded_image:file,no,2026-12-09 12:00:00,medium,\r\n",
            c2pa_check_report_csv_line($report['list'][0])
        );
        $scope = ['in_scope' => 1, 'checked' => 1, 'not_checked' => 0, 'without_file' => 0];
        foreach (['en', 'nl'] as $language) {
            $lang = self::lang($language);
            $summary = c2pa_check_report_summary($scope, $report, $lang);
            foreach (['maker_note', 'embedded_image'] as $category) {
                self::assertStringContainsString('<th>'
                    . htmlspecialchars($lang['c2pa_check_category_' . $category], ENT_QUOTES)
                    . '</th><td data-count="' . $category . '-file">1</td><td data-count="'
                    . $category . '-credentials">0</td>', $summary);
            }
        }
    }
}
