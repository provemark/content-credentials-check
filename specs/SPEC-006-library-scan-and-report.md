# SPEC-006: Scan of the existing library and a report for administrators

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

The plugin checks a file only when it is uploaded (SPEC-002, SPEC-003). An
organisation that installs it on an existing library sees "Not checked" on
every resource that was already there, and an administrator can only look
at one resource at a time. For the libraries the plugin is meant for
(museums, archives: `PROPOSAL.md` section 2) that makes it of little use.
`PROPOSAL.md` section 4 asks for both: existing resources scanned in the
background, and a report across the library, as HTML and CSV.

### How ResourceSpace runs background work (release 11.0 r30336)

- **Cron.** `batch/cron.php` (also reached through the legacy
  `pages/tools/cron_copy_hitcount.php`) runs the core jobs in
  `batch/cron_jobs/` and then `hook("cron")` (line 46), under a process
  lock `cron` and `set_time_limit($cron_job_time_limit)`. Bundled plugins
  process existing resources there, for example
  `plugins/tesseract/hooks/all.php` `HookTesseractAllCron()` →
  `tesseract_process_unprocessed()`. How often cron runs is the
  installation's choice (hourly or daily is common; several core features
  require it, `include/config.default.php` lines 2673–2675).
- **Offline job queue.** `job_queue_add()` (`include/job_functions.php`
  line 19) with a handler in `plugins/<plugin>/job_handlers/` (line 389),
  started from `pages/manage_jobs.php` through the hook
  `addtriggerablejob`. It needs `$offline_job_queue`, which is `false` by
  default (`include/config.default.php` line 3173), and a user who passes
  `job_trigger_permission_check()` (line 601).

Cron works without any extra setting, so this spec uses cron. The upload
hook already does everything one resource needs (environment check once,
verify, scan, two `REPLACE` writes, every failure caught):
`c2pa_check_upload_hook()` in `include/upload_hook.php`.

## Scope

**In scope**

- **Background scan.** `HookC2pa_checkAllCron()` in `hooks/all.php`. On each
  cron run, when the environment check is operational, it takes the
  resources that still need a check, in ascending `ref` order, and runs
  `c2pa_check_upload_hook($ref)` for each, until none are left or a time
  budget of 300 seconds is spent (decided, see open questions). It never
  starts a resource after the budget is spent; the rest follow on the next
  run.
- **Which resources need a check:** `ref` > 0, not in
  `$resource_deletion_state`, with a non-empty `file_extension`, and
  missing a row in `c2pa_check_verification` or in `c2pa_check_privacy`.
  Rows with an error count as checked (no endless retries).
- **Report page** `pages/report.php`, administrators only (`checkperm('a')`,
  as `pages/setup.php`), read-only, linked from the setup page:
  - **Summary:** resources in scope; checked; not yet checked; without a
    file; per verdict (`trusted`, `valid`, `invalid`, `none`,
    `unsupported`, `error`); per personal-data category the number of
    resources with it in the file and in the Content Credentials; the
    number with a map position copied from the file (SPEC-005 AC7 rule).
  - **List:** every checked resource with at least one of: verdict
    `invalid` or `error`; any personal-data finding; a map position copied
    from the file. Columns: resource number (link to its page), verdict,
    categories with their places, map position copied (yes/no), checked
    at. At most 1000 rows on the page, with the total and a pointer to
    the CSV.
  - **CSV** (`pages/report.php?format=csv`): the same columns for all
    listed resources, with the resource number instead of a link.
- **Setup page:** one line "N resources not yet checked" with a link to
  the report, and a sentence that the scan runs with ResourceSpace's cron
  job (`batch/cron.php`), so a number that does not go down means cron is
  not running.
- English strings in `languages/en.php`; styles in `css/style.css`.

**Out of scope** (each needs its own spec before it may be built)

- An offline-queue job or a "scan now" button (`addtriggerablejob`).
- Re-checking resources that already have rows: after a file is replaced
  the upload hook already does that (SPEC-002 AC6, SPEC-003 AC5); after a
  verifier or ExifTool update, or for error rows, not in this spec.
- Alternative files; a filter by collection, resource type or date;
  sorting; showing titles or any other metadata in the report.
