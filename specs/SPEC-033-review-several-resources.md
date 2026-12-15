# SPEC-033: Review several resources together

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

A resource can be marked as reviewed only on its own page (SPEC-022). An
archive that starts using the plugin has thousands of photos already, and
the report lists every one with personal data in it. Opening each page and
pressing a button is not work that anyone will finish. Meanwhile the
download setting of SPEC-026 to SPEC-030 acts on every file with level High
that has not been reviewed: choosing "block" then closes much of the archive,
and stays that way.

SPEC-022 left this out on purpose (its open question 3): "Marking a whole
list invites marking without looking." That risk is real, and it has a
consequence: a marked file is downloaded as it is, with the GPS location or
the name in it. This spec therefore does not add a button "mark
everything". It makes looking fast: resources with the same kinds of data
together, with their pictures, at most 100 at a time, and it records that a
mark was made this way.

## Scope

**In scope**

1. **A page "Review together"** for administrators, opened from the report,
   for the library or one collection (SPEC-020).
2. **Groups.** The page begins with the resources to review, grouped by what
   was found: the same kinds of data, the same verdict, and whether the map
   position was copied. Each group has its highest level and its number.
3. **One group, at most 100 at a time,** lowest number first: for each
   resource its preview, number, title, and where each kind was found. Each has a
   box, not ticked to begin with; one button ticks all on the page.
4. **Marking the ticked ones** under the rules of SPEC-022, each resource on
   its own: the same file and findings as were shown, and access to it.
5. **Undoing the last go,** directly after it.
6. **The record:** the mark holds how many resources were marked in that go.
   The resource's panel and the privacy officer's page say so.

**Out of scope** (each needs its own spec before it may be built)

- Marking more than 100 resources with one press, a whole group or a whole
  collection; marking from ResourceSpace's search results.
- Marking by a rule ("camera serial numbers are always fine"), or files that
  are uploaded later.
- Reviewing without permission `a`.
- A free text with a mark; a history of marks (as SPEC-022).
- Changing a file, a ResourceSpace field, or what a mark means.

## Behavior

- **AC1 — The groups** *(unit and integration)*
  - Given resources to review in scope, when an administrator opens the page
    without a group, then each group is listed once with its kinds in the
    report's words, its verdict when that is why it needs review, the copied
    map position, its highest level under the chosen profile, and its number
    of resources. High comes first; within a level, the largest group first.
  - The numbers add up to the report's "To review" for the same scope.
  - A reviewed resource is in no group. One whose mark no longer counts is.
- **AC2 — One group** *(unit and integration)*
  - Given a group of 250, then the page shows the 100 with the lowest
    numbers, none ticked, with the total, and a link to the next 100.
  - Each shows its preview (or that there is none), its number as a link to
    its page, its title, and per kind the places: file metadata, Content
    Credentials, ingredient. Never a value that was found.
  - A resource that the administrator may not open is not shown; the page
    says how many were left out.
  - When the group's level is High and the download setting is block, clean,
    or clean and sign, the page says above the button that users can
    download these originals as they are once they are marked. With off or
    warn they already can, and the sentence is not there.
- **AC3 — Marking** *(unit and integration)*
  - Given 40 of 100 ticked, when the button is pressed, then those 40 have a
    mark as SPEC-022 makes it, all with the same date and time; the others
    have none; and the page says "40 marked" and shows what is left.
  - On the report, the resource's page, the privacy officer's page and at
    download, these marks count as those of SPEC-022 do.
- **AC4 — What the administrator saw** *(unit and integration)* *(error path)*
  - A ticked resource whose file or findings changed since the page was shown
    is not marked; the others are. The page says how many were refused and
    lists their numbers.
- **AC5 — Refused** *(unit and integration)* *(error path)*
  - Nothing is stored for: a user without permission `a`, a share link, no
    session, a GET, no CSRF token, the plugin not active, more than 100
    resources, or one entry in the request that is not a number with its
    token. With nothing ticked, the page says so.
  - A group or collection in the address that does not exist is said to be
    unavailable; it is never taken as the whole library.
- **AC6 — The database refuses** *(unit and integration)* *(error path)*
  - When the marks cannot be stored, none of that go is stored, and the page
    says so. When marks or findings cannot be read, the page offers nothing
    to tick and says so.
- **AC7 — Undoing** *(unit and integration)*
  - Directly after a go the page offers "Take these marks away". It removes
    the marks that this administrator made in that go, and no other: not a
    mark made since by someone else.
  - A mark that no longer counted and was replaced does not come back; the
    resource needs review again, as before.
