# SPEC-004: Show the stored verdict in a panel on the resource page

| Field      | Value                                             |
|------------|---------------------------------------------------|
| Status     | implemented                                       |
| Author     | Maurice van Loon                                  |
| Approved   | Maurice van Loon, 2026-12-08                      |
| Supersedes | —                                                 |

> Lifecycle: `draft` → maintainer approves → `approved` → tests-first →
> `implemented` (Traceability filled). No implementation code while `draft`.
> Only the Traceability section of an `approved` spec may change without a new
> approval; everything else needs a proposed amendment.

## Problem

SPEC-002 stores a verdict per resource in `c2pa_check_verification`, but
nothing shows it: a user can only see it with SQL. `PROPOSAL.md` section 4
plans a panel on the resource page. This spec adds that panel, read-only,
from the stored row. SPEC-003 (privacy findings) is a separate spec; this
one shows the verdict only.

How ResourceSpace shows plugin panels (release 11.0 r30336):

- `pages/view.php` line 1514 calls `hook("custompanels")` directly below the
  resource display area. It is the hook five bundled plugins use for a
  panel: `clip`, `consentmanager`, `faces`, `licensemanager`,
  `resource_usage` (`plugins/<name>/hooks/view.php`,
  `Hook<Name>ViewCustompanels()`), each printing
  `<div class="RecordBox"><div class="RecordPanel"><div class="Title">…`
  and returning `false` so further panels still render.
- The resource ref is the global `$ref`. `view.php` has already refused
  users without access to the resource before the hook runs.
- `$k` is the external share key. `consentmanager` and `licensemanager`
  show nothing when `$k != ""`, that is, to someone opening a share link
  without logging in.

What a status means, and what it does not (wording for the panel): `valid`
means the Content Credentials verify and the file has not changed since it
was signed. It does not mean the content is true, and without trust
settings (SPEC-002, out of scope) it says nothing about who the signer is.
The panel must not suggest more than that.

## Scope

**In scope**

- `plugin/c2pa_check/hooks/view.php` with
  `HookC2pa_checkViewCustompanels()`: reads the row for `$ref` and prints
  one panel. Returns `false`.
- A render function with the row and the language strings passed in, so the
  HTML is tested without ResourceSpace.
- What the panel shows, for every user who can open the resource page while
  logged in:
  - a title, "Content Credentials";
  - one sentence for the status (table below);
  - for `invalid`: the failure codes, each with a short sentence from the
    plugin's language file where the plugin has one, otherwise the code
    alone;
  - when it was checked and with which verifier version.
- Extra for administrators (permission `a`): the format, the SHA-256 of the
  verified file, and for `error` the reason key.
- English language strings in `languages/en.php`.

| Status | Sentence (draft wording) |
|---|---|
| `trusted` | Content Credentials verified; the signer is on a trust list. |
| `valid` | Content Credentials intact: the file has not changed since it was signed. The signer is not checked against a trust list. |
| `invalid` | Content Credentials present but they do not verify: the file or its credentials changed after signing, or are damaged. |
| `none` | This file has no Content Credentials. |
| `unsupported` | This file format is not checked for Content Credentials. |
| `error` | The Content Credentials could not be checked. |
| no row | Not checked. The file was uploaded before the plugin was active. |

**Out of scope** (each needs its own spec before it may be built)

- Verifying on page view, or re-verifying from the panel.
- Showing the panel to external share links (`$k`).
- Privacy findings (SPEC-003); manifest content (signer, actions,
  ingredients); the explanation texts of the verifier.
- Search filters, result-list icons, reports.
- Noticing that the file changed since it was verified through a path that
  does not call `upload_file()`.
- Languages other than English.

## Behavior

- **AC1 — Valid**
  - Given the plugin is active and resource R has a row with status `valid`
  - When a logged-in user with access opens `pages/view.php?ref=R`
  - Then the page shows one panel with `data-c2pa-status="valid"`, the
    `valid` sentence, the date of verification and verifier version
    `0.12.1`, and no failure list.

- **AC2 — Invalid with codes**
  - Given R has a row with status `invalid` and failure codes
    `signingCredential.untrusted` and `assertion.dataHash.mismatch`
  - Then the panel lists both codes, `assertion.dataHash.mismatch` with
    its sentence from the language file.

