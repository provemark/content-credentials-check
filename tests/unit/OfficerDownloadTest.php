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
 * SPEC-032 step 3 at unit level: what a user's download would give today,
 * for the resources that the download setting acts on (AC4, AC7). What the
 * page counts in ResourceSpace is tested by tests/integration/officer.sh.
 */
#[Group('SPEC-032')]
#[RunTestsInSeparateProcesses]
final class OfficerDownloadTest extends TestCase
{
    private const PLUGIN = __DIR__ . '/../../plugin/c2pa_check';

    protected function setUp(): void
    {
        require_once __DIR__ . '/fixtures/resourcespace/FakeResourceSpace.php';
        require_once __DIR__ . '/fixtures/resourcespace/fakes.php';
        require_once self::PLUGIN . '/include/report.php';
        require_once self::PLUGIN . '/include/report_data.php';
        require_once self::PLUGIN . '/include/officer.php';
        require_once self::PLUGIN . '/include/officer_data.php';
        FakeResourceSpace::reset('');
    }

    /** @return array<string, string> */
    private static function lang(string $language = 'en'): array
    {
        $lang = [];
        require self::PLUGIN . '/languages/' . $language . '.php';
        /** @var array<string, string> $lang */
        return $lang;
    }

    /** @return array<string, mixed> a report row, as c2pa_check_report_rows_marked() gives it */
    private static function row(?string $category, ?string $pstatus = 'done', ?string $reviewed = null): array
    {
        $findings = $category === null ? '[]' : '[{"category":"' . $category . '","where":"file","item":"x"}]';
        $row = ['ref' => '1', 'status' => 'valid', 'pstatus' => $pstatus, 'findings' => $findings,
            'geo_lat' => null, 'geo_long' => null, 'verified_at' => '2026-12-10 12:00:00',
            'file_sha256' => str_repeat('a', 64), 'file_extension' => 'jpg'];
        return $reviewed === null ? $row : ['reviewed_at' => $reviewed] + $row;
    }

    // --- AC4: which resources the setting acts on, as the download decides it (SPEC-026) ---

    #[Test]
    public function ac4LevelHighNotReviewedIsToReview(): void
    {
        self::assertSame('to_review', c2pa_check_officer_download_state(self::row('location'), 'general'));
    }

    #[Test]
    public function ac4AMarkThatCountsIsClear(): void
    {
        self::assertSame(
            'clear',
            c2pa_check_officer_download_state(self::row('location', 'done', '2026-12-11 09:00:00'), 'general')
        );
    }

    #[Test]
    public function ac4BelowHighIsClear(): void
    {
        self::assertSame('clear', c2pa_check_officer_download_state(self::row('rights'), 'general'));
        self::assertSame('clear', c2pa_check_officer_download_state(self::row(null), 'general'));
    }

    #[Test]
    public function ac4TheProfileDecidesTheLevel(): void
    {
        self::assertSame('clear', c2pa_check_officer_download_state(self::row('device_serial'), 'general'));
        self::assertSame('to_review', c2pa_check_officer_download_state(self::row('device_serial'), 'source'));
    }

    #[Test]
    public function ac4UnknownFindingsAreNotChecked(): void
    {
        self::assertSame('not_checked', c2pa_check_officer_download_state(self::row('location', 'error'), 'general'));
        self::assertSame('not_checked', c2pa_check_officer_download_state(self::row(null, null), 'general'));
        self::assertSame(
            'not_checked',
            c2pa_check_officer_download_state(['findings' => 'not json'] + self::row(null), 'general')
        );
    }

    // --- AC4: what a user's download gives, per setting (SPEC-026 to SPEC-030) ---

