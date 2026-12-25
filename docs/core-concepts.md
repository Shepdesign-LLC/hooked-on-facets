# Core Concepts

A primer on how HOF thinks. Read this once and the rest of the docs make 10x more sense.

## what's a facet?

A **facet** is a single filter dimension. "Price." "Color." "Category." "On sale." It's one axis along which a user can narrow a list.

A **facet set** is a group of facets that work together on a results page. The classic example: a shop sidebar with Price + Color + Size + In Stock.

## indexed vs. live queries

Most cheap filter plugins build their queries on the fly. Every time a user moves a slider, the plugin runs a fresh `WP_Query` with `tax_query` and `meta_query` joins. This is fine for 50 products. It implodes at 5,000.

HOF maintains a **custom index table** that flattens facet data into a fast lookup structure. Filter clicks hit the index, not your products table. You can have 100,000 products and filters still feel instant.

## the data flow

```mermaid
flowchart LR
    A[Product / Post created or updated] --> B[Indexer hook fires]
    B --> C[(HOF index tables)]
    D[Visitor clicks facet] --> E[Filter goes into the address]
    E --> F[Browser fetches the filtered page]
    F --> C
    C --> G[Filtered IDs returned]
    G --> H[Listing re-renders]
```

The indexer is **event-driven**: it updates when a product changes, not on a schedule. After a bulk import, or if something ever looks out of date, choose **Reindex now** on the **Indexer** screen or run `wp hof reindex`.

## facet types

HOF ships **16 facet types**. A representative handful:

| Type | Use case |
|---|---|
| [Checkbox](Facet-Type-Checkbox) | Multi-select categories, tags, attributes |
| [Radio](Facet-Type-Radio) | Single-select (rare but useful) |
| [Dropdown](Facet-Type-Dropdown) | Long lists where space matters |
| [Range](Facet-Type-Range-Slider) | Price, weight, numeric meta |
| [Date Range](Facet-Type-Date-Range) | Events, posts by published date |
| [Search](Facet-Type-Search) | Free-text within the result set |
| [Hierarchy](Facet-Type-Hierarchy) | Nested taxonomies (category > sub-category) |
| [Color Swatch](Facet-Type-Color-Swatch) | Variation colors, attribute swatches |
| [Toggle](Facet-Type-Toggle) | Boolean filters ("In stock", "On sale") |

→ Full [Facet Types catalog](Facet-Types) with all 16 types, a decision tree, and the shared config schema.

## sources

Most facets read one source. [Ask](Facet-Type-Ask), [Visual DNA](Facet-Type-Visual-DNA), [Pagination](Facet-Type-Pagination) and [Saved bin](Facet-Type-Saved-Bin) read none.

The editor lists what the post type under **Applies to** has to offer:

| Group | What is in it |
|---|---|
| Attributes | WooCommerce attributes such as color or size, also those without a value yet |
| Taxonomies | Categories, tags, brands and the taxonomies of your own post types, also empty ones |
| Fields | Price, stock and featured from WooCommerce, and fields from ACF, Meta Box or Pods with choices, numbers, dates, text or a yes or no. Each shows up once an item has it filled in |
| Text search | The title of each item |

The number next to a source says how many values it has. Fields that hold a number, a date, a yes or no, or text have none.

A custom field from anywhere else is not in the list. Open **Enter a source by hand**, choose **Post meta** and type the key of the field.

The source decides which types make sense. A range needs a number, a date range a date, a toggle a yes/no field, a search a title or a text field, and a hierarchy a taxonomy that can be nested. For every source in the list, the editor says why a type doesn't fit.

## state lives in the URL

Every facet selection updates the URL. That means:

- **Shareable filtered views.** Send a link, get the same filter state.
- **Browser back/forward works.** Like the web should.
- **SEO-friendly.** Crawlers see real URLs, not fragments.

## next reads

- 🏗️ [Architecture](Architecture) — the technical stack
- 👨‍💻 [Developer Guide](Developer-Guide) — hooks, APIs, extending
