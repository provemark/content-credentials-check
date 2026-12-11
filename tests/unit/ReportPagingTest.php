<?php

declare(strict_types=1);

namespace C2paCheck\Tests\Unit;

use C2paCheck\Tests\Unit\Fixtures\FakeResourceSpace;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

/**
 * SPEC-010 AC1 and AC3-AC5: the report read in pages gives the same page and
 * CSV as SPEC-006's functions on all rows at once (the oracle), keeps only
 * what the page shows, and fails as a whole when a page cannot be read.
 * Rows as ps_query() returns them (strings or null).
 */
#[Group('SPEC-010')]
#[RunTestsInSeparateProcesses]
final class ReportPagingTest extends TestCase
{
    private const PLUGIN = __DIR__ . '/../../plugin/c2pa_check';

    protected function setUp(): void
    {
        require_once __DIR__ . '/fixtures/resourcespace/FakeResourceSpace.php';
        require_once __DIR__ . '/fixtures/resourcespace/fakes.php';
        require_once self::PLUGIN . '/include/report.php';
        require_once self::PLUGIN . '/include/report_data.php';
        FakeResourceSpace::reset('');
    }

    /** @return array<string, string> */
    private static function lang(): array
    {
        $lang = [];
        require self::PLUGIN . '/languages/en.php';
        /** @var array<string, string> $lang */
        return $lang;
    }

    /**
     * About 2 500 rows by ascending ref, with gaps: findings in the file and
     * in the credentials, broken findings, failed scans, unknown verdicts,
     * map positions, and a formula-like date.
     *
     * @return list<array<string, string|null>>
     */
    private static function library(int $count = 2500): array
    {
        $verdicts = ['none', 'valid', 'invalid', 'unsupported', 'trusted', 'error', 'maybe', null];
        $findings = [
            [],
            [['location', 'file']],
            [['location', 'file'], ['device_serial', 'manifest']],
            [['person_name', 'file'], ['contact', 'ingredient_manifest']],
            [['identity', 'manifest'], ['unknown', 'file']],
        ];
        $rows = [];
        for ($i = 0; $i < $count; $i++) {
            $ref = 3 * $i + ($i % 2) + 1;
            $pstatus = $i % 97 === 0 ? 'error' : 'done';
            $json = json_encode(array_map(
                static fn (array $f): array => ['category' => $f[0], 'where' => $f[1], 'item' => 'x'],
                $findings[$i % count($findings)]
            ), JSON_THROW_ON_ERROR);
            $rows[] = [
                'ref' => (string) $ref,
                'status' => $verdicts[$i % count($verdicts)],
                'pstatus' => $pstatus,
                'findings' => $pstatus !== 'done' ? null : ($i % 131 === 0 ? '{broken' : $json),
                'geo_lat' => $i % 3 === 0 ? '52.4' : null,
                'geo_long' => $i % 3 === 0 ? '3.6' : null,
                'verified_at' => $i % 211 === 0
                    ? '=1+1'
                    : '2026-12-08 12:' . sprintf('%02d:%02d', intdiv($i, 60) % 60, $i % 60),
            ];
        }
        return $rows;
    }

    /**
     * Pages over $rows as the query gives them: ref above $after, ascending,
     * at most $limit; records each call.
     *
     * @param list<array<string, string|null>> $rows
     * @param list<array{int, int}>            $calls
     * @return \Closure(int, int): list<array<string, string|null>>
     */
    private static function pages(array $rows, array &$calls): \Closure
    {
        return static function (int $after, int $limit) use ($rows, &$calls): array {
            $calls[] = [$after, $limit];
            return array_slice(array_values(array_filter(
                $rows,
                static fn (array $row): bool => (int) $row['ref'] > $after
            )), 0, $limit);
        };
    }

    /** @param resource $stream */
    private static function contents($stream): string
    {
        rewind($stream);
        return (string) stream_get_contents($stream);
    }

    // --- AC1: the same report ---

    #[Test]
    public function ac1ThePageAndTheCsvAreTheSameForEveryPageSize(): void
    {
        $rows = self::library();
        $lang = self::lang();
        $scope = ['in_scope' => 2600, 'checked' => 2500, 'not_checked' => 60, 'without_file' => 40];
        $once = c2pa_check_report_build($rows);
        $expectedHtml = c2pa_check_report_summary($scope, $once, $lang)
            . c2pa_check_report_rows($once['list'], $lang, 1000, '/v?ref=', '/csv');
        $expectedCsv = c2pa_check_report_csv($once['list']);
        self::assertGreaterThan(1000, count($once['list']), 'the library lists more than the page shows');

        foreach ([1, 7, 1000, 5000] as $size) {
            $calls = [];
            $paged = c2pa_check_report_stream(self::pages($rows, $calls), $size, 1000);
            self::assertNotNull($paged, "page size $size");
            $html = c2pa_check_report_summary($scope, $paged, $lang)
                . c2pa_check_report_rows($paged['list'], $lang, 1000, '/v?ref=', '/csv', $paged['listed']);
            self::assertSame($expectedHtml, $html, "page size $size: page");

            $calls = [];
            $out = fopen('php://memory', 'w+');
            self::assertIsResource($out);
            self::assertTrue(c2pa_check_report_csv_write(self::pages($rows, $calls), $size, $out), "page size $size");
            self::assertSame($expectedCsv, self::contents($out), "page size $size: CSV");
        }
    }

