<?php

declare(strict_types=1);

namespace C2paCheck\Tests\Unit;

use C2paCheck\Tests\Unit\Fixtures\FakeResourceSpace;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

/**
 * SPEC-033 step 3: the page of one group, and what is said after a go. The
 * real page is tested by tests/integration/review-many.sh.
 */
#[Group('SPEC-033')]
#[RunTestsInSeparateProcesses]
final class ReviewManyPageTest extends TestCase
{
    private const PLUGIN = __DIR__ . '/../../plugin/c2pa_check';
    private const LOCATION = '[{"category":"location","where":"file","item":"x"}]';
    private const URLS = ['page' => '/rs/plugins/c2pa_check/pages/review_many.php',
        'view' => '/rs/pages/view.php?ref='];

    protected function setUp(): void
    {
        require_once __DIR__ . '/fixtures/resourcespace/FakeResourceSpace.php';
        require_once __DIR__ . '/fixtures/resourcespace/fakes.php';
        foreach (['database', 'report', 'review', 'review_data', 'review_many', 'review_many_data'] as $file) {
            require_once self::PLUGIN . '/include/' . $file . '.php';
        }
        FakeResourceSpace::reset('/rs/filestore/thm.jpg');
        FakeResourceSpace::$permissions = ['a'];
        $GLOBALS['view_title_field'] = 8;
    }

    /** @return array<string, string> */
    private static function lang(string $language = 'en'): array
    {
        $lang = [];
        require self::PLUGIN . '/languages/' . $language . '.php';
        /** @var array<string, string> $lang */
        return ['error_generic' => 'Sorry <error>'] + $lang;
    }

    /**
     * @param array<string, string|null> $with
     * @return array<string, string|null>
     */
    private static function row(int $ref, string $findings = self::LOCATION, array $with = []): array
    {
        return $with + ['ref' => (string) $ref, 'status' => 'valid', 'pstatus' => 'done', 'findings' => $findings,
            'geo_lat' => null, 'geo_long' => null, 'verified_at' => '2026-12-10 12:00:00',
            'file_sha256' => hash('sha256', (string) $ref), 'has_image' => '1', 'preview_extension' => 'jpg'];
    }

    /** The id of the group of row(1). */
    private static function id(): string
    {
        $item = ['places' => ['location' => ['file']], 'verdict' => 'valid', 'map' => false];
        return c2pa_check_review_group($item)['id'];
    }

    /** @return array{group: array<string, mixed>, items: list<array<string, mixed>>, next: int|null, left_out: int}|null */
    private static function view(int $after = 0, ?string $id = null): ?array
    {
        $view = c2pa_check_review_many_group(null, 'general', $id ?? self::id(), $after);
        return $view === false ? null : $view;
    }

    private static function html(int $after = 0, string $mode = 'off', ?int $collection = null): string
    {
        $view = c2pa_check_review_many_group($collection, 'general', self::id(), $after);
        self::assertIsArray($view);
        return c2pa_check_render_review_many(
            $view,
            ['collection' => $collection, 'after' => $after, 'mode' => $mode],
            self::URLS,
            '<input type="hidden" name="CSRFToken" value="fake">',
            self::lang()
        );
    }

    // --- AC2 ---

    #[Test]
    public function ac2TheHundredLowestAndWhereTheNextBegin(): void
    {
        FakeResourceSpace::$resourceRows = array_map(self::row(...), range(1, 250));
        $view = self::view();
        self::assertSame(range(1, 100), array_column($view['items'] ?? [], 'ref'));
        self::assertSame([250, 100], [$view['group']['count'] ?? null, $view['next'] ?? null]);
        $view = self::view(100);
        self::assertSame([101, 200, 200], [$view['items'][0]['ref'] ?? null, $view['items'][99]['ref'] ?? null,
            $view['next'] ?? null]);
        $view = self::view(200);
        self::assertSame(range(201, 250), array_column($view['items'] ?? [], 'ref'));
        self::assertNull($view['next'] ?? null);
    }

