<?php

declare(strict_types=1);

namespace C2paCheck\Tests\Unit;

use C2paCheck\Tests\Unit\Fixtures\FakeResourceSpace;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

/**
 * SPEC-024 step 1 at unit level: the plugin's searches in ResourceSpace. What
 * they find is tested by tests/integration/search.sh.
 */
#[Group('SPEC-024')]
#[RunTestsInSeparateProcesses]
final class SearchTest extends TestCase
{
    private const PLUGIN = __DIR__ . '/../../plugin/c2pa_check';
    private const TABLES = 'r.ref IN (SELECT v.resource FROM c2pa_check_verification v'
        . ' JOIN c2pa_check_privacy p ON p.resource = v.resource WHERE ';

    protected function setUp(): void
    {
        require_once __DIR__ . '/fixtures/resourcespace/FakeResourceSpace.php';
        require_once __DIR__ . '/fixtures/resourcespace/fakes.php';
        require_once self::PLUGIN . '/hooks/all.php';
        require_once self::PLUGIN . '/include/levels.php';
        FakeResourceSpace::reset('');
        FakeResourceSpace::$permissions = ['a'];
        unset($GLOBALS['k'], $GLOBALS['c2pa_check_profile']);
    }

    private static function search(mixed $search, string $filter = 'archive IN (?) OR x'): ?\PreparedStatementQuery
    {
        return HookC2pa_checkAllAddspecialsearch(
            $search,
            new \PreparedStatementQuery('r.ref, ? chosen', ['s', 'select']),
            new \PreparedStatementQuery(' JOIN j ON j.x = ? ', ['s', 'join']),
            new \PreparedStatementQuery($filter, $filter === '' ? [] : ['i', 0]),
        );
    }

    private static function found(mixed $search): \PreparedStatementQuery
    {
        $query = self::search($search);
        self::assertNotNull($query);
        return $query;
    }

    private static function assertFindsNothing(?\PreparedStatementQuery $query): void
    {
        self::assertNotNull($query);
        self::assertStringContainsString(' WHERE r.ref > 0 AND 1 = 0 ', $query->sql);
        self::assertStringNotContainsString('c2pa_check_', $query->sql);
        self::assertSame(['s', 'select', 's', 'join', 'i', 0], $query->parameters);
    }

    /** @return list<mixed> the parameters that are the search's own */
    private static function own(\PreparedStatementQuery $query): array
    {
        return array_slice($query->parameters, 4, -2);
    }

    // --- AC1: the searches ---

    /** @return array<string, array{string, string}> */
    public static function verdicts(): array
    {
        return ['invalid' => ['!c2painvalid', 'invalid'], 'expired' => ['!c2paexpired', 'expired']];
    }

    #[Test]
    #[DataProvider('verdicts')]
    public function ac1ByVerdict(string $search, string $status): void
    {
        $query = self::found($search);

        self::assertStringContainsString(self::TABLES . 'v.status = ?)', $query->sql);
        self::assertSame(['s', $status], self::own($query));
    }

    #[Test]
    public function ac1ByEveryKind(): void
    {
        foreach (array_keys(C2PA_CHECK_PROFILES['general']) as $kind) {
            $query = self::found('!c2pakind:' . $kind);

            self::assertStringContainsString(
                self::TABLES . "p.status = 'done' AND JSON_VALID(p.findings)"
                    . ' AND (LOCATE(?, CAST(p.findings AS BINARY)) > 0))',
                $query->sql
            );
            self::assertSame(['s', '"category":"' . $kind . '"'], self::own($query));
        }
    }

    /** @return list<string> */
    private static function kinds(string $profile, string ...$levels): array
    {
        $kinds = [];
        foreach ($levels as $level) {
            foreach (C2PA_CHECK_PROFILES[$profile] as $kind => $of) {
                if ($of === $level) {
                    array_push($kinds, 's', '"category":"' . $kind . '"');
                }
            }
        }
        return $kinds;
    }

