# The plugin on signed files from real writers

**Date:** 2026-12-09. **Plan:** `2026-12-09-real-world-files-plan.md`.
**Question:** do the plugin's verdicts and personal-data findings hold for
files from real cameras, editors and generators?

**Answer, in short:** what the plugin's rules look for, it finds without a
miss or a false hit, and 29 of 34 verdicts equal `c2patool`'s. But two
things matter for real use:

1. **Files from production writers are shown as broken once their
   certificate has expired** (Lightroom, Pixel 10, Amazon, Microsoft).
   Their certificates are short-lived, and without a trusted time-stamp
   authority the verifier judges them at today's date. The panel then says
   the file "changed after signing, or is damaged", and explains
   `signingCredential.expired` as "not valid at the time of signing", which
   is not what happened.
2. **The rules miss personal data that real files carry:** GPS in the
   credentials of three Truepic camera files (a different key spelling),
   copyright and credit names, and creator names in the newer
   `cawg.metadata` assertion.

## Environment

- ResourceSpace 11.0 r30336, fresh, from `docker/` as a separate Compose
  project (port 8082), with the plugin installed from the release archive
  `c2pa_check-0.1.zip` (SHA-256 `73e2983c…`, built from a temporary tag at
  commit `fcf126d`); verifier 0.13.0, ExifTool 12.76, PHP 8.3.6.
- Oracles on the host: `c2patool` 0.29.0 (`c2patool <file>` and
  `--detailed`), and ExifTool 12.76 in the container
  (`exiftool -j -G1 -a`). The recorded `c2patool` 0.29.0 JSON in the
  verifier repository was read as well.
- The corpus, the test installation and every intermediate file were
  removed after the run. Nothing of the corpus is in this repository.

## Corpus

34 files of `provemark/c2pa-verifier` at `v0.13.0`, read file by file with
`git show v0.13.0:<path>` (the verifier excludes `tests/` from `git
archive`): `tests/Fixtures/writers/` (8) and
`tests/Fixtures/public-testfiles/` (26), 31.4 MiB. Origins and licences:
the README files in those two directories of the verifier repository.

## Results: verdicts (measured)

| Files | Plugin | `c2patool` 0.29.0 | |
|---|---|---|---|
| `adobe-20220124-A`, `-I` | `none` | no manifest | equal |
| `adobe-20220124-C` … `-CII` (13), `openai-20260826-c2pa_2x`, `trustnxt-20260113-icon-signed-timestamp` | `valid` | `Valid` | equal |
| `adobe-20220124-E-*` (5), `-XCA`, `-XCI`, `nikon-20221019-building`, `truepic-20230212-*` (3), `google-20250919-pixel10-npld-picnic-table` | `invalid` | `Invalid` | equal (12) |
| `adobe-20260425-lightroom-classic-church`, `amazon-20240925-titan-g1`, `microsoft-20260609-bing-fast-heartbeat` | `invalid` (`signingCredential.expired`) | `Valid` | **differs** |
| `c2pa-rs-cawg_ica` | `invalid` (`general.error`) | `Valid` | differs (expected) |
| `adobe-20260304-photoshop-remote-manifest` | `none` | `Invalid` (fetched the remote manifest) | differs (expected) |

29 of 34 equal. Failure codes also differ, with the same verdict, for the
three Truepic files (the plugin adds `signingCredential.expired`) and
`adobe-20220124-E-clm-CAICAI` (`c2patool` adds
`ingredient.manifest.missing`).

## Results: personal data (measured)

- **File:** for every file, the plugin's file findings are exactly the
  tags on its list (SPEC-003) that ExifTool shows with a value: no miss,
  no false hit (34 of 34).
- **Credentials:** `stds.schema-org.CreativeWork` `author` found in all 20
  signed Adobe test files, in the active manifest and, where `c2patool`
  shows more manifests, in the ingredient manifests too; Nikon's
  `stds.exif` (GPS, serial numbers, `dc:creator`) found; the CAWG identity
  of `c2pa-rs-cawg_ica` found; Lightroom's `author` found.
- **Map position:** copied by ResourceSpace for Lightroom, Pixel 10 and
  Nikon (3 of 34), as the report and the panel say.