    #[Test]
    public function ac2ExactlyAHundredHasNoNext(): void
    {
        FakeResourceSpace::$resourceRows = array_map(self::row(...), range(1, 100));
        $view = self::view();
        self::assertCount(100, $view['items'] ?? []);
        self::assertNull($view['next'] ?? null);
    }

    #[Test]
    public function ac2PastTheLastOneItBeginsAgain(): void
    {
        FakeResourceSpace::$resourceRows = [self::row(4), self::row(7)];
        self::assertSame([4, 7], array_column(self::view(7)['items'] ?? [], 'ref'));
    }

    #[Test]
    public function ac2OnlyTheResourcesOfTheGroup(): void
    {
        FakeResourceSpace::$resourceRows = [
            self::row(1),
            self::row(2, '[{"category":"contact","where":"file","item":"x"}]'),
            self::row(3, self::LOCATION, ['status' => 'invalid']),
            self::row(4, self::LOCATION, ['status' => 'none']),
        ];
        $view = self::view();
        self::assertSame([1, 4], array_column($view['items'] ?? [], 'ref'));
        self::assertSame(2, $view['group']['count'] ?? null);
    }

    #[Test]
    public function ac2OneThatMayNotBeOpenedIsLeftOutAndCounted(): void
    {
        FakeResourceSpace::$resourceRows = [self::row(1), self::row(2)];
        foreach ([2, 3, 99, false, null] as $access) {
            FakeResourceSpace::$access = $access;
            $view = self::view();
            self::assertSame([[], 2], [$view['items'] ?? null, $view['left_out'] ?? null]);
        }
        $html = self::html();
        self::assertStringContainsString('2 not shown, because you may not open them.', $html);
        self::assertStringNotContainsString('type="checkbox"', $html);
        self::assertStringNotContainsString('<form', $html);
        FakeResourceSpace::$access = 1;
        self::assertStringNotContainsString('not shown', self::html());
    }

    #[Test]
    public function ac2WhatIsShownOfEach(): void
    {
        $findings = '[{"category":"location","where":"file","item":"52.1234"},'
            . '{"category":"location","where":"manifest","item":"secret value"}]';
        FakeResourceSpace::$resourceRows = [self::row(38, $findings)];
        FakeResourceSpace::$titles = [38 => 'A <title>'];
        $html = self::html();

        $state = c2pa_check_review_state(self::row(38, $findings));
        self::assertNotNull($state);
        self::assertStringContainsString(
            '<input type="checkbox" name="ticked[]" value="38-' . c2pa_check_review_token($state) . '">',
            $html
        );
        self::assertDoesNotMatchRegularExpression('/<input type="checkbox"[^>]*checked/', $html);
        self::assertStringContainsString('<img src="/rs/filestore/thm.jpg" alt="" loading="lazy">', $html);
        self::assertSame([[38, false, 'thm', false, 'jpg']], FakeResourceSpace::$paths);
        self::assertStringContainsString('<a href="/rs/pages/view.php?ref=38" target="_blank">38</a>', $html);
        self::assertStringContainsString('A &lt;title&gt;', $html);
        self::assertStringContainsString(
            'GPS location: in the file metadata, in the Content Credentials</',
            $html
        );
        self::assertStringNotContainsString('52.1234', $html);
        self::assertStringNotContainsString('secret', $html);
    }

    #[Test]
    public function ac2WithoutAPreviewItSaysSo(): void
    {
        FakeResourceSpace::$resourceRows = [self::row(38, self::LOCATION, ['has_image' => '0'])];
        $html = self::html();
        self::assertStringContainsString('No preview', $html);
        self::assertStringNotContainsString('<img', $html);
        self::assertSame([], FakeResourceSpace::$paths);
        self::assertStringContainsString('type="checkbox"', $html);
    }

    #[Test]
    public function ac2OneThatCannotBeMarkedHasNoBox(): void
    {
        FakeResourceSpace::$resourceRows = [
            self::row(1, '', ['status' => 'error', 'pstatus' => 'error', 'file_sha256' => null]),
        ];
        $id = c2pa_check_review_group(['places' => [], 'verdict' => 'error', 'map' => false])['id'];
        $view = c2pa_check_review_many_group(null, 'general', $id, 0);
        self::assertIsArray($view);
        self::assertNull($view['items'][0]['token']);
        $html = c2pa_check_render_review_many(
            $view,
            ['collection' => null, 'after' => 0, 'mode' => 'off'],
            self::URLS,
            '',
            self::lang()
        );
        self::assertStringContainsString('view.php?ref=1"', $html);
        self::assertStringNotContainsString('type="checkbox"', $html);
        self::assertStringNotContainsString('<form', $html);
    }

