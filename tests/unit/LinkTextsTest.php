<?php

declare(strict_types=1);

namespace C2paCheck\Tests\Unit;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

/**
 * SPEC-030 AC8 at unit level: what the resource page says to a user, what
 * the panel says to an administrator about the link, and the setup page's
 * text on clean and sign with the link on. The pages themselves are tested
 * by tests/integration/link-download.sh.
 */
#[Group('SPEC-030')]
final class LinkTextsTest extends TestCase
{
    private const PLUGIN = __DIR__ . '/../../plugin/c2pa_check';
    private const ORG = 'C2PA_ResourceSpace TEST';

    private const LINKED_EN = 'This file is downloaded as a copy without personal data in its metadata, with Content '
        . 'Credentials of C2PA_ResourceSpace TEST, linked to the original. The names of earlier signers and earlier '
        . 'titles stay visible.';
    private const LINKED_NL = 'Dit bestand wordt gedownload als kopie zonder persoonsgegevens in de metadata, met '
        . 'Content Credentials van C2PA_ResourceSpace TEST, gekoppeld aan het origineel. De namen van eerdere '
        . 'ondertekenaars en eerdere titels blijven zichtbaar.';
    private const SETUP_EN = 'With Clean and sign, files are cleaned as with Clean and then signed with the '
        . 'certificate below. With a test or self-made certificate, everyone who checks the file sees an unknown '
        . 'signer.';
    private const SETUP_NL = 'Met Opschonen en ondertekenen worden bestanden opgeschoond zoals bij Opschonen en '
        . 'daarna ondertekend met het certificaat hieronder. Met een test- of zelfgemaakt certificaat ziet iedereen '
        . 'die het bestand controleert een onbekende ondertekenaar.';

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