    #[Test]
    public function ac1AnEmptyLibraryGivesTheEmptyReport(): void
    {
        $calls = [];
        $paged = c2pa_check_report_stream(self::pages([], $calls), 1000, 1000);
        $once = c2pa_check_report_build([]);

        self::assertNotNull($paged);
        self::assertSame($once['verdicts'], $paged['verdicts']);
        self::assertSame([], $paged['list']);
        self::assertSame(0, $paged['listed']);
        self::assertSame([[0, 1000]], $calls);

        $out = fopen('php://memory', 'w+');
        self::assertIsResource($out);
        self::assertTrue(c2pa_check_report_csv_write(self::pages([], $calls), 1000, $out));
        self::assertSame(c2pa_check_report_csv([]), self::contents($out));
    }

    // --- AC3: paging ---

    #[Test]
    public function ac3EachPageStartsAfterTheHighestRefOfThePreviousOne(): void
    {
        $rows = self::library(25);
        $calls = [];

        c2pa_check_report_stream(self::pages($rows, $calls), 10, 1000);

        $expected = [[0, 10], [(int) $rows[9]['ref'], 10], [(int) $rows[19]['ref'], 10]];
        self::assertSame($expected, $calls, 'a short page ends');
    }

    #[Test]
    public function ac3AFullLastPageIsFollowedByAnEmptyOne(): void
    {
        $rows = self::library(20);
        $calls = [];

        c2pa_check_report_stream(self::pages($rows, $calls), 10, 1000);

        self::assertCount(3, $calls);
        self::assertSame((int) $rows[19]['ref'], $calls[2][0]);
    }

    #[Test]
    public function ac3TheQueryReadsOnePageAfterARef(): void
    {
        $GLOBALS['resource_deletion_state'] = 3;
        FakeResourceSpace::$resourceRows = [['ref' => '7']];

        self::assertSame([['ref' => '7']], c2pa_check_report_rows_page(4, 1000));

        $query = FakeResourceSpace::$queries[0];
        $sql = (string) preg_replace('/\s+/', ' ', $query['sql']);
        self::assertStringStartsWith(
            'SELECT r.ref, v.status, p.status pstatus, p.findings, r.geo_lat, r.geo_long, v.verified_at,'
                . ' v.file_sha256 FROM resource r',
            ltrim($sql)
        );
        self::assertStringContainsString('JOIN c2pa_check_verification v ON v.resource = r.ref', $sql);
        self::assertStringContainsString('JOIN c2pa_check_privacy p ON p.resource = r.ref', $sql);
        self::assertStringContainsString('r.ref > 0 AND r.archive <> ?', $sql);
        self::assertStringContainsString("TRIM(IFNULL(r.file_extension, '')) <> ''", $sql);
        self::assertStringContainsString('AND r.ref > ?', $sql);
        self::assertStringEndsWith('ORDER BY r.ref LIMIT ?', $sql);
        self::assertSame(['i', 3, 'i', 4, 'i', 1000], $query['parameters']);
        self::assertTrue($query['exceptionMode']);
    }

    // --- AC4: a page that cannot be read ---

    #[Test]
    public function ac4AFailingQueryGivesNull(): void
    {
        FakeResourceSpace::$queryThrows = true;
        $GLOBALS['use_error_exception'] = 'before';

        self::assertNull(c2pa_check_report_rows_page(0, 1000));
        self::assertSame('before', $GLOBALS['use_error_exception']);
    }

    #[Test]
    public function ac4AFailingFirstOrLaterPageFailsTheWholeReport(): void
    {
        $rows = self::library(2500);
        foreach ([1, 3] as $failing) {
            $calls = [];
            $inner = self::pages($rows, $calls);
            $page = static function (int $after, int $limit) use ($inner, &$calls, $failing): ?array {
                return count($calls) + 1 === $failing ? null : $inner($after, $limit);
            };

            self::assertNull(c2pa_check_report_stream($page, 1000, 1000), "page $failing fails");

            $calls = [];
            $out = fopen('php://memory', 'w+');
            self::assertIsResource($out);
            self::assertFalse(c2pa_check_report_csv_write($page, 1000, $out), "page $failing fails: CSV");
        }
    }

    #[Test]
    public function ac4AFullPageWithoutAUsableRefFailsInsteadOfLooping(): void
    {
        $calls = 0;
        $page = static function (int $after, int $limit) use (&$calls): array {
            $calls++;
            return array_fill(0, $limit, ['ref' => 'x', 'status' => 'valid']);
        };

        self::assertNull(c2pa_check_report_stream($page, 5, 1000));
        self::assertSame(1, $calls);
    }

    // --- AC5: total and first 1 000 ---

    #[Test]
    public function ac5TheBuilderKeepsTheFirstListedAndCountsAll(): void
    {
        $rows = self::library();
        $all = c2pa_check_report_build($rows)['list'];
        $calls = [];

        $paged = c2pa_check_report_stream(self::pages($rows, $calls), 1000, 1000);

        self::assertNotNull($paged);
        self::assertCount(1000, $paged['list']);
        self::assertSame(array_slice($all, 0, 1000), $paged['list']);
        self::assertSame(count($all), $paged['listed']);
        $html = c2pa_check_report_rows($paged['list'], self::lang(), 1000, '/v?ref=', '/csv', $paged['listed']);
        self::assertStringContainsString('data-total="' . count($all) . '" data-shown="1000"', $html);
    }

    #[Test]
    public function ac5WithoutATotalTheListCountsAsBefore(): void
    {
        $list = c2pa_check_report_build(self::library(30))['list'];

        $html = c2pa_check_report_rows($list, self::lang(), 1000, '/v?ref=', '/csv');

        self::assertStringContainsString('data-total="' . count($list) . '"', $html);
    }
}
