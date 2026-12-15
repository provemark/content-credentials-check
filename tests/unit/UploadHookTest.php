<?php

declare(strict_types=1);

namespace C2paCheck\Tests\Unit;

use C2paCheck\Tests\Unit\Fixtures\FakeResourceSpace;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

/**
 * SPEC-002: the upload hook's wiring to ResourceSpace, with ResourceSpace's
 * functions replaced by fakes (tests/unit/fixtures/resourcespace/fakes.php).
 * The real wiring is tested by tests/integration/verify-on-upload.sh.
 */
#[Group('SPEC-002')]
#[RunTestsInSeparateProcesses]
final class UploadHookTest extends TestCase
{
    private const PLUGIN = __DIR__ . '/../../plugin/c2pa_check';
    private const IMAGES = __DIR__ . '/../fixtures/images';

    protected function setUp(): void
    {
        require_once __DIR__ . '/fixtures/resourcespace/FakeResourceSpace.php';
        require_once __DIR__ . '/fixtures/resourcespace/fakes.php';
        require_once self::PLUGIN . '/hooks/all.php';
        require_once self::PLUGIN . '/include/upload_hook.php';
        FakeResourceSpace::reset(self::IMAGES . '/C-signed.jpg');
    }

    /**
     * An operational environment. Like the real check (SPEC-001), which loads
     * the verifier to compare its version, it registers the autoloader.
     *
     * @return array{operational: bool, checks: list<mixed>}
     */
    private static function operational(): array
    {
        require_once self::PLUGIN . '/include/autoload.php';
        c2pa_check_register_autoloader(self::PLUGIN . '/vendor/provemark/c2pa-verifier/src');
        return ['operational' => true, 'checks' => []];
    }

    #[Test]
    public function hookFunctionTakesTheParameterByItsName(): void
    {
        // hook() calls call_user_func_array() with ['resource_ref' => $ref].
        $parameters = (new \ReflectionFunction('HookC2pa_checkAllUploadfilesuccess'))->getParameters();

        self::assertCount(1, $parameters);
        self::assertSame('resource_ref', $parameters[0]->getName());
    }

    #[Test]
    public function writesTheVerdictThenThePrivacyRow(): void
    {
        FakeResourceSpace::$path = self::IMAGES . '/D-signed-personal.jpg';

        c2pa_check_upload_hook('42', self::operational(...));

        // The original, without generating folders: get_resource_path($ref, true, '', false, $extension)
        self::assertSame([42, true, '', false, 'jpg'], FakeResourceSpace::$paths[0]);

        // SPEC-031: between them, the resource's fingerprints (here without a key: only cleared)
        self::assertCount(3, FakeResourceSpace::$queries);
        self::assertSame('DELETE FROM c2pa_check_link WHERE resource = ?', FakeResourceSpace::$queries[1]['sql']);
        $verdict = FakeResourceSpace::$queries[0];
        $replace = static fn (string $table): string => '/^REPLACE INTO ' . $table . ' \(resource, status, /';
        self::assertMatchesRegularExpression($replace('c2pa_check_verification'), $verdict['sql']);
        self::assertSame(['i', 42, 's', 'valid'], array_slice($verdict['parameters'], 0, 4));
        self::assertCount(28, $verdict['parameters'], 'fourteen columns (SPEC-016: two more), a type and a value each');
        self::assertTrue($verdict['exceptionMode'], 'database errors throw instead of exit()');

        $privacy = FakeResourceSpace::$queries[2];
        self::assertMatchesRegularExpression($replace('c2pa_check_privacy'), $privacy['sql']);
        self::assertSame(['i', 42, 's', 'done'], array_slice($privacy['parameters'], 0, 4));
        self::assertCount(18, $privacy['parameters'], 'nine columns (SPEC-031: one more), a type and a value each');
        $json = $privacy['parameters'][5];
        self::assertIsString($json);
        $findings = json_decode($json, true);
        self::assertIsArray($findings);
        $where = ['file', 'file', 'file', 'file', 'file', 'manifest', 'manifest', 'manifest'];
        self::assertSame($where, array_column($findings, 'where'));
        self::assertSame(['i', 1], array_slice($privacy['parameters'], 6, 2), 'manifest_scanned 1');
    }

    #[Test]
    public function aFailingExiftoolStillStoresTheVerdict(): void
    {
        FakeResourceSpace::$exiftool = false;

        c2pa_check_upload_hook(42, self::operational(...));

        self::assertCount(3, FakeResourceSpace::$queries, 'SPEC-031: and the fingerprints');
        self::assertSame('valid', FakeResourceSpace::$queries[0]['parameters'][3]);
        self::assertSame('error', FakeResourceSpace::$queries[2]['parameters'][3]);
        self::assertContains('exiftool_failed', FakeResourceSpace::$queries[2]['parameters']);
    }

