<?php

declare(strict_types=1);

namespace C2paCheck\Tests\Unit;

use C2paCheck\Tests\Unit\Fixtures\FakeResourceSpace;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

/**
 * SPEC-013 AC6: rows stored before SPEC-013 (status invalid, no
 * time-stamp facts, signingCredential.expired among the codes) are checked
 * once more by cron, after the other selections. The real cron run is
 * tested by tests/integration/expired-upload.sh.
 */
#[Group('SPEC-013')]
#[RunTestsInSeparateProcesses]
final class ExpiredRecheckTest extends TestCase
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
    public function ac6TheQuerySelectsOldExpiredRowsOnly(): void
    {
        $GLOBALS['resource_deletion_state'] = 3;
        FakeResourceSpace::$resourceRows = [['value' => '7'], ['value' => 'x'], ['value' => '0']];

        self::assertSame([7], c2pa_check_scan_expired_before(4, 50));

        $query = FakeResourceSpace::$queries[0];
        $sql = (string) preg_replace('/\s+/', ' ', $query['sql']);
        self::assertStringStartsWith('SELECT r.ref value FROM resource r', ltrim($sql));
        self::assertStringContainsString('JOIN c2pa_check_verification v ON v.resource = r.ref', $sql);
        self::assertStringNotContainsString('LEFT JOIN', $sql);
        self::assertStringContainsString("v.status = 'invalid'", $sql);
        self::assertStringContainsString('v.timestamp_status IS NULL', $sql);
        self::assertStringContainsString('v.failure_codes LIKE ?', $sql);
        self::assertStringContainsString('r.archive <> ?', $sql);
        self::assertStringContainsString('ORDER BY r.ref LIMIT ?', $sql);
        self::assertSame(['i', 4, 's', '%"signingCredential.expired"%', 'i', 3, 'i', 50], $query['parameters']);
        self::assertTrue($query['exceptionMode']);
    }

    #[Test]
    public function ac6AFailingQueryGivesNull(): void
    {
        FakeResourceSpace::$queryThrows = true;

        self::assertNull(c2pa_check_scan_expired_before(0, 50));
    }

    #[Test]
    public function ac6TheCronScanAsksForOldExpiredRowsAfterTheExiftoolSelection(): void
    {
        c2pa_check_cron_scan(static fn (): array => self::environment());

        self::assertCount(7, FakeResourceSpace::$queries, 'SPEC-003 amendment 1, SPEC-016 and SPEC-035 added three');
        self::assertStringContainsString('p.exiftool_version <> ?', FakeResourceSpace::$queries[2]['sql']);
        self::assertStringContainsString('v.timestamp_status IS NULL', FakeResourceSpace::$queries[3]['sql']);
    }

    #[Test]
    public function ac6WithoutAnExiftoolVersionItIsTheThirdSelection(): void
    {
        c2pa_check_cron_scan(static fn (): array => self::environment(''));

        self::assertCount(6, FakeResourceSpace::$queries, 'SPEC-003 amendment 1, SPEC-016 and SPEC-035 added three');
        self::assertStringContainsString('v.timestamp_status IS NULL', FakeResourceSpace::$queries[2]['sql']);
    }

    #[Test]
    public function ac6TheRowsGetTheWholeCheck(): void
    {
        FakeResourceSpace::$resourceRows = [['value' => '7']];
        $checked = [];
        $count = c2pa_check_scan_in_order(
            [static fn (int $a, int $l): array => [], static fn (int $a, int $l): array => [],
                static fn (int $a, int $l): array => [],
                static fn (int $after, int $l): ?array => $after < 7 ? c2pa_check_scan_expired_before($after, $l) : []],
            static function (int $ref) use (&$checked): void {
                $checked[] = "whole $ref";
            },
            static fn (): float => 0.0,
            300,
            100,
            c2pa_check_cron_checks(true, static function (int $ref) use (&$checked): void {
                $checked[] = "file $ref";
            })
        );

        self::assertSame(1, $count);
        self::assertSame(['whole 7'], $checked);
    }
}
