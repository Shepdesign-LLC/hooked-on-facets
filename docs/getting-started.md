# Getting Started

## Install

1. Upload the `hooked-on-facets` folder to `/wp-content/plugins/`, or install the
   ZIP via **Plugins → Add New → Upload Plugin**.
2. Activate **Hooked on Facets**.
3. (Premium) Enter your license key on the **License** screen to enable automatic
   updates. See [Licensing & Updates](Licensing-And-Updates).

## Build the index

Facets are served from a dedicated index table (`wp_hof_index`), not live
`WP_Query` lookups. Build it once after install:

- **Admin:** the **Indexer** screen → *Reindex now*.
- **WP-CLI:** `wp hof reindex` (or `wp hof reindex --post=<id>` for one object).

After the first build, the index keeps itself current on `save_post`,
`deleted_post`, and `set_object_terms`. Large rebuilds run as a chunked
background job (Action Scheduler when available, `wp_cron` otherwise).

The top bar of every screen says how the index stands, for example *Index up to
date* or *Needs a reindex*. Reindex after you add a facet, change its source or
import products in bulk. Shoppers keep the old results until then.

## Define a facet

Open **Hooked on Facets → Facets** and create a facet in the builder. Each facet
maps to a source (a taxonomy, a meta key, or a custom field) and a display type
(see [Facet Types](Facet-Types)). The builder shows a live preview.

If WooCommerce, ACF, Meta Box, or Pods is active, the **Facets** screen has a
button for it, such as **WooCommerce facets**. It adds a ready-made facet for
every field that has data and no facet yet, so you don't have to type meta keys.
Look them over, then save.

## Place a facet

Three ways, all server-rendered for a fast first paint:

- **Shortcode:** `[hof_facet name="brand"]`
- **Gutenberg block:** the **Hooked Facet** block (`hof/facet`)
- **Page builder:** see [Page Builders](Page-Builders)

Helpers:

- `[hof_active_filters]` shows the chosen filters, each with a link that removes
  it, also without JavaScript, and how many items the list below has found. It
  names no number it can't be sure of: when two lists on the page have found
  something different, when `[products limit="8"]` shows 8 and there may be
  more, or when the bar stands in a template, above a list that is not the
  page's own.
- `[hof_reset]` shows a "Clear all filters" link.
- `[hof_results]…[/hof_results]` marks the part of the page that holds the
  results. You only need it for a list the plugin cannot find itself, such as a
  loop made in a page builder.
- `[hof_bin_button]` adds an item to the saved comparison bin (Pro).

## Filter another post type

Facets work for every public post type except media, not only for products:

1. Open **Hooked on Facets → Settings → Post types** and turn the type on. Its
   items are indexed in the background. While a type is off, its facets have no
   values.
2. Create a facet and pick the type under **Applies to**. The editor then offers
   the taxonomies and fields of that type.
3. Place the facet on a page that lists those items.

## How filtering works

Every choice becomes part of the address, so a filtered page can be shared,
bookmarked and reached with the Back button:

```text
?hof[brand][0]=acme&hof[price][min]=10&hof[price][max]=50
```

WordPress renders the page for that address with only the matching items in its
list: the matching IDs come out of the index and go into the list's query as
`post__in`. The browser then shows the new list in one of two ways:

- **In place**, without a page load, where every list that follows the filters is
  a Query Loop or Product Collection block, or stands inside `[hof_results]`.
  "Add to cart" buttons in those blocks keep working.
- **By loading the page**, where one of the lists is something else: the product
  grid of a classic theme, a `[products]` shortcode, a loop made in a page
  builder. The shopper stays at the same place on the page. A block list is
  shown this way too when WordPress can't update it, for example because a
  product in it has a shortcode block in its description. Wrap the list in
  `[hof_results]` to update it in place, if nothing in it needs JavaScript of
  its own. If there are several such lists, wrap every one of them: a page
  builder's loop that is left out would keep its old results.

Where a filter loads the page, a search or a date that is typed is applied with
Enter or when the shopper leaves the field.

The numbers next to the options count within the page: on a category page within
the category, on a search within what the search found. A search that finds more
than 1,000 items, or one in a shop with more than 10,000 products, shows the
options without numbers, because counting would hold up the page.
