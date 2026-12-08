<?php

declare(strict_types=1);

namespace C2paCheck\Tests\Unit;

use C2paCheck\Tests\Unit\Fixtures\FakeResourceSpace;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

/**
 * SPEC-006 AC2-AC4: the background scan run from ResourceSpace's cron
 * (batch/cron.php, hook "cron"): which resources it selects, its time
 * budget, and that failures do not stop it. The loop is tested with a fake
 * clock; the query with ResourceSpace's functions replaced by fakes. The real
 * cron run is tested by tests/integration/library-scan.sh.
 */
#[Group('SPEC-006')]
#[RunTestsInSeparateProcesses]
final class LibraryScanTest extends TestCase
{
    private const PLUGIN = __DIR__ . '/../../plugin/c2pa_check';

    protected function setUp(): void
    {
        require_once __DIR__ . '/fixtures/resourcespace/FakeResourceSpace.php';
        require_once __DIR__ . '/fixtures/resourcespace/fakes.php';
        require_once self::PLUGIN . '/hooks/all.php';
        require_once self::PLUGIN . '/include/library_scan.php';
        FakeResourceSpace::reset('');
    }

    /**
     * Candidates from a fixed list of refs, as the query would page them.
     *
     * @param list<int>                  $refs
     * @param list<array{int, int}>      $calls (afterRef, limit) of each call
     * @return \Closure(int, int): list<int>
     */
    private static function pages(array $refs, array &$calls): \Closure
    {
        return static function (int $after, int $limit) use ($refs, &$calls): array {
            $calls[] = [$after, $limit];
            return array_slice(array_values(array_filter($refs, static fn (int $r): bool => $r > $after)), 0, $limit);
        };
    }

    #[Test]
    public function ac2ChecksEveryCandidateInAscendingOrder(): void
    {
        $calls = [];
        $checked = [];

        $count = c2pa_check_scan_library(
            self::pages([3, 5, 8, 13, 21], $calls),
            static function (int $ref) use (&$checked): void {
                $checked[] = $ref;
            },
            static fn (): float => 0.0,
            300,
            2
        );

        self::assertSame(5, $count);
        self::assertSame([3, 5, 8, 13, 21], $checked);
        self::assertSame([[0, 2], [5, 2], [13, 2], [21, 2]], $calls, 'pages by ref, ends on an empty page');
    }

    #[Test]
    public function ac3NoResourceIsStartedAfterTheBudget(): void
    {
        $calls = [];
        $checked = [];
        $clock = 0.0;

        $count = c2pa_check_scan_library(
            self::pages([1, 2, 3, 4, 5, 6], $calls),
            static function (int $ref) use (&$checked, &$clock): void {
                $checked[] = $ref;
                $clock += 110.0; // each check takes 110 s
            },
            static function () use (&$clock): float {
                return $clock;
            },
            300
        );

        // started at 0, 110 and 220 s; at 330 s the budget is spent
        self::assertSame([1, 2, 3], $checked);
        self::assertSame(3, $count);
    }

    #[Test]
    public function ac3ABudgetOfZeroStartsNothing(): void
    {
        $calls = [];
        $checked = [];

        $count = c2pa_check_scan_library(
            self::pages([1, 2], $calls),
            static function (int $ref) use (&$checked): void {
                $checked[] = $ref;
            },
            static fn (): float => 0.0,
            0
        );

        self::assertSame(0, $count);
        self::assertSame([], $checked);
    }

    #[Test]
    public function ac4AFailingCheckDoesNotStopTheRun(): void
    {
        $calls = [];
        $checked = [];

        $count = c2pa_check_scan_library(
            self::pages([1, 2, 3], $calls),
            static function (int $ref) use (&$checked): void {
                $checked[] = $ref;
                if ($ref === 2) {
                    throw new \RuntimeException('boom');
                }
            },
            static fn (): float => 0.0,
            300
        );

        self::assertSame([1, 2, 3], $checked);
        self::assertSame(3, $count);
    }

