<?php

declare(strict_types=1);

namespace C2paCheck\Tests\Unit;

use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

/**
 * SPEC-029 AC1 at unit level: "clean and sign" as a fifth choice, saved only
 * while signing works, and what the setup page says when it does not. The
 * downloads themselves are tested by tests/integration/sign-download.sh.
 */
#[Group('SPEC-029')]
final class CleanSignSettingTest extends TestCase
{
    private const PLUGIN = __DIR__ . '/../../plugin/c2pa_check';

    protected function setUp(): void
    {
        require_once self::PLUGIN . '/include/levels.php';
        require_once self::PLUGIN . '/include/guard.php';
        require_once self::PLUGIN . '/include/setup_page.php';
        require_once self::PLUGIN . '/include/sign.php';
    }

    /** @return array<string, string> */
    private static function lang(string $language = 'en'): array
    {
        $lang = [];
        require self::PLUGIN . '/languages/' . $language . '.php';
        /** @var array<string, string> $lang */
        return $lang;
    }

    /** @return array{ok: bool, reason: string} */
    private static function signing(string $reason): array
    {
        return ['ok' => $reason === 'ok', 'reason' => $reason];
    }

    private static function form(string $guard, string $reason, string $language = 'en'): string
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
            self::signing($reason)
        );
    }

    #[Test]
    public function ac1CleanAndSignIsAFifthChoice(): void
    {
        self::assertSame('clean_sign', c2pa_check_guard_mode('clean_sign'));
        self::assertSame('off', c2pa_check_guard_mode('Clean_sign'));
        self::assertTrue(c2pa_check_guard_cleans('clean'));
        self::assertTrue(c2pa_check_guard_cleans('clean_sign'));
        foreach (['off', 'warn', 'block'] as $mode) {
            self::assertFalse(c2pa_check_guard_cleans($mode), $mode);
        }
    }

    #[Test]
    public function ac1ItIsSavedOnlyWhileSigningWorks(): void
    {
        $posted = ['c2pa_check_guard' => 'clean_sign', 'c2pa_check_profile' => 'source'];
        self::assertSame(
            ['c2pa_check_profile' => 'source', 'c2pa_check_unchanged' => 'on', 'c2pa_check_guard' => 'clean_sign',
                'c2pa_check_link' => 'off'], // SPEC-030
            c2pa_check_settings_to_save(true, 'POST', $posted, 'general', 'on', 'block', true)
        );
        // not working: the rest is saved, the guard stays as it was
        self::assertSame(
            ['c2pa_check_profile' => 'source', 'c2pa_check_unchanged' => 'on', 'c2pa_check_guard' => 'block',
                'c2pa_check_link' => 'off'], // SPEC-030
            c2pa_check_settings_to_save(true, 'POST', $posted, 'general', 'on', 'block', false)
        );
        self::assertSame(
            ['c2pa_check_profile' => 'source', 'c2pa_check_unchanged' => 'on', 'c2pa_check_guard' => 'block',
                'c2pa_check_link' => 'off'], // SPEC-030
            c2pa_check_settings_to_save(true, 'POST', $posted, 'general', 'on', 'block')
        );
        self::assertNull(
            c2pa_check_settings_to_save(true, 'POST', ['c2pa_check_guard' => 'clean_sign'], 'general', 'on', 'block'),
            'nothing else asked: nothing saved'
        );
    }

    #[Test]
    public function ac1ChosenEarlierItIsKeptWhenOtherSettingsAreSaved(): void
    {
        // signing stopped working later: the choice stays, and blocks (open question 2)
        $saved = c2pa_check_settings_to_save(
            true,
            'POST',
            ['c2pa_check_unchanged' => 'off'],
            'general',
            'on',
            'clean_sign',
            false
        );
        self::assertSame('clean_sign', $saved['c2pa_check_guard'] ?? null);
    }

    #[Test]
    public function ac1TheFormOffersItWhileSigningWorks(): void
    {
        foreach (['en' => 'Clean and sign', 'nl' => 'Opschonen en ondertekenen'] as $language => $label) {
            self::assertStringContainsString(
                '<option value="clean_sign">' . $label . '</option>',
                self::form('clean', 'ok', $language)
            );
            self::assertStringContainsString(
                '<option value="clean_sign" selected>' . $label . '</option>',
                self::form('clean_sign', 'ok', $language)
            );
        }
        $html = self::form('clean_sign', 'ok');
        self::assertStringNotContainsString('data-c2pa-guard-sign-', $html);
        self::assertStringContainsString('data-c2pa-guard-gaps', $html);
    }

    #[Test]
    public function ac1WhileSigningDoesNotWorkTheChoiceCannotBeMadeAndThePageSaysWhy(): void
    {
        $lang = self::lang();
        $html = self::form('clean', 'certificate_expired');
        self::assertStringContainsString('<option value="clean_sign" disabled>Clean and sign</option>', $html);
        self::assertStringContainsString('<p data-c2pa-guard-sign-unavailable="certificate_expired">'
            . htmlspecialchars($lang['c2pa_check_guard_clean_sign_unavailable'], ENT_QUOTES) . ' '
            . htmlspecialchars($lang['c2pa_check_signing_reason_certificate_expired'], ENT_QUOTES) . '</p>', $html);
        self::assertStringContainsString(
            'data-c2pa-guard-sign-unavailable="not_configured"',
            self::form('off', 'not_configured')
        );
        self::assertStringContainsString(
            '<option value="clean_sign" disabled>',
            c2pa_check_render_profile('general', $lang, '/a', '', false, false, false, 'off')
        );
    }

    #[Test]
    public function ac1ChosenAndThenNotWorkingThePageSaysFilesAreBlocked(): void
    {
        foreach (['en', 'nl'] as $language) {
            $lang = self::lang($language);
            $html = self::form('clean_sign', 'key_readable_by_all', $language);
            self::assertStringContainsString('<option value="clean_sign" selected>', $html);
            self::assertStringContainsString(
                '<p data-c2pa-guard-sign-broken="key_readable_by_all"><strong>'
                . htmlspecialchars($lang['c2pa_check_guard_clean_sign_broken'], ENT_QUOTES) . '</strong> '
                . htmlspecialchars($lang['c2pa_check_signing_reason_key_readable_by_all'], ENT_QUOTES) . '</p>',
                $html
            );
            self::assertStringNotContainsString('data-c2pa-guard-sign-unavailable', $html);
        }
        self::assertSame(
            'Signing no longer works, so files to review are blocked:',
            self::lang()['c2pa_check_guard_clean_sign_broken']
        );
    }

    #[Test]
    public function ac1ADownloadChecksSigningWithoutATestSignature(): void
    {
        $dir = sys_get_temp_dir() . '/c2pa-sign-flag.' . bin2hex(random_bytes(6));
        mkdir($dir, 0700);
        try {
            $calls = [];
            $run = static function (array $args) use (&$calls): array {
                $calls[] = $args;
                return ['status' => 'ok', 'exit' => 0, 'output' => 'c2patool 0.29.0'];
            };
            // a chain and key that sign: made as SigningStateTest makes them
            $cnf = "[req]\ndistinguished_name=dn\nprompt=no\n[dn]\nO=C2PA_ResourceSpace TEST\nCN=TEST flag\n"
                . "[leaf]\nbasicConstraints=critical,CA:FALSE\nkeyUsage=critical,digitalSignature\n"
                . "extendedKeyUsage=emailProtection\n";
            file_put_contents("$dir/s.cnf", $cnf);
            exec('cd ' . escapeshellarg($dir) . ' && openssl genpkey -algorithm EC -pkeyopt ec_paramgen_curve:P-256'
                . ' -out s.key 2>&1 && openssl req -new -x509 -key s.key -config s.cnf -extensions leaf -days 2'
                . ' -out s.pem 2>&1', $output, $status);
            self::assertSame(0, $status, implode("\n", $output));
            chmod("$dir/s.key", 0600);
            $config = ['tool' => '/usr/local/bin/c2patool', 'chain' => "$dir/s.pem", 'key' => "$dir/s.key"];
            $state = c2pa_check_signing_state($config, $dir . '/web', $dir, $run, false);
            self::assertTrue($state['ok']);
            self::assertCount(1, $calls, 'only the version');
            $state = c2pa_check_signing_state($config, $dir . '/web', $dir, $run);
            self::assertSame('test_signature', $state['reason'], 'the test signature runs by default');
        } finally {
            exec('rm -rf ' . escapeshellarg($dir));
        }
    }
}
