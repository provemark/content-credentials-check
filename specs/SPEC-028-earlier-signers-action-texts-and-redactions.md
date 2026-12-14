# SPEC-028: Earlier signers, action texts and redacted parts

| Field      | Value                                             |
|------------|---------------------------------------------------|
| Status     | implemented                                       |
| Author     | Maurice van Loon                                  |
| Approved   | Maurice van Loon, 2026-12-13                      |
| Supersedes | —                                                 |

> Lifecycle: `draft` → maintainer approves → `approved` → tests-first →
> `implemented` (Traceability filled). No implementation code while `draft`.
> Only the Traceability section of an `approved` spec may change without a new
> approval; everything else needs a proposed amendment.

## Problem

The measurement of 2026-12-13 (`docs/measurements/2026-12-13-re-signing.md`)
signed cleaned copies again with the original as ingredient. It found that
the plugin's own manifest findings (SPEC-003 amendment 1, SPEC-014,
SPEC-015) are wrong in three ways for files with earlier versions:

1. **An earlier signer's name is not reported.** Each earlier version in
   the credentials keeps its own signature, and with it the signer's
   certificate. The certificate names an organisation and a common name,
   which can be a person ("ZQ-SIGNER Test Person" in the measurement).
   SPEC-016 shows the *active* signer to administrators; the signers of
   earlier versions are not read at all. SPEC-015 left them out because the
   verifier's `toArray()` gives `signature_info` for the active manifest
   only.
2. **An action's text is not reported.** An action may carry a
   `description`, free text (C2PA 2.4 §18.15). A text such as "retouched
   for <name>" stays in every later version. SPEC-015 left actions out:
   "reading free text for names is detection".
3. **A redacted thumbnail is reported as present.** When an assertion is
   redacted (C2PA 2.2 §6.8, as read for the measurement), its content is
   gone and the claim lists it in `redacted_assertions`; the ingredient
   that pointed at it still holds the reference. The plugin reports
   `embedded_image` / `ingredient.thumbnail` for that reference: a false
   finding (image I in the measurement).

Without these, signing again (planned as the next specs) would hand out a
file whose earlier signer's name and action texts nobody was told about,
and would show a finding for a thumbnail that was removed. All three also
matter without signing: files from cameras and editors already arrive with
earlier versions.

This spec reverses two "out of scope" lines of SPEC-015 (the signers of
earlier versions; the action description) by Maurice's decision of
2026-12-13 to prepare signing again. It does not read free text for names:
a present description is reported as a category, like a file name.

Measured (2026-12-13, bundled verifier `v0.13.0`, in the development
container, on two files of the measurement, test signers only):

| What | Where in the verifier's supported API | Seen |
|---|---|---|
| Signer of each judged manifest | `VerificationReport::evidence()[label]->certificates[0]` (DER, leaf first; SPEC-082 of the verifier) | an entry for the active manifest and for every ingredient manifest, each with its chain; `openssl_x509_parse()` gives O and CN |
| Redacted assertions | `VerificationReport::toCrJson()`, per manifest the claim's own `redacted_assertions` (absolute URIs) | the redacted ingredient thumbnail of image I is listed; `toArray()` still shows the ingredient's `thumbnail` reference, with the format `application/octet-stream` |
| Action description | `toArray()`, assertions `c2pa.actions` / `c2pa.actions.v2`, `data.actions[n].description` | present in the measurement's test files; SPEC-015 measured it in one corpus file (Pixel 10) |

## Scope

**In scope**

- **A category `earlier_signer`** ("Name of an earlier signer"): the
  organisation or common name in the leaf certificate of a manifest other
  than the active one. Items `signer.organization` and `signer.name`, place
  `ingredient_manifest`. A name is present under SPEC-016's cleaning
  (invalid UTF-8, control characters, white space, `(no CN)` count as
  absent). The active signer stays as SPEC-016 has it: shown as a value,
  not a finding.
- **A category `action_text`** ("Text in a recorded action"): an action
  with a non-empty string `description`, in `c2pa.actions` or
  `c2pa.actions.v2` (any instance, `__n`), in any manifest. Item
  `action.description`, places `manifest` and `ingredient_manifest`. The
  text is not read for names.
