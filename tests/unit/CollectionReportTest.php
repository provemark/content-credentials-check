<?php

declare(strict_types=1);

namespace C2paCheck\Tests\Unit;

use C2paCheck\Tests\Unit\Fixtures\FakeResourceSpace;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

/**
 * SPEC-020 step 1 at unit level: the report of one collection. The real page
 * is tested by tests/integration/collection-report.sh.
 */
#[Group('SPEC-020')]
#[RunTestsInSeparateProcesses]
final class CollectionReportTest extends TestCase
{
    private const PLUGIN = __DIR__ . '/../../plugin/c2pa_check';
    private const IN_COLLECTION = 'r.ref IN (SELECT resource FROM collection_resource WHERE collection = ?)';

    protected function setUp(): void
    {
        require_once __DIR__ . '/fixtures/resourcespace/FakeResourceSpace.php';
        require_once __DIR__ . '/fixtures/resourcespace/fakes.php';
        require_once self::PLUGIN . '/include/report.php';
        require_once self::PLUGIN . '/include/report_data.php';
        FakeResourceSpace::reset('');
        $GLOBALS['resource_deletion_state'] = 3;
    }

    /** @return array<string, string> */
    private static function lang(string $language = 'en'): array
    {
        $lang = [];
        require self::PLUGIN . '/languages/' . $language . '.php';
        /** @var array<string, string> $lang */
        return $lang;
    }

    #[Test]
    public function ac1TheQueriesAreLimitedToTheCollection(): void
    {
        c2pa_check_report_rows_page(4, 1000, 12);
        c2pa_check_report_scope(12);

        [$rows, $scope] = FakeResourceSpace::$queries;
        self::assertStringContainsString(' AND ' . self::IN_COLLECTION, $rows['sql']);
        self::assertSame(['i', 3, 'i', 12, 'i', 4, 'i', 1000], $rows['parameters']);
        self::assertStringEndsWith(' AND ' . self::IN_COLLECTION, $scope['sql']);
        self::assertSame(['i', 3, 'i', 12], $scope['parameters']);
    }

    #[Test]
    public function ac1AlsoWithoutAStateForDeletedResources(): void
    {
        unset($GLOBALS['resource_deletion_state']);
        c2pa_check_report_scope(12);

        self::assertStringEndsWith(
            ' WHERE r.ref > 0 AND ' . self::IN_COLLECTION,
            FakeResourceSpace::$queries[0]['sql']
        );
        self::assertSame(['i', 12], FakeResourceSpace::$queries[0]['parameters']);
    }

    #[Test]
    public function ac2WithoutACollectionTheQueriesAreAsTheyWere(): void
    {
        c2pa_check_report_rows_page(4, 1000);
        c2pa_check_report_scope();

        self::assertCount(2, FakeResourceSpace::$queries);
        foreach (FakeResourceSpace::$queries as $query) {
            self::assertStringNotContainsString('collection', $query['sql']);
        }
    }

    #[Test]
    public function ac3TheLinksKeepTheCollection(): void
    {
        $html = c2pa_check_report_rows(
            [],
            self::lang(),
            1000,
            '/v?ref=',
            '/r?format=csv&collection=12',
            0,
            'high',
            '/r?collection=12'
        );
        self::assertStringContainsString('href="/r?format=csv&amp;collection=12&amp;level=high"', $html);
        self::assertStringContainsString('href="/r?collection=12"', $html);
        self::assertStringContainsString('href="/r?collection=12&amp;level=medium"', $html);
        self::assertStringContainsString('href="/r?collection=12&amp;level=low"', $html);

        $html = c2pa_check_report_rows([], self::lang(), 1000, '/v?ref=', '/c', 0, null, '/r');
        self::assertStringContainsString('href="/r?level=high"', $html, 'AC2: as it was');
    }

    #[Test]
    public function ac3TheNameOfTheCsvHasTheNumber(): void
    {
        self::assertSame('c2pa-check-report.csv', c2pa_check_report_csv_name(null));
        self::assertSame('c2pa-check-report-collection-12.csv', c2pa_check_report_csv_name(12));
    }

