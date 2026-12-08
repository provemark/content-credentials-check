# SPEC-005: Warnings about downloads and map positions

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

`PROPOSAL.md` section 4 asks for two warnings that are specific to
ResourceSpace. Both consequences were measured on 2026-12-08
(`docs/measurements/2026-12-08-four-consequences.md`, consequences 1, 2
and 4):

1. **Downloads can break the Content Credentials.** When an original is
   downloaded, ResourceSpace can write metadata into a temporary copy, strip
   existing metadata from it, or both. Either changes the file, and the
   credentials become invalid (`assertion.dataHash.mismatch`); a strip keeps
   the manifest, including any personal data in it. With default settings
   nothing happens; it depends on four settings and on a flag per metadata
   field. Nowhere can an administrator see whether this installation's
   settings put Content Credentials at risk.
2. **GPS from the file becomes a map position.** On upload ResourceSpace
   copies the file's EXIF GPS into `resource.geo_lat` and `geo_long`, shown
   on the resource's map to everyone who can see the resource. Removing
   metadata on download does not remove it.

The panel (SPEC-004) and the personal-data part (SPEC-003) say nothing about
either. Version 1 stays read-only: the plugin warns and advises, it changes
no setting and no file.

### When a download changes the original (release 11.0 r30336)

Read from the source and matching the measurements:

- `pages/download.php` (around line 270), only for a download of the
  original (`!$noattach && $alternative == -1`):
  - if `$exiftool_remove_existing && !$exiftool_write`: `stripMetadata()`
    on a temporary copy, for every extension;
  - if `$exiftool_write`: `write_metadata()`.
- `write_metadata()` (`include/resource_functions.php` line 4339) does
  anything only if ExifTool is found, `$exiftool_write &&
  $exiftool_write_option`, and the extension is not in
  `$exiftool_no_process` (line 4359). Then:
  - with `$exiftool_remove_existing` it strips first (line 4381);
  - it writes every field with an `exiftool_field` mapping that is not
    `read_only` (lines 4387–4393). ExifTool leaves the file unchanged when
    the values equal what is in it (measured, M1).
- `$exiftool_write_option` (default `false`) can be switched on by each
  user in their preferences (`pages/user/user_preferences.php` line 257)
  and per collection download (`pages/collection_download.php` line 194),
  unless `$force_exiftool_write_metadata` is `true`; then the global value
  applies to everyone.
- `stripMetadata()` (line 4306) removes `-gps:all= -EXIF:all= -XMP:all=
  -IPTC:all=` and keeps the JUMBF manifest (measured with ExifTool 12.76).
  A file without EXIF, XMP or IPTC is left unchanged (measured, fixture C).
- In a fresh install all 20 fields with an ExifTool mapping are read-only
  (measured again 2026-12-08: 20 mapped, 0 writable).

### When GPS becomes a map position

`extract_exif_comment()` (`include/image_processing.php` line 507) runs on
upload when ExifTool is found and the extension is not in
`$exiftool_no_process`; unless `$disable_geocoding`, it stores the EXIF GPS
in `resource.geo_lat` and `geo_long` (line 650). `pages/view.php` shows the
map when geocoding is enabled and both are set (line 1519).

## Scope

The download causes are settings of the whole installation, not of one
file; repeating them on every resource page would be noise. So they are
shown once, where they can be fixed, and the resource page shows only what
belongs to that resource.

**In scope**

- **Setup page** (`pages/setup.php`, SPEC-001; administrators only): a
  read-only section "Downloads and Content Credentials" below the
  environment check. It says either that downloads of originals leave the
  files unchanged with these settings, or that they can break Content
  Credentials, naming each cause that applies, from this fixed list, each
  with one sentence of advice:
  - `strip`: downloads strip existing metadata;
  - `write_forced`: downloads always write metadata, and writable mapped
    fields exist;
  - `write_optional`: users can choose to write metadata on download, and
    writable mapped fields exist.
  The wording is "can break": whether a given download changes a file also
  depends on field values and on what metadata the file has. The section
  also states that extensions in `$exiftool_no_process` are not written
  (no extension list is shown).
- **Resource page, map warning** (in the panel, administrators only): when
  SPEC-003 found a `location` in the file metadata (`where` = `file`) and
  `geo_lat` and `geo_long` of the resource are both set, one sentence with
  advice. It is per resource and can be fixed per resource (clear the map
  position) or for the installation (`$disable_geocoding`).
