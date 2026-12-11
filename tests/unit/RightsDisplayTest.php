<?php

declare(strict_types=1);

namespace C2paCheck\Tests\Unit;

use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

/**
 * SPEC-003 amendment 1, AC17: the category rights in the panel (English and
 * Dutch, administrators only), the report and the CSV.
 */
#[Group('SPEC-003')]
final class RightsDisplayTest extends TestCase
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

    /**
     * @param list<array{string, string, string}> $findings
     * @return array{status: string, findings: string}
     */
    private static function privacy(array $findings): array
    {
        return ['status' => 'done', 'findings' => (string) json_encode(array_map(
            static fn (array $f): array => ['category' => $f[0], 'where' => $f[1], 'item' => $f[2]],
            $findings
        ))];
    }

    /** @return array<string, string|null> */
    private static function validRow(): array
    {
        return ['status' => 'valid', 'format' => 'jpeg', 'failure_codes' => '[]', 'error' => null,
            'file_sha256' => str_repeat('ab', 32), 'verifier_version' => '0.13.0',
            'verified_at' => '2026-12-09 12:00:00'];
    }

    #[Test]
    public function ac17TheApprovedWording(): void
    {
        self::assertSame(
            "Rights or credit holder (often a person's name)",
            self::lang()['c2pa_check_category_rights']
        );
        self::assertSame(
            'Rechthebbende of naamsvermelding (vaak een persoonsnaam)',
            self::lang('nl')['c2pa_check_category_rights']
        );
    }

    #[Test]
    public function ac17PanelListsRightsAfterContactWithItsPlacesAndTheWarning(): void
    {
        $privacy = self::privacy([
            ['rights', 'file', 'IFD0:Copyright'],
            ['identity', 'manifest', 'cawg.identity'],
            ['rights', 'manifest', 'cawg.metadata/dc:rights'],
            ['contact', 'file', 'XMP-iptcCore:CreatorWorkURL'],
        ]);
        foreach (['en', 'nl'] as $language) {
            $lang = self::lang($language);
            $html = c2pa_check_render_panel(self::validRow(), $lang, true, $privacy);

            self::assertMatchesRegularExpression(
                '/data-category="contact".*data-category="identity".*data-category="rights"/s',
                $html
            );
            $rights = htmlspecialchars($lang['c2pa_check_category_rights'], ENT_QUOTES);
            self::assertStringContainsString('<li data-category="rights"><strong>' . $rights . '</strong>: '
                . htmlspecialchars($lang['c2pa_check_where_file'], ENT_QUOTES) . '; '
                . htmlspecialchars($lang['c2pa_check_where_manifest'], ENT_QUOTES)
                . ' <span class="c2pa-check-level"', $html);
            self::assertStringContainsString($lang['c2pa_check_privacy_warning'], $html);
        }
    }

    #[Test]
    public function ac17RightsInTheFileOnlyGivesNoCredentialsWarning(): void
    {
        $html = c2pa_check_render_panel(
            self::validRow(),
            self::lang(),
            true,
            self::privacy([['rights', 'file', 'IPTC:Credit']])
        );

        self::assertStringContainsString('data-category="rights"', $html);
        self::assertStringNotContainsString(self::lang()['c2pa_check_privacy_warning'], $html);
    }

    #[Test]
    public function ac17UsersWithoutPermissionASeeNothingOfIt(): void
    {
        $html = c2pa_check_render_panel(
            self::validRow(),
            self::lang(),
            false,
            self::privacy([['rights', 'file', 'IPTC:Credit']])
        );

        self::assertStringNotContainsString('data-category', $html);
        self::assertStringNotContainsString(self::lang()['c2pa_check_category_rights'], $html);
    }

    #[Test]
    public function ac17ReportCountsListsAndNamesRights(): void
    {
        $rows = [
            ['ref' => '5', 'status' => 'valid', 'pstatus' => 'done',
                'findings' => self::privacy([['rights', 'file', 'IFD0:Copyright'],
                    ['rights', 'manifest', 'stds.schema-org.CreativeWork/copyrightHolder']])['findings'],
                'geo_lat' => null, 'geo_long' => null, 'verified_at' => '2026-12-09 12:00:00'],
            ['ref' => '6', 'status' => 'valid', 'pstatus' => 'done', 'findings' => '[]',
                'geo_lat' => null, 'geo_long' => null, 'verified_at' => '2026-12-09 12:00:00'],
        ];

        $report = c2pa_check_report_build($rows);

        self::assertSame(['file' => 1, 'credentials' => 1], $report['categories']['rights']);
        self::assertCount(1, $report['list'], 'a resource with rights only is listed');
        self::assertSame(
            "5,valid,rights:file+manifest,no,2026-12-09 12:00:00,low,\r\n",
            c2pa_check_report_csv_line($report['list'][0])
        );
        $scope = ['in_scope' => 2, 'checked' => 2, 'not_checked' => 0, 'without_file' => 0];
        foreach (['en', 'nl'] as $language) {
            $lang = self::lang($language);
            $summary = c2pa_check_report_summary($scope, $report, $lang);
            self::assertStringContainsString('<th>' . htmlspecialchars($lang['c2pa_check_category_rights'], ENT_QUOTES)
                . '</th><td data-count="rights-file">1</td><td data-count="rights-credentials">1</td>', $summary);
        }
    }
}
