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
