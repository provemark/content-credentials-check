# Report memory with paging (SPEC-010)

**Date:** 2026-12-08. **Question (SPEC-010 AC2):** does the report's peak
memory still grow with the library once it reads in pages of 1 000?
**Answer:** no. From about 10 000 to about 300 000 checked resources the
page stays at +2.7 MiB and the CSV goes from +1.4 to +3.3 MiB; the single
query of SPEC-006 went from +8.4 to +223.3 MiB over the same libraries.

## Environment

As in [`2026-12-08-performance.md`](2026-12-08-performance.md): ResourceSpace
11.0 r30336 in `docker/`, PHP 8.3.6, `memory_limit = 1G`; plugin at commit
`6deee07` (SPEC-010 step 1), provemark/c2pa-verifier v0.13.0.

## Method

`tests/measurements/performance.sh report <outdir>`:

- Synthetic resources with plugin rows were added in three steps, to about
  10 000, 100 000 and 300 000 (refs from 1 000 000, no files), next to the
  930 real ones of this installation. 10 % have findings of real length
  (five entries, about 500 bytes; real rows with findings here averaged
  496 bytes) and a map position, so 10 % are listed. Removed afterwards
  (0 left).
- At each size: the report page, the CSV and the setup page requested as
  administrator (time and size); then three CLI runs, each in its own PHP
  process, of SPEC-006's single query (`c2pa_check_report_rows_data()`,
  build, CSV string), SPEC-010's pages for the page
  (`c2pa_check_report_stream()`, 1 000 a page, 1 000 kept), and SPEC-010's
  CSV into `php://temp` (`c2pa_check_report_csv_write()`), as
  `pages/report.php` does.
- Peak memory: `memory_reset_peak_usage()` after `boot.php`, then
  `memory_get_peak_usage()` minus the use at that point. A first run
  without the reset showed +0.0 MiB for the paged runs, because
  ResourceSpace's start-up had already set a higher peak; those numbers
  were discarded.

## Results (measured)

| Checked resources | Listed | SPEC-006 single query | SPEC-010 page | SPEC-010 CSV |
|---:|---:|---|---|---|
| 10 930 | 1 348 | 0.02 s, +8.4 MiB | 0.02 s, +2.7 MiB | 0.02 s, +1.4 MiB |
| 100 930 | 10 348 | 0.23 s, +74.1 MiB | 0.20 s, +2.7 MiB | 0.20 s, +2.2 MiB |
| 300 930 | 30 348 | 0.85 s, +223.3 MiB | 0.62 s, +2.7 MiB | 0.68 s, +3.3 MiB |

Over HTTP:

| Checked resources | Report page | CSV | Setup page |
|---:|---:|---:|---:|
| 10 930 | 0.06 s (470 KB) | 0.05 s (126 KB) | 0.07 s |
| 100 930 | 0.32 s (470 KB) | 0.23 s (1.0 MB) | 0.20 s |
| 300 930 | 1.00 s (470 KB) | 0.67 s (3.0 MB) | 0.54 s |

- AC2: the difference between the smallest and the largest library is
  0.0 MiB for the page and 1.9 MiB for the CSV, below the 16 MiB of the
  criterion.
- At about 100 000 the report page took 0.32 s, against 0.36 s in the
  SPEC-006 measurement: reading in 100 pages costs no measurable time.
- The CSV's growth is the `php://temp` buffer, which holds up to 2 MiB in
  memory before it moves to a temporary file.

## Reasoned, not measured

- The single query grew by about 0.75 KiB per checked resource; at that
  rate a library of about 1.4 million would reach 1 GiB. The paged report
  does not depend on the library's size for memory; its time grows
  linearly, about 3.3 s per million checked resources for the page.
- The setup page's time grows with the library too (0.54 s at 300 930):
  its scope and re-check counts are single aggregate queries, not
  memory-bound.
