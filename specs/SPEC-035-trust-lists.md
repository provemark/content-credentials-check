# SPEC-035: Trust lists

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

"Content Credentials intact" means that a file has not changed since it was
signed. It does not say by whom: anyone can make a certificate with any name.
An institution that receives photos wants to know whether the signer is one
that others vouch for. The C2PA conformance programme publishes a list of the
certificate authorities it accepts for signers, and one for time-stamps. The
bundled verifier can read both; the plugin does not give it any (SPEC-002).

There is a second loss. A signer's certificate is often valid for a short
time. A time-stamp shows that a file was signed within it, but the verifier
believes a time-stamp only from an authority on a list. Without one, every
such file ends as "certificate expired" (SPEC-013).

## Scope

**In scope**

1. **Adding and removing lists on the setup page.** An administrator uploads
   a file and says what it is for: *signers* or *time-stamps*. Accepted are
   the two forms in which the programme publishes: JSON, which holds the dates
   on which an authority was added or removed, and PEM, which does not. A list
   of the institution's own, in PEM, goes the same way.
2. **Verifying with them.** Every check on upload and by cron uses the lists
   that are there. The verdict `trusted`, which SPEC-004 already describes,
   can now occur.
3. **Checking again after a change.** When a list is added or removed, cron
   checks the resources with Content Credentials again, once.
4. **Saying what was done.** The panel tells apart "not checked against a
   list" and "not on a list". The setup page shows each list, its age, and how
   many resources are still to be checked again.

**Out of scope** (each needs its own spec before it may be built)

- Downloading or updating a list. The plugin makes no request to another
  server, and that stays so.
- A list in the release. Which authorities to trust is the institution's
  decision, and a copied list grows old without anyone noticing.
- Asking a certificate's issuer whether it was revoked (OCSP over the
  network).
- Trusting one signer by name, or from a button at a resource.
- Lists for CAWG identity assertions.
- Checking again because time has passed: a stored verdict is that of the
  moment of the check, as it is now.

## Behavior

- **AC1 — adding a list**
  - Given an administrator on the setup page
  - When they upload a JSON or PEM list for signers or for time-stamps
  - Then it is stored, and the page shows what it is for, its form, how many
    authorities it holds, its own date and number if it has them, when it was
    added and by whom, and the SHA-256 of the file as uploaded.

- **AC2 — what is refused** *(required: error / malformed input)*
  - Given a file that is empty, larger than 1 MB, not a list, a list without
    a usable certificate, one with more than 256 certificates, one that holds
    a private key, or one that is already there for the same use
  - When it is uploaded
  - Then nothing is stored, the lists that were there stay, and the page says
    which of these it was. The content of the file is not shown or logged.

- **AC3 — who may** *(required: error path)*
  - Given someone without permission `a`, also with `c2pa_review`, or a
    request without ResourceSpace's CSRF token
  - When they send the request to add or remove a list
  - Then it is refused and nothing changes.

- **AC4 — the signer is on a list**
  - Given a list for signers with the authority of the test signer
  - When fixture C is checked
  - Then its verdict is `trusted`. With that same list given for time-stamps
    only, it stays `valid`.

- **AC5 — a list never hides a fault**
  - Given the same list for signers
  - When a file that changed after signing, or whose certificate has expired
    without a time-stamp, is checked
  - Then the verdict is `invalid` and `expired`, as without a list.

- **AC6 — a time-stamp that counts**
  - Given an expired certificate, a time-stamp from within its validity, and
    a list for time-stamps with that authority
  - When the file is checked
  - Then the verdict is no longer `expired`: `trusted` with the signer on a
    list too, otherwise `valid`.

- **AC7 — checked again, once**
  - Given resources checked before a list was added or removed
  - When cron runs
  - Then those with Content Credentials are checked again, within the time
    budget of SPEC-006 and after the resources never checked; those without
    are not; and a next run checks none of them again. The setup page says how
    many are left.

- **AC8 — what the panel says**
  - Given a resource with the verdict `valid`
  - When its page is viewed
  - Then it says "not checked against a trust list" if it was checked without
    a list for signers, and "not on a trust list" if with one (Wording).

- **AC9 — marks stay**
  - Given a resource marked as reviewed
  - When its verdict goes from `valid` or `expired` to `trusted`, or back
  - Then the mark still counts. If it becomes `invalid`, it does not
    (SPEC-022, unchanged).

- **AC10 — the link to the original**
  - Given *clean and sign* with *link to the original* (SPEC-030)
  - When a copy is made of a resource whose verdict depends on a list
  - Then what the page predicts is what the download does. Where the linked
    copy does not pass the check, the download is as it is now without a link.

- **AC11 — lists that cannot be read** *(required: error path)*
  - Given a stored list that cannot be read back, or whose SHA-256 is another
  - When a file is checked
  - Then no list at all is used, so nothing is `trusted`; the row says that it
    was checked without; and the setup page says that the lists cannot be
    used. Uploading continues as always.

