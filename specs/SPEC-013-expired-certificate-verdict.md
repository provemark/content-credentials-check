# SPEC-013: A verdict for an expired signer certificate

| Field      | Value                                             |
|------------|---------------------------------------------------|
| Status     | implemented                                       |
| Author     | Maurice van Loon                                  |
| Approved   | Maurice van Loon, 2026-12-09                      |
| Supersedes | —                                                 |

> Lifecycle: `draft` → maintainer approves → `approved` → tests-first →
> `implemented` (Traceability filled). No implementation code while `draft`.
> Only the Traceability section of an `approved` spec may change without a new
> approval; everything else needs a proposed amendment.

## Problem

Measured on 2026-12-09 (`docs/measurements/2026-12-09-real-world-files.md`,
finding 1): files from production writers are shown as damaged once their
signer certificate has expired. For Adobe Lightroom Classic, Google Pixel
10, Amazon Titan and Microsoft Bing Image Creator files, the verifier
(0.13.0, no trust settings) reports:

| | Lightroom, Pixel 10, Amazon, Bing | Nikon (2022) |
|---|---|---|
| state | `Invalid` | `Invalid` |
| failure | `signingCredential.expired`, `signingCredential.untrusted` | the same |
| success | `timeStamp.validated`, `assertion.hashedURI.match`, `assertion.dataHash.match` (Bing: `assertion.boxesHash.match`) | the hash matches, no time-stamp code |
| informational | `timeStamp.untrusted` | — |
| signature time | the time-stamp's time | none |

So the content is unchanged, the claim signature verifies, and four files
carry a time-stamp from the moment of signing that verifies but whose
authority is not on a trust list. Without trust settings the verifier does
not rely on that time-stamp and judges the certificate at today's date
(the verifier's SPEC-017; C2PA Technical Specification 2.4, §14.5 and
§15). `c2patool` 0.29.0 calls Lightroom, Amazon and Bing `Valid`, Pixel 10
and Nikon `Invalid`.

The plugin maps the state straight to `invalid` (SPEC-002) and then shows,
for all five, two statements that are not true for them:

- verdict: "Content Credentials present but they do not verify: the file
  or its credentials changed after signing, or are damaged";
- code text for `signingCredential.expired`: "The signer certificate was
  not valid at the time of signing."

Google's Pixel 10 certificates last about three months, so every Pixel
photo in a library gets this verdict a few months after it was taken.

## Scope

**In scope**

- A new verdict `expired`, stored in `c2pa_check_verification.status`,
  when the verifier's state is `Invalid` and the active manifest's failure
  codes are `signingCredential.expired`, optionally with
  `signingCredential.untrusted`, and nothing else.
- Two new nullable columns in `c2pa_check_verification`, written on every
  check from now on:
  - `timestamp_status`: `untrusted` when the active manifest has
    `timeStamp.validated` and `timeStamp.untrusted`; `trusted` when it has
    `timeStamp.trusted`; `none` otherwise;
  - `signed_at`: the signature time the verifier reports when
    `timestamp_status` is `untrusted` or `trusted`, else NULL (UTC).
- Panel, report, CSV and setup page show the new verdict with its own
  text, English and Dutch:
  - verdict: the file has not changed since it was signed, but the signer
    certificate has expired;
  - with `timestamp_status` `untrusted`: the file carries a time-stamp
    from `signed_at`, from an authority that is not on a trust list, so
    the plugin cannot confirm the certificate was valid then;
  - with `none`: the file carries no time-stamp, so when it was signed
    cannot be confirmed.
- The text for the code `signingCredential.expired` becomes true in every
  case: the certificate is not valid at the moment it was checked, which
  is today's date unless a trusted time-stamp shows when the file was
  signed.
- Rows checked before this spec: a fourth cron selection (after SPEC-009
  and SPEC-011) checks once more, with the whole check, every resource
  whose row has `status` `invalid`, `timestamp_status` NULL and
  `signingCredential.expired` among its failure codes. After that check
  `timestamp_status` is set, so it is not selected again.

**Out of scope** (each needs its own spec before it may be built)

- Trust settings: roots for time-stamp authorities or signers (proposal
  (a) of the measurement), and with them the verdict `trusted`.
