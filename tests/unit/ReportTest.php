<?php

declare(strict_types=1);

namespace C2paCheck\Tests\Unit;

use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

/**
 * SPEC-006 AC5-AC7, AC9 and AC10: the report built from stored rows and
 * rendered as HTML and CSV, and the setup page line, without ResourceSpace.
 * Rows as ps_query() returns them (strings or null).
 */
#[Group('SPEC-006')]
final class ReportTest extends TestCase
{
    protected function setUp(): void
    {
        require_once __DIR__ . '/../../plugin/c2pa_check/include/report.php';
        require_once __DIR__ . '/../../plugin/c2pa_check/include/setup_page.php';
    }

    /** @return array<string, string> */
    private static function lang(string $language = 'en'): array
    {
        $lang = [];
        require __DIR__ . '/../../plugin/c2pa_check/languages/' . $language . '.php';
        /** @var array<string, string> $lang */
        return $lang;
    }

    /**
     * @param list<array{string, string}> $findings [category, where]
     * @return array<string, string|null>
     */
    private static function row(
        int $ref,
        ?string $status,
        array $findings = [],
        ?string $lat = null,
        string $privacyStatus = 'done',
    ): array {
        $list = array_map(
            static fn (array $f): array => ['category' => $f[0], 'where' => $f[1], 'item' => 'x'],
            $findings
        );
        return [
            'ref' => (string) $ref,
            'status' => $status,
            'pstatus' => $privacyStatus,
            'findings' => $privacyStatus === 'done' ? json_encode($list, JSON_THROW_ON_ERROR) : null,
            'geo_lat' => $lat,
            'geo_long' => $lat === null ? null : '3.6',
            'verified_at' => '2026-12-08 12:00:0' . ($ref % 10),
        ];
    }

    /** @return list<array<string, string|null>> */
    private static function library(): array
    {
        return [
            self::row(1, 'none'),                                                       // A
            // B
            self::row(2, 'none', [['location', 'file'], ['device_serial', 'file'], ['person_name', 'file']], '52.4'),
            self::row(3, 'valid'),                                                      // C
            self::row(4, 'valid', [
                ['location', 'file'], ['device_serial', 'file'], ['person_name', 'file'],
                ['location', 'manifest'], ['device_serial', 'manifest'],
            ], '52.4'),                                                                 // D
            self::row(5, 'invalid'),
            self::row(6, 'unsupported'),
            self::row(7, 'trusted', [['identity', 'ingredient_manifest']]),
            self::row(8, 'valid', [], '51.9'),                                          // map set by hand
        ];
    }

    #[Test]
    public function ac5CountsPerVerdictCategoryAndMap(): void
    {
        $report = c2pa_check_report_build(self::library());

        self::assertSame(
            // SPEC-013 added the verdict expired
            [
                'trusted' => 1, 'valid' => 3, 'expired' => 0, 'invalid' => 1, 'none' => 2, 'unsupported' => 1,
                'error' => 0,
            ],
            $report['verdicts']
        );
        self::assertSame(['file' => 2, 'credentials' => 1], $report['categories']['location']);
        self::assertSame(['file' => 2, 'credentials' => 1], $report['categories']['device_serial']);
        self::assertSame(['file' => 2, 'credentials' => 0], $report['categories']['person_name']);
        self::assertSame(['file' => 0, 'credentials' => 0], $report['categories']['contact']);
        self::assertSame(['file' => 0, 'credentials' => 1], $report['categories']['identity']);
        self::assertSame(2, $report['map'], 'B and D; not 8, whose map position is not from the file');
    }

    #[Test]
    public function ac5MapPositionNeedsBothCoordinatesAndALocationInTheFile(): void
    {
        $base = self::row(1, 'valid', [['location', 'file']], '52.4');
        $rows = [
            ['geo_lat' => null] + $base,
            ['ref' => '2', 'geo_long' => null] + $base,
            ['ref' => '3', 'geo_lat' => '', 'geo_long' => ''] + $base,
            ['ref' => '4'] + self::row(4, 'valid', [['location', 'manifest']], '52.4'),
            ['ref' => '5'] + $base,
        ];

        $report = c2pa_check_report_build($rows);

        self::assertSame(1, $report['map'], 'only resource 5');
        self::assertSame([false, false, false, false, true], array_column($report['list'], 'map'));
    }

    #[Test]
    public function ac6ListsFindingsBrokenVerdictsAndCopiedMapPositions(): void
    {
        $list = c2pa_check_report_build(self::library())['list'];

        self::assertSame([2, 4, 5, 7], array_column($list, 'ref'));
        self::assertSame(['location' => ['file', 'manifest'], 'device_serial' => ['file', 'manifest'],
            'person_name' => ['file']], $list[1]['places']);
        self::assertTrue($list[1]['map']);
        self::assertFalse($list[2]['map']);
        self::assertSame('invalid', $list[2]['verdict']);
        self::assertSame('2026-12-08 12:00:04', $list[1]['checked_at']);
    }

