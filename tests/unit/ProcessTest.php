<?php

declare(strict_types=1);

namespace C2paCheck\Tests\Unit;

use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

/**
 * SPEC-007 AC2 and AC6: running a command with a time limit, with small
 * shell commands instead of ExifTool. The ExifTool calls themselves are
 * tested in PrivacyTest, EnvironmentTest and tests/integration/.
 */
#[Group('SPEC-007')]
final class ProcessTest extends TestCase
{
    protected function setUp(): void
    {
        require_once __DIR__ . '/../../plugin/c2pa_check/include/process.php';
    }

    /** How many processes run with exactly this command line. */
    private static function running(string $commandLine): int
    {
        $lines = [];
        exec('ps -axo command=', $lines);
        return count(array_filter($lines, static fn (string $l): bool => trim($l) === $commandLine));
    }

    /**
     * A compound shell command as one simple command: the function prefixes
     * `exec`, which would otherwise replace the shell at the first part.
     */
    private static function sh(string $script): string
    {
        return 'sh -c ' . escapeshellarg($script);
    }

    #[Test]
    public function aCommandThatEndsGivesOkWithItsOutput(): void
    {
        $result = c2pa_check_run_limited("printf 'a\\nb'", 5);

        self::assertSame(['status' => 'ok', 'exit' => 0, 'output' => "a\nb"], $result);
    }

    #[Test]
    public function aNonZeroExitGivesFailed(): void
    {
        $result = c2pa_check_run_limited(self::sh('printf x; exit 3'), 5);

        self::assertSame('failed', $result['status']);
        self::assertSame(3, $result['exit']);
        self::assertSame('x', $result['output']);
    }

    #[Test]
    public function aCommandThatDoesNotExistGivesFailed(): void
    {
        $result = c2pa_check_run_limited(escapeshellarg('/nonexistent/c2pa-check-no-such-tool') . ' -ver', 5);

        self::assertSame('failed', $result['status']);
        self::assertNotSame(0, $result['exit']);
    }

    #[Test]
    public function stderrIsNotPartOfTheOutput(): void
    {
        $result = c2pa_check_run_limited(self::sh('printf out; printf err 1>&2'), 5);

        self::assertSame('out', $result['output']);
    }

    #[Test]
    public function ac2ACommandThatHangsIsStoppedAtTheLimitAndLeavesNothingRunning(): void
    {
        $start = microtime(true);

        $result = c2pa_check_run_limited('sleep 29.371', 1);

        $elapsed = microtime(true) - $start;
        self::assertSame('timeout', $result['status']);
        self::assertNull($result['exit']);
        self::assertGreaterThanOrEqual(0.9, $elapsed);
        self::assertLessThan(3.0, $elapsed, 'stopped at the limit, not when sleep ends');
        usleep(200000);
        self::assertSame(0, self::running('sleep 29.371'), 'the program itself was stopped, not only a shell');
    }

    #[Test]
    public function ac2OutputBeforeTheTimeoutIsKept(): void
    {
        $result = c2pa_check_run_limited(self::sh('printf partial; exec sleep 29.372'), 1);

        self::assertSame('timeout', $result['status']);
        self::assertSame('partial', $result['output']);
        usleep(200000);
        self::assertSame(0, self::running('sleep 29.372'));
    }

    #[Test]
    public function ac6OutputLargerThanThePipeBufferArrivesWhole(): void
    {
        $start = microtime(true);

        $result = c2pa_check_run_limited(self::sh("head -c 1048576 /dev/zero | tr '\\0' 'x'"), 10);

        self::assertSame('ok', $result['status']);
        self::assertSame(1048576, strlen($result['output']));
        self::assertLessThan(5.0, microtime(true) - $start);
    }

    #[Test]
    public function ac6LargeOutputFollowedByAnErrorExitIsReadWhole(): void
    {
        $result = c2pa_check_run_limited(self::sh("head -c 200000 /dev/zero | tr '\\0' 'y'; exit 2"), 10);

        self::assertSame('failed', $result['status']);
        self::assertSame(2, $result['exit']);
        self::assertSame(200000, strlen($result['output']));
    }

    #[Test]
    public function aLimitOfZeroOrLessIsTreatedAsOneSecond(): void
    {
        $start = microtime(true);

        $result = c2pa_check_run_limited('sleep 29.373', 0);

        self::assertSame('timeout', $result['status']);
        self::assertLessThan(3.0, microtime(true) - $start);
    }
}
