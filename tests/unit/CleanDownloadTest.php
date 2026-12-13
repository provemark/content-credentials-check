<?php

declare(strict_types=1);

namespace C2paCheck\Tests\Unit;

use C2paCheck\Tests\Unit\Fixtures\FakeResourceSpace;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

/**
 * SPEC-027 step 3: the choice "clean" and the download of one original
 * (AC1, AC2, AC4, AC8), with ResourceSpace's functions faked and the
 * ExifTool and ImageMagick at hand. The download itself, the share link
 * and the removal of the copy (AC6) are in tests/integration/clean-download.sh.
 */
#[Group('SPEC-027')]
#[RunTestsInSeparateProcesses]
final class CleanDownloadTest extends TestCase
{
    private const PLUGIN = __DIR__ . '/../../plugin/c2pa_check';
    private const IMAGES = __DIR__ . '/../fixtures/images';
    private const SHA = 'cdcdcdcdcdcdcdcdcdcdcdcdcdcdcdcdcdcdcdcdcdcdcdcdcdcdcdcdcdcdcdcd';

    private string $temp = '';
    private string $original = '';

    protected function setUp(): void
    {
        require_once __DIR__ . '/fixtures/resourcespace/FakeResourceSpace.php';
        require_once __DIR__ . '/fixtures/resourcespace/fakes.php';
        require_once self::PLUGIN . '/hooks/all.php';
        require_once self::PLUGIN . '/include/levels.php';
        require_once self::PLUGIN . '/include/guard.php';
        FakeResourceSpace::reset('');
        $this->temp = sys_get_temp_dir() . '/c2pa-clean-download.' . bin2hex(random_bytes(6));
        self::assertTrue(mkdir($this->temp, 0700));
        FakeResourceSpace::$tempDir = $this->temp;
        $this->original = $this->temp . '-original.jpg';
        copy(self::IMAGES . '/D-signed-personal.jpg', $this->original);
        // what pages/download.php holds for the original of a file to review
        $GLOBALS['c2pa_check_guard'] = 'clean';
        $GLOBALS['c2pa_check_profile'] = 'general';
        $GLOBALS['k'] = '';
        $GLOBALS['ref'] = 38;
        $GLOBALS['size'] = '';
        $GLOBALS['alternative'] = -1;
        $GLOBALS['ext'] = 'jpg';
        $GLOBALS['userfiledownload'] = '';
        $GLOBALS['path'] = $this->original;
        $GLOBALS['exiftool_write'] = true;
        $GLOBALS['exiftool_remove_existing'] = true;
        FakeResourceSpace::$selectRows = [['status' => 'valid', 'file_sha256' => self::SHA]];
        FakeResourceSpace::$privacyRows = [[
            'status' => 'done',
            'findings' => (string) json_encode([['category' => 'location', 'where' => 'file', 'item' => 'x']]),
        ]];
        FakeResourceSpace::$resourceRows = [['geo_lat' => null, 'geo_long' => null, 'file_extension' => 'jpg']];
    }

    protected function tearDown(): void
    {
        foreach ((array) glob($this->temp . '/*') as $file) {
            if (is_string($file)) {
                unlink($file);
            }
        }
        rmdir($this->temp);
        unlink($this->original);
    }

    /** @return list<string> */
    private function leftInTemp(): array
    {
        $names = scandir($this->temp);
        self::assertIsArray($names);
        return array_values(array_diff($names, ['.', '..']));
    }

    // AC1: the setting

    #[Test]
    public function ac1CleanIsAFourthChoice(): void
    {
        self::assertSame('clean', c2pa_check_guard_mode('clean'));
        self::assertSame('off', c2pa_check_guard_mode('Clean'));
        $saved = c2pa_check_settings_to_save(true, 'POST', ['c2pa_check_guard' => 'clean'], 'source', 'on', 'block');
        self::assertSame(
            ['c2pa_check_profile' => 'source', 'c2pa_check_unchanged' => 'on', 'c2pa_check_guard' => 'clean'],
            $saved
        );
        $kept = c2pa_check_settings_to_save(true, 'POST', ['c2pa_check_unchanged' => 'off'], 'source', 'on', 'clean');
        self::assertSame('clean', $kept['c2pa_check_guard'] ?? null);
    }

