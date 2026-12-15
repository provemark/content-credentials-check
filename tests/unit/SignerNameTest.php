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
 * SPEC-016 AC1, AC4, AC5: the signer's organisation and name, as the
 * certificate gives them, cleaned and stored with the verdict. All names
 * here are fictitious.
 */
#[Group('SPEC-016')]
#[RunTestsInSeparateProcesses]
final class SignerNameTest extends TestCase
{
    private const PLUGIN = __DIR__ . '/../../plugin/c2pa_check';
    private const IMAGES = __DIR__ . '/../fixtures/images';
    private const ORGANIZATION = 'C2PA_ResourceSpace TEST';
    private const NAME = 'C2PA_ResourceSpace TEST Signer - not trusted';

    protected function setUp(): void
    {
        require_once __DIR__ . '/fixtures/resourcespace/FakeResourceSpace.php';
        require_once __DIR__ . '/fixtures/resourcespace/fakes.php';
        require_once self::PLUGIN . '/include/library_scan.php';
        require_once self::PLUGIN . '/include/upload_hook.php';
        require_once self::PLUGIN . '/include/verification.php';
        FakeResourceSpace::reset('');
    }

    /**
     * @return array<string, string|int|null> the row stored when the verifier gives these names
     */
    private static function stored(mixed $organization, mixed $name, bool $throws = false): array
    {
        $rows = [];
        c2pa_check_verify_resource(
            7,
            static fn (): array => ['operational' => true, 'checks' => []],
            static fn (int $ref): string => self::IMAGES . '/C-signed.jpg',
            static function ($stream) use ($organization, $name, $throws): array {
                if ($throws) {
                    throw new \RuntimeException('verifier');
                }
                return ['format' => 'jpeg', 'has_manifest' => true, 'state' => 'Valid', 'failures' => [],
                    'version' => '0.13.0', 'signer_organization' => $organization, 'signer_name' => $name];
            },
            static function (int $ref, array $row) use (&$rows): void {
                $rows[] = $row;
            },
        );
        self::assertCount(1, $rows);
        return $rows[0];
    }

    /** @return array<string, mixed> the real verifier's summary of a fixture */
    private static function summary(string $file): array
    {
        require_once self::PLUGIN . '/include/autoload.php';
        c2pa_check_register_autoloader(self::PLUGIN . '/vendor/provemark/c2pa-verifier/src');
        $stream = fopen(self::IMAGES . '/' . $file, 'rb');
        self::assertIsResource($stream);
        try {
            return c2pa_check_verify_stream($stream);
        } finally {
            fclose($stream);
        }
    }

    // --- AC1: stored ---

    #[Test]
    public function ac1TheVerifierGivesTheTestSignerOfC(): void
    {
        $summary = self::summary('C-signed.jpg');

        self::assertSame(self::ORGANIZATION, $summary['signer_organization'] ?? null);
        self::assertSame(self::NAME, $summary['signer_name'] ?? null);
    }

    #[Test]
    public function ac1AnUnsignedFileHasNone(): void
    {
        $summary = self::summary('A-plain.jpg');

        self::assertSame('', $summary['signer_organization'] ?? null);
        self::assertSame('', $summary['signer_name'] ?? null);
    }

    #[Test]
    public function ac1BothAreStoredWithTheVerdict(): void
    {
        $row = self::stored(self::ORGANIZATION, self::NAME);

        self::assertSame('valid', $row['status']);
        self::assertSame(self::ORGANIZATION, $row['signer_organization'] ?? null);
        self::assertSame(self::NAME, $row['signer_name'] ?? null);
    }

    #[Test]
    public function ac1ReadButAbsentIsEmptyAndAnErrorRowIsNull(): void
    {
        $row = self::stored(null, null);
        self::assertSame('', $row['signer_organization'] ?? null);
        self::assertSame('', $row['signer_name'] ?? null);

        $row = self::stored(null, null, throws: true);
        self::assertSame('error', $row['status']);
        self::assertArrayHasKey('signer_organization', $row);
        self::assertArrayHasKey('signer_name', $row);
        self::assertNull($row['signer_organization']);
        self::assertNull($row['signer_name']);
    }

    #[Test]
    public function ac1TheTableHasBothColumns(): void
    {
        $columns = (string) file_get_contents(self::PLUGIN . '/dbstruct/table_c2pa_check_verification.txt');

        self::assertStringContainsString("\nsigner_organization,varchar(200),YES,,,\n", $columns);
        self::assertStringContainsString("\nsigner_name,varchar(200),YES,,,\n", $columns);
    }

    // --- AC4: hostile names ---

