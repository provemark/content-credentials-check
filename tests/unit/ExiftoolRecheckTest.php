<?php

declare(strict_types=1);

namespace C2paCheck\Tests\Unit;

use C2paCheck\Tests\Unit\Fixtures\FakeResourceSpace;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

/**
 * SPEC-011 AC1-AC5: after an ExifTool update the cron scan reads the file
 * again for resources read with another version, keeping the stored manifest
 * findings, and falls back to the whole check when there is nothing to take
 * over. The real cron run is tested by tests/integration/recheck-exiftool.sh.
 */
#[Group('SPEC-011')]
#[RunTestsInSeparateProcesses]
final class ExiftoolRecheckTest extends TestCase
{
    private const PLUGIN = __DIR__ . '/../../plugin/c2pa_check';
    private const IMAGES = __DIR__ . '/../fixtures/images';

    /** @var list<array{int, array<string, mixed>}> */
    private array $stored = [];
    private int $exiftoolCalls = 0;

    protected function setUp(): void
    {
        require_once __DIR__ . '/fixtures/resourcespace/FakeResourceSpace.php';
        require_once __DIR__ . '/fixtures/resourcespace/fakes.php';
        require_once self::PLUGIN . '/include/privacy.php';
        require_once self::PLUGIN . '/include/verification.php';
        require_once self::PLUGIN . '/include/library_scan.php';
        require_once self::PLUGIN . '/include/setup_page.php';
        FakeResourceSpace::reset('');
    }

    /** @return array{operational: bool, checks: list<array<string, mixed>>} */
    private static function environment(string $verifier = '0.13.0', string $exiftool = '13.55'): array
    {
        return [
            'operational' => true,
            'checks' => [
                ['id' => 'verifier', 'ok' => true, 'reason' => 'ok', 'value' => $verifier],
                ['id' => 'exiftool', 'ok' => true, 'reason' => 'ok', 'value' => $exiftool],
            ],
        ];
    }

    /**
     * @param array<string, mixed>|null        $stored the stored privacy row
     * @param array<mixed>|string|null         $json   what ExifTool gives
     */
    private function rescan(?array $stored, array|string|null $json): bool
    {
        return c2pa_check_rescan_file(
            7,
            static fn (): array => self::environment(),
            static fn (int $ref): string => self::IMAGES . '/D-signed-personal.jpg',
            function (string $path) use ($json): array|string|null {
                $this->exiftoolCalls++;
                return $json;
            },
            static fn (int $ref): ?array => $stored,
            function (int $ref, array $row): void {
                $this->stored[] = [$ref, $row];
            },
            static fn (): string => '2026-12-08 13:00:00',
        );
    }

    /** @param list<array{string, string, string}> $findings */
    private static function json(array $findings): string
    {
        return json_encode(array_map(
            static fn (array $f): array => ['category' => $f[0], 'where' => $f[1], 'item' => $f[2]],
            $findings
        ), JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES);
    }

    // --- AC1: file findings read again, manifest findings kept ---

    #[Test]
    public function ac1TheFileIsReadAgainAndTheManifestFindingsAreKept(): void
    {
        $stored = [
            'status' => 'done',
            'manifest_scanned' => '1',
            'rules_version' => '8', // SPEC-003 amendment 1: findings of the current rules (SPEC-031)
            'findings' => self::json([
                ['location', 'file', 'GPS:GPSLatitude'],
                ['device_serial', 'manifest', 'stds.exif/exifEX:BodySerialNumber'],
                ['identity', 'ingredient_manifest', 'cawg.identity'],
            ]),
        ];

        self::assertTrue($this->rescan($stored, [['IFD0:Artist' => 'Test Person (fictitious)']]));

        self::assertCount(1, $this->stored);
        self::assertSame(7, $this->stored[0][0]);
        self::assertSame([
            'status' => 'done',
            'findings' => self::json([
                ['person_name', 'file', 'IFD0:Artist'],
                ['device_serial', 'manifest', 'stds.exif/exifEX:BodySerialNumber'],
                ['identity', 'ingredient_manifest', 'cawg.identity'],
            ]),
            'manifest_scanned' => 1,
            'error' => null,
            'exiftool_version' => '13.55',
            'scanned_at' => '2026-12-08 13:00:00',
            'rules_version' => 8,
            'link_key' => null, // SPEC-031: kept as stored; none here
        ], $this->stored[0][1]);
    }

