# A clean installation by the README

**Date:** 2026-12-08. **Question:** does the plugin install and work in a
ResourceSpace that has never seen it, following only `README.md`?
**Answer:** yes. Every step of the README worked as written; the plugin was
operational at once, checked uploads and older resources, and showed the
panel, the warnings, the report and the CSV. Two small findings about what
is shipped (below); nothing blocked the installation.

## Environment

- ResourceSpace release 11.0, SVN r30336, installed fresh by its installer
  (no earlier data), from this repository's `docker/` image, as a separate
  Docker Compose project with its own volumes and containers, **without**
  the development mount of the plugin; PHP 8.3.6, ExifTool 12.76. The
  development environment was stopped meanwhile and started again after.
- The plugin from a `git clone` of this repository at commit `2ed0998`.
- Composer 2 on the host; c2patool not used.

## Method: the README's steps, in order

1. `git clone` of the repository; `cd plugin/c2pa_check`;
   `composer install --no-dev`.
2. The directory `plugin/c2pa_check/`, including `vendor/`, copied into
   ResourceSpace's `plugins/` directory.
3. **Content Credentials check** activated on the Plugins page (the page's
   own form, as administrator); its setup page opened.
4. The fixtures A–E (`tests/fixtures/images/`) uploaded through the API.
5. With the plugin deactivated, B and E uploaded; the plugin activated
   again; the image's daily cron job run once by hand
   (`/etc/cron.daily/resourcespace` → `pages/tools/cron_copy_hitcount.php`
   → `batch/cron.php`).
6. The resource page of D, the report, the CSV and the setup page in Dutch
   (`?language=nl`) requested as administrator; the plugin's files
   requested over HTTP without a session; Apache's error log read.

## Results (measured)

| Step | Result |
|---|---|
| Composer | verifier v0.13.0 from the lock; the prune step kept `src/`, `LICENSE`, `composer.json` (removed 11 entries); `vendor/` 131 files, 1.2 MB |
| Copy | files readable by `www-data` |
| Plugins page | listed as "Content Credentials check"; activated; both tables created on the next page load |
| Setup page | "The plugin is operational"; PHP 8.3.6, openssl, mbstring, verifier 0.13.0, ExifTool 12.76 all OK; downloads with the default settings leave originals unchanged |
| Uploads | A `none`, B `none` with findings, C `valid`, D `valid` with findings in file and credentials, E `valid` (`tiff`), E-changed `invalid` (`tiff`) |
| Panel (D) | verdict, verifier, format, SHA-256; personal data with places; the strip warning; the map warning |
| Older resources | setup page showed 2 not checked; after one daily cron run, 0; B `none`, E `valid`; no PHP message in the cron output |
| Report | 8 in scope, 8 checked, 3 map positions copied, 4 listed; CSV as an attachment (`text/csv`), 4 rows |
| Dutch | "Content Credentials-controle", "De plugin werkt alleen als …" |
| Error log | 21 lines: 3 Apache start-up notices, 18 ImageMagick warnings about tag 52545 from the three TIFF uploads (ResourceSpace's preview step); no PHP entry |

## Findings

1. **A broken file is shipped: `vendor/bin/c2pa-verify`.** Composer writes
   a proxy for the verifier's command-line tool into `vendor/bin/`; the
   prune step removes the tool itself (`vendor/provemark/c2pa-verifier/bin/`),
   so the proxy points at nothing (run by PHP it warns twice and stops).
   Over HTTP it is served as text (200, 3 375 bytes, Composer's generic
   proxy code, no paths or versions of this installation); it has no
   `.php` extension, so Apache does not run it and SPEC-001 AC12 does not
   cover it. It is dead weight, not a hole; removing it needs a change to
   the prune step (SPEC-001 amendment 2, AC11).
2. **Version files are readable over HTTP:** `composer.json`,
   `composer.lock` and `vendor/composer/installed.json` answer 200 without
   a session, as `c2pa_check.yaml` does (and the `.yaml` of the bundled
   plugins). They say which verifier version is installed; nothing more.
3. **Default ResourceSpace copies GPS to the map position:** in a fresh
   installation with default settings, B, D and the older B got a map
   position from their file's GPS (3 of 8 resources). The plugin's map
   warning and report count this as intended (SPEC-005); it shows how
   common the case will be in real libraries.

## Not part of the README, met on the way

- The development `docker/` setup bind-mounts `config.php` from the
  directory it runs in. Run from a temporary directory that Docker Desktop
  does not share, the mount became an empty directory and the installer
  failed; without that mount the installer wrote `config.php` inside the
  container. This concerns the development environment only.
