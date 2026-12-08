<?php

declare(strict_types=1);

namespace C2paCheck\Tests\Unit;

use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

/**
 * SPEC-001 amendment 1, AC8: the verifier is a pinned Composer dependency of
 * the plugin, installed without Composer's platform check. Amendment 2,
 * AC11: of the installed package only src/, LICENSE and composer.json ship.
 */
#[Group('SPEC-001')]
final class DependencyTest extends TestCase
{
    private const PLUGIN = __DIR__ . '/../../plugin/c2pa_check';
    private const PACKAGE = 'provemark/c2pa-verifier';
    private const COMMIT = '3ac7caf7fa9d78f218363c9dda7bc82c2ee7eda2';

    /**
     * Digest of src/ at tag v0.13.0, from `git archive v0.13.0 src` of the
     * verifier: SHA-256 of the sorted lines "<sha256 of file>  <path below
     * src/>", each followed by a newline (117 files; SPEC-001 amendment 4).
     */
    private const SRC_TREE_DIGEST = '3ec8de6b673579d0970c96bf743a95ad67b8fa8c2511a55f12feff8bdcfd5d29';

    /** @return array<mixed> */
    private static function json(string $file): array
    {
        $text = file_get_contents($file);
        self::assertIsString($text, $file);
        $data = json_decode($text, true, 512, JSON_THROW_ON_ERROR);
        self::assertIsArray($data, $file);
        return $data;
    }

    #[Test]
    public function ac8ComposerJsonRequiresOnlyTheVerifierAtAnExactVersion(): void
    {
        $composer = self::json(self::PLUGIN . '/composer.json');

        self::assertSame([self::PACKAGE => '0.13.0'], $composer['require'] ?? null);
        self::assertArrayNotHasKey('require-dev', $composer);
        self::assertIsArray($composer['config'] ?? null);
        self::assertFalse($composer['config']['platform-check'] ?? null);
    }

    #[Test]
    public function ac8LockPinsTheVerifierAtTagAndCommit(): void
    {
        $lock = self::json(self::PLUGIN . '/composer.lock');
        self::assertIsArray($lock['packages'] ?? null);

        $names = array_column($lock['packages'], 'name');
        self::assertSame([self::PACKAGE], $names);
        $package = $lock['packages'][0];
        self::assertIsArray($package);
        self::assertSame('v0.13.0', $package['version'] ?? null);
        self::assertIsArray($package['source'] ?? null);
        self::assertSame(self::COMMIT, $package['source']['reference'] ?? null);
        self::assertIsArray($package['dist'] ?? null);
        self::assertSame(self::COMMIT, $package['dist']['reference'] ?? null);
    }

    #[Test]
    public function ac8InstalledSourceIsIdenticalToTheTag(): void
    {
        $src = realpath(self::PLUGIN . '/vendor/' . self::PACKAGE . '/src');
        if ($src === false) {
            self::fail('vendor/' . self::PACKAGE . '/src missing: run composer install --no-dev in plugin/c2pa_check');
        }

        $lines = [];
        $files = new \RecursiveIteratorIterator(
            new \RecursiveDirectoryIterator($src, \FilesystemIterator::SKIP_DOTS)
        );
        foreach ($files as $file) {
            self::assertInstanceOf(\SplFileInfo::class, $file);
            $path = $file->getPathname();
            $lines[] = hash_file('sha256', $path) . '  ' . substr($path, strlen($src) + 1);
        }
        sort($lines, SORT_STRING);

        self::assertCount(117, $lines);
        self::assertSame(self::SRC_TREE_DIGEST, hash('sha256', implode("\n", $lines) . "\n"));
    }

    #[Test]
    public function ac8NoComposerPlatformCheckIsInstalled(): void
    {
        self::assertDirectoryExists(self::PLUGIN . '/vendor/composer');
        self::assertFileDoesNotExist(self::PLUGIN . '/vendor/composer/platform_check.php');
    }

    #[Test]
    public function ac8NoBundledCopyRemains(): void
    {
        self::assertDirectoryDoesNotExist(self::PLUGIN . '/lib');
    }

    #[Test]
    public function ac11ComposerRunsThePruneScriptAfterInstallAndUpdate(): void
    {
        $composer = self::json(self::PLUGIN . '/composer.json');
        $prune = '@php ../../tools/prune-vendor.php vendor/provemark/c2pa-verifier';

        self::assertIsArray($composer['scripts'] ?? null);
        self::assertSame([$prune], $composer['scripts']['post-install-cmd'] ?? null);
        self::assertSame([$prune], $composer['scripts']['post-update-cmd'] ?? null);
    }

    #[Test]
    public function ac11OnlySrcLicenseAndComposerJsonAreInstalled(): void
    {
        $dir = self::PLUGIN . '/vendor/provemark/c2pa-verifier';
        $entries = array_values(array_diff((array) scandir($dir), ['.', '..']));
        sort($entries);

        self::assertSame(['LICENSE', 'composer.json', 'src'], $entries, 'run composer install in plugin/c2pa_check');
    }

    #[Test]
    public function ac11NoComposerBinProxyIsInstalled(): void
    {
        // Amendment 5: the proxy for the verifier's bin points at a removed file.
        self::assertFalse(
            is_link(self::PLUGIN . '/vendor/bin') || file_exists(self::PLUGIN . '/vendor/bin'),
            'vendor/bin/ is shipped: run composer install in plugin/c2pa_check'
        );
    }
}
