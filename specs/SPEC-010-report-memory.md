# SPEC-010: Report memory independent of library size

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

The report (SPEC-006, `pages/report.php`) reads every checked resource in
one query, `c2pa_check_report_rows_data()` (`include/report_data.php`), and
builds counts and the list of resources that need attention from that
array, `c2pa_check_report_build()` (`include/report.php`). The CSV is built
as one string from the whole list.

ResourceSpace's `ps_query()` (release 11.0 r30336,
`include/database_functions.php` line 394) returns the whole result as a
PHP array. Measured in `docs/measurements/2026-12-08-performance.md`:

| Checked resources | Report in CLI: time, peak memory above start |
|---:|---|
| 10 930 | 0.02 s, +8 MiB |
| 100 930 | 0.25 s, +80 MiB (the query result alone +62 MiB) |

About 0.8 KiB per checked resource with synthetic rows, about 0.95 KiB
with real findings. From that, reasoned, not measured: at about one
million checked resources the page reaches this installation's
`memory_limit` (1 GiB) and fails with a fatal error; ResourceSpace's
default is lower in many installations. Museums and archives have
libraries of that size (`PROPOSAL.md` section 2). The list adds to this:
a library where most files carry a GPS location lists most resources.

## Scope

**In scope**

- The report's rows are read in pages by `ref` (keyset: `r.ref > ?`,
  `ORDER BY r.ref`, `LIMIT ?`), 1 000 rows a page, with the same columns
  and conditions as now, and fed to the builder one page at a time.
- The builder keeps the counts, the **number** of resources that need
  attention, and only the first 1 000 of them (what the page shows); it no
  longer keeps the whole list.
- The CSV is written row by row as the pages are read, into a buffer that
  holds at most 2 MiB in memory and the rest in a temporary file
  (`php://temp`, removed when the request ends), and is sent only when all
  pages were read.
- `tests/measurements/performance.sh report` measures the report at about
  10 000, 100 000 and 300 000 checked resources, with findings of real
  length, and records it under `docs/measurements/`.

**Out of scope** (each needs its own spec before it may be built)

- What the report shows, its strings, its CSV columns, its order, the
  1 000-row limit on the page, the scope query (`c2pa_check_report_scope()`,
  already a single row of counts) and the setup page.
- Paging the list in the browser, filters, other export formats.
- Counting in SQL (the findings are JSON; reading them in PHP stays as in
  SPEC-006).

## Behavior

- **AC1 — Same report**
  - Given a library of stored rows (unit test: about 2 500 rows, page size
    1 000 and page sizes 1, 7 and larger than the library; rows with
    findings, broken findings, unknown verdicts and map positions)
  - When the report is built in pages
  - Then the summary HTML, the list HTML and the CSV are byte-identical to
    what the SPEC-006 functions give for the same rows read at once.
  - And `tests/integration/report.sh` passes unchanged.

- **AC2 — Memory does not grow with the library** *(measured)*
  - Given about 10 000, 100 000 and 300 000 checked resources, 10 % of
    them needing attention, with findings of real length
  - When the report page and the CSV are produced
  - Then the peak memory above the start of the request differs by less
    than 16 MiB between the smallest and the largest library, for the page
    and for the CSV; and the time at 100 000 is recorded next to the
    0.36 s of SPEC-006's measurement.

- **AC3 — The page query**
  - The query has `r.ref > ?`, the scope conditions of SPEC-006, `ORDER BY
    r.ref` and `LIMIT ?`, runs with errors as exceptions, and the next page
    starts after the highest `ref` of the previous one; a page shorter than
    the limit ends the reading.

- **AC4 — A page that cannot be read** *(error path)*
  - Given the first, or a later, page query fails
  - Then the result is the one SPEC-006 gives when its single query fails:
    the page says the stored results could not be read and shows an empty
    report; the CSV is the header line only. No partial counts, no partial
    CSV, no PHP warning.

- **AC5 — Total and first 1 000**
  - Given more than 1 000 resources needing attention
  - Then the page shows the first 1 000 by `ref` and the true total
    (`data-total`), and the CSV holds all of them.

- **AC6 — Read-only, no values**
  - Nothing is written to the database or to a log. The temporary file of
    the CSV buffer holds exactly what the CSV download holds (resource
    numbers, fixed words and dates, SPEC-006 AC10) and is removed at the
    end of the request.

## References

- ResourceSpace release 11.0 r30336: `include/database_functions.php`
  `ps_query()` (line 394: the whole result as an array).
- PHP 8.3: `php://temp` (in memory up to 2 MiB, then a temporary file).
- Plugin: `include/report.php` (`c2pa_check_report_build()`,
  `c2pa_check_report_rows()`, `c2pa_check_report_csv()`),
  `include/report_data.php` (`c2pa_check_report_rows_data()`),
  `pages/report.php`.
