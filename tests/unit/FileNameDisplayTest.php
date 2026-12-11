<?php

declare(strict_types=1);

namespace C2paCheck\Tests\Unit;

use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

/**
 * SPEC-015, AC4 (the pages): the category file_name, and embedded_image in
 * the credentials, in the panel (English and Dutch, administrators only),
 * the report and the CSV.
 */
#[Group('SPEC-015')]
final class FileNameDisplayTest extends TestCase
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

    /** @return array{status: string, findings: string} fixture I's findings */
    private static function iPrivacy(): array
    {
        return ['status' => 'done', 'findings' => (string) json_encode([
            ['category' => 'embedded_image', 'where' => 'manifest', 'item' => 'ingredient.thumbnail'],
            ['category' => 'file_name', 'where' => 'ingredient_manifest', 'item' => 'claim.title'],
            ['category' => 'embedded_image', 'where' => 'ingredient_manifest', 'item' => 'claim.thumbnail'],
        ])];
    }

    /** @return array<string, string|null> */
    private static function validRow(): array
    {
        return ['status' => 'valid', 'format' => 'jpeg', 'failure_codes' => '["signingCredential.untrusted"]',
            'error' => null, 'file_sha256' => str_repeat('ab', 32), 'verifier_version' => '0.13.0',
            'verified_at' => '2026-12-10 12:00:00'];
    }

    #[Test]
    public function ac4TheApprovedWording(): void
    {
        self::assertSame(
            "Name of an earlier file (may contain a person's name)",
            self::lang()['c2pa_check_category_file_name']
        );
        self::assertSame(
            'Naam van een eerder bestand (kan een persoonsnaam bevatten)',
            self::lang('nl')['c2pa_check_category_file_name']
        );
    }

    #[Test]
    public function ac4PanelListsFileNameAfterEmbeddedImageWithItsPlaces(): void
    {
        foreach (['en', 'nl'] as $language) {
            $lang = self::lang($language);
            $html = c2pa_check_render_panel(self::validRow(), $lang, true, self::iPrivacy());

            self::assertMatchesRegularExpression(
                '/data-category="embedded_image".*data-category="file_name"/s',
                $html
            );
            $e = static fn (string $key): string => htmlspecialchars($lang[$key], ENT_QUOTES);
            self::assertStringContainsString('<li data-category="file_name"><strong>'
                . $e('c2pa_check_category_file_name') . '</strong>: '
                . $e('c2pa_check_where_ingredient_manifest')
                . ' <span class="c2pa-check-level"', $html);
            self::assertStringContainsString('<li data-category="embedded_image"><strong>'
                . $e('c2pa_check_category_embedded_image') . '</strong>: '
                . $e('c2pa_check_where_manifest') . '; ' . $e('c2pa_check_where_ingredient_manifest')
                . ' <span class="c2pa-check-level"', $html);
            self::assertStringContainsString('c2pa-check-privacy-warning', $html);
            foreach (['claim.title', 'ingredient.thumbnail', 'claim.thumbnail'] as $item) {
                self::assertStringNotContainsString($item, $html);
            }
        }
    }

    #[Test]
    public function ac4UsersWithoutPermissionASeeNothingOfIt(): void
    {
        $html = c2pa_check_render_panel(self::validRow(), self::lang(), false, self::iPrivacy());

        self::assertStringNotContainsString('data-category', $html);
        self::assertStringNotContainsString(self::lang()['c2pa_check_category_file_name'], $html);
    }

    #[Test]
    public function ac4ReportCountsListsAndNamesFileName(): void
    {
        $rows = [['ref' => '11', 'status' => 'valid', 'pstatus' => 'done', 'findings' => self::iPrivacy()['findings'],
            'geo_lat' => null, 'geo_long' => null, 'verified_at' => '2026-12-10 12:00:00']];

        $report = c2pa_check_report_build($rows);

        self::assertSame(['file' => 0, 'credentials' => 1], $report['categories']['file_name']);
        self::assertSame(['file' => 0, 'credentials' => 1], $report['categories']['embedded_image']);
        self::assertSame(
            "11,valid,embedded_image:manifest+ingredient_manifest;file_name:ingredient_manifest,no,"
                . "2026-12-10 12:00:00,medium,\r\n",
            c2pa_check_report_csv_line($report['list'][0])
        );
        $scope = ['in_scope' => 1, 'checked' => 1, 'not_checked' => 0, 'without_file' => 0];
        foreach (['en', 'nl'] as $language) {
            $lang = self::lang($language);
            $name = htmlspecialchars($lang['c2pa_check_category_file_name'], ENT_QUOTES);
            self::assertStringContainsString(
                '<th>' . $name . '</th><td data-count="file_name-file">0</td>'
                    . '<td data-count="file_name-credentials">1</td>',
                c2pa_check_report_summary($scope, $report, $lang)
            );
        }
    }
}