    #[Test]
    public function ac7BrokenRowsAreListedAsErrorWithoutWarnings(): void
    {
        $rows = [
            ['ref' => '9', 'status' => 'valid', 'pstatus' => 'done', 'findings' => '{x', 'geo_lat' => null,
                'geo_long' => null, 'verified_at' => 'x'],
            ['ref' => '10', 'status' => 'maybe', 'pstatus' => 'done', 'findings' => '[]', 'geo_lat' => null,
                'geo_long' => null, 'verified_at' => null],
            ['ref' => '11', 'status' => 'valid', 'pstatus' => 'done',
                'findings' => '[{"category":"<script>","where":"file"},"junk",{"category":"location","where":"x"}]',
                'geo_lat' => null, 'geo_long' => null, 'verified_at' => null],
            ['ref' => 'abc'],
        ];
        set_error_handler(static function (int $errno, string $errstr): never {
            throw new \ErrorException($errstr, 0, $errno);
        });
        try {
            $report = c2pa_check_report_build($rows);
        } finally {
            restore_error_handler();
        }

        self::assertSame([9, 10], array_column($report['list'], 'ref'), 'unknown entries ignored, bad ref skipped');
        self::assertSame(['error', 'error'], array_column($report['list'], 'verdict'));
        self::assertSame(1, $report['verdicts']['error'], 'the unknown verdict');
    }

    #[Test]
    public function ac5SummaryShowsEveryNumber(): void
    {
        $scope = ['in_scope' => 12, 'checked' => 8, 'not_checked' => 3, 'without_file' => 1];
        $html = c2pa_check_report_summary($scope, c2pa_check_report_build(self::library()), self::lang());

        foreach (
            ['in_scope' => 12, 'checked' => 8, 'not_checked' => 3, 'without_file' => 1, 'verdict-valid' => 3,
            'verdict-none' => 2, 'verdict-error' => 0, 'location-file' => 2, 'location-credentials' => 1,
            'identity-credentials' => 1, 'map' => 2] as $key => $value
        ) {
            self::assertStringContainsString('data-count="' . $key . '">' . $value . '<', $html, $key);
        }
    }

    #[Test]
    public function ac6RowsLinkToTheResourceAndShowCategoriesAndPlaces(): void
    {
        $list = c2pa_check_report_build(self::library())['list'];
        $html = c2pa_check_report_rows($list, self::lang(), 1000, '/pages/view.php?ref=', 'report.php?format=csv');

        self::assertSame(4, substr_count($html, '<tr data-resource='));
        self::assertStringContainsString('<tr data-resource="4" data-verdict="valid" data-map="yes"'
            . ' data-places="location:file+manifest;device_serial:file+manifest;person_name:file">', $html);
        self::assertStringContainsString('href="/pages/view.php?ref=4"', $html);
        self::assertStringContainsString('href="report.php?format=csv"', $html);
    }

    #[Test]
    public function ac6AtMost1000RowsOnThePageWithTheTotal(): void
    {
        $rows = [];
        for ($i = 1; $i <= 1203; $i++) {
            $rows[] = self::row($i, 'invalid');
        }
        $list = c2pa_check_report_build($rows)['list'];

        $html = c2pa_check_report_rows($list, self::lang(), 1000, '/v?ref=', 'csv');

        self::assertSame(1000, substr_count($html, '<tr data-resource='));
        self::assertStringContainsString('data-total="1203"', $html);
        self::assertStringContainsString('data-shown="1000"', $html);
        self::assertSame(1204, count(array_filter(explode("\r\n", c2pa_check_report_csv($list)))), 'header + all');
    }

    #[Test]
    public function ac6NothingToListSaysSo(): void
    {
        $html = c2pa_check_report_rows([], self::lang(), 1000, '/v?ref=', 'csv');

        self::assertStringContainsString('data-total="0"', $html);
        $nothing = htmlspecialchars(self::lang()['c2pa_check_report_nothing'], ENT_QUOTES);
        self::assertStringContainsString($nothing, $html);
    }

    #[Test]
    public function ac6CsvIsValidWithAHeader(): void
    {
        $csv = c2pa_check_report_csv(c2pa_check_report_build(self::library())['list']);
        $handle = fopen('php://memory', 'r+');
        self::assertIsResource($handle);
        fwrite($handle, $csv);
        rewind($handle);
        $lines = [];
        while (($line = fgetcsv($handle, null, ',', '"', '')) !== false) {
            $lines[] = $line;
        }

        self::assertSame(
            ['resource', 'verdict', 'personal_data', 'map_position_copied', 'checked_at', 'level', 'reviewed_at'],
            $lines[0]
        );
        self::assertSame(
            ['4', 'valid', 'location:file+manifest;device_serial:file+manifest;person_name:file', 'yes',
            '2026-12-08 12:00:04', 'high', ''],
            $lines[2]
        );
        self::assertCount(5, $lines);
        self::assertStringEndsWith("\r\n", $csv);
    }

