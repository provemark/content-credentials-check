<?php

declare(strict_types=1);

namespace C2paCheck\Tests\Unit;

use C2paCheck\Tests\Unit\Fixtures\FakeResourceSpace;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

/**
 * SPEC-034: who may read and who may review, with ResourceSpace's functions
 * replaced by fakes. The real pages are tested by
 * tests/integration/permissions.sh.
 */
#[Group('SPEC-034')]
#[RunTestsInSeparateProcesses]
final class PermissionsTest extends TestCase
{
    private const PLUGIN = __DIR__ . '/../../plugin/c2pa_check';
    private const SHA = 'aaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaa';
    private const LOOKALIKES = ['c2pa', 'C2PA_REPORT', 'c2pa_reports', 'c2pa_report ', 'C2PA_REVIEW', 'A', ''];

    protected function setUp(): void
    {
        require_once __DIR__ . '/fixtures/resourcespace/FakeResourceSpace.php';
        require_once __DIR__ . '/fixtures/resourcespace/fakes.php';
        require_once self::PLUGIN . '/include/permissions.php';
        require_once self::PLUGIN . '/hooks/view.php';
        require_once self::PLUGIN . '/hooks/all.php';
        require_once self::PLUGIN . '/include/search.php';
        require_once self::PLUGIN . '/include/review.php';
        FakeResourceSpace::reset('');
        $GLOBALS['lang'] = self::lang();
        $GLOBALS['ref'] = '38';
        $GLOBALS['k'] = '';
        $GLOBALS['baseurl_short'] = '/rs/';
        defined('ACTIONGROUP_ADVANCED') || define('ACTIONGROUP_ADVANCED', 6);
        $_GET = [];
    }

    /** @return array<string, string> */
    private static function lang(string $language = 'en'): array
    {
        $lang = [];
        require self::PLUGIN . '/languages/' . $language . '.php';
        /** @var array<string, string> $lang */
        return $lang;
    }

    /** @param list<string> $permissions */
    private static function panel(array $permissions, bool $marked = true): string
    {
        FakeResourceSpace::reset('');
        FakeResourceSpace::$permissions = $permissions;
        FakeResourceSpace::$selectRows = [['status' => 'valid', 'format' => 'jpeg', 'failure_codes' => '[]',
            'error' => null, 'file_sha256' => self::SHA, 'verifier_version' => '0.13.0',
            'verified_at' => '2026-12-11 12:00:00', 'signer_organization' => 'Test Signer Org']];
        FakeResourceSpace::$privacyRows = [['status' => 'done',
            'findings' => '[{"category":"location","where":"file","item":"x"}]']];
        FakeResourceSpace::$resourceRows = [['geo_lat' => null, 'geo_long' => null, 'file_extension' => 'jpg']];
        FakeResourceSpace::$reviewRows = !$marked ? [] : [['resource' => '38', 'file_sha256' => self::SHA,
            'places' => 'location:file', 'map_copied' => '0', 'verdict' => 'valid', 'reviewed_by' => '5',
            'reviewed_at' => '2026-12-11 12:34:56', 'fullname' => 'Test User', 'username' => 'test',
            'together' => '1']];
        ob_start();
        try {
            HookC2pa_checkViewCustompanels();
        } finally {
            $html = (string) ob_get_clean();
        }
        return $html;
    }

    // --- the two functions ---

    #[Test]
    public function ac2ac3WhoMayReadAndWhoMayReview(): void
    {
        $cases = [[['a'], true, true], [['c2pa_review'], true, true], [['c2pa_report'], true, false],
            [['c2pa_report', 'c2pa_review'], true, true], [['s', 'g', 'v', 't'], false, false], [[], false, false]];
        foreach ($cases as [$permissions, $read, $review]) {
            FakeResourceSpace::$permissions = $permissions;
            self::assertSame($read, c2pa_check_may_read(), implode(',', $permissions));
            self::assertSame($review, c2pa_check_may_review(), implode(',', $permissions));
        }
    }

    #[Test]
    public function ac4WhatOnlyLooksLikeOneGivesNothing(): void
    {
        FakeResourceSpace::$permissions = self::LOOKALIKES;
        self::assertFalse(c2pa_check_may_read());
        self::assertFalse(c2pa_check_may_review());
    }

