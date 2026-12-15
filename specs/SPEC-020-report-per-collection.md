# SPEC-020: Report per collection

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

The report (SPEC-006) is about the whole library. Files are shared and
published per collection: a press set, an exhibition, a delivery to a
client. Whoever is about to share one wants to know what is in that set. In
the report of the whole library its resources stand among thousands of
others, and the page shows the first 1000 only.

## Scope

**In scope**

1. **The report of one collection:** `pages/report.php?collection=<number>`.
   The same report, with every number, the list and the CSV about the
   resources in that collection only. The choice of a level (SPEC-019)
   works within it.
2. **The way to it:** an item "Content Credentials report" in
   ResourceSpace's own menu with the actions of a collection, for
   administrators.
3. **On the page:** the collection's name and number, and a link to the
   report of the whole library.
4. **A warning** when resources in the collection have not been checked
   yet: the report cannot say anything about those.

**Out of scope** (each needs its own spec before it may be built)

- Collections within a featured collection (open question 3).
- Any other selection: by search, resource type, date or workflow state.
- The report for users who are not administrators (open question 2).
- Checking a collection on demand; cron checks what is not yet checked.
- A warning or a block at the moment of sharing or downloading (version 2).
- Alternative files.

## Behavior

- **AC1 — Only this collection** *(integration)*
  - Given a collection with some of the library's resources
  - Then every number, the list, its total and the CSV equal what the test
    works out itself from the database for exactly those resources, with
    and without a chosen level. A resource that is in the collection twice
    counts once. One in the deleted state, or with a `ref` of 0 or lower,
    is not counted, as in the report of the library.
- **AC2 — The library report stays the same** *(unit and integration)*
  - Without `collection` in the address nothing changes: not the numbers,
    the list or the CSV.
- **AC3 — The choice stays within the collection** *(unit and integration)*
  - The links to the levels and to the CSV keep the collection; the link to
    the whole library drops it. The CSV's columns do not change; its file
    name is `c2pa-check-report-collection-<number>.csv`.
- **AC4 — Never the wrong report** *(unit and integration; error path)*
  - With a `collection` that is not a positive whole number, that does not
    exist, or that this administrator may not open according to
    ResourceSpace (`collection_readable()`), the page shows one and the same
    sentence and no number or list, and the CSV's address gives that page
    instead of a file. It never silently shows the whole library.
- **AC5 — Not yet checked** *(unit and integration)*
  - With one or more unchecked resources that have a file in the
    collection, the page says how many; with none the sentence is absent.
    It is not shown in the report of the library, which has the number in
    its table.
- **AC6 — Empty** *(integration)*
  - A collection without resources gives a page that says so, not "No
    resource needs attention".
- **AC7 — The menu** *(unit and integration)*
  - An administrator finds the item in the actions of a collection; it
    opens the report of that collection. The other items stay as they
    are. A user who is not an administrator, or somebody with an external
    share link, does not find it, and no query runs for them.
- **AC8 — Administrators only, read-only** *(integration)*
  - Without permission `a` or without a session the address is refused, as
    the report is now. Opening it changes no table and no file.
- **AC9 — Memory and time** *(measurement)*
  - In a library of 100 000 resources, the report of a collection of 1000
    stays within SPEC-010's bound and takes no longer than the report of
    the whole library.
- **AC10 — The name is only text** *(unit)*
  - A collection's name with HTML, quotes or text from right to left is
    shown as text. The name is not in the CSV, its file name or a log.

## References

- ResourceSpace 11.0 r30336, `include/collections_functions.php`:
  `collection_readable()` (who may open a collection: its owner, those it
  is shared with, everyone for a public one, permissions `h` and `R`),
  `get_collection()`, `compile_collection_actions()` with the hook
  `render_actions_add_collection_option` (line 4366);
  `include/render_functions.php`: `render_actions()`, whose script opens the
  address in `data-url` for an item it does not know.
- `dbstruct/table_collection_resource.txt`: no unique key on collection and
  resource, hence "counts once" in AC1.
- `include/search_functions.php`: the contents of a smart collection (a
  saved search) are brought up to date when it is opened in ResourceSpace,
  not by the report. The report shows the contents as last stored.
