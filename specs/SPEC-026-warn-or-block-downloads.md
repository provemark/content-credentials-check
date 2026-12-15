# SPEC-026: Warn about or block downloads

| Field      | Value                                             |
|------------|---------------------------------------------------|
| Status     | implemented                                       |
| Author     | Maurice van Loon                                  |
| Approved   | Maurice van Loon, 2026-12-12                      |
| Supersedes | —                                                 |

> Lifecycle: `draft` → maintainer approves → `approved` → tests-first →
> `implemented` (Traceability filled). No implementation code while `draft`.
> Only the Traceability section of an `approved` spec may change without a new
> approval; everything else needs a proposed amendment.

## Problem

The report and the search show which resources hold personal data of level
High (SPEC-006, SPEC-019, SPEC-024), and an administrator can mark one as
reviewed (SPEC-022). Nothing stops anyone from downloading such a file
before anybody has looked at it. Whoever downloads it does not know what is
in it either.

Measured (`docs/measurements/2026-12-11-safe-downloads.md`, section 2): the
plugin's hooks can block the download of one original and leave an original
out of a collection. Several ways to a file are out of their reach.

Since SPEC-025, the setup page contradicts itself while files with intact
Content Credentials are downloaded unchanged: the section on downloads
(SPEC-005) still says that downloads can break Content Credentials.

## Scope

**In scope**

- A setting: off (default), warn, or block.
- Which files: originals whose highest level in the chosen profile is High,
  without a mark that still counts (SPEC-022). Below: *files to review*.
- Warning on the resource page; blocking the download of one original, also
  through a share link, and leaving it out of a collection's download.
- The setup page: what the setting does, and the ways it cannot stop.
- The section on downloads (SPEC-005) while SPEC-025's setting is on.
- English and Dutch.

**Out of scope** (each needs its own spec before it may be built)

- Closing the ways the hooks do not reach (the file's address in
  `filestore/`, the API with `$hide_real_filepath` off, an alternative file
  in a collection, IIIF, other plugins). Only the web server or the
  administrator can close them; the setup page names them.
- A cleaned copy instead of a block (SPEC-027).
- Levels Medium and Low; a choice per user group.
- Sharing a collection, e-mailing a file, and ResourceSpace's offline jobs,
  unless step 1 shows that they pass the same hooks.

## Behavior

- **AC1 — The setting** *(unit and integration)*
  - The setup page has a choice: off, warn, block. Off until an
    administrator saves another. Anything stored that is not "warn" or
    "block" counts as off.
  - Saving it keeps the profile and SPEC-025's setting, and saving those
    keeps it. It is saved only as SPEC-019 AC10 allows.
- **AC2 — Off** *(unit and integration)*
  - Downloads and the resource page are as they are without this spec, and
    the hooks read no table for it.
- **AC3 — Warn** *(integration)*
  - On the resource page of a file to review, everyone who may download it
    sees a warning above the download options. A user and a share link see
    only that the file may hold personal data; an administrator also sees
    that it has not been reviewed, with the plugin's panel below.
  - The download itself is as with off.
- **AC4 — Block, one original** *(integration)*
  - The original of a file to review cannot be downloaded by a user or
    through a share link: the answer is HTTP 403 with a short page that
    says why, and no byte of the file. Other sizes of the same resource are
    as with off.
  - An administrator (permission `a`) is never blocked, and sees the
    warning of AC3 instead.
- **AC5 — Block, a collection** *(integration)*
  - A file to review is left out of the collection's download for a user;
    every other file is in it as without this spec. The user is told how
    many files were left out (how: open question 5).
- **AC6 — Reviewed** *(integration)*
  - After an administrator marks the resource as reviewed, the warning is
    gone and the download is as with off. When the mark stops counting
    (SPEC-022 AC3), the warning or the block is back.
- **AC7 — Not known** *(unit and integration)* *(error path)*
  - A file not yet checked, whose check failed, or whose findings cannot
    be read because the plugin's tables cannot be read: as decided in open
    question 2. No error of the plugin reaches a download as an error
    page of PHP or a partial file.
- **AC8 — Nothing lasts** *(unit and integration)*
  - The plugin changes nothing in the filestore (SHA-256 of the originals
    and alternative files the same afterwards), and ResourceSpace's settings
    only in memory, as in SPEC-025 AC7.
- **AC9 — What the administrator reads** *(unit and integration)*
  - The setup page says, while the setting is warn or block, which files it
    applies to and which ways to a file it does not reach.
  - While SPEC-025's setting is on, the section on downloads says that
    files with intact Content Credentials are downloaded unchanged, and that
    what it lists applies to the other files.

## Steps

1. **Measure**, no code of the plugin: whether `renderbeforerecorddownload`
   is the place for the warning, also for a share link; whether other sizes
   (`scr`, `pre`, `thm`) keep the personal data that the plugin finds in the
   original; whether a collection's download can say how many files were
   left out; whether sharing a collection and offline jobs pass the hooks.
