# AI log

This project is built with Claude Code (Anthropic), driven and reviewed by
Maurice van Loon. Every contribution the assistant produces is logged here,
newest at the bottom, in the same commit as the work it describes. What is
*measured* (a command was run) is kept apart from what is *reasoned* (a
conclusion from reading). Decisions are Maurice's; the assistant proposes.

The assistant is not listed as an author in commit metadata; this log and the
README are where the disclosure lives.

## 2026-12-08 — Repository created

- Model: Claude Opus 5.5, Claude Code CLI
- Asked: find out whether a ResourceSpace plugin for Content Credentials or
  metadata privacy already exists, how ResourceSpace handles embedded
  metadata, and write a proposal for a new repository; then make it a git
  repository with a spec template and this log, to work spec-driven.
- Produced: `PROPOSAL.md`, `.gitignore`, `specs/TEMPLATE.md`, `AI-LOG.md`.
- Measured: read the ResourceSpace source (GitHub trunk, commit `8952685`,
  2026-12-08): `include/config.default.php` (ExifTool settings),
  `include/image_processing.php` (`upload_file()`, `extract_exif_comment()`,
  `create_previews()`), `include/resource_functions.php` (`stripMetadata()`,
  `write_metadata()`), `pages/download.php`; searched it for C2PA, JUMBF and
  Content Credentials (no hits). Read the official plugin list and knowledge
  base (no C2PA or metadata-privacy plugin).
- Reasoned: the four consequences in `PROPOSAL.md` section 3 (writing
  metadata breaks the credentials; stripping leaves the manifest and its
  personal data; previews carry no credentials; GPS is copied into the
  database). Not tested yet; the first step is to test them.
- Decided by Maurice: a separate repository; spec-driven; keep an AI log.

## 2026-12-08 — Development environment: ResourceSpace in Docker

- Model: Claude Opus 5.5, Claude Code CLI
- Asked: step 1 of `PROPOSAL.md` section 9, set up ResourceSpace locally in
  Docker; test against the current release (pinned) rather than trunk, and
  compare the code from section 3 between the two.
- Produced: `docker/` (Dockerfile, compose file, `db.env.example`,
  entrypoint, cron job and licence from the official image, README with
  instructions, measured versions and the release/trunk comparison);
  `.gitignore` entries for local secrets and the generated `config.php`.
- Measured: built and started the containers; completed the installer;
  `pages/check.php` reports ResourceSpace 11.0 r30336, PHP 8.3.6, MariaDB
  11.4.14, ExifTool 12.76, ImageMagick 6.9.12-98, all OK except scheduled
  tasks (never run, expected). Compared `upload_file()`,
  `extract_exif_comment()`, `create_previews()`, `stripMetadata()`,
  `write_metadata()`, `pages/download.php` and the config defaults between
  release 11.0 r30336 and trunk `8952685`: no difference in metadata
  handling; only line numbers and unrelated changes (BlurHash, caches,
  file streaming).
- Reasoned: the ExifTool version in the container (12.76) may decide whether
  the C2PA manifest survives "strip existing metadata"; measurements must
  therefore use the container's ExifTool and record its version.
- Decided by Maurice: test against release 11.0, pinned to an SVN revision.

## 2026-12-08 — Neutral test fixtures

- Model: Claude Opus 5.5, Claude Code CLI
- Asked: step 2 of `PROPOSAL.md` section 9, make neutral test files with and
  without Content Credentials, with GPS and serial numbers in EXIF and in the
  manifest; keep the test CA's private key out of the repository.
- Produced: `tests/fixtures/make-fixtures.sh`, four images (A plain, B EXIF
  only, C signed, D signed with EXIF in file and a `stds.exif` assertion),
  the public test certificates in `tests/fixtures/certs/`, and
  `tests/fixtures/README.md`.
- Measured: generated with ImageMagick 7.1.2-33, ExifTool 13.55, c2patool
  0.29.0 (c2pa-rs 0.92.0). `c2patool` reports `No claim found` for A and B and
  `Valid` with only `signingCredential.untrusted` for C and D; the
  provemark verifier v0.12.1 agrees for C and D and reports
  `has_manifest: false` for A and B, with `validation_state` `Invalid`.
  `exiftool -a -G1` shows the fictitious EXIF values in B and D and the
  `stds.exif` values inside the manifest of D.
- Reasoned: the plugin must read "no Content Credentials" from
  `has_manifest`, not from `validation_state`.
- Decided by Maurice: the test CA's private keys stay out of the repository
  and are generated anew on every run.

## 2026-12-08 — Measured: the four consequences

- Model: Claude Opus 5.5, Claude Code CLI
- Asked: step 3 of `PROPOSAL.md` section 9, test the four consequences in
  section 3 as a repeatable script; then also measure a download after an
  editor changes metadata; replace the installation's secret keys.
- Produced: `tests/measurements/consequences.sh`, `inspect.py`,
  `summarise.py`; `docker/install.sh` (scripted installer, `--reset`);
  `docs/measurements/2026-12-08-four-consequences.md`; corrections to
  `PROPOSAL.md` section 3 and open question 1; `docker/README.md` updated.
- Measured (release 11.0 r30336, ExifTool 12.76 in the container; inspection
  with c2patool 0.29.0, provemark verifier v0.12.1, ExifTool 13.55):
  consequences 2, 3 and 4 hold. Consequence 1 holds only when
  `$exiftool_write_option` is on, a mapped field is not flagged read-only and
  its value differs from the file; in a fresh install all 20 mapped fields
  are read-only, so with defaults downloads are byte-identical. With defaults
  `$exiftool_remove_existing` alone does nothing (the strip in
  `download.php` needs `$exiftool_write` off). When the strip runs, EXIF and
  GPS leave the file but the manifest with its `stds.exif` GPS and serial
  stays, and the credentials become invalid. Previews `thm`, `pre`, `col`
  carry no manifest; `scr`, `lpr`, `hpr` were not created for the small
  fixtures and are not measured. B and D's GPS is in `resource.geo_lat/long`.
- Reasoned: the plugin's download warning must combine three settings, the
  per-user preference and the per-field read-only flag.
- Incident: while debugging API signing the assistant printed the
  installation's `$scramble_key` and `$api_scramble_key` in the session
  (local test install, bound to 127.0.0.1, never committed). Replaced by a
  reset and a new install, which generated new keys.
- Decided by Maurice: measure as a rerunnable script; add the edited-metadata
  scenario; replace the keys.

## 2026-12-08 — SPEC-001 drafted: plugin skeleton

- Model: Claude Opus 5.5, Claude Code CLI
- Asked: step 4 of `PROPOSAL.md` section 9, the first spec: plugin skeleton.
- Produced: `specs/SPEC-001-plugin-skeleton.md`, status `draft`.
- Measured: read in release 11.0 r30336 how plugins are found, activated,
  deactivated and registered (`include/plugin_functions.php`), how hook
  function names are built (`hook()`), when `dbstruct/` is applied, and the
  layout of `plugins/consentmanager/`; confirmed `openssl` and `mbstring` in
  the container and that the Lucide icon `shield-check` ships with
  ResourceSpace. Read the verifier's `composer.json` (PHP `^8.3`,
  `ext-openssl`, `ext-mbstring`, no other dependencies) and its
  `Verifier::VERSION` constant (v0.12.1, commit `d9f46b5`).
- Reasoned: because the verifier uses typed class constants, loading it on
  PHP 8.2 is a fatal error, so the PHP version must be checked before any
  verifier file is loaded and the plugin must fail closed.
- Decided by Maurice: write SPEC-001 now; plugin name and licence are open.

## 2026-12-08 — SPEC-001 step 1: bundling the verifier

- Model: Claude Opus 5.5, Claude Code CLI
- Asked: implement SPEC-001 AC8, tests first.
- Produced: `tests/tools/bundle-verifier.test.sh`, `tools/bundle-verifier.sh`,
  and `plugin/c2pa_check/lib/c2pa-verifier/` (verifier v0.12.1: `src/`,
  `LICENSE`, `VERSION`; 117 files).
- Measured: the test failed before the script existed (5 of 9 checks; the
  four error-path checks passed only because the script was missing) and
  passed after (9 of 9). Mutation check: with the uncommitted-changes guard
  disabled, the two dirty-checkout checks fail. The bundled `src/` and
  `LICENSE` are identical to `git archive v0.12.1 src LICENSE` of the
  verifier.
- Correction: v0.12.1 is an annotated tag. Its commit is `7ae592d`;
  `d9f46b5`, named as the commit in the previous entry and in SPEC-001's
  references, is the tag object. `VERSION` records the commit.
- Decided by Maurice: go ahead with step 1.

## 2026-12-08 — SPEC-001 step 2: autoloader and environment check

- Model: Claude Opus 5.5, Claude Code CLI
- Asked: implement SPEC-001 AC5–AC7 (and the logic behind AC3), tests
  first; correct the verifier commit in SPEC-001's references.
- Produced: `plugin/c2pa_check/include/autoload.php`,
  `plugin/c2pa_check/include/environment.php`, `tests/unit/EnvironmentTest.php`
  with fixtures, `composer.json`/`composer.lock` (PHPUnit 12, development
  only, platform PHP 8.3.6), `phpunit.xml.dist`.
- Measured: all 9 tests errored before the code existed (missing file);
  after, 9 of 9 pass on PHP 8.5.12 (host) and PHP 8.3.6 (the ResourceSpace
  image, repository mounted read-only). Mutation checks: loading the
  verifier regardless of the PHP version makes the AC5 test fail; removing
  the location check makes the "loaded from elsewhere" test fail.
- Reasoned: checks return a `reason` key and a `value` instead of English
  text, so that every string the page shows can come from the language file
  (SPEC-001 scope).
- Decided by Maurice: correct the spec reference; go ahead with step 2.

## 2026-12-08 — Static analysis and linters

- Model: Claude Opus 5.5, Claude Code CLI
- Asked by Maurice: use PHPStan and linters as well; ShellCheck through
  Docker.
- Produced: `tools/check.sh` (`composer check`): `php -l` on PHP 8.3 in the
  ResourceSpace image, PHP_CodeSniffer with the ResourceSpace Standard
  (`phpcs.xml.dist`, taken from ResourceSpace trunk `8952685` with
  attribution), PHPStan 2.4 at level max (`phpstan.neon.dist`, with
  `tests/stubs/resourcespace.php` for `get_utility_path()`), ShellCheck 0.12
  (`koalaman/shellcheck:stable`), PHPUnit on host PHP and PHP 8.3, and the
  shell tests. PHPStan and PHP_CodeSniffer added as development
  dependencies.
- Measured: the first run found 12 PHPStan errors, 9 phpcs errors and 1
  warning, and 9 ShellCheck findings in code written earlier today; all
  fixed at the cause, no ignore rules or baseline. Changes in behaviour:
  none intended; `file_get_contents()` failure on `VERSION` is now handled
  explicitly, the verifier version is read through reflection and checked
  to be a string, the autoloader no longer keeps a registry (it is only
  registered when the verifier class is not loaded yet), `install.sh` stops
  when `admin.local` lacks a username or password. Test methods renamed to
  camelCase. After the fixes all checks pass.
- Reasoned: PHPStan at level max rather than ResourceSpace's level 1,
  because this is new code without a baseline. ResourceSpace's own phpcs
  standard, so the plugin matches the code base it runs in.
- Decided by Maurice: add these checks; ShellCheck through Docker.

## 2026-12-08 — SPEC-001 step 3: the plugin in ResourceSpace; SPEC-001 implemented

- Model: Claude Opus 5.5, Claude Code CLI
- Asked: implement SPEC-001 AC1–AC4 and AC9, tests first.
- Produced: `plugin/c2pa_check/c2pa_check.yaml`, `languages/en.php`,
  `include/setup_page.php`, `pages/setup.php`; `tests/unit/SetupPageTest.php`;
  `tests/lib/resourcespace.sh`, `tests/integration/plugin-lifecycle.sh`;
  plugin mount in `docker/docker-compose.yaml`; `tools/check.sh
  --integration`; RS function stubs for PHPStan; SPEC-001 Traceability and
  status `implemented`.
- Measured: the integration test failed before the plugin was mounted (15 of
  25 checks; the "nothing changed" checks passed trivially) and the unit
  test before `setup_page.php` existed (5 errors). After building, the
  integration test found a real bug: `get_utility_path()` returns an
  already shell-escaped command, which the environment check escaped a
  second time, so ExifTool was reported as not running. Fixed; then all 25
  integration checks, 14 unit tests (PHP 8.5 and 8.3), PHPStan level max,
  phpcs, ShellCheck and the shell tests pass. The test helper no longer
  uses `eval`.
- Reasoned: ResourceSpace's error handler shows warnings on the page rather
  than in the error log, so "no errors" is checked in both places.
- Decided by Maurice: go ahead with step 3.

## 2026-12-08 — SPEC-002 drafted: verify on upload

- Model: Claude Opus 5.5, Claude Code CLI
- Asked: draft SPEC-002, inspection on upload.
- Produced: `specs/SPEC-002-verify-on-upload.md`, status `draft`. Scoped to
  the verdict only; privacy findings proposed as SPEC-003.
- Measured: read in release 11.0 r30336 where `upload_file()` fires
  `uploadfilesuccess` (after storing the file and, unless deferred, after
  metadata extraction), that it fires twice with `$upload_then_process`,
  which paths call `upload_file()`, how `hook()` passes the parameter by
  name, the `dbstruct` CSV format and that plugin tables are created lazily
  by `check_db_structs()`. Ran the verifier CLI on fixture C, an altered
  copy, a copy with a damaged signature box, fixture A and a text file:
  `has_manifest` false with `format` `unknown` marks an unsupported format,
  which the verifier's `validation_state` (`Invalid`) does not show.
- Reasoned: store a plugin status (`valid`, `invalid`, `none`,
  `unsupported`, `error`) rather than the verifier's state alone; store no
  explanations, names or values, because explanations can quote manifest
  content.
- Decided by Maurice: draft SPEC-002.

## 2026-12-08 — SPEC-001 amendment 1 drafted: verifier as a Composer dependency

- Model: Claude Opus 5.5, Claude Code CLI
- Asked: can the verifier be a dependency rather than a copy, and does that
  work with ResourceSpace; then draft the amendment.
- Produced: "Amendment 1" section in `specs/SPEC-001-plugin-skeleton.md`,
  status `draft`.
- Measured: ResourceSpace 11.0 r30336 has its own Composer `vendor/` under
  SVN, loaded in `include/boot.php`, and no Composer step for plugins.
  `provemark/c2pa-verifier` is on Packagist (newest v0.12.1). In a scratch
  project, `composer install --no-dev` of 0.12.1 installs 738 files,
  7.8 MB; its `src/` is identical to the bundled copy; lock and
  `installed.json` record commit `7ae592d`; `"platform-check": false`
  prevents Composer's platform check file.
- Reasoned: option "dependency in the repository, shipped in the release
  package" over a copy (no 117 copied files in git, version and commit
  pinned by the lock) and over installing into ResourceSpace's own
  `vendor/` (changes core, conflicts with SVN, needs shell access).
- Decided by Maurice: SPEC-002 approved (privacy findings split off to
  SPEC-003); draft the amendment before building SPEC-002.

## 2026-12-08 — SPEC-001 amendment 1 implemented: verifier via Composer

- Model: Claude Opus 5.5, Claude Code CLI
- Asked: implement the approved amendment.
- Produced: `plugin/c2pa_check/composer.json` (exact `0.12.1`,
  `platform-check` false, platform PHP 8.3.6) and `composer.lock`;
  `vendor/` ignored. Removed the bundled copy in `lib/`,
  `tools/bundle-verifier.sh` and its test. The verifier check reads the
  version from `vendor/composer/installed.json` (data only) and loads
  `src/` with the plugin's own autoloader, as before. New
  `tests/unit/DependencyTest.php` (AC8); AC6 tests moved to the vendor
  layout, two added (installed.json without the package, not JSON).
  phpcs, PHPStan and `tools/check.sh` exclude `plugin/*/vendor`;
  `docker/README.md` documents `composer install --no-dev`.
- Measured: tests seen red first (9 of 21 failing against the old layout),
  then 21 green on PHP 8.5 and 8.3; all static checks and the integration
  test (25 checks, verifier 0.12.1 shown) pass. The source digest of
  `src/` (115 files) was computed from `git archive v0.12.1 src`; appending
  one line to an installed file makes the AC8 digest test fail.
- Reasoned: the digest lets the test check the installed source without a
  checkout of the verifier on the test machine.
- Decided by Maurice: amendment approved; implement it.

## 2026-12-08 — SPEC-002 step 1: table definition and decision logic

- Model: Claude Opus 5.5, Claude Code CLI
- Asked: first step of SPEC-002: the table and the decision logic with
  unit tests, without the hook.
- Produced: `plugin/c2pa_check/dbstruct/table_c2pa_check_verification.txt`;
  `plugin/c2pa_check/include/verification.php` with
  `c2pa_check_verify_resource()` (environment check, file lookup, verifier
  and database write injected), `c2pa_check_status()` (the mapping) and
  `c2pa_check_verify_stream()` (adapter: the real verifier's report reduced
  to format, manifest presence, state, and the active manifest's failure
  codes with URIs); `tests/unit/VerificationTest.php` (16 tests, group
  SPEC-002).
- Measured: all 16 tests seen red first (file missing; one earlier run
  failed on a helper named `run()`, which PHPUnit reserves), then green on
  PHP 8.5 and 8.3, with all static checks. Adapter tests run the real
  verifier on fixtures A and C, a text file and a copy of C with a flipped
  signature byte; the AC11 unit test runs it on fixture D and finds none of
  the fictitious values or the signer name in the row. Mutation checks:
  removing the not-operational guard, the `unsupported` mapping, or the
  `file_unreadable` key each makes a test fail.
- Reasoned: the file hash is computed from the same stream the verifier
  reads; exception messages are not stored because they can quote file
  content; an unknown verifier state is stored as `error`, not guessed.
- Decided by Maurice: approved this step.

## 2026-12-08 — SPEC-002 step 2: upload hook and integration test; SPEC-002 implemented

- Model: Claude Opus 5.5, Claude Code CLI
- Asked: second step of SPEC-002: the upload hook with an integration test.
- Produced: `plugin/c2pa_check/hooks/all.php`
  (`HookC2pa_checkAllUploadfilesuccess($resource_ref)`, loads the rest only
  when called); `plugin/c2pa_check/include/upload_hook.php`
  (`c2pa_check_upload_hook()`, `c2pa_check_original_path()`,
  `c2pa_check_store_row()`); `tests/unit/UploadHookTest.php` (7 tests) with
  fake ResourceSpace functions in `tests/unit/fixtures/resourcespace/`;
  signatures of `ps_query`, `ps_value` and `get_resource_path` added to the
  PHPStan stubs; `tests/integration/verify-on-upload.sh` (46 checks).
  SPEC-002 set to `implemented` with its traceability.
- Measured: read in release 11.0 r30336 that a failed `ps_query()` ends in
  `errorhandler()` and `exit()`, and that `errorhandler()` throws instead
  when `$use_error_exception` is true and stays silent for `@`. Unit tests
  seen red (file missing), then green; one red was the test's own fake
  environment not registering the autoloader, as the real check does.
  Integration test: first run 44 of 46 passed; AC7 failed because opcache
  (`revalidate_freq` 2) served the old `config.php`; with a 3-second wait
  all 46 pass. Run with `hooks/all.php` removed: 26 checks fail. Mutation
  checks on the wiring (exception mode, folder generation, the catch) each
  make a unit test fail. All static checks and both integration tests pass.
- Reasoned: the file extension is read from the resource row rather than
  the `get_resource_data()` cache, which can be stale after a replacement
  in the same request; `get_resource_path()` is called with `generate`
  false so the plugin creates no folders.
- Decided by Maurice: approved this step.
- Correction (same day): this entry first gave 52 integration checks; the
  script runs 46, counted from its output.

## 2026-12-08 — SPEC-004 drafted: panel on the resource page

- Model: Claude Opus 5.5, Claude Code CLI
- Asked: draft the panel that shows the stored verdict, before SPEC-003.
- Produced: `specs/SPEC-004-view-panel.md`, status `draft` (number 003 stays
  reserved for privacy findings).
- Measured: read in release 11.0 r30336 that `pages/view.php` line 1514
  calls `hook("custompanels")` below the resource display; that five
  bundled plugins use it with `RecordBox`/`RecordPanel` markup and return
  false; that `consentmanager` and `licensemanager` show nothing when the
  share key `$k` is set.
- Reasoned: the panel reads the stored row and never verifies; wording for
  `valid` says the file is unchanged since signing and that the signer is
  not checked, so it does not suggest the content is true.
- Decided by Maurice: draft the panel first.

## 2026-12-08 — SPEC-004 step 1: panel renderer and language strings

- Model: Claude Opus 5.5, Claude Code CLI
- Asked: first step of SPEC-004: the render function and the texts, with
  unit tests, without the hook.
- Produced: `plugin/c2pa_check/include/panel.php`
  (`c2pa_check_render_panel()`, `c2pa_check_failure_codes()`); the panel
  strings in `languages/en.php` (status sentences as approved, labels, six
  failure-code sentences); `tests/unit/PanelTest.php` (19 tests, group
  SPEC-004).
- Measured: all 19 tests seen red (file missing), then once more on a
  missing semicolon in the language file, then green on PHP 8.5 and 8.3
  with all static checks. Mutation checks: printing a failure code
  unescaped, showing the administrator details to everyone, and accepting
  unreadable failure codes each make a test fail.
- Reasoned: values are escaped with `htmlspecialchars()` (ENT_QUOTES,
  UTF-8), as ResourceSpace's `escape()` does, so the function needs no
  ResourceSpace; a row that cannot be read is shown as `error` rather than
  guessed; failure URIs are not shown, only codes.
- Decided by Maurice: SPEC-004 approved with the status sentences as
  drafted; approved this step.

## 2026-12-08 — SPEC-004 step 2: view hook and integration test; SPEC-004 implemented

- Model: Claude Opus 5.5, Claude Code CLI
- Asked: second step of SPEC-004: the hook on the resource page with an
  integration test.
- Produced: `plugin/c2pa_check/hooks/view.php`
  (`HookC2pa_checkViewCustompanels()`); `tests/unit/ViewHookTest.php`
  (7 tests); the fake ResourceSpace extended with SELECT results and
  `checkperm()`; `rs_set_plugin()` in `tests/lib/resourcespace.sh`;
  `tests/integration/view-panel.sh` (33 checks). SPEC-004 set to
  `implemented` with its traceability.
- Measured: `view.php` raises `resource.new_hit_count` on every view
  (`update_hitcount()`), so AC8 leaves that column out; a digest with it
  changes on one view, without it does not. A first share key had no user:
  `generate_resource_access_key()` reads the user from globals. Unit tests
  seen red (hook file missing), then green; the integration test failed 13
  checks with `hooks/view.php` removed and passes with it. A first mutation
  check did not apply (the sed pattern did not match) and was redone with
  an exact replacement: removing the share-link rule fails a unit test. All
  static checks and the three integration tests pass.
- Reasoned: on a failed query the hook prints nothing rather than a guess.
- Decided by Maurice: approved this step.

## 2026-12-08 — SPEC-003 drafted: personal data in file and Content Credentials

- Model: Claude Opus 5.5, Claude Code CLI
- Asked: draft SPEC-003.
- Produced: `specs/SPEC-003-privacy-findings.md`, status `draft`.
- Measured: `exiftool -j -G1 -a` (12.76, development image) on fixtures A
  to D: B and D carry GPS, body and lens serial and artist in `GPS`,
  `ExifIFD`, `IFD0`; ExifTool also decodes the manifest (`JUMBF`, `JSON`,
  `CBOR`, `Jpeg2000`), so those groups are left out of the file scan. The
  verifier's report of D lists assertion `stds.exif` with
  `exif:GPSLatitude`, `exif:GPSLongitude`, `exifEX:BodySerialNumber`.
  Tag names for XMP and IPTC groups confirmed with `exiftool -listw`
  (in XMP the body serial is `XMP-exifEX:SerialNumber`).
- Reasoned: store only categories, places and the plugin's own tag names,
  so no string from the file is stored; show to administrators only; the
  sentence about stripping rests on the earlier measurement that
  `stripMetadata()` keeps `stds.exif`.
- Decided by Maurice: draft SPEC-003.

## 2026-12-08 — SPEC-004 amendment 1 drafted: the panel's look

- Model: Claude Opus 5.5, Claude Code CLI
- Asked: make sure the panel looks right on the page.
- Produced: "Amendment 1" section in `specs/SPEC-004-view-panel.md`, status
  `draft`.
- Measured: looked at `pages/view.php?ref=65` in the browser (light theme):
  bare `<dl>` for administrator details, no visual difference between
  statuses, a gap below the failure list, no white card unlike the
  "Resource properties" block. Read in release 11.0 r30336 the `item`
  field markup and its CSS, that a plugin's `css/style.css` is loaded
  automatically, and that the Lucide font has shield icons. A preview of
  the proposal was made by changing the panel in the browser tab only
  (nothing on the server).
- Reasoned: reuse ResourceSpace's own field markup and classes; scope the
  plugin's CSS to its own classes; icons are decoration, the sentence
  carries the meaning.
- Decided by Maurice: asked for a good-looking panel; amendment awaits
  approval.

## 2026-12-08 — SPEC-004 amendment 1 implemented: the panel's look

- Model: Claude Opus 5.5, Claude Code CLI
- Asked: build the approved look of the panel.
- Produced: `plugin/c2pa_check/css/style.css`; new markup in
  `include/panel.php` (white card, shield icon per status, failure
  sentence before its code, details as ResourceSpace `item` fields);
  label "Verifier"; 10 new unit tests in `tests/unit/PanelTest.php`; four
  look checks in `tests/integration/view-panel.sh`.
- Measured: new tests seen red (10 failing, 26 existing passing), then
  green. One error found by the tests while refactoring: a helper closure
  named `$code` was overwritten by the loop variable `$code` of the
  failure list; renamed. All static checks and the three integration
  tests pass. Looked at `valid`, `invalid` and not-checked pages in the
  browser. An unscoped CSS rule makes the scope test fail.
- Decided by Maurice: amendment and SPEC-003 approved; approved this step.

## 2026-12-08 — SPEC-003 step 1: privacy table and finding logic

- Model: Claude Opus 5.5, Claude Code CLI
- Asked: first step of SPEC-003: the table and the logic that turns
  ExifTool output and the manifest report into findings, with unit tests.
- Produced: `plugin/c2pa_check/dbstruct/table_c2pa_check_privacy.txt`;
  `plugin/c2pa_check/include/privacy.php` (fixed rule lists,
  `c2pa_check_file_findings()`, `c2pa_check_manifest_findings()`,
  `c2pa_check_run_exiftool()`, `c2pa_check_scan_resource()` with its
  dependencies injected); `tests/unit/PrivacyTest.php` (23 tests, group
  SPEC-003), running the real ExifTool and verifier on the fixtures.
- Measured: all 23 seen red (file missing). One then failed on the test's
  own precondition: ExifTool names the decoded manifest key
  `JSON:ExifGPSLatitude` in 12.76 (image) and `JSON:Exif_GPSLatitude` in
  13.55 (host); the precondition now accepts both. Green on PHP 8.5 with
  ExifTool 13.55 and PHP 8.3 with 12.76, with all static checks. Mutation
  checks: counting blank values, dropping `--` before the path, and
  labelling ingredient manifests as active each fail a test; the `--`
  only by the test that reads the source, because the path is absolute
  and never starts with a dash.
- Reasoned: the stored ExifTool version is taken as text from the SPEC-001
  environment check, because ExifTool's JSON gives it as a number (13.10
  would become 13.1); an ExifTool failure stores `findings` NULL, so "not
  scanned" differs from "nothing found" (`[]`).
- Decided by Maurice: approved this step.

## 2026-12-08 — SPEC-003 step 2: privacy scan on upload

- Model: Claude Opus 5.5, Claude Code CLI
- Asked: second step of SPEC-003: wire the scan into the upload hook, with
  an integration test.
- Produced: `c2pa_check_verify_resource()` now returns the verifier summary
  when the file was verified (else null); `c2pa_check_verify_stream()`
  adds the manifest findings from the report it already has;
  `c2pa_check_upload_hook()` runs the environment check once, verifies,
  then scans, each part caught on its own; `c2pa_check_store_privacy_row()`
  and a shared `c2pa_check_replace_parts()`; fake `get_utility_path()`;
  unit tests for the hand-over and both writes;
  `tests/integration/privacy-on-upload.sh` (44 checks).
- Measured: new unit tests seen red (7 failing), then 108 green on PHP 8.5
  and 8.3. Integration test: 18 checks fail with `hooks/all.php` removed,
  all 44 pass with it. Mutation: also passing manifest findings when no
  manifest was read fails "AC1 manifest_scanned 0" (only the integration
  test covers this rule). PHPStan asked for exact types of the summary;
  added. All static checks and the four integration tests pass.
