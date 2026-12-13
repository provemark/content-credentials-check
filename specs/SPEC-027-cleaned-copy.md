# SPEC-027: Download a cleaned copy

| Field      | Value                                             |
|------------|---------------------------------------------------|
| Status     | implemented                                       |
| Author     | Maurice van Loon                                  |
| Approved   | Maurice van Loon, 2026-12-12                      |
| Supersedes | —                                                 |

> Lifecycle: `draft` → maintainer approves → `approved` → tests-first →
> `implemented` (Traceability filled). No implementation code while `draft`.
> Only the Traceability section of an `approved` spec may change without a new
> approval; everything else needs a proposed amendment.

## Problem

With SPEC-026 on block, a user cannot download the original of a file to
review at all until an administrator has reviewed it. Often the user does
not need what makes the file a risk (a GPS location, a serial number, a name
in the metadata or in the Content Credentials); they need the picture.

ResourceSpace's own removal of metadata does not give them that. Measured
(`docs/measurements/2026-12-11-safe-downloads.md`, section 1): it leaves the
Content Credentials in, invalid but still holding their personal data, and
leaves comments, thumbnails, text parts of a PNG, data after the image and
most of a TIFF's values. When ExifTool fails, ResourceSpace sends the file
as it was (`stripMetadata()` does not look at the exit status; read in the
source).

The same measurement shows that a fuller cleaning removes nearly
everything, and where it does not:

- an unknown kind of part in a PNG or WebP stays;
- the second page of a TIFF is removed together with its values;
- ExifTool fails on a WebP with data after the image and on every cut-off
  file, and then changes nothing;
- the plugin's own checks (SPEC-003, SPEC-014, SPEC-021) found nothing in
  copies that still held such leftovers.

So a cleaned copy is only safe when the plugin checks the copy more
strictly than it checks an upload, and sends nothing when in doubt.

## Scope

**In scope**

- A fourth choice for SPEC-026's setting: *clean*. A file to review is then
  downloaded by a user or through a share link as a cleaned copy instead of
  being blocked.
- Cleaning: a copy in ResourceSpace's temporary folder, without metadata
  and without Content Credentials; the pixels, the colour profile, the
  colour space and the orientation kept.
- The check of the copy (AC3). When the copy cannot be made or does not
  pass, the original is blocked as with *block* (SPEC-026 AC4).
- Formats: JPEG, PNG, WebP and TIFF of one page. Any other file to review
  is blocked.
- One original, through the resource page or a share link; a collection's
  download.
- The resource page says that the download will be a cleaned copy; the
  setup page says what *clean* does and what it cannot do.
- English and Dutch.

**Out of scope** (each needs its own spec before it may be built)

- A cleaned copy as an extra choice for everyone, next to the original.
- Removing only the personal data and keeping valid Content Credentials:
  that needs a new manifest signed by the organisation (SPEC-029, SPEC-030).
- Other formats: HEIC, AVIF, PDF, video, animated WebP and PNG, TIFF of
  several pages.
- Other sizes (`scr`, `pre`, `thm`) and alternative files; they stay as in
  SPEC-026.
- Storing a cleaned copy, as an alternative file or otherwise.
- The ways to a file that SPEC-026 cannot reach; they stay as named on the
  setup page.

## Behavior

Below, *files to review* are those of SPEC-026: an original whose highest
level in the chosen profile is High, without a mark that still counts.

- **AC1 — The setting** *(unit and integration)*
  - SPEC-026's choice gets a fourth option, *clean*. Saved and kept as
    SPEC-026 AC1. Off, warn and block are unchanged.
- **AC2 — One original** *(integration)*
  - Given *clean* and a file to review in one of the four formats, when a
    user or a share link downloads the original, they get a copy that
    passes AC3, under the original's file name. Other sizes are as with off.
  - An administrator gets the original, with SPEC-026's warning.
