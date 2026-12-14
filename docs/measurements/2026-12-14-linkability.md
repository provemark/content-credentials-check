# Files that can be tied to one camera or one signer: what can be compared

SPEC-031 step 1. Measured on 2026-12-14 with
`tests/measurements/linkability.py`, run twice: part 1 gave the same outcome
both times (apart from the fingerprints of the throw-away certificates, which
are new each run); part 2's times are from both runs. The plugin's own
functions were called in the ResourceSpace development image (PHP 8.3, its
ExifTool, the verifier 0.13.0); c2patool 0.29.0 on the host signed the made
files. Only throw-away test signers were used, their names marked as tests;
all serial numbers are fictitious. Nothing of the plugin was changed.

## 1. The values the scan already sees

Made files (320×240), with serial numbers in the file metadata (ExifTool)
and in a `c2pa.metadata` assertion (`exifEX:BodySerialNumber`,
`exifEX:LensSerialNumber`), signed by test signer "Camera One" or "Camera
Two"; and the test fixtures A to L as they are. What
`c2pa_check_file_found()` and `c2pa_check_manifest_found()` give for the
category `device_serial`, and the leaf certificate of each manifest from the
verifier's `evidence()`:

| File | Serial numbers seen (where, item, value) | Certificates |
|---|---|---|
| one-a.jpg | file `ExifIFD:SerialNumber` "ZQ1000001", `ExifIFD:LensSerialNumber` "ZQ2000001"; manifest `c2pa.metadata/exifEX:BodySerialNumber` "ZQ1000001", `…LensSerialNumber` "ZQ2000001" | active: Camera One |
| one-b.jpg | file `ExifIFD:SerialNumber` "zq 1000001", `XMP-aux:LensSerialNumber` "ZQ2000001"; manifest body "zq1000001" | active: Camera One (the same fingerprint as one-a) |
| one-c.png | file `XMP-aux:SerialNumber` "ZQ1000001"; manifest body "ZQ1000001". The `ExifIFD:SerialNumber` written before signing is gone | active: Camera Two |
| lens-as-body.jpg (not signed) | file `ExifIFD:SerialNumber` "ZQ2000001", one-a's lens number | — |
| zeros.jpg | file `ExifIFD:SerialNumber` "0000000000", `ExifIFD:LensSerialNumber` the number `0` (not a string); manifest body "000000" | active: Camera Two |
| blank.jpg (not signed) | file `XMP-exifEX:LensSerialNumber` "-"; the blank `ExifIFD:SerialNumber` was not written by ExifTool | — |
| one-a-again.jpg (one-a signed again by Camera Two, one-a as parent) | file as one-a; `ingredient_manifest` body and lens as one-a | active: Camera Two; earlier: Camera One (the same fingerprint as one-a) |
| B-exif-personal.jpg, D-signed-personal.jpg | file body "TEST-BODY-0001", lens "TEST-LENS-0001"; D also `stds.exif/exifEX:BodySerialNumber` | D: the fixtures' test signer |
| G-signed-metadata.jpg | manifest `c2pa.metadata/exifEX:BodySerialNumber` "TEST-BODY-0001" | the fixtures' test signer |
| H-maker-note.jpg | file `MakerNotes:SerialNumber` "0012345678" | — |
| C, E, E changed, F, I, J, K, L | none | C, E, J: the test signer; F: the expired test signer; I, L: the test signer, also for each earlier manifest; K: the test signer, earlier the fictitious "Test Person" |

## 2. The time of the queries

A table of its own in the test database (MariaDB 11.4), as the spec sketches
it: `resource`, `kind`, `hash` char(64), `key_id` char(8), primary key
(`resource`, `kind`, `hash`), index (`kind`, `hash`). About 100,000 rows were
generated and 90,000 kept (a row that repeated one was dropped) for 60,000
fictitious resources: body serial numbers in 20,000 groups, lens serial
numbers without groups, certificates in 40 large groups. Each query run 5
times (the CSV 3), the fastest kept, the time of `SELECT 1` through the same
route taken off; that route costs tens of milliseconds itself, so a few
milliseconds are below what it can show. The table was dropped afterwards.

| Query | Run 1 | Run 2 |
|---|---|---|
| panel: with how many others one resource shares, per kind | 0.6 ms | 0.0 ms |
| search: the resources that share a value with one resource (501) | 4.9 ms | 0.0 ms |
| report of 500 resources: how many share, largest group | 3.0 ms | 1.4 ms |
| report of 5,000 resources | 20.2 ms | 17.0 ms |
| report of the library (60,000) | 278.3 ms | 272.1 ms |
| CSV of the library: the kinds each resource shares | 199.2 ms | 207.0 ms |

## 3. What this means for the next steps (reasoned)

- **Certificates.** The verifier gives the leaf certificate's DER of every
  manifest it judged, active and earlier, through `evidence()`; the plugin
  already reads it for SPEC-028. No change to the verifier is needed.
- **Serial numbers.** The scan's own functions already give each value with
  its item, in the file, the active manifest and an ingredient's manifest.
  The fingerprints can be made from them, in the same pass, without reading
  the file again.
- **Normalising.** The same number came as "ZQ1000001", "zq1000001" and
  "zq 1000001": upper case and without spaces makes them one (AC2). A value
  can be a number (`0`), so a scalar is turned into a string first.
- **Placeholders.** "0000000000", "000000", `0` and "-" were seen; ExifTool
  does not write a blank. "0012345678" starts with zeros and is a number, so
  only a value of nothing but zeros, or without any letter or digit, is
  dropped (AC3).
- **Body or lens.** The item tells which: `Lens` in its name is a lens
  number, otherwise a body number. one-a's lens number as another file's
  body number must not match (AC2), so the kind goes into the fingerprint.
- **One file, the same number twice** (file and manifest, as in one-a):
  one row per resource, kind and fingerprint.
- **PNG.** A PNG's EXIF was lost when c2patool signed it, as its GPS was in
  SPEC-030's measurement; its XMP stayed. This is what the file holds, not
  something to correct.
- **Large certificate groups.** All signed fixtures but F and K's earlier
  manifest share one test certificate: a library signed by one service or
  one organisation gives one large group, as the spec foresees.
- **Time.** The panel and the search stay below what could be measured; a
  report of 5,000 resources about 20 ms; the library's report and CSV about
  0.2 to 0.3 seconds for 60,000 resources. No cache is needed.