- **AC8 — The record** *(unit and integration)*
  - The resource's panel says "Reviewed by … on …, together with 39 others."
    A mark made on the resource's own page says what it said before.
  - The privacy officer's page has one more column in the list of reviewers:
    how many of their resources were reviewed together with others.
  - Marks from before this spec count as made one at a time.
- **AC9 — Nothing else changes** *(integration)*
  - Only `c2pa_check_review` changes: no file, no resource, no ResourceSpace
    field, no other table of the plugin. Nothing is written to a log.
- **AC10 — Size and time** *(measurement)*
  - In a library of 100 000 resources to review, the groups take at most
    twice the time of the report without its list, and at most 8 MiB; a page
    of 100 at most 1 s more than that. Marking 100 takes at most 1 s.
- **AC11 — Language** *(unit)*
  - Every text is there in English and Dutch.

## References

- SPEC-022 (the mark, what it holds for, the token), SPEC-010 (the report
  read in pages), SPEC-019 (levels), SPEC-020 (collections), SPEC-026 (what
  a mark changes at download), SPEC-032 (the privacy officer's page).
- ResourceSpace 11.0 r30336, read: `get_resource_access()` and
  `get_resource_path()` in `include/resource_functions.php`;
  `include/authenticate.php` refuses a POST without its CSRF token;
  `include/database_functions.php` runs `check_db_structs()`, which adds a
  plugin's missing columns, when a query fails on one.
- Measured: PHP's `max_input_vars` in the development container is 1000, its
  default. PHP drops what is beyond it without an error, so a form must stay
  far below that; 100 boxes with one value each do.
- Reasoned: one `REPLACE INTO` with all rows is stored whole or not at all
  (InnoDB); to be tested in step 1. That people look when they are shown
  100 pictures at a time is an assumption; only use by an institution can
  tell.

## Design sketch

Illustrative only.

```
table c2pa_check_review, one more column
together   int, default 1    how many resources were marked in that go
```

- `include/review_many.php`, pure: `c2pa_check_review_group(array $row)`
  gives the group of a row; the list of groups; the page.
- `include/review_many_data.php`: reads with `c2pa_check_report_stream()`
  and `c2pa_check_report_rows_marked()`, so that the page and the report
  cannot disagree; stores and undoes.
- `pages/review_many.php`: GET shows, POST stores, then a redirect, so that
  reloading the page does not send the form again. A box holds
  `<number>-<token>`, the token of SPEC-022 AC4.
- The address names a group by a hash of its kinds, verdict and map.

Four steps: (1) the column, storing, refusing and undoing (AC3 to AC7, AC9);
(2) the groups (AC1); (3) the page of one group, with the link from the
report (AC2 and the texts of AC3 to AC7); (4) the record, the measurement,
README and a look in the browser (AC8, AC10, AC11).

**Earlier specs.** When this spec is approved, two amendments are approved
with it, to be written into those specs in step 4:

- SPEC-022: marks can also be made on this page, the table has the column
  `together`, and the panel's sentence has the addition of AC8.
- SPEC-032: the list of reviewers has the column of AC8.

## Privacy

- Stored, new: with each mark, how many resources were marked in that go.
  With the reviewer and the time that are already stored, this tells
  something about how a colleague works. It is there because a mark lets a
  file with personal data leave as it is, so that it matters whether someone
  looked at one file or at a hundred. It is shown to administrators only, on
  the resource's page and the privacy officer's page.
- Shown, not stored: previews and titles, which administrators can see in
  ResourceSpace already. They can show or name people. Kinds and places as in the
  report, never a value that was found.
- Nothing in a log; nothing but a hash and numbers in an address.

## Open questions

All resolved by Maurice van Loon, 2026-12-15: as proposed.

1. **Level High too?** Proposed: yes, with the sentence of AC2. These are
   the files that the download setting acts on, so without them the problem
   stays. Alternative: High only on the resource's own page.
2. **How many at a time.** Proposed: at most 100. More is faster and is
   looked at less; 5 000 resources take 50 pages.
3. **Recording that it was done together (AC8).** Proposed: yes, shown to
   administrators. Alternative: record nothing, and the privacy officer
   cannot tell the two apart.
4. **Wording.** Proposed:

   | English | Dutch |
   |---|---|
   | Review together | Samen beoordelen |
   | Resources with the same kinds of data, at most 100 at a time. Look at each before you tick it. | Bronnen met dezelfde soorten gegevens, hoogstens 100 tegelijk. Bekijk elke bron voordat u die aanvinkt. |
   | Tick all on this page | Alles op deze pagina aanvinken |
   | Mark the ticked resources as reviewed | Aangevinkte bronnen markeren als beoordeeld |
   | After this, users can download these originals as they are, with the data in them. | Daarna kunnen gebruikers deze originelen downloaden zoals ze zijn, met de gegevens erin. |
   | %n marked as reviewed. | %n gemarkeerd als beoordeeld. |
   | %n not marked, because they have changed since the page was shown: | %n niet gemarkeerd, omdat ze zijn gewijzigd sinds u de pagina opende: |
   | Nothing was ticked. | Er was niets aangevinkt. |
   | Take these marks away | Deze markeringen weghalen |
   | Reviewed by %u on %d, together with %n others. | Beoordeeld door %u op %d, samen met %n andere. |
   | Together with others | Samen met andere |

## Traceability

Filled when status becomes `implemented`.

| Acceptance criterion | Test (file :: name / group) | Source (file/symbol) |
|----------------------|-----------------------------|----------------------|
| AC1 | `tests/unit/ReviewManyGroupsTest.php` :: ac1* (group SPEC-033); `tests/integration/review-many-groups.sh` | `include/review_many.php` `c2pa_check_review_group()`, `_groups_add()`, `_groups_sorted()`, `c2pa_check_render_review_groups()`; `include/review_many_data.php` `c2pa_check_review_many_groups()` |
| AC2 | `tests/unit/ReviewManyPageTest.php` :: ac2*; `tests/integration/review-many.sh` (AC2) | `include/review_many_data.php` `c2pa_check_review_many_group()`, `_items()`; `include/review_many.php` `c2pa_check_render_review_many()`, `c2pa_check_render_many_link()`; `pages/review_many.php`; `pages/report.php` |
| AC3 | `tests/unit/ReviewManyStoreTest.php`, `ReviewManyPageTest.php` :: ac3*; `tests/integration/review-many-store.sh`, `review-many.sh` (AC3) | `include/review_many_data.php` `c2pa_check_review_many_post()`, `_ticked()`, `_store()`, `_message()` |
| AC4 | the same files :: ac4*, (AC4) | `include/review_many_data.php` `c2pa_check_review_many_store()`, `_items()`; `include/review.php` `c2pa_check_review_token()` |
| AC5 | the same files :: ac5*, (AC5); `tests/integration/plugin-http.sh` | `include/review_many_data.php` `c2pa_check_review_many_post()`, `_ticked()`, `_query()`; `pages/review_many.php` |
| AC6 | the same files :: ac6*, (AC6) | `include/review_many_data.php` `c2pa_check_review_many_post()`, `_store()`, `_group()`; `pages/review_many.php` |
| AC7 | the same files :: ac7*, (AC7) | `include/review_many_data.php` `c2pa_check_review_many_undo()`, `_go()`, `_count()`; `include/review_many.php` `c2pa_check_render_review_many_message()` |
| AC8 | `tests/unit/ReviewPageTest.php` :: ac8AMarkMadeTogetherWithOthersSaysSo; `tests/unit/OfficerReviewTest.php` :: ac3* (group SPEC-032); `tests/integration/review-many.sh` (AC8), `officer.sh` (AC3) | `dbstruct/table_c2pa_check_review.txt`; `include/review.php` `c2pa_check_review_together()`, `c2pa_check_render_review()`; `include/review_data.php` `c2pa_check_review_mark()`; `include/report_data.php` `c2pa_check_report_rows_marked()`; `include/officer.php` `c2pa_check_officer_add_review()`, `c2pa_check_officer_reviewers()`, `c2pa_check_render_officer_reviewed()` |
| AC9 | `tests/integration/review-many.sh`, `review-many-store.sh` (AC9); `tests/unit/UploadHookTest.php` (the list of writes) | `include/review_many_data.php` |
| AC10 | `tests/measurements/review-many.sh`; `docs/measurements/2026-12-15-review-together.md` | `include/review_many_data.php` |
| AC11 | `tests/unit/ReviewManyPageTest.php`, `ReviewManyGroupsTest.php`, `ReviewPageTest.php`, `OfficerReviewTest.php`; `tests/integration/dutch-strings.sh` | `languages/en.php`, `nl.php` (`c2pa_check_many_*`, `c2pa_check_review_done_*`, `c2pa_check_officer_together`) |

## Amendment 1 — who may, by permission

| Field    | Value                         |
|----------|-------------------------------|
| Status   | approved                      |
| Proposed | 2026-12-15                    |
| Approved | Maurice van Loon, 2026-12-15, with SPEC-034 |

Where this spec says "administrators" or "permission `a`", the table in
SPEC-034 holds.

### Changes

AC5 and the scope: the page "Review together", and the link to it, are for who
may review. Who may only read is refused.

### Open questions

- None.
