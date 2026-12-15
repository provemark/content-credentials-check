<?php

declare(strict_types=1);

namespace C2paCheck\Tests\Unit;

use C2paCheck\Tests\Unit\Fixtures\FakeResourceSpace;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

/**
 * SPEC-022 step 2: marking a resource as reviewed on its own page, with
 * ResourceSpace's functions replaced by fakes. The real pages are tested by
 * tests/integration/review.sh.
 */
#[Group('SPEC-022')]
#[RunTestsInSeparateProcesses]
final class ReviewPageTest extends TestCase
{
    private const PLUGIN = __DIR__ . '/../../plugin/c2pa_check';
    private const SHA = 'aaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaa';
    private const FINDINGS = '[{"category":"location","where":"file","item":"x"}]';

    protected function setUp(): void
    {
        require_once __DIR__ . '/fixtures/resourcespace/FakeResourceSpace.php';
        require_once __DIR__ . '/fixtures/resourcespace/fakes.php';
        require_once self::PLUGIN . '/hooks/view.php';
        require_once self::PLUGIN . '/include/review.php';
        require_once self::PLUGIN . '/include/review_data.php';
        FakeResourceSpace::reset('');
        FakeResourceSpace::$permissions = ['a'];
        $GLOBALS['lang'] = self::lang();
        $GLOBALS['ref'] = '38';
        $GLOBALS['k'] = '';
        $GLOBALS['baseurl_short'] = '/rs/';
        $_GET = [];
    }

    /** @return array<string, string> */
    private static function lang(string $language = 'en'): array
    {
        $lang = [];
        require self::PLUGIN . '/languages/' . $language . '.php';
        /** @var array<string, string> $lang */
        return ['error_generic' => 'Sorry <error>'] + $lang;
    }

    /** The state of the resource in stored(). */
    private static function token(string $findings = self::FINDINGS): string
    {
        $state = c2pa_check_review_state(self::stored($findings));
        self::assertNotNull($state);
        return c2pa_check_review_token($state);
    }

    /** @return array<string, string|null> */
    private static function stored(string $findings = self::FINDINGS): array
    {
        return ['ref' => '38', 'status' => 'valid', 'file_sha256' => self::SHA, 'pstatus' => 'done',
            'findings' => $findings, 'geo_lat' => null, 'geo_long' => null];
    }

    /**
     * @param array<string, string|null> $with
     * @return array<string, string|null>
     */
    private static function mark(array $with = []): array
    {
        return $with + ['resource' => '38', 'file_sha256' => self::SHA, 'places' => 'location:file',
            'map_copied' => '0', 'verdict' => 'valid', 'reviewed_by' => '5',
            'reviewed_at' => '2026-12-11 12:34:56', 'fullname' => 'Test <User>', 'username' => 'test'];
    }

    /** @param list<array<string, string|null>> $marks */
    private static function view(array $marks = [], string $findings = self::FINDINGS): string
    {
        FakeResourceSpace::$selectRows = [['status' => 'valid', 'format' => 'jpeg', 'failure_codes' => '[]',
            'error' => null, 'file_sha256' => self::SHA, 'verifier_version' => '0.13.0',
            'verified_at' => '2026-12-11 12:00:00']];
        FakeResourceSpace::$privacyRows = [['status' => 'done', 'findings' => $findings]];
        FakeResourceSpace::$resourceRows = [['geo_lat' => null, 'geo_long' => null, 'file_extension' => 'jpg']];
        FakeResourceSpace::$reviewRows = $marks;
        ob_start();
        try {
            HookC2pa_checkViewCustompanels();
        } finally {
            $html = (string) ob_get_clean();
        }
        return $html;
    }

    private static function text(string $key): string
    {
        return htmlspecialchars(self::lang()['c2pa_check_' . $key] ?? "no $key", ENT_QUOTES);
    }

    // --- wording ---