2. The setting, off, and the warning (AC1 to AC3, AC6).
3. The block (AC4, AC5, AC7, AC8).
4. The texts (AC9).

## References

- SPEC-005 (download texts), SPEC-019 (profiles, setting), SPEC-022 (mark),
  SPEC-024 (`!c2pahigh`, the same files), SPEC-025 (unchanged downloads).
- ResourceSpace 11.0 r30336: `pages/download.php` (hook
  `modifydownloadpath`); `include/collections_functions.php` ::
  `process_collection_download()` (hook `replacedownloadfile`);
  `pages/view.php` (hook `renderbeforerecorddownload`).
- Measured: `docs/measurements/2026-12-11-safe-downloads.md`, section 2.
  A blocked file is left out of a collection's archive without a word; the
  hook `modifydownloadpath` is also called for previews.
- Reasoned, from the source, not run: `renderbeforerecorddownload` is
  called on the resource page before the download options, also for a
  share link. ResourceSpace's own `resource_download_allowed()` has no hook.

## Design sketch

Illustrative, not binding.

- `c2pa_check_to_review(int $ref): ?bool`: the report's row of the
  resource, `c2pa_check_review_state()` and `c2pa_check_review_counts()`;
  null when not known.
- `HookC2pa_checkAllModifydownloadpath()`: in block mode, for the original
  and a user without `a`: 403 and exit, as the measurement did.
- `HookC2pa_checkAllReplacedownloadfile()`: in block mode, a path that does
  not exist, so ResourceSpace leaves the file out. It already serves
  SPEC-025; both stay in one function.
- `HookC2pa_checkViewRenderbeforerecorddownload()`: the warning.
- Plugin config: `c2pa_check_downloads` = `off` | `warn` | `block`.

## Privacy

Nothing new is stored or logged, except the setting. A user or a share link
learns only that a file may hold personal data, never which kind or where.
A block makes fewer copies of personal data leave ResourceSpace, but not
none: the setup page names the ways it cannot stop.

## Open questions

All resolved by Maurice van Loon, 2026-12-12: as proposed.

1. **Off at first?** Proposed: off. Warn or block changes what users see,
   and an organisation should choose it.
2. **Not known (AC7).** Proposed: with warn, the warning says the file has
   not been checked; with block, the file is blocked (the project fails
   closed). The price: if the plugin's tables cannot be read, users cannot
   download any original until that is fixed; the setup page then says so.
   The other choice is to let such files through.
3. **Administrators** are never blocked, only warned. Proposed: yes, they
   need the file to review it.
4. **Other sizes.** Proposed: only the original, unless step 1 shows that a
   size keeps the personal data; then that size too, by an amendment.
5. **A collection.** Proposed: if step 1 finds a way, the download says how
   many files were left out; if not, they are left out without a word, and
   the setup page says so. An amendment then settles it.
6. **Wording.** Proposed:

   | | English | Dutch |
   |---|---|---|
   | setting | Downloads of files with personal data of level High that have not been reviewed: Off / Warn / Block | Downloads van niet-beoordeelde bestanden met persoonsgegevens van niveau Hoog: Uit / Waarschuwen / Blokkeren |
   | warning, user | This file may contain personal data. Check what is in it before you share it. | Dit bestand kan persoonsgegevens bevatten. Kijk wat erin staat voordat u het deelt. |
   | warning, administrator | This file contains personal data of level High and has not been reviewed. | Dit bestand bevat persoonsgegevens van niveau Hoog en is nog niet beoordeeld. |
   | not checked | This file has not been checked for personal data yet. | Dit bestand is nog niet op persoonsgegevens gecontroleerd. |
   | blocked | This file cannot be downloaded until an administrator has reviewed it. | Dit bestand kan pas worden gedownload als een beheerder het heeft beoordeeld. |
   | setup page | These ways to a file are not stopped: the file's address in the filestore, the API when $hide_real_filepath is off, alternative files in a collection, IIIF, and other plugins. Only the web server can close the first. | Deze wegen naar een bestand worden niet tegengehouden: het adres van het bestand in de filestore, de API als $hide_real_filepath uit staat, alternatieve bestanden in een collectie, IIIF en andere plugins. Alleen de webserver kan de eerste afsluiten. |
   | SPEC-005 section, SPEC-025 on | Files with intact Content Credentials are downloaded unchanged (see below). What follows applies to the other files. | Bestanden met geldige Content Credentials worden ongewijzigd gedownload (zie hieronder). Wat volgt geldt voor de andere bestanden. |

## Traceability

Filled when status becomes `implemented`.