- **Resource page, one short line** (decided 2026-12-08, see open
  questions): when the verdict is `trusted` or `valid` and the setup
  section lists at least one cause for this resource's extension: "Downloads
  of the original can break these Content Credentials; see the plugin's
  setup page." No causes and no advice on the resource page.
- The causes are worked out by one pure function from the globals above,
  an extension (or none, for the setup page), and the number of fields in
  `resource_type_field` with a non-empty `exiftool_field` and
  `read_only` = 0.
- English strings in `languages/en.php`; styles in `css/style.css`.

**Out of scope** (each needs its own spec before it may be built)

- Changing any setting, field flag, map position or file; blocking or
  altering a download (version 2 in `PROPOSAL.md`).
- Showing anything of this to users who are not administrators.
- Collection-download and alternative-file paths beyond what is listed
  above; each user's own preference.
- Whether a position that exists only in the manifest becomes a map
  position (not measured).
- Previews: they never carry credentials (measured, consequence 3).

## Behavior

Each criterion is tested with this spec's group, in unit tests of the pure
decision function and the renderers, and in integration tests that set the
globals in `docker/config.php` (as SPEC-002 AC7 does).

**Setup page**

- **AC1 — Defaults: downloads leave files unchanged**
  - Given the defaults of release 11.0 r30336 (`$exiftool_write` true,
    `$exiftool_write_option` false, `$force_exiftool_write_metadata` false,
    `$exiftool_remove_existing` false) and all mapped fields read-only
  - When an administrator opens the setup page
  - Then the section says downloads leave originals unchanged and lists no
    cause.

- **AC2 — Strip**
  - Given `$exiftool_remove_existing` true and `$exiftool_write` false
  - Then the section lists `strip` only.
  - And given `$exiftool_remove_existing` true, `$exiftool_write` true and a
    write cause (AC3 or AC4), it lists `strip` with that cause; with
    `$exiftool_write` true and no write possible, no cause (measured M4:
    nothing happens).

- **AC3 — Write optional**
  - Given `$force_exiftool_write_metadata` false and at least one writable
    mapped field
  - Then it lists `write_optional` (users can switch it on, whatever the
    global `$exiftool_write_option`).
  - And with no writable mapped field and no strip: no cause.

- **AC4 — Write forced**
  - Given `$force_exiftool_write_metadata` true, `$exiftool_write_option`
    true and at least one writable mapped field
  - Then it lists `write_forced`.
  - And with `$force_exiftool_write_metadata` true and
    `$exiftool_write_option` false: no write cause (users cannot switch it
    on).

- **AC5 — The warning matches a real download**
  - Given a configuration for which the section lists a cause (M3 and M8
    of the measurements) and one for which it lists none (M0)
  - When fixture D is downloaded as original
  - Then with a cause the downloaded file is Invalid for the verifier and
    c2patool, and without one it is byte-identical to the upload.

- **AC6 — Settings that cannot be read** *(error path)*
  - Given one of the four globals is missing or not a boolean,
    `$exiftool_no_process` is not a list, or the field query fails
  - Then the section says "The download settings could not be checked"
    (fail closed: never "unchanged"), no PHP warning occurs, and the
    environment check above it is unchanged.

**Resource page**

- **AC7 — Map warning**
  - Given resource B or D (EXIF GPS; SPEC-003 location in the file) with
    `geo_lat` and `geo_long` set by ResourceSpace on upload
  - When an administrator opens it
  - Then the panel shows the map warning.
  - And for A and C (no GPS), for a resource whose map position is set but
    whose SPEC-003 row has no file location, and when SPEC-003 has no row
    or an error row: no map warning.

- **AC8 — Map position that cannot be read** *(error path)*
  - Given the resource query fails or returns no row
  - Then there is no map warning, no PHP warning, and the rest of the panel
    is unchanged.

- **AC9 — Short line**
  - Given the verdict is `trusted` or `valid` and the decision function
    gives at least one cause for the resource's extension
  - Then the panel shows the short line and a link to the setup page.
  - And for any other verdict, or no cause: no line. If the settings cannot
    be read, the line says so instead.

**Both**

