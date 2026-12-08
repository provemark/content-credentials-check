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
    public function writesOneRowWithReplaceAndTheOriginalPath(): void
    {
        c2pa_check_upload_hook('42', self::operational(...));

        // The original, without generating folders: get_resource_path($ref, true, '', false, $extension)
        self::assertSame([[42, true, '', false, 'jpg']], FakeResourceSpace::$paths);

        self::assertCount(1, FakeResourceSpace::$queries);
        $query = FakeResourceSpace::$queries[0];
        ['sql' => $sql, 'parameters' => $parameters, 'exceptionMode' => $exceptionMode] = $query;
        self::assertMatchesRegularExpression('/^REPLACE INTO c2pa_check_verification \(resource, status, /', $sql);
        self::assertSame(['i', 42, 's', 'valid'], array_slice($parameters, 0, 4));
        self::assertCount(20, $parameters, 'ten columns, a type and a value each');
        self::assertTrue($exceptionMode, 'database errors throw instead of exit()');
    }

    #[Test]
    public function aDatabaseFailureNeverReachesTheUpload(): void
    {
        FakeResourceSpace::$queryThrows = true;
        $GLOBALS['use_error_exception'] = 'before';

        c2pa_check_upload_hook(42, self::operational(...));

        self::assertCount(1, FakeResourceSpace::$queries);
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
                $writes[] = strtoupper($match[1]) . ' ' . $match[3];
            }
        }

        self::assertSame(['REPLACE c2pa_check_verification'], $writes);
    }
}