    /** @return iterable<string, array{string, bool|null, bool, string, string, string}> */
    public static function forms(): iterable
    {
        yield 'off' => ['off', null, false, 'jpg', 'linked', 'original'];
        yield 'warn' => ['warn', null, false, 'jpg', 'linked', 'warned'];
        yield 'block' => ['block', null, false, 'jpg', 'linked', 'blocked'];
        yield 'clean, JPEG' => ['clean', null, false, 'jpg', 'linked', 'cleaned'];
        yield 'clean, upper case' => ['clean', null, false, 'TIF', 'linked', 'cleaned'];
        yield 'clean, GIF' => ['clean', null, false, 'gif', 'linked', 'blocked_format'];
        yield 'clean and sign' => ['clean_sign', true, false, 'png', 'linked', 'signed'];
        yield 'clean and sign, linked' => ['clean_sign', true, true, 'webp', 'linked', 'linked'];
        yield 'clean and sign, not linkable' => ['clean_sign', true, true, 'jpg', 'not_valid', 'signed'];
        yield 'clean and sign, expired without lists' => ['clean_sign', true, true, 'jpg', 'expired', 'signed'];
        yield 'clean and sign, action text' => ['clean_sign', true, true, 'jpg', 'action_text', 'signed'];
        yield 'clean and sign, GIF' => ['clean_sign', true, true, 'gif', 'linked', 'blocked_format'];
        yield 'signing does not work (SPEC-029 AC5)' => ['clean_sign', false, true, 'jpg', 'linked', 'blocked'];
        yield 'signing does not work, GIF: blocked as well' => ['clean_sign', false, true, 'gif', 'linked', 'blocked'];
    }

    #[Test]
    #[DataProvider('forms')]
    public function ac4TheForm(
        string $mode,
        ?bool $signs,
        bool $link,
        string $extension,
        string $prediction,
        string $form,
    ): void {
        self::assertSame($form, c2pa_check_officer_download_form($mode, $signs, $link, $extension, $prediction));
    }

    #[Test]
    public function ac4ARowCountedInTheSetting(): void
    {
        $none = ['to_review' => 0, 'not_checked' => 0, 'forms' => []];
        $setting = self::setting('clean_sign', true, true);
        $gif = ['file_extension' => 'gif'] + self::row('location');
        $notLinked = ['status' => 'invalid'] + self::row('location');

        self::assertSame(
            ['to_review' => 1, 'not_checked' => 0, 'forms' => ['linked' => 1]],
            c2pa_check_officer_add_download_row($none, self::row('location'), $setting, 'general')
        );
        self::assertSame(
            ['to_review' => 1, 'not_checked' => 0, 'forms' => ['blocked_format' => 1]],
            c2pa_check_officer_add_download_row($none, $gif, $setting, 'general')
        );
        self::assertSame(
            ['to_review' => 1, 'not_checked' => 0, 'forms' => ['signed' => 1]],
            c2pa_check_officer_add_download_row($none, $notLinked, $setting, 'general')
        );
        self::assertSame(
            ['to_review' => 1, 'not_checked' => 0, 'forms' => ['signed' => 1]],
            c2pa_check_officer_add_download_row(
                $none,
                ['status' => 'trusted', 'without_lists' => 'expired'] + self::row('location'),
                $setting,
                'general'
            ),
            'SPEC-035 AC10'
        );
        self::assertSame(
            ['to_review' => 0, 'not_checked' => 1, 'forms' => ['cleaned' => 1]],
            c2pa_check_officer_add_download_row($none, self::row(null, null), self::setting('clean'), 'general')
        );
        self::assertSame($none, c2pa_check_officer_add_download_row($none, self::row('rights'), $setting, 'general'));
        self::assertSame(
            ['to_review' => 1, 'not_checked' => 0, 'forms' => ['linked' => 1]],
            c2pa_check_officer_add_download_row($none, self::row('device_serial'), $setting, 'source'),
            'the profile'
        );
    }

    #[Test]
    public function ac4CountedPerStateAndForm(): void
    {
        $downloads = ['to_review' => 0, 'not_checked' => 0, 'forms' => []];
        $counted = [['to_review', 'cleaned'], ['to_review', 'blocked_format'], ['not_checked', 'cleaned'],
            ['clear', 'cleaned']];
        foreach ($counted as [$state, $form]) {
            $downloads = c2pa_check_officer_add_download($downloads, $state, $form);
        }

        self::assertSame(
            ['to_review' => 2, 'not_checked' => 1, 'forms' => ['cleaned' => 2, 'blocked_format' => 1]],
            $downloads
        );
    }

