<?php

declare(strict_types=1);

namespace C2paCheck\Tests\Unit;

use C2paCheck\Tests\Unit\Fixtures\FakeResourceSpace;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

/** SPEC-022 step 3: what has been reviewed, in the report and the CSV. */
#[Group('SPEC-022')]
#[RunTestsInSeparateProcesses]
final class ReviewReportTest extends TestCase
{
    private const PLUGIN = __DIR__ . '/../../plugin/c2pa_check';
    private const HEADER = "resource,verdict,personal_data,map_position_copied,checked_at,level,reviewed_at\r\n";
    private const AT = '2026-12-11 12:34:56';

    protected function setUp(): void
    {
        require_once __DIR__ . '/fixtures/resourcespace/FakeResourceSpace.php';
        require_once __DIR__ . '/fixtures/resourcespace/fakes.php';
        require_once self::PLUGIN . '/include/report.php';
        require_once self::PLUGIN . '/include/report_data.php';
        FakeResourceSpace::reset('');
    }

    /** @return array<string, string> */
    private static function lang(string $language = 'en'): array
    {
        $lang = [];
        require self::PLUGIN . '/languages/' . $language . '.php';
        /** @var array<string, string> $lang */
        return $lang;
    }

    /** @return array<string, string|null> */
    private static function row(int $ref, ?string $category, ?string $reviewed = null): array
    {
        $findings = $category === null ? [] : [['category' => $category, 'where' => 'file', 'item' => 'x']];
        $row = ['ref' => (string) $ref, 'status' => 'valid', 'pstatus' => 'done',
            'findings' => (string) json_encode($findings), 'geo_lat' => null, 'geo_long' => null,
            'verified_at' => '2026-12-10 12:00:00', 'file_sha256' => str_repeat('a', 64)];
        return $reviewed === null ? $row : $row + ['reviewed_at' => $reviewed];
    }

    /** @return list<array<string, string|null>> listed: 1, 3 and 4 to review; 2 and 5 reviewed */
    private static function rows(): array
    {
        return [
            self::row(1, 'location'),
            self::row(2, 'location', self::AT),
            self::row(3, 'rights'),
            self::row(4, 'contact'),
            self::row(5, 'rights', self::AT),
            self::row(6, null),
        ];
    }

    /** @return \Closure(int, int): list<array<string, string|null>> */
    private static function pages(): \Closure
    {
        return static fn (int $after, int $limit): array => array_slice(array_values(array_filter(
            self::rows(),
            static fn (array $row): bool => (int) $row['ref'] > $after
        )), 0, $limit);
    }

    /** @return array<string, string|null> */
    private static function mark(int $ref): array
    {
        return ['resource' => (string) $ref, 'file_sha256' => str_repeat('a', 64), 'places' => 'location:file',
            'map_copied' => '0', 'verdict' => 'valid', 'reviewed_at' => self::AT];
    }

    // --- AC6: the list ---

    #[Test]
    public function ac6TheChoiceListsThoseOnlyAndCountsAll(): void
    {
        $all = c2pa_check_report_build(self::rows());
        self::assertSame([1, 2, 3, 4, 5], array_column($all['list'], 'ref'), 'without a choice: all');

        foreach (['open' => [1, 3, 4], 'reviewed' => [2, 5], 'all' => [1, 2, 3, 4, 5]] as $choice => $refs) {
            $seen = [];
            $report = c2pa_check_report_stream(
                self::pages(),
                2,
                1,
                static function (array $item) use (&$seen): void {
                    $seen[] = $item['ref'];
                },
                'general',
                null,
                $choice
            );
            self::assertNotNull($report);
            self::assertSame($refs, $seen, $choice);
            self::assertSame(count($refs), $report['listed']);
            self::assertSame([$refs[0]], array_column($report['list'], 'ref'));
            self::assertSame(3, $report['to_review'], $choice);
            self::assertSame(2, $report['reviewed'], $choice);
            foreach (['verdicts', 'categories', 'map', 'levels'] as $part) {
                self::assertSame($all[$part], $report[$part], "$choice: $part");
            }
        }
    }

    #[Test]
    public function ac6ItCombinesWithTheLevel(): void
    {
        $report = c2pa_check_report_build(self::rows(), PHP_INT_MAX, null, 'general', 'low', 'open');
        self::assertSame([3], array_column($report['list'], 'ref'));
        self::assertSame([1, 1], [$report['to_review'], $report['reviewed']], 'of the resources of that level');

        $report = c2pa_check_report_build(self::rows(), PHP_INT_MAX, null, 'general', 'high', 'reviewed');
        self::assertSame([2], array_column($report['list'], 'ref'));
        self::assertSame([2, 1], [$report['to_review'], $report['reviewed']]);
    }

