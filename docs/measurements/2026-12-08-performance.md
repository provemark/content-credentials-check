# Performance on large files and a large library

**Date:** 2026-12-08. **Question (review item 5):** how long does the
plugin's work take, and how much memory does it use, on large files, in the
cron scan (SPEC-006) and in the report (SPEC-006) of a large library?
**Answer:** on images up to 100 megapixels the plugin adds about 0.15 s to
an upload and uses a few MiB; the cron scan checks about 20 small files a
second; the report's time is small but its memory grows with the library,
about 0.8 KiB per checked resource. Verifier v0.12.1 does not read TIFF.
TIFF with verifier 0.13.0: [`2026-12-08-verifier-0.13.0.md`](2026-12-08-verifier-0.13.0.md).
Report memory with paging (SPEC-010): [`2026-12-08-report-memory.md`](2026-12-08-report-memory.md).

## Environment

| Component | Version |
|---|---|
| ResourceSpace | release 11.0, SVN r30336 (`docker/`) |
| Container | PHP 8.3.6 (Apache: `memory_limit = 1G`, `max_execution_time = 300`, `upload_max_filesize = post_max_size = 100M`), ExifTool 12.76, 2 CPUs, 3.9 GiB, on Apple silicon (Docker Desktop) |
| Plugin | `c2pa_check` at commit `ff5a300`, provemark/c2pa-verifier v0.12.1 |
| Test images | synthetic (a plasma pattern scaled up, with noise, no metadata), made with ImageMagick 7.1.2; a signed copy of each made with c2patool 0.29.0 and a throw-away test signer created for this run and not kept |

## Method

`tests/measurements/performance.sh <files|scan|report> <outdir>`; the large
files stay in `<outdir>`, outside the repository.

1. **files**: per image, in the container, each in its own PHP process:
   SHA-256 of the file (as SPEC-002 stores it), the plugin's verification
   (`c2pa_check_verify_stream()`: time and peak memory above the start),
   and the plugin's ExifTool call (`c2pa_check_run_exiftool()`, median of
   3). Then three uploads of the 24-megapixel signed JPEG through the API
   with the plugin deactivated and three with it active.
2. **scan**: 200 small fixture copies (100 × A, 100 × D) and the large
   files uploaded with the plugin deactivated; then one run of
   `batch/cron.php` with it active.
3. **report**: synthetic resources (refs from 1 000 000, no files; 10 %
   with findings and a map position) added with plugin rows, first about
   10 000, then about 100 000; the report page, the CSV and the setup page
   requested as administrator; the report's functions run once more in a
   CLI process for their peak memory. The synthetic rows were removed
   afterwards (0 left).

## Results

### Per file (measured)

| File | Size | SHA-256 | Verification | Peak memory of verification | Plugin's verdict | ExifTool |
|---|---:|---:|---:|---:|---|---:|
| JPEG 12 MP, signed | 5.7 MB | 0.03 s | 0.10 s | 4 MiB | valid | 0.08 s |
| JPEG 24 MP, signed | 11.0 MB | 0.06 s | 0.07 s | 4 MiB | valid | 0.04 s |
| JPEG 50 MP, signed | 22.2 MB | 0.11 s | 0.13 s | 4 MiB | valid | 0.04 s |
| JPEG 100 MP, signed | 43.4 MB | 0.21 s | 0.23 s | 4 MiB | valid | 0.04 s |
| PNG 24 MP, signed | 131.4 MB | 0.65 s | 0.67 s | 4 MiB | valid | 0.05 s |
| TIFF 24 MP, signed (uncompressed) | 144.1 MB | 0.71 s | 0.01 s | 2 MiB | unsupported | 0.04 s |
| JPEG 12–100 MP, not signed | 5.6–43.3 MB | 0.03–0.22 s | 0.01–0.03 s | 7–10 MiB | none | 0.04 s |
| PNG 24 MP, not signed | 131.3 MB | 0.65 s | 0.02 s | 10 MiB | none | 0.05 s |

- Verification of a signed file takes about as long as hashing it: both
  read the whole file once (the signature covers every byte). Memory stays
  at a few MiB; the file is streamed, not loaded.
- ExifTool's time does not depend on the file size (it reads the metadata
  only); about 40 ms, mostly start-up.
- **TIFF:** c2patool reports the signed TIFF as Valid (untrusted signer);
  verifier v0.12.1 reports `format: unknown`, so the plugin stores
  `unsupported` ("This file format is not checked"). The verifier has no
  TIFF reader (`src/Container/`). Not a fault of the plugin; a gap in the
  verifier.

### Upload (measured)

24 MP signed JPEG (11 MB), three uploads each: 0.98–1.05 s with the plugin
deactivated, 1.14–1.17 s with it active: the plugin adds about 0.15 s.

### Cron scan (measured)

212 resources without rows (200 small, 8 large JPEGs, 4 left over from
earlier tests) were all checked in one cron run of 10.7 s, including
ResourceSpace's own cron jobs (0.2 s without plugin work, SPEC-006 step 1):
about 50 ms per resource, about 20 per second. The four PNG and TIFF files
of 131–144 MB were refused by ResourceSpace's upload (larger than
`post_max_size`), so they were not in the library.

### Report (measured)

| Resources | Report page | CSV | Setup page | Report in CLI: time, peak memory |
|---:|---:|---:|---:|---|
| 10 930 | 0.07 s (360 KB, 1000 rows shown) | 0.05 s (188 KB) | 0.07 s | 0.02 s, +8 MiB |
| 100 930 | 0.36 s (360 KB) | 0.31 s (1.6 MB) | 0.16 s | 0.25 s, +80 MiB (the query result alone +62 MiB) |

The synthetic findings are shorter than real ones: on average 16 bytes a
row against 149 bytes for the 917 real rows in this installation (496
bytes for real rows with findings).

## Reasoned, not measured

- **Scan per cron run:** at about 50 ms a resource, the 300-second budget
  covers about 6 000 small resources per run; large signed files take
  longer (about 0.5 s for a 100 MP JPEG: hash plus verification plus
  ExifTool), so about 600 of those. An hourly cron then gets through a
  library of 100 000 small files in less than a day.
- **Report memory:** about 0.8 KiB per checked resource with synthetic
  rows; with real findings about 0.95 KiB. One million checked resources
  would need about 1 GiB, the `memory_limit` of this installation: the
  page would then fail. Below about 500 000 there is room.
- **Files over 100 MB** are refused by ResourceSpace here, before the
  plugin; with a higher upload limit, a 1 GB file would take about 5 s to
  hash and as long again to verify if signed, and a few MiB of memory.

## What follows

- The report's memory is the only result that limits use on a large
  library; a spec could stream the rows instead of loading them all.
- The missing TIFF reader is for the verifier repository.
- Nothing else measured here calls for a change.
