# SPEC-001: Plugin skeleton, bundled verifier and environment check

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

Every later feature (inspection on upload, the view-page panel, the
administrator report; `PROPOSAL.md` section 4) needs a plugin that
ResourceSpace can activate and deactivate, and a verifier it can load. Two
facts make loading the verifier the first risk, not a detail:

- ResourceSpace plugins have no Composer step (`PROPOSAL.md` section 6, open
  question 4), so `provemark/c2pa-verifier` must be bundled inside the plugin
  with its own autoloader.
- The verifier requires PHP `^8.3`, `ext-openssl` and `ext-mbstring` (its
  `composer.json`); ResourceSpace requires only PHP `^8.2`. The verifier uses
  typed class constants (`public const string VERSION` in
  `src/Verifier/Verifier.php`), which are a parse error before PHP 8.3. On a
  PHP 8.2 installation, loading a single verifier class would end the request
  with a fatal error.

Without this spec the plugin would either break pages on PHP 8.2 or report
nothing while appearing to work. This project fails closed: if the plugin
cannot verify, it must say so and do nothing else.

How ResourceSpace handles plugins (release 11.0 r30336):

- `include/plugin_functions.php`: `get_plugin_path()` (line 1578) looks in
  `plugins/<name>` and then `<storagedir>/plugins/<name>`; `get_plugin_yaml()`
  (line 108) reads `<name>.yaml` line by line as `key: value` and accepts a
  name made only of letters, digits, `_` and `-`; `activate_plugin()` (line 17)
  stores `version` as a number (`"d"`) in `plugins.inst_version`;
  `deactivate_plugin()` (line 64) sets `inst_version` to NULL;
  `register_plugin()` (line 1611) includes `hooks/<page>.php`, `hooks/all.php`
  and `api/api_bindings.php` when present.
- Hook functions are named `Hook<Plugin><Page><Hook>` with `ucfirst()` on each
  part (`include/general_functions.php`, `hook()`, lines 3743 and 3749).
- `check_db_structs()` (`include/database_functions.php` line 842) applies
  `plugins/<name>/dbstruct` for active plugins only in the standard location.
- Bundled plugin setup pages start with `include/boot.php`,
  `include/authenticate.php` and `checkperm("a")`
  (`plugins/consentmanager/pages/setup.php`).

## Scope

**In scope**

- A plugin directory `plugin/c2pa_check/` in this repository (name: see open
  questions), with `c2pa_check.yaml`: `name`, `title`, `author`, `version`
  (numeric, starting at `0.1`), `desc`, `icon`, `category`, `config_url`.
- The verifier bundled under `plugin/c2pa_check/lib/c2pa-verifier/`: its
  `src/` and `LICENSE` from one git tag, unchanged, plus a `VERSION` file with
  the tag and the commit hash. Nothing else from the verifier repository.
- A script `tools/bundle-verifier.sh <verifier-checkout> <tag>` that produces
  that directory, and refuses an unknown tag or a checkout with uncommitted
  changes.
- `plugin/c2pa_check/include/autoload.php`: a PSR-4 autoloader for the
  namespace `Provemark\C2paVerifier\` only, pointing at the bundled `src/`.
- `plugin/c2pa_check/include/environment.php`: an environment check that
  returns one result per requirement (PHP 8.3 or later; `openssl`;
  `mbstring`; bundled verifier present, loadable and of the version in
  `VERSION`; ExifTool found through `get_utility_path("exiftool")`), and a
  single `operational` verdict that is true only if every check passes.
  The PHP version check runs before any verifier file is loaded.
- `plugin/c2pa_check/pages/setup.php` (the `config_url`): for administrators
  only, shows the environment check, read-only. No settings yet.
- `plugin/c2pa_check/languages/en.php`: every string the page shows.
- Development environment: `docker/docker-compose.yaml` mounts
  `plugin/c2pa_check` read-only at `/var/www/html/plugins/c2pa_check`.
- Tests: PHPUnit unit tests for the autoloader and the environment check
  (development dependency at the repository root, never shipped), and an
  integration script against the Docker environment.

**Out of scope** (each needs its own spec before it may be built)

- Any hook that runs on upload, download or view; inspection; findings.
- Database tables (`dbstruct/`), settings, profiles, the administrator report,
  offline jobs.
- Languages other than English.
- A `.rsp` package, a release, a licence file in the plugin (open question).
- Any change to a resource, a resource file or ResourceSpace core.

## Behavior

- **AC1 — Activate**
  - Given ResourceSpace 11.0 r30336 in `docker/` with the plugin mounted
  - When an administrator activates "c2pa_check" on the Plugins page
    (`pages/team/team_plugins.php`)
  - Then `plugins.inst_version` for `c2pa_check` is `0.1`, `plugins.title`
    and `plugins.config_url` match the YAML, and the PHP error log of that
    request has no error, warning or notice from the plugin.

- **AC2 — Deactivate**
  - Given the plugin is active
  - When the administrator deactivates it
  - Then `plugins.inst_version` is NULL, the home page, a search and a
    resource view page load with HTTP 200, and the error log has no entry
    from the plugin.

- **AC3 — Environment page, all requirements met**
  - Given the plugin is active in the Docker environment
  - When an administrator opens `plugins/c2pa_check/pages/setup.php`
  - Then the page lists five checks, each passed, with the values found
    (PHP 8.3.6, `openssl`, `mbstring`, verifier `0.12.1`, ExifTool 12.76),
    and states that the plugin is operational.

- **AC4 — Environment page, not an administrator** *(error path)*
  - Given a logged-in user without permission `a`
  - When they open the setup page
  - Then they get ResourceSpace's "permission denied" text and no check
    results, versions or paths.

- **AC5 — PHP older than 8.3** *(error path)*
  - Given the environment check runs with a PHP version below 8.3
    (unit test: the version is passed in)
  - When the check runs
  - Then the PHP check fails with the version found, no verifier file is
    loaded, the remaining verifier checks report "not attempted", and
    `operational` is false.

- **AC6 — Bundled verifier missing, wrong version or loaded from elsewhere**
  *(error path)*
  - Given `lib/c2pa-verifier/` is missing, or its `VERSION` does not match
    `Provemark\C2paVerifier\Verifier\Verifier::VERSION`, or that class was
    already loaded from a file outside the plugin
  - When the check runs
  - Then the verifier check fails with which of the three it is, no fatal
    error occurs, and `operational` is false.

- **AC7 — ExifTool not found** *(error path)*
  - Given `get_utility_path("exiftool")` returns false
  - When the check runs
  - Then the ExifTool check fails and `operational` is false.

- **AC8 — Bundling script**
  - Given a verifier checkout with tag `v0.12.1` and no uncommitted changes
  - When `tools/bundle-verifier.sh <checkout> v0.12.1` runs
  - Then `lib/c2pa-verifier/src/` is byte-identical to `src/` at that tag,
    `LICENSE` is copied, and `VERSION` holds `v0.12.1` and the full commit
    hash.
  - Given an unknown tag or a checkout with uncommitted changes
  - Then the script exits non-zero and `lib/c2pa-verifier/` is unchanged.

- **AC9 — Read-only**
  - Given the Docker environment with the fixtures uploaded
  - When the plugin is activated, its setup page opened and the plugin
    deactivated
  - Then no file under `filestore/` other than ResourceSpace's own temporary
    and cache files has changed (sha256 list before and after), and no row
    in `resource` has changed.

## References

- Specification: none for this spec (no C2PA processing yet).
- ResourceSpace: release 11.0, SVN r30336; `include/plugin_functions.php`
  (`activate_plugin()`, `deactivate_plugin()`, `get_plugin_yaml()`,
  `get_plugin_path()`, `register_plugin()`), `include/general_functions.php`
  (`hook()`), `include/database_functions.php` (`check_db_structs()`),
  `plugins/consentmanager/` (layout, `pages/setup.php`); plugin icons are
  Lucide names (`lib/lucide/`, which includes `shield-check`).
- Verifier: `provemark/c2pa-verifier` tag `v0.12.1` (commit `7ae592d`), MIT;
  `composer.json` (`require`, PSR-4 `Provemark\C2paVerifier\` → `src/`),
  `src/Verifier/Verifier.php` (`VERSION`).
- Oracle: the `plugins` table (`SELECT name, inst_version, title,
  config_url FROM plugins`), the Apache/PHP error log in the container,
  HTTP status codes, sha256 lists of `filestore/`; for AC8, `git -C
  <checkout> archive v0.12.1 src` compared with the bundled copy.
- Reasoned: that a PHP 8.2 installation would fail on loading the verifier is
  reasoned from the PHP 8.3 release notes (typed class constants) and the
  verifier's `composer.json`; it is tested through AC5 with an injected
  version, not on a real PHP 8.2 installation.

## Design sketch

Illustrative only — not binding.

```
plugin/c2pa_check/
  c2pa_check.yaml
  include/autoload.php        # PSR-4 for Provemark\C2paVerifier\ only
  include/environment.php     # c2pa_check_environment(): array
  languages/en.php
  lib/c2pa-verifier/          # generated by tools/bundle-verifier.sh
    LICENSE
    VERSION
    src/...
  pages/setup.php
