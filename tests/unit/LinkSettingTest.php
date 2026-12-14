<?php

declare(strict_types=1);

namespace C2paCheck\Tests\Unit;

use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

/**
 * SPEC-030 AC1 at unit level: the setting "link to the original", saved only
 * with clean and sign while signing works, otherwise kept as it was; what the
 * setup page offers and says. The page itself is tested by
 * tests/integration/link-setting.sh.
 */
#[Group('SPEC-030')]
final class LinkSettingTest extends TestCase
{
    private const PLUGIN = __DIR__ . '/../../plugin/c2pa_check';

    private const DOES_EN = 'With Link to the original, a signed copy refers to the original\'s Content Credentials, '
        . 'with everything removed that can be removed. Everyone who receives it can still read the organisation '
        . 'and name of each earlier signer and each earlier title. Files in which the plugin finds anything else '
        . 'get a copy without the link.';
    private const DOES_NL = 'Met Koppelen aan het origineel verwijst een ondertekende kopie naar de Content '
        . 'Credentials van het origineel, met alles verwijderd wat verwijderd kan worden. Iedereen die de kopie '
        . 'ontvangt, kan nog steeds de organisatie en naam van elke eerdere ondertekenaar en elke eerdere titel '
        . 'lezen. Bestanden waarin de plugin iets anders vindt, krijgen een kopie zonder koppeling.';

