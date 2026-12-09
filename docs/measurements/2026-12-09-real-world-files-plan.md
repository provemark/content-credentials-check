# Plan: the plugin on signed files from real writers

**Status:** run on 2026-12-09; results in `2026-12-09-real-world-files.md`. **Date:** 2026-12-09.

## Question

Every test so far used the neutral fixtures in `tests/fixtures/images/`,
made and signed for this project with a throw-away test certificate. Do the
plugin's verdicts and personal-data findings also hold for files written by
real cameras, editors and generators: Google Pixel 10, Adobe Lightroom and
Photoshop, Nikon, Truepic, OpenAI, Amazon, Microsoft, and the C2PA's own
public test files?

## Corpus: 34 files, not stored here

The real-world files of the verifier `provemark/c2pa-verifier` at tag
`v0.13.0` (the version the plugin bundles):

- `tests/Fixtures/writers/`: 8 files (Google Pixel 10, Adobe Lightroom
  Classic, Adobe Photoshop with a remote manifest, OpenAI, Amazon Titan,
  Microsoft Bing Image Creator, TrustNXT `c2pa-ts`, a CAWG identity file);
- `tests/Fixtures/public-testfiles/`: 26 files from
  `c2pa-org/public-testfiles` (Adobe test series, Truepic camera, Nikon).

Together 31.4 MiB. Each file's origin, commit or checksum, and licence
(MIT, Apache-2.0, CC BY-SA 4.0, public domain) are recorded in that
repository's README files next to them.

- The files are taken with `git archive v0.13.0` from the verifier
  repository into a temporary directory outside this repository. Nothing is
  downloaded from the web.
- **No file of the corpus is added to this repository**, in line with the
  rule that only self-made test material lives here. The write-up names
  each file by its name in the verifier repository and points there for
  origin and licence.
- The temporary copies and the test installation are removed after the
  run.

## Oracles (what the plugin is compared with)

| What | Oracle |
|---|---|
| Verdict | `c2patool` 0.29.0's JSON for each file, recorded in the verifier repository at `v0.13.0` under `tests/Fixtures/c2patool/0.29.0/` (31 of 34 files), and the same `c2patool` 0.29.0 run again on the host for all 34. `signingCredential.untrusted` is left out, as no trust list is configured (README, Limitations). |
| Personal data in the file | `exiftool -j -G1 -a` (12.76, the version in the container), every tag reviewed by hand against the plugin's categories |
| Personal data in the manifest | `c2patool --detailed` 0.29.0: EXIF-type assertions, author or creator assertions, CAWG identity, ingredient manifests |

Expected divergences, known beforehand from the verifier's own notes:
the Photoshop file has no manifest in the file, only a URL that
`c2patool` follows and the verifier never does (plugin: `none`); the
Microsoft file is `Invalid` in `c2patool` 0.28.0 because of its key usage
("EKU"), which the verifier records as a known divergence. These are
recorded, not counted as plugin faults.

## Method

1. A fresh ResourceSpace 11.0 r30336 with the plugin installed from the
   release archive, as `tests/release/install-archive.sh` does (or the
   preview installation on port 8081, reset first).
2. All 34 files uploaded through the API, one resource each; upload time
   per file recorded.
3. Read the plugin's two rows per resource, the panel of each resource,
   the setup page and the report (counts, map positions, CSV).
4. Run the oracles on the same 34 files.
5. Compare per file: verdict; format; file findings by category; manifest
   findings by category and place; map position copied or not.
6. Read Apache's error log: PHP messages and any error rows.

## What is recorded

One table, one row per file: name, writer, size, `c2patool` verdict,
plugin verdict, file findings (categories), manifest findings (categories
and places), map position yes/no, upload time, and every difference with
one of these classes:

- **plugin fault**: the plugin does something its specifications do not
  allow;
- **rule gap**: personal data the plugin's rules (SPEC-003) do not look
  for, such as a creator name under a tag not on the list;
- **expected divergence**: as listed above;
- **oracle limit**: something the oracle cannot see either.

**No values.** Like the plugin, the write-up records categories, places
and tag names, never what a tag holds: no names, coordinates or serial
numbers, also not from public files.

## What happens with the results

Nothing is fixed during the measurement. Each plugin fault or rule gap
becomes a proposal for a spec or an amendment, drafted afterwards and
approved by Maurice before anything is built. The write-up goes to
`docs/measurements/` next to this plan, with an entry in `AI-LOG.md`.

## Not part of this measurement

- Files from outside the verifier's corpus (new downloads from Wikimedia
  Commons or vendors' websites).
- Formats other than JPEG, PNG and TIFF that the corpus may lack.
- Trust lists: verdicts are compared without one, as the plugin works
  today.

## Estimate

About an hour: the uploads take seconds, most of the time is the hand
review of the ExifTool and `c2patool` output for 34 files.
