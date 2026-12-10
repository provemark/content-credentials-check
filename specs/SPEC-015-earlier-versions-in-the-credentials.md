# SPEC-015: Earlier versions in the Content Credentials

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

`PROPOSAL.md` section 4 lists, for version 1, privacy findings from the
manifest: "certificate subject, CAWG identity, EXIF-type assertions,
actions, ingredient titles and thumbnails". SPEC-003 and its amendment 1
cover the CAWG identity and the EXIF-type and metadata assertions. This
spec covers what Content Credentials keep of **earlier versions** of an
image: the names and thumbnails of the files it was made from
(ingredients), and the titles and thumbnails in the manifests of those
files. It also settles what the plugin does with the certificate subject
and the actions.

Why it matters: an edited image's credentials can carry a thumbnail of
the image **before** it was cropped or retouched, and the file name it
had then. A face or a house number cropped out of the visible image can
still be in the ingredient thumbnail, and a file name such as
`portrait-<name>.jpg` names a person. ResourceSpace keeps the credentials
in the original, and "strip existing metadata" on download does not
remove them (`PROPOSAL.md` section 3, consequence 2).

Measured (2026-12-10, the verifier's report `toArray()` at `v0.13.0` as
bundled, on the 34 corpus files read from the verifier repository at
`v0.13.0`, `tests/Fixtures/writers/` and `tests/Fixtures/public-testfiles/`;
only the shape was printed (keys, labels, counts), no value; nothing of the
corpus is kept):