- **AC3 — Every status**
  - For each of `trusted`, `none`, `unsupported`, `error` (render function,
    unit test) and a resource without a row (integration)
  - Then the panel shows that status's sentence and
    `data-c2pa-status` set to the status, or `not-checked` without a row.

- **AC4 — Administrator details**
  - Given R has a row
  - When an administrator opens the page
  - Then the panel also shows format and SHA-256 (and for `error` the
    reason key); for a user without permission `a` these are absent from
    the HTML.

- **AC5 — External share link** *(error path)*
  - When the page is opened with a valid share key `k` and no login
  - Then no panel is printed.

- **AC6 — Output escaped** *(error path: hostile stored values)*
  - Given a row whose `format`, `error`, `verifier_version` and failure
    codes hold `<script>` and quote characters (unit test)
  - Then the HTML contains them only escaped (ResourceSpace `escape()`).

- **AC7 — Broken row** *(error path)*
  - Given a row whose `failure_codes` is not valid JSON, or whose status is
    unknown (unit test)
  - Then the panel shows the `error` sentence and the page renders; no
    PHP warning, no error-log line.

- **AC8 — Read-only**
  - When the resource page is opened (AC1 to AC5)
  - Then no row of `c2pa_check_verification` or `resource` changes, no
    file in the filestore changes, no verification runs, and no new
    error-log line appears.

- **AC9 — Not operational**
  - Given a row exists and the environment check (SPEC-001) is not
    operational
  - Then the panel still shows the stored verdict: showing it needs no
    verifier.

## References

- ResourceSpace: release 11.0 r30336; `pages/view.php` line 1514
  (`custompanels`), line 10 (`$k`, `check_access_key()`);
  `plugins/clip/hooks/view.php`, `plugins/consentmanager/hooks/view.php`,
  `plugins/licensemanager/hooks/view.php` (panel markup, `$k` handling);
  `include/render_functions.php` `escape()`.
- SPEC-002: the table and its statuses.
- C2PA Technical Specification 2.4 §15 for the meaning of the codes that
  get a sentence.
- Oracle: the row in `c2pa_check_verification` (SQL) compared with the
  page's HTML; `CHECKSUM TABLE` and filestore hashes before and after.

## Design sketch

Illustrative only — not binding.

```
plugin/c2pa_check/
  hooks/view.php          # thin: reads the row, echoes the render result
  include/panel.php       # c2pa_check_render_panel(?array $row, array $lang, bool $admin): string
```

```php
function HookC2pa_checkViewCustompanels(): bool
{
    global $ref, $k, $lang;
    if ($k !== '') {
        return false;
    }
    $rows = ps_query('SELECT … FROM c2pa_check_verification WHERE resource = ?', ['i', (int) $ref]);
    echo c2pa_check_render_panel($rows[0] ?? null, $lang, checkperm('a'));
    return false;
}
```

Codes that get a sentence in the first version (others show the code
only): `assertion.dataHash.mismatch`, `assertion.hashedURI.mismatch`,
`claimSignature.mismatch`, `signingCredential.untrusted`,
`signingCredential.expired`, `general.error`.

## Privacy

Shows only what SPEC-002 stored: no value from the file or the manifest.
The file hash is shown to administrators only; it identifies the file,
not a person. Nothing is shown on share links. Nothing is logged.

## Open questions

- **Wording** (answered): the status sentences above are approved as
  written (Maurice van Loon, 2026-12-08).
- **Who sees it** (non-blocker): every logged-in user with access. A
  plugin permission to hide it for some groups, as `clip` does with
  `clip-v`, can follow in a later spec.
- **Share links** (non-blocker): hidden, following `consentmanager` and
  `licensemanager`. A recipient might benefit from seeing it; decide later.

## Traceability

Filled when status becomes `implemented`. Every acceptance criterion maps to
at least one test; every source file maps back to this spec.