    #[Test]
    public function ac6AnythingElseIsToReview(): void
    {
        self::assertSame('reviewed', c2pa_check_report_chosen_review('reviewed'));
        self::assertSame('all', c2pa_check_report_chosen_review('all'));
        foreach (['open', '', 'ALL', 'all ', ['all'], null, 1, 'x'] as $value) {
            self::assertSame('open', c2pa_check_report_chosen_review($value));
        }
    }

    /** @param array{chosen: string, to_review: int, reviewed: int}|null $review */
    private static function html(?array $review, ?string $only = null, string $url = '/r.php', string $l = 'en'): string
    {
        $list = c2pa_check_report_build(self::rows())['list'];
        return c2pa_check_report_rows(
            $list,
            self::lang($l),
            10,
            '/v?ref=',
            '/r.php?format=csv',
            null,
            $only,
            $url,
            $review
        );
    }

    #[Test]
    public function ac6ThePageOffersTheChoice(): void
    {
        $html = self::html(['chosen' => 'open', 'to_review' => 3, 'reviewed' => 2]);
        self::assertStringContainsString(
            '<strong data-c2pa-review-chosen="open">To review (3)</strong>'
                . ' | <a href="/r.php?review=reviewed">Reviewed (2)</a> | <a href="/r.php?review=all">All (5)</a>',
            $html
        );
        self::assertStringContainsString('<a href="/r.php?level=high">High</a>', $html);
        self::assertStringContainsString('href="/r.php?format=csv"', $html);

        $html = self::html(['chosen' => 'all', 'to_review' => 3, 'reviewed' => 2], 'low', '/r.php?collection=7');
        self::assertStringContainsString(
            '<a href="/r.php?collection=7&amp;level=low">To review (3)</a>'
                . ' | <a href="/r.php?collection=7&amp;level=low&amp;review=reviewed">Reviewed (2)</a>'
                . ' | <strong data-c2pa-review-chosen="all">All (5)</strong>',
            $html
        );
        self::assertStringContainsString('<a href="/r.php?collection=7&amp;level=high&amp;review=all">High</a>', $html);
        self::assertStringContainsString('<a href="/r.php?collection=7&amp;review=all">All</a>', $html, 'all levels');
        self::assertStringContainsString('href="/r.php?format=csv&amp;level=low&amp;review=all"', $html, 'the CSV');

        $html = self::html(['chosen' => 'open', 'to_review' => 3, 'reviewed' => 2], null, '/r.php', 'nl');
        self::assertStringContainsString('>Te beoordelen (3)<', $html);
        self::assertStringContainsString('>Beoordeeld (2)<', $html);
        self::assertStringContainsString('>Alles (5)<', $html);
    }

    #[Test]
    public function ac7WithoutMarksThereIsNoChoice(): void
    {
        $html = self::html(null);

        self::assertStringNotContainsString('review', $html);
    }

    #[Test]
    public function ac6AnEmptyChoiceDoesNotSayThatNothingNeedsAttention(): void
    {
        $lang = self::lang();
        $render = static fn (int $toReview, int $reviewed, ?string $only = null): string => c2pa_check_report_rows(
            [],
            $lang,
            10,
            'v',
            'c',
            0,
            $only,
            '/r',
            ['chosen' => 'reviewed', 'to_review' => $toReview, 'reviewed' => $reviewed]
        );
        self::assertStringNotContainsString('No resource', $render(1, 0));
        self::assertStringNotContainsString('No resource', $render(0, 1, 'low'));
        self::assertStringNotContainsString('<table', $render(1, 0));
        self::assertStringEndsWith('</div>', $render(1, 0));
        self::assertStringContainsString($lang['c2pa_check_report_nothing'], $render(0, 0));
        self::assertStringContainsString($lang['c2pa_check_report_nothing_level'], $render(0, 0, 'low'));
    }

    // --- AC6: the CSV ---

    #[Test]
    public function ac6TheCsvHasTheDateLast(): void
    {
        $out = fopen('php://memory', 'w+');
        self::assertIsResource($out);
        self::assertTrue(c2pa_check_report_csv_write(self::pages(), 2, $out, 'general', 'high', 'all'));
        rewind($out);
        self::assertSame(
            self::HEADER
                . "1,valid,location:file,no,2026-12-10 12:00:00,high,\r\n"
                . "2,valid,location:file,no,2026-12-10 12:00:00,high," . self::AT . "\r\n"
                . "4,valid,contact:file,no,2026-12-10 12:00:00,high,\r\n",
            stream_get_contents($out)
        );

        $out = fopen('php://memory', 'w+');
        self::assertIsResource($out);
        self::assertTrue(c2pa_check_report_csv_write(self::pages(), 2, $out, 'general', null, 'reviewed'));
        rewind($out);
        self::assertSame(
            self::HEADER
                . "2,valid,location:file,no,2026-12-10 12:00:00,high," . self::AT . "\r\n"
                . "5,valid,rights:file,no,2026-12-10 12:00:00,low," . self::AT . "\r\n",
            stream_get_contents($out)
        );
    }