- Settings (budget, limits) on the setup page; email or notifications.
- Showing the report to users who are not administrators.

## Behavior

Unit tests for the selection query's rules, the time budget and the report
renderers; integration tests that run `batch/cron.php` in the container as
SPEC-002 AC7 runs the offline jobs.

- **AC1 — Existing resources are checked by cron**
  - Given fixtures A, B, C and D uploaded while the plugin was deactivated
    (no rows), then the plugin activated
  - When `batch/cron.php` runs once
  - Then each has one row in both tables, equal (apart from times) to the
    rows an upload of the same fixture produces.

- **AC2 — Only what still needs a check**
  - Given a resource with both rows, and one with a verification row but no
    privacy row (as resources uploaded before SPEC-003)
  - When cron runs
  - Then the first is untouched (`verified_at`, `scanned_at` unchanged) and
    the second gets both rows.
  - And resources in the deleted state, with `ref` ≤ 0, or without a file
    extension are not checked; a resource in the deleted state that is
    restored is checked on a later run.

- **AC3 — Time budget**
  - Given more resources needing a check than fit in the budget
  - When cron runs
  - Then no resource is started after the budget is spent, the checked ones
    are the lowest `ref`s, and the next run continues where this one
    stopped. (Unit test with a fake clock; integration with a budget of 0
    seconds through a test-only constant: nothing is started.)