- **AC12 — an old list**
  - Given a list added more than 90 days ago
  - When an administrator opens the setup page
  - Then it says that the list may be out of date, and how to replace it.
    Verifying goes on with it.

- **AC13 — without lists, as before**
  - Given no list
  - Then every verdict, sentence and download is as before this spec, and no
    resource is checked again.

### Wording

| Where | English | Dutch |
|---|---|---|
| Panel, `trusted` (unchanged) | Content Credentials verified; the signer is on a trust list. | as it is |
| Panel, `valid`, no list (unchanged) | Content Credentials intact: the file has not changed since it was signed. The signer is not checked against a trust list. | as it is |
| Panel, `valid`, with a list | Content Credentials intact: the file has not changed since it was signed. The signer is not on a trust list of this organisation; that does not mean that something is wrong. | Content Credentials intact: het bestand is niet gewijzigd sinds het is ondertekend. De ondertekenaar staat niet op een vertrouwenslijst van deze organisatie; dat betekent niet dat er iets mis is. |
| Setup page, heading | Trust lists | Vertrouwenslijsten |
| Setup page, explanation | A trust list says which certificate authorities you accept. "Trusted" means that one of them vouches for the signer, not that the picture is true. | Een vertrouwenslijst zegt welke certificaatuitgevers u accepteert. "Vertrouwd" betekent dat een van hen voor de ondertekenaar instaat, niet dat het beeld waar is. |
| Setup page, old list | This list was added more than 90 days ago and may be out of date. Add the new version, then remove this one. | Deze lijst is meer dan 90 dagen geleden toegevoegd en is mogelijk verouderd. Voeg de nieuwe versie toe en verwijder daarna deze. |

The other texts of the setup page come with step 1.

## References

- Specification: C2PA Technical Specification 2.4, section 14.4 (trust lists;
  a list counts only for its own use) and section 15 (validation).
- Verifier: `provemark/c2pa-verifier` 0.13.0:
  `TrustSettings::fromTrustLists()`, `TrustListIdentity`,
  `Verifier::verify($stream, $settings)`, `docs/trust-settings.md`.
- The lists: `c2pa-org/conformance-public`, directory `trust-list/`, CC BY
  4.0: four files, each list in JSON and in PEM. Seen 2026-12-15; about
  thirty changes between January and November 2026, the last on 2026-11-26.
- ResourceSpace 11.0 r30336: `include/authenticate.php` (CSRF),
  `CheckDBStruct()`.
- Measured 2026-12-15 with the bundled verifier on this repository's fixtures,
  with `test-root-ca.pem` as the list: for signers, the eight files that are
  `Valid` without it are `Trusted`; E (changed) and F (expired) stay
  `Invalid`. For time-stamps only, all ten are as without a list. An empty
  file, a text and an empty JSON object are refused with a `TrustException`.
- Reasoned, not yet measured:
  - AC6: there is no fixture with a time-stamp. Step 2 starts by finding out
    whether one can be made with a test authority of our own; if not, AC6 is
    tested on the verifier's codes, and the spec will say so.
  - AC10: the check of a linked copy with lists.
  - The verifier's own measurement (`docs/trust-settings.md`, 2026-09-25):
    Adobe Firefly and Lightroom are `Valid`, not `Trusted`, with the
    programme's lists. Hence "that does not mean that something is wrong".

## Design sketch

- Table `c2pa_check_trust`: `ref`, `kind` (`signers`, `timestamps`), `form`,
  `sha256`, `content` (mediumtext), `certificates`, `issued`, `sequence`,
  `added_by`, `added_at`. Read only where a file is checked and on the setup
  page, not on every page as a plugin setting would be.
- `c2pa_check_verification` gets `trust_lists`: NULL before this spec, '' when
  checked without, else an identity of the set (a SHA-256 over kind and
  SHA-256 of each list, sorted), and whether one was for signers. Cron selects
  rows with `has_manifest = 1` and another identity; NULL counts as ''.
- `include/trust.php`: pure functions for reading an upload, the identity and
  the settings; `include/trust_data.php`: the table.
- Settings are merged from one `fromTrustLists()` per list, so that each keeps
  its own use and dates.

Steps: 1. the table and the setup page (AC1 to AC3, AC12); 2. checking with
lists and checking again (AC4 to AC7, AC9, AC11, AC13); 3. the panel and the
linked copy (AC8, AC10); 4. README with a recipe for the programme's lists,
amendments to SPEC-002, 004, 006, 013 and 030, a look in the browser, full
check.

## Privacy

A list holds names of organisations that issue certificates, and is public.
A list of one's own could hold a person's name; it is shown to administrators
only as a count, never by name. Who added a list, and when, is stored and
shown on the setup page. Nothing new is stored about a resource but which
lists it was checked with.

## Open questions

All five decided by Maurice van Loon on 2026-12-15, as proposed.