- Reasoned: SPEC-003 describes `manifest_scanned` as "1 when the
  verifier's report was available", but AC1 requires 0 for B, which has a
  report but no manifest. AC1 is followed: 1 means a manifest was read.
  Reported to Maurice; to be noted with the traceability.
- Decided by Maurice: approved this step.

## 2026-12-08 — SPEC-003 step 3: personal data in the panel; SPEC-003 implemented

- Model: Claude Opus 5.5, Claude Code CLI
- Asked: third step of SPEC-003: show the findings to administrators in
  the panel.
- Produced: `c2pa_check_render_privacy()` in `include/panel.php` and a
  fourth argument to `c2pa_check_render_panel()`; the view hook reads
  `c2pa_check_privacy` for administrators only; texts in
  `languages/en.php`; styles in `css/style.css`;
  `tests/unit/PanelPrivacyTest.php` (12 tests), two view-hook tests, AC9
  checks in `tests/integration/privacy-on-upload.sh` (now 59 checks);
  `rs_test_user_login()` in `tests/lib/resourcespace.sh`. SPEC-003 set to
  `implemented` with its traceability.
- Measured: new unit tests seen red (12 failing), then 122 green. AC9
  integration checks: 9 fail with `hooks/view.php` removed, all pass with
  it. In the browser the warning's text touched its border:
  ResourceSpace's `.RecordPanel p { padding: 0 }` outweighed the plugin's
  rule; fixed with a two-class selector. Mutation: showing the part to
  non-administrators fails a unit test. All static checks and the four
  integration tests pass.
- Reasoned: the panel shows categories and places, not the stored item
  names, which mean little to most administrators; labels for categories
  and three short sentences were added beyond the approved warning.
- Decided by Maurice: approved this step.

## 2026-12-08 — Review; SPEC-001 amendment 2 drafted

- Model: Claude Opus 5.5, Claude Code CLI
- Asked: review the plugin for ResourceSpace conventions and security;
  then draft an amendment for the first three findings.
- Produced: review findings (reported to Maurice); SPEC-001 amendment 2,
  status `draft`: prune the shipped verifier to `src/`, `LICENSE` and
  `composer.json`; delete the plugin's rows in
  `beforedeleteresourcefromdb`; `disable_group_select: 1`; AC11–AC14.