    protected function setUp(): void
    {
        require_once self::PLUGIN . '/include/levels.php';
        require_once self::PLUGIN . '/include/guard.php';
        require_once self::PLUGIN . '/include/setup_page.php';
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
     * @param array<string, string> $posted
     * @return array<string, string>|null
     */
    private static function save(array $posted, mixed $guard, mixed $link, bool $canSign = true): ?array
    {
        return c2pa_check_settings_to_save(true, 'POST', $posted, 'source', 'on', $guard, $canSign, $link);
    }

    /** @param array<string, string> $posted */
    private static function savedLink(array $posted, mixed $guard, mixed $link, bool $canSign = true): ?string
    {
        return self::save($posted, $guard, $link, $canSign)['c2pa_check_link'] ?? null;
    }

    private static function form(string $guard, bool $signs, bool $link, string $language = 'en'): string
    {
        return c2pa_check_render_profile(
            'general',
            self::lang($language),
            '/a',
            '',
            false,
            false,
            false,
            $guard,
            ['ok' => $signs, 'reason' => $signs ? 'ok' : 'not_configured'],
            $link
        );
    }

    #[Test]
    public function ac1ItIsSavedWithCleanAndSignWhileSigningWorks(): void
    {
        self::assertSame(
            ['c2pa_check_profile' => 'source', 'c2pa_check_unchanged' => 'on', 'c2pa_check_guard' => 'clean_sign',
                'c2pa_check_link' => 'on'],
            self::save(['c2pa_check_link' => 'on'], 'clean_sign', 'off')
        );
        self::assertSame('off', self::savedLink(['c2pa_check_link' => 'off'], 'clean_sign', 'on'));
        // chosen together with clean and sign
        self::assertSame(
            'on',
            self::savedLink(['c2pa_check_guard' => 'clean_sign', 'c2pa_check_link' => 'on'], 'clean', 'off')
        );
    }

    #[Test]
    public function ac1OffByDefaultAndAlwaysSavedWithTheOthers(): void
    {
        foreach ([null, '', 'yes', 'On', 1, true] as $stored) {
            self::assertSame(
                'off',
                self::savedLink(['c2pa_check_unchanged' => 'off'], 'clean_sign', $stored),
                var_export($stored, true)
            );
        }
        self::assertSame('on', self::savedLink(['c2pa_check_unchanged' => 'off'], 'clean_sign', 'on'));
        self::assertSame(
            'off',
            c2pa_check_settings_to_save(true, 'POST', ['c2pa_check_unchanged' => 'off'], 'source', 'on')[
                'c2pa_check_link'
            ] ?? null
        );
    }

    #[Test]
    public function ac1WithAnotherChoiceOrWithoutSigningTheStoredValueIsKept(): void
    {
        foreach (['off', 'warn', 'block', 'clean'] as $guard) {
            foreach (['on', 'off'] as $stored) {
                $asked = $stored === 'on' ? 'off' : 'on';
                self::assertSame(
                    $stored,
                    self::savedLink(['c2pa_check_link' => $asked, 'c2pa_check_unchanged' => 'off'], $guard, $stored),
                    "$guard, stored $stored"
                );
            }
        }
        // clean and sign, but signing does not work
        self::assertSame(
            'on',
            self::savedLink(['c2pa_check_link' => 'off', 'c2pa_check_unchanged' => 'off'], 'clean_sign', 'on', false)
        );
        // clean and sign asked, but not saved without signing: the link is not either
        self::assertNull(
            self::save(['c2pa_check_guard' => 'clean_sign', 'c2pa_check_link' => 'on'], 'clean', 'off', false)
        );
        self::assertSame(
            ['c2pa_check_profile' => 'source', 'c2pa_check_unchanged' => 'off', 'c2pa_check_guard' => 'clean',
                'c2pa_check_link' => 'off'],
            self::save(
                ['c2pa_check_guard' => 'clean_sign', 'c2pa_check_link' => 'on', 'c2pa_check_unchanged' => 'off'],
                'clean',
                'off',
                false
            )
        );
        // leaving clean and sign: the link is kept, whatever was posted with it
        self::assertSame(
            'on',
            self::savedLink(['c2pa_check_guard' => 'clean', 'c2pa_check_link' => 'off'], 'clean_sign', 'on')
        );
    }

    #[Test]
    public function ac1NothingElseIsSavedForAnUnknownOrUnusableValue(): void
    {
        self::assertNull(self::save(['c2pa_check_link' => 'yes'], 'clean_sign', 'off'));
        self::assertNull(self::save(['c2pa_check_link' => 'on'], 'clean', 'off'), 'not usable: nothing to save');
        self::assertNull(self::save(['c2pa_check_link' => 'on'], 'clean_sign', 'off', false));
        $posted = ['c2pa_check_link' => 'on'];
        self::assertNull(c2pa_check_settings_to_save(true, 'GET', $posted, 'source', 'on', 'clean_sign', true, 'off'));
        self::assertNull(
            c2pa_check_settings_to_save(false, 'POST', $posted, 'source', 'on', 'clean_sign', true, 'off')
        );
    }

    #[Test]
    public function ac1TheFormOffersItWithCleanAndSignWhileSigningWorks(): void
    {
        $box = '<input type="hidden" name="c2pa_check_link" value="off">'
            . '<input type="checkbox" id="c2pa_check_link" name="c2pa_check_link" value="on"';
        self::assertStringContainsString($box . '>', self::form('clean_sign', true, false));
        self::assertStringContainsString($box . ' checked>', self::form('clean_sign', true, true));
        foreach (['en' => 'Link to the original', 'nl' => 'Koppelen aan het origineel'] as $language => $label) {
            self::assertStringContainsString(
                '<label for="c2pa_check_link">' . $label . '</label>',
                self::form('clean_sign', true, false, $language)
            );
        }
    }

    #[Test]
    public function ac1OtherwiseItIsShownDisabledWithItsStoredValueAndNotSent(): void
    {
        $cases = [['clean', true], ['off', true], ['warn', true], ['block', true], ['clean_sign', false]];
        foreach ($cases as [$guard, $signs]) {
            foreach ([false, true] as $link) {
                $html = self::form($guard, $signs, $link);
                self::assertStringContainsString(
                    '<input type="checkbox" id="c2pa_check_link" name="c2pa_check_link" value="on"'
                    . ($link ? ' checked' : '') . ' disabled>',
                    $html,
                    $guard
                );
                self::assertStringNotContainsString('<input type="hidden" name="c2pa_check_link"', $html, $guard);
            }
        }
    }

    #[Test]
    public function ac1ThePageNamesWhatRecipientsCanReadBeforeItCanBeSwitchedOn(): void
    {
        self::assertSame(self::DOES_EN, self::lang()['c2pa_check_link_does']);
        self::assertSame(self::DOES_NL, self::lang('nl')['c2pa_check_link_does']);
        foreach (['clean', 'clean_sign'] as $guard) {
            foreach ([true, false] as $signs) {
                self::assertStringContainsString(
                    '<p data-c2pa-link-does>' . htmlspecialchars(self::DOES_EN, ENT_QUOTES) . '</p>',
                    self::form($guard, $signs, false),
                    $guard
                );
            }
        }
        self::assertStringContainsString(
            '<p data-c2pa-link-does>' . htmlspecialchars(self::DOES_NL, ENT_QUOTES) . '</p>',
            self::form('off', false, false, 'nl')
        );
        // the text follows the checkbox, inside the form
        $html = self::form('clean_sign', true, false);
        $box = strpos($html, 'id="c2pa_check_link"');
        $text = strpos($html, 'data-c2pa-link-does');
        self::assertNotFalse($box);
        self::assertNotFalse($text);
        self::assertGreaterThan($box, $text);
        self::assertLessThan(strpos($html, '</form>'), $text);
    }
}