    #[Test]
    public function aFailedVerdictWriteStillScans(): void
    {
        FakeResourceSpace::$queryThrows = true;

        c2pa_check_upload_hook(42, self::operational(...));

        self::assertCount(4, FakeResourceSpace::$queries, 'the verdict twice, the fingerprints, the scan');
    }

    #[Test]
    public function aDatabaseFailureNeverReachesTheUpload(): void
    {
        FakeResourceSpace::$queryThrows = true;
        $GLOBALS['use_error_exception'] = 'before';

        c2pa_check_upload_hook(42, self::operational(...));

        self::assertCount(4, FakeResourceSpace::$queries);
        self::assertSame('before', $GLOBALS['use_error_exception']);
    }

    #[Test]
    public function exceptionModeIsRestoredWhenItWasUnset(): void
    {
        unset($GLOBALS['use_error_exception']);

        c2pa_check_upload_hook(42, self::operational(...));

        self::assertArrayNotHasKey('use_error_exception', $GLOBALS);
    }

    #[Test]
    public function aWarningIsCaughtAndShowsNothing(): void
    {
        set_error_handler(static function (int $errno, string $errstr): bool {
            // as ResourceSpace's errorhandler() does with $use_error_exception
            throw new \ErrorException($errstr);
        });
        try {
            $this->expectOutputString('');
            c2pa_check_upload_hook(42, static function (): array {
                trigger_error('a warning inside the plugin', E_USER_WARNING);
                return ['operational' => true, 'checks' => []];
            });
        } finally {
            restore_error_handler();
        }

        self::assertSame([], FakeResourceSpace::$queries);
    }

    #[Test]
    public function ac9NotOperationalTouchesNothing(): void
    {
        c2pa_check_upload_hook(42, static fn (): array => ['operational' => false, 'checks' => []]);

        self::assertSame([], FakeResourceSpace::$paths);
        self::assertSame([], FakeResourceSpace::$queries);
        self::assertFalse(class_exists('Provemark\\C2paVerifier\\Verifier\\Verifier', false));
    }

    #[Test]
    public function ac10ThePluginsOnlyDatabaseWriteIsItsOwnTable(): void
    {
        $writes = [];
        $files = new \RecursiveIteratorIterator(
            new \RecursiveDirectoryIterator(self::PLUGIN, \FilesystemIterator::SKIP_DOTS)
        );
        foreach ($files as $file) {
            self::assertInstanceOf(\SplFileInfo::class, $file);
            $path = $file->getPathname();
            if ($file->getExtension() !== 'php' || str_contains($path, '/vendor/')) {
                continue;
            }
            $code = (string) file_get_contents($path);
            $sqlWrite = '/\b(INSERT|UPDATE|DELETE|REPLACE|ALTER|DROP|CREATE|TRUNCATE)\s+'
                . '(INTO\s+|FROM\s+|TABLE\s+)?(\w+)/';
            preg_match_all($sqlWrite, $code, $m, PREG_SET_ORDER);
            foreach ($m as $match) {
                $write = strtoupper($match[1]) . ' ' . $match[3];
                $writes[] = $write;
                if (str_starts_with($write, 'DELETE ')) {
                    // SPEC-001 amendment 2: deletes only in the delete hook; SPEC-022 AC2: and of a mark;
                    // SPEC-031 AC1: and of the fingerprints a scan replaces
                    self::assertStringEndsWith(
                        match (true) {
                            $write === 'DELETE c2pa_check_review' && str_ends_with($path, '/review_data.php')
                                => '/include/review_data.php',
                            // SPEC-033 AC7: and of the marks of one go
                            $write === 'DELETE c2pa_check_review' && str_ends_with($path, '/review_many_data.php')
                                => '/include/review_many_data.php',
                            $write === 'DELETE c2pa_check_link' && str_ends_with($path, '/upload_hook.php')
                                => '/include/upload_hook.php',
                            // SPEC-035 AC1: and of a trust list
                            $write === 'DELETE c2pa_check_trust' => '/include/trust_data.php',
                            default => '/include/delete_hook.php',
                        },
                        $path,
                        $write
                    );
                }
            }
        }

        sort($writes);
        self::assertSame([
            'DELETE c2pa_check_link', 'DELETE c2pa_check_link',
            'DELETE c2pa_check_privacy',
            'DELETE c2pa_check_review', 'DELETE c2pa_check_review', 'DELETE c2pa_check_review',
            'DELETE c2pa_check_trust',
            'DELETE c2pa_check_verification',
            'INSERT c2pa_check_link',
            'INSERT c2pa_check_trust',
            'REPLACE c2pa_check_privacy',
            'REPLACE c2pa_check_review', 'REPLACE c2pa_check_review', // SPEC-033 AC3: the second
            'REPLACE c2pa_check_verification',
        ], $writes);
    }
}
