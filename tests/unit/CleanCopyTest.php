<?php

declare(strict_types=1);

namespace C2paCheck\Tests\Unit;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

/**
 * SPEC-027 step 2: the cleaned copy and its check (AC3, AC4), without a
 * download. Runs the ExifTool and ImageMagick at hand (the host's, and the
 * ResourceSpace image's in tools/check.sh). The PNG, WebP and TIFF files
 * are put together here; every value written into them is fictitious and
 * marked FICTITIOUS.
 */
#[Group('SPEC-027')]
final class CleanCopyTest extends TestCase
{
    private const PLUGIN = __DIR__ . '/../../plugin/c2pa_check';
    private const IMAGES = __DIR__ . '/../fixtures/images';
    // 16x12, lossless, no metadata; made with ImageMagick for this test
    private const WEBP = 'UklGRlAAAABXRUJQVlA4TEQAAAAvD8ACAF+gkG0ESHP+IPdKiAVTfCybxm7+u8AL'
        . 'gkIQjJ8AhLTtZApTmMIUUkghhRRSSCGF+K5DRP8zSIpmMFlsDpfHBw==';
    private const MARK = 'FICTITIOUS';

    private string $work = '';
    private string $folder = '';

    protected function setUp(): void
    {
        require_once self::PLUGIN . '/include/clean.php';
        $this->work = self::directory('c2pa-clean-work.');
        $this->folder = self::directory('c2pa-clean-temp.');
    }

    protected function tearDown(): void
    {
        foreach ([$this->folder, $this->work] as $dir) {
            foreach ((array) scandir($dir) as $name) {
                if (is_string($name) && $name !== '.' && $name !== '..') {
                    unlink($dir . '/' . $name);
                }
            }
            rmdir($dir);
        }
    }

    private static function directory(string $prefix): string
    {
        $dir = sys_get_temp_dir() . '/' . $prefix . bin2hex(random_bytes(6));
        self::assertTrue(mkdir($dir, 0700));
        return $dir;
    }

    private function file(string $name, string $bytes): string
    {
        $path = $this->work . '/' . $name;
        file_put_contents($path, $bytes);
        return $path;
    }

    /** Writes tags into the file with the ExifTool at hand. */
    private static function tag(string $path, string ...$assignments): void
    {
        $command = 'exiftool -q -m -overwrite_original';
        foreach ($assignments as $assignment) {
            $command .= ' ' . escapeshellarg($assignment);
        }
        exec($command . ' -- ' . escapeshellarg($path) . ' 2>&1', $output, $status);
        self::assertSame(0, $status, implode("\n", $output));
    }

    /** An ExifTool that ends without an error but does not clean. */
    private function doesNotClean(): string
    {
        return $this->program('exiftool', 'case " $* " in *" -all= "*) exit 0;; esac' . "\n" . 'exec exiftool "$@"');
    }

    /** A script standing in for a program; removed with the work folder. */
    private function program(string $name, string $body): string
    {
        $path = $this->file($name, "#!/bin/sh\n" . $body . "\n");
        chmod($path, 0755);
        return escapeshellarg($path);
    }

    private function clean(
        string $original,
        string $extension,
        ?string $exiftool = null,
        ?string $identify = null,
        ?int $seconds = null,
    ): ?string {
        return c2pa_check_clean_copy(
            $original,
            $extension,
            $this->folder,
            $exiftool ?? escapeshellarg('exiftool'),
            $identify ?? escapeshellarg('identify'),
            $seconds
        );
    }

    /** @return list<string> */
    private function leftInFolder(): array
    {
        $names = scandir($this->folder);
        self::assertIsArray($names);
        return array_values(array_diff($names, ['.', '..']));
    }

    private static function chunk(string $kind, string $body): string
    {
        return pack('N', strlen($body)) . $kind . $body . pack('N', crc32($kind . $body));
    }

