# SPEC-###: <title>

| Field      | Value                                             |
|------------|---------------------------------------------------|
| Status     | draft \| approved \| implemented \| superseded    |
| Author     | <name>                                            |
| Approved   | <name + date, or — while draft>                   |
| Supersedes | <SPEC-### or —>                                   |

> Lifecycle: `draft` → maintainer approves → `approved` → tests-first →
> `implemented` (Traceability filled). No implementation code while `draft`.
> Only the Traceability section of an `approved` spec may change without a new
> approval; everything else needs a proposed amendment.

## Problem

<Why this exists. The user/domain need. What breaks or is impossible without
it. Point at `PROPOSAL.md` or a file under `docs/`, at the C2PA specification
by version and section number, and at ResourceSpace source by file and
function, never at a file that is not in the repository.>

## Scope

**In scope**

- <bullet>

**Out of scope** (each needs its own spec before it may be built)

- <bullet>

## Behavior

Acceptance criteria as Given/When/Then. Each is individually testable and will be
covered by a test tagged with this spec's number. At least one criterion MUST
be an error / malformed-input path. Unknown input is an error, never an
assumption: this project fails closed. Version 1 never changes a file: a
criterion that writes to a resource file needs an explicit approved spec.

- **AC1 — <happy path name>**
  - Given <precondition>
  - When <action>
  - Then <observable, verifiable outcome>

- **AC2 — <error path name>** *(required: error / malformed input)*
  - Given <invalid precondition>
  - When <action>
  - Then <specific failure: error value or message, no partial side effects>

## References

<What this spec is measured against, kept apart from what it is reasoned from.>

- Specification: <C2PA Technical Specification version and section(s); CAWG
  documents by version; ISO/IETF documents by number>
- ResourceSpace: <version or commit, files and functions or hooks relied on>
- Oracle: <the tool and pinned version, the fixture, and the command whose
  output the acceptance criteria must match — e.g. "c2patool 0.28.x,
  `tests/Fixtures/...`, `c2patool <file> --detailed`"; "exiftool 13.x,
  `exiftool -a -G1 <file>`">
- Reasoned: <claims made from reading rather than running, if any>

## Design sketch

<Illustrative only — not binding. Plugin files, hook functions
(`Hook<Plugin><Page><Hook>`), database tables, signatures. Note
`strict_types=1` intentions. Show the shape a caller or administrator sees.>

```php
// plugins/<plugin>/hooks/<page>.php
```

## Privacy

<What personal data this feature reads, stores, shows or logs, and why that is
the minimum. Findings store locations and categories; values only where an
administrator needs them, and never in logs.>

## Open questions

- <unresolved decision; blocker vs. non-blocker>

## Traceability

Filled when status becomes `implemented`. Every acceptance criterion maps to at
least one test; every source file maps back to this spec.

| Acceptance criterion | Test (file :: name / group) | Source (file/symbol) |
|----------------------|-----------------------------|----------------------|
| AC1                  | —                           | —                    |
| AC2                  | —                           | —                    |
