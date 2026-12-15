<?php

declare(strict_types=1);

namespace C2paCheck\Tests\Unit;

use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

/**
 * SPEC-032 step 1 at unit level: the parts of the privacy officer's page that
 * say when, what scope, what is checked and which personal data. What the
 * page counts in ResourceSpace is tested by tests/integration/officer.sh.
 */
#[Group('SPEC-032')]
final class OfficerTest extends TestCase
{
    private const PLUGIN = __DIR__ . '/../../plugin/c2pa_check';

    protected function setUp(): void
    {
        require_once self::PLUGIN . '/include/levels.php';
        require_once self::PLUGIN . '/include/report.php';
        require_once self::PLUGIN . '/include/officer.php';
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
     * @param array{ref: int, name: string}|null $collection
     * @return array{made_at: string, collection: array{ref: int, name: string}|null, plugin: string|null,
     *     verifier: string|null, profile: string}
     */
    private static function heading(
        ?array $collection = null,
        ?string $plugin = '0.1',
        ?string $verifier = '0.13.0',
        string $profile = 'general',
    ): array {
        return ['made_at' => '2026-12-15 14:05', 'collection' => $collection, 'plugin' => $plugin,
            'verifier' => $verifier, 'profile' => $profile];
    }

    // --- AC1: the heading ---

    #[Test]
    public function ac1ThePluginsVersionFromItsYaml(): void
    {
        self::assertSame('0.1', c2pa_check_officer_plugin_version("name: c2pa_check\nversion: 0.1\ndesc: x\n"));
        self::assertSame('1.2.3', c2pa_check_officer_plugin_version("version: '1.2.3'\r\n"));
        self::assertNull(c2pa_check_officer_plugin_version("name: c2pa_check\n"));
        self::assertNull(c2pa_check_officer_plugin_version("version: <b>\n"));
        self::assertNull(c2pa_check_officer_plugin_version(false));
        $yaml = file_get_contents(self::PLUGIN . '/c2pa_check.yaml');
        self::assertMatchesRegularExpression('/^\d+(\.\d+)*$/', (string) c2pa_check_officer_plugin_version($yaml));
    }

    #[Test]
    public function ac1TheHeadingOfTheLibrary(): void
    {
        self::assertSame(
            '<div class="c2pa-check-officer-part" data-c2pa-officer="heading">'
                . '<p>This page brings together what the plugin knows about personal data in the files, on the'
                . ' date below. It shows numbers and kinds, never a value.</p>'
                . '<table class="InfoTable">'
                . '<tr><th>Made on</th><td data-c2pa-officer-made>2026-12-15 14:05</td></tr>'
                . '<tr><th>Scope</th><td data-c2pa-officer-scope="library">The library</td></tr>'
                . '<tr><th>Version of the plugin</th><td data-c2pa-officer-plugin>0.1</td></tr>'
                . '<tr><th>Version of the verifier</th><td data-c2pa-officer-verifier>0.13.0</td></tr>'
                . '<tr><th>Profile</th><td data-c2pa-officer-profile="general">General</td></tr>'
                . '</table></div>',
            c2pa_check_render_officer_heading(self::heading(), self::lang())
        );
    }

    #[Test]
    public function ac2TheHeadingOfACollection(): void
    {
        $html = c2pa_check_render_officer_heading(
            self::heading(collection: ['ref' => 44, 'name' => 'Test <b>& "co"</b>'], profile: 'source'),
            self::lang()
        );

        self::assertStringContainsString(
            '<td data-c2pa-officer-scope="44">Collection: Test &lt;b&gt;&amp; &quot;co&quot;&lt;/b&gt;</td>',
            $html
        );
        self::assertStringContainsString('<td data-c2pa-officer-profile="source">Source protection</td>', $html);
    }

    #[Test]
    public function ac7AVersionThatIsNotKnown(): void
    {
        $html = c2pa_check_render_officer_heading(self::heading(plugin: null, verifier: null), self::lang());

        self::assertStringContainsString('<td data-c2pa-officer-plugin>unknown</td>', $html);
        self::assertStringContainsString('<td data-c2pa-officer-verifier>unknown</td>', $html);
    }

    // --- AC1: what is checked ---

    #[Test]
    public function ac1Checked(): void
    {
        self::assertSame(
            '<div class="c2pa-check-officer-part" data-c2pa-officer="checked"><h2>Checked</h2>'
                . '<p>Every file is checked when it is uploaded. Files that were there before the plugin are'
                . ' checked by ResourceSpace&#039;s cron job; until then, nothing is known about them.</p>'
                . '<table class="InfoTable">'
                . '<tr><th>Resources</th><td data-count="in_scope">10</td></tr>'
                . '<tr><th>Checked</th><td data-count="checked">7</td></tr>'
                . '<tr><th>Not yet checked</th><td data-count="not_checked">2</td></tr>'
                . '<tr><th>Without a file</th><td data-count="without_file">1</td></tr>'
                . '</table></div>',
            c2pa_check_render_officer_checked(
                ['in_scope' => 10, 'checked' => 7, 'not_checked' => 2, 'without_file' => 1],
                self::lang()
            )
        );
    }

    #[Test]
    public function ac7CheckedCannotBeRead(): void
    {
        self::assertSame(
            '<div class="c2pa-check-officer-part" data-c2pa-officer="checked"><h2>Checked</h2>'
                . '<p data-c2pa-officer-unreadable>The number of resources could not be read.</p></div>',
            c2pa_check_render_officer_checked(null, self::lang())
        );
    }

    // --- AC1: personal data ---

    #[Test]
    public function ac1EachKindCountsAResourceOnceWhereverItIs(): void
    {
        $kinds = c2pa_check_officer_add_kinds([], ['location' => ['file', 'manifest'], 'contact' => ['file']]);
        $kinds = c2pa_check_officer_add_kinds($kinds, ['location' => ['ingredient_manifest']]);
        $kinds = c2pa_check_officer_add_kinds($kinds, []);

        self::assertSame(['location' => 2, 'contact' => 1], $kinds);
    }

    #[Test]
    public function ac1PersonalDataPerKindWithItsLevelAndPerLevel(): void
    {
        $html = c2pa_check_render_officer_personal(
            ['kinds' => ['location' => 3, 'device_serial' => 2], 'levels' => ['high' => 3, 'medium' => 1, 'low' => 0],
                'map' => 1],
            'general',
            self::lang()
        );

        self::assertStringStartsWith(
            '<div class="c2pa-check-officer-part" data-c2pa-officer="personal"><h2>Personal data</h2>'
                . '<p>How many resources hold each kind of personal data, in the file or in its Content Credentials,'
                . ' with the level that the chosen profile gives it. The level says what to look at first; it is'
                . ' the plugin&#039;s own choice, not a legal assessment.</p>'
                . '<table class="InfoTable"><tr><th></th><th>Level</th><th>Resources</th></tr>'
                . '<tr><th>GPS location</th><td>High</td><td data-count="kind-location">3</td></tr>',
            $html
        );
        // every kind, in the report's order, also those not found
        foreach (C2PA_CHECK_REPORT_CATEGORIES as $kind) {
            self::assertSame(1, substr_count($html, 'data-count="kind-' . $kind . '"'), $kind);
        }
        self::assertStringContainsString(
            '<tr><th>Camera or lens serial number</th><td>Medium</td><td data-count="kind-device_serial">2</td></tr>',
            $html
        );
        self::assertStringContainsString('<td data-count="kind-contact">0</td>', $html);
        self::assertStringContainsString(
            '<h3>Resources by their highest level</h3><table class="InfoTable">'
                . '<tr><th>High</th><td data-count="level-high">3</td></tr>'
                . '<tr><th>Medium</th><td data-count="level-medium">1</td></tr>'
                . '<tr><th>Low</th><td data-count="level-low">0</td></tr></table>',
            $html
        );
        self::assertStringEndsWith(
            '<p>GPS location copied to the map position, which every viewer of the resource can see:'
                . ' <span data-count="map">1</span></p></div>',
            $html
        );
    }

    #[Test]
    public function ac1TheLevelOfTheChosenProfile(): void
    {
        $html = c2pa_check_render_officer_personal(
            ['kinds' => ['device_serial' => 2], 'levels' => [], 'map' => 0],
            'source',
            self::lang()
        );

        self::assertStringContainsString('<td>High</td><td data-count="kind-device_serial">2</td>', $html);
    }

    #[Test]
    public function ac7PersonalDataCannotBeRead(): void
    {
        self::assertSame(
            '<div class="c2pa-check-officer-part" data-c2pa-officer="personal"><h2>Personal data</h2>'
                . '<p data-c2pa-officer-unreadable>The stored results could not be read.</p></div>',
            c2pa_check_render_officer_personal(null, 'general', self::lang())
        );
    }

    // --- AC9: the links and Dutch ---

    #[Test]
    public function ac9TheLinkToThePage(): void
    {
        self::assertSame(
            '<p data-c2pa-officer-link><a href="/plugins/c2pa_check/pages/officer.php">'
                . 'Report for the privacy officer</a></p>',
            c2pa_check_render_officer_link('/plugins/c2pa_check/pages/officer.php', null, self::lang())
        );
        self::assertSame(
            '<p data-c2pa-officer-link><a href="/plugins/c2pa_check/pages/officer.php?collection=44">'
                . 'Report for the privacy officer</a></p>',
            c2pa_check_render_officer_link('/plugins/c2pa_check/pages/officer.php', 44, self::lang())
        );
    }

    #[Test]
    public function ac9InDutch(): void
    {
        $nl = self::lang('nl');
        $html = c2pa_check_render_officer_heading(self::heading(collection: ['ref' => 4, 'name' => 'X']), $nl)
            . c2pa_check_render_officer_checked(null, $nl)
            . c2pa_check_render_officer_personal(['kinds' => [], 'levels' => [], 'map' => 0], 'general', $nl)
            . c2pa_check_render_officer_link('/o', null, $nl);

        foreach (
            [
                'Deze pagina zet bij elkaar wat de module weet over persoonsgegevens in de bestanden, op de datum'
                    . ' hieronder. Ze toont aantallen en soorten, nooit een waarde.',
                '<th>Gemaakt op</th>', '<th>Reikwijdte</th>', 'Collectie: X', '<th>Versie van de module</th>',
                '<th>Versie van de verifier</th>', '<th>Profiel</th>', '<h2>Gecontroleerd</h2>',
                '<h2>Persoonsgegevens</h2>', '<h3>Bronnen naar hun hoogste niveau</h3>',
                '>Rapport voor de privacyfunctionaris</a>',
            ] as $text
        ) {
            self::assertStringContainsString($text, $html);
        }
        self::assertStringContainsString(
            'De bibliotheek',
            c2pa_check_render_officer_heading(self::heading(), $nl)
        );
    }

    #[Test]
    public function ac9TheSameKeysInBothLanguages(): void
    {
        $officer = static fn (array $lang): array => array_values(array_filter(
            array_keys($lang),
            static fn (string $key): bool => str_starts_with($key, 'c2pa_check_officer')
        ));
        $en = $officer(self::lang());
        sort($en);
        $nl = $officer(self::lang('nl'));
        sort($nl);

        self::assertNotSame([], $en);
        self::assertSame($en, $nl);
    }
}