    /** A grey PNG of 8x6 with $extra chunks before IEND and $after after it. */
    private static function png(string $extra = '', string $after = ''): string
    {
        $rows = '';
        for ($y = 0; $y < 6; $y++) {
            $rows .= "\0" . str_repeat(chr(40 * $y), 8);
        }
        return "\x89PNG\r\n\x1A\n"
            . self::chunk('IHDR', pack('NNCCCCC', 8, 6, 8, 0, 0, 0, 0))
            . self::chunk('IDAT', (string) gzcompress($rows))
            . $extra
            . self::chunk('IEND', '')
            . $after;
    }

    private static function riffChunk(string $kind, string $body): string
    {
        return $kind . pack('V', strlen($body)) . $body . (strlen($body) % 2 === 1 ? "\0" : '');
    }

    /** The WebP of WEBP with $extra chunks after its own, and $after after the RIFF. */
    private static function webp(string $extra = '', string $after = ''): string
    {
        $chunks = substr((string) base64_decode(self::WEBP, true), 12) . $extra;
        return 'RIFF' . pack('V', 4 + strlen($chunks)) . 'WEBP' . $chunks . $after;
    }

    /** An uncompressed grey TIFF of 4x3, little-endian, with $pages pages. */
    private static function tiff(int $pages): string
    {
        $pixels = str_repeat("\x80", 12);
        $count = 9;
        $out = 'II' . pack('v', 42) . pack('V', 8);
        for ($page = 0; $page < $pages; $page++) {
            $ifd = strlen($out);
            $data = $ifd + 2 + 12 * $count + 4;
            $next = $page + 1 < $pages ? $data + strlen($pixels) : 0;
            $out .= pack('v', $count);
            foreach (
                [[256, 3, 4], [257, 3, 3], [258, 3, 8], [259, 3, 1], [262, 3, 1], [273, 4, $data],
                      [277, 3, 1], [278, 3, 3], [279, 4, strlen($pixels)]] as [$tag, $type, $value]
            ) {
                $out .= pack('vvV', $tag, $type, 1) . ($type === 3 ? pack('vv', $value, 0) : pack('V', $value));
            }
            $out .= pack('V', $next) . $pixels;
        }
        return $out;
    }

    private static function tagValue(string $path, string $tag): string
    {
        $command = 'exiftool -n -s3 ' . escapeshellarg('-' . $tag) . ' -- ' . escapeshellarg($path);
        return trim((string) shell_exec($command));
    }

    private static function pixels(string $path): string
    {
        $command = 'identify -format ' . escapeshellarg('%#') . ' ' . escapeshellarg($path) . ' 2>/dev/null';
        return (string) shell_exec($command);
    }

    /**
     * Files with personal data in the file that the cleaning removes.
     *
     * @return array<string, array{string}>
     */
    public static function cleanable(): array
    {
        return [
            'JPEG with EXIF' => ['jpeg-exif'],
            'signed JPEG with EXIF' => ['jpeg-signed'],
            'signed TIFF' => ['tiff-signed'],
            'TIFF with EXIF' => ['tiff-exif'],
            'PNG with text and EXIF' => ['png'],
            'WebP with EXIF and XMP' => ['webp'],
        ];
    }

    /** @return array{string, string} the original and its extension */
    private function original(string $kind): array
    {
        $person = [
            '-EXIF:Artist=' . self::MARK . ' person',
            '-XMP-dc:Creator=' . self::MARK . ' creator',
            '-EXIF:Orientation#=6',
        ];
        switch ($kind) {
            case 'jpeg-exif':
                $path = $this->file('original.jpg', (string) file_get_contents(self::IMAGES . '/B-exif-personal.jpg'));
                self::tag($path, ...$person);
                return [$path, 'jpg'];
            case 'jpeg-signed':
                $bytes = (string) file_get_contents(self::IMAGES . '/D-signed-personal.jpg');
                return [$this->file('original.jpeg', $bytes), 'JPEG'];
            case 'tiff-signed':
                return [$this->file('original.tif', (string) file_get_contents(self::IMAGES . '/E-signed.tif')), 'tif'];
            case 'tiff-exif':
                $path = $this->file('original.tiff', self::tiff(1));
                self::tag($path, ...$person);
                return [$path, 'tiff'];
            case 'png':
                $text = self::chunk('tEXt', 'Author' . "\0" . self::MARK . ' author');
                $path = $this->file('original.png', self::png($text));
                self::tag($path, ...$person);
                return [$path, 'png'];
            default:
                $path = $this->file('original.webp', self::webp());
                self::tag($path, ...$person);
                return [$path, 'webp'];
        }
    }

