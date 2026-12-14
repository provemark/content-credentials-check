<?php

declare(strict_types=1);

namespace C2paCheck\Tests\Unit;

use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

/**
 * SPEC-028, AC5 (the pages): the categories earlier_signer and action_text
 * with their levels and approved wording, in the panel (English and Dutch,
 * administrators only), the report, the CSV and search; the values page
 * reads fixture K's earlier signer and action text, and not fixture L's
 * redacted thumbnail.
 */
#[Group('SPEC-028')]
#[RunTestsInSeparateProcesses]
final class EarlierSignerDisplayTest extends TestCase
{
    private const PLUGIN = __DIR__ . '/../../plugin/c2pa_check';
    private const IMAGES = __DIR__ . '/../fixtures/images';

    protected function setUp(): void
    {
        require_once self::PLUGIN . '/include/levels.php';
        require_once self::PLUGIN . '/include/panel.php';
        require_once self::PLUGIN . '/include/report.php';
        require_once self::PLUGIN . '/include/search.php';
        require_once self::PLUGIN . '/include/values.php';
        require_once self::PLUGIN . '/include/values_data.php';
    }

    /** @return array<string, string> */
    private static function lang(string $language = 'en'): array
    {
        $lang = [];
        require self::PLUGIN . '/languages/' . $language . '.php';
        /** @var array<string, string> $lang */
        return $lang;
    }

    /** @return array{status: string, findings: string} fixture K's new findings */
    private static function kPrivacy(): array
    {
        return ['status' => 'done', 'findings' => (string) json_encode([
            ['category' => 'earlier_signer', 'where' => 'ingredient_manifest', 'item' => 'signer.organization'],
            ['category' => 'earlier_signer', 'where' => 'ingredient_manifest', 'item' => 'signer.name'],
            ['category' => 'action_text', 'where' => 'ingredient_manifest', 'item' => 'action.description'],
        ])];
    }

    /** @return array<string, string|null> */
    private static function validRow(): array
    {
        return ['status' => 'valid', 'format' => 'jpeg', 'failure_codes' => '["signingCredential.untrusted"]',
            'error' => null, 'file_sha256' => str_repeat('ab', 32), 'verifier_version' => '0.13.0',
            'verified_at' => '2026-12-13 12:00:00'];
    }

    /** @return list<array{category: string, where: string, item: string, values: list<mixed>}> */
    private static function values(string $file): array
    {
        require_once self::PLUGIN . '/include/autoload.php';
        c2pa_check_register_autoloader(self::PLUGIN . '/vendor/provemark/c2pa-verifier/src');
        $stream = fopen(self::IMAGES . '/' . $file, 'rb');
        self::assertIsResource($stream);
        try {
            $found = c2pa_check_manifest_values($stream);
        } finally {
            fclose($stream);
        }
        self::assertIsArray($found);
        return $found;
    }

    #[Test]
    public function ac5TheApprovedWording(): void
    {
        $en = self::lang();
        $nl = self::lang('nl');
        self::assertSame('Name of an earlier signer (can be a person)', $en['c2pa_check_category_earlier_signer']);
        self::assertSame(
            'Naam van een eerdere ondertekenaar (kan een persoon zijn)',
            $nl['c2pa_check_category_earlier_signer']
        );
        self::assertSame('Text in a recorded action (may contain a name)', $en['c2pa_check_category_action_text']);
        self::assertSame(
            'Tekst bij een vastgelegde bewerking (kan een naam bevatten)',
            $nl['c2pa_check_category_action_text']
        );
    }

    #[Test]
    public function ac5TheLevels(): void
    {
        self::assertSame('medium', c2pa_check_category_level('general', 'earlier_signer'));
        self::assertSame('high', c2pa_check_category_level('source', 'earlier_signer'));
        self::assertSame('low', c2pa_check_category_level('general', 'action_text'));
        self::assertSame('medium', c2pa_check_category_level('source', 'action_text'));
    }

