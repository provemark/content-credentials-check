# SPEC-002: Verify Content Credentials on upload and store the verdict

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

`PROPOSAL.md` section 4: on upload, the plugin verifies the Content
Credentials of the file and stores the result, so that later features (the
view-page panel, the administrator report, privacy findings) can show it
without verifying again. The measurements in
`docs/measurements/2026-12-08-four-consequences.md` show why the stored
original is the thing to verify: ResourceSpace keeps it byte for byte as
uploaded, while previews carry no credentials and downloads may break them.

This spec covers only the verdict. Privacy findings in the file and the
manifest are a separate concept and get their own spec (SPEC-003), so that
each can be reviewed and tested on its own.

How ResourceSpace runs code after an upload (release 11.0 r30336):

- `upload_file()` (`include/image_processing.php` line 25) is the common
  path for the web upload (`pages/upload_batch.php`), the API
  (`api_upload_file()`, `api_upload_multipart()`, `api_upload_file_by_url()`),
  file replacement (`replace_resource_file()`, `include/resource_functions.php`
  line 7263), offline upload processing
  (`include/job_handlers/upload_processing.php`) and
  `pages/tools/commons_import.php`.
- It calls `hook("uploadfilesuccess", "", ["resource_ref" => $ref])` near its
  end, after the file is stored and, unless deferred, after
  `extract_exif_comment()`. `hook()` passes the array with
  `call_user_func_array()`, so the hook function's parameter must be named
  `$resource_ref`, as in `plugins/custom_filename/hooks/all.php`.
- With `$upload_then_process` and `$offline_job_queue`, `upload_file()` runs
  twice for one upload: once when the file arrives (processing deferred, the
  hook already fires) and once from the `upload_processing` job with
  `$after_upload_processing = true` (the hook fires again). The file is in
  the filestore at both moments.
- `hooks/all.php` of an active plugin is included on every page, the API
  and offline jobs (`register_plugin()`).
- Plugin tables come from `plugins/<name>/dbstruct/table_<name>.txt`, one
  CSV line per column (`name,type,null,key,default,extra`, see
  `plugins/consentmanager/dbstruct/`), and are created by
  `check_db_structs()`, which `ps_query()` runs when a query fails
  (`include/database_functions.php` lines 489–493 and 634–636).

What the verifier returns (`provemark/c2pa-verifier` v0.12.1, README "Use"
and "Public API"; measured with `bin/c2pa-verify` on 2026-12-08):

| Input | `format` | `has_manifest` | `validation_state` | failure codes |
|---|---|---|---|---|
| fixture C (signed, test CA) | `jpeg` | true | `Valid` | `signingCredential.untrusted` |
| C with one XMP tag added | `jpeg` | true | `Invalid` | `signingCredential.untrusted`, `assertion.dataHash.mismatch` |
| C with one byte flipped in the signature box | `jpeg` | true | `Invalid` | `claimSignature.mismatch`, `signingCredential.untrusted`, `assertion.hashedURI.mismatch` |
| fixture A (no manifest) | `jpeg` | false | `Invalid` | none |
| a plain text file | `unknown` | false | `Invalid` | `general.error` |

So the verifier's `validation_state` alone cannot tell "no Content
Credentials" or "format not supported" from "broken Content Credentials".

## Scope

**In scope**

- `plugin/c2pa_check/hooks/all.php` with
  `HookC2pa_checkAllUploadfilesuccess($resource_ref)`.
- On every call: if the environment check (SPEC-001) is not operational, do
  nothing. Otherwise verify the stored original of the resource, read-only,
  with the bundled verifier and **no trust settings**, and store one row per
  resource, replacing any earlier row for it.
- A plugin table `c2pa_check_verification` (`dbstruct/`), one row per
  resource:

  | Column | Meaning |
  |---|---|
  | `resource` | resource ref (primary key) |
  | `status` | `trusted`, `valid`, `invalid`, `none` (supported format, no manifest), `unsupported` (format not recognised), `error` (the plugin could not finish) |
  | `has_manifest` | 0 or 1, as the verifier reports |
  | `format` | the verifier's format name |
  | `failure_codes` | JSON list of the verifier's failure codes, each with the JUMBF URI it concerns; no explanations |
  | `error` | for `error` only: a fixed reason key (`file_missing`, `file_unreadable`, `verifier_exception`) |
  | `file_sha256` | SHA-256 of the bytes verified |
  | `file_size` | size of the bytes verified |
  | `verifier_version` | `Verifier::VERSION` |
  | `verified_at` | time of verification |