    #[Test]
    public function ac1TheApprovedWording(): void
    {
        $strings = [
            'en' => [
                'review_mark' => 'Mark as reviewed',
                'review_done' => 'Reviewed by %u on %d.',
                'review_done_many' => 'Reviewed by %u on %d, together with %n others.',
                'review_done_one' => 'Reviewed by %u on %d, together with 1 other.',
                'review_remove' => 'Take the mark away',
                'review_again' => 'Reviewed before, but something new has been found since. Needs review again.',
                'review_changed' => 'This resource has changed since the page was shown. Look at it again.',
                'review_former_user' => 'a former user',
            ],
            'nl' => [
                'review_mark' => 'Markeer als beoordeeld',
                'review_done' => 'Beoordeeld door %u op %d.',
                'review_done_many' => 'Beoordeeld door %u op %d, samen met %n andere.',
                'review_done_one' => 'Beoordeeld door %u op %d, samen met 1 andere.',
                'review_remove' => 'Markering weghalen',
                'review_again' => 'Eerder beoordeeld, maar er is sindsdien iets nieuws gevonden. Opnieuw beoordelen.',
                'review_changed' => 'Deze bron is gewijzigd sinds u de pagina opende. Bekijk de bron opnieuw.',
                'review_former_user' => 'een voormalige gebruiker',
            ],
        ];
        foreach ($strings as $language => $texts) {
            $lang = self::lang($language);
            foreach ($texts as $key => $text) {
                self::assertSame($text, $lang['c2pa_check_' . $key] ?? null);
            }
        }
    }

    // --- AC1: the panel ---

    #[Test]
    public function ac1NobodyHasReviewedIt(): void
    {
        $html = self::view();

        self::assertStringContainsString('data-c2pa-review="open"', $html);
        self::assertStringContainsString(
            '<form method="post" action="/rs/plugins/c2pa_check/pages/review.php">',
            $html
        );
        self::assertStringContainsString('<input type="hidden" name="CSRFToken" value="fake">', $html);
        self::assertStringContainsString('<input type="hidden" name="ref" value="38">', $html);
        self::assertStringContainsString('<input type="hidden" name="action" value="mark">', $html);
        self::assertStringContainsString('<input type="hidden" name="shown" value="' . self::token() . '">', $html);
        self::assertStringContainsString('<input type="submit" value="' . self::text('review_mark') . '">', $html);
        self::assertStringNotContainsString(self::text('review_again'), $html);
    }

    #[Test]
    public function ac1Reviewed(): void
    {
        $html = self::view([self::mark()]);

        self::assertStringContainsString('data-c2pa-review="reviewed"', $html);
        self::assertStringContainsString('Reviewed by Test &lt;User&gt; on 2026-12-11 12:34:56.', $html);
        self::assertStringContainsString('<input type="hidden" name="action" value="remove">', $html);
        self::assertStringContainsString('<input type="submit" value="' . self::text('review_remove') . '">', $html);
        self::assertStringNotContainsString(self::text('review_mark'), $html);
    }

    #[Test]
    public function ac1ReviewedBefore(): void
    {
        $html = self::view([self::mark(['places' => ''])]);

        self::assertStringContainsString('data-c2pa-review="again"', $html);
        self::assertStringContainsString(self::text('review_again'), $html);
        self::assertStringContainsString('value="mark"', $html);
        self::assertStringNotContainsString('Test &lt;User&gt;', $html);
    }

    /** SPEC-033 AC8 */
    #[Test]
    public function ac8AMarkMadeTogetherWithOthersSaysSo(): void
    {
        self::assertStringContainsString(
            '<p>Reviewed by Test &lt;User&gt; on 2026-12-11 12:34:56, together with 39 others.</p>',
            self::view([self::mark(['together' => '40'])])
        );
        self::assertStringContainsString(
            '<p>Reviewed by Test &lt;User&gt; on 2026-12-11 12:34:56, together with 1 other.</p>',
            self::view([self::mark(['together' => '2'])])
        );
        // alone, from before the column, or not a number: as before
        foreach ([['together' => '1'], [], ['together' => null], ['together' => 'x'], ['together' => '0']] as $with) {
            self::assertStringContainsString(
                '<p>Reviewed by Test &lt;User&gt; on 2026-12-11 12:34:56.</p>',
                self::view([self::mark($with)])
            );
        }
        // a mark that no longer counts does not say with how many
        self::assertStringNotContainsString(
            'together',
            self::view([self::mark(['together' => '40', 'places' => ''])])
        );
        // read so that a table that does not have the column yet is no error
        self::assertStringNotContainsString(
            'together',
            implode("\n", array_column(FakeResourceSpace::$queries, 'sql'))
        );
    }

    #[Test]
    public function ac8ANameIsTheFullNameOrTheUserNameOrAFormerUser(): void
    {
        self::assertStringContainsString('by test on', self::view([self::mark(['fullname' => ''])]));
        self::assertStringContainsString('by test on', self::view([self::mark(['fullname' => null])]));
        self::assertStringContainsString(
            'by a former user on',
            self::view([self::mark(['fullname' => null, 'username' => null])])
        );
        // a name that looks like a place for the date is only a name
        self::assertStringContainsString('by %d on 2026-12-11', self::view([self::mark(['fullname' => '%d'])]));
    }

