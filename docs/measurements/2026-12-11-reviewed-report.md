# The report with marks (SPEC-022 AC10)

Measured 2026-12-11 with `tests/measurements/collection-report.sh`: the
plugin's own queries and code, in a throw-away MariaDB, 100 000 resources and
100 000 marks (one for every resource). The middle of the runs.

| Report of the whole library | Without marks | With marks | Peak memory with marks |
|---|---|---|---|
| Page, 10 000 resources listed (5 runs) | 0.320 s | 0.441 s | 3.2 MiB |
| CSV, 10 000 resources listed (5 runs) | 0.239 s | 0.359 s | 2.8 MiB |
| Page, all 100 000 listed (3 runs) | 0.621 s | 1.193 s | 6.0 MiB |
| CSV, all 100 000 listed (3 runs) | not measured | 1.230 s | 11.5 MiB |

AC10 asks for at most twice 0.302 s, and at most 8 MiB, in the library that
SPEC-020 measured (10 000 listed): 0.441 s and 3.2 MiB. Met.

The last two rows are beyond AC10: a library in which every resource has
findings. The 11.5 MiB includes the measuring script reading the whole CSV
back to count its lines, which the plugin does not do.
