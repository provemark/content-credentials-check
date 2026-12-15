# SPEC-031: Files that can be tied to one camera or one signer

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

The plugin looks at one file at a time (SPEC-003). A value that is harmless
in one file can identify someone when it is the same in many: forty
published photos with the same camera serial number, or signed with the same
personal certificate, can be tied to one camera and so to one maker, even
when no file names that maker. SPEC-019 already says so in the advice for
`device_serial`, but nothing shows *which* files share one. `PROPOSAL.md`
names this for version 2: "cross-file linkability within the library".

The question matters most before publication: does this set of files, about
to go out together, hold something that ties them to one source? A library
of one organisation's own photographers will always show large groups; a
collection to be published is where a group is news.

The plugin never stores a value (SPEC-003; SPEC-023 reads values and keeps
none). To know that two values are equal without storing them, the plugin
stores a keyed fingerprint (HMAC-SHA-256) of each. A plain SHA-256 is not
enough: serial numbers have so few possibilities that one could try them all.
With a key that is not in the database, a copy of the database alone tells
nothing, and fingerprints cannot be compared between installations.

On 2026-12-14 a search found no existing tool that reports this for files
with Content Credentials; the risk itself is described (see References).

## Scope

**In scope**

1. **Two kinds of value:**
   - *serial number of camera or lens*: the tags of category `device_serial`
     (SPEC-003, SPEC-014), in the file metadata and in any manifest in the
     file, also of an ingredient;
   - *signer certificate*: the end-entity certificate of each manifest's
     signature in the file, active and earlier.
2. **A fingerprint of each**, made during the scan that already reads the
   file (upload, cron), in memory, and stored per resource. The key is
   derived from ResourceSpace's `$scramble_key`, as ResourceSpace derives its
   own keys from it.
3. **The panel** (administrators): with how many other resources this one
   shares a value, per kind, and a link to them.
4. **A search** `!c2pasame:<resource>` (administrators): the resources that
   share a value with that resource.
5. **The report**, of the library and of one collection (SPEC-020): per
   kind, how many resources share a value with another resource *in the same
   report*, and the largest group; in the CSV, a column with those kinds per
   resource.
6. **The setup page**: whether comparing works, and if not, why.

**Out of scope** (each needs its own spec before it may be built)

- Other values: XMP `DocumentID` / `OriginalDocumentID`, the subject of an
  identity assertion (`cawg.identity`), names of persons or rights holders,
  IDs in other assertions.
- Device fingerprints from the picture (sensor noise, JPEG quantisation
  tables); values that are nearly equal.
- A level for a group, an effect on the reviewed mark (SPEC-022) or on
  downloads (SPEC-026, SPEC-027, SPEC-029, SPEC-030).
- Comparing with files outside this installation.
- A key of the plugin's own, or rotating it from the setup page.

## Behavior

- **AC1 — Fingerprints during the scan** *(unit and integration)*
  - Given a usable key and a file whose metadata and Content Credentials hold
    a body serial number, a lens serial number and a signer certificate
  - When the file is uploaded, or the cron job scans it
  - Then the plugin stores for that resource, per value, its kind and its
    HMAC-SHA-256 under the derived key, and nothing else: no value, no plain
    hash; the stored privacy findings are the same as without this spec;
    nothing of it is written to a log

- **AC2 — The same value, written differently** *(unit)*
  - Given two files with the same serial number, once as `ab 12345` and once
    as `AB12345`
  - When both are scanned
  - Then their fingerprints are equal; a body and a lens serial number with
    the same characters are not; a certificate is compared on its DER bytes

- **AC3 — Values that link nothing** *(unit)*
  - Given a serial number that is empty, blank, only zeros, or only
    characters other than letters and digits
  - When the file is scanned
  - Then no fingerprint is stored for it (cameras write such values when no
    number is set)

- **AC4 — The panel** *(integration)*
  - Given three resources that share a body serial number, and one of them
    also a certificate with a fourth
  - When an administrator opens one of the three
  - Then the panel says it shares a serial number of camera or lens with 2
    other resources, with a link to the search of AC5; for the one with the
    certificate also that it shares the signer certificate with 1 other
    resource, with the certificate's organisation as SPEC-016 shows it;
    a resource that shares nothing shows no such line; users and share
    links see none of it

- **AC5 — The search** *(integration)*
  - Given AC4's resources
  - When an administrator searches `!c2pasame:<one of them>`
  - Then the result holds the other resources that share a value with it,
    under ResourceSpace's access rules (as SPEC-024); a user who is not an
    administrator gets no result; a reference that is not a number, or
    that does not exist, gives no result and no error

- **AC6 — The report** *(unit and integration)*
  - Given a collection of five resources, three of which share a serial
    number, and a fourth that shares one only with a resource outside it
  - When an administrator opens the collection's report
  - Then it says, for serial numbers: 3 resources share one with another
    resource in this collection, largest group 3; the fourth is not counted;
    the CSV has a column with the kinds for each resource; no fingerprint
    appears in the page or the CSV; the library's report counts the same
    way over the library

