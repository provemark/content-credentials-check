<?php

declare(strict_types=1);

namespace C2paCheck\Tests\Unit;

use C2paCheck\Tests\Unit\Fixtures\FakeResourceSpace;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

/**
 * SPEC-033 step 1: marking several resources in one go, and undoing it, with
 * ResourceSpace's functions replaced by fakes. The real database is tested
 * by tests/integration/review-many-store.sh.
 */
#[Group('SPEC-033')]
#[RunTestsInSeparateProcesses]
final class ReviewManyStoreTest extends TestCase
{
    private const PLUGIN = __DIR__ . '/../../plugin/c2pa_check';
    private const FINDINGS = '[{"category":"location","where":"file","item":"x"}]';
    private const DATE = '/\A\d{4}-\d\d-\d\d \d\d:\d\d:\d\d\z/';

    protected function setUp(): void
    {
        require_once __DIR__ . '/fixtures/resourcespace/FakeResourceSpace.php';
        require_once __DIR__ . '/fixtures/resourcespace/fakes.php';
        require_once self::PLUGIN . '/include/review.php';
        require_once self::PLUGIN . '/include/review_many_data.php';
        FakeResourceSpace::reset('');
        FakeResourceSpace::$permissions = ['a'];
    }

    /** @return array<string, string|null> */
    private static function row(int $ref, string $findings = self::FINDINGS): array
    {
        return ['ref' => (string) $ref, 'status' => 'valid', 'file_sha256' => hash('sha256', (string) $ref),
            'pstatus' => 'done', 'findings' => $findings, 'geo_lat' => null, 'geo_long' => null];
    }

    /** A box as the page has it for the resource in row(). */
    private static function box(int $ref): string
    {
        $state = c2pa_check_review_state(self::row($ref));
        self::assertNotNull($state);
        return $ref . '-' . c2pa_check_review_token($state);
    }

    /**
     * @param list<int> $refs
     * @return array<string, mixed>
     */
    private static function post(array $refs): array
    {
        return ['action' => 'mark', 'ticked' => array_map(self::box(...), $refs)];
    }

    /** @return list<array{sql: string, parameters: array<int, mixed>, exceptionMode: mixed, dbstruct: mixed}> */
    private static function writes(): array
    {
        return array_values(array_filter(
            FakeResourceSpace::$queries,
            static fn (array $q): bool => !str_starts_with($q['sql'], 'SELECT')
        ));
    }

    // --- AC3: marking ---

    #[Test]
    public function ac3EveryTickedResourceInOneStatementWithOneTime(): void
    {
        FakeResourceSpace::$resourceRows = [self::row(38), self::row(40), self::row(41)];

        $result = c2pa_check_review_many_post(true, 'POST', self::post([38, 40, 41]), '5');

        self::assertIsArray($result);
        self::assertSame('done', $result['outcome']);
        self::assertSame(3, $result['marked']);
        self::assertSame([], $result['refused']);
        self::assertMatchesRegularExpression(self::DATE, $result['at']);

        $writes = self::writes();
        self::assertCount(1, $writes);
        self::assertSame(
            'REPLACE INTO c2pa_check_review (resource, file_sha256, places, map_copied, verdict, reviewed_by,'
                . ' reviewed_at, together) VALUES (?, ?, ?, ?, ?, ?, ?, ?), (?, ?, ?, ?, ?, ?, ?, ?),'
                . ' (?, ?, ?, ?, ?, ?, ?, ?)',
            $writes[0]['sql']
        );
        $expected = [];
        foreach ([38, 40, 41] as $ref) {
            array_push($expected, 'i', $ref, 's', hash('sha256', (string) $ref), 's', 'location:file', 'i', 0);
            array_push($expected, 's', 'valid', 'i', 5, 's', $result['at'], 'i', 3);
        }
        self::assertSame($expected, $writes[0]['parameters']);
        self::assertTrue($writes[0]['exceptionMode']);
        self::assertFalse($writes[0]['dbstruct']);
    }

    #[Test]
    public function ac3TheMarkIsTheOneOfTheResourcesOwnPage(): void
    {
        $row = ['status' => 'invalid', 'geo_lat' => '52.1', 'geo_long' => '4.3'] + self::row(38);
        $state = c2pa_check_review_state($row);
        self::assertNotNull($state);
        FakeResourceSpace::$resourceRows = [$row];

        $box = '38-' . c2pa_check_review_token($state);
        c2pa_check_review_many_post(true, 'POST', ['action' => 'mark', 'ticked' => [$box]], 5);

        $parameters = self::writes()[0]['parameters'];
        self::assertSame(1, $parameters[7]); // the map position has been copied
        self::assertSame('invalid', $parameters[9]);
        self::assertSame(1, $parameters[15]); // one resource, on this page too
    }