    #[Test]
    public function ac4OneThatChangesWhileThePageIsMadeHasNoBox(): void
    {
        FakeResourceSpace::$resourceRows = [self::row(38)];
        $shown = ['ref' => 38, 'verdict' => 'valid', 'places' => ['location' => ['file']], 'map' => false];
        self::assertNotNull(c2pa_check_review_many_items([$shown])[0]['token']);
        $earlier = [['places' => ['contact' => ['file']]], ['verdict' => 'invalid'], ['map' => true]];
        foreach ($earlier as $other) {
            self::assertNull(c2pa_check_review_many_items([$other + $shown])[0]['token'], (string) json_encode($other));
        }
    }

    #[Test]
    public function ac2TheFormAndItsPlace(): void
    {
        FakeResourceSpace::$resourceRows = array_map(self::row(...), range(1, 101));
        FakeResourceSpace::$collections = [7 => ['name' => 'x', 'readable' => true]];
        $html = self::html(0, 'off', 7);
        self::assertStringContainsString('<form method="post" action="' . self::URLS['page'] . '">'
            . '<input type="hidden" name="CSRFToken" value="fake">', $html);
        foreach (['action' => 'mark', 'group' => self::id(), 'after' => '0', 'collection' => '7'] as $name => $value) {
            $field = '<input type="hidden" name="' . $name . '" value="' . $value . '">';
            self::assertStringContainsString($field, $html);
        }
        self::assertStringContainsString('Showing 100 of 101.', $html);
        self::assertStringContainsString(
            '<a href="' . self::URLS['page'] . '?collection=7&amp;group=' . self::id() . '&amp;after=100">Next 100</a>',
            $html
        );
        self::assertStringContainsString('Tick all on this page', $html);
        self::assertStringContainsString('value="Mark the ticked resources as reviewed"', $html);
        self::assertStringNotContainsString('name="collection"', self::html());
    }

    #[Test]
    public function ac2WhatMarkingDoesUnderTheDownloadSetting(): void
    {
        FakeResourceSpace::$resourceRows = [self::row(1)];
        $says = 'After this, users can download these originals as they are, with the data in them.';
        $modes = ['block' => true, 'clean' => true, 'clean_sign' => true, 'warn' => false, 'off' => false];
        foreach ($modes as $mode => $is) {
            self::assertSame($is, str_contains(self::html(0, $mode), $says), $mode);
        }
        FakeResourceSpace::$resourceRows = [self::row(1, '[{"category":"rights","where":"file","item":"x"}]')];
        $id = c2pa_check_review_group(['places' => ['rights' => ['file']], 'verdict' => 'valid', 'map' => false])['id'];
        $view = c2pa_check_review_many_group(null, 'general', $id, 0);
        self::assertIsArray($view);
        $html = c2pa_check_render_review_many(
            $view,
            ['collection' => null, 'after' => 0, 'mode' => 'block'],
            self::URLS,
            '',
            self::lang()
        );
        self::assertStringNotContainsString($says, $html);
    }

    #[Test]
    public function ac1AGroupIsOpenedFromTheList(): void
    {
        $invalid = ['status' => 'invalid', 'pstatus' => 'error'];
        FakeResourceSpace::$resourceRows = [self::row(1), self::row(2, '', $invalid)];
        $groups = c2pa_check_review_many_groups(7, 'general');
        $html = c2pa_check_render_review_groups($groups, self::lang(), self::URLS['page'] . '?collection=7&group=');
        self::assertStringContainsString(
            '<a href="' . self::URLS['page'] . '?collection=7&amp;group=' . self::id() . '">GPS location</a>',
            $html
        );
        self::assertMatchesRegularExpression('/<a href="[^"]+group=[0-9a-f]{16}">Do not verify<\/a>/', $html);
    }

