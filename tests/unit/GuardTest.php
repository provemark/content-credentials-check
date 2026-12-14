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
 * SPEC-026 step 2 at unit level: the setting, which files are to review,
 * and the warning on the resource page. The real page is tested by
 * tests/integration/download-guard.sh.
 */
#[Group('SPEC-026')]
#[RunTestsInSeparateProcesses]
final class GuardTest extends TestCase
{
    private const PLUGIN = __DIR__ . '/../../plugin/c2pa_check';
    private const SHA = 'cdcdcdcdcdcdcdcdcdcdcdcdcdcdcdcdcdcdcdcdcdcdcdcdcdcdcdcdcdcdcdcd';

    protected function setUp(): void
    {
        require_once __DIR__ . '/fixtures/resourcespace/FakeResourceSpace.php';
        require_once __DIR__ . '/fixtures/resourcespace/fakes.php';
        require_once self::PLUGIN . '/hooks/all.php';
        require_once self::PLUGIN . '/hooks/view.php';
        require_once self::PLUGIN . '/include/levels.php';
        require_once self::PLUGIN . '/include/setup_page.php';
        require_once self::PLUGIN . '/include/guard.php';
        FakeResourceSpace::reset('');
        $GLOBALS['lang'] = self::lang('en');
        $GLOBALS['ref'] = '38';
        $GLOBALS['k'] = '';
        $GLOBALS['c2pa_check_guard'] = 'warn';
        $GLOBALS['c2pa_check_profile'] = 'general';
        FakeResourceSpace::$selectRows = [['status' => 'valid', 'file_sha256' => self::SHA]];
        FakeResourceSpace::$privacyRows = [self::privacy('location')];
        FakeResourceSpace::$resourceRows = [['geo_lat' => null, 'geo_long' => null, 'file_extension' => 'jpg']];
        FakeResourceSpace::$reviewRows = [];
    }

    /** @return array<string, string> */
    private static function lang(string $language): array
    {
        $lang = [];
        require self::PLUGIN . '/languages/' . $language . '.php';
        return c2pa_check_lang_strings($lang);
    }

    /** @return array<string, string> a privacy row with these categories, in the file */
    private static function privacy(string ...$categories): array
    {
        $findings = array_map(
            static fn (string $category): array => ['category' => $category, 'where' => 'file', 'item' => 'x'],
            $categories
        );
        return ['status' => 'done', 'findings' => (string) json_encode($findings)];
    }

    /** @return array<string, string> a mark as SPEC-022 stores it for location in the file */
    private static function mark(string $sha = self::SHA): array
    {
        return [
            'file_sha256' => $sha, 'places' => 'location:file', 'map_copied' => '0', 'verdict' => 'valid',
            'reviewed_at' => '2026-12-12 10:00:00', 'fullname' => 'Admin (fictitious)', 'username' => 'admin',
        ];
    }

    /** What the hook puts on the resource page. */
    private static function page(): string
    {
        ob_start();
        try {
            HookC2pa_checkViewRenderbeforerecorddownload();
        } finally {
            $html = (string) ob_get_clean();
        }
        return $html;
    }

    // --- AC1: the setting ---

    /** @return array<string, array{mixed, string}> */
    public static function settings(): array
    {
        return [
            'warn' => ['warn', 'warn'], 'block' => ['block', 'block'], 'off' => ['off', 'off'],
            'clean (SPEC-027)' => ['clean', 'clean'],
            'never saved' => [null, 'off'], 'empty' => ['', 'off'], 'other case' => ['Warn', 'off'],
            'a number' => [1, 'off'], 'true' => [true, 'off'], 'a list' => [['warn'], 'off'],
            'on' => ['on', 'off'],
        ];
    }

    #[Test]
    #[DataProvider('settings')]
    public function ac1AnythingElseIsOff(mixed $setting, string $mode): void
    {
        self::assertSame($mode, c2pa_check_guard_mode($setting));
    }

