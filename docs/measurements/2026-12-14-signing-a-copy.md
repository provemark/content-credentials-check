# Signing a cleaned copy as a new manifest: what goes in, and what fails

SPEC-029 step 1. Measured on 2026-12-14 with
`tests/measurements/sign-copy.py`: on the host c2patool 0.29.0 (c2pa-rs
0.92.0) and ExifTool 13.55; the plugin's verifier (0.13.0) and checks run
in the ResourceSpace image. Only throw-away test signers were used, their
names marked as tests. Nothing of the plugin was changed.

## 1. What c2patool puts in a new manifest

Cleaned copies (SPEC-027's cleaning) of a JPEG, PNG, WebP and TIFF of
640×480, under a name like the plugin's temporary files, signed with a
manifest definition that gives the algorithm, the key and chain paths, a
claim generator (`c2pa_check`, version `0.1`) and, or not, a title. Thumbnails
off (`[builder.thumbnail] enabled = false`).

| | With a title (`image.<ext>`) | Without a title |
|---|---|---|
| c2patool | Valid, only `signingCredential.untrusted` | the same |
| Title in the claim | `image.<ext>` | **the output file's name** |
| Host traces in the file (temporary name, work folder, user, host name) | none | the temporary name |
| Pixels, decoded | the same as the copy | the same |

With a title, in all four formats:

- Claim fields: `alg`, `claim_generator_info`, `claim_version` (2),
  `created_assertions`, `dc:title`, `instanceID`, and the signature.
- Claim generator: the name and version given, plus
  `org.contentauth.c2pa_rs: 0.92.0`, which c2patool adds.
- Assertions: `c2pa.actions.v2` with one action, `c2pa.opened`, pointing at
  `c2pa.ingredient.v3`; that ingredient holds only `dc:format`, an
  `instanceID` and `relationship: parentOf` (no title, no thumbnail); and
  the hard binding `c2pa.hash.data`. c2patool takes the copy itself as
  this parent ingredient; the original is not named.
- The plugin's verifier: Valid, only `signingCredential.untrusted`; the
  signer as in the test certificate. The plugin's own checks find nothing
  in the file and nothing in the manifest.

## 2. Extended key usage

| EKU of the signer's certificate | c2patool | Plugin's verifier |
|---|---|---|
| c2pa-kp-claimSigning (1.3.6.1.4.1.62558.2.1) | signs; Valid | Valid |
| emailProtection | signs; Valid | Valid |
| documentSigning (1.3.6.1.5.5.7.3.36) | signs; Valid | Valid |
| claimSigning and emailProtection | signs; Valid | Valid |
| timeStamping | **signs; Valid** | Valid |
| serverAuth only | refuses: "the certificate is invalid" | — |
| anyExtendedKeyUsage | refuses | — |
| no EKU extension | refuses | — |

c2pa-rs 0.92.0 accepts by default emailProtection, documentSigning,
timeStamping, OCSPSigning, a Microsoft C2PA signing OID and
c2pa-kp-claimSigning (`sdk/src/crypto/cose/valid_eku_oids.cfg`, read at
tag `c2pa-v0.92.0`).

The specification (C2PA 2.2, read): the EKU extension shall be present in
an end-entity certificate and anyExtendedKeyUsage shall not be
(§14.5.1.1); a certificate valid for timeStamping or OCSPSigning shall be
valid for exactly one of those two purposes (§14.5.1.1); trust for
c2pa-kp-claimSigning comes from the C2PA Trust List, and emailProtection or
documentSigning next to it can help older validators (§14.4.1); the
signer's certificate shall assert digitalSignature (§14.5.1.1).

## 3. Key types

| Key / algorithm | c2patool | Verifier |
|---|---|---|
| EC P-256 / es256 | Valid | Valid |
| EC P-384 / es384 | Valid | Valid |
| EC P-521 / es512 | Valid | Valid |
| Ed25519 / ed25519 | Valid | Valid |
| RSA 2048 / ps256 | Valid | Valid |
| RSA 2048 / es256 | refused (exit 1), no output file | — |
| EC P-256 / es384 | refused (exit 1), **an empty output file left** | — |
| EC P-256 / ps256 | refused (exit 1), no output file | — |

## 4. Failures

All exit with status 1 and a message on the error output.

| Case | c2patool's last line | Output left |
|---|---|---|
| key missing | No such file or directory | none |
| key unreadable | Permission denied | none |
| key empty | a decoder error of the cryptography library | none |
| key of another certificate | the signature does not match the provided data or public key | **0 bytes** |
| certificate expired | the certificate was not valid at time of signing | **0 bytes** |
| certificate not yet valid | the same | **0 bytes** |
| chain missing | No such file or directory | none |

The messages do not show the key; some name a library function. None was
needed beyond "signing failed" to decide.

## 5. Time, for a large file

6000×4000 with noise, cleaned:

| Format | Copy | Signing | Plugin's check (ExifTool, verifier, findings) | Pixels |
|---|---|---|---|---|
| JPEG | 18.7 MB | 0.11 s | 0.17 s | same |
| PNG | 176.8 MB | 0.36 s | 1.19 s | same |
| WebP | 19.0 MB | 0.04 s | 0.15 s | same |
| TIFF | 192.0 MB | 0.35 s | 1.02 s | same |

## 6. c2patool in the ResourceSpace image

The development machine runs the image on aarch64. The c2patool releases
on GitHub for Linux go up to 0.27.23 and are built for x86_64 only (read
from the release list, 2026-12-14); crates.io has 0.29.1 as source. So
c2patool 0.29.0 was built from crates.io in `rust:1-slim-bookworm`
(rustc 1.100.1) with `pkg-config`, `perl` and `make`, as
`cargo install c2patool --version 0.29.0 --locked`; the sources took
328 MB. The result: 33.7 MB, aarch64, SHA-256
`29cab0ef792d03c000de04ce42962e6db0f03ca073e25861ac42de3410aff371`,
linked only against libc, libm and libgcc (OpenSSL is built in).

In the ResourceSpace image (Ubuntu 24.04, glibc 2.39) it starts, reports
`c2patool 0.29.0`, and signs the JPEG; c2patool on the host and the
plugin's verifier call the result Valid with only
`signingCredential.untrusted`, and the plugin finds nothing in it.

Not measured: the x86_64 release build (0.27.23), which most servers
would use; this machine cannot run it natively.

## 7. What this means for SPEC-029

Reasoned from the above.

- The title must always be given (open question 3): without it, the
  plugin's temporary file name goes into every copy. `image.<ext>` works.
- AC4 item 4's fixed list: the claim fields and assertions of section 1,
  with the ingredient holding only `dc:format`, `instanceID` and
  `relationship`; the generator as the plugin sets it plus c2pa-rs's
  version.
- AC2 item 3: require the EKU extension, not anyExtendedKeyUsage, and at
  least one of c2pa-kp-claimSigning, emailProtection or documentSigning.
  A certificate for timeStamping or OCSPSigning only is not a signing
  certificate under §14.5.1.1, although c2patool and the verifier accept
  it, so the plugin refuses it.
- AC2 item 5: the key types P-256, P-384, P-521, Ed25519 and RSA (2048 or
  more) map to es256, es384, es512, ed25519 and ps256; anything else is
  refused before signing. A test signature of a tiny file takes about
  0.01 s, so the setup page can make one when it is shown.
- AC5: an empty output file is left in four of the failures; the plugin
  removes whatever c2patool leaves. A certificate out of its dates fails
  at signing, so AC2 item 2 can tell the administrator beforehand.
- Signing adds at most 0.4 s, and the check at most 1.2 s, to a download
  of a file of 200 MB: in time for a download.
- The development image can get c2patool by building it from crates.io
  in a separate stage; the version the plugin needs at least is to be
  settled in step 2 (only 0.29.0 was measured).
