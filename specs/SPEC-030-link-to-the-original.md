# SPEC-030: Link a signed copy to the original, with its personal data redacted

| Field      | Value                                             |
|------------|---------------------------------------------------|
| Status     | implemented                                       |
| Author     | Maurice van Loon                                  |
| Approved   | Maurice van Loon, 2026-12-14                      |
| Supersedes | —                                                 |

> Lifecycle: `draft` → maintainer approves → `approved` → tests-first →
> `implemented` (Traceability filled). No implementation code while `draft`.
> Only the Traceability section of an `approved` spec may change without a new
> approval; everything else needs a proposed amendment.

## Problem

SPEC-029 signs a cleaned copy with the organisation's certificate as a
new manifest. Its only ingredient is a bare record (format, instance ID,
relationship) of the copy itself: a recipient sees that the organisation
published the picture, but not where the organisation got it from. For a
newsroom or an archive that is half of what Content Credentials are for:
the original's history (who made it, with which camera or program, which
edits) is the evidence.

C2PA lets a new manifest take the original as its parent ingredient, so
that the original's manifests go along and stay verifiable, and lets the
new signer *redact* assertions of those manifests: their content is
removed, and the new claim records which were removed (C2PA Technical
Specification 2.2, §6.8 "Redaction of assertions"; §18.14, the action
`c2pa.redacted`). The measurement `docs/measurements/2026-12-13-re-signing.md`
(sections 2 and 4) showed with c2patool 0.29.0:

- a cleaned copy of JPEG, PNG, WebP and TIFF files, signed with the
  original as parent and every assertion redacted that the specification
  lets be redacted, was Valid for c2patool and for the plugin's verifier
  (way *candidate*, 8 of 8);
- actions and hard bindings cannot be redacted: c2patool refused it
  ("assertion could not be redacted"), and the specification forbids it
  (§6.8);
- what then stays, because it is not in an assertion: the earlier signer's
  name (in the earlier claim's certificate), the earlier title (in the
  earlier claim), and the text in earlier actions (descriptions, software
  agent names, and parameters);
- c2patool records the redactions in the claim (`redacted_assertions`)
  but adds a `c2pa.redacted` action only when the manifest definition
  gives one;
- the plugin's checks found the earlier title in every result, and a
  false "ingredient thumbnail" where a thumbnail had been redacted; the
  latter is fixed by SPEC-028 step 5.

Without this spec an organisation that chooses *clean and sign* has to
choose between privacy and provenance for every file. With it, it can keep
the link to the original and remove what can be removed, and the plugin
says exactly what cannot.

## Scope

**In scope**

- **A setting, "link to the original"**, off by default, that applies
  only with SPEC-029's *clean and sign* (open question 1).
- **Which files are linked:** only those whose original has Content
  Credentials that the plugin's verifier finds valid or trusted (open
  question 2). Any other file to review gets SPEC-029's unlinked signed
  copy, as now.
- **What the linked copy holds:** SPEC-029's new manifest, with the
  original as its one `parentOf` ingredient instead of the bare record;
  every assertion of the original's manifests that the specification lets
  be redacted, redacted, each with a `c2pa.redacted` action and the reason
  `c2pa.PII.present`; no thumbnails, also not of the ingredient.
- **What may stay:** only what cannot be redacted and that the plugin
  names beforehand: the earlier signers' organisation and name, the
  earlier titles. A file whose remaining content holds anything else the
  plugin's checks find (for example the text of an earlier action) is not
  linked: it gets SPEC-029's unlinked signed copy (open question 3).
- **The check after signing,** as SPEC-029 AC4, extended for the
  ingredient: the plugin sends nothing it has not verified.
- **The original is only read.** c2patool reads it from the filestore as
  the ingredient; it is never written.
- **What the administrator and the user read,** in English and Dutch.

**Out of scope** (each needs its own spec before it may be built)

- Redacting only the assertions in which the plugin finds something, or
  letting the administrator choose per file which to redact (open
  question 4).
- Removing what cannot be redacted (the earlier signer, title or actions):
  that is only possible without the link, which is SPEC-029.
- Linking to an original whose Content Credentials are invalid, or that
  has none.
- Storing a linked copy, as an alternative file or otherwise.
- A time-stamp, an external signer, trust lists: as SPEC-029.
- Linkability across files (a note exists; not this spec).

## Behavior

Below, *files to review*, *the copy* and *signing works* are as in SPEC-026,
SPEC-027 and SPEC-029; *the original's manifests* are the active manifest
of the original and every manifest it holds as an ingredient.