    // AC3: a copy that passes

    #[Test]
    #[DataProvider('cleanable')]
    public function ac3ACleanedCopyIsMadeInTheFolderAndTheOriginalStaysTheSame(string $kind): void
    {
        [$original, $extension] = $this->original($kind);
        $before = hash_file('sha256', $original);

        $copy = $this->clean($original, $extension);

        self::assertIsString($copy);
        self::assertSame($this->folder, dirname($copy));
        self::assertSame([basename($copy)], $this->leftInFolder(), 'only the copy, no file of ExifTool');
        self::assertSame($before, hash_file('sha256', $original), 'the original is not changed');
        $bytes = (string) file_get_contents($copy);
        self::assertStringNotContainsString(self::MARK, $bytes);
        self::assertStringNotContainsString('Test Person', $bytes);
        self::assertStringNotContainsString('jumb', $bytes, 'no Content Credentials');
        self::assertStringNotContainsString('c2pa', $bytes, 'no Content Credentials');
    }

    #[Test]
    public function ac3TheCopyKeepsThePixelsAndTheOrientation(): void
    {
        foreach (['jpeg-exif', 'png', 'webp'] as $kind) {
            [$original, $extension] = $this->original($kind);
            $copy = $this->clean($original, $extension);
            self::assertIsString($copy, $kind);
            self::assertSame('6', self::tagValue($copy, 'Orientation'), $kind);
            self::assertSame(self::pixels($original), self::pixels($copy), $kind);
            self::assertNotSame('', self::pixels($copy), $kind);
            unlink($copy);
        }
    }

    // AC3, check 2: the tags of the copy

    #[Test]
    public function ac3Check2NamesEveryTagOutsideTheList(): void
    {
        $listing = [
            'SourceFile' => 'x', 'System:FileName' => 'x', 'File:ImageWidth' => 8,
            'ICC_Profile:ProfileDescription' => 'x', 'IFD0:Orientation' => 6, 'ExifIFD:ColorSpace' => 1,
            'PNG:ImageWidth' => 8, 'VP8L:ImageWidth' => 16,
            'IFD0:Artist' => 'x', 'XMP-dc:Creator' => 'x', 'PNG:Author' => 'x', 'IFD0:Make' => 'x',
            'Unknown:Thing' => 'x',
        ];

        self::assertSame(
            ['IFD0:Artist', 'XMP-dc:Creator', 'PNG:Author', 'IFD0:Make', 'Unknown:Thing'],
            c2pa_check_tags_outside($listing)
        );
        self::assertSame([], c2pa_check_tags_outside(['SourceFile' => 'x', 'Composite:ImageSize' => '8x6']));
    }

    // AC3, check 3: the parts of the copy, read by the plugin

