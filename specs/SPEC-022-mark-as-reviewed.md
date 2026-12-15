# SPEC-022: Mark a resource as reviewed

| Field      | Value                                             |
|------------|---------------------------------------------------|
| Status     | implemented                                       |
| Author     | Maurice van Loon                                  |
| Approved   | Maurice van Loon, 2026-12-11                      |
| Supersedes | —                                                 |

> Lifecycle: `draft` → maintainer approves → `approved` → tests-first →
> `implemented` (Traceability filled). No implementation code while `draft`.
> Only the Traceability section of an `approved` spec may change without a new
> approval; everything else needs a proposed amendment.

## Problem

The report lists the resources that need attention (SPEC-006). An
administrator who has looked at one, and decided that it may stay as it is,
cannot say so: it stays in the list, between those nobody has looked at. The
list never gets shorter, however much work is done.

A later spec, a warning or a block at download, needs the same answer: has
somebody looked at this resource?

## Scope

**In scope**

1. **The mark.** An administrator can mark a listed resource as reviewed on
   its own page, and take the mark away. The panel says who did it and when.
2. **What it holds for.** The file and the findings that the administrator
   had in front of them. With another file, or with something new in it, the
   resource needs review again. Nothing is done to the mark itself then; it
   no longer counts, and a new one replaces it.
3. **The report and the CSV:** "To review", "Reviewed" or "All".

*Something new* is one of:

| | What |
|---|---|
| a | another SHA-256 of the checked file |
| b | a kind of data, or a place of it, that was not there at the review |
| c | the map position has been copied, and had not been |
| d | the verdict is now "do not verify" or "error", and was another |

Less than before (a finding that is gone) is not new. Neither is another
profile: the data are the same, only their level differs. Nor is an expired
certificate: that is a matter of time.

**Out of scope** (each needs its own spec before it may be built)

- A warning or a block at download or sharing.
- Marking several resources at once; a free text; a history of marks.
- Removing or changing anything in a file or a ResourceSpace field.
- A search for reviewed resources in ResourceSpace.

## Behavior

- **AC1 — Marking** *(unit and integration)*
  - Given a listed resource that nobody has reviewed, when an administrator
    presses "Mark as reviewed" on its page, then the page says that it has
    been reviewed, by whom and when, and offers to take the mark away.
  - "Needs review again" is said when there is a mark that no longer counts.
  - A resource that the report would not list has no button.
- **AC2 — Taking it away** *(integration)*
  - The page is as it was before AC1, and the row is gone.
- **AC3 — Something new** *(unit and integration)*
  - Each of a to d makes the resource need review again. Each of these does
    not: the same file checked again, a finding that is gone, another
    profile, an expired certificate.
- **AC4 — What the administrator saw** *(unit and integration)* *(error path)*
  - If the file or the findings have changed since the page was shown, the
    mark is refused: nothing is stored, and the page says that the resource
    has changed and must be looked at again.
- **AC5 — Who may** *(integration)* *(error path)*
  - Only an administrator (permission `a`) who may open the resource, with a
    POST and ResourceSpace's CSRF token. A user, a share link, a GET, no
    session, no token, a resource that does not exist, or input that is not
    a number: nothing is stored.
  - Users who are not administrators see nothing of marks.
- **AC6 — The report and the CSV** *(unit and integration)*
  - "To review" is the choice to begin with; "Reviewed" and "All" are the
    others. It combines with the level and the collection, and the CSV has
    the same resources as the page.
  - The page says how many of the listed resources are to review and how
    many have been reviewed. The counts above the list do not change.
  - The CSV has one more column at the end, `reviewed_at`: the date and time
    of a mark that counts, otherwise empty. It does not say who.
  - With anything else as the choice, it is "To review".
- **AC7 — Without the marks** *(unit and integration)* *(error path)*
  - When marks cannot be read, the panel is shown without them, and the
    report lists everything and says that it does not know what has been
    reviewed. The upload and the check do not read them.
- **AC8 — Deleting** *(unit and integration)*
  - When ResourceSpace removes a resource, its mark is removed. A user who
    is removed is shown as "a former user".
- **AC9 — Nothing else changes** *(integration)*
  - Marking changes the plugin's new table only: no file, no resource, no
    other table of the plugin.
