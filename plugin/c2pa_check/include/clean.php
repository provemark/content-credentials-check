<?php

declare(strict_types=1);

// SPEC-027: a copy of an original without metadata and without Content
// Credentials, and the check of that copy (AC3). The original is only read.
// A copy is given back only when every check passes; otherwise it is
// deleted and nothing is given back (AC4). The lists below were settled by
// measurement (docs/measurements/2026-12-12-cleaned-copy.md).

// The extensions that can be cleaned, and their format.
const C2PA_CHECK_CLEAN_FORMATS = ['jpg' => 'jpeg', 'jpeg' => 'jpeg', 'png' => 'png', 'webp' => 'webp',
    'tif' => 'tiff', 'tiff' => 'tiff'];

/**
 * ExifTool's arguments for the cleaning: remove everything, then write back
 * the orientation and the colour space; the colour profile is kept.
 */
const C2PA_CHECK_CLEAN_ARGUMENTS = '-m -overwrite_original -all= -CommonIFD0= -IFD0:DocumentName= -IFD0:HostComputer='
    . ' -IFD1:all= --icc_profile:all -tagsfromfile @ -Orientation -ColorSpaceTags';

/**
 * Check 2: the tags (ExifTool, `-G1 -a -u`) that may be in a copy, as
 * group:tag; a group whose every tag may stay as group:*. The image's own
 * structure, the colour profile, the colour space, the orientation, and the
 * versions and colours ExifTool writes back with them.
 */
const C2PA_CHECK_COPY_TAGS = [
    'ExifTool:*', 'System:*', 'File:*', 'Composite:*', 'ICC-header:*', 'ICC_Profile:*', 'ICC-view:*',
    'ICC-meas:*', 'ICC-chrm:*',
    'JFIF:JFIFVersion', 'JFIF:ResolutionUnit', 'JFIF:XResolution', 'JFIF:YResolution',
    'Adobe:DCTEncodeVersion', 'Adobe:APP14Flags0', 'Adobe:APP14Flags1', 'Adobe:ColorTransform',
    'IFD0:Orientation', 'IFD0:ImageWidth', 'IFD0:ImageHeight', 'IFD0:BitsPerSample', 'IFD0:Compression',
    'IFD0:PhotometricInterpretation', 'IFD0:StripOffsets', 'IFD0:SamplesPerPixel', 'IFD0:RowsPerStrip',
    'IFD0:StripByteCounts', 'IFD0:PlanarConfiguration', 'IFD0:XResolution', 'IFD0:YResolution',
    'IFD0:ResolutionUnit', 'IFD0:ExtraSamples', 'IFD0:SampleFormat', 'IFD0:FillOrder', 'IFD0:Predictor',
    'IFD0:TileWidth', 'IFD0:TileLength', 'IFD0:TileOffsets', 'IFD0:TileByteCounts', 'IFD0:YCbCrSubSampling',
    'IFD0:YCbCrPositioning', 'IFD0:SubfileType', 'IFD0:ColorMap', 'IFD0:InkSet',
    'ExifIFD:ColorSpace', 'ExifIFD:Gamma', 'InteropIFD:InteropIndex',
    'ExifIFD:ExifVersion', 'ExifIFD:ComponentsConfiguration', 'ExifIFD:FlashpixVersion',
    'InteropIFD:InteropVersion', 'IFD0:PrimaryChromaticities', 'IFD0:WhitePoint', 'IFD0:PageNumber',
    'PNG:BackgroundColor',
    'PNG:ImageWidth', 'PNG:ImageHeight', 'PNG:BitDepth', 'PNG:ColorType', 'PNG:Compression', 'PNG:Filter',
    'PNG:Interlace', 'PNG:ProfileName', 'PNG:SRGBRendering', 'PNG:Gamma', 'PNG:PixelsPerUnitX',
    'PNG:PixelsPerUnitY', 'PNG:PixelUnits', 'PNG-pHYs:*', 'PNG:WhitePointX', 'PNG:WhitePointY',
    'PNG:RedX', 'PNG:RedY', 'PNG:GreenX', 'PNG:GreenY', 'PNG:BlueX', 'PNG:BlueY',
    'RIFF:*', 'VP8:*', 'VP8L:*', 'VP8X:*',
];

