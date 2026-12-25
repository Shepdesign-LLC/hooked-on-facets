# Page Builders

Place facets with a native element or the `[hof_facet]` shortcode. Which lists
follow them depends on who made the list:

- **WordPress and WooCommerce lists follow the filters by themselves**: the shop,
  category, tag, brand and attribute pages, search results, the blog, and the
  Query Loop and Product Collection blocks.
- **Loops made in a page builder follow them when you mark the loop**, as described
  per builder below.

Every element asks for the slug of a saved facet, which you find on the
**Facets** screen. When a facet has nothing to show, the editor says why: no
saved facet has that slug, the facet type is part of Pro, or there is nothing to
show yet. Shoppers never see that message.

## Block editor and WooCommerce

Place facets with the **Hooked Facet** block (`hof/facet`) or the shortcode. The
block's alignment, margin, padding, HTML anchor and extra CSS class all reach the
live page. Its preview uses the default colors; colors you saved under **Styles**
show on the site itself.

There is nothing to connect:

- On a page that is a list itself, such as the shop, a category or the blog, that
  list is filtered. Other lists on the same page, such as "You may also like",
  stay as they are.
- On any other page, every Query Loop block, Product Collection block and
  WooCommerce `[products]` shortcode is filtered.
- On a product, in the cart, at the checkout and in the account, a filter opens
  the shop with that filter. The lists there, such as "Related products", are
  suggestions and stay as they are, unless a `[products]` shortcode stands inside
  `[hof_results]`.

A list is only filtered if it shows a post type the chosen filters describe.
Picking a color does not empty the "Latest news" next to the products. On a blog
page with a few products in it, it filters the products and not the posts. A
search facet looks through every indexed post type, so it filters every one of
these lists.

To keep a list out of it, or to bring one in, use the `hof_filter_loop` filter:

```php
// "Staff picks" always shows the same products.
add_filter( 'hof_filter_loop', function ( $follows, $query_vars, $block ) {
    return ( $block->context['queryId'] ?? null ) === 7 ? false : $follows;
}, 10, 3 );
```

`$block` is the block being rendered, or `null` for a shortcode. Every list is
asked about without filters, too: the page has to know beforehand whether it can
show the next choice in place, and which list the page numbers turn. For a query
of your own, set the query var `hof_facet_target` to `true`.

## Elementor — by Query ID

Set a **Query ID** of `hof` on your Loop Grid / Posts / Products widget. HOF hooks
`elementor/query/hof` and applies `post__in` from the URL's `?hof[*]` state. Bind
multiple loops or use a different convention via the `hof_elementor_query_ids`
filter. Place facets with the **Hooked Facet** widget or the `[hof_facet]` shortcode.

## Bricks — by CSS class

Tag your query-loop element with the CSS class `hof` (Style → CSS classes). HOF
hooks `bricks/posts/query_vars` to apply `post__in`. Filter the class list via
`hof_bricks_query_ids`. Place facets with the **Hooked Facet** element.

## Breakdance — Array Query recipe

Breakdance exposes no scoped query hook, so binding is a documented recipe: in a
Post Loop Builder set the query to **Array** and return:

```php
return hof_breakdance_query_args( $base_args );
```

This merges HOF's URL-derived `post__in` when filters are active and returns your
args untouched otherwise. Place facets with the `[hof_facet]` shortcode inside a
Code/Shortcode element.

## Divi

- **Theme Builder archive/index templates** drive the main query, which HOF already
  intercepts — no Divi-specific code needed.
- **A Blog module on a regular page** runs a secondary query. Add the filters to
  it from your own `pre_get_posts` snippet:

  ```php
  add_action( 'pre_get_posts', function ( WP_Query $query ): void {
      if ( is_admin() || $query->is_main_query() ) {
          return;
      }
      // Limit this to the loop you want filtered, then:
      foreach ( hof_divi_query_args( $query->query_vars ) as $name => $value ) {
          $query->set( $name, $value );
      }
  }, 5 );
  ```

  Set everything the function returns, and keep the 5: that way sticky posts that
  don't match stay out, and the filter bar can say how many posts the loop has
  found.

Place facets with the **Hooked Facet** module (`et_pb_hof_facet`) or the
`[hof_facet]` shortcode. The module's preview in the Visual Builder hasn't been
tested on a live Divi site yet.
