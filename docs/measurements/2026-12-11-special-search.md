# A search of a plugin in ResourceSpace

SPEC-024 step 1, before building. Measured on 2026-12-11 in the development
ResourceSpace (11.0 r30336, 4686 resources) with a temporary plugin that
answered every search starting with `!c2pa`, for administrators, through
the hook `addspecialsearch`. Removed afterwards; not part of this repository.

| Question | Measured |
|---|---|
| Do `:` and `_` reach the plugin unchanged? | Yes (`!c2pakind:person_name`), also through the search page. |
| Do further words limit the search? | Yes: 1448 resources, 40 with the word `test`. |
| Do pages, sorting and the list view work? | Yes. |
| Does "edit all" open for exactly these resources? | Yes: "1448 resources selected". Opened only, nothing saved. |
| Is anything changed by looking? | No: the tables compared before and after were the same. |
| What does a search do that the plugin leaves to ResourceSpace? | **It finds everything**: 4657 resources, the same as any unknown search word with `!`. "Edit all" then opens with "4657 resources selected". |

The last line holds for a user without permission `a`, for a misspelt kind,
for capitals (`!C2PAHIGH`), and for a search word of a plugin that is not
active.

Read in the source, not run: opening a smart collection runs its search
again with the rights of whoever opens it, and then adds and removes
resources (`search_special()`, `update_smart_collection()`). If a search is
left to ResourceSpace for that person, the collection gets the whole
library. Smart collections are off by default (`$allow_smart_collections`).

Not measured: saving an edit, and putting all results in a collection.

## Time (AC8)

Measured on 2026-12-11 with `tests/measurements/search.sh`: MariaDB 11.4 in
a throw-away container with only the table definitions of ResourceSpace, and
the plugin's own query with ResourceSpace's columns, filter, order and count
around it. 100 000 resources; five runs each.

| Search | Findings in one in ten: median (slowest) | Findings in all: median (slowest) |
|---|---|---|
| `!c2pahigh` | 0.312 s (0.319) | 0.889 s (0.911) |
| `!c2pamedium` | 0.297 s (0.380) | 0.637 s (0.649) |
| `!c2palow` | 0.290 s (0.292) | 0.690 s (0.709) |
| `!c2pakind:location` | 0.295 s (0.300) | 0.881 s (0.887) |
| `!c2pakind:identity` | 0.262 s (0.264) | 0.504 s (0.509) |
| `!c2painvalid` | 0.309 s (0.310) | 0.328 s (0.452) |

Every search is within the 1 second of AC8. In an earlier series of the same
code in another spelling one run of `!c2pahigh`, with all 100 000 resources
found, took 1.018 s. Before that the findings were compared as text instead
of bytes, and `!c2palow` took 2.1 to 2.4 s.

Not measured: ResourceSpace's own start-up and page, and a database that is
larger than its memory.