    #[Test]
    public function ac4ACollectionThatMayBeOpened(): void
    {
        FakeResourceSpace::$collections = [12 => ['name' => 'Test set', 'readable' => true]];

        self::assertSame(['ref' => 12, 'name' => 'Test set'], c2pa_check_report_collection('12'));
    }

    #[Test]
    public function ac10TheNameIsTheOneResourceSpaceShows(): void
    {
        FakeResourceSpace::$collections = [
            1 => ['name' => 'Default Collection', 'readable' => true],
            12 => ['name' => '<b>"x"</b> &amp; \'y\'', 'readable' => true],
        ];

        self::assertSame(['ref' => 1, 'name' => 'Standard collectie'], c2pa_check_report_collection('1'));
        // the heading escapes it, so here it is text and not HTML
        self::assertSame(['ref' => 12, 'name' => '<b>"x"</b> &amp; \'y\''], c2pa_check_report_collection('12'));
    }

    #[Test]
    public function ac4AnythingElseIsNoCollection(): void
    {
        FakeResourceSpace::$collections = [
            1 => ['name' => 'One', 'readable' => true],
            13 => ['name' => 'Not mine', 'readable' => false],
            14 => ['name' => null, 'readable' => true],
        ];
        $values = ['', '0', '-1', '+1', '01', '1.0', '1e0', ' 1', "1\n", '1abc', 'abc', '0x1', '99999999999', '13',
            '15', null, 1, ['1'], true];
        foreach ($values as $value) {
            self::assertNull(c2pa_check_report_collection($value), var_export($value, true));
        }
        self::assertSame(['ref' => 14, 'name' => ''], c2pa_check_report_collection('14'));
    }

    #[Test]
    public function ac4AFailingQueryIsNoCollection(): void
    {
        FakeResourceSpace::$collections = [12 => ['name' => 'Test set', 'readable' => true]];
        FakeResourceSpace::$queryThrows = true;
        $GLOBALS['use_error_exception'] = 'before';

        self::assertNull(c2pa_check_report_collection('12'));
        self::assertSame('before', $GLOBALS['use_error_exception']);
    }

    /** @return array{in_scope: int, checked: int, not_checked: int, without_file: int} */
    private static function scope(int $inScope, int $notChecked): array
    {
        return ['in_scope' => $inScope, 'checked' => $inScope - $notChecked, 'not_checked' => $notChecked,
            'without_file' => 0];
    }

    /** @param array{in_scope: int, checked: int, not_checked: int, without_file: int}|null $scope */
    private static function heading(?array $scope, string $name = 'Test set', string $language = 'en'): string
    {
        return c2pa_check_report_collection_heading(
            ['ref' => 12, 'name' => $name],
            $scope,
            self::lang($language),
            '/r?a=1&b="'
        );
    }

    #[Test]
    public function ac5ResourcesNotYetChecked(): void
    {
        $texts = [
            'en' => [
                1 => '1 resource in this collection has not been checked yet. This report says nothing about it.',
                7 => '7 resources in this collection have not been checked yet. This report says nothing about them.',
            ],
            'nl' => [
                1 => '1 bron in deze collectie is nog niet gecontroleerd. Dit rapport zegt daar niets over.',
                7 => '7 bronnen in deze collectie zijn nog niet gecontroleerd. Dit rapport zegt daar niets over.',
            ],
        ];
        foreach ($texts as $language => $byNumber) {
            foreach ($byNumber as $number => $text) {
                $html = self::heading(self::scope(9, $number), language: $language);
                self::assertStringContainsString('data-c2pa-collection-not-checked="' . $number . '">' . $text, $html);
            }
        }
        self::assertStringNotContainsString('not-checked', self::heading(self::scope(9, 0)));
        self::assertStringNotContainsString('not-checked', self::heading(null));
    }

    #[Test]
    public function ac6AnEmptyCollectionSaysSo(): void
    {
        $texts = [
            'en' => 'This collection holds no resources itself.',
            'nl' => 'Deze collectie bevat zelf geen bronnen.',
        ];
        foreach ($texts as $language => $text) {
            self::assertStringContainsString($text, self::heading(self::scope(0, 0), language: $language));
            self::assertStringNotContainsString($text, self::heading(self::scope(1, 0), language: $language));
            self::assertStringNotContainsString($text, self::heading(null, language: $language));
        }
    }