1. **Where does a list live?** Proposal: uploaded on the setup page, stored in
   a table. A path in `include/config.php`, as for signing (SPEC-029), would
   ask for access to the server for every new version. A list holds no secret,
   unlike a key. *(blocker)*
2. **Does the plugin bring or fetch the programme's list?** Proposal: neither;
   the README says where it is and how to add it. *(blocker)*
3. **Who sees "trusted"?** Proposal: everyone who sees the verdict now.
   *(blocker)*
4. **A reminder after 90 days,** given about thirty changes in eleven months?
   Proposal: yes, on the setup page only. *(non-blocker)*
5. **Checking again without asking?** Proposal: yes, by cron, for resources
   with Content Credentials only. Until then the old verdict stays visible.
   *(blocker)*

## Traceability

| Acceptance criterion | Test (file :: name / group) | Source (file/symbol) |
|----------------------|-----------------------------|----------------------|
| AC1 | `tests/unit/TrustListsTest.php` :: `ac1*`; `tests/integration/trust-lists.sh` (AC1) | `include/trust.php` `c2pa_check_trust_read()`, `c2pa_check_render_trust()`; `include/trust_data.php` `c2pa_check_trust_add()`, `c2pa_check_trust_rows()`; `pages/trust.php`; `pages/setup.php`; `dbstruct/table_c2pa_check_trust.txt` |
| AC2 | `tests/unit/TrustListsTest.php` :: `ac2*`; `tests/integration/trust-lists.sh` (AC2) | `include/trust.php` `c2pa_check_trust_read()`, `C2PA_CHECK_TRUST_OUTCOMES`; `include/trust_data.php` `c2pa_check_trust_add()` |
| AC3 | `tests/unit/TrustListsTest.php` :: `ac3WhoMayNot`; `tests/integration/trust-lists.sh` (AC3); `tests/integration/plugin-http.sh` | `pages/trust.php`; `include/trust_data.php` `c2pa_check_trust_post()` |
| AC4 | `tests/unit/TrustVerdictTest.php` :: `theVerdictWithLists`; `tests/integration/trust-verdict.sh` (AC4) | `include/verification.php` `c2pa_check_verify_stream()`, `c2pa_check_verify_resource()`; `include/trust.php` `c2pa_check_trust_settings()` |
| AC5 | `tests/unit/TrustVerdictTest.php` :: `theVerdictWithLists`; `tests/integration/trust-verdict.sh` (AC5) | as AC4 |
| AC6 | `tests/unit/TrustVerdictTest.php` :: `theVerdictWithLists`; `tests/integration/trust-verdict.sh` (AC6) | as AC4; fixture M, `tests/fixtures/make-timestamp-fixture.sh` |
| AC7 | `tests/unit/TrustVerdictTest.php` :: `ac7*`; `tests/integration/trust-verdict.sh` (AC7) | `include/library_scan.php` `C2PA_CHECK_SCAN_TRUST`, `c2pa_check_scan_trust_outdated()`, `c2pa_check_cron_scan()`; `include/setup_page.php`; `dbstruct/table_c2pa_check_verification.txt` (`trust_lists`) |
| AC8 | `tests/unit/TrustVerdictTest.php` :: `ac8*`; `tests/integration/trust-verdict.sh` (AC8) | `include/panel.php` `c2pa_check_render_panel()`; `hooks/view.php`; `languages/en.php`, `nl.php` |
| AC9 | `tests/integration/trust-verdict.sh` (AC9) | `include/review.php` (unchanged, SPEC-022) |
| AC10 | `tests/unit/TrustVerdictTest.php` :: `ac10*`; `tests/unit/LinkTextsTest.php`; `tests/unit/OfficerDownloadTest.php`; `tests/integration/link-download.sh` (SPEC-035 AC10) | `include/verification.php` `c2pa_check_without_lists()`, `c2pa_check_linkable_status()`; `include/sign.php` `c2pa_check_original_link()`; `include/guard.php` `c2pa_check_link_prediction()`; `include/officer.php`; `include/report_data.php` |
| AC11 | `tests/unit/TrustVerdictTest.php` :: `ac11*`; `tests/integration/trust-verdict.sh` (AC11) | `include/trust_data.php` `c2pa_check_trust_used()`; `include/trust.php` `c2pa_check_render_trust()` |
| AC12 | `tests/unit/TrustListsTest.php` :: `ac12AnOldListIsSaidToBeOld`; `tests/integration/trust-lists.sh` (AC12) | `include/trust.php` `C2PA_CHECK_TRUST_DAYS`, `c2pa_check_render_trust_row()` |
| AC13 | `tests/unit/TrustVerdictTest.php` :: `ac13*`; `tests/integration/trust-verdict.sh` (AC13) | as AC4 and AC7 |

Step 4: the README ("Trust lists"), amendments to SPEC-002, 004, 006, 013 and
030, and the programme's own lists measured:
`docs/measurements/2026-12-15-trust-lists.md`.

Not tested: AC10 for an original that is valid without the lists and invalid
with them, such as one with a revoked certificate; there is no such fixture.
