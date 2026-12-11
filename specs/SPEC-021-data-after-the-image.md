# SPEC-021: Data after the end of the image

| Field      | Value                                             |
|------------|---------------------------------------------------|
| Status     | implemented                                       |
| Author     | Maurice van Loon                                  |
| Approved   | Maurice van Loon, 2026-12-11                      |
| Supersedes | —                                                 |

> Lifecycle: `draft` → maintainer approves → `approved` → tests-first →
> `implemented` (Traceability filled). No implementation code while `draft`.
> Only the Traceability section of an `approved` spec may change without a new
> approval; everything else needs a proposed amendment.

## Problem

An image file says where its image ends. What comes after that is ignored
by the programs that show it, so nobody sees it: the video of a "motion
photo" with the voices of people nearby, or a whole other file. When the
original is shared or downloaded, it goes along. The first plan lists it for
version 1 ("trailing bytes"); SPEC-014 left it out, because ExifTool's
normal output does not mention it.

Measured on 2026-12-11 with ExifTool 12.76 and synthetic files, and, for
the last two rows, the 240 JPEG files in the verifier's repository
(nothing of them kept):

| What | Result |
|---|---|
| 29 bytes after a JPEG, GIF | no sign of it in the plugin's ExifTool call |
| 29 bytes after a PNG | a minor warning, "Trailer data after PNG IEND chunk" |
| 29 bytes after a WebP | a warning only with `-validate`, that the file may be corrupt |
| JPEG, asked for with `-Trailer` | the tag `Trailer:File:Trailer`, so SPEC-014's "no tag" holds only when it is not asked for; ExifTool then holds all of it in memory: 60 MB after the image took 58 MB more |
| JPEGs with something after the image | 5 of 240: three made for a test, and two from cameras |
| Those two cameras | Pixel 10: only the gain map; Nikon: two previews with zeros between. All of it images the file announces (MPF), already reported as an embedded image |

So simply reporting every byte after the image would mark ordinary camera
files with something they are already marked for.

## Scope

**In scope**

1. **A new kind of finding**, `after_image`, in the file: there are data
   after the end of the image.
2. **For JPEG, PNG and WebP**, recognised by the first bytes of the file,
   not by its extension.
3. **Not a finding:** images that the file itself announces (MPF; they are
   `embedded_image` already), and padding of only zeros.
4. **Everywhere the other kinds are:** the panel with level and advice, the
   report, the CSV.
5. **Existing resources** are scanned once more by cron, because the rules
   changed (SPEC-003 amendment 1), as with every earlier kind.

**Out of scope** (each needs its own spec before it may be built)

- What the data are: a video, a ZIP, text. The plugin says that there is
  something, not what.
- GIF, TIFF, DNG and other raw formats, HEIC/AVIF, video, PDF (open
  question 2). TIFF has no end: its parts can lie anywhere in the file.
- Data hidden elsewhere: between segments, in comments, or in the picture.
- Whether the Content Credentials cover the data; the verdict tells
  whether the file changed after it was signed.
- Removing anything (version 1 is read-only).

## Behavior

- **AC1 — JPEG** *(unit and integration)*
  - Fixture A with text, with a ZIP, or with a video after it gives
    `after_image`, `file`. Fixtures A to J as they are give none. The end is
    found by walking the file, also in a progressive JPEG, with restart
    markers, and with a complete JPEG as thumbnail in its metadata.
- **AC2 — PNG and WebP** *(unit)*
  - The same after a PNG's `IEND` chunk and after the length a WebP states,
    with the padding byte that an odd length has.
- **AC3 — Announced images and padding** *(unit)*
  - A JPEG followed by the images its MPF segment announces, with zeros
    between, before or after them, gives no `after_image`. One byte other
    than zero outside those images does.
- **AC4 — Files that are damaged or of another kind** *(unit; error path)*
  - A file that ends before its image does, that contradicts itself, or of
    another format gives no `after_image`, no warning and no error; its
    other findings stay. A file made to take long is given up after a fixed
    number of steps.
- **AC5 — Shown as the others** *(unit and integration)*
  - Panel, report and CSV show it, in English and Dutch, to administrators
    only, with the levels of open question 4.
- **AC6 — Existing resources** *(integration)*
  - A resource with a file like AC1's and a row of the former rules gets
    the finding at the next cron run; `C2PA_CHECK_PRIVACY_RULES` is 6.
- **AC7 — Nothing of the data** *(unit and integration)*
  - Not their content, length or kind is stored, shown or logged. The
    original does not change.
- **AC8 — Time and memory** *(measurement)*
  - For the 100 megapixel JPEG of the performance measurement the reading
    takes less than one second, and at most 2 MiB of memory whatever the
    size of the file or of what comes after the image.

## References

- JPEG: ITU-T T.81, Annex B (markers; EOI `FFD9` ends the image). PNG: W3C
  PNG third edition, section 5 (`IEND` is the last chunk). WebP: RFC 9649,
  section 2.4 (RIFF size; a reader may ignore what follows).
- MPF: CIPA DC-007, Multi-Picture Format; ExifTool gives the place and
  length of each image as `MPF:MPImage<n>:MPImageStart` and
  `MPImageLength`, in the output the plugin already reads.
- ExifTool 12.76, `Image/ExifTool.pm`: the tag `Trailer`, "Extracted only if
  specifically requested"; line 6791 reads it into memory as a whole.
