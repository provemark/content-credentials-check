<?php

declare(strict_types=1);

namespace C2paCheck\Tests\Unit;

use C2paCheck\Tests\Unit\Fixtures\FakeResourceSpace;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

/**
 * SPEC-009 AC2-AC5: rows from another verifier version are checked again by
 * the cron scan, after resources without a row; error rows record the
 * installed version so that each resource is retried once per version. The
 * real cron run is tested by tests/integration/recheck.sh.
 */
#[Group('SPEC-009')]
#[RunTestsInSeparateProcesses]
final class RecheckTest extends TestCase
{
    private const PLUGIN = __DIR__ . '/../../plugin/c2pa_check';
    private const IMAGES = __DIR__ . '/../fixtures/images';

    /** @var list<array{int, array<string, mixed>}> */
    private array $stored = [];

    protected function setUp(): void
    {
        require_once __DIR__ . '/fixtures/resourcespace/FakeResourceSpace.php';
        require_once __DIR__ . '/fixtures/resourcespace/fakes.php';
        require_once self::PLUGIN . '/include/verification.php';
        require_once self::PLUGIN . '/include/library_scan.php';
        require_once self::PLUGIN . '/include/setup_page.php';
        FakeResourceSpace::reset('');
    }

    /** @return array{operational: bool, checks: list<array<string, mixed>>} */
    private static function environment(string $version): array
    {
        return [
            'operational' => true,
            'checks' => [
                ['id' => 'php', 'ok' => true, 'reason' => 'ok', 'value' => '8.3.6'],
                ['id' => 'verifier', 'ok' => true, 'reason' => 'ok', 'value' => $version],
            ],
        ];
    }

    /**
     * @param callable(resource): array{format: string, has_manifest: bool, state: string,
     *     failures: list<array{code: string, url: string}>, version: string} $verify
     */
    private function verifyResource(string|false $path, callable $verify): void
    {
        c2pa_check_verify_resource(
            7,
            static fn (): array => self::environment('9.9.9'),
            static fn (int $ref): string|false => $path,
            $verify,
            function (int $ref, array $row): void {
                $this->stored[] = [$ref, $row];
            },
            static fn (): string => '2026-12-08 12:00:00',
        );
    }

    /** @return array<string, mixed> */
    private function onlyRow(): array
    {
        self::assertCount(1, $this->stored);
        return $this->stored[0][1];
    }

    private static function valid(): \Closure
    {
        return static fn ($stream): array => [
            'format' => 'jpeg', 'has_manifest' => true, 'state' => 'Valid', 'failures' => [], 'version' => '9.9.9',
        ];
    }

    // --- AC3: error rows record the installed version ---

    #[Test]
    public function ac3AMissingFileRecordsTheInstalledVersion(): void
    {
        $missing = sys_get_temp_dir() . '/c2pa-check-no-such-file-' . bin2hex(random_bytes(4));
        $this->verifyResource($missing, self::valid());

        $row = $this->onlyRow();
        self::assertSame('file_missing', $row['error']);
        self::assertSame('9.9.9', $row['verifier_version']);
    }

    #[Test]
    public function ac3NoPathRecordsTheInstalledVersion(): void
    {
        $this->verifyResource(false, self::valid());

        self::assertSame('9.9.9', $this->onlyRow()['verifier_version']);
    }

    #[Test]
    public function ac3AnUnreadableFileRecordsTheInstalledVersion(): void
    {
        if (function_exists('posix_geteuid') && posix_geteuid() === 0) {
            self::markTestSkipped('root can read a file without read permission');
        }
        $path = tempnam(sys_get_temp_dir(), 'c2pa-check-');
        self::assertIsString($path);
        file_put_contents($path, 'bytes');
        chmod($path, 0000);
        try {
            $this->verifyResource($path, self::valid());
        } finally {
            chmod($path, 0600);
            unlink($path);
        }

        $row = $this->onlyRow();
        self::assertSame('file_unreadable', $row['error']);
        self::assertSame('9.9.9', $row['verifier_version']);
    }

