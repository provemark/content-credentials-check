# SPEC-029: Sign a cleaned copy with the organisation's certificate

| Field      | Value                                             |
|------------|---------------------------------------------------|
| Status     | implemented                                       |
| Author     | Maurice van Loon                                  |
| Approved   | Maurice van Loon, 2026-12-14                      |
| Supersedes | —                                                 |

> Lifecycle: `draft` → maintainer approves → `approved` → tests-first →
> `implemented` (Traceability filled). No implementation code while `draft`.
> Only the Traceability section of an `approved` spec may change without a new
> approval; everything else needs a proposed amendment.

## Problem

SPEC-027 lets a file to review be downloaded as a cleaned copy: without
personal data in its metadata, and so without Content Credentials. Whoever
receives it can no longer see where it came from. For a newsroom or an
archive that is a loss: the reason to keep Content Credentials is that a
recipient can check who published the picture.

The measurement `docs/measurements/2026-12-13-re-signing.md` shows that a
cleaned copy can get Content Credentials of its own:

- c2patool 0.29.0 signed a cleaned copy of JPEG, PNG, WebP and TIFF test
  files with a second test signer, "the organisation", in 0.01 to 0.16
  seconds per file;
- in the way called *new* (a manifest without the original), the result
  was valid for c2patool and for the plugin's verifier, with only
  `signingCredential.untrusted`, as expected for a test signer, and held
  none of the personal data of the original;
- without thumbnails: with them a TIFF grew to 21.3 MB and the verifier
  refused it; without them it was 2.5 MB and passed;
- a failed signing leaves an empty output file behind;
- c2patool is not in the ResourceSpace image.

This spec is the first of two. It signs the cleaned copy as a new manifest
of the organisation, without a link to the original. SPEC-030 adds the link
to the original, with the personal data in the original's manifests
redacted; that link cannot hide the earlier signer's name, the earlier
title or the text of earlier actions (the same measurement, section 2).

Two things lie outside the code and are only described here:

- **The certificate.** With a test or self-made certificate every recipient
  sees "unknown signer". A trusted one is bought from a certificate
  authority on the C2PA Trust List (C2PA specification 2.2 §14.4.1; the
  measurement, section 4).
- **Conformance.** A product that signs may itself have to pass the C2PA
  Conformance Program. Whether a certificate authority refuses a
  certificate to a product that has not was not confirmed. That decision
  is the organisation's and the maintainer's, not this spec's.

## Scope

**In scope**

- **Configuration by the server administrator**, in ResourceSpace's
  `include/config.php`, never on a web page: the path of c2patool, the path
  of the certificate chain, and the path of the private key (open
  question 1).
- **The setup page shows the state, read-only:** whether c2patool works and
  its version; the certificate's organisation (O), name (CN) and end date;
  whether it carries the extended key usage for C2PA signing; whether the
  key is in a safe place (AC2); and that every recipient will see that
  organisation and name.
- **A fifth choice in SPEC-026's setting: *clean and sign*.** A file to
  review is then downloaded by a user or through a share link as SPEC-027's
  cleaned copy, signed with the organisation's certificate. The choice can
  only be saved while signing is configured and works (AC1).
- **What the new manifest holds:** only a fixed list, settled in step 1: the
  plugin as the claim generator, with its version; a neutral title (open
  question 3); the actions that the specification requires, without a
  description or the name of a ResourceSpace user; no thumbnails; no
  ingredient that names or shows the original.
- **The check after signing** (AC4): nothing is sent that the plugin has
  not verified.