- Mapping: `has_manifest` false and `format` `unknown` → `unsupported`;
  `has_manifest` false otherwise → `none`; `has_manifest` true →
  `trusted`/`valid`/`invalid` from the verifier's state.
- The upload never fails because of the plugin: every exception is caught
  inside the hook and stored as `error`.
- Tests: unit tests for the decision logic with the verifier, the file
  access and the database write injected; an integration test that uploads
  through the API and checks the table.

**Out of scope** (each needs its own spec before it may be built)

- Privacy findings in the file or the manifest (SPEC-003).
- Showing the result anywhere: view-page panel, search, report.
- Trust settings or trust lists (so `trusted` cannot occur yet).
- Verifying existing resources (offline job), alternative files, previews,
  files added by `staticsync` or any path that does not call `upload_file()`.
- Removing rows when a resource is deleted.
- Running the verification as an offline job; a size limit.
- Storing the verifier's full report, signer names, certificate subjects or
  any value from the manifest.

## Behavior

- **AC1 — Signed file**
  - Given the plugin is active and operational
  - When fixture `C-signed.jpg` is uploaded through the API
    (`create_resource`, `upload_multipart`)
  - Then the resource has one row with `status` `valid`, `has_manifest` 1,
    `format` `jpeg`, `failure_codes` holding exactly
    `signingCredential.untrusted`, `file_sha256` equal to the fixture's
    SHA-256, and `verifier_version` `0.12.1`.

- **AC2 — No manifest**
  - When fixture `A-plain.jpg` is uploaded
  - Then `status` is `none`, `has_manifest` 0, `failure_codes` an empty list.

- **AC3 — Altered file** *(error path: credentials broken)*
  - When a copy of `C-signed.jpg` with one XMP tag added is uploaded
  - Then `status` is `invalid` and `failure_codes` contains
    `assertion.dataHash.mismatch`.

- **AC4 — Damaged manifest** *(error path: malformed input)*
  - When a copy of `C-signed.jpg` with one byte changed inside the
    `c2pa.signature` box is uploaded
  - Then `status` is `invalid`, `failure_codes` contains
    `claimSignature.mismatch`, and the upload succeeds (resource exists,
    previews made).

- **AC5 — Unsupported format**
  - When a plain text file is uploaded
  - Then `status` is `unsupported`, `has_manifest` 0.

- **AC6 — File replaced**
  - Given resource R has a row for `C-signed.jpg`
  - When its file is replaced with `A-plain.jpg` (`replace_resource_file()`
    through the API, or `upload_multipart` on the same ref)
  - Then R still has exactly one row, now with `status` `none` and the
    SHA-256 of `A-plain.jpg`.

- **AC7 — Hook fires twice** (deferred processing)
  - Given `$upload_then_process = true` and `$offline_job_queue = true`
  - When a file is uploaded and the `upload_processing` job runs
  - Then the resource has exactly one row, matching the file.

- **AC8 — Plugin cannot finish** *(error path)*
  - Given the original file is missing or unreadable, or the verifier
    throws (unit test: injected)
  - When the hook runs
  - Then `upload_file()` still returns true, the row has `status` `error`
    and the matching `error` key, and nothing is written to the error log
    or shown on the page.

- **AC9 — Not operational** *(error path)*
  - Given the environment check is not operational (unit test: injected)
  - When the hook runs
  - Then no verifier file is loaded, no row is written or changed, and the
    upload succeeds.

- **AC10 — Read-only**
  - For AC1 to AC7: the stored original is byte-identical to the uploaded
    file, and the only table the plugin writes is
    `c2pa_check_verification`.
  - Extended by SPEC-001 amendment 2: the plugin also deletes its own
    rows when a resource is removed from the database.

- **AC11 — No personal data stored**
  - When fixture `D-signed-personal.jpg` is uploaded
  - Then no column of its row contains any of its fictitious values
    (`TEST-BODY-0001`, `TEST-LENS-0001`, `Test Person`, `52,24.0N`, `52.4`,
    `3,36.0E`, `3.6`) nor the signer's common name.

## References

- Specification: C2PA Technical Specification 2.4 §15 (status codes), as
  implemented by the verifier; no C2PA logic is written in this plugin.
