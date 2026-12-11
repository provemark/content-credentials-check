# SPEC-018: Database errors never reach the upload

| Field      | Value                                             |
|------------|---------------------------------------------------|
| Status     | implemented                                       |
| Author     | Maurice van Loon                                  |
| Approved   | Maurice van Loon, 2026-12-10                      |
| Supersedes | —                                                 |

> Lifecycle: `draft` → maintainer approves → `approved` → tests-first →
> `implemented` (Traceability filled). No implementation code while `draft`.
> Only the Traceability section of an `approved` spec may change without a new
> approval; everything else needs a proposed amendment.

## Problem

SPEC-002 AC8 says the plugin never lets its own failure reach an upload. On
2026-12-10 it did: in the development ResourceSpace every upload returned
HTTP 400 until a lock file was deleted by hand.

What happens, read in ResourceSpace 11.0 r30336
(`include/database_functions.php`):

1. When a query fails, whatever the reason, `ps_query()` calls
   `check_db_structs()`, which compares the whole database, core and
   plugins, with the `dbstruct` folders and adds what is missing. That is
   how the plugin's tables and columns come to exist.
2. `check_db_structs()` first sets a lock, `database_update_in_progress`.
   When the lock is already there, it prints "Upgrade in progress" and
   calls `exit()`.
3. When adding a column fails, the lock is not cleared. It lasts four hours
   (`$process_locks_max_seconds`).

The plugin makes ResourceSpace's error handler throw while it works, and
catches everything. But `exit()` cannot be caught. So a failed query **of
the plugin** ends the upload, or the page, when another request holds the
lock.