    #[Test]
    public function ac1EachSettingIsSavedWithTheOthersKept(): void
    {
        $set = static fn (string $profile, string $unchanged, string $guard): array =>
            ['c2pa_check_profile' => $profile, 'c2pa_check_unchanged' => $unchanged, 'c2pa_check_guard' => $guard,
                'c2pa_check_link' => 'off']; // SPEC-030
        $save = static fn (
            array $posted,
            mixed $guard = 'warn',
            string $method = 'POST',
            bool $active = true,
        ): ?array => c2pa_check_settings_to_save($active, $method, $posted, 'source', 'on', $guard);

        self::assertSame($set('source', 'on', 'block'), $save(['c2pa_check_guard' => 'block']));
        self::assertSame($set('source', 'on', 'off'), $save(['c2pa_check_guard' => 'off']));
        self::assertSame($set('general', 'on', 'warn'), $save(['c2pa_check_profile' => 'general']));
        self::assertSame($set('source', 'off', 'warn'), $save(['c2pa_check_unchanged' => 'off']));
        self::assertSame($set('source', 'off', 'off'), $save(['c2pa_check_unchanged' => 'off'], null));
        self::assertSame($set('source', 'off', 'off'), $save(['c2pa_check_unchanged' => 'off'], 'nonsense'));
        foreach (['', 'Warn', 'on', 1, ['warn'], null] as $value) {
            self::assertNull($save(['c2pa_check_guard' => $value]));
        }
        self::assertNull($save(['c2pa_check_guard' => 'block'], method: 'GET'));
        self::assertNull($save(['c2pa_check_guard' => 'block'], active: false));
    }

    /** @return array<string, array{string, string, list<string>}> */
    public static function wording(): array
    {
        return [
            'en' => ['en', 'Downloads of files with personal data of level High that have not been reviewed',
                ['Off', 'Warn', 'Block', 'Clean']],
            'nl' => ['nl', 'Downloads van niet-beoordeelde bestanden met persoonsgegevens van niveau Hoog',
                ['Uit', 'Waarschuwen', 'Blokkeren', 'Opschonen']],
        ];
    }

    /** @param list<string> $options */
    #[Test]
    #[DataProvider('wording')]
    public function ac1TheFormHasTheChoice(string $language, string $label, array $options): void
    {
        $lang = self::lang($language);
        foreach (['off', 'warn', 'block', 'clean'] as $chosen) { // clean: SPEC-027 AC1
            $html = c2pa_check_render_profile('general', $lang, '/a', '', false, false, false, $chosen);
            self::assertStringContainsString('<label for="c2pa_check_guard">' . $label . '</label>', $html);
            self::assertStringContainsString(
                '<select class="stdwidth" id="c2pa_check_guard" name="c2pa_check_guard">',
                $html
            );
            foreach (['off', 'warn', 'block', 'clean'] as $i => $value) {
                $selected = $value === $chosen ? ' selected' : '';
                self::assertStringContainsString(
                    '<option value="' . $value . '"' . $selected . '>' . $options[$i] . '</option>',
                    $html
                );
            }
            self::assertLessThan(strpos($html, 'type="submit"'), strpos($html, 'id="c2pa_check_guard"'));
        }
    }

    // --- AC2: off ---

    #[Test]
    public function ac2OffShowsNothingAndReadsNoTable(): void
    {
        foreach (['off', null, 'nonsense'] as $setting) {
            $GLOBALS['c2pa_check_guard'] = $setting;
            FakeResourceSpace::$permissions = ['a'];
            self::assertSame('', self::page());
        }
        self::assertSame([], FakeResourceSpace::$queries);
    }

    // --- AC3: warn ---

    #[Test]
    public function ac3TheResourceNumberAsPagesViewPhpHasIt(): void
    {
        $GLOBALS['ref'] = 38; // getval('ref', '', true)
        self::assertStringContainsString('data-c2pa-download-warning="to-review"', self::page());
        self::assertSame(['i', 38], FakeResourceSpace::$queries[0]['parameters']);
    }

    #[Test]
    public function ac3AUserReadsOnlyThatItMayHoldPersonalData(): void
    {
        $html = self::page();
        self::assertStringContainsString('data-c2pa-download-warning="to-review"', $html);
        self::assertStringContainsString(
            'This file may contain personal data. Check what is in it before you share it.',
            $html
        );
        self::assertStringNotContainsString('level High', $html);
        self::assertStringNotContainsString('location', $html);
    }

