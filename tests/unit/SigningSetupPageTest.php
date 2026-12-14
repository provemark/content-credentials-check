<?php

declare(strict_types=1);

namespace C2paCheck\Tests\Unit;

use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

/**
 * SPEC-029 AC2: the setup page's section on signing, read-only: the state,
 * the first check that fails, the version, the certificate's organisation,
 * name and end date, and who sees that name. English and Dutch.
 *
 * @phpstan-type State array{ok: bool, reason: string, version: ?string, organization: ?string,
 *     name: ?string, until: ?string, alg: ?string}
 */
#[Group('SPEC-029')]
final class SigningSetupPageTest extends TestCase
{
    private const PLUGIN = __DIR__ . '/../../plugin/c2pa_check';
    private const REASONS = ['not_configured', 'incomplete', 'tool_not_working', 'tool_timed_out', 'tool_too_old',
        'chain_unreadable', 'certificate_expired', 'certificate_not_yet_valid', 'certificate_purpose',
        'key_in_web_folder', 'key_unreadable', 'key_readable_by_all', 'key_type', 'test_signature'];

    protected function setUp(): void
    {
        require_once self::PLUGIN . '/include/sign.php';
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

    /**
     * @param array<string, string> $values
     * @return State
     */
    private static function state(string $reason, array $values = []): array
    {
        $value = static fn (string $key): ?string => $values[$key] ?? null;
        return ['ok' => $reason === 'ok', 'reason' => $reason, 'version' => $value('version'),
            'organization' => $value('organization'), 'name' => $value('name'), 'until' => $value('until'),
            'alg' => $value('alg')];
    }

    #[Test]
    public function ac2WhenSigningWorks(): void
    {
        $state = self::state('ok', ['version' => '0.29.0', 'organization' => 'C2PA_ResourceSpace <TEST>',
            'name' => 'TEST org - not trusted', 'until' => '2027-01-31', 'alg' => 'es256']);
        foreach (['en', 'nl'] as $language) {
            $lang = self::lang($language);
            $html = c2pa_check_render_signing($state, $lang);
            $e = static fn (string $key): string => htmlspecialchars($lang[$key], ENT_QUOTES);
            self::assertStringContainsString('<h2>' . $e('c2pa_check_signing_title') . '</h2>', $html);
            self::assertStringContainsString('<p data-signing="ok"><strong>' . $e('c2pa_check_signing_ok')
                . '</strong></p>', $html);
            foreach (
                ['version' => '0.29.0', 'organization' => 'C2PA_ResourceSpace &lt;TEST&gt;',
                'name' => 'TEST org - not trusted', 'until' => '2027-01-31'] as $row => $value
            ) {
                self::assertStringContainsString('<tr data-signing="' . $row . '"><td>'
                    . $e('c2pa_check_signing_' . $row) . '</td><td>' . $value . '</td></tr>', $html);
            }
            self::assertStringContainsString($e('c2pa_check_signing_note'), $html);
        }
    }

    #[Test]
    public function ac2WhenNothingIsSetUp(): void
    {
        $html = c2pa_check_render_signing(self::state('not_configured'), self::lang());
        self::assertStringContainsString('<p data-signing="off">', $html);
        self::assertStringContainsString(
            htmlspecialchars(self::lang()['c2pa_check_signing_reason_not_configured'], ENT_QUOTES),
            $html
        );
        self::assertStringNotContainsString('<tr', $html);
    }

    #[Test]
    public function ac2WhenACheckFailsItIsNamed(): void
    {
        $state = self::state('certificate_expired', ['version' => '0.29.0', 'organization' => 'C2PA_ResourceSpace TEST',
            'name' => 'TEST org', 'until' => '2025-02-01']);
        $lang = self::lang();
        $html = c2pa_check_render_signing($state, $lang);
        self::assertStringContainsString('<p data-signing="no" data-reason="certificate_expired"><strong>'
            . htmlspecialchars($lang['c2pa_check_signing_not_working'], ENT_QUOTES) . '</strong> '
            . htmlspecialchars($lang['c2pa_check_signing_reason_certificate_expired'], ENT_QUOTES) . '</p>', $html);
        // what is known is still shown, so the administrator sees which certificate it is
        self::assertStringContainsString('<td>2025-02-01</td>', $html);
    }

    #[Test]
    public function ac2EveryReasonHasItsTextInBothLanguages(): void
    {
        foreach (['en', 'nl'] as $language) {
            $lang = self::lang($language);
            foreach (self::REASONS as $reason) {
                self::assertArrayHasKey('c2pa_check_signing_reason_' . $reason, $lang, "$language $reason");
            }
            foreach (['title', 'ok', 'not_working', 'version', 'organization', 'name', 'until', 'note'] as $key) {
                self::assertArrayHasKey('c2pa_check_signing_' . $key, $lang, "$language $key");
            }
        }
    }

    #[Test]
    public function ac2TheApprovedSentenceAboutTheName(): void
    {
        self::assertSame(
            'Everyone who receives a signed copy sees this organisation and name.',
            self::lang()['c2pa_check_signing_note']
        );
        self::assertSame(
            'Iedereen die een ondertekende kopie ontvangt, ziet deze organisatie en naam.',
            self::lang('nl')['c2pa_check_signing_note']
        );
    }
}
