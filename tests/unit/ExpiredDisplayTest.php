<?php

declare(strict_types=1);

namespace C2paCheck\Tests\Unit;

use C2paCheck\Tests\Unit\Fixtures\FakeResourceSpace;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

/**
 * SPEC-013 AC4 and AC5: the verdict `expired` in the panel (English and
 * Dutch, with the time-stamp sentence and the download line), in the view
 * hook, and in the report and the CSV.
 */
#[Group('SPEC-013')]
#[RunTestsInSeparateProcesses]
final class ExpiredDisplayTest extends TestCase
{
    private const PLUGIN = __DIR__ . '/../../plugin/c2pa_check';
    private const SIGNED_AT = '2026-04-25 09:46:07';

    protected function setUp(): void
    {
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

    /** @return array<string, string|null> */
    private static function row(string $timestamp = 'untrusted', ?string $signedAt = self::SIGNED_AT): array
    {
        return [
            'status' => 'expired',
            'format' => 'jpeg',
            'failure_codes' => '[{"code":"signingCredential.expired","url":"u"},'
                . '{"code":"signingCredential.untrusted","url":"u"}]',
            'error' => null,
            'file_sha256' => str_repeat('ab', 32),
            'verifier_version' => '0.13.0',
            'verified_at' => '2026-12-09 12:00:00',
            'timestamp_status' => $timestamp,
            'signed_at' => $signedAt,
        ];
    }

    private static function text(string $html): string
    {
        return html_entity_decode(strip_tags($html), ENT_QUOTES | ENT_HTML5, 'UTF-8');
    }

    // --- AC4: panel ---

    #[Test]
    public function ac4ExpiredWithAnUntrustedTimeStamp(): void
    {
        $lang = self::lang();
        $html = c2pa_check_render_panel(self::row(), $lang, false);

        self::assertStringContainsString('data-c2pa-status="expired"', $html);
        self::assertStringContainsString('icon-shield-half', $html);
        self::assertStringContainsString(htmlspecialchars($lang['c2pa_check_status_expired']), $html);
        self::assertStringContainsString('data-c2pa-timestamp="untrusted"', $html);
        self::assertStringContainsString(self::SIGNED_AT, self::text($html));
        self::assertStringContainsString(
            str_replace('%s', self::SIGNED_AT, $lang['c2pa_check_timestamp_untrusted']),
            self::text($html)
        );
        self::assertStringContainsString('data-code="signingCredential.expired"', $html);
        self::assertStringContainsString($lang['c2pa_check_code_signingCredential.expired'], self::text($html));
        self::assertStringNotContainsString($lang['c2pa_check_status_invalid'], self::text($html));
        self::assertStringNotContainsString('changed after signing', self::text($html));
    }

    #[Test]
    public function ac4ExpiredWithoutATimeStamp(): void
    {
        $lang = self::lang();
        $html = c2pa_check_render_panel(self::row('none', null), $lang, false);

        self::assertStringContainsString('data-c2pa-timestamp="none"', $html);
        self::assertStringContainsString($lang['c2pa_check_timestamp_none'], self::text($html));
        self::assertStringNotContainsString('data-c2pa-timestamp="untrusted"', $html);
    }

    #[Test]
    public function ac4AnUnreadableSigningTimeIsNotShown(): void
    {
        $lang = self::lang();
        foreach (['yesterday', '<b>2026</b>', null] as $signedAt) {
            $html = c2pa_check_render_panel(self::row('untrusted', $signedAt), $lang, false);

            self::assertStringContainsString('data-c2pa-timestamp="untrusted-undated"', $html);
            self::assertStringContainsString($lang['c2pa_check_timestamp_untrusted_undated'], self::text($html));
            self::assertStringNotContainsString('<b>', $html);
        }
    }

    #[Test]
    public function ac4OtherTimeStampValuesAddNoSentence(): void
    {
        foreach (['trusted', 'maybe', null] as $timestamp) {
            $row = self::row('none');
            $row['timestamp_status'] = $timestamp;
            $html = c2pa_check_render_panel($row, self::lang(), false);
            self::assertStringContainsString('data-c2pa-status="expired"', $html);
            self::assertStringNotContainsString('data-c2pa-timestamp', $html);
        }
    }

    #[Test]
    public function ac4OnlyTheExpiredVerdictGetsATimeStampSentence(): void
    {
        $row = ['status' => 'valid', 'failure_codes' => '[]'] + self::row();
        self::assertStringNotContainsString('data-c2pa-timestamp', c2pa_check_render_panel($row, self::lang(), false));
        $row = ['status' => 'invalid'] + self::row();
        self::assertStringNotContainsString('data-c2pa-timestamp', c2pa_check_render_panel($row, self::lang(), false));
    }

    #[Test]
    public function ac4TheCodeTextIsTrueWithoutATrustedTimeStamp(): void
    {
        $text = self::lang()['c2pa_check_code_signingCredential.expired'];

        self::assertStringNotContainsString('at the time of signing', $text);
        self::assertStringContainsString("today's date", $text);
    }

    #[Test]
    public function ac4Dutch(): void
    {
        $nl = self::lang('nl');
        $html = c2pa_check_render_panel(self::row(), $nl, false);

        self::assertStringContainsString(htmlspecialchars($nl['c2pa_check_status_expired']), $html);
        self::assertStringContainsString(
            str_replace('%s', self::SIGNED_AT, $nl['c2pa_check_timestamp_untrusted']),
            self::text($html)
        );
        foreach (
            ['c2pa_check_status_expired', 'c2pa_check_timestamp_untrusted', 'c2pa_check_timestamp_untrusted_undated',
                'c2pa_check_timestamp_none', 'c2pa_check_report_verdict_expired',
                'c2pa_check_code_signingCredential.expired'] as $key
        ) {
            self::assertNotSame(self::lang()[$key], $nl[$key], "$key is translated");
        }
    }

    #[Test]
    public function ac4TheDownloadLineIsShownAsForValid(): void
    {
        $html = c2pa_check_render_panel(self::row(), self::lang(), true, null, null, 'can-break', '/setup');

        self::assertStringContainsString('data-c2pa-download-line="can-break"', $html);
    }

    #[Test]
    public function ac4TheViewHookReadsTheTimeStampAndAsksAboutDownloads(): void
    {
        require_once __DIR__ . '/fixtures/resourcespace/FakeResourceSpace.php';
        require_once __DIR__ . '/fixtures/resourcespace/fakes.php';
        require_once self::PLUGIN . '/hooks/view.php';
        FakeResourceSpace::reset('');
        $GLOBALS['lang'] = self::lang();
        $GLOBALS['ref'] = '38';
        $GLOBALS['k'] = '';
        $GLOBALS['exiftool_write'] = false;
        $GLOBALS['exiftool_write_option'] = false;
        $GLOBALS['force_exiftool_write_metadata'] = false;
        $GLOBALS['exiftool_remove_existing'] = true;
        $GLOBALS['exiftool_no_process'] = [];
        $GLOBALS['baseurl_short'] = '/rs/';
        FakeResourceSpace::$selectRows = [self::row()];
        FakeResourceSpace::$resourceRows = [['geo_lat' => null, 'geo_long' => null, 'file_extension' => 'jpg']];
        FakeResourceSpace::$permissions = ['a'];

        ob_start();
        try {
            HookC2pa_checkViewCustompanels();
        } finally {
            $html = (string) ob_get_clean();
        }

        self::assertStringContainsString('timestamp_status, signed_at', FakeResourceSpace::$queries[0]['sql']);
        self::assertStringContainsString('data-c2pa-timestamp="untrusted"', $html);
        self::assertStringContainsString('data-c2pa-download-line="can-break"', $html);
    }

    // --- AC5: report and CSV ---

    #[Test]
    public function ac5TheReportCountsAndListsExpired(): void
    {
        $rows = [
            ['ref' => '3', 'status' => 'expired', 'pstatus' => 'done', 'findings' => '[]',
                'geo_lat' => null, 'geo_long' => null, 'verified_at' => '2026-12-09 12:00:00'],
            ['ref' => '4', 'status' => 'valid', 'pstatus' => 'done', 'findings' => '[]',
                'geo_lat' => null, 'geo_long' => null, 'verified_at' => '2026-12-09 12:00:00'],
        ];

        $report = c2pa_check_report_build($rows);

        self::assertSame(1, $report['verdicts']['expired']);
        self::assertSame(1, $report['verdicts']['valid']);
        self::assertSame(0, $report['verdicts']['error']);
        self::assertCount(1, $report['list']);
        self::assertSame(['ref' => 3, 'verdict' => 'expired'], array_slice($report['list'][0], 0, 2));

        $lang = self::lang();
        $scope = ['in_scope' => 2, 'checked' => 2, 'not_checked' => 0, 'without_file' => 0];
        $summary = c2pa_check_report_summary($scope, $report, $lang);
        $cell = '<th>Certificate expired</th><td data-count="verdict-expired">1</td>';
        self::assertStringContainsString($cell, $summary);
        self::assertSame('Certificate expired', $lang['c2pa_check_report_verdict_expired']);

        self::assertSame("3,expired,,no,2026-12-09 12:00:00,,\r\n", c2pa_check_report_csv_line($report['list'][0]));
    }
}