- SPEC-006 (AC5–AC7, AC10); measurement
  `docs/measurements/2026-12-08-performance.md`.
- Oracle for AC1: the SPEC-006 functions on the same rows read at once.

## Design sketch

```php
// include/report_data.php: one page of rows after $afterRef; null on failure.
function c2pa_check_report_rows_page(int $afterRef, int $limit): ?array;

// include/report.php: the builder takes pages and keeps the first $keep listed.
function c2pa_check_report_build(iterable $rows, int $keep = PHP_INT_MAX): array;
//   adds 'listed' => total number needing attention; 'list' holds at most $keep

// pages/report.php, CSV: one pass, each listed row written to php://temp;
// on a failed page the buffer is dropped and the header line sent.
```

## Privacy

No change in what is stored or shown. New: the CSV may pass through a
temporary file in PHP's temporary directory for the length of one request;
it holds the same as the download (no values) and is removed at the end
of the request.

## Open questions

- **Page size** — resolved 2026-12-08 by Maurice: 1 000, as proposed.
  Was: proposal 1 000 rows a query; 100 000 checked
  resources then take 100 queries. Larger pages use more memory, smaller
  ones more time.
- **Memory criterion** — resolved 2026-12-08 by Maurice: less than
  16 MiB difference, as proposed. Was: proposal "less than 16 MiB difference
  between 10 000 and 300 000". Alternative: a fixed ceiling, for example
  32 MiB above the start, which also depends on ResourceSpace's own use.
- **CSV through a temporary file** — resolved 2026-12-08 by Maurice:
  `php://temp`, sent when complete, as proposed. Was: proposal as above, so that a
  failure halfway never sends a partial CSV that looks complete.
  Alternative: send each page as it is read, keeping memory and disk
  lowest, and end a failed download with a last line `incomplete`, which
  a spreadsheet does not flag.

## Traceability

Filled when status becomes `implemented`.

| Acceptance criterion | Test (file :: name / group) | Source (file/symbol) |
|----------------------|-----------------------------|----------------------|
| AC1 | `tests/unit/ReportPagingTest.php` :: `ac1ThePageAndTheCsvAreTheSameForEveryPageSize` (2 500 rows; page sizes 1, 7, 1 000, 5 000; oracle: the SPEC-006 functions on all rows), `ac1AnEmptyLibraryGivesTheEmptyReport`; `tests/integration/report.sh` unchanged | `include/report.php` :: `c2pa_check_report_stream()`, `c2pa_check_report_build()` (`$keep`, `$onListed`, `listed`), `c2pa_check_report_csv_header()`, `c2pa_check_report_csv_line()`, `c2pa_check_report_csv_write()`; `pages/report.php` |
| AC2 | `tests/measurements/performance.sh report` (10 930, 100 930, 300 930 checked resources; CLI peak above the use after a reset); result in `docs/measurements/2026-12-08-report-memory.md`: page +2.7 MiB at every size, CSV +1.4 to +3.3 MiB | `include/report.php`, `include/report_data.php`, `pages/report.php` (step 1) |
| AC3 | `tests/unit/ReportPagingTest.php` :: `ac3*` (3 tests) | `include/report_data.php` :: `c2pa_check_report_rows_page()`; `include/report.php` :: `c2pa_check_report_stream()` |
| AC4 | `tests/unit/ReportPagingTest.php` :: `ac4*` (3 tests) | `include/report.php` :: `c2pa_check_report_stream()`, `c2pa_check_report_csv_write()`; `pages/report.php` (header line only) |
| AC5 | `tests/unit/ReportPagingTest.php` :: `ac5*` (2 tests) | `include/report.php` :: `c2pa_check_report_build()`, `c2pa_check_report_rows()` (`$total`) |
| AC6 | `tests/integration/report.sh` (SPEC-006 AC10 checks, unchanged) | `pages/report.php` (`php://temp/maxmemory:2097152`) |

Notes from implementation (step 1):

- The development database holds 1 521 checked resources, so
  `tests/integration/report.sh` reads the real report across a page
  boundary.
- Mutations: keeping every listed resource is caught by
  `ac5TheBuilderKeepsTheFirstListedAndCountsAll`; without the guard for a
  full page without a usable ref, `ac4AFullPageWithoutAUsableRefFailsInsteadOfLooping`
  never ends (stopped after 60 seconds).
- `c2pa_check_report_rows_data()` stays for the SPEC-006 measurement in
  `tests/measurements/performance.sh`, where step 2 keeps it as the
  comparison with SPEC-006.
- Step 2: a first measurement without `memory_reset_peak_usage()` gave
  +0.0 MiB for the paged runs, because `boot.php` had already set a higher
  peak; the script now resets the peak after start-up, and those numbers
  were discarded.