- **AC7 — No usable key** *(unit and integration; error path)*
  - Given `$scramble_key` unset, empty, or ResourceSpace's default
    `abcdef123`
  - When a file is scanned, a panel or a report is opened
  - Then no fingerprint is made or stored, the scan is otherwise the same,
    the panel and the report show nothing of this spec, and the setup page
    says that comparing is off and why

- **AC8 — Another key, new rules, deletion, errors** *(integration)*
  - Given stored fingerprints
  - When `$scramble_key` changes, or the plugin's rules version goes up (to
    8), or a resource is deleted, or the database refuses the write
  - Then fingerprints under another key are not compared and are made anew
    by the cron job; every resource is scanned once more after the rules
    change; deleting a resource deletes its fingerprints; a database error
    never reaches the upload (SPEC-018)

- **AC9 — Texts** *(unit and integration)*
  - The panel, the report, the search's title and the setup page in English
    and Dutch; a section in the README; its privacy section updated.

## References

- Specification: C2PA Technical Specification 2.2, the claim signature
  (COSE `x5chain`: the end-entity certificate first); CAWG Identity
  Assertion 1.1 for what is out of scope. GDPR article 4(5) and recital 26
  (pseudonymisation).
- ResourceSpace 11.0: `include/encryption_functions.php` `rsEncrypt()`
  derives its keys as `hash_hmac('sha256', '<label>', $scramble_key, true)`;
  `pages/setup.php` writes a random `$scramble_key` of 64 characters at
  installation; `include/config.default.php` sets `abcdef123` and documents
  `$scramble_key_old` for changing it; `include/definitions.php` lists it
  among the settings never shown. Search hook as SPEC-024.
- Oracle: ExifTool 13.x, `exiftool -j -G1 -a -u -struct <file>` for the
  serial numbers in the file; `c2patool <file> --detailed` (0.29.0) for the
  certificates (`signature_info`) and the metadata assertions; self-made
  test files with fictitious serial numbers and marked test certificates.
- Reasoned: World Privacy Forum, *Privacy, Identity and Trust in C2PA*
  (2025); C. Paquin, *Privacy for C2PA signers* (2026), on linkability of a
  reused credential; T. Bray, *C2PA Investigations* (2025), a camera serial
  number in a manifest. That the verifier gives the end-entity certificate's
  bytes is to be measured in step 1, as is the time of the group query over
  a large library.

## Design sketch

Illustrative only.

```php
// include/linkability.php
function c2pa_check_link_key(mixed $scrambleKey): ?string;      // null: AC7
function c2pa_check_link_values(array $exiftoolJson, ?array $report): array; // [['kind'=>'serial_body', 'value'=>...]]
function c2pa_check_link_fingerprints(array $values, string $key): array;    // [['kind', 'hash']], values dropped
function c2pa_check_link_shared(int $ref): array;               // ['device_serial' => 2, 'signer_certificate' => 1]
function c2pa_check_link_groups(array $refs): array;            // per kind: resources sharing, largest group
```

Table `c2pa_check_link`: `resource`, `kind` (`serial_body`, `serial_lens`,
`signer_certificate`), `hash` char(64), `key_id` char(8) (the first
characters of an HMAC of a fixed label, to tell keys apart without storing
one); index on (`kind`, `hash`). Rows of a resource are replaced as a whole
by every scan; the panel and the reports group body and lens as one kind,
"serial number of camera or lens".

## Privacy

A keyed fingerprint of a serial number or a certificate is still personal
data under the GDPR: it is pseudonymous, not anonymous. It is the minimum
that lets two files be compared without keeping the value. It is kept as
long as the resource exists, shown to nobody, never put in a URL (the search
takes a resource number), never in the CSV, never in a log. The key is not
in the database: whoever has only a copy of the database cannot test a
guessed number. Whoever has the configuration file can, but can then also
read the files themselves. Deactivating the plugin leaves the table in place,
as the others.

## Open questions

- **Which values first.** Proposal: serial numbers and signer certificates
  only; the others in Out of scope later, each on its own. *Decided by
  Maurice, 2026-12-14: as proposed.*
- **The key.** Proposal: derived from `$scramble_key` (no new secret to
  manage; ResourceSpace does the same). Alternative: a key file of the
  plugin's own, outside the web folder. *Decided by Maurice, 2026-12-14:
  as proposed.*
- **Group size.** Proposal: shown from 2 (one other resource). *Non-blocker.*
- **Services that sign for everyone.** A certificate of a service (an
  editing application, a generator) is the same for all its users, so its
  group says little. Proposal: show the certificate's organisation next to
  the group (SPEC-016 already stores and shows it), and let the
  administrator judge. *Non-blocker.*