    #[Test]
    public function ac3AnAdministratorReadsThatItHasNotBeenReviewed(): void
    {
        FakeResourceSpace::$permissions = ['a'];
        self::assertStringContainsString(
            'This file contains personal data of level High and has not been reviewed.',
            self::page()
        );
    }

    #[Test]
    public function ac3AShareLinkIsNeverAnAdministrator(): void
    {
        FakeResourceSpace::$permissions = ['a']; // a share link has the permissions of whoever made it
        $GLOBALS['k'] = 'c2pa0abcde';
        $html = self::page();
        self::assertStringContainsString('This file may contain personal data.', $html);
        self::assertStringNotContainsString('has not been reviewed', $html);
    }

    #[Test]
    public function ac3TheDutchWording(): void
    {
        $GLOBALS['lang'] = self::lang('nl');
        self::assertStringContainsString(
            'Dit bestand kan persoonsgegevens bevatten. Kijk wat erin staat voordat u het deelt.',
            self::page()
        );
        FakeResourceSpace::$permissions = ['a'];
        self::assertStringContainsString(
            'Dit bestand bevat persoonsgegevens van niveau Hoog en is nog niet beoordeeld.',
            self::page()
        );
        FakeResourceSpace::$privacyRows = [];
        self::assertStringContainsString('Dit bestand is nog niet op persoonsgegevens gecontroleerd.', self::page());
    }

    #[Test]
    public function ac3BlockWarnsAsWellForNow(): void
    {
        $GLOBALS['c2pa_check_guard'] = 'block';
        self::assertStringContainsString('data-c2pa-download-warning="to-review"', self::page());
    }

    #[Test]
    public function ac3TheTextsAreEscaped(): void
    {
        $GLOBALS['lang'] = ['c2pa_check_guard_user' => '<b>x</b>'];
        self::assertStringContainsString('&lt;b&gt;x&lt;/b&gt;', self::page());
    }

    /** @return array<string, array{string, list<string>, string}> */
    public static function files(): array
    {
        return [
            'High, general' => ['general', ['location'], 'to_review'],
            'High among others' => ['general', ['rights', 'identity'], 'to_review'],
            'Medium, general' => ['general', ['device_serial', 'place'], 'clear'],
            'High in source' => ['source', ['device_serial'], 'to_review'],
            'Low' => ['source', ['rights'], 'clear'],
            'nothing' => ['general', [], 'clear'],
        ];
    }

    /** @param list<string> $categories */
    #[Test]
    #[DataProvider('files')]
    public function ac3OnlyLevelHighInTheChosenProfile(string $profile, array $categories, string $state): void
    {
        self::assertSame($state, c2pa_check_guard_state(
            self::privacy(...$categories),
            ['status' => 'valid', 'file_sha256' => self::SHA],
            ['geo_lat' => null, 'geo_long' => null],
            null,
            $profile
        ));
        $GLOBALS['c2pa_check_profile'] = $profile;
        FakeResourceSpace::$privacyRows = [self::privacy(...$categories)];
        self::assertSame($state === 'clear', self::page() === '');
    }

    // --- AC6: reviewed ---

    #[Test]
    public function ac6AMarkThatCountsClearsIt(): void
    {
        FakeResourceSpace::$reviewRows = [self::mark()];
        FakeResourceSpace::$permissions = ['a'];
        self::assertSame('', self::page());
    }

    #[Test]
    public function ac6AMarkThatNoLongerCountsDoesNot(): void
    {
        FakeResourceSpace::$reviewRows = [self::mark(str_repeat('ab', 32))]; // another file
        self::assertStringContainsString('data-c2pa-download-warning="to-review"', self::page());
        FakeResourceSpace::$reviewRows = [self::mark()];
        FakeResourceSpace::$privacyRows = [self::privacy('location', 'contact')]; // something new
        self::assertStringContainsString('data-c2pa-download-warning="to-review"', self::page());
    }