    /** @return array<string, array{string, string, string|null}> */
    public static function parts(): array
    {
        $jpeg = (string) file_get_contents(self::IMAGES . '/A-plain.jpg');
        $segment = static fn (int $marker, string $body): string
            => "\xFF" . chr($marker) . pack('n', strlen($body) + 2) . $body;
        $afterStart = static fn (string $part): string => substr($jpeg, 0, 2) . $part . substr($jpeg, 2);
        return [
            'JPEG' => ['jpeg', $jpeg, null],
            'JPEG with EXIF' => ['jpeg', $afterStart($segment(0xE1, "Exif\0\0II*\0")), null],
            'JPEG with XMP in APP1' => [
                'jpeg', $afterStart($segment(0xE1, "http://ns.adobe.com/xap/1.0/\0<x/>")), 'APP1 not EXIF',
            ],
            'JPEG with a comment' => ['jpeg', $afterStart($segment(0xFE, self::MARK)), 'segment FE'],
            'JPEG with APP11' => ['jpeg', $afterStart($segment(0xEB, 'JP')), 'segment EB'],
            'JPEG with data after the end' => ['jpeg', $jpeg . self::MARK, 'data after the end'],
            'JPEG cut off' => ['jpeg', substr($jpeg, 0, intdiv(strlen($jpeg), 2)), 'no end'],
            'JPEG that is no JPEG' => ['jpeg', self::png(), 'no start'],
            'PNG' => ['png', self::png(self::chunk('sRGB', "\0") . self::chunk('pHYs', str_repeat("\0", 9))), null],
            'PNG with text' => ['png', self::png(self::chunk('tEXt', "Author\0" . self::MARK)), "chunk tEXt"],
            'PNG with an unknown chunk' => ['png', self::png(self::chunk('zzZq', self::MARK)), 'chunk zzZq'],
            'PNG with data after the end' => ['png', self::png('', self::MARK), 'data after the end'],
            'PNG cut off' => ['png', substr(self::png(), 0, 40), 'no end'],
            'WebP' => ['webp', self::webp(), null],
            'WebP with XMP' => ['webp', self::webp(self::riffChunk('XMP ', self::MARK)), 'chunk XMP '],
            'WebP with an unknown chunk' => ['webp', self::webp(self::riffChunk('ZQZQ', self::MARK)), 'chunk ZQZQ'],
            'WebP with data after the end' => ['webp', self::webp('', self::MARK), 'size does not match'],
            'TIFF of one page' => ['tiff', self::tiff(1), null],
            'TIFF of two pages' => ['tiff', self::tiff(2), 'more than one page'],
            'TIFF that is no TIFF' => ['tiff', self::png(), 'no signature'],
        ];
    }

    #[Test]
    #[DataProvider('parts')]
    public function ac3Check3AcceptsOnlyPartsOnTheListWithNothingAfterTheEnd(
        string $format,
        string $bytes,
        ?string $wrong,
    ): void {
        self::assertSame($wrong, c2pa_check_parts_wrong($this->file('file', $bytes), $format));
    }

    #[Test]
    public function ac3Check3ReadsAFileThatIsNotThere(): void
    {
        self::assertSame('not readable', c2pa_check_parts_wrong($this->work . '/none', 'jpeg'));
    }

    // AC3 and AC4: what does not pass

    #[Test]
    public function ac4ACopyThatTheCleaningLeftAsItWasDoesNotPass(): void
    {
        // an ExifTool that ends without an error but does not clean
        $exiftool = $this->doesNotClean();
        foreach (['jpeg-exif', 'jpeg-signed', 'png', 'webp', 'tiff-exif'] as $kind) {
            [$original, $extension] = $this->original($kind);
            self::assertNull($this->clean($original, $extension, $exiftool), $kind);
            self::assertSame([], $this->leftInFolder(), $kind);
        }
    }

    // Each check on its own: a stand-in ExifTool takes away what the other checks would catch.

    #[Test]
    public function ac3Check1ACopyIsNotSentWhenExifToolEndsWithAnError(): void
    {
        // cleans as the real one does, then reports an error
        $exiftool = $this->program('exiftool', 'case " $* " in *" -all= "*) exiftool "$@" >/dev/null; exit 1;; esac'
            . "\n" . 'exec exiftool "$@"');
        [$original, $extension] = $this->original('jpeg-signed');

        self::assertNull($this->clean($original, $extension, $exiftool));
        self::assertSame([], $this->leftInFolder());
        self::assertIsString($this->clean($original, $extension), 'the real one');
    }

    #[Test]
    public function ac3Check2ACopyIsNotSentWhenATagOutsideTheListIsLeft(): void
    {
        // a TIFF's parts are its pages only, and a program's name is no finding: only check 2 sees it
        $original = $this->file('original.tif', self::tiff(1));
        self::tag($original, '-IFD0:Software=' . self::MARK . ' software');
        $doesNotClean = $this->doesNotClean();

        self::assertNull($this->clean($original, 'tif', $doesNotClean));
        self::assertSame([], $this->leftInFolder());
        self::assertIsString($this->clean($original, 'tif'), 'cleaned by the real one');
    }