    private static function e(string $text): string
    {
        return htmlspecialchars($text, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
    }

    // --- the prediction ---

    /** @return iterable<string, array{array<string, mixed>|null, array<string, mixed>|null, string}> */
    public static function predictions(): iterable
    {
        $done = static fn (array $findings): array
            => ['status' => 'done', 'findings' => (string) json_encode($findings)];
        $signer = ['category' => 'earlier_signer', 'where' => 'ingredient_manifest', 'item' => 'signer.name'];
        $text = ['category' => 'action_text', 'where' => 'manifest', 'item' => 'action.description'];
        $earlierText = ['category' => 'action_text', 'where' => 'ingredient_manifest', 'item' => 'action.description'];
        $place = ['category' => 'location', 'where' => 'manifest', 'item' => 'stds.exif/exif:GPSLatitude'];
        $title = ['category' => 'file_name', 'where' => 'manifest', 'item' => 'claim.title'];
        yield 'valid, a place and a title' => [['status' => 'valid'], $done([$place, $title, $signer]), 'linked'];
        yield 'trusted, nothing' => [['status' => 'trusted'], $done([]), 'linked'];
        yield 'an action text' => [['status' => 'valid'], $done([$place, $text]), 'action_text'];
        yield 'an earlier action text' => [['status' => 'trusted'], $done([$earlierText]), 'action_text'];
        yield 'an action text in the file is no matter' => [['status' => 'valid'],
            $done([['category' => 'action_text', 'where' => 'file', 'item' => 'x']]), 'linked'];
        yield 'no Content Credentials' => [['status' => 'none'], $done([]), 'no_credentials'];
        yield 'unsupported' => [['status' => 'unsupported'], $done([]), 'no_credentials'];
        yield 'expired' => [['status' => 'expired'], $done([]), 'not_valid'];
        yield 'invalid' => [['status' => 'invalid'], $done([]), 'not_valid'];
        // SPEC-035 AC10: what the verdict would be for who has none of the trust lists
        yield 'trusted by a time-stamp on a list' => [['status' => 'trusted', 'without_lists' => 'expired'],
            $done([]), 'expired'];
        yield 'valid by a time-stamp on a list' => [['status' => 'valid', 'without_lists' => 'expired'],
            $done([$text]), 'expired'];
        yield 'valid without it too' => [['status' => 'trusted', 'without_lists' => 'valid'], $done([]), 'linked'];
        yield 'not determined' => [['status' => 'trusted', 'without_lists' => null], $done([]), 'linked'];
        yield 'invalid, whatever it is without' => [['status' => 'invalid', 'without_lists' => 'valid'],
            $done([]), 'not_valid'];
        yield 'an error' => [['status' => 'error'], $done([]), 'not_valid'];
        yield 'not verified' => [null, $done([]), 'not_valid'];
        yield 'the findings not known' => [['status' => 'valid'], null, 'not_valid'];
        $failed = ['status' => 'failed', 'findings' => null];
        yield 'the findings not read' => [['status' => 'valid'], $failed, 'not_valid'];
        yield 'the findings broken' => [['status' => 'valid'], ['status' => 'done', 'findings' => '{x'], 'not_valid'];
    }

    /**
     * @param array<string, mixed>|null $row
     * @param array<string, mixed>|null $privacy
     */
    #[Test]
    #[DataProvider('predictions')]
    public function ac8WhetherAFileWouldBeLinked(?array $row, ?array $privacy, string $expected): void
    {
        self::assertSame($expected, c2pa_check_link_prediction($row, $privacy));
    }

    // --- the resource page ---

    #[Test]
    public function ac8TheResourcePageSaysTheCopyIsLinked(): void
    {
        foreach (['en' => self::LINKED_EN, 'nl' => self::LINKED_NL] as $language => $text) {
            self::assertSame(
                '<div class="c2pa-check-download-warning" data-c2pa-download-warning="linked"><p><strong>'
                . self::e($text) . '</strong></p></div>',
                c2pa_check_render_guard_warning('to_review', false, self::lang($language), true, self::ORG, true)
            );
        }
        $html = c2pa_check_render_guard_warning('to_review', false, self::lang(), true, '<b>TEST & "co"</b>', true);
        self::assertStringContainsString(self::e('<b>TEST & "co"</b>'), $html);
    }

    #[Test]
    public function ac8OtherwiseTheResourcePageIsAsBefore(): void
    {
        $lang = self::lang();
        self::assertStringContainsString(
            'data-c2pa-download-warning="signed"',
            c2pa_check_render_guard_warning('to_review', false, $lang, true, 'C2PA_ResourceSpace TEST', false)
        );
        self::assertStringContainsString(
            'data-c2pa-download-warning="copy"',
            c2pa_check_render_guard_warning('to_review', false, $lang, true, null, true),
            'signing does not work: as SPEC-029 says'
        );
        self::assertStringContainsString(
            'data-c2pa-download-warning="to-review"',
            c2pa_check_render_guard_warning('to_review', true, $lang, true, 'C2PA_ResourceSpace TEST', true)
        );
        self::assertSame('', c2pa_check_render_guard_warning('clear', false, $lang, true, self::ORG, true));
    }

    // --- the panel ---

    /** @return iterable<string, array{string, string, string}> */
    public static function panels(): iterable
    {
        yield 'linked, en' => ['linked', 'en', 'Downloads by users get a copy linked to the original.'];
        $nl = 'Downloads door gebruikers krijgen een kopie';
        yield 'linked, nl' => ['linked', 'nl', "$nl gekoppeld aan het origineel."];
        yield 'no credentials, en' => ['no_credentials', 'en',
            'Downloads by users get a copy without the link: the original has no Content Credentials.'];
        yield 'not valid, en' => ['not_valid', 'en',
            'Downloads by users get a copy without the link: the original\'s Content Credentials are not valid.'];
        yield 'action text, en' => ['action_text', 'en',
            'Downloads by users get a copy without the link: the text of an earlier action cannot be removed.'];
        yield 'expired without the lists, en' => ['expired', 'en',
            'Downloads by users get a copy without the link: the certificate of the original has expired. Recipients '
                . 'without your trust list would see the original as expired.'];
        yield 'expired without the lists, nl' => ['expired', 'nl',
            "$nl zonder koppeling: het certificaat van het origineel is verlopen. Ontvangers zonder uw "
                . 'vertrouwenslijst zouden het origineel als verlopen zien.'];
        yield 'no credentials, nl' => ['no_credentials', 'nl',
            "$nl zonder koppeling: het origineel heeft geen Content Credentials."];
        yield 'not valid, nl' => ['not_valid', 'nl',
            "$nl zonder koppeling: de Content Credentials van het origineel zijn niet geldig."];
        yield 'action text, nl' => ['action_text', 'nl',
            "$nl zonder koppeling: de tekst van een eerdere actie kan niet worden verwijderd."];
    }

    #[Test]
    #[DataProvider('panels')]
    public function ac8ThePanelSaysWhetherAndWhyNot(string $prediction, string $language, string $text): void
    {
        self::assertSame(
            '<p data-c2pa-link="' . $prediction . '">' . self::e($text) . '</p>',
            c2pa_check_render_link_panel($prediction, self::lang($language))
        );
    }

    // --- the setup page ---

    private static function form(bool $link, string $language = 'en'): string
    {
        return c2pa_check_render_profile(
            'general',
            self::lang($language),
            '/a',
            '',
            false,
            false,
            false,
            'clean_sign',
            ['ok' => true, 'reason' => 'ok'],
            $link
        );
    }

    #[Test]
    public function ac8WithTheLinkOnTheSetupPageNoLongerSaysTheCopyDoesNotReferToTheOriginal(): void
    {
        foreach (['en' => self::SETUP_EN, 'nl' => self::SETUP_NL] as $language => $text) {
            self::assertSame($text, self::lang($language)['c2pa_check_guard_clean_sign_linked_does']);
            $html = self::form(true, $language);
            self::assertStringContainsString('<p data-c2pa-guard-clean-sign>' . self::e($text) . '</p>', $html);
            self::assertStringNotContainsString(
                self::e(self::lang($language)['c2pa_check_guard_clean_sign_does']),
                $html
            );
        }
        self::assertStringContainsString(
            '<p data-c2pa-guard-clean-sign>' . self::e(self::lang()['c2pa_check_guard_clean_sign_does']) . '</p>',
            self::form(false)
        );
    }
}