    #[Test]
    public function ac4AFailedQueryChecksNothing(): void
    {
        $checked = [];

        $count = c2pa_check_scan_library(
            static fn (int $after, int $limit): ?array => null,
            static function (int $ref) use (&$checked): void {
                $checked[] = $ref;
            },
            static fn (): float => 0.0,
            300
        );

        self::assertSame(0, $count);
        self::assertSame([], $checked);
    }

    #[Test]
    public function ac2TheQuerySelectsWhatStillNeedsACheck(): void
    {
        $GLOBALS['resource_deletion_state'] = 3;
        FakeResourceSpace::$resourceRows = [['value' => '7'], ['value' => '9']];

        self::assertSame([7, 9], c2pa_check_scan_candidates(4, 50));

        self::assertCount(1, FakeResourceSpace::$queries);
        $query = FakeResourceSpace::$queries[0];
        $sql = (string) preg_replace('/\s+/', ' ', $query['sql']);
        self::assertStringContainsString('FROM resource r', $sql);
        self::assertStringContainsString('LEFT JOIN c2pa_check_verification v ON v.resource = r.ref', $sql);
        self::assertStringContainsString('LEFT JOIN c2pa_check_privacy p ON p.resource = r.ref', $sql);
        self::assertStringContainsString('r.ref > ?', $sql);
        self::assertStringContainsString("TRIM(IFNULL(r.file_extension, '')) <> ''", $sql);
        self::assertStringContainsString('(v.resource IS NULL OR p.resource IS NULL)', $sql);
        self::assertStringContainsString('r.archive <> ?', $sql);
        self::assertStringContainsString('ORDER BY r.ref LIMIT ?', $sql);
        self::assertSame(['i', 4, 'i', 3, 'i', 50], $query['parameters']);
        self::assertTrue($query['exceptionMode'], 'query errors throw instead of exit()');
        self::assertStringStartsWith('SELECT ', ltrim($query['sql']));
    }

    #[Test]
    public function ac2RefZeroOrBelowIsNeverSelected(): void
    {
        $GLOBALS['resource_deletion_state'] = 3;

        c2pa_check_scan_candidates(-5, 50);

        self::assertSame(0, FakeResourceSpace::$queries[0]['parameters'][1], 'after max(afterRef, 0)');
    }

    #[Test]
    public function ac2WithoutADeletedStateThereIsNoArchiveCondition(): void
    {
        unset($GLOBALS['resource_deletion_state']);

        c2pa_check_scan_candidates(0, 50);

        self::assertStringNotContainsString('archive', FakeResourceSpace::$queries[0]['sql']);
        self::assertSame(['i', 0, 'i', 50], FakeResourceSpace::$queries[0]['parameters']);
    }

    #[Test]
    public function ac4AFailingQueryGivesNullAndRestoresTheMode(): void
    {
        $GLOBALS['resource_deletion_state'] = 3;
        FakeResourceSpace::$queryThrows = true;
        $GLOBALS['use_error_exception'] = 'before';

        self::assertNull(c2pa_check_scan_candidates(0, 50));
        self::assertSame('before', $GLOBALS['use_error_exception']);
    }

    #[Test]
    public function ac4NotOperationalChecksNothingAndQueriesNothing(): void
    {
        $checked = c2pa_check_cron_scan(static fn (): array => ['operational' => false, 'checks' => []]);

        self::assertSame(0, $checked);
        self::assertSame([], FakeResourceSpace::$queries);
    }

    #[Test]
    public function ac4TheCronHookNeverThrows(): void
    {
        FakeResourceSpace::$queryThrows = true;
        $this->expectNotToPerformAssertions();

        HookC2pa_checkAllCron(); // an exception here fails the test
    }

    #[Test]
    public function ac3TheBudgetIs300SecondsUnlessATestSetsIt(): void
    {
        self::assertSame(300, c2pa_check_scan_budget());
    }
}
