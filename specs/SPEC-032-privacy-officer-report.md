# SPEC-032: A report for the privacy officer

| Field      | Value                                             |
|------------|---------------------------------------------------|
| Status     | implemented                                       |
| Author     | Maurice van Loon                                  |
| Approved   | Maurice van Loon, 2026-12-15                      |
| Supersedes | —                                                 |

> Lifecycle: `draft` → maintainer approves → `approved` → tests-first →
> `implemented` (Traceability filled). No implementation code while `draft`.
> Only the Traceability section of an `approved` spec may change without a new
> approval; everything else needs a proposed amendment.

## Problem

The report of SPEC-006, SPEC-020 and SPEC-022 is a work list: which
resources still need attention, with a CSV to work through. A privacy
officer asks other questions. GDPR article 5(2) makes the organisation
answerable for how it handles personal data, and article 39 has the officer
monitor that. For a library of photos the officer wants to know, on one date:

- how much personal data the files carry, of which kinds and levels;
- how much of it has been looked at, and by whom;
- what the organisation does about it when files leave ResourceSpace: the
  download setting of SPEC-026 to SPEC-030, and what that means for the
  files still to be reviewed;
- what the plugin cannot see or stop (SPEC-026's limits, the time before a
  file is checked);
- whether files can be tied to one camera or signer (SPEC-031).

All of this is in the plugin's tables and settings, but spread over the
setup page, the report and each resource's panel, in the words of someone
who works on the files. Nothing puts it together as one dated page that an
administrator can print or save and hand over.

`PROPOSAL.md` names this for version 3: "reports for the privacy officer".

The plugin does not record what was downloaded, by whom, or in which form.
ResourceSpace does record downloads itself (`resource_log` with type `d`,
written by `pages/download.php`), but not whether the plugin sent the
original, a cleaned copy or a signed copy. This report therefore says what
a download *would* get today, not what was sent in the past.

## Scope

**In scope**

- A page of its own, for administrators (permission `a`), opened from the
  report and from the setup page, for the library or one collection (as
  SPEC-020), in English and Dutch, laid out for printing (or saving as PDF
  with the browser).
- Its parts, each with a short explanation in plain words:
  1. **Heading:** the date and time it was made, the scope (library or
     collection with its name), the plugin's and the verifier's version, the
     profile (SPEC-019).
  2. **Checked:** resources in scope, checked, not yet checked, without a
     file (SPEC-006).
  3. **Personal data:** per kind and per level, how many resources; the
     number whose GPS location became the map position (SPEC-005).
  4. **Reviewed:** how many resources are still to review and how many are
     reviewed (SPEC-022); per reviewer, the full name as ResourceSpace shows
     it, how many resources in scope they reviewed, and the dates of the
     first and the last; a reviewer whose account is gone is "a removed
     user".
  5. **Downloads:** the download setting (off, warn, block, clean, clean and
     sign, with *link to the original* and *unchanged*), and for the
     resources still to review, how many a user's download would give: the
     original with a warning, nothing (blocked), a cleaned copy, a signed
     copy, a linked copy; how many are blocked because their format cannot
     be cleaned. The limits of SPEC-026 in one list.
  6. **Tied together:** the numbers of SPEC-031 AC6, or that comparing is off
     and why (SPEC-031 AC7).
  7. **What this report does not say:** that it shows the state on its date,
     not what was downloaded before; that values are never shown; that the
     levels are the plugin's own choice, not a legal assessment.

**Out of scope** (each needs its own spec before it may be built)

- A record of downloads: which user received which form of which file. It
  would add personal data about colleagues and recipients; ResourceSpace's
  own log already has who downloaded what.
- Counting ResourceSpace's own download log for the resources to review.
- A history: the same report for an earlier date.
- A permission for a privacy officer who is not an administrator.
- A PDF made by the plugin; the browser's print is used.
- Values of any kind (SPEC-003; SPEC-023 stays the only way to see one).

## Behavior

- **AC1 — The page** *(integration)*
  - Given an administrator and a library with checked resources
  - When they open the page for the library
  - Then it shows the seven parts above in that order, with the date and
    time, the plugin's and the verifier's version and the profile; each
    number equals the count made from the plugin's tables in the test; it
    contains no value, no fingerprint and no file name

- **AC2 — A collection** *(integration)*
  - Given a collection of resources, some outside it with personal data
  - When the page is opened for that collection
  - Then every number counts only the resources in it, and the heading
    names the collection; a collection that does not exist or that this
    administrator may not open gives the sentence of SPEC-020 AC4 and
    nothing else, never the library

- **AC3 — Reviewers** *(unit and integration)*
  - Given resources reviewed by two administrators, one of whom was removed
    afterwards, and a mark that no longer counts (SPEC-022 AC3)
  - When the page is opened
  - Then the first is listed by full name with their number and dates, the
    second as "a removed user"; the mark that no longer counts is not
    counted as reviewed; no username, e-mail address or user number appears