- **AC3 — The check of the copy** *(unit and integration)*
  - A copy is sent only if all of these hold, otherwise nothing of it is:
    1. ExifTool ended without an error.
    2. Read again with ExifTool, the copy holds no tag outside a fixed list
       (the image's own structure, the colour profile, the colour space,
       the orientation); the list is settled in step 1.
    3. The copy's parts, read by the plugin itself, are only of kinds on a
       fixed list per format (for example a PNG's `IHDR`, `PLTE`, `IDAT`,
       `IEND`, `iCCP`, `sRGB`, `gAMA`, `cHRM`), and nothing follows the end
       of the image.
    4. The verifier finds no Content Credentials, and the plugin's own
       checks (SPEC-003, SPEC-014, SPEC-021) find nothing.
    5. Decoded, the copy has the same width, height and number of pages as
       the original.
- **AC4 — When it fails** *(unit and integration)* *(error path)*
  - A format outside the four, a TIFF of several pages, ExifTool missing,
    failing or too slow (SPEC-007's limit), a copy that fails AC3, or any
    error of the plugin: the original is blocked as SPEC-026 AC4 says, with
    the same page. No partial file, no PHP error page, never the original.
  - A file not yet checked, or whose findings cannot be read: cleaned as a
    file to review (open question 3).
- **AC5 — A collection** *(integration)*
  - Files to review in the four formats are in the archive as cleaned
    copies; the others to review are left out as with block (SPEC-026
    amendment 1). Every other file is as without this spec.
  - The page of the collection's download says how many files will be
    cleaned copies, and how many are left out (open question 4).
- **AC6 — Nothing lasts** *(unit and integration)*
  - The originals and alternative files in the filestore are the same
    afterwards (SHA-256).
  - No copy remains in ResourceSpace's temporary folder, nor elsewhere,
    after a download, a failed check, or a download the user broke off.
  - Nothing about the copy is logged except what ResourceSpace logs for a
    download.
- **AC7 — What the user and the administrator read** *(unit and integration)*
  - The resource page tells a user and a share link, above the download
    options, that the original is downloaded as a copy without personal
    data and without Content Credentials.
  - The setup page says, with *clean*, which formats can be cleaned, that
    the copy has no Content Credentials, and that other files to review are
    blocked; and names the ways it does not reach, as SPEC-026 AC9.
- **AC8 — Reviewed** *(integration)*
  - After an administrator marks the resource as reviewed, the original is
    downloaded as with off; when the mark stops counting, the copy is back.

## Steps

1. **Measure**, no code of the plugin:
   - run the cleaning of the measurement (`fullest`) and the candidate
     check of AC3 on the 41 test files of
     `tests/measurements/clean-copy.py`: every copy that held a leftover
     must fail the check, every clean copy of the four formats pass;
   - how long cleaning and checking take for a large file of each format,
     against the time a download may take;
   - whether a copy handed to `modifydownloadpath` and
     `replacedownloadfile` in ResourceSpace's temporary folder is sent with
     the original's name and removed afterwards, also when the user breaks
     off the download, and through a share link and an offline job.
2. Cleaning and the check (AC3, AC4), as functions, without a download.
3. The setting and one original (AC1, AC2, AC4, AC6, AC8).
4. A collection (AC5).
5. The texts (AC7).

## References

- SPEC-003, SPEC-014, SPEC-021 (the plugin's checks), SPEC-007 (ExifTool's
  time limit), SPEC-022 (mark), SPEC-025 (unchanged downloads), SPEC-026
  (files to review, block, the collection's page, the setup page).
- ResourceSpace 11.0 r30336: `pages/download.php` (hook
  `modifydownloadpath`); `include/collections_functions.php` ::
  `process_collection_download()` (hook `replacedownloadfile`);
  `include/resource_functions.php` :: `stripMetadata()`;
  `delete_exif_tmpfile()`.
- Oracle: ExifTool 12.76 in the container (13.55 on the host gave the same
  results), `exiftool -a -G1 -s <file>`; the verifier bundled with the
  plugin; ImageMagick 6.9.12 `identify` for width, height and pages.
- Measured: `docs/measurements/2026-12-11-safe-downloads.md`, section 1
  (what each way of cleaning leaves) and section 2 (a replacement file must
  be in ResourceSpace's temporary folder, or it is not deleted).
- Reasoned, from the source, not run: ResourceSpace deletes a replacement
  file in its temporary folder after sending it; whether it does so when
  the user breaks off is measured in step 1.

## Design sketch

Illustrative, not binding.

- `include/clean.php`: `c2pa_check_clean_copy(string $original, string
  $extension): ?string`: the path of a checked copy, or null. ExifTool with
  the measurement's `fullest` arguments on a copy in ResourceSpace's
  temporary folder; then `c2pa_check_copy_passes()` for AC3; the copy is
  deleted before null is returned.
- `c2pa_check_parts(string $path, string $format): ?list<string>`: the
  kinds of parts of a JPEG, PNG, WebP or TIFF, read by the plugin; null when
  the structure cannot be read.
- `HookC2pa_checkAllModifydownloadpath()`: with *clean*, where *block*
  would block, the copy's path; null from cleaning: the block of SPEC-026.
- `HookC2pa_checkAllModifycollectiondownload()` and
  `HookC2pa_checkAllReplacedownloadfile()`: keep files to review in the
  four formats, replace them by their copy.

## Privacy

The copy is made to remove personal data, and is checked so that it holds
none the plugin can name or does not know. It exists only in
ResourceSpace's temporary folder during the download. Nothing is stored or
logged, except the setting.

What it cannot remove: personal data in the pixels (a face, a number plate,
a name on a sign). The setup page does not claim more than "without
metadata and without Content Credentials".

The copy loses its Content Credentials. Whoever receives it cannot see
where it came from; the text on the resource page says so.

## Open questions

All resolved by Maurice van Loon, 2026-12-12: as proposed.

1. **Instead of block, or next to it?** Proposed: a fourth choice of
   SPEC-026's setting, so an organisation chooses one of warn, block or
   clean. The other choice: an extra download option for everyone; that is
   out of scope here.
2. **Formats.** Proposed: JPEG, PNG, WebP, TIFF of one page; everything
   else to review blocked. A TIFF of several pages is blocked because the
   cleaning removes its second page.
3. **Not known.** Proposed: a file not yet checked, or whose findings
   cannot be read, is cleaned, not blocked: the check of the copy does not
   need the earlier findings. With block it stays blocked (SPEC-026).
4. **A collection.** Whether a copy passes is only known while the archive
   is made. Proposed: the page counts the files that will be cleaned copies
   and those left out for their format; a file whose copy then fails the
   check is left out without a word on that page, and the setup page says
   so. If step 1 shows that every file to review must be cleaned before
   the page is made, an amendment settles it.
5. **Slow files.** Proposed: SPEC-007's time limit for ExifTool applies;
   a file that takes longer is blocked. Step 1 measures whether that is
   often.
6. **Wording.** Proposed:

   | | English | Dutch |
   |---|---|---|
   | option | Clean | Opschonen |
   | resource page | This file is downloaded as a copy without personal data in its metadata and without Content Credentials. | Dit bestand wordt gedownload als kopie zonder persoonsgegevens in de metadata en zonder Content Credentials. |
   | collection page | Files downloaded as a copy without personal data in their metadata: %n. | Bestanden die worden gedownload als kopie zonder persoonsgegevens in de metadata: %n. |
   | setup page | With Clean, JPEG, PNG, WebP and TIFF files of one page are downloaded as a copy without metadata and without Content Credentials; other files are blocked, and so is a file whose copy does not pass the plugin's check. Personal data in the image itself stays. | Met Opschonen worden JPEG-, PNG-, WebP- en TIFF-bestanden van één pagina gedownload als kopie zonder metadata en zonder Content Credentials; andere bestanden worden geblokkeerd, net als een bestand waarvan de kopie de controle van de plugin niet doorstaat. Persoonsgegevens in de afbeelding zelf blijven staan. |

## Traceability

Filled when status becomes `implemented`. Every acceptance criterion maps to at
least one test; every source file maps back to this spec.

| Acceptance criterion | Test (file :: name / group) | Source (file/symbol) |
|----------------------|-----------------------------|----------------------|
| AC1 | `tests/unit/CleanDownloadTest.php` :: `ac1*`; `tests/unit/GuardTest.php` :: `ac1*`; `tests/integration/clean-download.sh` (AC1) | `include/guard.php` :: `c2pa_check_guard_mode()`; `include/levels.php` :: `c2pa_check_settings_to_save()`; `include/setup_page.php` :: `c2pa_check_render_profile()`; `languages/en.php`, `languages/nl.php` |
| AC2 | `tests/unit/CleanDownloadTest.php` :: `ac2*`; `tests/integration/clean-download.sh` (AC2) | `include/guard.php` :: `c2pa_check_guard_clean_download()`, `c2pa_check_guard_blocks()`; `hooks/all.php` :: `HookC2pa_checkAllModifydownloadpath()` |
| AC3 | `tests/unit/CleanCopyTest.php` :: `ac3*`; `tests/integration/clean-download.sh` (AC2) | `include/clean.php` :: `c2pa_check_clean_copy()`, `c2pa_check_copy_passes()`, `c2pa_check_tags_outside()`, `c2pa_check_parts_wrong()` |
| AC4 | `tests/unit/CleanCopyTest.php` :: `ac4*`, `theFormatsThatCanBeCleaned`; `tests/unit/CleanDownloadTest.php` :: `ac4*`; `tests/integration/clean-download.sh` (AC4) | `include/clean.php` :: `c2pa_check_clean_format()`, `c2pa_check_clean_copy()`; `hooks/all.php` :: `HookC2pa_checkAllModifydownloadpath()` |
| AC5 | `tests/unit/CleanDownloadTest.php` :: `ac5*`; `tests/integration/clean-download.sh` (AC5) | `include/guard.php` :: `c2pa_check_guard_collection_file()`, `c2pa_check_guard_copy()`, `c2pa_check_guard_filter()`, `c2pa_check_render_cleaned()`, `c2pa_check_guard_counts()`; `hooks/all.php` :: `HookC2pa_checkAllReplacedownloadfile()`, `HookC2pa_checkAllModifycollectiondownload()`, `HookC2pa_checkAllCollectiondownloadmessage()`, `HookC2pa_checkAllModifydownloadfile()`; `languages/en.php`, `languages/nl.php` |
| AC6 | `tests/integration/clean-download.sh` (AC6, after the collections of AC5), `tests/unit/CleanCopyTest.php` :: `ac4*`, `tests/unit/CleanDownloadTest.php` :: `ac5*` | `include/guard.php` :: `c2pa_check_guard_copy()`; `include/clean.php` :: `c2pa_check_clean_copy()` |
| AC7 | `tests/unit/CleanDownloadTest.php` :: `ac7*`; `tests/integration/clean-download.sh` (AC7) | `hooks/view.php` :: `HookC2pa_checkViewRenderbeforerecorddownload()`; `include/guard.php` :: `c2pa_check_render_guard_warning()`; `include/setup_page.php` :: `c2pa_check_render_profile()`; `languages/en.php`, `languages/nl.php` |
| AC8 | one original: `tests/integration/clean-download.sh` (AC8) | `include/guard.php` :: `c2pa_check_guard_state()` (SPEC-026) |

Step 1 (measurement) and step 2 (AC3 and AC4 as functions, without a
download) done 2026-12-12; step 3 (the setting and one original: AC1, AC2,
AC4, AC6, AC8), step 4 (a collection: AC5) and step 5 (the texts: AC7)
done 2026-12-13.
