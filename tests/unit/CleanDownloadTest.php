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
        require_once self::PLUGIN . '/hooks/view.php';
        require_once self::PLUGIN . '/include/levels.php';
        require_once self::PLUGIN . '/include/guard.php';
        require_once self::PLUGIN . '/include/setup_page.php';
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
            ['c2pa_check_profile' => 'source', 'c2pa_check_unchanged' => 'on', 'c2pa_check_guard' => 'clean',
                'c2pa_check_link' => 'off'], // SPEC-030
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

    // AC5: a collection

    /** What the hook replacedownloadfile gives process_collection_download() for resource 38. */
    private static function inCollection(string $extension = 'jpg', string $size = '', bool $exists = true): mixed
    {
        $function = 'HookC2pa_checkAllReplacedownloadfile';
        return $function(['ref' => '38', 'file_extension' => $extension], $size, $extension, $exists);
    }

    #[Test]
    public function ac5TheOriginalOfAFileToReviewIsReplacedByACheckedCopy(): void
    {
        FakeResourceSpace::$path = $this->original;
        $GLOBALS['exiftool_no_process'] = ['pdf'];
        $before = hash_file('sha256', $this->original);

        $copy = self::inCollection();

        self::assertIsString($copy);
        self::assertSame([basename($copy)], $this->leftInTemp(), 'in the temporary folder, emptied by ResourceSpace');
        self::assertStringNotContainsString('Test Person', (string) file_get_contents($copy));
        self::assertStringNotContainsString('c2pa', (string) file_get_contents($copy));
        self::assertSame([38, true, '', false, 'jpg'], FakeResourceSpace::$paths[0] ?? null, 'made from the original');
        self::assertSame($before, hash_file('sha256', $this->original));
        // ResourceSpace would otherwise write its own fields into the copy
        self::assertSame(['pdf', 'jpg'], $GLOBALS['exiftool_no_process']);
        HookC2pa_checkAllModifydownloadfile();
        self::assertSame(['pdf'], $GLOBALS['exiftool_no_process'], 'and only for this file');
    }

    #[Test]
    public function ac5NoCopyTakesThePlaceOfASizeThatIsNotThere(): void
    {
        // ResourceSpace would then check the right to that size, not the right to the original
        FakeResourceSpace::$path = $this->original;

        $leftOut = self::inCollection('jpg', 'scr', false);

        self::assertIsString($leftOut);
        self::assertFileDoesNotExist($leftOut);
        self::assertSame([], $this->leftInTemp());
    }

    #[Test]
    public function ac5AFileThatCannotBeCleanedIsLeftOut(): void
    {
        FakeResourceSpace::$path = $this->original;
        $GLOBALS['exiftool_no_process'] = ['pdf'];
        FakeResourceSpace::$exiftool = false;
        $failed = self::inCollection();
        FakeResourceSpace::$exiftool = escapeshellarg('exiftool');
        $gif = self::inCollection('gif');

        foreach ([$failed, $gif] as $path) {
            self::assertIsString($path);
            self::assertFileDoesNotExist($path);
        }
        self::assertSame([], $this->leftInTemp());
        self::assertSame(['pdf'], $GLOBALS['exiftool_no_process']);
    }

    #[Test]
    public function ac5AnotherSizeOfAFileToReviewIsLeftOutAsWithBlock(): void
    {
        FakeResourceSpace::$path = $this->original;

        $leftOut = self::inCollection('jpg', 'scr', true);

        self::assertIsString($leftOut);
        self::assertFileDoesNotExist($leftOut);
        self::assertSame([], $this->leftInTemp());
    }

    #[Test]
    public function ac5EveryOtherFileIsAsWithoutThisSpec(): void
    {
        FakeResourceSpace::$path = $this->original;
        FakeResourceSpace::$permissions = ['a'];
        self::assertNull(self::inCollection());
        FakeResourceSpace::$permissions = [];
        FakeResourceSpace::$privacyRows = [[
            'status' => 'done',
            'findings' => (string) json_encode([['category' => 'rights', 'where' => 'file', 'item' => 'x']]),
        ]];
        self::assertNull(self::inCollection());
        self::assertSame([], $this->leftInTemp());
    }

    /** @return array<string, string> */
    private static function lang(string $language): array
    {
        $lang = [];
        require self::PLUGIN . '/languages/' . $language . '.php';
        return c2pa_check_lang_strings($lang);
    }

    /** @return array<string, string|null> a row of the collection's query: resource $ref, to review or not */
    private static function member(int $ref, bool $toReview): array
    {
        $findings = $toReview ? [['category' => 'location', 'where' => 'file', 'item' => 'x']] : [];
        return ['resource' => (string) $ref, 'pstatus' => 'done', 'findings' => (string) json_encode($findings),
            'status' => 'valid', 'file_sha256' => self::SHA, 'geo_lat' => null, 'geo_long' => null,
            'm_file_sha256' => null, 'm_places' => null, 'm_map_copied' => null, 'm_verdict' => null];
    }

    /**
     * The collection's download page for these resources ($result, as
     * do_search() gives them: [ref, file_extension]): what the hooks give
     * back, and print.
     *
     * @param list<array{int, string}> $resources
     * @return array{mixed, string}
     * @phpstan-impure
     */
    private static function collectionPage(array $resources): array
    {
        $GLOBALS['collection'] = 12;
        $GLOBALS['result'] = array_map(
            static fn (array $resource): array => ['ref' => $resource[0], 'file_extension' => $resource[1]],
            $resources
        );
        ob_start();
        try {
            $result = HookC2pa_checkAllModifycollectiondownload();
            HookC2pa_checkAllCollectiondownloadmessage();
        } finally {
            $html = (string) ob_get_clean();
        }
        return [$result, $html];
    }

    #[Test]
    public function ac5ThePageCountsTheCopiesAndTheFilesLeftOut(): void
    {
        // 1, 2, 3 and 6 to review; 4 clear; 5 not checked
        FakeResourceSpace::$selectRows = [self::member(1, true), self::member(2, true), self::member(3, true),
            self::member(4, false), array_replace(self::member(5, true), ['pstatus' => null]), self::member(6, true)];
        $resources = [[1, 'jpg'], [2, 'gif'], [3, 'PNG'], [4, 'pdf'], [5, 'tiff'], [6, 'webp']];
        $GLOBALS['lang'] = self::lang('en');

        [$result, $html] = self::collectionPage($resources);

        self::assertSame([1, 3, 4, 5, 6], array_column(is_array($result) ? $result : [], 'ref'));
        self::assertStringContainsString('data-c2pa-cleaned="4"', $html);
        self::assertStringContainsString('data-c2pa-left-out="1"', $html);
        self::assertStringContainsString(
            'Files downloaded as a copy without personal data in their metadata: 4.',
            $html
        );
        $GLOBALS['lang'] = self::lang('nl');
        self::assertStringContainsString(
            'Bestanden die worden gedownload als kopie zonder persoonsgegevens in de metadata: 4.',
            self::collectionPage($resources)[1]
        );
    }

    #[Test]
    public function ac5NoneToCleanSaysNothingOfCopies(): void
    {
        FakeResourceSpace::$selectRows = [self::member(1, true), self::member(4, false)];

        [$result, $html] = self::collectionPage([[1, 'gif'], [4, 'jpg']]);

        self::assertSame([4], array_column(is_array($result) ? $result : [], 'ref'));
        self::assertStringNotContainsString('data-c2pa-cleaned', $html);
        self::assertStringContainsString('data-c2pa-left-out="1"', $html);
    }

    #[Test]
    public function ac5WhenTheFindingsCannotBeReadTheFourFormatsAreCleaned(): void
    {
        FakeResourceSpace::$queryThrows = true;

        [$result, $html] = self::collectionPage([[1, 'jpg'], [2, 'gif'], [3, '']]);

        self::assertSame([1], array_column(is_array($result) ? $result : [], 'ref'));
        self::assertStringContainsString('data-c2pa-cleaned="1"', $html);
        self::assertStringContainsString('data-c2pa-left-out="2"', $html);
    }

    #[Test]
    public function ac5WithBlockACollectionIsUnchanged(): void
    {
        $GLOBALS['c2pa_check_guard'] = 'block';
        FakeResourceSpace::$selectRows = [self::member(1, true), self::member(4, false)];

        [$result, $html] = self::collectionPage([[1, 'jpg'], [4, 'jpg']]);

        self::assertSame([4], array_column(is_array($result) ? $result : [], 'ref'));
        self::assertStringNotContainsString('data-c2pa-cleaned', $html);
        FakeResourceSpace::$path = $this->original;
        $leftOut = self::inCollection();
        self::assertIsString($leftOut);
        self::assertFileDoesNotExist($leftOut);
    }

    // AC7: what the user and the administrator read

    private const COPY_EN = 'This file is downloaded as a copy without personal data in its metadata and without '
        . 'Content Credentials.';
    private const COPY_NL = 'Dit bestand wordt gedownload als kopie zonder persoonsgegevens in de metadata en zonder '
        . 'Content Credentials.';
    private const SETUP_EN = 'With Clean, JPEG, PNG, WebP and TIFF files of one page are downloaded as a copy without '
        . 'metadata and without Content Credentials; other files are blocked, and so is a file whose copy does not '
        . 'pass the plugin\'s check. Personal data in the image itself stays.';
    private const SETUP_NL = 'Met Opschonen worden JPEG-, PNG-, WebP- en TIFF-bestanden van één pagina gedownload als '
        . 'kopie zonder metadata en zonder Content Credentials; andere bestanden worden geblokkeerd, net als een '
        . 'bestand waarvan de kopie de controle van de plugin niet doorstaat. Persoonsgegevens in de afbeelding zelf '
        . 'blijven staan.';

    /** What the hook puts above the download options of the resource page, for resource 38 of $extension. */
    private static function resourcePage(string $extension = 'jpg'): string
    {
        $GLOBALS['resource'] = ['ref' => 38, 'file_extension' => $extension];
        ob_start();
        try {
            HookC2pa_checkViewRenderbeforerecorddownload();
        } finally {
            $html = (string) ob_get_clean();
        }
        return $html;
    }

    #[Test]
    public function ac7AUserReadsThatTheOriginalIsDownloadedAsACopy(): void
    {
        $GLOBALS['lang'] = self::lang('en');
        $html = self::resourcePage();
        self::assertStringContainsString('data-c2pa-download-warning="copy"', $html);
        self::assertStringContainsString(htmlspecialchars(self::COPY_EN, ENT_QUOTES), $html);
        self::assertStringNotContainsString('Check what is in it', $html);

        $GLOBALS['lang'] = self::lang('nl');
        self::assertStringContainsString(htmlspecialchars(self::COPY_NL, ENT_QUOTES), self::resourcePage('PNG'));

        FakeResourceSpace::$privacyRows = []; // not yet checked: cleaned as well
        self::assertStringContainsString('data-c2pa-download-warning="copy"', self::resourcePage());
    }

    #[Test]
    public function ac7AShareLinkMadeByAnAdministratorReadsItAsWell(): void
    {
        FakeResourceSpace::$permissions = ['a'];
        $GLOBALS['k'] = 'c2pa0abcde';

        self::assertStringContainsString('data-c2pa-download-warning="copy"', self::resourcePage());
    }

    #[Test]
    public function ac7AnAdministratorAndAFileThatCannotBeCleanedReadWhatTheyReadBefore(): void
    {
        $GLOBALS['lang'] = self::lang('en');
        FakeResourceSpace::$permissions = ['a'];
        self::assertStringContainsString('has not been reviewed', self::resourcePage());
        FakeResourceSpace::$permissions = [];
        $gif = self::resourcePage('gif');
        self::assertStringContainsString('data-c2pa-download-warning="to-review"', $gif);
        self::assertStringNotContainsString('as a copy', $gif);
        self::assertStringNotContainsString('as a copy', self::resourcePageWithout());
        $GLOBALS['c2pa_check_guard'] = 'block';
        self::assertStringNotContainsString('as a copy', self::resourcePage());
    }

    /** The resource page when ResourceSpace holds no resource row. */
    private static function resourcePageWithout(): string
    {
        unset($GLOBALS['resource']);
        ob_start();
        try {
            HookC2pa_checkViewRenderbeforerecorddownload();
        } finally {
            $html = (string) ob_get_clean();
        }
        return $html;
    }

    #[Test]
    public function ac7AFileThatIsClearSaysNothing(): void
    {
        FakeResourceSpace::$privacyRows = [[
            'status' => 'done',
            'findings' => (string) json_encode([['category' => 'rights', 'where' => 'file', 'item' => 'x']]),
        ]];

        self::assertSame('', self::resourcePage());
    }

    #[Test]
    public function ac7TheSetupPageSaysWhatCleanDoesWithTheWaysNotStopped(): void
    {
        foreach (['en' => self::SETUP_EN, 'nl' => self::SETUP_NL] as $language => $text) {
            $lang = self::lang($language);
            $html = c2pa_check_render_profile('general', $lang, '/a', '', false, false, false, 'clean');
            $line = '<p data-c2pa-guard-clean>' . htmlspecialchars($text, ENT_QUOTES) . '</p>';
            self::assertStringContainsString($line, $html, $language);
            self::assertStringContainsString('data-c2pa-guard-gaps', $html);
            self::assertLessThan(strpos($html, '<input type="submit"'), strpos($html, $line));
            foreach (['off', 'warn', 'block'] as $guard) {
                $other = c2pa_check_render_profile('general', $lang, '/a', '', false, false, false, $guard);
                self::assertStringNotContainsString('data-c2pa-guard-clean', $other, $guard);
            }
        }
    }
}
