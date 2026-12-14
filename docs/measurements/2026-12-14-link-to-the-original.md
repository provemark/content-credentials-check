# Linking a signed copy to the original: what goes in, what stays

SPEC-030 step 1. Measured on 2026-12-14 with
`tests/measurements/link-original.py`, run twice with the same outcome:
c2patool 0.29.0 (c2pa-rs 0.92.0) in the ResourceSpace development image
signs, the plugin's verifier (0.13.0) and checks judge, in the same image;
on the host, c2patool 0.29.0 makes the signed originals and reports the
validation state. Only throw-away test signers were used, their names
marked as tests. Nothing of the plugin was changed.

## 1. What was signed

Fifteen originals: JPEG, PNG, WebP and TIFF of 640×480 and a JPEG of
6000×4000, each with marked fictitious values in the file (EXIF artist,
GPS, a person in the image) and in its Content Credentials (an action
description, a creator in `cawg.metadata`, GPS in `c2pa.metadata`, a
marked title, a marked signer name); and the test fixtures C, D, E, E
changed (invalid), F (expired), I, J, K and L as they are.

Each was cleaned as SPEC-027 cleans it, then signed by a second test signer
("the organisation") with `c2patool <copy> -m <definition> -p <original>
-o <out> -f --settings <thumbnails off>`, the original read from its path
in the filestore's place. The definition: algorithm, key and chain paths;
the title `image.<ext>`; the plugin as claim generator; `redactions`; and
one actions assertion with a `c2pa.redacted` action per redaction
(`parameters.redacted` the URI, reason `c2pa.PII.present`). Three ways:

| Way | Redactions | Actions given |
|---|---|---|
| linked | every assertion of the original's manifests except actions, ingredients and hard bindings, and except what the original itself already redacted | the `c2pa.redacted` actions |
| linked-all | as linked, with the ingredient assertions as well | the same |
| linked-one | as linked | `c2pa.opened` without parameters, then the `c2pa.redacted` actions |

## 2. Results

| Way | Signed | c2patool | Verifier | Pixels | Original (SHA-256) |
|---|---|---|---|---|---|
| linked | 15 of 15 | Valid | Valid, only `signingCredential.untrusted` | same as the copy | unchanged, 15 of 15 |
| linked-all | 12 of 15; I, K, L refused | Valid | Valid, the same | same | unchanged |
| linked-one | 0 of 15 | — | — | — | unchanged |

- **Time and size.** 5 to 9 ms for the small files, 65 to 86 ms for the
  TIFF of 2.5 MB, 37 to 40 ms for the JPEG of 7.3 MB; the result is the
  size of the copy plus the manifests (tens of kB).
- **Refusals.** linked-all on I, K and L: "could not find the assertion to
  redact"; c2patool redacts no ingredient assertion, and these are the
  originals that hold one. No output file was left.
  linked-one on all 15: `assertion.action.ingredientMismatch`, "opened,
  placed and removed items must have ingredient(s) parameters"; c2patool
  then **left an output file of full size** while exiting with an error.
- **What the original itself already redacted (L).** Listing an assertion
  that an earlier signer already redacted makes c2patool refuse ("could not
  find the assertion to redact"); in a first run L failed so. The script
  now leaves out what the claims' `redacted_assertions` already list.

## 3. What the new manifest holds (linked, all 15)

- **Claim** (`claim.v2`): instanceID, claim_generator_info (name and
  version as given, plus `org.contentauth.c2pa_rs` 0.92.0), signature,
  created_assertions, gathered_assertions, dc:title (`image.<ext>`),
  redacted_assertions, alg. The same keys as SPEC-029's copy.
- **Assertions:** `c2pa.ingredient.v3`, `c2pa.actions.v2`,
  `c2pa.actions.v2__1`, `c2pa.hash.data` (TIFF: the same). c2patool puts the
  given actions in one actions assertion and adds `c2pa.opened` (with the
  ingredient as its parameter) in a second one; it does not accept
  `c2pa.opened` in the given assertion (linked-one).
- **Actions:** one `c2pa.opened` with `parameters.ingredients`; one
  `c2pa.redacted` per redaction, with `parameters.redacted` and the reason.
- **Ingredient:** relationship `parentOf`, dc:format, instanceID,
  validationResults, activeManifest, claimSignature; no title, no
  thumbnail.
- **Redacted:** the claim's `redacted_assertions` equals the given list:
  3 for the made originals, 1 for C, E, E changed and F, 2 for D and J,
  3 for I, K and L.

## 4. What stays of the original's manifests

In every earlier manifest only `c2pa.actions.v2`, `c2pa.hash.data` and, in
I, K and L, `c2pa.ingredient.v3` remain. The earlier ingredient assertions
hold format, instanceID, relationship, validationResults, activeManifest,
claimSignature and, in some, a reference to a thumbnail whose assertion was
redacted; no title.

What the plugin's checks find in the linked copy (the file itself: nothing,
in all 15):

| Originals | Findings in the ingredient manifests |
|---|---|
| C, D, E, E changed, F, I, J, L | `file_name` (claim.title), `earlier_signer` (organization, name) |
| the five made originals, K | the same, and `action_text` (action.description) |

The marked values left in the bytes agree: the signer's name, the title,
and, where `action_text` is found, the action description; nothing of the
GPS, the creator, the person in the image or the EXIF artist. The
ingredient thumbnails that I, K and L carried are no longer found
(`embedded_image` is gone).

## 5. An invalid or expired original

E changed (`assertion.dataHash.mismatch`) and F (`signingCredential.expired`)
were signed as the others. The linked copy is **Valid** for c2patool and
for the plugin's verifier; the original's failures are only recorded in
the ingredient's `validationResults` (c2patool shows them: for E changed
`assertion.dataHash.mismatch`, for F `signingCredential.expired`, both with
`signingCredential.untrusted`). The verifier's state of the copy does not
show them.

## 6. What this means for SPEC-030 (reasoned)

- AC3's "except those the specification forbids to redact" is, measured
  with c2patool 0.29.0: actions, hard bindings and ingredient assertions
  (the last one by c2patool, not, as far as read, by §6.8), and nothing
  that the original already redacted.
- AC3's new manifest has two actions assertions: the given one with the
  `c2pa.redacted` actions, and c2patool's own with `c2pa.opened`. The check
  after signing must expect `c2pa.actions.v2` and `c2pa.actions.v2__1`.
- AC2's "valid or trusted" must be decided on the original before signing:
  the linked copy of an invalid or expired original is Valid, so the check
  after signing cannot see it in the state; it can in the ingredient's
  `validationResults`.
- AC5: c2patool can exit with an error and leave a full output file;
  SPEC-029's sign function already removes the output on any failure, and
  the tests of step 3 must keep a case for it.
- AC3's allowed findings: with the made originals and K, `action_text`
  stays, so those fall back to SPEC-029's unlinked copy as the spec says;
  C, D, E, I, J and L would be linked.
