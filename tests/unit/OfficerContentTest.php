<?php

declare(strict_types=1);

namespace C2paCheck\Tests\Unit;

use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

/**
 * SPEC-032 step 4 at unit level: the parts on shared serial numbers and
 * certificates and on what the report does not say (AC1, AC7, AC9), and the
 * print rules (AC5). The page in ResourceSpace is tested by
 * tests/integration/officer.sh and officer-errors.sh.
 */
#[Group('SPEC-032')]
#[RunTestsInSeparateProcesses]
final class OfficerContentTest extends TestCase
{
    private const PLUGIN = __DIR__ . '/../../plugin/c2pa_check';
    private const SUMMARY = ['serial' => ['resources' => 5, 'largest' => 3],
        'certificate' => ['resources' => 4, 'largest' => 2]];

    protected function setUp(): void
    {
        require_once self::PLUGIN . '/include/officer.php';
        require_once self::PLUGIN . '/include/linkability.php';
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
    public function ac1SharedAsTheReportShowsIt(): void
    {
        foreach ([true, false] as $collection) {
            self::assertSame(
                '<div class="c2pa-check-officer-part" data-c2pa-officer="same">'
                    . c2pa_check_render_link_report(self::SUMMARY, $collection, self::lang()) . '</div>',
                c2pa_check_render_officer_same(true, self::SUMMARY, $collection, self::lang())
            );
        }
    }

    #[Test]
    public function ac7SharedCannotBeRead(): void
    {
        $html = c2pa_check_render_officer_same(true, null, false, self::lang());

        self::assertStringContainsString('data-c2pa-same-report="unreadable"', $html);
        self::assertStringContainsString(
            'Which resources share a serial number or certificate could not be read.',
            $html
        );
        self::assertStringNotContainsString('data-count=', $html);
    }

    #[Test]
    public function ac1ComparingIsOffAndWhy(): void
    {
        $html = c2pa_check_render_officer_same(false, null, false, self::lang());

        self::assertStringStartsWith(
            '<div class="c2pa-check-officer-part" data-c2pa-officer="same">'
                . '<h2>Shared serial numbers and certificates</h2><p data-c2pa-same-off>'
                . 'Comparing serial numbers and certificates across files is off: ResourceSpace has no secret key',
            $html
        );
        self::assertStringNotContainsString('unreadable', $html);
    }

    #[Test]
    public function ac1WhatTheReportDoesNotSay(): void
    {
        self::assertSame(
            '<div class="c2pa-check-officer-part" data-c2pa-officer="limits">'
                . '<h2>What this report does not say</h2><ul>'
                . '<li>It shows the state on the date above, not what was downloaded before.</li>'
                . '<li>It shows which kinds of personal data were found, never the values themselves.</li>'
                . '<li>The levels are the plugin&#039;s own choice, not a legal assessment.</li></ul></div>',
            c2pa_check_render_officer_limits(self::lang())
        );
    }

    #[Test]
    public function ac9InDutch(): void
    {
        self::assertSame(
            '<div class="c2pa-check-officer-part" data-c2pa-officer="limits">'
                . '<h2>Wat dit rapport niet zegt</h2><ul>'
                . '<li>Het toont de stand op de datum hierboven, niet wat er eerder is gedownload.</li>'
                . '<li>Het toont welke soorten persoonsgegevens zijn gevonden, nooit de waarden zelf.</li>'
                . '<li>De niveaus zijn de eigen keuze van de module, geen juridisch oordeel.</li></ul></div>',
            c2pa_check_render_officer_limits(self::lang('nl'))
        );
    }

    #[Test]
    public function ac5ThePrintStyleSheetIsForPrintOnly(): void
    {
        self::assertSame(
            '<link rel="stylesheet" type="text/css" media="print" data-c2pa-officer-print'
                . ' href="/rs/plugins/c2pa_check/css/print.css?css_reload_key=a&amp;b">',
            c2pa_check_render_officer_print('/rs/', 'a&b')
        );
    }

    #[Test]
    public function ac5OnlyTheReportIsPrinted(): void
    {
        $css = (string) file_get_contents(self::PLUGIN . '/css/print.css');
        self::assertMatchesRegularExpression(
            '/body > \*:not\(#UICenter\),\s*\.c2pa-check-officer a \{\s*display: none !important;/',
            $css
        );
        self::assertMatchesRegularExpression('/\.c2pa-check-officer h2,[^{]*\{\s*break-after: avoid;/', $css);
        self::assertMatchesRegularExpression(
            '/#CentralSpace \{\s*display: block !important;/',
            $css,
            'ResourceSpace makes it an inline-block, which a browser cuts through at the foot of a sheet'
        );
        self::assertStringNotContainsString('@', $css, 'nothing imported');
    }
}
