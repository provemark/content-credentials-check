# SPEC-025: Deliver the original unchanged

| Field      | Value                                             |
|------------|---------------------------------------------------|
| Status     | implemented                                       |
| Author     | Maurice van Loon                                  |
| Approved   | Maurice van Loon, 2026-12-11                      |
| Supersedes | —                                                 |

## Problem

ResourceSpace can write or remove metadata in the copy that it sends when
someone downloads an original. Either breaks the Content Credentials in that
copy. SPEC-005 warns administrators; the only remedy is to switch it off for
every file, also for the many without Content Credentials.

Measured (`docs/measurements/2026-12-11-safe-downloads.md`): the plugin's
hooks can make ResourceSpace leave a file as it is, for one file at a time.

This has a price. An organisation that lets ResourceSpace remove metadata
may do so to protect people. A file that is left as it is keeps its GPS
location and everything else. That is why it is a choice, and off at first.

## Scope

**In scope**

- A setting, off by default: files with intact Content Credentials are
  downloaded unchanged.
- Downloads of one original, and originals in the download of a collection.
- The texts of SPEC-005 about downloads, while the setting is on.
- English and Dutch.

**Out of scope** (each needs its own spec before it may be built)

- Warning about or blocking a download (SPEC-026), a cleaned copy (SPEC-027).
- Other sizes: they hold no Content Credentials.
- Alternative files: ResourceSpace does not change them.
- Files that other plugins make or send (format chooser, for example).

## Behavior

- **AC1 — The setting** *(unit and integration)*
  - The setup page has a checkbox, off until an administrator saves it as
    on. Anything stored that is not "on" counts as off.
  - Saving it keeps the profile (SPEC-019), and saving the profile keeps it.
    It is saved only as SPEC-019 AC10 allows: administrator, POST, plugin
    active, ResourceSpace's own check of the form.
- **AC2 — Off** *(unit and integration)*
  - With the setting off, downloads are as they are without the plugin, and
    the hooks read no table.
- **AC3 — One original** *(integration)*
  - With the setting on, when ResourceSpace would remove, write, or do both,
    a downloaded original whose stored verdict is trusted, valid or expired
    has the SHA-256 of the file in the filestore. Also through a share link.
- **AC4 — A collection** *(integration)*
  - The same for such originals in a collection's zip. Every other file in
    it is handled as ResourceSpace was asked to, whatever its place.
- **AC5 — Every other file** *(unit and integration)*
  - For a file that has no Content Credentials, or invalid ones, for another
    size or an alternative file, ResourceSpace does what it was set to do.
- **AC6 — Not known** *(unit and integration)* *(error path)*
  - For a file not yet checked, or whose check failed, or when the plugin's
    table cannot be read, ResourceSpace does what it was set to do, and the
    download succeeds. No error of the plugin reaches a download.
- **AC7 — Nothing lasts** *(unit and integration)*
  - The plugin changes ResourceSpace's settings only in memory, for that
    file. A second collection handled in the same process gets its own
    settings, also when the first ended with a file left as it is or
    skipped. The files in the filestore, alternative files among them, are
    the same afterwards (SHA-256), with and without PHP's zip extension.
- **AC8 — What the administrator reads** *(unit and integration)*
  - While the setting is on, the setup page says that files with intact
    Content Credentials are downloaded unchanged, and the line on the
    resource page that a download can break them (SPEC-005) is not shown.
  - When ResourceSpace would remove metadata, the setup page also says, next
    to the checkbox, that these files then keep their personal data. It says
    so whether the setting is on or off.

## References

- SPEC-005 (warnings), SPEC-018 (queries), SPEC-019 (setting, setup page).
- ResourceSpace 11.0 r30336: `pages/download.php` (hook
  `modifydownloadpath`); `include/collections_functions.php` ::
  `process_collection_download()` (hook `replacedownloadfile`);
  `include/resource_functions.php` :: `write_metadata()`, `stripMetadata()`.
- Measured: `docs/measurements/2026-12-11-safe-downloads.md`, "Leaving the
  original as it is".
- Reasoned, from the source, not run:
  - Without PHP's zip extension, `process_collection_download()` can
    `rename()` a file instead of copying it, depending on the setting that
    the plugin would change. An alternative file could then leave the
    filestore.
  - An offline job can handle several collections in one process.

## Design sketch

Illustrative, not binding.

- `HookC2pa_checkAllModifydownloadpath()`: `exiftool_write` and
  `exiftool_remove_existing` to false, for that request.
- `HookC2pa_checkAllReplacedownloadfile()` returns nothing, so the file is
  not replaced. Two ways to stop the writing: `exiftool_write_option` to
  false (measured), or the file's extension in `exiftool_no_process` (not
  measured; does not touch the setting that decides between copy and rename).
- `pages/setup.php` saves both settings together.

Three steps: (1) measure the two ways in a collection, with and without the
zip extension, for AC7; (2) the setting and the hooks (AC1 to AC7); (3) the
texts (AC8).

## Privacy

