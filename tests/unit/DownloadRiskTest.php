<?php

declare(strict_types=1);

namespace C2paCheck\Tests\Unit;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

/**
 * SPEC-005 AC1-AC4 and AC6: which settings make downloads of originals
 * change files (release 11.0 r30336: pages/download.php around line 270,
 * write_metadata() and stripMetadata() in include/resource_functions.php),
 * and the setup page section that says so. The real downloads are checked by
 * tests/integration/download-warnings.sh (AC5).
 */
#[Group('SPEC-005')]
final class DownloadRiskTest extends TestCase
{
    protected function setUp(): void
    {
        require_once __DIR__ . '/../../plugin/c2pa_check/include/download_risk.php';
        require_once __DIR__ . '/../../plugin/c2pa_check/include/setup_page.php';
    }

    /**
     * The defaults of include/config.default.php, with changes.
     *
     * @param array<string, mixed> $changes
     * @return array<string, mixed>
     */
    private static function settings(array $changes = []): array
    {
        return array_replace([
            'exiftool_write' => true,
            'exiftool_write_option' => false,
            'force_exiftool_write_metadata' => false,
            'exiftool_remove_existing' => false,
            'exiftool_no_process' => ['aaf', 'png', 'eps'],
        ], $changes);
    }

    /** @return iterable<string, array{array<string, mixed>, ?string, int, list<string>}> */
    public static function cases(): iterable
    {
        // AC1
        yield 'defaults, all mapped fields read-only' => [[], null, 0, []];
        yield 'defaults, global write option on, all read-only' => [['exiftool_write_option' => true], null, 0, []];
        // AC2
        $stripOnly = ['exiftool_write' => false, 'exiftool_remove_existing' => true];
        yield 'strip without writing' => [$stripOnly, null, 0, ['strip']];
        yield 'strip without writing ignores writable fields' => [$stripOnly, null, 3, ['strip']];
        yield 'strip while users can write' => [['exiftool_remove_existing' => true], null, 0, ['strip']];
        yield 'strip and write optional' =>
            [['exiftool_remove_existing' => true], null, 2, ['strip', 'write_optional']];
        yield 'strip but writing forced off' => [
            ['exiftool_remove_existing' => true, 'force_exiftool_write_metadata' => true], null, 2, [],
        ];
        // AC3
        yield 'write optional' => [[], null, 1, ['write_optional']];
        yield 'write optional, global option on' =>
            [['exiftool_write_option' => true], null, 1, ['write_optional']];
        yield 'writing off altogether' => [['exiftool_write' => false], null, 5, []];
        // AC4
        yield 'write forced on' => [
            ['force_exiftool_write_metadata' => true, 'exiftool_write_option' => true], null, 1, ['write_forced'],
        ];
        yield 'write forced on, nothing writable' => [
            ['force_exiftool_write_metadata' => true, 'exiftool_write_option' => true], null, 0, [],
        ];
        yield 'write forced off' => [['force_exiftool_write_metadata' => true], null, 4, []];
        yield 'forced on with strip' => [[
            'force_exiftool_write_metadata' => true,
            'exiftool_write_option' => true,
            'exiftool_remove_existing' => true,
        ], null, 1, ['strip', 'write_forced']];
        // the extension (resource page, SPEC-005 AC9)
        yield 'extension not processed: no write' => [[], 'png', 3, []];
        yield 'extension not processed, case ignored' => [[], 'PNG', 3, []];
        yield 'extension not processed: strip path without writing still strips' => [$stripOnly, 'png', 0, ['strip']];
        yield 'extension not processed: no strip through writing' =>
            [['exiftool_remove_existing' => true], 'png', 3, []];
        yield 'extension processed' => [[], 'jpg', 1, ['write_optional']];
    }

    /**
     * @param array<string, mixed> $changes
     * @param list<string>         $expected
     */
    #[Test]
    #[DataProvider('cases')]
    public function causes(array $changes, ?string $extension, int $writable, array $expected): void
    {
        self::assertSame($expected, c2pa_check_download_causes(self::settings($changes), $extension, $writable));
    }