    #[Test]
    public function ac1WithoutAScannedManifestNoneIsScannedNow(): void
    {
        $stored = ['status' => 'done', 'manifest_scanned' => '0', 'findings' => '[]', 'rules_version' => '8'];

        self::assertTrue($this->rescan($stored, [['GPS:GPSLatitude' => '52.4']]));

        $row = $this->stored[0][1];
        self::assertSame(0, $row['manifest_scanned']);
        self::assertSame(self::json([['location', 'file', 'GPS:GPSLatitude']]), $row['findings']);
    }

    // --- AC2: the version is recorded, also when ExifTool fails ---

    #[Test]
    public function ac2AnExiftoolFailureStillRecordsTheInstalledVersion(): void
    {
        $stored = ['status' => 'done', 'manifest_scanned' => '1', 'findings' => '[]', 'rules_version' => '8'];

        foreach (['timeout' => 'exiftool_timeout', 'failed' => 'exiftool_failed'] as $given => $error) {
            $this->stored = [];
            self::assertTrue($this->rescan($stored, $given === 'timeout' ? 'timeout' : null), $given);
            self::assertSame($error, $this->stored[0][1]['error']);
            self::assertSame('13.55', $this->stored[0][1]['exiftool_version']);
        }
    }

    // --- AC3: nothing to take over ---

    #[Test]
    public function ac3NothingToTakeOverMeansTheWholeCheck(): void
    {
        $unusable = [
            'no row' => null,
            'error row' => ['status' => 'error', 'manifest_scanned' => '1', 'findings' => null],
            'not JSON' => ['status' => 'done', 'manifest_scanned' => '1', 'findings' => '{broken'],
            'not a list' => ['status' => 'done', 'manifest_scanned' => '1', 'findings' => '{"a":1}'],
            'entry not an object' => ['status' => 'done', 'manifest_scanned' => '1', 'findings' => '["x"]'],
            'entry without item' => [
                'status' => 'done', 'manifest_scanned' => '1',
                'findings' => '[{"category":"location","where":"manifest"}]',
            ],
            'unknown place' => [
                'status' => 'done', 'manifest_scanned' => '1',
                'findings' => '[{"category":"location","where":"elsewhere","item":"x"}]',
            ],
        ];
        foreach ($unusable as $name => $stored) {
            $this->stored = [];
            $this->exiftoolCalls = 0;

            self::assertFalse($this->rescan($stored, [['IFD0:Artist' => 'x']]), $name);
            self::assertSame([], $this->stored, "$name: nothing written");
            self::assertSame(0, $this->exiftoolCalls, "$name: ExifTool not run");
        }
    }

    // --- The installed version, from the environment check ---

    #[Test]
    public function ac5TheInstalledExiftoolVersionComesFromAPassedCheck(): void
    {
        self::assertSame('13.55', c2pa_check_installed_exiftool_version(self::environment()));
        self::assertNull(c2pa_check_installed_exiftool_version(self::environment('0.13.0', '')));
        self::assertNull(c2pa_check_installed_exiftool_version(['operational' => true, 'checks' => []]));
        self::assertNull(c2pa_check_installed_exiftool_version(['operational' => false, 'checks' => [
            ['id' => 'exiftool', 'ok' => false, 'reason' => 'timed_out', 'value' => '13.55'],
        ]]));
    }

    // --- AC2/AC5: the selection ---