- **AC10 — Administrators only, read-only, escaped**
  - Given a user without permission `a`, or a share link
  - Then nothing of this is shown on the resource page and its queries do
    not run (the setup page already refuses them, SPEC-001 AC4).
  - For every AC: no table is written, no setting changes, the stored
    original is byte-identical, and every string comes from the language
    file or the fixed cause list (no setting value, field name, extension
    or path is shown).

## References

- ResourceSpace release 11.0 r30336: `pages/download.php` (around line
  270); `include/resource_functions.php` `write_metadata()` (lines
  4339–4395), `stripMetadata()` (line 4306);
  `include/config.default.php` (lines 292–312, `$exiftool_no_process`
  line 323); `pages/user/user_preferences.php` line 257;
  `pages/collection_download.php` lines 194 and 469;
  `include/image_processing.php` `extract_exif_comment()` (lines 507,
  539, 649–650); `pages/view.php` line 1519; table
  `resource_type_field` (`exiftool_field`, `read_only`).
- Measurements: `docs/measurements/2026-12-08-four-consequences.md`
  (scenarios M0–M9, consequence 4).
- Oracle for the integration test: the verifier and c2patool on the
  downloaded file, as in the measurements, for one "warning shown"
  configuration (M8 or M3) and one "no warning" configuration (M0), so
  the warning is checked against what a download really does.
- Reasoned: that collection downloads follow the same rules (read in
  `include/collections_functions.php` around line 6903, not measured).

## Design sketch

```php
// include/download_risk.php — pure, tested without ResourceSpace
/** @return list<'strip'|'write_forced'|'write_optional'>|null null: cannot be read */
function c2pa_check_download_causes(array $settings, ?string $extension, int $writableFields): ?array;

// include/setup_page.php — c2pa_check_render_downloads(?array $causes, array $lang)
// include/panel.php      — map warning (and the short line) in the administrators' part
// hooks/view.php         — for administrators: SELECT geo_lat, geo_long, file_extension FROM resource WHERE ref = ?
//                          (and, for the short line, the field count)
```

Advice sentences on the setup page (to be approved with the strings):

- `strip`: "Downloads remove existing metadata. That breaks the Content
  Credentials and leaves personal data in the manifest. Turn off
  `$exiftool_remove_existing` to keep the credentials intact."
- `write_optional`: "Users can choose to write metadata on download, and
  some mapped fields are writable. Set those fields to read-only, or set
  `$force_exiftool_write_metadata = true` with
  `$exiftool_write_option = false`."
- `write_forced`: "Every download writes metadata, and some mapped fields
  are writable. Set those fields to read-only, or set
  `$exiftool_write_option = false`."

Map warning on the resource page: "The GPS location in this file has been
copied to the resource's map position, which everyone who can see this
resource can see. Removing metadata on download does not remove it. Clear
the map position of this resource, or set `$disable_geocoding` for the
whole installation."

## Privacy

Reads settings, a count of fields, and per resource only whether a map
position is set and the file's extension. Shows only fixed sentences;
stores and logs nothing. The map position itself is never shown or stored
by the plugin.

## Open questions

- **The short line on the resource page** — resolved 2026-12-08 by
  Maurice: show it. Was: show it, or nothing at all about downloads on the
  resource page? Proposal was: show it. The setup page is where the cause is fixed, but an
  administrator looking at a signed file is where the risk is noticed; one
  line with a link costs little. If the answer is no, AC9 and the field
  count on the resource page are dropped.
- **Name settings in the advice?** (non-blocker) The advice names
  configuration variables, which only a system administrator can change.
  Proposal: yes, as shown; the setup page is for administrators.
- **Show warnings to users?** (non-blocker) Users switch
  `$exiftool_write_option` on themselves. Out of scope here; a later spec.
- **No advice to add an extension to `$exiftool_no_process`** (decided in
  this draft): it also stops metadata extraction on upload
  (`extract_exif_comment()` line 539), and the strip path does not check
  it.

## Traceability