    // --- AC4: reading ---

    #[Test]
    public function ac4TheRowsWithTheirExtension(): void
    {
        c2pa_check_report_rows_page(0, 10, null, true);
        self::assertStringContainsString(
            'v.file_sha256, v.without_lists, r.file_extension FROM resource r',
            FakeResourceSpace::$queries[0]['sql']
        );
        c2pa_check_report_rows_page(0, 10);
        self::assertStringNotContainsString('file_extension FROM', FakeResourceSpace::$queries[1]['sql']);
    }

    #[Test]
    public function ac4TheResourcesNotYetChecked(): void
    {
        FakeResourceSpace::$resourceRows = [['ref' => '5', 'file_extension' => 'gif']];

        self::assertSame([['ref' => '5', 'file_extension' => 'gif']], c2pa_check_officer_unchecked_rows(44));
        self::assertSame(
            'SELECT r.ref, v.status, p.status pstatus, p.findings, r.geo_lat, r.geo_long, v.file_sha256,'
                . ' r.file_extension FROM resource r'
                . ' LEFT JOIN c2pa_check_verification v ON v.resource = r.ref'
                . ' LEFT JOIN c2pa_check_privacy p ON p.resource = r.ref'
                . ' WHERE r.ref > 0 AND r.ref IN (SELECT resource FROM collection_resource WHERE collection = ?)'
                . " AND TRIM(IFNULL(r.file_extension, '')) <> ''"
                . ' AND (v.resource IS NULL OR p.resource IS NULL)',
            FakeResourceSpace::$queries[0]['sql']
        );
        self::assertSame(['i', 44], FakeResourceSpace::$queries[0]['parameters']);
    }

    #[Test]
    public function ac7NotYetCheckedCannotBeRead(): void
    {
        FakeResourceSpace::$queryThrowsFor = 'v.resource IS NULL';
        self::assertNull(c2pa_check_officer_unchecked_rows(null));
    }

    // --- AC4: the part ---

    /** @return array{mode: string, signs: bool|null, link: bool, unchanged: bool} */
    private static function setting(
        string $mode,
        ?bool $signs = null,
        bool $link = false,
        bool $unchanged = false,
    ): array {
        return ['mode' => $mode, 'signs' => $signs, 'link' => $link, 'unchanged' => $unchanged];
    }

    #[Test]
    public function ac4ThePartWithClean(): void
    {
        $html = c2pa_check_render_officer_downloads(
            self::setting('clean', null, false, true),
            ['to_review' => 3, 'not_checked' => 1, 'forms' => ['cleaned' => 3, 'blocked_format' => 1]],
            self::lang()
        );

        self::assertSame(
            '<div class="c2pa-check-officer-part" data-c2pa-officer="downloads"><h2>Downloads</h2>'
                . '<p>What a user&#039;s download of the original would give today, for the resources that the'
                . ' download setting acts on. Administrators always get the original. This is not a record of what'
                . ' was downloaded: the plugin keeps none.</p>'
                . '<table class="InfoTable">'
                . '<tr><th>Downloads of files with personal data of level High that have not been reviewed</th>'
                . '<td data-c2pa-officer-setting="clean">Clean</td></tr>'
                . '<tr><th>Download files with Content Credentials unchanged</th>'
                . '<td data-c2pa-officer-unchanged="on">On</td></tr>'
                . '</table>'
                . '<table class="InfoTable">'
                . '<tr><th>Level High, not reviewed</th><td data-count="guard-to_review">3</td></tr>'
                . '<tr><th>Not checked, or the check failed</th><td data-count="guard-not_checked">1</td></tr>'
                . '</table>'
                . '<h3>What a user&#039;s download gives</h3><table class="InfoTable">'
                . '<tr><th>A copy without personal data in its metadata</th><td data-count="form-cleaned">3</td></tr>'
                . '<tr><th>Nothing: the format cannot be cleaned</th><td data-count="form-blocked_format">1</td></tr>'
                . '</table>'
                . '<p>A copy is made and checked at the download itself; when that fails, nothing is sent.</p>'
                . '<p>These ways to a file are not stopped: the file&#039;s address in the filestore, the API when'
                . ' $hide_real_filepath is off, alternative files in a collection, IIIF, and other plugins. Only the'
                . ' web server can close the first.</p></div>',
            $html
        );
    }

