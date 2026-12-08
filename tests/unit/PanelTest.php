<?php

declare(strict_types=1);

namespace C2paCheck\Tests\Unit;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

/**
 * SPEC-004 AC2-AC4, AC6, AC7: the panel's HTML for a stored row, rendered
 * without ResourceSpace. Rows are given as ps_query() returns them: every
 * column a string or null.
 */
#[Group('SPEC-004')]
final class PanelTest extends TestCase
{
    protected function setUp(): void
    {
        require_once __DIR__ . '/../../plugin/c2pa_check/include/panel.php';
    }

    /** @return array<string, string> */
    private static function lang(): array
    {
        $lang = [];
        require __DIR__ . '/../../plugin/c2pa_check/languages/en.php';
        /** @var array<string, string> $lang */
        return $lang;
    }

    /**
     * @param array<string, string|null> $overrides
     * @return array<string, string|null>
     */
    private static function row(array $overrides = []): array
    {
        return array_replace([
            'status' => 'valid',
            'has_manifest' => '1',
            'format' => 'jpeg',
            'failure_codes' => '[{"code":"signingCredential.untrusted","url":"self#jumbf=/c2pa/x/c2pa.signature"}]',
            'error' => null,
            'file_sha256' => str_repeat('ab', 32),
            'file_size' => '44480',
            'verifier_version' => '0.12.1',
            'verified_at' => '2026-12-08 11:04:47',
        ], $overrides);
    }

    /** @param array<string, string|null>|null $row */
    private static function render(?array $row, bool $admin = false): string
    {
        return c2pa_check_render_panel($row, self::lang(), $admin);
    }

    private static function sentence(string $status): string
    {
        return htmlspecialchars(self::lang()['c2pa_check_status_' . $status], ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
    }

    #[Test]
    public function validShowsItsSentenceDateAndVersionWithoutFailureList(): void
    {
        $html = self::render(self::row());

        self::assertStringContainsString('class="RecordBox"', $html);
        self::assertStringContainsString('data-c2pa-status="valid"', $html);
        self::assertStringContainsString(self::sentence('valid'), $html);
        self::assertStringContainsString('2026-12-08 11:04:47', $html);
        self::assertStringContainsString('0.12.1', $html);
        self::assertStringNotContainsString('data-c2pa-failures', $html);
        self::assertStringNotContainsString('signingCredential.untrusted', $html);
    }

    #[Test]
    public function ac2InvalidListsEveryCodeWithItsSentenceWhereThereIsOne(): void
    {
        $codes = '[{"code":"signingCredential.untrusted","url":"u1"},{"code":"assertion.dataHash.mismatch","url":"u2"},'
            . '{"code":"some.unknownCode","url":"u3"}]';

        $html = self::render(self::row(['status' => 'invalid', 'failure_codes' => $codes]));

        self::assertStringContainsString('data-c2pa-status="invalid"', $html);
        self::assertStringContainsString('data-c2pa-failures', $html);
        foreach (['signingCredential.untrusted', 'assertion.dataHash.mismatch', 'some.unknownCode'] as $code) {
            self::assertStringContainsString('data-code="' . $code . '"', $html);
        }
        $lang = self::lang();
        self::assertStringContainsString(
            htmlspecialchars($lang['c2pa_check_code_assertion.dataHash.mismatch'], ENT_QUOTES),
            $html
        );
        self::assertStringNotContainsString('c2pa_check_code_some', $html, 'no key shown for an unknown code');
        self::assertStringNotContainsString('u2', $html, 'URIs are not shown');
    }

    /** @return iterable<string, array{string}> */
    public static function statuses(): iterable
    {
        foreach (['trusted', 'valid', 'invalid', 'none', 'unsupported', 'error'] as $status) {
            yield $status => [$status];
        }
    }

    #[Test]
    #[DataProvider('statuses')]
    public function ac3EveryStatusHasItsOwnSentence(string $status): void
    {
        $html = self::render(self::row(['status' => $status]));

        self::assertStringContainsString('data-c2pa-status="' . $status . '"', $html);
        self::assertStringContainsString(self::sentence($status), $html);
        self::assertArrayHasKey('c2pa_check_status_' . $status, self::lang());
    }

    #[Test]
    public function ac3NoRowIsNotChecked(): void
    {
        $html = self::render(null);

        self::assertStringContainsString('data-c2pa-status="not-checked"', $html);
        self::assertStringContainsString(self::sentence('not_checked'), $html);
        self::assertStringNotContainsString('0.12.1', $html);
    }

    #[Test]
    public function ac4AdministratorSeesFormatHashAndErrorKey(): void
    {
        $row = self::row(['status' => 'error', 'error' => 'file_missing']);

        $admin = self::render($row, admin: true);
        $user = self::render($row, admin: false);

        foreach (['data-c2pa-admin', 'jpeg', str_repeat('ab', 32), 'file_missing'] as $detail) {
            self::assertStringContainsString($detail, $admin);
            self::assertStringNotContainsString($detail, $user);
        }
    }

    #[Test]
    public function ac4ErrorKeyOnlyForErrorRows(): void
    {
        $html = self::render(self::row(['error' => 'file_missing']), admin: true);

        self::assertStringNotContainsString('file_missing', $html);
    }

    #[Test]
    public function ac6StoredValuesAreEscaped(): void
    {
        $evil = '<script>alert("x")</script>\'';
        $codes = (string) json_encode([['code' => $evil, 'url' => $evil]]);
        $row = self::row([
            'status' => 'invalid',
            'format' => $evil,
            'error' => $evil,
            'verifier_version' => $evil,
            'verified_at' => $evil,
            'file_sha256' => $evil,
            'failure_codes' => $codes,
        ]);

        foreach ([true, false] as $admin) {
            $html = self::render($row, $admin);
            self::assertStringNotContainsString('<script', $html);
            self::assertStringNotContainsString('"x"', $html);
            self::assertStringNotContainsString("'", strip_tags($html));
        }
        self::assertStringContainsString('&lt;script&gt;', self::render($row, true));
    }

    /** @return iterable<string, array{array<string, string|null>}> */
    public static function brokenRows(): iterable
    {
        yield 'failure codes not JSON' => [self::row(['status' => 'invalid', 'failure_codes' => '{not json'])];
        yield 'failure codes not a list' => [self::row(['status' => 'invalid', 'failure_codes' => '"text"'])];
        yield 'failure entry without code' => [self::row(['status' => 'invalid', 'failure_codes' => '[{"url":"u"}]'])];
        yield 'unknown status' => [self::row(['status' => 'maybe'])];
        yield 'status missing' => [array_diff_key(self::row(), ['status' => true])];
        yield 'everything null' => [array_map(static fn (): ?string => null, self::row())];
    }

    /** @param array<string, string|null> $row */
    #[Test]
    #[DataProvider('brokenRows')]
    public function ac7BrokenRowShowsTheErrorSentenceWithoutWarnings(array $row): void
    {
        set_error_handler(static function (int $errno, string $errstr): never {
            throw new \ErrorException($errstr, 0, $errno);
        });
        try {
            $html = self::render($row, admin: true);
        } finally {
            restore_error_handler();
        }

        self::assertStringContainsString('data-c2pa-status="error"', $html);
        self::assertStringContainsString(self::sentence('error'), $html);
    }

    #[Test]
    public function aMissingLanguageStringShowsItsKey(): void
    {
        $html = c2pa_check_render_panel(self::row(), [], false);

        self::assertStringContainsString('c2pa_check_status_valid', $html);
    }
}