| Acceptance criterion | Test (file :: name / group) | Source (file/symbol) |
|----------------------|-----------------------------|----------------------|
| AC1 | `tests/unit/GuardTest.php` :: `ac1*`; `tests/integration/download-guard.sh` (AC1) | `include/guard.php` :: `c2pa_check_guard_mode()`; `include/levels.php` :: `c2pa_check_settings_to_save()`; `include/setup_page.php` :: `c2pa_check_render_profile()`; `pages/setup.php` |
| AC2 | `tests/unit/GuardTest.php` :: `ac2*`; `tests/integration/download-guard.sh` (AC2) | `hooks/view.php` :: `HookC2pa_checkViewRenderbeforerecorddownload()` |
| AC3 | `tests/unit/GuardTest.php` :: `ac3*`; `tests/integration/download-guard.sh` (AC3) | `include/guard.php` :: `c2pa_check_guard_state()`, `c2pa_check_render_guard_warning()`; `hooks/view.php` :: `HookC2pa_checkViewRenderbeforerecorddownload()` |
| AC4 | `tests/unit/GuardTest.php` :: `ac4*`; `tests/integration/download-guard.sh` (AC4) | `include/guard.php` :: `c2pa_check_guard_download_blocked()`, `c2pa_check_render_blocked()`, `c2pa_check_guard_administrator()`; `hooks/all.php` :: `HookC2pa_checkAllModifydownloadpath()` |
| AC5 (amendment 1) | `tests/unit/GuardTest.php` :: `ac5*`; `tests/integration/download-guard.sh` (AC5) | `include/guard.php` :: `c2pa_check_guard_collection_states()`, `c2pa_check_guard_filter()`, `c2pa_check_render_left_out()`, `c2pa_check_guard_collection_file()`, `c2pa_check_guard_download_blocked()` (a zip of an offline job); `hooks/all.php` :: `HookC2pa_checkAllModifycollectiondownload()`, `HookC2pa_checkAllCollectiondownloadmessage()`, `HookC2pa_checkAllReplacedownloadfile()` |
| AC6 | `tests/unit/GuardTest.php` :: `ac6*`, `ac4AFileThatIsClear*`; `tests/integration/download-guard.sh` (AC6) | `include/guard.php` :: `c2pa_check_guard_state()` |
| AC7 | `tests/unit/GuardTest.php` :: `ac7*`, `ac5AndAc7*`; `tests/integration/download-guard.sh` (AC7) | `include/guard.php` :: `c2pa_check_guard_resource()`, `c2pa_check_guard_collection_states()` |
| AC8 | `tests/unit/GuardTest.php` :: `ac8*`; `tests/integration/download-guard.sh` (AC8) | `hooks/all.php` :: `HookC2pa_checkAllReplacedownloadfile()` |
| AC9 | `tests/unit/GuardTest.php` :: `ac9*`; `tests/integration/download-guard.sh` (AC9) | `include/setup_page.php` :: `c2pa_check_render_profile()`, `c2pa_check_render_downloads()`; `pages/setup.php` |

Step 1 (measurement), step 2 (AC1 to AC3, AC6, AC7 with warn), step 3
(AC4 to AC8) and step 4 (AC9) done 2026-12-12.

## Amendment 1 — what a collection's download says

| Field    | Value                         |
|----------|-------------------------------|
| Status   | approved                      |
| Proposed | 2026-12-12                    |
| Approved | Maurice van Loon, 2026-12-12  |

**Why.** Open question 5 left the way to tell a user about files left out
to step 1, and the wording to an amendment. Step 1 found a place on the
page of a collection's download, before the download
(`docs/measurements/2026-12-12-download-warning.md`, section 3). Building
step 3 showed that ResourceSpace ends with a PHP error when every file of a
collection's zip is left out: it opens an archive that it never made
(`pages/collection_download.php`). AC7 does not allow that.

**Change to AC5.** Its last sentence becomes:

> The files to review are taken out of the resources of the collection's
> download, before its page and its archive are made, so that an offline
> job gets the same list. The page says, before the download, how many
> files are left out, counting only files the user could otherwise have
> downloaded. When none is left, ResourceSpace's own message says that the
> user cannot download any of the resources in the collection.

**Wording.**

| English | Dutch |
|---|---|
| Files left out until an administrator has reviewed them: %n. | Bestanden die worden weggelaten tot een beheerder ze heeft beoordeeld: %n. |

**References.** ResourceSpace 11.0 r30336: `pages/collection_download.php`,
hooks `modifycollectiondownload` (the list of resources) and
`collectiondownloadmessage` (the line on the page). The hook
`replacedownloadfile` still leaves out a file that is not clear when it gets
there by another way.

## Amendment 2 — who reviews, in two texts

| Field    | Value                         |
|----------|-------------------------------|
| Status   | approved                      |
| Proposed | 2026-12-15                    |
| Approved | Maurice van Loon, 2026-12-15  |

**Why.** Since SPEC-034 not only an administrator can review.

**Wording.** These take the place of the texts above:

| English | Dutch |
|---|---|
| This file cannot be downloaded until it has been reviewed. | Dit bestand kan pas worden gedownload als het is beoordeeld. |
| Files left out until they have been reviewed: %n. | Bestanden die worden weggelaten tot ze zijn beoordeeld: %n. |

Nothing else changes: the exception to the download setting is still for
administrators only.