    /** An ExifTool that does not clean, and lists the tags of a clean $reference for check 2. */
    private function hidingExifTool(string $reference): string
    {
        return $this->program('exiftool', 'case " $* " in' . "\n"
            . '  *" -all= "*) exit 0;;' . "\n"
            . '  *" -u "*) exec exiftool -j -G1 -a -u -- ' . escapeshellarg($reference) . ';;' . "\n"
            . 'esac' . "\n" . 'exec exiftool "$@"');
    }

    #[Test]
    public function ac3Check4ACopyIsNotSentWhenThePluginFindsPersonalData(): void
    {
        $reference = $this->file('reference.tif', self::tiff(1));
        $original = $this->file('original.tif', self::tiff(1));
        self::tag($original, '-EXIF:Artist=' . self::MARK . ' person');

        self::assertNull($this->clean($original, 'tif', $this->hidingExifTool($reference)));
        self::assertSame([], $this->leftInFolder());
        self::assertIsString($this->clean($reference, 'tif', $this->hidingExifTool($reference)), 'nothing to find');
    }

    #[Test]
    public function ac3Check4ACopyIsNotSentWhenTheVerifierFindsContentCredentials(): void
    {
        // a TIFF holds its Content Credentials in a tag, so check 3 does not see them; nor do the privacy checks
        $reference = $this->file('reference.tif', self::tiff(1));
        $original = $this->file('original.tif', (string) file_get_contents(self::IMAGES . '/E-signed.tif'));

        self::assertNull($this->clean($original, 'tif', $this->hidingExifTool($reference)));
        self::assertSame([], $this->leftInFolder());
    }

    /** @return array<string, array{string, string}> */
    public static function notCleanable(): array
    {
        $jpeg = (string) file_get_contents(self::IMAGES . '/A-plain.jpg');
        return [
            'JPEG cut off' => [substr($jpeg, 0, intdiv(strlen($jpeg), 2)), 'jpg'],
            'PNG with an unknown chunk' => [self::png(self::chunk('zzZq', self::MARK)), 'png'],
            'PNG cut off' => [substr(self::png(), 0, 40), 'png'],
            'WebP with an unknown chunk' => [self::webp(self::riffChunk('ZQZQ', self::MARK)), 'webp'],
            'WebP with data after the end' => [self::webp('', self::MARK), 'webp'],
            'TIFF of two pages' => [self::tiff(2), 'tif'],
            'a PNG named JPEG' => [self::png(), 'jpg'],
            'a GIF' => ["GIF89a" . str_repeat("\0", 20), 'gif'],
            'a PDF' => ["%PDF-1.4\n" . self::MARK, 'pdf'],
            'no extension' => [$jpeg, ''],
        ];
    }

    #[Test]
    #[DataProvider('notCleanable')]
    public function ac4AFileThatCannotBeCleanedSafelyGivesNoCopy(string $bytes, string $extension): void
    {
        $original = $this->file('original', $bytes);

        self::assertNull($this->clean($original, $extension));

        self::assertSame([], $this->leftInFolder());
        self::assertSame($bytes, file_get_contents($original));
    }

    #[Test]
    public function ac4AnyCopyThatIsSentHoldsNoLeftover(): void
    {
        // whatever the ExifTool at hand does with these, a copy that comes back holds none of the marks
        $jpeg = (string) file_get_contents(self::IMAGES . '/B-exif-personal.jpg');
        foreach (
            [
            'JPEG with data after the end' => [$jpeg . self::MARK, 'jpg'],
            'PNG with data after the end' => [self::png('', self::MARK), 'png'],
            'PNG with text after IDAT' => [
                self::png(self::chunk('zTXt', "Author\0\0" . (string) gzcompress(self::MARK))), 'png',
            ],
            ] as $name => [$bytes, $extension]
        ) {
            $copy = $this->clean($this->file('original-' . md5($name), $bytes), $extension);
            if ($copy !== null) {
                self::assertStringNotContainsString(self::MARK, (string) file_get_contents($copy), $name);
                self::assertNull(c2pa_check_parts_wrong($copy, c2pa_check_clean_format($extension) ?? ''), $name);
                unlink($copy);
            }
            self::assertSame([], $this->leftInFolder(), $name);
        }
    }