    #[Test]
    public function ac3AVerifierExceptionRecordsTheInstalledVersion(): void
    {
        $this->verifyResource(self::IMAGES . '/C-signed.jpg', static function ($stream): array {
            throw new \RuntimeException('boom');
        });

        $row = $this->onlyRow();
        self::assertSame('verifier_exception', $row['error']);
        self::assertSame('9.9.9', $row['verifier_version']);
    }

    #[Test]
    public function ac3AnUnknownVerifierStateRecordsTheInstalledVersion(): void
    {
        $this->verifyResource(self::IMAGES . '/C-signed.jpg', static fn ($stream): array => [
            'format' => 'jpeg', 'has_manifest' => true, 'state' => 'Maybe', 'failures' => [], 'version' => '9.9.9',
        ]);

        $row = $this->onlyRow();
        self::assertSame('verifier_exception', $row['error']);
        self::assertSame('9.9.9', $row['verifier_version']);
    }

    #[Test]
    public function aResultRowStillTakesTheVersionTheVerifierReports(): void
    {
        $this->verifyResource(self::IMAGES . '/C-signed.jpg', static fn ($stream): array => [
            'format' => 'jpeg', 'has_manifest' => true, 'state' => 'Valid', 'failures' => [], 'version' => '9.9.8',
        ]);

        self::assertSame('9.9.8', $this->onlyRow()['verifier_version']);
    }

    // --- The installed version, from the environment check ---

    #[Test]
    public function ac5TheInstalledVersionComesFromAPassedVerifierCheck(): void
    {
        self::assertSame('0.13.0', c2pa_check_installed_verifier_version(self::environment('0.13.0')));
        self::assertNull(c2pa_check_installed_verifier_version(self::environment('')));
        self::assertNull(c2pa_check_installed_verifier_version(['operational' => true, 'checks' => []]));
        self::assertNull(c2pa_check_installed_verifier_version(['operational' => false, 'checks' => [
            ['id' => 'verifier', 'ok' => false, 'reason' => 'mismatch', 'value' => '0.13.0'],
        ]]));
        self::assertNull(c2pa_check_installed_verifier_version(['operational' => true, 'checks' => [
            ['id' => 'verifier', 'ok' => true, 'reason' => 'ok', 'value' => 13],
        ]]));
    }

    // --- AC2: the selection of outdated rows ---

    #[Test]
    public function ac2TheOutdatedQuerySelectsRowsFromAnotherVersion(): void
    {
        $GLOBALS['resource_deletion_state'] = 3;
        FakeResourceSpace::$resourceRows = [['value' => '7'], ['value' => '9']];

        self::assertSame([7, 9], c2pa_check_scan_outdated(4, 50, '0.13.0'));

        self::assertCount(1, FakeResourceSpace::$queries);
        $query = FakeResourceSpace::$queries[0];
        $sql = (string) preg_replace('/\s+/', ' ', $query['sql']);
        self::assertStringStartsWith('SELECT ', ltrim($sql));
        self::assertStringContainsString('FROM resource r', $sql);
        self::assertStringContainsString('JOIN c2pa_check_verification v ON v.resource = r.ref', $sql);
        self::assertStringNotContainsString('LEFT JOIN', $sql);
        self::assertStringContainsString('r.ref > ?', $sql);
        self::assertStringContainsString("TRIM(IFNULL(r.file_extension, '')) <> ''", $sql);
        self::assertStringContainsString('(v.verifier_version IS NULL OR v.verifier_version <> ?)', $sql);
        self::assertStringContainsString('r.archive <> ?', $sql);
        self::assertStringContainsString('ORDER BY r.ref LIMIT ?', $sql);
        self::assertSame(['i', 4, 's', '0.13.0', 'i', 3, 'i', 50], $query['parameters']);
        self::assertTrue($query['exceptionMode'], 'query errors throw instead of exit()');
    }

    #[Test]
    public function ac2WithoutADeletedStateThereIsNoArchiveCondition(): void
    {
        unset($GLOBALS['resource_deletion_state']);

        c2pa_check_scan_outdated(-5, 50, '0.13.0');

        self::assertStringNotContainsString('archive', FakeResourceSpace::$queries[0]['sql']);
        self::assertSame(['i', 0, 's', '0.13.0', 'i', 50], FakeResourceSpace::$queries[0]['parameters']);
    }