    // --- AC5, AC6 ---

    #[Test]
    public function ac5AGroupThatIsNotThere(): void
    {
        FakeResourceSpace::$resourceRows = [self::row(1)];
        foreach (['', 'x', '0000000000000000', strtoupper(self::id()), self::id() . ' '] as $id) {
            self::assertNull(c2pa_check_review_many_group(null, 'general', $id, 0), $id);
        }
    }

    #[Test]
    public function ac6WhatCannotBeRead(): void
    {
        FakeResourceSpace::$resourceRows = [self::row(1)];
        foreach (['FROM c2pa_check_review', 'FROM resource ', 'has_image'] as $query) {
            FakeResourceSpace::$queryThrowsFor = $query;
            self::assertFalse(c2pa_check_review_many_group(null, 'general', self::id(), 0), $query);
        }
        FakeResourceSpace::$queryThrowsFor = null;
        FakeResourceSpace::$accessThrows = true;
        self::assertFalse(c2pa_check_review_many_group(null, 'general', self::id(), 0));
    }

    // --- AC3 to AC7: where one goes after the form, and what is said there ---

    #[Test]
    public function ac3BackToTheSamePlaceWithTheResult(): void
    {
        $post = ['collection' => '7', 'group' => self::id(), 'after' => '100'];
        $done = ['outcome' => 'done', 'at' => '2026-12-15 12:34:56', 'marked' => 2, 'refused' => [40, 41]];
        $place = 'collection=7&group=' . self::id() . '&after=100';
        self::assertSame(
            $place . '&at=2026-12-15+12%3A34%3A56&marked=2&refused=40%2C41',
            c2pa_check_review_many_query($post, $done)
        );
        self::assertSame($place, c2pa_check_review_many_query($post));
        unset($post['collection']);
        $post['after'] = '0';
        $place = 'group=' . self::id();
        self::assertSame($place . '&refused=40%2C41', c2pa_check_review_many_query($post, ['marked' => 0] + $done));
        foreach (['nothing', 'failed'] as $outcome) {
            $result = ['outcome' => $outcome, 'at' => '', 'marked' => 0, 'refused' => []];
            self::assertSame($place . '&result=' . $outcome, c2pa_check_review_many_query($post, $result));
        }
        $result = ['outcome' => 'undone', 'at' => '2026-12-15 12:34:56', 'marked' => 2, 'refused' => []];
        self::assertSame($place . '&undone=2', c2pa_check_review_many_query($post, $result));
    }

    #[Test]
    public function ac5APlaceThatIsNotOneIsRefused(): void
    {
        $post = ['group' => self::id(), 'after' => '0'];
        self::assertSame('group=' . self::id(), c2pa_check_review_many_query($post));
        $bad = ['group' => ['', 'x', self::id() . "\n", null, [self::id()]],
            'after' => ['', '-1', 'x', '01', null, ['0']],
            'collection' => ['', '0', 'x', '7&x=1', ['7']]];
        foreach ($bad as $name => $values) {
            foreach ($values as $value) {
                self::assertNull(c2pa_check_review_many_query([$name => $value] + $post), $name . json_encode($value));
            }
        }
    }

    /** @param array<string, mixed> $get */
    private static function message(array $get, int $there = 0): string
    {
        FakeResourceSpace::$reviewRows = array_fill(0, $there, ['resource' => '1']);
        return c2pa_check_render_review_many_message(
            c2pa_check_review_many_message($get, '5'),
            ['group' => self::id(), 'after' => '0'],
            self::URLS['page'],
            '<input type="hidden" name="CSRFToken" value="fake">',
            self::lang()
        );
    }

