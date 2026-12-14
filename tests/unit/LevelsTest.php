<?php

declare(strict_types=1);

namespace C2paCheck\Tests\Unit;

use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

/**
 * SPEC-019 step 1 at unit level: the levels of the two profiles, and the
 * findings on the resource page with their level and advice.
 */
#[Group('SPEC-019')]
final class LevelsTest extends TestCase
{
    private const PLUGIN = __DIR__ . '/../../plugin/c2pa_check';

    /**
     * The table of SPEC-019, scope item 2; after_image: SPEC-021, open question 4;
     * earlier_signer, action_text: SPEC-028.
     */
    private const LEVELS = [
        'general' => [
            'location' => 'high', 'place' => 'medium', 'device_serial' => 'medium', 'person_name' => 'medium',
            'depicted_person' => 'high', 'contact' => 'high', 'rights' => 'low', 'maker_note' => 'low',
            'embedded_image' => 'medium', 'after_image' => 'medium', 'file_name' => 'low', 'identity' => 'high',
            'earlier_signer' => 'medium', 'action_text' => 'low',
        ],
        'source' => [
            'location' => 'high', 'place' => 'high', 'device_serial' => 'high', 'person_name' => 'high',
            'depicted_person' => 'high', 'contact' => 'high', 'rights' => 'medium', 'maker_note' => 'high',
            'embedded_image' => 'medium', 'after_image' => 'high', 'file_name' => 'medium', 'identity' => 'high',
            'earlier_signer' => 'high', 'action_text' => 'medium',
        ],
    ];

    /** The wording of SPEC-019, open question 4. */
    private const WORDING = [
        'en' => [
            'level_high' => 'High', 'level_medium' => 'Medium', 'level_low' => 'Low',
            'level_note' => 'The level says what to look at first. It is not a legal assessment.',
            'removing_breaks' => 'This file has Content Credentials. Removing personal data from it makes them '
                . 'invalid.',
            'advice_location' => 'Check whether this position may be public, for instance whether it is '
                . 'somebody\'s home.',
            'advice_place' => 'Check whether this place or address may be public.',
            'advice_device_serial' => 'This can link photos to one camera, and so to the maker.',
            'advice_person_name' => 'Check whether this person may be named.',
            'advice_depicted_person' => 'Check whether the person in the picture may be named.',
            'advice_contact' => 'Check whether these contact details are meant for the public.',
            'advice_rights' => 'Usually meant to be shown. Check whether it names a private person.',
            'advice_maker_note' => 'The plugin cannot read all of this. Look at the file with a metadata program.',
            'advice_embedded_image' => 'Compare it with the photo: it can show what was cropped away.',
            'advice_file_name' => 'Check whether the name gives away a person or a subject.',
            'advice_identity' => 'Check whether the signer may be known by name.',
            'advice_earlier_signer' => 'Check whether this name may be passed on.', // SPEC-028
            'advice_action_text' => 'Check the text on the values page.',
        ],
        'nl' => [
            'level_high' => 'Hoog', 'level_medium' => 'Middel', 'level_low' => 'Laag',
            'level_note' => 'Het niveau geeft aan wat u het eerst moet bekijken. Het is geen juridisch oordeel.',
            'removing_breaks' => 'Dit bestand heeft Content Credentials. Persoonsgegevens eruit verwijderen maakt '
                . 'die ongeldig.',
            'advice_location' => 'Controleer of deze plek openbaar mag zijn; het kan bijvoorbeeld een woonadres '
                . 'zijn.',
            'advice_place' => 'Controleer of deze plaats of dit adres openbaar mag zijn.',
            'advice_device_serial' => 'Hiermee zijn foto\'s aan één camera te koppelen, en zo aan de maker.',
            'advice_person_name' => 'Controleer of deze persoon genoemd mag worden.',
            'advice_depicted_person' => 'Controleer of de persoon op de foto genoemd mag worden.',
            'advice_contact' => 'Controleer of deze contactgegevens voor het publiek bedoeld zijn.',
            'advice_rights' => 'Meestal bedoeld om te tonen. Controleer of er een privépersoon in staat.',
            'advice_maker_note' => 'De plugin kan dit niet volledig lezen. Bekijk het bestand met een '
                . 'metadataprogramma.',
            'advice_embedded_image' => 'Vergelijk deze met de foto: er kan op staan wat is weggesneden.',
            'advice_file_name' => 'Controleer of de naam een persoon of onderwerp verraadt.',
            'advice_identity' => 'Controleer of de ondertekenaar met naam bekend mag zijn.',
            'advice_earlier_signer' => 'Controleer of deze naam doorgegeven mag worden.', // SPEC-028
            'advice_action_text' => 'Bekijk de tekst via Waarden bekijken.',
        ],
    ];