```

```yaml
name: c2pa_check
title: Content Credentials check
author: Maurice van Loon
version: 0.1
desc: Verifies Content Credentials (C2PA) and reports privacy-sensitive data. Read-only.
icon: shield-check
category: Compliance
config_url: /plugins/c2pa_check/pages/setup.php
```

```php
<?php
declare(strict_types=1);

/**
 * @return array{operational: bool, checks: list<array{id: string, ok: bool|null, detail: string}>}
 *         ok null = not attempted
 */
function c2pa_check_environment(
    string $phpVersion = PHP_VERSION,
    ?callable $extensionLoaded = null,     // default: extension_loaded(...)
    ?callable $exiftoolPath = null,        // default: fn() => get_utility_path('exiftool')
    string $libDir = __DIR__ . '/../lib/c2pa-verifier',
): array;
```

Plugin files use `declare(strict_types=1)` except where they are included by
ResourceSpace in a way that would change its own behaviour (setup page
header: to be checked during implementation).

## Privacy

Reads no resource, file or personal data. The setup page shows software
versions and whether ExifTool was found, to administrators only; it does not
show filesystem paths. Nothing is logged by the plugin.

## Open questions

- ~~**Plugin name**~~ Decided 2026-12-08: `c2pa_check`, title "Content
  Credentials check".
- **Licence** (blocker for publishing, not for approval): BSD-3-Clause like
  ResourceSpace, GPL, or open core (`PROPOSAL.md` open question 3). The
  bundled verifier is MIT, which allows any of these as long as its
  `LICENSE` stays with it.
- **Author line in the YAML** (non-blocker): it is shown on the Plugins page.
- **Plugins in `<storagedir>/plugins/`** (non-blocker): ResourceSpace finds
  plugins there too, but applies `dbstruct/` only to `plugins/<name>`. This
  spec has no tables; the spec that adds tables must decide whether the
  filestore location is supported.

## Traceability

Filled when status becomes `implemented`. Every acceptance criterion maps to
at least one test; every source file maps back to this spec.

| Acceptance criterion | Test (file :: name / group) | Source (file/symbol) |
|----------------------|-----------------------------|----------------------|
| AC1 | `tests/integration/plugin-lifecycle.sh` :: "AC1 …" (plugins row, page and error log) | `plugin/c2pa_check/c2pa_check.yaml` |
| AC2 | `tests/integration/plugin-lifecycle.sh` :: "AC2 …" (inst_version NULL; home, search, view load without error) | `plugin/c2pa_check/c2pa_check.yaml` |
| AC3 | `tests/integration/plugin-lifecycle.sh` :: "AC3 …"; `tests/unit/EnvironmentTest.php` :: `ac3*`; `tests/unit/SetupPageTest.php` :: `ac3*`, `valuesAndStringsAreEscaped`, `everyReasonAndCheckHasAnEnglishString` (group SPEC-001) | `plugin/c2pa_check/pages/setup.php`; `include/environment.php` :: `c2pa_check_environment()`; `include/setup_page.php` :: `c2pa_check_render_environment()`, `c2pa_check_lang_strings()`; `languages/en.php` |
| AC4 | `tests/integration/plugin-lifecycle.sh` :: "AC4 …" | `plugin/c2pa_check/pages/setup.php` (`checkperm('a')`) |
| AC5 | `tests/unit/EnvironmentTest.php` :: `ac5PhpOlderThan83FailsWithoutLoadingTheVerifier`; `tests/unit/SetupPageTest.php` :: `ac5FailedAndNotAttemptedChecksAreShownWithTheirReason` | `include/environment.php` :: `c2pa_check_environment()` |
| AC6 (amendment 1) | `tests/unit/EnvironmentTest.php` :: `ac6MissingVendorDirectoryFails`, `ac6InstalledJsonWithoutTheVerifierFails`, `ac6UnreadableInstalledJsonFails`, `ac6VersionMismatchFails`, `ac6VerifierLoadedFromElsewhereFails`, `autoloaderOnlyLoadsTheVerifierNamespace` | `include/environment.php` :: `c2pa_check_verifier()`, `c2pa_check_installed_version()`; `include/autoload.php` :: `c2pa_check_register_autoloader()` |
| AC7 | `tests/unit/EnvironmentTest.php` :: `ac7ExiftoolNotFoundFails`; integration "AC3 check 'exiftool' passed" for the real `get_utility_path()` | `include/environment.php` :: `c2pa_check_exiftool()` |
| AC8 (amendment 1) | `tests/unit/DependencyTest.php` (5 tests, group SPEC-001) | `plugin/c2pa_check/composer.json`, `plugin/c2pa_check/composer.lock`; `docker/README.md` (install step) |
| AC8 (amendment 4) | `tests/unit/DependencyTest.php` (group SPEC-001: version `0.13.0`, commit `3ac7caf…`, digest of `src/` at v0.13.0, 117 files); installed version read from the lock by `tests/unit/LockedVerifier.php` and `rs_locked_verifier_version()` in `tests/lib/resourcespace.sh` | `plugin/c2pa_check/composer.json`, `plugin/c2pa_check/composer.lock` |
| AC15 (amendment 4) | `tests/integration/tiff-upload.sh`; fixtures `tests/fixtures/images/E-signed.tif`, `E-signed-changed.tif` (`tests/fixtures/make-fixtures.sh`) | — (the verifier; `include/verification.php` maps only format `unknown` to `unsupported`) |
| AC8 (amendment 6) | `tests/unit/DependencyTest.php` (group SPEC-001: version `0.13.1`, commit `4ac0856…`, digest of `src/` at v0.13.1, 119 files) | `plugin/c2pa_check/composer.json`, `composer.lock` |
| AC16 (amendment 6) | `tests/unit/PartsTest.php` :: `theRowSaysWhetherThePartsDecided`, ac16*; `tests/unit/VerificationTest.php` :: `signedFileIsValidWithFileFacts`; `tests/integration/parts-upload.sh`; fixtures `N-signed-*.jpg` (`tests/fixtures/make-parts-fixture.php`) | `include/verification.php` :: `c2pa_check_verification_summary()`, `c2pa_check_verify_resource()`; `include/panel.php` :: `c2pa_check_render_panel()`; `hooks/view.php`; `dbstruct/table_c2pa_check_verification.txt`; `languages/en.php`, `nl.php` (`c2pa_check_status_*_parts`) |
| AC17 (amendment 6) | `tests/unit/PartsTest.php` :: `theRowSaysWhetherThePartsDecided`, `ac17AMissingRequiredPartShowsItsCode`; `tests/integration/parts-upload.sh` | — (the verifier; the panel already shows a code without a sentence) |
| AC9 | `tests/integration/plugin-lifecycle.sh` :: "AC9 …" (sha256 of filestore outside `tmp/`, `CHECKSUM TABLE resource`) | — (nothing may change) |
| AC11 (amendment 2) | `tests/unit/PruneVendorTest.php` (5 tests); `tests/unit/DependencyTest.php` :: `ac11ComposerRunsThePruneScriptAfterInstallAndUpdate`, `ac11OnlySrcLicenseAndComposerJsonAreInstalled` | `tools/prune-vendor.php`; `plugin/c2pa_check/composer.json` (`scripts`) |
| AC11 (amendment 5) | `tests/unit/PruneVendorTest.php` :: `ac11RemovesVendorBinAndNothingElseOutsideThePackage`, `ac11WithoutVendorBinThereIsNothingToRemove`, `ac11AVendorBinLinkIsRemovedWithoutFollowingIt`, `ac11ASecondRunChangesNothing` (now over the whole plugin tree); `tests/unit/DependencyTest.php` :: `ac11NoComposerBinProxyIsInstalled` | `tools/prune-vendor.php` |
| AC12 (amendment 2, revised; amendment 3) | `tests/integration/plugin-http.sh` | — (what is shipped: `tools/prune-vendor.php`) |
| AC13 (amendment 2) | `tests/unit/DeleteHookTest.php` (6 tests); `tests/unit/UploadHookTest.php` :: `ac10ThePluginsOnlyDatabaseWriteIsItsOwnTable`; `tests/integration/delete-resource.sh` | `plugin/c2pa_check/include/delete_hook.php` :: `c2pa_check_delete_hook()`; `plugin/c2pa_check/hooks/all.php` :: `HookC2pa_checkAllBeforedeleteresourcefromdb()` |
| AC14 (amendment 2) | `tests/unit/PluginYamlTest.php` :: `ac14DisablesGroupSelection`; `tests/integration/group-activation.sh` | `plugin/c2pa_check/c2pa_check.yaml` (`disable_group_select: 1`) |

Development environment: `docker/docker-compose.yaml` mounts the plugin
read-only. All checks: `tools/check.sh --integration`.

Notes from implementation:

- AC1 and AC2 say "PHP error log". ResourceSpace's `errorhandler()`
  (`include/database_functions.php` line 48) shows warnings on the page
  instead of logging them, so the integration test checks both the Apache
  error log and the page content.
- `get_utility_path()` returns a shell-escaped command, not a path; the
  ExifTool check runs it as given. Found by the integration test.
- Amendment 2, AC12: 7 class files in the verifier's `src/` stop at their
  declaration when requested on their own (parent class or interface not
  loaded); the revised AC12 allows exactly that, and the test prints the
  count.
- Amendment 2, AC13: the table comparison leaves out `user.last_active`
  and `user.logged_in`, which ResourceSpace updates on any signed-in
  request; `group_concat_max_len` is raised for the test's queries (the
  table list was 1007 characters, against a default of 1024).
- Amendment 2, AC14: changing `plugins.enabled_groups` has no effect until
  ResourceSpace's `plugins` query cache is cleared, as
  `pages/team/team_plugins_groups.php` does (`clear_query_cache`);
  without that step the integration test passed without the change.
  General Users have no permission `c` in this installation, so the test
  makes its own uploader group, with `c` and without `a`.
- Amendment 5: red first: 3 of 4 new prune tests and the installed-tree
  test (the fourth, no `vendor/bin` to remove, held already). After a
  fresh `composer install` the script reports `removed vendor/bin`, and
  `vendor/bin/c2pa-verify` answers 404 over HTTP in the development
  installation.
- Amendment 4: the fixture script makes a new test CA on every run, so
  adding the TIFF fixtures replaced C, D and the certificates as well (A
  and B came out byte-identical); every test passed with the new set under
  v0.12.1 before the update. Each TIFF upload adds ImageMagick warnings
  about tag 52545 to Apache's error log, from ResourceSpace's preview step;
  `tests/integration/tiff-upload.sh` therefore checks PHP entries only and
  prints the count of the others. The version checks in
  `verify-on-upload.sh`, `plugin-lifecycle.sh`, `view-panel.sh`,
  `EnvironmentTest` and `VerificationTest` read the lock.

## Amendment 1 — the verifier as a Composer dependency

| Field    | Value                         |
|----------|-------------------------------|
| Status   | approved                      |
| Proposed | 2026-12-08                    |
| Approved | Maurice van Loon, 2026-12-08  |

When approved, the changes below replace the parts of this spec they name;
the sections above stay as the record of what was first approved and built.

### Problem

This spec bundles the verifier as a copy of its `src/` in the repository
(`plugin/c2pa_check/lib/c2pa-verifier/`, 117 files, made by
`tools/bundle-verifier.sh`). Maurice asked whether it can be a dependency
instead. Measured on 2026-12-08:

- ResourceSpace release 11.0 r30336 has its own `composer.json` and a
  `vendor/` directory under SVN version control, loaded by
  `include/boot.php` line 36. It has no Composer step for plugins
  (`include/plugin_functions.php` has none).
- `provemark/c2pa-verifier` is on Packagist; newest version v0.12.1, same
  requirements (PHP `^8.3`, `ext-openssl`, `ext-mbstring`).
- `composer install --no-dev` of `provemark/c2pa-verifier` `0.12.1` installs
  the package's dist archive: 738 files, 7.8 MB (`src/` 1.1 MB, `specs/`
  2.0 MB, `notes/` 2.6 MB, `docs/`, `bin/`, AI log and changelog). Its
  `src/` is byte-identical to the copy this spec bundled. `composer.lock`
  and `vendor/composer/installed.json` record `v0.12.1` and commit
  `7ae592de2013fa0b5b1ab39d6974fbf9df278a80`.
- By default Composer generates `vendor/composer/platform_check.php`, which
  stops the request with an error on a PHP version below the package's
  floor. With `"platform-check": false` it is not generated.

Installing into ResourceSpace's own `vendor/` would change ResourceSpace
core, conflict with SVN updates, need shell access and mix its PHP floor
(`^8.2`) with the verifier's (`^8.3`). Not chosen.

### Changes

- **Scope, replaced:** the verifier is a Composer dependency of the plugin:
  `plugin/c2pa_check/composer.json` requires `provemark/c2pa-verifier` at
  exactly `0.12.1`, with `"platform-check": false` and no other
  dependencies; `plugin/c2pa_check/composer.lock` is tracked;
  `plugin/c2pa_check/vendor/` is not tracked and is made by
  `composer install --no-dev` in `plugin/c2pa_check/`.
- **Removed:** `tools/bundle-verifier.sh`, `tests/tools/bundle-verifier.test.sh`,
  `plugin/c2pa_check/lib/`.
- **Autoloader, unchanged in kind:** the plugin keeps its own autoloader for
  `Provemark\C2paVerifier\` only, now pointing at
  `vendor/provemark/c2pa-verifier/src`. It does not load Composer's
  `vendor/autoload.php`, so nothing of the package is loaded before the
  PHP version check.
- **Environment check:** the verifier check reads the installed version
  from `vendor/composer/installed.json` (data, not code) instead of a
  `VERSION` file.
- **Development environment and checks:** `composer install --no-dev` in
  `plugin/c2pa_check/` before `docker compose up` (documented in
  `docker/README.md`); `tools/check.sh`, phpcs and PHPStan skip
  `plugin/*/vendor` as they skipped `plugin/*/lib`.
- **Still out of scope:** the release package (`.rsp`). The spec that adds
  it must run `composer install --no-dev` and include `vendor/`.

### Acceptance criteria, replaced or changed

- **AC6 (changed) — Verifier missing, wrong version or loaded from
  elsewhere** *(error path)*
  - Given `vendor/` is missing, or `vendor/composer/installed.json` is
    missing, unreadable or does not list `provemark/c2pa-verifier`, or the
    version it lists differs from
    `Provemark\C2paVerifier\Verifier\Verifier::VERSION`, or that class was
    already loaded from a file outside the plugin's `vendor/`
  - When the check runs
  - Then the verifier check fails with `missing`, `mismatch` or
    `elsewhere`, no fatal error occurs, and `operational` is false.

- **AC8 (replaced) — Dependency declared and pinned**
  - Given `plugin/c2pa_check/composer.json` and `composer.lock`
  - When they are read (unit test)
  - Then `require` holds only `provemark/c2pa-verifier` with the exact
    constraint `0.12.1`, `config.platform-check` is `false`, and the lock
    pins the package at `v0.12.1`, commit `7ae592d…`.
  - And when `composer install --no-dev` has run in `plugin/c2pa_check/`
  - Then `vendor/provemark/c2pa-verifier/src/` is byte-identical to `src/`
    of `git archive v0.12.1` of the verifier, and
    `vendor/composer/platform_check.php` does not exist.

- **AC3, AC5, AC7 and AC9:** unchanged; their tests run against the new
  layout.

### References

- ResourceSpace: release 11.0 r30336, `include/boot.php` line 36,
  `composer.json`, `vendor/` (SVN-versioned).
- Composer 2.10.2: `config.platform-check`; `vendor/composer/installed.json`.
- Packagist: `provemark/c2pa-verifier` (versions v0.11.3 to v0.12.1 listed).
- Oracle for AC8: `git -C <verifier> archive v0.12.1 src` compared with
  `vendor/provemark/c2pa-verifier/src/`.

### Open questions

- **Size of the shipped dependency** (non-blocker for this amendment): the
  dist is 7.8 MB, of which the plugin needs `src/` (1.1 MB) and `LICENSE`.
  Ship it whole (simple, keeps the package's documentation and licence
  together) or prune at release time (smaller, but a build step that
  changes a dependency's contents)? Decide in the release-package spec.
  The verifier's `.gitattributes` says the shipped extras are "under
  2 MB"; measured they are 6.7 MB. That is a note for the verifier
  repository, not for this one.

## Amendment 2 — what the plugin exposes, deletion and group activation

| Field    | Value                         |
|----------|-------------------------------|
| Status   | implemented                   |
| Proposed | 2026-12-08                    |
| Approved | Maurice van Loon, 2026-12-08  |

When approved, the changes below replace or extend the parts of this spec,
SPEC-002 and SPEC-003 they name; the sections above stay as the record of
what was approved and built. Three findings of a security and conventions
review on 2026-12-08, each measured against the development installation
(ResourceSpace 11.0 r30336, Apache 2.4.58, PHP 8.3.6).

### Problem

**P1 — Development files of the verifier are served and executed.**
A ResourceSpace plugin directory lies under the web root
(`/plugins/c2pa_check/...` is a URL). Amendment 1 installs the verifier's
whole dist archive in `vendor/` (7.8 MB; the plugin uses `src/`, 1.1 MB).
Measured with `curl` against `http://localhost:8080/plugins/c2pa_check/`:

