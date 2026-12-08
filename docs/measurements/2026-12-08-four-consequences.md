# What ResourceSpace does to files with Content Credentials

**Date:** 2026-12-08. **Question:** do the four consequences in `PROPOSAL.md`
section 3 hold? **Answer:** three hold as written; the first holds only under
conditions that are not the defaults, and "strip existing metadata" does
nothing on its own with the default settings.

## Environment

| Component | Version |
|---|---|
| ResourceSpace | release 11.0, SVN r30336 (`docker/`), fresh install via `docker/install.sh --reset` |
| ExifTool in the container (does the writing and stripping) | 12.76 |
| ImageMagick in the container (makes the previews) | 6.9.12-98 Q16 |
| Inspection | c2patool 0.29.0, provemark/c2pa-verifier v0.12.1, ExifTool 13.55 |
| Fixtures | `tests/fixtures/` (A plain, B EXIF only, C signed, D signed with EXIF in file and manifest) |

## Method

`tests/measurements/consequences.sh` (reproduce with
`C2PA_VERIFY="php <verifier>/bin/c2pa-verify" tests/measurements/consequences.sh <dir>`,
summarise with `tests/measurements/summarise.py <dir>`):

1. Uploads the four fixtures through the API (`upload_multipart`, which calls
   `upload_file()` like the web upload) with default settings.
2. Reads `geo_lat`/`geo_long` from the `resource` table.
3. Copies every file of resources C and D out of the filestore.
4. Downloads the originals of B, C and D through `pages/download.php` as the
   administrator, under the configurations below, and compares each download
   with the fixture: bytes (sha256), c2patool, the verifier, ExifTool groups.
5. Changes the title of B, C and D through the API (`update_field`, field 8,
   mapped to `IPTC:ObjectName,XMP:title`) and downloads again; then makes
   the title field writable (`read_only = 0`, the "Read-only metadata field"
   switch in field setup) and downloads again.

Configuration changes are temporary lines in `include/config.php`; the
script restores the file and the field flag on exit.

## Results

"Valid" below means valid apart from `signingCredential.untrusted`, which is
expected for the test CA.

### Consequence 1 — writing metadata on download: holds, but not by default

| Scenario | Configuration | B | C | D |
|---|---|---|---|---|
| M0 | defaults | identical | identical, Valid | identical, Valid |
| M1 | `$exiftool_write_option = true` | identical | identical, Valid | identical, Valid |
| M5 | defaults, title edited | identical | identical, Valid | identical, Valid |
| M6 | `$exiftool_write_option = true`, title edited | identical | identical, Valid | identical, Valid |
| M7 | defaults, title edited, title field writable | identical | identical, Valid | identical, Valid |
| M8 | `$exiftool_write_option = true`, title edited, title field writable | changed | changed, **Invalid** | changed, **Invalid** |

c2patool and the verifier agree: `assertion.dataHash.mismatch`. The manifest
stays in the file.

Why, from the source (release 11.0 r30336):

- `write_metadata()` (`include/resource_functions.php` line 4339) writes only
  if `$exiftool_write && $exiftool_write_option` (line 4359).
  `$exiftool_write_option` defaults to `false`; a user can turn it on in their
  preferences (`pages/user/user_preferences.php`), and collection downloads
  offer it as a check box (`pages/collection_download.php`).
- It skips every field flagged `read_only` (line 4387), labelled "Read-only
  metadata field (ie. will not write back on Download)". In a fresh install
  **all 20 fields with an ExifTool mapping are read-only** (measured).
- When the values it writes equal what is already in the file, ExifTool leaves
  the file unchanged (M1).

So the credentials break when an administrator has made a mapped field
writable, the field's value differs from the file, and the download writes
metadata (user preference or collection check box).

### Consequence 2 — "strip existing metadata": holds when it runs; with defaults it does not run

| Scenario | Configuration | B | C | D |
|---|---|---|---|---|
| M4 | `$exiftool_remove_existing = true` | identical, EXIF kept | identical, Valid | identical, Valid, EXIF kept |
| M3 | `$exiftool_write = false; $exiftool_remove_existing = true` | EXIF removed | identical, Valid | EXIF removed, **Invalid**, manifest with GPS and serial kept |
| M2 | `$exiftool_write_option = true; $exiftool_remove_existing = true` | EXIF removed | identical, Valid | same as M3 |
| M9 | as M2, title edited, title field writable | EXIF removed | **Invalid** | EXIF removed, **Invalid**, manifest with GPS and serial kept |

- In `pages/download.php` (line 273) the strip runs only if
  `$exiftool_remove_existing && !$exiftool_write`. With `$exiftool_write`
  at its default `true` it is left to `write_metadata()`, which only runs with
  `$exiftool_write_option`. So turning on "strip" alone changes nothing (M4).
- When it runs (`stripMetadata()`, line 4306:
  `-gps:all= -EXIF:all= -XMP:all= -IPTC:all=`), ExifTool 12.76 removes the
  EXIF, GPS, serial numbers and artist from the file but **keeps the JUMBF
  manifest, including the `stds.exif` assertion with GPS and serial number**,
  and the credentials become invalid. This is the case `PROPOSAL.md` called
  the worst of both.
- C has no EXIF, XMP or IPTC: there is nothing to strip and ExifTool leaves
  the file unchanged (M2, M3), so its credentials survive.

### Consequence 3 — previews carry no credentials: holds

Files in the filestore for C and D: the original (`3_…`, `4_…`) is stored
byte for byte as uploaded and validates. The derived sizes `thm`, `pre` and
`col` have no manifest, no JUMBF and no EXIF (c2patool: no claim; verifier:
`has_manifest: false`).

Not measured: `scr`, `lpr` and `hpr`, which ResourceSpace did not create
because the fixtures (640×480) are smaller than those sizes.

### Consequence 4 — GPS copied into the database: holds

| Resource | `geo_lat` | `geo_long` |
|---|---|---|
| A (no EXIF) | NULL | NULL |
| B (EXIF GPS) | 52.4 | 3.6 |
| C (no EXIF) | NULL | NULL |
| D (EXIF GPS and manifest GPS) | 52.4 | 3.6 |

`extract_exif_comment()` (`include/image_processing.php`, line 650) reads the
EXIF GPS. For D the position comes from the file's EXIF; whether a position
that exists only in the manifest would be extracted is not measured here.

## What this means for the plugin

- The warning "downloads will break the credentials" depends on three
  settings and a per-field flag, not on `$exiftool_write` alone. The plugin
  must check `$exiftool_write`, `$exiftool_write_option` (global and per
  user), `$exiftool_remove_existing`, and which mapped fields are not
  read-only.
- The privacy risk of the manifest is real: stripping removes the file's
  EXIF but leaves the same data in the manifest.
- Previews are safe from manifest data but carry no credentials.
- The originals in the filestore are untouched: the plugin can always verify
  the stored original.