- **AC10 — Time** *(measurement)*
  - In a library of 100 000 resources with 100 000 marks the report takes at
    most twice what it took (0.302 s, SPEC-020), and at most 8 MiB.

## References

- SPEC-004 (panel), SPEC-006 and SPEC-010 (report, read in pages), SPEC-018
  (queries and tables), SPEC-019 (levels; the form with a CSRF token),
  SPEC-020 (collections).
- ResourceSpace 11.0 r30336, read: `include/authenticate.php` refuses a POST
  without its CSRF token; `delete_user()`, `include/user_functions.php`,
  removes the user's row.
- Reasoned: the plugin writes its rows with `REPLACE INTO`, so a column in
  one of the two present tables would be lost at each check. Hence a table
  of its own.

## Design sketch

Illustrative only.

```
table c2pa_check_review
resource     int, primary key
file_sha256  char(64)    the file that was reviewed
places       text        "location:file+manifest;rights:file": kinds and places
map          tinyint     whether the map position had been copied
verdict      varchar(20)
user         int         ResourceSpace's number of the user
reviewed_at  datetime
```

- `include/review.php`: `c2pa_check_review_counts(array $mark, array $now): bool`,
  pure, for the panel and the report alike.
- `pages/review.php`: POST only; sends the administrator back to the
  resource's page. The form carries a hash of what was shown (AC4).
- The report reads the marks in a query of its own for each page of 1 000
  resources, so that a failure there leaves the report whole (AC7).

Three steps: (1) the table, the rule and deleting (AC3, AC8); (2) the
resource's page (AC1, AC2, AC4, AC5, AC9); (3) the report and the CSV (AC6,
AC7, AC10).

## Privacy

New: the number of the ResourceSpace user who reviewed a resource, and when.
That is data about a colleague's work. It is stored for as long as the mark
exists, shown to administrators on the resource's page, and not in the
report, the CSV or a log. The stored kinds and places are the report's: no
values.

## Open questions

All resolved by Maurice van Loon, 2026-12-11: as proposed.

1. **Who did it.** Proposed: store it and show it. Colleagues then know whom
   to ask.
2. **What the report begins with.** Proposed: "To review".
3. **One at a time.** Proposed: yes, on the resource's own page, where the
   findings are. Marking a whole list invites marking without looking.
4. **A free text with the mark.** Proposed: no. Sooner or later it holds the
   personal data that the mark is about.
5. **Wording.** Proposed:

   | English | Dutch |
   |---|---|
   | Mark as reviewed | Markeer als beoordeeld |
   | Reviewed by %u on %d. | Beoordeeld door %u op %d. |
   | Take the mark away | Markering weghalen |
   | Reviewed before, but something new has been found since. Needs review again. | Eerder beoordeeld, maar er is sindsdien iets nieuws gevonden. Opnieuw beoordelen. |
   | This resource has changed since the page was shown. Look at it again. | Deze bron is gewijzigd sinds u de pagina opende. Bekijk de bron opnieuw. |
   | To review / Reviewed / All | Te beoordelen / Beoordeeld / Alles |
   | a former user | een voormalige gebruiker |
   | It cannot be read which resources have been reviewed. All are shown. | Niet te lezen welke bronnen zijn beoordeeld. Ze worden allemaal getoond. |

## Traceability

Filled when status becomes `implemented`.