    #[Test]
    public function ac10TheNameIsOnlyText(): void
    {
        $html = self::heading(self::scope(1, 0), '<b>"x"</b> &amp; \'y\'');
        self::assertStringContainsString(
            '<bdi>&lt;b&gt;&quot;x&quot;&lt;/b&gt; &amp;amp; &#039;y&#039;</bdi> (12)',
            $html
        );
        self::assertStringContainsString('Collection: ', $html);
        self::assertStringContainsString('<a href="/r?a=1&amp;b=&quot;">Report of the whole library</a>', $html);
        $html = self::heading(self::scope(1, 0), language: 'nl');
        self::assertStringContainsString('Collectie: ', $html);
        self::assertStringContainsString('>Rapport van de hele bibliotheek</a>', $html);
    }

    #[Test]
    public function ac4TheSentence(): void
    {
        $texts = [
            'en' => 'This collection does not exist, or you may not open it.',
            'nl' => 'Deze collectie bestaat niet, of u mag deze niet openen.',
        ];
        foreach ($texts as $language => $text) {
            self::assertSame($text, self::lang($language)['c2pa_check_collection_unavailable'] ?? null);
        }
    }

    // --- step 2: the menu with a collection's actions ---

    /**
     * @param array<array-key, mixed> $options
     * @return array<array-key, mixed>|null
     */
    private static function menu(array $options, mixed $collection): ?array
    {
        require_once self::PLUGIN . '/hooks/all.php';
        $GLOBALS['lang'] = self::lang();
        $GLOBALS['baseurl_short'] = '/rs/';
        defined('ACTIONGROUP_ADVANCED') || define('ACTIONGROUP_ADVANCED', 6);
        return HookC2pa_checkAllRender_actions_add_collection_option(true, $options, $collection, []);
    }

    private const OWN = [['value' => 'a', 'label' => 'A'], ['value' => 'b', 'label' => 'B']];
    private const ITEM = [
        'value' => 'c2pa_check_report',
        'label' => 'Content Credentials report',
        'data_attr' => ['url' => '/rs/plugins/c2pa_check/pages/report.php?collection=12'],
        'category' => 6,
    ];

    #[Test]
    public function ac7AnAdministratorFindsTheItem(): void
    {
        FakeResourceSpace::$permissions = ['a'];
        $GLOBALS['k'] = '';
        unset($GLOBALS['hook_return_value']);

        self::assertSame([...self::OWN, self::ITEM], self::menu(self::OWN, ['ref' => '12']));
        self::assertSame([self::ITEM], self::menu([], ['ref' => 12]));
    }

    #[Test]
    public function ac7WhatAnotherPluginAddedStays(): void
    {
        FakeResourceSpace::$permissions = ['a'];
        $GLOBALS['hook_return_value'] = [...self::OWN, ['value' => 'other', 'label' => 'Other']];

        self::assertSame(
            [...$GLOBALS['hook_return_value'], self::ITEM],
            self::menu(self::OWN, ['ref' => '12'])
        );
    }

    #[Test]
    public function ac7OthersDoNotFindItAndNoQueryRuns(): void
    {
        unset($GLOBALS['hook_return_value']);
        $GLOBALS['k'] = '';
        self::assertNull(self::menu(self::OWN, ['ref' => '12']), 'not an administrator');

        FakeResourceSpace::$permissions = ['a'];
        $GLOBALS['k'] = 'abc';
        self::assertNull(self::menu(self::OWN, ['ref' => '12']), 'a share link');
        $GLOBALS['k'] = '';
        $refs = ['', '0', '-1', 'x', '12x', ['12'], null];
        $none = [[], null, false, '', ...array_map(static fn (mixed $ref): array => ['ref' => $ref], $refs)];
        foreach ($none as $collection) {
            self::assertNull(self::menu(self::OWN, $collection), var_export($collection, true));
        }
        self::assertSame([], FakeResourceSpace::$queries);
        self::assertSame([], FakeResourceSpace::$otherQueries);
    }
}
