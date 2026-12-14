<?php

declare(strict_types=1);

namespace C2paCheck\Tests\Unit;

use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

/**
 * SPEC-029 AC8 at unit level: what the resource page and the setup page say
 * with "clean and sign", in the words approved in the spec (open question
 * 5). The real pages are tested by tests/integration/sign-download.sh.
 */
#[Group('SPEC-029')]
final class CleanSignTextsTest extends TestCase
{
    private const PLUGIN = __DIR__ . '/../../plugin/c2pa_check';
    private const RESOURCE_EN = 'This file is downloaded as a copy without personal data in its metadata, with Content '
        . 'Credentials of %s.';
    private const RESOURCE_NL = 'Dit bestand wordt gedownload als kopie zonder persoonsgegevens in de metadata, met '
        . 'Content Credentials van %s.';
    private const SETUP_EN = 'With Clean and sign, files are cleaned as with Clean and then signed with the '
        . 'certificate below. The copy does not refer to the original. With a test or self-made certificate, '
        . 'everyone who checks the file sees an unknown signer.';
    private const SETUP_NL = 'Met Opschonen en ondertekenen worden bestanden opgeschoond zoals bij Opschonen en '
        . 'daarna ondertekend met het certificaat hieronder. De kopie verwijst niet naar het origineel. Met een test- '
        . 'of zelfgemaakt certificaat ziet iedereen die het bestand controleert een onbekende ondertekenaar.';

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

    #[Test]
    public function ac8TheApprovedWords(): void
    {
        self::assertSame(self::RESOURCE_EN, self::lang()['c2pa_check_guard_signed']);
        self::assertSame(self::RESOURCE_NL, self::lang('nl')['c2pa_check_guard_signed']);
        self::assertSame(self::SETUP_EN, self::lang()['c2pa_check_guard_clean_sign_does']);
        self::assertSame(self::SETUP_NL, self::lang('nl')['c2pa_check_guard_clean_sign_does']);
    }

    #[Test]
    public function ac8TheResourcePageNamesTheOrganisation(): void
    {
        foreach (['en' => self::RESOURCE_EN, 'nl' => self::RESOURCE_NL] as $language => $text) {
            $html = c2pa_check_render_guard_warning(
                'to_review',
                false,
                self::lang($language),
                true,
                'C2PA_ResourceSpace TEST'
            );
            self::assertSame('<div class="c2pa-check-download-warning" data-c2pa-download-warning="signed"><p><strong>'
                . str_replace('%s', 'C2PA_ResourceSpace TEST', $text) . '</strong></p></div>', $html, $language);
        }
        self::assertStringContainsString(
            'data-c2pa-download-warning="signed"',
            c2pa_check_render_guard_warning('not_checked', false, self::lang(), true, 'C2PA_ResourceSpace TEST')
        );
    }

    #[Test]
    public function ac8TheNameIsEscaped(): void
    {
        $html = c2pa_check_render_guard_warning('to_review', false, self::lang(), true, '<b>TEST & "co"</b>');
        self::assertStringContainsString('of &lt;b&gt;TEST &amp; &quot;co&quot;&lt;/b&gt;.', $html);
    }

    #[Test]
    public function ac8WithoutASignerItIsSpec027sCopyAndAnAdministratorIsWarnedAsBefore(): void
    {
        $lang = self::lang();
        self::assertStringContainsString(
            'data-c2pa-download-warning="copy"',
            c2pa_check_render_guard_warning('to_review', false, $lang, true)
        );
        self::assertStringContainsString(
            'data-c2pa-download-warning="to-review"',
            c2pa_check_render_guard_warning('to_review', true, $lang, true, 'C2PA_ResourceSpace TEST')
        );
        self::assertSame('', c2pa_check_render_guard_warning('clear', false, $lang, true, 'C2PA_ResourceSpace TEST'));
    }

    #[Test]
    public function ac8TheSetupPageSaysWhatCleanAndSignDoesWithTheWaysNotStopped(): void
    {
        foreach (['en' => self::SETUP_EN, 'nl' => self::SETUP_NL] as $language => $text) {
            $lang = self::lang($language);
            $html = c2pa_check_render_profile(
                'general',
                $lang,
                '/a',
                '',
                false,
                false,
                false,
                'clean_sign',
                ['ok' => true, 'reason' => 'ok']
            );
            $line = '<p data-c2pa-guard-clean-sign>' . htmlspecialchars($text, ENT_QUOTES) . '</p>';
            self::assertStringContainsString($line, $html, $language);
            self::assertStringContainsString('data-c2pa-guard-gaps', $html);
            self::assertStringNotContainsString('data-c2pa-guard-clean>', $html);
            foreach (['off', 'warn', 'block', 'clean'] as $guard) {
                $other = c2pa_check_render_profile(
                    'general',
                    $lang,
                    '/a',
                    '',
                    false,
                    false,
                    false,
                    $guard,
                    ['ok' => true, 'reason' => 'ok']
                );
                self::assertStringNotContainsString('data-c2pa-guard-clean-sign', $other, $guard);
            }
        }
    }
}