    #[Test]
    public function ac1ByLevelIsTheHighestInTheChosenProfile(): void
    {
        foreach (['general', 'source'] as $profile) {
            $GLOBALS['c2pa_check_profile'] = $profile;
            self::assertSame(self::kinds($profile, 'high'), self::own(self::found('!c2pahigh')));
            self::assertSame(self::kinds($profile, 'medium', 'high'), self::own(self::found('!c2pamedium')));
        }
        $GLOBALS['c2pa_check_profile'] = 'general'; // "source" has no kind of level low
        self::assertSame(self::kinds('general', 'low', 'high', 'medium'), self::own(self::found('!c2palow')));
    }

    #[Test]
    public function ac1ALowerLevelExcludesTheHigherOnes(): void
    {
        $or = static fn (string ...$levels): string => '(' . implode(' OR ', array_fill(
            0,
            intdiv(count(self::kinds('general', ...$levels)), 2),
            'LOCATE(?, CAST(p.findings AS BINARY)) > 0'
        )) . ')';

        self::assertStringContainsString(
            'JSON_VALID(p.findings) AND ' . $or('high') . ')',
            self::found('!c2pahigh')->sql
        );
        self::assertStringContainsString(
            'JSON_VALID(p.findings) AND ' . $or('low') . ' AND NOT ' . $or('high', 'medium') . ')',
            self::found('!c2palow')->sql
        );
    }

    #[Test]
    public function ac1ASpaceBeforeItDoesNotMatter(): void
    {
        self::assertSame(self::found('!c2pahigh')->sql, self::found(' !c2pahigh')->sql);
    }

    /** The search page puts a comma after each word (refine_searchstring()). */
    #[Test]
    public function ac2AFurtherWordAsTheSearchPageGivesIt(): void
    {
        foreach (['!c2pahigh', '!c2pakind:person_name', '!c2painvalid'] as $search) {
            self::assertSame(self::found($search)->sql, self::found($search . ', boat')->sql);
            self::assertSame(self::found($search)->parameters, self::found($search . ', boat')->parameters);
        }
    }

    #[Test]
    public function ac1ALevelWithoutKindsFindsNothing(): void
    {
        $GLOBALS['c2pa_check_profile'] = 'source'; // has no kind of level low

        self::assertNotContains('low', C2PA_CHECK_PROFILES['source']);
        self::assertFindsNothing(self::search('!c2palow'));
    }

    #[Test]
    public function ac1OnlyResourcesThatTheReportCounts(): void
    {
        self::assertStringContainsString(
            " WHERE r.ref > 0 AND TRIM(IFNULL(r.file_extension, '')) <> '' AND r.ref IN (",
            self::found('!c2pahigh')->sql
        );
    }

    // --- AC2: ResourceSpace's rules ---

    #[Test]
    public function ac2TheFilterAndJoinsOfResourceSpaceArePartOfEverySearch(): void
    {
        $query = self::found('!c2painvalid boat');

        self::assertStringStartsWith(
            'SELECT DISTINCT r.hit_count score, r.ref, ? chosen FROM resource r  JOIN j ON j.x = ?  WHERE ',
            $query->sql
        );
        self::assertStringEndsWith(
            ' AND (archive IN (?) OR x) [GROUP_BY_SQL] [ORDER_BY_SQL]',
            $query->sql
        );
        self::assertSame(['s', 'select', 's', 'join', 's', 'invalid', 'i', 0], $query->parameters);
    }

    #[Test]
    public function ac2WithoutAFilter(): void
    {
        $query = self::search('!c2painvalid', '');

        self::assertNotNull($query);
        self::assertStringEndsWith('v.status = ?) [GROUP_BY_SQL] [ORDER_BY_SQL]', $query->sql);
        self::assertSame(['s', 'select', 's', 'join', 's', 'invalid'], $query->parameters);
    }

    // --- AC10 (amendment 1, for AC3 and AC4): nothing, not everything ---

    #[Test]
    public function ac10NotAnAdministrator(): void
    {
        FakeResourceSpace::$permissions = ['s', 'g'];

        self::assertFindsNothing(self::search('!c2pahigh'));
        self::assertFindsNothing(self::search('!c2painvalid boat'));
        self::assertSame([], FakeResourceSpace::$queries);
    }