    /** @return iterable<string, array{array{mode: string, signs: bool|null, link: bool, unchanged: bool}, list<string>}> */
    public static function rows(): iterable
    {
        yield 'off' => [self::setting('off'), ['original']];
        yield 'warn' => [self::setting('warn'), ['warned']];
        yield 'block' => [self::setting('block'), ['blocked']];
        yield 'clean and sign' => [self::setting('clean_sign', true), ['signed', 'blocked_format']];
        yield 'clean and sign, linked' => [
            self::setting('clean_sign', true, true),
            ['linked', 'signed', 'blocked_format'],
        ];
        yield 'signing does not work' => [self::setting('clean_sign', false, true), ['blocked']];
    }

    /** @param array{mode: string, signs: bool|null, link: bool, unchanged: bool} $setting
     *  @param list<string> $forms */
    #[Test]
    #[DataProvider('rows')]
    public function ac4TheFormsOfEachSettingAlsoWhenNone(array $setting, array $forms): void
    {
        $html = c2pa_check_render_officer_downloads(
            $setting,
            ['to_review' => 0, 'not_checked' => 0, 'forms' => []],
            self::lang()
        );

        preg_match_all('/data-count="form-([a-z_]+)">0</', $html, $found);
        self::assertSame($forms, $found[1]);
        self::assertStringContainsString('data-c2pa-officer-setting="' . $setting['mode'] . '"', $html);
    }

    #[Test]
    public function ac4CleanAndSignNamesTheLinkAndWhetherSigningWorks(): void
    {
        $working = c2pa_check_render_officer_downloads(self::setting('clean_sign', true, true), null, self::lang());
        self::assertStringContainsString(
            '<td data-c2pa-officer-setting="clean_sign">Clean and sign</td>',
            $working
        );
        self::assertStringContainsString('<td data-c2pa-officer-link-on="on">On</td>', $working);
        self::assertStringNotContainsString('data-c2pa-officer-signing-broken', $working);

        $broken = c2pa_check_render_officer_downloads(self::setting('clean_sign', false, false), null, self::lang());
        self::assertStringContainsString('<td data-c2pa-officer-link-on="off">Off</td>', $broken);
        self::assertStringContainsString(
            '<p data-c2pa-officer-signing-broken>Signing does not work now, so every one of these downloads is'
                . ' blocked.</p>',
            $broken
        );

        $clean = c2pa_check_render_officer_downloads(self::setting('clean'), null, self::lang());
        self::assertStringNotContainsString('data-c2pa-officer-link-on', $clean);
    }

    #[Test]
    public function ac7TheNumbersCannotBeRead(): void
    {
        $html = c2pa_check_render_officer_downloads(self::setting('block'), null, self::lang());

        self::assertStringContainsString('<td data-c2pa-officer-setting="block">Block</td>', $html);
        self::assertStringContainsString(
            '<p data-c2pa-officer-unreadable>The stored results could not be read.</p>',
            $html
        );
        self::assertStringNotContainsString('data-count=', $html);
    }

    #[Test]
    public function ac9InDutch(): void
    {
        $html = c2pa_check_render_officer_downloads(
            self::setting('clean_sign', false, true),
            ['to_review' => 1, 'not_checked' => 0, 'forms' => ['blocked' => 1]],
            self::lang('nl')
        );

        foreach (
            ['<h2>Downloads</h2>', 'Wat een download van het origineel door een gebruiker vandaag zou opleveren',
                '<th>Niveau Hoog, niet beoordeeld</th>', '<th>Niet gecontroleerd, of de controle mislukte</th>',
                '<h3>Wat een download van een gebruiker oplevert</h3>', '<th>Niets: geblokkeerd</th>',
                'Ondertekenen werkt nu niet, dus al deze downloads worden geblokkeerd.',
                '<th>Koppelen aan het origineel</th>'] as $text
        ) {
            self::assertStringContainsString($text, $html);
        }
    }
}