- The verifier (0.13.0) has a comparable walk, `Hash/JpegBoxMap.php`; it is
  marked internal, so the plugin cannot use it.
- SPEC-003, SPEC-014 (embedded images; bytes after the image as an open
  question), SPEC-019 (levels).

## Design sketch

Illustrative only.

```php
// include/after_image.php; pure, reads the file in pieces
/** Where the image ends; null: unknown format, or not found. */
function c2pa_check_image_end($stream): ?int;
/** Whether something other than zeros follows, outside the $announced images. */
function c2pa_check_after_image($stream, array $announced): bool;
```

Called in `c2pa_check_scan_resource()` after ExifTool.

Two steps: (1) finding it (AC1 to AC4, AC8); (2) the new kind in the panel,
the report and the CSV, and the rescan (AC5 to AC7).

## Privacy

One more kind of finding, without its content or size. The plugin now reads
a file's structure itself, where it used to leave that to ExifTool; the
bytes after the image are compared with zero and not kept.

## Open questions

All resolved by Maurice van Loon, 2026-12-11: as proposed.

1. **Who looks for it.** Proposed: a small reader in the plugin. Asking
   ExifTool for `Trailer` is less code, but works for JPEG only, and takes
   as much memory as there are data, during an upload.
2. **Which formats.** Proposed: JPEG, PNG and WebP. GIF is possible later;
   it is rare as an original and slow to walk.
3. **What does not count.** Proposed: announced images and zeros. Without
   that, ordinary photos of the two cameras measured get the finding.
4. **The level** (an addition to SPEC-019's table). Proposed: General
   medium, Source protection high.
5. **Wording.** Proposed:

   | What | English | Dutch |
   |---|---|---|
   | kind | Data after the image (may be a video or another file) | Gegevens achter de afbeelding (kan een filmpje of ander bestand zijn) |
   | advice | Check what this is; the picture does not show it. | Controleer wat dit is; op de afbeelding is het niet te zien. |

## Traceability

Filled when status becomes `implemented`.

| Acceptance criterion | Test (file :: name / group) | Source (file/symbol) |
|----------------------|-----------------------------|----------------------|
| AC1 | `tests/unit/AfterImageTest.php` :: `ac1*`; `tests/integration/after-image.sh` (AC1) | `include/after_image.php` :: `c2pa_check_jpeg_end()`, `c2pa_check_after_image()`; `include/privacy.php` :: `c2pa_check_scan_resource()` |
| AC2 | `tests/unit/AfterImageTest.php` :: `ac2*` | `include/after_image.php` :: `c2pa_check_png_end()`, `c2pa_check_webp_end()` |
| AC3 | `tests/unit/AfterImageTest.php` :: `ac3*` | `include/after_image.php` :: `c2pa_check_announced_images()`, `c2pa_check_only_zeros()` |
| AC4 | `tests/unit/AfterImageTest.php` :: `ac4*`; `tests/integration/after-image.sh` (AC4) | `include/after_image.php` :: `c2pa_check_image_end()` |
| AC5 | `tests/unit/AfterImageTest.php` :: `ac5*`; `tests/unit/LevelsTest.php`; `tests/integration/after-image.sh` (AC5) | `include/levels.php`; `include/panel.php`; `include/report.php`; `languages/en.php`, `languages/nl.php` |
| AC6 | `tests/unit/AfterImageTest.php` :: `ac6*`; `tests/integration/after-image.sh` (AC6) | `include/privacy.php` :: `C2PA_CHECK_PRIVACY_RULES`; `include/library_scan.php` (unchanged) |
| AC7 | `tests/integration/after-image.sh` (AC7); `tests/unit/AfterImageTest.php` :: `ac1AFixtureWithSomethingAfterIt` (the stored finding) | `include/after_image.php` |
| AC8 | `tests/measurements/after-image.sh`; `docs/measurements/2026-12-11-after-image.md` | `include/after_image.php` |

Steps 1 and 2 built 2026-12-11.

## Amendment 1 — where the data are

| Field    | Value                         |
|----------|-------------------------------|
| Status   | implemented                   |
| Proposed | 2026-12-11                    |
| Approved | Maurice van Loon, 2026-12-11  |

The text above stays as the record of what was approved and built.

### Problem

Seen in the browser: the panel and the report say "Data after the image:
in the file metadata". They are not in the metadata.

### Change

In the panel and in the report's list, the place of this kind is "in the
file" / "in het bestand". Unchanged: the place of every other kind, the
column heading of the report's table (it is for all kinds), the CSV and
what is stored.

### Acceptance criterion

- **AC9 — The place** *(unit and integration)*
  - The panel and the report's list give "in the file" / "in het bestand"
    for this kind, and for another kind what they gave before.

### Traceability

| Acceptance criterion | Test (file :: name / group) | Source (file/symbol) |
|----------------------|-----------------------------|----------------------|
| AC9 | `tests/unit/AfterImageTest.php` :: `ac5ThePanel`, `ac5TheListOfTheReport`; `tests/unit/LevelsTest.php`; `tests/integration/after-image.sh` (AC5) | `include/levels.php` :: `c2pa_check_where_key()`; `include/panel.php`; `include/report.php`; `languages/en.php`, `languages/nl.php` |