    #[Test]
    public function ac3AC7TheMarksOfThisGoAndTheButtonToUndoThem(): void
    {
        $html = self::message(['at' => '2026-12-15 12:34:56', 'marked' => '40'], 40);
        self::assertStringContainsString('40 marked as reviewed.', $html);
        self::assertStringContainsString('value="Take these marks away"', $html);
        $fields = ['action' => 'undo', 'at' => '2026-12-15 12:34:56', 'marked' => '40', 'group' => self::id()];
        foreach ($fields as $n => $v) {
            self::assertStringContainsString('<input type="hidden" name="' . $n . '" value="' . $v . '">', $html);
        }
        self::assertSame(
            ['i', 5, 's', '2026-12-15 12:34:56', 'i', 40],
            FakeResourceSpace::$queries[0]['parameters']
        );
        // a colleague has marked one of them again since
        $html = self::message(['at' => '2026-12-15 12:34:56', 'marked' => '40'], 39);
        self::assertStringContainsString('39 marked as reviewed.', $html);
        self::assertStringContainsString('<input type="hidden" name="marked" value="40">', $html);
        // an address that says so is not enough: the marks have to be there
        self::assertSame('', self::message(['at' => '2026-12-15 12:34:56', 'marked' => '40'], 0));
        self::assertSame('', self::message(['at' => 'x', 'marked' => '40'], 40));
        self::assertSame('', self::message([], 40));
    }

    #[Test]
    public function ac4TheRefusedOnesAreNamed(): void
    {
        $html = self::message(['refused' => '40,41']);
        self::assertStringContainsString(
            '2 not marked, because they have changed since the page was shown: 40, 41',
            $html
        );
        self::assertStringNotContainsString('Take these marks away', $html);
        $many = implode(',', range(1, 101));
        foreach (['', 'x', '40,', '40,x', '<b>', ['40'], '0', $many] as $bad) {
            self::assertSame('', self::message(['refused' => $bad]), (string) json_encode($bad));
        }
    }

    #[Test]
    public function ac5ac6ac7TheOtherMessages(): void
    {
        self::assertStringContainsString('Nothing was ticked.', self::message(['result' => 'nothing']));
        self::assertStringContainsString('Sorry &lt;error&gt;', self::message(['result' => 'failed']));
        self::assertStringContainsString('2 marks taken away.', self::message(['undone' => '2']));
        self::assertSame('', self::message(['result' => 'x', 'undone' => '-1']));
        self::assertSame('', self::message(['result' => ['failed'], 'undone' => ['2']]));
    }

    #[Test]
    public function ac6TheMessageWithoutTheDatabase(): void
    {
        FakeResourceSpace::$queryThrowsFor = 'c2pa_check_review';
        self::assertSame('', self::message(['at' => '2026-12-15 12:34:56', 'marked' => '40'], 40));
    }

    // --- AC11 ---

    #[Test]
    public function ac11TheApprovedWording(): void
    {
        $texts = [
            'en' => [
                'tick_all' => 'Tick all on this page',
                'mark' => 'Mark the ticked resources as reviewed',
                'download' => 'After this, users can download these originals as they are, with the data in them.',
                'marked' => '%n marked as reviewed.',
                'refused' => '%n not marked, because they have changed since the page was shown:',
                'nothing' => 'Nothing was ticked.',
                'undo' => 'Take these marks away',
            ],
            'nl' => [
                'tick_all' => 'Alles op deze pagina aanvinken',
                'mark' => 'Aangevinkte bronnen markeren als beoordeeld',
                'download' => 'Daarna kunnen gebruikers deze originelen downloaden zoals ze zijn,'
                    . ' met de gegevens erin.',
                'marked' => '%n gemarkeerd als beoordeeld.',
                'refused' => '%n niet gemarkeerd, omdat ze zijn gewijzigd sinds u de pagina opende:',
                'nothing' => 'Er was niets aangevinkt.',
                'undo' => 'Deze markeringen weghalen',
            ],
        ];
        foreach ($texts as $language => $strings) {
            $lang = self::lang($language);
            foreach ($strings as $key => $text) {
                self::assertSame($text, $lang['c2pa_check_many_' . $key] ?? null);
            }
        }
    }

    #[Test]
    public function ac11TheSameKeysInBothLanguages(): void
    {
        $keys = static fn (string $language): array => array_values(array_filter(
            array_keys(self::lang($language)),
            static fn (string $key): bool => str_starts_with($key, 'c2pa_check_many_')
        ));
        self::assertSame($keys('en'), $keys('nl'));
        self::assertCount(15, $keys('en'));
    }
}
