# Earlier signers, action texts and redactions in the verifier's corpus

Step 1 of SPEC-028. Measured on 2026-12-13 with the plugin's bundled
verifier (0.13.0), run in the ResourceSpace image (PHP 8.3), on the 34
image files of `tests/Fixtures/writers/` and
`tests/Fixtures/public-testfiles/` of the verifier repository at tag
`v0.13.0` (the corpus of SPEC-015). Nothing of the plugin was changed;
nothing was written into the verifier repository. Only counts and times
were printed: no name, text or URI.

## 1. What was measured

`tests/measurements/earlier-signers.py <verifier repository> v0.13.0`, per
file:

- the manifests in `toArray()`, and how many are not the active one;
- of those, how many have an entry in `evidence()` with a certificate, and
  how many of those leaf certificates give an organisation (O) or a common
  name (CN) after SPEC-016's cleaning;
- actions in `c2pa.actions` / `c2pa.actions.v2` (any instance) with a
  non-empty string `description`, in the active manifest and in the others;
- the entries of the claims' `redacted_assertions` in `toCrJson()`, and the
  thumbnail references in `toArray()` that point at one of them;
- the time of `verify()`, `toArray()` and `toCrJson()`.

## 2. Results

| What | Result |
|---|---|
| Files | 34; 31 with Content Credentials the verifier reads, 3 without |
| Manifests other than the active one | 17, in 11 files (Adobe test files with earlier versions, the CAWG file) |
| Of those with a certificate in `evidence()` | 16 of 17 |
| Of those with an organisation or a name | 16 of 16 |
| The one without | `adobe-20220124-E-clm-CAICAI.jpg`, a test file whose claim was damaged on purpose: the verifier judged no signature of that earlier version |
| Actions with a description | 1, in the active manifest of the Pixel 10 file; none in an earlier version |
| Redacted assertions | none in the corpus |
| `toCrJson()` | at most 3 ms, median 0.5 ms, per file; `verify()` itself 0.5 to 30 ms |

No error.

## 3. What this means for SPEC-028

- **Earlier signers:** `evidence()` gives the certificate of every earlier
  version whose signature the verifier judged. In this corpus that is every
  one but the earlier version of a file that is broken on purpose. There the
  name is still in the file, but the plugin will not report it (SPEC-028
  AC6: "gives nothing for that part"). This is a known gap, for invalid
  files only.
- **Action texts:** rare in the corpus (1 of 31 signed files), and then in
  the active manifest, written by the camera. Reporting texts in the active
  manifest too (decided in SPEC-028) adds that one file; the level low in
  the general profile fits.
- **Redactions:** none of the corpus has any, so the corpus cannot show the
  false finding; fixture-based tests are needed (SPEC-028: the fixture with
  a redacted ingredient thumbnail).
- **Time:** reading `toCrJson()` on every check costs at most 3 ms per file
  here, small next to `verify()` itself.
