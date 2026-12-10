<?php

declare(strict_types=1);

namespace C2paCheck\Tests\Unit;

use C2paCheck\Tests\Unit\Fixtures\FakeResourceSpace;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\RunInSeparateProcess;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

/**
 * SPEC-019 step 3 at unit level: the chosen profile. Saving it through the
 * real setup page is tested by tests/integration/profile.sh.
 */
#[Group('SPEC-019')]
final class ProfileTest extends TestCase
{
    private const PLUGIN = __DIR__ . '/../../plugin/c2pa_check';

    protected function setUp(): void
    {
        require_once self::PLUGIN . '/include/levels.php';
        require_once self::PLUGIN . '/include/panel.php';
        require_once self::PLUGIN . '/include/setup_page.php';
    }

    /** @return array<string, string> */
    private static function lang(string $language): array
    {
        $lang = [];
        require self::PLUGIN . '/languages/' . $language . '.php';
        $lang['save'] = 'Save <b>';
        $lang['saved'] = 'Saved <b>';
        return c2pa_check_lang_strings($lang);
    }

    /** @return array<string, array{mixed, string}> */
    public static function settings(): array
    {
        return [
            'general' => ['general', 'general'],
            'source' => ['source', 'source'],
            'never saved' => [null, 'general'],
            'unknown' => ['strict', 'general'],
            'other case' => ['Source', 'general'],
            'number' => [1, 'general'],
            'list' => [['source'], 'general'],
        ];
    }

    #[Test]
    #[DataProvider('settings')]
    public function ac9TheSettingOrGeneral(mixed $setting, string $profile): void
    {
        self::assertSame($profile, c2pa_check_profile($setting));
    }

    #[Test]
    public function ac10OnlyAProfileFromAPostWhileActiveIsSaved(): void
    {
        self::assertSame('source', c2pa_check_profile_to_save(true, 'POST', 'source'));
        self::assertSame('general', c2pa_check_profile_to_save(true, 'POST', 'general'));
        foreach ([null, '', 'strict', 'Source', 1, ['source']] as $value) {
            self::assertNull(c2pa_check_profile_to_save(true, 'POST', $value));
        }
        self::assertNull(c2pa_check_profile_to_save(true, 'GET', 'source'));
        self::assertNull(c2pa_check_profile_to_save(true, null, 'source'));
        self::assertNull(c2pa_check_profile_to_save(false, 'POST', 'source'));
    }

    #[Test]
    public function ac9TheFormShowsTheChosenProfile(): void
    {
        $names = [
            'en' => ['Profile', 'General', 'Source protection'],
            'nl' => ['Profiel', 'Algemeen', 'Bronbescherming'],
        ];
        foreach ($names as $language => [$label, $general, $source]) {
            $lang = self::lang($language);
            $html = c2pa_check_render_profile('source', $lang, '/a?x=1&y="', '<input name="token">', false);
            self::assertStringContainsString('<form method="post" action="/a?x=1&amp;y=&quot;"', $html);
            self::assertStringContainsString('<input name="token">', $html);
            self::assertStringContainsString('>' . $label . '</label>', $html);
            self::assertStringContainsString('<option value="general">' . $general . '</option>', $html);
            self::assertStringContainsString('<option value="source" selected>' . $source . '</option>', $html);
            self::assertStringContainsString('value="Save &lt;b&gt;"', $html);
            self::assertStringNotContainsString('Saved', $html);

            $html = c2pa_check_render_profile('general', $lang, '/a', '', true);
            self::assertStringContainsString('<option value="general" selected>', $html);
            self::assertStringContainsString('<option value="source">', $html);
            self::assertStringContainsString('Saved &lt;b&gt;', $html);
        }
    }

    /** @return array{status: string, findings: string} */
    private static function privacy(): array
    {
        return [
            'status' => 'done',
            'findings' => '[{"category":"rights","where":"file"},{"category":"maker_note","where":"file"}]',
        ];
    }

    private const GENERAL = ['rights' => 'low', 'maker_note' => 'low'];
    private const SOURCE = ['maker_note' => 'high', 'rights' => 'medium'];

    /** @return array<string, string> category to level, in the order shown */
    private static function shown(string $html): array
    {
        preg_match_all('/data-category="([^"]+)".*?data-c2pa-level="([^"]+)"/', $html, $found);
        return array_combine($found[1], $found[2]);
    }

    #[Test]
    public function ac9ThePanelUsesTheProfile(): void
    {
        $panel = static fn (string ...$profile): array => self::shown(
            c2pa_check_render_panel(null, self::lang('en'), true, self::privacy(), null, null, '', ...$profile)
        );
        self::assertSame(self::GENERAL, $panel());
        self::assertSame(self::GENERAL, $panel('general'));
        self::assertSame(self::SOURCE, $panel('source'));
    }

    #[Test]
    #[RunInSeparateProcess]
    public function ac9TheResourcePageUsesTheSetting(): void
    {
        require_once __DIR__ . '/fixtures/resourcespace/FakeResourceSpace.php';
        require_once __DIR__ . '/fixtures/resourcespace/fakes.php';
        require_once self::PLUGIN . '/hooks/view.php';
        FakeResourceSpace::reset('');
        FakeResourceSpace::$permissions = ['a'];
        FakeResourceSpace::$privacyRows = [self::privacy()];
        $GLOBALS['lang'] = self::lang('en');
        $GLOBALS['ref'] = '38';
        $GLOBALS['k'] = '';

        foreach ([[null, self::GENERAL], ['strict', self::GENERAL], ['source', self::SOURCE]] as [$setting, $levels]) {
            $GLOBALS['c2pa_check_profile'] = $setting;
            ob_start();
            HookC2pa_checkViewCustompanels();
            self::assertSame($levels, self::shown((string) ob_get_clean()));
        }
    }
}
