# Development environment: ResourceSpace in Docker

For tests and measurements only. Not a production setup.

Based on the official image, [`github.com/resourcespace/docker`](https://github.com/resourcespace/docker)
commit `07dbaff` (2026-06-30), BSD 3-Clause (`LICENSE` in this directory).
Changes from upstream:

- ResourceSpace **release 11.0, SVN revision 30336** is pinned as build
  arguments (`RS_RELEASE`, `RS_REVISION`) instead of following the release
  branch, so every measurement names the exact code it ran against.
- Apache listens on **8080** inside the container and is published on
  `127.0.0.1:8080` only. The installer checks the base URL from inside the
  container, so the URL must work there as well as on the host.
- Container names `c2pa-rs-app` and `c2pa-rs-db`; MariaDB pinned to `11.4`.
- Database passwords come from an untracked `db.env`.

## Start

The plugin in `../plugin/c2pa_check` is mounted read-only into the
container. Its dependency, the verifier, is installed by Composer and not
tracked, so install it first, from the repository root:

```sh
(cd plugin/c2pa_check && composer install --no-dev)
```

```sh
cd docker
cp db.env.example db.env      # then replace both change-me values
touch config.php              # must exist as a file before the first start
chmod 666 config.php          # the installer writes it from inside the container
docker compose up -d --build
```

Then either run `./install.sh`, which posts the installer form with the
values below and writes a random administrator password to `admin.local`
(`./install.sh --reset` first removes the containers and all test data), or
open <http://localhost:8080> and complete the installer by hand:

- Base URL: `http://localhost:8080`
- MySQL server: `mariadb`; database, user and password from `db.env`;
  leave the MySQL binary path empty
- Paths to ImageMagick, Ghostscript, FFmpeg, ExifTool and pdftotext: `/usr/bin`
- Administrator e-mail: a placeholder such as `admin@example.test`
- No structural plugin

`db.env`, `config.php` and `admin.local` stay untracked. `config.php` holds
the keys the installer generates (`$scramble_key`, `$api_scramble_key`);
`$scramble_key` also names the filestore folders, so replace the keys with a
reset and a new install, not by editing them.

## Integration tests

`tools/check.sh --integration` runs `tests/integration/*.sh` against this
environment. They change its state (plugin activated and deactivated, test
users and a test group, temporary lines in `config.php` that they remove
again). `download-warnings.sh` also needs `c2patool` on the host's `PATH`
(measured with 0.29.0).

## Stop or reset

```sh
docker compose down          # keeps the database and filestore volumes
docker compose down -v       # removes them: the next start needs the installer again
```

## Measured environment (2026-12-08)

From `pages/check.php` and `svn info` in the running container:

| Component | Version |
|---|---|
| ResourceSpace | release 11.0, SVN r30336 |
| Base image | Ubuntu 24.04 |
| PHP | 8.3.6 |
| Apache | 2.4.58 |
| MariaDB | 11.4.14 |
| ExifTool | 12.76 (Ubuntu package) |
| ImageMagick | 6.9.12-98 Q16 |
| Ghostscript | 10.02.1 |
| FFmpeg | 6.1.1 |

All checks report OK except "last scheduled task execution: never", which is
expected on a fresh install and does not affect metadata handling.

Note: ExifTool in the container (12.76) is older than a current local
install. Measurements of what ResourceSpace does to a file must be made with
the ExifTool inside the container; the version is recorded with each result.

## Release 11.0 r30336 compared with trunk `8952685`

`PROPOSAL.md` section 3 was read from GitHub trunk at commit `8952685`.
The code that matters for the four consequences was compared with the
release that this environment runs:

| Code | Release 11.0 r30336 | Trunk `8952685` | Difference |
|---|---|---|---|
| `include/image_processing.php`, `upload_file()` | line 25 | line 25 | 2 lines: BlurHash reset and a cache unset; no metadata change |
| `extract_exif_comment()` | line 507 | line 509 | none |
| `create_previews()` | line 1146 | line 1148 | BlurHash and preview-size cache only; `-strip` handling unchanged |
| `include/resource_functions.php`, `stripMetadata()` | line 4306 | line 4415 | none |
| `write_metadata()` | line 4339 | line 4448 | none |
| `pages/download.php`, metadata write and strip (lines 80–300) | | | none apart from an added error path; later differences are in file streaming |
| `include/config.default.php` defaults (`$exiftool_write`, `$exiftool_write_option`, `$exiftool_remove_existing`, `$metadata_report`, `$imagemagick_mpr_preserve_metadata_profiles`, `$disable_geocoding`) | | | same values |

Conclusion: for metadata handling, release 11.0 r30336 behaves as described
in `PROPOSAL.md` section 3; only the line numbers differ.