| Acceptance criterion | Test (file :: name / group) | Source (file/symbol) |
|---|---|---|
| AC1 | `tests/integration/view-panel.sh` (AC1); `tests/unit/PanelTest.php` :: `validShowsItsSentenceDateAndVersionWithoutFailureList`; `tests/unit/ViewHookTest.php` :: `ac1PrintsThePanelForTheStoredRow` | `hooks/view.php` :: `HookC2pa_checkViewCustompanels()`; `include/panel.php` :: `c2pa_check_render_panel()`; `languages/en.php` |
| AC2 | `tests/integration/view-panel.sh` (AC2); `tests/unit/PanelTest.php` :: `ac2InvalidListsEveryCodeWithItsSentenceWhereThereIsOne` | `include/panel.php` :: `c2pa_check_render_panel()`, `c2pa_check_failure_codes()`; `languages/en.php` (`c2pa_check_code_*`) |
| AC3 | `tests/integration/view-panel.sh` (AC3, no row); `tests/unit/PanelTest.php` :: `ac3EveryStatusHasItsOwnSentence`, `ac3NoRowIsNotChecked`; `tests/unit/ViewHookTest.php` :: `ac3NoRowIsNotChecked` | `include/panel.php` :: `c2pa_check_render_panel()`; `languages/en.php` (`c2pa_check_status_*`) |
| AC4 | `tests/integration/view-panel.sh` (AC4); `tests/unit/PanelTest.php` :: `ac4AdministratorSeesFormatHashAndErrorKey`, `ac4ErrorKeyOnlyForErrorRows`; `tests/unit/ViewHookTest.php` :: `ac4AdministratorGetsTheDetails` | `include/panel.php` :: `c2pa_check_render_panel()`; `hooks/view.php` :: `HookC2pa_checkViewCustompanels()` (`checkperm('a')`) |
| AC5 | `tests/integration/view-panel.sh` (AC5); `tests/unit/ViewHookTest.php` :: `ac5ShareLinkPrintsNothingAndReadsNothing` | `hooks/view.php` :: `HookC2pa_checkViewCustompanels()` |
| AC6 | `tests/unit/PanelTest.php` :: `ac6StoredValuesAreEscaped` | `include/panel.php` :: `c2pa_check_render_panel()` |
| AC7 | `tests/unit/PanelTest.php` :: `ac7BrokenRowShowsTheErrorSentenceWithoutWarnings`, `aMissingLanguageStringShowsItsKey`; `tests/unit/ViewHookTest.php` :: `aDatabaseFailurePrintsNothingAndRestoresTheMode` | `include/panel.php` :: `c2pa_check_render_panel()`, `c2pa_check_failure_codes()`; `hooks/view.php` :: `HookC2pa_checkViewCustompanels()` |
| AC8 | `tests/integration/view-panel.sh` (AC8); `tests/unit/ViewHookTest.php` :: `ac8OnlyOneSelectAndNoWrite` | `hooks/view.php` :: `HookC2pa_checkViewCustompanels()` |
| AC9 | `tests/unit/ViewHookTest.php` :: `ac9ShowingNeedsNoVerifierAndNoEnvironmentCheck` | `hooks/view.php` :: `HookC2pa_checkViewCustompanels()` (loads neither the environment check nor the verifier) |

Unit tests are in group `SPEC-004`. Source paths are below `plugin/c2pa_check/`.

Notes from implementation:

- `pages/view.php` raises `resource.new_hit_count` on every view
  (`update_hitcount()`, line 17), plugin or not. AC8 therefore compares the
  `resource` table without that column; with it, a single view changes the
  digest (checked).
- Values are escaped with `htmlspecialchars()` (`ENT_QUOTES`, UTF-8), as
  `escape()` does, so the render function runs without ResourceSpace.
- When the query for the row fails, the hook prints no panel rather than a
  guess; a failed query would otherwise end the page with `exit()`
  (same measure as SPEC-002: `$use_error_exception`).
- `generate_resource_access_key()` takes the user from the globals
  `$userref` and `$usergroup`, not from its parameter; the integration test
  sets them.
- Both tests were seen red: the unit tests with the hook file missing, the
  integration test with `hooks/view.php` removed (13 checks failed).

## Amendment 1 — the panel's look

| Field    | Value                         |
|----------|-------------------------------|
| Status   | implemented                   |
| Proposed | 2026-12-08                    |
| Approved | Maurice van Loon, 2026-12-08  |

When approved, the changes below are added to this spec; everything above
stays as approved.

### Problem