    /** @return iterable<string, array{mixed, string}> */
    public static function names(): iterable
    {
        yield 'plain' => ['Test Person', 'Test Person'];
        yield 'accents' => ['Tést Pérsön', 'Tést Pérsön'];
        yield 'four bytes' => ["Test \u{1F4F7}", "Test \u{1F4F7}"];
        yield 'HTML is kept, the panel escapes it' => ['<b>Test</b>', '<b>Test</b>'];
        yield 'control characters' => ["Te\0st\x1b \r\nPerson\x7f", 'Test Person'];
        yield 'text direction reversed' => ["Test\u{202E}nosreP\u{2066}", 'TestnosreP'];
        yield 'zero width' => ["Te\u{200B}st\u{FEFF}", 'Test'];
        yield 'white space around' => ["\u{00A0} Test \u{3000}", 'Test'];
        yield 'too long' => [str_repeat('a', 10000), str_repeat('a', 200)];
        yield 'exactly 200' => [str_repeat('a', 200), str_repeat('a', 200)];
        yield 'too long, in characters' => [str_repeat('é', 201), str_repeat('é', 200)];
        yield 'white space before a long name' => ['   ' . str_repeat('a', 200), str_repeat('a', 200)];
        yield 'cut at white space' => [str_repeat('a', 199) . ' bcd', str_repeat('a', 199)];
        yield 'only invisible' => ["\u{202E}\u{200B} ", ''];
        yield 'invalid UTF-8' => ["Test\xff", ''];
        yield 'the verifier\'s word for no CN' => ['(no CN)', ''];
        yield 'empty' => ['', ''];
        yield 'null' => [null, ''];
        yield 'list' => [['Test'], ''];
        yield 'number' => [7, ''];
    }

    #[Test]
    #[DataProvider('names')]
    public function ac4NamesAreCleanedAndTheVerdictIsStored(mixed $name, string $expected): void
    {
        set_error_handler(static function (int $errno, string $errstr): never {
            throw new \ErrorException($errstr, 0, $errno);
        });
        try {
            $row = self::stored($name, $name);
        } finally {
            restore_error_handler();
        }

        self::assertSame('valid', $row['status']);
        self::assertSame($expected, $row['signer_organization'] ?? null);
        self::assertSame($expected, $row['signer_name'] ?? null);
    }

    // A database connection that is not utf8mb4 ($mysql_charset) refuses a four-byte character.
    #[Test]
    public function ac4ANameTheDatabaseRefusesDoesNotCostTheVerdict(): void
    {
        $name = "Test \u{1F4F7}";
        FakeResourceSpace::$queryThrowsForValue = $name;

        c2pa_check_store_row(7, ['status' => 'invalid', 'signer_organization' => 'Test Org', 'signer_name' => $name]);

        self::assertCount(2, FakeResourceSpace::$queries);
        self::assertSame(
            ['i', 7, 's', 'invalid', 's', '', 's', ''],
            FakeResourceSpace::$queries[1]['parameters'],
            'the verdict, and no names'
        );
    }

    #[Test]
    public function ac4WithoutANameAFailedWriteIsNotTriedAgain(): void
    {
        foreach (['', null] as $none) {
            FakeResourceSpace::reset('');
            FakeResourceSpace::$queryThrows = true;
            try {
                c2pa_check_store_row(7, ['status' => 'error', 'signer_organization' => $none, 'signer_name' => $none]);
                self::fail('the failure is passed on');
            } catch (\ErrorException) {
                self::assertCount(1, FakeResourceSpace::$queries);
            }
        }
    }

    // --- AC5: older rows ---

    #[Test]
    public function ac5TheQuerySelectsSignedRowsWithoutAName(): void
    {
        $GLOBALS['resource_deletion_state'] = 3;
        FakeResourceSpace::$resourceRows = [['value' => '7']];

        self::assertSame([7], c2pa_check_scan_signer_missing(4, 50));

        $query = FakeResourceSpace::$queries[0];
        self::assertStringContainsString(
            ' JOIN c2pa_check_verification v ON v.resource = r.ref WHERE',
            $query['sql']
        );
        self::assertStringContainsString(' AND v.has_manifest = 1 AND v.signer_name IS NULL', $query['sql']);
        self::assertSame(['i', 4, 'i', 3, 'i', 50], $query['parameters']);
    }

    #[Test]
    public function ac5TheCronScanAsksForThemAfterTheRules(): void
    {
        foreach (['13.55' => 7, '' => 6] as $exiftool => $count) {
            FakeResourceSpace::reset('');
            c2pa_check_cron_scan(static fn (): array => ['operational' => true, 'checks' => [
                ['id' => 'verifier', 'ok' => true, 'reason' => 'ok', 'value' => '0.13.0'],
                ['id' => 'exiftool', 'ok' => true, 'reason' => 'ok', 'value' => (string) $exiftool],
            ]]);

            self::assertCount($count, FakeResourceSpace::$queries);
            self::assertStringContainsString('v.signer_name IS NULL', FakeResourceSpace::$queries[$count - 2]['sql']);
        }
    }

    #[Test]
    public function ac5TheRowsGetTheWholeCheck(): void
    {
        $rescan = static function (int $ref): void {
        };

        self::assertSame([null, null, $rescan, null, null, null], c2pa_check_cron_checks(true, $rescan));
        self::assertSame([null, null, null, null, null], c2pa_check_cron_checks(false, $rescan));
    }
}
