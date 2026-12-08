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

    /** @return array{operational: bool, checks: list<array{id: string, ok: bool|null, reason: string, value: string}>} */
    private function check(
        string $php = '8.3.6',
        array $missingExtensions = [],
        string|false $exiftool = '/usr/bin/exiftool',
        ?string $libDir = null,
    ): array {
        return c2pa_check_environment(
            $php,
            static fn (string $ext): bool => !in_array($ext, $missingExtensions, true),
            static fn (): string|false => $exiftool,
            $libDir ?? self::PLUGIN . '/lib/c2pa-verifier',
            static fn (string $path): string => '12.76',
        );
    }

    /** @return array{id: string, ok: bool|null, reason: string, value: string} */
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
    public function ac3_all_requirements_met_is_operational(): void
    {
        $result = $this->check();

        self::assertTrue($result['operational']);
        self::assertSame(['php', 'openssl', 'mbstring', 'verifier', 'exiftool'], array_column($result['checks'], 'id'));
        foreach ($result['checks'] as $check) {
            self::assertTrue($check['ok'], $check['id'] . ': ' . $check['reason']);
            self::assertSame('ok', $check['reason'], $check['id']);
        }
        self::assertSame('8.3.6', self::byId($result, 'php')['value']);
        self::assertSame('0.12.1', self::byId($result, 'verifier')['value']);
        self::assertSame('12.76', self::byId($result, 'exiftool')['value']);
    }

    #[Test]
    public function ac3_values_contain_no_filesystem_paths(): void
    {
        foreach ($this->check()['checks'] as $check) {
            self::assertStringNotContainsString('/', $check['value'], $check['id']);
        }
    }

    #[Test]
    public function ac5_php_older_than_8_3_fails_without_loading_the_verifier(): void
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
    public function ac6_missing_bundled_verifier_fails(): void
    {
        $result = $this->check(libDir: sys_get_temp_dir() . '/c2pa-check-no-such-dir-' . bin2hex(random_bytes(4)));

        self::assertFalse($result['operational']);
        $verifier = self::byId($result, 'verifier');
        self::assertFalse($verifier['ok']);
        self::assertSame('missing', $verifier['reason']);
    }

    #[Test]
    public function ac6_version_mismatch_fails(): void
    {
        $result = $this->check(libDir: __DIR__ . '/fixtures/lib-version-mismatch');

        self::assertFalse($result['operational']);
        $verifier = self::byId($result, 'verifier');
        self::assertFalse($verifier['ok']);
        self::assertSame('mismatch', $verifier['reason']);
        self::assertSame('0.0.1', $verifier['value']);
    }

    #[Test]
    public function ac6_verifier_loaded_from_elsewhere_fails(): void
    {
        require __DIR__ . '/fixtures/elsewhere/Verifier/Verifier.php';

        $result = $this->check();

        self::assertFalse($result['operational']);
        $verifier = self::byId($result, 'verifier');
        self::assertFalse($verifier['ok']);
        self::assertSame('elsewhere', $verifier['reason']);
    }

    #[Test]
    public function ac7_exiftool_not_found_fails(): void
    {
        $result = $this->check(exiftool: false);

        self::assertFalse($result['operational']);
        $exiftool = self::byId($result, 'exiftool');
        self::assertFalse($exiftool['ok']);
        self::assertSame('not_found', $exiftool['reason']);
    }

    #[Test]
    public function missing_extension_fails(): void
    {
        $result = $this->check(missingExtensions: ['openssl']);

        self::assertFalse($result['operational']);
        self::assertFalse(self::byId($result, 'openssl')['ok']);
        self::assertSame('missing', self::byId($result, 'openssl')['reason']);
        self::assertTrue(self::byId($result, 'mbstring')['ok']);
    }

    #[Test]
    public function autoloader_only_loads_the_verifier_namespace(): void
    {
        require_once self::PLUGIN . '/include/autoload.php';
        c2pa_check_register_autoloader(self::PLUGIN . '/lib/c2pa-verifier/src');

        self::assertFalse(class_exists('Provemark\\Other\\Thing'));
        self::assertFalse(class_exists('Something\\C2paVerifier\\Verifier\\Verifier'));
        self::assertTrue(class_exists(self::VERIFIER_CLASS));
        $file = (new \ReflectionClass(self::VERIFIER_CLASS))->getFileName();
        self::assertStringStartsWith(realpath(self::PLUGIN . '/lib/c2pa-verifier/src'), $file);
    }
}
