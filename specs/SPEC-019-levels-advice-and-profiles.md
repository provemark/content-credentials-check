# SPEC-019: Levels, advice and profiles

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

The plugin reports eleven kinds of personal data, all with the same weight.
A copyright line, put in the file to be read by everyone, stands next to the
GPS position of somebody's house. In a library of thousands of resources
almost every photo is listed, and an administrator cannot see where to
start, nor what to do about a finding.

How serious a finding is depends on the organisation. For a newsroom that
protects its sources, a camera's serial number can lead to the
photographer; for a museum it hardly matters.

## Scope

**In scope**

1. **Three levels:** every category is high, medium or low. A resource's
   level is the highest of its findings.
2. **Two profiles** that set the level per category, "General" (the
   default) and "Source protection":

   | Category | General | Source protection |
   |---|---|---|
   | `location` | high | high |
   | `place` | medium | high |
   | `device_serial` | medium | high |
   | `person_name` | medium | high |
   | `depicted_person` | high | high |
   | `contact` | high | high |
   | `rights` | low | medium |
   | `maker_note` | low | high |
   | `embedded_image` | medium | medium |
   | `file_name` | low | medium |
   | `identity` | high | high |

3. **On the resource page** (administrators, as now): the findings from
   high to low, each with its level and one sentence of advice. When the
   file has Content Credentials that are intact or expired, and personal
   data in its own metadata, one line says that removing it breaks them.
4. **In the report:** how many resources have each level; a level per
   resource in the list and the CSV; and a choice to show one level only,
   which also applies to the CSV.
5. **On the setup page:** the choice of the profile, saved as a setting of
   the plugin.

The level is worked out when a page is shown and is never stored, so a
change of profile takes effect at once and nothing has to be checked again.

**Out of scope** (each needs its own spec before it may be built)

- A level per category of one's own (open question 2).
- A third profile "strict" (open question 1).
- A level for the verdict on the Content Credentials: a broken signature is
  not a matter of privacy.
- Taking the finding's place into account for its level.
- A legal assessment. The level is an order of attention; the pages say so.
- The report per collection; removing anything.

## Behavior

- **AC1 — A level for everything** *(unit)*
  - Each of the eleven categories has, in each profile, exactly the level of
    the table. An unknown profile is read as General. Every category the
    report knows is in both profiles, so a new one cannot be forgotten.
- **AC2 — The highest counts** *(unit)*
  - A resource with a low and a high finding is high; without findings, or
    with findings that cannot be read, it has no level.
- **AC3 — The panel** *(unit and integration)*
  - Findings from high to low, within a level in the order of today; each
    with the word for its level and the advice of its category, in English
    and Dutch. The kinds, places and existing warnings do not change.
- **AC4 — Removing breaks the credentials** *(unit)*
  - The line of item 3 appears for the verdicts trusted, valid and expired
    with a finding in the file, and in no other case.
- **AC5 — Others see nothing** *(integration)*
  - A user who is not an administrator sees no level, advice or profile;
    nor does anyone through an external share link.
- **AC6 — The report counts** *(unit and integration)*
  - The number of resources per level, over all resources, whatever the
    chosen level. The list has a column with the level, empty for a resource
    that is listed only because of its verdict.
- **AC7 — One level** *(unit and integration)*
  - With `level=high` the list, its total and the CSV hold exactly the
    resources whose level is high; the same for `medium` and `low`. Any
    other value shows everything. At most 1000 rows are shown, as now, and
    the memory used stays within SPEC-010's bound.
- **AC8 — The CSV** *(unit and integration)*
  - A new last column `level`: `high`, `medium`, `low` or empty. The other
    columns do not change. The words do not depend on the language.
- **AC9 — Choosing a profile** *(integration)*
  - An administrator saves "Source protection" on the setup page: the page
    shows it as chosen, and the panel and the report show its levels on the
    next request. No stored row changes and nothing is checked again.
