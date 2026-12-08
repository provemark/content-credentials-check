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