    // --- AC6: reading the marks ---

    #[Test]
    public function ac6AMarkThatCountsGivesItsDate(): void
    {
        FakeResourceSpace::$reviewRows = [
            self::mark(1),
            ['file_sha256' => str_repeat('b', 64)] + self::mark(2), // another file since
            self::mark(3), // another finding since
            self::mark(6), // nothing is found in it now
            self::mark(99),
            ['resource' => null] + self::mark(1),
        ];
        $rows = self::rows();
        unset($rows[1]['reviewed_at'], $rows[4]['reviewed_at']);

        $marked = c2pa_check_report_rows_marked($rows);

        self::assertNotNull($marked);
        self::assertSame(['1' => self::AT], array_filter(array_column($marked, 'reviewed_at', 'ref')));
        foreach ($marked as $i => $row) {
            self::assertIsArray($row);
            unset($row['reviewed_at']);
            self::assertSame($rows[$i], $row);
        }
        self::assertCount(1, FakeResourceSpace::$queries);
        self::assertSame(
            'SELECT resource, file_sha256, places, map_copied, verdict, reviewed_at FROM c2pa_check_review'
                . ' WHERE resource IN (?, ?, ?, ?, ?)',
            FakeResourceSpace::$queries[0]['sql']
        );
        self::assertSame(
            ['i', 1, 'i', 2, 'i', 3, 'i', 4, 'i', 5],
            FakeResourceSpace::$queries[0]['parameters'],
            'only of the resources that the report lists'
        );
    }

    #[Test]
    public function ac6WithNothingListedNoMarksAreRead(): void
    {
        foreach ([[], [self::row(6, null)], ['junk', ['ref' => 'x']]] as $rows) {
            self::assertSame($rows, c2pa_check_report_rows_marked($rows));
        }
        self::assertSame([], FakeResourceSpace::$queries);
    }

    #[Test]
    public function ac7MarksThatCannotBeReadAreNull(): void
    {
        FakeResourceSpace::$queryThrowsFor = 'c2pa_check_review';

        self::assertNull(c2pa_check_report_rows_marked(self::rows()));
    }

    // --- AC7 ---

    #[Test]
    public function ac7WhenMarksCannotBeReadItBeginsAgainWithoutThem(): void
    {
        $pages = self::pages();
        $tries = 0;
        $marks = static function (array $rows) use (&$tries): ?array {
            return ++$tries < 2 ? $rows : null; // the second page fails
        };
        $calls = [];
        $run = static function (callable $page, bool $known) use (&$calls): ?array {
            $calls[] = $known;
            return c2pa_check_report_stream($page, 2, 1000, null, 'general', null, $known ? 'open' : 'all');
        };

        [$report, $known] = c2pa_check_report_with_marks($pages, $marks, $run);

        self::assertFalse($known);
        self::assertSame([true, false], $calls);
        self::assertSame(2, $tries, 'it does not keep asking');
        self::assertSame([1, 2, 3, 4, 5], array_column($report['list'] ?? [], 'ref'));
    }

    #[Test]
    public function ac7WithTheMarksItRunsOnce(): void
    {
        $calls = [];
        $run = static function (callable $page, bool $known) use (&$calls): string {
            $calls[] = [$known, $page(0, 2)];
            return 'result';
        };

        $result = c2pa_check_report_with_marks(self::pages(), static fn (array $rows): array => ['marked'], $run);

        self::assertSame(['result', true], $result);
        self::assertSame([[true, ['marked']]], $calls);
    }

    #[Test]
    public function ac7APageThatCannotBeReadStaysUnreadable(): void
    {
        $marks = static function (array $rows): never {
            throw new \LogicException('no rows, no marks');
        };
        $result = c2pa_check_report_with_marks(
            static fn (int $after, int $limit): ?array => null,
            $marks,
            static fn (callable $page, bool $known): mixed => $page(0, 10)
        );

        self::assertSame([null, true], $result);
    }

    #[Test]
    public function ac6TheApprovedWording(): void
    {
        $en = self::lang();
        $nl = self::lang('nl');
        foreach (
            [
                'review_open' => ['To review', 'Te beoordelen'],
                'review_reviewed' => ['Reviewed', 'Beoordeeld'],
                'review_all' => ['All', 'Alles'],
                'review_unknown' => [
                    'It cannot be read which resources have been reviewed. All are shown.',
                    'Niet te lezen welke bronnen zijn beoordeeld. Ze worden allemaal getoond.',
                ],
            ] as $key => $texts
        ) {
            self::assertSame($texts, [$en['c2pa_check_' . $key] ?? null, $nl['c2pa_check_' . $key] ?? null]);
        }
    }
}
