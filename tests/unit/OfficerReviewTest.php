<?php

declare(strict_types=1);

namespace C2paCheck\Tests\Unit;

use C2paCheck\Tests\Unit\Fixtures\FakeResourceSpace;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

/**
 * SPEC-032 step 2 at unit level: who reviewed, on the privacy officer's page
 * (AC3, AC7). What the page counts in ResourceSpace is tested by
 * tests/integration/officer.sh.
 */
#[Group('SPEC-032')]
#[RunTestsInSeparateProcesses]
final class OfficerReviewTest extends TestCase
{
    private const PLUGIN = __DIR__ . '/../../plugin/c2pa_check';

    protected function setUp(): void
    {
        require_once __DIR__ . '/fixtures/resourcespace/FakeResourceSpace.php';
        require_once __DIR__ . '/fixtures/resourcespace/fakes.php';
        require_once self::PLUGIN . '/include/report.php';
        require_once self::PLUGIN . '/include/report_data.php';
        require_once self::PLUGIN . '/include/officer.php';
        require_once self::PLUGIN . '/include/officer_data.php';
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

    /** @return array<string, mixed> */
    private static function row(int $ref, ?string $at = null, mixed $by = null, mixed $together = '1'): array
    {
        $row = ['ref' => (string) $ref, 'status' => 'valid', 'pstatus' => 'done',
            'findings' => '[{"category":"location","where":"file","item":"x"}]', 'geo_lat' => null,
            'geo_long' => null, 'verified_at' => '2026-12-10 12:00:00', 'file_sha256' => str_repeat('a', 64)];
        return $at === null ? $row : ['reviewed_at' => $at, 'reviewed_by' => $by, 'together' => $together] + $row;
    }

    // --- AC3: reading who reviewed ---

    #[Test]
    public function ac3TheMarksWithWhoReviewed(): void
    {
        FakeResourceSpace::$reviewRows = [
            ['resource' => '1', 'file_sha256' => str_repeat('a', 64), 'places' => 'location:file',
                'map_copied' => '0', 'verdict' => 'valid', 'reviewed_at' => '2026-12-11 09:00:00',
                'reviewed_by' => '7', 'together' => '40'],
        ];

        $marked = c2pa_check_report_rows_marked([self::row(1), self::row(2)], true);

        self::assertNotNull($marked);
        self::assertIsArray($marked[0]);
        self::assertIsArray($marked[1]);
        self::assertSame(
            'SELECT * FROM c2pa_check_review WHERE resource IN (?, ?)',
            FakeResourceSpace::$queries[0]['sql']
        );
        self::assertSame(['2026-12-11 09:00:00', '7'], [$marked[0]['reviewed_at'], $marked[0]['reviewed_by']]);
        self::assertSame('40', $marked[0]['together']); // SPEC-033 AC8
        self::assertArrayNotHasKey('reviewed_at', $marked[1]);
    }

    #[Test]
    public function ac3TheReportStillDoesNotAskWho(): void
    {
        FakeResourceSpace::$reviewRows = [];
        c2pa_check_report_rows_marked([self::row(1)]);

        self::assertSame(
            'SELECT resource, file_sha256, places, map_copied, verdict, reviewed_at'
                . ' FROM c2pa_check_review WHERE resource IN (?)',
            FakeResourceSpace::$queries[0]['sql']
        );
    }

    #[Test]
    public function ac3PerReviewerTheNumberAndTheFirstAndLastDay(): void
    {
        $reviewers = [];
        foreach (
            [
                self::row(1, '2026-12-09 18:00:00', '7'), self::row(2, '2026-12-13 08:00:00', '7'),
                self::row(3, '2026-12-11 09:00:00', '7'), // the last one neither first nor last
                self::row(4, '2026-12-12 10:00:00', 8),
                self::row(5), // to review
                self::row(6, '', '7'), // no date: no mark that counts
                self::row(7, '2026-12-12 10:00:00', 'x'), // nobody
                'not a row',
            ] as $row
        ) {
            $reviewers = c2pa_check_officer_add_review($reviewers, $row);
        }

        self::assertSame(
            [7 => ['count' => 3, 'together' => 0, 'first' => '2026-12-09', 'last' => '2026-12-13'],
                8 => ['count' => 1, 'together' => 0, 'first' => '2026-12-12', 'last' => '2026-12-12']],
            $reviewers
        );
    }

    /** SPEC-033 AC8: only a mark made with others counts; one from before the column does not. */
    #[Test]
    public function ac3HowManyWereReviewedTogether(): void
    {
        $reviewers = [];
        $together = ['1', '2', 100, '40', null, 'x', '0'];
        foreach ($together as $n => $value) {
            $reviewers = c2pa_check_officer_add_review(
                $reviewers,
                self::row($n + 1, '2026-12-15 09:00:00', '7', $value)
            );
        }
        $before = self::row(20, '2026-12-15 09:00:00', '7');
        unset($before['together']);
        $reviewers = c2pa_check_officer_add_review($reviewers, $before);

        self::assertSame([8, 3], [$reviewers[7]['count'], $reviewers[7]['together']]);
    }

    #[Test]
    public function ac3TheirNamesAreReadOnce(): void
    {
        FakeResourceSpace::$selectRows = [['ref' => '7', 'fullname' => 'Test Admin (fictitious)'],
            ['ref' => '9', 'fullname' => null]];

        self::assertSame([7 => 'Test Admin (fictitious)', 9 => ''], c2pa_check_officer_names([7, 8, 9]));
        self::assertSame(
            'SELECT ref, fullname FROM user WHERE ref IN (?, ?, ?)',
            FakeResourceSpace::$queries[0]['sql']
        );
        self::assertSame(['i', 7, 'i', 8, 'i', 9], FakeResourceSpace::$queries[0]['parameters']);
    }

    #[Test]
    public function ac3NoReviewerNoQuery(): void
    {
        self::assertSame([], c2pa_check_officer_names([]));
        self::assertSame([], FakeResourceSpace::$queries);
    }

    #[Test]
    public function ac7NamesThatCannotBeReadThrow(): void
    {
        FakeResourceSpace::$queryThrowsFor = 'FROM user';
        $this->expectException(\Throwable::class);
        c2pa_check_officer_names([7]);
    }

    #[Test]
    public function ac3ByNameRemovedUsersAsOneMostFirst(): void
    {
        $list = c2pa_check_officer_reviewers(
            [
                7 => ['count' => 2, 'together' => 1, 'first' => '2026-12-09', 'last' => '2026-12-13'],
                8 => ['count' => 1, 'together' => 1, 'first' => '2026-12-12', 'last' => '2026-12-12'],
                9 => ['count' => 2, 'together' => 0, 'first' => '2026-12-10', 'last' => '2026-12-10'],
                10 => ['count' => 4, 'together' => 3, 'first' => '2026-12-01', 'last' => '2026-12-02'],
                11 => ['count' => 1, 'together' => 1, 'first' => '2026-12-14', 'last' => '2026-12-14'],
            ],
            [7 => 'Bea Test', 9 => 'Ada Test', 10 => '']
        );

        self::assertSame(
            [
                ['name' => '', 'count' => 4, 'together' => 3, 'first' => '2026-12-01', 'last' => '2026-12-02'],
                ['name' => 'Ada Test', 'count' => 2, 'together' => 0, 'first' => '2026-12-10', 'last' => '2026-12-10'],
                ['name' => 'Bea Test', 'count' => 2, 'together' => 1, 'first' => '2026-12-09', 'last' => '2026-12-13'],
                ['name' => null, 'count' => 2, 'together' => 2, 'first' => '2026-12-12', 'last' => '2026-12-14'],
            ],
            $list
        );
    }

    #[Test]
    public function ac7WithoutTheNamesNoList(): void
    {
        $reviewers = [7 => ['count' => 1, 'together' => 0, 'first' => 'a', 'last' => 'b']];
        self::assertNull(c2pa_check_officer_reviewers($reviewers, null));
    }

    // --- AC3: the part ---

    #[Test]
    public function ac3ThePart(): void
    {
        $html = c2pa_check_render_officer_reviewed(
            ['to_review' => 5, 'reviewed' => 4],
            [
                ['name' => 'Test <Admin>', 'count' => 2, 'together' => 1, 'first' => '2026-12-09',
                    'last' => '2026-12-13'],
                ['name' => '', 'count' => 1, 'together' => 0, 'first' => '2026-12-10', 'last' => '2026-12-10'],
                ['name' => null, 'count' => 1, 'together' => 0, 'first' => '2026-12-12', 'last' => '2026-12-12'],
            ],
            self::lang()
        );

        self::assertSame(
            '<div class="c2pa-check-officer-part" data-c2pa-officer="reviewed"><h2>Reviewed</h2>'
                . '<p>Resources with personal data, or whose Content Credentials do not verify, are reviewed when'
                . ' someone with permission to do so has marked them so. A mark no longer counts when the file,'
                . ' or what was found in it,'
                . ' has changed since.</p>'
                . '<table class="InfoTable"><tr><th>To review</th><td data-count="to_review">5</td></tr>'
                . '<tr><th>Reviewed</th><td data-count="reviewed">4</td></tr></table>'
                . '<h3>Who reviewed</h3><table class="InfoTable">'
                . '<tr><th>Reviewer</th><th>Resources</th><th>Together with others</th><th>First</th><th>Last</th></tr>'
                . '<tr data-c2pa-officer-reviewer><td>Test &lt;Admin&gt;</td><td data-reviewed="2">2</td>'
                . '<td>1</td>'
                . '<td>2026-12-09</td><td>2026-12-13</td></tr>'
                . '<tr data-c2pa-officer-reviewer><td>a user without a name</td><td data-reviewed="1">1</td>'
                . '<td>0</td>'
                . '<td>2026-12-10</td><td>2026-12-10</td></tr>'
                . '<tr data-c2pa-officer-reviewer><td>a removed user</td><td data-reviewed="1">1</td>'
                . '<td>0</td>'
                . '<td>2026-12-12</td><td>2026-12-12</td></tr>'
                . '</table></div>',
            $html
        );
    }

    #[Test]
    public function ac3NobodyYet(): void
    {
        self::assertStringEndsWith(
            '<h3>Who reviewed</h3><p>Nobody has reviewed a resource here yet.</p></div>',
            c2pa_check_render_officer_reviewed(['to_review' => 5, 'reviewed' => 0], [], self::lang())
        );
    }

    #[Test]
    public function ac7WhoReviewedCannotBeRead(): void
    {
        $html = c2pa_check_render_officer_reviewed(['to_review' => 5, 'reviewed' => 4], null, self::lang());

        self::assertStringContainsString('<td data-count="reviewed">4</td>', $html);
        self::assertStringEndsWith(
            '<h3>Who reviewed</h3><p data-c2pa-officer-unreadable>Who reviewed could not be read.</p></div>',
            $html
        );
    }

    #[Test]
    public function ac7TheMarksCannotBeRead(): void
    {
        self::assertSame(
            '<div class="c2pa-check-officer-part" data-c2pa-officer="reviewed"><h2>Reviewed</h2>'
                . '<p data-c2pa-officer-unreadable>The marks could not be read.</p></div>',
            c2pa_check_render_officer_reviewed(null, null, self::lang())
        );
    }

    #[Test]
    public function ac9InDutch(): void
    {
        $nl = self::lang('nl');
        $html = c2pa_check_render_officer_reviewed(
            ['to_review' => 5, 'reviewed' => 2],
            [['name' => '', 'count' => 1, 'together' => 0, 'first' => 'a', 'last' => 'b'],
                ['name' => null, 'count' => 1, 'together' => 0, 'first' => 'a', 'last' => 'b']],
            $nl
        );

        foreach (
            ['<h2>Beoordeeld</h2>', '<th>Te beoordelen</th>', '<h3>Wie beoordeelde</h3>', '<th>Beoordelaar</th>',
                '<th>Samen met andere</th>',
                '<th>Eerste</th>', '<th>Laatste</th>', 'een gebruiker zonder naam', 'een verwijderde gebruiker',
                'Bronnen met persoonsgegevens, of met Content Credentials die niet kloppen, zijn beoordeeld als'
                    . ' iemand met het recht daartoe ze zo heeft gemarkeerd.'] as $text
        ) {
            self::assertStringContainsString($text, $html);
        }
        self::assertStringContainsString(
            'Hier heeft nog niemand een bron beoordeeld.',
            c2pa_check_render_officer_reviewed(['to_review' => 1, 'reviewed' => 0], [], $nl)
        );
        self::assertStringContainsString(
            'De markeringen konden niet worden gelezen.',
            c2pa_check_render_officer_reviewed(null, null, $nl)
        );
        self::assertStringContainsString(
            'Wie beoordeelde, kon niet worden gelezen.',
            c2pa_check_render_officer_reviewed(['to_review' => 1, 'reviewed' => 0], null, $nl)
        );
    }
}
