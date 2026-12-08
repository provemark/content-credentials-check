<?php

declare(strict_types=1);

namespace C2paCheck\Tests\Unit;

use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

/**
 * SPEC-001 amendment 2, AC11: tools/prune-vendor.php leaves only src/,
 * LICENSE and composer.json in the verifier's package directory; amendment
 * 5: and removes vendor/bin/, where Composer puts a proxy for the verifier's
 * command-line tool. Run as
 * Composer runs it, as a separate PHP process, on a temporary tree.
 */
#[Group('SPEC-001')]
final class PruneVendorTest extends TestCase
{
    private const SCRIPT = __DIR__ . '/../../tools/prune-vendor.php';

    private string $tmp;

    protected function setUp(): void
    {
        $this->tmp = sys_get_temp_dir() . '/c2pa-prune-' . bin2hex(random_bytes(6));
        mkdir($this->tmp);
    }

    protected function tearDown(): void
    {
        self::remove($this->tmp);
    }

    private static function remove(string $path): void
    {
        if (is_link($path) || is_file($path)) {
            unlink($path);
            return;
        }
        if (!is_dir($path)) {
            return;
        }
        foreach (array_diff((array) scandir($path), ['.', '..']) as $entry) {
            self::remove($path . '/' . $entry);
        }
        rmdir($path);
    }

    private static function write(string $file, string $content = 'x'): void
    {
        if (!is_dir(dirname($file))) {
            mkdir(dirname($file), 0777, true);
        }
        file_put_contents($file, $content);
    }

    /** A package directory as Composer's dist archive leaves it. */
    private function package(string $name = 'provemark/c2pa-verifier'): string
    {
        $dir = $this->tmp . '/plugin/vendor/' . $name;
        self::write($dir . '/src/Verifier/Verifier.php', '<?php // verifier');
        self::write($dir . '/src/Cbor/Decoder.php', '<?php // decoder');
        self::write($dir . '/LICENSE', 'MIT');
        self::write($dir . '/composer.json', '{}');
        self::write($dir . '/bin/fuzz.php', '<?php // fuzz');
        self::write($dir . '/bin/c2pa-verify', '#!/usr/bin/env php');
        self::write($dir . '/docs/index.md', 'docs');
        self::write($dir . '/README.md', 'readme');
        self::write($dir . '/requirements.php', '<?php return 1;');
        self::write($dir . '/.gitattributes', 'x');
        // Composer's proxy for the package's bin, two levels up (amendment 5).
        self::write($this->tmp . '/plugin/vendor/bin/c2pa-verify', '<?php // proxy');
        self::write($this->tmp . '/plugin/vendor/autoload.php', '<?php // autoload');
        self::write($this->tmp . '/plugin/vendor/composer/installed.json', '{}');
        return $dir;
    }

    /** @return array{int, string} exit status and output */
    private static function prune(string ...$arguments): array
    {
        $command = escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg(self::SCRIPT);
        foreach ($arguments as $argument) {
            $command .= ' ' . escapeshellarg($argument);
        }
        $output = [];
        $status = -1;
        exec($command . ' 2>&1', $output, $status);
        return [$status, implode("\n", $output)];
    }

    /** Every path below $dir with the SHA-256 of each file, sorted. */
    private static function tree(string $dir): string
    {
        $lines = [];
        $iterator = new \RecursiveIteratorIterator(
            new \RecursiveDirectoryIterator($dir, \FilesystemIterator::SKIP_DOTS),
            \RecursiveIteratorIterator::SELF_FIRST
        );
        foreach ($iterator as $info) {
            \assert($info instanceof \SplFileInfo);
            $path = $info->getPathname();
            $relative = substr($path, strlen($dir) + 1);
            $lines[] = $relative . ($info->isFile() ? ' ' . hash_file('sha256', $path) : '/');
        }
        sort($lines);
        return implode("\n", $lines);
    }

    /** @return list<string> */
    private static function top(string $dir): array
    {
        $entries = array_values(array_diff((array) scandir($dir), ['.', '..']));
        sort($entries);
        return array_map('strval', $entries);
    }

