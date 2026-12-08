# Note for provemark/c2pa-verifier: TIFF is asked for

**Date:** 2026-12-08. **From:** the ResourceSpace plugin `c2pa_check`
(this repository). **For:** the verifier repository, as input; nothing here
changes the verifier.

**Update 2026-12-08 (later the same day):** the verifier has built TIFF
support, not yet released. See *Status in the verifier* at the end. The
section *What the verifier already knows* is corrected there: the second
exclusion is the entry's **count** field, not its value-offset field.

## What was found

Measured in `docs/measurements/2026-12-08-performance.md`: a synthetic
24-megapixel uncompressed TIFF (144 MB), signed with c2patool 0.29.0 and a
throw-away test signer.

| Tool | Result |
|---|---|
| c2patool 0.29.0 | `Valid`, one status `signingCredential.untrusted` (the test signer) |
| provemark/c2pa-verifier v0.12.1 | `Invalid`, `general.error`, `format: unknown`, `has_manifest: false` |

The verifier fails closed, as intended: no false verdict. The plugin
therefore stores `unsupported` and tells the administrator "This file
format is not checked for Content Credentials".

## Why it matters here

The verifier's step 262 (2026-10-06) decided that TIFF waits until someone
asks for it, because it is rare on the web and in WordPress. A digital
asset management system is a different setting: museums and archives (the
plugin's intended users, `PROPOSAL.md` section 2) keep their masters as
TIFF, and camera raw files as DNG, which is TIFF-based. For them, a plugin
that says "not checked" on most of their masters is of limited use. This
note is that request.

## What the verifier already knows

From the verifier's step 203 (format survey), not repeated here in full:

- the store sits behind IFD tag `0xCD41` (52545), type 7 (`UNDEFINED`),
  with the value offset pointing to the store at the end of the file;
- the hard binding excludes **two** ranges: the entry's 4-byte count field
  (C2PA 2.4 §18.5.5) and the store itself, so the check that the store's
  exclusion equals the store's range has to accept a second, prescribed
  range (step 203 names this as its own amendment). *Corrected: this note
  first said "value-offset field", as step 203 did; the verifier's step
  595 measured that it is the count field, and corrected step 203;*
- c2patool reports a flipped value-offset field as
  `asset could not be parsed: TIFF/DNG out of range`.

## Suggested acceptance points (for the verifier to decide)

- A c2patool-signed TIFF (little- and big-endian) and DNG give the same
  verdict as c2patool, including `assertion.dataHash.mismatch` after one
  flipped content byte.
- The file is streamed: memory stays at a few MiB for a file of hundreds of
  MB (as for JPEG and PNG in the measurement above: 2–10 MiB).
- A TIFF without a store gives `has_manifest: false` and a known format, so
  that callers can tell "no Content Credentials" from "not checked".

## What the plugin does meanwhile

Nothing changes in the plugin: it shows TIFF as "not checked", which is
true. When a verifier version with TIFF is released, the plugin's lock file
is updated (SPEC-001 amendment 1) and existing TIFF resources would need a
re-check, which no spec covers yet (SPEC-006, out of scope: re-checking
after a verifier update).

## Status in the verifier (2026-12-08)

Built in provemark/c2pa-verifier, steps 595–602, specified as SPEC-093;
on `main`, **not released**. It changes the verifier's public constructor,
so it goes into the next minor version (0.13.0); when that is released is
not decided.

- Step 595 measured c2patool 0.29.0 and 0.28.1 on TIFFs (little- and
  big-endian, BigTIFF, one and six pages). The second exclusion is the
  count field; on more than one page c2patool appends an IFD holding only
  the C2PA tag.
- The store is read from tag 52545 in the last main IFD, else the first
  (C2PA 2.5 §14.5.2.7). The only exclusion beyond the store a TIFF may
  carry is that count field.
- A DNG is read as the TIFF it is. No DNG was measured: there was no
  public signed DNG to test with.
- Stricter than c2patool: a BigTIFF that c2patool signs with the C2PA
  entry after another entry (every single-page BigTIFF measured) is
  `Invalid` in the verifier and `Valid`/`Trusted` in c2patool. c2pa-rs
  places the count exclusion on the wrong bytes in BigTIFF; reported
  upstream as contentauth/c2pa-rs issue 3181. Classic TIFF is not
  affected.

The suggested acceptance points above, measured on the verifier's `main`
(`38ce063`) with a 24-megapixel uncompressed TIFF of 144 MB, made like the
one in `docs/measurements/2026-12-08-performance.md` and signed with
c2patool 0.29.0 and a test signer:

| Point | Result |
|---|---|
| Same verdict as c2patool | c2patool: `Valid`, `signingCredential.untrusted`; verifier: `format: tiff`, `has_manifest: true`, `Valid`, `signingCredential.untrusted`. Over the verifier's own TIFF fixtures, one flipped content byte gives `assertion.dataHash.mismatch` in both. DNG: not measured |
| Streamed | `bin/c2pa-verify` on the 144 MB file: 0.48 s, 36 MB peak resident memory for the whole PHP process (27 MB for PHP doing nothing on the same machine) |
| Known format without a store | the same TIFF unsigned: `format: tiff`, `has_manifest: false` |

For the plugin, once 0.13.0 is released: the lock file is updated
(SPEC-001 amendment 1); TIFF resources then get a real result instead of
`unsupported`; resources already checked as `unsupported` still need the
re-check that no spec covers yet (SPEC-006).

## Released (2026-12-08)

0.13.0 was released the same day and the plugin now requires it (SPEC-001
amendment 4). Measured in the plugin
([`docs/measurements/2026-12-08-verifier-0.13.0.md`](../measurements/2026-12-08-verifier-0.13.0.md)):
a signed test TIFF uploaded to ResourceSpace is `valid` with format `tiff`,
the same file with one image byte changed is `invalid` with
`assertion.dataHash.mismatch`, and the 144 MB TIFF verifies in 0.72 s at
4 MiB. Nothing further is asked of the verifier for TIFF; DNG remains
unmeasured.

