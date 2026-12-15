# SPEC-024: Search in ResourceSpace

| Field      | Value                                             |
|------------|---------------------------------------------------|
| Status     | implemented                                       |
| Author     | Maurice van Loon                                  |
| Approved   | Maurice van Loon, 2026-12-11                      |
| Supersedes | —                                                 |

## Problem

The report lists the resources that need attention, with a link to each.
What ResourceSpace can do with many resources at once (put them in a
collection, edit them together, change who may see them, download them)
starts from a search, and the report is not a search. An administrator with
200 photos that hold a GPS location has to open 200 pages.

ResourceSpace lets a plugin add a search of its own
(`include/search_functions.php` :: `search_special()`, hook
`addspecialsearch`).

## Scope

**In scope**

- Searches for administrators, by level, by kind of personal data, and for
  files that do not verify or whose certificate has expired.
- A link from the report to the search of the chosen level.
- English and Dutch.

**Out of scope** (each needs its own spec before it may be built)

- "Not reviewed" in a search (open question 1).
- A field in ResourceSpace's advanced search.
- Anything done to the resources found: that is ResourceSpace's own.

## Behavior

- **AC1 — The searches** *(unit and integration)*
  - Typed in ResourceSpace's search box, by an administrator:

    | Search | Finds resources |
    |---|---|
    | `!c2pahigh`, `!c2pamedium`, `!c2palow` | whose highest level in the chosen profile is that one, as in the report |
    | `!c2pakind:<kind>` | with that kind of personal data; `<kind>` is one of the plugin's own names, for example `location`, `person_name` |
    | `!c2painvalid` | that do not verify |
    | `!c2paexpired` | with the verdict certificate expired |

- **AC2 — ResourceSpace's rules hold** *(unit and integration)*
  - ResourceSpace's own filter and joins are part of every one of these
    searches: the rights of the user, the resource types, the workflow state
    and further search words all limit what is found. An administrator
    whose own group may not see a resource does not find it.
  - A test compares, for an administrator with a search filter and one
    without, what is found with what an ordinary search finds.
- **AC3 — Only administrators** *(unit and integration)* *(error path)*
  - For a user without permission `a`, through a share link and through the
    API, the plugin adds nothing: ResourceSpace treats the words as if the
    plugin were not there.
- **AC4 — Anything else** *(unit)* *(error path)*
  - A search that starts with `!c2pa` but is not in the table, such as
    `!c2pakind:unknown`, is left to ResourceSpace in the same way. No text
    from the search reaches a query.
- **AC5 — The link** *(unit and integration)*
  - The report has a link "Show in ResourceSpace": with a level chosen, to
    the search of that level. Without a level, for "All" levels, there is no
    link. In the report of a collection there is none.
  - The search finds what ResourceSpace shows by default, so possibly fewer
    resources than the report counts: no archived ones, and none of which
    the workflow state is not searched. The link says so.
- **AC6 — The title** *(integration)*
  - Above the results stands what was searched for, in words:
    "Personal data: High".
- **AC7 — The plugin's tables cannot be read** *(unit and integration)* *(error path)*
  - Without one of the tables that the search reads, it finds nothing, and
    the page is shown. An ordinary search never reads a table of the plugin.
- **AC8 — Time** *(measurement)*
  - In a library of 100 000 resources a search takes at most 1 second.
- **AC9 — Nothing is changed** *(integration)*
  - Searching changes no table of the plugin and no resource.

## References

- SPEC-006 and SPEC-010 (report), SPEC-018 (queries and tables), SPEC-019
  (levels and profiles), SPEC-020 (collections).
- ResourceSpace 11.0 r30336: `include/search_functions.php` ::
  `search_special()`, `search_filter()`; `include/do_search.php`;
  `include/search_title_processing.php` (hook `addspecialsearchtitle`).
- Examples in ResourceSpace: `plugins/museumplus/hooks/all.php` adds
  ResourceSpace's filter (`$sql_filter`); `plugins/consentmanager/hooks/all.php`
  does not, and so finds resources that the user's rights exclude. This plugin
  follows the first.
- Reasoned: both examples were read, not run. Whether "select all" and "edit
  all" work on these searches, and whether ResourceSpace leaves `:` and `_`
  in a search alone, is measured in step 1, before anything is built.

## Design sketch

Illustrative, not binding.

- `hooks/all.php`: `HookC2pa_checkAllAddspecialsearch()`, which is called for
  every search: it looks at the first characters and returns at once when
  they are not `!c2pa`.
- The kinds are looked for in the stored findings with `LIKE`, with the
  plugin's own fixed words. No new table or column.

Two steps: (1) measure, then the searches (AC1 to AC4, AC7 to AC9); (2) the
link and the title (AC5, AC6).

## Privacy

Nothing new is stored. What a search finds shows which resources hold
personal data, so only administrators get an answer. An administrator can
put the results in a collection, or in a collection that ResourceSpace keeps
up to date (a smart collection), and share that; then others see which
resources are in it. The name of the collection is the administrator's own.

