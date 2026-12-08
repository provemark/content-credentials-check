<?php

declare(strict_types=1);

namespace C2paCheck\Tests\Unit;

use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

/**
 * SPEC-001: autoloader and environment check.
 *
 * Every test runs in its own PHP process: once the verifier class is loaded
 * it cannot be unloaded, and several tests depend on it not being loaded yet.
 */
/**
 * @phpstan-type EnvironmentCheck array{id: string, ok: bool|null, reason: string, value: string}
 * @phpstan-type EnvironmentResult array{operational: bool, checks: list<EnvironmentCheck>}
 */
#[Group('SPEC-001')]
#[RunTestsInSeparateProcesses]
final class EnvironmentTest extends TestCase
{
    private const PLUGIN = __DIR__ . '/../../plugin/c2pa_check';
    private const VERIFIER_CLASS = 'Provemark\\C2paVerifier\\Verifier\\Verifier';

    protected function setUp(): void
    {
        require_once self::PLUGIN . '/include/environment.php';
    }

    /**
     * @param list<string> $missingExtensions
     * @return EnvironmentResult
     */
    private function check(
        string $php = '8.3.6',
        array $missingExtensions = [],
        string|false $exiftool = '/usr/bin/exiftool',
        ?string $vendorDir = null,
    ): array {
        return c2pa_check_environment(
            $php,
            static fn (string $ext): bool => !in_array($ext, $missingExtensions, true),
            static fn (): string|false => $exiftool,
            $vendorDir ?? self::PLUGIN . '/vendor',
            static fn (string $path): string => '12.76',
        );
    }

    /**
     * @param EnvironmentResult $result
     * @return EnvironmentCheck
     */
    private static function byId(array $result, string $id): array
    {
        foreach ($result['checks'] as $check) {
            if ($check['id'] === $id) {
                return $check;
            }
        }
        self::fail("no check with id {$id}");
    }

    #[Test]
    public function ac3AllRequirementsMetIsOperational(): void
    {
        $result = $this->check();

        self::assertTrue($result['operational']);
        self::assertSame(['php', 'openssl', 'mbstring', 'verifier', 'exiftool'], array_column($result['checks'], 'id'));
        foreach ($result['checks'] as $check) {
            self::assertTrue($check['ok'], $check['id'] . ': ' . $check['reason']);
            self::assertSame('ok', $check['reason'], $check['id']);
        }
        self::assertSame('8.3.6', self::byId($result, 'php')['value']);
        require_once __DIR__ . '/LockedVerifier.php';
        self::assertSame(LockedVerifier::version(), self::byId($result, 'verifier')['value']);
        self::assertSame('12.76', self::byId($result, 'exiftool')['value']);
    }

    #[Test]
    public function ac3ValuesContainNoFilesystemPaths(): void
    {
        foreach ($this->check()['checks'] as $check) {
            self::assertStringNotContainsString('/', $check['value'], $check['id']);
        }
    }

    #[Test]
    public function ac5PhpOlderThan83FailsWithoutLoadingTheVerifier(): void
    {
        $result = $this->check(php: '8.2.20');

        self::assertFalse($result['operational']);
        $php = self::byId($result, 'php');
        self::assertFalse($php['ok']);
        self::assertSame('too_old', $php['reason']);
        self::assertSame('8.2.20', $php['value']);
        $verifier = self::byId($result, 'verifier');
        self::assertNull($verifier['ok']);
        self::assertSame('not_attempted', $verifier['reason']);
        self::assertFalse(class_exists(self::VERIFIER_CLASS, false), 'no verifier file may be loaded');
    }

    #[Test]
    public function ac6MissingVendorDirectoryFails(): void
    {
        $result = $this->check(vendorDir: sys_get_temp_dir() . '/c2pa-check-no-such-dir-' . bin2hex(random_bytes(4)));

        self::assertFalse($result['operational']);
        $verifier = self::byId($result, 'verifier');
        self::assertFalse($verifier['ok']);
        self::assertSame('missing', $verifier['reason']);
    }

    #[Test]
    public function ac6InstalledJsonWithoutTheVerifierFails(): void
    {
        $vendor = $this->tempVendor('{"packages": [{"name": "other/package", "version": "v1.0.0"}]}');

        $result = $this->check(vendorDir: $vendor);

        $verifier = self::byId($result, 'verifier');
        self::assertFalse($verifier['ok']);
        self::assertSame('missing', $verifier['reason']);
        self::assertFalse($result['operational']);
    }

    #[Test]
    public function ac6UnreadableInstalledJsonFails(): void
    {
        $vendor = $this->tempVendor('{not json');

        $result = $this->check(vendorDir: $vendor);

        self::assertSame('missing', self::byId($result, 'verifier')['reason']);
        self::assertFalse($result['operational']);
    }