    #[Test]
    public function ac6WithoutTheSha256OfTheCheckedFileNoMarkCounts(): void
    {
        FakeResourceSpace::$reviewRows = [self::mark()];
        FakeResourceSpace::$selectRows = [['status' => 'valid', 'file_sha256' => null]];
        self::assertStringContainsString('data-c2pa-download-warning="to-review"', self::page());
    }

    // --- AC7, with warn: not known ---

    /** @return array<string, array{list<array<string, string|null>>}> */
    public static function notKnown(): array
    {
        return [
            'not checked' => [[]],
            'check failed' => [[['status' => 'error', 'findings' => null]]],
            'findings unreadable' => [[['status' => 'done', 'findings' => '{']]],
            'unknown status' => [[['status' => 'later', 'findings' => '[]']]],
        ];
    }

    /** @param list<array<string, string|null>> $privacyRows */
    #[Test]
    #[DataProvider('notKnown')]
    public function ac7NotKnownSaysNotChecked(array $privacyRows): void
    {
        FakeResourceSpace::$privacyRows = $privacyRows;
        $html = self::page();
        self::assertStringContainsString('data-c2pa-download-warning="not-checked"', $html);
        self::assertStringContainsString('This file has not been checked for personal data yet.', $html);
    }

    /** @return array<string, array{string}> */
    public static function tables(): array
    {
        return ['verification' => ['c2pa_check_verification'], 'privacy' => ['c2pa_check_privacy'],
            'review' => ['c2pa_check_review'], 'resource' => ['FROM resource ']];
    }

    #[Test]
    #[DataProvider('tables')]
    public function ac7ATableThatCannotBeReadSaysNotChecked(string $table): void
    {
        FakeResourceSpace::$queryThrowsFor = $table;
        $GLOBALS['use_error_exception'] = 'before';
        self::assertStringContainsString('data-c2pa-download-warning="not-checked"', self::page());
        self::assertSame('before', $GLOBALS['use_error_exception']);
        foreach (FakeResourceSpace::$queries as $query) {
            self::assertTrue($query['exceptionMode'], 'query errors throw instead of exit()');
        }
    }

    #[Test]
    public function ac7WithoutAResourceNumberNothingIsRead(): void
    {
        foreach (['', '0', 'x', null, 0, -1, '1.5', 1.5] as $ref) {
            $GLOBALS['ref'] = $ref;
            self::assertSame('', self::page());
        }
        self::assertSame([], FakeResourceSpace::$queries);
    }

    // --- AC4: block, one original ---

    /** pages/download.php's globals for the original of resource 38 */
    private static function download(): void
    {
        $GLOBALS['c2pa_check_guard'] = 'block';
        $GLOBALS['ref'] = 38; // getval('ref', '', true)
        $GLOBALS['size'] = '';
        $GLOBALS['alternative'] = -1;
        $GLOBALS['ext'] = 'jpg';
        $GLOBALS['noattach'] = false;
        $GLOBALS['userfiledownload'] = ''; // getval('userfile', '')
    }

    #[Test]
    public function ac4TheOriginalIsBlockedForAUser(): void
    {
        self::download();
        self::assertTrue(c2pa_check_guard_download_blocked($GLOBALS));
        $GLOBALS['noattach'] = true; // shown in the page
        self::assertTrue(c2pa_check_guard_download_blocked($GLOBALS));
        $GLOBALS['ref'] = '38';
        $GLOBALS['alternative'] = '-1';
        self::assertTrue(c2pa_check_guard_download_blocked($GLOBALS));
    }

    #[Test]
    public function ac4AndForAShareLinkThatAnAdministratorMade(): void
    {
        self::download();
        FakeResourceSpace::$permissions = ['a'];
        $GLOBALS['k'] = 'c2pa0abcde';
        self::assertTrue(c2pa_check_guard_download_blocked($GLOBALS));
    }

    #[Test]
    public function ac4AnAdministratorIsNeverBlocked(): void
    {
        self::download();
        FakeResourceSpace::$permissions = ['a'];
        self::assertFalse(c2pa_check_guard_download_blocked($GLOBALS));
        self::assertSame([], FakeResourceSpace::$queries);
    }