- **One original and a collection's download,** as SPEC-027.
- **English and Dutch.**
- **c2patool in the development ResourceSpace** for the integration tests
  (step 1; a download, which needs the maintainer's separate permission).

**Out of scope** (each needs its own spec before it may be built)

- A link to the original, and redacting its personal data (SPEC-030).
- An external signer instead of a key file (c2patool `--signer-path`, a key
  vault or a KMS) (open question 1).
- A time-stamp from a time-stamp authority (open question 4).
- Signing anything other than SPEC-027's cleaned copy; signing originals.
- Storing a signed copy, as an alternative file or otherwise.
- Choosing, buying or managing a certificate; trust lists beyond what the
  verifier already reads; the C2PA Conformance Program.

## Behavior

Below, *files to review* are those of SPEC-026; *the copy* is SPEC-027's
cleaned copy, which has passed SPEC-027 AC3.

- **AC1 — The setting** *(unit and integration)*
  - Given signing configured and working (AC2), the setup page offers
    *clean and sign* next to off, warn, block and clean, saved and kept as
    SPEC-026 AC1.
  - Given signing not configured or not working, *clean and sign* cannot
    be saved, and the page says why (AC2's reason).
  - Given *clean and sign* saved, and signing stops working later (the
    tool removed, the certificate expired): files to review are blocked as
    SPEC-026 AC4 (open question 2), and the setup page says why.

- **AC2 — The configuration** *(unit and integration)* *(error path)*
  - Signing works only when all of these hold; otherwise the setup page
    names the first that fails, without showing a path or a part of the
    key:
    1. c2patool runs and gives a version within SPEC-007's time limit.
    2. The certificate chain can be read, and its first certificate is
       valid today.
    3. The first certificate carries the extended key usage
       `c2pa-kp-claimSigning`, or one that the specification accepts
       for earlier certificates (settled in step 1).
    4. The key file is outside ResourceSpace's web folder and cannot be
       read by every user of the server.
    5. The key type gives an algorithm c2patool supports (for example
       P-256 → `es256`), and a test signature with it, on a copy made for
       the purpose, is verified (step 1 settles whether this check is
       needed on every page view or only after a change).
  - The plugin never reads the key's content, never stores, shows or logs
    it, and passes only its path to c2patool.

- **AC3 — One original** *(integration)*
  - Given *clean and sign* and a file to review in one of SPEC-027's
    formats, when a user or a share link downloads the original, they get
    the copy signed with the organisation's certificate, under the
    original's file name, and it passes AC4.
  - An administrator gets the original, with SPEC-026's warning.

- **AC4 — The check after signing** *(unit and integration)*
  - A signed copy is sent only if all of these hold, otherwise nothing of
    it is:
    1. c2patool ended without an error, within its time limit.
    2. The plugin's verifier finds exactly one manifest, valid; the only
       failure allowed is `signingCredential.untrusted`, and only when the
       certificate is not on a trust list the verifier reads.
    3. The manifest's signer is the configured certificate.
    4. The manifest holds only what the fixed list of step 1 allows, and
       the plugin's own checks (SPEC-003, SPEC-014, SPEC-015, SPEC-021,
       SPEC-028) find nothing in the file or the manifest.
    5. Apart from the part that holds the Content Credentials, the signed
       copy has the same parts as the copy (SPEC-027 AC3, item 3), and,
       decoded, the same pixels.

- **AC5 — When it fails** *(unit and integration)* *(error path)*
  - Signing not working, c2patool failing, too slow or ending with an
    error, an empty or partial output file, a result that fails AC4, or
    any error of the plugin: the original is blocked as SPEC-026 AC4 says
    (open question 2). No partial file, no PHP error page, never the
    original, never an unsigned copy without a word.
  - Nothing that c2patool writes to its error output is logged or shown.

- **AC6 — A collection** *(integration)*
  - As SPEC-027 AC5, with signed copies instead of cleaned ones; a file
    whose signed copy fails is left out.

- **AC7 — Nothing lasts** *(unit and integration)*
  - As SPEC-027 AC6: the originals and alternative files are unchanged
    (SHA-256); no copy, signed copy, manifest definition or settings file
    remains after a download, a failed signing or a download the user
    broke off.

- **AC8 — What the user and the administrator read** *(unit and integration)*
  - The resource page tells a user and a share link that the original is
    downloaded as a copy without personal data in its metadata, with
    Content Credentials of the organisation, by the organisation's name as
    in the certificate (open question 5).
  - The setup page says, with *clean and sign*, what the copy holds and
    what it does not (no link to the original), that a test or self-made
    certificate makes every recipient see "unknown signer", and names the
    ways SPEC-026 does not reach.

## Steps

1. **Measure**, no code of the plugin:
   - the manifest definition: what c2patool puts in a manifest without an
     ingredient (the measurement saw it take the copy itself as parent),
     which title, actions and claim generator result, and whether anything
     of the host (a path, a temporary file name, a user) ends up in it;
     the fixed list of AC4 item 4 follows from this;
   - the extended key usages the specification and c2patool accept;
   - the failures: no tool, a wrong or unreadable key, an expired
     certificate, a key that does not match the certificate, an
     unsupported key type, a time-out; what c2patool returns and leaves
     behind for each;
   - c2patool in the ResourceSpace image: whether a release build for
     Linux runs there. This needs a download of c2patool (file name,
     source and size given when asking), and is done only after the
     maintainer's separate permission;
   - how long signing and the check of AC4 take for a large file of each
     format.
2. The configuration and the setup page's state (AC2, AC1 without saving).
3. Signing and the check, as functions, without a download (AC4, AC5).
4. The setting, one original and a collection (AC1, AC3, AC6, AC7).
5. The texts (AC8).

## References

- SPEC-007 (time limits), SPEC-022 (mark), SPEC-026 (files to review,
  block, the setting, the setup page), SPEC-027 (the cleaned copy and its
  check), SPEC-003, SPEC-014, SPEC-015, SPEC-021, SPEC-028 (the plugin's
  checks).
- Measured: `docs/measurements/2026-12-13-re-signing.md`,
  `tests/measurements/re-sign.py` (c2patool 0.29.0, c2pa-rs 0.92.0).
- Specification, as read for the measurement: C2PA Technical Specification
  2.2, §14.4.1 (trust), §6.8 and §18.14 (redaction, for SPEC-030). Which
  actions a manifest without an ingredient must hold, and which extended
  key usages are accepted, is read in step 1 and named there by section.
- ResourceSpace 11.0 r30336: as SPEC-027 (`pages/download.php`, hook
  `modifydownloadpath`; `process_collection_download()`, hook
  `replacedownloadfile`); `include/config.php` for the paths.
- Oracle: c2patool (version pinned in step 1), `c2patool <file>
  --detailed`; the verifier bundled with the plugin.
- Reasoned, not run: a path to a program or a key set through a web page
  would let anyone who can save the setup page run a program of their
  choice or read a file of their choice; hence the paths are only in
  `include/config.php`.

## Design sketch

Illustrative, not binding.

```php
// include/config.php (set by the server administrator)
$c2pa_check_c2patool = '/usr/local/bin/c2patool';
$c2pa_check_sign_chain = '/etc/c2pa/organisation-chain.pem';
$c2pa_check_sign_key = '/etc/c2pa/organisation.key';

// include/sign.php
// c2pa_check_signing_state(): array{ok: bool, reason: string,
//     version: ?string, organization: ?string, name: ?string, until: ?string}
// c2pa_check_signed_copy(string $copy, string $extension): ?string
//     the path of a signed copy that passed AC4, or null; a manifest
//     definition and settings file (thumbnails off) in ResourceSpace's
//     temporary folder, c2patool through c2pa_check_run_limited() with
//     arguments, never a shell; everything removed before null is returned.
```

The guard (SPEC-026, SPEC-027) calls `c2pa_check_signed_copy()` on the
cleaned copy where *clean* would send it.

## Privacy

The signed copy is SPEC-027's cleaned copy plus a manifest that holds only
the fixed list of AC4: the organisation's certificate, the plugin as
generator, a neutral title and the required actions. It names no
ResourceSpace user, file name or original.

Every recipient sees the organisation (O) and name (CN) in the certificate.
If the certificate names a person, that person's name goes out with every
file; the setup page shows the name before *clean and sign* can be chosen.

The key stays where the server administrator put it. The plugin reads only
its path and its file permissions. Nothing of the key, the certificate's
path or c2patool's error output is stored, shown or logged. The setting is
the only thing stored.

## Open questions

All resolved as proposed, Maurice van Loon, 2026-12-14.

1. **Where the configuration lives, and which signer.** Proposed: the
   three paths in `include/config.php`, set by the server administrator,
   and a key file only. The other choices: paths on the setup page
   (rejected: see References, reasoned); an external signer
   (`--signer-path`, KMS) now. Proposed to leave the external signer to a
   later spec.
2. **When signing fails.** Proposed: block, as *block* does, so the page
   text (AC8) is never wrong. The other choice: send the unsigned cleaned
   copy, which holds no personal data either, but without the Content
   Credentials the page promised.
3. **The title in the new manifest.** The download's file name can hold a
   name. Proposed: a fixed title per format, for example `image.jpg`,
   settled in step 1 against what c2patool requires.
4. **A time-stamp.** Without one, the signature is judged against the
   certificate's dates, and a recipient's verifier may call it expired once
   the certificate has ended (SPEC-013). A time-stamp needs a request to a
   time-stamp authority for every download. Proposed: none in this spec; a
   later spec can add an optional authority in `include/config.php`.
5. **Wording.** Proposed:

   | | English | Dutch |
   |---|---|---|
   | option | Clean and sign | Opschonen en ondertekenen |
   | resource page | This file is downloaded as a copy without personal data in its metadata, with Content Credentials of %s. | Dit bestand wordt gedownload als kopie zonder persoonsgegevens in de metadata, met Content Credentials van %s. |
   | setup page | With Clean and sign, files are cleaned as with Clean and then signed with the certificate below. The copy does not refer to the original. With a test or self-made certificate, everyone who checks the file sees an unknown signer. | Met Opschonen en ondertekenen worden bestanden opgeschoond zoals bij Opschonen en daarna ondertekend met het certificaat hieronder. De kopie verwijst niet naar het origineel. Met een test- of zelfgemaakt certificaat ziet iedereen die het bestand controleert een onbekende ondertekenaar. |
   | setup page, the name | Everyone who receives a signed copy sees this organisation and name. | Iedereen die een ondertekende kopie ontvangt, ziet deze organisatie en naam. |

6. **c2patool in the development image.** Proposed: a release build for
   Linux, pinned by version and SHA-256, added to the development image
   only, never to the plugin's release archive. Asked for separately in
   step 1, because it is a download.

## Traceability

Filled when status becomes `implemented`. Every acceptance criterion maps to at
least one test; every source file maps back to this spec.

| Acceptance criterion | Test (file :: name / group) | Source (file/symbol) |
|----------------------|-----------------------------|----------------------|
| AC1 | `tests/unit/CleanSignSettingTest.php`, `tests/integration/sign-download.sh` | `include/guard.php` (`c2pa_check_guard_mode`, `c2pa_check_guard_cleans`, `c2pa_check_guard_blocks`), `include/levels.php` (`c2pa_check_settings_to_save`), `include/setup_page.php` (`c2pa_check_render_profile`), `pages/setup.php`, `languages/en.php`, `languages/nl.php` |
| AC2 | `tests/unit/SigningStateTest.php`, `tests/unit/SigningSetupPageTest.php` (group SPEC-029), `tests/integration/signing-setup.sh` | `include/sign.php` (`c2pa_check_signing_config`, `c2pa_check_signing_state`, `c2pa_check_signing_purpose`, `c2pa_check_signing_alg`, `c2pa_check_test_signature`), `include/setup_page.php` (`c2pa_check_render_signing`), `pages/setup.php`, `languages/en.php`, `languages/nl.php`, `docker/Dockerfile` (stage `c2patool`) |
| AC3 | `tests/integration/sign-download.sh` | `include/guard.php` (`c2pa_check_guard_clean_download`, `c2pa_check_guard_copy`, `c2pa_check_guard_sign`), `hooks/all.php` (`HookC2pa_checkAllModifydownloadpath`) |
| AC4 | `tests/unit/SignCopyTest.php` (group SPEC-029), `tests/integration/sign-download.sh` | `include/sign.php` (`c2pa_check_sign_copy`, `c2pa_check_signed_passes`, `c2pa_check_manifest_fixed`, `c2pa_check_parts`), `include/verification.php` (`c2pa_check_verification_summary`) |
| AC5 | `tests/unit/SignCopyTest.php` (group SPEC-029), `tests/integration/sign-download.sh` | `include/sign.php` (`c2pa_check_sign_copy`, `c2pa_check_run_tool`) |
| AC6 | `tests/integration/sign-download.sh` | `include/guard.php` (`c2pa_check_guard_collection_file`), `hooks/all.php` (`HookC2pa_checkAllReplacedownloadfile`, `HookC2pa_checkAllModifycollectiondownload`) |
| AC7 | `tests/unit/SignCopyTest.php`, `tests/integration/sign-download.sh` | `include/sign.php` (`c2pa_check_sign_copy`), `include/guard.php` (`c2pa_check_guard_copy`) |
| AC8 | `tests/unit/CleanSignTextsTest.php`, `tests/integration/sign-download.sh` | `include/guard.php` (`c2pa_check_render_guard_warning`, `c2pa_check_guard_signer`), `hooks/view.php` (`HookC2pa_checkViewRenderbeforerecorddownload`), `include/setup_page.php` (`c2pa_check_render_profile`), `pages/setup.php`, `languages/en.php`, `languages/nl.php`, `README.md` |
