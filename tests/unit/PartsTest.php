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
 * SPEC-001 amendment 6, AC16 and AC17: a file whose hash as a whole fails
 * and whose parts are each as signed, with the real verifier through the
 * upload hook, and its sentence in the panel.
 */
#[Group('SPEC-001')]
#[RunTestsInSeparateProcesses]
final class PartsTest extends TestCase
{
    private const PLUGIN = __DIR__ . '/../../plugin/c2pa_check';
    private const FIXTURES = __DIR__ . '/../fixtures/';

    protected function setUp(): void
    {
        require_once __DIR__ . '/fixtures/resourcespace/FakeResourceSpace.php';
        require_once __DIR__ . '/fixtures/resourcespace/fakes.php';
        foreach (['environment', 'upload_hook', 'trust', 'trust_data', 'panel'] as $file) {
            require_once self::PLUGIN . '/include/' . $file . '.php';
        }
        c2pa_check_verifier(self::PLUGIN . '/vendor');
    }

    /**
     * The row that an upload of $image stores.
     *
     * @return array<string, mixed>
     */
    private static function stored(string $image, bool $trusted = false): array
    {
        FakeResourceSpace::reset(self::FIXTURES . 'images/' . $image);
        FakeResourceSpace::$extension = 'jpg';
        FakeResourceSpace::$exiftool = false;
        if ($trusted) {
            $pem = (string) file_get_contents(self::FIXTURES . 'certs/test-n-root-ca.pem');
            FakeResourceSpace::$trustRows =
                [['kind' => 'signers', 'sha256' => hash('sha256', $pem), 'content' => base64_encode($pem)]];
        }
        c2pa_check_upload_hook(42, static fn (): array => ['operational' => true, 'checks' => [
            ['id' => 'verifier', 'ok' => true, 'reason' => 'ok', 'value' => '0.13.1'],
        ]]);
        foreach (FakeResourceSpace::$queries as $query) {
            if (preg_match('/^REPLACE INTO c2pa_check_verification \((.+?)\)/', $query['sql'], $m) === 1) {
                $values = array_map(static fn (array $pair): mixed => $pair[1], array_chunk($query['parameters'], 2));
                return array_combine(explode(', ', $m[1]), $values);
            }
        }
        self::fail('nothing was stored');
    }

    /** @return array<string, string> */
    private static function lang(string $language): array
    {
        $lang = [];
        require self::PLUGIN . '/languages/' . $language . '.php';
        /** @var array<string, string> $lang */
        return $lang;
    }

    /** @param array<string, mixed> $row */
    private static function text(array $row, string $language = 'en'): string
    {
        $html = c2pa_check_render_panel($row, self::lang($language), false);
        return html_entity_decode(strip_tags($html), ENT_QUOTES | ENT_HTML5, 'UTF-8');
    }

    /** @return array<string, array{string, bool, string, int}> */
    public static function files(): array
    {
        return [
            'AC16 complete' => ['N-signed-parts.jpg', false, 'valid', 0],
            'AC16 optional part gone' => ['N-signed-optional-gone.jpg', false, 'valid', 1],
            'AC16 optional part gone, trusted' => ['N-signed-optional-gone.jpg', true, 'trusted', 1],
            'AC16 without a list of parts' => ['C-signed.jpg', false, 'valid', 0],
            'AC17 required part gone' => ['N-signed-required-gone.jpg', false, 'invalid', 0],
            'no Content Credentials' => ['A-plain.jpg', false, 'none', 0],
        ];
    }

    #[Test]
    #[DataProvider('files')]
    public function theRowSaysWhetherThePartsDecided(string $image, bool $trusted, string $status, int $parts): void
    {
        $row = self::stored($image, $trusted);

        self::assertSame($status, $row['status'] ?? null);
        self::assertSame($parts, $row['parts_only'] ?? null);
    }

    #[Test]
    public function ac16AnErrorRowHasNoParts(): void
    {
        $row = self::stored('not-there.jpg');

        self::assertSame('error', $row['status'] ?? null);
        self::assertSame(0, $row['parts_only'] ?? null);
    }

    #[Test]
    public function ac16TheColumnIsDeclared(): void
    {
        $columns = (string) file_get_contents(self::PLUGIN . '/dbstruct/table_c2pa_check_verification.txt');

        self::assertStringContainsString("\nparts_only,tinyint(1),NO,,0,\n", $columns);
    }

