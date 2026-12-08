# SPEC-003: Report personal data in the file and in its Content Credentials

| Field      | Value                                             |
|------------|---------------------------------------------------|
| Status     | draft                                             |
| Author     | Maurice van Loon                                  |
| Approved   | —                                                 |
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

- **Wording** (blocker for approval): the category names and the
  sentence about the Content Credentials are what administrators will
  read; please check them.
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
|----------------------|-----------------------------|----------------------|
| AC1                  | —                           | —                    |
| AC2                  | —                           | —                    |
| AC3                  | —                           | —                    |
| AC4                  | —                           | —                    |
| AC5                  | —                           | —                    |
| AC6                  | —                           | —                    |
| AC7                  | —                           | —                    |
| AC8                  | —                           | —                    |
| AC9                  | —                           | —                    |
| AC10                 | —                           | —                    |
