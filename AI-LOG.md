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