    /** @return array<string, array{string, string, string}> */
    public static function sentences(): array
    {
        $whole = 'The file as a whole is not as it was signed, but each part in it is. Usually this means that an '
            . 'optional part, such as extra image data, was removed.';
        $geheel = 'Het bestand als geheel is niet meer zoals het werd ondertekend, maar elk deel dat erin zit wel. '
            . 'Meestal betekent dit dat een optioneel deel, zoals extra beeldgegevens, is verwijderd.';
        return [
            'valid, en' => ['en', 'valid', "Content Credentials intact for the parts in this file. $whole "
                . 'The signer is not checked against a trust list.'],
            'valid, nl' => ['nl', 'valid', "Content Credentials intact voor de delen in dit bestand. $geheel "
                . 'De ondertekenaar is niet gecontroleerd aan de hand van een vertrouwenslijst.'],
            'unlisted, en' => ['en', 'unlisted', "Content Credentials intact for the parts in this file. $whole "
                . 'The signer is not on a trust list of this organisation; that does not mean that something is '
                . 'wrong.'],
            'unlisted, nl' => ['nl', 'unlisted', "Content Credentials intact voor de delen in dit bestand. $geheel "
                . 'De ondertekenaar staat niet op een vertrouwenslijst van deze organisatie'],
            'trusted, en' => ['en', 'trusted', 'Content Credentials verified for the parts in this file; the signer '
                . "is on a trust list. $whole"],
            'trusted, nl' => ['nl', 'trusted', 'Content Credentials geverifieerd voor de delen in dit bestand; de '
                . "ondertekenaar staat op een vertrouwenslijst. $geheel"],
            'expired, en' => ['en', 'expired', 'Content Credentials present for the parts in this file, but the '
                . "signer certificate has expired. $whole"],
            'expired, nl' => ['nl', 'expired', 'Content Credentials aanwezig voor de delen in dit bestand, maar het '
                . "certificaat van de ondertekenaar is verlopen. $geheel"],
        ];
    }

    /** @return array<string, mixed> */
    private static function row(string $status): array
    {
        return [
            'status' => $status === 'unlisted' ? 'valid' : $status,
            'failure_codes' => '[]',
            'trust_lists' => $status === 'unlisted' ? 's' . str_repeat('0', 64) : '',
            'timestamp_status' => 'none',
        ];
    }

    #[Test]
    #[DataProvider('sentences')]
    public function ac16ThePanelDoesNotCallItUnchanged(string $language, string $status, string $sentence): void
    {
        foreach ([1, '1'] as $stored) { // as the database layer gives it
            $text = self::text(self::row($status) + ['parts_only' => $stored], $language);

            self::assertStringContainsString($sentence, $text);
            self::assertStringNotContainsString('has not changed', $text);
            self::assertStringNotContainsString('niet gewijzigd', $text);
        }
    }

    /** @return iterable<string, array{string, string}> */
    public static function statuses(): iterable
    {
        foreach (self::sentences() as $name => [$language, $status]) {
            yield $name => [$language, $status];
        }
    }

    #[Test]
    #[DataProvider('statuses')]
    public function ac16OtherFilesKeepTheirSentence(string $language, string $status): void
    {
        $key = 'c2pa_check_status_' . ($status === 'unlisted' ? 'valid_unlisted' : $status);
        $sentence = self::lang($language)[$key];

        self::assertStringContainsString($sentence, self::text(self::row($status), $language));
        self::assertStringContainsString(
            $sentence,
            self::text(self::row($status) + ['parts_only' => '0'], $language)
        );
    }

    #[Test]
    public function ac17AMissingRequiredPartShowsItsCode(): void
    {
        $row = self::stored('N-signed-required-gone.jpg');
        $text = self::text($row);

        self::assertStringContainsString('assertion.multiAssetHash.missingPart', $text);
        self::assertStringContainsString(self::lang('en')['c2pa_check_status_invalid'], $text);
    }

    #[Test]
    public function ac16ThePageReadsTheColumn(): void
    {
        $hook = (string) file_get_contents(self::PLUGIN . '/hooks/view.php');

        self::assertMatchesRegularExpression(
            '/SELECT status, format.*parts_only.*FROM c2pa_check_verification/s',
            $hook
        );
    }
}