- Measured: every plugin file is reachable over HTTP; the verifier's
  `bin/fuzz.php` and `bin/graph-fuzz.php` are executed (HTTP 500, fatal
  error in the Apache log); `register_argc_argv` is `Off` in the image's
  Apache PHP; Apache has `AllowOverride None`, so a `.htaccess` would
  have no effect. ResourceSpace facts read at r30336 (delete flow,
  group activation in `include/boot.php`, `clip` plugin's delete hook).
- Reasoned: `bin/package-check.php` would run over HTTP where
  `register_argc_argv` is `On`; not tried, because it writes files.
  Pruning protects every web server, a `.htaccess` only some.
- Decided by Maurice: asked for the review and for this draft.

## 2026-12-08 — SPEC-001 amendment 2 approved

- Model: Claude Opus 5.5, Claude Code CLI
- Asked: record the approval; the prune script lives in the repository's
  `tools/`.
- Produced: amendment 2 set to `approved`, open question resolved; a
  pointer to the amendment under AC10 of SPEC-002 and SPEC-003.
- Decided by Maurice: approved amendment 2, prune script in `tools/`.

## 2026-12-08 — SPEC-001 amendment 2: AC12 revision drafted

- Model: Claude Opus 5.5, Claude Code CLI
- Asked: draft a revision of AC12 after the HTTP test showed it cannot be
  met as approved.
- Produced: "AC12, revised" in amendment 2, status `draft`.
- Measured: with the verifier pruned to `src/`, `LICENSE` and
  `composer.json`, 7 of 135 PHP files answer HTTP 500 when requested on
  their own: classes in `src/` whose parent class or interface is not
  loaded without an autoloader (fatal error at the declaration, one
  error-log line each). No verifier code runs.
- Reasoned: `src/` must ship and a `.htaccess` has no effect here, so the
  criterion accepts exactly that error, at that place, for `src/` only.
- Decided by Maurice: asked for this draft. Step 1 (prune script, tests)
  is built but not committed until the revision is decided.

## 2026-12-08 — SPEC-001 amendment 2 step 1: ship only the verifier's source

- Model: Claude Opus 5.5, Claude Code CLI
- Asked: record the approval of the revised AC12 and finish step 1
  (AC11, AC12).
- Produced: `tools/prune-vendor.php` (keeps `src/`, `LICENSE`,
  `composer.json` of `vendor/provemark/c2pa-verifier`; refuses any other
  directory, a link, or a package without `src/`; removes links without
  following them); `post-install-cmd` and `post-update-cmd` in
  `plugin/c2pa_check/composer.json`; `tests/unit/PruneVendorTest.php`
  (5 tests); two AC11 tests in `tests/unit/DependencyTest.php`;
  `tests/integration/plugin-http.sh` (AC12, revised). Revised AC12 set to
  `approved`.
- Measured: new unit tests seen red (5 failing; the two refusal tests
  passed only because the script did not exist yet), then 129 green.
  `composer install --no-dev` now leaves 1.1 MB instead of 7.8 MB;
  `composer.lock` unchanged. HTTP test before pruning: 10 failures
  (`bin/fuzz.php`, `bin/graph-fuzz.php`, 7 `src/` classes, error log);
  after pruning and with the revised AC12: all 135 files pass, 7 of them
  in the allowed way. Planted files (a `bin/` script with output, another
  fatal error in `src/`, a class-not-found off the declaration line) each
  fail the test. Mutation: removing the directory-name guard fails a
  refusal test. All static checks and the five integration tests pass.
- Decided by Maurice: approved the revised AC12 and this step.

## 2026-12-08 — SPEC-001 amendment 2 step 2: rows go with the resource

- Model: Claude Opus 5.5, Claude Code CLI
- Asked: second step of amendment 2 (AC13).
- Produced: `include/delete_hook.php` (`c2pa_check_delete_hook()`: deletes
  the resource's row from both plugin tables, each delete caught on its
  own, only for a positive integer reference);
  `HookC2pa_checkAllBeforedeleteresourcefromdb()` in `hooks/all.php`;
  `tests/unit/DeleteHookTest.php` (6 tests); the write guard in
  `tests/unit/UploadHookTest.php` now allows the two deletes, and only in
  `include/delete_hook.php`; `tests/integration/delete-resource.sh`.
- Measured: unit tests seen red (hook undefined), integration test red
  without the hook ("rows are gone after the final deletion"), then all
  green. A final deletion with the plugin deactivated changed `resource`,
  `resource_dimensions`, `resource_log` and `resource_node`; with the
  plugin active nothing else beyond the plugin's two tables. Table `user`
  first showed up as changed without any hook: `last_active` and
  `logged_in` change on any signed-in request, so the comparison leaves
  out those two columns. The table list (69 tables, 1007 characters) was
  close to MariaDB's default `group_concat_max_len` of 1024; raised for
  the test's queries. Mutations: leaving out the privacy delete, or
  accepting reference 0, each fail unit tests. All static checks and the
  six integration tests pass.
- Decided by Maurice: approved this step.

## 2026-12-08 — SPEC-001 amendment 2 step 3: active for all users or none; amendment implemented

- Model: Claude Opus 5.5, Claude Code CLI
- Asked: third step of amendment 2 (AC14), then the traceability.
- Produced: `disable_group_select: 1` in `c2pa_check.yaml`;
  `tests/unit/PluginYamlTest.php`; `tests/integration/group-activation.sh`
  (own uploader group with `c` and without `a`, a user in it, the plugin
  coupled to the administrators' group only). Amendment 2 set to
  `implemented`, AC11–AC14 in the traceability table, notes added.
- Measured: unit test and integration test seen red without the YAML
  line: no group-selection change, and the uploader's upload was neither
  verified nor scanned (the problem of the review, reproduced). A first
  run passed the upload checks without the change: the test changed
  `plugins.enabled_groups` by SQL without clearing ResourceSpace's
  `plugins` query cache; fixed by clearing it as the groups page does.
  `get_api_key()` lives in `include/api_functions.php`, which `boot.php`
  does not load. With the line, all green. All static checks and the seven
  integration tests pass.
- Decided by Maurice: approved this step.

## 2026-12-08 — SPEC-005 drafted: download and map warnings

- Model: Claude Opus 5.5, Claude Code CLI
- Asked: draft a spec for the two ResourceSpace-specific warnings of
  `PROPOSAL.md` section 4; asked mid-way how to prevent downloads from
  breaking the credentials.
- Produced: `specs/SPEC-005-download-and-map-warnings.md`, status `draft`
  (causes `strip`, `write_forced`, `write_optional`; map warning; AC1–AC10;
  advice per cause).
- Measured: in the development installation 20 fields have an ExifTool
  mapping, 0 are writable. Read at r30336 (release in Docker): the
  download conditions in `pages/download.php` and `write_metadata()`,
  `$force_exiftool_write_metadata` hiding the user preference and the
  collection check box, `stripMetadata()` not checking the extension,
  `extract_exif_comment()` skipping extensions in `$exiftool_no_process`.
- Reasoned: collection downloads follow the same rules (read, not
  measured); "can break" rather than "will break", because field values
  and the file's own metadata decide each download.
- Decided by Maurice: asked for this draft.

## 2026-12-08 — SPEC-005 draft revised: download causes on the setup page

- Model: Claude Opus 5.5, Claude Code CLI
- Asked: Maurice questioned warning per resource about something the
  plugin cannot change; asked to revise the draft as proposed.
- Produced: SPEC-005 (still `draft`): the download causes and advice move
  to the setup page, shown once for the installation; the resource page
  keeps the map warning (with advice) and, if Maurice agrees, one short
  line linking to the setup page; AC1–AC10 rewritten, AC5 checks the
  setup page's verdict against a real download.
- Reasoned: the causes are installation settings, so repeating them on
  every resource page is noise; the setup page is where they are fixed.
- Decided by Maurice: asked for this revision. Open: the short line.

## 2026-12-08 — SPEC-005 approved

- Model: Claude Opus 5.5, Claude Code CLI
- Asked: record the approval; the short line on the resource page is shown.
- Produced: SPEC-005 set to `approved`; the open question on the short line
  resolved; AC9 no longer conditional.
- Decided by Maurice: approved SPEC-005, with the short line.

## 2026-12-08 — SPEC-005 step 1: download causes on the setup page

- Model: Claude Opus 5.5, Claude Code CLI
- Asked: first step of SPEC-005 (AC1–AC6).
- Produced: `include/download_risk.php` (`c2pa_check_download_causes()`,
  pure; `c2pa_check_download_settings()`;
  `c2pa_check_writable_mapped_fields()`); `c2pa_check_render_downloads()`
  in `include/setup_page.php`; the section on `pages/setup.php`; strings in
  `languages/en.php`; styles; `tests/unit/DownloadRiskTest.php` (33
  tests); `tests/integration/download-warnings.sh`; a note on the
  integration tests and `c2patool` in `docker/README.md`.
- Measured: unit tests red (file missing), integration test red on every
  setup-page check (7) while its download checks already matched the
  spec: under defaults, "strip with writing forced off" and "write forced
  off" the downloaded original was byte-identical and Valid; under strip
  (M3), write optional (M8) and write forced on it was Invalid for the
  plugin's verifier and c2patool 0.29.0. After implementing, all green.
  Mutations (strip without writing removed; forced-off ignored) fail 3 and
  2 unit tests. A first mutation run gave errors instead of failures: my
  replacement script split on "|", which occurs in "||"; redone. All
  static checks and the eight integration tests pass. Setup page looked
  at in the browser.
- Decided by Maurice: approved this step.

## 2026-12-08 — SPEC-005 step 2: map warning on the resource page

- Model: Claude Opus 5.5, Claude Code CLI
- Asked: second step of SPEC-005 (AC7, AC8).
- Produced: for administrators the view hook reads `geo_lat`, `geo_long`
  and `file_extension` (own try, so a failure leaves the panel);
  `c2pa_check_render_panel()` and `c2pa_check_render_privacy()` take the
  resource row and show the map warning when SPEC-003 found a location in
  the file and both map fields are set; string in `languages/en.php`;
  fakes extended (resource rows, a query that throws for one table);
  unit tests in `PanelPrivacyTest` and `ViewHookTest`;
  `tests/integration/map-warning.sh`.
- Measured: unit tests red (7 errors, 2 failures) and integration test red
  (4 checks) before implementing, then all green. Two test corrections, no
  code fault: an existing view-hook test counted two queries (administrators
  now cause three), and the integration test looked for an apostrophe the
  panel rightly escapes. macOS bash 3.2 has no associative arrays; the test
  uses plain variables. Mutation: dropping the "location in the file"
  condition fails 2 unit tests. All static checks and the nine integration
  tests pass.
- Decided by Maurice: approved this step.

## 2026-12-08 — SPEC-006 drafted: scan of the existing library and a report

- Model: Claude Opus 5.5, Claude Code CLI
- Asked: draft a spec for a background scan of existing resources and a
  report for administrators (after Maurice asked what an administrator can
  do with the plugin and whether it will be used).
- Produced: `specs/SPEC-006-library-scan-and-report.md`, status `draft`:
  cron hook with a time budget reusing `c2pa_check_upload_hook()`; report
  page with summary, list and CSV; a line on the setup page; AC1–AC10.
  SPEC-005 step 3 (the short line) set aside at Maurice's choice.
- Measured: nothing run. Read at r30336 (release in Docker): `batch/cron.php`
  (`hook("cron")`, process lock, time limit), bundled `tesseract` plugin's
  cron hook, the offline job queue (`job_queue_add()`, plugin
  `job_handlers/`, `addtriggerablejob`, `job_trigger_permission_check()`),
  `$offline_job_queue` default `false`.
- Reasoned: cron rather than the offline queue, because it needs no extra
  setting; the time per resource, and so the budget, still to be measured.
- Decided by Maurice: asked for this draft.

## 2026-12-08 — SPEC-006 approved

- Model: Claude Opus 5.5, Claude Code CLI
- Asked: record the approval, with a fixed time budget of 300 seconds.
- Produced: SPEC-006 set to `approved`; the budget and the report's
  placement (setup page only) recorded as resolved.
- Decided by Maurice: approved SPEC-006 with 300 seconds.

## 2026-12-08 — SPEC-006 step 1: background scan from cron

- Model: Claude Opus 5.5, Claude Code CLI
- Asked: first step of SPEC-006 (AC1–AC4, AC10 for the scan).
- Produced: `include/library_scan.php` (`c2pa_check_scan_budget()`, 300 s
  unless the test-only constant `C2PA_CHECK_TEST_SCAN_BUDGET` is defined;
  `c2pa_check_scan_library()`, pure loop paging by ref with the budget
  checked before each resource; `c2pa_check_scan_candidates()`, one SELECT;
  `c2pa_check_cron_scan()`, environment check once, then
  `c2pa_check_upload_hook()` per resource); `HookC2pa_checkAllCron()` in
  `hooks/all.php`; `tests/unit/LibraryScanTest.php` (12 tests);
  `tests/integration/library-scan.sh`.
- Measured: in the container, per fixture (640×480) verification takes
  0.5–1.9 ms and ExifTool 34–38 ms (20 runs each), so about 40 ms per
  small file; larger files take longer (the hash grows with size). A cron
  run without plugin work took 0.2 s. Unit tests red (file missing),
  integration test red (9 checks), then all green. One test-fixture fault:
  the fake `ps_query()` returned privacy rows for any SQL naming
  `c2pa_check_privacy`, including this query's JOIN; it now matches on
  `FROM`. Mutations: no budget check inside the loop fails a unit test;
  dropping "missing a row" from the query fails "AC2 a checked resource is
  untouched" in the integration test. All static checks and the ten
  integration tests pass.
- Decided by Maurice: approved this step.

## 2026-12-08 — SPEC-001 amendment 3 drafted: AC12 for the plugin's own pages

- Model: Claude Opus 5.5, Claude Code CLI
- Asked: draft an amendment so that `pages/report.php` (SPEC-006) may
  redirect to the login page, as `pages/setup.php` does.
- Produced: amendment 3 in `specs/SPEC-001-plugin-skeleton.md`, status
  `draft`: AC12 names a fixed list of pages (`pages/setup.php`,
  `pages/report.php`).
- Measured: while building SPEC-006 step 2 (not yet committed),
  `tests/integration/plugin-http.sh` failed on `pages/report.php`
  (redirect to the login page instead of an empty HTTP 200).
- Reasoned: a fixed list rather than "anything under `pages/`", so a file
  that is not meant to be a page still fails the test.
- Decided by Maurice: asked for this draft.

## 2026-12-08 — SPEC-006 step 2: report and setup page line; SPEC-001 amendment 3 approved

- Model: Claude Opus 5.5, Claude Code CLI
- Asked: second step of SPEC-006 (AC5–AC10 for the report and AC9); after
  amendment 3 was approved, finish the step.
- Produced: `include/report.php` (pure: `c2pa_check_report_build()`,
  summary, list and CSV renderers); `include/report_data.php` (two
  SELECTs with the exception mode); `pages/report.php` (administrators
  only, HTML or `?format=csv`); `c2pa_check_render_scan_status()` in
  `include/setup_page.php` and its line on `pages/setup.php`; English
  strings; styles; a `getval()` stub for static analysis;
  `tests/unit/ReportTest.php` (13 tests); `tests/integration/report.sh`.
  `tests/integration/plugin-http.sh` now allows the login redirect for
  `pages/report.php` (SPEC-001 amendment 3, set to implemented). SPEC-006
  traceability filled, status `implemented`.
- Measured: unit tests red (file missing), integration test red (23
  checks), then green. Two faults in the test itself: its own counts read
  `'\N'` as a NULL marker (MariaDB turns it into `N`) and parsed findings
  from batch output that escapes backslashes (now `TO_BASE64`); its "no
  path" check matched the filestore URL in ResourceSpace's own page header
  (now searches the plugin's part only). Mutations: dropping the broken-row
  rule, the CSV formula guard or the permission check each fail a test;
  dropping the latitude check of the map rule passed at first, so a test
  was added that catches it. All static checks and the eleven integration
  tests pass.
- Reasoned: the report loads all checked rows at once; memory on very
  large libraries not measured.
- Decided by Maurice: approved amendment 3 and this step.

## 2026-12-08 — SPEC-005 step 3: the short line on the resource page; SPEC-005 implemented

- Model: Claude Opus 5.5, Claude Code CLI
- Asked: finish SPEC-005 (AC9 short line, AC10 checks).
- Produced: `c2pa_check_render_panel()` takes `$downloads` ('can-break',
  'unknown' or null) and `$setupUrl`, and shows one line with a link to the
  setup page for administrators when the verdict is trusted or valid;
  `c2pa_check_view_download_state()` in `hooks/view.php` works it out from
  the settings, the resource's extension and the writable field count
  (read only for that case); English strings; style. Fakes: `ps_value()`
  answers the field count and records those calls separately. Unit tests
  in `PanelPrivacyTest` and `ViewHookTest`; `download-warnings.sh` now
  checks the resource page of a valid and an invalid resource, as
  administrator and as user, in every configuration, and that the plugin's
  tables are unchanged. SPEC-005 traceability filled, status `implemented`.
- Measured: unit tests red (missing strings and behaviour), then green.
  Two faults in the new tests themselves: a "defaults" case that set three
  writable fields (that is a real cause), and an older test without a
  resource row expecting the field count. The integration checks were
  written after the code, so red was shown by mutation: a state function
  that always returns null fails exactly the four "can-break"/"unknown"
  checks (a first, cruder mutation broke the whole panel and proved
  nothing). Dropping the administrator condition fails two unit tests. All
  static checks and the eleven integration tests pass.
- Decided by Maurice: asked to finish this step.

## 2026-12-08 — SPEC-007 drafted: a time limit on every ExifTool run

- Model: Claude Opus 5.5, Claude Code CLI
- Asked: draft a spec for a time limit on ExifTool (open review item 4).
- Produced: `specs/SPEC-007-exiftool-timeout.md`, status `draft`: an own
  runner with `proc_open()` and a deadline; 30 s for reading metadata,
  10 s for the version check; new codes `exiftool_timeout` and reason
  `timed_out`; AC1–AC7.
- Measured: in the container, a string command started with `proc_open()`
  and stopped with `proc_terminate(…, 9)` leaves its child running
  (`/bin/sh` is dash); with an `exec` prefix or a list command it does not.
  Read at r30336: `run_command()` with `$timeout` (prefix `timeout`, or a
  `pcntl_fork` fallback; no exit status returned).
- Reasoned: an own runner because `run_command()` drops the exit status
  and cannot report a timeout; the limits are not yet measured on large
  files.
- Decided by Maurice: asked for this draft.

## 2026-12-08 — SPEC-007 approved

- Model: Claude Opus 5.5, Claude Code CLI
- Asked: record the approval: own runner, limits of 30 and 10 seconds.
- Produced: SPEC-007 set to `approved`; the three open questions recorded
  as resolved (Windows: no limit, as proposed).
- Decided by Maurice: approved SPEC-007 with the own runner and 30/10 s.

## 2026-12-08 — SPEC-007 step 1: running a command with a time limit

- Model: Claude Opus 5.5, Claude Code CLI
- Asked: first step of SPEC-007: the runner on its own (AC6, basis of AC2).
- Produced: `include/process.php` `c2pa_check_run_limited()`: `exec`
  prefix, `proc_open()` with stdin and stderr on `/dev/null`, non-blocking
  stdout read with `stream_select()` up to a deadline, exit status from
  `proc_get_status()`, signal 9 at the deadline; `exec()` without a limit
  on Windows (as decided). A limit below 1 second counts as 1.
  `tests/unit/ProcessTest.php` (9 tests). Not yet used by the plugin.
- Measured: unit tests red (file missing), then green on macOS (PHP 8.5).
  In the container (Linux, dash, PHP 8.3.6): timeout after 1.01 s with no
  process left, exit 3 reported, 1 MiB read in 0.01 s, a missing program
  gives exit 127, `exiftool -ver` gives 12.76. A fault in the first test
  draft: compound commands (`printf x; exit 3`) cannot be given as they
  are, because `exec` replaces the shell at the first part; the tests wrap
  them in `sh -c`, and the docblock says the command must be simple.
  Mutations: without the kill two tests fail. Without the `exec` prefix
  the unit tests still pass on macOS, whose `/bin/sh` (bash) already execs
  a single command; in the container the program is then left running
  (shown by a probe), and step 2's integration test will check that
  permanently. A blocking read also passes, because `stream_select()`
  already guards each read; the non-blocking mode is kept as a second
  guard.
- Decided by Maurice: approved this step.

## 2026-12-08 — SPEC-007 step 2: the time limit in use; SPEC-007 implemented

- Model: Claude Opus 5.5, Claude Code CLI
- Asked: second step of SPEC-007 (AC1–AC5, AC7).
- Produced: `c2pa_check_run_exiftool()` runs through
  `c2pa_check_run_limited()` (30 s) and returns `'timeout'`, stored as
  `exiftool_timeout`; `c2pa_check_exiftool_version()` (10 s) replaces the
  inline `exec()`, and a timeout fails the check with reason `timed_out`;
  `c2pa_check_exiftool_timeout()` / `c2pa_check_version_timeout()` with
  the test-only constants; English string. Unit tests in `PrivacyTest`
  and `EnvironmentTest`; `tests/integration/exiftool-timeout.sh` with a
  stand-in ExifTool in the container. SPEC-007 traceability filled,
  status `implemented`.
- Measured: unit tests red, then green. A fault in a test helper (its
  wrapper still declared `?array`, so `'timeout'` became a TypeError that
  the scan caught as `exiftool_failed`). The integration test's first
  path check was too broad (finding names contain `/`). With a 2-second
  limit: the upload of a hanging file answered well within 7 s, the setup
  page too, the cron scan checked the resources on both sides, and no
  stand-in process was left. Mutations on the integration test: ignoring
  the limit makes the upload take 60.37 s and fails three checks; without
  the `exec` prefix a stand-in process is left after each of the three
  cases. All static checks and the twelve integration tests pass.
- Reasoned: the spec's sentence about a reason line for privacy errors
  was inaccurate; nothing was built for it (noted in the spec).
- Decided by Maurice: approved this step.

## 2026-12-08 — Measurement: performance on large files and a large library (review item 5)

- Model: Claude Opus 5.5, Claude Code CLI
- Asked: measure first for review item 5, before any spec.
- Produced: `tests/measurements/performance.sh` (parts `files`, `scan`,
  `report`); `docs/measurements/2026-12-08-performance.md`. No plugin code
  changed. Large test images and the throw-away signer stayed outside the
  repository.
- Measured: synthetic JPEGs of 12–100 MP and a 24 MP PNG and TIFF (up to
  144 MB): verification of a signed file takes about as long as its
  SHA-256 (0.07–0.67 s) with 2–10 MiB peak memory; ExifTool about 40 ms
  whatever the size; the plugin adds about 0.15 s to the upload of an
  11 MB signed JPEG. One cron run checked 212 resources in 10.7 s. Report
  with about 100 000 resources: page 0.36 s, CSV 0.31 s, peak memory
  +80 MiB in a CLI run. Verifier v0.12.1 reports a c2patool-signed TIFF as
  `format: unknown`, so the plugin stores `unsupported`. Files over
  100 MB were refused by ResourceSpace's upload limit. The script first
  failed ShellCheck (unquoted option lists), and its fix needed a guard
  for empty arrays under macOS bash 3.2.
- Reasoned: about 6 000 small or 600 large resources per 300-second cron
  run; the report's memory (about 0.8–0.95 KiB per checked resource)
  reaches the 1 GiB `memory_limit` near one million resources.
- Decided by Maurice: asked for the measurement first.

## 2026-12-08 — Note for the verifier: TIFF is asked for

- Model: Claude Opus 5.5, Claude Code CLI
- Asked: write down the TIFF finding as a note for the verifier.
- Produced: `docs/upstream/verifier-tiff.md`: what was found (c2patool
  Valid, verifier v0.12.1 `format: unknown`), why it matters for museums
  and archives, what the verifier's own notes already say (step 203
  survey, step 262 decision that TIFF waits until asked), suggested
  acceptance points, and what the plugin does meanwhile. Kept in this
  repository, because the verifier repository has its own step process;
  nothing was written there.
- Measured: nothing new; read the verifier's notes `step-262` and
  `step-203`.
- Decided by Maurice: asked for this note.

## 2026-12-08 — README

- Model: Claude Opus 5.5, Claude Code CLI
- Asked: write the README.
- Produced: `README.md`: what the plugin does, requirements, installation
  from source, limitations, privacy, development, how it was made
  (disclosure), licence (not yet chosen). Documentation only.
- Measured: nothing run. Checked against the code and specs before
  writing: the verifier runs without trust settings
  (`include/verification.php`), so "trusted" does not occur; only
  originals are checked (SPEC-002 out of scope); Composer's prune step
  runs from the repository path; ResourceSpace loads a plugin's `en.php`
  and then the user's language file (`include/plugin_functions.php`
  `register_plugin_language()`).
- Decided by Maurice: asked for the README.

## 2026-12-08 — SPEC-008 drafted: Dutch language file

- Model: Claude Opus 5.5, Claude Code CLI
- Asked: the Dutch language file (with the README).
- Produced: `specs/SPEC-008-dutch-strings.md`, status `draft`, because a
  Dutch interface is new visible behaviour and needs an approved spec
  first: every key of `en.php`, placeholders and setting names kept,
  ResourceSpace's own Dutch terms; AC1–AC5.
- Measured: nothing run. Read at r30336: `register_plugin_language()`
  (English first, then the user's language), ResourceSpace's `nl.php`
  (`Bronnen`, `Collectie`, `Opties`, `Toestemming geweigerd.`).
- Decided by Maurice: asked for the language file.

## 2026-12-08 — SPEC-008 approved

- Model: Claude Opus 5.5, Claude Code CLI
- Asked: record the approval, with "Content Credentials" untranslated.
- Produced: SPEC-008 set to `approved`; "bron" for resource recorded as
  proposed.
- Decided by Maurice: approved SPEC-008 with "Content Credentials"
  untranslated.

## 2026-12-08 — The TIFF note brought up to date

- Model: Claude Opus 5.5, Claude Code CLI (in a session in the verifier repository)
- Asked: "werk de ResourceSpace-notitie bij", after TIFF was built in the verifier.
- Produced: `docs/upstream/verifier-tiff.md`: a correction (the second exclusion is the count field, not the value-offset field) and a section *Status in the verifier* with the acceptance points measured.
- Measured: a 24-megapixel uncompressed TIFF (144 MB, `magick -size 6000x4000 gradient:red-blue -depth 16 -compress none`), signed with c2patool 0.29.0 and a test signer, read with c2patool 0.29.0 and with the verifier's `bin/c2pa-verify` at `38ce063` (`/usr/bin/time -l`); the same file unsigned with the verifier.
- Reasoned: what the plugin has to do once the verifier releases TIFF support (lock file, re-check), unchanged from the note.
- Decided by Maurice: none in this repository.

## 2026-12-08 — SPEC-008 built: Dutch language file

- Model: Claude Opus 5.5, Claude Code CLI
- Asked: build SPEC-008; Maurice read the Dutch before the commit.
- Produced: `plugin/c2pa_check/languages/nl.php` (101 strings, the keys of
  `en.php`); `tests/unit/LanguageTest.php` (7 tests, group SPEC-008);
  `tests/integration/dutch-strings.sh`; README limitation now "English and
  Dutch"; SPEC-008 `implemented`, traceability filled.
- Measured: both tests seen red before the file existed (unit: file
  missing; integration: 16 failed), green after. One mutation (a setting
  name replaced by words) caught by `ac3SettingNamesAndValuesAreKept`.
  `tools/check.sh --integration` passed. In the integration test a
  `language` cookie passed next to curl's cookie jar was not sent; the
  `?language=` parameter, which `setLanguage()` reads first, is used.
- Reasoned: terms follow ResourceSpace's own Dutch (`bron`), "break" the
  Content Credentials is "ongeldig maken", "do not verify" is "kloppen
  niet"; every string the integration test checks differs from its
  English text, so "the other language is absent" is meaningful.
- Decided by Maurice: approved SPEC-008 with "Content Credentials"
  untranslated; agreed to commit the Dutch file as written.

## 2026-12-08 — SPEC-001 amendment 4 drafted: verifier 0.13.0

- Model: Claude Opus 5.5, Claude Code CLI
- Asked: update to the new verifier release (0.13.0, TIFF).
- Produced: SPEC-001 amendment 4, status `draft`: AC8 pins `0.13.0`
  (commit `3ac7caf`), version checks in tests read the lock, a signed
  test TIFF and AC15 (TIFF verified, and invalid after one changed byte);
  re-checking existing resources stays out of scope.
- Measured: `v0.13.0` tagged in the verifier and listed on Packagist; the
  plugin constructs the verifier without arguments and maps only format
  `unknown` to `unsupported`.
- Reasoned: AC8 names the exact version, so the update changes an
  approved criterion and needs an approved amendment, not only a lock
  file change (an earlier statement in the conversation that no spec was
  needed was wrong).
- Decided by Maurice: asked for the upgrade; the amendment awaits approval.

## 2026-12-08 — SPEC-001 amendment 4 approved

- Model: Claude Opus 5.5, Claude Code CLI
- Asked: record the approval and do the upgrade.
- Produced: amendment 4 set to `approved`.
- Decided by Maurice: approved amendment 4.

## 2026-12-08 — SPEC-001 amendment 4 built: verifier 0.13.0, TIFF

- Model: Claude Opus 5.5, Claude Code CLI
- Asked: do the upgrade after approving amendment 4.
- Produced: `composer.json` requires `0.13.0`, lock updated with
  `composer update` (prune step ran); `DependencyTest` pins v0.13.0,
  commit `3ac7caf`, digest of `src/` (117 files); version checks in five
  tests read the lock (`tests/unit/LockedVerifier.php`,
  `rs_locked_verifier_version()`); fixtures `E-signed.tif` and
  `E-signed-changed.tif` in `make-fixtures.sh` (all signed fixtures
  regenerated with a new test CA); `tests/integration/tiff-upload.sh`
  (AC15); `docs/measurements/2026-12-08-verifier-0.13.0.md`; README,
  fixture README, TIFF note and the earlier measurement brought up to
  date; amendment 4 `implemented`, traceability filled.
- Measured: red before the update: `DependencyTest` 3 failures,
  `tiff-upload.sh` 7 failed (format `unknown`); the JPEG upload test still
  passed with the regenerated fixtures. Green after; `tools/check.sh
  --integration` passed (14 integration tests). Both verifier versions on
  every fixture: only E and E-changed differ. c2patool 0.29.0 agrees on E
  (Valid) and E-changed (Invalid, `assertion.dataHash.mismatch`). 144 MB
  signed TIFF: 0.72 s, 4 MiB; JPEG and PNG unchanged. ResourceSpace's
  ImageMagick logs 12 warnings about tag 52545 for the two TIFF uploads.
- Reasoned: the log check in the TIFF test is limited to PHP entries,
  because the ImageMagick lines come from ResourceSpace's preview step, not
  from the plugin; TIFFs checked under 0.12.1 still need a re-check, which
  no spec covers.
- Decided by Maurice: approved amendment 4 and asked for the upgrade.

## 2026-12-08 — SPEC-009 drafted: re-check after a verifier update

- Model: Claude Opus 5.5, Claude Code CLI
- Asked: draft the spec for checking resources again.
- Produced: `specs/SPEC-009-recheck-after-verifier-update.md`, status
  `draft`: the cron scan also selects rows whose `verifier_version`
  differs from the installed version; error rows record the installed
  version; resources without a row first; a count on the setup page;
  AC1–AC7; three blocking open questions (which rows, order, error rows).
- Measured: nothing run. Read in the code: `c2pa_check_verify_resource()`
  stores `verifier_version` NULL on error rows, so a selection on "version
  differs" alone would pick them on every run; the environment check
  already holds the installed version.
- Reasoned: cost from the earlier measurement (about 20 resources a
  second, about 6,000 per 300-second run).
- Decided by Maurice: asked for the draft.

## 2026-12-08 — SPEC-009 approved

- Model: Claude Opus 5.5, Claude Code CLI
- Asked: record the approval with the three proposals.
- Produced: SPEC-009 set to `approved`; the three blocking open questions
  resolved as proposed (every row with another version; resources without
  a row first; error rows record the installed version).
- Decided by Maurice: approved SPEC-009 with the three proposals.

## 2026-12-08 — SPEC-009 step 1: re-check by cron

- Model: Claude Opus 5.5, Claude Code CLI
- Asked: build step 1 of SPEC-009 (AC1–AC5, AC7).
- Produced: `include/verification.php`: error rows record the installed
  verifier version (`c2pa_check_installed_verifier_version()`, from the
  environment check); `include/library_scan.php`: a second selection
  (`c2pa_check_scan_outdated()`), a shared query
  (`c2pa_check_scan_select()`), `c2pa_check_scan_in_order()` with one
  budget over both selections, the cron entry wired to it and doing
  nothing without an installed version; `tests/unit/RecheckTest.php` (16
  tests, group SPEC-009); `tests/integration/recheck.sh`; README
  limitation; SPEC-009 traceability for step 1.
- Measured: red first: 15 of 16 unit tests (the one green test checks
  behaviour that already held: a result row takes the verifier's
  version), 5 integration checks. Green after; `tools/check.sh
  --integration` passed (15 integration tests). Two mutations caught:
  dropping `IS NULL OR` from the selection, and swapping the order of the
  two selections. The development database held about 1,000 rows from
  v0.12.1; the integration test's first cron run re-checks them.
- Reasoned: the version on error rows comes from the environment check,
  not from `Verifier::VERSION`, so no verifier file is loaded for a
  missing file; the check already compares the two (SPEC-001 AC6).
- Decided by Maurice: agreed to step 1.

## 2026-12-08 — SPEC-009 step 2: the setup page line; SPEC-009 implemented

- Model: Claude Opus 5.5, Claude Code CLI
- Asked: build step 2 of SPEC-009 (AC6).
- Produced: `c2pa_check_scan_outdated_count()` and a shared query runner
  `c2pa_check_scan_query()` in `include/library_scan.php`; a line
  (`data-c2pa-outdated`) in `c2pa_check_render_scan_status()`; the count
  on `pages/setup.php`; two strings in `en.php` and `nl.php`; 6 tests in
  `tests/unit/RecheckTest.php`; two checks in
  `tests/integration/recheck.sh`; README; SPEC-009 `implemented`,
  traceability complete.
- Measured: red first: 4 of 6 unit tests and the setup-page check (the
  other two assert the absence of a line that did not exist yet). Green
  after; `tools/check.sh --integration` passed. The mutation "a line for
  0 too" was caught by `ac6WithoutOutdatedResourcesThereIsNoLine`.
- Reasoned: without an installed version the page shows no line, since
  nothing would be checked again; the report is unchanged (out of scope).
- Decided by Maurice: agreed to step 2.

## 2026-12-08 — SPEC-010 drafted: report memory

- Model: Claude Opus 5.5, Claude Code CLI
- Asked: a spec for the report's memory.
- Produced: `specs/SPEC-010-report-memory.md`, status `draft`: rows read
  in pages of 1 000 by `ref`, the builder keeps counts, the total and the
  first 1 000 listed, the CSV written per row into `php://temp` and sent
  when complete; the same output as SPEC-006 (byte-identical, AC1);
  memory measured at 10 000, 100 000 and 300 000; three blocking open
  questions (page size, memory criterion, CSV through a temporary file).
- Measured: nothing run. Read: `ps_query()` returns the whole result as
  an array (r30336, `include/database_functions.php` line 394); the
  earlier measurement (+80 MiB at 100 930 resources, +62 MiB of it the
  query result).
- Reasoned: at about one million checked resources the page reaches a
  `memory_limit` of 1 GiB; the list grows with the library too.
- Decided by Maurice: asked for the spec.

## 2026-12-08 — SPEC-010 approved

- Model: Claude Opus 5.5, Claude Code CLI
- Asked: record the approval with the three proposals.
- Produced: SPEC-010 set to `approved`; open questions resolved as
  proposed (pages of 1 000; less than 16 MiB difference between 10 000 and
  300 000; the CSV through `php://temp`, sent when complete).
- Decided by Maurice: approved SPEC-010 with the three proposals.

## 2026-12-08 — SPEC-010 step 1: the report in pages

- Model: Claude Opus 5.5, Claude Code CLI
- Asked: build step 1 of SPEC-010 (AC1, AC3–AC6).
- Produced: `c2pa_check_report_rows_page()` (`include/report_data.php`);
  in `include/report.php` the builder keeps the first `$keep` listed and
  counts all (`listed`), passes each listed resource to `$onListed`;
  `c2pa_check_report_stream()` reads pages after the highest ref and fails
  as a whole; the CSV split into header and line functions, written page by
  page by `c2pa_check_report_csv_write()`; `pages/report.php` reads in pages
  of 1 000 and sends the CSV from `php://temp` only when complete, else the
  header line; `tests/unit/ReportPagingTest.php` (10 tests, group
  SPEC-010); SPEC-010 traceability for step 1.
- Measured: red first: 9 of 10 tests (the green one checks that the list
  counts as before without a total). Green after; `tools/check.sh
  --integration` passed, with `report.sh` unchanged over 1 521 checked
  resources (more than one page). Mutations: keeping the whole list is
  caught; without the guard for a page without usable refs the test never
  ends.
- Reasoned: the oracle for AC1 is SPEC-006's own functions on all rows at
  once, so equality is byte for byte, not by re-implementing the report.
- Decided by Maurice: agreed to step 1.

## 2026-12-08 — SPEC-010 step 2: report memory measured; SPEC-010 implemented

- Model: Claude Opus 5.5, Claude Code CLI
- Asked: run step 2 of SPEC-010 (AC2).
- Produced: `tests/measurements/performance.sh report` at about 10 000,
  100 000 and 300 000 checked resources, findings of real length, three
  CLI runs per size (SPEC-006 single query, SPEC-010 page, SPEC-010 CSV);
  `docs/measurements/2026-12-08-report-memory.md`; pointer in the earlier
  measurement; the README limitation on report memory removed; SPEC-010
  `implemented`, traceability complete.
- Measured: page +2.7 MiB at every size; CSV +1.4, +2.2, +3.3 MiB; the
  single query +8.4, +74.1, +223.3 MiB. Report page over HTTP 0.06,
  0.32, 1.00 s (0.36 s at 100 000 before). A first run without resetting
  the peak after `boot.php` showed +0.0 MiB and was discarded. Synthetic
  rows removed afterwards (0 left).
- Reasoned: memory no longer depends on the library; time grows about
  linearly (about 3.3 s per million checked resources for the page).
- Decided by Maurice: agreed to step 2.

## 2026-12-08 — SPEC-011 drafted: re-check after an ExifTool update

- Model: Claude Opus 5.5, Claude Code CLI
- Asked: a spec for checking again after an ExifTool update.
- Produced: `specs/SPEC-011-recheck-after-exiftool-update.md`, status
  `draft`: a third cron selection on `exiftool_version`; only the privacy
  row is read again, keeping the stored manifest findings, the whole check
  when nothing can be taken over; a setup page line; AC1–AC7; three
  blocking open questions (privacy row only, every version, order).
- Measured: the plugin's file findings (`c2pa_check_file_findings()` on
  `exiftool -j -G1 -a`) for every fixture A–E are identical under ExifTool
  12.76 (container) and 13.55 (host). Read: every privacy row, error rows
  included, already records the ExifTool version.
- Reasoned: an ExifTool update cannot change the verdict or the manifest
  findings, and re-verifying costs as long as hashing each file; many
  re-reads will find nothing new, which is stated as an alternative (not
  building it).
- Decided by Maurice: asked for the spec.

## 2026-12-08 — SPEC-011 approved

- Model: Claude Opus 5.5, Claude Code CLI
- Asked: record the approval with the three proposals.
- Produced: SPEC-011 set to `approved`; open questions resolved as
  proposed (privacy row only; every version difference; last in order).
- Decided by Maurice: approved SPEC-011 with the three proposals.

## 2026-12-08 — SPEC-011 step 1: re-read after an ExifTool update

- Model: Claude Opus 5.5, Claude Code CLI
- Asked: build step 1 of SPEC-011 (AC1–AC5, AC7).
- Produced: in `include/privacy.php` `c2pa_check_installed_exiftool_version()`,
  `c2pa_check_stored_manifest_findings()`, `c2pa_check_rescan_file()`; in
  `include/upload_hook.php` `c2pa_check_rescan_resource()` (falls back to
  the whole check); in `include/library_scan.php` a third selection
  `c2pa_check_scan_exiftool_outdated()`, a check per selection in
  `c2pa_check_scan_in_order()`, the cron entry with three selections;
  `tests/unit/ExiftoolRecheckTest.php` (11 tests, group SPEC-011);
  `tests/integration/recheck-exiftool.sh`; README; SPEC-011 traceability
  for step 1.
- Measured: red first: 9 of 11 unit tests (the two green ones check
  behaviour that already held: one budget over several selections, and two
  selections without an ExifTool version), 4 integration checks. Green
  after; `tools/check.sh --integration` passed (17 integration tests). Two
  mutations caught (manifest findings taken over when none were scanned;
  the whole check in place of the re-read).
- Reasoned: any malformed stored entry makes the row unusable, so a
  partial take-over never hides a finding; the whole check then rebuilds
  it.
- Decided by Maurice: agreed to step 1.

## 2026-12-08 — SPEC-011 step 2: the setup page line; SPEC-011 implemented

- Model: Claude Opus 5.5, Claude Code CLI
- Asked: build step 2 of SPEC-011 (AC6).
- Produced: `c2pa_check_scan_exiftool_outdated_count()` and a shared
  `c2pa_check_scan_count()`; a second line (`data-c2pa-exiftool-outdated`)
  in `c2pa_check_render_scan_status()`, both lines through one renderer;
  the count on `pages/setup.php`; two strings in `en.php` and `nl.php`; 5
  unit tests; two integration checks; README; SPEC-011 `implemented`.
- Measured: red first: 4 of 5 unit tests (the escaping test passed, as
  there was no line yet) and the setup-page check. Green after;
  `tools/check.sh --integration` passed. The mutation "a line for 0 too"
  was caught by three tests (both lines).
- Decided by Maurice: agreed to step 2.

## 2026-12-08 — A clean installation by the README

- Model: Claude Opus 5.5, Claude Code CLI
- Asked: do a clean installation following the README.
- Produced: `docs/measurements/2026-12-08-clean-install.md`. No code or
  spec changed.
- Measured: in a fresh ResourceSpace 11.0 r30336 (separate Compose
  project, no plugin mount), the README's steps from `git clone` to the
  setup page all worked; uploads of A–E gave the expected verdicts and
  findings; two resources uploaded before activation were checked by one
  run of the image's daily cron job; panel, report, CSV and Dutch page as
  intended; no PHP entry in the error log. Findings: a broken Composer
  proxy `vendor/bin/c2pa-verify` is shipped (served as text, not run);
  `composer.json`, `composer.lock` and `installed.json` are readable over
  HTTP, as plugin `.yaml` files are; default ResourceSpace copied GPS to
  the map position for 3 of 8 resources.
- Reasoned: the broken proxy is dead weight, not a hole; removing it needs
  an amendment to SPEC-001 AC11 (the prune step).
- Decided by Maurice: asked for the clean installation.

## 2026-12-08 — SPEC-001 amendment 5 drafted: no Composer bin proxy

- Model: Claude Opus 5.5, Claude Code CLI
- Asked: draft the amendment for the broken proxy found in the clean
  installation.
- Produced: SPEC-001 amendment 5, status `draft`: the prune step also
  removes `vendor/bin/`; AC11 revised (no `vendor/bin/`, idempotent, a
  link removed without following it).
- Measured: nothing new; the finding is in
  `docs/measurements/2026-12-08-clean-install.md`. Read: the installed
  `installed.json` lists the verifier's `bin`, which is why Composer
  writes the proxy.
- Reasoned: Composer has no setting that suppresses proxies for a
  dependency's `bin`; the plugin has one dependency, so removing
  `vendor/bin/` touches nothing else.
- Decided by Maurice: asked for the draft.

## 2026-12-08 — SPEC-001 amendment 5 approved

- Model: Claude Opus 5.5, Claude Code CLI
- Asked: record the approval and build it.
- Produced: amendment 5 set to `approved`.
- Decided by Maurice: approved amendment 5.

## 2026-12-08 — SPEC-001 amendment 5 built: no Composer bin proxy

- Model: Claude Opus 5.5, Claude Code CLI
- Asked: build amendment 5.
- Produced: `tools/prune-vendor.php` also removes `vendor/bin/` (a link
  removed, never followed) and says so; 3 new tests in
  `tests/unit/PruneVendorTest.php`, the idempotence test over the whole
  plugin tree; `ac11NoComposerBinProxyIsInstalled` in
  `tests/unit/DependencyTest.php`; amendment 5 `implemented`, traceability
  filled.
- Measured: red first: 3 of 4 prune tests and the installed-tree test; the
  fourth held already. Green after a fresh `composer install` ("removed
  vendor/bin"); `tools/check.sh --integration` passed;
  `vendor/bin/c2pa-verify` now answers 404 over HTTP.
- Decided by Maurice: approved amendment 5 and asked to build it.

## 2026-12-08 — Licence: MIT

- Model: Claude Opus 5.5, Claude Code CLI
- Asked: advice on the licence, then apply the choice.
- Produced: `LICENSE` (MIT) at the repository root and in
  `plugin/c2pa_check/`; `"license": "MIT"` in both `composer.json` files
  (was `proprietary`); the README's licence section. `docker/` keeps its
  BSD 3-Clause licence from the upstream image.
- Measured: `composer validate` passes for both; the plugin's `LICENSE`
  is served as text like the verifier's.
- Reasoned: the same licence as the bundled verifier, as permissive as
  ResourceSpace's own, so installing needs no extra legal review;
  trade-off: others may reuse it without giving back. Not legal advice.
- Decided by Maurice: MIT.

## 2026-12-08 — SPEC-012 drafted: release archive

- Model: Claude Opus 5.5, Claude Code CLI
- Asked: draft the spec for the release package.
- Produced: `specs/SPEC-012-release-archive.md`, status `draft`: a
  reproducible `c2pa_check-<version>.zip` with checksum, built from a git
  tag by `tools/build-release.sh`, verifier included and pruned; nothing
  published.
- Measured: in ResourceSpace 11.0 r30336 the Plugins page has no upload
  and no file handles `.rsp`; plugins are listed from `plugins/` and
  `$storagedir/plugins/`. The public GitHub mirror's history starts in
  January 2026, so when the upload was removed could not be read there.
- Reasoned: the `.rsp` package of `PROPOSAL.md` section 6 has nothing to
  open it in 11.0, so the spec proposes an archive to unpack into
  `plugins/`; the plugin must be in `plugins/`, because its pages include
  ResourceSpace by a relative path and ResourceSpace loads plugin language
  files from `plugins/` only.
- Decided by Maurice: asked for the draft.

## 2026-12-08 — SPEC-012 approved

- Model: Claude Opus 5.5, Claude Code CLI
- Asked: record the approval.
- Produced: SPEC-012 set to `approved`; the three open questions marked
  resolved.
- Decided by Maurice: approved SPEC-012 with the three proposals: `.zip`
  only; `composer.json` and `composer.lock` kept in the archive; the first
  archive is version 0.1 from a tag `v0.1`, created only on his word.

## 2026-12-08 — SPEC-012 step 1: the build script

- Model: Claude Opus 5.5, Claude Code CLI
- Asked: build step 1 of SPEC-012 (AC2–AC6).
- Produced: `tools/build-release.sh`; `tests/tools/build-release.test.sh`
  (run by `tools/check.sh` with the other shell tests); SPEC-012
  traceability for AC2–AC6.
- Measured: red first (15 checks failed without the script). Then green,
  33 checks. Eight mutations; one ("no fixed file modes") survived until
  the second build ran under umask 002. A build of the current plugin
  gives 156 entries, 357.5 KiB. `tools/check.sh` passed.
- Reasoned: rounding the commit time to an even second, because zip
  stores times in steps of two seconds.
- Decided by Maurice: akkoord on step 1.

## 2026-12-09 — SPEC-012 step 2: install the archive in a fresh ResourceSpace

- Model: Claude Opus 5.5, Claude Code CLI
- Asked: build step 2 of SPEC-012 (AC1, README), with its own option
  `--release`.
- Produced: `tests/release/install-archive.sh`; `tools/check.sh --release`
  (options parsed together; an unknown option exits 2); README sections
  "Installation from a release archive" and a line under Development;
  SPEC-012 `implemented`, traceability complete.
- Measured: red first with an archive without `vendor/` (3 checks
  failed: not operational, no verifier version, no rows for D). Green with
  the real archive: operational, verifier 0.13.0, D's stored rows equal to
  those in the development installation, no PHP line in the error log;
  about 20 seconds; no container or volume left.
- Decided by Maurice: akkoord on step 2, with `--release`.

## 2026-12-09 — Plan: the plugin on signed files from real writers

- Model: Claude Opus 5.5, Claude Code CLI
- Asked: a measurement plan for real files with Content Credentials,
  outside the repository.
- Produced: `docs/measurements/2026-12-09-real-world-files-plan.md`.
  Nothing run yet.
- Measured: read only. The verifier at `v0.13.0` holds 34 real-world files
  (`tests/Fixtures/writers/` 8, `public-testfiles/` 26; 31.4 MiB) with
  origin and licence documented, and `c2patool` 0.29.0 JSON for 31 of
  them.
- Reasoned: using the verifier's corpus means no new downloads and no
  third-party files in this repository; differences are classified
  (plugin fault, rule gap, expected divergence, oracle limit) and only
  categories and tag names are recorded, never values.
- Decided by Maurice: asked for the plan.

## 2026-12-09 — Measured: the plugin on signed files from real writers

- Model: Claude Opus 5.5, Claude Code CLI
- Asked: run the measurement plan.
- Produced: `docs/measurements/2026-12-09-real-world-files.md`; the plan
  marked as run. No code or spec changed.
- Measured: 34 files of the verifier's corpus at `v0.13.0`, uploaded into
  a fresh ResourceSpace with the plugin from the release archive. 29 of 34
  verdicts equal `c2patool` 0.29.0. File findings equal the listed tags
  ExifTool shows in all 34 files. Lightroom, Amazon and Microsoft are
  `invalid` with `signingCredential.expired` where `c2patool` says `Valid`;
  the Pixel 10 file fails the same way in both. GPS in the credentials of
  three Truepic files is missed (key prefix `EXIF:`); copyright and credit
  names and `cawg.metadata` are not on the rules. Upload 0.25–0.82 s; no
  PHP line in the log. Corpus and installation removed afterwards.
- Reasoned: the expired cases are the verifier's documented behaviour
  without trust settings for time-stamp authorities; the plugin's texts
  ("changed after signing, or damaged"; "not valid at the time of
  signing") are then wrong for those files.
- Decided by Maurice: asked for the measurement.

## 2026-12-09 — SPEC-013 drafted: a verdict for an expired signer certificate

- Model: Claude Opus 5.5, Claude Code CLI
- Asked: draft a spec for finding 1 of the real-world measurement, with
  proposal (b): its own verdict instead of "changed or damaged".
- Produced: `specs/SPEC-013-expired-certificate-verdict.md`, status
  `draft`: verdict `expired` when the only failures are
  `signingCredential.expired` (and `untrusted`); columns
  `timestamp_status` and `signed_at`; true texts; a one-time re-check of
  older rows.
- Measured: the verifier 0.13.0's codes for Lightroom, Pixel 10, Amazon,
  Bing (expired, untrusted; `timeStamp.validated`, `timeStamp.untrusted`)
  and Nikon (expired, untrusted, no time-stamp). Probe: `c2patool` 0.29.0
  refuses an already expired certificate but signs with one valid for one
  minute; after that minute verifier and `c2patool` both give `Invalid`
  with expired and untrusted, as for Nikon. Probe files only in the
  scratch directory.
- Reasoned: the content hash matches and the signature verifies in these
  cases, so "changed after signing, or damaged" is not true; the old text
  for `signingCredential.expired` is not true without a trusted
  time-stamp.
- Decided by Maurice: asked for the draft with proposal (b).

## 2026-12-09 — SPEC-013 approved

- Model: Claude Opus 5.5, Claude Code CLI
- Asked: record the approval.
- Produced: SPEC-013 set to `approved`; three open questions resolved.
- Decided by Maurice: approved SPEC-013 with the three proposals: verdict
  `expired`, label "Certificate expired", listed like `invalid`;
  `signed_at` in the panel only; the download warning as for `valid`.

## 2026-12-09 — SPEC-013 step 1: the verdict expired and the time-stamp facts

- Model: Claude Opus 5.5, Claude Code CLI
- Asked: build step 1 of SPEC-013 (AC1–AC3, AC7).
- Produced: in `include/verification.php` the verdict `expired`,
  `c2pa_check_timestamp_status()`, `c2pa_check_signed_at()`; the adapter
  reads success and informational codes and the signature time; columns
  `timestamp_status` and `signed_at`; fixture F in `make-fixtures.sh`
  (all signed fixtures regenerated); `tests/unit/ExpiredVerdictTest.php`;
  `tests/integration/expired-upload.sh`; two existing tests updated for the
  two columns.
- Measured: red first (18 failing in the new and changed tests); green
  after. ResourceSpace adds the columns to an existing table on the first
  write that names them. Eight mutations; one survived until a test was
  added. `tools/check.sh --integration` passed except for line lengths,
  fixed; then `tools/check.sh` and the new integration test passed.
- Reasoned: a failing `timeStamp.*` code gives `none`, never `trusted`.
- Decided by Maurice: akkoord on step 1.

## 2026-12-09 — SPEC-013 step 2: show the verdict expired

- Model: Claude Opus 5.5, Claude Code CLI
- Asked: build step 2 of SPEC-013 (AC4, AC5).
- Produced: panel (verdict text, time-stamp sentence, failure list,
  download line), view hook (reads the two columns, download state for
  `expired`), report and CSV (`expired` counted and listed), English and
  Dutch strings, the true text for `signingCredential.expired`; README
  (verdicts, Limitations); `tests/unit/ExpiredDisplayTest.php`;
  `tests/integration/expired-upload.sh` extended to the pages;
  `ReportTest.php` and the oracle of `tests/integration/report.sh` updated
  for the new verdict.
- Measured: red first (9 of 10 failed); then green. Eight mutations, all
  caught. `tools/check.sh --integration` passed.
- Decided by Maurice: akkoord on step 2.

## 2026-12-09 — SPEC-013 step 3: re-check rows from before

- Model: Claude Opus 5.5, Claude Code CLI
- Asked: build step 3 of SPEC-013 (AC6).
- Produced: `c2pa_check_scan_expired_before()` and
  `c2pa_check_cron_checks()` in `include/library_scan.php`, a fourth cron
  selection; `tests/unit/ExpiredRecheckTest.php`; an AC6 section in
  `tests/integration/expired-upload.sh`; two cron query counts updated;
  README line. SPEC-013 set to implemented.
- Measured: red first (5 of 5); then green. Five unit mutations caught;
  the integration test does not catch a missing stop condition (no
  fixture stays invalid with the code). `tools/check.sh --integration`
  passed.
- Reasoned: `timestamp_status IS NULL` is the stop condition, because
  every non-error check now stores it.
- Decided by Maurice: akkoord on step 3.

## 2026-12-09 — Draft SPEC-003 amendment 1: metadata assertions by namespace, rights and credit

- Model: Claude Opus 5.5, Claude Code CLI
- Asked: draft the amendment to SPEC-003 for findings 2 to 4 of the
  real-world measurement.
- Produced: amendment 1 in `specs/SPEC-003-privacy-findings.md`, status
  draft: keys matched by namespace through `@context`; the metadata
  assertions (`c2pa.metadata`, `cawg.metadata`, `<entity>.metadata`) read;
  a category `rights`; a rules version with a one-time cron re-check;
  fixture G; AC11 to AC17.
- Measured: the `@context` of Truepic's `stds.exif` binds `EXIF` to
  `http://ns.adobe.com/EXIF/1.0/` and `EXIFEX` to
  `http://cipa.jp/EXIF/2.32/`; Nikon's binds the lower-case URIs; Nikon's
  CreativeWork key is `CopyrightHolder` (recorded `c2patool` 0.29.0
  reports in the verifier repository, tag `v0.13.0`).
- Reasoned, from the specifications (read through a web fetch, not
  measured): `stds.exif`, `stds.iptc` and `stds.schema-org` are deprecated
  since C2PA 1.4 (2.2 Appendix C.1); `c2pa.metadata` may hold GPS and
  serial numbers (2.2 Appendix B); `cawg.metadata` has no field
  restrictions (CAWG Metadata Assertion 1.1 §3). The 2.5 appendices could
  not be read. Two namespace URIs are left as a blocker to check at the
  source.
- Decided by Maurice: asked for the draft; not yet approved.

## 2026-12-09 — SPEC-003 amendment 1 step 1: metadata assertions by namespace, rights and credit

- Model: Claude Opus 5.5, Claude Code CLI
- Asked: build step 1 of SPEC-003 amendment 1 (AC11 to AC15).
- Produced: in `include/privacy.php` keys matched by the namespace
  `@context` binds, the metadata assertions, CreativeWork keys in any case,
  the category `rights`, `CreatorWorkURL`, the rules version; the column
  `rules_version`; the SPEC-011 re-scan takes over manifest findings only
  of the current rules; fixture G; `tests/unit/PrivacyNamespaceTest.php`;
  `tests/integration/privacy-metadata.sh`; three existing tests updated.
- Measured: ExifTool 12.76's namespace URIs (`XMP.pm`) equal the table;
  the IPTC Core URI read in the IPTC standard 2025.1 (web fetch); the
  `exifEX` page at CIPA could not be fetched. Red first (22 of 25); then
  green. Twelve mutations, one survived until a test was added.
  `tools/check.sh --integration` passed.
- Reasoned: findings stored with version 2 must all come from version 2
  rules, hence the guard in the file-only re-scan.
- Decided by Maurice: approved the amendment with the wording of
  `rights`; akkoord on step 1.

## 2026-12-09 — SPEC-003 amendment 1 step 2: show rights and credit

- Model: Claude Opus 5.5, Claude Code CLI
- Asked: build step 2 of SPEC-003 amendment 1 (AC17).
- Produced: the category `rights` in the panel, the report and the CSV,
  with the approved English and Dutch wording; README;
  `tests/unit/RightsDisplayTest.php`; `tests/integration/privacy-metadata.sh`
  extended to the pages; the oracle of `tests/integration/report.sh`.
- Measured: red first (5 of 5); then green. Four mutations, all caught.
  `tools/check.sh --integration` passed.
- Decided by Maurice: akkoord on step 2.

## 2026-12-09 — SPEC-003 amendment 1 step 3: re-check rows of older rules

- Model: Claude Opus 5.5, Claude Code CLI
- Asked: build step 3 of SPEC-003 amendment 1 (AC16); after an
  interruption, finish it.
- Produced: `c2pa_check_scan_rules_outdated()`, a fifth cron selection;
  `tests/unit/RulesRecheckTest.php`; an AC16 section in
  `tests/integration/privacy-metadata.sh`; three cron query counts
  updated; README line. The amendment set to implemented.
- Measured: red first (5 of 5); then green. Four unit mutations caught,
  one integration mutation caught. An interrupted mutation run had left a
  mutant (`<=`) in `include/library_scan.php`; it was found by comparing
  with the backup, restored, and the runs repeated.
  `tools/check.sh --integration` passed.
- Decided by Maurice: akkoord on step 3, and to finish it after the
  interruption.

## 2026-12-09 — Draft SPEC-014: maker notes and embedded images

- Model: Claude Opus 5.5, Claude Code CLI
- Asked: draft SPEC-014 for maker notes, bytes after the image and
  embedded images in the file.
- Produced: `specs/SPEC-014-maker-notes-and-embedded-images.md`, status
  draft: ExifTool called with `-G0:1`; categories `maker_note` and
  `embedded_image`; serial numbers and owner names inside maker notes;
  rules version 3; fixture H; AC1 to AC8. Bytes after the image left out
  of scope.
- Measured (ExifTool 12.76 in the development image, six corpus files
  read from the verifier repository at `v0.13.0`, not kept): Nikon's maker
  note as family-0 `MakerNotes`; Google's as
  `XMP-GCamera:HdrPlusMakernote` (13.55: `HDRPlusMakerNote`); EXIF
  thumbnails in four files, a Photoshop thumbnail in one, MPF images in
  two; `-G0:1` key forms; an unknown trailer reported only by `-v` and
  `-htmlDump`; ExifTool cannot write a maker note with binary content
  through `MakerNoteUnknownText`; it can write both thumbnails; fixtures
  A to G carry none of these.
- Reasoned: a self-made Canon-form maker note written by the fixture
  script should be decoded by ExifTool; not yet measured, step 1 stops if
  it is not.
- Decided by Maurice: asked for the draft; not yet approved.

## 2026-12-09 — SPEC-014 step 1: maker notes and embedded images, the rules

- Model: Claude Opus 5.5, Claude Code CLI
- Asked: build step 1 of SPEC-014 (AC1 to AC4, AC6, AC7, the row of AC5
  and AC8).
- Produced: ExifTool called with `-j -G0:1 -a`; `c2pa_check_split_tag()`
  reads both key forms; `c2pa_check_file_present()`; categories
  `maker_note` and `embedded_image`; serial numbers and owner names inside
  maker notes; `C2PA_CHECK_PRIVACY_RULES` 3; fixture H in
  `make-fixtures.sh` (a short Python block writes the EXIF segment with a
  Canon-form maker note; ExifTool adds the thumbnails), which regenerated
  all signed fixtures and certificates; `tests/unit/MakerNoteTest.php`;
  `tests/integration/maker-note-upload.sh`; rules-version and `-G1`
  expectations in existing tests updated; the stand-in ExifTool of
  `exiftool-timeout.sh` matches the new call; fixture README; traceability
  for step 1.
- Measured: ExifTool 12.76 and 13.55 both read H's maker note as
  `MakerNotes:Canon:SerialNumber` and both thumbnails; D's decoded manifest
  key is `JUMBF:JSON:ExifGPSLatitude` (12.76) and
  `JUMBF:JSON:Exif_GPSLatitude` (13.55) under `-G0:1`. Red first (19 of 20
  new unit tests; the integration test against the previous
  `privacy.php`: 2 of 9). Then green. Eight mutations; one (dropping the
  check that the group is MPF) survived until a test was added.
  `tools/check.sh --integration` passed.
- Reasoned: reading `-G1` keys the same as `-G0:1` keys keeps every
  existing rule and test shape valid; for A to G the test compares the
  findings of both forms on the real ExifTool output.
- Decided by Maurice: approved SPEC-014 with the wording and the gain
  map counted; akkoord on step 1.

## 2026-12-09 — SPEC-014 step 2: show maker notes and embedded images

- Model: Claude Opus 5.5, Claude Code CLI
- Asked: build step 2 of SPEC-014 (the pages of AC5 and AC8).
- Produced: the categories `maker_note` and `embedded_image` in the panel,
  the report and the CSV, after `rights`, with the approved English and
  Dutch wording; README; `tests/unit/MakerNoteDisplayTest.php`;
  `tests/integration/maker-note-upload.sh` extended to the pages, the
  report and the CSV; the oracle of `tests/integration/report.sh`. SPEC-014
  set to implemented.
- Measured: red first (4 of 4 unit tests; the integration test against the
  previous panel, report and language files: 8 of 26). Then green. The
  first `tools/check.sh --integration` run failed on two lines over 120
  characters (phpcs); that run had already been committed, and the commit
  was amended once the lines were wrapped and the full check passed.
- Decided by Maurice: akkoord on step 2.

## 2026-12-10 — SPEC-006 fix: report column headings ran together

- Model: Claude Opus 5.5, Claude Code CLI
- Asked: propose, then build, a fix for column headings in the report that
  ran together ("…BESTANDIN DE CONTENT CREDENTIALS"), seen in a screenshot
  of the Dutch report.
- Produced: one rule in `css/style.css` giving the report's header cells
  the padding ResourceSpace gives its other cells, aligned left;
  `tests/unit/ReportTest.php` :: `reportHeaderCellsArePaddedLikeTheOtherCells`;
  a note in SPEC-006.
- Measured: ResourceSpace 11.0 `css/global.css` has
  `.InfoTable td {padding:10px;}` and no rule for `th`; `css/light.css`
  styles `td` borders only. Red first (1 of 1); then green.
  `tools/check.sh --integration` passed.
- Reasoned: the change is layout only; what the report shows is unchanged,
  so it is a fix under SPEC-006, not an amendment.
- Decided by Maurice: build it under SPEC-006, without an amendment.

## 2026-12-10 — Draft SPEC-015: earlier versions in the Content Credentials

- Model: Claude Opus 5.5, Claude Code CLI
- Asked: draft SPEC-015 for the manifest side of `PROPOSAL.md` section 4
  (certificate subject, actions, ingredient titles and thumbnails).
- Produced: `specs/SPEC-015-earlier-versions-in-the-credentials.md`,
  status draft: a category `file_name` (ingredient titles, titles of
  ingredient manifests); `embedded_image` in the credentials (ingredient
  thumbnails, claim thumbnails of ingredient manifests); rules version 4;
  fixture I; AC1 to AC7. Actions out of scope; the certificate subject an
  open question with three options.
- Measured (verifier report `toArray()` at `v0.13.0` as bundled, on the 34
  corpus files read from the verifier repository at `v0.13.0`, shape
  only, no value printed, nothing kept): of 31 signed files, 28 have an
  active-manifest title (27 shaped as a file name), 26 a claim thumbnail,
  21 ingredient titles, 21 ingredient thumbnails, 11 more than one
  manifest, 26 an actions assertion; action keys name no person;
  `signature_info` only on the active manifest, organisation equal to
  common name in 3. `c2patool` 0.29.0 with `--parent` or
  `ingredient_paths` writes ingredients with a thumbnail and without a
  title, and brings the parent's manifest along (`Valid`).
- Reasoned: the active manifest's title and claim thumbnail show the file
  itself, so only earlier versions count; showing the signer's name is a
  value and touches the verification row, so it is proposed as its own
  spec.
- Decided by Maurice: asked for the draft; not yet approved.

## 2026-12-10 — Approve SPEC-015

- Model: Claude Opus 5.5, Claude Code CLI
- Asked: record the approval of SPEC-015.
- Produced: status approved; open questions marked resolved.
- Decided by Maurice: approved SPEC-015 with option (b) for the
  certificate subject (showing the signer to administrators, as a
  separate spec after this one), the wording of `file_name`, and the
  active manifest's own title not counted.

## 2026-12-10 — SPEC-015 step 1: earlier versions in the credentials, the rules

- Model: Claude Opus 5.5, Claude Code CLI
- Asked: build step 1 of SPEC-015 (AC1 to AC3, AC5, AC6, the row of AC4
  and AC7).
- Produced: `c2pa_check_earlier_versions()`: ingredient titles and
  thumbnails in any manifest, and the title and claim thumbnail of
  manifests of ingredients, as `file_name` and `embedded_image`;
  `C2PA_CHECK_PRIVACY_RULES` 4; fixture I in `make-fixtures.sh`, which
  regenerated all signed fixtures and certificates;
  `tests/unit/EarlierVersionsTest.php`;
  `tests/integration/earlier-versions.sh`; rules-version expectations in
  existing unit and integration tests updated; fixture README;
  traceability for step 1.
- Measured: fixture I is `Valid` with two manifests (`c2patool` 0.29.0 and
  the verifier). Red first (5 of 8 new unit tests; the three that passed
  test that nothing is added; the integration test against the previous
  `privacy.php`: 2 of 8). Then green. Eight mutations: seven caught; one
  survived, dropping the check that an ingredient is a map, which is an
  equivalent mutant at run time (`?? null` and `isset()` give null for a
  string or a number without a warning) and is kept because PHPStan
  needs it. `tools/check.sh --integration` passed.
- Decided by Maurice: akkoord on step 1.

## 2026-12-10 — SPEC-015 step 2: show the name of an earlier file

- Model: Claude Opus 5.5, Claude Code CLI
- Asked: build step 2 of SPEC-015 (the pages of AC4 and AC7).
- Produced: the category `file_name` in the panel, the report and the
  CSV, after `embedded_image`, with the approved English and Dutch
  wording; README; `tests/unit/FileNameDisplayTest.php`;
  `tests/integration/earlier-versions.sh` extended to the pages, the
  report and the CSV; the oracle of `tests/integration/report.sh`.
  SPEC-015 set to implemented.
- Measured: red first (4 of 4 unit tests; the integration test against
  the previous panel, report and language files: 5 of 22). Then green.
  `tools/check.sh --integration` passed.
- Decided by Maurice: akkoord on step 2.

## 2026-12-10 — Draft SPEC-016: the signer's name for administrators

- Model: Claude Opus 5.5, Claude Code CLI
- Asked: continue with the spec for the signer, option (b) of SPEC-015.
- Produced: `specs/SPEC-016-signer-name-for-administrators.md`, status
  draft: the certificate's organisation and common name stored in the
  verification row and shown to administrators; AC1 to AC7.
- Measured: all 31 signed corpus files have both fields, at most 25 and 47
  characters (counts and lengths only); the database is in strict mode.
- Reasoned: without trust settings no signer is confirmed, so the panel
  must say so; an over-long name would fail the write and lose the
  verdict, so names are cut before storing.
- Decided by Maurice: asked for the draft; not yet approved.

## 2026-12-10 — Approve SPEC-016

- Model: Claude Opus 5.5, Claude Code CLI
- Asked: record the approval of SPEC-016.
- Produced: status approved; open questions marked resolved.
- Decided by Maurice: approved SPEC-016 with the proposed wording, no
  switch, and the name also shown with the verdict invalid.

## 2026-12-10 — SPEC-016 step 1: read and store the signer's name

- Model: Claude Opus 5.5, Claude Code CLI
- Asked: build step 1 of SPEC-016 (AC1, AC4, AC5, AC7).
- Produced: the columns `signer_organization` and `signer_name`;
  `c2pa_check_clean_name()`; `c2pa_check_scan_signer_missing()`, the sixth
  cron selection; `c2pa_check_store_row()` stores the verdict without the
  names when the database refuses the row;
  `tests/unit/SignerNameTest.php`; `tests/integration/signer-name.sh`;
  expectations in existing unit tests updated (two more columns, one more
  selection). One test of SPEC-014 renamed, its traceability with it.
  The SPEC-002 AC11 test, which said that the signer's common name is not
  stored, now leaves out the two new columns: SPEC-016 replaces that part.
- Measured: red first (27 of 27 unit tests; 5 checks of the integration
  test), then green. Ten mutations: nine caught; the tenth (white space
  before a long name) got a test and is now caught. With ResourceSpace's
  `$mysql_charset` set to `utf8`, a name with a four-byte character made
  the write fail, so the verdict was lost; the database accepted it with
  the default. After the change the verdict is stored in both.
  The first full check failed: the same SPEC-002 AC11 check in
  `verify-on-upload.sh`, and `report.sh` and `expired-upload.sh`, because
  test uploads had taken the report's list to 1029, past the 1000 that
  the page shows (SPEC-006). Those tests now expect the first 1000 on the
  page and all in the CSV; with the page cut to 999, `report.sh` fails.
  Then `tools/check.sh --integration` passed.
- Decided by Maurice: akkoord on step 1; adapt the tests to the limit of
  1000 instead of deleting test resources.

## 2026-12-10 — SPEC-016 step 2: show the signer's name to administrators

- Model: Claude Opus 5.5, Claude Code CLI
- Asked: build step 2 of SPEC-016 (AC2, AC3, AC6).
- Produced: `c2pa_check_render_signer()` in the panel's administrator
  part, the two columns queried for administrators only, the approved
  English and Dutch wording, CSS, README;
  `tests/unit/SignerNameDisplayTest.php`;
  `tests/integration/signer-name.sh` extended to the pages, the share
  link, the report, the CSV, the privacy row and the log. SPEC-016 set to
  implemented.
- Measured: red first (8 of 11 unit tests and 8 integration checks; the
  others test that nothing is shown), then green. Seven mutations, all
  caught. `tools/check.sh --integration` passed.
- Decided by Maurice: akkoord on step 2.

## 2026-12-10 — Draft SPEC-017: people, rights owners and places

- Model: Claude Opus 5.5, Claude Code CLI
- Asked: a draft spec for the fields that SPEC-003 amendment 1 left open.
- Produced: `specs/SPEC-017-people-owners-and-places.md`, status draft:
  the categories `depicted_person` and `place`, `rights` extended; AC1 to
  AC10; two blocking open questions (wording, how fine a place).
- Measured: on a self-made file with these fields the plugin finds nothing;
  ResourceSpace copies `PersonInImage` into its field "Named person(s)" and
  does not turn IPTC location coordinates into a map position; none of the
  37 corpus files has these fields in its file metadata.
- Reasoned: those coordinates must not count as `location`, or the map
  warning would be wrong; a person in the picture weighs more than the
  photographer's name, hence a category of its own.
- Decided by Maurice: asked for the draft; not yet approved.

## 2026-12-10 — Approve SPEC-017

- Model: Claude Opus 5.5, Claude Code CLI
- Asked: record the approval of SPEC-017.
- Produced: status approved; the two blocking open questions resolved.
- Decided by Maurice: approved SPEC-017 with the proposed wording, and
  places from the city down.

## 2026-12-10 — SPEC-017 step 1: people, rights owners and places, the rules

- Model: Claude Opus 5.5, Claude Code CLI
- Asked: build step 1 of SPEC-017 (AC1 to AC3, AC5, AC7 to AC9, the
  findings of AC4, the row of AC6).
- Produced: `place` and `depicted_person` in the file and manifest rules,
  `xmpRights:Owner` under `rights`, two namespaces,
  `C2PA_CHECK_PRIVACY_RULES` 5; fixture J in `make-fixtures.sh`, which
  regenerated all signed fixtures and certificates;
  `tests/unit/PeopleAndPlacesTest.php`;
  `tests/integration/people-places.sh`; rules-version expectations in
  existing tests updated; fixture README; traceability for step 1.
- Measured: red first (30 of 32 new unit tests; the two others test that
  nothing is added; 2 integration checks), then green. Twelve mutations,
  all caught. `tools/check.sh --integration` passed.
- Decided by Maurice: akkoord on step 1.

## 2026-12-10 — SPEC-017 step 2: show people and places

- Model: Claude Opus 5.5, Claude Code CLI
- Asked: build step 2 of SPEC-017 (AC10, the rest of AC4 and AC6).
- Produced: the categories `place` and `depicted_person` in the panel, the
  report and the CSV, with the approved English and Dutch wording; README;
  `tests/unit/PeopleAndPlacesDisplayTest.php`;
  `tests/integration/people-places.sh` extended to the pages; the oracle
  of `tests/integration/report.sh`. SPEC-017 set to implemented.
- Measured: red first (4 of 5 unit tests; 8 integration checks), then
  green. Seven mutations, all caught. The first full check failed in 15
  scripts at once: `expired-upload.sh` drops two columns on every run,
  MariaDB only hides dropped columns, and the table had reached its
  maximum row size; ResourceSpace could not add the columns and left its
  update lock in place, which blocked every upload. The table was rebuilt,
  the stale locks removed, and the two tests that drop columns now rebuild
  the table. Then `tools/check.sh --integration` passed.
- Decided by Maurice: akkoord on step 2.

## 2026-12-10 — Draft SPEC-018: database errors never reach the upload

- Model: Claude Opus 5.5, Claude Code CLI
- Asked: a draft spec for the failed uploads found while building SPEC-017.
- Produced: `specs/SPEC-018-database-errors-never-reach-the-upload.md`,
  status draft; AC1 to AC9; one blocking open question (wording).
- Measured: with ResourceSpace's update lock left behind and a plugin
  column missing, uploads returned HTTP 400; a failing `ps_query()` with
  `$dbstruct` `false` throws an exception and sets no lock.
- Reasoned: `exit()` cannot be caught, so the plugin's safety net does not
  cover it; two uploads at once after a plugin update can hit it too.
- Decided by Maurice: asked for the draft; not yet approved.

## 2026-12-10 — Approve SPEC-018

- Model: Claude Opus 5.5, Claude Code CLI
- Asked: record the approval of SPEC-018.
- Produced: status approved; the blocking open question resolved.
- Decided by Maurice: approved SPEC-018 with the proposed wording.

## 2026-12-10 — SPEC-018 step 1: uploads survive a database error

- Model: Claude Opus 5.5, Claude Code CLI
- Asked: build step 1 of SPEC-018, with leave to take the ALTER right from
  the development database user for the length of a test.
- Produced: `include/database.php` (the one query function, and the plugin's
  own check of its tables); every query of the plugin goes through it;
  uploads and cron skip the plugin's work when its tables are not complete.
  Tests `DatabaseTest.php` and `database-errors.sh`.
- Measured: before, 8 unit tests and 13 integration checks failed, among
  them the upload and cron with a column missing. After: all pass; full
  check exit 0, 499 unit tests; 13 mutations, all caught (two survived at
  first and got a test). The database user has all its rights again.
- Reasoned: `CheckDBStruct()` changes the type of an existing column with a
  query that can still start ResourceSpace's structure check. It is only
  reached when a column is missing and another column's type was changed in
  the same update; the plugin has never changed a type.
- Decided by Maurice: approved step 1, including taking away that right.

## 2026-12-10 — SPEC-018 step 2: the setup page shows the tables

- Model: Claude Opus 5.5, Claude Code CLI
- Asked: build step 2 of SPEC-018, again with leave to take the ALTER right
  from the development database user for the length of a test.
- Produced: the sixth requirement "Database tables" on the setup page
  (`c2pa_check_with_tables()`), in English and Dutch; SPEC-018 implemented.
- Measured: before, 5 unit tests and 6 integration checks failed; after,
  all pass. Full check exit 0, 504 unit tests; 4 mutations, all caught. The
  database user has all its rights again.
- Reasoned: nothing further.
- Decided by Maurice: approved step 2.

## 2026-12-10 — Prepare the publication without the proposal

- Model: Claude Opus 5.5, Claude Code CLI
- Asked: prepare the publication, without `PROPOSAL.md`.
- Produced: a README note that the proposal is not published; a wrong
  limitation about TIFF removed from the README (a verifier update has
  every resource checked again since SPEC-009). A copy of the repository
  whose history does not hold the proposal; nothing is published.
- Measured: a search of all files and the whole history for private keys,
  passwords, tokens, local paths and business terms; the business terms
  are in the proposal and, as a licence option, in SPEC-001.
  `tools/check.sh` in the copy failed on ShellCheck, because
  `consequences.sh` reads two files that are not in the repository; corrected.
- Reasoned: deleting the file would leave it in the history.
- Decided by Maurice: publish without `PROPOSAL.md`; not yet when or where.

## 2026-12-10 — Draft SPEC-019: levels, advice and profiles

- Model: Claude Opus 5.5, Claude Code CLI
- Asked: whether the plugin was finished; then a draft of SPEC-019.
- Produced: a comparison of the first plan with what is built: levels and
  profiles, a report per collection, and data after the end of the image
  are missing from version 1. `specs/SPEC-019-levels-advice-and-profiles.md`,
  status draft, AC1 to AC11, four blocking open questions.
- Measured: nothing new; how ResourceSpace saves plugin settings was read in
  its source.
- Reasoned: the levels are a proposal and rest on no standard; a "strict"
  profile would make everything high and order nothing.
- Decided by Maurice: finish version 1 before publishing; asked for the
  draft, not yet approved.

## 2026-12-10 — Approve SPEC-019

- Model: Claude Opus 5.5, Claude Code CLI
- Asked: record the approval of SPEC-019.
- Produced: status approved; the four blocking open questions resolved.
- Decided by Maurice: approved SPEC-019 with the four proposals: no
  profile "strict", no levels of one's own, the table and the wording.

## 2026-12-10 — SPEC-019 step 1: levels and advice on the resource page

- Model: Claude Opus 5.5, Claude Code CLI
- Asked: build step 1 of SPEC-019.
- Produced: `include/levels.php` (the levels of both profiles); the panel
  shows findings from high to low with their level and advice, and says
  when removing data breaks the Content Credentials. Five older tests that
  fixed the former order or markup now follow SPEC-019 AC3.
- Measured: the new unit tests failed first; full check exit 0, 515 unit
  tests; 13 mutations, all caught.
- Reasoned: nothing further. The panel was not looked at in a browser.
- Decided by Maurice: approved step 1.

## 2026-12-10 — SPEC-019 step 2: levels in the report

- Model: Claude Opus 5.5, Claude Code CLI
- Asked: build step 2 of SPEC-019.
- Produced: in the report the number of resources per level, a column with
  the level and a choice of one level; the CSV has a last column `level`
  and follows the choice. Four strings SPEC-019 did not give, among them
  "Level" and "No resource has this level.", are still to be approved.
- Measured: 10 unit tests and 8 integration checks failed first; full check
  exit 0, 525 unit tests; 12 mutations, all caught. The integration test
  compares page and CSV per level with its own reading of the database.
- Reasoned: memory stays within SPEC-010's bound, because no more rows are
  kept than before; not measured again.
- Decided by Maurice: approved step 2.

## 2026-12-10 — SPEC-019 step 3: the choice of the profile

- Model: Claude Opus 5.5, Claude Code CLI
- Asked: build step 3 of SPEC-019; the four strings of step 2 are approved.
- Produced: a form on the setup page that saves the profile as the plugin's
  setting; the panel, the report and the CSV use it. New test
  `tests/integration/profile.sh`. README and SPEC-019's Traceability filled;
  SPEC-019 implemented.
- Measured: the new tests failed first (11 unit, 14 integration checks; some
  of the latter through faults in the test itself, corrected). Full check
  exit 0, 536 unit tests; 18 mutations, all caught.
- Reasoned: ResourceSpace refuses a form without its CSRF token and sends
  visitors away from an inactive plugin's pages; the plugin relies on the
  first and the test covers both.
- Decided by Maurice: approved step 3 and the four strings.

## 2026-12-10 — Draft SPEC-020: report per collection

- Model: Claude Opus 5.5, Claude Code CLI
- Asked: a draft of SPEC-020.
- Produced: `specs/SPEC-020-report-per-collection.md`, status draft, AC1 to
  AC10, five blocking open questions.
- Measured: nothing; how ResourceSpace stores collections, decides who may
  open one and builds the menu of actions was read in its source.
- Reasoned: a wrong collection number must not silently give the report of
  the whole library.
- Decided by Maurice: asked for the draft, not yet approved.

## 2026-12-10 — Approve SPEC-020

- Model: Claude Opus 5.5, Claude Code CLI
- Asked: record the approval of SPEC-020.
- Produced: status approved; the five blocking open questions resolved.
- Decided by Maurice: approved SPEC-020 with the five proposals: the menu
  of a collection, administrators only, no collections below it, the name on
  the page only, and the wording.

## 2026-12-11 — SPEC-020 step 1: the report of one collection

- Model: Claude Opus 5.5, Claude Code CLI
- Asked: build step 1 of SPEC-020.
- Produced: `pages/report.php?collection=<number>`; the report, the levels
  and the CSV for one collection. New test
  `tests/integration/collection-report.sh`; what it shares with `report.sh`
  moved to `tests/lib/report.sh`. Measurement script and
  `docs/measurements/2026-12-11-collection-report.md`.
- Measured: 11 of 12 unit tests and 21 integration checks failed first, one
  of the latter through a fault in the test itself, corrected. The full
  check, 548 unit tests and all integration tests, passed except one
  ShellCheck remark about a test script; corrected, and ShellCheck and that
  test run again; 18 mutations, all caught. In a library of
  100 000, a collection of 1000: 0.008 s and 1.5 MiB, against 0.302 s and
  2.8 MiB for the library.
- Reasoned: the number is read from the address only, because
  ResourceSpace's `getval()` also reads cookies and would turn a list into
  "no choice", which would silently show the whole library. Not looked at
  in a browser.
- Decided by Maurice: approved step 1.

## 2026-12-11 — SPEC-020 step 2: the report in a collection's menu

- Model: Claude Opus 5.5, Claude Code CLI
- Asked: build step 2 of SPEC-020.
- Produced: an item "Content Credentials report" in ResourceSpace's menu
  with a collection's actions, for administrators; README; SPEC-020's
  Traceability filled, SPEC-020 implemented.
- Measured: the 3 new unit tests and 6 integration checks failed first (a
  seventh failed through a fault in the test itself, corrected). Full check
  exit 0, 551 unit tests; 9 mutations, all caught,
  one of them only after a test was added.
- Reasoned: the item takes over what other plugins added to the menu,
  because ResourceSpace passes each plugin only its own list. Not looked at
  in a browser.
- Decided by Maurice: approved step 2.

## 2026-12-11 — Draft SPEC-021: data after the end of the image

- Model: Claude Opus 5.5, Claude Code CLI
- Asked: a draft of SPEC-021.
- Produced: `specs/SPEC-021-data-after-the-image.md`, status draft, AC1 to
  AC8, five blocking open questions.
- Measured: what ExifTool 12.76 reports about data after a JPEG, PNG, WebP
  and GIF, and its memory for 60 MB of it; 240 JPEG files in the verifier's
  repository, of which 5 hold data after the image, 2 of them from cameras
  and explained by images the file announces. SPEC-014's "no tag" proved
  true only as long as the tag is not asked for.
- Reasoned: reporting every byte after the image would mark ordinary camera
  files; three of the five files were made for a test, so two cameras are
  little evidence.
- Decided by Maurice: asked for the draft, not yet approved.

## 2026-12-11 — Approve SPEC-021

- Model: Claude Opus 5.5, Claude Code CLI
- Asked: record the approval of SPEC-021.
- Produced: status approved; the five blocking open questions resolved.
- Decided by Maurice: approved SPEC-021 with the five proposals: a reader
  of the plugin's own, for JPEG, PNG and WebP; announced images and zeros
  do not count; level medium (General) and high (Source protection); and
  the wording.

## 2026-12-11 — SPEC-021 step 1: find data after the image

- Model: Claude Opus 5.5, Claude Code CLI
- Asked: build step 1 of SPEC-021.
- Produced: `include/after_image.php`, a reader that finds where a JPEG, PNG
  or WebP ends; the scan stores the finding `after_image`. It is not shown
  until step 2. New tests `AfterImageTest.php` and
  `tests/integration/after-image.sh`; measurement script and
  `docs/measurements/2026-12-11-after-image.md`.
- Measured: the 45 unit tests and 7 integration checks failed first, one of
  the latter because ResourceSpace's ImageMagick logs a broken JPEG (the
  test now leaves that out). Full check exit 0, 598 unit tests. Of 32
  mutations 28 were caught; for two a test was added, and for the other
  two the code was not needed and was removed. A 100 megapixel JPEG:
  0.017 s, 0.14 MiB.
- Reasoned: nothing further.
- Decided by Maurice: approved step 1.

## 2026-12-11 — SPEC-021 step 2: show data after the image

- Model: Claude Opus 5.5, Claude Code CLI
- Asked: build step 2 of SPEC-021.
- Produced: the kind "Data after the image" in the panel, the report and the
  CSV, with level and advice; version 6 of the rules, so that cron scans
  existing resources once more; README; SPEC-021's Traceability filled,
  SPEC-021 implemented.
- Measured: 11 unit tests and 8 integration checks failed first. Full check
  exit 0, 601 unit tests; 7 mutations, all caught. In the development
  library 147 resources had the finding after step 1; by size and content
  they are the tests' own files with text put after the image, so no false
  finding was seen there.
- Reasoned: nothing further. Not looked at in a browser.
- Decided by Maurice: approved step 2.

## 2026-12-11 — The screens in a browser; three texts corrected (SPEC-021 amendment 1)

- Model: Claude Opus 5.5, Claude Code CLI
- Asked: look at the new screens in a browser, and correct what was found.
- Produced: the place of data after the image is "in the file" (SPEC-021
  amendment 1); the setup page says "1 resource is"; the report of a
  collection shows its name as ResourceSpace does (SPEC-020).
- Measured: the setup page, a resource's panel, the report and a
  collection's menu were looked at in Chrome, partly in Dutch and partly in
  English; no broken screen or error message seen. Not seen: the report of
  a collection with resources, a CSV. 4 unit tests and 3 integration checks
  failed first. In the full check (604 unit tests)
  one check failed: "nothing was written" in `collection-report.sh`. That
  test alone, run again, passed. Of 6 mutations
  5 were caught; the other showed a condition that was not needed, removed.
- Reasoned: somebody opened a resource in the browser in the same second
  (the access log), and ResourceSpace then counts the view in the table that
  the failed check compares. ResourceSpace's blue button at the lower left can cover the
  setup page's Save button until one scrolls; left as it is.
- Decided by Maurice: approved the look in the browser, the three texts and
  the amendment.

## 2026-12-11 — The release archive, built and tested locally

- Model: Claude Opus 5.5, Claude Code CLI
- Asked: make the release archive and test it in a temporary ResourceSpace.
- Produced: `tests/release/install-archive.sh` now also opens the resource
  page, the report and the CSV in the fresh ResourceSpace. The archive of
  version 0.1 was built from a tag in a temporary clone; this repository
  has no tag and nothing was published.
- Measured: the 13 checks of the release test passed in a fresh
  ResourceSpace 11.0, removed afterwards; the archive tests passed. No code
  of the plugin changed, so the full check was not run again.
- Reasoned: nothing further.
- Decided by Maurice: approved making and testing it.

## 2026-12-11 — A plan for the later versions; SPEC-022 drafted

- Model: Claude Opus 5.5, Claude Code CLI
- Asked: the plugin must be usable in daily work before version 0.1; make a
  plan to get, step by step, everything of versions 2 and 3.
- Produced: a plan in four phases (daily work, safe downloads, links between
  photos, removing and signing again), and the draft of SPEC-022, marking a
  resource as reviewed. No code.
- Measured: nothing.
- Reasoned: from reading ResourceSpace 11.0 r30336 and the verifier 0.13.0:
  no single place in ResourceSpace covers every way a file can leave, and
  the verifier does not sign.
- Decided by Maurice: the plan; approved SPEC-022 with the five proposals.

## 2026-12-11 — SPEC-022 step 1: the mark's table and rule

- Model: Claude Opus 5.5, Claude Code CLI
- Asked: build step 1 of SPEC-022.
- Produced: the table `c2pa_check_review`; `include/review.php`, what there
  is to review about a resource and whether a mark still counts; the mark
  goes when ResourceSpace removes the resource. What the report reads from
  a row is now a function of its own, `c2pa_check_report_row()`, so that
  both use one rule. Nothing to be seen on a page yet.
- Measured: 27 unit tests and 4 integration checks failed first. Full check
  exit 0, 629 unit tests; 19 mutations, all caught.
- Reasoned: nothing further.
- Decided by Maurice: approved step 1.

## 2026-12-11 — SPEC-022 step 2: the button on the resource's page

- Model: Claude Opus 5.5, Claude Code CLI
- Asked: build step 2 of SPEC-022.
- Produced: the line and the button in the panel, `pages/review.php`, and
  `include/review_data.php`; the wording in English and Dutch; README.
- Measured: 13 unit tests and 23 integration checks failed first. The
  full check (646 unit tests) failed on one thing: `plugin-http.sh` has a list
  of the pages that send one to the login, without the new one. Added; that
  test and ShellCheck, run again, passed. Of 35 mutations 34 were caught; the other
  showed a condition that changed nothing, and that code was rearranged.
- Reasoned: nothing further. Not looked at in a browser.
- Decided by Maurice: approved step 2.

## 2026-12-11 — SPEC-022 step 3: the report and the CSV

- Model: Claude Opus 5.5, Claude Code CLI
- Asked: build step 3 of SPEC-022.
- Produced: the choice "To review / Reviewed / All" with its numbers in the
  report, the CSV column `reviewed_at`, and what happens when marks cannot
  be read; measurement and its document; README; Traceability, status
  implemented. The tests of the report compute with their own rule which
  resources have been reviewed.
- Measured: 13 unit tests and 16 integration checks failed first. The full
  check passed. Of 25
  mutations 24 were caught; the other removed a guard for the type checker
  that changes no outcome. The report of 100 000 resources with 100 000
  marks takes 0.441 s and 3.2 MiB (AC10: at most 0.604 s and 8 MiB).
- Reasoned: "No resource needs attention" is not shown when a choice is
  empty but the others are not. Not looked at in a browser.
- Decided by Maurice: approved step 3.

## 2026-12-11 — SPEC-022 in the browser; SPEC-023 drafted

- Model: Claude Opus 5.5, Claude Code CLI
- Asked: look at SPEC-022's screens in the browser; draft SPEC-023.
- Produced: `specs/SPEC-023-show-the-values.md`, status draft. No code.
- Measured: in Chrome, in Dutch, one test resource was marked as reviewed and
  the mark taken away again; the line with name and date, and the report's
  choices with their numbers (2022/6, afterwards 2023/5), were right. Not
  looked at: "needs review again" and the other messages.
- Reasoned: ResourceSpace's own metadata report was read in its source, not
  run.
- Decided by Maurice: approved looking at the screens. Approved
  SPEC-023 with its four proposals.

## 2026-12-11 — SPEC-023 step 1: the values and how they are shown

- Model: Claude Opus 5.5, Claude Code CLI
- Asked: build step 1 of SPEC-023.
- Produced: `include/values.php`. The functions that make the findings now
  also give the values; what is stored is the same list without them. The
  order of the kinds is now made in one place for the panel and the values.
  No page or button yet.
- Measured: 35 unit tests failed first. The full check passed. Of 29
  mutations 27 were caught, a
  test was added for one, and one changed only how soon a loop stops.
- Reasoned: ExifTool gives the latitude and longitude of a photo's EXIF
  without north/south and east/west; those are separate fields, which are
  not findings, so the page would not show them. To be put to Maurice.
- Decided by Maurice: approved step 1.

## 2026-12-11 — SPEC-023 step 2: the page with the values

- Model: Claude Opus 5.5, Claude Code CLI
- Asked: build step 2 of SPEC-023, with north and south (amendment 1).
- Produced: the button in the panel, `pages/values.php`,
  `include/values_data.php`; amendment 1; README; Traceability, status
  implemented.
- Measured: 13 unit tests and 26 integration checks failed first. The full
  check passed. Of 28
  mutations 27 were caught, and a test was added for the other. After the
  page was shown, a dump of the database and the server's temporary and log
  directories held the fictitious values as often as before.
- Reasoned: that nothing is kept for a moment while the page is made. Not
  looked at in a browser.
- Decided by Maurice: approved step 2 and the amendment.

## 2026-12-11 — SPEC-023 in the browser; SPEC-024 drafted

- Model: Claude Opus 5.5, Claude Code CLI
- Asked: look at SPEC-023's screens in the browser; draft SPEC-024.
- Produced: the button's margin and the spacing of the page with values in
  `css/style.css`; `specs/SPEC-024-search.md`, status draft, no code for it.
- Measured: in Chrome, in Dutch, with one test resource: the button, the
  page, the values and the way back were right; the margin was not (a form's
  margin of ResourceSpace's own won), and was after the change. The full
  check passed. Not looked at: the messages of the page.
- Reasoned: how ResourceSpace's special searches work was read in its
  source, not run.
- Decided by Maurice: approved looking at the screens. Approved
  SPEC-024 with its three proposals.

## 2026-12-11 — SPEC-024 step 1: the measurement

- Model: Claude Opus 5.5, Claude Code CLI
- Asked: step 1 of SPEC-024: measure first, then build the searches.
- Produced: `docs/measurements/2026-12-11-special-search.md`. Nothing built
  yet: what was measured goes against AC3 and AC4.
- Measured: with a temporary plugin, the searches work, and "edit all" opens
  for exactly what was found. A search that the plugin leaves to
  ResourceSpace finds the whole library, and "edit all" then opens for all
  of it. Nothing was saved; the plugin was removed.
- Reasoned: a misspelt search followed by "edit all" would change every
  resource. AC3 and AC4 ask for just that, so an amendment is proposed:
  such a search finds nothing. Smart collections were read in the source.
- Decided by Maurice: approved step 1. The amendment awaits a decision.

## 2026-12-11 — SPEC-024 step 1: the searches

- Model: Claude Opus 5.5, Claude Code CLI
- Asked: build the searches with amendment 1.
- Produced: `include/search.php`, the hook in `hooks/all.php`,
  `tests/unit/SearchTest.php`, `tests/integration/search.sh`,
  `tests/measurements/search.sh`; amendment 1 in SPEC-024.
- Measured: red first: 41 unit tests and 18 integration checks. Then 752
  unit tests and the full check passed. 43 mutations, all caught, one after
  a test was added. Time with 100 000 resources: at most 0.911 s (AC8:
  1 s), after comparing findings as bytes; as text it took up to 2.4 s.
- Reasoned: ResourceSpace ends the exception mode that the plugin sets
  around its queries when it writes its own debug log, and at the first
  query of a request. Seen in a command-line script, where a failing query
  of the plugin then ended the script; not seen on a page. With the debug
  log switched on this may undo SPEC-018. Not changed here: it needs a
  decision.
- Decided by Maurice: approved amendment 1.

## 2026-12-11 — SPEC-024 step 2: the link and the title

- Model: Claude Opus 5.5, Claude Code CLI
- Asked: step 2 of SPEC-024.
- Produced: the link in the report, the title above the results, the texts
  in English and Dutch, `tests/unit/SearchPageTest.php`; a correction of
  step 1; status implemented.
- Measured: red first: 21 of 23 unit tests and 10 integration checks. Then
  778 unit tests and the full check passed. 27 mutations, 24 caught; for one
  a test was added, one changes nothing, and one (the link in the report of
  a collection) is tested by `tests/integration/search.sh` only.
- Measured, a fault of step 1: the search page of ResourceSpace puts a comma
  between words, so a search with a further word found nothing there. The
  tests of step 1 searched with a further word below that page only. Seen
  red, corrected, and tested on the page.
- Reasoned: nothing new. Not yet looked at in a browser.
- Decided by Maurice: approved step 2.

## 2026-12-11 — SPEC-024 in the browser

- Model: Claude Opus 5.5, Claude Code CLI
- Asked: look at SPEC-024's screens in the browser.
- Produced: this entry only.
- Measured: in Chrome, in Dutch: the link in the report, the searches of a
  level, a kind with a further word and a verdict, the titles, and a misspelt
  kind (nothing found). "Edit all" opened and nothing was saved; its number
  could not be read there: ResourceSpace's Dutch text shows `%aantal` instead
  of the number. The integration test reads it in English.
- Measured: with a further word the title names the kind only, and
  ResourceSpace leaves its search box empty, so the word is not on the page.
- Reasoned: `%aantal` is a fault in ResourceSpace's own translation; its
  source was not looked up.
- Decided by Maurice: approved looking at the screens.

## 2026-12-11 — SPEC-018 with ResourceSpace's debug log on

- Model: Claude Opus 5.5, Claude Code CLI
- Asked: find out whether an upload fails on a database error of the plugin
  while ResourceSpace's debug log is on.
- Produced: this entry only; no code.
- Measured: `tests/integration/database-errors.sh` with the debug log on:
  10 checks failed, among them both uploads (AC1, AC2). In the last full
  check, without it, all passed. The debug log was switched off and removed
  afterwards.
- Measured: in a script, a failing query of the plugin ended the script
  when ResourceSpace had not yet looked whether its debug log is on.
- Reasoned: `debug()` in ResourceSpace 11.0 r30336 ends with
  `unset($GLOBALS["use_error_exception"])`, which undoes the exception mode
  that the plugin sets; the error then ends the request. SPEC-018 does not
  hold while the debug log is on.
- Decided by Maurice: approved the experiment. A change needs an amendment
  to SPEC-018.

## 2026-12-11 — SPEC-018 amendment 1: the debug log

- Model: Claude Opus 5.5, Claude Code CLI
- Asked: make SPEC-018 hold while ResourceSpace's debug log is on.
- Produced: amendment 1 of SPEC-018 (AC10, AC11),
  `c2pa_check_with_exceptions()` in `include/database.php`, unit tests, and
  `tests/integration/database-errors-debug-log.sh`.
- Measured: red first: 16 of 18 new unit tests; the new integration test,
  with the same 10 failures as the experiment inside it. Then 796 unit tests
  and the full check passed. 14 mutations, all caught.
- Reasoned: between its queries the plugin calls functions of ResourceSpace,
  and with the debug log on these can still undo the exception mode for
  errors that are not in a query of the plugin. Out of scope, not measured.
- Decided by Maurice: approved the amendment.

## 2026-12-11 — Safe downloads: measured before SPEC-025 to 027

- Model: Claude Opus 5.5, Claude Code CLI
- Asked: measure whether ExifTool removes everything, and which ways to
  download the plugin's hooks reach.
- Produced: `docs/measurements/2026-12-11-safe-downloads.md`, and
  `clean-copy.py` and `download-routes.sh` in `tests/measurements/`. No
  code of the plugin.
- Measured: see that document. The first run of `download-routes.sh`
  measured nothing: the temporary plugin made ResourceSpace show an error on
  every page until it was removed. Corrected, and run again.
- Reasoned: why ResourceSpace sends a file that ExifTool could not clean is
  read in its source, not run.
- Decided by Maurice: approved both measurements, with a temporary plugin in
  the local ResourceSpace.

## 2026-12-11 — SPEC-025 drafted

- Model: Claude Opus 5.5, Claude Code CLI
- Asked: draft SPEC-025, delivering the original unchanged.
- Produced: `specs/SPEC-025-original-unchanged.md`, status draft. No code.
- Measured: nothing new.
- Reasoned: from ResourceSpace's source: without PHP's zip extension a
  collection download can rename a file instead of copying it, and an
  offline job can handle several collections in one process. Both are to be
  measured in step 1.
- Decided by Maurice: approved drafting it. Approved SPEC-025 with its
  four proposals.

## 2026-12-11 — SPEC-025 step 1: the measurement

- Model: Claude Opus 5.5, Claude Code CLI
- Asked: step 1 of SPEC-025: measure the two ways in a collection.
- Produced: `docs/measurements/2026-12-11-original-unchanged.md` and
  `tests/measurements/collection-copy.sh`. No code of the plugin.
- Measured: see that document. Both ways leave the file as it is; one of
  them writes metadata into a later collection. ResourceSpace without a
  plugin can lose an alternative file.
- Reasoned: that AC7 cannot hold for the alternative files of files that
  the plugin does not touch, because of that fault of ResourceSpace.
- Decided by Maurice: approved SPEC-025, and with it this step.

## 2026-12-11 — SPEC-025 step 2: the setting and the hooks

- Model: Claude Opus 5.5, Claude Code CLI
- Asked: amendment 1 of SPEC-025, and step 2.
- Produced: amendment 1; `include/unchanged.php`, four hooks in
  `hooks/all.php`, the checkbox on the setup page; `UnchangedTest.php` and
  `tests/integration/original-unchanged.sh`.
- Measured: red first: every unit test, and 17 checks of the integration
  test with the verdict never found intact (4 of them by a fault in the
  test itself, a share key that was too long). Then all passed, and the
  full check. 34 mutations: 33 caught; a test was added for the other.
- Reasoned: ResourceSpace's job queue was not run; the integration test
  handles several collections in one process instead.
- Decided by Maurice: approved amendment 1 and step 2.

## 2026-12-12 — SPEC-025 step 3: what the administrator reads

- Model: Claude Opus 5.5, Claude Code CLI
- Asked: step 3 of SPEC-025 (AC8).
- Produced: the text next to the checkbox while the setting is on, the
  note whenever ResourceSpace removes metadata on download, both in the
  approved wording; no line on the resource page about breaking the
  credentials while the setting is on. Tests in `UnchangedTest.php` and
  `tests/integration/original-unchanged.sh`. SPEC-025 is implemented.
- Measured: red first: 7 new unit tests, and the 10 new integration checks
  that the old code cannot pass. Then all passed, and the full check. One
  mutation was run by hand: a setting never saved, read as on. It was not
  caught by the first tests; a case was added, and it is now caught.
- Reasoned: when the settings cannot be read, the note is not shown: it
  would claim a setting that is not known. The section on downloads from
  SPEC-005 still lists what can break credentials; with the setting on that
  no longer holds for files with intact credentials, but no criterion asks
  to change it.
- Decided by Maurice: approved step 3.

## 2026-12-12 — SPEC-026 drafted

- Model: Claude Opus 5.5, Claude Code CLI
- Asked: draft SPEC-026, warning about or blocking downloads, with the
  section on downloads of SPEC-005 while SPEC-025's setting is on.
- Produced: `specs/SPEC-026-warn-or-block-downloads.md`, status draft. No
  code.
- Measured: nothing new; the spec rests on
  `docs/measurements/2026-12-11-safe-downloads.md`. Seen in the
  development ResourceSpace's source that `pages/view.php` calls the hook
  `renderbeforerecorddownload` before the download options.
- Reasoned: that this hook is also reached through a share link; to be
  measured in step 1, with other sizes, a count of left-out files in a
  collection, and sharing a collection.
- Decided by Maurice: approved drafting it. Approved SPEC-026 with its six
  proposals.

## 2026-12-12 — SPEC-026 step 1: the measurement

- Model: Claude Opus 5.5, Claude Code CLI
- Asked: step 1 of SPEC-026: where a warning can go, which sizes keep
  personal data, and which ways to download pass the hooks.
- Produced: `docs/measurements/2026-12-12-download-warning.md` and
  `tests/measurements/download-warning.sh`. No code of the plugin.
- Measured: see that document. The warning's hook is reached by every way to
  the resource page tried, before the download options; a share link
  passes `checkperm('a')` when an administrator made it; the smaller sizes
  measured hold none of the personal data found in the original; a
  collection's download page has a hook before the download; a shared
  collection and an offline job pass the hook of the collection download.
  The first run left two archives in ResourceSpace's temporary folder and a
  row of `user_collection`; they were removed, the script now removes them,
  and two more runs gave the same results and left nothing.
- Reasoned: from `check_access_key()`, why a share link has the sharing
  user's permissions; from `include/image_processing.php`, that previews are
  made with `-strip` by default. Not measured: `scr` and larger sizes.
- Decided by Maurice: approved SPEC-026, and with it this step.

## 2026-12-12 — SPEC-026 step 2: the setting and the warning

- Model: Claude Opus 5.5, Claude Code CLI
- Asked: step 2 of SPEC-026: the setting (off, warn, block) and the warning
  on the resource page.
- Produced: `include/guard.php`, the hook `renderbeforerecorddownload` in
  `hooks/view.php`, the choice on the setup page, the approved wording;
  `GuardTest.php` and `tests/integration/download-guard.sh`. The settings
  that are saved now hold three values; the helper of `UnchangedTest.php`
  checks that the third is off there.
- Measured: red first: every new unit test, and 21 checks of the integration
  test against the old code. The first green run of the integration test
  failed 17 checks: `pages/view.php` holds the resource number as an int,
  which the hook did not accept and the unit tests had not tried; a unit
  test was added (red), then the hook was fixed. Then all passed, and the
  full check. 12 mutations, run by hand: all caught.
- Reasoned: a share link counts as a user, never as an administrator,
  because it has the permissions of whoever made it (step 1). Block warns as
  warn does until step 3.
- Decided by Maurice: approved step 2.

## 2026-12-12 — SPEC-026 step 3: blocking, and amendment 1

- Model: Claude Opus 5.5, Claude Code CLI
- Asked: step 3 of SPEC-026: block the original of a file to review, leave
  it out of a collection's download, block what is not known; amendment 1.
- Produced: the block in `HookC2pa_checkAllModifydownloadpath()`, the
  collection filter in the new hooks `modifycollectiondownload` and
  `collectiondownloadmessage`, the file left out in
  `replacedownloadfile` as a second line, the texts; amendment 1 to
  SPEC-026 (what a collection's download says, and its wording). Tests in
  `GuardTest.php` and `tests/integration/download-guard.sh`.
- Measured: first, with the measurement script of step 1, that
  ResourceSpace makes no offline job for a shared collection (added to
  `docs/measurements/2026-12-12-download-warning.md`). Red first: the new
  unit tests (34 of 36 on the code of step 2), and 17 integration checks.
  Building it showed that ResourceSpace ends with a PHP error when every
  file of a zip is left out; the design moved the filter to the list of
  resources, before the page and the archive, which led to amendment 1. 14
  mutations, run by hand: 12 caught at first; of the other two, one gives
  the same behaviour (an unreadable state leaves every file out either
  way), and for the other a test was added that catches it.
- Measured: the full check failed twice on the integration test of this
  step, and passed when it ran alone. The cause, found by clearing parts of
  ResourceSpace's query cache one by one: ResourceSpace caches the
  collections a user may open for 30 minutes and clears that only through
  its own functions; the test linked the test user to a collection with
  SQL, just after `collection-report.sh` had filled that cache. The test
  and the measurement script now clear it. Then the full check passed.
- Reasoned: two guesses on the way were wrong and were not kept (the
  user's current collection, the cache of preferences).
- Decided by Maurice: approved step 3 and amendment 1.

## 2026-12-12 — SPEC-026 step 4: what the setup page says

- Model: Claude Opus 5.5, Claude Code CLI
- Asked: step 4 of SPEC-026 (AC9): the texts on the setup page.
- Produced: with warn or block, the line under the setting that names the
  ways to a file it does not stop; while unchanged downloads (SPEC-025) are
  on, a first line in the section on downloads that says so and that the
  rest is about the other files. Wording as approved in the spec. Tests in
  `GuardTest.php` and `tests/integration/download-guard.sh`. SPEC-026 set
  to implemented.
- Measured: red first: the 4 new unit tests, and 5 of the 6 new
  integration checks against the code of step 3 (the sixth checks that
  nothing shows when both are off). Then all passed. 7 mutations of the
  new code, run by hand: 7 caught.
- Reasoned: that `pages/setup.php` passes the setting of SPEC-025 is
  covered by the integration check only; it was not mutated.
- Decided by Maurice: approved step 4.

## 2026-12-12 — SPEC-027 drafted: a cleaned copy

- Model: Claude Opus 5.5, Claude Code CLI
- Asked: the draft of SPEC-027, the cleaned copy; no code.
- Produced: `specs/SPEC-027-cleaned-copy.md` (draft): a fourth choice of
  SPEC-026's setting, *clean*; a strict check of the copy before it is
  sent; blocked when in doubt; six open questions with proposals.
- Measured: nothing new. The design rests on the measurement of
  2026-12-11 (`docs/measurements/2026-12-11-safe-downloads.md`): what each
  way of cleaning leaves, and that the plugin's own checks missed some of
  it. The two ResourceSpace functions named were looked up in the source.
- Reasoned: that the check of AC3 catches every leftover is not yet
  shown; step 1 measures it on the same 41 test files.
- Decided by Maurice: to have the draft written.

## 2026-12-12 — SPEC-027 step 1: measuring a cleaned copy

- Model: Claude Opus 5.5, Claude Code CLI
- Asked: step 1 of SPEC-027: whether the proposed check of a cleaned copy
  catches every leftover, how long it takes, and whether ResourceSpace
  sends and removes a copy the plugin hands it.
- Produced: `tests/measurements/copy-check.py` (the check on the 41 test
  files of `clean-copy.py`, and `--time` for large files),
  `tests/measurements/copy-download.sh` (a temporary plugin in the
  development ResourceSpace), and
  `docs/measurements/2026-12-12-cleaned-copy.md`.
- Measured: no copy with a leftover passed the check (20 stopped, 17 clean
  copies passed, 4 TIFF of several pages blocked by design). Eight
  leftovers, unknown parts of a PNG or WebP, were stopped only by the
  check of the parts. The first run also stopped 16 clean copies, for
  tags ExifTool writes back with the orientation and colour space; they
  were added to the lists. ImageMagick 6 crashed on an original TIFF, so
  the original's size is read with ExifTool. Times: under a second for
  ordinary files, 18 seconds for a PNG of 237 MB. For one original,
  ResourceSpace does not remove the copy (in a collection it does); the
  plugin's own removal at the end of PHP worked, also for a download
  broken off. Part 3 was run twice with the same results.
- Reasoned: that checks 2, 4 and 5 guard against what the test set does
  not hold. The line of SPEC-027 that ResourceSpace removes a replacement
  file after sending it was reasoned, and is wrong for one original; the
  measurement says so, the acceptance criteria are not affected.
- Decided by Maurice: approved step 1.

## 2026-12-12 — SPEC-027 step 2: cleaning and the check, as functions

- Model: Claude Opus 5.5, Claude Code CLI
- Asked: step 2 of SPEC-027: the cleaning and the check of the copy (AC3,
  AC4) as functions, without a download; tests first.
- Produced: `plugin/c2pa_check/include/clean.php`
  (`c2pa_check_clean_copy()` and the five checks, with the lists of step
  1) and `tests/unit/CleanCopyTest.php` (50 tests). The PNG, WebP and TIFF
  test files are put together in the test, with fictitious values; a few
  stand-in programs play an ExifTool or ImageMagick that misbehaves. No
  hook uses the functions yet: nothing changes for a user.
- Measured: the tests failed first (the file did not exist), then passed
  on the host (PHP 8.5, ExifTool 13.55, ImageMagick 7) and in the
  ResourceSpace image (PHP 8.3, ExifTool 12.76, ImageMagick 6). Without the
  bundled verifier loaded, every copy failed, as it should; the check now
  loads it as SPEC-001 does. Ten mutations of the code: at first only five
  were caught, because the checks overlap; tests that let one check alone
  see a leftover (stand-in ExifTools) brought it to nine. The tenth, taking
  out SPEC-021's check of data after the image, cannot be caught: check 3
  already refuses anything after the end of the three formats SPEC-021
  reads. It is kept because AC3 names it.
- Reasoned: that the copy's name, random in ResourceSpace's temporary
  folder, cannot clash or be guessed; that ExifTool's own temporary file
  (`_exiftool_tmp`) must be removed as well when it is stopped (a test
  shows it).
- Decided by Maurice: approved step 2.

## 2026-12-13 — SPEC-026: the zip of an offline job was blocked

- Model: Claude Opus 5.5, Claude Code CLI
- Asked: while preparing SPEC-027 step 3, reading `pages/download.php`
  showed that a user fetches the zip of an offline collection job through
  the same page as one original, with the user's number where a resource's
  number is otherwise. Maurice asked for a test first, then the fix.
- Produced: a section in `tests/integration/download-guard.sh` that
  switches offline jobs on (as ResourceSpace's system configuration does),
  lets the test user download a collection through a job and fetch the
  zip; a unit case in `tests/unit/GuardTest.php`; in
  `include/guard.php`, `c2pa_check_guard_download_blocked()` leaves a file
  made for the user (`userfile`) alone.
- Measured: before the fix, with block, the user got HTTP 403 and the
  block page instead of the zip; the unit case failed as well. After it,
  the user gets the zip, without the files to review (the job had already
  left them out), and the integration test passes (84 checks).
- Reasoned: that leaving such files alone opens nothing: the only other
  job that writes one (`create_download_file`) makes a converted file,
  not an original, which SPEC-026 leaves as with off.
- Decided by Maurice: test first, then fix, as a step of its own before
  SPEC-027 step 3.

## 2026-12-13 — SPEC-027 step 3: the choice "clean" and one original

- Model: Claude Opus 5.5, Claude Code CLI
- Asked: step 3 of SPEC-027: the fourth choice of the setting, and the
  original of a file to review sent as a checked copy to a user and
  through a share link (AC1, AC2, AC4, AC6, AC8); tests first.
- Produced: the choice *clean* (`include/guard.php`, `levels.php`,
  `setup_page.php`, the two language files: "Clean", "Opschonen");
  `c2pa_check_guard_clean_download()`, which makes the copy in
  ResourceSpace's temporary folder and removes it at the end of the
  request; the hook `modifydownloadpath` sends it, with ResourceSpace's own
  writing and removing of metadata off for it, and sends the block page
  when no copy passes. `tests/unit/CleanDownloadTest.php`, a new unit test
  in `CleanCopyTest.php`, the four-option form in `GuardTest.php`, and
  `tests/integration/clean-download.sh` (28 checks). Until step 4 a
  collection is as with block.
- Measured: the integration test failed 13 checks against the old code.
  Against the new code it first failed: ResourceSpace's error handler
  does not honour PHP's `@`, so removing ExifTool's temporary file when it
  was not there gave ResourceSpace's error page. A unit test with a
  handler like ResourceSpace's showed it as well; the cleaning now checks
  before it removes, and lets any warning end in "no copy" (as
  `c2pa_check_guard_resource()` does). Then all 28 checks passed: a copy
  for a user, a share link and a file not yet checked, under the
  original's file name and with its pixels; the original for an
  administrator and after review; a TIFF of two pages blocked; nothing
  left in the temporary folder, also after a download broken off; the
  filestore unchanged. Mutations: four in the unit tests and the removal
  at the end of the request in the integration test were all caught. Ten
  copies left by the failed runs, made by this work, were removed.
- Reasoned: that turning off ResourceSpace's writing of metadata for the
  copy is required: it would otherwise write its own fields, which can
  hold personal data, back into it.
- Decided by Maurice: approved step 3.

## 2026-12-13 — SPEC-027 step 4: a collection

- Model: Claude Opus 5.5, Claude Code CLI
- Asked: step 4 of SPEC-027: in a collection's download, files to review
  in the four formats as checked copies, the others left out as with
  block, and the page saying how many of each (AC5); tests first.
- Produced: with *clean*, the hook `modifycollectiondownload` keeps the
  files to review that can be cleaned and counts them
  (`c2pa_check_guard_filter()`, `c2pa_check_guard_counts()`); the page
  says "Files downloaded as a copy without personal data in their
  metadata: %n." (Dutch: "Bestanden die worden gedownload als kopie
  zonder persoonsgegevens in de metadata: %n.") above the line of files
  left out. The hook `replacedownloadfile` gives ResourceSpace a checked
  copy of the original (`c2pa_check_guard_copy()`, shared with one
  original), and keeps ResourceSpace from writing its fields into it, for
  that file only. Unit tests in `CleanDownloadTest.php`; an AC5 section in
  `tests/integration/clean-download.sh` (38 checks), which also gets the
  file mode of the other integration tests.
- Measured: the unit tests failed 5 tests and the integration test 7
  checks against the old code; against the new code all pass: a copy in
  the zip of a user, of a shared collection and of an offline job; the
  page counts 2 copies and 1 file left out, in English and Dutch; the
  administrator gets every file as before; nothing left in the temporary
  folder; the filestore unchanged. All fields that ResourceSpace can
  write into a file are read-only in this ResourceSpace, so the test
  makes one writable for the section ("Named person(s)", XMP
  PersonInImage) and restores it. Six mutations in the unit tests were
  caught; in the integration test, letting ResourceSpace write into the
  copy put the field's value in it, in all three zips, and was caught.
- Reasoned: when the size asked for is not there, ResourceSpace may put
  the original in its place, but it then checks the right to that size,
  not the right to the original. A copy there could give a user who may
  only download previews a full-size file; so with *clean* a file to
  review is a copy only when the original is asked for, and any other
  size of it is left out, as with block (the scope: other sizes stay as
  in SPEC-026, which leaves such a file out of a collection). The page
  counts the copies before the zip is made, so a TIFF of two pages is
  counted and then left out without a word, as open question 4 accepted.
  Not changed: the text file that a collection's download can include
  lists ResourceSpace's fields of every file, as without this spec.
- Decided by Maurice: approved step 4.

## 2026-12-13 — SPEC-027 step 5: the texts; SPEC-027 implemented

- Model: Claude Opus 5.5, Claude Code CLI
- Asked: step 5 of SPEC-027: what a user and the administrator read with
  *clean* (AC7), in the words of open question 6; tests first.
- Produced: on the resource page, a user and a share link read, above
  the download options, "This file is downloaded as a copy without
  personal data in its metadata and without Content Credentials." (Dutch
  as in the spec) for a file to review or not yet checked in a format
  that can be cleaned; an administrator, and a file in another format,
  read the warning of block as before. On the setup page, with *clean*,
  what it does and what it cannot remove, above SPEC-026's ways not
  stopped. Unit tests in `CleanDownloadTest.php`; an AC7 section in
  `tests/integration/clean-download.sh`. SPEC-027's status is now
  implemented.
- Measured: the unit tests failed 3 tests and the integration test 7
  checks against the old code; against the new code all pass, in
  English and Dutch, the line before the download options. Four
  mutations (every mode, every format, an administrator, the setup line)
  were each caught.
- Reasoned: the resource page cannot know that a TIFF has two pages
  without reading the file on every view; such a file is said to be a
  copy and then blocked on download, as the setup page says.
- Decided by Maurice: approved step 5.

## 2026-12-13 — Measurement: signing a cleaned copy again

- Model: Claude Opus 5.5, Claude Code CLI
- Asked: before SPEC-029 and SPEC-030, measure whether c2patool can sign
  a cleaned copy again with the original as ingredient, what personal
  data stays, whether the plugin's verifier accepts it, and find out what
  an organisation needs for a certificate that is trusted.
- Produced: `tests/measurements/re-sign.py` and
  `docs/measurements/2026-12-13-re-signing.md`. No plugin code.
- Measured: c2patool 0.29.0 signed all 8 test files (JPEG, PNG, WebP,
  TIFF, and the signed test images D, I, J, E) with the original as
  parent, in 0.01 to 0.16 seconds; c2patool and the plugin's verifier
  call the results valid, with only the test signer untrusted. Redacting
  the original's assertions removed the creator, the GPS position and the
  thumbnails; the earlier signer's name, the earlier title and the text of
  the earlier action stay. Redacting actions is refused. A TIFF with the
  original as parent got a manifest of 18.9 MB, which the verifier
  refuses (limit 16 MiB); without thumbnails it is 2.5 MB and passes. A
  failed signing leaves an empty file. The plugin misses the earlier
  signer's name and an action's text, and reports a redacted thumbnail
  that is no longer there. c2patool is not in the ResourceSpace image.
- Reasoned: from the C2PA specification 2.2 and the CAI's pages, read by
  a research agent and summarised with sources in the report: redaction
  must be recorded in the claim and should be named in a `c2pa.redacted`
  action; a trusted signature needs a certificate from a CA on the C2PA
  Trust List, and a conforming product, which may mean the C2PA
  Conformance Program for the plugin. Not confirmed: whether a CA refuses
  a certificate to a product that is not conforming.
- Decided by Maurice: the measurement first, before version 0.1.0.

## 2026-12-13 — Prepare version 0.1: the README and the description

- Model: Claude Opus 5.5, Claude Code CLI
- Asked: prepare version 0.1 locally before signing again is built: the
  release check, the archive, the publication copy and the README;
  nothing published or tagged.
- Produced: the README describes the searches and the three download
  settings (unchanged, warn or block, clean), the requirement of
  ImageMagick's `identify` for clean, and two limitations: the ways to a
  file that warn, block and clean do not reach, and what a cleaned copy
  keeps and loses. The plugin's description on the Plugins page no longer
  says "Read-only", which no longer described what it does; it says that
  it never changes a resource file.
- Measured: a search of all tracked files except the proposal for private
  keys, local paths, personal addresses and business terms found only the
  authors' addresses of third-party packages in `composer.lock` and the
  licence option already known in SPEC-001. Full check with integration
  tests: exit 0.
- Reasoned: nothing further.
- Decided by Maurice: option B, version 0.1 first, then a decision on
  signing again.

## 2026-12-13 — SPEC-028: earlier signers, action texts and redacted parts

- Model: Claude Opus 5.5, Claude Code CLI
- Asked: a spec that repairs what the re-signing measurement found wrong in
  the plugin's manifest findings, as the first step towards signing again.
- Produced: SPEC-028 (approved): a category for the name of an earlier
  signer, one for the text of a recorded action, and no finding for a
  thumbnail whose assertion was redacted; rules version 7; fixtures J and K.
- Measured: on two files of the measurement, with the bundled verifier
  v0.13.0 in the development container, the verifier's `evidence()` gives a
  certificate chain for the active manifest and every ingredient manifest,
  and `toCrJson()` gives each claim's `redacted_assertions`, including the
  redacted ingredient thumbnail that `toArray()` still references.
- Reasoned: that `evidence()` covers every ingredient manifest in other
  files too; to be measured on the corpus in step 1.
- Decided by Maurice: SPEC-028 approved with the proposed wording and
  levels, action texts in the active manifest reported too, the redactions
  read from `toCrJson()`, and the number 028 taken from the links spec.

## 2026-12-13 — SPEC-028 step 1: measure the corpus

- Model: Claude Opus 5.5, Claude Code CLI
- Asked: measure on the verifier's corpus what SPEC-028 relies on, before
  any code: earlier signers in `evidence()`, action descriptions,
  redactions, and the time of `toCrJson()`.
- Produced: `tests/measurements/earlier-signers.py` (counts and times only;
  reads the corpus file by file from the verifier repository at a tag, as
  its export rules keep tests out of `git archive`) and
  `docs/measurements/2026-12-13-earlier-signers.md`.
- Measured: 34 files at `v0.13.0`. 17 earlier manifests in 11 files; 16
  have a certificate in `evidence()`, all 16 with an organisation or a
  name; the one without is in a test file whose claim is damaged on
  purpose. One action description, in the active manifest of the Pixel 10
  file. No redactions. `toCrJson()` at most 3 ms per file.
- Reasoned: the gap for a damaged earlier version is acceptable under
  SPEC-028 AC6; redactions must be tested with fixtures.
- Decided by Maurice: the measurement (akkoord).

## 2026-12-13 — SPEC-028 amendment 1 and step 2: fixtures K and L

- Model: Claude Opus 5.5, Claude Code CLI
- Asked: correct the fixtures' letters (J was taken) and make the two
  fixtures SPEC-028 needs.
- Produced: SPEC-028 amendment 1 (fixtures K and L). `make-fixtures.sh`
  makes a second test signer whose certificate names a fictitious person,
  K (a parent signed by it, with a `c2pa.edited` description naming that
  person, as ingredient of a new signed file) and L (I as ingredient, the
  ingredient thumbnail in I's manifest redacted, with a `c2pa.redacted`
  action). All fixtures were made again together, as the script does; the
  README lists K, L and the new signer.
- Measured: c2patool 0.29.0 and the bundled verifier v0.13.0 both give
  `Valid` with only `signingCredential.untrusted` for K and L. c2patool
  shows K's earlier signer and the description, and lists L's redaction in
  the claim's `redacted_assertions`, showing I's ingredient without a
  thumbnail; the verifier gives `evidence()` for every manifest of both.
  Full check with integration tests on the new fixtures: exit 0.
- Reasoned: nothing further.
- Decided by Maurice: amendment 1 and step 2 (akkoord).

## 2026-12-13 — SPEC-028 amendment 2 and step 3: earlier signers

- Model: Claude Opus 5.5, Claude Code CLI
- Asked: report the organisation and name of the signer of an earlier
  version as the category `earlier_signer`, without storing the name; rules
  version 7.
- Produced: SPEC-028 amendment 2 (fixture I gains `earlier_signer`; AC1 and
  AC2 contradicted each other). `c2pa_check_signer_of()` and
  `c2pa_check_signers()` read the leaf certificate of every manifest in the
  verifier's `evidence()`; `c2pa_check_manifest_findings()` takes them and
  adds `signer.organization` and `signer.name` at `ingredient_manifest`.
  Tests: `tests/unit/EarlierSignerTest.php` (15) and
  `tests/integration/earlier-signers.sh` (fixture K: the row, cron from
  version 6, no values); the tests that state the current rules version
  now say 7. The level, the wording and the display follow in step 6
  (a fixed test ties every category with a level to the report and its
  wording); until then the finding is stored and not shown.
- Measured: before the code, 4 errors and 13 failures in the unit tests and
  5 failures in the integration test. Mutations: counting the active
  signer, counting an empty part, not passing the signers, not cleaning,
  and dropping the parse guard are each caught. `openssl_x509_parse()`
  gives false without a warning for what does not parse, on PHP 8.3 and
  8.5, so no error handler was kept. The first full check failed on
  phpcs, phpstan, one test still stating version 6, and `after-image.sh`:
  its cron step ran while 7,540 rows of the development installation still
  had version 6, and cron took others first; after cron had brought them
  all to 7 it passed alone. Second full check with integration tests:
  exit 0.
- Reasoned: an upgrade makes cron check every privacy row once more, as at
  every earlier rules version.
- Decided by Maurice: amendment 2 and step 3 (akkoord).

## 2026-12-13 — SPEC-028 step 4: action texts

- Model: Claude Opus 5.5, Claude Code CLI
- Asked: report an action's description, in any manifest, as the category
  `action_text`, without reading it for names or storing it.
- Produced: in `c2pa_check_manifest_found()`, a non-empty string
  `description` of an action in `c2pa.actions` or `c2pa.actions.v2` (any
  instance) gives `action_text` / `action.description` at `manifest` or
  `ingredient_manifest`. Rules version stays 7 (not released between steps
  3 and 4). Tests: `tests/unit/ActionTextTest.php` (8; the active
  manifest's shape is that of the Pixel 10 corpus file, which is not in
  this repository) and fixture K's action text in
  `tests/integration/earlier-signers.sh`.
- Measured: before the code, 4 unit failures and 1 integration failure.
  Mutations: no trim, the v1 label left out, the instance suffix kept, the
  active manifest only, and the item left out of the order are each
  caught. Full check with integration tests: only phpcs failed (line
  layout in the new test); after the fix the quick check passes, exit 0;
  the integration tests had passed with the same plugin code.
- Reasoned: nothing further.
- Decided by Maurice: step 4 (akkoord).

## 2026-12-13 — SPEC-028 step 5: redacted thumbnails

- Model: Claude Opus 5.5, Claude Code CLI
- Asked: a thumbnail whose assertion a claim lists as redacted is no
  longer reported; when the redactions cannot be read, report as before.
- Produced: `c2pa_check_redacted()` reads the `redacted_assertions` of
  every claim (`claim.v2` or `claim`) in the verifier's `toCrJson()`;
  what is not JSON, has no list of manifests, or is not a list of strings
  gives nothing for that part. `c2pa_check_redacted_of()` gives nothing
  when `toCrJson()` throws a JsonException, so the verdict still stands.
  `c2pa_check_manifest_findings()`, `c2pa_check_manifest_found()` and
  `c2pa_check_earlier_versions()` take the list; an ingredient or claim
  thumbnail whose identifier is in it is not counted. Rules version stays
  7. Tests: `tests/unit/RedactedThumbnailTest.php` (22, including fixtures
  L and I through the verifier) and fixture L in
  `tests/integration/earlier-signers.sh`. The spec's interface sketch
  named a function that takes the report; the plugin takes the crJSON
  text instead, so the odd shapes can be tested without a report. The
  values page passes the redactions with the signers in step 6.
- Measured: the verifier's `toArray()` gives every thumbnail identifier as
  an absolute URI, and the crJSON's `redacted_assertions` of fixture L
  holds exactly the identifier of the parent's ingredient thumbnail. Before
  the code, 11 errors and 4 failures in the unit tests and 1 failure in
  the integration test. Mutations: the list not passed on, the list check
  dropped, the v1 claim not read, the list not passed in the verification,
  no catch, the claim thumbnail ignoring the list, and every thumbnail with
  an identifier dropped are each caught. Full check with integration
  tests: all passed, exit 0.
- Reasoned: a thumbnail the claim has redacted is no longer in the file;
  reporting it would send an administrator looking for nothing. Exact
  string comparison misses a relative entry; that is reported as before
  (a false finding over a missed one).
- Decided by Maurice: step 5 (akkoord).

## 2026-12-13 — SPEC-028 step 6: levels, wording and display; implemented

- Model: Claude Opus 5.5, Claude Code CLI
- Asked: give `earlier_signer` and `action_text` their levels and approved
  wording, show them in the panel, report, CSV and search, and let the
  values page read the earlier signers and leave out redacted thumbnails;
  then fill the spec's Traceability.
- Produced: both categories in `C2PA_CHECK_PROFILES` (earlier_signer
  medium/high, action_text low/medium) and `C2PA_CHECK_REPORT_CATEGORIES`;
  the English and Dutch strings as approved; the panel, report, CSV and
  search follow from those lists. `c2pa_check_manifest_values()` passes
  the signers and the redactions as the upload does. README: the two
  kinds in the list of what the panel shows. Tests:
  `tests/unit/EarlierSignerDisplayTest.php` (8), the tables in
  `tests/unit/LevelsTest.php`, the lists in `tests/lib/report.sh` and
  `tests/integration/search.sh` (19 searches), and the pages of fixture K
  in `tests/integration/earlier-signers.sh` (panel in English and Dutch, a
  user sees nothing, report, CSV, search by kind, values page). SPEC-028
  status implemented, Traceability filled.
- Measured: before the code, 1 error and 9 failures in the unit tests and
  13 failures in the integration test. A check that searching by level
  medium finds K passed before the code (K also has a thumbnail, medium)
  and was dropped as saying nothing; `search.sh` compares every level
  search with the report. Mutations: the values page without signers or
  without redactions, a different level in either profile, action_text
  left out of the report, and a changed Dutch advice are each caught. The
  first full check with integration tests failed in two older tests: the
  CSV line of fixture I in `earlier-versions.sh` now ends with
  `earlier_signer` (amendment 2), and `people-places.sh` looked for `ext:`
  as a sign of a value, which is in the category name `action_text`; it
  now looks for fixture J's own keys. Both pass alone. The second full
  check failed in `privacy-metadata.sh` AC16: the test drops the column
  `rules_version` (AC15), so every row of the development library (about
  8,400) is outdated, and one cron run before the test's own did not
  reach them all; G and D, the newest, were not rechecked. One cron run,
  timed by hand, did 1,738 rows in 69 seconds; verifying one fixture takes
  1 to 3 ms, of which the signers and the crJSON together under 0.5 ms, so
  the new code is not the cause. The test now runs cron until no row of
  older rules is left that cron would select (at most 10 runs) and prints
  what is left; it needed two. Third full check with integration tests:
  all passed, exit 0.
- Reasoned: the panel, search and values page take their categories from
  the level table, so no page code changed.
- Decided by Maurice: step 6 (akkoord).

## 2026-12-14 — SPEC-029 drafted and approved

- Model: Claude Opus 5.5, Claude Code CLI
- Asked: draft SPEC-029, the first of the two signing specs: c2patool and
  the organisation's key set up, and SPEC-027's cleaned copy signed as a
  new manifest of the organisation.
- Produced: `specs/SPEC-029-sign-a-cleaned-copy.md`: a fifth download
  choice, *clean and sign*; the paths of c2patool, the certificate chain
  and the key in ResourceSpace's `include/config.php` only, the setup page
  showing the state read-only; the plugin passes the key's path and never
  reads its content; a check of the signed copy before it is sent, and a
  block when anything fails; no link to the original (SPEC-030), no
  external signer and no time-stamp (later specs). Five steps, the first a
  measurement; the download of c2patool for the development image is
  asked for separately.
- Measured: nothing new; the spec rests on
  `docs/measurements/2026-12-13-re-signing.md`.
- Reasoned: a program or key path set through a web page would let anyone
  who can save the setup page run a program or read a file of their
  choice, so the paths are server configuration only.
- Decided by Maurice: SPEC-029 approved, open questions as proposed.

## 2026-12-14 — SPEC-029 step 1: measuring the signing of a cleaned copy

- Model: Claude Opus 5.5, Claude Code CLI
- Asked: measure, without code of the plugin, what c2patool puts in a new
  manifest of the organisation, which certificates and keys it signs
  with, how it fails, how long it takes, and whether it runs in the
  ResourceSpace image (downloads of the Rust image and of c2patool's
  sources approved by Maurice).
- Produced: `tests/measurements/sign-copy.py` and
  `docs/measurements/2026-12-14-signing-a-copy.md`.
- Measured: with a title, a signed copy of each format holds only the
  claim fields, a `c2pa.opened` action and a bare ingredient (format,
  instance ID, relationship) besides the hard binding, nothing of the
  host, the same pixels, and the plugin finds nothing in it; without a
  title c2patool writes the output file's name as the title. c2patool
  refuses a certificate without EKU, with anyExtendedKeyUsage or with
  serverAuth only, but signs with timeStamping only. P-256, P-384, P-521,
  Ed25519 and RSA 2048 sign; a key that does not fit the algorithm, the
  certificate's dates or the certificate itself is refused, four times
  leaving an empty output file. Large files: signing at most 0.36 s, the
  plugin's check at most 1.19 s. c2patool 0.29.0 built from crates.io
  (sources 328 MB) runs in the ResourceSpace image (aarch64) and signs
  there; the GitHub release builds for Linux stop at 0.27.23, x86_64 only,
  not measured.
- Reasoned: the plugin must always give a title; it should refuse a
  timeStamping- or OCSPSigning-only certificate under §14.5.1.1 although
  c2patool accepts it; a test signature on the setup page is cheap.
- Decided by Maurice: step 1 and the downloads (akkoord).

## 2026-12-14 — SPEC-029 step 2: whether signing works, on the setup page

- Model: Claude Opus 5.5, Claude Code CLI
- Asked: c2patool in the development image; the three paths in
  ResourceSpace's configuration file; the checks of AC2 in order; a
  read-only section on the setup page; test signers made only during the
  tests, outside the web folder; tests first.
- Produced: `include/sign.php` (configuration, the state with the first
  failing check, the certificate's purpose, the algorithm for the key, a
  test signature that is verified and removed), `c2pa_check_render_signing`
  in `include/setup_page.php`, the section in `pages/setup.php`, English and
  Dutch texts, a build stage for c2patool 0.29.0 in `docker/Dockerfile`
  (Rust image pinned by digest; development only),
  `tests/unit/SigningStateTest.php` (42 tests),
  `tests/unit/SigningSetupPageTest.php` (5 tests) and
  `tests/integration/signing-setup.sh`.
- Measured: red first: the unit tests 40 errors (no `include/sign.php`),
  the integration test 18 of 30 checks failing (c2patool not in the image,
  no section). Green afterwards on PHP 8.5 and 8.3 (one test skipped as
  root). Thirteen mutations of `include/sign.php` caught, one (a CA
  certificate with every other property of a signer) only after a test was
  added for it; leaving the section out of the page fails 16 integration
  checks. The first full check failed on PHP 8.3 only: OpenSSL 3.0 there
  lacks `x509 -not_before`, and root reads a key with mode 000; the tests
  now use `openssl ca -startdate` and skip that one check as root. Full
  check with integration: all checks passed.
- Reasoned: `openssl_x509_parse` is used because `openssl_x509_read` warns
  on an unreadable chain; Ed25519 is recognised from the public key because
  PHP 8.3 gives it no key type; the key's path is resolved (realpath) before
  comparing with the web folder, so a link from outside does not hide it;
  the page shows the certificate's organisation, name and end date, never a
  path or anything of the key.
- Decided by Maurice: step 2 (akkoord).

## 2026-12-14 — SPEC-029 step 3: signing a cleaned copy, and the check after signing

- Model: Claude Opus 5.5, Claude Code CLI
- Asked: signing SPEC-027's cleaned copy and the check of AC4 as
  functions, without a setting or a download yet; on any failure nothing
  is given and nothing of c2patool's error output is shown or logged
  (AC5); tests for JPEG, PNG, WebP and TIFF first.
- Produced: in `include/sign.php`, `c2pa_check_sign_copy` (writes the
  manifest definition and settings in a folder of its own, runs c2patool,
  removes the folder and a failed result in every case) and the check
  `c2pa_check_signed_passes`: c2patool without an error and a non-empty
  file; exactly one manifest, valid or trusted, no failure but
  `signingCredential.untrusted`; the leaf certificate byte for byte the
  configured one; the fixed list (`c2pa_check_manifest_fixed`); nothing
  the plugin's manifest and file checks find; the copy's parts plus only
  the Content Credentials part (`c2pa_check_parts`); the same pixels
  (ImageMagick's pixel signature). `c2pa_check_verify_stream` split so
  that the report is verified once (`c2pa_check_verification_summary`).
  `tests/unit/SignCopyTest.php` (41 tests).
- Measured: what c2patool adds to a cleaned copy, per format: a JPEG's
  APP11 segment, a PNG's `caBX` chunk, a WebP's `C2PA` chunk, a TIFF's tag
  52545, every other part in the same order; no tags but the JUMBF and
  CBOR of the manifest; the same pixel signature. Red first: 21 errors (no
  `c2pa_check_sign_copy`). Green on PHP 8.5 and 8.3. Mutations: 26 of 30
  caught; the status check and the check of the failure codes each catch
  what the other lets through (both removed: caught); the check for an
  empty file and the count of manifests are caught by later checks, and the
  manifest findings cannot be reached past the fixed list; all kept as
  AC4 asks. Two tests were rewritten because they changed the copy itself
  or failed on another check than the one they meant. Full check with
  integration: all checks passed.
- Reasoned: the check compares the certificate itself, not its names, so a
  second certificate with the same organisation and name does not pass;
  the parts are compared in order, so anything c2patool adds besides its
  own part is refused.
- Decided by Maurice: step 3 (akkoord).

## 2026-12-14 — SPEC-029 step 4: the choice "clean and sign", one original and a collection

- Model: Claude Opus 5.5, Claude Code CLI
- Asked: the fifth choice of SPEC-026's setting, saved only while signing
  works; a user or a share link gets the cleaned copy signed with the
  organisation's certificate, an administrator the original; a
  collection as SPEC-027; blocked when signing stops working or fails;
  nothing left behind. Integration tests first.
- Produced: `clean_sign` in `c2pa_check_guard_mode`, with
  `c2pa_check_guard_cleans` where SPEC-027 asked for "clean";
  `c2pa_check_guard_sign` signs the cleaned copy after AC2's checks without
  the test signature (signing the copy is that test) and removes the
  unsigned copy at once; `c2pa_check_settings_to_save` saves the choice only
  while signing works; the setup page offers it disabled otherwise, with
  the reason, and says that files to review are blocked when it was chosen
  and signing stopped working; the state of signing is now read before
  saving. Three English and Dutch strings for AC1 (the option's label as
  approved in the spec; the other texts follow in step 5).
  `tests/unit/CleanSignSettingTest.php` (7 tests) and
  `tests/integration/sign-download.sh`.
- Measured: red first: 7 of 7 unit tests, 19 integration checks. Green
  afterwards, on PHP 8.5 and 8.3. Six unit mutations and five integration
  mutations (no signing for one original or for a collection, the
  unsigned copy kept, the state of signing ignored, clean and sign not
  blocking) all caught. The signed copy a user downloads is, for c2patool
  on the host, Valid with one manifest, title `image.jpg` or `image.png`,
  the plugin as generator, the test signer's name, and only
  `signingCredential.untrusted`; same pixels as the original, none of its
  personal data. Full check with integration: all checks passed.
- Reasoned: the choice stays saved when signing stops working, so that
  files to review are blocked rather than sent as unsigned copies (open
  question 2).
- Decided by Maurice: step 4 (akkoord).

## 2026-12-14 — SPEC-029 step 5: the texts; SPEC-029 implemented

- Model: Claude Opus 5.5, Claude Code CLI
- Asked: the texts of AC8 in the words approved in the spec, and the
  section on signing moved below the setting on the setup page, because
  the approved text speaks of "the certificate below".
- Produced: the resource page tells a user and a share link that the
  original is downloaded as a copy "with Content Credentials of" the
  organisation in the certificate (its name when it has none); when
  signing does not work it warns as with block. The setup page, with
  clean and sign, says what it does, that the copy does not refer to the
  original, and that a test or self-made certificate shows an unknown
  signer; the section on signing now follows the setting. README: the
  choice, what it needs (c2patool, chain and key, the paths in
  `include/config.php`), its limits and who sees the certificate's names.
  `tests/unit/CleanSignTextsTest.php` (5 tests) and an AC8 part in
  `tests/integration/sign-download.sh`. SPEC-029 status implemented,
  traceability filled.
- Measured: red first: 4 of 5 unit tests, 8 integration checks. Green
  afterwards. Three unit mutations and two integration mutations (the
  resource page still promising a signed copy when signing does not work;
  never naming the organisation) caught. Full check with integration: all
  checks passed.
- Reasoned: the resource page checks signing without the test signature,
  so that it does not promise a signed copy of a file that will be
  blocked, and stays quick.
- Decided by Maurice: step 5, and the section on signing below the
  setting (akkoord).

## 2026-12-14 — SPEC-030 drafted and approved: link a signed copy to the original

- Model: Claude Opus 5.5, Claude Code CLI
- Asked: clean up what the measurements of SPEC-029 left behind (the Rust
  image, the build volume, the probe certificates), and draft SPEC-030.
- Produced: `specs/SPEC-030-link-to-the-original.md`: a setting "link to
  the original", off by default, under clean and sign; the original as
  the parent ingredient of the signed copy, every assertion redacted that
  the specification lets be redacted, each with a `c2pa.redacted` action;
  linked only when the original is valid or trusted and the plugin finds
  nothing in what stays beyond earlier signers and titles, otherwise
  SPEC-029's unlinked copy; the check after signing extended for the
  ingredient; five steps, the first a measurement.
- Measured: nothing new; the spec rests on
  `docs/measurements/2026-12-13-re-signing.md` (way *candidate*).
- Reasoned: redacting everything that can be redacted does not depend on
  the plugin's checks being complete; a failed linked copy blocks rather
  than falling back silently, so that a fault in signing is seen.
- Decided by Maurice: SPEC-030 approved, open questions as proposed;
  the clean-up.

## 2026-12-14 — SPEC-030 step 1: measure linking a signed copy to the original

- Model: Claude Opus 5.5, Claude Code CLI
- Asked: measure, before any code, what c2patool in the development image
  makes of a cleaned copy signed with the original as parent ingredient and
  the original's assertions redacted.
- Produced: `tests/measurements/link-original.py` and
  `docs/measurements/2026-12-14-link-to-the-original.md`.
- Measured: 15 originals (four formats, a large JPEG, fixtures C, D, E, E
  changed, F, I, J, K, L): all signed and Valid for c2patool and the
  verifier, pixels the copy's, the original unchanged; 5 to 86 ms.
  c2patool redacts no ingredient assertion and refuses what the original
  already redacted; it adds `c2pa.opened` in its own actions assertion
  and refuses it in the given one, leaving a full output file on that
  error. What stays: earlier signer, earlier title, and in six of fifteen
  the action description. An invalid or expired original gives a Valid
  copy; its failures are only in the ingredient's validationResults.
- Reasoned: consequences for AC2, AC3 and AC5 (section 6 of the report).
- Decided by Maurice: step 1 as proposed.

## 2026-12-14 — SPEC-030 step 2: the setting "link to the original"

- Model: Claude Opus 5.5, Claude Code CLI
- Asked: the setting and the setup page (SPEC-030 AC1).
- Produced: `c2pa_check_link` ('on'/'off', off by default), saved by
  `c2pa_check_settings_to_save()` only with clean and sign while signing
  works, kept otherwise and always saved with the other settings; on the
  setup page a checkbox under the downloads choice, disabled and not sent
  otherwise, always with the text that names what recipients of a linked
  copy can read (English and Dutch, the approved wording). Tests:
  `tests/unit/LinkSettingTest.php`, `tests/integration/link-setting.sh`.
  Four earlier tests (SPEC-025, SPEC-026, SPEC-027, SPEC-029) compared the
  complete saved settings; they now include the new key, off.
- Measured: seen red (unit: 11 failures; integration: 18), then green.
  Mutations: 10 of 10 in levels.php and setup_page.php caught by the unit
  tests, 2 of 2 in pages/setup.php by the integration test. The full
  check (`tools/check.sh --integration`) passed except clean-download.sh,
  which compared the whole stored settings; with the new key it passes.
  A first unit run crashed PHP (exit 139): a test helper called itself
  after a careless replacement; fixed in the test.
- Reasoned: a disabled checkbox sends no hidden "off", so switching to
  clean and sign does not overwrite a stored "on".
- Decided by Maurice: step 2 as proposed.

## 2026-12-14 — The time per check, and when the integration tests run

- Model: Claude Opus 5.5, Claude Code CLI
- Asked: show the time of each check; the full check takes about 20
  minutes per step.
- Produced: `tools/check.sh` reports the time of each step and, at the
  end, all steps by time, slowest first, with the total.
- Measured: without `--integration`: 193 s in all, of which PHPUnit on the
  host 95 s and on PHP 8.3 79 s. The 37 integration scripts make up the
  rest of the about 20 minutes of a full check; their times show in the
  next full run.
- Reasoned: the integration scripts share one ResourceSpace and its
  plugin settings, so they cannot run in parallel.
- Decided by Maurice: from SPEC-030 step 3 on, each step runs
  `tools/check.sh` without `--integration` plus the integration scripts
  the step touches; the full `tools/check.sh --integration` runs at the
  last step of each spec and before a release. Also: cross-file
  linkability becomes SPEC-031, after SPEC-030; the report for the privacy
  officer becomes SPEC-032.

## 2026-12-14 — SPEC-030 step 3: signing with the link, and the check after it

- Model: Claude Opus 5.5, Claude Code CLI
- Asked: sign a cleaned copy with the original as parent ingredient and
  its assertions redacted, and check the result (SPEC-030 AC3, AC4, AC5),
  as functions; not yet used by the downloads.
- Produced: in `include/sign.php`: `c2pa_check_sign_linked()` ('linked'
  with the path, 'unlinkable', or 'failed'); `c2pa_check_original_link()`
  (only valid or trusted originals); `c2pa_check_redactable()` (all
  assertions the claims list except actions, ingredients and hard
  bindings, and except what was already redacted);
  `c2pa_check_manifest_linked()` (the new manifest: SPEC-029's claim,
  exactly these redactions, the opening created, the redaction actions
  gathered with reason c2pa.PII.present, the ingredient parentOf without a
  thumbnail and failing at most on an untrusted signer). SPEC-029's
  signing and check were split so that both share them
  (`c2pa_check_sign_run()`, `c2pa_check_signed_result()`,
  `c2pa_check_claim_fixed()`, `c2pa_check_claim_urls()`,
  `c2pa_check_opened_fixed()`); `c2pa_check_sign_copy()` and
  `c2pa_check_signed_passes()` behave as before. Tests:
  `tests/unit/LinkedCopyTest.php` (46).
- Measured: seen red (45 errors: the functions did not exist), then green;
  SignCopyTest unchanged and green. Mutations: 20; in the end 19 caught; L7 (a
  finding in the new manifest of a linked copy) survives: the fixed list
  refuses such a manifest first, so the line is defence in depth. One
  survivor (L5, the number of manifests) led to a test that calls the
  check directly; another (L19) showed a redundant condition, removed.
  `tools/check.sh` (without integration tests, as now agreed): all passed,
  234 s. No integration script touches this step.
- Reasoned: the plugin's findings are checked last, so that "unlinkable"
  means everything else passed and only what stays of the original is
  more than allowed; a finding in the copy itself or in the new manifest
  is a failure.
- Decided by Maurice: step 3 as proposed.

## 2026-12-14 — SPEC-030 step 4: which downloads get the linked copy

- Model: Claude Opus 5.5, Claude Code CLI
- Asked: use the linked copy for downloads of one original and of a
  collection (SPEC-030 AC2, AC5, AC6, AC7).
- Produced: `c2pa_check_guard_links()` (clean and sign with the link on);
  `c2pa_check_sign_download()` in `include/sign.php`: linked when the
  original can be linked, SPEC-029's signed copy when it cannot, null when
  signing fails, also when a linked copy failed; `c2pa_check_guard_copy()`
  and `c2pa_check_guard_sign()` pass the original when the setting says
  so, so that a single download and a collection's zip both use it.
  Tests: `tests/unit/LinkDownloadTest.php` (14),
  `tests/integration/link-download.sh`.
- Measured: seen red (unit: 14 errors; integration: 7 failures where the
  unlinked copy came), then green. The first red run showed that a PNG's
  location in the file is lost when c2patool signs it, so the made
  originals carry their location in the Content Credentials as well.
  Mutations: 4 of 4 unit, 3 of 3 integration caught. `tools/check.sh`
  (without integration) passed, 233 s; the integration scripts this step
  touches passed: link-download.sh (30 s), sign-download.sh (48 s),
  clean-download.sh (26 s), download-guard.sh (8 s).
- Reasoned: the decision sits in one function both download paths call,
  so a collection cannot behave differently from a single download.
- Decided by Maurice: step 4 as proposed.

## 2026-12-14 — SPEC-030 step 5: the texts, and SPEC-030 implemented

- Model: Claude Opus 5.5, Claude Code CLI
- Asked: the texts of SPEC-030 AC8 on the resource page, the panel and
  the setup page, the README, and finishing the spec.
- Produced: `c2pa_check_link_prediction()` (linked, or why not: no
  Content Credentials, not valid, an action text) from what the plugin
  stored, `c2pa_check_guard_link_prediction()` for a resource, and
  `c2pa_check_render_link_panel()` in `include/guard.php`; a linked
  variant of the resource page's line for users and share links; the
  panel's line for administrators (`c2pa_check_view_link()` in
  `hooks/view.php`); the setup page's text on clean and sign without "The
  copy does not refer to the original." while the link is on; English
  and Dutch strings; a README section and the privacy note. SPEC-030 set
  to implemented, with its traceability. Tests:
  `tests/unit/LinkTextsTest.php` (25), AC8 in
  `tests/integration/link-download.sh`.
- Measured: seen red (unit: 22 errors, 2 failures; integration: 10
  failures), then green. Mutations: 6 of 6 unit, 3 of 3 integration
  caught. The full `tools/check.sh --integration` passed (1019 s). In
  Chrome, logged in as administrator: the setup page, the panel of a
  linkable file ("gekoppeld aan het origineel") and of a file with an
  action text ("zonder koppeling: de tekst van een eerdere actie …"). The
  panel's line stood 9 px left of the rest; one CSS rule aligns it, seen
  in Chrome, and `tools/check.sh` (without integration) passed again. The
  user's resource page and the share link were checked by the
  integration test, not in Chrome.
- Reasoned: the panel and the resource page predict from stored data;
  the download decides after signing and checking, so a prediction that
  is wrong gives the unlinked copy, never an unchecked one.
- Decided by Maurice: the wordings and step 5 as proposed.

## 2026-12-14 — SPEC-031 drafted and approved: files that can be tied to one camera or one signer

- Model: Claude Opus 5.5, Claude Code CLI
- Asked: draft the spec for linkability across files, from the handoff
  note of 2026-12-13.
- Produced: `specs/SPEC-031-linkability.md`: keyed fingerprints
  (HMAC-SHA-256) of camera and lens serial numbers and of signer
  certificates, made during the existing scan; the panel, a search
  `!c2pasame:<resource>`, groups in the report of the library and of a
  collection, and the setup page; nine acceptance criteria.
- Measured: nothing run. A web search on 2026-12-14 found no existing tool
  that reports this for files with Content Credentials.
- Reasoned: from ResourceSpace 11.0's source: `rsEncrypt()` derives its
  keys from `$scramble_key` with `hash_hmac()`, `pages/setup.php` writes a
  random one of 64 characters, and the default is `abcdef123`; so a key
  derived the same way needs no new secret, and the default must count as
  no key. A plain hash of a serial number could be reversed by trying all
  numbers; a keyed one cannot without the configuration file.
- Decided by Maurice: SPEC-031 approved; serial numbers and signer
  certificates first; the key derived from `$scramble_key`.

## 2026-12-14 — SPEC-031 step 1: what can be compared, and how fast

- Model: Claude Opus 5.5, Claude Code CLI
- Asked: measure, before building, which serial numbers and certificates
  the scan sees, whether the verifier gives each signer's certificate, which
  placeholder numbers occur, and how fast the group queries are.
- Produced: `tests/measurements/linkability.py`;
  `docs/measurements/2026-12-14-linkability.md`. No code of the plugin.
  The untracked handoff note on linkability was deleted on Maurice's word,
  now that SPEC-031 holds it.
- Measured: the scan's own functions give every serial number with its
  item, in the file, the active manifest and an ingredient's manifest; the
  verifier's evidence gives the leaf certificate of every manifest, earlier
  ones too. The same number came in three spellings; a placeholder came as
  the number 0; a PNG's EXIF was gone after signing. In a table of 90,000
  rows for 60,000 resources: the panel and the search below what the route
  can show, a report of 5,000 resources about 20 ms, the library's report
  about 0.28 s and its CSV about 0.2 s (two runs).
- Reasoned: normalise to upper case without spaces, after turning a scalar
  into a string; drop values of only zeros or without a letter or digit
  (a real number can start with zeros); put the kind (body, lens,
  certificate) in the fingerprint; one row per resource, kind and
  fingerprint. No cache is needed.
- Decided by Maurice: step 1 as proposed; delete the handoff note.

## 2026-12-14 — SPEC-031 step 2: the key and the fingerprints in the scan

- Model: Claude Opus 5.5, Claude Code CLI
- Asked: make and store the keyed fingerprints of serial numbers and
  signer certificates during the existing scan (SPEC-031 AC1, AC2, AC3,
  AC7, AC8).
- Produced: `include/linkability.php` (the key derived from
  `$scramble_key`, none for a blank one or ResourceSpace's default; serial
  numbers in one spelling, placeholders dropped; body or lens by the item;
  the leaf certificates from the verifier's evidence; one HMAC-SHA-256 row
  per kind and value); table `c2pa_check_link` with an index on kind and
  fingerprint; column `link_key` in `c2pa_check_privacy`; the verifier's
  summary gives the manifests' values in memory; the scan stores the
  fingerprints before its row, a failure leaves the key's id empty;
  `c2pa_check_store_links()`; the rules version 8; a cron selection for
  rows scanned under another key or none; the delete hook. Tests:
  `tests/unit/LinkFingerprintTest.php` (38),
  `tests/integration/link-fingerprints.sh`; the tests that named rules
  version 7, the plugin's writes or its tables updated.
- Measured: seen red (unit: 38 errors; integration: 18 failures), then
  green. The first integration run showed that MariaDB, outside strict
  mode, cuts a too long value short instead of refusing it; the test
  now refuses rows with a constraint. Mutations: 14 of 14 unit, 2 of 2
  integration caught. A first mutation run in zsh made no backups and
  left its mutations in place; each was reversed by hand, the diff
  checked, all unit tests passed, and the run was repeated in bash.
  `tools/check.sh` (without integration) passed, 241 s; the integration
  scripts this step touches passed: link-fingerprints.sh, privacy-metadata.sh,
  delete-resource.sh, after-image.sh, earlier-signers.sh,
  earlier-versions.sh, maker-note-upload.sh, people-places.sh.
- Reasoned: the key's id with the privacy row lets cron find every
  resource scanned under another key or none, also one without a value
  to compare; a rescan after an ExifTool update (SPEC-011) does not read
  the manifests, so it keeps the fingerprints and the id as they are.
  The case without a usable key is tested at unit level: changing
  `$scramble_key` in the test installation would change ResourceSpace's
  own sessions.
- Decided by Maurice: step 2 as proposed.

## 2026-12-15 — SPEC-031 step 3: the panel and the search

- Model: Claude Opus 5.5, Claude Code CLI
- Asked: show administrators, on a resource's panel, how many other
  resources share a serial number or a signer certificate with it, and
  find those resources with the search `!c2pasame:<ref>` (SPEC-031 AC4,
  AC5).
- Produced: `include/link_data.php` (per kind, how many other resources
  share a fingerprint under this installation's key; for a certificate the
  organisations SPEC-016 stored for the group, at most three);
  `c2pa_check_render_link_shared()` in `include/linkability.php`;
  `c2pa_check_view_same()` in `hooks/view.php`; the search and its title
  in `include/search.php`; the texts in English and Dutch. Tests:
  `tests/unit/LinkSameTest.php` (31), `tests/integration/link-same.sh`,
  which makes its own files with a serial number and a throw-away test
  signer of that run only.
- Measured: seen red (unit: 31 errors; integration: 15 failures), then
  green; all unit tests pass (1320). Mutations: 14 of 14 unit, 1 of 1
  integration caught. `tools/check.sh` (without integration) passed,
  252 s; the integration scripts this step touches passed: link-same.sh,
  search.sh, view-panel.sh, signer-name.sh, link-fingerprints.sh. The
  look in Chrome waits for a logged-in session.
- Reasoned: files of this run only, because earlier test runs left many
  resources with the fixtures' serial numbers and test certificate, which
  would make the counts depend on the history of the installation. A
  reference that is not a number as ResourceSpace writes it is not a
  search of the plugin's, so it finds nothing and has no title. The
  counts on the panel are of all resources, the search shows what the
  administrator may see: the panel says how far a value is shared, the
  search is subject to ResourceSpace's rules (SPEC-024).
- Decided by Maurice: step 3 as proposed, with the texts proposed.

## 2026-12-15 — SPEC-031 step 4: the report, the CSV and the setup page

- Model: Claude Opus 5.5, Claude Code CLI
- Asked: say in the report of a collection and of the library, per kind,
  how many resources share a serial number or a signer certificate with
  another resource in the same report, and the largest group; a CSV column
  with the kinds of each resource; the setup page says that comparing is
  off, and why, without a usable key (SPEC-031 AC6, AC7).
- Produced: `c2pa_check_link_scope_shares()` and
  `c2pa_check_link_scope_largest()` in `include/link_data.php` (the
  report's own scope, ResourceSpace's deleted state left out, under this
  installation's key); `c2pa_check_link_scope_summary()`,
  `c2pa_check_render_link_report()` and `c2pa_check_render_link_setup()` in
  `include/linkability.php`; the column `shares` in `include/report.php`,
  only with a usable key; the wiring in `pages/report.php` and
  `pages/setup.php`; the texts in English and Dutch. Tests:
  `tests/unit/LinkReportTest.php` (16), `tests/integration/link-report.sh`,
  which compares the library's numbers with a count made in Python from the
  rows; the file making of step 3 moved to `tests/lib/link-files.sh`. The
  integration tests that read the CSV or all numbers of the report
  (report.sh, collection-report.sh, review.sh, profile.sh, tests/lib/report.sh)
  now leave SPEC-031's column and numbers to link-report.sh;
  database-errors.sh counted the plugin's tables, which were four since
  step 2, and now names the three it renames.
- Measured: seen red (unit: 12 errors, 2 failures; integration: 15
  failures), then green; all unit tests pass (1336). Mutations: 11 of 11
  unit, 4 of 4 integration caught. The first mutation run kept its backups
  by file name, and include/report.php and pages/report.php share one:
  include/report.php was overwritten with the page. It was restored from
  git, the change made again and checked in the diff, and the whole run
  repeated with backups by path. The library's report of about 9,600
  resources opened within a second. `tools/check.sh --integration`
  passed, 1102 s.
- Reasoned: the CSV has the column only with a usable key, so that
  without one the report shows nothing of this spec (AC7); a failure to
  read the kinds sends the header line only, as any other failed query of
  the CSV. The full check ran now and not only at step 5, because a test
  that step 2 had made stale (database-errors.sh) was outside the short
  check.
- Decided by Maurice: step 4 as proposed.

## 2026-12-15 — SPEC-031 step 5: README, Chrome, finished

- Model: Claude Opus 5.5, Claude Code CLI
- Asked: describe comparing files in the README and update its privacy
  section; look at the panel, the search, the report and the setup page in
  Chrome; run the full check; set SPEC-031 to implemented with its
  Traceability (SPEC-031 AC9).
- Produced: README: a paragraph on files that can be tied to one camera or
  one signer, and the privacy section on keyed fingerprints (pseudonymous,
  not anonymous; the key outside the database). `css/style.css`: the panel's
  new lines in line with the mark above (as SPEC-030's line), and the
  report's new table with the room of the other tables. SPEC-031 set to
  implemented, Traceability filled.
- Measured: `tools/check.sh --integration` passed, 1073 s. In Chrome, with
  Maurice logged in: the panel of a test resource showed both lines in
  Dutch with the organisation, 10 px left of the button above; after the CSS
  change in line with it (measured in the page: both at 40 px). The link
  opened the search with its Dutch title and the three other resources. The
  library's report showed the new table, whose column headings ran together;
  after the CSS change they stood apart. The setup page said nothing of
  comparing being off, and the library's CSV had the column `shares`.
  `tools/check.sh` (without integration) passed after the CSS change, 252 s.
- Reasoned: the links on the panel keep ResourceSpace's own link style, as
  the other links on the page do.
- Decided by Maurice: step 5 as proposed.

## 2026-12-15 — SPEC-032 drafted and approved: a report for the privacy officer

- Model: Claude Opus 5.5, Claude Code CLI
- Asked: draft SPEC-032, the report for the privacy officer.
- Produced: `specs/SPEC-032-privacy-officer-report.md` (a dated page for the
  library or a collection: what is checked, personal data per kind and
  level, what is reviewed and by whom, what a user's download would get
  under the download setting, the groups of SPEC-031, and what the page does
  not say; nine acceptance criteria); SPEC-022 amendment 1, naming that
  page as the one other place where who reviewed is shown.
- Measured: in the ResourceSpace 11.0 container, `pages/download.php` logs a
  download with `resource_log(..., LOG_CODE_DOWNLOADED, ...)` (`d` in
  `include/definitions.php`) after the hook `modifydownloadpath`, without
  recording which file was sent; the plugin's only download hook is
  `HookC2pa_checkAllModifydownloadpath()`.
- Reasoned: the page says what a download would get today, not what was
  sent; a record of downloads would store new personal data about
  colleagues and recipients, so it is out of scope. GDPR articles 5(2) and
  39 as the officer's questions, not as legal advice.
- Decided by Maurice: SPEC-032 approved; the reviewers by full name, with
  the amendment of SPEC-022; the other open questions as proposed.

## 2026-12-15 — SPEC-032 step 1: the privacy officer's page

- Model: Claude Opus 5.5, Claude Code CLI
- Asked: the page for the privacy officer with its heading, what is
  checked and which personal data, for the library or a collection;
  administrators only, read-only; linked from the report and the setup
  page (SPEC-032 AC1, AC2, AC6, AC8, part of AC7 and AC9).
- Produced: `include/officer.php` (the plugin's version from its yaml, the
  kinds counted once per resource, the parts rendered, the link);
  `pages/officer.php`, whose numbers come from the report's own functions
  (`c2pa_check_report_scope()`, `c2pa_check_report_stream()`); the links
  in `pages/report.php` and `pages/setup.php`; the texts in English and
  Dutch (Dutch "bronnen" for resources, as the report says).
  Tests: `tests/unit/OfficerTest.php` (13), `tests/integration/officer.sh`;
  `tests/lib/report.sh` counts the resources per kind as well;
  `tests/integration/plugin-http.sh` knows the new page.
- Measured: seen red (unit: 13 errors; integration: 24 failures), then
  green; all unit tests pass (1349). The first green integration run had
  a check that the user table did not change, which fails on every request
  (ResourceSpace notes `last_active`); that table was left out. Mutations:
  6 of 7 unit and 6 of 7 integration caught at first. The unit survivor
  (`!== 1` to `=== 0` on `preg_match`) behaves the same unless the pattern
  itself is broken. The integration survivor, the page ignoring the chosen
  profile, showed that the test ran with General only: it now chooses
  Source protection and compares the levels with the report's; then
  caught. The integration scripts this step touches passed: officer.sh,
  plugin-http.sh, report.sh, collection-report.sh, review.sh, profile.sh,
  signing-setup.sh, link-setting.sh, link-report.sh, dutch-strings.sh.
  `tools/check.sh` (without integration) passed, 255 s.
- Reasoned: the page counts per kind once per resource, wherever it was
  found, from the listed resources: every resource with a finding is
  listed by the report's own rule.
- Decided by Maurice: step 1 as proposed.

## 2026-12-15 — SPEC-032 step 2: who reviewed

- Model: Claude Opus 5.5, Claude Code CLI
- Asked: the part "Reviewed" on the privacy officer's page (SPEC-032 AC3,
  with SPEC-022 amendment 1): how many resources are to review and how many
  are reviewed, and per reviewer the full name, the number and the first and
  last day; a removed account as "a removed user"; a mark that no longer
  counts not counted; an unreadable part says so (AC7).
- Produced: `c2pa_check_report_rows_marked()` reads `reviewed_by` only when
  asked (the report does not ask); `include/officer_data.php` reads the full
  names; `include/officer.php` counts per reviewer, lists them (most first,
  then by name; without a name, then removed accounts, last) and renders the
  part; texts in English and Dutch. The page reads the marks as the report
  does, through `c2pa_check_report_with_marks()`.
  Tests: `tests/unit/OfficerReviewTest.php` (13); `tests/integration/officer.sh`
  marks resources through the review form, gives one mark to an account that
  does not exist and makes one stale; `tests/lib/report.sh` counts the
  reviewers from the tables.
- Measured: seen red (unit: 13 errors; integration: 8 failures), then green;
  all unit tests pass (1362). Mutations: 13 of 14 caught at first; the
  survivor (the last day taken from the last row read) passed because the
  test's last row was also its latest; the rows were reordered, then caught.
  The touched integration scripts passed: officer.sh, review.sh, report.sh,
  collection-report.sh, profile.sh, link-report.sh, dutch-strings.sh,
  plugin-http.sh, database-errors.sh. `tools/check.sh` (without integration)
  passed, 261 s. The development library holds marks left by earlier tests
  from accounts that no longer exist; the page shows them as one removed
  user, as the oracle expects.
- Reasoned: a user without a full name is shown as "a user without a name"
  rather than by user name or e-mail address, so that the page never shows a
  login. The names are read after the counting, once, for the reviewers
  found only.
- Decided by Maurice: step 2 as proposed.

## 2026-12-15 — SPEC-032 step 3: downloads

- Model: Claude Opus 5.5, Claude Code CLI
- Asked: the part "Downloads" on the privacy officer's page (SPEC-032 AC4):
  the download setting, and for the resources it acts on, what a user's
  download of the original would give today, as SPEC-026 to SPEC-030
  decide it; with signing chosen but not working, blocked. A number of its
  own, because the setting acts on level High without a mark that counts
  (and on files not yet checked), not on everything the report lists.
- Produced: in `include/officer.php`, which resources the setting acts on
  (through `c2pa_check_guard_state()`, as the download itself decides), the
  form per setting, the counting and the part, with the limits of SPEC-026
  (`c2pa_check_guard_gaps`) at its end; in `include/officer_data.php`, the
  resources not yet checked; `c2pa_check_report_rows_page()` gives the
  extension when asked. Texts in English and Dutch.
  Tests: `tests/unit/OfficerDownloadTest.php` (33); `tests/integration/officer.sh`
  goes through off, warn, block, clean, clean and sign with the link off
  and on, and with signing broken, with a test signer made on the host and
  a GIF with a fictitious GPS location; `tests/lib/report.sh` lists the
  resources the setting acts on.
- Measured: seen red (unit: 30 errors and 1 failure; integration: 19
  failures), then green; all unit tests pass (1395). The first green run
  found a disagreement: with signing broken, a GIF was counted as "format
  cannot be cleaned" while the part shows only "blocked"; SPEC-029 AC5 says
  blocked, so that rule now comes first, in the code and in the oracle.
  Mutations: 15 of 16 caught at first; the survivor (resources not yet
  checked left out) passed because no test resource was unchecked; the
  test now makes one, as a file from before the plugin; then caught.
  The page over the development library (10,219 resources), with
  downloads off: 0.09 s before this step, 0.12 s after (three runs each).
  The touched integration scripts passed: officer.sh, report.sh,
  collection-report.sh, review.sh, profile.sh, link-report.sh,
  dutch-strings.sh, plugin-http.sh, database-errors.sh, library-scan.sh,
  link-setting.sh. `tools/check.sh` (without integration) passed, 269 s.
- Reasoned: the numbers come from the rows the page already reads, not
  from `c2pa_check_guard_resource()` per resource, which would read the
  database four times for each. Whether a copy can really be made (a TIFF
  of several pages, a copy that fails its check) is only known at the
  download; the part says so instead of counting it.
- Decided by Maurice: step 3 as proposed, with a number of its own for the
  downloads.

## 2026-12-15 — SPEC-032 step 4: shared numbers, limits, printing, errors

- Model: Claude Opus 5.5, Claude Code CLI
- Asked: the last two parts of the privacy officer's page (SPEC-032 AC1),
  a print style sheet (AC5), and what the page does when a table cannot be
  read (AC7).
- Produced: the part on shared serial numbers and certificates, through the
  report's own functions (SPEC-031 AC6, or that comparing is off, AC7), and
  the part on what the report does not say, in `include/officer.php`;
  `css/print.css`, linked by this page only; room between the tables in
  `css/style.css`; texts in English and Dutch. In the part "Downloads", the
  label "Not yet checked" became "Not checked, or the check failed".
  Tests: `tests/unit/OfficerContentTest.php` (7); `tests/integration/officer.sh`
  (the shared numbers equal the report's, the print rules are served and
  fit the page); new `tests/integration/officer-errors.sh`.
- Measured: seen red (unit: 5 errors and 1 failure; integration: 7 and 8
  failures), then green; all unit tests pass (1402). The error paths of the
  parts of steps 1 to 3 already passed in the red run. Without one of the
  plugin's four tables, and without the users' names, only the parts that
  need it say so, and nothing reaches the error log. Mutations: 11 of 11
  caught. Printed to PDF with headless Chrome: the report only, four
  sheets; the first print showed a grey background and a line cut in half
  at the foot of a sheet, because ResourceSpace makes `#CentralSpace` an
  inline-block; both corrected and printed again. It also showed two
  different numbers under the label "Not yet checked": the download part
  counts failed checks as well, hence the new label.
  plugin-http.sh, view-panel.sh, report.sh, link-report.sh and
  dutch-strings.sh passed; `tools/check.sh` (without integration) passed.
- Reasoned: the user table cannot be renamed for a test, because then nobody
  logs in. That case runs the real page on PHP's command line, where a
  temporary table without the names covers the real one for that
  connection only. The print rules were first in `css/style.css`; an older
  test holds that file to rules for the plugin's own elements, without
  at-rules, so they moved to a file of their own and that test stayed as it
  was. That comparing is off without a key is tested at unit level only:
  changing `$scramble_key` would change ResourceSpace's own sessions.
- Decided by Maurice: step 4 as proposed.

## 2026-12-15 — SPEC-032 step 5: README and finish

- Model: Claude Opus 5.5, Claude Code CLI
- Asked: describe the report for the privacy officer, run every check, look
  at it in the browser, and finish SPEC-032.
- Produced: the README describes the report, and its privacy section the
  reviewers' names on it; its introduction said three tables and three
  settings, which have been four of each since SPEC-030 and SPEC-031.
  SPEC-032's Traceability filled, status implemented.
- Measured: `tools/check.sh --integration` passed, all 43 integration
  scripts, 1208 s. In Chrome, with Maurice logged in as administrator: the
  page for the library in Dutch, for a collection of six test resources
  (made for this and removed afterwards), and the links to it from the
  report, with the collection, and from the setup page. The time under
  "Made on" is the server's: in the development container that is UTC, an
  hour behind the clock on the wall.
- Reasoned: nothing further.
- Decided by Maurice: step 5 as proposed.

## 2026-12-15 — The release check, the archive and the publication copy

- Model: Claude Opus 5.5, Claude Code CLI
- Asked: run the release check, and make the release archive and the
  publication copy anew, locally; nothing published or tagged.
- Produced: `tests/release/install-archive.sh` also opens the privacy
  officer's page and fetches its print style sheet in the fresh
  ResourceSpace. The copy's history holds neither the first plan nor the
  author's private e-mail address; the archive is built from a tag in a
  temporary clone of that copy.
- Measured: `tools/check.sh --release` passed: the archive installs and
  works in a fresh ResourceSpace 11.0, removed afterwards. A trial copy was
  searched, every version of every file and every commit message: no
  private address, local path, private key or token. The copy made on
  2026-12-13 still has the private address as author of every commit, so it
  must not be published.
- Reasoned: nothing further.
- Decided by Maurice: run the release check and make both anew.

## 2026-12-15 — SPEC-033 drafted and approved: review several resources together

- Model: Claude Opus 5.5, Claude Code CLI
- Asked: what the plugin holds now, and what it lacks before an institution
  can really use it; then a draft of SPEC-033.
- Produced: a list of four gaps: reviewing one at a time only, everything
  behind permission `a`, no trust list, no manual for administrators.
  `specs/SPEC-033-review-several-resources.md`, AC1 to AC11. No code.
- Measured: PHP's `max_input_vars` in the development container is 1000.
- Reasoned: the four gaps, from the code and the specs; nobody at an
  institution has used the plugin yet. SPEC-022 chose one at a time because
  a list invites marking without looking; that risk stays, and is limited by
  groups, pictures, at most 100 at a time, and recording it.
- Decided by Maurice: no publication until the plugin is really usable for
  institutions; approved SPEC-033 with the four proposals: level High too,
  at most 100 at a time, recording that it was done together, the wording;
  with it the amendments to SPEC-022 and SPEC-032 that it names.

## 2026-12-15 — SPEC-033 step 1: marking several resources in one go

- Model: Claude Opus 5.5, Claude Code CLI
- Asked: build step 1 of SPEC-033.
- Produced: the column `together` in `c2pa_check_review`;
  `include/review_many_data.php`: marks at most 100 resources in one
  statement, each under the rules of SPEC-022, and undoes one go. What both
  ways of marking read is now one function, `c2pa_check_review_rows()`.
  Nothing to be seen on a page yet.
- Measured: 14 unit tests failed first. In the development database: when it
  refuses one of three marks, none is stored and an earlier mark stays; a
  table from before this spec gets the column, and its marks count as made
  one at a time; undoing leaves a colleague's later mark. 18 mutations, all
  caught. `tools/check.sh` found two older tests with a fixed list of the
  table's columns and of the plugin's writes; both lists extended, and the
  new delete written so that the second sees it. It then passed, as did the
  integration tests that touch the table. `plugin-lifecycle.sh` failed once
  on "no row in resource changed" and passed six times after that; the cause
  is not known.
- Reasoned: the spec's References say that ResourceSpace adds a missing
  column when a query fails. It does, but the plugin's own queries switch
  that off (SPEC-018), so the plugin's own check of its tables is called
  before storing.
- Decided by Maurice: approved step 1.

## 2026-12-15 — SPEC-033 step 2: the resources to review, in groups

- Model: Claude Opus 5.5, Claude Code CLI
- Asked: build step 2 of SPEC-033.
- Produced: the page `pages/review_many.php`, "Review together", for the
  library or a collection: the groups with the same kinds of data, High
  first. Read as the report reads them. The groups cannot be opened yet and
  nothing links to the page; that is step 3.
- Measured: 11 unit tests failed first. In the development library every
  group equals a count made from the tables, and together they are the
  report's "To review". 15 mutations: 14 caught; the other showed a line
  that changed nothing, removed. 20 groups of 5 464 resources to review
  take 0.07 to 0.08 s in the development library. `tools/check.sh` and the integration tests that touch this passed.
- Reasoned: a verdict makes a group of its own only when it is a reason to
  review (does not verify, expired, could not be checked); "intact" and
  "none" would give two groups that look the same. The page has not been
  looked at in a browser. A resource whose file could not be read when it was
  checked is in a group, as it is in the report, but cannot be marked
  (SPEC-022); step 3 has to show that.
- Decided by Maurice: approved step 2.

## 2026-12-15 — SPEC-033 step 3: the page of one group

- Model: Claude Opus 5.5, Claude Code CLI
- Asked: build step 3 of SPEC-033.
- Produced: a group opens: at most 100 resources with picture, number,
  title and places, a box for each, "tick all", marking, and undoing the
  last go; the link from the report. A resource that SPEC-022 cannot mark,
  because its file could not be read at the check, is shown without a box.
- Measured: 22 unit tests, 19 of them failing first (two tests and one
  text were added later). In the development ResourceSpace: 100 marked in one
  press and the one after them left; a page of 100 takes 0.08 s, its
  pictures not counted; one that changed is refused and named; nothing is
  stored for a user, without a token, for 101 resources, or with one bad
  entry. 22 mutations: 19 caught at first, two after a test was added for a
  resource that changes while the page is made; the last gives the same
  page, because the groups cannot be read then either. A screenshot showed
  table headings without room between them and a link back with the same
  name as the page; both corrected.
  Afterwards tools/check.sh (1449 unit tests) and ten integration scripts
  passed.
- Reasoned: the page looks up the marks of the last go instead of believing
  its address. Not yet used in a browser with a login; that is step 4.
- Decided by Maurice: approved step 3, and six texts that the spec does not
  give: "Next 100", "All groups", "%n not shown, because
  you may not open them.", "No preview", "%n marks taken away.", "There is
  nothing to review in this group any more."

## 2026-12-15 — SPEC-033 step 4: the record, the measurement, and the end of it

- Model: Claude Opus 5.5, Claude Code CLI
- Asked: build step 4 of SPEC-033.
- Produced: the resource's page says with how many others a mark was made;
  the privacy officer's page has the column "Together with others"; the
  measurement of AC10; README; amendment 2 to SPEC-022 and amendment 1 to
  SPEC-032; Traceability. SPEC-033 is implemented.
- Measured: 8 unit tests failing first. 9 mutations, all caught. With
  100 000 resources to review the groups take 1.2 s next to 1.1 s for the
  report without its list, a page of 100 takes 1.2 s, marking 100 less than
  0.01 s, at most 3.6 MiB (docs/measurements/2026-12-15-review-together.md).
  The full check with all 46 integration scripts passed (1451 unit tests).
  In Chrome, in Dutch: the groups, a group of 78 with its pictures, two
  marked, both pages of the record, and undone; afterwards the table of
  marks had the same checksum as before. "Tick all" did nothing at the first
  of five presses and worked at the other four, one of them in the same
  order of steps; the cause was not found. The groups could not be
  recognised as links, so they are underlined now; the short check and the
  scripts for these pages were run again after that.
- Reasoned: a table that does not have the new column yet is read as if each
  mark was made alone, so the resource's page and the download setting keep
  working until the column is added; tested for both pages of the record.
  Whether people look at a hundred pictures before they tick them cannot be
  tested here.
- Decided by Maurice: approved step 4. Not in the approved wording, and to be
  confirmed: "together with 1 other", because "1 others" is not English.

## 2026-12-15 — SPEC-034: two permissions, for reading and for reviewing

- Model: Claude Opus 5.5, Claude Code CLI
- Asked: draft SPEC-034, so that a privacy officer and a reviewer do not need
  full administrator's rights.
- Produced: the spec, with five open questions and a proposal for each. No
  code.
- Measured: nothing new.
- Reasoned: from ResourceSpace 11.0's source: how plugins add a permission
  (the hook additionalperms and DrawOption()), that names are also looked at
  by their first letters, and which menu every user has. The plugin asks for
  permission "a" in eleven places; they become two functions in one file.
- Decided by Maurice: approved the spec with the five proposals: two
  permissions; values only for who reviews; no exception to the download
  setting for reviewers; resources that the reader may not open are counted
  and listed by number; the wording. Also confirmed the text "together with 1
  other" of SPEC-033.

## 2026-12-15 — SPEC-034 step 1: the permission to read

- Model: Claude Opus 5.5, Claude Code CLI
- Asked: build step 1 of SPEC-034.
- Produced: include/permissions.php, the one place that decides who may
  read and who may review; the two boxes at a user group's permissions;
  reading for both permissions: the panel, the report and its CSV, that of a
  collection, the privacy officer's page, the searches. Marking and showing
  values are still for administrators only, until step 2.
- Measured: 15 unit tests, 11 of them failing first. In the development
  ResourceSpace: the report, its CSV and the privacy officer's page are the
  same for a reader as for an administrator, but for one link; a search
  leaves out confidential resources (3,819 of 3,868 found); without a
  permission, with a name that only looks like one, and through a share link
  of someone who has both, nothing is shown. 17 mutations, 16 caught at
  first and the last after an assertion was added.
- Reasoned: the panel told readers "Shown to administrators only", which is no
  longer true for them, so they get a text of their own; an administrator's page
  stays as it was. The panel's link to the setup page is left out for who
  may not open that page. A test lists every file that asks for permission "a"
  itself, so that a new page cannot forget the two permissions.
- Decided by Maurice: approved step 1, and this text for readers: "Shown
  only to those with permission for it. Kinds of data and where they are; no
  values."

## 2026-12-15 — SPEC-034 step 2: the permission to review

- Model: Claude Opus 5.5, Claude Code CLI
- Asked: build step 2 of SPEC-034.
- Produced: with c2pa_review one can mark, take marks away, review together
  and see the values; the requests behind those buttons ask for the same
  permission. Three texts no longer say that "an administrator" reviews.
- Measured: 8 unit tests failing first. In the development ResourceSpace: a
  reviewer's mark has their name; a confidential resource is not marked, not
  offered and its values are not shown; with c2pa_report alone every request
  is refused; with block and with clean both get what any user gets, with the
  same text. 11 mutations, all caught. Nothing changed but the marks, and
  ResourceSpace's own count of visits to a resource's page.
- Reasoned: the download setting still asks for permission "a" itself, because
  only an administrator is excepted from it.
- Decided by Maurice: approved step 2, and the three texts: "This file cannot
  be downloaded until it has been reviewed.", "Files left out until they have
  been reviewed", and "reviewed when someone with permission to do so has
  marked them so".

## 2026-12-15 — SPEC-034 step 3: the way to the report, and the end of it

- Model: Claude Opus 5.5, Claude Code CLI
- Asked: build step 3 of SPEC-034.
- Produced: the report in the menu under the user's own name, for who may
  read it; "Who may do what" in the README; an amendment to each of the ten
  specs that said "administrators", and one to SPEC-026 for its two texts;
  Traceability. SPEC-034 is implemented.
- Measured: 1 unit test failing first; 3 mutations, all caught. The full
  check with all 47 integration scripts passed (1471 unit tests). In Chrome,
  in Dutch, as an administrator: the link in the menu opens the report; the
  two boxes are there for the group Archivists, not ticked, and for Super
  Admin, ticked and fixed; the resource's page and the report are as they
  were. Nothing was ticked: the groups' permissions are the same as before.
- Reasoned: what a reader and a reviewer see was tested with a test user over
  HTTP, not looked at in a browser. An administrator still reads "Shown to
  administrators only" at the personal data, as approved; once a group has a
  permission that is not exact any more.
- Decided by Maurice: approved step 3.

## 2026-12-15 — SPEC-034 amendment 1: one sentence for everyone

- Model: Claude Opus 5.5, Claude Code CLI
- Asked: correct the sentence that administrators read at the personal data.
- Produced: the amendment; one sentence instead of two, for everyone.
- Measured: 1 unit test failing first; tools/check.sh and the integration
  scripts permissions, dutch-strings, view-panel and plugin-http passed.
- Reasoned: nothing.
- Decided by Maurice: the sentence for readers is for administrators too.

## 2026-12-15 — SPEC-035 approved: trust lists

- Model: Claude Opus 5.5, Claude Code CLI
- Asked: write a specification for trust lists, without code.
- Produced: SPEC-035.
- Measured: the bundled verifier on this repository's ten signed fixtures,
  with the test root as the list: for signers, the eight valid files become
  `Trusted`, the changed and the expired one stay `Invalid`; for time-stamps
  only, nothing changes. An empty file, a text and an empty JSON object are
  refused.
- Reasoned: a mark as reviewed survives a change to `trusted`, read in
  `c2pa_check_review_counts()`, not run. How often the programme's list
  changes was read from a summary of its commits. Time-stamps and the linked
  copy are not measured yet.
- Decided by Maurice: approved, with the five proposals: lists are uploaded
  on the setup page; none is bundled or fetched; everyone sees "trusted"; a
  reminder after 90 days; checking again by cron.

## 2026-12-15 — SPEC-035 step 1: adding and removing trust lists

- Model: Claude Opus 5.5, Claude Code CLI
- Asked: build step 1 of SPEC-035.
- Produced: the section "Trust lists" on the setup page, the page behind its
  forms, a fifth table. No verdict changes yet: the lists are not used until
  step 2.
- Measured: 27 unit tests failing first. In the development ResourceSpace: a
  list as PEM and one as JSON are added, shown and removed, and read back with
  the SHA-256 of the upload; seven kinds of files are refused and not stored;
  a user without permission "a", also with c2pa_review, and a request without
  a token change nothing. 21 mutations: 19 caught; for one a test was added;
  one makes no difference (an unreadable date is old either way).
- Reasoned: the verifier's own message is not shown, because it can quote the
  file. A list is stored as base64, because it need not be UTF-8. The
  certificate of a signer itself is also accepted as a list: the verifier
  allows it, and it then vouches for that signer only.
- Decided by Maurice: approved step 1 and its texts.

## 2026-12-15 — SPEC-035 step 2: checking with the trust lists

- Model: Claude Opus 5.5, Claude Code CLI
- Asked: build step 2 of SPEC-035.
- Produced: every check on upload and by cron uses the trust lists, and stores
  which; after a change cron checks the resources with Content Credentials
  again, once; the setup page counts them. Fixture M, a signed file with an
  expired certificate and a time-stamp from a test authority of our own, with
  the script that makes it.
- Measured: M is expired without lists, valid with the time-stamp's authority
  and trusted with the signer's too; the wrong way round it stays expired. So
  AC6 is tested on a real file, which the spec left open. 27 unit tests, 24 of
  the first 25 failing first. In the development ResourceSpace, with uploads
  and cron: verdicts follow the lists both ways, a second run checks nothing
  again, a file without Content Credentials is left alone, a mark as reviewed
  stays, and with a damaged list nothing is trusted and uploading goes on. 15
  mutations, all caught. Twelve older tests counted columns or cron's
  selections, and got one more.
- Reasoned: checking a large library again takes as long as after a verifier
  update; it was not timed here. A verdict "trusted" from before a list was
  damaged stays until the list is replaced.
- Decided by Maurice: approved step 2 and its two texts. A third, for when
  the number cannot be read, follows the wording of its neighbours.

## 2026-12-15 — SPEC-035 step 3: the panel, and the link to the original

- Model: Claude Opus 5.5, Claude Code CLI
- Asked: build step 3 of SPEC-035.
- Produced: the panel says "not on a trust list of this organisation" instead
  of "not checked" when a list for signers was used. An original that is valid
  only because its time-stamp is on a list is not linked to, and the pages say
  so; for that the verdict without lists is stored too. Fixture M was made
  again from B, so that it has marked fictitious data to review.
- Measured: c2patool 0.29.0 writes its own verdict on the original into a
  linked copy, and has none of the lists: for M that is
  `signingCredential.expired`, which every recipient would read. Hence no
  link, where the explanation beforehand was that both would simply use the
  lists. 7 unit tests failing first. In the development ResourceSpace, with
  real downloads: a trusted original is linked and the page says so; M is not,
  and the page says why. 14 mutations, 12 caught. One makes no difference (the
  verifier goes to the start of the file itself).
  The closing run failed once, in `officer.sh`: the test's own count did not
  know the new rule, and the plugin's was right. The test now knows it, and has
  a case for it that fails when the page leaves the new column out.
- Reasoned: the other that was not caught is that the download reads the lists
  too. It matters only for a file that is valid without lists and invalid with
  them, such as one with a revoked certificate; there is no such fixture. A
  test caught that the new column was first added to the wrong query of the
  privacy officer's page.
- Decided by Maurice: approved step 3. The reason "the certificate of the
  original has expired ..." was shown beforehand, and not objected to.

## 2026-12-15 — A fix: a certificate with a damaged date

- Model: Claude Opus 5.5, Claude Code CLI
- Asked: nothing; found while trying the programme's trust lists for SPEC-035.
- Produced: `c2pa_check_signer_of()` no longer lets PHP's warning about a date
  in a certificate reach ResourceSpace.
- Measured: with one of the verifier's deliberately damaged files (a NUL in
  the date), in the development ResourceSpace: an exception before, the verdict
  `invalid` after. A unit test for it failed first.
- Reasoned: on upload that exception is caught and stored as "could not be
  checked", where "does not verify" is right. The comment in the code said that
  PHP gives no warning here; that had been measured on other input.
- Decided by Maurice: was told of the fault and that it would be repaired
  separately.

## 2026-12-15 — SPEC-035 step 4: README, amendments, the programme's lists

- Model: Claude Opus 5.5, Claude Code CLI
- Asked: finish SPEC-035 (step 4), with permission to download the two lists of
  the C2PA programme for a trial.
- Produced: a section "Trust lists" in the README with a recipe; the
  limitation "No trust list is configured" replaced; amendments to SPEC-002,
  004, 006, 013 and 030; `docs/measurements/2026-12-15-trust-lists.md`;
  Traceability of SPEC-035, now `implemented`.
- Measured: both lists (82,614 and 56,164 bytes; 36 and 24 certificates) are
  accepted by the plugin's own page in the development ResourceSpace. On real
  files in the verifier's repository: a Google Pixel 10 photo goes from
  "expired" to "trusted", an OpenAI picture from "intact" to "trusted"; a
  Lightroom Classic photo of April 2026 and a Bing picture stay "expired".
  Full check with all integration scripts: passed, 1544 unit tests. Seen in
  Chrome, in Dutch: the two lists on the setup page, a "not on a trust list"
  and a "trusted" panel. Seen there too: a trusted file's panel still says
  "This name has not been confirmed" (SPEC-016), put to Maurice.
- Corrected: the explanation beforehand said that Adobe is not on the list,
  after a measurement of September. The list of November has one authority of
  Adobe, though not the one behind that Lightroom photo.
- Reasoned: whether Adobe's newer files are trusted; there was none to measure.
- Decided by Maurice: approved step 4 and the download. The lists are not in
  this repository and were removed from the development installation.

## 2026-12-15 — SPEC-016 amendment 2: a trusted signer's name

- Model: Claude Opus 5.5, Claude Code CLI
- Asked: one other sentence under the signer's name when the file is trusted.
- Produced: that sentence, in both languages; the amendment; a line in the README.
- Measured: 2 unit tests failing first; in the development ResourceSpace, a
  trusted file has the new sentence and one not on a list the old one.
- Decided by Maurice: the wording, after the contradiction was seen in Chrome.

## 2026-12-15 — The administrator's manual

- Model: Claude Opus 5.5, Claude Code CLI
- Asked: a manual of a few pages, in Dutch and English, for people who do not
  read the README.
- Produced: `docs/manual.nl.md`, `docs/manual.en.md`; a link in the README. No
  screenshots, because they go out of date with every change.
- Measured: the names of buttons and verdicts compared by script with the
  plugin's language files, and the menu names read from ResourceSpace 11.0 in
  both languages; every link to a chapter and to the README exists.
- Reasoned: which download setting suits which organisation. No institution has
  used the plugin or read the manual yet.
- Decided by Maurice: the outline, both languages, no screenshots.

## 2026-12-15 — The release check, the archive and the copy, once more

- Model: Claude Opus 5.5, Claude Code CLI
- Asked: the release check, and the archive and the publication copy anew,
  locally, now that SPEC-033 to SPEC-035 and the manual are done.
- Produced: the release test also opens the page for reviewing together and
  the permissions, and adds a trust list. The archive is built from a tag in
  a temporary clone of the copy; nothing tagged or published here.
- Measured: `tools/check.sh --release` passed, 1544 unit tests; in a fresh
  ResourceSpace 11.0 the installed archive marks a file as trusted after a
  list is added. A trial copy was searched, every version of every file and
  every commit message: no private address, local path, token or real key.
- Reasoned: nothing further.
- Decided by Maurice: run it and make both anew.

## 2026-12-15 — Ready to publish as content-credentials-check

- Model: Claude Opus 5.5, Claude Code CLI
- Asked: whether ResourceSpace knows the plugin and how it can; then to
  prepare publication, without publishing.
- Produced: the name `provemark/content-credentials-check` in the README and
  the two `composer.json` files; the status "for trying out", a line that the
  project is independent, and a section on questions and problems.
- Measured: ResourceSpace's licence does not allow "ResourceSpace" in the name
  of a project derived from it without permission, hence the name. Its
  knowledge base says how to install a plugin from elsewhere and how to
  contribute to the base code, not how a plugin by others gets listed.
- Reasoned: a plugin may not be "derived" in that sense; the name avoids the
  question. The old project name stays in the test certificates, where it is
  only a label.
- Decided by Maurice: prepare it under this name. Publishing is a decision of
  its own.

## 2026-12-16 — Published as a pre-release

- Model: Claude Opus 5.5, Claude Code CLI
- Asked: to publish.
- Produced: the public repository `provemark/content-credentials-check` with
  pre-release `v0.1`, its archive and checksum. Logged on 2026-12-17.
- Measured: the downloaded archive installed in a fresh ResourceSpace, 19
  checks passed.
- Reasoned: nothing further.
- Decided by Maurice: publish, and announce it in ResourceSpace's user group.

## 2026-12-17 — Verifier 0.13.1 (SPEC-001 amendment 6)

- Model: Claude Opus 5.5, Claude Code CLI
- Asked: whether the plugin needs a newer verifier; then the amendment, and
  to build it.
- Produced: the verifier pinned at 0.13.1; a column `parts_only` and four
  sentences in English and Dutch for a file judged by the signer's list of its
  parts; fixture N and the script that makes it; `PartsTest.php` and
  `parts-upload.sh`; a line in the README and both manuals.
- Measured: without the optional part, N is invalid under 0.13.0 and valid
  under 0.13.1, so the panel would have called it unchanged. The 14 earlier
  fixtures give the same result with both. The tests were seen red first.
  `tools/check.sh --integration`: everything passed except phpcs, phpstan and
  `after-image.sh`. After a fix for the first two, 1574 unit tests and
  `after-image.sh` passed, with six other scripts that this change touches;
  the other integration scripts were not run again. The release check was not
  run.
- Reasoned: `after-image.sh` failed because cron spent its 300 seconds on
  checking older test resources again after the new version (the script took
  307 seconds, and passed when run again). The verifier's list can also match
  with every part present; no probe shows it, so the sentences say "usually".
- Decided by Maurice: the amendment, with the column and the sentences.

## 2026-12-17 — Version 0.2

- Model: Claude Opus 5.5, Claude Code CLI
- Asked: the release check, and a new pre-release with verifier 0.13.1.
- Produced: version 0.2; a test that holds the version to a plain number; the
  other tests read the version from the plugin's YAML.
- Measured: the release check failed on 0.1.1, the number first proposed.
  ResourceSpace keeps the version in a float column, and MariaDB in strict
  mode refuses that text there. With 0.2, `tools/check.sh --integration
  --release` passed: 1575 unit tests, 50 integration scripts, and the archive
  installed in a fresh ResourceSpace 11.0.
- Reasoned: deactivating and activating the plugin after an update shows the
  new version; by ResourceSpace's code its settings stay.
- Decided by Maurice: publish it as pre-release v0.2.
