# SPEC-014: Maker notes and embedded images in the file

| Field      | Value                                             |
|------------|---------------------------------------------------|
| Status     | implemented                                       |
| Author     | Maurice van Loon                                  |
| Approved   | Maurice van Loon, 2026-12-09                      |
| Supersedes | —                                                 |

> Lifecycle: `draft` → maintainer approves → `approved` → tests-first →
> `implemented` (Traceability filled). No implementation code while `draft`.
> Only the Traceability section of an `approved` spec may change without a new
> approval; everything else needs a proposed amendment.

## Problem

`PROPOSAL.md` section 4 lists, for version 1, privacy findings from maker
notes, trailing bytes and embedded thumbnails in the file. SPEC-003 reads a
fixed list of EXIF, XMP and IPTC tags and none of these. The real-world
measurement (`docs/measurements/2026-12-09-real-world-files.md`, finding 5)
saw them in two of six camera files, and this spec's own measurement
(2026-12-09, ExifTool 12.76 in the development image, the same corpus files
read from the verifier repository at `v0.13.0`, nothing of them kept) shows
what they look like to ExifTool:

| What | Seen in | How ExifTool 12.76 shows it (`-j -G0:1 -a`) |
|---|---|---|
| Maker note | Nikon | family-0 group `MakerNotes`, family-1 groups `Nikon` and `NikonCustom` (218 tags), including `MakerNotes:Nikon:SerialNumber` |
| Maker note in XMP | Pixel 10 | `XMP:XMP-GCamera:HdrPlusMakernote`, binary (ExifTool 13.55 names it `HDRPlusMakerNote`) |
| EXIF thumbnail | Lightroom, Pixel 10, Nikon, Truepic | `EXIF:IFD1:ThumbnailImage`, binary |
| Photoshop thumbnail | Lightroom | `Photoshop:PhotoshopThumbnail`, binary |
| Further images (MPF) | Nikon (two: VGA and full-HD previews), Pixel 10 (one: the Ultra HDR gain map) | `MPF:MPImage2:PreviewImage`, `MPF:MPImage2:MPImage2`, `MPF:MPImage3:MPImage3`, binary; `MPImageType` names each |
| Unknown bytes after the image | none of the six; a self-made test (29 bytes appended to fixture B) | **no tag**: only `exiftool -v` prints "Unknown trailer (29 bytes …)", and `-htmlDump` |

Why each matters:

- **A maker note** is the camera maker's own block of data. It often
  repeats the serial number (Nikon's does) and can hold owner names and
  more, in a format only the maker documents. ResourceSpace keeps it in
  the original; stripping on download (`stripMetadata()`,
  `-EXIF:all=`) removes it from the downloaded copy only.
- **An embedded image** (thumbnail, preview) can show the picture as it
  was before it was cropped or edited: the visible image no longer shows
  a face or a house number, the thumbnail still does.

The plugin cannot read either today: the ExifTool call in SPEC-003 uses
`-G1`, in which a maker note shows only as a maker's group name (`Nikon`,
`Canon`, `Sony`, … one per maker), not as a maker note.

## Scope

**In scope**

- **ExifTool call:** `-j -G0:1 -a -- <path>` instead of `-j -G1 -a`
  (SPEC-003, SPEC-007, SPEC-011 use the same function). With `-G0:1`
  ExifTool writes `family0:family1:Name`, or `family1:Name` when the two
  groups have the same name (measured: `EXIF:IFD0:Artist`, `IPTC:Credit`,
  `Photoshop:PhotoshopThumbnail`). The plugin reads the family-1 group and
  name from either form, so every existing rule keeps working; the
  family-0 group is used only to recognise a maker note.
- **A category `maker_note`:** present when any tag in family-0 group
  `MakerNotes` has a value (item `MakerNotes`), or
  `XMP-GCamera:HdrPlusMakernote` has one (name compared without regard to
  ASCII case; item `XMP-GCamera:HdrPlusMakernote`).
