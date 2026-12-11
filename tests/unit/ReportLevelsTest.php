<?php

declare(strict_types=1);

namespace C2paCheck\Tests\Unit;

use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

/**
 * SPEC-019 step 2 at unit level (AC6 to AC8): the levels in the report and
 * the CSV, and the choice of one level.
 */
#[Group('SPEC-019')]
final class ReportLevelsTest extends TestCase
{
    private const PLUGIN = __DIR__ . '/../../plugin/c2pa_check';
    private const HEADER = "resource,verdict,personal_data,map_position_copied,checked_at,level,reviewed_at\r\n";

    protected function setUp(): void
    {
        require_once self::PLUGIN . '/include/levels.php';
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
     * @param list<string> $categories
     * @return array<string, string|null>
     */
    private static function row(int $ref, string $status, array $categories, string $pstatus = 'done'): array
    {
        $findings = array_map(
            static fn (string $c): array => ['category' => $c, 'where' => 'file', 'item' => 'x'],
            $categories
        );
        return ['ref' => (string) $ref, 'status' => $status, 'pstatus' => $pstatus,
            'findings' => (string) json_encode($findings), 'geo_lat' => null, 'geo_long' => null,
            'verified_at' => '2026-12-10 12:00:00'];
    }

    /** @return list<array<string, string|null>> 2 high, 1 medium, 2 low; 3 and 8 only for their verdict */
    private static function library(): array
    {
        return [
            self::row(1, 'none', ['rights', 'location']),
            self::row(2, 'valid', ['rights']),
            self::row(3, 'invalid', []),
            self::row(4, 'none', ['device_serial', 'maker_note']),
            self::row(5, 'none', []),
            self::row(6, 'invalid', ['identity']),
            self::row(7, 'none', ['maker_note']),
            self::row(8, 'none', ['location'], 'odd'),
        ];
    }

    /** @return callable(int, int): list<array<string, string|null>> */
    private static function pages(): callable
    {
        return static fn (int $after, int $limit): array => array_slice(array_values(array_filter(
            self::library(),
            static fn (array $row): bool => (int) $row['ref'] > $after
        )), 0, $limit);
    }

    // --- AC6 ---

    #[Test]
    public function ac6ResourcesPerLevel(): void
    {
        $report = c2pa_check_report_build(self::library());

        self::assertSame(['high' => 2, 'medium' => 1, 'low' => 2], $report['levels']);
        self::assertSame(
            [1 => 'high', 2 => 'low', 3 => null, 4 => 'medium', 6 => 'high', 7 => 'low', 8 => null],
            array_column($report['list'], 'level', 'ref')
        );
    }

    #[Test]
    public function ac6AnotherProfileGivesOtherLevels(): void
    {
        $report = c2pa_check_report_build(self::library(), PHP_INT_MAX, null, 'source');

        self::assertSame(['high' => 4, 'medium' => 1, 'low' => 0], $report['levels']);
    }

    #[Test]
    public function ac6TheSummaryShowsTheNumbers(): void
    {
        foreach (['en' => 'High', 'nl' => 'Hoog'] as $language => $word) {
            $lang = self::lang($language);
            $html = c2pa_check_report_summary(null, c2pa_check_report_build(self::library()), $lang);

            self::assertStringContainsString('<th>' . $word . '</th><td data-count="level-high">2</td>', $html);
            self::assertStringContainsString('data-count="level-medium">1<', $html);
            self::assertStringContainsString('data-count="level-low">2<', $html);
            self::assertStringContainsString($lang['c2pa_check_level_note'], $html);
        }
    }

    #[Test]
    public function ac6TheListHasAColumn(): void
    {
        $html = c2pa_check_report_rows(c2pa_check_report_build(self::library())['list'], self::lang(), 10, 'v', 'c');

        preg_match_all('~<tr data-resource="(\d+)".*?<td data-level="([a-z]*)">(.*?)</td>~', $html, $m);
        self::assertSame(['1', '2', '3', '4', '6', '7', '8'], $m[1]);
        self::assertSame(['high', 'low', '', 'medium', 'high', 'low', ''], $m[2]);
        self::assertSame('High', strip_tags($m[3][0]));
        self::assertSame('', $m[3][2], 'listed only for its verdict');
        self::assertSame(1, substr_count($html, '<th>Level</th>'));
    }

    // --- AC7 ---

    #[Test]
    public function ac7OneLevelListsThoseOnlyAndCountsAll(): void
    {
        $all = c2pa_check_report_build(self::library());
        foreach (['high' => [1, 6], 'medium' => [4], 'low' => [2, 7]] as $level => $refs) {
            $seen = [];
            $report = c2pa_check_report_stream(
                self::pages(),
                3,
                1,
                static function (array $item) use (&$seen): void {
                    $seen[] = $item['ref'];
                },
                'general',
                $level
            );

            self::assertNotNull($report);
            self::assertSame($refs, $seen, $level);
            self::assertSame(count($refs), $report['listed'], $level);
            self::assertSame([$refs[0]], array_column($report['list'], 'ref'), 'no more than asked are kept');
            foreach (['verdicts', 'categories', 'map', 'levels'] as $part) {
                self::assertSame($all[$part], $report[$part], "$level: $part");
            }
        }
    }

    #[Test]
    public function ac7AnyOtherValueIsNoChoice(): void
    {
        foreach (['high', 'medium', 'low'] as $level) {
            self::assertSame($level, c2pa_check_report_chosen_level($level));
        }
        foreach (['', 'HIGH', 'none', '1', 'high ', ['high'], null, 1] as $other) {
            self::assertNull(c2pa_check_report_chosen_level($other));
        }
    }

    #[Test]
    public function ac7ThePageOffersTheChoice(): void
    {
        $list = c2pa_check_report_build(self::library())['list'];
        $html = c2pa_check_report_rows($list, self::lang(), 10, 'v', '/r.php?format=csv', null, 'low', '/r.php');

        self::assertStringContainsString('<a href="/r.php">All</a>', $html);
        self::assertStringContainsString('<a href="/r.php?level=high">High</a>', $html);
        self::assertStringContainsString('<a href="/r.php?level=medium">Medium</a>', $html);
        self::assertStringContainsString('<strong data-c2pa-chosen="low">Low</strong>', $html);
        self::assertStringContainsString('href="/r.php?format=csv&amp;level=low"', $html, 'the CSV too');

        $html = c2pa_check_report_rows($list, self::lang(), 10, 'v', '/r.php?format=csv', null, null, '/r.php');
        self::assertStringContainsString('<strong data-c2pa-chosen="all">All</strong>', $html);
        self::assertStringContainsString('href="/r.php?format=csv"', $html);
    }

    #[Test]
    public function ac7ALevelWithoutResourcesSaysSo(): void
    {
        $html = c2pa_check_report_rows([], self::lang(), 10, 'v', 'c', 0, 'low', '/r.php');

        self::assertStringContainsString(self::lang()['c2pa_check_report_nothing_level'] ?? '?', $html);
        self::assertStringNotContainsString(self::lang()['c2pa_check_report_nothing'], $html);
        self::assertStringContainsString('<a href="/r.php">All</a>', $html, 'the way back');
    }

    // --- AC8 ---

    #[Test]
    public function ac8TheCsvHasTheLevelLast(): void
    {
        $csv = c2pa_check_report_csv(c2pa_check_report_build(self::library())['list']);

        self::assertSame(
            self::HEADER
            . "1,none,location:file;rights:file,no,2026-12-10 12:00:00,high,\r\n"
            . "2,valid,rights:file,no,2026-12-10 12:00:00,low,\r\n"
            . "3,invalid,,no,2026-12-10 12:00:00,,\r\n"
            . "4,none,device_serial:file;maker_note:file,no,2026-12-10 12:00:00,medium,\r\n"
            . "6,invalid,identity:file,no,2026-12-10 12:00:00,high,\r\n"
            . "7,none,maker_note:file,no,2026-12-10 12:00:00,low,\r\n"
            . "8,error,,no,2026-12-10 12:00:00,,\r\n",
            $csv
        );
    }

    #[Test]
    public function ac8TheCsvOfOneLevel(): void
    {
        $out = fopen('php://memory', 'w+');
        self::assertIsResource($out);

        self::assertTrue(c2pa_check_report_csv_write(self::pages(), 3, $out, 'general', 'medium'));
        rewind($out);

        self::assertSame(
            self::HEADER . "4,none,device_serial:file;maker_note:file,no,2026-12-10 12:00:00,medium,\r\n",
            stream_get_contents($out)
        );
    }
}