- **AC1 — The setting** *(unit and integration)*
  - Given *clean and sign* chosen and signing working, the setup page
    offers "link to the original" (off by default), saved and kept as the
    other settings (SPEC-026 AC1).
  - Given another choice than *clean and sign*, the setting is shown
    disabled and does nothing; its stored value is kept.
  - The setup page names, before it can be switched on, what every
    recipient of a linked copy can read: the organisation and name of
    each earlier signer, and each earlier title.

- **AC2 — Which files** *(unit and integration)*
  - Given the setting on, and a file to review in one of SPEC-027's
    formats whose original the verifier finds valid or trusted, when a
    user or a share link downloads it, they get the linked copy (AC3).
  - Given an original without Content Credentials, with Content
    Credentials that are not valid (including expired, open question 2),
    or whose remaining content holds a finding that AC3 does not allow,
    they get SPEC-029's unlinked signed copy, as with the setting off.
  - An administrator gets the original, as SPEC-029 AC3 says.

- **AC3 — What the linked copy holds** *(unit and integration)*
  - The new manifest holds SPEC-029's fixed list, except that its one
    ingredient is the original, `parentOf`, with the original's active
    manifest; its actions are `c2pa.opened` with that ingredient and one
    `c2pa.redacted` action per redacted assertion, with that assertion's
    URI and the reason `c2pa.PII.present`; no thumbnail anywhere.
  - Every assertion of the original's manifests is redacted, except
    those the specification forbids to redact (actions and hard
    bindings, §6.8; the exact list is settled in step 1); the claim's
    `redacted_assertions` lists exactly those.
  - In the remaining content of the original's manifests the plugin's
    checks (SPEC-003, SPEC-014, SPEC-015, SPEC-028) find only
    `earlier_signer` and `file_name` (the earlier titles), in the
    ingredient manifests.

- **AC4 — The check after signing** *(unit and integration)*
  - As SPEC-029 AC4, except item 2 and item 4: the verifier finds the new
    manifest and the original's manifests, all valid; the only failure
    allowed is `signingCredential.untrusted` (and, for an earlier signer,
    what the verifier reported for the original itself); the new
    manifest holds only what AC3 allows; the redactions are those of AC3;
    and the plugin's checks find only what AC3 allows.
  - Items 1, 3 and 5 (c2patool without an error, the configured
    certificate, the same parts and pixels) are unchanged.

- **AC5 — When it fails** *(unit and integration)* *(error path)*
  - c2patool failing, too slow or ending with an error, an empty output
    file, or a result that fails AC4: the file is blocked, as SPEC-029 AC5
    says; the plugin does not fall back to the unlinked copy after a
    failed linked one (open question 5). Nothing of c2patool's error
    output is shown or logged.
  - The original in the filestore is unchanged (SHA-256), also when
    signing fails.

- **AC6 — A collection** *(integration)*
  - As SPEC-029 AC6, each file linked or not as AC2 says.

- **AC7 — Nothing lasts** *(unit and integration)*
  - As SPEC-029 AC7.

- **AC8 — What the user and the administrator read** *(unit and integration)*
  - The resource page tells a user and a share link that the original is
    downloaded as a copy with Content Credentials of the organisation,
    linked to the original, and that the names of earlier signers and
    earlier titles go along (open question 6 for the wording).
  - The setup page says what the setting does and what cannot be
    removed (AC1).
  - The panel of a file to review tells an administrator whether it would
    be linked, and if not, why (no Content Credentials, not valid, or
    what was found).

## Steps

1. **Measure**, no code of the plugin, with c2patool in the development
   image and the plugin's verifier:
   - a manifest definition with the original, read from a path, as the
     parent ingredient; the redactions; one `c2pa.redacted` action per
     redaction; thumbnails off, also of the ingredient; on fixtures C, D,
     E, I, J, K and L and on the four formats;
   - which assertions can be redacted, by label, for each fixture, and
     what c2patool refuses; what stays, and what the plugin's checks find
     in it;
   - whether the original is only read (SHA-256 before and after);
   - what the verifier and c2patool report for each result, also when
     the original is expired or invalid;
   - size and time, also for a large file.
2. The setting and the setup page (AC1).
3. Signing with the link, and the check, as functions (AC3, AC4, AC5).
4. Which files, one original and a collection (AC2, AC6, AC7).
5. The texts (AC8).

## References

