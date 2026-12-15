# SPEC-023: Show the values

| Field      | Value                                             |
|------------|---------------------------------------------------|
| Status     | implemented                                       |
| Author     | Maurice van Loon                                  |
| Approved   | Maurice van Loon, 2026-12-11                      |
| Supersedes | Amends SPEC-003 (out of scope: "showing values") and SPEC-019 AC11, for the page of this spec only |

## Problem

The panel says that a file holds a GPS location or the name of a person, and
asks the administrator to judge whether that is a problem. It does not say
which place or which name. SPEC-003 sent the administrator to the file
itself: download it, and open it in another program. That leaves a copy of
the personal data on the administrator's own computer, and few programs show
what is in Content Credentials.

ResourceSpace has a page of its own, the metadata report
(`pages/ajax/metadata_report.php`). It is off as delivered
(`$metadata_report`, `include/config.default.php`); it lists all tags of the
file, for everyone with full access, not only administrators; and it does
not follow the kinds of data and the places that the panel names.

## Scope

**In scope**

- A button in the panel, for administrators: "Show the values".
- A page that reads the original file at that moment and shows, per kind and
  place of the panel, the values that were found.
- English and Dutch.

**Out of scope** (each needs its own spec before it may be built)

- Storing values, or showing them anywhere else: not in the panel, the
  report, the CSV or a log.
- Changing or removing values (SPEC-027, SPEC-030 in the plan).
- A map, or a link to one: that would tell another website the location.
- Showing embedded images as pictures.
- Values of many resources at once.

## Behavior

- **AC1 — The values** *(unit and integration)*
  - Given a resource in which the panel names kinds of personal data
  - When an administrator presses "Show the values"
  - Then a page lists, in the order of the panel, each kind, each place, and
    under it the name of the field and its value as ExifTool or the
    Content Credentials give it.
  - What counts is decided by the same rules as the findings: no field that
    is not a finding is shown.
- **AC2 — What is said instead of a value** *(unit)*
  - For maker notes, embedded images and data after the image, the page says
    only that they are there. For maker notes a serial number or owner's name
    in them is shown under its own kind, as in the panel.
  - For an identity assertion the page says only that it is there.
- **AC3 — A value is text** *(unit)*
  - A value is shown as text: HTML in it does nothing, it is never a link,
    control characters and characters that turn the direction of text are
    left out, and after 500 characters it is cut off with "…".
  - At most 100 values are shown per kind and place; the page says that there
    are more.
- **AC4 — The file as it is now** *(unit and integration)*
  - The file is read when the button is pressed. The page says so, and when
    its SHA-256 is not that of the last check it says that the file has
    changed since.
- **AC5 — Only administrators, only on purpose** *(integration)* *(error path)*
  - Permission `a` and full access to the resource, otherwise nothing is
    read. Not through a share link.
  - Only by POST with ResourceSpace's CSRF token. A GET reads nothing: the
    address in the history or a bookmark never opens the values again.
  - A resource number that is missing, not a positive whole number or not in
    the library is refused, without saying which.
- **AC6 — Nothing is kept** *(integration)*
  - After the page has been shown no table, log, temporary file or cookie
    holds a value from it. The answer says `Cache-Control: no-store`. No
    value is in an address.
- **AC7 — It cannot be read** *(unit and integration)* *(error path)*
  - When the file is missing, or ExifTool fails or takes longer than 30
    seconds, the page says that the values could not be read, and shows those
    of the part that could.
  - A page without any value says that nothing was found, only when both parts
    could be read.
- **AC8 — Nothing else changes** *(integration)*
  - The file, the findings, the marks (SPEC-022) and every other table are
    the same afterwards. The panel shows no value (SPEC-019 AC11 stands).

## References

- SPEC-003 (findings and their rules), SPEC-007 (time limit), SPEC-014,
  SPEC-015, SPEC-017, SPEC-021 (kinds added later), SPEC-022 (form with a
  CSRF token).
- ResourceSpace 11.0 r30336: `pages/ajax/metadata_report.php`;
  `include/resource_functions.php` :: `get_resource_access()`;
  `include/authenticate.php` (refuses a POST without CSRF token);
  `include/boot.php` (sends `Cache-Control: no-store`).
- Oracle: ExifTool 12.76, `exiftool -j -G0:1 -a <file>`; c2patool 0.29.0,
  `c2patool <file> --detailed`, for the fictitious values of the fixtures.
- Reasoned: that ExifTool and the verifier write no temporary file with
  values. The plugin reads ExifTool through a pipe
  (`c2pa_check_run_limited()`). AC6 measures it.

## Design sketch

Illustrative, not binding.

- `include/values.php`: the values next to the findings, from the same rule
  tables (`c2pa_check_file_rules()`, `c2pa_check_manifest_keys()`), and the
  HTML.
- `pages/values.php`: access, reading, showing.
- The rules now say only *that* something is there. A test holds the two
  together: for every fixture, the kinds and places on the page are exactly
  the stored findings.

Two steps: (1) the values and how they are shown (AC1 to AC3); (2) the page
and the button (AC4 to AC8).

## Privacy

