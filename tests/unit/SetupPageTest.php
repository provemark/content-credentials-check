<?php

declare(strict_types=1);

namespace C2paCheck\Tests\Unit;

use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

/**
 * SPEC-001 AC3, AC5-AC7: what the setup page shows for an environment result.
 *
 * @phpstan-type EnvironmentCheck array{id: string, ok: bool|null, reason: string, value: string}
 * @phpstan-type EnvironmentResult array{operational: bool, checks: list<EnvironmentCheck>}
 */
#[Group('SPEC-001')]
final class SetupPageTest extends TestCase
{
    protected function setUp(): void
    {
        require_once __DIR__ . '/../../plugin/c2pa_check/include/setup_page.php';
    }

    /** @return array<string, string> */
    private static function lang(): array
    {
        $lang = [];
        require __DIR__ . '/../../plugin/c2pa_check/languages/en.php';
        /** @var array<string, string> $lang */
        return $lang;
    }

    /** @return EnvironmentResult */
    private static function allOk(): array
    {
        $checks = [];
        $values = ['php' => '8.3.6', 'openssl' => '', 'mbstring' => '', 'verifier' => '0.12.1', 'exiftool' => '12.76'];
        foreach ($values as $id => $value) {
            $checks[] = ['id' => $id, 'ok' => true, 'reason' => 'ok', 'value' => $value];
        }
        return ['operational' => true, 'checks' => $checks];
    }

    #[Test]
    public function ac3OperationalEnvironmentShowsEveryCheckAsPassed(): void
    {
        $html = c2pa_check_render_environment(self::allOk(), self::lang());

        self::assertStringContainsString('data-operational="yes"', $html);
        self::assertStringContainsString(self::lang()['c2pa_check_operational'], $html);
        foreach (['php', 'openssl', 'mbstring', 'verifier', 'exiftool'] as $id) {
            self::assertStringContainsString('data-check="' . $id . '" data-ok="yes"', $html);
        }
        self::assertStringContainsString('>8.3.6<', $html);
        self::assertStringContainsString('>0.12.1<', $html);
        self::assertStringContainsString('>12.76<', $html);
    }

    #[Test]
    public function ac5FailedAndNotAttemptedChecksAreShownWithTheirReason(): void
    {
        $result = self::allOk();
        $result['operational'] = false;
        $result['checks'][0] = ['id' => 'php', 'ok' => false, 'reason' => 'too_old', 'value' => '8.2.20'];
        $result['checks'][3] = ['id' => 'verifier', 'ok' => null, 'reason' => 'not_attempted', 'value' => ''];
        $lang = self::lang();

        $html = c2pa_check_render_environment($result, $lang);

        self::assertStringContainsString('data-operational="no"', $html);
        self::assertStringContainsString($lang['c2pa_check_not_operational'], $html);
        self::assertStringContainsString('data-check="php" data-ok="no"', $html);
        self::assertStringContainsString($lang['c2pa_check_reason_too_old'], $html);
        self::assertStringContainsString('data-check="verifier" data-ok="not-attempted"', $html);
        self::assertStringContainsString($lang['c2pa_check_reason_not_attempted'], $html);
    }

    #[Test]
    public function everyReasonAndCheckHasAnEnglishString(): void
    {
        $lang = self::lang();
        $reasons = [
            'ok', 'too_old', 'missing', 'mismatch', 'elsewhere',
            'not_loadable', 'not_attempted', 'not_found', 'not_working',
        ];
        foreach ($reasons as $reason) {
            self::assertArrayHasKey('c2pa_check_reason_' . $reason, $lang);
        }
        foreach (['php', 'openssl', 'mbstring', 'verifier', 'exiftool'] as $id) {
            self::assertArrayHasKey('c2pa_check_check_' . $id, $lang);
        }
    }

    #[Test]
    public function valuesAndStringsAreEscaped(): void
    {
        $result = self::allOk();
        $result['checks'][0] = ['id' => 'php', 'ok' => true, 'reason' => 'ok', 'value' => '<script>x</script>'];
        $lang = self::lang();
        $lang['c2pa_check_check_php'] = 'PHP "quoted" & <b>';

        $html = c2pa_check_render_environment($result, $lang);

        self::assertStringNotContainsString('<script>', $html);
        self::assertStringContainsString('&lt;script&gt;', $html);
        self::assertStringContainsString('PHP &quot;quoted&quot; &amp; &lt;b&gt;', $html);
    }

    #[Test]
    public function aMissingStringShowsItsKeyInsteadOfFailing(): void
    {
        $html = c2pa_check_render_environment(self::allOk(), []);

        self::assertStringContainsString('c2pa_check_check_php', $html);
    }
}