    #[Test]
    public function ac10ThroughAShareLink(): void
    {
        $GLOBALS['k'] = 'abcdef1234';

        self::assertFindsNothing(self::search('!c2pahigh'));
    }

    #[Test]
    public function ac10AnEmptyShareKeyIsNoShareLink(): void
    {
        $GLOBALS['k'] = '';

        self::assertStringContainsString('c2pa_check_privacy', self::found('!c2pahigh')->sql);
    }

    #[Test]
    public function ac10ThroughTheApi(): void
    {
        define('API_CALL', true);

        self::assertFindsNothing(self::search('!c2pahigh'));
    }

    /** @return array<string, array{string}> */
    public static function unknown(): array
    {
        return [
            'only the start' => ['!c2pa'],
            'unknown' => ['!c2paeverything'],
            'unknown kind' => ['!c2pakind:locatoin'],
            'no kind' => ['!c2pakind:'],
            'no colon' => ['!c2pakind'],
            'two kinds' => ['!c2pakind:location:place'],
            'capitals' => ['!C2PAHIGH'],
            'some capitals' => ['!c2paHigh'],
            'a capital in the kind' => ['!c2pakind:Location'],
            'comma' => ['!c2pahigh,boat'],
            'longer' => ['!c2pahigher'],
            'a verdict that is not searched' => ['!c2pavalid'],
            'the start as first word' => ['!c2pa high'],
            'space before the kind' => ['!c2pakind: location'],
            'SQL' => ["!c2pakind:location' OR '1'='1"],
            'a space first' => [' !c2pahighx'],
        ];
    }

    #[Test]
    #[DataProvider('unknown')]
    public function ac10AnUnknownSearch(string $search): void
    {
        self::assertFindsNothing(self::search($search));
    }

    #[Test]
    public function ac4NoTextFromTheSearchReachesTheQuery(): void
    {
        $plain = self::found('!c2pahigh');
        $words = self::found("!c2pahigh zebra' --");

        self::assertSame($plain->sql, $words->sql);
        self::assertSame($plain->parameters, $words->parameters);
    }

    /** @return array<string, array{mixed}> */
    public static function others(): array
    {
        return [
            'empty' => [''],
            'words' => ['boat'],
            'a special search' => ['!last100'],
            'in the middle' => ['boat !c2pahigh'],
            'without the mark' => ['c2pahigh'],
            'almost' => ['!c2p'],
            'another' => ['!c2qahigh'],
            'not text' => [null],
            'a list' => [['!c2pahigh']],
        ];
    }

    #[Test]
    #[DataProvider('others')]
    public function ac10EveryOtherSearchIsLeftAlone(mixed $search): void
    {
        FakeResourceSpace::$permissions = [];
        self::assertNull(self::search($search));
        FakeResourceSpace::$permissions = ['a'];
        self::assertNull(self::search($search));
        self::assertSame([], FakeResourceSpace::$queries);
    }

    // --- AC7: the tables cannot be read ---

    #[Test]
    public function ac7TheTablesAreTriedFirst(): void
    {
        $GLOBALS['use_error_exception'] = false;
        $query = self::found('!c2painvalid');

        self::assertCount(1, FakeResourceSpace::$queries);
        [$tried] = FakeResourceSpace::$queries;
        self::assertSame(
            substr(self::TABLES, strlen('r.ref IN (')) . 'v.status = ? LIMIT 0',
            $tried['sql']
        );
        self::assertSame(self::own($query), $tried['parameters']);
        self::assertTrue($tried['exceptionMode']);
        self::assertFalse($tried['dbstruct']);
        self::assertFalse($GLOBALS['use_error_exception']);
    }

    #[Test]
    public function ac7WithoutATableItFindsNothing(): void
    {
        FakeResourceSpace::$queryThrowsFor = 'c2pa_check_verification';

        self::assertFindsNothing(self::search('!c2pahigh'));
        self::assertNull(self::search('boat'));
    }
}
