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
 * SPEC-018 at unit level: no query of the plugin starts ResourceSpace's
 * structure check, and the plugin adds its own tables and columns, with
 * ResourceSpace's functions replaced by fakes. The real failure is tested
 * by tests/integration/database-errors.sh.
 */
#[Group('SPEC-018')]
#[RunTestsInSeparateProcesses]
final class DatabaseTest extends TestCase
{
    private const PLUGIN = __DIR__ . '/../../plugin/c2pa_check';
    private const IMAGES = __DIR__ . '/../fixtures/images';

    protected function setUp(): void
    {
        require_once __DIR__ . '/fixtures/resourcespace/FakeResourceSpace.php';
        require_once __DIR__ . '/fixtures/resourcespace/fakes.php';
        require_once self::PLUGIN . '/include/database.php';
        require_once self::PLUGIN . '/include/environment.php';
        require_once self::PLUGIN . '/include/upload_hook.php';
        require_once self::PLUGIN . '/include/library_scan.php';
        FakeResourceSpace::reset(self::IMAGES . '/C-signed.jpg');
    }

    /** @return array{operational: true, checks: list<array{id: string, ok: true, reason: string, value: string}>} */
    private static function environment(): array
    {
        return ['operational' => true, 'checks' => [
            ['id' => 'verifier', 'ok' => true, 'reason' => 'ok', 'value' => '0.13.0'],
            ['id' => 'exiftool', 'ok' => true, 'reason' => 'ok', 'value' => '13.55'],
        ]];
    }

    private static function columnCannotBeAdded(): void
    {
        FakeResourceSpace::$missing = ['c2pa_check_verification.signed_at'];
        FakeResourceSpace::$structThrows = true;
        FakeResourceSpace::$structAdds = false;
    }

    // --- AC6: every query ---

