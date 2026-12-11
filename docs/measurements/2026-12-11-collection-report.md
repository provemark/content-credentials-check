# The report of one collection: time and memory

SPEC-020 AC9. Measured on 2026-12-11 with
`tests/measurements/collection-report.sh`: MariaDB 11.4 in a throw-away
container with only the table definitions of ResourceSpace 11.0 r30336, and
the plugin's own queries and report code in PHP 8.3 on the command line.
100 000 synthetic resources, one in ten with findings of about 500 bytes; a
`collection_resource` table of about 151 000 rows. Five runs each; the time
is the median, the memory was the same in all five.

| Report | Way | Listed | Time | Peak memory above the start |
|---|---|---|---|---|
| whole library | page | 10 000 | 0.302 s | 2.8 MiB |
| collection of 1000 | page | 500 | 0.008 s | 1.5 MiB |
| collection of all 100 000 | page | 10 000 | 0.408 s | 2.8 MiB |
| whole library | CSV | 10 000 | 0.220 s | 2.3 MiB |
| collection of 1000 | CSV | 500 | 0.006 s | 1.0 MiB |
| collection of all 100 000 | CSV | 10 000 | 0.270 s | 2.3 MiB |

The report of a collection of 1000 is faster than that of the library and
uses less memory, so AC9 is met. A collection that holds the whole library,
which AC9 does not ask about, takes about a third longer than the report
of the library for the page and a quarter longer for the CSV.

Not measured: the page through the web server, which adds ResourceSpace's
own start-up, and a database that is larger than its memory.
