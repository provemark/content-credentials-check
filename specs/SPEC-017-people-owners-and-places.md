# SPEC-017: People in the picture, rights owners and places by name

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

SPEC-003 amendment 1 left three kinds of personal data as an open question:
the names of people in the picture, the rights owner, and places by name.
The plugin reports none of them today.

- **A person in the picture** is the most sensitive of the three. The name
  in `person_name` is usually the photographer's, who chose to put it there;
  a person in the picture may not know that their name is in the file.
- **The rights owner** (`xmpRights:Owner`) is the same kind of data as the
  `rights` category already reports.
- **A place by name** (a street, a hall, a city) can give away where
  someone lives or was, as GPS does, also when the GPS data has been
  removed.

Measured (2026-12-10, the development ResourceSpace, a self-made test file
with fictitious values in all of these fields, read by ExifTool 12.76 in the
container):

- The plugin's findings are empty.
- **ResourceSpace copies the name of a person in the picture into its own
  metadata** on upload: `XMP-iptcExt:PersonInImage` went to the field
  "Named person(s)" (its default mapping), and the country to "Country".
  Removing metadata on download does not touch those fields. The name was
  not on the resource page as a user without permission `a` saw it; why not
  was not established.
- Coordinates in the IPTC location fields
  (`XMP-iptcExt:LocationCreatedGPSLatitude`) did **not** become the
  resource's map position. Reporting them as `location` could therefore
  trigger SPEC-005's map warning wrongly.
- None of the 37 local corpus files, read with ExifTool 13.55, has any of
  these fields in its file metadata. They come from photo editors and
  agencies, not from cameras. So this spec rests on the standards and the
  test file, not on files seen in the wild.

## Scope

**In scope**

1. **A category `depicted_person`.** File tags:

   | Item | What |
   |---|---|
   | `XMP-iptcExt:PersonInImage` | IPTC: person shown |
   | `XMP-iptcExt:PersonInImageName` | IPTC: person shown, with details |
   | `XMP-mwg-rs:RegionName` | a named area in the picture, often a face (MWG) |
   | `XMP-MP:RegionPersonDisplayName` | a named face (Microsoft) |

   Content Credentials: `Iptc4xmpExt:PersonInImage`,
   `Iptc4xmpExt:PersonInImageWDetails`.

2. **`rights`, extended.** File tag `XMP-xmpRights:Owner`; Content
   Credentials `xmpRights:Owner`.

3. **A category `place`.** File tags, for city and finer:

   | Fields | Items |
   |---|---|
   | Older IPTC | `IPTC:Sub-location`, `IPTC:City` |
   | XMP | `XMP-iptcCore:Location`, `XMP-photoshop:City` |
   | IPTC, where the picture was taken | `XMP-iptcExt:LocationCreated` + `LocationName`, `Sublocation`, `City`, `GPSLatitude`, `GPSLongitude` |
   | IPTC, what the picture shows | `XMP-iptcExt:LocationShown` + the same five |

   Content Credentials: `Iptc4xmpCore:Location`, `photoshop:City`,
   `Iptc4xmpExt:LocationCreated`, `Iptc4xmpExt:LocationShown`. The last two
   count whenever they have a value, whatever is inside.

4. **Coordinates in the IPTC location fields count as `place`**, not as
   `location`, so SPEC-005's map warning stays right.

5. **Content Credentials** are read as in SPEC-003 amendment 1: `stds.exif`
   and the metadata assertions, by namespace, in the active and in
   ingredient manifests. Two namespaces are added:
   `Iptc4xmpExt` = `http://iptc.org/std/Iptc4xmpExt/2008-02-29/` and
   `xmpRights` = `http://ns.adobe.com/xap/1.0/rights/` (ExifTool 12.76,
   `XMP.pm`, `%nsURI`).

6. **Rules version 5.** Cron checks older rows once more (SPEC-003
   amendment 1, unchanged).

7. **Shown** as the other categories: panel for administrators, report and
   CSV, in English and Dutch. Order: `location`, `place`, `device_serial`,
   `person_name`, `depicted_person`, then as now.

