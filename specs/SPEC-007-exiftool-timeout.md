# SPEC-007: A time limit on every ExifTool run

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

The plugin runs ExifTool in two places, both with PHP's `exec()` and no
time limit:

- `c2pa_check_run_exiftool()` in `include/privacy.php` (SPEC-003): `-j -G1
  -a` on the stored original, on every upload and, since SPEC-006, for
  every resource the cron scan checks;
- the default `$exiftoolVersion` in `c2pa_check_environment()`,
  `include/environment.php` (SPEC-001): `-ver`, on the setup page, once per
  upload and once per cron run.

If ExifTool hangs on a file (a damaged or hostile file, a file on a slow
network share), the upload request waits until the web server gives up,
and a cron run stops at that resource until cron's own time limit, so the
scan never gets past it. The plugin's work is optional for the upload;
it must not be able to hold it up.

### What ResourceSpace offers (release 11.0 r30336)

`run_command($command, $geterrors, $params, $timeout)`
(`include/general_functions.php` line 2102):

- with `$timeout` > 0 and the `timeout` utility present (found with
  `shell_exec('which timeout')` on each call), it prefixes the command with
  `timeout <seconds>`; otherwise, if `pcntl_fork` exists, it forks the PHP
  process and waits in a loop;
- it returns the output as one trimmed string and no exit status; after a
  timeout the output is empty or cut off.

Bundled code uses it with a timeout for some tools (`identify`, 30 s,
`include/image_processing.php` line 2731) and without one for ExifTool.

For the plugin this has three drawbacks: the exit status that
`c2pa_check_run_exiftool()` uses to tell a failure from a result is lost;
a timeout cannot be told apart from a failure; and the fallback forks the
web server's PHP process.

### Measured (2026-12-08, development container, PHP 8.3.6, `/bin/sh` is dash)

Started with `proc_open()` and stopped after 0.3 s with
`proc_terminate($process, 9)`:

| Command as given to `proc_open()` | Child process left running |
|-----------------------------------|----------------------------|
| `/usr/bin/sleep 41` (string)      | yes                        |
| `exec /usr/bin/sleep 42` (string) | no                         |
| `['/usr/bin/sleep', '43']` (list) | no                         |

A string command runs through `/bin/sh -c`; stopping the process stops the
shell, not the program it started. `get_utility_path('exiftool')` returns
a shell string (escaped path, possibly with options), so the plugin
prefixes it with `exec`.

## Scope

**In scope**

- One function `c2pa_check_run_limited(string $command, int $seconds):
  array{status: 'ok'|'failed'|'timeout', exit: ?int, output: string}` in a
  new `include/process.php`. It starts `exec <command>` with
  `proc_open()` (stdout a pipe, stderr to `/dev/null`, no stdin), reads
  stdout without blocking (`stream_select()`) until the process ends or
  the time is up, and on time-up stops it with `proc_terminate(…, 9)` and
  reports `timeout`. `ok` means exit status 0; `failed` means another exit
  status or that the process could not be started.
- `c2pa_check_run_exiftool()` uses it with **30 seconds** (the value
  ResourceSpace uses for `identify`). On `timeout` the privacy row gets
  status `error`, `error` = `exiftool_timeout`; on `failed` it stays
  `exiftool_failed` as now. The verification row is not affected.
- The ExifTool version check uses it with **10 seconds**. On `timeout` the
  check fails with the new reason `timed_out` ("Did not answer in time"),
  so the plugin is not operational and nothing is checked (SPEC-001).
