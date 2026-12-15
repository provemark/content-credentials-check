# The programme's trust lists, on real files

Measured 2026-12-15 with the plugin's own code (`c2pa_check_trust_read()`,
`c2pa_check_trust_settings()`, `c2pa_check_verify_stream()`), verifier
`provemark/c2pa-verifier` 0.13.0, PHP 8.5. For SPEC-035.

## The lists

From `c2pa-org/conformance-public`, directory `trust-list/` (CC BY 4.0), branch
`main` on 2026-12-15. They are not in this repository.

| File | Bytes | Issued | Number | Certificates | SHA-256 |
|---|---|---|---|---|---|
| `C2PA-TRUST-LIST.json` | 82,614 | 2026-11-26 | 8 | 36 | `1fe77bffb429a4168dc474ac827ce78836bd55ad864a125f4c0a64e127986cc9` |
| `C2PA-TSA-TRUST-LIST.json` | 56,164 | 2026-11-25 | 5 | 24 | `ecf7b7e60823869b60db2630c18a64673e1c44d8387058231543ba502786f9b5` |

Both are accepted, well within the limits of 1 MB and 256 certificates.

## The files

All JPEG, PNG, WebP and TIFF samples in the verifier's own repository, most of
them made to be wrong. The verdict of exactly two changes. These are the files
from a product whose content is as it was signed:

| File | Signer | Without lists | With both lists |
|---|---|---|---|
| Google Pixel 10, 2025-09-19 | Google LLC | certificate expired | **trusted** (its time-stamp counts) |
| OpenAI picture, 2026-08-26 | OpenAI OpCo, LLC | intact | **trusted** |
| Adobe Lightroom Classic, 2026-04-25 | Adobe Inc. | certificate expired | certificate expired |
| Microsoft Bing, 2026-06-09 | Microsoft Corporation | certificate expired | certificate expired |

No file that is invalid without the lists becomes anything else with them.

## What it means

- The list for signers has an entry of Adobe Inc., "Adobe Product Issuing CA".
  The Lightroom file is signed under another authority of Adobe, "Adobe Product
  Services G4", which is not on it; and its time-stamp is from an authority
  that is not on the list for time-stamps. Whether Adobe's newer files are
  trusted was not measured.
- So a file of a well-known maker can be "not on a trust list" or "certificate
  expired" with nothing wrong with it. The panel says so.
- A handful of files says nothing about how many files in a library will be
  trusted.