    /** @return iterable<string, array{array<string, mixed>, ?int}> */
    public static function unreadable(): iterable
    {
        yield 'missing setting' => [array_diff_key(self::settings(), ['exiftool_write' => 1]), 0];
        yield 'setting null' => [self::settings(['exiftool_remove_existing' => null]), 0];
        yield 'setting a string' => [self::settings(['exiftool_write' => 'yes']), 0];
        yield 'setting an int' => [self::settings(['force_exiftool_write_metadata' => 1]), 0];
        yield 'no_process not an array' => [self::settings(['exiftool_no_process' => 'png']), 0];
        yield 'no_process with a non-string' => [self::settings(['exiftool_no_process' => ['png', 3]]), 0];
        yield 'field count unknown' => [self::settings(), null];
        yield 'field count negative' => [self::settings(), -1];
    }

    /** @param array<string, mixed> $settings */
    #[Test]
    #[DataProvider('unreadable')]
    public function ac6UnreadableSettingsGiveNull(array $settings, ?int $writable): void
    {
        self::assertNull(c2pa_check_download_causes($settings, null, $writable));
    }

    /** @return array<string, string> */
    private static function lang(): array
    {
        $lang = [];
        require __DIR__ . '/../../plugin/c2pa_check/languages/en.php';
        /** @var array<string, string> $lang */
        return $lang;
    }

    private static function t(string $key): string
    {
        return htmlspecialchars(self::lang()[$key], ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
    }

    #[Test]
    public function ac1NoCauseSaysUnchanged(): void
    {
        $html = c2pa_check_render_downloads([], self::lang());

        self::assertStringContainsString('data-c2pa-downloads="unchanged"', $html);
        self::assertStringContainsString(self::t('c2pa_check_downloads_title'), $html);
        self::assertStringContainsString(self::t('c2pa_check_downloads_unchanged'), $html);
        self::assertStringNotContainsString('data-cause=', $html);
        self::assertStringContainsString(self::t('c2pa_check_downloads_no_process'), $html);
    }

    #[Test]
    public function ac2ToAc4CausesAreListedWithTheirAdviceInOrder(): void
    {
        $html = c2pa_check_render_downloads(['strip', 'write_optional'], self::lang());

        self::assertStringContainsString('data-c2pa-downloads="can-break"', $html);
        self::assertStringContainsString(self::t('c2pa_check_downloads_can_break'), $html);
        preg_match_all('/data-cause="([a-z_]+)"/', $html, $m);
        self::assertSame(['strip', 'write_optional'], $m[1]);
        self::assertStringContainsString(self::t('c2pa_check_downloads_cause_strip'), $html);
        self::assertStringContainsString(self::t('c2pa_check_downloads_cause_write_optional'), $html);
        self::assertStringNotContainsString(self::t('c2pa_check_downloads_unchanged'), $html);
    }

    #[Test]
    public function ac4WriteForcedHasItsOwnAdvice(): void
    {
        $html = c2pa_check_render_downloads(['write_forced'], self::lang());

        self::assertStringContainsString(self::t('c2pa_check_downloads_cause_write_forced'), $html);
    }

    #[Test]
    public function ac6NullSaysTheSettingsCouldNotBeChecked(): void
    {
        $html = c2pa_check_render_downloads(null, self::lang());

        self::assertStringContainsString('data-c2pa-downloads="unknown"', $html);
        self::assertStringContainsString(self::t('c2pa_check_downloads_unknown'), $html);
        self::assertStringNotContainsString(self::t('c2pa_check_downloads_unchanged'), $html);
    }

    #[Test]
    public function unknownCausesAreNotShown(): void
    {
        $html = c2pa_check_render_downloads(['<script>', 'strip'], self::lang());

        self::assertStringNotContainsString('script', $html);
        self::assertSame(1, substr_count($html, 'data-cause='));
    }

    #[Test]
    public function ac10EveryStringIsEscaped(): void
    {
        $lang = self::lang();
        foreach (array_keys($lang) as $key) {
            if (str_starts_with($key, 'c2pa_check_downloads_')) {
                $lang[$key] = '<b>&' . $key;
            }
        }

        $html = c2pa_check_render_downloads(['strip', 'write_forced', 'write_optional'], $lang)
            . c2pa_check_render_downloads(null, $lang) . c2pa_check_render_downloads([], $lang);

        self::assertStringNotContainsString('<b>', $html);
        self::assertStringContainsString('&lt;b&gt;&amp;c2pa_check_downloads_', $html);
    }
}