- Any change to other verdicts, to the verifier, or to files.
- Fetching remote manifests, OCSP or revocation.

## Behavior

- **AC1 — Expired, with a time-stamp**
  - Given a verifier report with state `Invalid`, failure codes exactly
    `signingCredential.expired` and `signingCredential.untrusted`, success
    `timeStamp.validated`, informational `timeStamp.untrusted` and a
    signature time
  - When the resource is checked
  - Then its row has `status` `expired`, `timestamp_status` `untrusted`,
    `signed_at` the signature time, and the failure codes as before.
  - (Unit test on the mapping with reports shaped as the measured ones;
    oracle for the shape: the verifier 0.13.0 on the Lightroom, Pixel 10,
    Amazon and Bing files of its corpus, recorded in the measurement.)

- **AC2 — Expired, without a time-stamp**
  - Given fixture F: the neutral base image, signed without a time-stamp
    with a clearly marked test certificate (`TEST ONLY`) that was valid for
    one minute around the moment of signing and has expired since
  - When it is uploaded
  - Then its row has `status` `expired`, `timestamp_status` `none`,
    `signed_at` NULL, and its panel shows the "no time-stamp" text.

- **AC3 — Everything else stays as it was** *(error path)*
  - Given failure codes that contain anything besides
    `signingCredential.expired` and `signingCredential.untrusted` (for
    example `assertion.dataHash.mismatch`, as in the Truepic files and in
    fixture E-changed), or no `signingCredential.expired`, or a state
    other than `Invalid`
  - Then the verdict is what SPEC-002 gives (`invalid`, `valid`, …);
    `timestamp_status` is still recorded.
  - And unknown or malformed time-stamp codes give `timestamp_status`
    `none`, never `trusted`.

- **AC4 — Panel**
  - Given rows with `expired` and `timestamp_status` `untrusted` and
    `none`
  - Then the panel shows the verdict text, the time-stamp sentence that
    matches, `signed_at` in the second case, the failure codes with the
    new text for `signingCredential.expired`, and no "changed after
    signing, or damaged"; English and Dutch.
  - And the download warning of SPEC-005 is shown as for `valid`: an
    expired certificate does not make the credentials worthless, and a
    download that writes metadata still breaks them.

- **AC5 — Report and CSV**
  - The report counts `expired` as its own verdict with its own label,
    lists those resources as it lists `invalid` ones, and the CSV writes
    `expired` in the verdict column.

- **AC6 — Rows from before** *(cron)*
  - Given rows with `status` `invalid`, `timestamp_status` NULL and
    `signingCredential.expired` among the failure codes (also with other
    codes)
  - When cron runs
  - Then each is checked once more (after the selections of SPEC-006,
    SPEC-009 and SPEC-011, within the same budget, lowest `ref` first),
    gets `timestamp_status` and its verdict under this spec, and is not
    selected in the next run, also when it stays `invalid`.

- **AC7 — Read-only, no values**
  - Only the plugin's tables are written; nothing is logged; `signed_at`
    is a time, not personal data of the signer.

## References

- C2PA Technical Specification 2.4: §14.5 (time-stamps), §15 (status
  codes `signingCredential.expired`, `timeStamp.validated`,
  `timeStamp.untrusted`, `timeStamp.trusted`).
- Verifier `provemark/c2pa-verifier` 0.13.0: `Verifier::verify()`,
  `VerificationReport` (`result->state`, `validation_results.activeManifest`
  `failure`, `success`, `informational`; `signatureInfo['time']`); its
  SPEC-017 (time-stamps; `expired` lifted only with a trusted authority).
- Measurement `docs/measurements/2026-12-09-real-world-files.md` (the
  codes above were read with the verifier 0.13.0 on 2026-12-09).
- Plugin: `include/verification.php` (`c2pa_check_verify_stream()`,
  verdict mapping), `include/panel.php`, `hooks/view.php`
  (`c2pa_check_view_download_state()`), `include/report.php`
  (`C2PA_CHECK_REPORT_VERDICTS`), `include/library_scan.php`,
  `dbstruct/table_c2pa_check_verification.txt`, `languages/`.
- SPEC-002 (verdicts), SPEC-004 (panel), SPEC-005 (download warning),
  SPEC-006 (report), SPEC-009 and SPEC-011 (cron selections).
