# SPEC-034: Two permissions, for reading the reports and for reviewing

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

Everything this plugin shows about personal data asks for ResourceSpace's
permission `a`, "can access the System Setup area". Whoever has it can
change the settings of ResourceSpace, its user groups and its plugins. That
is right for the person who runs the installation. It is wrong for two
others:

- **the privacy officer,** for whom SPEC-032 made a report that they cannot
  open themselves;
- **the archivist or picture editor** who knows the photos, and so is the one
  to review them (SPEC-022, SPEC-033).

An institution now has to choose between giving these people far too much and
having the administrator do their work. SPEC-020, SPEC-022 and SPEC-033 each
left this out; this spec settles it for all of them.

## Scope

**In scope**

1. **Two permissions of the plugin's own,** given to a user group on
   ResourceSpace's page for that, under a heading of the plugin:
   - `c2pa_report`: read what was found;
   - `c2pa_review`: the same, and review.
2. **What each may do.** Permission `a` keeps everything, without either.

   | | `c2pa_report` | `c2pa_review` | `a` |
   |---|---|---|---|
   | The panel's part on personal data, signer's name, file hash | yes | yes | yes |
   | The report, its CSV, that of a collection | yes | yes | yes |
   | The privacy officer's page | yes | yes | yes |
   | The searches `!c2pa…` | yes | yes | yes |
   | Marking as reviewed and taking a mark away, alone or together | no | yes | yes |
   | Showing the values (SPEC-023) | no | yes | yes |
   | Downloads: never blocked, always the original (SPEC-026 to 030) | no | no | yes |
   | The setup page | no | no | yes |

3. **A way to the pages** for people who cannot open the setup page: a link
   to the report in the menu under their own name.

**Out of scope** (each needs its own spec before it may be built)

- A permission for one collection, one resource type or one's own uploads.
- Making users, groups or permissions, or giving one to a group: that is the
  administrator's work, in ResourceSpace.
- An exception to the download setting for anyone but administrators.
- A second person who has to confirm a review.
- Messages about new resources to review.

## Behavior

- **AC1 — Giving a permission** *(integration)*
  - Given an administrator at a user group's permissions, then the page has
    a heading with the plugin's name and a box for each of the two. Ticking
    one stores it as ResourceSpace stores its own.
  - With `a` in the group, both are shown as ticked and cannot be changed.
- **AC2 — Reading** *(unit and integration)*
  - Given a user with `c2pa_report` and not `a`, then each page and part in
    the first four rows of the table is there, with the same content as for
    an administrator.
  - On the resource's page they read by whom and when it was reviewed, and
    have no button to mark, to take away or to show values. The report has no
    link to "Review together".
- **AC3 — Reviewing** *(unit and integration)*
  - Given a user with `c2pa_review` and not `a`, then they can do all of
    AC2, mark on the resource's page and together, take marks away, and show
    the values. The mark has their name.
  - The rules of SPEC-022, SPEC-023 and SPEC-033 hold for them: access to the
    resource, full access for the values, what was shown, the token.
- **AC4 — Refused** *(unit and integration)* *(error path)*
  - With `c2pa_report` only: each request that marks, takes away or shows
    values is refused, and nothing is stored or read from a file. The page
    "Review together" is refused.
  - With either and without `a`: the setup page is refused.
  - With neither: everything is as it was for a user without `a`. No query
    for personal data is made.
  - A share link made by someone with a permission gives its visitor nothing
    of it, and so does the API for the searches.
  - A name that only looks like a permission (`c2pa`, `C2PA_REPORT`,
    `c2pa_reports`) gives nothing.
- **AC5 — Downloads do not change** *(unit and integration)*
  - Given the setting block, clean, or clean and sign, then a user with
    either permission gets what any user gets, with the same text; only an
    administrator is excepted.
- **AC6 — Access to resources** *(integration)*
  - A resource that the user may not open: its page, its place in "Review
    together" and in the searches are as ResourceSpace and SPEC-033 have it:
    not there. The reports count it, and the list and the CSV have its
    number, kinds and verdict, as for an administrator who may not open it.
    The text next to the permission says so.
  - The report of a collection only opens for who may open the collection.