    /** @return array<string, array{array<string, mixed>}> */
    public static function notTheOriginal(): array
    {
        return [
            'a preview' => [['size' => 'pre']],
            'screen size' => [['size' => 'scr']],
            'an alternative file' => [['alternative' => 3]],
            'an alternative file, as text' => [['alternative' => '3']],
            'no resource' => [['ref' => 0]],
            'a resource that is not a number' => [['ref' => 'x']],
            'warn' => [['c2pa_check_guard' => 'warn']],
            'off' => [['c2pa_check_guard' => 'off']],
            // AC5: a zip an offline job made; download.php then holds the user's number in $ref
            'a file of the user, made by an offline job' => [['userfiledownload' => '38_Col1a2b3c.zip']],
        ];
    }

    /** @param array<string, mixed> $changed */
    #[Test]
    #[DataProvider('notTheOriginal')]
    public function ac4EverythingElseIsAsWithOff(array $changed): void
    {
        self::download();
        foreach ($changed as $name => $value) {
            $GLOBALS[$name] = $value;
        }
        self::assertFalse(c2pa_check_guard_download_blocked($GLOBALS));
        self::assertSame([], FakeResourceSpace::$queries);
    }

    #[Test]
    public function ac4AFileThatIsClearIsNotBlocked(): void
    {
        self::download();
        FakeResourceSpace::$reviewRows = [self::mark()];
        self::assertFalse(c2pa_check_guard_download_blocked($GLOBALS));
        FakeResourceSpace::$reviewRows = [];
        FakeResourceSpace::$privacyRows = [self::privacy('rights')];
        self::assertFalse(c2pa_check_guard_download_blocked($GLOBALS));
    }

    /** @return array<string, array{string, string}> */
    public static function blockedWording(): array
    {
        return [
            'en' => ['en', 'This file cannot be downloaded until an administrator has reviewed it.'],
            'nl' => ['nl', 'Dit bestand kan pas worden gedownload als een beheerder het heeft beoordeeld.'],
        ];
    }

    #[Test]
    #[DataProvider('blockedWording')]
    public function ac4ThePageSaysWhy(string $language, string $text): void
    {
        $html = c2pa_check_render_blocked(self::lang($language));
        self::assertStringStartsWith('<!DOCTYPE html>', $html);
        self::assertStringContainsString('<p>' . $text . '</p>', $html);
        self::assertStringContainsString('<title>' . $text . '</title>', $html);
        self::assertStringContainsString(
            '&lt;b&gt;',
            c2pa_check_render_blocked(['c2pa_check_guard_blocked' => '<b>'])
        );
    }

    // --- AC5: block, a collection ---

    /** What the hook gives process_collection_download() for resource 38. */
    private static function inCollection(string $size = '', mixed $exists = true): mixed
    {
        $GLOBALS['c2pa_check_guard'] = 'block';
        $function = 'HookC2pa_checkAllReplacedownloadfile';
        return $function(['ref' => '38', 'file_extension' => 'jpg'], $size, 'jpg', $exists);
    }

    #[Test]
    public function ac5TheOriginalIsLeftOutWithAPathThatIsNotThere(): void
    {
        $path = self::inCollection();
        self::assertIsString($path);
        self::assertFileDoesNotExist($path);
        self::assertNotSame($path, self::inCollection(), 'a path of its own each time');
    }

    #[Test]
    public function ac5AlsoWhenItTakesThePlaceOfASizeThatIsNotThere(): void
    {
        self::assertIsString(self::inCollection('scr', false));
    }

    #[Test]
    public function ac5EveryOtherFileIsAsWithOff(): void
    {
        self::assertNull(self::inCollection('scr', true));
        FakeResourceSpace::$reviewRows = [self::mark()];
        self::assertNull(self::inCollection());
        FakeResourceSpace::$reviewRows = [];
        FakeResourceSpace::$permissions = ['a'];
        self::assertNull(self::inCollection());
        $GLOBALS['c2pa_check_guard'] = 'warn';
        self::assertNull(HookC2pa_checkAllReplacedownloadfile(['ref' => '38'], '', 'jpg', true));
    }