    #[Test]
    public function ac1NothingToReview(): void
    {
        $html = self::view([self::mark()], '[]');

        self::assertStringContainsString('data-c2pa-status="valid"', $html);
        self::assertStringNotContainsString('data-c2pa-review', $html);
        foreach (FakeResourceSpace::$queries as $query) {
            self::assertStringNotContainsString('c2pa_check_review', $query['sql']);
        }
    }

    #[Test]
    public function ac5OthersSeeNothingOfMarks(): void
    {
        FakeResourceSpace::$permissions = [];
        $html = self::view([self::mark()]);

        self::assertStringContainsString('data-c2pa-status="valid"', $html);
        self::assertStringNotContainsString('review', $html);
        self::assertCount(1, FakeResourceSpace::$queries);
    }

    #[Test]
    public function ac7WithoutTheMarksThePanelIsShown(): void
    {
        FakeResourceSpace::$queryThrowsFor = 'c2pa_check_review';
        $html = self::view();

        self::assertStringContainsString('data-category="location"', $html);
        self::assertStringNotContainsString('data-c2pa-review', $html);
    }

    #[Test]
    public function ac1WithoutTheMapPositionThereIsNoButton(): void
    {
        FakeResourceSpace::$queryThrowsFor = 'FROM resource ';
        $html = self::view();

        self::assertStringContainsString('data-category="location"', $html);
        self::assertStringNotContainsString('data-c2pa-review', $html);
    }

    #[Test]
    public function ac4TheMessage(): void
    {
        $_GET['c2pa_check_review'] = 'changed';
        self::assertStringContainsString(self::text('review_changed'), self::view());
        $_GET['c2pa_check_review'] = 'failed';
        self::assertStringContainsString('Sorry &lt;error&gt;', self::view());
        foreach (['x', '', ['changed'], '<b>'] as $value) {
            $_GET['c2pa_check_review'] = $value;
            $html = self::view();
            self::assertStringNotContainsString(self::text('review_changed'), $html);
            self::assertStringNotContainsString('Sorry', $html);
        }
    }

    // --- AC1, AC2, AC4, AC5: what the form sends ---

    /** @return array<string, mixed> */
    private static function post(string $action = 'mark'): array
    {
        return ['ref' => '38', 'action' => $action, 'shown' => self::token()];
    }

    /** @return list<array{sql: string, parameters: array<int, mixed>, exceptionMode: mixed, dbstruct: mixed}> */
    private static function writes(): array
    {
        return array_values(array_filter(
            FakeResourceSpace::$queries,
            static fn (array $q): bool => !str_starts_with($q['sql'], 'SELECT')
        ));
    }

    #[Test]
    public function ac1Marking(): void
    {
        FakeResourceSpace::$resourceRows = [self::stored()];

        self::assertSame(['ref' => 38, 'outcome' => 'done'], c2pa_check_review_post(true, 'POST', self::post(), '5'));

        $writes = self::writes();
        self::assertCount(1, $writes);
        self::assertSame(
            'REPLACE INTO c2pa_check_review (resource, file_sha256, places, map_copied, verdict, reviewed_by,'
                . ' reviewed_at) VALUES (?, ?, ?, ?, ?, ?, ?)',
            $writes[0]['sql']
        );
        $parameters = $writes[0]['parameters'];
        $date = array_pop($parameters);
        self::assertIsString($date);
        self::assertMatchesRegularExpression('/^\d{4}-\d\d-\d\d \d\d:\d\d:\d\d$/', $date);
        self::assertSame(
            ['i', 38, 's', self::SHA, 's', 'location:file', 'i', 0, 's', 'valid', 'i', 5, 's'],
            $parameters
        );
        self::assertTrue($writes[0]['exceptionMode']);
    }

    #[Test]
    public function ac2TakingItAway(): void
    {
        self::assertSame(
            ['ref' => 38, 'outcome' => 'done'],
            c2pa_check_review_post(true, 'POST', ['ref' => '38', 'action' => 'remove'], '5')
        );
        $writes = self::writes();
        self::assertCount(1, $writes);
        self::assertSame('DELETE FROM c2pa_check_review WHERE resource = ?', $writes[0]['sql']);
        self::assertSame(['i', 38], $writes[0]['parameters']);
    }

