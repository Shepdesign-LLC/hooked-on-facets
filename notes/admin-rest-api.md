# Admin REST API

**Sources:** `admin/src/api.js`, `src/Api/RestController.php`, `src/Api/IndexerStats.php`,
`includes/class-hof-indexer.php`, `admin/src/lib/useFacetList.js`, `admin/src/lib/indexStatus.js`,
`admin/src/lib/useIndexStats.js`, `admin/src/lib/useSeoSettings.js`, `admin/src/lib/useTries.js`,
`admin/src/lib/facets.js`
**Checked at:** `edcec80` plus the changes under `[Unreleased]` in `CHANGELOG.md`

The React admin calls `hof/v1` through `request()` in `admin/src/api.js`. The base URL
comes from `window.hofAdmin.restUrl`, which WordPress builds. Every screen goes through
it; the SEO calls live in `admin/src/lib/seo.js`, the Ask calls in `AiSettings.jsx`.

⚠️ **A refusal without `ok: false`.** `request()` throws on a 4xx or 5xx. With
`acceptErrorBody` it resolves with the body plus `httpStatus` instead, and an error from
WordPress itself (nobody is logged in anymore, say) has a `message` but no `ok`. Check
`httpStatus` too: the License screen used to report "License activated." for one of those.

When the server refuses, `request()` throws an `Error` with the server's own `message`,
ready to show, plus its `status` and `code`.

⚠️ **An expired session.** WordPress takes a page's nonce for a day at most, and not once its
user has logged out: 403 `rest_cookie_invalid_nonce`, which is `SESSION_EXPIRED` in the code.
`request()` then gets a fresh nonce from `admin-ajax.php?action=rest-nonce` and sends the
request once more. With nobody logged in there is none, so it throws that code with words
for the screen, which end in "then try again" because many screens have nothing to save.
What somebody typed stays where it is. The SEO screen has no Save button, so
`useSeoSettings()` holds such a change and the screen offers **Try again**. App calls that
hook, not the screen, so the change is still there after a look at another screen. A list or
a preview that failed to load offers **Try again** and also tries again after the next save
(`useTries()`); otherwise its message would go on asking for a log-in.

⚠️ **Saving facets replaces the whole list.** Send `PUT /facets` the `revision` that came
with the list you started from: `hofAdmin.facetsRevision`, and after that the one in the
last answer. If somebody else saved since, the answer is 409 `hof_facets_changed`; without
a revision there is no check. Go through `useFacetList()`, which keeps the site's list
(`saved`) next to the one being worked on (`facets`). A screen that saves only a few
settings uses `saveSettings()`, which merges them into `saved`; sending `facets` would
publish edits and deletions that nobody has saved.

⚠️ **A slug is not an identity.** Somebody may have given a facet a new slug that isn't
saved yet, so don't look it up in `saved` by its name. `useFacetList()` gives every facet an
ID under a `Symbol`, which is never sent and never counts as a change. Spreading a facet
keeps the ID; `structuredClone()` drops it, which is what Duplicate needs.
`siteSlug(facet)` is the slug it has on the site, `''` while it isn't there, and `save()`
resolves with the new slug of each facet by its old one.

⚠️ **Index status.** `stale` in `GET /indexer/stats` says that a rebuild is due, also after
a reload, so React keeps no flag of its own. `indexStatus()` turns the answer into the one
line that the top bar, the rail and the Indexer show. `background.running` goes back to
false when a job dies; `background.error` then says why, in whole sentences. While a job
runs, `useIndexStats()` asks every 4 seconds. After failures it waits longer, up to a
minute. With an expired session it stops until something calls `refresh()`: **Try again**,
a save, or a screen that shows these numbers.

⚠️ **Rows don't mean that shoppers see a facet.** With Pro off, a facet of a Pro type stays
saved and indexed, but the store prints nothing for it. `facetStatus()` checks
`hofAdmin.availableDisplays` before the index and answers `pro`.

⚠️ **No rows can mean that the post type is off.** The index answers `empty` for the facets of
a type that is switched off in Settings, and `post_types` in `GET /indexer/stats` lists only
the types that are on. `switchedOff()` tells the two apart with `hofAdmin.postTypes`, the names
of all types that Settings lists; `App` hands them on as `stats.type_names`.

⚠️ **Plain permalinks.** On a site with plain permalinks, which a fresh install has, the
base is `/index.php?rest_route=/hof/v1/`. It already contains the `?`, so a path's own
query string has to join with `&`. `request()` does this; a direct `fetch` that adds a
query string must too. This was a real 404 on `GET /sources` (#72).

⚠️ **When a rebuild is due.** `Indexer::is_stale()` compares the facets with what the index
was built for (`hof_index_built_for`). A change too large to write on the spot, such as a
category with more than 200 products moving, raises a counter in `hof_index_outdated` that
is part of the comparison, so a rebuild that was already running doesn't settle it. A change
that the database failed to write does the same. Undoing a facet change settles it only while
nothing was indexed in between.

⚠️ **Post types that don't exist.** `Indexer::DEFAULT_POST_TYPES` is
`post, page, product`, so `product` is "indexed" even without WooCommerce.
`GET /indexer/stats` drops unregistered types; anything else reading
`indexed_post_types()` should check `get_post_type_object()` before offering a type in
the UI (#72).

`GET /sources` returns 400 for an unknown `post_type`.
