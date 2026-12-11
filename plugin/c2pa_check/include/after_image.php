<?php

declare(strict_types=1);

// SPEC-021: whether a JPEG, PNG or WebP holds data after the end of the
// image. The file is read in pieces and never changed; what comes after the
// image is compared with zero and not kept.

// Bytes read at a time.
const C2PA_CHECK_PIECE = 65536;
// Parts of a file that are walked at most: a file made to take long is given up.
const C2PA_CHECK_JPEG_PARTS = 4096;
const C2PA_CHECK_PNG_CHUNKS = 100000;

/**
 * Whether the file has data after its image, other than the further images
 * that ExifTool found announced in it, and zeros. False when that cannot be
 * worked out.
 *
 * @param array<mixed> $exiftoolJson ExifTool's `-j -G0:1 -a` output for the file
 */
function c2pa_check_file_after_image(string $path, array $exiftoolJson): bool
{
    if (!is_file($path)) {
        return false;
    }
    $stream = @fopen($path, 'rb');
    if ($stream === false) {
        return false;
    }
    try {
        return c2pa_check_after_image($stream, c2pa_check_announced_images($exiftoolJson));
    } finally {
        fclose($stream);
    }
}

/**
 * The place and length of each image that a JPEG's MPF segment announces
 * after the first, which is the image itself.
 *
 * @param array<mixed> $exiftoolJson
 * @return list<array{int, int}>
 */
function c2pa_check_announced_images(array $exiftoolJson): array
{
    $tags = $exiftoolJson[0] ?? null;
    $starts = [];
    $lengths = [];
    foreach (is_array($tags) ? $tags : [] as $key => $value) {
        $isPart = preg_match('/^MPF:MPImage([0-9]+):MPImage(Start|Length)$/D', (string) $key, $m) === 1;
        if (!$isPart || (int) $m[1] < 2 || !is_numeric($value)) {
            continue;
        }
        if ($m[2] === 'Start') {
            $starts[(int) $m[1]] = (int) $value;
        } else {
            $lengths[(int) $m[1]] = (int) $value;
        }
    }
    $images = [];
    foreach ($starts as $number => $start) {
        if (isset($lengths[$number])) {
            $images[] = [$start, $lengths[$number]];
        }
    }
    return $images;
}

/**
 * Whether something other than zeros comes after the image, outside the
 * $announced images (place and length of each).
 *
 * @param resource              $stream
 * @param list<array{int, int}> $announced
 */
function c2pa_check_after_image($stream, array $announced): bool
{
    $position = c2pa_check_image_end($stream);
    if ($position === null) {
        return false;
    }
    usort($announced, static fn (array $a, array $b): int => $a[0] <=> $b[0]);
    foreach ($announced as [$start, $length]) {
        if ($start + $length <= $position) {
            continue;
        }
        if ($start > $position && !c2pa_check_only_zeros($stream, $position, $start)) {
            return true;
        }
        $position = $start + $length;
    }
    return !c2pa_check_only_zeros($stream, $position, PHP_INT_MAX);
}

/**
 * Whether the bytes from $from up to $to, or the end of the file, are all zero.
 *
 * @param resource $stream
 */
function c2pa_check_only_zeros($stream, int $from, int $to): bool
{
    while ($from < $to) {
        $piece = c2pa_check_read($stream, $from, min($to - $from, C2PA_CHECK_PIECE));
        if ($piece === '') {
            return true;
        }
        if (strspn($piece, "\0") !== strlen($piece)) {
            return false;
        }
        $from += strlen($piece);
    }
    return true;
}

/**
 * At most $length bytes from $position; '' at the end of the file.
 *
 * @param resource $stream
 */
function c2pa_check_read($stream, int $position, int $length): string
{
    if (fseek($stream, $position) !== 0) {
        return '';
    }
    return (string) stream_get_contents($stream, $length);
}

/**
 * Where the image of a JPEG, PNG or WebP ends: the place of the first byte
 * after it. Null for another format, or when the file ends before its image.
 *
 * @param resource $stream
 */