- **Serial numbers and owner names inside a maker note:** a tag in
  `MakerNotes` named `SerialNumber`, `InternalSerialNumber` or
  `LensSerialNumber` gives `device_serial`; `OwnerName` gives
  `person_name`. Items `MakerNotes:<name>`, whatever the maker. (ExifTool
  12.76 defines these names in the modules of 21, 8, 7 and 3 makers.)
- **A category `embedded_image`:** `IFD1:ThumbnailImage` (item
  `IFD1:ThumbnailImage`), `Photoshop:PhotoshopThumbnail` (item
  `Photoshop:PhotoshopThumbnail`), a `PreviewImage`, `ThumbnailImage`,
  `JpgFromRaw` or `OtherImage` in `MakerNotes` (item `MakerNotes:<name>`),
  and any image in an MPF group `MPImage<n>` with n ≥ 2 (item `MPF:image`,
  once). The first MPF image is the primary image itself.
- **Items stay fixed strings:** a maker's group name (`Nikon`), a value or
  a size from ExifTool's "(Binary data …)" text is never stored.
- **Rules version 3:** the privacy rows written under this spec record
  `rules_version` 3; SPEC-003 amendment 1's cron selection then checks
  older rows once more, unchanged.
- **Shown** as the other categories (panel for administrators, report,
  CSV, English and Dutch), with the wording below.
- **Fixture H:** made by `make-fixtures.sh` from the base image, with a
  self-made maker note in Canon's form (camera make `Canon`, a one-entry
  IFD holding a fictitious `SerialNumber`), an EXIF thumbnail and a
  Photoshop thumbnail made from the base image. ExifTool cannot create a
  maker note (measured: writing one through `MakerNoteUnknownText` with
  binary content leaves none), so the script writes the EXIF segment
  itself.

**Out of scope** (each needs its own spec before it may be built)

- **Unknown bytes after the image.** ExifTool 12.76 reports them only in
  its verbose output, not as a tag (measured). Finding them needs either
  parsing that text or reading the file's structure, both new readers.
  Kept as an open question.
- Reading inside a maker note beyond the four names above; decoding
  binary maker notes ExifTool does not decode.
- Comparing an embedded image with the visible image (whether it was
  cropped or edited).
- Embedded images inside the Content Credentials (claim and ingredient
  thumbnails): `PROPOSAL.md` lists them on the manifest side, for a later
  spec.
- Removing anything (version 1 is read-only).

## Behavior

- **AC1 — Existing rules unchanged** *(unit and integration)*
  - Given fixtures A to G
  - When they are scanned with `-G0:1`
  - Then each gives exactly the findings it gives now.

- **AC2 — A maker note** *(unit)*
  - Given ExifTool output with tags in family-0 `MakerNotes` (shaped as
    Nikon's: `MakerNotes:Nikon:MakerNoteVersion`,
    `MakerNotes:Nikon:SerialNumber`, fictitious values)
  - Then the findings are `maker_note` (file, `MakerNotes`) and
    `device_serial` (file, `MakerNotes:SerialNumber`), once each, also
    with two maker groups (`Nikon`, `NikonCustom`); a maker note whose
    tags are all empty gives nothing.

- **AC3 — A maker note in XMP** *(unit)*
  - `XMP:XMP-GCamera:HdrPlusMakernote` and
    `XMP:XMP-GCamera:HDRPlusMakerNote` each give `maker_note` (file,
    `XMP-GCamera:HdrPlusMakernote`).

- **AC4 — Embedded images** *(unit)*
  - Given output shaped as the measured files: an EXIF thumbnail, a
    Photoshop thumbnail, `MPF:MPImage2:PreviewImage`,
    `MPF:MPImage3:MPImage3`, and `MPF:MPImage1` tags
  - Then the findings are `embedded_image` (file) with items
    `IFD1:ThumbnailImage`, `Photoshop:PhotoshopThumbnail` and `MPF:image`
    (once); `MPImage1` alone gives nothing; the offset and length tags
    (`IFD1:ThumbnailOffset`, `MPImageLength`) give nothing.