- **Redacted parts give nothing:** a thumbnail (ingredient or claim) whose
  assertion is listed in any manifest's `redacted_assertions` is not a
  finding. Read from `toCrJson()`; the URIs are compared as absolute URIs
  (`self#jumbf=/c2pa/<label>/c2pa.assertions/<label>`).
- **Levels** (SPEC-019): `earlier_signer` medium in the general profile,
  high in the source profile; `action_text` low in general, medium in
  source.
- **Rules version 7;** cron checks older rows once more (SPEC-003
  amendment 1, unchanged).
- **Shown** as the other categories: panel for administrators, report,
  CSV, search (SPEC-024, by level), English and Dutch.
- **The values page** (SPEC-023) shows, for an administrator who opens it,
  the earlier signers' names and the action texts read at that moment,
  cleaned as SPEC-016; nothing of it is kept.
- **Fixtures** made by `make-fixtures.sh` with marked test signers:
  - **J:** a parent signed by a second test signer whose common name is a
    fictitious person ("Test Person (fictitious) - TEST, not trusted"), with
    a `c2pa.edited` action whose description names that fictitious person;
    signed again with the parent as `--parent` by the usual test signer.
    Expected: `earlier_signer` (`ingredient_manifest`, `signer.name` and
    `signer.organization`) and `action_text` (`ingredient_manifest`), plus
    what SPEC-015 finds.
  - **K:** fixture I signed again with the parent as ingredient and the
    parent's ingredient thumbnail redacted (the measurement's "candidate"
    settings). Expected: no `embedded_image` / `ingredient.thumbnail` at
    `ingredient_manifest`.

**Out of scope** (each needs its own spec before it may be built)

- Deciding whether a name or text is a person's (detection).
- Action `parameters`, `softwareAgent` and other keys (SPEC-015 measured
  that none names a person); the signer's time-stamp authority.
- Other redacted assertions: their content is already gone from
  `toArray()`; only the thumbnail references stay behind.
- Signing again, removing or redacting anything (version 1 never changes a
  file; SPEC-029 and later).

## Behavior

- **AC1 — An earlier signer** *(unit)*
  - Given a report whose evidence has, for a manifest other than the active
    one, a leaf certificate with an organisation and a common name
  - Then the findings include `earlier_signer` at `ingredient_manifest`
    with the items `signer.organization` and `signer.name`, once each
    however many earlier manifests have them.

- **AC2 — The active signer is not a finding** *(unit)*
  - Given a report with evidence for the active manifest only
  - Then there is no `earlier_signer`; fixtures A to I give exactly the
    findings they give now.

- **AC3 — Action texts** *(unit)*
  - Given an action with a description in the active manifest, and one in
    an ingredient manifest, in `c2pa.actions.v2` and in `c2pa.actions__1`
  - Then the findings include `action_text` at `manifest` and at
    `ingredient_manifest`, item `action.description`; an action without a
    description, or with an empty or non-string one, gives nothing.

- **AC4 — A redacted thumbnail** *(unit and integration)*
  - Given fixture K, and a report shape whose ingredient thumbnail is listed
    in a claim's `redacted_assertions`
  - Then that thumbnail gives no `embedded_image`; the same report without
    the redaction does.

- **AC5 — Fixture J** *(integration)*
  - When `J-signed-earlier-signer.jpg` is uploaded through the API
  - Then its privacy row holds the findings named under Scope, with
    `rules_version` 7, and no name or text; the panel lists them for an
    administrator in English and Dutch with their levels and nothing for a
    user; the report, CSV and search count and find them; the values page
    shows the fictitious name and text to an administrator.

- **AC6 — Odd shapes** *(unit; error path)*
  - Given evidence without certificates, a certificate that does not parse,
    a certificate without O or CN, an `actions` that is not a list or holds
    non-maps, a crJSON that is not JSON or has no `manifests`, a
    `redacted_assertions` that is not a list
  - Then each gives nothing for that part, no PHP warning, and the other
    findings are as without it. When the redactions cannot be read,
    thumbnails are reported as now (a false finding is preferred over a
    missed one).

- **AC7 — Rows from before** *(cron)*
  - Given a privacy row with `rules_version` 6
  - When cron runs
  - Then the resource is checked once more and gets version 7.

- **AC8 — No values** *(integration)*
  - No signer name, action text or redaction URI reaches the database, the
    report, the CSV or the log; the values page keeps nothing; the stored
    original is unchanged.

## References