function c2pa_check_image_end($stream): ?int
{
    $start = c2pa_check_read($stream, 0, 12);
    if (str_starts_with($start, "\xFF\xD8")) {
        return c2pa_check_jpeg_end($stream);
    }
    if (str_starts_with($start, "\x89PNG\r\n\x1A\n")) {
        return c2pa_check_png_end($stream);
    }
    if (strlen($start) === 12 && str_starts_with($start, 'RIFF') && str_ends_with($start, 'WEBP')) {
        return c2pa_check_webp_end($stream, c2pa_check_number('V', substr($start, 4, 4)));
    }
    return null;
}

/** A whole number from its bytes, as unpack() reads them. */
function c2pa_check_number(string $format, string $bytes): int
{
    $numbers = unpack($format, $bytes);
    $number = $numbers === false ? null : ($numbers[1] ?? null);
    return is_int($number) ? $number : 0;
}

/**
 * After the marker EOI (ITU-T T.81, Annex B), from marker to marker.
 *
 * @param resource $stream
 */
function c2pa_check_jpeg_end($stream): ?int
{
    $position = 2;
    $image = false;
    for ($part = 0; $part < C2PA_CHECK_JPEG_PARTS; $part++) {
        $head = c2pa_check_read($stream, $position, 4);
        if (strlen($head) < 2 || $head[0] !== "\xFF") {
            return null;
        }
        $marker = ord($head[1]);
        if ($marker === 0xD9) { // EOI
            return $image ? $position + 2 : null;
        }
        if ($marker === 0xFF) { // a fill byte before the marker
            $position++;
            continue;
        }
        if ($marker === 0x01) { // TEM, which has no length
            $position += 2;
            continue;
        }
        $length = strlen($head) === 4 ? c2pa_check_number('n', substr($head, 2)) : 0;
        if ($marker === 0x00 || ($marker >= 0xD0 && $marker <= 0xD8)) { // not between the parts of one image
            return null;
        }
        $position += 2 + $length; // a length that is too low leads to a byte that is no marker
        if ($marker === 0xDA) { // SOS: the image's data follow
            $image = true;
            $next = c2pa_check_jpeg_next_marker($stream, $position);
            if ($next === null) {
                return null;
            }
            $position = $next;
        }
    }
    return null;
}

/**
 * The first marker from $position that is part of neither the image's data
 * (FF00) nor a restart (FFD0 to FFD7).
 *
 * @param resource $stream
 */
function c2pa_check_jpeg_next_marker($stream, int $position): ?int
{
    while (true) {
        $piece = c2pa_check_read($stream, $position, C2PA_CHECK_PIECE);
        if (strlen($piece) < 2) {
            return null;
        }
        if (preg_match('/\xFF[\x01-\xCF\xD8-\xFE]/', $piece, $found, PREG_OFFSET_CAPTURE) === 1) {
            return $position + $found[0][1];
        }
        // the last byte is read again: it can be the first of a marker
        $position += strlen($piece) - 1;
    }
}

/**
 * After the chunk IEND (PNG, section 5).
 *
 * @param resource $stream
 */
function c2pa_check_png_end($stream): ?int
{
    $position = 8;
    for ($chunk = 0; $chunk < C2PA_CHECK_PNG_CHUNKS; $chunk++) {
        $head = c2pa_check_read($stream, $position, 8);
        if (strlen($head) < 8) {
            return null;
        }
        $position += 12 + c2pa_check_number('N', substr($head, 0, 4));
        if (substr($head, 4) === 'IEND') {
            return c2pa_check_read($stream, $position - 1, 1) === '' ? null : $position;
        }
    }
    return null;
}

/**
 * After the length in the header (RFC 9649, section 2.4) and, for an odd
 * length, the padding byte.
 *
 * @param resource $stream
 */
function c2pa_check_webp_end($stream, int $length): ?int
{
    if ($length < 4 || c2pa_check_read($stream, 8 + $length - 1, 1) === '') {
        return null;
    }
    return 8 + $length + $length % 2;
}