    #[Test]
    public function ac2TheQuerySelectsRowsReadWithAnotherExiftoolVersion(): void
    {
        $GLOBALS['resource_deletion_state'] = 3;
        FakeResourceSpace::$resourceRows = [['value' => '7']];

        self::assertSame([7], c2pa_check_scan_exiftool_outdated(4, 50, '13.55'));

        $query = FakeResourceSpace::$queries[0];
        $sql = (string) preg_replace('/\s+/', ' ', $query['sql']);
        self::assertStringStartsWith('SELECT r.ref value FROM resource r', ltrim($sql));
        self::assertStringContainsString('JOIN c2pa_check_privacy p ON p.resource = r.ref', $sql);
        self::assertStringNotContainsString('LEFT JOIN', $sql);
        self::assertStringContainsString("TRIM(IFNULL(r.file_extension, '')) <> ''", $sql);
        self::assertStringContainsString('(p.exiftool_version IS NULL OR p.exiftool_version <> ?)', $sql);
        self::assertStringContainsString('r.archive <> ?', $sql);
        self::assertStringContainsString('ORDER BY r.ref LIMIT ?', $sql);
        self::assertSame(['i', 4, 's', '13.55', 'i', 3, 'i', 50], $query['parameters']);
        self::assertTrue($query['exceptionMode']);
    }

    #[Test]
    public function ac5AFailingQueryGivesNull(): void
    {
        FakeResourceSpace::$queryThrows = true;

        self::assertNull(c2pa_check_scan_exiftool_outdated(0, 50, '13.55'));
    }

    // --- AC4: order, budget, and a check per selection ---

    /**
     * @param list<int> $refs
     * @return \Closure(int, int): list<int>
     */
    private static function page(array $refs): \Closure
    {
        return static fn (int $after, int $limit): array
            => array_values(array_filter($refs, static fn (int $r): bool => $r > $after));
    }

    #[Test]
    public function ac4EachSelectionHasItsOwnCheckInOrder(): void
    {
        $done = [];
        $check = static function (string $name) use (&$done): \Closure {
            return static function (int $ref) use ($name, &$done): void {
                $done[] = "$name $ref";
            };
        };

        $count = c2pa_check_scan_in_order(
            [self::page([9]), self::page([3, 8]), self::page([1, 9])],
            $check('whole'),
            static fn (): float => 0.0,
            300,
            100,
            [null, null, $check('file')]
        );

        self::assertSame(5, $count);
        self::assertSame(['whole 9', 'whole 3', 'whole 8', 'file 1', 'file 9'], $done);
    }

    #[Test]
    public function ac4TheBudgetCoversAllThreeSelections(): void
    {
        $done = [];
        $clock = 0.0;

        c2pa_check_scan_in_order(
            [self::page([1]), self::page([2]), self::page([3, 4])],
            static function (int $ref) use (&$done, &$clock): void {
                $done[] = $ref;
                $clock += 100.0;
            },
            static function () use (&$clock): float {
                return $clock;
            },
            300
        );

        self::assertSame([1, 2, 3], $done);
    }

    // --- AC6: the setup page ---

    /** @return array<string, string> */
    private static function lang(string $code): array
    {
        $lang = [];
        require self::PLUGIN . '/languages/en.php';
        if ($code !== 'en') {
            require self::PLUGIN . '/languages/' . $code . '.php';
        }
        /** @var array<string, string> $lang */
        return $lang;
    }

    #[Test]
    public function ac6TheSetupPageNamesTheNumberReadWithAnotherExiftool(): void
    {
        foreach (['en', 'nl'] as $code) {
            $lang = self::lang($code);
            $html = c2pa_check_render_scan_status(0, $lang, '/rep', 0, 5);

            self::assertStringContainsString('data-c2pa-exiftool-outdated="5"', $html, $code);
            $line = str_replace('%n', '5', $lang['c2pa_check_scan_exiftool_outdated']);
            self::assertStringContainsString(htmlspecialchars($line, ENT_QUOTES), $html, $code);
            self::assertStringNotContainsString('data-c2pa-outdated', $html, 'the verifier line is separate');
        }
    }