    #[Test]
    public function ac5AFailingOutdatedQueryGivesNullAndRestoresTheMode(): void
    {
        FakeResourceSpace::$queryThrows = true;
        $GLOBALS['use_error_exception'] = 'before';

        self::assertNull(c2pa_check_scan_outdated(0, 50, '0.13.0'));
        self::assertSame('before', $GLOBALS['use_error_exception']);
    }

    // --- AC4: order and budget over both selections ---

    /**
     * @param list<int>                    $refs
     * @param list<array{string, int}>     $calls
     * @return \Closure(int, int): list<int>
     */
    private static function pages(string $name, array $refs, array &$calls): \Closure
    {
        return static function (int $after, int $limit) use ($name, $refs, &$calls): array {
            $calls[] = [$name, $after];
            return array_slice(array_values(array_filter($refs, static fn (int $r): bool => $r > $after)), 0, $limit);
        };
    }

    #[Test]
    public function ac4ResourcesWithoutARowComeFirstThenOutdatedOnes(): void
    {
        $calls = [];
        $checked = [];

        $count = c2pa_check_scan_in_order(
            [self::pages('new', [20, 30], $calls), self::pages('outdated', [5, 25, 40], $calls)],
            static function (int $ref) use (&$checked): void {
                $checked[] = $ref;
            },
            static fn (): float => 0.0,
            300,
            2
        );

        self::assertSame(5, $count);
        self::assertSame([20, 30, 5, 25, 40], $checked);
        self::assertSame(
            [['new', 0], ['new', 30], ['outdated', 0], ['outdated', 25], ['outdated', 40]],
            $calls,
            'each selection pages from the lowest ref'
        );
    }

    #[Test]
    public function ac4TheBudgetCoversBothSelections(): void
    {
        $calls = [];
        $checked = [];
        $clock = 0.0;

        c2pa_check_scan_in_order(
            [self::pages('new', [1, 2], $calls), self::pages('outdated', [3, 4, 5], $calls)],
            static function (int $ref) use (&$checked, &$clock): void {
                $checked[] = $ref;
                $clock += 110.0;
            },
            static function () use (&$clock): float {
                return $clock;
            },
            300
        );

        self::assertSame([1, 2, 3], $checked);
    }

    #[Test]
    public function ac4ABudgetSpentOnNewResourcesQueriesNoOutdatedOnes(): void
    {
        $calls = [];
        $clock = 0.0;

        c2pa_check_scan_in_order(
            [self::pages('new', [1, 2, 3], $calls), self::pages('outdated', [4], $calls)],
            static function (int $ref) use (&$clock): void {
                $clock += 200.0;
            },
            static function () use (&$clock): float {
                return $clock;
            },
            300
        );

        self::assertSame([['new', 0]], $calls);
    }

