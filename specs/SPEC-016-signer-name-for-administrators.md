# SPEC-016: The signer's name for administrators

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

`PROPOSAL.md` section 4 lists the certificate subject among the privacy
findings of version 1: the certificate that signed a file can name a
person. The plugin cannot tell a person's name from an organisation's, so
a category alone ("there is a name") would appear on every signed file and
say little. Maurice van Loon decided in SPEC-015 (open questions, option
(b)) that administrators see the name itself and judge.

This is the plugin's first stored **value** from a file. Everything else it
keeps is a category, a place, a code, a hash or a time. This spec fixes
where the value is kept, who sees it and where it never goes.

Two facts limit what the name means:

- The plugin verifies without trust settings (SPEC-002), so no signer is
  ever confirmed. Anyone can make a certificate with any name in it. The
  name is what the certificate says, not who signed.
- With the verdict `invalid` the signature itself may be wrong. The name
  is still in the file, so for privacy it still counts.

Measured (2026-12-10, bundled verifier `v0.13.0`, the 34 corpus files read
from the verifier repository; only counts and lengths printed): all 31
signed files have an organisation and a common name; the longest are 25 and
47 characters. The fixtures' signer reads `C2PA_ResourceSpace TEST` /
`C2PA_ResourceSpace TEST Signer - not trusted`.

## Scope

**In scope**

- **Read** from the verifier's report, which is already made:
  `signatureInfo['issuer']` (the organisation, O, in the signer's
  certificate, despite its name) and `signatureInfo['common_name']` (CN).
  The text `(no CN)`, which the verifier gives for a missing CN, counts as
  absent.
- **Clean before storing:** invalid UTF-8 counts as absent; control and
  invisible formatting characters (Unicode category C, which includes the
  ones that reverse text direction) are removed; white space is trimmed;
  at most 200 characters are kept. The database runs in strict mode
  (measured), where a longer value would fail and take the verdict with it.
- **Store** in `c2pa_check_verification`, columns `signer_organization` and
  `signer_name`. `NULL`: not read yet, or an error row. Empty: read, and
  there is none. A new check replaces both; permanent deletion of the
  resource removes them with the row (SPEC-001 amendment 2).
- **Show** in the panel's administrator part (permission `a`), for every
  signed file whatever the verdict, with the sentence that the name is not
  confirmed. The columns are queried for administrators only.
- **Older rows:** a sixth cron selection, last in line: rows with
  `has_manifest` 1 and `signer_name` `NULL`. Each is checked whole, once.

**Out of scope** (each needs its own spec before it may be built)

- The name in the report, the CSV, the log, the API or search.
- Judging whether a name is a person's; confirming the signer against a
  trust list.