- **AC4 — Downloads** *(unit and integration)*
  - Given each download setting in turn, and resources to review in JPEG
    and in a format that cannot be cleaned
  - When the page is opened
  - Then it names the setting and says, for the resources to review, how
    many a user's download would give in each form, as SPEC-026 to SPEC-030
    decide it for one resource; with signing chosen but not working, they
    count as blocked (SPEC-029 AC5)

- **AC5 — Printing** *(integration)*
  - Given the page
  - When it is printed
  - Then ResourceSpace's menus and the plugin's links are left out by a
    print style sheet, and each part starts with its heading

- **AC6 — Not for others** *(integration; error path)*
  - Given a user who is not an administrator, an external share link, or no
    session
  - When they open the page
  - Then they get ResourceSpace's refusal and none of the report

- **AC7 — Something cannot be read** *(unit and integration; error path)*
  - Given that one of the plugin's tables, or the user table, cannot be read
  - When the page is opened
  - Then the parts that need it say that it could not be read, the others
    are shown, and no error reaches the page or the log

- **AC8 — Read-only** *(integration)*
  - Given the page was opened
  - Then no table, setting or file has changed, and nothing about the page
    or its contents was written to a log

- **AC9 — Texts** *(unit and integration)*
  - The page in English and Dutch; the links from the report and the setup
    page; a section in the README, and its privacy section updated.

## References

- Regulation: GDPR (EU 2016/679) article 5(2) (accountability), article 39
  (tasks of the data protection officer). Reasoned, not legal advice.
- ResourceSpace 11.0: `pages/download.php` logs a download with
  `resource_log($ref, LOG_CODE_DOWNLOADED, ...)` (`LOG_CODE_DOWNLOADED` is
  `d` in `include/definitions.php`), after the hook `modifydownloadpath`
  through which this plugin sends a copy, but without saying which file
  was sent; `include/collections_functions.php`
  `collection_readable()` as in SPEC-020; the user table's `fullname` for
  the name shown.
- The plugin's own: SPEC-006 and SPEC-020 (scope and counts), SPEC-019
  (levels and profile), SPEC-022 (marks, `reviewed_by`, `reviewed_at`),
  SPEC-026 to SPEC-030 (`c2pa_check_guard_resource()`, what a download
  gets), SPEC-031 (groups).
- Oracle: counts made in the integration test straight from the tables, as
  `tests/lib/report.sh` does for the report.

## Design sketch

Illustrative only.

```php
// pages/officer.php?collection=<ref>: administrators only; read-only
// include/officer.php (pure: what to show, from the numbers)
function c2pa_check_officer_downloads(string $mode, bool $signs, bool $link, array $toReview): array;
    // ['warned' => n, 'blocked' => n, 'blocked_format' => n, 'cleaned' => n, 'signed' => n, 'linked' => n]
function c2pa_check_render_officer(array $parts, array $lang): string;
// include/officer_data.php (queries; each part may be null: could not be read)
function c2pa_check_officer_reviewers(?int $collection): ?array; // [['name' => ?string, 'count' => n, 'first' => d, 'last' => d]]
```

`pages/officer.php` joins the plugin's pages in
`tests/integration/plugin-http.sh` (SPEC-001 AC12), as `pages/review.php`
and `pages/values.php` did.

The counts per kind and level, and the scope, come from the functions the
report already uses (`c2pa_check_report_scope()`,
`c2pa_check_report_stream()`), so that the two never disagree.

## Privacy

New on a page: the full name of each administrator who reviewed resources,
with how many and between which dates. SPEC-022 kept the reviewer out of
the report on purpose; this page is where an officer needs it, so it is
shown here, to administrators only, and nowhere else (not in the report,
the CSV or a log). It is data about colleagues' work. Nothing new is
stored. The page shows counts and names of kinds, never a value, never a
fingerprint, never a file name. A printed or saved copy leaves
ResourceSpace: the page says so in its last part.

## Open questions

- **Names of reviewers.** Proposal: the full name, as above. Alternative:
  counts only, without names, which keeps SPEC-022's choice. *Decided by
  Maurice, 2026-12-15: the full name.*
- **SPEC-022.** Showing who reviewed on this page changes what SPEC-022's
  Privacy section promises ("not in the report"). Proposal: an amendment
  to SPEC-022 with this spec, naming this page as the one exception.
  *Decided by Maurice, 2026-12-15: as proposed (SPEC-022 amendment 1).*
- **Download forms.** Proposal: the forms a user's download would get, as
  above, without counting ResourceSpace's own download log. *Decided by
  Maurice, 2026-12-15: as proposed.*
- **Where it is opened.** Proposal: a link on the report and on the setup
  page; not in the collection's menu, which keeps one item. *Decided by
  Maurice, 2026-12-15: as proposed.*