    protected function setUp(): void
    {
        require_once self::PLUGIN . '/include/levels.php';
        require_once self::PLUGIN . '/include/panel.php';
        require_once self::PLUGIN . '/include/report.php';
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
     * @param array<string, list<string>> $places
     * @return array{status: string, findings: string}
     */
    private static function privacy(array $places): array
    {
        $findings = [];
        foreach ($places as $category => $where) {
            foreach ($where as $place) {
                $findings[] = ['category' => $category, 'where' => $place, 'item' => 'SECRET-ITEM'];
            }
        }
        return ['status' => 'done', 'findings' => (string) json_encode($findings)];
    }

    /** @return array<string, string|null> */
    private static function row(string $status = 'valid'): array
    {
        return ['status' => $status, 'format' => 'jpeg', 'failure_codes' => '[]', 'error' => null,
            'file_sha256' => str_repeat('ab', 32), 'verifier_version' => '0.13.0',
            'verified_at' => '2026-12-10 12:00:00'];
    }

    // --- AC1 ---

    #[Test]
    public function ac1EachCategoryHasTheLevelOfTheTable(): void
    {
        self::assertSame(['general', 'source'], array_keys(C2PA_CHECK_PROFILES));
        foreach (self::LEVELS as $profile => $levels) {
            foreach ($levels as $category => $level) {
                self::assertSame($level, c2pa_check_category_level($profile, $category), "$profile: $category");
            }
        }
    }

    #[Test]
    public function ac1EveryCategoryOfTheReportIsInBothProfiles(): void
    {
        foreach (C2PA_CHECK_PROFILES as $profile => $levels) {
            self::assertSame(C2PA_CHECK_REPORT_CATEGORIES, array_keys($levels), $profile);
        }
    }

    #[Test]
    public function ac1AnUnknownProfileIsGeneral(): void
    {
        foreach (['', 'strict', 'SOURCE'] as $profile) {
            self::assertSame('low', c2pa_check_category_level($profile, 'maker_note'), $profile);
            self::assertSame('medium', c2pa_check_level($profile, ['device_serial', 'rights']), $profile);
        }
    }

    // --- AC2 ---

    #[Test]
    public function ac2TheHighestCounts(): void
    {
        self::assertSame('high', c2pa_check_level('general', ['rights', 'location', 'place']));
        self::assertSame('medium', c2pa_check_level('general', ['rights', 'place']));
        self::assertSame('low', c2pa_check_level('general', ['rights', 'file_name']));
        self::assertSame('medium', c2pa_check_level('source', ['rights', 'file_name']));
    }

    #[Test]
    public function ac2WithoutFindingsThereIsNoLevel(): void
    {
        self::assertNull(c2pa_check_level('general', []));
        [$places] = c2pa_check_report_places('done', 'not json');
        self::assertNull(c2pa_check_level('general', array_keys($places)));
        self::assertNull(c2pa_check_level('general', ['unknown']), 'a category the plugin does not know');
    }

    // --- AC3 ---

    #[Test]
    public function ac3TheApprovedWording(): void
    {
        foreach (self::WORDING as $language => $strings) {
            $lang = self::lang($language);
            foreach ($strings as $key => $string) {
                self::assertSame($string, $lang['c2pa_check_' . $key] ?? null, "$language: $key");
            }
        }
    }

    #[Test]
    public function ac3FromHighToLowEachWithLevelAndAdvice(): void
    {
        $all = array_fill_keys(C2PA_CHECK_REPORT_CATEGORIES, ['file']);
        foreach (['en', 'nl'] as $language) {
            $lang = self::lang($language);
            $html = c2pa_check_render_panel(self::row(), $lang, true, self::privacy($all));

            preg_match_all('/<li data-category="([a-z_]+)">/', $html, $matches);
            self::assertSame([
                'location', 'depicted_person', 'contact', 'identity',
                'place', 'device_serial', 'person_name', 'embedded_image', 'after_image', 'earlier_signer',
                'rights', 'maker_note', 'file_name', 'action_text',
            ], $matches[1]);
            foreach (self::LEVELS['general'] as $category => $level) {
                $e = static fn (string $key): string => htmlspecialchars($lang[$key] ?? '?', ENT_QUOTES);
                self::assertStringContainsString(
                    '<li data-category="' . $category . '"><strong>' . $e('c2pa_check_category_' . $category)
                        . '</strong>: ' . $e('c2pa_check_where_' . ($category === 'after_image' ? 'in_file' : 'file'))
                        . ' <span class="c2pa-check-level" data-c2pa-level="' . $level . '">'
                        . $e('c2pa_check_level_' . $level) . '</span>'
                        . '<span class="c2pa-check-advice">' . $e('c2pa_check_advice_' . $category) . '</span></li>',
                    $html
                );
            }
            self::assertSame(1, substr_count($html, $lang['c2pa_check_level_note']));
        }
    }

    #[Test]
    public function ac3WithoutFindingsNoLevelAndNoNote(): void
    {
        foreach ([self::privacy([]), ['status' => 'error', 'findings' => null]] as $privacy) {
            $html = c2pa_check_render_panel(self::row(), self::lang(), true, $privacy);

            self::assertStringNotContainsString('c2pa-check-level', $html);
            self::assertStringNotContainsString(self::lang()['c2pa_check_level_note'], $html);
        }
    }

    // --- AC4 ---

    #[Test]
    public function ac4RemovingBreaksTheCredentials(): void
    {
        $line = self::lang()['c2pa_check_removing_breaks'] ?? '?';
        $inFile = self::privacy(['rights' => ['file']]);
        $inBoth = self::privacy(['rights' => ['file', 'manifest']]);
        $inManifest = self::privacy(['rights' => ['manifest'], 'place' => ['ingredient_manifest']]);
        $show = static fn (?array $row, array $privacy): bool
            => str_contains(c2pa_check_render_panel($row, self::lang(), true, $privacy), $line);

        foreach (['trusted', 'valid', 'expired'] as $status) {
            self::assertTrue($show(self::row($status), $inFile), $status);
            self::assertTrue($show(self::row($status), $inBoth), $status);
            self::assertFalse($show(self::row($status), $inManifest), $status);
            self::assertFalse($show(self::row($status), self::privacy([])), $status);
        }
        foreach (['invalid', 'none', 'unsupported', 'error', 'odd'] as $status) {
            self::assertFalse($show(self::row($status), $inBoth), $status);
        }
        self::assertFalse($show(null, $inBoth), 'not checked');
    }

    // --- AC5, AC11 ---

    #[Test]
    public function ac5OthersSeeNoLevelAndNoAdvice(): void
    {
        $html = c2pa_check_render_panel(self::row(), self::lang(), false, self::privacy(['location' => ['file']]));

        foreach (['c2pa-check-level', 'c2pa-check-advice'] as $class) {
            self::assertStringNotContainsString($class, $html);
        }
        foreach (['advice_location', 'level_note', 'removing_breaks'] as $key) {
            self::assertStringNotContainsString(self::lang()['c2pa_check_' . $key] ?? '?', $html);
        }
    }

    #[Test]
    public function ac11TheItemIsNotShown(): void
    {
        $html = c2pa_check_render_panel(self::row(), self::lang(), true, self::privacy(['location' => ['file']]));

        self::assertStringNotContainsString('SECRET-ITEM', $html);
    }
}