    #[Test]
    public function ac5ThePanelListsThemWithTheirPlaceAndLevel(): void
    {
        foreach (['en', 'nl'] as $language) {
            $lang = self::lang($language);
            $html = c2pa_check_render_panel(self::validRow(), $lang, true, self::kPrivacy());
            $e = static fn (string $key): string => htmlspecialchars($lang[$key], ENT_QUOTES);
            foreach (['earlier_signer' => 'medium', 'action_text' => 'low'] as $category => $level) {
                self::assertStringContainsString('<li data-category="' . $category . '"><strong>'
                    . $e('c2pa_check_category_' . $category) . '</strong>: '
                    . $e('c2pa_check_where_ingredient_manifest')
                    . ' <span class="c2pa-check-level" data-c2pa-level="' . $level . '">', $html);
            }
            self::assertMatchesRegularExpression(
                '/data-category="earlier_signer".*data-category="action_text"/s',
                $html
            );
            foreach (['signer.organization', 'signer.name', 'action.description'] as $item) {
                self::assertStringNotContainsString($item, $html);
            }
        }
    }

    #[Test]
    public function ac5UsersWithoutPermissionASeeNothingOfThem(): void
    {
        $html = c2pa_check_render_panel(self::validRow(), self::lang(), false, self::kPrivacy());

        self::assertStringNotContainsString('data-category', $html);
        self::assertStringNotContainsString('earlier signer', $html);
    }

    #[Test]
    public function ac5TheReportCountsAndListsThem(): void
    {
        $rows = [['ref' => '12', 'status' => 'valid', 'pstatus' => 'done', 'findings' => self::kPrivacy()['findings'],
            'geo_lat' => null, 'geo_long' => null, 'verified_at' => '2026-12-13 12:00:00']];

        $report = c2pa_check_report_build($rows);

        self::assertSame(['file' => 0, 'credentials' => 1], $report['categories']['earlier_signer']);
        self::assertSame(['file' => 0, 'credentials' => 1], $report['categories']['action_text']);
        self::assertSame(
            "12,valid,earlier_signer:ingredient_manifest;action_text:ingredient_manifest,no,"
                . "2026-12-13 12:00:00,medium,\r\n",
            c2pa_check_report_csv_line($report['list'][0])
        );
        $scope = ['in_scope' => 1, 'checked' => 1, 'not_checked' => 0, 'without_file' => 0];
        foreach (['en', 'nl'] as $language) {
            $name = htmlspecialchars(self::lang($language)['c2pa_check_category_action_text'], ENT_QUOTES);
            self::assertStringContainsString(
                '<th>' . $name . '</th><td data-count="action_text-file">0</td>'
                    . '<td data-count="action_text-credentials">1</td>',
                c2pa_check_report_summary($scope, $report, self::lang($language))
            );
        }
    }

    #[Test]
    public function ac5SearchFindsThemByLevelAndByKind(): void
    {
        self::assertContains('earlier_signer', c2pa_check_search_kinds('general', 'medium'));
        self::assertContains('action_text', c2pa_check_search_kinds('general', 'low'));
        self::assertContains('earlier_signer', c2pa_check_search_kinds('source', 'high'));
        self::assertSame(['kind', 'earlier_signer'], c2pa_check_search_asked('!c2pakind:earlier_signer'));
        self::assertSame(['kind', 'action_text'], c2pa_check_search_asked('!c2pakind:action_text'));
    }

    #[Test]
    public function ac5TheValuesPageShowsTheEarlierSignerAndTheActionText(): void
    {
        $found = self::values('K-signed-earlier-signer.jpg');
        $html = c2pa_check_render_values($found, self::lang(), 'general');

        self::assertStringContainsString(
            '<dt>signer.name</dt><dd><bdi>Test Person (fictitious) - TEST, not trusted</bdi></dd>',
            $html
        );
        self::assertStringContainsString('<dt>signer.organization</dt>', $html);
        self::assertStringContainsString(
            '<dt>action.description</dt><dd><bdi>Retouched for Test Person (fictitious)</bdi></dd>',
            $html
        );
    }

    #[Test]
    public function ac4TheValuesPageLeavesOutARedactedThumbnail(): void
    {
        $found = self::values('L-signed-redacted-thumbnail.jpg');
        $at = array_map(static fn (array $f): string => $f['where'] . ' ' . $f['item'], $found);

        self::assertNotContains('ingredient_manifest ingredient.thumbnail', $at);
        self::assertContains('ingredient_manifest claim.thumbnail', $at);
    }
}