Nothing new is stored or logged, except the setting. With the setting on,
whoever may download a file can receive metadata that ResourceSpace would
have removed; AC8 tells the administrator. ResourceSpace's own removal leaves
personal data that is inside Content Credentials either way.

## Open questions

All resolved by Maurice van Loon, 2026-12-11: as proposed.

1. **Off or on at first?** Proposed: off. On would silently undo a removal of
   metadata that an organisation relies on.
2. **Which files?** Proposed: trusted, valid and expired. Invalid credentials
   are already broken, so leaving those files alone would only keep their
   personal data.
3. **Someone who chooses to write metadata** into a collection download does
   not get it in these files, and is not told. Proposed: accept that; the
   setup page says so.
4. **Wording.** Proposed:

   | English | Dutch |
   |---|---|
   | Download files with Content Credentials unchanged | Bestanden met Content Credentials ongewijzigd downloaden |
   | Files with intact Content Credentials are downloaded unchanged. ResourceSpace writes or removes no metadata in them. | Bestanden met geldige Content Credentials worden ongewijzigd gedownload. ResourceSpace schrijft of verwijdert er geen metadata in. |
   | Note: ResourceSpace is set to remove metadata on download. With this option on, it does not do so for these files, so their personal data, such as a GPS location, stays in. | Let op: ResourceSpace is ingesteld om bij downloaden metadata te verwijderen. Met deze optie aan gebeurt dat bij deze bestanden niet: persoonsgegevens, zoals een GPS-locatie, blijven er dan in staan. |

## Traceability

Filled when status becomes `implemented`.

| Acceptance criterion | Test (file :: name / group) | Source (file/symbol) |
|----------------------|-----------------------------|----------------------|
| AC1 | `tests/unit/UnchangedTest.php` :: `ac1*`; `tests/integration/original-unchanged.sh` (AC1) | `include/levels.php` :: `c2pa_check_settings_to_save()`; `include/setup_page.php` :: `c2pa_check_render_profile()`; `pages/setup.php` |
| AC2 | `tests/unit/UnchangedTest.php` :: `ac1AnythingThatIsNotOnIsOffAndAc2*`, `ac2*`; `tests/integration/original-unchanged.sh` (AC2) | `hooks/all.php` :: `c2pa_check_unchanged_on()` |
| AC3 | `tests/unit/UnchangedTest.php` :: `ac3*`; `tests/integration/original-unchanged.sh` (AC3) | `include/unchanged.php` :: `c2pa_check_download_original()`, `c2pa_check_credentials_intact()`; `hooks/all.php` :: `HookC2pa_checkAllModifydownloadpath()` |
| AC4 | `tests/unit/UnchangedTest.php` :: `ac4*`; `tests/integration/original-unchanged.sh` (AC4) | `include/unchanged.php` :: `c2pa_check_collection_original()`, `c2pa_check_leave_extension()`; `hooks/all.php` :: `HookC2pa_checkAllReplacedownloadfile()` |
| AC5 | `tests/unit/UnchangedTest.php` :: `ac5*`, `ac3Ac4Ac5*`; `tests/integration/original-unchanged.sh` (AC5) | `include/unchanged.php` :: `c2pa_check_download_original()`, `c2pa_check_collection_original()` |
| AC6 | `tests/unit/UnchangedTest.php` :: `ac6*`; `tests/integration/original-unchanged.sh` (AC6) | `include/unchanged.php` :: `c2pa_check_credentials_intact()` |
| AC7 (amendment 1) | `tests/unit/UnchangedTest.php` :: `ac7*`, `ac4TheNextFile*`; `tests/integration/original-unchanged.sh` (AC7) | `include/unchanged.php` :: `c2pa_check_leave_extension()`; `hooks/all.php` :: `HookC2pa_checkAllModifydownloadfile()`, `HookC2pa_checkAllChangecollectiondownloadname()` |
| AC8 | `tests/unit/UnchangedTest.php` :: `ac8*`; `tests/integration/original-unchanged.sh` (AC8) | `include/setup_page.php` :: `c2pa_check_render_profile()`; `pages/setup.php`; `hooks/view.php` :: `c2pa_check_view_download_state()`; `languages/en.php`, `nl.php` |

Step 1 (measurement) and step 2 (AC1 to AC7) done 2026-12-11; step 3 (AC8)
done 2026-12-12.

## Amendment 1 — what AC7 says about the filestore

| Field    | Value                         |
|----------|-------------------------------|
| Status   | approved                      |
| Proposed | 2026-12-11                    |
| Approved | Maurice van Loon, 2026-12-11  |

### Problem

Measured in step 1 (`docs/measurements/2026-12-11-original-unchanged.md`):
without the zip extension, ResourceSpace itself can lose an alternative file
from the filestore, without any plugin. AC7 promises that all files stay,
which the plugin cannot do for files that it does not touch.

### Change

The last sentence of AC7 becomes:

- The plugin never makes a file in the filestore change or disappear. For a
  file that it leaves as it is, the original and its alternative files are
  the same afterwards (SHA-256), with and without PHP's zip extension.