- **AC4 — Failures do not stop the run** *(error path)*
  - Given a resource whose original is missing from the filestore, between
    two good ones
  - When cron runs
  - Then it gets error rows (`file_missing`) and both others are checked.
  - Given the selection query fails, or the environment check is not
    operational
  - Then nothing is checked, no row is written, no PHP error reaches the
    cron output, and the rest of cron runs (cron's own later jobs and
    other plugins' cron hooks are not stopped).

- **AC5 — Report summary**
  - Given A, B, C, D, an invalid file and a text file, all checked, and one
    resource not yet checked
  - When an administrator opens the report
  - Then every number in the summary equals the count from the database
    (computed independently by the test).

- **AC6 — Report list and CSV**
  - Then the list holds exactly the resources with a finding, a broken or
    failed verdict, or a copied map position (B, D, the invalid file), each
    with its verdict, categories and places, and the CSV holds the same
    rows, with a header line, as valid CSV (RFC 4180).
  - And with more than 1000 such resources the page shows 1000 and the
    total; the CSV shows all. (Unit test.)

- **AC7 — Report cannot be read when stored data is broken** *(error path)*
  - Given a privacy row whose findings are not valid JSON, or an unknown
    verdict
  - Then that resource is listed with verdict `error`, no PHP warning
    occurs, and the rest of the report is unchanged.

- **AC8 — Administrators only**
  - Given a user without permission `a`, or no session
  - When `pages/report.php` (HTML or CSV) is requested
  - Then it is refused as `pages/setup.php` refuses (permission denied, or
    the redirect to the login page) and no report query runs.

- **AC9 — Setup page line**
  - Given 1 resource not yet checked
  - Then the setup page says so, links to the report, and names the cron
    job. With 0 it says all resources are checked.

- **AC10 — Read-only, no values, safe output**
  - For every AC: no stored original changes, cron writes only
    `c2pa_check_verification` and `c2pa_check_privacy`, and the report and
    setup page write nothing.
  - The report and the CSV contain only resource numbers, fixed verdict and
    category words, places and dates: no title, file name, path or value.
    No CSV cell starts with `=`, `+`, `-` or `@`.
  - Every string on the report page is escaped.

## References

- ResourceSpace release 11.0 r30336: `batch/cron.php` (process lock, time
  limit, `hook("cron")` line 46); `pages/tools/cron_copy_hitcount.php`;
  `plugins/tesseract/hooks/all.php` (`HookTesseractAllCron()`);
  `include/job_functions.php` (`job_queue_add()` line 19, plugin handlers
  line 389, `job_trigger_permission_check()` line 601);
  `include/config.default.php` (`$offline_job_queue` line 3173,
  `$resource_deletion_state` line 1502, cron requirement lines
  2673–2675).
- Plugin: `include/upload_hook.php` `c2pa_check_upload_hook()`; SPEC-002,
  SPEC-003, SPEC-005 AC7 (map rule).
- Oracle: the rows an upload of the same fixture produces (AC1); counts the
  test computes with its own SQL (AC5); Python's `csv` module for AC6.
- Reasoned: that cron runs are usually hourly or daily; how long one
  resource takes is to be measured during the build (open questions).

## Design sketch

```php
// hooks/all.php
function HookC2pa_checkAllCron(): void;              // requires include/library_scan.php

// include/library_scan.php
/** @return list<int> */ function c2pa_check_scan_candidates(int $limit): array;   // one SELECT
function c2pa_check_scan_library(callable $candidates, callable $checkOne, callable $now, int $budgetSeconds): int;

// include/report.php — pure renderers, tested without ResourceSpace
function c2pa_check_report_summary(array $counts, array $lang): string;
function c2pa_check_report_rows(array $rows, array $lang, int $max): string;
function c2pa_check_report_csv(array $rows): string;

// pages/report.php — boot, authenticate, checkperm('a'); HTML or CSV
```

## Privacy

The scan reads the stored originals as an upload would and stores the same
rows (categories and places, no values). The report lists resource numbers
with categories and places, to administrators only; it shows no titles or
other metadata, so it does not itself reveal what a resource shows. The CSV
leaves the system when an administrator downloads it; it contains the same
and no more. Nothing is logged.

## Open questions

- **Time budget per cron run** — resolved 2026-12-08 by Maurice: 300
  seconds, fixed. Was: proposal 300 seconds, fixed. To
  be checked against a measured time per resource on the fixtures during
  step 1; at, say, 0.5 s per resource that is about 600 resources per run,
  so an hourly cron does 14,000 a day and a daily cron needs weeks for a
  large library. Fixed for now, or a setting later?
- **Error rows** (non-blocker): not retried here. A later spec could
  retry them after a verifier update.
- **Report placement** — resolved 2026-12-08 by Maurice with the approval:
  a link on the setup page only. Was: also in ResourceSpace's Admin menu?

## Traceability

| Acceptance criterion | Test (file :: name / group) | Source (file/symbol) |
|----------------------|-----------------------------|----------------------|
| AC1 | `tests/integration/library-scan.sh` ("AC1 …") | `plugin/c2pa_check/hooks/all.php` :: `HookC2pa_checkAllCron()`; `plugin/c2pa_check/include/library_scan.php` :: `c2pa_check_cron_scan()` |
| AC2 | `tests/unit/LibraryScanTest.php` :: `ac2ChecksEveryCandidateInAscendingOrder`, `ac2TheQuerySelectsWhatStillNeedsACheck`, `ac2RefZeroOrBelowIsNeverSelected`, `ac2WithoutADeletedStateThereIsNoArchiveCondition`; `tests/integration/library-scan.sh` ("AC2 …") | `include/library_scan.php` :: `c2pa_check_scan_candidates()` |
| AC3 | `tests/unit/LibraryScanTest.php` :: `ac3NoResourceIsStartedAfterTheBudget`, `ac3ABudgetOfZeroStartsNothing`, `ac3TheBudgetIs300SecondsUnlessATestSetsIt`; `tests/integration/library-scan.sh` ("AC3 budget 0") | `include/library_scan.php` :: `c2pa_check_scan_library()`, `c2pa_check_scan_budget()` |
| AC4 | `tests/unit/LibraryScanTest.php` :: `ac4AFailingCheckDoesNotStopTheRun`, `ac4AFailedQueryChecksNothing`, `ac4AFailingQueryGivesNullAndRestoresTheMode`, `ac4NotOperationalChecksNothingAndQueriesNothing`, `ac4TheCronHookNeverThrows`; `tests/integration/library-scan.sh` ("AC4 …") | `include/library_scan.php`; `hooks/all.php` :: `HookC2pa_checkAllCron()` |
| AC5 | `tests/unit/ReportTest.php` :: `ac5CountsPerVerdictCategoryAndMap`, `ac5MapPositionNeedsBothCoordinatesAndALocationInTheFile`, `ac5SummaryShowsEveryNumber`, `ac5ScopeThatCannotBeReadSaysSo`; `tests/integration/report.sh` ("AC5 …") | `include/report.php` :: `c2pa_check_report_build()`, `c2pa_check_report_summary()`; `include/report_data.php` :: `c2pa_check_report_scope()`, `c2pa_check_report_rows_data()`; `pages/report.php` |
| AC6 | `tests/unit/ReportTest.php` :: `ac6ListsFindingsBrokenVerdictsAndCopiedMapPositions`, `ac6RowsLinkToTheResourceAndShowCategoriesAndPlaces`, `ac6AtMost1000RowsOnThePageWithTheTotal`, `ac6NothingToListSaysSo`, `ac6CsvIsValidWithAHeader`; `tests/integration/report.sh` ("AC6 …") | `include/report.php` :: `c2pa_check_report_rows()`, `c2pa_check_report_csv()`; `pages/report.php` |
| AC7 | `tests/unit/ReportTest.php` :: `ac7BrokenRowsAreListedAsErrorWithoutWarnings`; `tests/integration/report.sh` ("AC7 …") | `include/report.php` :: `c2pa_check_report_places()` |
| AC8 | `tests/integration/report.sh` ("AC8 …"); `tests/integration/plugin-http.sh` (SPEC-001 AC12, amendment 3) | `pages/report.php` (`checkperm('a')` before any query) |
| AC9 | `tests/unit/ReportTest.php` :: `ac9SetupLineNamesTheNumberTheReportAndCron`; `tests/integration/report.sh` ("AC9 …") | `include/setup_page.php` :: `c2pa_check_render_scan_status()`; `pages/setup.php` |
| AC10 | `tests/unit/ReportTest.php` :: `ac10NoCsvCellStartsLikeAFormula`, `ac10EveryStringIsEscaped`; `tests/integration/library-scan.sh` ("AC10 …"); `tests/integration/report.sh` ("AC10 …") | `include/report.php`; `include/report_data.php` (SELECT only) |

Development environment: `docker/docker-compose.yaml`. All checks:
`tools/check.sh --integration`.

Notes from implementation:

- Measured time per resource in the container: verification 0.5–1.9 ms,
  ExifTool 34–38 ms per fixture (640×480), so about 40 ms for a small
  file; the 300-second budget then covers thousands of small files per
  run. Larger files take longer; not measured.
- AC8 "no report query runs": `checkperm('a')` comes before the first
  query in `pages/report.php`; the integration test checks that a user
  gets the permission-denied text and no report, not the query log.
- The report page reads all checked rows at once. For a library of
  hundreds of thousands of resources that uses much memory; not measured.
- ResourceSpace's own page header contains the filestore URL in a script
  variable; the integration test's "no path" check searches the plugin's
  part of the page only.
- `pages/report.php` redirects to the login page without a session, as
  `pages/setup.php` does; SPEC-001 amendment 3 added it to AC12.
- A privacy row with status `error` (the scan failed and said so) is not
  "broken": the resource is listed only for its verdict or map position.
- Fix (2026-12-10): ResourceSpace 11.0 pads `.InfoTable td`
  (`css/global.css`) but not `th`, so adjacent column headings in the
  report ran together (most visible in Dutch). `css/style.css` gives the
  report's header cells the same padding;
  `tests/unit/ReportTest.php` :: `reportHeaderCellsArePaddedLikeTheOtherCells`.

## Amendment 1 — who may, by permission

| Field    | Value                         |
|----------|-------------------------------|
| Status   | approved                      |
| Proposed | 2026-12-15                    |
| Approved | Maurice van Loon, 2026-12-15, with SPEC-034 |

Where this spec says "administrators" or "permission `a`", the table in
SPEC-034 holds.

### Changes

AC8 and the scope: the report and its CSV are for who may read. The setup
page, which links to it, stays for administrators; the others find the link in
the menu under their own name.

### Open questions

- None.

## Amendment 2 — trust lists

| Field    | Value                         |
|----------|-------------------------------|
| Status   | approved                      |
| Proposed | 2026-12-15                    |
| Approved | Maurice van Loon, 2026-12-15, with SPEC-035 |

Where this spec lists what cron checks, SPEC-035 adds one selection, the last.

### Changes

- Resources with Content Credentials that were checked with other trust lists
  than there are now are checked again, once, within the same time budget.
- The setup page says how many are left.

### Open questions

- None.