- **AC10 — Saving safely** *(integration; error path)*
  - A value that is not one of the profiles is not saved. A request without
    ResourceSpace's CSRF token, a GET request, or a user who is not an
    administrator changes nothing. With the plugin not active the choice is
    not shown.
- **AC11 — No values** *(integration)*
  - The panel, the report and the CSV still hold no value found in a file.

## References

- ResourceSpace 11.0 r30336, `include/plugin_functions.php`:
  `set_plugin_config()` (stores the settings in the plugin's own row of the
  `plugins` table and writes the new setting, here the name of a profile, to
  the activity log), `include_plugin_config()` (makes them global variables
  on each page), `deactivate_plugin()` (keeps them);
  `include/general_functions.php`: `generateFormToken()`,
  `enforcePostRequest()`.
- SPEC-003, SPEC-014, SPEC-015 and SPEC-017 (the categories), SPEC-005 (what
  breaks the credentials; the verdicts for which that matters), SPEC-006 and
  SPEC-010 (the report), SPEC-018 (the setup page's own queries).
- The levels are this project's own choice. They follow no standard and were
  not checked by a lawyer.

## Design sketch

Illustrative only.

```php
// include/levels.php; pure
const C2PA_CHECK_PROFILES = ['general' => ['location' => 'high', ...], 'source' => [...]];
function c2pa_check_profile(): string;                          // the setting, or 'general'
function c2pa_check_level(string $profile, array $categories): ?string;  // the highest
```

The setting is `$c2pa_check_profile`, saved with `set_plugin_config()`. That
function does its own query, outside `c2pa_check_query()` (SPEC-018). It
runs only when an administrator saves, never during an upload.

Three steps: (1) the levels and the panel, with General (AC1 to AC5, AC11);
(2) the report and the CSV (AC6 to AC8); (3) the choice on the setup page
(AC9, AC10).

## Privacy

Nothing new is read from a file or stored about a resource. The one new
stored value is the name of the profile. Levels and advice are shown to
administrators only, like the findings.

The advice names no value: the plugin does not keep one. An administrator
who wants to judge a finding has to look in the file.

## Open questions

1. **A third profile, "strict"?** (resolved by Maurice van Loon, 2026-12-10: no). The first plan named one as an
   example. Proposed: no. It would make everything high, and then the level
   no longer says where to start.
2. **Own levels per category?** (resolved by Maurice van Loon, 2026-12-10: no). Proposed: no, not in version 1.
   Eleven settings are a lot to choose and to explain; the two profiles can
   show first whether anybody needs it.
3. **The levels in the table** (resolved by Maurice van Loon, 2026-12-10:
   as proposed). Proposed as above.
4. **Wording** (resolved by Maurice van Loon, 2026-12-10: as proposed). Proposed:

   | What | English | Dutch |
   |---|---|---|
   | level | High, Medium, Low | Hoog, Middel, Laag |
   | setting | Profile | Profiel |
   | profile | General | Algemeen |
   | profile | Source protection | Bronbescherming |
   | note | The level says what to look at first. It is not a legal assessment. | Het niveau geeft aan wat u het eerst moet bekijken. Het is geen juridisch oordeel. |
   | credentials | This file has Content Credentials. Removing personal data from it makes them invalid. | Dit bestand heeft Content Credentials. Persoonsgegevens eruit verwijderen maakt die ongeldig. |
   | `location` | Check whether this position may be public, for instance whether it is somebody's home. | Controleer of deze plek openbaar mag zijn; het kan bijvoorbeeld een woonadres zijn. |
   | `place` | Check whether this place or address may be public. | Controleer of deze plaats of dit adres openbaar mag zijn. |
   | `device_serial` | This can link photos to one camera, and so to the maker. | Hiermee zijn foto's aan één camera te koppelen, en zo aan de maker. |
   | `person_name` | Check whether this person may be named. | Controleer of deze persoon genoemd mag worden. |
   | `depicted_person` | Check whether the person in the picture may be named. | Controleer of de persoon op de foto genoemd mag worden. |
   | `contact` | Check whether these contact details are meant for the public. | Controleer of deze contactgegevens voor het publiek bedoeld zijn. |
   | `rights` | Usually meant to be shown. Check whether it names a private person. | Meestal bedoeld om te tonen. Controleer of er een privépersoon in staat. |
   | `maker_note` | The plugin cannot read all of this. Look at the file with a metadata program. | De plugin kan dit niet volledig lezen. Bekijk het bestand met een metadataprogramma. |
   | `embedded_image` | Compare it with the photo: it can show what was cropped away. | Vergelijk deze met de foto: er kan op staan wat is weggesneden. |
   | `file_name` | Check whether the name gives away a person or a subject. | Controleer of de naam een persoon of onderwerp verraadt. |
   | `identity` | Check whether the signer may be known by name. | Controleer of de ondertekenaar met naam bekend mag zijn. |

## Traceability

Filled when status becomes `implemented`.

| Acceptance criterion | Test (file :: name / group) | Source (file/symbol) |
|----------------------|-----------------------------|----------------------|
| AC1 | `tests/unit/LevelsTest.php` :: `ac1*` | `include/levels.php` :: `C2PA_CHECK_PROFILES`, `c2pa_check_category_level()` |
| AC2 | `tests/unit/LevelsTest.php` :: `ac2*` | `include/levels.php` :: `c2pa_check_level()` |
| AC3 | `tests/unit/LevelsTest.php` :: `ac3*`; `tests/integration/people-places.sh` (AC3) | `include/panel.php` :: `c2pa_check_render_privacy()`; `languages/en.php`, `languages/nl.php` |
| AC4 | `tests/unit/LevelsTest.php` :: `ac4*`; `tests/integration/people-places.sh` (AC4) | `include/panel.php` :: `c2pa_check_render_privacy()` |
| AC5 | `tests/unit/LevelsTest.php` :: `ac5*`; `tests/integration/people-places.sh`, `tests/integration/report.sh`, `tests/integration/profile.sh` (AC5); `tests/integration/view-panel.sh` (share link: no panel) | `hooks/view.php`; `pages/report.php`; `pages/setup.php` |
| AC6 | `tests/unit/ReportLevelsTest.php` :: `ac6*`; `tests/integration/report.sh` (AC5, AC6) | `include/report.php` :: `c2pa_check_report_build()`, `c2pa_check_report_summary()`, `c2pa_check_report_rows()` |
| AC7 | `tests/unit/ReportLevelsTest.php` :: `ac7*`; `tests/integration/report.sh` (AC7) | `include/report.php` :: `c2pa_check_report_chosen_level()`, `c2pa_check_report_stream()`; `pages/report.php` |
| AC8 | `tests/unit/ReportLevelsTest.php` :: `ac8*`; `tests/integration/report.sh` (AC6, AC7) | `include/report.php` :: `c2pa_check_report_csv_write()` |
| AC9 | `tests/unit/ProfileTest.php` :: `ac9*`; `tests/integration/profile.sh` (AC9) | `include/levels.php` :: `c2pa_check_profile()`; `include/setup_page.php` :: `c2pa_check_render_profile()`; `pages/setup.php`, `pages/report.php`; `hooks/view.php` |
| AC10 | `tests/unit/ProfileTest.php` :: `ac10*`; `tests/integration/profile.sh` (AC10) | `include/levels.php` :: `c2pa_check_profile_to_save()`; `pages/setup.php` |
| AC11 | `tests/unit/LevelsTest.php` :: `ac11*`; `tests/integration/report.sh` (AC10: no values) | `include/panel.php`, `include/report.php` |

Steps 1 to 3 built 2026-12-10. While the plugin is not active, ResourceSpace
itself sends visitors of its pages to the start page (`include/authenticate.php`),
so the choice is not shown then. The memory bound of AC7 was not measured again.
