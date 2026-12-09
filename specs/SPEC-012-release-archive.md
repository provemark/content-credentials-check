# SPEC-012: Release archive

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

Today the plugin can only be installed from source: clone the repository,
run Composer in the checkout, copy the plugin directory
(`README.md`, "Installation from source"). That needs Composer and PHP on
the administrator's machine, and the result depends on running Composer in
the checkout (the prune step, SPEC-001 AC11, is run from the repository).
The clean installation of 2026-12-08
(`docs/measurements/2026-12-08-clean-install.md`) showed the steps work,
but an administrator who only wants to install the plugin should not need
a development tool chain.

`PROPOSAL.md` section 6 planned "a `.rsp` package". Established from the
source of ResourceSpace release 11.0, SVN r30336 (the development
installation, `docker/`):

- `pages/team/team_plugins.php` has no upload of plugins: it lists the
  plugins found in `plugins/` and in `$storagedir/plugins/` (lines 107–111,
  `load_plugins()`), and activates or deactivates them. No file in the
  release handles `.rsp`.
- `include/plugin_functions.php` `get_plugin_path()` still looks in
  `$storagedir/plugins/` "for user uploaded plugins", and
  `include/config.default.php` still mentions "upload of new plugins" in the
  comment on `$execution_lockout`: remnants, with no upload left to use them.

So in 11.0 a third-party plugin is installed by putting its directory into
`plugins/` by hand. A `.rsp` file has nothing to open it. What an
administrator needs is an archive that unpacks to that directory, complete
with the verifier.

The plugin must live in `plugins/`, not in `$storagedir/plugins/`: its
pages include ResourceSpace by a path relative to `plugins/c2pa_check/`
(`pages/setup.php`, `pages/report.php`: `__DIR__ . '/../../../include/boot.php'`),
and `include/plugin_functions.php` line 174 loads a plugin's language file
from `plugins/` only.

## Scope

**In scope**

- `tools/build-release.sh <tag>`: builds, from a git tag of this
  repository, one archive `c2pa_check-<version>.zip` and a checksum file
  `c2pa_check-<version>.zip.sha256`, in a directory given on the command
  line or in a temporary build directory, never inside the working tree's
  tracked files.
  - The plugin's files are taken with `git archive <tag> plugin/c2pa_check`,
    not from the working tree, so local changes and untracked files cannot
    get in.
  - The verifier is installed with `composer install --no-dev` from the
    tag's `composer.lock`, then pruned (SPEC-001 AC11, amendment 5).
  - The archive holds one top-level directory, `c2pa_check/`, so it unpacks
    into `plugins/` as `plugins/c2pa_check/`.
- **Reproducible:** two builds of the same tag give byte-identical
  archives (fixed file times taken from the tag's commit, fixed
  permissions, sorted entries, no extra fields with owner or local time).
- `<version>` is the `version` in the tag's `c2pa_check.yaml`; the build
  refuses a tag whose name is not `v<version>`.
- README: a section "Installation from a release archive" above
  "Installation from source": unpack into `plugins/`, check the checksum,
  activate, open the setup page.

**Out of scope** (each needs its own spec before it may be built)

- Creating a tag, a GitHub release, or publishing the archive anywhere.
  Building is local; publishing is Maurice's decision each time.
- Signing the archive (GPG, Sigstore). The checksum guards against a broken
  download, not against a forged one.
- Installing into `$storagedir/plugins/`, an upload page, or a `.rsp`
  format.
- Updating an installed plugin in place (what happens to the tables and
  the settings when a newer version is unpacked over an older one).
- Changing the version number scheme of `c2pa_check.yaml`.

## Behavior

- **AC1 — The archive installs and works**
  - Given a fresh ResourceSpace 11.0 r30336 from `docker/` as in
    `docs/measurements/2026-12-08-clean-install.md`, without the
    development mount
  - When the archive built from a tag is unpacked into `plugins/`, and the
    plugin is activated on the Plugins page
  - Then its setup page says the plugin is operational with the verifier
    version of the tag's `composer.lock`, and an upload of fixture D gives
    the same stored rows (apart from times and `ref`) as in the
    development installation.