- **Steps.** Proposal: 1 measure (fixtures, the verifier's certificate
  bytes, placeholder serials, query time); 2 key and fingerprints in the
  scan; 3 panel and search; 4 report and CSV; 5 texts, README, finish.

## Traceability

Filled when status becomes `implemented`. Every acceptance criterion maps to at
least one test; every source file maps back to this spec.

| Acceptance criterion | Test (file :: name / group) | Source (file/symbol) |
|----------------------|-----------------------------|----------------------|
| AC1 | `tests/unit/LinkFingerprintTest.php` :: ac1* (group SPEC-031); `tests/integration/link-fingerprints.sh` (AC1) | `include/linkability.php` `c2pa_check_link_values()`, `c2pa_check_link_certificates()`, `c2pa_check_link_rows()`; `include/verification.php` (`link_values`); `include/privacy.php` `c2pa_check_scan_resource()`; `include/upload_hook.php` `c2pa_check_store_links()`; `dbstruct/table_c2pa_check_link.txt`, `index_c2pa_check_link.txt`, `table_c2pa_check_privacy.txt` (`link_key`) |
| AC2 | `tests/unit/LinkFingerprintTest.php` :: ac2Ac3*, ac1Ac2*; `tests/integration/link-fingerprints.sh` (AC2) | `include/linkability.php` `c2pa_check_link_serial()`, `c2pa_check_link_rows()` |
| AC3 | `tests/unit/LinkFingerprintTest.php` :: ac2Ac3ASerialNumberIsWrittenOneWayAndPlaceholdersAreDropped | `include/linkability.php` `c2pa_check_link_serial()` |
| AC4 | `tests/unit/LinkSameTest.php` :: ac4*; `tests/integration/link-same.sh` (AC4) | `include/link_data.php` `c2pa_check_link_shared()`; `include/linkability.php` `c2pa_check_render_link_shared()`; `hooks/view.php` `c2pa_check_view_same()` |
| AC5 | `tests/unit/LinkSameTest.php` :: ac5*; `tests/integration/link-same.sh` (AC5) | `include/search.php` `c2pa_check_search_asked()`, `c2pa_check_search_title()`, `c2pa_check_search_same()` |
| AC6 | `tests/unit/LinkReportTest.php` :: ac6*; `tests/integration/link-report.sh` | `include/link_data.php` `c2pa_check_link_scope_sql()`, `c2pa_check_link_scope_shares()`, `c2pa_check_link_scope_largest()`; `include/linkability.php` `c2pa_check_link_scope_summary()`, `c2pa_check_render_link_report()`; `include/report.php` `c2pa_check_report_csv_header()`, `c2pa_check_report_csv_line()`, `c2pa_check_report_csv_write()`; `pages/report.php` |
| AC7 | `tests/unit/LinkFingerprintTest.php` :: ac7*; `tests/unit/LinkSameTest.php` :: ac7*; `tests/unit/LinkReportTest.php` :: ac7*; `tests/integration/link-fingerprints.sh` (a usable key); `tests/integration/link-report.sh` (AC7) | `include/linkability.php` `c2pa_check_link_key()`, `c2pa_check_render_link_setup()`; `pages/setup.php`; `include/library_scan.php` `c2pa_check_cron_checks()` |
| AC8 | `tests/unit/LinkFingerprintTest.php` :: ac8*; `tests/unit/LinkSameTest.php` :: ac8*; `tests/unit/LinkReportTest.php` :: ac8*; `tests/integration/link-fingerprints.sh` (AC8); `tests/integration/delete-resource.sh` | `include/library_scan.php` `c2pa_check_scan_link_key_outdated()`; `include/privacy.php` (`C2PA_CHECK_PRIVACY_RULES` 8); `include/delete_hook.php`; `include/upload_hook.php` `c2pa_check_store_links()` |
| AC9 | `tests/unit/LinkSameTest.php` :: ac9InDutch; `tests/unit/LinkReportTest.php` :: ac9TheReportInDutch; `tests/integration/link-same.sh`, `link-report.sh` (AC9) | `languages/en.php`, `nl.php` (`c2pa_check_same_*`, `c2pa_check_search_same`, `c2pa_check_report_same*`, `c2pa_check_setup_same_off`); `README.md` |

Step 1, the measurement: `tests/measurements/linkability.py`, `docs/measurements/2026-12-14-linkability.md`. Test files of one run: `tests/lib/link-files.sh`.

## Amendment 1 — who may, by permission

| Field    | Value                         |
|----------|-------------------------------|
| Status   | approved                      |
| Proposed | 2026-12-15                    |
| Approved | Maurice van Loon, 2026-12-15, with SPEC-034 |

Where this spec says "administrators" or "permission `a`", the table in
SPEC-034 holds.

### Changes

AC4 to AC6: the lines on the resource's page and in the report, and the search
`!c2pasame:`, are for who may read.

### Open questions

- None.