    #[Test]
    public function ac6OnlyOneFunctionQueriesTheDatabase(): void
    {
        $calls = [];
        $files = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator(
            self::PLUGIN,
            \FilesystemIterator::SKIP_DOTS
        ));
        foreach ($files as $file) {
            self::assertInstanceOf(\SplFileInfo::class, $file);
            $path = $file->getPathname();
            if ($file->getExtension() !== 'php' || str_contains($path, '/vendor/')) {
                continue;
            }
            foreach (\PhpToken::tokenize((string) file_get_contents($path)) as $token) {
                // also as a string, the way a function is passed as a callable
                if (preg_match('/^[\'"\\\\]*(ps_(query|value|array)|sql_\w+)[\'"]?$/', $token->text) === 1) {
                    $calls[] = basename($path) . ': ' . $token->text;
                }
            }
        }
        self::assertSame(['database.php: ps_query'], $calls);
    }

    #[Test]
    public function ac6NoQueryStartsTheStructureCheck(): void
    {
        c2pa_check_upload_hook(42, self::environment(...));
        c2pa_check_cron_scan(self::environment(...));
        require_once self::PLUGIN . '/include/delete_hook.php';
        c2pa_check_delete_hook(42);

        $all = [...FakeResourceSpace::$queries, ...FakeResourceSpace::$otherQueries];
        self::assertGreaterThan(10, count($all));
        foreach ($all as $query) {
            self::assertFalse($query['dbstruct'], $query['sql']);
            self::assertTrue($query['exceptionMode'], $query['sql']);
        }
    }

    // --- AC9: cost ---

    #[Test]
    public function ac9WithNothingMissingOneQueryMorePerRequest(): void
    {
        c2pa_check_upload_hook(42, self::environment(...));
        c2pa_check_upload_hook(43, self::environment(...));

        self::assertCount(6, FakeResourceSpace::$queries, 'SPEC-031: three writes per upload');
        $schema = array_filter(
            FakeResourceSpace::$otherQueries,
            static fn (array $q): bool => str_contains($q['sql'], 'information_schema')
        );
        self::assertCount(1, $schema);
        self::assertSame([], FakeResourceSpace::$structCalls);
    }

    // --- AC3: missing parts are added ---

    #[Test]
    public function ac3AMissingColumnIsAddedAndTheRowsAreStored(): void
    {
        FakeResourceSpace::$missing = ['c2pa_check_verification.signed_at'];

        c2pa_check_upload_hook(42, self::environment(...));

        self::assertCount(1, FakeResourceSpace::$structCalls);
        self::assertSame(
            realpath(self::PLUGIN . '/dbstruct'),
            realpath(FakeResourceSpace::$structCalls[0]['path']),
            'the plugin\'s own folder only'
        );
        self::assertTrue(FakeResourceSpace::$structCalls[0]['exceptionMode'], 'errors throw instead of exit()');
        self::assertCount(3, FakeResourceSpace::$queries); // SPEC-031: and the fingerprints
        self::assertSame([], FakeResourceSpace::$rollbacks);
    }

    #[Test]
    public function ac3AMissingTableIsAdded(): void
    {
        $table = 'c2pa_check_privacy';
        $lines = file(self::PLUGIN . "/dbstruct/table_$table.txt", FILE_IGNORE_NEW_LINES);
        self::assertIsArray($lines);
        FakeResourceSpace::$missing = array_map(
            static fn (string $line): string => $table . '.' . explode(',', $line)[0],
            $lines
        );

        c2pa_check_upload_hook(42, self::environment(...));

        self::assertCount(1, FakeResourceSpace::$structCalls);
        self::assertCount(3, FakeResourceSpace::$queries); // SPEC-031: and the fingerprints
    }

    // --- AC1: what cannot be added ---

    #[Test]
    public function ac1WhenItCannotBeAddedAnUploadStoresNothing(): void
    {
        self::columnCannotBeAdded();

        c2pa_check_upload_hook(42, self::environment(...));
        c2pa_check_upload_hook(43, self::environment(...));

        self::assertSame([], FakeResourceSpace::$queries);
        self::assertCount(1, FakeResourceSpace::$structCalls, 'once per request');
        self::assertSame(['CheckDBStruct'], FakeResourceSpace::$rollbacks, 'the open transaction');
        self::assertArrayNotHasKey('use_error_exception', $GLOBALS, 'the mode is as it was');
    }

    #[Test]
    public function ac1WhenItSilentlyFailsAnUploadStoresNothing(): void
    {
        self::columnCannotBeAdded();
        FakeResourceSpace::$structThrows = false;

        c2pa_check_upload_hook(42, self::environment(...));

        self::assertSame([], FakeResourceSpace::$queries);
    }

    #[Test]
    public function ac1ARescanAndCronDoNothingEither(): void
    {
        self::columnCannotBeAdded();

        self::assertSame(0, c2pa_check_cron_scan(self::environment(...)));
        c2pa_check_rescan_resource(42, self::environment(...));

        self::assertSame([], FakeResourceSpace::$queries);
        self::assertCount(1, FakeResourceSpace::$structCalls);
    }

    #[Test]
    public function ac1WhenTheTablesCannotBeReadAnUploadStoresNothing(): void
    {
        FakeResourceSpace::$queryThrowsFor = 'information_schema';

        c2pa_check_upload_hook(42, self::environment(...));

        self::assertSame([], FakeResourceSpace::$queries);
    }

    #[Test]
    public function ac1TheErrorModeIsPutBack(): void
    {
        self::assertTrue(c2pa_check_tables_ready());
        self::assertArrayNotHasKey('use_error_exception', $GLOBALS);
    }

    // --- AC4: two at once ---

    #[Test]
    public function ac4AnotherRequestWasFirst(): void
    {
        self::columnCannotBeAdded();
        FakeResourceSpace::$structAdds = true; // adding fails, but the column is there afterwards

        c2pa_check_upload_hook(42, self::environment(...));

        self::assertCount(3, FakeResourceSpace::$queries); // SPEC-031: and the fingerprints
        self::assertSame(['CheckDBStruct'], FakeResourceSpace::$rollbacks);
    }

    // --- AC5: the setup page says so ---

    /** @return array<string, string> */
    private static function lang(string $code): array
    {
        $lang = [];
        require self::PLUGIN . "/languages/$code.php";
        /** @var array<string, string> $lang */
        return $lang;
    }

    /** The setup page's requirements, as HTML. */
    private static function setupPage(string $code): string
    {
        require_once self::PLUGIN . '/include/setup_page.php';
        return c2pa_check_render_environment(
            c2pa_check_with_tables(self::environment(), c2pa_check_tables_ready()),
            self::lang($code)
        );
    }

    #[Test]
    public function ac5TheSetupPageSaysThatTheTablesAreThere(): void
    {
        $html = self::setupPage('en');

        self::assertStringContainsString(
            '<tr data-check="tables" data-ok="yes"><td>Database tables</td><td>OK</td><td></td></tr>',
            $html
        );
        self::assertStringContainsString('data-operational="yes"', $html);
    }

    #[Test]
    public function ac5TheSetupPageAddsWhatIsMissing(): void
    {
        FakeResourceSpace::$missing = ['c2pa_check_verification.signed_at'];

        self::assertStringContainsString('data-check="tables" data-ok="yes"', self::setupPage('en'));
        self::assertCount(1, FakeResourceSpace::$structCalls);
    }

    #[Test]
    public function ac5TheSetupPageSaysThatAPartIsMissingInEnglish(): void
    {
        self::columnCannotBeAdded();
        $html = self::setupPage('en');

        self::assertStringContainsString(
            '<tr data-check="tables" data-ok="no"><td>Database tables</td>'
                . '<td>A table or column is missing and could not be added</td><td></td></tr>',
            $html
        );
        self::assertStringContainsString('data-operational="no"', $html);
        self::assertStringNotContainsString('signed_at', $html);
        self::assertStringNotContainsString('Duplicate', $html, 'no database error');
    }

    #[Test]
    public function ac5TheSetupPageSaysThatAPartIsMissingInDutch(): void
    {
        self::columnCannotBeAdded();

        self::assertStringContainsString(
            '<tr data-check="tables" data-ok="no"><td>Databasetabellen</td>'
                . '<td>Een tabel of kolom ontbreekt en kon niet worden toegevoegd</td><td></td></tr>',
            self::setupPage('nl')
        );
    }

    #[Test]
    public function ac5ThePluginStaysNotOperationalWhenSomethingElseFails(): void
    {
        $environment = ['operational' => false, 'checks' => []];

        $result = c2pa_check_with_tables($environment, true);

        self::assertFalse($result['operational']);
        self::assertSame(['tables'], array_column($result['checks'], 'id'));
    }

    // --- AC7: readers only read ---

    #[Test]
    public function ac7TheResourcePageAndTheReportAddNothing(): void
    {
        self::columnCannotBeAdded();
        FakeResourceSpace::$queryThrows = true;
        FakeResourceSpace::$permissions = ['a'];
        $GLOBALS['ref'] = '42';
        $GLOBALS['k'] = '';
        $GLOBALS['lang'] = [];
        require_once self::PLUGIN . '/hooks/view.php';
        require_once self::PLUGIN . '/include/report_data.php';

        ob_start();
        try {
            HookC2pa_checkViewCustompanels();
        } finally {
            $html = ob_get_clean();
        }

        self::assertSame('', $html);
        self::assertNull(c2pa_check_report_scope());
        self::assertNull(c2pa_check_report_rows_page(0, 10));
        self::assertSame([], FakeResourceSpace::$structCalls);
    }

    // --- AC10: with ResourceSpace's debug log on ---

    /** @return array<string, array{array<string, bool|null>, bool}> */
    public static function debugLogs(): array
    {
        return [
            'on in the configuration' => [['debug_log' => true], false],
            'on for this user' => [['debug_log_override' => true], false],
            'not looked yet, on for this user' => [[], true],
            'both, and the mode set' => [
                ['debug_log' => true, 'debug_log_override' => true, 'use_error_exception' => true],
                false,
            ],
            'off' => [['debug_log' => false, 'debug_log_override' => false, 'use_error_exception' => false], false],
            'empty' => [['debug_log' => null, 'debug_log_override' => null, 'use_error_exception' => null], false],
        ];
    }

    /** @return array<string, mixed> the three settings, as far as they exist */
    private static function settings(): array
    {
        $names = ['debug_log', 'debug_log_override', 'use_error_exception'];
        $settings = [];
        foreach ($names as $name) {
            if (array_key_exists($name, $GLOBALS)) {
                $settings[$name] = $GLOBALS[$name];
            }
        }
        return $settings;
    }

    /** @param array<string, bool|null> $settings */
    private static function debugLog(array $settings, bool $onForUser): void
    {
        foreach (['debug_log', 'debug_log_override', 'use_error_exception'] as $name) {
            unset($GLOBALS[$name]);
        }
        foreach ($settings as $name => $value) {
            $GLOBALS[$name] = $value;
        }
        FakeResourceSpace::$debugLog = $onForUser;
    }

    /** @param array<string, bool|null> $settings */
    #[Test]
    #[DataProvider('debugLogs')]
    public function ac10AQueryThrowsAndLeavesTheSettingsAsTheyWere(array $settings, bool $onForUser): void
    {
        self::debugLog($settings, $onForUser);
        $before = self::settings();

        c2pa_check_query('SELECT 1');

        self::assertTrue(FakeResourceSpace::$queries[0]['exceptionMode']);
        self::assertSame(0, FakeResourceSpace::$debugLines);
        self::assertSame($before, self::settings());
    }

    /** @param array<string, bool|null> $settings */
    #[Test]
    #[DataProvider('debugLogs')]
    public function ac10AFailingQueryLeavesThemAsTheyWereToo(array $settings, bool $onForUser): void
    {
        self::debugLog($settings, $onForUser);
        $before = self::settings();
        FakeResourceSpace::$queryThrows = true;

        $thrown = false;
        try {
            c2pa_check_query('SELECT 1');
        } catch (\ErrorException) {
            $thrown = true;
        }

        self::assertTrue($thrown);
        self::assertTrue(FakeResourceSpace::$queries[0]['exceptionMode']);
        self::assertSame(0, FakeResourceSpace::$debugLines);
        self::assertSame($before, self::settings());
    }

    /** @param array<string, bool|null> $settings */
    #[Test]
    #[DataProvider('debugLogs')]
    public function ac10AddingTheTablesIsProtectedToo(array $settings, bool $onForUser): void
    {
        self::columnCannotBeAdded();
        self::debugLog($settings, $onForUser);
        $before = self::settings();

        self::assertFalse(c2pa_check_tables_ready());

        self::assertTrue(FakeResourceSpace::$structCalls[0]['exceptionMode']);
        self::assertSame(['CheckDBStruct'], FakeResourceSpace::$rollbacks);
        self::assertSame(0, FakeResourceSpace::$debugLines);
        self::assertSame($before, self::settings());
    }
}