// Check 3: the kinds of parts per format. JPEG: SOI, APP0 (JFIF), APP1 (EXIF), APP2 (ICC), APP14 (Adobe),
// DQT, DHT, DRI, SOS, EOI and the frames SOF0 to SOF15 (C4, C8 and CC are not frames).
const C2PA_CHECK_JPEG_MARKERS = [0xD8, 0xE0, 0xE1, 0xE2, 0xEE, 0xDB, 0xC4, 0xDD, 0xDA, 0xD9, 0xC0, 0xC1, 0xC2,
    0xC3, 0xC5, 0xC6, 0xC7, 0xC9, 0xCA, 0xCB, 0xCD, 0xCE, 0xCF];
// What the allowed APP segments must start with, and what is wrong if they do not.
const C2PA_CHECK_JPEG_APPS = [0xE0 => ["JFIF\0", 'APP0 not JFIF'], 0xE1 => ["Exif\0\0", 'APP1 not EXIF'],
    0xE2 => ["ICC_PROFILE\0", 'APP2 not ICC'], 0xEE => ['Adobe', 'APP14 not Adobe']];
const C2PA_CHECK_PNG_KINDS = ['IHDR', 'PLTE', 'IDAT', 'IEND', 'iCCP', 'sRGB', 'gAMA', 'cHRM', 'tRNS', 'pHYs', 'sBIT',
    'eXIf', 'bKGD'];
const C2PA_CHECK_WEBP_KINDS = ['VP8 ', 'VP8L', 'VP8X', 'ICCP', 'ALPH', 'EXIF'];

/** The format of an extension that can be cleaned; null for any other. */
function c2pa_check_clean_format(string $extension): ?string
{
    return C2PA_CHECK_CLEAN_FORMATS[strtolower($extension)] ?? null;
}

/**
 * A checked copy of $original in $folder, or null (AC4): the format cannot
 * be cleaned, a TIFF has several pages, the copy cannot be made, or it does
 * not pass the check. A copy that does not pass is deleted, and so is
 * ExifTool's temporary file. $exiftool and $identify are escaped commands,
 * as get_utility_path() gives them; each run of one may take $seconds
 * (SPEC-007's limit when null). While it runs, ResourceSpace's
 * errorhandler(), which does not honour @, throws instead of showing its
 * error page, so that any warning ends in null.
 */
function c2pa_check_clean_copy(
    string $original,
    string $extension,
    string $folder,
    string $exiftool,
    string $identify,
    ?int $seconds = null,
): ?string {
    $format = c2pa_check_clean_format($extension);
    if ($format === null || !is_file($original) || !is_dir($folder)) {
        return null;
    }
    require_once __DIR__ . '/process.php';
    $seconds ??= c2pa_check_exiftool_timeout();
    $copy = $folder . '/c2pa_check_' . bin2hex(random_bytes(12)) . '.' . strtolower($extension);
    $passed = false;
    $hadMode = array_key_exists('use_error_exception', $GLOBALS);
    $previousMode = $GLOBALS['use_error_exception'] ?? null;
    $GLOBALS['use_error_exception'] = true;
    try {
        if ($format === 'tiff' && c2pa_check_parts_wrong($original, 'tiff') !== null) {
            return null; // several pages, or no TIFF
        }
        if (!copy($original, $copy)) {
            return null;
        }
        $cleaned = c2pa_check_run_limited(
            $exiftool . ' ' . C2PA_CHECK_CLEAN_ARGUMENTS . ' -- ' . escapeshellarg($copy),
            $seconds
        );
        $passed = $cleaned['status'] === 'ok' // check 1
            && c2pa_check_copy_passes($copy, $original, $format, $exiftool, $identify, $seconds);
        return $passed ? $copy : null;
    } catch (Throwable) {
        $passed = false;
        return null;
    } finally {
        foreach ($passed ? [$copy . '_exiftool_tmp'] : [$copy . '_exiftool_tmp', $copy] as $file) {
            if (is_file($file)) {
                unlink($file);
            }
        }
        if ($hadMode) {
            $GLOBALS['use_error_exception'] = $previousMode;
        } else {
            unset($GLOBALS['use_error_exception']);
        }
    }
}