- **AC7 — The way to it** *(integration)*
  - A user with either permission, or `a`, has a link to the report in the
    menu under their name; nobody else has. The report links to the other
    pages that the user may open and to no others.
- **AC8 — When the plugin is off or removed** *(integration)*
  - The permissions stay in the group, do nothing, and are shown by
    ResourceSpace among the group's custom permissions.
- **AC9 — Nothing else changes** *(integration)*
  - No file, no resource and no table of the plugin gets another form.
    Nothing is written to a log. For an administrator every page is as it was,
    but for the link of AC7.
- **AC10 — Language** *(unit)*
  - Every text is there in English and Dutch.

## References

- SPEC-003, 004, 005, 016, 019 (the panel), SPEC-006, 010, 020 (the report),
  SPEC-022, 023, 033 (marks and values), SPEC-024, 031 (searches), SPEC-026 to
  030 (downloads), SPEC-032 (the privacy officer's page).
- ResourceSpace 11.0 r30336, read: `checkperm()` in
  `include/user_functions.php` looks for the exact name in the group's list.
  `pages/admin/admin_group_permissions.php` fires the hook `additionalperms`
  and asks for `a` itself; `DrawOption()` in `include/render_functions.php`
  draws and stores a box. The plugins consentmanager and licensemanager add
  their permissions (`cm`, `lm`) this way, shown as ticked with `a`.
- Read: names are also looked at by their first letters, in
  `include/search_functions.php` (`T`, `ert`), `include/node_functions.php`
  (`f-`, `F`) and `include/collections_functions.php` (`j`, `-j`). Names that
  begin with `c2pa_` are none of these.
- Read: `pages/user/user_home.php`, the menu under the user's name, fires the
  hook `user_home_additional_links` for every user. The team menu
  (`pages/team/team_home.php`) asks for permission `t`, which these people need
  not have.
- Measured earlier: a share link has the permissions of whoever made it
  (`docs/measurements/2026-12-12-download-warning.md`), so the share key has
  to be looked at each time.
- Read: permission `a` does not by itself open confidential resources
  (`get_resource_access()` in `include/resource_functions.php` asks for `v`).
  The reports list such resources by number already (AC6).

## Design sketch

Illustrative only.

```php
// include/permissions.php: the one place where this is decided
function c2pa_check_may_read(): bool;    // a, c2pa_review or c2pa_report; no share link
function c2pa_check_may_review(): bool;  // a or c2pa_review; no share link
// checkperm('a') stays at: the setup page, and the download setting's exception
// hooks/admin_group_permissions.php: HookC2pa_checkAdmin_group_permissionsAdditionalperms()
// hooks/user_home.php: HookC2pa_checkUser_homeUser_home_additional_links()
```

A test reads the source and fails on a `checkperm('a')` in any other place,
so that a later page cannot forget the two permissions.

Three steps: (1) the two functions, the group page, and reading (AC1, AC2,
the refusals for reading); (2) reviewing and values, downloads (AC3 to AC5);
(3) the link, README, the amendments and a look in the browser (AC6 to AC10).

**Earlier specs.** When this spec is approved, an amendment to each of
SPEC-003, 006, 016, 020, 022, 023, 024, 031, 032 and 033 is approved with it,
to be written in step 3: where it says "administrators" or "permission `a`", the
table above holds.

## Privacy

- More people can see which resources hold which kinds of personal data, the
  names of signers and who reviewed. Only an administrator can let them,
  per group, and after an update nobody has it.
- The values themselves (an address, a name) are shown with `c2pa_review`
  only: whoever decides has to see what they decide about. The privacy
  officer does not need them for the report.
- With `c2pa_review` someone can mark a file and then, like every other user,
  download it as it is under any download setting. The mark has their
  name and time.
- Nothing new is stored by the plugin; the permission is in ResourceSpace's
  own table of groups.

## Open questions

All resolved by Maurice van Loon, 2026-12-15: as proposed.

1. **Two permissions or one?** Proposed: two. With one, the privacy
   officer could also mark files, and whoever checks would be able to change
   what is checked.
2. **Who sees the values?** Proposed: `c2pa_review`, not `c2pa_report`.
   Alternative: administrators only, as now; then a reviewer sees that there
   is a name, and not which.
3. **Reviewers and the download setting.** Proposed: no exception. They see
   the preview and the values, and can download once it is marked.
   Alternative: the original for them too, as for an administrator.
4. **Resources that the reader may not open** (AC6). Proposed: counted and
   listed by number, so that the report is complete and equal for everyone who
   reads it. Alternative: left out; then two people see different totals
   and neither knows what is missing.
5. **Wording.** Proposed:

   | English | Dutch |
   |---|---|
   | Content Credentials and personal data | Content Credentials en persoonsgegevens |
   | Can read the reports on personal data, also about resources that they may not open (numbers and kinds, never values) | Kan de rapporten over persoonsgegevens lezen, ook over bronnen die men niet mag openen (nummers en soorten, nooit waarden) |
   | Can also review resources and see the values in the files they have full access to | Kan ook bronnen beoordelen en de waarden zien in bestanden waartoe men volledige toegang heeft |
   | Content Credentials report (the link, as the report is called now) | Content Credentials-rapport |

## Traceability

Filled when status becomes `implemented`.

| Acceptance criterion | Test (file :: name / group) | Source (file/symbol) |
|----------------------|-----------------------------|----------------------|
| AC1 | `tests/unit/PermissionsTest.php` :: ac1* (group SPEC-034); `tests/integration/permissions.sh` (AC1) | `hooks/admin_group_permissions.php` |
| AC2 | the same files :: ac2*, (AC2) | `include/permissions.php` `c2pa_check_may_read()`; `hooks/view.php`; `hooks/all.php`; `include/review.php` `c2pa_check_render_review()`; `include/panel.php` `c2pa_check_render_panel()`; `include/search.php` `c2pa_check_search_allowed()`; `pages/report.php`; `pages/officer.php` |
| AC3 | the same files :: ac3*, (AC3) | `include/permissions.php` `c2pa_check_may_review()`; `include/review_data.php` `c2pa_check_review_post()`; `include/review_many_data.php` `c2pa_check_review_many_post()`; `include/values_data.php` `c2pa_check_values_request()`; `pages/review_many.php`; `hooks/view.php` |
| AC4 | the same files :: ac4*, ac3ac4TheRequestsBehindTheButtons, permissionAIsAskedForInTheseFilesOnly, (AC4) | as AC2 and AC3; `pages/setup.php` |
| AC5 | the same files :: ac5*, (AC5); `tests/integration/download-guard.sh` | `include/guard.php` `c2pa_check_guard_administrator()` (unchanged) |
| AC6 | `tests/integration/permissions.sh` (AC6) | `include/report_data.php` `c2pa_check_report_collection()`; `include/review_many_data.php` `c2pa_check_review_many_items()` |
| AC7 | `tests/unit/PermissionsTest.php` :: ac7*; `tests/integration/permissions.sh` (AC7) | `hooks/user_home.php`; `pages/report.php`; `include/panel.php` |
| AC8 | `tests/integration/permissions.sh` (AC8) | nothing: ResourceSpace's own work |
| AC9 | `tests/unit/PermissionsTest.php` :: ac9*; `tests/integration/permissions.sh` (AC9) | — |
| AC10 | `tests/unit/PermissionsTest.php` :: ac10*, ac7*; `tests/integration/dutch-strings.sh` | `languages/en.php`, `nl.php` (`c2pa_check_permission*`, `c2pa_check_privacy_reader_note`) |

The texts in which an administrator reviews: SPEC-026 amendment 2 and SPEC-032
amendment 2.

## Amendment 1 — one sentence for everyone

| Field    | Value                         |
|----------|-------------------------------|
| Status   | approved                      |
| Proposed | 2026-12-15                    |
| Approved | Maurice van Loon, 2026-12-15  |

**Why.** At the personal data in the panel an administrator still read "Shown
to administrators only" (AC9). Once a user group has one of the permissions
that is no longer true.

**Change.** Everyone who sees that part reads the sentence that was made for
readers in step 1. It is the one exception to AC9's "every page is as it was".

| English | Dutch |
|---|---|
| Shown only to those with permission for it. Kinds of data and where they are; no values. | Alleen zichtbaar voor wie er het recht toe heeft. Soorten gegevens en waar ze staan; geen waarden. |