    #[Test]
    public function ac4AShareLinkGivesNothingOfItsMaker(): void
    {
        FakeResourceSpace::$permissions = ['a', 'c2pa_report', 'c2pa_review'];
        foreach (['abc', '0', ['x'], 1] as $key) {
            $GLOBALS['k'] = $key;
            self::assertFalse(c2pa_check_may_read(), var_export($key, true));
            self::assertFalse(c2pa_check_may_review(), var_export($key, true));
        }
        unset($GLOBALS['k']);
        self::assertTrue(c2pa_check_may_read());
    }

    /** No page decides this by itself, so that none can forget the two permissions. */
    #[Test]
    public function permissionAIsAskedForInTheseFilesOnly(): void
    {
        $found = [];
        $files = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator(self::PLUGIN));
        foreach ($files as $file) {
            self::assertInstanceOf(\SplFileInfo::class, $file);
            $path = substr($file->getPathname(), strlen(self::PLUGIN) + 1);
            if ($file->getExtension() !== 'php' || str_starts_with($path, 'vendor/')) {
                continue;
            }
            $count = substr_count((string) file_get_contents($file->getPathname()), 'checkperm(');
            if ($count > 0) {
                $found[$path] = $count;
            }
        }
        ksort($found);
        self::assertSame([
            'hooks/view.php' => 1,    // the link to the setup page
            'include/guard.php' => 1, // AC5: the exception to the download setting
            'include/permissions.php' => 3,
            'include/trust_data.php' => 1, // SPEC-035 AC3: adding and removing a trust list
            'pages/setup.php' => 1,
        ], $found);
    }

    // --- AC2: the panel ---

    #[Test]
    public function ac2AReaderSeesWhatWasFoundAndNoButton(): void
    {
        foreach ([true, false] as $marked) {
            $html = self::panel(['c2pa_report'], $marked);

            self::assertStringContainsString('data-c2pa-admin', $html);
            self::assertStringContainsString(self::SHA, $html);
            self::assertStringContainsString('Test Signer Org', $html);
            self::assertStringContainsString('data-category="location"', $html);
            self::assertSame($marked, str_contains($html, 'Reviewed by Test User on 2026-12-11 12:34:56.'));
            self::assertStringNotContainsString('<form', $html);
            self::assertStringNotContainsString('CSRFToken', $html);
            self::assertStringNotContainsString('setup.php', $html);
            self::assertStringContainsString('data-c2pa-download-line', $html); // and no link in it
            self::assertStringNotContainsString('<a href=""', $html);
        }
    }

    #[Test]
    public function ac2WithoutAMarkAReaderSeesNoEmptyPart(): void
    {
        $html = self::panel(['c2pa_report'], false);

        self::assertStringContainsString('data-category="location"', $html);
        self::assertStringNotContainsString('c2pa-check-review', $html);
    }

    #[Test]
    public function amendment1EveryoneReadsWhoMaySeeIt(): void
    {
        $reader = 'Shown only to those with permission for it. Kinds of data and where they are; no values.';
        foreach (['a', 'c2pa_report', 'c2pa_review'] as $permission) {
            self::assertStringContainsString($reader, self::panel([$permission]), $permission);
            self::assertStringNotContainsString('administrators only', self::panel([$permission]), $permission);
        }
    }

    // --- AC3: reviewing ---

    #[Test]
    public function ac3AReviewerHasTheButtons(): void
    {
        $html = self::panel(['c2pa_review']);
        self::assertStringContainsString('Reviewed by Test User on 2026-12-11 12:34:56.', $html);
        self::assertStringContainsString('value="remove"', $html);
        self::assertStringContainsString('pages/values.php', $html);
        self::assertStringContainsString('Shown only to those with permission for it.', $html);
        self::assertStringNotContainsString('setup.php', $html);
        self::assertStringContainsString('value="mark"', self::panel(['c2pa_review'], false));

        // the values only with full access to the resource (SPEC-023)
        FakeResourceSpace::$access = 1;
        self::assertFalse(c2pa_check_full_access(38));
    }

    /** What the forms ask for, as if sent without the page. */
    #[Test]
    public function ac3ac4TheRequestsBehindTheButtons(): void
    {
        require_once self::PLUGIN . '/include/review_data.php';
        require_once self::PLUGIN . '/include/review_many_data.php';
        require_once self::PLUGIN . '/include/values_data.php';
        $row = ['ref' => '38', 'status' => 'valid', 'file_sha256' => self::SHA, 'pstatus' => 'done',
            'findings' => '[{"category":"location","where":"file","item":"x"}]', 'geo_lat' => null,
            'geo_long' => null];
        $state = c2pa_check_review_state($row);
        self::assertNotNull($state);
        $token = c2pa_check_review_token($state);
        $requests = [
            'mark' => static fn (): mixed => c2pa_check_review_post(
                true,
                'POST',
                ['ref' => '38', 'action' => 'mark', 'shown' => $token],
                '5'
            ),
            'remove' => static fn (): mixed => c2pa_check_review_post(
                true,
                'POST',
                ['ref' => '38', 'action' => 'remove', 'shown' => $token],
                '5'
            ),
            'together' => static fn (): mixed => c2pa_check_review_many_post(
                true,
                'POST',
                ['action' => 'mark', 'ticked' => ['38-' . $token]],
                '5'
            ),
            'undo' => static fn (): mixed => c2pa_check_review_many_post(
                true,
                'POST',
                ['action' => 'undo', 'at' => '2026-12-15 12:34:56', 'marked' => '3'],
                '5'
            ),
            'values' => static fn (): mixed => c2pa_check_values_request(true, 'POST', ['ref' => '38']),
        ];
        foreach ($requests as $name => $request) {
            $cases = [[['a'], true], [['c2pa_review'], true], [['c2pa_report'], false], [['s', 'v'], false],
                [self::LOOKALIKES, false]];
            foreach ($cases as [$permissions, $may]) {
                FakeResourceSpace::reset('');
                FakeResourceSpace::$permissions = $permissions;
                FakeResourceSpace::$resourceRows = [$row];
                $result = $request();
                self::assertSame($may, $result !== null, $name . ': ' . implode(',', $permissions));
                self::assertSame($may, FakeResourceSpace::$queries !== [], $name . ': no query without it');
            }
            FakeResourceSpace::$permissions = ['a', 'c2pa_review'];
            $GLOBALS['k'] = 'abc';
            self::assertNull($request(), $name . ': through a share link');
            $GLOBALS['k'] = '';
        }
    }

    // --- AC5: downloads ---

    #[Test]
    public function ac5OnlyAnAdministratorIsExceptedFromTheDownloadSetting(): void
    {
        require_once self::PLUGIN . '/include/guard.php';
        foreach (['block', 'clean', 'clean_sign'] as $mode) {
            $GLOBALS['c2pa_check_guard'] = $mode;
            foreach ([['a', false], ['c2pa_report', true], ['c2pa_review', true], ['s', true]] as [$one, $blocks]) {
                FakeResourceSpace::$permissions = [$one];
                self::assertSame($blocks, c2pa_check_guard_blocks(), $mode . ' ' . $one);
            }
        }
    }

    #[Test]
    public function ac5TheWarningIsTheOneOfAnyUser(): void
    {
        $GLOBALS['c2pa_check_guard'] = 'warn';
        $warning = static function (string $permission): string {
            self::panel([$permission], false);
            ob_start();
            HookC2pa_checkViewRenderbeforerecorddownload();
            return (string) ob_get_clean();
        };
        $user = $warning('s');
        self::assertStringContainsString('This file may contain personal data.', $user);
        self::assertSame($user, $warning('c2pa_report'));
        self::assertSame($user, $warning('c2pa_review'));
        self::assertNotSame($user, $warning('a'));
    }

    #[Test]
    public function ac9AnAdministratorKeepsTheButtons(): void
    {
        $html = self::panel(['a']);
        self::assertStringContainsString('value="remove"', $html);
        self::assertStringContainsString('pages/values.php', $html);
        self::assertStringContainsString('value="mark"', self::panel(['a'], false));
    }

    #[Test]
    public function ac4WithoutEitherNothingIsReadOrShown(): void
    {
        foreach ([[], ['s', 'g'], self::LOOKALIKES] as $permissions) {
            $html = self::panel($permissions);
            foreach (['data-c2pa-admin', 'data-category', 'Reviewed by', 'Test Signer Org'] as $text) {
                self::assertStringNotContainsString($text, $html);
            }
            $sql = implode("\n", array_column(FakeResourceSpace::$queries, 'sql'));
            self::assertStringNotContainsString('c2pa_check_privacy', $sql);
            self::assertStringNotContainsString('c2pa_check_review', $sql);
            self::assertStringNotContainsString('signer_name', $sql);
        }
    }

    #[Test]
    public function ac4ThroughAShareLinkNothingIsShown(): void
    {
        $GLOBALS['k'] = 'abc';
        self::assertSame('', self::panel(['c2pa_report']));
        self::assertNull(HookC2pa_checkAllRender_actions_add_collection_option(true, [], ['ref' => 12], []));
        self::assertFalse(c2pa_check_search_allowed());
    }

    // --- AC2: the menu and the searches ---

    #[Test]
    public function ac2TheMenuOfACollectionAndTheSearches(): void
    {
        foreach ([['c2pa_report', true], ['c2pa_review', true], ['a', true], ['s', false]] as [$permission, $may]) {
            FakeResourceSpace::$permissions = [$permission];
            self::assertSame($may, c2pa_check_search_allowed(), $permission);
            $menu = HookC2pa_checkAllRender_actions_add_collection_option(true, [], ['ref' => 12], []);
            self::assertSame($may, $menu !== null, $permission);
        }
    }

    #[Test]
    public function ac4TheApiGetsNoAnswer(): void
    {
        FakeResourceSpace::$permissions = ['c2pa_report'];
        define('API_CALL', true);
        self::assertFalse(c2pa_check_search_allowed());
    }

    // --- AC1: the page with a group's permissions ---

    private static function groupPage(string ...$permissions): string
    {
        require_once self::PLUGIN . '/hooks/admin_group_permissions.php';
        $GLOBALS['permissions'] = $permissions;
        ob_start();
        try {
            HookC2pa_checkAdmin_group_permissionsAdditionalperms();
        } finally {
            $html = (string) ob_get_clean();
        }
        return $html;
    }

    #[Test]
    public function ac1TheTwoUnderAHeading(): void
    {
        self::assertSame(
            '<tr class="ListviewTitleStyle"><th colspan="3" class="permheader">Content Credentials and personal data'
                . '</th></tr>'
                . '[c2pa_report|Can read the reports on personal data, also about resources that they may not open'
                . ' (numbers and kinds, never values)|normal|open]'
                . '[c2pa_review|Can also review resources and see the values in the files they have full access to'
                . '|normal|open]',
            self::groupPage('s', 'g')
        );
    }

    #[Test]
    public function ac1WithAdministratorsRightsBothAreFixed(): void
    {
        self::assertSame(2, substr_count(self::groupPage('s', 'a'), '|normal|fixed]'));
    }

    // --- AC7: the way to it ---

    #[Test]
    public function ac7TheLinkInTheMenuOfWhoMayRead(): void
    {
        require_once self::PLUGIN . '/hooks/user_home.php';
        $menu = static function (string ...$permissions): string {
            FakeResourceSpace::$permissions = array_values($permissions);
            ob_start();
            HookC2pa_checkUser_homeUser_home_additional_links();
            return (string) ob_get_clean();
        };
        $link = '<li data-c2pa-menu><a href="/rs/plugins/c2pa_check/pages/report.php"'
            . ' onClick="return CentralSpaceLoad(this,true);"><i aria-hidden="true" class="icon-shield-check"></i>'
            . '<br />Content Credentials report</a></li>';
        foreach (['a', 'c2pa_report', 'c2pa_review'] as $permission) {
            self::assertSame($link, $menu($permission), $permission);
        }
        self::assertSame('', $menu());
        self::assertSame('', $menu('s', 'v', 't'));
        self::assertSame('', $menu(...self::LOOKALIKES));
        $GLOBALS['lang'] = self::lang('nl');
        self::assertStringContainsString('<br />Content Credentials-rapport</a>', $menu('c2pa_report'));
    }

    // --- AC10 ---

    #[Test]
    public function ac10TheWordingInDutch(): void
    {
        $GLOBALS['lang'] = self::lang('nl');
        $html = self::groupPage();
        foreach (
            ['>Content Credentials en persoonsgegevens<',
                '|Kan de rapporten over persoonsgegevens lezen, ook over bronnen die men niet mag openen (nummers en'
                    . ' soorten, nooit waarden)|',
                '|Kan ook bronnen beoordelen en de waarden zien in bestanden waartoe men volledige toegang heeft|',
            ] as $text
        ) {
            self::assertStringContainsString($text, $html);
        }
        self::assertStringContainsString(
            'Alleen zichtbaar voor wie er het recht toe heeft. Soorten gegevens en waar ze staan; geen waarden.',
            self::panel(['c2pa_report'])
        );
    }
}