/** Checks 2 to 5 of AC3 on a copy that ExifTool cleaned without an error. */
function c2pa_check_copy_passes(
    string $copy,
    string $original,
    string $format,
    string $exiftool,
    string $identify,
    int $seconds,
): bool {
    require_once __DIR__ . '/privacy.php';
    require_once __DIR__ . '/after_image.php';
    // check 2
    $listed = c2pa_check_run_limited($exiftool . ' -j -G1 -a -u -- ' . escapeshellarg($copy), $seconds);
    $listing = $listed['status'] === 'ok' ? json_decode($listed['output'], true) : null;
    if (!is_array($listing) || !is_array($listing[0] ?? null) || c2pa_check_tags_outside($listing[0]) !== []) {
        return false;
    }
    // check 3
    if (c2pa_check_parts_wrong($copy, $format) !== null) {
        return false;
    }
    // check 4. SPEC-021's check of data after the image is kept as AC3 asks, though check 3 already
    // refuses anything after the end of a JPEG, PNG or WebP, the only formats SPEC-021 reads.
    $json = c2pa_check_run_exiftool($exiftool, $copy, $seconds);
    if (!is_array($json) || c2pa_check_file_findings($json) !== [] || c2pa_check_file_after_image($copy, $json)) {
        return false;
    }
    $stream = fopen($copy, 'rb');
    if ($stream === false) {
        return false;
    }
    try {
        require_once __DIR__ . '/environment.php';
        require_once __DIR__ . '/verification.php';
        // the bundled verifier, loaded as SPEC-001 loads it; without it nothing passes
        $verifier = c2pa_check_verifier(__DIR__ . '/../vendor');
        if ($verifier['ok'] !== true || c2pa_check_verify_stream($stream)['has_manifest']) {
            return false;
        }
    } finally {
        fclose($stream);
    }
    // check 5: decoded, one image of the size ExifTool reads in the original
    $size = c2pa_check_run_limited(
        $exiftool . ' -m -p ' . escapeshellarg('$ImageWidth $ImageHeight') . ' -- ' . escapeshellarg($original),
        $seconds
    );
    $decoded = c2pa_check_run_limited(
        $identify . ' -format ' . escapeshellarg('%w %h\n') . ' ' . escapeshellarg($copy),
        $seconds
    );
    $expected = trim($size['output']);
    return $size['status'] === 'ok' && $decoded['status'] === 'ok'
        && preg_match('/^[1-9][0-9]* [1-9][0-9]*$/D', $expected) === 1
        && trim($decoded['output']) === $expected;
}

/**
 * Check 2: the tags in ExifTool's `-j -G1 -a -u` listing of one file that
 * are not on the list, in the listing's order.
 *
 * @param array<mixed> $listing
 * @return list<string>
 */
function c2pa_check_tags_outside(array $listing): array
{
    $outside = [];
    foreach (array_keys($listing) as $key) {
        $key = (string) $key;
        if ($key === 'SourceFile') {
            continue;
        }
        $group = explode(':', $key, 2)[0];
        if (!in_array($key, C2PA_CHECK_COPY_TAGS, true) && !in_array($group . ':*', C2PA_CHECK_COPY_TAGS, true)) {
            $outside[] = $key;
        }
    }
    return $outside;
}

/**
 * Check 3: null when the file's parts are only of the kinds on the list
 * for $format and nothing follows the end of the image (a TIFF: one page);
 * otherwise what is wrong.
 */
function c2pa_check_parts_wrong(string $path, string $format): ?string
{
    require_once __DIR__ . '/after_image.php';
    $stream = is_file($path) ? @fopen($path, 'rb') : false;
    if ($stream === false) {
        return 'not readable';
    }
    try {
        return match ($format) {
            'jpeg' => c2pa_check_jpeg_parts_wrong($stream),
            'png' => c2pa_check_png_parts_wrong($stream),
            'webp' => c2pa_check_webp_parts_wrong($stream),
            'tiff' => c2pa_check_tiff_parts_wrong($stream),
            default => 'not a format that can be cleaned',
        };
    } finally {
        fclose($stream);
    }
}

/**
 * The size of the file the stream reads.
 *
 * @param resource $stream
 */
function c2pa_check_stream_size($stream): int
{
    $stat = fstat($stream);
    return is_array($stat) ? (int) $stat['size'] : 0;
}