- `vendor/provemark/c2pa-verifier/README.md`, `vendor/composer/installed.json`
  and `composer.lock` are served (HTTP 200): the versions in use are public.
- `vendor/provemark/c2pa-verifier/bin/fuzz.php` and `bin/graph-fuzz.php`
  answer HTTP 500: PHP executed them and stopped at a fatal error in their
  first lines (`strict_types declaration must be the very first statement`,
  Apache error log). They run only by accident of that error.
- `bin/package-check.php` starts `git` with `proc_open()`, writes and
  deletes files; it decides it runs from the command line by
  `isset($argv) && realpath($argv[0]) === realpath(__FILE__)`. Under a web
  server `$argv` is set from the query string when `register_argc_argv` is
  `On` (it is `Off` in this installation's Apache `php.ini`, so not tried).

**P2 — Rows outlive their resource.** `delete_resource()`
(`include/resource_functions.php`) first moves a resource to
`$resource_deletion_state` (default `3`, `include/config.default.php`
line 1502); deleting it again removes it from the database, firing
`hook("beforedeleteresourcefromdb", "", array($ref))` (line 3052). The
plugin has no such hook, so its rows in `c2pa_check_verification`
(SHA-256, size) and `c2pa_check_privacy` (kinds of personal data) stay
after the resource is gone. ResourceSpace's bundled `clip` plugin removes
its own rows in that hook (`HookClipAllBeforedeleteresourcefromdb`).

**P3 — Group activation silently skips uploads.** An administrator can
enable a plugin for chosen user groups only. `include/boot.php` lines
300–320 load a plugin for everyone only when its YAML has
`disable_group_select` or `enabled_groups` is empty; otherwise only for
users in those groups. Uploads by other users are then neither verified
nor scanned, and nothing says so.

### Changes

- **Shipped verifier, replaced (P1):** after `composer install --no-dev`,
  `plugin/c2pa_check/vendor/provemark/c2pa-verifier/` holds only `src/`,
  `LICENSE` and `composer.json`. A Composer `post-install-cmd` and
  `post-update-cmd` script in `plugin/c2pa_check/composer.json` runs
  `tools/prune-vendor.php` in the repository (resolved, see open
  questions), which deletes
  everything else in that package directory and nothing outside it. `vendor/composer/installed.json` stays (the
  environment check reads it). Amendment 1's open question on the size of
  the shipped dependency is answered by this: prune.
- **Deletion, added (P2):** `hooks/all.php` gains
  `HookC2pa_checkAllBeforedeleteresourcefromdb($ref)`, which deletes the
  resource's row from `c2pa_check_verification` and `c2pa_check_privacy`,
  with the same error handling as the upload hook (nothing reaches
  ResourceSpace's deletion). A resource moved to the deleted state keeps
  its rows: it can be restored.
- **YAML, added (P3):** `c2pa_check.yaml` gets `disable_group_select: 1`,
  so the plugin is active for every user or for none.
- **SPEC-002 AC10 and SPEC-003 AC10, changed:** "the only tables the
  plugin writes" stays true for uploads; in addition the plugin deletes
  rows from its own two tables, and only in
  `beforedeleteresourcefromdb`. It still never changes a resource, a
  resource file, or any other table.

### Acceptance criteria, added

- **AC11 — Only the verifier's source is shipped**
  - Given `composer install --no-dev` has run in `plugin/c2pa_check/`
  - Then `vendor/provemark/c2pa-verifier/` contains exactly `src/`,
    `LICENSE` and `composer.json`, `src/` is still byte-identical to
    `src/` of `git archive v0.12.1` (AC8), and the environment check is
    operational.
  - And after the prune script has run a second time, nothing changed.

- **AC12 — No plugin file does anything over HTTP**
  - Given the plugin is active in the development installation
  - When every `.php` file under `plugin/c2pa_check/` (including
    `vendor/`) is requested over HTTP without logging in
  - Then each answers either HTTP 200 with an empty body, or (only
    `pages/setup.php`) ResourceSpace's redirect to the login page; no
    answer is HTTP 500, and the Apache error log gains no entry.
  - *Replaced by "AC12, revised" below (approved 2026-12-08).*

- **AC13 — Rows go with the resource** *(happy path and error path)*
  - Given a resource with a row in both plugin tables
  - When it is deleted once (moved to the deleted state)
  - Then both rows remain.
  - When it is deleted again (removed from the database)
  - Then both rows are gone, rows of other resources are unchanged, and no
    other table differs from a run with the plugin deactivated except for
    the deleted resource.
  - Given the delete query fails
  - Then the resource is still deleted and no error reaches the page.

- **AC14 — Active for all users or none**
  - Given `c2pa_check.yaml`
  - Then it holds `disable_group_select: 1` (unit test), and in the
    development installation the plugins page offers no group selection
    for the plugin and an upload by a user of a non-administrator group is
    verified and scanned (integration test).

### AC12, revised

| Field    | Value                         |
|----------|-------------------------------|
| Status   | approved                      |
| Proposed | 2026-12-08                    |
| Approved | Maurice van Loon, 2026-12-08  |

**Why.** Measured while building AC11 (2026-12-08): after pruning, the
`bin/` scripts are gone, but 7 of the 135 PHP files the HTTP test requested
answer HTTP 500: classes in the verifier's `src/` that extend a class or
implement an interface, for example
`src/Container/WavManifestStoreExtractor.php` (extends
`RiffManifestStoreExtractor`) and `src/Trust/NoRevocationSource.php`
(implements `RevocationSource`). Requested on their own there is no
autoloader, so PHP stops at the declaration with
`Uncaught Error: Class "…" not found` or `Interface "…" not found` and
writes one line to the error log. No code of the verifier runs. `src/` is
what the plugin needs, so these files cannot be removed, and a `.htaccess`
has no effect in this installation (see open questions). The remaining
effect is that anyone can add lines to the error log by requesting them.

**Revised criterion.**

- **AC12 — No plugin file does anything over HTTP**
  - Given the plugin is active in the development installation
  - When every `.php` file under `plugin/c2pa_check/` (including
    `vendor/`) is requested over HTTP without logging in
  - Then each answers in one of three ways, and no other:
    - HTTP 200 with an empty body;
    - only `pages/setup.php`: ResourceSpace's redirect to the login page;
    - only a file under `vendor/provemark/c2pa-verifier/src/`: HTTP 500
      with an empty body, where the one new error-log entry for that
      request is `PHP Fatal error:  Uncaught Error: Class "…" not found`
      or `Interface "…" not found`, the name is in the namespace
      `Provemark\C2paVerifier\`, and the file and line it names are that
      file's own class declaration.
  - And the Apache error log gains no other entry.
  - And the test prints how many files answered in the third way, so a
    change in that number is visible.

### References

- ResourceSpace 11.0 r30336: `include/resource_functions.php`
  `delete_resource()` (hook at line 3052); `include/config.default.php`
  line 1502; `include/boot.php` lines 300–320; `include/plugin_functions.php`
  (`disable_group_select` read from the YAML, line 120 default `0`);
  bundled `plugins/clip/hooks/all.php`.
- Composer 2: `scripts` (`post-install-cmd`, `post-update-cmd`) run for
  the root package only.
- Measurements: `curl` status and size per file, Apache error log of
  2026-12-08 11:41; `register_argc_argv = Off` in
  `/etc/php/8.3/apache2/php.ini` of the image.

### Open questions

- **Where the prune script lives** — resolved 2026-12-08 by Maurice: in
  the repository's `tools/`, as proposed below. Was: in `plugin/c2pa_check/`
  (then it ships too and is itself a PHP file under the web root, guarded
  by AC12) or in the repository's `tools/` (then a plugin directory taken
  from the repository needs that tool to be complete). Proposal: the
  repository's `tools/`, with the script path in `composer.json` as
  `../../tools/prune-vendor.php`, and `tools/check.sh` failing when
  `vendor/` holds more than AC11 allows.
- **A `.htaccess` that denies `vendor/`** (non-blocker): not proposed. In
  this installation Apache has `AllowOverride None` (Ubuntu default), so it
  would have no effect, and nginx ignores it. Pruning protects every web
  server.
- **Composer's own files** (non-blocker): `vendor/autoload.php` and
  `vendor/composer/*.php` stay; they only define classes and register an
  autoloader, and AC12 checks that requesting them does nothing.
- **Upstream** (non-blocker): the verifier's `bin/` scripts could refuse to
  run outside the command line (`PHP_SAPI !== 'cli'`), and its dist
  archive could leave out `bin/`, `notes/` and `specs/`. A note for the
  verifier repository, not for this one.

## Amendment 3 — AC12 for the plugin's own pages

| Field    | Value                         |
|----------|-------------------------------|
| Status   | implemented                   |
| Proposed | 2026-12-08                    |
| Approved | Maurice van Loon, 2026-12-08  |

When approved, the criterion below replaces AC12 as revised in amendment 2;
that text stays as the record of what was approved and built.

### Problem

SPEC-006 (approved 2026-12-08) adds a second page, `pages/report.php`,
for administrators only. Like `pages/setup.php` it starts with
ResourceSpace's `include/boot.php` and `include/authenticate.php`, so a
request without a session gets ResourceSpace's redirect to the login page
before any plugin code runs. Measured 2026-12-08 while building SPEC-006
step 2: `tests/integration/plugin-http.sh` fails with
`pages/report.php answers 200, empty`, because AC12 allows the redirect
for `pages/setup.php` only. The behaviour is the one AC12 wants for a
page; the criterion names one page because there was one.

### Changes

- AC12's second way of answering names a fixed list of the plugin's pages
  instead of one page. Each new page needs its name added here by
  amendment, so the test keeps failing on any file that is not meant to be
  a page.
- `tests/integration/plugin-http.sh` checks the list.

### AC12, revised again

- **AC12 — No plugin file does anything over HTTP**
  - Given the plugin is active in the development installation
  - When every `.php` file under `plugin/c2pa_check/` (including
    `vendor/`) is requested over HTTP without logging in
  - Then each answers in one of three ways, and no other:
    - HTTP 200 with an empty body;
    - only the plugin's pages `pages/setup.php` and `pages/report.php`:
      ResourceSpace's redirect to the login page;
    - only a file under `vendor/provemark/c2pa-verifier/src/`: HTTP 500
      with an empty body, where the one new error-log entry for that
      request is `PHP Fatal error:  Uncaught Error: Class "…" not found`
      or `Interface "…" not found`, the name is in the namespace
      `Provemark\C2paVerifier\`, and the file and line it names are that
      file's own class declaration.
  - And the Apache error log gains no other entry.
  - And the test prints how many files answered in the third way, so a
    change in that number is visible.

### References

- SPEC-006, scope: `pages/report.php`, administrators only.
- ResourceSpace 11.0 r30336: `include/authenticate.php` (redirect to
  `login.php` without a session).
- Measurement: `tests/integration/plugin-http.sh` run of 2026-12-08.

### Open questions

- None.

## Amendment 4 — verifier 0.13.0 (TIFF)

| Field    | Value                         |
|----------|-------------------------------|
| Status   | implemented                   |
| Proposed | 2026-12-08                    |
| Approved | Maurice van Loon, 2026-12-08  |

When approved, the criteria below replace AC8 as replaced in amendment 1
and add AC15; that text stays as the record of what was approved and
built.

### Problem

AC8 (amendment 1) pins `provemark/c2pa-verifier` at exactly `0.12.1`.
Version 0.13.0 was released on 2026-12-08 (tag `v0.13.0`, commit
`3ac7caf7fa9d78f218363c9dda7bc82c2ee7eda2`; listed on Packagist). Its
changelog: TIFF is read and verified (SPEC-093 of the verifier), the
report's `format` has a new value `tiff`, and the `Verifier` constructor
has a new last parameter. Measured by the verifier against `v0.12.1` over
all its fixtures: verdicts change only for TIFF files.

For this plugin: v0.12.1 reports `format: unknown` for a TIFF, so the
plugin stores `unsupported` (`docs/measurements/2026-12-08-performance.md`,
`docs/upstream/verifier-tiff.md`). Museums and archives keep their masters
as TIFF. The plugin constructs the verifier without arguments
(`include/verification.php`), so the new parameter needs no change; it
maps only `unknown` to `unsupported`, so `tiff` gets a verdict.

### Changes

- `plugin/c2pa_check/composer.json` requires exactly `0.13.0`;
  `composer.lock` is updated with `composer update`.
- Tests that check the version of the installed verifier
  (`tests/integration/verify-on-upload.sh`, `plugin-lifecycle.sh`,
  `view-panel.sh`, `tests/unit/EnvironmentTest.php`) read it from
  `composer.lock` instead of a fixed `0.12.1`, so that a later update
  changes AC8 and its test only. Tests that pass `0.12.1` as made-up data
  are unchanged.
- A neutral test TIFF, signed with the test signer
  (`tests/fixtures/make-fixtures.sh`, classic little-endian TIFF, small).
- The TIFF part of `tests/measurements/performance.sh` is run again with
  0.13.0 and recorded as a new measurement under `docs/measurements/`.
- README limitation and `docs/upstream/verifier-tiff.md` brought up to
  date.

**Out of scope** (each needs its own spec before it may be built)

- Re-checking resources already stored as `unsupported` (or with any
  verdict) under 0.12.1. They keep their row until re-checked; SPEC-006
  only checks resources without a row.
- DNG: read by the verifier as TIFF, but measured by nobody; the README
  says so.

### Acceptance criteria, replaced or added

- **AC8 (replaced again) — Dependency declared and pinned**
  - Given `plugin/c2pa_check/composer.json` and `composer.lock`
  - When they are read (unit test)
  - Then `require` holds only `provemark/c2pa-verifier` with the exact
    constraint `0.13.0`, `config.platform-check` is `false`, and the lock
    pins the package at `v0.13.0`, commit `3ac7caf…`.
  - And when `composer install --no-dev` has run in `plugin/c2pa_check/`
  - Then `vendor/provemark/c2pa-verifier/src/` is byte-identical to `src/`
    of `git archive v0.13.0` of the verifier, and
    `vendor/composer/platform_check.php` does not exist.

- **AC15 — A signed TIFF is verified** (integration)
  - Given the plugin is active and the signed test TIFF is uploaded
  - Then its row has `format` `tiff` and the same verdict as for the
    signed test JPEG (`valid`, with `signingCredential.untrusted` only as
    the test signer's status)
  - And the same TIFF with one byte of image data changed gets `invalid`
    with `assertion.dataHash.mismatch`.

- **AC3, AC6, AC12 and the rest:** unchanged.

### References

- Verifier: tag `v0.13.0`, `CHANGELOG.md` section 0.13.0; its SPEC-093.
- Packagist: `provemark/c2pa-verifier` (v0.13.0 listed, 2026-12-08).
- `docs/upstream/verifier-tiff.md`; `include/verification.php`
  (`format` `unknown` → `unsupported`).

### Open questions

- **Re-checking existing resources** (non-blocker): needed for TIFFs
  stored as `unsupported` before this update; its own spec, when Maurice
  asks for it.

## Amendment 5 — no Composer bin proxy in the plugin

| Field    | Value                         |
|----------|-------------------------------|
| Status   | implemented                   |
| Proposed | 2026-12-08                    |
| Approved | Maurice van Loon, 2026-12-08  |

When approved, the criterion below replaces AC11 as added in amendment 2;
that text stays as the record of what was approved and built.

### Problem

Measured in a clean installation by the README
(`docs/measurements/2026-12-08-clean-install.md`): Composer writes a proxy
for the verifier's command-line tool to `vendor/bin/c2pa-verify`, because
the verifier's `composer.json` declares `bin`. The prune step (AC11,
`tools/prune-vendor.php`) then removes the tool itself from
`vendor/provemark/c2pa-verifier/bin/`, so the proxy points at nothing: run
by PHP it warns twice and stops. The plugin directory is served by the web
server; the proxy has no `.php` extension, so Apache serves it as text
(200, 3 375 bytes of Composer's generic proxy code, no installation paths
or versions) and does not run it, and AC12 does not cover it. It is dead
weight, not a hole, but it contradicts the intent of amendment 2: ship
only what the plugin uses.

Composer has no setting that stops proxies for a dependency's `bin`
(Composer 2: `config.bin-dir` moves them, `bin-compat` changes their form).
The plugin has exactly one dependency (AC8), so nothing else uses
`vendor/bin/`.

### Changes

- `tools/prune-vendor.php` also removes the directory `vendor/bin/` next to
  the package's `vendor/` (two levels above the given
  `vendor/provemark/c2pa-verifier`), when it exists. A `vendor/bin` that is
  a link is removed as a link, never followed; anything else under
  `vendor/` is left alone.
- The script's output names what it removed.

### AC11, revised

- **AC11 — Only the verifier's source is shipped**
  - Given `composer install --no-dev` has run in `plugin/c2pa_check/`
  - Then `vendor/provemark/c2pa-verifier/` contains exactly `src/`,
    `LICENSE` and `composer.json`, `src/` is still byte-identical to
    `src/` of the pinned tag (AC8), `vendor/bin/` does not exist, and the
    environment check is operational.
  - And after the prune script has run a second time, nothing changed
    (also when `vendor/bin/` is already gone).
  - And a `vendor/bin` that is a link is removed without following it.

### References

- Composer 2: proxies for a package's `bin` in `config.bin-dir`
  (default `vendor/bin`); `config.bin-compat`.
- Measurement: `docs/measurements/2026-12-08-clean-install.md`, finding 1.
- `tools/prune-vendor.php`; `plugin/c2pa_check/composer.json` (`scripts`).

### Open questions

- None blocking. Version files readable over HTTP (`composer.json`,
  `composer.lock`, `vendor/composer/installed.json`, finding 2 of the same
  measurement) are left as they are, as the `.yaml` of every
  ResourceSpace plugin is readable too; a change there would need its own
  amendment.

## Amendment 6 — verifier 0.13.1 (files made of several parts)

| Field    | Value                         |
|----------|-------------------------------|
| Status   | implemented                   |
| Proposed | 2026-12-17                    |
| Approved | Maurice van Loon, 2026-12-17  |

When approved, the criterion below replaces AC8 as replaced in amendment 4
and adds AC16 and AC17; that text stays as the record of what was approved
and built.

### Problem

AC8 (amendment 4) pins `provemark/c2pa-verifier` at exactly `0.13.0`.
Version 0.13.1 was released on 2026-12-16 (tag `v0.13.1`, commit
`4ac08563328324cb8ef3db3fb7bc97212da8c90b`; listed on Packagist; same PHP
version and extensions required). From its changelog, what matters here:

- 0.13.0 could answer `Trusted` wrongly in two cases: under an update
  manifest whose earlier hard binding did not match, and for a box hash
  listed only in `gathered_assertions`. Both needed a trusted key.
- A URI of millions of slashes ended in PHP's out-of-memory error. The
  plugin reads files uploaded by others.
- The multi-asset hash (C2PA 2.4 §15.12.4) is read. Some files are several
  files in a row, such as a Pixel photo with its gain map. When the hash
  over the whole file fails, the signer's list of parts decides: a file from
  which only a part was removed that the signer marked optional goes from
  `Invalid` to `Valid` or `Trusted`.

The last point makes a sentence of the plugin untrue. For `valid` and
`expired` the panel says "the file has not changed since it was signed"
(SPEC-004, SPEC-013, SPEC-035). Measured on 2026-12-17 with the verifier's
probe `tests/Fixtures/multi-asset/optional-missing.jpg`: 0.13.0 gives
`Invalid` with `assertion.dataHash.mismatch`; 0.13.1 gives `Valid`, with the
success code `assertion.multiAssetHash.match`, whose explanation names the
missing part. The plugin reads success codes only for the time-stamp, so
it would call this file unchanged although a part is gone.

The 14 JPEG and TIFF fixtures of this repository give the same state,
failure codes and informational codes with both versions (measured the same
day).

### Changes

- `plugin/c2pa_check/composer.json` requires exactly `0.13.1`;
  `composer.lock` is updated with `composer update`.
- `c2pa_check_verification_summary()` notes whether the active manifest's
  success codes hold `assertion.multiAssetHash.match`. The verifier gives
  that code only when the hash over the whole file failed.
- `c2pa_check_verification` gets a column `parts_only` (`tinyint(1)`, not
  null, default 0). It holds no value from the file.
- The panel shows another sentence for such a file (AC16), in English and
  Dutch.
- Both manuals get one line on it at the table of verdicts.
- A neutral test file: an image of this repository with a required and an
  optional part behind it, signed with the test signer, delivered without
  the optional part; and the same file without the required part as well.

Nothing is needed for stored results: SPEC-009 already has cron check every
resource again whose row carries another verifier version. The `Verifier`
constructor's new last parameter needs no change, and the plugin does not
match status codes exhaustively. A failure code without a sentence of its own
is already shown as the code.

**Out of scope** (each needs its own spec before it may be built)

- Naming the missing part, or saying what it was: the list gives places
  in the file, not what the part was for.
- Counting or filtering these files in the report, the officer's page or
  search; there they are `valid`, `trusted` or `expired` like any other.
- Sentences for the three new failure codes.

### Acceptance criteria, replaced or added

- **AC8 (replaced again) — Dependency declared and pinned**
  - Given `plugin/c2pa_check/composer.json` and `composer.lock`
  - When they are read (unit test)
  - Then `require` holds only `provemark/c2pa-verifier` with the exact
    constraint `0.13.1`, `config.platform-check` is `false`, and the lock
    pins the package at `v0.13.1`, commit `4ac0856…`.
  - And when `composer install --no-dev` has run in `plugin/c2pa_check/`
  - Then `vendor/provemark/c2pa-verifier/src/` is byte-identical to `src/`
    of `git archive v0.13.1` of the verifier (119 files, digest
    `a79ea80c89e6aa78a18e84380d166a3c035148850548bbe6d956b3b9d1b0759d`,
    computed as in `tests/unit/DependencyTest.php`), and
    `vendor/composer/platform_check.php` does not exist.

- **AC16 — A file judged by its parts is not called unchanged**
  - Given the test file without its optional part is uploaded (integration)
  - Then its row has `status` `valid` and `parts_only` 1
  - And the panel's sentence, for each status, is:

    | Status | English | Dutch |
    |---|---|---|
    | `valid` | Content Credentials intact for the parts in this file. The file as a whole is not as it was signed, but each part in it is. Usually this means that an optional part, such as extra image data, was removed. The signer is not checked against a trust list. | Content Credentials intact voor de delen in dit bestand. Het bestand als geheel is niet meer zoals het werd ondertekend, maar elk deel dat erin zit wel. Meestal betekent dit dat een optioneel deel, zoals extra beeldgegevens, is verwijderd. De ondertekenaar is niet gecontroleerd aan de hand van een vertrouwenslijst. |
    | `valid`, not on a list (SPEC-035 AC8) | the same, with SPEC-035's last sentence | the same, with SPEC-035's last sentence |
    | `trusted` | Content Credentials verified for the parts in this file; the signer is on a trust list. The file as a whole is not as it was signed, but each part in it is. Usually this means that an optional part, such as extra image data, was removed. | Content Credentials geverifieerd voor de delen in dit bestand; de ondertekenaar staat op een vertrouwenslijst. Het bestand als geheel is niet meer zoals het werd ondertekend, maar elk deel dat erin zit wel. Meestal betekent dit dat een optioneel deel, zoals extra beeldgegevens, is verwijderd. |
    | `expired` | Content Credentials present for the parts in this file, but the signer certificate has expired. The file as a whole is not as it was signed, but each part in it is. Usually this means that an optional part, such as extra image data, was removed. | Content Credentials aanwezig voor de delen in dit bestand, maar het certificaat van de ondertekenaar is verlopen. Het bestand als geheel is niet meer zoals het werd ondertekend, maar elk deel dat erin zit wel. Meestal betekent dit dat een optioneel deel, zoals extra beeldgegevens, is verwijderd. |

  - And a file whose whole hash matches has `parts_only` 0 and the
    sentences it has now; so has a row from before this amendment.

- **AC17 — A missing required part stays invalid** *(error path)*
  - Given the test file without its required and optional part is uploaded (integration)
  - Then its row has `status` `invalid`, `parts_only` 0 and the failure code
    `assertion.multiAssetHash.missingPart`, and the panel shows that code.

- **AC3, AC6, AC11, AC12, AC15 and the rest:** unchanged.

### References

- Verifier: tag `v0.13.1`, `CHANGELOG.md` section 0.13.1; its SPEC-094
  (amendment 5: a match still says that the hard binding failed);
  `src/Verifier/Verifier.php`, `src/Hash/MultiAssetHashCheck.php`.
- C2PA 2.4 §15.12.4.
- Plugin: `include/verification.php` (`c2pa_check_verification_summary()`),
  `include/panel.php`, `dbstruct/table_c2pa_check_verification.txt`.
- SPEC-004, SPEC-009, SPEC-013, SPEC-035 AC8.

### Open questions

- None blocking. Read in the code, seen in none of the verifier's probes:
  the list can also match while every part is present, when the signer wrote
  a wrong hash over the whole file. The sentences therefore say "usually".