    #[Test]
    public function ac5ASharedCollectionThatAnAdministratorMadeIsBlocked(): void
    {
        FakeResourceSpace::$permissions = ['a'];
        $GLOBALS['k'] = 'c2pa0abcde';
        self::assertIsString(self::inCollection());
    }

    #[Test]
    public function ac5AResourceThatIsNotANumberIsAsWithOff(): void
    {
        $GLOBALS['c2pa_check_guard'] = 'block';
        foreach ([null, 'x', [], ['ref' => 'x'], ['ref' => 0]] as $resource) {
            self::assertNull(HookC2pa_checkAllReplacedownloadfile($resource, '', 'jpg', true));
        }
        self::assertSame([], FakeResourceSpace::$queries);
    }

    /** @return array<string, string|null> a row of the collection's query: a resource with these categories */
    private static function member(string $ref, string ...$categories): array
    {
        return ['resource' => $ref, 'pstatus' => 'done', 'findings' => self::privacy(...$categories)['findings'],
            'status' => 'valid', 'file_sha256' => self::SHA, 'geo_lat' => null, 'geo_long' => null,
            'm_file_sha256' => null, 'm_places' => null, 'm_map_copied' => null, 'm_verdict' => null];
    }

    /**
     * The collection's download page for these resources ($result, as
     * do_search() gives them): what the hooks give back, and print.
     *
     * @param list<int> $refs
     * @return array{mixed, string}
     * @phpstan-impure
     */
    private static function collectionPage(array $refs = [1, 2, 3, 4]): array
    {
        $GLOBALS['c2pa_check_guard'] ??= 'block';
        $GLOBALS['collection'] = 12;
        $GLOBALS['result'] = array_map(static fn (int $ref): array => ['ref' => $ref, 'title' => 't'], $refs);
        ob_start();
        try {
            $result = HookC2pa_checkAllModifycollectiondownload();
            HookC2pa_checkAllCollectiondownloadmessage();
        } finally {
            $html = (string) ob_get_clean();
        }
        return [$result, $html];
    }

    /** @return list<array<string, string|null>> four resources: to review, clear, reviewed, not checked */
    private static function members(): array
    {
        $reviewed = ['m_file_sha256' => self::SHA, 'm_places' => 'location:file', 'm_map_copied' => '0',
            'm_verdict' => 'valid'];
        return [
            self::member('1', 'location'),
            self::member('2', 'rights'),
            array_replace(self::member('3', 'location'), $reviewed),
            array_replace(self::member('4'), ['pstatus' => null]),
        ];
    }

    #[Test]
    public function ac5TheFilesToReviewAreTakenOutAndThePageSaysHowMany(): void
    {
        $GLOBALS['c2pa_check_guard'] = 'block';
        FakeResourceSpace::$selectRows = self::members();
        [$result, $html] = self::collectionPage();
        self::assertSame([['ref' => 2, 'title' => 't'], ['ref' => 3, 'title' => 't']], $result);
        self::assertStringContainsString('data-c2pa-left-out="2"', $html);
        self::assertStringContainsString('Files left out until an administrator has reviewed them: 2.', $html);
        self::assertSame(['i', 12], FakeResourceSpace::$queries[0]['parameters']);
        self::assertTrue(FakeResourceSpace::$queries[0]['exceptionMode']);
        self::assertCount(1, FakeResourceSpace::$queries, 'one query for the whole collection');

        $GLOBALS['lang'] = self::lang('nl');
        self::assertStringContainsString(
            'Bestanden die worden weggelaten tot een beheerder ze heeft beoordeeld: 2.',
            self::collectionPage()[1]
        );
    }

    #[Test]
    public function ac5OnlyWhatTheVisitorMayDownloadIsCounted(): void
    {
        $GLOBALS['c2pa_check_guard'] = 'block';
        FakeResourceSpace::$selectRows = self::members();
        [$result, $html] = self::collectionPage([2, 4]); // 1 and 3 not in $result
        self::assertSame([['ref' => 2, 'title' => 't']], $result);
        self::assertStringContainsString('data-c2pa-left-out="1"', $html);
    }