| Acceptance criterion | Test (file :: name / group) | Source (file/symbol) |
|----------------------|-----------------------------|----------------------|
| AC1 | `tests/unit/ReviewPageTest.php` :: `ac1*`; `tests/integration/review.sh` (AC1) | `include/review.php` :: `c2pa_check_render_review()`; `include/review_data.php`; `hooks/view.php` :: `c2pa_check_view_review()`; `pages/review.php` |
| AC2 | `tests/unit/ReviewPageTest.php` :: `ac2*`; `tests/integration/review.sh` (AC2) | `include/review_data.php` :: `c2pa_check_review_post()` |
| AC3 | `tests/unit/ReviewTest.php`; `tests/integration/review.sh` (AC3) | `include/review.php` :: `c2pa_check_review_state()`, `c2pa_check_review_counts()` |
| AC4 | `tests/unit/ReviewPageTest.php` :: `ac4*`; `tests/integration/review.sh` (AC4) | `include/review.php` :: `c2pa_check_review_token()`; `include/review_data.php` :: `c2pa_check_review_store()` |
| AC5 | `tests/unit/ReviewPageTest.php` :: `ac5*`; `tests/integration/review.sh` (AC5) | `pages/review.php`; `include/review_data.php`; `include/panel.php` |
| AC6 | `tests/unit/ReviewReportTest.php` :: `ac6*`; `tests/integration/review.sh` (AC6), `report.sh`, `collection-report.sh` | `include/report.php`; `include/report_data.php` :: `c2pa_check_report_rows_marked()`; `pages/report.php` |
| AC7 | `tests/unit/ReviewPageTest.php` :: `ac7*`; `tests/unit/ReviewReportTest.php` :: `ac7*`; `tests/integration/review.sh` (AC7) | `hooks/view.php`; `include/report.php` :: `c2pa_check_report_with_marks()` |
| AC8 | `tests/unit/DeleteHookTest.php`; `tests/unit/ReviewPageTest.php` :: `ac8*`; `tests/integration/delete-resource.sh`, `review.sh` (AC8) | `include/delete_hook.php`; `include/review.php` |
| AC9 | `tests/integration/review.sh` (AC9) | `include/review_data.php` |
| AC10 | `tests/measurements/collection-report.sh`; `docs/measurements/2026-12-11-reviewed-report.md` | `include/report_data.php` |

Steps 1 to 3 built 2026-12-11.

## Amendment 1 — who reviewed, on the privacy officer's page

| Field    | Value                         |
|----------|-------------------------------|
| Status   | approved                      |
| Proposed | 2026-12-15                    |
| Approved | Maurice van Loon, 2026-12-15  |

When approved, the paragraph below replaces this spec's Privacy section;
that text stays as the record of what was approved and built.

### Problem

SPEC-032 (approved 2026-12-15) makes a page for the privacy officer that
says, per reviewer, how many resources they reviewed and between which
dates. This spec's Privacy section says who reviewed is "not in the report,
the CSV or a log". The officer needs it to see who looked at what; Maurice
decided on 2026-12-15 that the page shows the full name.

### Changes

- The Privacy section names SPEC-032's page as the one place, besides the
  resource's page, where who reviewed is shown.
- No acceptance criterion changes: the report and the CSV still show the
  date of a review and not who (AC6).

### Privacy, revised

New: the number of the ResourceSpace user who reviewed a resource, and when.
That is data about a colleague's work. It is stored for as long as the mark
exists, shown to administrators on the resource's page and, as a full name
with counts and dates, on the privacy officer's page of SPEC-032; not in the
report, the CSV or a log. The stored kinds and places are the report's: no
values.

### Open questions

- None.

## Amendment 2 — several resources together

| Field    | Value                         |
|----------|-------------------------------|
| Status   | approved                      |
| Proposed | 2026-12-15                    |
| Approved | Maurice van Loon, 2026-12-15, with SPEC-033 |

### Problem

A mark could be made only on the resource's own page. SPEC-033 (approved
2026-12-15) adds a page on which up to 100 resources are marked in one go.

### Changes

- A mark can also be made on the page of SPEC-033, under the same rules:
  the file and findings that were shown (AC4), and access to the resource
  (AC5). What a mark means, and when it no longer counts, does not change.
- The table `c2pa_check_review` has one more column, `together`: how many
  resources were marked in that go; 1 for a mark made on the resource's own
  page and for every mark from before.
- The panel's line says "Reviewed by … on …, together with 39 others." for
  a mark made with others (AC1).
- Out of scope no longer names marking several resources at once, as far as
  SPEC-033 does it. Its answer to open question 3 takes the place of this
  spec's.

### Privacy, addition

Stored with each mark: how many resources were marked in that go. See the
Privacy section of SPEC-033.

### Open questions

- None.

## Amendment 3 — who may, by permission

| Field    | Value                         |
|----------|-------------------------------|
| Status   | approved                      |
| Proposed | 2026-12-15                    |
| Approved | Maurice van Loon, 2026-12-15, with SPEC-034 |

Where this spec says "administrators" or "permission `a`", the table in
SPEC-034 holds.

### Changes

AC5 and AC8: who may review (`c2pa_review` or `a`) can mark and take marks
away, under the same rules. Who may only read sees by whom and when, and no
button.

### Open questions

- None.
