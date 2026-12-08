# SPEC-005: Warnings about downloads and map positions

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
   field. An administrator cannot see from the resource page whether this
   installation's settings put this file's credentials at risk.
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

**In scope**

- In the panel, for administrators only (`checkperm('a')`), a part
  "ResourceSpace settings" with up to two warnings:
  - **Download warning**, only when the stored verdict is `trusted` or
    `valid` (there are intact credentials to lose). It names each cause
    that applies, from this fixed list, each with one sentence of advice:
    - `strip`: downloads strip existing metadata;
    - `write_forced`: downloads always write metadata, and writable mapped
      fields exist;
    - `write_optional`: users can choose to write metadata on download, and
      writable mapped fields exist.
    The wording is "can break": whether a given download changes the file
    also depends on field values and on what metadata the file has, which
    the plugin does not know at view time.
  - **Map warning**, when SPEC-003 found a `location` in the file metadata
    (`where` = `file`) and `geo_lat` and `geo_long` of the resource are
    both set.
- The causes are worked out from the globals above, the resource's
  `file_extension`, and the number of fields in `resource_type_field` with
  a non-empty `exiftool_field` and `read_only` = 0. One query for the
  fields, one for the resource, only for administrators.
- English strings in `languages/en.php`; styles in `css/style.css`.

**Out of scope** (each needs its own spec before it may be built)

- Changing any setting, field flag or file; blocking or altering a
  download (version 2 in `PROPOSAL.md`).
- Showing the warnings to users who are not administrators.
- Collection-download and alternative-file paths beyond what is listed
  above; a per-user view of each user's own preference.
- Whether a position that exists only in the manifest becomes a map
  position (not measured).
- Previews: they never carry credentials (measured, consequence 3).

## Behavior

Each criterion is tested with this spec's group, in unit tests of a pure
decision function and in an integration test that sets the globals in
`docker/config.php` (as SPEC-002 AC7 does).

- **AC1 — Defaults: no download warning**
  - Given the defaults of release 11.0 r30336 (`$exiftool_write` true,
    `$exiftool_write_option` false, `$force_exiftool_write_metadata` false,
    `$exiftool_remove_existing` false) and all mapped fields read-only, and
    resource C (`valid`)
  - When an administrator opens it
  - Then the panel shows no download warning.

- **AC2 — Strip**
  - Given `$exiftool_remove_existing` true and `$exiftool_write` false, and
    resource D (`valid`)
  - Then the download warning names `strip` only.
  - And given `$exiftool_remove_existing` true, `$exiftool_write` true and
    write possible (AC3 or AC4), it names `strip` together with the write
    cause; with `$exiftool_write` true and write not possible, no warning
    (measured M4: nothing happens).

- **AC3 — Write optional**
  - Given `$force_exiftool_write_metadata` false and at least one writable
    mapped field
  - Then the warning names `write_optional` (users can switch it on,
    whatever the global `$exiftool_write_option`).
  - And with no writable mapped field and no strip: no warning.

- **AC4 — Write forced**
  - Given `$force_exiftool_write_metadata` true, `$exiftool_write_option`
    true and at least one writable mapped field
  - Then it names `write_forced`.
  - And with `$force_exiftool_write_metadata` true and
    `$exiftool_write_option` false: no write cause (users cannot switch it
    on); with `strip` only if `$exiftool_write` is false.

- **AC5 — Extension and ExifTool**
  - Given the resource's extension is in `$exiftool_no_process`
  - Then there is no write cause, and `strip` only via the
    `!$exiftool_write` path (which does not check the extension).

- **AC6 — Only intact credentials**
  - Given causes apply but the verdict is `invalid`, `none`,
    `unsupported`, `error` or not checked
  - Then no download warning is shown.

- **AC7 — Map warning**
  - Given resource B or D (EXIF GPS; SPEC-003 location in the file) with
    `geo_lat` and `geo_long` set by ResourceSpace on upload
  - Then the map warning is shown.
  - And for A and C (no GPS), for a resource whose map position is set but
    whose SPEC-003 row has no file location, and when SPEC-003 has no row
    or an error row: no map warning.

- **AC8 — Settings that cannot be read** *(error path)*
  - Given one of the four globals is missing or not a boolean,
    `$exiftool_no_process` is not a list, or the field query fails
  - When an administrator opens the resource
  - Then the part shows "The download settings could not be checked" in
    place of the download warning (fail closed: never silence), no PHP
    warning occurs, the rest of the panel is unchanged, and the map warning
    is still decided on its own.

- **AC9 — Administrators only, read-only**
  - Given a user without permission `a`, or a share link
  - Then nothing of this part is shown and its two queries do not run.
  - For every AC: no table is written, no setting changes, and the stored
    original is byte-identical.

- **AC10 — Escaped and fixed**
  - Every string comes from the language file or from the fixed cause
    list; no setting value, field name or path is shown.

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
function c2pa_check_download_causes(array $settings, string $extension, int $writableFields): ?array;

// include/panel.php — c2pa_check_render_settings(?array $causes, bool $mapWarning, array $lang)
// hooks/view.php — for administrators: SELECT file_extension, geo_lat, geo_long FROM resource WHERE ref = ?
//                  SELECT COUNT(*) FROM resource_type_field WHERE exiftool_field <> '' AND read_only = 0
```

Advice sentences (to be approved with the strings):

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
- map: "The GPS location in this file has been copied to the resource's map
  position, which everyone who can see this resource can see. Removing
  metadata on download does not remove it."

## Privacy

Reads settings, the resource's extension and map position (only whether it
is set), and a count of fields. Shows only fixed sentences; stores and logs
nothing. The map position itself is never shown or stored by the plugin.

## Open questions

- **Name settings in the advice?** (non-blocker) The advice names
  configuration variables, which only a system administrator can change.
  Proposal: yes, as shown; administrators are the only audience.
- **Show the download warning to users?** (non-blocker) Users switch
  `$exiftool_write_option` on themselves. Out of scope here; a later spec.
- **Remove the advice to add an extension to `$exiftool_no_process`**
  (decided in this draft): it also stops metadata extraction on upload
  (`extract_exif_comment()` line 539), so it is not offered.

## Traceability

Filled when status becomes `implemented`.

| Acceptance criterion | Test (file :: name / group) | Source (file/symbol) |
|----------------------|-----------------------------|----------------------|
| AC1–AC10             | —                           | —                    |