- Reasoned, not measured: that ResourceSpace adds the two columns to the
  existing table from `dbstruct/` on the next page load, as it created the
  tables (SPEC-001); the integration test checks it on a table created
  before.

## Design sketch

```php
// include/verification.php
function c2pa_check_verdict(string $state, array $failureCodes): ?string;
//   'Invalid' + codes ⊆ {expired, untrusted} + expired ∈ codes → 'expired'
function c2pa_check_timestamp_status(array $successCodes, array $infoCodes): string;
//   'trusted' | 'untrusted' | 'none'
```

```text
dbstruct/table_c2pa_check_verification.txt  (added)
timestamp_status,varchar(20),YES,,,
signed_at,datetime,YES,,,
```

## Privacy

No personal data added. `signed_at` is the time of signing as the
time-stamp states it; the time-stamp authority's name is not stored.

## Open questions

- **Name and listing** — resolved 2026-12-09 by Maurice: as proposed.
  Was: proposal: verdict `expired`, report label
  "Certificate expired", listed like `invalid`, so an administrator sees
  which files other tools may call invalid. Alternative: not listed, as
  the content is unchanged.
- **Show `signed_at`** — resolved 2026-12-09 by Maurice: as proposed.
  Was: proposal: yes, in the panel only (not in the
  CSV). Alternative: only say that a time-stamp is present.
- **Download warning for `expired`** — resolved 2026-12-09 by Maurice:
  as proposed. Was: proposal: yes, as for `valid`.
  Alternative: no warning, as the credentials no longer fully verify.