- ResourceSpace: release 11.0 r30336; `include/image_processing.php`
  `upload_file()`; `include/general_functions.php` `hook()`;
  `include/plugin_functions.php` `register_plugin()`;
  `include/database_functions.php` `CheckDBStruct()`, `check_db_structs()`,
  `ps_query()`; `include/job_handlers/upload_processing.php`;
  `include/resource_functions.php` `replace_resource_file()`;
  `plugins/custom_filename/hooks/all.php`; `plugins/consentmanager/dbstruct/`.
- Verifier: tag `v0.12.1` (commit `7ae592d`), `Verifier\Verifier::verify()`,
  `VerificationReport` (`$result->state`, `$hasManifest`, `$format`,
  `toArray()['validation_results']`).
- Oracle: `bin/c2pa-verify` of the verifier and `c2patool` 0.29.0 on the
  same bytes (table above); the database row (`SELECT … FROM
  c2pa_check_verification`); `sha256sum` of the stored original in the
  container.
- Reasoned: that the hook fires twice with deferred processing is read from
  `upload_file()`; AC7 tests it.

## Design sketch

Illustrative only — not binding.

```
plugin/c2pa_check/
  dbstruct/table_c2pa_check_verification.txt
  hooks/all.php                 # thin: calls c2pa_check_verify_resource()
  include/verification.php      # decision logic, dependencies injected
```

```php
<?php
declare(strict_types=1);

function HookC2pa_checkAllUploadfilesuccess($resource_ref): void
{
    try {
        c2pa_check_verify_resource((int) $resource_ref /* , real dependencies */);
    } catch (Throwable) {
        // never break the upload; AC8
    }
}

/**
 * @param callable(): array{operational: bool, ...}          $environment
 * @param callable(int): (string|false)                      $originalPath  get_resource_path(..., true, '', false, $ext)
 * @param callable(resource): VerificationReport             $verify
 * @param callable(int, array<string, scalar|null>): void    $store         replace the row for this resource
 */
function c2pa_check_verify_resource(int $ref, callable $environment, callable $originalPath,
                                    callable $verify, callable $store): void;
```

```
resource,int(11),NO,PRI,,
status,varchar(20),NO,,,
has_manifest,tinyint(1),NO,,0,
format,varchar(50),YES,,,
failure_codes,text,YES,,,
error,varchar(50),YES,,,
file_sha256,char(64),YES,,,
file_size,bigint(20),YES,,,
verifier_version,varchar(20),YES,,,
verified_at,datetime,YES,,,
```

## Privacy

Reads the stored original of each uploaded resource; that is unavoidable
for verification. Stores only the verdict: status, format, failure codes and
JUMBF URIs (labels such as `self#jumbf=…/c2pa.assertions/stds.exif`, not
their content), a hash and size of the file, and times. No value from the
file or the manifest, no signer name, no certificate subject, no
explanation text (explanations can quote manifest content). Nothing is
logged.

## Open questions

- **Large files** (non-blocker): verification runs inside the upload
  request and reads the whole file. For very large video files this may be
  slow. An offline job (`job_queue_add()`) is possible but out of scope; is
  synchronous acceptable for version 1?
- **Rows of deleted resources** (non-blocker): they stay until a later spec
  handles deletion. They hold no personal data.