## Open questions

All resolved by Maurice van Loon, 2026-12-11: as proposed.

1. **"Not reviewed".** Whether a mark counts is worked out in PHP, by
   comparing the findings then and now (SPEC-022); a search is one SQL query.
   Proposed: not now. The search of a level also finds what has been
   reviewed. Whoever needs the difference puts the results in a collection
   and opens the report of that collection, which begins with "To review".
2. **Names.** Proposed: the ones in AC1. English in both languages, as
   ResourceSpace's own (`!last`, `!collection`).
3. **Wording.** Proposed:

   | English | Dutch |
   |---|---|
   | Show in ResourceSpace | Tonen in ResourceSpace |
   | Archived resources, and others that a normal search leaves out, are not shown. | Gearchiveerde bronnen, en andere die een gewone zoekopdracht overslaat, worden niet getoond. |
   | Personal data: %s | Persoonsgegevens: %s |
   | Content Credentials: %s | Content Credentials: %s |

## Traceability

Filled when status becomes `implemented`.

| Acceptance criterion | Test (file :: name / group) | Source (file/symbol) |
|----------------------|-----------------------------|----------------------|
| AC1 | `tests/unit/SearchTest.php` :: `ac1*`; `tests/integration/search.sh` (AC1) | `include/search.php` :: `c2pa_check_search_asked()`, `c2pa_check_search_resources()`; `hooks/all.php` :: `HookC2pa_checkAllAddspecialsearch()` |
| AC2 | `tests/unit/SearchTest.php` :: `ac2*`; `tests/integration/search.sh` (AC2) | `include/search.php` :: `c2pa_check_search_query()` |
| AC3 | replaced by AC10 | — |
| AC4 | `tests/unit/SearchTest.php` :: `ac4*`; otherwise replaced by AC10 | `include/search.php` :: `c2pa_check_search_resources()` |
| AC5 | `tests/unit/SearchPageTest.php` :: `ac5*`; `tests/integration/search.sh` (AC5) | `include/report.php` :: `c2pa_check_report_rows()`; `pages/report.php` |
| AC6 | `tests/unit/SearchPageTest.php` :: `ac6*`; `tests/integration/search.sh` (AC6) | `include/search.php` :: `c2pa_check_search_title()`; `hooks/all.php` :: `HookC2pa_checkAllAddspecialsearchtitle()` |
| AC7 | `tests/unit/SearchTest.php` :: `ac7*`; `tests/integration/search.sh` (AC7) | `include/search.php` :: `c2pa_check_search_readable()` |
| AC8 | `tests/measurements/search.sh`; `docs/measurements/2026-12-11-special-search.md` | `include/search.php` :: `c2pa_check_search_resources()` |
| AC9 | `tests/integration/search.sh` (AC9) | `include/search.php` |
| AC10 (amendment 1) | `tests/unit/SearchTest.php` :: `ac10*`; `tests/unit/SearchPageTest.php` :: `ac10*`; `tests/integration/search.sh` (AC10) | `include/search.php` :: `c2pa_check_search_allowed()`, `c2pa_check_search_query()` |

Steps 1 and 2 built 2026-12-11.

## Amendment 1 — a search that is not answered finds nothing

| Field    | Value                         |
|----------|-------------------------------|
| Status   | implemented                   |
| Proposed | 2026-12-11                    |
| Approved | Maurice van Loon, 2026-12-11  |

The text above stays as the record of what was approved. This replaces what
AC3 and AC4 say about leaving a search to ResourceSpace.

### Problem

Measured in step 1 (`docs/measurements/2026-12-11-special-search.md`): a
special search that no plugin answers finds the whole library. After a
misspelt `!c2pakind:locatoin`, "edit all" would change every resource.

### Change

- **AC10 — Nothing, not everything** *(unit and integration)* *(error path)*
  - A search that starts with `!c2pa`, in small letters or capitals, finds
    nothing when its first word is not in the table of AC1, or when it does
    not come from an administrator: no permission `a`, a share link, or the
    API. Every other search is left alone.

### What follows from it

- A smart collection of such a search is searched again by whoever opens it.
  Opened by someone who is not an administrator it becomes empty, until an
  administrator opens it. The remark on smart collections under Privacy no
  longer holds. Read in the source, not run; off by default in ResourceSpace.
- While the plugin is not active ResourceSpace finds the whole library for
  these words. The plugin cannot prevent that.

## Amendment 2 — who may, by permission

| Field    | Value                         |
|----------|-------------------------------|
| Status   | approved                      |
| Proposed | 2026-12-15                    |
| Approved | Maurice van Loon, 2026-12-15, with SPEC-034 |

Where this spec says "administrators" or "permission `a`", the table in
SPEC-034 holds.

### Changes

AC3: the searches are answered for who may read; still not through a share
link or the API. What ResourceSpace would not show them stays left out.

### Open questions

- None.
