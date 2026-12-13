# Signing a cleaned copy again: can it be done, and what stays

Before SPEC-029 and SPEC-030. Measured on 2026-12-13 on the host
(c2patool 0.29.0, c2pa-rs 0.92.0, ExifTool 13.55), with the plugin's
verifier and checks run in the ResourceSpace image (verifier 0.13.0).
Nothing of the plugin was changed. Only throw-away test signers were used,
their names marked as tests.

## 1. What was measured

`tests/measurements/re-sign.py`: JPEG, PNG, WebP and TIFF images with
marked fictitious values in the file (EXIF, XMP) and in their Content
Credentials (a creator in `cawg.metadata`, a GPS position in
`c2pa.metadata`, a description in the `c2pa.created` action, the title),
signed by a test signer whose name is marked; and the signed test images
D, I, J and E as they are. Each was cleaned as SPEC-027 cleans it, then
signed by a second test signer, "the organisation", in five ways:

| Way | What |
|---|---|
| parent | the original as parent ingredient, as c2patool does it by default |
| parent-redacted | the same, with every assertion of the original's manifests redacted that the specification lets be redacted |
| redact-actions | as parent-redacted, with the actions redacted as well |
| new | a manifest without the original (c2patool still takes the copy itself as parent) |
| candidate | as parent-redacted, with a `c2pa.redacted` action per redacted assertion (reason `c2pa.PII.present`) and without thumbnails |

## 2. Results

| Way | Signed | c2patool | Plugin's verifier | Personal data left |
|---|---|---|---|---|
| parent | 8 of 8 | Valid | Valid, except the large TIFF (below) | everything that was in the original's Content Credentials |
| parent-redacted | 8 of 8 | Valid | Valid | the earlier signer's name, the earlier title, the earlier action's description |
| redact-actions | 0 of 8 | refused: "assertion could not be redacted" | — | — |
| new | 8 of 8 | Valid | Valid | none; no link to the original |
| candidate | 8 of 8 | Valid | Valid | as parent-redacted |

"Valid" means: the signature, the hashes and the ingredient check pass; the
only failure is `signingCredential.untrusted`, as expected for a test
signer. In every result the pixels are those of the cleaned copy, and the
plugin finds nothing in the file itself. Signing took 0.01 to 0.16 seconds
per file.

What the plugin's own checks find in the manifests of the candidate: the
title of the earlier version (`file_name`), in all 8; in image I also an
"ingredient thumbnail" of the version before that, which is not there:
its assertion was redacted, and only the reference to it is left (a false
finding of the plugin, SPEC-014/015). The plugin does not report the
earlier signer's name or an action's description, although they are there.

The redactions are recorded in the new claim (`redacted_assertions`), as
the specification requires; c2patool did not add a `c2pa.redacted` action
by itself; given in the manifest definition, it was accepted.

## 3. Findings on the way

- **TIFF and thumbnails.** c2patool makes very large thumbnails for a
  TIFF: the test TIFF of 640×480 had a manifest of 6.3 MB. With the
  original as parent the manifest grew to 18.9 MB, and the plugin's
  verifier refused it: "the store of tag 52545, 18885930 bytes, exceeds
  the limit of 16777216 bytes". Without thumbnails (`[builder.thumbnail]
  enabled = false`) the TIFF went from 21.3 MB to 2.5 MB, and passed.
- **A failed signing leaves an empty output file** (0 bytes). Whoever
  calls c2patool must remove it.
- **c2patool is not in the ResourceSpace image.** An administrator would
  have to install it; whether a Linux build runs in the container was not
  measured.

## 4. From the specification and the trust lists (read, not measured)

C2PA specification 2.2 (spec.c2pa.org), section numbers as there:

- Redacting is recorded in the claim's `redacted_assertions` (§6.8, shall);
  a `c2pa.redacted` action with the URI and a reason is strongly
  recommended (§6.8, should; §18.14). Actions and hard bindings may not be
  redacted (§6.8); a validator fails a redacted action with
  `assertion.action.redacted`.
- Only assertions can be redacted. The claim itself (with its title) and
  the signer's certificate are signed and stay; this is reasoning, the
  specification names no rule for it.
- A signer is trusted when its certificate chains to the C2PA Trust List
  (§14.4.1). Since 2026-01-01 the earlier Interim Trust List takes no new
  entries. Certificates are sold by certificate authorities on the list;
  the CAI's page names DigiCert, SSL.com, Tauth Labs and Trufo (April
  2026). Conforming products must use such a certificate, and a product
  becomes conforming through the C2PA Conformance Program (legal
  agreement, evidence, security architecture). Whether a CA refuses a
  certificate to a product that is not conforming was not confirmed.
- New certificates carry the EKU `c2pa-kp-claimSigning`; earlier, the EKU
  `emailProtection` or `documentSigning` was required.
- Sources: https://spec.c2pa.org/specifications/specifications/2.2/specs/C2PA_Specification.html,
  https://opensource.contentauthenticity.org/docs/conformance/trust-lists,
  https://opensource.contentauthenticity.org/docs/signing/get-cert,
  https://opensource.contentauthenticity.org/docs/conformance/,
  https://github.com/c2pa-org/conformance-public/tree/main/trust-list.

## 5. What this means for SPEC-029 and SPEC-030

Reasoned from the above, for the decision; not yet a design.

- Technically it can be done: c2patool signs a cleaned copy of all four
  formats with the original as ingredient, the personal data in the
  original's assertions redacted, and the plugin's verifier accepts it.
- What cannot be removed this way, and must be said: the earlier signer's
  name, the earlier title, and what is written in the earlier actions.
  When that is not acceptable, only "new" is left: valid Content
  Credentials of the organisation, without a link to the original.
- Thumbnails off, and the plugin's checks taught that a redacted thumbnail
  is no longer there and that a signer's name and an action's text in an
  earlier version are findings.
- The certificate is the barrier for real use: a test or self-made
  certificate gives "untrusted" everywhere. A trusted one is bought from
  a CA on the C2PA Trust List, and the plugin, as the product that signs,
  may itself have to pass the Conformance Program.