- Specification: C2PA Technical Specification 2.2 §6.8 (redaction:
  `redacted_assertions` in the claim, as read for the measurement); 2.4
  §18.15 (actions, `description`) and §14.5 (`x5chain`, the signer's
  certificate chain, leaf first).
- Verifier `v0.13.0` as bundled: `src/Verifier/VerificationReport.php`
  (`evidence()`, `toCrJson()`), `src/Verifier/ManifestEvidence.php`
  (`certificates`), `src/Verifier/CrJsonDocument.php` (the claim's
  `redacted_assertions`), `src/Manifest/ManifestStore.php`
  (`ingredientsArray()`: the `thumbnail` reference kept for a redacted
  assertion).
- SPEC-003 amendment 1, SPEC-014, SPEC-015, SPEC-016, SPEC-019, SPEC-023,
  SPEC-024; `docs/measurements/2026-12-13-re-signing.md`.
- Oracle: `c2patool` 0.29.0 on fixtures J and K (`c2patool <file>
  --detailed` lists the ingredient manifest's signer, the action
  description, and the claim's `redacted_assertions`).
- Reasoned: that `evidence()` has an entry for every ingredient manifest in
  every file, not only in the two measured; step 1 measures it on the 34
  corpus files (counts only), with the time `toCrJson()` adds.

## Design sketch

Illustrative only.

```php
// include/privacy.php
const C2PA_CHECK_PRIVACY_RULES = 7;

// c2pa_check_manifest_findings(array $report, array $signers = [], array $redacted = [])
//   $signers:  label => ['organization' => ?string, 'name' => ?string], from evidence()
//   $redacted: list of absolute URIs, from toCrJson()
// include/verification.php: c2pa_check_earlier_signers(VerificationReport $r): array
//                           c2pa_check_redacted(VerificationReport $r): list<string>
```

## Privacy

Reads the names in earlier certificates and the texts of actions; stores
only the fixed category and item names. The values page shows them to an
administrator at the moment of asking, as SPEC-023 does for other values,
and keeps nothing. No name, text or URI is logged.

## Open questions

All resolved as proposed, Maurice van Loon, 2026-12-13.

- **Action texts in the active manifest** (resolved). Proposed: report
  them too; they are in the file the same way. Alternative: only earlier
  versions, as SPEC-015 does for titles, because the active text describes
  the file as it is. Some cameras write a description into every photo, so
  this may appear often; its level is therefore low in the general
  profile.
- **Where the redactions are read** (resolved). Proposed: `toCrJson()`,
  part of the verifier's public report. Alternatives: (a) the format
  `application/octet-stream` that `toArray()` gives a thumbnail it cannot
  read: no promise, and it also covers thumbnails that are damaged, not
  redacted; (b) the `store` property, which the verifier marks as not part
  of its public API (its SPEC-025).
- **Wording** (resolved): "Name of an earlier signer (can be a person)" /
  "Naam van een eerdere ondertekenaar (kan een persoon zijn)", advice
  "Check whether this name may be passed on." / "Controleer of deze naam
  doorgegeven mag worden."; "Text in a recorded action (may contain a
  name)" / "Tekst bij een vastgelegde bewerking (kan een naam bevatten)",
  advice "Check the text on the values page." / "Bekijk de tekst via
  Waarden bekijken."
- **Levels** (resolved): as proposed under Scope.
- **Numbering** (resolved): the plan reserved SPEC-028 for links between
  files. This spec takes the next free number; links get a later one.

## Traceability

Filled when status becomes `implemented`. Every acceptance criterion maps to at
least one test; every source file maps back to this spec. Fixtures K and L
(amendment 1) and the person signer: `tests/fixtures/make-fixtures.sh`. The
measurement: `tests/measurements/earlier-signers.py`,
`docs/measurements/2026-12-13-earlier-signers.md`.

| Acceptance criterion | Test (file :: name / group) | Source (file/symbol) |
|----------------------|-----------------------------|----------------------|
| AC1 | `tests/unit/EarlierSignerTest.php` :: `ac1*`; `tests/integration/earlier-signers.sh` (AC5, the row) | `include/verification.php` :: `c2pa_check_signer_of()`, `c2pa_check_signers()`, `c2pa_check_verify_stream()`; `include/privacy.php` :: `c2pa_check_manifest_found()` |
| AC2 | `tests/unit/EarlierSignerTest.php` :: `ac2*`; `tests/integration/earlier-signers.sh` (AC5, the active signer); `tests/integration/earlier-versions.sh` (fixture I, amendment 2) | `include/privacy.php` :: `c2pa_check_manifest_found()` |
| AC3 | `tests/unit/ActionTextTest.php` :: `ac3*`; `tests/integration/earlier-signers.sh` (AC5, the action text) | `include/privacy.php` :: `c2pa_check_manifest_found()` |
| AC4 | `tests/unit/RedactedThumbnailTest.php` :: `ac4*`; `tests/unit/EarlierSignerDisplayTest.php` :: `ac4*`; `tests/integration/earlier-signers.sh` (AC4, fixture L) | `include/verification.php` :: `c2pa_check_redacted()`, `c2pa_check_redacted_of()`; `include/privacy.php` :: `c2pa_check_earlier_versions()`; `include/values_data.php` :: `c2pa_check_manifest_values()` |
| AC5 | `tests/unit/EarlierSignerDisplayTest.php` :: `ac5*`; `tests/unit/LevelsTest.php`; `tests/integration/earlier-signers.sh` (AC5); `tests/integration/search.sh`, `tests/integration/report.sh` (through `tests/lib/report.sh`) | `include/levels.php` :: `C2PA_CHECK_PROFILES`; `include/report.php` :: `C2PA_CHECK_REPORT_CATEGORIES`; `include/values_data.php` :: `c2pa_check_manifest_values()`; `languages/en.php`, `languages/nl.php` |
| AC6 | `tests/unit/EarlierSignerTest.php` :: `ac6*`; `tests/unit/ActionTextTest.php` :: `ac6*`; `tests/unit/RedactedThumbnailTest.php` :: `ac6*` | `include/verification.php` :: `c2pa_check_signer_of()`, `c2pa_check_signers()`, `c2pa_check_redacted()`, `c2pa_check_redacted_of()`; `include/privacy.php` :: `c2pa_check_manifest_found()`, `c2pa_check_earlier_versions()` |
| AC7 | `tests/unit/EarlierSignerTest.php` :: `ac7*`; `tests/unit/RulesRecheckTest.php`; `tests/integration/earlier-signers.sh` (AC7) | `include/privacy.php` :: `C2PA_CHECK_PRIVACY_RULES` |
| AC8 | `tests/unit/EarlierSignerTest.php` :: `ac8*`; `tests/unit/ActionTextTest.php` :: `ac8*`; `tests/integration/earlier-signers.sh` (AC8) | `include/privacy.php` :: `c2pa_check_without_values()` (SPEC-003) |

Step 1 (measurement), step 2 (fixtures K and L), step 3 (earlier signers),
step 4 (action texts), step 5 (redacted thumbnails) and step 6 (levels,
wording and display) done 2026-12-13.

## Amendment 1 — the fixtures' letters

| Field    | Value                         |
|----------|-------------------------------|
| Status   | approved                      |
| Proposed | 2026-12-13                    |
| Approved | Maurice van Loon, 2026-12-13  |

The text above stays as the record of what was approved.

### Problem

The letter J is taken: fixture J (`J-signed-people-places.jpg`, SPEC-017)
already exists.

### Change

The fixture called J above is **K** (`K-signed-earlier-signer.jpg`: an
earlier signer whose name is a fictitious person, and an action text); the
fixture called K above is **L** (`L-signed-redacted-thumbnail.jpg`: fixture
I signed again with the parent's ingredient thumbnail redacted). AC4 uses
L, AC5 uses K, the oracle runs on K and L. Nothing else changes.

## Amendment 2 — fixture I has an earlier signer

| Field    | Value                         |
|----------|-------------------------------|
| Status   | approved                      |
| Proposed | 2026-12-13                    |
| Approved | Maurice van Loon, 2026-12-13  |

### Problem

AC2 says fixtures A to I give exactly the findings they give now. The
parent in fixture I is signed too, by the usual test signer, so under AC1
I has an earlier signer. AC1 and AC2 contradict each other.

### Change

AC2 reads: fixtures A to H and J give exactly the findings they give now;
I gains `earlier_signer` at `ingredient_manifest` (items
`signer.organization` and `signer.name`) and nothing else; the active
signer is in no case a finding. The integration test of SPEC-015 for I
(`tests/integration/earlier-versions.sh`) expects that finding and rules
version 7.