## Traceability

Filled when status becomes `implemented`. Every acceptance criterion maps to at
least one test; every source file maps back to this spec.

| Acceptance criterion | Test (file :: name / group) | Source (file/symbol) |
|----------------------|-----------------------------|----------------------|
| AC1 | `tests/unit/OfficerTest.php` :: ac1*, `tests/unit/OfficerContentTest.php` :: ac1* (group SPEC-032); `tests/integration/officer.sh` (AC1) | `pages/officer.php`; `include/officer.php` `c2pa_check_officer_plugin_version()`, `c2pa_check_officer_add_kinds()`, `c2pa_check_render_officer_heading()`, `_checked()`, `_personal()`, `_same()`, `_limits()` |
| AC2 | `tests/unit/OfficerTest.php` :: ac2TheHeadingOfACollection; `tests/integration/officer.sh` (AC2) | `pages/officer.php`; `include/report_data.php` `c2pa_check_report_collection()`, `c2pa_check_report_scope_where()` |
| AC3 | `tests/unit/OfficerReviewTest.php` :: ac3*; `tests/integration/officer.sh` (AC3) | `include/report_data.php` `c2pa_check_report_rows_marked()` (with who); `include/officer_data.php` `c2pa_check_officer_names()`; `include/officer.php` `c2pa_check_officer_add_review()`, `c2pa_check_officer_reviewers()`, `c2pa_check_render_officer_reviewed()` |
| AC4 | `tests/unit/OfficerDownloadTest.php` :: ac4*; `tests/integration/officer.sh` (AC4) | `include/officer.php` `c2pa_check_officer_download_state()`, `_download_form()`, `_add_download()`, `_add_download_row()`, `c2pa_check_render_officer_downloads()`; `include/officer_data.php` `c2pa_check_officer_unchecked_rows()`; `include/report_data.php` `c2pa_check_report_rows_page()` (with extension) |
| AC5 | `tests/unit/OfficerContentTest.php` :: ac5*; `tests/integration/officer.sh` (AC5); printed to PDF with headless Chrome, 2026-12-15 | `css/print.css`; `include/officer.php` `c2pa_check_render_officer_print()` |
| AC6 | `tests/integration/officer.sh` (AC6); `tests/integration/plugin-http.sh` | `pages/officer.php` |
| AC7 | `tests/unit/OfficerTest.php`, `OfficerReviewTest.php`, `OfficerDownloadTest.php`, `OfficerContentTest.php` :: ac7*; `tests/integration/officer-errors.sh` | `pages/officer.php`; the render functions of `include/officer.php`; `include/officer_data.php` |
| AC8 | `tests/integration/officer.sh` (AC8, and after each download setting); `tests/integration/officer-errors.sh` (the error log) | `pages/officer.php` |
| AC9 | `tests/unit/OfficerTest.php` :: ac9*, `OfficerReviewTest.php`, `OfficerDownloadTest.php`, `OfficerContentTest.php` :: ac9InDutch; `tests/integration/officer.sh` (AC9); `tests/integration/dutch-strings.sh` | `languages/en.php`, `nl.php` (`c2pa_check_officer_*`); `include/officer.php` `c2pa_check_render_officer_link()`; `pages/report.php`; `pages/setup.php`; `README.md` |

Counts made from the tables: `tests/lib/report.sh`. That comparing is off without
a key (part 6) is tested at unit level only: changing `$scramble_key` would change
ResourceSpace's own sessions.

## Amendment 1 — how many were reviewed together

| Field    | Value                         |
|----------|-------------------------------|
| Status   | approved                      |
| Proposed | 2026-12-15                    |
| Approved | Maurice van Loon, 2026-12-15, with SPEC-033 |

### Problem

Since SPEC-033 (approved 2026-12-15) an administrator can mark up to 100
resources in one go. The privacy officer should be able to tell such marks
from those made one at a time.

### Changes

- AC3: the list of reviewers has one more column, "Together with others":
  how many of that reviewer's resources were marked in a go of more than
  one. Accounts that are gone are added up in it too.

### Privacy, addition

The column says something about how a colleague works. It is shown to
administrators only, like the rest of the page. See SPEC-033.

### Open questions

- None.

## Amendment 2 — who may, by permission

| Field    | Value                         |
|----------|-------------------------------|
| Status   | approved                      |
| Proposed | 2026-12-15                    |
| Approved | Maurice van Loon, 2026-12-15, with SPEC-034 |

Where this spec says "administrators" or "permission `a`", the table in
SPEC-034 holds.

### Changes

AC6 and the scope: the privacy officer's page is for who may read, so that a
privacy officer can open it without administrator's rights. Where it says that
a resource is reviewed "when an administrator has marked them so", it now says
"when someone with permission to do so has marked them so".

### Open questions

- None.
