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
 * SPEC-024 step 2 at unit level: the link from the report and the title
 * above the results. The real pages are tested by tests/integration/search.sh.
 */
#[Group('SPEC-024')]
#[RunTestsInSeparateProcesses]
final class SearchPageTest extends TestCase
{
    private const PLUGIN = __DIR__ . '/../../plugin/c2pa_check';

    protected function setUp(): void
    {
        require_once __DIR__ . '/fixtures/resourcespace/FakeResourceSpace.php';
        require_once __DIR__ . '/fixtures/resourcespace/fakes.php';
        require_once self::PLUGIN . '/hooks/all.php';
        require_once self::PLUGIN . '/include/report.php';
        FakeResourceSpace::reset('');
        FakeResourceSpace::$permissions = ['a'];
        unset($GLOBALS['k']);
        $GLOBALS['lang'] = self::lang();
        $GLOBALS['search_title'] = 'as it was';
        $GLOBALS['search_url'] = '/pages/search.php?search=x&offset=0';
    }

    /** @return array<string, string> */
    private static function lang(string $language = 'en'): array
    {
        $lang = [];
        require self::PLUGIN . '/languages/' . $language . '.php';
        /** @var array<string, string> $lang */
        return $lang;
    }

    // --- AC5: the link ---

    private static function report(?string $only, string $searchUrl, string $language = 'en'): string
    {
        return c2pa_check_report_rows(
            [],
            self::lang($language),
            10,
            '/v?ref=',
            '/r?format=csv',
            0,
            $only,
            '/r',
            null,
            $searchUrl
        );
    }

    #[Test]
    public function ac5TheLinkGoesToTheSearchOfTheChosenLevel(): void
    {
        foreach (['high', 'medium', 'low'] as $level) {
            self::assertStringContainsString(
                '<p><a href="/rs/pages/search.php?search=%21c2pa' . $level . '">Show in ResourceSpace</a> '
                . 'Archived resources, and others that a normal search leaves out, are not shown.</p>',
                self::report($level, '/rs/pages/search.php?search=')
            );
        }
    }

    #[Test]
    public function ac5InDutch(): void
    {
        self::assertStringContainsString(
            '">Tonen in ResourceSpace</a> Gearchiveerde bronnen, en andere die een gewone zoekopdracht overslaat, '
            . 'worden niet getoond.</p>',
            self::report('high', '/s?search=', 'nl')
        );
    }

    #[Test]
    public function ac5WithoutALevelThereIsNoLink(): void
    {
        self::assertStringNotContainsString('Show in ResourceSpace', self::report(null, '/s?search='));
    }

    #[Test]
    public function ac5InTheReportOfACollectionThereIsNoLink(): void
    {
        self::assertStringNotContainsString('Show in ResourceSpace', self::report('high', ''));
    }

    #[Test]
    public function ac5TheAddressIsEscaped(): void
    {
        self::assertStringContainsString(
            'href="/&quot;&gt;?a&amp;search=%21c2pahigh"',
            self::report('high', '/">?a&search=')
        );
    }

    // --- AC6: the title ---

    private static function title(mixed $search): mixed
    {
        $GLOBALS['search'] = $search;
        HookC2pa_checkAllAddspecialsearchtitle();
        return $GLOBALS['search_title'];
    }

    private static function text(mixed $search): string
    {
        $title = self::title($search);
        self::assertIsString($title);
        return html_entity_decode(strip_tags($title), ENT_QUOTES);
    }

    /** @return array<string, array{string, string, string}> */
    public static function titles(): array
    {
        return [
            'high' => ['!c2pahigh', 'Personal data: High', 'Persoonsgegevens: Hoog'],
            'medium' => ['!c2pamedium', 'Personal data: Medium', 'Persoonsgegevens: Middel'],
            'low' => ['!c2palow', 'Personal data: Low', 'Persoonsgegevens: Laag'],
            'a kind' => ['!c2pakind:location', 'Personal data: GPS location', 'Persoonsgegevens: GPS-locatie'],
            'invalid' => ['!c2painvalid', 'Content Credentials: Do not verify', 'Content Credentials: Kloppen niet'],
            'expired' => [
                '!c2paexpired', 'Content Credentials: Certificate expired', 'Content Credentials: Certificaat verlopen',
            ],
            'a space first' => [' !c2pahigh', 'Personal data: High', 'Persoonsgegevens: Hoog'],
            'with the comma of the search page' => ['!c2pahigh, boat', 'Personal data: High', 'Persoonsgegevens: Hoog'],
            'with words' => ['!c2pahigh boat', 'Personal data: High', 'Persoonsgegevens: Hoog'],
        ];
    }

    #[Test]
    #[DataProvider('titles')]
    public function ac6TheTitleSaysWhatWasSearchedFor(string $search, string $english, string $dutch): void
    {
        self::assertSame($english, trim(self::text($search)));
        $GLOBALS['lang'] = self::lang('nl');
        self::assertSame($dutch, trim(self::text($search)));
    }

    #[Test]
    public function ac6EveryKindHasATitle(): void
    {
        foreach (C2PA_CHECK_REPORT_CATEGORIES as $kind) {
            $GLOBALS['search_title'] = '';
            self::assertSame(
                'Personal data: ' . self::lang()['c2pa_check_category_' . $kind],
                trim(self::text('!c2pakind:' . $kind))
            );
        }
    }

    #[Test]
    public function ac6ItLooksLikeATitleOfResourceSpace(): void
    {
        self::assertSame(
            '<div class="BreadcrumbsBox BreadcrumbsBoxSlim BreadcrumbsBoxTheme"><div class="SearchBreadcrumbs">'
            . '<a href="/pages/search.php?search=x&amp;offset=0" onClick="return CentralSpaceLoad(this,true);">'
            . 'Personal data: High</a></div></div> ',
            self::title('!c2pahigh')
        );
    }

    #[Test]
    public function ac6WhatIsShownIsEscaped(): void
    {
        $GLOBALS['lang'] = ['c2pa_check_search_personal' => '<b>: %s', 'c2pa_check_level_high' => '"<i>'];
        $GLOBALS['search_url'] = '/"><script>';

        $title = self::title('!c2pahigh');
        self::assertIsString($title);
        self::assertStringContainsString('&lt;b&gt;: &quot;&lt;i&gt;</a>', $title);
        self::assertStringContainsString('href="/&quot;&gt;&lt;script&gt;"', $title);
    }

    /** @return array<string, array{mixed}> */
    public static function withoutTitle(): array
    {
        return ['unknown' => ['!c2pakind:locatoin'], 'capitals' => ['!C2PAHIGH'], 'words' => ['boat'],
            'another' => ['!last100'], 'empty' => [''], 'not text' => [null], 'a list' => [['!c2pahigh']]];
    }

    #[Test]
    #[DataProvider('withoutTitle')]
    public function ac6AnotherSearchKeepsItsTitle(mixed $search): void
    {
        self::assertSame('as it was', self::title($search));
    }

    #[Test]
    public function ac10NoTitleForSomeoneWhoFindsNothing(): void
    {
        FakeResourceSpace::$permissions = [];
        self::assertSame('as it was', self::title('!c2pahigh'));

        FakeResourceSpace::$permissions = ['a'];
        $GLOBALS['k'] = 'abcdef1234';
        $GLOBALS['search_title'] = 'of a share';
        self::assertSame('of a share', self::title('!c2pahigh'));
    }
}
