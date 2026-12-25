# Facet Type: Pagination

Numbered page navigation for the results grid. A view facet that doesn't filter
on its own — it paginates whatever the other facets resolved.

## what it is

A `« 1 2 … N »` nav with optional first/last and prev/next controls. It turns the
pages of the list that follows the filters, and has as many as that list:

- On a page that is a list itself, such as the shop, a category or a search, that
  list.
- On any other page, a Query Loop block, a Product Collection block or
  WooCommerce's `[products paginate="true"]`. If there are several, it is the first
  one with more than one page that shows what the facets on the page are about:
  products, not the news next to them. Within the page, the facet can stand above
  or below the list. In a theme template or a sidebar, place it below the page's
  content.
- A list made in a page builder or with custom code, if it reads WordPress's own
  page number. Here the facet needs to know how many items the list shows per
  page: see `per_page`.

Each link preserves every other URL param. When there's only one page (or no
results), the nav is hidden. It comes back when a filter is taken off and the list
gets longer.

## when to use it

- Any results grid large enough to span multiple pages
- Stores that prefer numbered pages over infinite scroll

## when not to use it

- Tiny catalogs that fit on one page (the nav auto-hides anyway)

## configuration

The display slug is `pagination`. It's a view facet — no `source`.

```json
{
  "name": "pager",
  "kind": "view",
  "source": "",
  "display": "pagination",
  "label": "Pages",
  "settings": {
    "per_page": 24,
    "neighbors": 2,
    "show_first_last": true,
    "show_prev_next": true
  }
}
```

### options

| Field | Values | Default | What |
|---|---|---|---|
| `settings.per_page` | int > 0 | WP `posts_per_page` | How many items a list made in a page builder or with custom code shows per page. Only used to work out how many pages it has. It doesn't change the list, and the shop, blocks and shortcodes have their own number |
| `settings.neighbors` | int 0–5 | `2` | How many page numbers to show on each side of the current page |
| `settings.show_first_last` | bool | `true` | Show the « first / » last controls |
| `settings.show_prev_next` | bool | `true` | Show the ‹ prev / › next controls |

(Settings allowlist: the `pagination` branch of `sanitize_settings` in
`src/Api/RestController.php`; defaults applied in `render_pagination()` in
`src/Facets/Renderer.php`.)

## interaction model

| Input | Action |
|---|---|
| Click a page number | Navigates to that page |
| ‹ / › | Previous / next page (when `show_prev_next`) |
| « / » | First / last page (when `show_first_last`) |

Where the list can be updated in place (see
[Getting Started](Getting-Started)), clicks are intercepted, the URL is
`pushState`'d, and the results re-fetch in place. Everywhere else the link opens
the page. The links are real `href`s, so they work without JS.

Picking a filter always leads back to the first page.

## URL state

Pagination uses the paging the list has anyway, not a `?hof[...]` param, so its
links and the list's own page numbers lead to the same addresses:

```text
/shop/page/2/                  (the page's own list, pretty permalinks)
?paged=2                       (the page's own list, plain permalinks)
/boots/?query-21-page=2        (a Query Loop or Product Collection block)
/boots/?product-page=2         ([products paginate="true"])
```

Every other current query arg stays, including your active `?hof[...]` filters.

(Source: `pagination_url()`, `turned_list()` and `render_pagination()` in
`src/Facets/Renderer.php`.)

## theming

Pagination drops the standard facet card chrome — it's a nav control, not a
filter card — and styles its buttons from the shared `--hof-*` tokens
(`--hof-primary`, `--hof-border`, `--hof-radius-*`). Target `.hof-pagination-btn`,
`.hof-pagination-num.is-current`, and the first/last/prev/next classes to
restyle.

## see also

- [Facet Types](Facet-Types) — the full catalog
- [Getting Started](Getting-Started) — wiring facets into a page
