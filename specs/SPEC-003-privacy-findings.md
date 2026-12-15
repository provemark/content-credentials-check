# SPEC-003: Report personal data in the file and in its Content Credentials

| Field      | Value                                             |
|------------|---------------------------------------------------|
| Status     | implemented                                       |
| Author     | Maurice van Loon                                  |
| Approved   | Maurice van Loon, 2026-12-08                      |
| Supersedes | —                                                 |

> Lifecycle: `draft` → maintainer approves → `approved` → tests-first →
> `implemented` (Traceability filled). No implementation code while `draft`.
> Only the Traceability section of an `approved` spec may change without a new
> approval; everything else needs a proposed amendment.

## Problem

`PROPOSAL.md` section 4 promises that the plugin reports privacy-sensitive
data in files and manifests. The measurements in
`docs/measurements/2026-12-08-four-consequences.md` show why both places
matter:

- ResourceSpace keeps the original byte for byte, so whatever the camera or
  editor wrote (GPS position, serial numbers, the photographer's name) is
  handed out with every download of the original.
- When ResourceSpace strips metadata on download (`stripMetadata()`,
  `-gps:all= -EXIF:all= -XMP:all= -IPTC:all=`), ExifTool 12.76 removes the
  EXIF, GPS, serial numbers and artist from the file **but keeps the C2PA
  manifest, including a `stds.exif` assertion with GPS and serial number**
  (and the credentials become invalid). An administrator who relies on
  stripping does not know this.

This spec reports **which kinds** of personal data a file carries and
**where** (file metadata, Content Credentials), to administrators only. It
stores no values and changes no file.

What the test material holds, measured on 2026-12-08 (ExifTool 12.76 in
the development image, `exiftool -j -G1 -a`; the verifier's
`VerificationReport::toArray()`):

| Fixture | File metadata | Content Credentials |
|---|---|---|
| A-plain | none of the tags below | no manifest |
| B-exif-personal | `GPS:GPSLatitude`, `GPS:GPSLongitude`, `ExifIFD:SerialNumber`, `ExifIFD:LensSerialNumber`, `IFD0:Artist` | no manifest |
| C-signed | none of the tags below | manifest with `c2pa.actions.v2` only |
| D-signed-personal | as B | active manifest with assertion `stds.exif` holding `exif:GPSLatitude`, `exif:GPSLongitude`, `exifEX:BodySerialNumber` |

ExifTool also decodes the manifest itself (groups `JUMBF`, `JSON`, `CBOR`,
`Jpeg2000`; D shows `JSON:ExifGPSLatitude`). Those groups are left out of
the file scan: the manifest is read from the verifier's report, which
knows which manifest and assertion a value is in.

## Scope

**In scope**

- In the SPEC-002 upload hook, after verification and only when the
  environment check is operational: scan the same stored original for the
  tags in the table below, with ExifTool, and the verifier's report of the
  same verification for the manifest keys below. No second verification.
- A plugin table `c2pa_check_privacy`, one row per resource, replaced on
  every upload:

  | Column | Meaning |
  |---|---|
  | `resource` | resource ref (primary key) |
  | `status` | `done` or `error` |
  | `findings` | JSON list of `{category, where, item}` (below); empty list when nothing is found |
  | `manifest_scanned` | 1 when the verifier's report was available, else 0 (`unsupported`, `error`) |
  | `error` | for `error` only: a fixed key (`exiftool_failed`, `file_missing`) |
  | `exiftool_version` | version that scanned the file |
  | `scanned_at` | time of the scan |

  `category` is one of the categories below; `where` is `file` or
  `manifest` (or `ingredient_manifest` for a manifest that is not the
  active one); `item` is the ExifTool tag or `<assertion>/<key>` from the
  tables below. All three come from the plugin's own fixed lists: **no
  string from the file is stored**, so no value, no manifest label, no
  name.

- Categories and what counts (first version; a tag counts when present
  with a non-empty value):

  | Category | File (ExifTool `-G1` tag) | Content Credentials (assertion / key) |
  |---|---|---|
  | `location` | `GPS:GPSLatitude`, `GPS:GPSLongitude`, `XMP-exif:GPSLatitude`, `XMP-exif:GPSLongitude` | `stds.exif` / `exif:GPSLatitude`, `exif:GPSLongitude` |
  | `device_serial` | `ExifIFD:SerialNumber`, `ExifIFD:LensSerialNumber`, `XMP-exifEX:SerialNumber`, `XMP-exifEX:LensSerialNumber`, `XMP-aux:SerialNumber`, `XMP-aux:LensSerialNumber` | `stds.exif` / `exifEX:BodySerialNumber`, `exifEX:LensSerialNumber`, `aux:SerialNumber`, `aux:LensSerialNumber` |
  | `person_name` | `IFD0:Artist`, `XMP-dc:Creator`, `IPTC:By-line`, `ExifIFD:OwnerName`, `XMP-exifEX:OwnerName`, `XMP-aux:OwnerName` | `stds.exif` / `tiff:Artist`, `dc:creator`, `exifEX:CameraOwnerName`; `stds.schema-org.CreativeWork` / `author` |
  | `contact` | `XMP-iptcCore:CreatorWorkEmail`, `XMP-iptcCore:CreatorWorkTelephone`, `XMP-iptcCore:CreatorAddress` | — |
  | `identity` | — | any assertion whose label starts with `cawg.identity` |

- Shown in the SPEC-004 panel, **to administrators only** (permission
  `a`): one line per category found, saying where ("in the file
  metadata", "in the Content Credentials"), and, when a category is in
  the Content Credentials, the sentence: "Removing metadata on download
  does not remove this: it is part of the Content Credentials, and
  removing it there breaks them." Users without `a` see nothing of it.
- English language strings.

**Out of scope** (each needs its own spec before it may be built)

- Removing or changing anything (version 1 is read-only).
- Storing or showing values (where exactly the photo was taken, which
  serial number); the administrator can open the file for that.
- What ResourceSpace copied from the file into its own fields
  (`resource.geo_lat`, `geo_long`, mapped metadata fields).
- The signer's certificate name, claim generator, titles, thumbnails,
  faces in the image, text in the image.
- Scanning resources uploaded before activation; alternative files;
  previews; reports across resources; search filters.

## Behavior

- **AC1 — File metadata**
  - Given the plugin is active and operational
  - When `B-exif-personal.jpg` is uploaded through the API
  - Then its `c2pa_check_privacy` row has `status` `done`,
    `manifest_scanned` 0, and `findings` exactly: `location` (file,
    `GPS:GPSLatitude`), `location` (file, `GPS:GPSLongitude`),
    `device_serial` (file, `ExifIFD:SerialNumber`), `device_serial` (file,
    `ExifIFD:LensSerialNumber`), `person_name` (file, `IFD0:Artist`).

- **AC2 — File and Content Credentials**
  - When `D-signed-personal.jpg` is uploaded
  - Then `manifest_scanned` is 1 and `findings` holds the five file
    findings of AC1 plus `location` (manifest, `stds.exif/exif:GPSLatitude`),
    `location` (manifest, `stds.exif/exif:GPSLongitude`) and
    `device_serial` (manifest, `stds.exif/exifEX:BodySerialNumber`); none
    from the `JUMBF`, `JSON`, `CBOR` or `Jpeg2000` groups.

- **AC3 — Nothing to report**
  - When `A-plain.jpg` or `C-signed.jpg` is uploaded
  - Then `status` is `done` and `findings` is an empty list.

- **AC4 — No values stored**
  - For the rows of AC1 and AC2
  - Then no column contains any of the fictitious values (`TEST-BODY-0001`,
    `TEST-LENS-0001`, `Test Person`, `52,24.0N`, `52.4`, `3,36.0E`, `3.6`,
    `TestMake`, `TestModel`) nor the manifest label.

- **AC5 — Replaced**
  - Given resource R has a row for `D-signed-personal.jpg`
  - When its file is replaced with `A-plain.jpg`
  - Then R has one row, with an empty findings list.

- **AC6 — ExifTool fails** *(error path)*
  - Given ExifTool exits non-zero or prints something that is not the
    expected JSON (unit test: injected)
  - Then the row has `status` `error`, `error` `exiftool_failed`, no
    findings; the SPEC-002 verdict is stored as usual; the upload
    succeeds; nothing is logged or shown on the page.

- **AC7 — Manifest not available** *(error path)*
  - Given the verification ended as `unsupported` or `error`
  - Then the file is still scanned and `manifest_scanned` is 0.

- **AC8 — Hostile metadata** *(error path)*
  - Given a file whose metadata holds `<script>`, quotes and very long
    strings in the scanned tags (unit test, and a fixture made by the
    test)
  - Then the stored row holds only the fixed strings, and the panel shows
    no part of those values.

- **AC9 — Panel, administrator only**
  - Given D has been uploaded
  - When an administrator opens its resource page
  - Then the panel lists `location`, `device_serial` and `person_name`
    with their places and the sentence about the Content Credentials;
    for B the list has no such sentence.
  - When a user without permission `a` opens the same page
  - Then none of it is in the HTML.

- **AC10 — Not operational, read-only**
  - Given the environment check is not operational: no scan, no row.
  - For AC1 to AC5: the stored original is byte-identical, ExifTool is
    run read-only (no `-o`, no tag assignment, no `-overwrite_original`),
    and the only tables the plugin writes are `c2pa_check_verification`
    and `c2pa_check_privacy`.
  - Extended by SPEC-001 amendment 2: the plugin also deletes its own
    rows when a resource is removed from the database.

## References

- Measurements: `docs/measurements/2026-12-08-four-consequences.md`
  (stripping keeps `stds.exif`).
- ResourceSpace: release 11.0 r30336; `include/image_processing.php`
  `upload_file()` (hook `uploadfilesuccess`); `get_utility_path('exiftool')`
  (returns an escaped command); `stripMetadata()` (line 4306).
- ExifTool 12.76: tag names confirmed with `exiftool -listw -<group>:all`
  for `XMP-exifEX`, `XMP-aux`, `XMP-iptcCore`, `XMP-dc`, `IPTC`, and by
  reading fixture B (`IFD0`, `ExifIFD`, `GPS`).
- C2PA Technical Specification 2.4: `stds.exif` and
  `stds.schema-org.CreativeWork` assertions; CAWG Identity Assertion
  (`cawg.identity`).
- Verifier v0.12.1: `VerificationReport::toArray()['manifests']`,
  `active_manifest`.
- Oracle: `exiftool -j -G1 -a` and `bin/c2pa-verify` on the same file
  (table above); the database row; `sha256sum` of the stored original.

## Design sketch

Illustrative only — not binding.

```
plugin/c2pa_check/
  dbstruct/table_c2pa_check_privacy.txt
  include/privacy.php    # c2pa_check_file_findings(array $exiftoolJson): list<Finding>
                         # c2pa_check_manifest_findings(array $reportArray): list<Finding>
                         # c2pa_check_scan_resource(...)  dependencies injected, as SPEC-002
```

The SPEC-002 adapter (`c2pa_check_verify_stream()`) also returns the
manifest findings from the report it already has, so the file is verified
once. ExifTool runs as `<escaped command> -j -G1 -a -- <escapeshellarg(path)>`.

## Privacy

Reads the stored original and the manifest; stores only categories,
places and the plugin's own tag names. No values, no labels, no names
from the file. Shown to administrators only. Nothing is logged.

## Open questions

- **Wording** (answered): the category names and the sentence about the
  Content Credentials are approved as written (Maurice van Loon,
  2026-12-08).
- **Copyright notices** (non-blocker): `IFD0:Copyright` and
  `XMP-dc:Rights` often hold a person's name, but are meant to be
  public. Not counted in the first version.
- **Signer name** (non-blocker): the signing certificate can name a
  person. It is public by design of C2PA; not reported in the first
  version.
- **Non-administrators** (non-blocker): a short "this file contains
  personal data" for every user could help; left out for now.

## Traceability

Filled when status becomes `implemented`. Every acceptance criterion maps to
at least one test; every source file maps back to this spec.

| Acceptance criterion | Test (file :: name / group) | Source (file/symbol) |
|---|---|---|
| AC1 | `tests/integration/privacy-on-upload.sh` (AC1); `tests/unit/PrivacyTest.php` :: `ac1FileFindingsOfB`, `ac1RowForB` | `include/privacy.php` :: `c2pa_check_file_rules()`, `c2pa_check_file_findings()`, `c2pa_check_run_exiftool()`, `c2pa_check_scan_resource()`; `include/upload_hook.php` :: `c2pa_check_upload_hook()`; `dbstruct/table_c2pa_check_privacy.txt` |
| AC2 | `tests/integration/privacy-on-upload.sh` (AC2); `tests/unit/PrivacyTest.php` :: `ac2FileFindingsOfDIgnoreTheDecodedManifestGroups`, `ac2ManifestFindingsOfD`, `ac2RowForDHoldsFileThenManifestFindings`; `tests/unit/VerificationTest.php` :: `spec003AdapterGivesTheManifestFindingsOfD`; `tests/unit/UploadHookTest.php` :: `writesTheVerdictThenThePrivacyRow` | `include/privacy.php` :: `c2pa_check_manifest_rules()`, `c2pa_check_manifest_findings()`; `include/verification.php` :: `c2pa_check_verify_stream()`, `c2pa_check_verify_resource()` |
| AC3 | `tests/integration/privacy-on-upload.sh` (AC3); `tests/unit/PrivacyTest.php` :: `ac3NothingInAAndC`, `ac3NoManifestFindingsInC`, `ac3RowWithNothingFoundHasAnEmptyList` | `include/privacy.php` |
| AC4 | `tests/integration/privacy-on-upload.sh` (AC4); `tests/unit/PrivacyTest.php` :: `ac4NoValueIsStored` | `include/privacy.php` |
| AC5 | `tests/integration/privacy-on-upload.sh` (AC5) | `include/upload_hook.php` :: `c2pa_check_store_privacy_row()` (`REPLACE INTO`) |
| AC6 | `tests/unit/PrivacyTest.php` :: `ac6ExiftoolFailureIsAnError`, `ac6ExiftoolThrowingIsAnError`, `exiftoolFailureOrNonJsonIsNull`, `missingFileIsAnError`; `tests/unit/UploadHookTest.php` :: `aFailingExiftoolStillStoresTheVerdict`, `aFailedVerdictWriteStillScans` | `c2pa_check_scan_resource()`, `c2pa_check_run_exiftool()`; `include/upload_hook.php` :: `c2pa_check_upload_hook()` |
| AC7 | `tests/integration/privacy-on-upload.sh` (AC7); `tests/unit/PrivacyTest.php` :: `ac7ManifestNotAvailableStillScansTheFile`; `tests/unit/VerificationTest.php` :: `spec003ReturnsNullForUnsupportedErrorAndNotOperational` | `include/upload_hook.php` :: `c2pa_check_upload_hook()`; `c2pa_check_verify_resource()` |
| AC8 | `tests/unit/PrivacyTest.php` :: `ac8HostileValuesAreNeverStored`, `unexpectedExiftoolShapesGiveNoFindingsAndNoWarnings`, `unexpectedReportShapesGiveNoFindingsAndNoWarnings`; `tests/unit/PanelPrivacyTest.php` :: `ac8UnknownOrHostileEntriesAreNotShown`, `aBrokenRowShowsTheErrorSentenceWithoutWarnings` | `include/privacy.php`; `include/panel.php` :: `c2pa_check_render_privacy()` |
| AC9 | `tests/integration/privacy-on-upload.sh` (AC9); `tests/unit/PanelPrivacyTest.php` :: `ac9DListsThreeCategoriesWithTheirPlacesAndTheWarning`, `ac9BHasNoWarning`, `ac9IngredientManifestHasItsOwnPlaceAndTheWarning`, `ac9NonAdministratorSeesNothingOfIt`; `tests/unit/ViewHookTest.php` :: `spec003AdministratorGetsThePrivacyPart`, `spec003UserGetsNoPrivacyPartAndNoPrivacyQuery` | `include/panel.php` :: `c2pa_check_render_panel()`, `c2pa_check_render_privacy()`; `hooks/view.php`; `languages/en.php`; `css/style.css` |
| AC10 | `tests/integration/privacy-on-upload.sh` (AC10, per upload); `tests/unit/PrivacyTest.php` :: `ac10NotOperationalDoesNothing`, `ac10ExiftoolIsRunReadOnly`; `tests/unit/UploadHookTest.php` :: `ac10ThePluginsOnlyDatabaseWriteIsItsOwnTable` | `include/privacy.php` :: `c2pa_check_run_exiftool()` (`-j -G1 -a --`; `-j -G0:1 -a --` since SPEC-014); `c2pa_check_store_row()`, `c2pa_check_store_privacy_row()` |

Unit tests are in group `SPEC-003`. Source paths are below `plugin/c2pa_check/`.

Notes from implementation:

- `manifest_scanned`: the scope says "1 when the verifier's report was
  available", AC1 says 0 for B, which has a report but no manifest. AC1 is
  followed: 1 means a manifest was read. Reported to Maurice.
- The stored ExifTool version is taken as text from the SPEC-001
  environment check; ExifTool's JSON gives it as a number (13.10 would
  become 13.1).
- ExifTool names the decoded manifest key differently by version (12.76
  `JSON:ExifGPSLatitude`, 13.55 `JSON:Exif_GPSLatitude`), which supports
  reading the manifest from the verifier's report instead.
- An ExifTool failure stores `findings` NULL, so "not scanned" differs
  from "nothing found" (`[]`).
- The panel shows categories and places only, not the stored items. Labels
  for the categories ("GPS location", "Camera or lens serial number",
  "Name of a person", "Contact details", "Identity assertion"), the place
  "in the Content Credentials of an ingredient", a heading, a note and
  sentences for "nothing found" and "could not be checked" were added to
  `languages/en.php`; the approved warning sentence is used as written.
- The warning's padding needed a two-class selector to outweigh
  ResourceSpace's `.RecordPanel p { padding: 0 }` (seen in the browser).
- The integration test was seen red with `hooks/all.php` removed (18
  checks failed) and, for AC9, with `hooks/view.php` removed (9 checks).

## Amendment 1 — metadata assertions read by namespace, and rights and credit

| Field    | Value                         |
|----------|-------------------------------|
| Status   | implemented                   |
| Proposed | 2026-12-09                    |
| Approved | Maurice van Loon, 2026-12-09  |

When approved, the rules below extend the scope tables, the categories
and AC9, and add AC11 to AC17. The text above stays as the record of what
was approved and built.

### Problem

Measured on 34 real-world files
(`docs/measurements/2026-12-09-real-world-files.md`, findings 2 to 4), and
read in the specifications:

- **Prefixes are not namespaces.** The rules match the literal key
  `exif:GPSLatitude`. Truepic's camera files write `EXIF:GPSLatitude`,
  with `@context` binding `EXIF` to `http://ns.adobe.com/EXIF/1.0/`
  (upper case, unlike the XMP namespace `http://ns.adobe.com/exif/1.0/`
  that Nikon's file binds). The plugin found no GPS in the credentials of
  those files, which carry it. C2PA identifies each schema by its
  namespace URI and leaves the prefix to `@context` (2.2 Appendix B,
  Table 16; 2.5 §16.6.8.2).
- **The plugin reads only deprecated assertions.** `stds.exif`, `stds.iptc`
  and `stds.schema-org` are deprecated since C2PA 1.4 (2.2 Appendix C.1,
  Table 19): a writer shall not write them, a validator should still read
  them (§5.1). Their successors are metadata assertions, labelled
  `c2pa.metadata`, `cawg.metadata` or `<entity>.metadata` (2.5
  §16.6.8.2). `c2pa.metadata` may carry GPS and the body and lens serial
  numbers (2.2 Appendix B.2.4, B.2.5); `cawg.metadata` may carry anything
  (CAWG Metadata Assertion 1.1, §3). Photoshop 2026 writes `dc:creator` in
  `cawg.metadata` (finding 4). None of these is read now.
- **Rights and credit.** Lightroom's file metadata holds
  `IFD0:Copyright`, `IPTC:CopyrightNotice`, `IPTC:Credit`, `XMP-dc:Rights`,
  `XMP-photoshop:Credit` and `XMP-iptcCore:CreatorWorkURL`; Nikon's
  credentials hold `dc:rights` and, in `stds.schema-org.CreativeWork`,
  `CopyrightHolder` (so capitalised) and `copyrightNotice` (finding 3).
  These usually name the photographer. The open question "Copyright
  notices" above left them out of the first version because they are
  meant to be public. The measurement shows they travel with every
  download of the original, including in the credentials, where stripping
  leaves them.

### Changes

1. **Which assertions.** The manifest scan reads `stds.exif`,
   `stds.schema-org.CreativeWork` (as now) and every assertion whose
   label, without its instance suffix, ends in `.metadata` or
   `.metadata.ingredient`.
2. **Keys by namespace.** In `stds.exif` and the metadata assertions, a
   key `prefix:name` counts when `@context` is a map, binds `prefix` to a
   namespace URI in the table below, and `name` is listed for it. URI and
   name are compared without regard to ASCII case (Truepic's
   `http://ns.adobe.com/EXIF/1.0/`). When `@context` is not a map or does
   not bind the prefix, the key is compared literally with the plugin's
   own names, as now: existing findings do not change.

   | Plugin prefix | Namespace URIs accepted | Names → category |
   |---|---|---|
   | `exif` | `http://ns.adobe.com/exif/1.0/` | `GPSLatitude`, `GPSLongitude` → `location` |
   | `exifEX` | `http://cipa.jp/exif/1.0/`, `http://cipa.jp/exif/1.0/exifEX`, `http://cipa.jp/exif/2.32/` | `BodySerialNumber`, `LensSerialNumber` → `device_serial`; `CameraOwnerName` → `person_name` |
   | `aux` | `http://ns.adobe.com/exif/1.0/aux/` | `SerialNumber`, `LensSerialNumber` → `device_serial` |
   | `tiff` | `http://ns.adobe.com/tiff/1.0/` | `Artist` → `person_name` |
   | `dc` | `http://purl.org/dc/elements/1.1/` | `creator` → `person_name`; `rights` → `rights` |
   | `photoshop` | `http://ns.adobe.com/photoshop/1.0/` | `Credit` → `rights` |
   | `Iptc4xmpCore` | `http://iptc.org/std/Iptc4xmpCore/1.0/xmlns/` | `CreatorContactInfo` → `contact` |

3. **`stds.schema-org.CreativeWork`.** Keys `author` (`person_name`, as
   now), `copyrightHolder` and `copyrightNotice` (`rights`), compared
   without regard to ASCII case (Nikon's `CopyrightHolder`).
4. **A new category `rights`** ("rights or credit holder, often a
   person's name"). File tags: `IFD0:Copyright`, `IPTC:CopyrightNotice`,
   `IPTC:Credit`, `XMP-dc:Rights`, `XMP-photoshop:Credit`. And for
   `contact`, the file tag `XMP-iptcCore:CreatorWorkURL`.
5. **Items stay fixed strings.** `item` is the plugin's assertion name and
   its own prefix and name: `stds.exif`, `c2pa.metadata`, `cawg.metadata`,
   or `entity.metadata` for any other metadata assertion, then
   `/<plugin prefix>:<name>`. Truepic's `EXIF:GPSLatitude` is stored as
   `stds.exif/exif:GPSLatitude`; an entity label such as
   `com.example.metadata` is not stored. Duplicates are dropped as now.
6. **Rules version.** `c2pa_check_privacy` gains `rules_version`
   (integer; NULL for rows from before, read as 1); this amendment is
   version 2. Cron checks a resource whose privacy row has an older rules
   version once more (the whole check: the manifest findings come from the
   verification), after the selections of SPEC-006, SPEC-009, SPEC-011
   and SPEC-013, within the same budget, lowest `ref` first.
7. **Shown** as the other categories: a panel line for administrators,
   a row in the report's personal-data table, the CSV places, in English
   and Dutch.

### Acceptance criteria, added or changed

- **AC11 — Keys by namespace** *(unit)*
  - Given a `stds.exif` assertion shaped as Truepic's (prefix `EXIF`
    bound to `http://ns.adobe.com/EXIF/1.0/`, keys `EXIF:GPSLatitude`,
    `EXIF:GPSLongitude`; fictitious values), and one with the prefix `ex`
    bound to `http://ns.adobe.com/exif/1.0/`
  - Then each gives `location` (manifest, `stds.exif/exif:GPSLatitude`)
    and (…`/exif:GPSLongitude`); a key whose prefix is bound to another
    URI, and a name not in the table, give nothing.
- **AC12 — Metadata assertions** *(unit)*
  - Given `c2pa.metadata`, `cawg.metadata`, `com.example.metadata`,
    `c2pa.metadata.ingredient` and a `__1` instance, each with the keys of
    the table
  - Then the findings carry the items of change 5; no label or string
    from the assertion is stored; an assertion named `c2pa.metadatax` or
    `metadata` is not read.
- **AC13 — Rights and credit** *(unit)*
  - The file tags of change 4 give `rights` (or `contact`, for
    `CreatorWorkURL`); `dc:rights`, `photoshop:Credit`, `copyrightHolder`
    in any case and `copyrightNotice` give `rights` in the manifest.
- **AC14 — Unchanged where nothing is bound** *(unit and integration)*
  - Fixtures A to E give exactly the findings they give now; `@context`
    as a string, a list or missing falls back to the literal keys.
- **AC15 — A new fixture** *(integration)*
  - Given `G-signed-metadata.jpg`, made by `make-fixtures.sh` with the
    test certificate: file tags `IFD0:Copyright`, `IPTC:Credit`,
    `XMP-dc:Rights`; `stds.exif` with Truepic's upper-case prefix and URI
    (GPS); `c2pa.metadata` with GPS and a body serial number under the
    prefixes `ex` and `exx`; `cawg.metadata` with `dc:creator`, `dc:rights`
    and `photoshop:Credit`; `stds.schema-org.CreativeWork` with
    `CopyrightHolder`; only fictitious values
  - When it is uploaded through the API
  - Then its privacy row holds exactly the findings these give, with
    `rules_version` 2, and none of its values.
- **AC16 — Rows from before** *(cron)*
  - Given a privacy row with `rules_version` NULL
  - When cron runs
  - Then the resource is checked once more, its row gets `rules_version`
    2, and the next run leaves it alone.
- **AC17 — Shown** *(unit and integration)*
  - For G, an administrator's panel lists `rights` with its places, in
    English and Dutch; the report counts it and the CSV names it; users
    without permission `a` see none of it (as AC9).

AC4 and AC8 apply to G: no value, and no prefix or label from the file, is
stored or shown.

### References

- Measurement: `docs/measurements/2026-12-09-real-world-files.md`,
  findings 2 to 4; the `@context` of Truepic's and Nikon's `stds.exif` read
  from the recorded `c2patool` 0.29.0 reports in the verifier repository
  (`tests/Fixtures/c2patool/0.29.0/public-testfiles/`, tag `v0.13.0`).
- C2PA Technical Specification 2.2: §5.1 (deprecated constructs are still
  read), Appendix B (Table 16 namespaces; B.2.4 Exif with the GPS fields;
  B.2.5 ExifEx with the serial numbers), Appendix C.1 Table 19
  (`stds.exif`, `stds.iptc`, `stds.schema-org` deprecated from 1.4).
- C2PA Technical Specification 2.5: §16.6.8.1 to §16.6.8.3 (metadata
  assertion labels, JSON-LD, `@context` required).
- CAWG Metadata Assertion 1.1 (ratified 16 May 2025), §3: label
  `cawg.metadata`, the `c2pa.metadata` field restrictions do not apply.
- ExifTool 12.76: the file tags of change 4 as shown in Lightroom's file.

### Open questions

- **Namespace URIs** (blocker until checked): the `exifEX` URIs are taken
  from the files (`2.32`), C2PA 2.2 Table 16 (`1.0/exifEX`) and CIPA
  DC-010 (`1.0/`, not yet read at the source); the `Iptc4xmpCore` URI from
  the IPTC Photo Metadata Standard, not yet read at the source. Both are
  checked before implementation, and the table corrected if needed.
- **C2PA 2.5 Appendix C** (non-blocker): the field lists of 2.5 could not
  be read; 2.2's are used. They decide only what a writer may put in
  `c2pa.metadata`, not what the plugin reads.
- **More fields** (non-blocker): `Iptc4xmpExt:PersonInImage` (names of
  people in the image, in CAWG's example), `xmpRights:Owner`, and places
  by name (`Iptc4xmpExt:LocationCreated`, `photoshop:City`) are personal
  data too. They are not in this amendment; each could be added the same
  way.
- **Wording of `rights`** (resolved): "Rights or credit holder (often a
  person's name)" and "Rechthebbende of naamsvermelding (vaak een
  persoonsnaam)", approved as written (Maurice van Loon, 2026-12-09).
- Unchanged: maker notes and embedded images (finding 5) stay with the
  open version-1 items; vendor assertions such as Truepic's odometry are
  not read.

Amendment 1:

| Criterion | Tests | Implementation |
|---|---|---|
| AC11 | `tests/unit/PrivacyNamespaceTest.php` :: `ac11*` (3 tests and the 12 rows of the namespace table) | `include/privacy.php` :: `c2pa_check_manifest_namespaces()`, `c2pa_check_manifest_keys()`, `c2pa_check_namespaced_keys()` |
| AC12 | `tests/unit/PrivacyNamespaceTest.php` :: `ac12*` (labels, no string stored, odd shapes) | `include/privacy.php` :: `c2pa_check_assertion_group()`, `c2pa_check_manifest_findings()` |
| AC13 | `tests/unit/PrivacyNamespaceTest.php` :: `ac13*` | `include/privacy.php` :: `c2pa_check_file_rules()` (`rights`, `CreatorWorkURL`), `c2pa_check_creative_work_keys()` |
| AC14 | `tests/unit/PrivacyNamespaceTest.php` :: `ac14*`; `tests/unit/PrivacyTest.php` (unchanged findings for A to E); `tests/integration/privacy-metadata.sh` :: "AC14 …" (D) | `include/privacy.php` :: `c2pa_check_namespaced_keys()` (literal fallback) |
| AC15 | `tests/unit/PrivacyNamespaceTest.php` :: `ac15*` (G through the real ExifTool and verifier; the rules version on every row; a file re-scan does not take over findings of older rules); `tests/integration/privacy-metadata.sh` :: "AC15 …" | `tests/fixtures/make-fixtures.sh` (G); `include/privacy.php` :: `C2PA_CHECK_PRIVACY_RULES`, `c2pa_check_scan_resource()`, `c2pa_check_rescan_file()`; `include/upload_hook.php`; `dbstruct/table_c2pa_check_privacy.txt` |
| AC16 | `tests/unit/RulesRecheckTest.php` :: `ac16*` (the query, a failing query, the fifth selection with and without ExifTool, the whole check); `tests/integration/privacy-metadata.sh` :: "AC16 …" (rows with NULL and 1 checked once, then left alone) | `include/library_scan.php` :: `c2pa_check_scan_rules_outdated()`, `c2pa_check_cron_checks()`, `c2pa_check_cron_scan()` |
| AC17 | `tests/unit/RightsDisplayTest.php` :: `ac17*` (the approved wording, panel order and places in English and Dutch, no warning for the file only, users without `a`, report counts, list and CSV); `tests/integration/privacy-metadata.sh` :: "AC17 …" (G's page in English and Dutch, a user's page, the report and CSV); `tests/integration/report.sh` (its oracle knows `rights`) | `include/panel.php` :: `c2pa_check_render_privacy()`; `include/report.php` (`C2PA_CHECK_REPORT_CATEGORIES`); `languages/en.php`, `languages/nl.php` (`c2pa_check_category_rights`) |

Notes from implementation (amendment 1, step 1):

- The blocking open question on namespace URIs is resolved: the seven
  URIs of the table are those of ExifTool 12.76
  (`Image/ExifTool/XMP.pm`, `%nsURI`, lines 110 to 151), and the IPTC Core
  URI is that of the IPTC Photo Metadata Standard 2025.1, section 6. The
  two further `exifEX` URIs come from the files (`2.32`) and C2PA 2.2
  Table 16 (`1.0/exifEX`). The table is unchanged.
- A prefix bound in `@context` to something that is not a URI string is
  bound: its keys are not compared literally either.
- SPEC-011's file-only re-scan keeps the stored manifest findings. It now
  takes them over only when the stored row has the current rules version;
  otherwise it runs the whole check, so findings of older rules are never
  stored with version 2.
- ResourceSpace added `rules_version` to an existing table on the first
  write that names it (measured: `privacy-metadata.sh` drops it first).
- Red first: 22 of 25 new tests failed. Existing tests changed for the new
  column: `PrivacyTest.php` (the stored row), `UploadHookTest.php` (eight
  columns), `ExiftoolRecheckTest.php` (stored rows of the current rules).
- `make-fixtures.sh` regenerated every signed fixture and certificate.
- Mutations: twelve, eleven caught at once; "literal comparison also when
  the prefix is bound" survived until a test for a non-URI binding was
  added.

Notes from implementation (amendment 1, step 2):

- Red first: 5 of 5 new tests failed. `rights` sits between `contact` and
  `identity` in the panel and the report. The oracle of
  `tests/integration/report.sh` got the new category.
- Mutations, each caught: the panel without `rights`; `rights` before
  `contact`; the report without `rights`; the Dutch text untranslated.
- README: the category list and the metadata assertions.

Notes from implementation (amendment 1, step 3):

- Red first: all 5 new tests failed. The cron's query counts in
  `RecheckTest.php`, `ExiftoolRecheckTest.php` and `ExpiredRecheckTest.php`
  now include the fifth selection.
- Mutations, each caught by the unit tests: rows from before (NULL) not
  selected; rows of the current rules selected again (also caught by the
  integration test); no fifth selection; the file-only re-scan instead of
  the whole check.
- The integration test runs cron once first to settle what earlier tests
  left; on a development library larger than one run's budget, G might
  not be reached in the run that is measured.

## Amendment 2 — who may, by permission

| Field    | Value                         |
|----------|-------------------------------|
| Status   | approved                      |
| Proposed | 2026-12-15                    |
| Approved | Maurice van Loon, 2026-12-15, with SPEC-034 |

Where this spec says "administrators" or "permission `a`", the table in
SPEC-034 holds.

### Changes

AC9 and the scope: the panel's part on personal data is shown to who may read
(`c2pa_report`, `c2pa_review` or `a`); for anyone else there is still no query
and no line. Who may only read or review gets the note "Shown only to those
with permission for it. Kinds of data and where they are; no values." instead
of the one that names administrators.

### Open questions

- None.
