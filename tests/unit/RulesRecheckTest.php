<?php

declare(strict_types=1);

namespace C2paCheck\Tests\Unit;

use C2paCheck\Tests\Unit\Fixtures\FakeResourceSpace;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

/**
 * SPEC-003 amendment 1, AC16: privacy rows scanned with older rules are
 * checked once more by cron, after the selections before it (SPEC-016 added one after it). The real cron run
 * is tested by tests/integration/privacy-metadata.sh.
 */
#[Group('SPEC-003')]
#[RunTestsInSeparateProcesses]
final class RulesRecheckTest extends TestCase
{
    private const PLUGIN = __DIR__ . '/../../plugin/c2pa_check';

    protected function setUp(): void
    {
        require_once __DIR__ . '/fixtures/resourcespace/FakeResourceSpace.php';
        require_once __DIR__ . '/fixtures/resourcespace/fakes.php';
        require_once self::PLUGIN . '/include/library_scan.php';
        FakeResourceSpace::reset('');
    }

    /** @return array{operational: bool, checks: list<array<string, mixed>>} */
    private static function environment(string $exiftool = '13.55'): array
    {
        return [
            'operational' => true,
            'checks' => [
                ['id' => 'verifier', 'ok' => true, 'reason' => 'ok', 'value' => '0.13.0'],
                ['id' => 'exiftool', 'ok' => true, 'reason' => 'ok', 'value' => $exiftool],
            ],
        ];
    }

    #[Test]
    public function ac16TheQuerySelectsRowsOfOlderRules(): void
    {
        $GLOBALS['resource_deletion_state'] = 3;
        FakeResourceSpace::$resourceRows = [['value' => '7'], ['value' => 'x']];

        self::assertSame([7], c2pa_check_scan_rules_outdated(4, 50, 2));

        $query = FakeResourceSpace::$queries[0];
        $sql = (string) preg_replace('/\s+/', ' ', $query['sql']);
        self::assertStringStartsWith('SELECT r.ref value FROM resource r', ltrim($sql));
        self::assertStringContainsString('JOIN c2pa_check_privacy p ON p.resource = r.ref', $sql);
        self::assertStringNotContainsString('LEFT JOIN', $sql);
        self::assertStringContainsString('(p.rules_version IS NULL OR p.rules_version < ?)', $sql);
        self::assertStringContainsString('r.archive <> ?', $sql);
        self::assertStringContainsString('ORDER BY r.ref LIMIT ?', $sql);
        self::assertSame(['i', 4, 'i', 2, 'i', 3, 'i', 50], $query['parameters']);
        self::assertTrue($query['exceptionMode']);
    }

    #[Test]
    public function ac16AFailingQueryGivesNull(): void
    {
        FakeResourceSpace::$queryThrows = true;

        self::assertNull(c2pa_check_scan_rules_outdated(0, 50, 2));
    }

    #[Test]
    public function ac16TheCronScanAsksForThemFifthWithTheCurrentRules(): void
    {
        c2pa_check_cron_scan(static fn (): array => self::environment());

        self::assertCount(7, FakeResourceSpace::$queries);
        self::assertStringContainsString('v.timestamp_status IS NULL', FakeResourceSpace::$queries[3]['sql']);
        self::assertStringContainsString('p.rules_version', FakeResourceSpace::$queries[4]['sql']);
        // SPEC-014, SPEC-015, SPEC-017, SPEC-021, SPEC-028
        self::assertSame(8, FakeResourceSpace::$queries[4]['parameters'][3]); // and SPEC-031
    }

    #[Test]
    public function ac16WithoutAnExiftoolVersionItIsTheFourthSelection(): void
    {
        c2pa_check_cron_scan(static fn (): array => self::environment(''));

        self::assertCount(6, FakeResourceSpace::$queries);
        self::assertStringContainsString('p.rules_version', FakeResourceSpace::$queries[3]['sql']);
    }

    #[Test]
    public function ac16TheRowsGetTheWholeCheck(): void
    {
        $rescan = static function (int $ref): void {
        };
        self::assertSame([null, null, $rescan, null, null, null], c2pa_check_cron_checks(true, $rescan));
        self::assertSame([null, null, null, null, null], c2pa_check_cron_checks(false, $rescan));
    }
}
