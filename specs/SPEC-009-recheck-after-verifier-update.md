# SPEC-009: Re-check after a verifier update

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

A resource is checked on upload (SPEC-002, SPEC-003) and, when it was there
before the plugin, by ResourceSpace's cron job (SPEC-006). SPEC-006 only
selects resources **without** a row, so a stored result is never redone.

The verifier changes what it can read. Since 0.13.0 (SPEC-001 amendment 4)
it reads TIFF; under 0.12.1 every TIFF was stored as `unsupported` ("This
file format is not checked for Content Credentials"), and those rows stay
so (measured in `docs/measurements/2026-12-08-verifier-0.13.0.md`).
Museums and archives keep their masters as TIFF (`PROPOSAL.md` section 2),
so after the update most of their masters still show the old result. The
same holds for any later release that changes a verdict, and for the
manifest findings of SPEC-003, which come from the verifier's report.

What the plugin stores already says which verifier produced a row:
`c2pa_check_verification.verifier_version` (SPEC-002), filled with
`Verifier::VERSION`. **Except on error rows:** `c2pa_check_verify_resource()`
(`include/verification.php`) stores `verifier_version` NULL when the file
is missing or unreadable or the verifier threw. A selection on "version
differs from the installed one" would then pick every error row on every
cron run, for ever.

## Scope

**In scope**

- The cron scan (SPEC-006) also selects resources whose verification row
  has a `verifier_version` different from the installed verifier version
  (the value of the environment check, SPEC-001 AC6), NULL included, and
  checks them again exactly as on upload: both rows are rewritten
  (verification and personal data).
- Error rows record the installed verifier version as well (the value of
  the environment check), so that each resource is checked again once per
  verifier version and not on every run. SPEC-002's column table already
  says `verifier_version` is `Verifier::VERSION`; error rows did not fill
  it.
- Order within one run's budget (SPEC-006 AC3, 300 seconds): first
  resources without a row (SPEC-006, unchanged), then resources with an
  outdated row, each lowest `ref` first.
- The setup page's "Existing resources" section adds one line with the
  number of resources checked with another verifier version, saying they
  are checked again by cron; English and Dutch (SPEC-008).

**Out of scope** (each needs its own spec before it may be built)

- Re-checking after an ExifTool update (`c2pa_check_privacy.exiftool_version`).
- Re-checking on demand (a button), per resource or per collection.
- Retrying error rows without a verifier update (for example a file that
  comes back in the filestore).
- Any change to the report (SPEC-006); it keeps showing what is stored.
- Keeping the earlier result next to the new one, or showing what changed.

## Behavior

- **AC1 — An outdated row is checked again**
  - Given the signed TIFF fixture E uploaded, and its verification row then
    set to `status` `unsupported`, `format` `unknown`, `verifier_version`
    `0.12.1` (as v0.12.1 stored it)
  - When `batch/cron.php` runs once
  - Then its rows equal (apart from times) the rows an upload of E produces
    now: `valid`, `tiff`, the installed verifier version, and a new
    `scanned_at` in the privacy row.

- **AC2 — Once per version, not every run**
  - Given resources whose rows carry the installed verifier version
  - When cron runs
  - Then they are untouched (`verified_at`, `scanned_at` unchanged).
  - And a resource checked again in one run is not selected in the next.

- **AC3 — Error rows record the version** *(error path)*
  - Given a resource whose original is missing from the filestore
  - When it is uploaded-processed or checked by cron
  - Then its error row (`file_missing`) has `verifier_version` equal to the
    installed version, and a second cron run leaves it untouched.
  - And the same for `file_unreadable` and `verifier_exception` (unit
    tests).
  - Given error rows written before this spec (`verifier_version` NULL)
  - Then they are checked again once.

- **AC4 — Order and budget**
  - Given resources without a row and resources with outdated rows, more
    than fit in the budget
  - When cron runs
  - Then every resource without a row is started before any outdated one,
    each group lowest `ref` first; no resource is started after the budget
    is spent; the next run continues. (Unit test with a fake clock, as
    SPEC-006 AC3.)

- **AC5 — Nothing when the version is unknown** *(error path)*
  - Given the environment check is not operational, or its verifier value
    is empty
  - When cron runs
  - Then no resource is checked and no row is written (SPEC-006 AC4
    unchanged); a selection query that fails selects nothing.

- **AC6 — Setup page**
  - Given an administrator, and resources with outdated rows
  - When the setup page is shown
  - Then "Existing resources" shows the number of resources checked with
    another verifier version and that cron checks them again; with none,
    the line is absent; when the number cannot be read, a line says so.
    In English and in Dutch.

- **AC7 — Read-only, no values**
  - The re-check writes only the plugin's two tables, as SPEC-002 and
    SPEC-003; stores no values; logs nothing (SPEC-006 AC10 unchanged).

## References

- Plugin: `include/library_scan.php` (`c2pa_check_scan_candidates()`,
  `c2pa_check_scan_library()`, `c2pa_check_cron_scan()`),
  `include/verification.php` (`c2pa_check_verify_resource()`: error rows
  with `verifier_version` NULL), `include/environment.php` (installed
  version from `vendor/composer/installed.json`), `include/setup_page.php`.
- SPEC-002 (column table), SPEC-003, SPEC-006 (AC2–AC4, open question
  "Error rows"), SPEC-001 amendment 4.
- Measurement: `docs/measurements/2026-12-08-verifier-0.13.0.md` (TIFF
  rows from 0.12.1 stay `unsupported`); `docs/measurements/2026-12-08-performance.md`
  (about 20 resources a second in a cron run).
- Oracle: an upload of the same fixture with the installed verifier
  (`tests/integration/tiff-upload.sh`).

## Design sketch

```php
// include/library_scan.php: a second selection, used after the first
// returns nothing in a run.
function c2pa_check_scan_outdated(int $afterRef, int $limit, string $version): ?array;
//   ... JOIN c2pa_check_verification v ON v.resource = r.ref
//   WHERE r.ref > ? AND (v.verifier_version IS NULL OR v.verifier_version <> ?)
//   (deleted state and file extension as SPEC-006) ORDER BY r.ref LIMIT ?

// include/verification.php: the error row starts with the installed version.
'verifier_version' => $environment()['verifier'] value, as the check found it
```

## Privacy

No change: the re-check stores what an upload stores (categories and
places, never values), only in the plugin's tables, and logs nothing.

## Open questions

- **Which rows** — resolved 2026-12-08 by Maurice: every row with another
  version, as proposed. Was: proposal: every row with another version, so
  that a release that changes any verdict, or the manifest findings, is
  applied everywhere. Cost, from the measurement: about 20 resources a
  second, so about 6,000 per 300-second run; a library of 100,000 needs
  about 17 runs. Alternative: only rows `unsupported` and `error`, which
  covers TIFF but not a changed verdict in a format already read.
- **Order** — resolved 2026-12-08 by Maurice: resources without a row
  first, as proposed. Was: proposal: resources without a row first, then
  outdated ones. Alternative: one list by `ref`.
- **Error rows** — resolved 2026-12-08 by Maurice: error rows record the
  installed version, as proposed. Was: proposal: record the installed version on
  error rows (this spec), so that they are retried once per version. The
  alternative, leaving them out of the re-check, keeps them `error` until
  a new upload.
- **Report** (non-blocker): the report counts outdated rows as checked.
  Proposal: no change now; a line there needs its own spec.

## Traceability

Filled when status becomes `implemented`.

| Acceptance criterion | Test (file :: name / group) | Source (file/symbol) |
|----------------------|-----------------------------|----------------------|
| AC1 | `tests/integration/recheck.sh` :: "AC1 …" (TIFF row set to v0.12.1's `unsupported`, then one cron run) | `include/library_scan.php` :: `c2pa_check_cron_scan()`, `c2pa_check_scan_outdated()` |
| AC2 | `tests/unit/RecheckTest.php` :: `ac2TheOutdatedQuerySelectsRowsFromAnotherVersion`, `ac2WithoutADeletedStateThereIsNoArchiveCondition`; `tests/integration/recheck.sh` :: "AC2 …" | `include/library_scan.php` :: `c2pa_check_scan_outdated()`, `c2pa_check_scan_select()` |
| AC3 | `tests/unit/RecheckTest.php` :: `ac3*` (5 tests), `aResultRowStillTakesTheVersionTheVerifierReports`; `tests/integration/recheck.sh` :: "AC3 …" | `include/verification.php` :: `c2pa_check_verify_resource()`, `c2pa_check_installed_verifier_version()` |
| AC4 | `tests/unit/RecheckTest.php` :: `ac4*` (4 tests) | `include/library_scan.php` :: `c2pa_check_scan_in_order()`, `c2pa_check_cron_scan()` |
| AC5 | `tests/unit/RecheckTest.php` :: `ac5*` (4 tests); `tests/unit/LibraryScanTest.php` :: `ac4NotOperationalChecksNothingAndQueriesNothing` | `include/library_scan.php` :: `c2pa_check_cron_scan()`; `include/verification.php` :: `c2pa_check_installed_verifier_version()` |
| AC6 | `tests/unit/RecheckTest.php` :: `ac6*` (6 tests, English and Dutch); `tests/integration/recheck.sh` :: "AC6 …" (2 before the run, no line after) | `include/setup_page.php` :: `c2pa_check_render_scan_status()` (`data-c2pa-outdated`); `include/library_scan.php` :: `c2pa_check_scan_outdated_count()`, `c2pa_check_scan_query()`; `pages/setup.php`; `languages/en.php`, `languages/nl.php` (`c2pa_check_scan_outdated`, `c2pa_check_scan_outdated_unknown`) |
| AC7 | `tests/integration/recheck.sh` :: "AC7 …"; the SPEC-006 AC10 tests unchanged | — (no new write; the re-check is `c2pa_check_upload_hook()`) |

Notes from implementation (step 1):

- `tests/integration/recheck.sh` starts with one cron run that checks what
  earlier test runs left in the development database (about 1,000 rows
  from v0.12.1), so the runs it measures start from a settled library.
- A failed first selection does not stop the second: each selection that
  fails selects nothing (AC5), and the other still runs.
- Step 2: without an installed verifier version the setup page shows no
  line, because then nothing is checked again (AC5). Two AC6 unit tests
  (no line for 0; the line is escaped) passed before the code, as there
  was no line at all; the mutation "a line for 0 too" was caught.