    #[Test]
    public function ac5AFailedFirstSelectionStillLetsTheSecondRun(): void
    {
        $calls = [];
        $checked = [];

        c2pa_check_scan_in_order(
            [static fn (int $after, int $limit): ?array => null, self::pages('outdated', [4], $calls)],
            static function (int $ref) use (&$checked): void {
                $checked[] = $ref;
            },
            static fn (): float => 0.0,
            300
        );

        self::assertSame([4], $checked);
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
    public function ac6TheSetupPageNamesTheNumberOfOutdatedResources(): void
    {
        foreach (['en', 'nl'] as $code) {
            $lang = self::lang($code);
            $html = c2pa_check_render_scan_status(0, $lang, '/rep', 4);

            self::assertStringContainsString('data-c2pa-outdated="4"', $html, $code);
            $line = str_replace('%n', '4', $lang['c2pa_check_scan_outdated']);
            self::assertStringContainsString(htmlspecialchars($line, ENT_QUOTES), $html, $code);
            self::assertStringContainsString('data-c2pa-not-checked="0"', $html, 'the SPEC-006 line stays');
        }
    }

    #[Test]
    public function ac6WithoutOutdatedResourcesThereIsNoLine(): void
    {
        $lang = self::lang('en');

        self::assertStringNotContainsString('data-c2pa-outdated', c2pa_check_render_scan_status(3, $lang, '/rep', 0));
        self::assertStringNotContainsString('data-c2pa-outdated', c2pa_check_render_scan_status(3, $lang, '/rep'));
    }

    #[Test]
    public function ac6ANumberThatCannotBeReadSaysSo(): void
    {
        foreach (['en', 'nl'] as $code) {
            $lang = self::lang($code);
            $html = c2pa_check_render_scan_status(0, $lang, '/rep', null);

            self::assertStringContainsString('data-c2pa-outdated="unknown"', $html, $code);
            self::assertStringContainsString(
                htmlspecialchars($lang['c2pa_check_scan_outdated_unknown'], ENT_QUOTES),
                $html,
                $code
            );
        }
    }

    #[Test]
    public function ac6TheLineIsEscaped(): void
    {
        $lang = ['c2pa_check_scan_outdated' => '<b>%n', 'c2pa_check_scan_outdated_unknown' => '<b>?'];

        $html = c2pa_check_render_scan_status(0, $lang, '/rep', 2)
            . c2pa_check_render_scan_status(0, $lang, '/rep', null);

        self::assertStringNotContainsString('<b>', $html);
    }

    #[Test]
    public function ac6TheCountUsesTheConditionsOfTheSelection(): void
    {
        $GLOBALS['resource_deletion_state'] = 3;
        FakeResourceSpace::$resourceRows = [['value' => '4']];

        self::assertSame(4, c2pa_check_scan_outdated_count('0.13.0'));

        $query = FakeResourceSpace::$queries[0];
        $sql = (string) preg_replace('/\s+/', ' ', $query['sql']);
        self::assertStringStartsWith('SELECT COUNT(*) value FROM resource r', ltrim($sql));
        self::assertStringContainsString('JOIN c2pa_check_verification v ON v.resource = r.ref', $sql);
        self::assertStringContainsString('r.ref > ?', $sql);
        self::assertStringContainsString("TRIM(IFNULL(r.file_extension, '')) <> ''", $sql);
        self::assertStringContainsString('(v.verifier_version IS NULL OR v.verifier_version <> ?)', $sql);
        self::assertStringContainsString('r.archive <> ?', $sql);
        self::assertStringNotContainsString('LIMIT', $sql);
        self::assertSame(['i', 0, 's', '0.13.0', 'i', 3], $query['parameters']);
        self::assertTrue($query['exceptionMode']);
    }

    #[Test]
    public function ac6ACountThatCannotBeReadIsNull(): void
    {
        FakeResourceSpace::$resourceRows = [['value' => 'x']];
        self::assertNull(c2pa_check_scan_outdated_count('0.13.0'));

        FakeResourceSpace::$queryThrows = true;
        self::assertNull(c2pa_check_scan_outdated_count('0.13.0'));
    }

    // --- AC5: the cron entry ---

    #[Test]
    public function ac5WithoutAnInstalledVersionNothingIsChecked(): void
    {
        $checked = c2pa_check_cron_scan(static fn (): array => self::environment(''));

        self::assertSame(0, $checked);
        self::assertSame([], FakeResourceSpace::$queries);
    }

    #[Test]
    public function ac4TheCronScanAsksForNewResourcesThenOutdatedOnes(): void
    {
        $GLOBALS['resource_deletion_state'] = 3;

        self::assertSame(0, c2pa_check_cron_scan(static fn (): array => self::environment('0.13.0')));

        self::assertCount(5, FakeResourceSpace::$queries, 'SPEC-013, SPEC-003 amendment 1 and SPEC-016 added three');
        $first = FakeResourceSpace::$queries[0]['sql'];
        self::assertStringContainsString('v.resource IS NULL OR p.resource IS NULL', $first);
        self::assertStringContainsString('v.verifier_version <> ?', FakeResourceSpace::$queries[1]['sql']);
        self::assertSame('0.13.0', FakeResourceSpace::$queries[1]['parameters'][3]);
    }
}