| What | Where in the report | Seen in |
|---|---|---|
| Title of the signed file | `manifests[label].title` | 28 of 31 signed files (active manifest); 27 look like a file name |
| Claim thumbnail | `manifests[label].thumbnail` (format and a reference, no bytes) | 26 of 31 (active manifest): every signed Adobe test file, Lightroom, Truepic, Nikon, the CAWG file |
| Ingredient title | `manifests[label].ingredients[n].title` | 21 files (all signed Adobe test files with ingredients, Lightroom, the CAWG file) |
| Ingredient thumbnail | `manifests[label].ingredients[n].thumbnail` | 21 files |
| Manifests of ingredients (each with its own title and claim thumbnail) | `manifests[label]` other than `active_manifest` | 11 files |
| Signer | `manifests[active].signature_info`: `issuer` (the certificate's organisation), `common_name` | all 31; in 3 the two are equal; ingredient manifests have none in the report |
| Actions | `c2pa.actions` / `c2pa.actions.v2` assertions | 26 files; keys `action`, `parameters` (`name`, `ingredient(s)`, Adobe camera-raw settings), `instanceId`, `when`, `softwareAgent`, `digitalSourceType`, `description` (Pixel 10). No key that names a person |

Also measured, for the fixture: `c2patool` 0.29.0 with `--parent` (or
`ingredient_paths`) writes an ingredient with a thumbnail and **without a
title**, and brings the parent's manifest along with its own title and
claim thumbnail (`Valid`). Ingredient titles are therefore tested with
report shapes taken from the Adobe test files, not with a fixture.

## Scope

**In scope**

- **A category `file_name`** ("Name of an earlier file"): an ingredient's
  title (item `ingredient.title`), in any manifest; and the title of a
  manifest of an ingredient (item `claim.title`, place
  `ingredient_manifest`). The title of the active manifest is not a
  finding: it names the file itself, which ResourceSpace already shows as
  the original file name.
- **The category `embedded_image` (SPEC-014) in the credentials:** an
  ingredient's thumbnail (item `ingredient.thumbnail`), in any manifest;
  and the claim thumbnail of a manifest of an ingredient (item
  `claim.thumbnail`, place `ingredient_manifest`). The claim thumbnail of
  the active manifest is not a finding: it shows the image as it was
  signed, which is the visible image when the credentials are intact.
- **Places** as SPEC-003: `manifest` for what the active manifest holds,
  `ingredient_manifest` for what any other manifest holds. One finding
  per category, place and item, however many ingredients carry it.
- **Rules version 4**; SPEC-003 amendment 1's cron selection checks older
  rows once more, unchanged.
- **Shown** as the other categories (panel for administrators, report, CSV,
  English and Dutch); `file_name` with the approved wording (open
  questions).
- **Fixture I:** made by `make-fixtures.sh`: a signed parent whose manifest
  title is a fictitious personal file name, used as `--parent` of a new
  signed file. Expected findings: `embedded_image` (`manifest`,
  `ingredient.thumbnail`), `file_name` (`ingredient_manifest`,
  `claim.title`), `embedded_image` (`ingredient_manifest`,
  `claim.thumbnail`).

**Out of scope** (each needs its own spec before it may be built)

- **The certificate subject:** option (b) under open questions, decided by
  Maurice: its own spec, after this one.
- **Actions:** the measured keys name no person. `description` (free text,
  Pixel 10) and `parameters` (free, namespaced) could hold anything; reading
  free text for names is detection, out of scope for version 1.
- Showing a title or a thumbnail; comparing a thumbnail with the visible
  image.
- Ingredients' `validation_results` and `metadata` beyond what SPEC-003
  amendment 1 reads.
- Removing anything (version 1 is read-only).

## Behavior

- **AC1 — Ingredients of the active manifest** *(unit)*
  - Given a report shaped as `adobe-20220124-CAI.jpg` (two ingredients,
    each with a title and a thumbnail; the active manifest's own title and
    claim thumbnail), fictitious values
  - Then the findings are `file_name` (`manifest`, `ingredient.title`) and
    `embedded_image` (`manifest`, `ingredient.thumbnail`), once each.

- **AC2 — Manifests of ingredients** *(unit)*
  - Given a report with a second manifest that has a title, a claim
    thumbnail and an ingredient with a title and a thumbnail
  - Then it adds `file_name` and `embedded_image` at
    `ingredient_manifest` with the items `claim.title`,
    `claim.thumbnail`, `ingredient.title` and `ingredient.thumbnail`.

- **AC3 — The active manifest alone** *(unit)*
  - Given fixtures C, D, F and G and a report with only the active
    manifest's title and claim thumbnail
  - Then nothing new is found; fixtures A to H give exactly the findings
    they give now.

- **AC4 — Fixture I** *(integration)*
  - When `I-signed-ingredient.jpg` is uploaded through the API
  - Then its privacy row holds exactly the three findings named under
    Scope, with `rules_version` 4, and no title; the panel lists them for an
    administrator in English and Dutch and nothing for a user; the report
    and CSV count and name them.

- **AC5 — Odd shapes** *(unit; error path)*
  - Given an empty or non-string title, a thumbnail that is not a map,
    `ingredients` that is not a list or holds non-maps, a manifest that is
    not a map
  - Then an empty title gives nothing, a present thumbnail entry of any
    shape gives `embedded_image`, nothing else is found, and no PHP
    warning.

- **AC6 — Rows from before** *(cron)*
  - Given a privacy row with `rules_version` 3
  - When cron runs
  - Then the resource is checked once more, its manifests included, and
    gets version 4 (SPEC-003 amendment 1, AC16, unchanged).

- **AC7 — No values** *(integration)*
  - No title, file name, thumbnail reference or format reaches the
    database, the page or the log; the stored original is unchanged.

## References

- Verifier `v0.13.0`: `src/Manifest/ManifestStore.php`
  (`manifestArray()`: `title`, `thumbnail`, `ingredients`;
  `ingredientsArray()`: per ingredient `title`, `thumbnail`,
  `relationship`, `active_manifest`), `src/Verifier/VerificationReport.php`
  (`toArray()`: `signature_info` on the active manifest only),
  `src/Verifier/Verifier.php` (`signature_info`: `issuer` is the leaf
  certificate's organisation, `common_name` its subject CN).
- C2PA 2.4 §18.15 (actions; the verifier's reading notes,
  `docs/reading-c2pa-2.4.md`, list the action fields `when`,
  `softwareAgent`, `changes`, `parameters`, `reason`,
  `digitalSourceType`).
- `PROPOSAL.md` sections 3 and 4; SPEC-003, its amendment 1, SPEC-014.
- Oracle: `c2patool` 0.29.0 on fixture I (its JSON lists the ingredient,
  its thumbnail and the parent's manifest).

## Design sketch

Illustrative only.

```php
// include/privacy.php, in c2pa_check_manifest_findings()
// per manifest: $where = 'manifest' for the active one, else 'ingredient_manifest'
// active and others: ingredients[n].title -> file_name/ingredient.title
//                    ingredients[n].thumbnail -> embedded_image/ingredient.thumbnail
// others only:       title -> file_name/claim.title; thumbnail -> embedded_image/claim.thumbnail
const C2PA_CHECK_PRIVACY_RULES = 4;
```

## Privacy

Reads titles and thumbnail entries of the credentials, stores only the
plugin's fixed category and item names. No title, no thumbnail and no
reference to one is stored, shown or logged.

## Open questions

- **The certificate subject** (resolved: option (b), as a separate spec
  after this one, Maurice van Loon, 2026-12-10). The report gives the signer's
  organisation and common name for the active manifest. Whether a name is
  a person's cannot be told from the certificate: three options.
  - (a) A finding `signer` on every signed file ("Name of the signer in
    the certificate (can be a person)"). Simple; always present, so it
    says little.
  - (b) Show the signer's organisation and common name to administrators
    in the panel, as values, so they can judge. Useful, but it stores and
    shows a value, an exception to "categories, never values", and it
    changes the verification row (SPEC-002, SPEC-004), not the privacy
    row: its own spec.
  - (c) Leave the signer out of version 1's findings.
  - Proposed: (b), as a separate spec after this one; SPEC-015 leaves the
    signer out.
- **Wording of `file_name`** (resolved, approved as written by Maurice
  van Loon, 2026-12-10): "Name of an earlier file (may
  contain a person's name)" / "Naam van een eerder bestand (kan een
  persoonsnaam bevatten)".
- **The active manifest's title** (resolved: not a finding, see Scope;
  Maurice van Loon, 2026-12-10).
  Alternative: count it too; then nearly every signed file has a
  `file_name` finding.

## Traceability

Filled when status becomes `implemented`.

| Acceptance criterion | Test (file :: name / group) | Source (file/symbol) |
|----------------------|-----------------------------|----------------------|
| AC1 | `tests/unit/EarlierVersionsTest.php` :: `ac1IngredientsOfTheActiveManifest` | `include/privacy.php` :: `c2pa_check_earlier_versions()`, `c2pa_check_manifest_findings()` |
| AC2 | `tests/unit/EarlierVersionsTest.php` :: `ac2ManifestsOfIngredients`, `ac2AManifestOfAnIngredientWithOnlyATitle` | `c2pa_check_earlier_versions()` |
| AC3 | `tests/unit/EarlierVersionsTest.php` :: `ac3TheActiveManifestsOwnTitleAndThumbnailGiveNothing`, `ac3TheSignedFixturesGiveNothingNew`; `tests/unit/MakerNoteTest.php` (A to G, H); `tests/integration/privacy-on-upload.sh`, `tests/integration/privacy-metadata.sh` | `c2pa_check_earlier_versions()` (`$isActive`) |
| AC4 | `tests/unit/EarlierVersionsTest.php` :: `ac4FixtureI`; `tests/integration/earlier-versions.sh` (AC4: the row, the pages, the report and CSV); `tests/unit/FileNameDisplayTest.php` :: `ac4TheApprovedWording`, `ac4PanelListsFileNameAfterEmbeddedImageWithItsPlaces`, `ac4UsersWithoutPermissionASeeNothingOfIt`, `ac4ReportCountsListsAndNamesFileName`; `tests/integration/report.sh` (oracle) | `tests/fixtures/make-fixtures.sh` (I); `include/panel.php` :: `c2pa_check_render_privacy()`; `include/report.php` :: `C2PA_CHECK_REPORT_CATEGORIES`; `languages/en.php`, `languages/nl.php` |
| AC5 | `tests/unit/EarlierVersionsTest.php` :: `ac5OddShapesGiveNothingUnexpectedAndNoWarning` | `c2pa_check_earlier_versions()` |
| AC6 | `tests/integration/privacy-metadata.sh` (AC16: D at version 3 gets 4); `tests/unit/EarlierVersionsTest.php` :: `ac6TheRulesAreAtLeastVersionFour`; `tests/unit/RulesRecheckTest.php` | `C2PA_CHECK_PRIVACY_RULES` = 4 |
| AC7 | `tests/unit/EarlierVersionsTest.php` :: `ac7NoTitleOrReferenceIsStored`; `tests/integration/earlier-versions.sh` (AC7: database, pages, log, original); `tests/unit/FileNameDisplayTest.php` :: `ac4PanelListsFileNameAfterEmbeddedImageWithItsPlaces` | `c2pa_check_earlier_versions()` |

Step 1 (rules) and step 2 (panel, report, CSV) built 2026-12-10.