- SPEC-006 and SPEC-010 (the report), SPEC-018 (the plugin's own queries),
  SPEC-019 (levels).

## Design sketch

Illustrative only.

```php
// include/report_data.php: the one place that says which resources count
function c2pa_check_report_scope_where(?int $collection = null): array;
// ... AND r.ref IN (SELECT resource FROM collection_resource WHERE collection = ?)

// hooks/all.php: the menu
function HookC2pa_checkAllRender_actions_add_collection_option(...)
```

Two steps: (1) the report of a collection through its address (AC1 to AC6,
AC8 to AC10); (2) the menu (AC7).

## Privacy

Nothing new is read from a file or stored. The page shows the collection's
name, a ResourceSpace text that this administrator can already open. An
administrator who may not open somebody's collection does not learn its name
or whether it exists.

## Open questions

All resolved by Maurice van Loon, 2026-12-10: as proposed.

1. **The way to it.** Proposed: the menu with a collection's actions. The
   alternative, a list to choose from on the report page, would be long in
   a large library and needs its own search.
2. **Who.** Proposed: administrators only (permission `a`), and of them
   those who may open the collection. Opening it to the collection's owner
   would change who sees personal data, in every spec until now
   administrators only.
3. **Featured collections.** Proposed: only the resources in the collection
   itself, not those of collections below it. A featured collection that
   only holds others then says that it holds no resources.
4. **The name on the page.** Proposed: yes, on the page only.
5. **Wording.** Proposed:

   | What | English | Dutch |
   |---|---|---|
   | menu | Content Credentials report | Content Credentials-rapport |
   | heading | Collection | Collectie |
   | link | Report of the whole library | Rapport van de hele bibliotheek |
   | not available | This collection does not exist, or you may not open it. | Deze collectie bestaat niet, of u mag deze niet openen. |
   | not checked, one | 1 resource in this collection has not been checked yet. This report says nothing about it. | 1 bron in deze collectie is nog niet gecontroleerd. Dit rapport zegt daar niets over. |
   | not checked, more | %n resources in this collection have not been checked yet. This report says nothing about them. | %n bronnen in deze collectie zijn nog niet gecontroleerd. Dit rapport zegt daar niets over. |
   | empty | This collection holds no resources itself. | Deze collectie bevat zelf geen bronnen. |

## Traceability

Filled when status becomes `implemented`.

| Acceptance criterion | Test (file :: name / group) | Source (file/symbol) |
|----------------------|-----------------------------|----------------------|
| AC1 | `tests/unit/CollectionReportTest.php` :: `ac1*`; `tests/integration/collection-report.sh` (AC1) | `include/report_data.php` :: `c2pa_check_report_scope_where()`; `pages/report.php` |
| AC2 | `tests/unit/CollectionReportTest.php` :: `ac2*`; `tests/integration/collection-report.sh` (AC2); `tests/integration/report.sh` | `include/report_data.php`; `pages/report.php` |
| AC3 | `tests/unit/CollectionReportTest.php` :: `ac3*`; `tests/integration/collection-report.sh` (AC3) | `include/report.php` :: `c2pa_check_report_rows()`, `c2pa_check_report_csv_name()`; `pages/report.php` |
| AC4 | `tests/unit/CollectionReportTest.php` :: `ac4*`; `tests/integration/collection-report.sh` (AC4) | `include/report_data.php` :: `c2pa_check_report_collection()`; `pages/report.php` |
| AC5 | `tests/unit/CollectionReportTest.php` :: `ac5*`; `tests/integration/collection-report.sh` (AC5) | `include/report.php` :: `c2pa_check_report_collection_heading()` |
| AC6 | `tests/unit/CollectionReportTest.php` :: `ac6*`; `tests/integration/collection-report.sh` (AC6) | `include/report.php` :: `c2pa_check_report_collection_heading()`; `pages/report.php` |
| AC7 | `tests/unit/CollectionReportTest.php` :: `ac7*`; `tests/integration/collection-report.sh` (AC7) | `hooks/all.php` :: `HookC2pa_checkAllRender_actions_add_collection_option()` |
| AC8 | `tests/integration/collection-report.sh` (AC8) | `pages/report.php` |
| AC9 | `tests/measurements/collection-report.sh`; `docs/measurements/2026-12-11-collection-report.md` | `include/report_data.php` :: `c2pa_check_report_rows_page()` |
| AC10 | `tests/unit/CollectionReportTest.php` :: `ac10*`; `tests/integration/collection-report.sh` (AC10) | `include/report.php` :: `c2pa_check_report_collection_heading()` |

Steps 1 and 2 built 2026-12-11.

## Amendment 1 — who may, by permission

| Field    | Value                         |
|----------|-------------------------------|
| Status   | approved                      |
| Proposed | 2026-12-15                    |
| Approved | Maurice van Loon, 2026-12-15, with SPEC-034 |

Where this spec says "administrators" or "permission `a`", the table in
SPEC-034 holds.

### Changes

AC7, AC8 and open question 2: the report of a collection, and the item in the
collection's menu, are for who may read and may open the collection. The owner
of a collection gets nothing by owning it.

### Open questions

- None.