    #[Test]
    public function ac5NoneLeftOutSaysNothing(): void
    {
        $GLOBALS['c2pa_check_guard'] = 'block';
        FakeResourceSpace::$selectRows = self::members();
        [$result, $html] = self::collectionPage([2, 3]);
        self::assertSame([['ref' => 2, 'title' => 't'], ['ref' => 3, 'title' => 't']], $result);
        self::assertSame('', $html);
    }

    #[Test]
    public function ac5NothingIsTakenOutWhenNotBlocking(): void
    {
        FakeResourceSpace::$selectRows = self::members();
        FakeResourceSpace::$permissions = ['a'];
        $GLOBALS['c2pa_check_guard'] = 'block';
        self::assertSame([null, ''], self::collectionPage());
        foreach (['warn', 'off'] as $mode) {
            $GLOBALS['c2pa_check_guard'] = $mode;
            FakeResourceSpace::$permissions = [];
            self::assertSame([null, ''], self::collectionPage());
        }
        self::assertSame([], FakeResourceSpace::$queries);
    }

    #[Test]
    public function ac5ACountOfAnEarlierCollectionIsNotShownAgain(): void
    {
        $GLOBALS['c2pa_check_guard'] = 'block';
        FakeResourceSpace::$selectRows = self::members();
        self::assertStringContainsString('data-c2pa-left-out="2"', self::collectionPage()[1]);
        FakeResourceSpace::$permissions = ['a']; // the next one, for an administrator
        self::assertSame([null, ''], self::collectionPage());
    }

    #[Test]
    public function ac5ASharedCollectionThatAnAdministratorMadeIsFiltered(): void
    {
        $GLOBALS['c2pa_check_guard'] = 'block';
        FakeResourceSpace::$selectRows = self::members();
        FakeResourceSpace::$permissions = ['a'];
        $GLOBALS['k'] = 'c2pa0abcde';
        self::assertStringContainsString('data-c2pa-left-out="2"', self::collectionPage()[1]);
    }

    #[Test]
    public function ac5AResultThatIsNotAListIsLeftAsItIs(): void
    {
        $GLOBALS['c2pa_check_guard'] = 'block';
        $GLOBALS['collection'] = 12;
        $GLOBALS['result'] = 'an error of the search';
        self::assertNull(HookC2pa_checkAllModifycollectiondownload());
        ob_start();
        HookC2pa_checkAllCollectiondownloadmessage();
        self::assertSame('', ob_get_clean());
    }

    #[Test]
    public function ac5WithoutACollectionNumberNothingIsRead(): void
    {
        $GLOBALS['c2pa_check_guard'] = 'block';
        foreach (['', 'x', 0, null] as $collection) {
            $GLOBALS['collection'] = $collection;
            $GLOBALS['result'] = [['ref' => 1]];
            self::assertNull(HookC2pa_checkAllModifycollectiondownload());
        }
        self::assertSame([], FakeResourceSpace::$queries);
    }

    #[Test]
    public function ac5AndAc7WhenTheStatesCannotBeReadEveryFileIsTakenOut(): void
    {
        $GLOBALS['c2pa_check_guard'] = 'block';
        FakeResourceSpace::$queryThrows = true;
        [$result, $html] = self::collectionPage();
        self::assertSame([], $result); // ResourceSpace then says that nothing can be downloaded
        self::assertStringContainsString('data-c2pa-left-out="4"', $html);
    }

    // --- AC7, with block: not known ---

    /** @param list<array<string, string|null>> $privacyRows */
    #[Test]
    #[DataProvider('notKnown')]
    public function ac7NotKnownIsBlocked(array $privacyRows): void
    {
        self::download();
        FakeResourceSpace::$privacyRows = $privacyRows;
        self::assertTrue(c2pa_check_guard_download_blocked($GLOBALS));
        self::assertIsString(self::inCollection());
    }

