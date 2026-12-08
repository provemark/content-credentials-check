# SPEC-011: Re-check after an ExifTool update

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

The personal-data findings in the file (SPEC-003) come from ExifTool: the
plugin runs `exiftool -j -G1 -a` and matches group-qualified tag names
(`c2pa_check_file_rules()`, `include/privacy.php`). Every privacy row
records the ExifTool version that read it (`c2pa_check_privacy.exiftool_version`,
filled from the environment check on every row, error rows included).
SPEC-009 checks resources again after a **verifier** update; after an
ExifTool update nothing is checked again (SPEC-009, out of scope; README
limitation).

What an update can change: a tag that a new version reads or names
differently, or a file that an older version could not read
(`exiftool_failed`) or did not read in time (`exiftool_timeout`, SPEC-007).

Measured 2026-12-08: the plugin's file findings for every fixture in
`tests/fixtures/images/` (A–E) are identical under ExifTool 12.76 (the
development container) and 13.55 (the development host). ExifTool is
released often (several versions a year); installations that take it from
their operating system's packages change it rarely.

Cost, from `docs/measurements/2026-12-08-performance.md`: ExifTool takes
about 40 ms a file whatever its size; verifying takes as long as hashing
the file (0.7 s for a 144 MB TIFF). Re-running the whole check after an
ExifTool update would hash and verify every master again for nothing the
verifier changed.

## Scope

**In scope**

- The cron scan selects, after the two selections of SPEC-009 (no row,
  then another verifier version), resources whose privacy row has an
  `exiftool_version` different from the installed one (the value of the
  environment check), NULL included.
- For those, only the privacy row is rewritten: ExifTool runs again, and
  the manifest findings are taken over from the stored row
  (`where` `manifest` or `ingredient_manifest`), with its
  `manifest_scanned`. The verification row is not touched and the file is
  not verified again.
- When the stored privacy row has no findings to take over (status
  `error`, or findings that cannot be read), the resource gets the whole
  check, as on upload.
- The setup page's "Existing resources" section adds a line with the
  number of resources read with another ExifTool version, as SPEC-009 AC6
  does for the verifier; English and Dutch.

**Out of scope** (each needs its own spec before it may be built)

- Re-checking on demand, or only for some ExifTool versions.
- Changing the rules (which tags count as personal data).
- Any change to the report.

## Behavior

- **AC1 — File findings read again, manifest findings kept**
  - Given fixture D uploaded, and its privacy row then set to
    `exiftool_version` `12.00` and its file findings removed (manifest
    findings kept)
  - When `batch/cron.php` runs once
  - Then its privacy row equals (apart from `scanned_at`) the row an
    upload of D produces now; its verification row, `verified_at`
    included, is unchanged.

- **AC2 — Once per version**
  - Given resources whose privacy rows carry the installed ExifTool version
  - When cron runs
  - Then they are untouched; a resource read again in one run is not
    selected in the next, also when ExifTool fails or times out on it
    (its error row records the installed version).

- **AC3 — Nothing to take over** *(error path)*
  - Given a privacy row with status `error`, or findings that are not a
    JSON list
  - When the resource is selected
  - Then it gets the whole check (both rows), as on upload.

- **AC4 — Order and budget**
  - Given resources in all three selections, more than fit in the budget
  - Then no-row resources come first, then verifier-outdated, then
    ExifTool-outdated, each lowest `ref` first, within the one budget of
    SPEC-006 AC3. (Unit test with a fake clock.)

- **AC5 — Nothing when the version is unknown** *(error path)*
  - Given the environment check is not operational, or its ExifTool value
    is empty
  - Then nothing is selected for this reason and no row is written; a
    failing selection query selects nothing.

- **AC6 — Setup page**
  - As SPEC-009 AC6, for the number of resources read with another
    ExifTool version: a line with the number, none for 0, a line saying
    so when it cannot be read; English and Dutch.

- **AC7 — Read-only, no values**
  - Only the plugin's tables are written; findings store categories and
    places, never values; nothing is logged.

## References

- Plugin: `include/privacy.php` (`c2pa_check_scan_resource()`,
  `c2pa_check_run_exiftool()`, `c2pa_check_file_findings()`),
  `include/library_scan.php` (SPEC-009 selections),
  `include/upload_hook.php`, `include/setup_page.php`.
- SPEC-003, SPEC-006, SPEC-007, SPEC-009.
- Measurement: the fixtures under ExifTool 12.76 and 13.55 (this spec,
  Problem); `docs/measurements/2026-12-08-performance.md` (ExifTool about
  40 ms a file; verification as long as hashing).
- Oracle for AC1: an upload of the same fixture with the installed
  ExifTool.

## Design sketch