| When | Status |
|---|---|
| A column cannot be added; from then on every upload fails | measured 2026-12-10 (a test artefact: the table had reached InnoDB's maximum row size) |
| Two uploads at once, right after an update of the plugin that brings a new column: the first adds it, the second finds the lock | reasoned |
| Any other failing plugin query while the lock is held, such as SPEC-016's name that a `utf8` connection refuses; every upload of such a file runs the whole structure check | reasoned |

`ps_query()` has a parameter for this, `$dbstruct`: with `false` a failing
query does not start the structure check. Measured (2026-12-10, a query for
a column that does not exist, error handler throwing): the plugin gets an
exception it can catch, and no lock is set.

## Scope

**In scope**

1. **No plugin query starts the structure check.** Every query goes through
   one function that calls `ps_query()` with `$dbstruct` `false`. The two
   `ps_value()` calls, which lack that parameter, become such queries.
2. **The plugin adds its own tables and columns.** It compares its two
   tables with its own `dbstruct` folder, and when something is missing
   calls ResourceSpace's `CheckDBStruct()` for that folder only, with the
   error handler throwing. No lock is set, and nothing of the core or of
   another plugin is touched. When two requests do this at once, one can
   get "Duplicate column"; the plugin then simply looks again.
3. **When:** at an upload, in cron and on the setup page; at most once per
   request; and only when something is missing. Never on the resource page
   or the report, which only read.
4. **When it does not work**, the plugin is not operational (SPEC-001), so
   the upload continues and nothing is stored, as for a missing ExifTool.
   Cron picks those resources up later (SPEC-006). The setup page gets a
   sixth requirement, "Database tables", that says so.
5. **An unfinished transaction** of `CheckDBStruct()` is rolled back when it
   fails.

**Out of scope** (each needs its own spec before it may be built)

- The same weakness in ResourceSpace itself: a failing query of the core or
  of another plugin still starts the structure check, for the plugin's
  tables too. Reporting it upstream is a separate decision (open
  question 2).
- The other places where `ps_query()` calls `exit()`: "Server shutdown in
  progress", "Too many tables", a database that cannot be reached.
- Deleting locks of ResourceSpace.

## Behavior

- **AC1 — The upload survives a missing column** *(integration; error path)*
  - Given a plugin column that is missing and cannot be added, and the lock
    present
  - When a file is uploaded
  - Then the upload succeeds (HTTP 204), the plugin stores nothing, and the
    lock file is as it was.
- **AC2 — No lock of the plugin's making** *(integration; error path)*
  - Given the same without the lock: after the upload, a visit to the
    resource page, the report and the setup page, and a cron run, there is
    no lock file.
- **AC3 — Missing parts are added** *(integration)*
  - Given both tables dropped, or one column: the first upload adds them and
    stores its rows as now. Other plugins' and core tables are unchanged.
- **AC4 — Two at once** *(unit)*
  - Given adding fails because another request was first, and the columns
    are there when the plugin looks again: it goes on as normal.
- **AC5 — The setup page says so** *(unit and integration)*
  - With a missing column that cannot be added the requirement "Database
    tables" fails and the plugin is not operational, in English and Dutch;
    otherwise it passes. No SQL or database error is shown.
- **AC6 — Every query** *(unit)*
  - No file of the plugin calls `ps_query()`, `ps_value()` or `ps_array()`
    except the one function, and that passes `$dbstruct` `false`.
- **AC7 — Readers only read** *(unit and integration)*
  - The resource page and the report never add anything. With a missing
    column the resource page shows no panel and no error.
- **AC8 — Afterwards** *(cron)*
  - When the column can be added again, the next cron run adds it and checks
    the resources that were skipped.
- **AC9 — Cost** *(integration)*
  - With nothing missing, an upload makes at most one query more than now.

## References

- ResourceSpace 11.0 r30336: `include/database_functions.php`
  (`ps_query()`, `check_db_structs()`, `CheckDBStruct()`,
  `db_rollback_transaction()`, `errorhandler()`),
  `include/general_functions.php` (`is_process_lock()`),
  `include/render_functions.php` (`show_upgrade_in_progress()`).
- MariaDB, `innodb` error log of the development database, 2026-12-10:
  "Cannot add an instantly dropped column … row size is 8257 which is
  greater than maximum allowed size (8126 bytes)".
- SPEC-001 (operational or not), SPEC-002 (AC8), SPEC-006, SPEC-016 (the
  row stored without the name, unchanged).
- Oracle: the HTTP status of the upload, the lock file in
  `filestore/tmp/process_locks/`, and `SHOW COLUMNS`.

## Design sketch

Illustrative only.

```php
// include/database.php
function c2pa_check_query(string $sql, array $parameters = []): array;   // ps_query(..., dbstruct: false)
function c2pa_check_tables_ready(bool $add): bool;  // compare; when $add and something is missing: CheckDBStruct()
```

To make a column impossible to add, the test gives the plugin's table a
view's place or takes the `ALTER` right from the database user of the
development ResourceSpace, and puts it back afterwards.

Two steps: (1) the one query function, the own structure check, upload and
cron (AC1 to AC4, AC6 to AC9, without the setup page); (2) the setup page
(AC5 and its part of AC2).

## Privacy

Nothing new is read, stored, shown or logged. Database error messages,
which can quote a value, are caught and not kept, as before.

## Open questions

1. **Wording** (resolved, approved as written by Maurice van Loon,
   2026-12-10):
   - "Database tables" / "Databasetabellen";
   - reason: "A table or column is missing and could not be added" / "Een
     tabel of kolom ontbreekt en kon niet worden toegevoegd".
2. **Report it to ResourceSpace?** (non-blocker). That a failed column leaves
   the lock in place, and that a second request is cut off during an
   upload, are weaknesses of ResourceSpace itself. Proposed: decide after
   this is built; a report is public, so only on Maurice van Loon's
   explicit word.

## Traceability

Filled when status becomes `implemented`.

| Acceptance criterion | Test (file :: name / group) | Source (file/symbol) |
|----------------------|-----------------------------|----------------------|
| AC1 | `tests/unit/DatabaseTest.php` :: `ac1*`; `tests/integration/database-errors.sh` (AC1) | `include/database.php` :: `c2pa_check_tables_ready()`; `include/upload_hook.php` :: `c2pa_check_upload_hook()`, `c2pa_check_rescan_resource()`; `include/library_scan.php` :: `c2pa_check_cron_scan()` |
| AC2 | `tests/integration/database-errors.sh` (AC2) | `include/database.php` :: `c2pa_check_query()`, `c2pa_check_tables_ready()` |
| AC3 | `tests/unit/DatabaseTest.php` :: `ac3*`; `tests/integration/database-errors.sh` (AC3) | `include/database.php` :: `c2pa_check_tables_ready()`, `c2pa_check_tables_complete()` |
| AC4 | `tests/unit/DatabaseTest.php` :: `ac4AnotherRequestWasFirst` | `include/database.php` :: `c2pa_check_tables_ready()` |
| AC5 | `tests/unit/DatabaseTest.php` :: `ac5*`; `tests/integration/database-errors.sh` (AC5) | `include/environment.php` :: `c2pa_check_with_tables()`; `pages/setup.php`; `languages/en.php`, `languages/nl.php` |
| AC6 | `tests/unit/DatabaseTest.php` :: `ac6*` | `include/database.php` :: `c2pa_check_query()` |
| AC7 | `tests/unit/DatabaseTest.php` :: `ac7TheResourcePageAndTheReportAddNothing`; `tests/integration/database-errors.sh` (AC7) | `hooks/view.php`; `include/report_data.php` |
| AC8 | `tests/integration/database-errors.sh` (AC8) | `include/library_scan.php` :: `c2pa_check_cron_scan()` |
| AC9 | `tests/unit/DatabaseTest.php` :: `ac9WithNothingMissingOneQueryMorePerRequest` | `include/database.php` :: `c2pa_check_tables_ready()` (compared once per request) |
| AC10 | `tests/unit/DatabaseTest.php` :: `ac10*`; `tests/integration/database-errors-debug-log.sh` (AC10) | `include/database.php` :: `c2pa_check_with_exceptions()`, `c2pa_check_query()`, `c2pa_check_tables_ready()` |
| AC11 | `tests/integration/database-errors-debug-log.sh` (AC11) | `include/database.php` :: `c2pa_check_with_exceptions()` |

Step 1 (queries, upload, cron) and step 2 (setup page) built 2026-12-10. AC9
is tested at unit level, by counting the queries.

## Amendment 1 — also while ResourceSpace's debug log is on

| Field    | Value                         |
|----------|-------------------------------|
| Status   | implemented                   |
| Proposed | 2026-12-11                    |
| Approved | Maurice van Loon, 2026-12-11  |

The text above stays as the record of what was approved.

### Problem

Measured 2026-12-11: with ResourceSpace's debug log on, 10 checks of
`tests/integration/database-errors.sh` failed, among them both uploads
(AC1, AC2). The log is off by default, but an administrator switches it on
when something is wrong.

`debug()` (`include/general_functions.php`, ResourceSpace 11.0 r30336) ends
with `unset($GLOBALS["use_error_exception"])`, and `ps_query()` calls it
before the query. That undoes what the plugin set, so the error ends the
request instead of being thrown.

### Change

- **AC10 — The debug log makes no difference** *(unit and integration)*
  *(error path)*
  - During every query of the plugin, and while it adds its own tables, the
    debug log is off and errors throw. Afterwards all three settings are as
    they were, also when the query fails.
  - `tests/integration/database-errors.sh` also runs with the debug log on,
    in every full check.
- **AC11 — The plugin's own queries are not in the debug log**
  *(integration)*. The other queries still are.

### What follows from it

- Who looks for a fault of the plugin in the debug log does not find its
  queries there. The log no longer gets the findings the plugin stores
  either.

### Out of scope

- The functions of ResourceSpace that the plugin calls between its queries:
  with the debug log on they can still undo the setting for what is not a
  query of the plugin.
- Reporting the fault to ResourceSpace: public, so only on Maurice van
  Loon's explicit word.
