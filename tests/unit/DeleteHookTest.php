<?php

declare(strict_types=1);

namespace C2paCheck\Tests\Unit;

use C2paCheck\Tests\Unit\Fixtures\FakeResourceSpace;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

/**
 * SPEC-001 amendment 2, AC13: the plugin's rows go when ResourceSpace removes
 * a resource from the database (hook "beforedeleteresourcefromdb"), with
 * ResourceSpace's functions replaced by fakes. The real deletion is tested by
 * tests/integration/delete-resource.sh.
 */
#[Group('SPEC-001')]
#[RunTestsInSeparateProcesses]
final class DeleteHookTest extends TestCase
{
    private const PLUGIN = __DIR__ . '/../../plugin/c2pa_check';

    protected function setUp(): void
    {
        require_once __DIR__ . '/fixtures/resourcespace/FakeResourceSpace.php';
        require_once __DIR__ . '/fixtures/resourcespace/fakes.php';
        require_once self::PLUGIN . '/hooks/all.php';
        FakeResourceSpace::reset('');
    }

    /** @return list<array{string, array<int, mixed>}> */
    private static function queries(): array
    {
        return array_map(
            static fn (array $q): array => [$q['sql'], $q['parameters']],
            FakeResourceSpace::$queries
        );
    }

    #[Test]
    public function ac13DeletesTheResourcesRowFromEveryTable(): void
    {
        // hook() passes array($ref) by position (include/resource_functions.php)
        HookC2pa_checkAllBeforedeleteresourcefromdb(42);

        self::assertSame([
            ['DELETE FROM c2pa_check_verification WHERE resource = ?', ['i', 42]],
            ['DELETE FROM c2pa_check_privacy WHERE resource = ?', ['i', 42]],
            ['DELETE FROM c2pa_check_review WHERE resource = ?', ['i', 42]], // SPEC-022 AC8
            ['DELETE FROM c2pa_check_link WHERE resource = ?', ['i', 42]], // SPEC-031 AC8
        ], self::queries());
        self::assertTrue(FakeResourceSpace::$queries[0]['exceptionMode'], 'query errors throw instead of exit()');
    }

    #[Test]
    public function ac13ANumericStringIsAReference(): void
    {
        HookC2pa_checkAllBeforedeleteresourcefromdb('42');

        self::assertSame(['i', 42], FakeResourceSpace::$queries[1]['parameters']);
    }

    #[Test]
    public function ac13AnythingElseDeletesNothing(): void
    {
        foreach ([null, '', 'abc', '1 OR 1=1', [42], 0, -3] as $ref) {
            HookC2pa_checkAllBeforedeleteresourcefromdb($ref);
        }

        self::assertSame([], FakeResourceSpace::$queries);
    }

    #[Test]
    public function ac13AFailingDeleteNeverReachesTheDeletionAndTheOthersStillRun(): void
    {
        FakeResourceSpace::$queryThrows = true;
        $GLOBALS['use_error_exception'] = 'before';

        $result = HookC2pa_checkAllBeforedeleteresourcefromdb(42);

        self::assertFalse($result, 'returns false so ResourceSpace carries on');
        self::assertCount(4, FakeResourceSpace::$queries, 'every delete attempted, every one caught');
        self::assertSame('before', $GLOBALS['use_error_exception']);
    }

    #[Test]
    public function ac13ModeIsUnsetAgainWhenItWasNotSet(): void
    {
        unset($GLOBALS['use_error_exception']);

        HookC2pa_checkAllBeforedeleteresourcefromdb(42);

        self::assertArrayNotHasKey('use_error_exception', $GLOBALS);
    }

    #[Test]
    public function ac13TheOnlyStatementsAreDeletesFromThePluginsOwnTables(): void
    {
        HookC2pa_checkAllBeforedeleteresourcefromdb(7);

        foreach (FakeResourceSpace::$queries as $query) {
            self::assertMatchesRegularExpression(
                '/^DELETE FROM c2pa_check_(verification|privacy|review|link) WHERE resource = \?$/',
                $query['sql']
            );
        }
    }
}