    #[Test]
    public function ac4AChangedResourceIsNotMarked(): void
    {
        $findings = '[{"category":"contact","where":"file","item":"x"}]';
        $noFile = ['file_sha256' => null] + self::stored();
        foreach ([[self::stored($findings)], [self::stored('[]')], [$noFile], []] as $rows) {
            FakeResourceSpace::$resourceRows = $rows;
            self::assertSame(
                ['ref' => 38, 'outcome' => 'changed'],
                c2pa_check_review_post(true, 'POST', self::post(), '5')
            );
        }
        FakeResourceSpace::$resourceRows = [self::stored()];
        foreach ([null, '', 'abc', ['x']] as $shown) {
            self::assertSame(
                ['ref' => 38, 'outcome' => 'changed'],
                c2pa_check_review_post(true, 'POST', ['shown' => $shown] + self::post(), '5')
            );
        }
        self::assertSame([], self::writes());
    }

    #[Test]
    public function ac4EveryPartOfTheStateChangesTheToken(): void
    {
        $state = ['file_sha256' => self::SHA, 'places' => 'location:file', 'map_copied' => false, 'verdict' => 'valid'];
        $changes = ['file_sha256' => str_repeat('b', 64), 'places' => '', 'map_copied' => true, 'verdict' => 'invalid'];
        $tokens = [c2pa_check_review_token($state)];
        foreach ($changes as $key => $value) {
            /** @var array{file_sha256: string, places: string, map_copied: bool, verdict: string} $changed */
            $changed = [$key => $value] + $state;
            $tokens[] = c2pa_check_review_token($changed);
        }
        self::assertCount(5, array_unique($tokens));
        self::assertMatchesRegularExpression('/^[0-9a-f]{64}$/', $tokens[0]);
    }

    #[Test]
    public function ac5RefusedWithoutAnyQuery(): void
    {
        FakeResourceSpace::$resourceRows = [self::stored()];
        $post = self::post();
        $refused = [
            'GET' => [true, 'GET', $post, '5'],
            'no method' => [true, null, $post, '5'],
            'inactive' => [false, 'POST', $post, '5'],
            'no action' => [true, 'POST', ['ref' => '38', 'shown' => $post['shown']], '5'],
            'another action' => [true, 'POST', ['action' => 'x'] + $post, '5'],
            'a list' => [true, 'POST', ['action' => ['mark']] + $post, '5'],
            'no user' => [true, 'POST', $post, null],
            'user 0' => [true, 'POST', $post, 0],
        ];
        foreach (['', '0', '-38', '38x', '+38', '038', "38\n", '99999999999', 38, ['38'], null] as $ref) {
            $refused['ref ' . var_export($ref, true)] = [true, 'POST', ['ref' => $ref] + $post, '5'];
        }
        foreach ($refused as $name => $arguments) {
            self::assertNull(c2pa_check_review_post(...$arguments), $name);
        }
        FakeResourceSpace::$permissions = [];
        self::assertNull(c2pa_check_review_post(true, 'POST', $post, '5'), 'not an administrator');
        FakeResourceSpace::$permissions = ['a'];
        foreach ([2, 3, 99, '2', false, null] as $access) {
            FakeResourceSpace::$access = $access;
            self::assertNull(c2pa_check_review_post(true, 'POST', $post, '5'), 'access ' . var_export($access, true));
        }
        FakeResourceSpace::$accessThrows = true;
        self::assertNull(c2pa_check_review_post(true, 'POST', $post, '5'));
        self::assertSame([], FakeResourceSpace::$queries);
    }

    #[Test]
    public function ac5RestrictedAccessIsAccess(): void
    {
        FakeResourceSpace::$resourceRows = [self::stored()];
        foreach ([0, 1, '0', '1'] as $access) {
            FakeResourceSpace::$access = $access;
            self::assertSame('done', c2pa_check_review_post(true, 'POST', self::post(), '5')['outcome'] ?? null);
        }
    }

    #[Test]
    public function ac7AFailingDatabaseIsSaid(): void
    {
        $GLOBALS['use_error_exception'] = 'before';
        FakeResourceSpace::$resourceRows = [self::stored()];
        FakeResourceSpace::$queryThrowsFor = 'c2pa_check_review';
        foreach (['mark', 'remove'] as $action) {
            self::assertSame(
                ['ref' => 38, 'outcome' => 'failed'],
                c2pa_check_review_post(true, 'POST', self::post($action), '5')
            );
        }
        FakeResourceSpace::$queryThrowsFor = 'FROM resource ';
        self::assertSame('failed', c2pa_check_review_post(true, 'POST', self::post(), '5')['outcome'] ?? null);
        self::assertSame('before', $GLOBALS['use_error_exception']);
    }
}