- **Fixture F** — settled by a probe on 2026-12-09, not a question:
  `c2patool` 0.29.0 refuses a certificate that is already expired ("the
  certificate was not valid at time of signing"), but signs with one that
  is valid for one minute; after that minute the verifier 0.13.0 gives
  `Invalid` with `signingCredential.expired` and
  `signingCredential.untrusted`, `assertion.dataHash.match`, no time-stamp
  code, and `c2patool` gives `Invalid` with the same two codes: the shape
  of the Nikon file. `tests/fixtures/make-fixtures.sh` makes F that way
  (it waits out the minute). A file with a time-stamp needs a time-stamp
  authority, which is not available offline, so AC1 is tested on reports
  shaped as measured.

## Traceability

Filled when status becomes `implemented`.

| Acceptance criterion | Test (file :: name / group) | Source (file/symbol) |
|----------------------|-----------------------------|----------------------|
| AC1 | `tests/unit/ExpiredVerdictTest.php` :: `ac1*` (4 tests: the measured code shapes, the signing time in UTC) | `include/verification.php` :: `c2pa_check_status()`, `c2pa_check_only_expired()`, `c2pa_check_timestamp_status()`, `c2pa_check_signed_at()`, `c2pa_check_verify_stream()`, `c2pa_check_verify_resource()` |
| AC2 | `tests/unit/ExpiredVerdictTest.php` :: `ac2*` (2 tests, fixture F and C through the real verifier); `tests/integration/expired-upload.sh` :: "AC2 …" | `tests/fixtures/make-fixtures.sh` (F); `include/verification.php` |
| AC3 | `tests/unit/ExpiredVerdictTest.php` :: `ac3*` (8 cases of other verdicts; malformed time-stamp codes; no facts; no time without a time-stamp; error rows; handed to the privacy scan); `tests/integration/expired-upload.sh` :: "AC3 …" | `include/verification.php`; `dbstruct/table_c2pa_check_verification.txt` (`timestamp_status`, `signed_at`) |
| AC4 | `tests/unit/ExpiredDisplayTest.php` :: `ac4*` (9 tests: both time-stamp sentences, an unreadable time, other values, other verdicts, the code text, Dutch, the download line, the view hook); `tests/integration/expired-upload.sh` :: "AC4 …" (F's page in English and Dutch) | `include/panel.php` :: `c2pa_check_render_panel()`, `c2pa_check_render_timestamp()`; `hooks/view.php` (query, `c2pa_check_view_download_state()`); `languages/en.php`, `languages/nl.php` (`c2pa_check_status_expired`, `c2pa_check_timestamp_*`, `c2pa_check_code_signingCredential.expired`) |
| AC5 | `tests/unit/ExpiredDisplayTest.php` :: `ac5TheReportCountsAndListsExpired`; `tests/integration/expired-upload.sh` :: "AC5 …"; `tests/integration/report.sh` (its oracle knows `expired`) | `include/report.php` (`C2PA_CHECK_REPORT_VERDICTS`, listing rule); `languages/*` (`c2pa_check_report_verdict_expired`) |
| AC6 | `tests/unit/ExpiredRecheckTest.php` :: `ac6*` (5 tests: the query, a failing query, the fourth selection with and without ExifTool, the whole check); `tests/integration/expired-upload.sh` :: "AC6 …" (one cron run, then the next leaves the rows alone) | `include/library_scan.php` :: `c2pa_check_scan_expired_before()`, `c2pa_check_cron_checks()`, `c2pa_check_cron_scan()` |
| AC7 | `tests/integration/expired-upload.sh` :: "AC7 …" (ResourceSpace adds both columns to a table from before; no PHP line in the log) | `dbstruct/table_c2pa_check_verification.txt` |

Notes from implementation (step 1):

- Measured: ResourceSpace adds the two columns to an existing table. When
  the first `REPLACE INTO` names a column the table lacks, `ps_query()`
  runs `check_db_structs()` and retries (release 11.0 r30336,
  `include/database_functions.php`, around line 490). The integration test
  drops both columns first and sees them come back with the upload of F.
- A `timeStamp.*` code among the failures makes `timestamp_status` `none`
  even with `timeStamp.trusted`: fail closed, not more than the spec
  allows.
- Fixture F: `make-fixtures.sh` regenerates every signed fixture, so C, D,
  E, E-changed and the test certificates were replaced together; all
  checks pass with the new set.
- Mutations, each caught: no `expired` verdict (also by the integration
  test); `expired` with any other code; `validated` alone counted as a
  time-stamp; a failing time-stamp ignored; no UTC conversion; error rows
  with `none`; `expired` not handed to the privacy scan. "A signing time
  without a time-stamp" first survived; a test for it was added.

Notes from implementation (step 2):

- Red first: 9 of 10 new display tests failed. Icon `icon-shield-half`
  (in ResourceSpace 11.0's icon set).
- A signing time that is not `Y-m-d H:i:s` gives an undated sentence
  (`untrusted-undated`), so nothing unexpected is printed.
- The time-stamp sentence is shown to everyone who sees the verdict, as
  the verdict itself; the time is not personal data (Privacy).
- Existing tests changed because SPEC-013 changes their rules: the
  verdict counts in `ReportTest.php`, and the oracle in
  `tests/integration/report.sh` (verdict list and listing rule).
- Mutations, each caught: the panel not knowing `expired`; no failure list
  for it; no download line (panel, and the view hook not asking); no
  time-stamp columns read; `expired` not listed; undated shown as dated;
  a time-stamp sentence for other verdicts.

Notes from implementation (step 3):

- Red first: all 5 new tests failed. Two existing tests that count the
  cron's queries (`RecheckTest.php`, `ExiftoolRecheckTest.php`) now expect
  the fourth selection.
- The selection matches the code as a JSON string (`LIKE
  '%"signingCredential.expired"%'`), so a longer code name that contains
  it is not selected.
- Every check stores a `timestamp_status` (error rows have status
  `error`, which is not selected), so `timestamp_status IS NULL` is the
  stop condition, not the verdict.
- Mutations, each caught by the unit tests: no stop condition; any
  verdict; any codes; no fourth selection; the file-only re-check instead
  of the whole check. The integration test does not catch "no stop
  condition": no fixture stays `invalid` with `signingCredential.expired`
  after a new check. It shows the rows are left alone after one run, and
  that a row without the code is not selected.

## Amendment 1 — trust lists

| Field    | Value                         |
|----------|-------------------------------|
| Status   | approved                      |
| Proposed | 2026-12-15                    |
| Approved | Maurice van Loon, 2026-12-15, with SPEC-035 |

Where this spec excludes trust settings, SPEC-035 holds.

### Changes

- An expired certificate is no fault when a time-stamp from within its validity
  is from an authority on a list for time-stamps. The verdict is then `trusted`
  or `valid`, and no longer `expired`.
- Without such a list, everything here holds as it is.

### Open questions

- None.