    #[Test]
    public function ac11LeavesOnlySrcLicenseAndComposerJson(): void
    {
        $dir = $this->package();
        $srcBefore = self::tree($dir . '/src');

        [$status, $output] = self::prune($dir);

        self::assertSame(0, $status, $output);
        self::assertSame(['LICENSE', 'composer.json', 'src'], self::top($dir));
        self::assertSame($srcBefore, self::tree($dir . '/src'), 'src/ untouched');
        self::assertSame('MIT', file_get_contents($dir . '/LICENSE'));
    }

    #[Test]
    public function ac11RemovesVendorBinAndNothingElseOutsideThePackage(): void
    {
        $dir = $this->package();
        $vendor = $this->tmp . '/plugin/vendor';

        [$status, $output] = self::prune($dir);

        self::assertSame(0, $status, $output);
        self::assertFileDoesNotExist($vendor . '/bin');
        self::assertSame(['autoload.php', 'composer', 'provemark'], self::top($vendor));
        self::assertSame('{}', file_get_contents($vendor . '/composer/installed.json'));
        self::assertStringContainsString('vendor/bin', $output, 'the output names it');
    }

    #[Test]
    public function ac11WithoutVendorBinThereIsNothingToRemove(): void
    {
        $dir = $this->package();
        self::remove($this->tmp . '/plugin/vendor/bin');

        [$status, $output] = self::prune($dir);

        self::assertSame(0, $status, $output);
        self::assertSame(['autoload.php', 'composer', 'provemark'], self::top($this->tmp . '/plugin/vendor'));
    }

    #[Test]
    public function ac11AVendorBinLinkIsRemovedWithoutFollowingIt(): void
    {
        $dir = $this->package();
        $vendor = $this->tmp . '/plugin/vendor';
        self::remove($vendor . '/bin');
        $outside = $this->tmp . '/outside-bin';
        self::write($outside . '/keep.txt', 'keep');
        symlink($outside, $vendor . '/bin');

        [$status, $output] = self::prune($dir);

        self::assertSame(0, $status, $output);
        self::assertFalse(is_link($vendor . '/bin') || file_exists($vendor . '/bin'));
        self::assertSame('keep', file_get_contents($outside . '/keep.txt'));
    }

    #[Test]
    public function ac11ASecondRunChangesNothing(): void
    {
        $dir = $this->package();
        self::prune($dir);
        $after = self::tree($this->tmp . '/plugin');

        [$status, $output] = self::prune($dir);

        self::assertSame(0, $status, $output);
        self::assertSame($after, self::tree($this->tmp . '/plugin'));
    }

    #[Test]
    public function refusesAnyOtherDirectoryAndDeletesNothing(): void
    {
        $other = $this->package('someone/else');
        $before = self::tree($this->tmp);

        $missing = $this->tmp . '/missing/vendor/provemark/c2pa-verifier';
        foreach ([$other, $this->tmp, $this->tmp . '/plugin/vendor', $missing] as $dir) {
            [$status] = self::prune($dir);
            self::assertNotSame(0, $status, $dir);
        }
        [$status] = self::prune();
        self::assertNotSame(0, $status, 'no argument');

        self::assertSame($before, self::tree($this->tmp));
    }

    #[Test]
    public function refusesAPackageWithoutSrcAndDeletesNothing(): void
    {
        $dir = $this->package();
        self::remove($dir . '/src');
        $before = self::tree($dir);

        [$status] = self::prune($dir);

        self::assertNotSame(0, $status);
        self::assertSame($before, self::tree($dir));
    }

    #[Test]
    public function removesALinkWithoutTouchingItsTarget(): void
    {
        $dir = $this->package();
        $outside = $this->tmp . '/outside';
        self::write($outside . '/keep.txt', 'keep');
        symlink($outside, $dir . '/notes');
        symlink($outside . '/keep.txt', $dir . '/linked.txt');

        [$status, $output] = self::prune($dir);

        self::assertSame(0, $status, $output);
        self::assertSame(['LICENSE', 'composer.json', 'src'], self::top($dir));
        self::assertSame('keep', file_get_contents($outside . '/keep.txt'));
    }
}