- **AC5 — Fixture H** *(integration)*
  - When `H-maker-note.jpg` is uploaded through the API
  - Then its privacy row holds exactly `maker_note` (`MakerNotes`),
    `device_serial` (`MakerNotes:SerialNumber`), `embedded_image`
    (`IFD1:ThumbnailImage`, `Photoshop:PhotoshopThumbnail`), with
    `rules_version` 3, and none of its values; the panel lists both new
    categories for an administrator in English and Dutch and nothing for
    a user; the report and CSV count and name them.

- **AC6 — Odd output** *(unit; error path)*
  - Given keys with one part, four parts, an empty group or name, a
    family-0 `MakerNotes` with a non-string value, or "(Binary data …)"
    texts in tags not on the lists
  - Then nothing unexpected is found, no PHP warning, and the row is
    `done`.

- **AC7 — Rows from before** *(cron)*
  - Given a privacy row with `rules_version` 2
  - When cron runs
  - Then the resource is checked once more and gets version 3 (SPEC-003
    amendment 1, AC16, unchanged).

- **AC8 — Read-only, no values** *(integration)*
  - ExifTool is still run read-only; the stored original is unchanged;
    no maker name, value or image size reaches the database, the page or
    the log.

## References

- Measured: ExifTool 12.76 (development image), `exiftool -j -G1 -a` and
  `-j -G0:1 -a`, `-v3`, `-htmlDump`, on six corpus files read from the
  verifier repository (`tests/Fixtures/`, tag `v0.13.0`: Nikon, Pixel 10,
  Lightroom, Truepic, Amazon, Bing) and on fixtures A to G; nothing of the
  corpus is kept. ExifTool 13.55 (host) for writing tests.
- ExifTool 12.76 source: `Image/ExifTool.pm` (unknown JPEG trailer handled
  around line 8136, reported in verbose mode); tag names in the maker
  modules (`Canon.pm`, `Nikon.pm`, …).
- CIPA DC-007 (Multi-Picture Format) for `MPImageType`: not read; the
  types are as ExifTool names them.
- `PROPOSAL.md` section 4; SPEC-003 and its amendment 1; SPEC-007 (the
  time limit applies to the same call); SPEC-011.
- Oracle: `exiftool -j -G0:1 -a <file>` (12.76, in the container) on
  fixture H and the unit-test shapes.

## Design sketch

Illustrative only.

```php
// include/privacy.php
function c2pa_check_split_tag(string $key): ?array;   // [family0|null, family1, name]
function c2pa_check_file_findings(array $exiftoolJson): array; // existing rules + the new ones
const C2PA_CHECK_PRIVACY_RULES = 3;
```

## Privacy

Reads more of the file than before (maker notes, embedded images), but
stores only the plugin's fixed category and item names. A maker's group
name, the values inside a maker note, and the size of an image are not
stored. Shown to administrators only. Nothing is logged.

## Open questions

- **Wording** (resolved, approved as written by Maurice van Loon,
  2026-12-09):
  - `maker_note`: "Camera maker's data (may hold serial numbers or
    names)" / "Gegevens van de cameramaker (kan serienummers of namen
    bevatten)";
  - `embedded_image`: "Embedded image (may show the picture before it was
    cropped or edited)" / "Ingesloten afbeelding (kan de foto tonen van
    vóór bijsnijden of bewerken)".
- **The Ultra HDR gain map** (resolved: counted, Maurice van Loon,
  2026-12-09): Pixel 10's second MPF image is
  a gain map (`MPImageType` Undefined, `XMP-Container` semantic `GainMap`),
  a low-resolution brightness map of the same scene. Proposed: counted as
  an embedded image, like any MPF image after the first. Alternative:
  leave out images that `XMP-Container` marks as `GainMap`.
- **Unknown bytes after the image** (non-blocker): out of scope above.
  Two ways later: parse `exiftool -v` (fragile: free text) or a small
  structural JPEG reader of the plugin's own.
- **Fixture H** (non-blocker): if ExifTool does not decode the self-made
  maker note as `MakerNotes:Canon:SerialNumber`, step 1 stops and reports
  before building further.