    // AC2: one original

    #[Test]
    public function ac2AUserGetsACheckedCopyInTheTemporaryFolder(): void
    {
        $before = hash_file('sha256', $this->original);

        $copy = c2pa_check_guard_clean_download($GLOBALS);

        self::assertIsString($copy);
        self::assertSame($this->temp, dirname($copy));
        self::assertStringNotContainsString('Test Person', (string) file_get_contents($copy));
        self::assertStringNotContainsString('c2pa', (string) file_get_contents($copy));
        self::assertSame($before, hash_file('sha256', $this->original));
    }

    #[Test]
    public function ac2TheHookSendsTheCopyWithoutResourceSpaceWritingIntoIt(): void
    {
        HookC2pa_checkAllModifydownloadpath();

        $path = $GLOBALS['path'];
        self::assertIsString($path);
        self::assertNotSame($this->original, $path);
        self::assertSame([basename($path)], $this->leftInTemp());
        // ResourceSpace would otherwise write its own fields into it, or strip it again in a file it keeps
        self::assertFalse($GLOBALS['exiftool_write']);
        self::assertFalse($GLOBALS['exiftool_remove_existing']);
    }

    #[Test]
    public function ac2AShareLinkMadeByAnAdministratorGetsTheCopyAsWell(): void
    {
        FakeResourceSpace::$permissions = ['a'];
        $GLOBALS['k'] = 'c2pa0abcde';

        HookC2pa_checkAllModifydownloadpath();

        self::assertNotSame($this->original, $GLOBALS['path']);
    }

    #[Test]
    public function ac2AnAdministratorGetsTheOriginal(): void
    {
        FakeResourceSpace::$permissions = ['a'];

        HookC2pa_checkAllModifydownloadpath();

        self::assertSame($this->original, $GLOBALS['path']);
        self::assertTrue($GLOBALS['exiftool_write']);
        self::assertSame([], $this->leftInTemp());
    }

    #[Test]
    public function ac2OtherSizesAndAFileThatIsClearAreAsWithOff(): void
    {
        $GLOBALS['size'] = 'scr';
        HookC2pa_checkAllModifydownloadpath();
        self::assertSame($this->original, $GLOBALS['path']);

        $GLOBALS['size'] = '';
        FakeResourceSpace::$privacyRows = [[
            'status' => 'done',
            'findings' => (string) json_encode([['category' => 'rights', 'where' => 'file', 'item' => 'x']]),
        ]];
        HookC2pa_checkAllModifydownloadpath();
        self::assertSame($this->original, $GLOBALS['path']);
        self::assertSame([], $this->leftInTemp());
    }

    // AC4: when it fails

    #[Test]
    public function ac4NoCopyWithoutExifToolOrImageMagickOrForAnotherFormat(): void
    {
        FakeResourceSpace::$exiftool = false;
        self::assertNull(c2pa_check_guard_clean_download($GLOBALS));
        FakeResourceSpace::$exiftool = escapeshellarg('exiftool');
        FakeResourceSpace::$identify = false;
        self::assertNull(c2pa_check_guard_clean_download($GLOBALS));
        FakeResourceSpace::$identify = escapeshellarg('identify');
        $GLOBALS['ext'] = 'gif';
        self::assertNull(c2pa_check_guard_clean_download($GLOBALS));
        $GLOBALS['ext'] = 'jpg';
        $GLOBALS['path'] = $this->temp . '/no-such-file.jpg';
        self::assertNull(c2pa_check_guard_clean_download($GLOBALS));
        $GLOBALS['path'] = null;
        self::assertNull(c2pa_check_guard_clean_download($GLOBALS));

        self::assertSame([], $this->leftInTemp());
    }

    #[Test]
    public function ac4AFileNotYetCheckedIsCleaned(): void
    {
        FakeResourceSpace::$privacyRows = [];

        self::assertIsString(c2pa_check_guard_clean_download($GLOBALS));
    }

    // Until step 4, a collection is as with block

    #[Test]
    public function aCollectionIsAsWithBlockForNow(): void
    {
        self::assertTrue(c2pa_check_guard_blocks());
        FakeResourceSpace::$permissions = ['a'];
        self::assertFalse(c2pa_check_guard_blocks());
    }
}
