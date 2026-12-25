# Architecture

How Hooked on Facets delivers sub-50ms filters on 100k+ products. This is a public
overview; the authoritative engineering decisions live in [plan.md](https://github.com/Shepdesign-LLC/hooked-on-facets/blob/main/plan.md).

## The data path

1. **Activator** installs `wp_hof_index` — a narrow EAV table (one row per
   object × facet × value). Three hot-path indexes back it: `facet_lookup`
   `(facet_name, facet_value, object_id)` for set-intersect filters,
   `facet_numeric_range` `(facet_name, facet_numeric, object_id)` for range filters and
   `object_values` `(object_id, facet_name, facet_value, facet_numeric)` for the numbers
   next to the options.
2. **Indexer** populates rows on `save_post` / `set_object_terms` and on full
   rebuilds. Numeric values are pre-cast into `facet_numeric DECIMAL(20,6)` so the
   query path never parses strings. Full rebuilds run as a chunked, self-chaining
   background job (Action Scheduler preferred, `wp_cron` fallback). Only published
   content is indexed, and a relationship field shows the title of the post it points
   to only while that post is published.
3. **QueryHook** (the Auto-Hook Engine) intercepts the WP_Query loops it detects,
   joins through `wp_hof_index`, and substitutes the result IDs back via `post__in`.
   No template surgery.
4. **Frontend** puts the filter state in the address, fetches that page and shows
   its list and facets in place. Where the list can't be updated in place, it loads
   the page.

## The resolver SQL is load-bearing

The resolver builds an **`INTERSECT` chain** of per-facet `SELECT`s
(MySQL 8.0.31+). Three things make the 7× speedup work:

1. **A trailing `object_id` column** on `facet_lookup` and `facet_numeric_range`, so each leg scan is covering
   (index-only, no heap fetch).
2. **A `USE INDEX (facet_numeric_range)` hint** on range legs, so `BETWEEN`
   predicates don't fall back to a post-filtered heap fetch.
3. **`INTERSECT`** instead of `UNION ALL` + `GROUP BY HAVING COUNT(DISTINCT)` —
   native set semantics instead of materialize-then-aggregate.

With a persistent object cache, a version-invalidated result-set cache (keyed by index
version, filter state and page) collapses repeat hits to sub-millisecond; the Indexer bumps the version on every
write for O(1) invalidation. What a failed query answered is never kept.

## Counting the options

The numbers next to the options are the larger part of the work, because each facet
counts what is left without its own filter. `Resolver::count_facets()` keeps that small:

1. **One query for all facets.** With several filters, each leg is scanned once and the
   query notes for each object which filter it doesn't meet, if it is just one. With a
   single filter, a second query counts its own options in the whole store.
2. **Two ways to count.** If one of the filters alone, or the category or search of the
   page, matches fewer than 20,000 rows, it goes through the objects that are left and
   looks up what each has. Otherwise it goes through the values and looks up each object in
   the selection. A small query for each of them finds that out.
3. **Indexes hold everything a count reads.** Only the names of the options are not in
   there, and each is looked up once.
4. **Slow numbers are remembered.** What took longer than 20 ms is kept in transients for
   up to a day, or until the index changes, so it also works without a persistent object
   cache. There are 256 places for filters, 256 for pages without one, and 32 for price
   ranges and searches a visitor typed, so that made-up ones can't push out the filters
   many shoppers use. Another filter can take a place after a minute. Lists of more than
   256 KB and the results of a WordPress search are never kept there.

One facet takes up to 200 values, whether they come from `?hof[...]`, from a pretty URL or
from the REST route.

## Measured baseline

100,000 products, 600,000 index rows, six facets, no persistent object cache. MySQL 8.0
in Docker with its default settings on a Mac (Apple M2 Max), with the database files in
memory, so a web host can take longer. Milliseconds, median / 95th percentile of 20 calls.
This is the plugin's own share: WordPress, the theme and the list of products come on top.
MariaDB has not been measured.

| Filter | Products | Finding them | First page | Pages after that |
|---|---:|---:|---:|---:|
| none | 100,000 | 0 / 0 | 136 / 137 | 0.1 / 0.1 |
| one brand | 5,000 | 2 / 2 | 64 / 68 | 2 / 3 |
| five filters | 2,666 | 57 / 57 | 216 / 236 | 57 / 57 |
| in stock | 96,970 | 53 / 62 | 386 / 395 | 52 / 53 |

"First page" is finding the products and counting the options, with nothing remembered.
Every saved product starts that over, so a store that sells all day sees it often. What
remains is the size of the selection: "in stock" looks up 96,970 products once for each
facet, and handing over as many IDs to PHP takes most of the 52 ms.

A full reindex takes 23 s into an empty index and 49 to 63 s over a full one.
With a copy of the repository and WP-CLI, `bin/benchmark.sh` measures the filters on your own
store, and with `INCLUDE_REINDEX=1` also a rebuild. Use a staging copy, because it keeps the
database busy.

## Code layout

- `includes/class-hof-*.php` — core engine classes (`Activator`, `Indexer`,
  `QueryHook`, `Deactivator`), classmap-loaded, WordPress filename convention.
- `src/**` — everything else under PSR-4 `HookedOnFacets\`: the service container,
  facet types, REST controllers, admin services, integrations, licensing, CLI.

Performance rules on the filter hot path: no N+1 queries (the number of queries grows
with the filters, never with the products), no string→number casts at query time (use
`facet_numeric`), and nothing bypasses the index table: if a facet can't be
served from `wp_hof_index`, the fix is in the indexer.