| Acceptance criterion | Test (file :: name / group) | Source (file/symbol) |
|----------------------|-----------------------------|----------------------|
| AC1 | `tests/unit/DownloadRiskTest.php` :: `causes` (data sets "defaults, …"), `ac1NoCauseSaysUnchanged`; `tests/integration/download-warnings.sh` ("AC1 defaults") | `plugin/c2pa_check/include/download_risk.php` :: `c2pa_check_download_causes()`; `plugin/c2pa_check/include/setup_page.php` :: `c2pa_check_render_downloads()` |
| AC2 | `tests/unit/DownloadRiskTest.php` :: `causes`, `ac2ToAc4CausesAreListedWithTheirAdviceInOrder`; `tests/integration/download-warnings.sh` ("AC2 …") | as AC1 |
| AC3 | `tests/unit/DownloadRiskTest.php` :: `causes`, `ac2ToAc4CausesAreListedWithTheirAdviceInOrder`; `tests/integration/download-warnings.sh` ("AC3 write optional") | as AC1; `include/download_risk.php` :: `c2pa_check_writable_mapped_fields()` |
| AC4 | `tests/unit/DownloadRiskTest.php` :: `causes`, `ac4WriteForcedHasItsOwnAdvice`; `tests/integration/download-warnings.sh` ("AC4 …") | as AC3 |
| AC5 | `tests/integration/download-warnings.sh` ("AC5 …": real downloads checked with the plugin's verifier and c2patool) | — |
| AC6 | `tests/unit/DownloadRiskTest.php` :: `ac6UnreadableSettingsGiveNull`, `ac6NullSaysTheSettingsCouldNotBeChecked`; `tests/integration/download-warnings.sh` ("AC6 …") | as AC1; `include/download_risk.php` :: `c2pa_check_download_settings()` |
| AC7 | `tests/unit/PanelPrivacyTest.php` :: `spec005Ac7FileLocationAndMapPositionGiveTheWarning`, `spec005Ac7NoWarningOtherwise`, `spec005Ac7NoWarningForAnErrorRowOrNoRowOrANonAdministrator`; `tests/unit/ViewHookTest.php` :: `spec005AdministratorGetsTheMapWarning`; `tests/integration/map-warning.sh` ("AC7 …") | `include/panel.php` :: `c2pa_check_render_privacy()`; `hooks/view.php` :: `HookC2pa_checkViewCustompanels()` |
| AC8 | `tests/unit/ViewHookTest.php` :: `spec005Ac8AFailingResourceQueryLeavesThePanelWithoutTheWarning` | `hooks/view.php` (inner try around the resource query) |
| AC9 | `tests/unit/PanelPrivacyTest.php` :: `spec005Ac9ValidOrTrustedWithACauseShowsTheLineAndTheLink`, `spec005Ac9SettingsThatCannotBeReadSaySo`, `spec005Ac9NoLineOtherwise`; `tests/unit/ViewHookTest.php` :: `spec005Ac9AdministratorWithACauseGetsTheLine`, `spec005Ac9DefaultsGiveNoLine`, `spec005Ac9OtherVerdictsCauseNoFieldCount`, `spec005Ac9AFailingFieldCountSaysSoAndThePanelStays`, `spec005Ac9NoResourceRowSaysSo`; `tests/integration/download-warnings.sh` ("AC9 …") | `include/panel.php` :: `c2pa_check_render_panel()` (`$downloads`, `$setupUrl`); `hooks/view.php` :: `c2pa_check_view_download_state()` |
| AC10 | `tests/unit/DownloadRiskTest.php` :: `ac10EveryStringIsEscaped`; `tests/unit/PanelPrivacyTest.php` :: `spec005Ac10TheLinkIsEscaped`; `tests/unit/ViewHookTest.php` :: `spec005UserCausesNoResourceQuery`, `spec005Ac10UserGetsNoLineAndNoFieldCount`, `spec005Ac10ShareLinkGetsNothing`; `tests/integration/download-warnings.sh` ("AC10 …"); `tests/integration/map-warning.sh` ("AC10 …") | `hooks/view.php`; `include/panel.php` |

Development environment: `docker/docker-compose.yaml`; `download-warnings.sh`
needs c2patool on the host. All checks: `tools/check.sh --integration`.

Notes from implementation:

- AC9 without a resource row (the query failed): the line says the risk
  could not be worked out, rather than guessing from the settings alone.
- The field count is read only for an administrator viewing a trusted or
  valid resource, so other page views cause no extra query.
- AC10 "no setting changes" is checked through the configurations the test
  itself sets in `docker/config.php`; the plugin reads globals only.