- SPEC-026, SPEC-027, SPEC-029 (the setting, the cleaned copy, signing and
  its check); SPEC-028 (earlier signers, action texts, redacted parts);
  SPEC-003, SPEC-014, SPEC-015 (the plugin's checks).
- Measured: `docs/measurements/2026-12-13-re-signing.md` (way
  *candidate*), `docs/measurements/2026-12-14-signing-a-copy.md`.
- Specification: C2PA Technical Specification 2.2, §6.8 (redaction:
  recorded in `redacted_assertions`, shall; a `c2pa.redacted` action,
  should; actions and hard bindings may not be redacted), §18.14 (the
  action `c2pa.redacted`), the validation code
  `assertion.action.redacted`. Ingredients and their manifests: read
  again in step 1, and named by section there.
- ResourceSpace 11.0 r30336: as SPEC-029.
- Oracle: c2patool 0.29.0 (`c2patool <file> --detailed`); the plugin's
  verifier.
- Reasoned, not run: what a recipient can read in a linked copy follows
  from what cannot be redacted; step 1 measures it per fixture.

## Design sketch

Illustrative, not binding.

```php
// include/sign.php
// c2pa_check_sign_copy(..., ?string $original = null): ?string
//     with $original: the manifest definition takes it as the parent
//     ingredient, lists the redactions and their c2pa.redacted actions;
//     thumbnails off for the copy and the ingredient.
// c2pa_check_redactable(string $crJson): list<string>
//     the URIs of the original's assertions that may be redacted.
// c2pa_check_linked_passes(...): bool  -- AC4
```

```json
{
  "alg": "es256", "private_key": "…", "sign_cert": "…",
  "title": "image.jpg",
  "claim_generator_info": [{"name": "c2pa_check", "version": "<the plugin's version>"}],
  "ingredients": [{"relationship": "parentOf", "…": "the original"}],
  "redactions": ["self#jumbf=/c2pa/<label>/c2pa.assertions/<assertion>"],
  "assertions": [{"label": "c2pa.actions.v2", "data": {"actions": [
    {"action": "c2pa.opened", "parameters": {"ingredients": ["…"]}},
    {"action": "c2pa.redacted", "reason": "c2pa.PII.present",
     "parameters": {"redacted": "self#jumbf=/c2pa/<label>/c2pa.assertions/<assertion>"}}
  ]}}]
}
```

## Privacy

A linked copy deliberately carries more than SPEC-029's copy: the
original's manifests, minus every assertion that can be redacted. What a
recipient can then still read, for every linked file: the organisation
and name in each earlier signer's certificate (this can be a person, for
example a photographer who signs with a personal certificate), each
earlier title (often a file name, which can hold a name or a place), the
actions with their parameters, and the instance IDs. The instance IDs
and the earlier signer's certificate also link the copy to the original
and to every other copy made from it (see the note on linkability); that
is the purpose of the link, and the reason it is off by default.

A file is linked only when the plugin's checks find nothing in that
remaining content beyond the earlier signers and titles, which the setup
page names before the setting can be switched on. Everything else falls
back to SPEC-029's copy. The plugin stores nothing new: no value, no
redacted content, nothing in logs.

## Open questions

All resolved as proposed, Maurice van Loon, 2026-12-14.

1. **A separate setting, or a sixth choice?** Proposed: a separate
   setting "link to the original", off by default, shown under *clean and
   sign*, so that the five choices of SPEC-026 stay as they are.
2. **Which originals?** Proposed: valid or trusted only. An expired
   signer (SPEC-013) is still provenance, but a recipient would see a
   failure in the ingredient; proposed: not linked, SPEC-029's copy.
