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
 * SPEC-016 AC2, AC3 and the escaping of AC4: the signer in the panel, for
 * administrators only. All names here are fictitious.
 */
#[Group('SPEC-016')]
#[RunTestsInSeparateProcesses]
final class SignerNameDisplayTest extends TestCase
{
    private const PLUGIN = __DIR__ . '/../../plugin/c2pa_check';
    private const ORGANIZATION = '<bdi data-c2pa-signer-organization>';
    private const NAME = '<bdi data-c2pa-signer-name>';

    protected function setUp(): void
    {
        require_once __DIR__ . '/fixtures/resourcespace/FakeResourceSpace.php';
        require_once __DIR__ . '/fixtures/resourcespace/fakes.php';
        require_once self::PLUGIN . '/include/panel.php';
        require_once self::PLUGIN . '/hooks/view.php';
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

    /** @return array<string, string|null> */
    private static function row(string $status, ?string $organization, ?string $name): array
    {
        return ['status' => $status, 'format' => 'jpeg', 'failure_codes' => '[]', 'error' => null,
            'file_sha256' => str_repeat('ab', 32), 'verifier_version' => '0.13.0',
            'verified_at' => '2026-12-10 12:00:00', 'timestamp_status' => 'none', 'signed_at' => null,
            'signer_organization' => $organization, 'signer_name' => $name];
    }

    private function page(bool $isAdmin, string $shareKey = ''): string
    {
        $GLOBALS['lang'] = self::lang();
        $GLOBALS['ref'] = '38';
        $GLOBALS['k'] = $shareKey;
        FakeResourceSpace::$selectRows = [self::row('invalid', 'Test Org', 'Test Person')];
        FakeResourceSpace::$permissions = $isAdmin ? ['a'] : [];
        ob_start();
        try {
            HookC2pa_checkViewCustompanels();
        } finally {
            $html = (string) ob_get_clean();
        }
        return $html;
    }

    // --- AC2: shown to administrators ---

    #[Test]
    public function ac2TheApprovedWording(): void
    {
        self::assertSame('Signed by (according to the certificate)', self::lang()['c2pa_check_panel_signer'] ?? null);
        self::assertSame(
            "This name has not been confirmed. It may be a person's name.",
            self::lang()['c2pa_check_panel_signer_note'] ?? null
        );
        self::assertSame(
            'Ondertekend door (volgens het certificaat)',
            self::lang('nl')['c2pa_check_panel_signer'] ?? null
        );
        self::assertSame(
            'Deze naam is niet bevestigd. Het kan de naam van een persoon zijn.',
            self::lang('nl')['c2pa_check_panel_signer_note'] ?? null
        );
        // amendment 2
        self::assertSame(
            "A certificate authority on your trust list vouches for this name. It may be a person's name.",
            self::lang()['c2pa_check_panel_signer_trusted'] ?? null
        );
        self::assertSame(
            'Een certificaatuitgever op uw vertrouwenslijst staat in voor deze naam. Het kan de naam van een '
                . 'persoon zijn.',
            self::lang('nl')['c2pa_check_panel_signer_trusted'] ?? null
        );
    }

    #[Test]
    #[DataProvider('verdicts')]
    public function ac2BothPartsAndTheSentenceWhateverTheVerdict(string $verdict): void
    {
        foreach (['en', 'nl'] as $language) {
            $lang = self::lang($language);
            $html = c2pa_check_render_panel(self::row($verdict, 'Test Org', 'Test Person'), $lang, true);

            self::assertStringContainsString('<h3>' . ($lang['c2pa_check_panel_signer'] ?? '?') . '</h3>', $html);
            self::assertStringContainsString(self::ORGANIZATION . 'Test Org</bdi>', $html);
            self::assertStringContainsString(self::NAME . 'Test Person</bdi>', $html);
            // amendment 2: confirmed only when trusted
            foreach (['note' => $verdict !== 'trusted', 'trusted' => $verdict === 'trusted'] as $key => $shown) {
                $sentence = htmlspecialchars($lang['c2pa_check_panel_signer_' . $key] ?? '?', ENT_QUOTES);
                self::assertSame($shown, str_contains($html, '>' . $sentence . '</p>'), $key);
            }
        }
    }

    /** @return iterable<string, array{string}> */
    public static function verdicts(): iterable
    {
        foreach (['trusted', 'valid', 'expired', 'invalid'] as $verdict) {
            yield $verdict => [$verdict];
        }
    }

    #[Test]
    public function ac2AMissingPartIsLeftOut(): void
    {
        foreach (['', null] as $none) {
            $html = c2pa_check_render_panel(self::row('valid', 'Test Org', $none), self::lang(), true);
            self::assertStringContainsString(self::ORGANIZATION . 'Test Org</bdi>', $html);
            self::assertStringNotContainsString(self::NAME, $html);
            self::assertStringContainsString('data-c2pa-signer-note', $html);

            $html = c2pa_check_render_panel(self::row('valid', $none, 'Test Person'), self::lang(), true);
            self::assertStringNotContainsString(self::ORGANIZATION, $html);
            self::assertStringContainsString(self::NAME . 'Test Person</bdi>', $html);
            self::assertStringContainsString('data-c2pa-signer-note', $html);
        }
    }

    #[Test]
    public function ac2WithNeitherNothingIsShown(): void
    {
        $without = self::row('none', null, null);
        unset($without['signer_organization'], $without['signer_name']);
        foreach ([self::row('none', '', ''), self::row('valid', null, null), $without] as $row) {
            $html = c2pa_check_render_panel($row, self::lang(), true);
            self::assertStringContainsString('data-c2pa-admin', $html);
            self::assertStringNotContainsString('data-c2pa-signer', $html);
            self::assertStringNotContainsString('according to the certificate', $html);
        }
    }

    #[Test]
    public function ac2TheAdministratorsPageAsksForIt(): void
    {
        $html = $this->page(true);

        self::assertStringContainsString(
            ', signer_organization, signer_name FROM c2pa_check_verification',
            FakeResourceSpace::$queries[0]['sql']
        );
        self::assertStringContainsString(self::NAME . 'Test Person</bdi>', $html);
    }

    // --- AC3: not to others ---

    #[Test]
    public function ac3AUserWithoutPermissionAGetsNoNameAndCausesNoQueryForIt(): void
    {
        $html = $this->page(false);

        self::assertStringContainsString('data-c2pa-status="invalid"', $html);
        self::assertStringNotContainsString('data-c2pa-signer', $html);
        self::assertStringNotContainsString('Test Person', $html);
        self::assertStringNotContainsString('Test Org', $html);
        self::assertNotSame([], FakeResourceSpace::$queries);
        foreach (FakeResourceSpace::$queries as $query) {
            self::assertStringNotContainsString('signer_', $query['sql']);
            self::assertStringNotContainsString('*', $query['sql']);
        }
    }

    #[Test]
    public function ac3AShareLinkGetsNothingEvenWithPermissionA(): void
    {
        self::assertSame('', $this->page(true, 'abcdefghij'));
        self::assertSame([], FakeResourceSpace::$queries);
    }

    // --- AC4: escaped ---

    #[Test]
    public function ac4HtmlIsEscapedAndOtherCharactersSurvive(): void
    {
        $hostile = '<script>alert(1)</script>"\'&';
        $row = self::row('valid', $hostile, "Tést \u{1F4F7}");

        $html = c2pa_check_render_panel($row, self::lang(), true);

        self::assertStringNotContainsString('<script', $html);
        self::assertStringContainsString(
            self::ORGANIZATION . '&lt;script&gt;alert(1)&lt;/script&gt;&quot;&#039;&amp;</bdi>',
            $html
        );
        self::assertStringContainsString(self::NAME . "Tést \u{1F4F7}</bdi>", $html);
    }
}
