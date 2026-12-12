# Where to warn, what to block

SPEC-026 step 1. Measured on 2026-12-12 in the development ResourceSpace
(11.0 r30336) with `tests/measurements/download-warning.sh`: a temporary
plugin logged its hooks, with who was logged in, and put a marked element in
the page where it could. Nothing of the plugin c2pa_check was changed.
Three test resources: `D-signed-personal.jpg`, `B-exif-personal.jpg`,
`J-signed-people-places.jpg`.

## 1. The resource page

The hook `renderbeforerecorddownload` was called, and its element stood
before the download options, for each of:

| Who | User | Permission `a` |
|---|---|---|
| administrator | 1 | yes |
| user | 2 | no |
| share link of the resource | 0 | **yes** |
| share link of a collection | 0 | **yes** |

**A share link has the permissions of whoever made it.** Read in
`include/user_functions.php` :: `check_access_key()`: ResourceSpace
"emulates" the user who shared, with that user's group, or with the group
stored in the link. A link made by an administrator therefore passes
`checkperm('a')`. The plugin must not treat a visitor with a share link as
an administrator. (The panel already looks at the share link, SPEC-005
AC10.)

## 2. Which sizes keep personal data

Categories that the plugin finds (`c2pa_check_file_findings()`) in each
size, downloaded as an administrator:

| Resource | Original | `pre` | `thm` | `col` |
|---|---|---|---|---|
| D-signed-personal | device_serial, location, person_name | none | none | none |
| B-exif-personal | device_serial, location, person_name | none | none | none |
| J-signed-people-places | depicted_person, place, rights | none | none | none |

`scr` did not exist: ResourceSpace makes no size larger than the original,
and these test images are small. Not measured: `scr` and larger sizes, and
installations with `$imagemagick_preserve_profiles = true`. Read in
`include/image_processing.php`: by default ImageMagick is called with
`-strip` for previews.

## 3. The page of a collection's download

The hook `collectiondownloadmessage` was called on
`pages/collection_download.php`, inside the form and before the choice of
size, for a user and for a shared collection. A plugin can say there, before
the download, how many files will be left out.

## 4. Downloading a shared collection

HTTP 200, a zip with the three files. `replacedownloadfile` was called for
each, with the share link, and again with permission `a`.

## 5. A collection's download as an offline job

With `$offline_job_queue = true` the download became one job. The page
called `collectiondownloadmessage`; the job, run with
`pages/tools/offline_jobs.php`, called `replacedownloadfile` for each file,
on the command line, as the user who asked for it (user 2, no permission
`a`), and ended with status 2.

## 6. A shared collection's download, with the offline job queue on

Added for SPEC-026 step 3, measured the same day with the same script. No
job was made: ResourceSpace sent the zip at once, and
`replacedownloadfile` was called for each file with the share link, as in
section 4. So an offline job always runs as a logged-in user, without a
share link.

Not measured: e-mailing a file, and the API.

## What this means for SPEC-026

- The warning can go in `renderbeforerecorddownload`, for every way to the
  page measured here.
- "Administrator" must mean permission `a` **without** a share link.
- Only the original holds the personal data in what was measured; open
  question 4 stands: only the original.
- A collection can say how many files are left out, on its download page,
  before the download (open question 5).
- A shared collection and an offline job pass `replacedownloadfile`, so the
  block reaches them.
- An offline job is never made for a share link (section 6), so in a job
  "administrator" can only mean the user who asked for it.