    #[Test]
    #[DataProvider('tables')]
    public function ac7ATableThatCannotBeReadBlocks(string $table): void
    {
        self::download();
        FakeResourceSpace::$queryThrowsFor = $table;
        self::assertTrue(c2pa_check_guard_download_blocked($GLOBALS));
        self::assertIsString(self::inCollection());
    }

    // --- AC8: nothing lasts ---

    #[Test]
    public function ac8BlockingChangesNoSetting(): void
    {
        $GLOBALS['exiftool_write'] = true;
        $GLOBALS['exiftool_remove_existing'] = true;
        $GLOBALS['exiftool_write_option'] = true;
        $GLOBALS['exiftool_no_process'] = ['pdf'];
        $GLOBALS['c2pa_check_unchanged'] = 'on';
        $before = [$GLOBALS['exiftool_write'], $GLOBALS['exiftool_remove_existing'],
            $GLOBALS['exiftool_write_option'], $GLOBALS['exiftool_no_process']];
        self::download();
        self::assertTrue(c2pa_check_guard_download_blocked($GLOBALS));
        self::assertIsString(self::inCollection());
        self::assertSame($before, [$GLOBALS['exiftool_write'], $GLOBALS['exiftool_remove_existing'],
            $GLOBALS['exiftool_write_option'], $GLOBALS['exiftool_no_process']]);
    }

    // --- AC9: what the administrator reads ---

    /** @return array<string, array{string, string, string}> */
    public static function texts(): array
    {
        return [
            'en' => ['en',
                'These ways to a file are not stopped: the file\'s address in the filestore, the API when '
                . '$hide_real_filepath is off, alternative files in a collection, IIIF, and other plugins. '
                . 'Only the web server can close the first.',
                'Files with intact Content Credentials are downloaded unchanged (see below). '
                . 'What follows applies to the other files.'],
            'nl' => ['nl',
                'Deze wegen naar een bestand worden niet tegengehouden: het adres van het bestand in de '
                . 'filestore, de API als $hide_real_filepath uit staat, alternatieve bestanden in een collectie, '
                . 'IIIF en andere plugins. Alleen de webserver kan de eerste afsluiten.',
                'Bestanden met geldige Content Credentials worden ongewijzigd gedownload (zie hieronder). '
                . 'Wat volgt geldt voor de andere bestanden.'],
        ];
    }

    #[Test]
    #[DataProvider('texts')]
    public function ac9WithWarnOrBlockTheSetupPageNamesTheWaysNotStopped(
        string $language,
        string $gaps,
        string $first
    ): void {
        $lang = self::lang($language);
        $line = '<p data-c2pa-guard-gaps>' . htmlspecialchars($gaps, ENT_QUOTES) . '</p>';
        foreach (['warn', 'block'] as $guard) {
            $html = c2pa_check_render_profile('general', $lang, '/a', '', false, false, false, $guard);
            self::assertStringContainsString($line, $html, $guard);
            self::assertLessThan(strpos($html, '<input type="submit"'), strpos($html, $line)); // with the choice
        }
        $html = c2pa_check_render_profile('general', $lang, '/a', '', false, false, false, 'off');
        self::assertStringNotContainsString('data-c2pa-guard-gaps', $html);
    }

    #[Test]
    #[DataProvider('texts')]
    public function ac9WithUnchangedDownloadsOnTheSectionSaysSoFirst(
        string $language,
        string $gaps,
        string $first
    ): void {
        $lang = self::lang($language);
        $title = '<h2>' . htmlspecialchars($lang['c2pa_check_downloads_title'], ENT_QUOTES) . '</h2>';
        $line = '<p data-c2pa-downloads-unchanged-first>' . htmlspecialchars($first, ENT_QUOTES) . '</p>';
        foreach ([['strip'], [], null] as $causes) {
            $html = c2pa_check_render_downloads($causes, $lang, true);
            self::assertStringContainsString($title . $line, $html, var_export($causes, true));
            self::assertStringNotContainsString(
                'data-c2pa-downloads-unchanged-first',
                c2pa_check_render_downloads($causes, $lang, false)
            );
            self::assertSame(
                c2pa_check_render_downloads($causes, $lang, false),
                c2pa_check_render_downloads($causes, $lang)
            );
        }
    }
}
