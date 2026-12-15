<?php

declare(strict_types=1);

namespace C2paCheck\Tests\Unit;

use C2paCheck\Tests\Unit\Fixtures\FakeResourceSpace;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

/**
 * SPEC-033 step 2: the resources to review in groups with the same kinds of
 * data. The real page is tested by tests/integration/review-many-groups.sh.
 */
#[Group('SPEC-033')]
#[RunTestsInSeparateProcesses]
final class ReviewManyGroupsTest extends TestCase
{
    private const PLUGIN = __DIR__ . '/../../plugin/c2pa_check';

    protected function setUp(): void
    {
        require_once __DIR__ . '/fixtures/resourcespace/FakeResourceSpace.php';
        require_once __DIR__ . '/fixtures/resourcespace/fakes.php';
        require_once self::PLUGIN . '/include/review_many.php';
        require_once self::PLUGIN . '/include/review_many_data.php';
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

    /**
     * @param list<array{string, string}> $found  category and place
     * @return array<string, string|null>
     */
    private static function row(int $ref, array $found, string $status = 'valid', bool $map = false): array
    {
        $findings = array_map(
            static fn (array $f): array => ['category' => $f[0], 'where' => $f[1], 'item' => 'x'],
            $found
        );
        return ['ref' => (string) $ref, 'status' => $status, 'pstatus' => 'done',
            'findings' => (string) json_encode($findings), 'geo_lat' => $map ? '52.1' : null,
            'geo_long' => $map ? '4.3' : null, 'verified_at' => '2026-12-10 12:00:00',
            'file_sha256' => str_repeat('a', 64)];
    }

    /**
     * The groups of $rows as "kinds|verdict|map|level" => number, in their order.
     *
     * @param list<array<string, string|null>> $rows
     * @return array<string, int>|null
     */
    private static function numbers(array $rows, string $profile = 'general'): ?array
    {
        FakeResourceSpace::$resourceRows = $rows;
        $groups = c2pa_check_review_many_groups(null, $profile);
        if ($groups === null) {
            return null;
        }
        $found = [];
        foreach ($groups as $g) {
            $key = implode('+', $g['kinds']) . '|' . $g['verdict'] . '|' . ($g['map'] ? 'map' : '') . '|' . $g['level'];
            self::assertArrayNotHasKey($key, $found, 'a group is listed once');
            $found[$key] = $g['count'];
        }
        return $found;
    }

    // --- AC1 ---

    #[Test]
    public function ac1TheSameKindsAreOneGroupWhereverTheyAre(): void
    {
        self::assertSame(['location+person_name|||high' => 3], self::numbers([
            self::row(1, [['location', 'file'], ['person_name', 'file']]),
            self::row(2, [['person_name', 'manifest'], ['location', 'file']]),
            self::row(3, [['location', 'manifest'], ['person_name', 'ingredient_manifest'], ['location', 'file']]),
        ]));
    }

    #[Test]
    public function ac1AVerdictIsNamedOnlyWhenItIsAReasonToReview(): void
    {
        $location = [['location', 'file']];
        $rows = [];
        foreach (['valid', 'none', 'unsupported', 'trusted', 'invalid', 'expired', 'error'] as $i => $status) {
            $rows[] = self::row($i + 1, $location, $status);
        }
        $rows[] = self::row(8, [], 'invalid');
        $rows[] = self::row(9, [], 'valid'); // nothing to review
        self::assertSame(
            ['location|||high' => 4, 'location|error||high' => 1, 'location|expired||high' => 1,
                'location|invalid||high' => 1, '|invalid||' => 1],
            self::numbers($rows)
        );
    }

    #[Test]
    public function ac1TheCopiedMapPositionMakesAnotherGroup(): void
    {
        self::assertSame(['location||map|high' => 2, 'location|||high' => 1], self::numbers([
            self::row(1, [['location', 'file']], 'valid', true),
            self::row(2, [['location', 'file']]),
            self::row(3, [['location', 'file']], 'valid', true),
        ]));
    }

    #[Test]
    public function ac1HighFirstThenTheLargest(): void
    {
        $rows = [];
        $ref = 0;
        foreach (['rights' => 5, 'device_serial' => 3, 'location' => 1, 'place' => 4, 'contact' => 2] as $kind => $n) {
            for ($i = 0; $i < $n; $i++) {
                $rows[] = self::row(++$ref, [[$kind, 'file']]);
            }
        }
        for ($i = 0; $i < 9; $i++) {
            $rows[] = self::row(++$ref, [], 'expired');
        }
        self::assertSame(
            ['contact|||high' => 2, 'location|||high' => 1, 'place|||medium' => 4, 'device_serial|||medium' => 3,
                'rights|||low' => 5, '|expired||' => 9],
            self::numbers($rows)
        );
    }

    #[Test]
    public function ac1TheLevelOfTheChosenProfile(): void
    {
        $rows = [self::row(1, [['device_serial', 'file']])];
        self::assertSame(['device_serial|||medium' => 1], self::numbers($rows));
        self::assertSame(['device_serial|||high' => 1], self::numbers($rows, 'source'));
    }

    #[Test]
    public function ac1AReviewedResourceIsInNoGroupAndOneWhoseMarkNoLongerCountsIs(): void
    {
        $mark = ['file_sha256' => str_repeat('a', 64), 'places' => 'location:file', 'map_copied' => '0',
            'verdict' => 'valid', 'reviewed_at' => '2026-12-11 12:34:56'];
        FakeResourceSpace::$reviewRows = [['resource' => '1'] + $mark, ['resource' => '2', 'places' => ''] + $mark];
        $location = [['location', 'file']];
        self::assertSame(
            ['location|||high' => 2],
            self::numbers([self::row(1, $location), self::row(2, $location), self::row(3, $location)])
        );
    }

    #[Test]
    public function ac1TheIdIsOfTheGroupAndNamesNothing(): void
    {
        $item = ['places' => ['location' => ['file']], 'verdict' => 'valid', 'map' => false];
        $ids = [c2pa_check_review_group($item)['id']];
        self::assertMatchesRegularExpression('/\A[0-9a-f]{16}\z/', $ids[0]);
        self::assertSame($ids[0], c2pa_check_review_group(['verdict' => 'none'] + $item)['id']);
        self::assertSame($ids[0], c2pa_check_review_group(['places' => ['location' => ['manifest']]] + $item)['id']);
        $ids[] = c2pa_check_review_group(['verdict' => 'invalid'] + $item)['id'];
        $ids[] = c2pa_check_review_group(['map' => true] + $item)['id'];
        $ids[] = c2pa_check_review_group(['places' => ['place' => ['file']]] + $item)['id'];
        self::assertCount(4, array_unique($ids));
    }

    #[Test]
    public function ac1ThePage(): void
    {
        FakeResourceSpace::$resourceRows = [
            self::row(1, [['location', 'file'], ['person_name', 'file']], 'valid', true),
            self::row(2, [], 'invalid'),
            self::row(3, [], 'invalid'),
        ];
        $groups = c2pa_check_review_many_groups(null, 'general');
        $html = c2pa_check_render_review_groups($groups, self::lang(), '/p?group=');

        self::assertStringContainsString('<strong data-count="many-total">3</strong>', $html);
        $ids = array_column($groups ?? [], 'id');
        self::assertStringContainsString('data-kinds="location+person_name" data-verdict="" data-map="yes">'
            . '<td><span class="c2pa-check-level" data-c2pa-level="high">High</span></td>'
            . '<td><a href="/p?group=' . $ids[0] . '">GPS location<br>Name of a person</a></td><td></td>'
            . '<td>yes</td><td>1</td></tr>', $html);
        self::assertStringContainsString('data-kinds="" data-verdict="invalid" data-map="no">'
            . '<td></td><td></td><td><a href="/p?group=' . $ids[1] . '">Do not verify</a></td>'
            . '<td>no</td><td>2</td></tr>', $html);
    }

    #[Test]
    public function ac1NothingToReview(): void
    {
        $html = c2pa_check_render_review_groups([], self::lang(), '/p?group=');
        self::assertStringContainsString('data-count="many-total">0<', $html);
        self::assertStringContainsString('No resource needs attention.', $html);
        self::assertStringNotContainsString('<table', $html);
    }

    // --- AC6 ---

    #[Test]
    public function ac6WhatCannotBeReadIsSaidAndNothingIsOffered(): void
    {
        $rows = [self::row(1, [['location', 'file']])];
        foreach (['FROM c2pa_check_review', 'FROM resource '] as $query) {
            FakeResourceSpace::$queryThrowsFor = $query;
            self::assertNull(self::numbers($rows), $query);
        }
        $html = c2pa_check_render_review_groups(null, self::lang(), '/p?group=');
        self::assertStringContainsString('data-c2pa-many="unreadable"', $html);
        self::assertStringContainsString('The stored results could not be read.', $html);
        self::assertStringNotContainsString('many-total', $html);
        self::assertStringNotContainsString('<table', $html);
    }

    // --- AC11 ---

    #[Test]
    public function ac11TheApprovedWording(): void
    {
        $texts = [
            'en' => ['Review together', 'Resources with the same kinds of data, at most 100 at a time.'
                . ' Look at each before you tick it.'],
            'nl' => ['Samen beoordelen', 'Bronnen met dezelfde soorten gegevens, hoogstens 100 tegelijk.'
                . ' Bekijk elke bron voordat u die aanvinkt.'],
        ];
        foreach ($texts as $language => [$title, $note]) {
            $lang = self::lang($language);
            self::assertSame($title, $lang['c2pa_check_many_title'] ?? null);
            self::assertSame($note, $lang['c2pa_check_many_note'] ?? null);
        }
    }
}