- **AC2 — Exactly the plugin, nothing else**
  - Then the archive's entries are exactly: the files of
    `plugin/c2pa_check/` in `git archive <tag>`, under `c2pa_check/`, plus
    `vendor/` as Composer and the prune step leave it (`autoload.php`,
    `composer/`, and `provemark/c2pa-verifier/` with `src/`, `LICENSE`,
    `composer.json`); no `vendor/bin/`, no tests, no files from outside
    the plugin directory, no `.git` data, no links.
  - And `vendor/provemark/c2pa-verifier/src/` is byte-identical to `src/`
    of the pinned verifier tag (SPEC-001 AC8).

- **AC3 — Reproducible**
  - When the same tag is built twice, in different directories, at
    different times
  - Then the two archives and checksum files are byte-identical.

- **AC4 — The checksum file**
  - Then `c2pa_check-<version>.zip.sha256` holds one line in the format of
    `sha256sum` (`<hex>  c2pa_check-<version>.zip`), and
    `shasum -a 256 -c` accepts it.

- **AC5 — Refusals** *(error path)*
  - Given a tag that does not exist, a tag whose name is not `v` followed
    by the `version` in its `c2pa_check.yaml`, an output directory inside
    the repository's working tree, or a failing `composer install`
  - When the build runs
  - Then it exits non-zero with a message saying which, and leaves no
    archive or checksum file behind (not even a partial one).

- **AC6 — Nothing private in the archive**
  - Then no entry contains the build machine's paths, user name or host
    name (checked by searching every file in the archive for the build
    directory, `$HOME` and `$USER`), and no entry has an owner or group
    other than none/0.

## References

- ResourceSpace release 11.0, SVN r30336: `pages/team/team_plugins.php`
  (lines 107–111, `load_plugins()` on `plugins/` and
  `$storagedir/plugins/`; no upload); `include/plugin_functions.php`
  `get_plugin_path()` and line 174 (language file from `plugins/` only);
  `include/config.default.php` (`$execution_lockout` comment).
- `docs/measurements/2026-12-08-clean-install.md` (the method AC1
  repeats, with the archive in place of the source steps).
- SPEC-001 AC8 (pinned verifier, digest of `src/`), AC11 (prune step,
  amendment 5), AC12 (no plugin file does anything over HTTP).
- `git archive` (commit times as file times); Composer 2
  `install --no-dev` from a lock file.
- Oracle for AC2: `git archive <tag> plugin/c2pa_check` and the digest of
  the verifier's `src/` in `tests/unit/DependencyTest.php`.
- Reasoned, not measured: that `zip` with fixed times, `-X` (no extra
  fields) and sorted input is byte-reproducible on macOS and Linux; AC3
  tests it.

## Design sketch

```sh
tools/build-release.sh v0.1 [out-dir]
#  1. refuse unless tag exists and its c2pa_check.yaml says version 0.1
#  2. tmp=$(mktemp -d); git archive v0.1 plugin/c2pa_check tools/prune-vendor.php | tar -x -C "$tmp"
#  3. (cd "$tmp/plugin/c2pa_check" && composer install --no-dev --no-interaction)
#  4. set every mtime to the tag's commit time; chmod 644 files, 755 dirs
#  5. (cd "$tmp/plugin" && find c2pa_check -print | LC_ALL=C sort | zip -X -D -@ out.zip)
#  6. write the .sha256 next to it; move both into out-dir only when complete
```

## Privacy

The archive holds the plugin's code, its language files, the verifier and
licences. No test material, no personal data, no paths or names of the
build machine (AC6).

## Open questions

- **Format** — resolved 2026-12-08 by Maurice: `.zip` only, as
  proposed. Was: proposal: `.zip` only. Opens on every desktop an
  administrator might download it on and is the usual format for PHP
  plugins; ResourceSpace 11.0 has no format of its own. Alternative:
  `.tar.gz` as well, or only, which Linux servers unpack without `unzip`.