    #[Test]
    public function ac4WithoutExifToolThereIsNoCopy(): void
    {
        [$original, $extension] = $this->original('jpeg-signed');

        self::assertNull($this->clean($original, $extension, escapeshellarg($this->work . '/no-exiftool')));
        self::assertNull($this->clean($original, $extension, escapeshellarg('false')));

        self::assertSame([], $this->leftInFolder());
    }

    #[Test]
    public function ac4AnExifToolThatIsTooSlowIsStoppedAndLeavesNothing(): void
    {
        [$original, $extension] = $this->original('jpeg-signed');
        // writes its temporary file next to the copy, as ExifTool does, and then takes too long
        $exiftool = $this->program(
            'exiftool',
            'case " $* " in *" -all= "*) for a; do f=$a; done; echo x > "${f}_exiftool_tmp"; exec sleep 3;; esac'
            . "\n" . 'exec exiftool "$@"'
        );
        $start = microtime(true);

        self::assertNull($this->clean($original, $extension, $exiftool, null, 1));

        self::assertLessThan(2.5, microtime(true) - $start);
        self::assertSame([], $this->leftInFolder());
    }

    #[Test]
    public function ac3Check5ACopyOfAnotherSizeOrOfSeveralImagesDoesNotPass(): void
    {
        [$original, $extension] = $this->original('jpeg-exif');

        self::assertNull($this->clean($original, $extension, null, $this->program('other-size', 'echo "1 1"')));
        $twoImages = $this->program('two-images', 'printf "640 480\n640 480\n"');
        self::assertNull($this->clean($original, $extension, null, $twoImages));
        self::assertNull($this->clean($original, $extension, null, $this->program('no-image', 'exit 1')));
        self::assertNull($this->clean($original, $extension, null, escapeshellarg($this->work . '/no-identify')));

        self::assertSame([], $this->leftInFolder());
        self::assertIsString($this->clean($original, $extension, null, $this->program('same-size', 'echo "640 480"')));
    }

    #[Test]
    public function ac4NothingReachesAnErrorHandlerThatIgnoresTheAtSign(): void
    {
        // as ResourceSpace's errorhandler(): it does not honour @, and shows its error page unless
        // $use_error_exception is set, when it throws
        $reached = [];
        set_error_handler(static function (int $level, string $message) use (&$reached): bool {
            if (($GLOBALS['use_error_exception'] ?? false) === true) {
                throw new \ErrorException($message, 0, $level);
            }
            $reached[] = $message;
            return true;
        });
        try {
            [$original, $extension] = $this->original('jpeg-signed');
            $copy = $this->clean($original, $extension);
            self::assertIsString($copy, 'a copy that passes');
            unlink($copy);
            self::assertNull($this->clean($original, $extension, escapeshellarg('false')), 'a copy that does not');
            $unknown = self::png(self::chunk('zzZq', self::MARK));
            self::assertNull($this->clean($this->file('original.png', $unknown), 'png'), 'a check that fails');
        } finally {
            restore_error_handler();
        }

        self::assertSame([], $reached);
        self::assertArrayNotHasKey('use_error_exception', $GLOBALS, 'set back as it was');
        self::assertSame([], $this->leftInFolder());
    }

    #[Test]
    public function ac4AFolderThatCannotBeWrittenGivesNoCopy(): void
    {
        [$original, $extension] = $this->original('jpeg-exif');

        self::assertNull(c2pa_check_clean_copy(
            $original,
            $extension,
            $this->work . '/no-such-folder',
            escapeshellarg('exiftool'),
            escapeshellarg('identify')
        ));
    }

    #[Test]
    public function theFormatsThatCanBeCleaned(): void
    {
        $formats = ['jpg' => 'jpeg', 'JPEG' => 'jpeg', 'jpe' => null, 'png' => 'png', 'webp' => 'webp',
            'tif' => 'tiff', 'TIFF' => 'tiff', 'gif' => null, 'heic' => null, 'avif' => null, 'pdf' => null,
            '' => null];
        foreach ($formats as $extension => $format) {
            self::assertSame($format, c2pa_check_clean_format((string) $extension), (string) $extension);
        }
    }
}