- **Report:** 34 in scope, 34 checked, 31 listed; CSV 31 rows plus header.
- **Upload time:** 0.25 to 0.82 s per file (median 0.32 s; largest, the
  5.8 MB Pixel 10 file, 0.82 s). No PHP line in Apache's error log; no
  privacy row with an error.

## Findings

Each with its class (plan, "What is recorded").

1. **Expired at today's date shown as damage: plugin fault (presentation).**
   For Lightroom, Amazon and Microsoft, and for the Pixel 10 file, the
   verifier reports `signingCredential.expired`. The certificates were
   valid when the files were signed (each file carries a time-stamp from
   that moment), but without trust settings the verifier does not trust
   those time-stamp authorities and judges the certificate at today's
   date. This is the verifier's documented behaviour (its SPEC-017: with
   the authority's root configured, `expired` is lifted). `c2patool`
   calls three of them `Valid`. The plugin passes the state through
   (SPEC-002) and its texts then say two things that are not true for
   these files: "the file or its credentials changed after signing, or
   are damaged", and for the code "the signer certificate was not valid
   at the time of signing". The Pixel 10 signs with certificates of about
   three months, so every Pixel photo will look like this a few months
   after it is taken.
2. **GPS in the credentials not found (Truepic): rule gap.** The three
   Truepic camera files carry GPS in a `stds.exif` assertion under the key
   `EXIF:GPSLatitude` (prefix `EXIF`, namespace
   `http://ns.adobe.com/EXIF/1.0/`); the rule (SPEC-003) asks for
   `exif:GPSLatitude`. Make and model there too; and a vendor assertion
   `com.truepic.custom.odometry` with motion-sensor data.
3. **Copyright and credit names: rule gap.** Lightroom's file has
   `IFD0:Copyright`, `IPTC:CopyrightNotice`, `IPTC:Credit`, `XMP-dc:Rights`,
   `XMP-photoshop:Credit` and `XMP-iptcCore:CreatorWorkURL`; Nikon's
   credentials have `dc:rights` in `stds.exif` and `copyrightHolder` and
   `copyrightNotice` in `stds.schema-org.CreativeWork`. These commonly
   carry the photographer's name; none is on the list.
4. **`cawg.metadata`: rule gap (reasoned for embedded manifests).**
   Photoshop 2026's manifest (fetched by `c2patool` from its URL) puts
   `dc:creator` in a `cawg.metadata` assertion, which the rules do not
   read. In this file the plugin never sees it (the manifest is remote,
   finding 6); a Photoshop file with the manifest embedded would carry it.
5. **Maker notes and embedded images: known, not built.** The Pixel 10
   file has a Google maker note (`XMP-GCamera:HdrPlusMakernote`) and two
   embedded images (MPF), Nikon a Nikon maker note. `PROPOSAL.md` section
   4 lists maker notes and embedded thumbnails for version 1; no spec has
   added them yet.
6. **Expected divergences.** The Photoshop file has no manifest in the
   file, only a URL that `c2patool` follows and the verifier never does.
   `c2pa-rs-cawg_ica` gets `general.error` from the verifier, which
   refuses a CAWG identity-aggregation credential in an ingredient check
   (its SPEC-013 amendment 7).
7. **Code differences with the same verdict: oracle detail.** Truepic
   (`signingCredential.expired` added by the verifier, again judged at
   today's date) and `E-clm-CAICAI` (`ingredient.manifest.missing` only in
   `c2patool`). Worth a note to the verifier; no effect on the plugin.

## Proposals (not built; each needs Maurice's approval)

- **Finding 1**, the most important. Either (a) give the verifier trust
  settings with the roots of the time-stamp authorities that production
  writers use (DigiCert, Google), so that a time-stamp from signing time
  counts and `expired` is lifted as in `c2patool`; or (b) keep the
  verdict, but show "expired" with a validated, untrusted time-stamp as
  its own case, with a true explanation and without "changed or damaged";
  or both. (a) means choosing and shipping roots and keeping them current;
  (b) is text and one more verdict.
- **Finding 2:** match `stds.exif` keys by the namespace their `@context`
  binds, not by the literal prefix (an amendment to SPEC-003).
- **Findings 3 and 4:** a category for rights and credit holders, and
  `cawg.metadata` read like `stds.exif` (amendment to SPEC-003).
- **Finding 5:** stays with the open version-1 items (maker notes,
  embedded images).
