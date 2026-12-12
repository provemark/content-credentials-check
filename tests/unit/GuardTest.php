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
            ['c2pa_check_profile' => $profile, 'c2pa_check_unchanged' => $unchanged, 'c2pa_check_guard' => $guard];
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
                ['Off', 'Warn', 'Block']],
            'nl' => ['nl', 'Downloads van niet-beoordeelde bestanden met persoonsgegevens van niveau Hoog',
                ['Uit', 'Waarschuwen', 'Blokkeren']],
        ];
    }

    /** @param list<string> $options */
    #[Test]
    #[DataProvider('wording')]
    public function ac1TheFormHasTheChoice(string $language, string $label, array $options): void
    {
        $lang = self::lang($language);
        foreach (['off', 'warn', 'block'] as $chosen) {
            $html = c2pa_check_render_profile('general', $lang, '/a', '', false, false, false, $chosen);
            self::assertStringContainsString('<label for="c2pa_check_guard">' . $label . '</label>', $html);
            self::assertStringContainsString(
                '<select class="stdwidth" id="c2pa_check_guard" name="c2pa_check_guard">',
                $html
            );
            foreach (['off', 'warn', 'block'] as $i => $value) {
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
}