- **`composer.json` and `composer.lock` in the archive** — resolved
  2026-12-08 by Maurice: kept, as proposed. Was: proposal: keep them. They record exactly which verifier the archive holds and let
  anyone rebuild `vendor/`; they are already readable over HTTP in a
  source installation (clean install, finding 2). Alternative: leave them
  out, as the archive does not need Composer.
- **Version 0.1** — resolved 2026-12-08 by Maurice: as proposed. Was:
  the first archive would be `c2pa_check-0.1.zip` from a
  tag `v0.1`, as `c2pa_check.yaml` says now. Creating that tag is a
  separate step on Maurice's word (out of scope); the tests build from a
  temporary tag in a temporary clone.

## Traceability

Filled when status becomes `implemented`.

| Acceptance criterion | Test (file :: name / group) | Source (file/symbol) |
|----------------------|-----------------------------|----------------------|
| AC1 | `tests/release/install-archive.sh` (run by `tools/check.sh --release`): fresh ResourceSpace 11.0 r30336 as Compose project `c2pa-release` on port 8081; archive from a temporary tag; Plugins page, activation, `data-operational="yes"`, the locked verifier version, D's stored rows equal to D's rows in the development installation, no PHP line in the error log | `tools/build-release.sh`; `README.md` ("Installation from a release archive"); `tools/check.sh` (`--release`) |
| AC2 | `tests/tools/build-release.test.sh` :: "AC2 …" (8 checks: against `git archive` of the tag, byte for byte; vendor pattern; no `vendor/bin`; verifier `src/` digest from `tests/unit/DependencyTest.php`; no links, tests or `.git`) | `tools/build-release.sh` (`git archive`, `composer install --no-dev`, prune step) |
| AC3 | `tests/tools/build-release.test.sh` :: "AC3 …" (two builds, the second under umask 002, two seconds apart; times; modes) | `tools/build-release.sh` (`TZ=UTC`, `touch -t`, `chmod`, sorted input, `zip -X -D`) |
| AC4 | `tests/tools/build-release.test.sh` :: "AC4 …" | `tools/build-release.sh` (`shasum -a 256`) |
| AC5 | `tests/tools/build-release.test.sh` :: "AC5 …" (unknown tag, tag not `v<version>`, output inside the working tree, broken `composer.lock`, missing output directory) | `tools/build-release.sh` (`refuse()`; output moved only when complete) |
| AC6 | `tests/tools/build-release.test.sh` :: "AC6 …" (no extra fields; no build path, `$HOME`, user or host name) | `tools/build-release.sh` (`zip -X`) |

Notes from implementation (step 1):

- The test builds from a temporary clone with a temporary tag, after
  adding an untracked file and a local change to the clone's plugin
  directory; neither reaches the archive.
- zip stores times in steps of two seconds, so the build uses the tag's
  commit time rounded down to an even second.
- A missing output directory is refused rather than created (fail
  closed).
- Mutations, each caught: the working tree instead of the tag; zip
  without `-X`; no fixed times; a failing Composer ignored; no
  working-tree check; no tag/version check; extra files in the output.
  "No fixed file modes" first survived (git and Composer give 644 under
  the usual umask); the second build now runs under umask 002 and
  catches it.
- Measured: the archive of the current plugin has 156 entries, 357.5 KiB.

Notes from implementation (step 2):

- Red first: with an archive built without `vendor/` (a mutation of the
  build script) the setup page was not operational, the verifier version
  was missing and D got no rows (3 failed). Green with the real archive;
  one run took about 20 seconds with the Docker image cached, and left no
  container or volume behind.
- The fresh installation runs next to the development one: its base URL
  is `http://localhost:8080` inside the container (the installer checks it
  from there), and the host reaches it on port 8081.
- The archive is unpacked on the host and copied into the container with
  `docker cp`; the image has no `unzip`.