    /** A vendor directory with the real verifier src/ and the given installed.json. */
    private function tempVendor(string $installedJson): string
    {
        $vendor = sys_get_temp_dir() . '/c2pa-check-vendor-' . bin2hex(random_bytes(4));
        mkdir($vendor . '/composer', 0777, true);
        mkdir($vendor . '/provemark/c2pa-verifier', 0777, true);
        symlink(
            (string) realpath(self::PLUGIN . '/vendor/provemark/c2pa-verifier/src'),
            $vendor . '/provemark/c2pa-verifier/src'
        );
        file_put_contents($vendor . '/composer/installed.json', $installedJson);
        return $vendor;
    }

    #[Test]
    public function ac6VersionMismatchFails(): void
    {
        $result = $this->check(vendorDir: __DIR__ . '/fixtures/vendor-version-mismatch');

        self::assertFalse($result['operational']);
        $verifier = self::byId($result, 'verifier');
        self::assertFalse($verifier['ok']);
        self::assertSame('mismatch', $verifier['reason']);
        self::assertSame('0.0.1', $verifier['value']);
    }

    #[Test]
    public function ac6VerifierLoadedFromElsewhereFails(): void
    {
        require __DIR__ . '/fixtures/elsewhere/Verifier/Verifier.php';

        $result = $this->check();

        self::assertFalse($result['operational']);
        $verifier = self::byId($result, 'verifier');
        self::assertFalse($verifier['ok']);
        self::assertSame('elsewhere', $verifier['reason']);
    }

    #[Test]
    public function spec007Ac3AVersionCheckThatTimesOutFailsWithItsOwnReason(): void
    {
        $result = c2pa_check_environment(
            '8.3.6',
            static fn (string $ext): bool => true,
            static fn (): string => '/usr/bin/exiftool',
            self::PLUGIN . '/vendor',
            static fn (string $command): false => false,
        );

        self::assertFalse($result['operational']);
        $exiftool = self::byId($result, 'exiftool');
        self::assertFalse($exiftool['ok']);
        self::assertSame('timed_out', $exiftool['reason']);
        self::assertSame('', $exiftool['value']);
    }

    #[Test]
    public function spec007Ac3TheDefaultVersionCheckStopsAtTheLimit(): void
    {
        $dir = sys_get_temp_dir() . '/c2pa-check-' . bin2hex(random_bytes(4));
        mkdir($dir);
        file_put_contents($dir . '/exiftool', "#!/bin/sh\nexec sleep 29.472\n");
        chmod($dir . '/exiftool', 0755);
        try {
            $start = microtime(true);
            self::assertFalse(c2pa_check_exiftool_version(escapeshellarg($dir . '/exiftool'), 1));
            self::assertLessThan(3.0, microtime(true) - $start);
        } finally {
            unlink($dir . '/exiftool');
            rmdir($dir);
        }
    }

    #[Test]
    public function spec007Ac1TheDefaultVersionCheckReadsTheVersion(): void
    {
        $dir = sys_get_temp_dir() . '/c2pa-check-' . bin2hex(random_bytes(4));
        mkdir($dir);
        file_put_contents($dir . '/exiftool', "#!/bin/sh\n[ \"\$1\" = -ver ] && printf '12.76\\n'\n");
        chmod($dir . '/exiftool', 0755);
        try {
            self::assertSame('12.76', c2pa_check_exiftool_version(escapeshellarg($dir . '/exiftool'), 5));
        } finally {
            unlink($dir . '/exiftool');
            rmdir($dir);
        }
    }

    #[Test]
    public function ac7ExiftoolNotFoundFails(): void
    {
        $result = $this->check(exiftool: false);

        self::assertFalse($result['operational']);
        $exiftool = self::byId($result, 'exiftool');
        self::assertFalse($exiftool['ok']);
        self::assertSame('not_found', $exiftool['reason']);
    }

    #[Test]
    public function missingExtensionFails(): void
    {
        $result = $this->check(missingExtensions: ['openssl']);

        self::assertFalse($result['operational']);
        self::assertFalse(self::byId($result, 'openssl')['ok']);
        self::assertSame('missing', self::byId($result, 'openssl')['reason']);
        self::assertTrue(self::byId($result, 'mbstring')['ok']);
    }

    #[Test]
    public function autoloaderOnlyLoadsTheVerifierNamespace(): void
    {
        require_once self::PLUGIN . '/include/autoload.php';
        c2pa_check_register_autoloader(self::PLUGIN . '/vendor/provemark/c2pa-verifier/src');

        self::assertFalse(class_exists('Provemark\\Other\\Thing'));
        self::assertFalse(class_exists('Something\\C2paVerifier\\Verifier\\Verifier'));
        self::assertTrue(class_exists(self::VERIFIER_CLASS));
        $file = (new \ReflectionClass(self::VERIFIER_CLASS))->getFileName();
        $base = realpath(self::PLUGIN . '/vendor/provemark/c2pa-verifier/src');
        if ($file === false || $base === false) {
            self::fail('verifier class file or bundled src/ not found');
        }
        self::assertStringStartsWith($base . '/', $file);
    }
}