## Traceability

Filled when status becomes `implemented`.

| Acceptance criterion | Test (file :: name / group) | Source (file/symbol) |
|----------------------|-----------------------------|----------------------|
| AC1 | `tests/unit/MakerNoteTest.php` :: `ac1ExiftoolIsCalledWithFamilyZeroAndOne`, `ac1EachFixtureGivesWhatTheGroupOneFormGives` (A to G), `ac1BothKeyFormsAreRead`; `tests/unit/PrivacyTest.php`, `tests/unit/PrivacyNamespaceTest.php` (real ExifTool on B, D, A, C, G); `tests/integration/privacy-on-upload.sh`, `tests/integration/privacy-metadata.sh` | `include/privacy.php` :: `c2pa_check_run_exiftool()` (`-j -G0:1 -a --`), `c2pa_check_split_tag()`, `c2pa_check_file_present()`, `c2pa_check_file_findings()` |
| AC2 | `tests/unit/MakerNoteTest.php` :: `ac2AMakerNoteAndItsSerialNumber`, `ac2TheOtherSerialNumbersAndTheOwnerName`, `ac2AnEmptyMakerNoteOrTheGroupOneFormGivesNothing` | `c2pa_check_file_rules()` (`MakerNotes`, `MakerNotes:<name>`), `c2pa_check_file_present()` |
| AC3 | `tests/unit/MakerNoteTest.php` :: `ac3TheGoogleMakerNoteInEitherSpelling` | `c2pa_check_file_present()` |
| AC4 | `tests/unit/MakerNoteTest.php` :: `ac4ThumbnailsAndFurtherImages`, `ac4TheFirstMpfImageAndTheOffsetsGiveNothing`, `ac4ImagesInAMakerNote` | `c2pa_check_file_rules()` (`embedded_image`), `c2pa_check_file_present()` (`MPF:image`) |
| AC5 | `tests/unit/MakerNoteTest.php` :: `ac5FixtureH`; `tests/integration/maker-note-upload.sh` (AC5: the row, the pages, the report and CSV); `tests/unit/MakerNoteDisplayTest.php` :: `ac5TheApprovedWording`, `ac5PanelListsBothAfterRightsInTheFile`, `ac5UsersWithoutPermissionASeeNothingOfIt`, `ac5ReportCountsListsAndNamesBoth`; `tests/integration/report.sh` (oracle) | `tests/fixtures/make-fixtures.sh` (H); `c2pa_check_scan_resource()`; `include/panel.php` :: `c2pa_check_render_privacy()`; `include/report.php` :: `C2PA_CHECK_REPORT_CATEGORIES`; `languages/en.php`, `languages/nl.php` |
| AC6 | `tests/unit/MakerNoteTest.php` :: `ac6OddKeysAndValuesGiveNothingAndNoWarning`, `ac6TheRowIsDoneAndHoldsNoValue` | `c2pa_check_split_tag()`, `c2pa_check_file_present()` |
| AC7 | `tests/integration/privacy-metadata.sh` (AC16: D at an older version gets the current one; 2 → 3 when built, 3 → 4 since SPEC-015); `tests/unit/MakerNoteTest.php` :: `ac7TheRulesAreAtLeastVersionThree`; `tests/unit/RulesRecheckTest.php` :: `ac16TheCronScanAsksForThemFifthWithTheCurrentRules` | `C2PA_CHECK_PRIVACY_RULES` = 3; `include/library_scan.php` :: `c2pa_check_scan_rules_outdated()` (unchanged) |
| AC8 | `tests/integration/maker-note-upload.sh` (AC8: database, pages, log, original); `tests/unit/PrivacyTest.php` :: `ac10ExiftoolIsRunReadOnly`; `tests/unit/MakerNoteDisplayTest.php` :: `ac5PanelListsBothAfterRightsInTheFile` | `c2pa_check_run_exiftool()` |

Step 1 (rules) and step 2 (panel, report, CSV) built 2026-12-09.
