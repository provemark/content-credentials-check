# SPEC-004: Show the stored verdict in a panel on the resource page

| Field      | Value                                             |
|------------|---------------------------------------------------|
| Status     | draft                                             |
| Author     | Maurice van Loon                                  |
| Approved   | —                                                 |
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

- **Wording** (blocker for approval): the status sentences above are a
  draft. They are what users will read; please check them.
- **Who sees it** (non-blocker): every logged-in user with access. A
  plugin permission to hide it for some groups, as `clip` does with
  `clip-v`, can follow in a later spec.
- **Share links** (non-blocker): hidden, following `consentmanager` and
  `licensemanager`. A recipient might benefit from seeing it; decide later.

## Traceability

Filled when status becomes `implemented`. Every acceptance criterion maps to
at least one test; every source file maps back to this spec.

| Acceptance criterion | Test (file :: name / group) | Source (file/symbol) |
|----------------------|-----------------------------|----------------------|
| AC1                  | —                           | —                    |
| AC2                  | —                           | —                    |
| AC3                  | —                           | —                    |
| AC4                  | —                           | —                    |
| AC5                  | —                           | —                    |
| AC6                  | —                           | —                    |
| AC7                  | —                           | —                    |
| AC8                  | —                           | —                    |
| AC9                  | —                           | —                    |