8. **Fixture J:** made by `make-fixtures.sh` from the base image, with
   these fields in the file and in a `cawg.metadata` assertion; fictitious
   values, signed with the test certificate.

**Out of scope** (each needs its own spec before it may be built)

- Province, state and country (decided, open question 2).
- Telling whether a named area is a face; whether a name is a person's;
  finding faces in the picture itself.
- Names in free text: captions, titles, keywords.
- The `stds.iptc` assertion (deprecated, not read today).
- Named areas (`mwg-rs`, `MP`) in the Content Credentials; PLUS licence
  fields; places in maker notes or video files.
- A warning about the names that ResourceSpace copied into its own fields
  (open question 3).
- Removing anything (version 1 is read-only).

## Behavior

- **AC1 — A person in the picture** *(unit)*
  - Each file tag of item 1 gives `depicted_person` in the file, once, also
    when it holds a list of names. An empty one gives nothing. The areas'
    other tags (`RegionType`, `RegionAreaX`) give nothing.
- **AC2 — The rights owner** *(unit)*
  - `XMP-xmpRights:Owner` gives `rights` in the file.
- **AC3 — Places** *(unit)*
  - Each of the fourteen file tags of item 3 gives `place` in the file.
    Country and state tags give nothing.
- **AC4 — The map warning stays right** *(unit)*
  - A resource with a map position and only IPTC location coordinates in
    its file gets `place`, no `location`, no map warning in the panel and
    no map copy in the report.
- **AC5 — In the Content Credentials** *(unit)*
  - Each key of items 1 to 3 gives its category, for `manifest` and for
    `ingredient_manifest`, also under another prefix bound to the same
    namespace; a key bound to another namespace gives nothing.
- **AC6 — Fixture J** *(integration)*
  - Its row holds exactly the expected findings with `rules_version` 5; the
    administrator's panel lists them in English and Dutch, a user's page
    none; the report counts and the CSV names them.
- **AC7 — Unchanged otherwise** *(unit and integration)*
  - Fixtures A to I give exactly the findings they give now.
- **AC8 — Odd values** *(unit; error path)*
  - Numbers, nested lists and maps, blank strings and nulls in these fields
    give no PHP warning and store nothing but the plugin's own item names.
- **AC9 — Older rows** *(cron)*
  - A row with `rules_version` 4 is checked once more and gets 5.
- **AC10 — Read-only, no values** *(integration)*
  - No name or place is in the plugin's tables, on its pages or in the log;
    the stored original is unchanged.

## References

- SPEC-003 amendment 1 (open question "More fields"), SPEC-005 AC7 (the map
  warning), SPEC-006, SPEC-014, SPEC-015.
- IPTC Photo Metadata Standard 2025.1 (Person Shown, Location Created,
  Location Shown, Sublocation, City). Metadata Working Group, image regions
  (`mwg-rs`). Both as ExifTool names them; not read again for this spec.
- ExifTool 12.76, `Image/ExifTool/XMP.pm` (`%nsURI`), and
  `exiftool -j -G0:1 -a` on the self-made test file: the oracle.
- ResourceSpace 11.0 r30336, table `resource_type_field` as installed:
  field 29 "Named person(s)" maps `XMP:PersonInImage,XMP:People`.

## Design sketch

Illustrative only. No new reader: entries in the three existing lists in
`include/privacy.php` (`c2pa_check_file_rules()`,
`c2pa_check_manifest_namespaces()`, `c2pa_check_manifest_keys()`), the two
categories in the panel, report and language files, and
`C2PA_CHECK_PRIVACY_RULES` = 5.

Two steps: (1) the rules, fixture J, the rules version (AC1 to AC3, AC5,
AC7 to AC9, the row of AC6, the findings of AC4); (2) panel, report and CSV
(AC10 and the rest of AC4 and AC6).

## Privacy

Looks at more fields, stores no more than before: the category, the place
in the file and the plugin's own name for the field. Administrators only.
Nothing is logged.