- Test-only constants `C2PA_CHECK_TEST_EXIFTOOL_TIMEOUT` and
  `C2PA_CHECK_TEST_VERSION_TIMEOUT` (as SPEC-006's budget constant), so the
  integration tests take seconds.
- The panel's existing privacy error sentence covers `exiftool_timeout`;
  the administrator's reason line shows the code, as for other errors.
- English strings in `languages/en.php`.

**Out of scope** (each needs its own spec before it may be built)

- A time limit on the verifier, which runs inside PHP; measuring large
  files (review item 5).
- A limit on the size of ExifTool's output.
- Retrying resources whose row says `exiftool_timeout`.
- A setting for the time limits.
- Using `run_command()` (see open questions).

## Behavior

Unit tests for `c2pa_check_run_limited()` with small shell commands
(`printf`, `sleep`, `exit 3`) and for the decision logic with a fake
runner; integration tests with a stand-in ExifTool in the container (a
script in `/tmp` that answers `-ver` and, for `-j`, sleeps, fails or prints
a large output, depending on a marker), reached through `$exiftool_path`
in a temporary marked line in `docker/config.php`.

- **AC1 — Normal runs are unchanged**
  - Given the real ExifTool and fixtures A, B, C and D
  - When they are uploaded
  - Then the privacy rows are identical to those of the previous version
    (all existing integration tests pass unchanged), and the setup page
    shows the same ExifTool version.

- **AC2 — A hanging ExifTool does not hold up an upload**
  - Given a stand-in ExifTool whose `-j` sleeps 60 seconds and a time limit
    of 2 seconds
  - When a file is uploaded
  - Then the upload answers within 2 + 5 seconds, the resource exists with
    its file, the verification row is as usual, and the privacy row has
    status `error` and `error` = `exiftool_timeout`.
  - And afterwards no stand-in process is left running in the container.

- **AC3 — A hanging version check**
  - Given a stand-in ExifTool whose `-ver` sleeps 60 seconds and a time
    limit of 2 seconds
  - Then the setup page loads within 2 + 5 seconds and shows the ExifTool
    check failed with the reason "Did not answer in time"; an upload writes
    no plugin row (not operational); no stand-in process is left.

- **AC4 — The cron scan gets past a hanging file**
  - Given three resources without rows, the middle one making the stand-in
    sleep
  - When cron runs
  - Then the middle one gets `exiftool_timeout` and the other two are
    checked normally.

- **AC5 — Failures stay failures** *(error path)*
  - Given ExifTool exits with a non-zero status, prints something that is
    not JSON, or cannot be started
  - Then the privacy row says `exiftool_failed`, as now, and not
    `exiftool_timeout`.

- **AC6 — Large output does not stall**
  - Given a command that prints more than the pipe buffer (1 MiB) and then
    exits 0
  - Then `c2pa_check_run_limited()` returns `ok` with all of it, well within
    the limit. (A blocking read of one pipe while the process waits to
    write would otherwise hang until the time limit.)

- **AC7 — Read-only, nothing logged**
  - For every AC: no stored original changes, the plugin writes only its
    own tables, no path or file name is stored or logged, and no new PHP
    error-log entry appears.

## References

- ResourceSpace release 11.0 r30336: `include/general_functions.php`
  `run_command()` (line 2102, timeout handling lines 2132–2158);
  `include/image_processing.php` line 2731 (`identify`, 30 s).
- PHP 8.3 manual: `proc_open()`, `proc_terminate()`, `proc_get_status()`,
  `stream_select()`.
- Plugin: `include/privacy.php` `c2pa_check_run_exiftool()`,
  `c2pa_check_scan_resource()`; `include/environment.php`
  `c2pa_check_environment()`, `c2pa_check_exiftool()`; SPEC-001, SPEC-003,
  SPEC-006.
- Measured: the table above (orphaned child processes); ExifTool takes
  34–38 ms per fixture (SPEC-006 step 1).
- Reasoned: that 30 seconds is long enough for any normal ExifTool run on
  an image (measured on small fixtures only) and short enough for an
  upload.

## Design sketch

```php
// include/process.php
/** @return array{status: 'ok'|'failed'|'timeout', exit: int|null, output: string} */
function c2pa_check_run_limited(string $command, int $seconds): array;

// include/privacy.php
/** @return array<mixed>|'timeout'|null */
function c2pa_check_run_exiftool(string $command, string $path, ?int $seconds = null): array|string|null;
// c2pa_check_scan_resource(): 'timeout' → error 'exiftool_timeout'

// include/environment.php — default $exiftoolVersion via c2pa_check_run_limited(…, 10);
// c2pa_check_exiftool(): a timeout → reason 'timed_out'
```

## Privacy

No change: the same ExifTool output is read and the same categories and
places are stored. The command line holds the file path; it is not logged
or stored.

## Open questions

- **Own runner or `run_command()`** — resolved 2026-12-08 by Maurice: the
  plugin's own runner. Was: proposal: the plugin's own
  `c2pa_check_run_limited()`, because it keeps the exit status, tells a
  timeout apart, never forks the web server's PHP process and does not
  need the `timeout` utility. Against: it is code ResourceSpace already
  has in another form, and a reviewer of plugins may expect
  `run_command()`.
- **The two limits** — resolved 2026-12-08 by Maurice: 30 seconds for
  reading metadata, 10 for the version check, fixed.
- **Windows** — resolved 2026-12-08 with the approval, as proposed: no
  limit on Windows. Was: `exec` and `/dev/null` are POSIX. ResourceSpace
  supports Windows (`$config_windows`); the plugin has so far been
  developed and tested on Linux only. Proposal: on Windows, fall back to
  the current behaviour (no limit), stated in the README once there is
  one.

## Traceability

| Acceptance criterion | Test (file :: name / group) | Source (file/symbol) |
|----------------------|-----------------------------|----------------------|
| AC1 | all earlier integration tests, unchanged; `tests/unit/EnvironmentTest.php` :: `spec007Ac1TheDefaultVersionCheckReadsTheVersion`; `tests/unit/ProcessTest.php` :: `aCommandThatEndsGivesOkWithItsOutput`; `tests/integration/exiftool-timeout.sh` ("AC1 …") | `plugin/c2pa_check/include/privacy.php` :: `c2pa_check_run_exiftool()`; `include/environment.php` :: `c2pa_check_exiftool_version()` |
| AC2 | `tests/unit/ProcessTest.php` :: `ac2ACommandThatHangsIsStoppedAtTheLimitAndLeavesNothingRunning`, `ac2OutputBeforeTheTimeoutIsKept`; `tests/unit/PrivacyTest.php` :: `spec007Ac2AnExiftoolThatHangsGivesTimeoutAtTheLimit`, `spec007Ac2ExiftoolTimeoutIsItsOwnError`, `spec007TheDefaultLimitIs30Seconds`; `tests/integration/exiftool-timeout.sh` ("AC2 …") | `include/process.php` :: `c2pa_check_run_limited()`, `c2pa_check_exiftool_timeout()`; `include/privacy.php` :: `c2pa_check_scan_resource()` |
| AC3 | `tests/unit/EnvironmentTest.php` :: `spec007Ac3AVersionCheckThatTimesOutFailsWithItsOwnReason`, `spec007Ac3TheDefaultVersionCheckStopsAtTheLimit`; `tests/integration/exiftool-timeout.sh` ("AC3 …") | `include/environment.php` :: `c2pa_check_exiftool()`, `c2pa_check_exiftool_version()`; `include/process.php` :: `c2pa_check_version_timeout()` |
| AC4 | `tests/integration/exiftool-timeout.sh` ("AC4 …") | as AC2, through `include/library_scan.php` |
| AC5 | `tests/unit/ProcessTest.php` :: `aNonZeroExitGivesFailed`, `aCommandThatDoesNotExistGivesFailed`; `tests/unit/PrivacyTest.php` :: `spec007Ac5AnExiftoolThatFailsQuicklyIsStillNull`, `exiftoolFailureOrNonJsonIsNull`, `ac6ExiftoolFailureIsAnError`; `tests/integration/exiftool-timeout.sh` ("AC5 …") | `include/privacy.php` |
| AC6 | `tests/unit/ProcessTest.php` :: `ac6OutputLargerThanThePipeBufferArrivesWhole`, `ac6LargeOutputFollowedByAnErrorExitIsReadWhole` | `include/process.php` :: `c2pa_check_run_limited()` |
| AC7 | `tests/integration/exiftool-timeout.sh` ("AC7 …") | — |

Development environment: `docker/docker-compose.yaml`. All checks:
`tools/check.sh --integration`.

Notes from implementation:

- The scope said the administrator's reason line shows the code "as for
  other errors". That was inaccurate: the panel shows a reason line for
  verification errors only; a privacy error shows the general sentence,
  for `exiftool_failed` as for `exiftool_timeout`. Nothing was added; the
  code is in the database and the report (SPEC-006) lists the resource.
- The command must be one simple command, because the runner prefixes
  `exec`; ExifTool's command always is. The unit tests wrap compound
  commands in `sh -c`.
- On macOS `/bin/sh` (bash) already execs a single command, so a missing
  `exec` prefix is not visible in the unit tests there; the integration
  test (Linux, dash) catches it ("no stand-in process left").
- The stand-in ExifTool hangs only on the plugin's own arguments, so
  ResourceSpace's own ExifTool calls during the upload are not held up.
- A limit below 1 second counts as 1 second.
- Windows (no limit) is not tested.