- **Trust settings** (non-blocker): without them nothing is `trusted`. A
  later spec adds settings on the setup page (which lists to trust is the
  administrator's decision; no list is bundled, like the verifier).

## Traceability

Filled when status becomes `implemented`. Every acceptance criterion maps to
at least one test; every source file maps back to this spec.

| Acceptance criterion | Test (file :: name / group) | Source (file/symbol) |
|---|---|---|
| AC1 | `tests/integration/verify-on-upload.sh` (AC1, AC10); `tests/unit/VerificationTest.php` :: `signedFileIsValidWithFileFacts`, `adapterReadsTheSignedFixture`; `tests/unit/UploadHookTest.php` :: `hookFunctionTakesTheParameterByItsName`, `writesOneRowWithReplaceAndTheOriginalPath` | `hooks/all.php` :: `HookC2pa_checkAllUploadfilesuccess()`; `include/upload_hook.php` :: `c2pa_check_upload_hook()`, `c2pa_check_original_path()`, `c2pa_check_store_row()`; `include/verification.php` :: `c2pa_check_verify_resource()`, `c2pa_check_status()`, `c2pa_check_verify_stream()`; `dbstruct/table_c2pa_check_verification.txt` |
| AC2 | `tests/integration/verify-on-upload.sh` (AC2); `tests/unit/VerificationTest.php` :: `ac2NoManifestIsNone`, `adapterReadsAFileWithoutManifest` | `include/verification.php` :: `c2pa_check_verify_resource()`, `c2pa_check_status()` |
| AC3 | `tests/integration/verify-on-upload.sh` (AC3); `tests/unit/VerificationTest.php` :: `trustedAndInvalidFollowTheVerifierState` | `c2pa_check_status()` |
| AC4 | `tests/integration/verify-on-upload.sh` (AC4); `tests/unit/VerificationTest.php` :: `adapterReadsADamagedSignature` | `c2pa_check_status()`, `c2pa_check_verify_stream()` |
| AC5 | `tests/integration/verify-on-upload.sh` (AC5); `tests/unit/VerificationTest.php` :: `ac5UnknownFormatIsUnsupported`, `adapterReadsAnUnknownFormat` | `c2pa_check_status()` |
| AC6 | `tests/integration/verify-on-upload.sh` (AC6) | `c2pa_check_store_row()` (`REPLACE INTO`); `c2pa_check_original_path()` (extension read from the resource row) |
| AC7 | `tests/integration/verify-on-upload.sh` (AC7) | `c2pa_check_store_row()` (`REPLACE INTO`) |
| AC8 | `tests/unit/VerificationTest.php` :: `ac8MissingFileIsStoredAsError`, `ac8NoPathIsStoredAsFileMissing`, `ac8UnreadableFileIsStoredAsError`, `ac8VerifierExceptionIsStoredAsErrorWithFileFacts`, `anUnexpectedVerifierStateIsAnError`; `tests/unit/UploadHookTest.php` :: `aDatabaseFailureNeverReachesTheUpload`, `exceptionModeIsRestoredWhenItWasUnset`, `aWarningIsCaughtAndShowsNothing`; `tests/integration/verify-on-upload.sh` (AC8: error log) | `c2pa_check_verify_resource()`; `c2pa_check_upload_hook()` |
| AC9 | `tests/unit/VerificationTest.php` :: `ac9NotOperationalDoesNothing`; `tests/unit/UploadHookTest.php` :: `ac9NotOperationalTouchesNothing` | `c2pa_check_verify_resource()`; `c2pa_check_environment()` (SPEC-001) |
| AC10 | `tests/integration/verify-on-upload.sh` (AC10, per upload); `tests/unit/UploadHookTest.php` :: `ac10ThePluginsOnlyDatabaseWriteIsItsOwnTable` | `c2pa_check_store_row()`; `c2pa_check_original_path()` (`generate` false) |
| AC11 | `tests/integration/verify-on-upload.sh` (AC11); `tests/unit/VerificationTest.php` :: `ac11RowOfThePersonalFixtureHoldsNoPersonalValues` | `c2pa_check_verify_stream()` (no explanations); `c2pa_check_verify_resource()` (no exception messages) |

Unit tests are in group `SPEC-002`. Source paths are below `plugin/c2pa_check/`.

Notes from implementation:

- `ps_query()` ends a failed query with `errorhandler()` and `exit()`
  (`include/database_functions.php`, end of `ps_query()`). The hook sets
  `$use_error_exception` while it runs, so `errorhandler()` throws instead
  and the hook catches it; the previous value is restored.
- The verifier is installed by Composer since SPEC-001 amendment 1; "bundled
  verifier" in the scope above means that installed copy.
- The integration test for AC7 changes `config.php` and waits 3 seconds:
  the image runs opcache with `revalidate_freq` 2, so Apache may serve the
  old configuration for up to 2 seconds.
- The integration test was written after the hook; it was seen red by
  running it with `hooks/all.php` removed (26 checks failed).

## Amendment 1 — trust lists

| Field    | Value                         |
|----------|-------------------------------|
| Status   | approved                      |
| Proposed | 2026-12-15                    |
| Approved | Maurice van Loon, 2026-12-15, with SPEC-035 |

Where this spec says "no trust settings" and that `trusted` cannot occur, SPEC-035
holds.

### Changes

- Scope and AC1: a file is checked with the trust lists that an administrator
  added on the setup page, and without when there are none. `trusted` occurs.
- The row gets `trust_lists` (with which lists it was checked) and
  `without_lists` (the verdict for who has none of them, where it can differ).
- With other lists, a resource with Content Credentials is checked again, once,
  by cron.

### Open questions

- None.