## Open questions

1. **Wording** (resolved, approved as written by Maurice van Loon,
   2026-12-10):
   - `depicted_person`: "Name of a person in the picture" / "Naam van een
     persoon op de foto";
   - `place`: "Place name, address or coordinates" / "Plaatsnaam, adres of
     coördinaten".
2. **How fine is a place?** (resolved, Maurice van Loon, 2026-12-10): from
   the city down. A
   country or state alone says little about a person, and stock and press
   photos often carry one, so counting it would fill the list with findings
   nobody acts on.
3. **The copied name** (non-blocker). Should the plugin also warn that
   ResourceSpace copied the name of a person in the picture into its own
   field, as SPEC-005 does for the map? Proposed: a spec of its own, after
   measuring who can see that field.

## Traceability

Filled when status becomes `implemented`.

| Acceptance criterion | Test (file :: name / group) | Source (file/symbol) |
|----------------------|-----------------------------|----------------------|
| AC1 | `tests/unit/PeopleAndPlacesTest.php` :: `ac1To3EachFileTagGivesItsCategoryOnce`, `ac1And3OtherTagsOfTheSameKindGiveNothing` | `include/privacy.php` :: `c2pa_check_file_rules()` (`depicted_person`) |
| AC2 | `tests/unit/PeopleAndPlacesTest.php` :: `ac1To3EachFileTagGivesItsCategoryOnce` | `include/privacy.php` :: `c2pa_check_file_rules()` (`rights`) |
| AC3 | `tests/unit/PeopleAndPlacesTest.php` :: `ac1To3EachFileTagGivesItsCategoryOnce`, `ac1And3OtherTagsOfTheSameKindGiveNothing` | `include/privacy.php` :: `c2pa_check_file_rules()` (`place`) |
| AC4 | `tests/unit/PeopleAndPlacesTest.php` :: `ac4IptcCoordinatesArePlaceAndNotLocation`; `tests/unit/PeopleAndPlacesDisplayTest.php` :: `ac4APlaceGivesNoMapWarning`; `tests/integration/people-places.sh` (AC4) | `c2pa_check_file_rules()` (`place`); `include/panel.php` :: `c2pa_check_render_privacy()`, `include/report.php` (the map rule, unchanged) |
| AC5 | `tests/unit/PeopleAndPlacesTest.php` :: `ac5EachKeyByItsNamespace` | `include/privacy.php` :: `c2pa_check_manifest_namespaces()`, `c2pa_check_manifest_keys()` |
| AC6 | `tests/unit/PeopleAndPlacesTest.php` :: `ac6FixtureJ`; `tests/integration/people-places.sh` (AC6: the row, the pages, the report and CSV); `tests/unit/PeopleAndPlacesDisplayTest.php` :: `ac6*`; `tests/integration/report.sh` (oracle) | `tests/fixtures/make-fixtures.sh` (J); `include/panel.php` :: `c2pa_check_render_privacy()`; `include/report.php` :: `C2PA_CHECK_REPORT_CATEGORIES`; `languages/en.php`, `languages/nl.php` |
| AC7 | `tests/unit/PeopleAndPlacesTest.php` :: `ac7FixturesAToIGiveNothingNew`; the tests of SPEC-003, SPEC-014 and SPEC-015 (exact findings) | — |
| AC8 | `tests/unit/PeopleAndPlacesTest.php` :: `ac8OddValuesGiveNoWarningAndNoValue` | `include/privacy.php` :: `c2pa_check_has_value()` (unchanged) |
| AC9 | `tests/unit/PeopleAndPlacesTest.php` :: `ac9TheRulesAreVersionFive`; `tests/integration/privacy-metadata.sh` (AC16: D at version 4 gets 5); `tests/unit/RulesRecheckTest.php` | `C2PA_CHECK_PRIVACY_RULES` = 5 |
| AC10 | `tests/integration/people-places.sh` (AC10: database, pages, log, original) | — |

Step 1 (rules) and step 2 (panel, report, CSV) built 2026-12-10.
