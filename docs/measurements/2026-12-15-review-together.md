# Reviewing together (SPEC-033 AC10)

Measured 2026-12-15 with `tests/measurements/review-many.sh`: the plugin's
own queries and code, in a throw-away MariaDB, 100 000 resources that all
have to be reviewed, in 24 groups. The middle of five runs.

| | No marks | A mark on each that no longer counts | Peak memory, the highest |
|---|---|---|---|
| The report without its list | 1.094 s | 0.964 s | 3.5 MiB |
| The groups | 1.209 s | 1.120 s | 3.5 MiB |
| One group, a page of 100 | 1.217 s | 1.050 s | 3.6 MiB |
| Marking 100 | 0.005 s | 0.004 s | 0.2 MiB |

AC10 asks for the groups in at most twice the time of the report without its
list, and at most 8 MiB: 1.1 to 1.2 times, and 3.5 MiB. A page of 100 may
take 1 s more than that; it takes as long as the groups. Marking 100 may
take 1 s. Met.

ResourceSpace's own work is not in these numbers: access, title and the
address of the preview cost nothing in this script. In the development
ResourceSpace (about 5 500 resources to review) a collection's page of 100
took 0.07 to 0.08 s with them, sign-in check and page included, as
`tests/integration/review-many.sh` prints. Loading the 100 pictures comes on
top of that.