    #[Test]
    public function ac10NoCsvCellStartsLikeAFormula(): void
    {
        $list = [
            ['ref' => 1, 'verdict' => 'invalid', 'places' => [], 'map' => false, 'checked_at' => '=HYPERLINK("x")'],
        ];

        $csv = c2pa_check_report_csv($list);

        self::assertDoesNotMatchRegularExpression('/(^|,|\r\n)"?[=+\-@]/', $csv);
    }

    #[Test]
    public function ac10EveryStringIsEscaped(): void
    {
        $lang = self::lang();
        foreach (array_keys($lang) as $key) {
            if (str_starts_with($key, 'c2pa_check_report_') || str_starts_with($key, 'c2pa_check_scan_')) {
                $lang[$key] = '<b>&' . $key;
            }
        }
        $built = c2pa_check_report_build(self::library());

        $scope = ['in_scope' => 1, 'checked' => 1, 'not_checked' => 0, 'without_file' => 0];
        $html = c2pa_check_report_summary($scope, $built, $lang)
            . c2pa_check_report_summary(null, $built, $lang)
            . c2pa_check_report_rows($built['list'], $lang, 1000, '/v?ref="><x', 'c"sv')
            . c2pa_check_render_scan_status(3, $lang, 'r"ep')
            . c2pa_check_render_scan_status(null, $lang, 'rep');

        self::assertStringNotContainsString('<b>', $html);
        self::assertStringNotContainsString('"><x', $html);
        self::assertStringNotContainsString('c"sv', $html);
    }

    #[Test]
    public function ac5ScopeThatCannotBeReadSaysSo(): void
    {
        $html = c2pa_check_report_summary(null, c2pa_check_report_build([]), self::lang());

        self::assertStringContainsString('data-c2pa-report="unreadable"', $html);
    }

    #[Test]
    public function ac9SetupLineForOneAndForMore(): void
    {
        $texts = [
            'en' => [1 => '1 resource is not yet checked.', 2 => '2 resources are not yet checked.'],
            'nl' => [1 => '1 bron is nog niet gecontroleerd.', 2 => '2 bronnen zijn nog niet gecontroleerd.'],
        ];
        foreach ($texts as $language => $byNumber) {
            foreach ($byNumber as $number => $text) {
                $html = c2pa_check_render_scan_status($number, self::lang($language), '/r');
                self::assertStringContainsString($text, $html);
            }
        }
    }

    #[Test]
    public function ac9SetupLineNamesTheNumberTheReportAndCron(): void
    {
        $lang = self::lang();
        $one = c2pa_check_render_scan_status(1, $lang, '/plugins/c2pa_check/pages/report.php');
        $none = c2pa_check_render_scan_status(0, $lang, '/plugins/c2pa_check/pages/report.php');
        $unknown = c2pa_check_render_scan_status(null, $lang, '/plugins/c2pa_check/pages/report.php');

        self::assertStringContainsString('data-c2pa-not-checked="1"', $one);
        self::assertStringContainsString('href="/plugins/c2pa_check/pages/report.php"', $one);
        self::assertStringContainsString('batch/cron.php', $one);
        self::assertStringContainsString('data-c2pa-not-checked="0"', $none);
        self::assertStringContainsString(htmlspecialchars($lang['c2pa_check_scan_all_checked'], ENT_QUOTES), $none);
        self::assertStringContainsString('data-c2pa-not-checked="unknown"', $unknown);
        self::assertStringContainsString('href="/plugins/c2pa_check/pages/report.php"', $unknown);
    }

    /**
     * ResourceSpace 11.0 pads table cells (`.InfoTable td`) but not header
     * cells, so adjacent column headings ran together in the report.
     */
    #[Test]
    public function reportHeaderCellsArePaddedLikeTheOtherCells(): void
    {
        $css = (string) preg_replace(
            '~/\*.*?\*/~s',
            '',
            (string) file_get_contents(__DIR__ . '/../../plugin/c2pa_check/css/style.css')
        );
        preg_match_all('/([^{}]+)\{([^{}]*)\}/', $css, $rules, PREG_SET_ORDER);

        foreach (['.c2pa-check-report-summary .InfoTable th', '.c2pa-check-report-list .InfoTable th'] as $target) {
            $body = null;
            foreach ($rules as [, $selectors, $declarations]) {
                if (in_array($target, array_map('trim', explode(',', $selectors)), true)) {
                    $body = $declarations;
                }
            }
            self::assertNotNull($body, $target);
            self::assertMatchesRegularExpression('/padding:\s*10px;/', $body, $target);
            self::assertMatchesRegularExpression('/text-align:\s*left;/', $body, $target);
        }
    }
}