3. **When the remaining content holds more than signers and titles** (an
   action's description, a software agent with a user name): proposed:
   SPEC-029's unlinked copy, and the panel says why. Alternative: block.
4. **Redact everything that can be, or only what the plugin finds?**
   Proposed: everything that can be. The plugin's checks look for known
   kinds of personal data; redacting everything does not depend on them
   being complete. The cost: assertions without personal data (for
   example camera settings, or a training-and-mining assertion) are
   removed as well.
5. **A failed linked copy:** proposed: block, as SPEC-029, not a silent
   fall-back to the unlinked copy, so that a fault in signing is seen.
6. **Wording.** Proposed:

   | | English | Dutch |
   |---|---|---|
   | setting | Link to the original | Koppelen aan het origineel |
   | setup page | With Link to the original, a signed copy refers to the original's Content Credentials, with everything removed that can be removed. Everyone who receives it can still read the organisation and name of each earlier signer and each earlier title. Files in which the plugin finds anything else get a copy without the link. | Met Koppelen aan het origineel verwijst een ondertekende kopie naar de Content Credentials van het origineel, met alles verwijderd wat verwijderd kan worden. Iedereen die de kopie ontvangt, kan nog steeds de organisatie en naam van elke eerdere ondertekenaar en elke eerdere titel lezen. Bestanden waarin de plugin iets anders vindt, krijgen een kopie zonder koppeling. |
   | resource page | This file is downloaded as a copy without personal data in its metadata, with Content Credentials of %s, linked to the original. The names of earlier signers and earlier titles stay visible. | Dit bestand wordt gedownload als kopie zonder persoonsgegevens in de metadata, met Content Credentials van %s, gekoppeld aan het origineel. De namen van eerdere ondertekenaars en eerdere titels blijven zichtbaar. |

## Traceability

Filled when status becomes `implemented`. Every acceptance criterion maps to at
least one test; every source file maps back to this spec.

| Acceptance criterion | Test (file :: name / group) | Source (file/symbol) |
|----------------------|-----------------------------|----------------------|
| AC1 | `tests/unit/LinkSettingTest.php` (group SPEC-030); `tests/integration/link-setting.sh` | `include/levels.php` `c2pa_check_settings_to_save()`; `include/setup_page.php` `c2pa_check_render_profile()`; `pages/setup.php`; `languages/en.php`, `nl.php` (`c2pa_check_link`, `c2pa_check_link_does`) |
| AC2 | `tests/unit/LinkDownloadTest.php`; `tests/unit/LinkedCopyTest.php` :: ac2AnOriginalThatIsNotValidIsNotLinkedAndNotSigned; `tests/integration/link-download.sh` (AC2) | `include/guard.php` `c2pa_check_guard_links()`, `c2pa_check_guard_copy()`, `c2pa_check_guard_sign()`; `include/sign.php` `c2pa_check_sign_download()`, `c2pa_check_original_link()` |
| AC3 | `tests/unit/LinkedCopyTest.php` :: ac3* ; `tests/integration/link-download.sh` (linked copies) | `include/sign.php` `c2pa_check_sign_linked()`, `c2pa_check_redactable()`, `c2pa_check_write_definition()`, `c2pa_check_sign_run()` |
| AC4 | `tests/unit/LinkedCopyTest.php` :: ac4* | `include/sign.php` `c2pa_check_signed_result()`, `c2pa_check_manifest_linked()`, `c2pa_check_claim_fixed()`, `c2pa_check_claim_urls()`, `c2pa_check_opened_fixed()` |
| AC5 | `tests/unit/LinkedCopyTest.php` :: ac5*; `tests/unit/LinkDownloadTest.php` :: ac5AFailedLinkedCopyIsNotReplacedByAnUnlinkedOne; `tests/integration/link-download.sh` (AC5) | `include/sign.php` `c2pa_check_sign_run()`, `c2pa_check_sign_download()` |
| AC6 | `tests/integration/link-download.sh` (AC6) | `include/guard.php` `c2pa_check_guard_collection_file()` through `c2pa_check_guard_copy()` |
| AC7 | `tests/unit/LinkedCopyTest.php` :: ac3ALinkedCopyOfEachFormat, ac5*; `tests/unit/LinkDownloadTest.php`; `tests/integration/link-download.sh` (AC7) | `include/sign.php` `c2pa_check_sign_run()`; `include/guard.php` `c2pa_check_guard_copy()` |
| AC8 | `tests/unit/LinkTextsTest.php`; `tests/integration/link-download.sh` (AC8) | `include/guard.php` `c2pa_check_link_prediction()`, `c2pa_check_guard_link_prediction()`, `c2pa_check_render_link_panel()`, `c2pa_check_render_guard_warning()`; `hooks/view.php` `c2pa_check_view_link()`, `HookC2pa_checkViewRenderbeforerecorddownload()`; `include/setup_page.php`; `css/style.css`; `languages/en.php`, `nl.php`; `README.md` |

Step 1, the measurement: `tests/measurements/link-original.py`, `docs/measurements/2026-12-14-link-to-the-original.md`.

## Amendment 1 — trust lists

| Field    | Value                         |
|----------|-------------------------------|
| Status   | approved                      |
| Proposed | 2026-12-15                    |
| Approved | Maurice van Loon, 2026-12-15, with SPEC-035 |

Where this spec links an original that the verifier finds valid or trusted,
SPEC-035 asks one thing more.

### Changes

- AC2 and AC8: the original must be valid also for who has none of the trust
  lists. One whose certificate has expired, and that is valid here only because
  its time-stamp is on a list, is not linked: the user gets the signed copy
  without a link.
- AC8: the panel says why: "the certificate of the original has expired.
  Recipients without your trust list would see the original as expired."

### Why

c2patool 0.29.0 has none of the lists, and writes its own verdict on the
original into the linked copy (measured on fixture M, 2026-12-15:
`signingCredential.expired`). Everyone who receives the copy would read that.

### Open questions

- None.