```php
// include/library_scan.php: the third selection.
function c2pa_check_scan_exiftool_outdated(int $afterRef, int $limit, string $version): ?array;
//   ... JOIN c2pa_check_privacy p ...
//   AND (p.exiftool_version IS NULL OR p.exiftool_version <> ?)

// include/privacy.php: read the file again, keep the stored manifest findings;
// false when there is nothing to take over (the caller then runs the whole check).
function c2pa_check_rescan_file(int $ref, callable $environment, ...): bool;
```

## Privacy

No change: the same categories and places as SPEC-003, no values, nothing
logged.

## Open questions

- **Privacy row only, or the whole check** — resolved 2026-12-08 by
  Maurice: the privacy row only, as proposed. Was: proposal: only the
  privacy row, keeping the stored manifest findings, because an ExifTool
  update cannot change the verdict or the manifest findings and re-verifying
  costs as long as hashing every file. Alternative: the whole check, as
  SPEC-009 does; simpler (no new code path), but every master is hashed
  and verified again after each ExifTool update.
- **Every version** — resolved 2026-12-08 by Maurice: every version
  difference, as proposed. Was: proposal: every version difference, since
  the plugin cannot tell which releases change the tags it reads.
  Measured: no difference between 12.76 and 13.55 on the fixtures, so many
  re-reads will find nothing new. Alternative: do not build this, and keep
  the README limitation; or a re-check on demand (its own spec).
- **Order** — resolved 2026-12-08 by Maurice: last, as proposed. Was:
  proposal: last, after the verifier re-check.

## Traceability

Filled when status becomes `implemented`.

| Acceptance criterion | Test (file :: name / group) | Source (file/symbol) |
|----------------------|-----------------------------|----------------------|
| AC1 | `tests/unit/ExiftoolRecheckTest.php` :: `ac1*` (2 tests); `tests/integration/recheck-exiftool.sh` :: "AC1 …" (D with an older version and no file findings) | `include/privacy.php` :: `c2pa_check_rescan_file()`, `c2pa_check_stored_manifest_findings()`; `include/upload_hook.php` :: `c2pa_check_rescan_resource()` |
| AC2 | `tests/unit/ExiftoolRecheckTest.php` :: `ac2*` (2 tests); `tests/integration/recheck-exiftool.sh` :: "AC2 …" | `include/library_scan.php` :: `c2pa_check_scan_exiftool_outdated()`; `include/privacy.php` :: `c2pa_check_scan_resource()` (version on every row, unchanged) |
| AC3 | `tests/unit/ExiftoolRecheckTest.php` :: `ac3NothingToTakeOverMeansTheWholeCheck` (7 cases); `tests/integration/recheck-exiftool.sh` :: "AC3 …" | `include/privacy.php` :: `c2pa_check_stored_manifest_findings()`; `include/upload_hook.php` :: `c2pa_check_rescan_resource()` |
| AC4 | `tests/unit/ExiftoolRecheckTest.php` :: `ac4*` (3 tests) | `include/library_scan.php` :: `c2pa_check_scan_in_order()` (`$checks`), `c2pa_check_cron_scan()` |
| AC5 | `tests/unit/ExiftoolRecheckTest.php` :: `ac5*` (3 tests) | `include/privacy.php` :: `c2pa_check_installed_exiftool_version()`; `include/library_scan.php` :: `c2pa_check_cron_scan()` |
| AC6 | `tests/unit/ExiftoolRecheckTest.php` :: `ac6*` (5 tests, English and Dutch); `tests/integration/recheck-exiftool.sh` :: "AC6 …" (2 before the run, no line after) | `include/setup_page.php` :: `c2pa_check_render_scan_status()` (`data-c2pa-exiftool-outdated`); `include/library_scan.php` :: `c2pa_check_scan_exiftool_outdated_count()`, `c2pa_check_scan_count()`; `pages/setup.php`; `languages/en.php`, `languages/nl.php` (`c2pa_check_scan_exiftool_outdated`, `c2pa_check_scan_exiftool_outdated_unknown`) |
| AC7 | `tests/integration/recheck-exiftool.sh` :: "AC7 …" | — (writes only through `c2pa_check_store_privacy_row()` and the upload hook) |

Notes from implementation (step 1):

- An entry in the stored findings that is not an object with a string
  category and item and a known place makes the whole row unusable (AC3,
  "findings that cannot be read"): the resource gets the whole check
  rather than a partial take-over.
- An exception while reading again counts as done for this ExifTool
  version, as an error row would: it is not retried every run.
- Mutations: taking over manifest findings when none were scanned is
  caught by `ac1WithoutAScannedManifestNoneIsScannedNow`; the whole check
  in place of the re-read is caught by the integration check that D's
  verification row is untouched.
- Step 2: the two setup page lines share one renderer and one count
  query; the mutation "a line for 0 too" was caught by the tests of both
  lines (SPEC-009 and SPEC-011).