/** @param resource $stream */
function c2pa_check_jpeg_parts_wrong($stream): ?string
{
    if (c2pa_check_read($stream, 0, 2) !== "\xFF\xD8") {
        return 'no start';
    }
    $size = c2pa_check_stream_size($stream);
    $position = 2;
    for ($part = 0; $part < C2PA_CHECK_JPEG_PARTS; $part++) {
        $head = c2pa_check_read($stream, $position, 4);
        if ($head === '') {
            return 'no end';
        }
        if (strlen($head) < 2 || $head[0] !== "\xFF") {
            return 'no marker';
        }
        $marker = ord($head[1]);
        if (!in_array($marker, C2PA_CHECK_JPEG_MARKERS, true)) {
            return sprintf('segment %02X', $marker);
        }
        if ($marker === 0xD9) {
            return $position + 2 === $size ? null : 'data after the end';
        }
        if (strlen($head) < 4) {
            return 'no end';
        }
        [$signature, $wrong] = C2PA_CHECK_JPEG_APPS[$marker] ?? ['', ''];
        if ($signature !== '' && c2pa_check_read($stream, $position + 4, strlen($signature)) !== $signature) {
            return $wrong;
        }
        $position += 2 + c2pa_check_number('n', substr($head, 2));
        if ($marker === 0xDA) { // the image's data, to the next marker
            $next = c2pa_check_jpeg_next_marker($stream, $position);
            if ($next === null) {
                return 'no end';
            }
            $position = $next;
        }
    }
    return 'too many parts';
}

/** @param resource $stream */
function c2pa_check_png_parts_wrong($stream): ?string
{
    if (c2pa_check_read($stream, 0, 8) !== "\x89PNG\r\n\x1A\n") {
        return 'no signature';
    }
    $size = c2pa_check_stream_size($stream);
    $position = 8;
    for ($chunk = 0; $chunk < C2PA_CHECK_PNG_CHUNKS; $chunk++) {
        $head = c2pa_check_read($stream, $position, 8);
        if (strlen($head) < 8) {
            return 'no end';
        }
        $kind = substr($head, 4);
        if (!in_array($kind, C2PA_CHECK_PNG_KINDS, true)) {
            return 'chunk ' . $kind;
        }
        $position += 12 + c2pa_check_number('N', substr($head, 0, 4));
        if ($kind === 'IEND') {
            return $position === $size ? null : ($position > $size ? 'no end' : 'data after the end');
        }
    }
    return 'too many parts';
}

/** @param resource $stream */
function c2pa_check_webp_parts_wrong($stream): ?string
{
    $start = c2pa_check_read($stream, 0, 12);
    if (strlen($start) < 12 || !str_starts_with($start, 'RIFF') || substr($start, 8) !== 'WEBP') {
        return 'no signature';
    }
    $size = c2pa_check_stream_size($stream);
    if (c2pa_check_number('V', substr($start, 4, 4)) + 8 !== $size) {
        return 'size does not match';
    }
    $position = 12;
    for ($chunk = 0; $chunk < C2PA_CHECK_PNG_CHUNKS && $position + 8 <= $size; $chunk++) {
        $head = c2pa_check_read($stream, $position, 8);
        $kind = substr($head, 0, 4);
        if (!in_array($kind, C2PA_CHECK_WEBP_KINDS, true)) {
            return 'chunk ' . $kind;
        }
        $length = c2pa_check_number('V', substr($head, 4));
        $position += 8 + $length + $length % 2;
    }
    return $position === $size ? null : 'data after the end';
}

/** @param resource $stream */
function c2pa_check_tiff_parts_wrong($stream): ?string
{
    $head = c2pa_check_read($stream, 0, 8);
    $order = match (substr($head, 0, 2)) {
        'II' => 'v',
        'MM' => 'n',
        default => null,
    };
    if ($order === null || strlen($head) < 8 || c2pa_check_number($order, substr($head, 2, 2)) !== 42) {
        return 'no signature';
    }
    $long = $order === 'v' ? 'V' : 'N';
    $directory = c2pa_check_number($long, substr($head, 4, 4));
    $count = c2pa_check_read($stream, $directory, 2);
    if ($directory < 8 || strlen($count) < 2) {
        return 'no page';
    }
    $next = c2pa_check_read($stream, $directory + 2 + 12 * c2pa_check_number($order, $count), 4);
    if (strlen($next) < 4) {
        return 'no page';
    }
    return c2pa_check_number($long, $next) === 0 ? null : 'more than one page';
}
