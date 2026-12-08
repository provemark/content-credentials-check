# Note for provemark/c2pa-verifier: TIFF is asked for

**Date:** 2026-12-08. **From:** the ResourceSpace plugin `c2pa_check`
(this repository). **For:** the verifier repository, as input; nothing here
changes the verifier.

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
- the hard binding excludes **two** ranges: the entry's 4-byte value-offset
  field and the store itself, so the check that the store's exclusion
  equals the store's range has to accept a second, prescribed range (step
  203 names this as its own amendment);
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
