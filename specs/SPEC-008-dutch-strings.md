# SPEC-008: Dutch language file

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

Every string of the plugin is in English (`languages/en.php`, 101
strings). A ResourceSpace installation set to Dutch shows Dutch around the
plugin and English inside it. Dutch museums and archives are a first
audience (`PROPOSAL.md` section 2).

### How ResourceSpace loads a plugin's strings (release 11.0 r30336)

`register_plugin_language()` (`include/plugin_functions.php` line 1535)
includes the plugin's `languages/en.php` first and then, when the user's
language is not English, `languages/<language>.php` (for `xx-YY` codes
also `languages/xx.php`). A key missing from the Dutch file therefore shows
in English. Bundled plugins ship `languages/nl.php` (for example
`plugins/action_dates/`). ResourceSpace's own Dutch file
(`languages/nl.php`) uses, among others: `Bronnen` (resources),
`Collectie`, `Opties`, `Toestemming geweigerd.`, `Ja`, `Nee`.

## Scope

**In scope**

- `plugin/c2pa_check/languages/nl.php` with a Dutch string for every key
  in `en.php`, in plain business Dutch, using ResourceSpace's own Dutch
  terms where they exist (`bron`/`bronnen` for resource/resources).
- Fixed terms (see open questions): "Content Credentials" stays in
  English, as the name of the standard's labels; "C2PA", "ExifTool",
  "cron", setting names such as `$exiftool_remove_existing` and the path
  `batch/cron.php` stay as they are.
- README: "Strings are in English only" becomes "English and Dutch".

**Out of scope** (each needs its own spec before it may be built)

- Other languages; translating the CSV header, the verdict words in
  `data-` attributes or the error codes (they are data, not text).
- Changing any English string.

## Behavior

- **AC1 — Every key, nothing more**
  - The keys of `nl.php` equal the keys of `en.php` exactly (no missing
    key, no extra key).
- **AC2 — Placeholders and markup kept**
  - Every placeholder in an English string (`%n`, `%shown`, `%total`)
    occurs exactly as often in its Dutch string; no Dutch string contains
    HTML (the renderers escape every string).
- **AC3 — Fixed terms kept**
  - Every setting name, path and code in backticks or with a `$` in the
    English string (for example `$exiftool_remove_existing`,
    `batch/cron.php`) occurs unchanged in the Dutch string.
- **AC4 — Shown in a Dutch installation**
  - Given an administrator whose language is Dutch
  - Then the setup page, the panel and the report show the Dutch strings
    (checked for one string of each), and with English the English ones.
- **AC5 — Valid PHP, nothing else**
  - The file only assigns strings to `$lang[...]`; it passes the same
    checks as `en.php` (php -l on 8.3, PHP_CodeSniffer, PHPStan).

## References

- ResourceSpace release 11.0 r30336: `include/plugin_functions.php`
  `register_plugin_language()` (line 1535); `languages/nl.php`;
  `plugins/action_dates/languages/nl.php`.
- Plugin: `languages/en.php`.
- Oracle for AC1–AC3: a unit test comparing the two files; AC4: an
  integration test switching the administrator's language.

## Design sketch

```php
// plugin/c2pa_check/languages/nl.php
$lang['c2pa_check_title'] = 'Content Credentials-controle';
// … one line per key in en.php
```

## Privacy

No change.

## Open questions

- **"Content Credentials" in Dutch** — resolved 2026-12-08 by Maurice:
  keep the English term. Was: proposal: keep the English
  term (it is the name shown with the "cr" icon and used by Dutch
  publications on C2PA), with Dutch around it: "Content Credentials
  intact", "Dit bestand heeft geen Content Credentials". Alternative: a
  Dutch description such as "inhoudsgegevens", which nobody will search
  for.
- **"Resource" in Dutch** — resolved 2026-12-08 with the approval, as
  proposed: `bron`, as ResourceSpace itself.
- **Who reviews the Dutch** (non-blocker): Maurice reads the file before
  it is committed.

## Traceability

Filled when status becomes `implemented`.

| Acceptance criterion | Test (file :: name / group) | Source (file/symbol) |
|----------------------|-----------------------------|----------------------|
| AC1 | `tests/unit/LanguageTest.php` :: `ac1TheDutchFileHasExactlyTheEnglishKeys`, `ac1EveryDutchStringIsANonEmptyString` | `plugin/c2pa_check/languages/nl.php` |
| AC2 | `tests/unit/LanguageTest.php` :: `ac2PlaceholdersAreKeptAndThereIsNoMarkup` | `plugin/c2pa_check/languages/nl.php` |
| AC3 | `tests/unit/LanguageTest.php` :: `ac3SettingNamesAndValuesAreKept`, `ac3ContentCredentialsStaysInEnglish`, `ac3FixedNamesAreKept` | `plugin/c2pa_check/languages/nl.php` |
| AC4 | `tests/integration/dutch-strings.sh` (setup page, panel and report, Dutch and English, via `?language=`) | `plugin/c2pa_check/languages/nl.php`; ResourceSpace `register_plugin_language()` |
| AC5 | `tests/unit/LanguageTest.php` :: `ac5TheFileOnlyAssignsLanguageStrings`; `tools/check.sh` (php -l, PHP_CodeSniffer, PHPStan) | `plugin/c2pa_check/languages/nl.php` |