    #[Test]
    public function ac6WithNoneThereIsNoLineAndUnreadableSaysSo(): void
    {
        foreach (['en', 'nl'] as $code) {
            $lang = self::lang($code);

            self::assertStringNotContainsString(
                'data-c2pa-exiftool-outdated',
                c2pa_check_render_scan_status(0, $lang, '/rep', 0, 0) . c2pa_check_render_scan_status(0, $lang, '/rep')
            );
            $html = c2pa_check_render_scan_status(0, $lang, '/rep', 0, null);
            self::assertStringContainsString('data-c2pa-exiftool-outdated="unknown"', $html, $code);
            self::assertStringContainsString(
                htmlspecialchars($lang['c2pa_check_scan_exiftool_outdated_unknown'], ENT_QUOTES),
                $html,
                $code
            );
        }
    }

    #[Test]
    public function ac6TheLineIsEscaped(): void
    {
        $lang = ['c2pa_check_scan_exiftool_outdated' => '<b>%n', 'c2pa_check_scan_exiftool_outdated_unknown' => '<b>?'];

        $html = c2pa_check_render_scan_status(0, $lang, '/rep', 0, 2)
            . c2pa_check_render_scan_status(0, $lang, '/rep', 0, null);

        self::assertStringNotContainsString('<b>', $html);
    }

    #[Test]
    public function ac6TheCountUsesTheConditionsOfTheSelection(): void
    {
        $GLOBALS['resource_deletion_state'] = 3;
        FakeResourceSpace::$resourceRows = [['value' => '5']];

        self::assertSame(5, c2pa_check_scan_exiftool_outdated_count('13.55'));

        $query = FakeResourceSpace::$queries[0];
        $sql = (string) preg_replace('/\s+/', ' ', $query['sql']);
        self::assertStringStartsWith('SELECT COUNT(*) value FROM resource r', ltrim($sql));
        self::assertStringContainsString('JOIN c2pa_check_privacy p ON p.resource = r.ref', $sql);
        self::assertStringContainsString("TRIM(IFNULL(r.file_extension, '')) <> ''", $sql);
        self::assertStringContainsString('(p.exiftool_version IS NULL OR p.exiftool_version <> ?)', $sql);
        self::assertStringContainsString('r.archive <> ?', $sql);
        self::assertStringNotContainsString('LIMIT', $sql);
        self::assertSame(['i', 0, 's', '13.55', 'i', 3], $query['parameters']);
        self::assertTrue($query['exceptionMode']);
    }

    #[Test]
    public function ac6ACountThatCannotBeReadIsNull(): void
    {
        FakeResourceSpace::$queryThrows = true;

        self::assertNull(c2pa_check_scan_exiftool_outdated_count('13.55'));
    }

    // --- AC4/AC5: the cron entry ---

    #[Test]
    public function ac4TheCronScanAsksForNewThenVerifierThenExiftoolOutdated(): void
    {
        $GLOBALS['resource_deletion_state'] = 3;

        self::assertSame(0, c2pa_check_cron_scan(static fn (): array => self::environment()));

        self::assertCount(6, FakeResourceSpace::$queries, 'SPEC-013, SPEC-003 amendment 1 and SPEC-016 added three');
        $first = FakeResourceSpace::$queries[0]['sql'];
        self::assertStringContainsString('v.resource IS NULL OR p.resource IS NULL', $first);
        self::assertStringContainsString('v.verifier_version <> ?', FakeResourceSpace::$queries[1]['sql']);
        self::assertStringContainsString('p.exiftool_version <> ?', FakeResourceSpace::$queries[2]['sql']);
        self::assertSame('13.55', FakeResourceSpace::$queries[2]['parameters'][3]);
    }

    #[Test]
    public function ac5WithoutAnExiftoolVersionThereIsNoThirdSelection(): void
    {
        c2pa_check_cron_scan(static fn (): array => self::environment('0.13.0', ''));

        self::assertCount(5, FakeResourceSpace::$queries, 'the verifier ones, SPEC-013\'s, SPEC-003\'s, SPEC-016\'s');
        self::assertStringNotContainsString('exiftool_version', FakeResourceSpace::$queries[2]['sql']);
    }
}