    #[Test]
    public function ac3AHundredIsAllowed(): void
    {
        $refs = range(1, 100);
        FakeResourceSpace::$resourceRows = array_map(self::row(...), $refs);
        self::assertSame(100, c2pa_check_review_many_post(true, 'POST', self::post($refs), '5')['marked'] ?? null);
    }

    // --- AC4: what the administrator saw ---

    #[Test]
    public function ac4AChangedResourceIsRefusedAndTheOthersAreMarked(): void
    {
        FakeResourceSpace::$resourceRows = [
            self::row(38),
            self::row(40, '[{"category":"contact","where":"file","item":"x"}]'), // another finding
            self::row(41, '[]'), // nothing to review any more
            ['file_sha256' => str_repeat('b', 64)] + self::row(42), // another file
            self::row(44),
        ]; // and 43 is gone

        $result = c2pa_check_review_many_post(true, 'POST', self::post([38, 40, 41, 42, 43, 44]), '5');

        self::assertSame(
            ['done', 2, [40, 41, 42, 43]],
            [$result['outcome'] ?? null, $result['marked'] ?? null, $result['refused'] ?? null]
        );
        $parameters = self::writes()[0]['parameters'];
        self::assertSame([38, 44], [$parameters[1], $parameters[17]]);
        self::assertSame([2, 2], [$parameters[15], $parameters[31]]); // marked, not ticked
    }

    #[Test]
    public function ac4WithNothingLeftNothingIsWritten(): void
    {
        $result = c2pa_check_review_many_post(true, 'POST', self::post([38, 40]), '5');
        self::assertSame(['done', 0, [38, 40]], [$result['outcome'] ?? null, $result['marked'] ?? null,
            $result['refused'] ?? null]);
        self::assertSame([], self::writes());
    }

    #[Test]
    public function ac4AResourceThatMayNotBeOpenedIsRefused(): void
    {
        FakeResourceSpace::$resourceRows = [self::row(38)];
        foreach ([2, 3, 99, '2', false, null] as $access) {
            FakeResourceSpace::$access = $access;
            $result = c2pa_check_review_many_post(true, 'POST', self::post([38]), '5');
            self::assertSame([38], $result['refused'] ?? null, var_export($access, true));
        }
        self::assertSame([], self::writes());
        foreach ([0, 1, '0', '1'] as $access) {
            FakeResourceSpace::$access = $access;
            self::assertSame(1, c2pa_check_review_many_post(true, 'POST', self::post([38]), '5')['marked'] ?? null);
        }
    }

    // --- AC5: refused ---

    #[Test]
    public function ac5RefusedWithoutAnyQuery(): void
    {
        FakeResourceSpace::$resourceRows = [self::row(38), self::row(40)];
        $post = self::post([38, 40]);
        $good = self::box(38);
        $token = substr($good, 3);
        $refused = [
            'GET' => [true, 'GET', $post, '5'],
            'no method' => [true, null, $post, '5'],
            'inactive' => [false, 'POST', $post, '5'],
            'no action' => [true, 'POST', ['ticked' => [$good]], '5'],
            'another action' => [true, 'POST', ['action' => 'remove'] + $post, '5'],
            'a list as action' => [true, 'POST', ['action' => ['mark']] + $post, '5'],
            'no user' => [true, 'POST', $post, null],
            'user 0' => [true, 'POST', $post, 0],
            'user with a sign' => [true, 'POST', $post, '-5'],
            'not a list' => [true, 'POST', ['ticked' => $good] + $post, '5'],
            'more than a hundred' => [true, 'POST', self::post(range(1, 101)), '5'],
            'the same twice' => [true, 'POST', self::post([38, 40, 38]), '5'],
        ];
        $boxes = ['', '38', '38-', '-' . $token, '0-' . $token, '038-' . $token, '+38-' . $token, '-38-' . $token,
            '38 -' . $token, '38-' . $token . "\n", '38-' . strtoupper($token), '38-' . substr($token, 1),
            '99999999999-' . $token, 38, null, [$good]];
        foreach ($boxes as $box) {
            // one bad entry among good ones refuses them all
            $refused['box ' . json_encode($box)] = [true, 'POST', ['ticked' => [self::box(40), $box]] + $post, '5'];
        }
        foreach ($refused as $name => $arguments) {
            self::assertNull(c2pa_check_review_many_post(...$arguments), $name);
        }
        FakeResourceSpace::$permissions = [];
        self::assertNull(c2pa_check_review_many_post(true, 'POST', $post, '5'), 'not an administrator');
        $undo = ['action' => 'undo', 'at' => '2026-12-15 12:00:00', 'marked' => '3'];
        self::assertNull(c2pa_check_review_many_post(true, 'POST', $undo, '5'), 'undo, not an administrator');
        self::assertSame([], FakeResourceSpace::$queries);
        self::assertSame([], FakeResourceSpace::$otherQueries);
    }

