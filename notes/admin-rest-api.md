# Admin REST API

**Sources:** `admin/src/api.js`, `src/Api/RestController.php`, `src/Api/IndexerStats.php`,
`includes/class-hof-indexer.php`
**Checked at:** `49ad5e9`

The React admin calls `hof/v1` through `request()` in `admin/src/api.js`. The base URL
comes from `window.hofAdmin.restUrl`, which WordPress builds. A few screens
(`AiSettings`, `LicenseSettings`, `SeoSettings`) call `fetch` with that base directly.

⚠️ **Plain permalinks.** On a site with plain permalinks, which a fresh install has, the
base is `/index.php?rest_route=/hof/v1/`. It already contains the `?`, so a path's own
query string has to join with `&`. `request()` does this; a direct `fetch` that adds a
query string must too. This was a real 404 on `GET /sources` (#72).

⚠️ **Post types that don't exist.** `Indexer::DEFAULT_POST_TYPES` is
`post, page, product`, so `product` is "indexed" even without WooCommerce.
`GET /indexer/stats` drops unregistered types; anything else reading
`indexed_post_types()` should check `get_post_type_object()` before offering a type in
the UI (#72).

`GET /sources` returns 400 for an unknown `post_type`.