The page shows personal data to an administrator who asks for it, of one
resource, and keeps nothing. That is less than the download it replaces,
which leaves the whole file on a computer. The values do cross the network
between server and browser: over plain HTTP they can be read on the way, as
can every file that ResourceSpace sends.

## Open questions

All resolved by Maurice van Loon, 2026-12-11: as proposed.

1. **Who looked.** Keep a record of which administrator opened the values,
   and when? Proposed: no. It would be new personal data about a colleague;
   ResourceSpace itself records downloads only. It is a choice for a spec of
   its own when a privacy officer asks for it.
2. **Full access only.** Proposed: yes, as ResourceSpace's own metadata
   report: values come from the original.
3. **Maker notes and embedded images.** Proposed: say only that they are
   there (AC2). Maker notes hold hundreds of unnamed fields; an embedded
   picture can be shown later.
4. **Wording.** Proposed:

   | English | Dutch |
   |---|---|
   | Show the values | Waarden bekijken |
   | Personal data in this file | Persoonsgegevens in dit bestand |
   | Read from the file just now. Nothing on this page is kept. | Zojuist uit het bestand gelezen. Niets op deze pagina wordt bewaard. |
   | The file has changed since the last check. | Het bestand is gewijzigd sinds de laatste controle. |
   | The values could not all be read. | Niet alle waarden konden worden gelezen. |
   | No personal data was found in this file. | In dit bestand zijn geen persoonsgegevens gevonden. |
   | Present; not shown here. | Aanwezig; wordt hier niet getoond. |
   | There are more; the first 100 are shown. | Er zijn er meer; de eerste 100 worden getoond. |
   | Back to the resource | Terug naar de bron |

## Traceability

Filled when status becomes `implemented`.

| Acceptance criterion | Test (file :: name / group) | Source (file/symbol) |
|----------------------|-----------------------------|----------------------|
| AC1 | `tests/unit/ValuesTest.php` :: `ac1*`; `tests/unit/ValuesPageTest.php` :: `ac1*`; `tests/integration/values.sh` (AC1) | `include/values.php`; `include/privacy.php` :: `c2pa_check_file_found()`, `c2pa_check_manifest_found()`; `hooks/view.php` :: `c2pa_check_view_values()` |
| AC2 | `tests/unit/ValuesTest.php` :: `ac2*`; `tests/integration/values.sh` (AC2) | `include/values.php` :: `c2pa_check_render_values()` |
| AC3 | `tests/unit/ValuesTest.php` :: `ac3*` | `include/values.php` :: `c2pa_check_value_texts()`, `c2pa_check_clean_value()` |
| AC4 | `tests/unit/ValuesPageTest.php` :: `ac4*`; `tests/integration/values.sh` (AC4) | `include/values_data.php` :: `c2pa_check_read_values()`; `include/values.php` :: `c2pa_check_render_values_page()` |
| AC5 | `tests/unit/ValuesPageTest.php` :: `ac5*`; `tests/integration/values.sh` (AC5) | `include/values_data.php` :: `c2pa_check_values_request()`; `pages/values.php` |
| AC6 | `tests/integration/values.sh` (AC6) | `pages/values.php` |
| AC7 | `tests/unit/ValuesPageTest.php` :: `ac7*`; `tests/integration/values.sh` (AC7) | `include/values_data.php`; `include/values.php` |
| AC8 | `tests/integration/values.sh` (AC8) | `pages/values.php` |
| AC9 (amendment 1) | `tests/unit/ValuesPageTest.php` :: `ac9*`; `tests/integration/values.sh` (AC9) | `include/privacy.php` :: `c2pa_check_file_found()` |

Steps 1 and 2 built 2026-12-11.

## Amendment 1 — north or south

| Field    | Value                         |
|----------|-------------------------------|
| Status   | implemented                   |
| Proposed | 2026-12-11                    |
| Approved | Maurice van Loon, 2026-12-11  |

The text above stays as the record of what was approved.

### Problem

Found in step 1. EXIF keeps a latitude or longitude and its direction in two
tags, and ExifTool gives them apart: `GPSLatitude` is `52 deg 24' 0.00"` and
`GPSLatitudeRef` is `North`. The second is not a finding, so by AC1 the page
would not show it, and a place in the south would read as one in the north.

### Change

The direction stands after the value of `GPS:GPSLatitude` and
`GPS:GPSLongitude`. What counts as a finding does not change.

### Acceptance criterion

- **AC9 — The direction** *(unit and integration)*
  - Given a file with `GPS:GPSLatitude` or `GPS:GPSLongitude` and its `Ref`
    tag, the value is shown with the direction as ExifTool gives it:
    `52 deg 24' 0.00" North`. Without the `Ref` tag the value is shown alone.
    A `Ref` tag without a value is not shown.

## Amendment 2 — who may, by permission

| Field    | Value                         |
|----------|-------------------------------|
| Status   | approved                      |
| Proposed | 2026-12-15                    |
| Approved | Maurice van Loon, 2026-12-15, with SPEC-034 |

Where this spec says "administrators" or "permission `a`", the table in
SPEC-034 holds.

### Changes

AC1 and AC5: the button and the page with the values are for who may review
and has full access to the resource. Who may only read gets neither.

### Open questions

- None.