Seen on the development page (2026-12-08, `pages/view.php?ref=65`, light
theme): the panel works but does not look like the rest of the page. The
administrator details are a bare `<dl>` with browser indentation; `valid`
and `invalid` look the same; the failure list leaves an empty gap; the
"Resource properties" block above uses a white card with small uppercase
labels, the panel does not.

What ResourceSpace offers (release 11.0 r30336):

- Field markup: `<div class="item"><h3>Label</h3><p>Value</p></div>`
  (`include/render_functions.php` around line 4464), styled by
  `css/global.css` lines 1127–1131 (`.RecordPanel .item`, uppercase `h3`)
  and `css/light.css` line 457 (label colour).
- A plugin's `css/style.css` is loaded on every page while the plugin is
  active (`include/plugin_functions.php` line 1424).
- The Lucide icon font with `icon-shield-check`, `icon-shield-x`,
  `icon-shield-alert`, `icon-shield-minus`, `icon-shield-question-mark`,
  `icon-shield-off`.

### Changes

- `plugin/c2pa_check/css/style.css` (new), scoped to `.c2pa-check-…`
  classes and `[data-c2pa-status]` inside the panel; nothing outside the
  panel is styled.
- Markup: a white card inside `RecordPanel`; the status sentence in bold
  with a shield icon whose colour follows the status (green `valid` and
  `trusted`; red `invalid`; amber `error`; grey `none`, `unsupported`,
  not checked); failure codes as "sentence `code`" with the code small and
  grey; date, verifier, format and SHA-256 as ResourceSpace `item` fields.
- Icons per status: `trusted`/`valid` `icon-shield-check`, `invalid`
  `icon-shield-x`, `error` `icon-shield-alert`, `none` `icon-shield-off`,
  `unsupported` `icon-shield-minus`, not checked
  `icon-shield-question-mark`. Icons are decoration (`aria-hidden`); the
  sentence carries the meaning, so colour is never the only signal.
- Unchanged: texts, what is shown to whom, `data-c2pa-status`,
  `data-c2pa-failures`, `data-code`, `data-c2pa-admin`; all acceptance
  criteria above.

### Acceptance criteria, added

- **AC10 — Look**
  - Given the plugin is active
  - When the resource page is loaded
  - Then `plugins/c2pa_check/css/style.css` is linked in the page, the
    panel has the icon class for its status, and the date, verifier,
    format and hash are `item` fields (`h3` label, `p` value).
- **AC11 — Scoped styles** *(error path: leaking styles)*
  - Every selector in `css/style.css` starts with `.c2pa-check-` (unit
    test reads the file), so the plugin cannot restyle other parts of
    ResourceSpace.

### Traceability

| Acceptance criterion | Test (file :: name / group) | Source (file/symbol) |
|---|---|---|
| AC10 | `tests/unit/PanelTest.php` :: `ac10EveryStatusHasItsShieldIcon`, `ac10DetailsAreResourceSpaceItemFields`, `ac10FailureShowsSentenceFirstAndTheCodeAfter`; `tests/integration/view-panel.sh` (AC10) | `include/panel.php` :: `c2pa_check_render_panel()`; `css/style.css` |
| AC11 | `tests/unit/PanelTest.php` :: `ac11EveryStyleRuleIsScopedToThePanel` | `css/style.css` |

Notes from implementation: the label "verifier" became "Verifier", as a
field label. Checked in the browser (light theme) for `valid`, `invalid`
and not checked. Mutation check: an unscoped rule added to `style.css`
fails AC11.

### Open questions

- **Dutch** (non-blocker, out of scope here): the development
  installation runs in Dutch and the panel is in English. A Dutch
  language file is a separate amendment.

## Amendment 2 — trust lists

| Field    | Value                         |
|----------|-------------------------------|
| Status   | approved                      |
| Proposed | 2026-12-15                    |
| Approved | Maurice van Loon, 2026-12-15, with SPEC-035 |

Where this spec gives one sentence for `valid`, SPEC-035 gives two.

### Changes

- `valid`, checked without a list for signers: the sentence stays.
- `valid`, checked with one: "The signer is not on a trust list of this
  organisation; that does not mean that something is wrong."
- `trusted`: its sentence stays, and now occurs.

### Open questions

- None.