    #[Test]
    public function ac5NothingTicked(): void
    {
        foreach ([['action' => 'mark'], ['action' => 'mark', 'ticked' => []]] as $post) {
            self::assertSame('nothing', c2pa_check_review_many_post(true, 'POST', $post, '5')['outcome'] ?? null);
        }
        self::assertSame([], FakeResourceSpace::$queries);
    }

    // --- AC6: the database refuses ---

    #[Test]
    public function ac6AFailingDatabaseIsSaid(): void
    {
        $GLOBALS['use_error_exception'] = 'before';
        FakeResourceSpace::$resourceRows = [self::row(38)];
        foreach (['REPLACE INTO', 'FROM resource '] as $query) {
            FakeResourceSpace::$queryThrowsFor = $query;
            $result = c2pa_check_review_many_post(true, 'POST', self::post([38]), '5');
            self::assertSame(['failed', 0], [$result['outcome'] ?? null, $result['marked'] ?? null], $query);
        }
        FakeResourceSpace::$queryThrowsFor = null;
        FakeResourceSpace::$accessThrows = true;
        $result = c2pa_check_review_many_post(true, 'POST', self::post([38]), '5');
        self::assertSame('failed', $result['outcome'] ?? null);
        self::assertSame('before', $GLOBALS['use_error_exception']);
    }

    #[Test]
    public function ac6AMissingColumnIsAddedFirst(): void
    {
        FakeResourceSpace::$resourceRows = [self::row(38)];
        FakeResourceSpace::$missing = ['c2pa_check_review.together'];
        self::assertSame('done', c2pa_check_review_many_post(true, 'POST', self::post([38]), '5')['outcome'] ?? null);
        self::assertCount(1, FakeResourceSpace::$structCalls);
    }

    #[Test]
    public function ac6WithoutTheColumnNothingIsStored(): void
    {
        FakeResourceSpace::$resourceRows = [self::row(38)];
        FakeResourceSpace::$missing = ['c2pa_check_review.together'];
        FakeResourceSpace::$structAdds = false;
        self::assertSame('failed', c2pa_check_review_many_post(true, 'POST', self::post([38]), '5')['outcome'] ?? null);
        self::assertSame([], self::writes());
    }

    // --- AC7: undoing ---

    #[Test]
    public function ac7OnlyTheMarksOfThatGo(): void
    {
        FakeResourceSpace::$reviewRows = [['resource' => '38'], ['resource' => '40']];
        $post = ['action' => 'undo', 'at' => '2026-12-15 12:34:56', 'marked' => '3'];

        $result = c2pa_check_review_many_post(true, 'POST', $post, '5');

        self::assertSame(['undone', 2], [$result['outcome'] ?? null, $result['marked'] ?? null]);
        $writes = self::writes();
        self::assertCount(1, $writes);
        self::assertSame(
            'DELETE FROM c2pa_check_review WHERE reviewed_by = ? AND reviewed_at = ? AND together = ?',
            $writes[0]['sql']
        );
        self::assertSame(['i', 5, 's', '2026-12-15 12:34:56', 'i', 3], $writes[0]['parameters']);
        self::assertTrue($writes[0]['exceptionMode']);
    }

    #[Test]
    public function ac7AnythingElseIsRefused(): void
    {
        $post = ['action' => 'undo', 'at' => '2026-12-15 12:34:56', 'marked' => '3'];
        foreach ([null, '', '2026-12-15', '2026-13-45 12:34:56', "2026-12-15 12:34:56\n", '%', ['x']] as $at) {
            self::assertNull(
                c2pa_check_review_many_post(true, 'POST', ['at' => $at] + $post, '5'),
                var_export($at, true)
            );
        }
        foreach ([null, '', '0', '101', '-1', '3x', 3, ['3']] as $marked) {
            self::assertNull(
                c2pa_check_review_many_post(true, 'POST', ['marked' => $marked] + $post, '5'),
                var_export($marked, true)
            );
        }
        self::assertSame([], FakeResourceSpace::$queries);
    }

    #[Test]
    public function ac7AFailingDatabaseIsSaid(): void
    {
        $post = ['action' => 'undo', 'at' => '2026-12-15 12:34:56', 'marked' => '3'];
        FakeResourceSpace::$queryThrowsFor = 'DELETE';
        self::assertSame('failed', c2pa_check_review_many_post(true, 'POST', $post, '5')['outcome'] ?? null);
    }
}