- The signers of ingredients (the report gives the active manifest's only),
  other certificate fields (e-mail, country, serial number) and the other
  certificates in the chain.
- A setting to turn this off (decided: none, open question 2).

## Behavior

- **AC1 — Stored** *(unit and integration)*
  - When fixture C is uploaded, its row holds the test signer's
    organisation and name. For fixture A (unsigned) both are empty.
- **AC2 — Shown to administrators** *(unit and integration)*
  - The panel of C shows organisation, name and the sentence, in English
    and Dutch. A missing part is left out; with neither, nothing is shown.
    The verdicts `valid`, `expired` and `invalid` all show it.
- **AC3 — Not to others** *(unit and integration)*
  - A user without permission `a`, and an external share link, get no name;
    for that user the columns are not queried.
- **AC4 — Hostile names** *(unit; error path)*
  - HTML is escaped; control and formatting characters are gone; 10,000
    characters become 200; invalid UTF-8 and `(no CN)` become empty; a
    name with accents and with a four-byte character survives. The verdict
    is stored in every case, without a PHP warning.
- **AC5 — Older rows** *(cron)*
  - A signed row with `signer_name` `NULL` is checked once and filled, and
    not selected again. An unsigned row and an error row are not selected.
- **AC6 — Nowhere else** *(integration)*
  - The name is not in the report, the CSV, the privacy row or the error
    log, and the stored original is unchanged.
- **AC7 — Removed** *(integration)*
  - After the file is replaced by fixture A both columns are empty; after
    permanent deletion the row is gone.

## References

- Verifier `v0.13.0`: `src/Verifier/Verifier.php` (`signatureInfo()`: the
  leaf's O as `issuer`, its CN; `null` when the chain cannot be read),
  `src/Trust/Certificate.php` (`subjectCn()`, `(no CN)`).
- The plugin: `include/verification.php` (`c2pa_check_verify_resource()`,
  whose file comment says no value is stored and changes with this spec),
  `hooks/view.php`, `include/panel.php`, `include/library_scan.php`.
- SPEC-001 amendment 2, SPEC-002, SPEC-004, SPEC-006, SPEC-013, SPEC-015.
- Oracle: `c2patool` 0.29.0 `signature_info` of fixture C.

## Design sketch

Illustrative only.

```php
// dbstruct: signer_organization,varchar(200),YES,,,
//           signer_name,varchar(200),YES,,,
function c2pa_check_clean_name(mixed $value): string;   // '' when absent
function c2pa_check_scan_signer_missing(int $afterRef, int $limit): ?array;
```

Two steps: (1) read, clean, store, cron (AC1, AC4, AC5, AC7); (2) show
(AC2, AC3, AC6).

## Privacy

The value can be a person's name. It is already in the file, where anyone
with the original can read it; the plugin adds a second copy, in the
database and so in its backups. Kept to: two fields, the verification row,
administrators, as long as the row exists. Deactivating the plugin leaves
its tables, and so the names, in place; moving a resource to the deleted
state does too.

## Open questions

1. **Wording** (resolved, approved as written by Maurice van Loon,
   2026-12-10):
   - "Signed by (according to the certificate)" / "Ondertekend door
     (volgens het certificaat)";
   - "This name has not been confirmed. It may be a person's name." /
     "Deze naam is niet bevestigd. Het kan de naam van een persoon zijn."
2. **A switch to turn it off** (resolved, 2026-12-10): none; one more
   setting for a field only administrators see.
3. **Show on `invalid`** (resolved, 2026-12-10): yes, see Problem.

## Traceability

Filled when status becomes `implemented`.

| Acceptance criterion | Test (file :: name / group) | Source (file/symbol) |
|----------------------|-----------------------------|----------------------|
| AC1 | `tests/unit/SignerNameTest.php` :: `ac1*`; `tests/integration/signer-name.sh` (AC1) | `include/verification.php` :: `c2pa_check_verify_stream()`, `c2pa_check_verify_resource()`; `dbstruct/table_c2pa_check_verification.txt` |
| AC2 | `tests/unit/SignerNameDisplayTest.php` :: `ac2*`; `tests/integration/signer-name.sh` (AC2) | `include/panel.php` :: `c2pa_check_render_signer()`; `languages/en.php`, `languages/nl.php` |
| AC3 | `tests/unit/SignerNameDisplayTest.php` :: `ac3*`; `tests/integration/signer-name.sh` (AC3) | `hooks/view.php` :: `HookC2pa_checkViewCustompanels()` |
| AC4 | `tests/unit/SignerNameTest.php` :: `ac4NamesAreCleanedAndTheVerdictIsStored`, `ac4ANameTheDatabaseRefusesDoesNotCostTheVerdict`, `ac4WithoutANameAFailedWriteIsNotTriedAgain`; `tests/unit/SignerNameDisplayTest.php` :: `ac4HtmlIsEscapedAndOtherCharactersSurvive` | `c2pa_check_clean_name()`; `include/upload_hook.php` :: `c2pa_check_store_row()` |
| AC5 | `tests/unit/SignerNameTest.php` :: `ac5*`; `tests/integration/signer-name.sh` (AC5) | `include/library_scan.php` :: `c2pa_check_scan_signer_missing()`, `c2pa_check_cron_scan()`, `c2pa_check_cron_checks()` |
| AC6 | `tests/integration/signer-name.sh` (AC6) | nothing reads the columns but `hooks/view.php` |
| AC7 | `tests/integration/signer-name.sh` (AC7) | `c2pa_check_store_row()`; `include/delete_hook.php` |

Step 1 (read, clean, store, cron) and step 2 (show) built 2026-12-10.

## Amendment 1 — who may, by permission

| Field    | Value                         |
|----------|-------------------------------|
| Status   | approved                      |
| Proposed | 2026-12-15                    |
| Approved | Maurice van Loon, 2026-12-15, with SPEC-034 |

Where this spec says "administrators" or "permission `a`", the table in
SPEC-034 holds.

### Changes

AC2 and AC3: the signer's organisation and name are shown to who may read, and
are queried for them only.

### Open questions

- None.

## Amendment 2 — a trusted signer's name

| Field    | Value                         |
|----------|-------------------------------|
| Status   | approved                      |
| Proposed | 2026-12-15                    |
| Approved | Maurice van Loon, 2026-12-15  |

With trust lists (SPEC-035), the panel of a trusted file said at the top that
the signer is on a trust list, and under the name that it has not been
confirmed.

### Changes

AC2: with the verdict `trusted`, the sentence under the name is "A certificate
authority on your trust list vouches for this name. It may be a person's name."
("Een certificaatuitgever op uw vertrouwenslijst staat in voor deze naam. Het kan
de naam van een persoon zijn."). With every other verdict it stays as it is.

### Traceability

`tests/unit/SignerNameDisplayTest.php` :: `ac2TheApprovedWording`,
`ac2BothPartsAndTheSentenceWhateverTheVerdict`;
`tests/integration/trust-verdict.sh` ("SPEC-016 amendment 2");
`include/panel.php` `c2pa_check_render_signer()`.

### Open questions

- None.
