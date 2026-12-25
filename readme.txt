=== Hooked on Facets ===
Contributors: shepdesign
Plugin URI: https://hookedonfacets.com
Tags: facets, faceted search, filters, woocommerce, product filter
Requires at least: 6.4
Tested up to: 7.0
Requires PHP: 8.2
Stable tag: 2.1.0
License: GPLv2 or later
License URI: https://www.gnu.org/licenses/gpl-2.0.html

Faceted search and filtering for WordPress and WooCommerce, with its own index for large catalogs and a no-code facet builder.

== Description ==

Hooked on Facets (HOF) is a faceted search and filtering plugin for WordPress and
WooCommerce, built for large catalogs and a builder-first admin experience. Its own
index answers the filters, and in its no-code admin a non-developer can define and
place facets without touching template files.

**Performance is the brand.** Filters resolve through a narrow-EAV index served by
a MySQL `INTERSECT` engine with covering indexes — not live `WP_Query` meta lookups.

Measured on a Mac, with a test store of 100,000 products and six facets, its
database in memory and no persistent object cache: finding the products takes 2 to
57 ms. The first page with a filter also counts the numbers next to the options, and
takes 64 ms for one brand and 386 ms for a filter that nearly every product passes.
The numbers of filters used lately are kept for up to a day, or until a product
changes, and the same page then takes 2 to 57 ms. This is the plugin's own share:
WordPress, your theme and the list of products come on top. Building the index takes
23 seconds the first time, and about a minute to rebuild.

= Facet types (10) =

Checkbox, radio, dropdown, toggle, hierarchy, number range, date range, search box,
fluid color swatches, and numbered pagination — plus an active-filters chip strip.
Every facet runs at full resolver speed; the free version is the real thing, not a
teaser.

= Hooked on Facets Pro =

The six signature facets ship in the separate
[Hooked on Facets Pro](https://hookedonfacets.com) add-on: **Ask** (AI natural
language — "quick vegan thai dinner" becomes filters), **Visual DNA** (perceptual
color matching), the swipe deck, spin-the-wheel, the intersection (Venn/UpSet)
matrix, and the saved comparison bin.

= Resolver =

A MySQL `INTERSECT` engine with AND-across-facets and per-facet OR or AND
(`any` / `all`) matching, a version-invalidated result-set cache, and one counts
query for all facets, with a second one while a single filter is on.

= Custom-field sources =

One-click facet suggestions from WooCommerce, Advanced Custom Fields, Meta Box, and
Pods — only fields backed by real data are offered.

= Page-builder bridges =

Gutenberg, Elementor (Query ID), Bricks (CSS class), Breakdance (Array Query recipe),
and Divi.

= Also included =

* SEO handling for filtered URLs (canonical + conditional noindex).
* Pretty faceted URLs — opt-in `/shop/filter/brand/nike/` paths with canonical + 301 handling.
* An analytics dashboard (facet usage, zero-result combinations, latency percentiles).
* A full CSS custom-property theming UI.
* Multisite support.

== Installation ==

1. Upload the `hooked-on-facets` folder to `/wp-content/plugins/`, or install the ZIP
   via Plugins → Add New → Upload Plugin.
2. Activate the plugin through the Plugins screen.
3. Open **Hooked on Facets** in the admin menu, define your facets in the builder,
   and place them with the `[hof_facet name="..."]` shortcode, the Gutenberg block,
   or your page builder's binding.
4. Run the initial index from the **Indexer** screen (or `wp hof reindex`).

= Requirements =

* WordPress 6.4 or newer
* PHP 8.2 or newer
* MySQL 8.0.31 or newer, or MariaDB 10.3 or newer (the resolver uses the
  `INTERSECT` operator)

== Frequently Asked Questions ==

= Why does it require MySQL 8.0.31+ / MariaDB 10.3+? =

The resolver builds an `INTERSECT` chain of per-facet index scans, which is what
keeps it fast in a large catalog. The `INTERSECT` operator was added in MySQL 8.0.31
and has been in MariaDB since 10.3.

= Does this plugin contact any external service? =

No. Hooked on Facets sends nothing anywhere, and filtering never leaves your
server. The separate Hooked on Facets Pro add-on does contact outside services
(its license server, and the Anthropic API with your own key for the AI "ask"
facet), and discloses them.

= Does it work without WooCommerce? =

Yes. WooCommerce unlocks the product-aware suggestions, but facets work against any
indexed post type, taxonomy, or custom field.

= How do I place a facet? =

Use the `[hof_facet name="your-facet"]` shortcode, the **Hooked on Facets** Gutenberg
block, or your page builder's binding (Elementor Query ID, Bricks CSS class, etc.).

= Where is the source of the bundled JavaScript? =

The admin and front-end JavaScript is built with Vite. The unminified source ships
inside the plugin under `admin/src/` and `public/src/`, and the full build tooling
lives in the public repository: https://github.com/Shepdesign-LLC/hooked-on-facets

== Screenshots ==

1. The facet editor — pick what a facet applies to, its source and its type, with a live preview against your own content.
2. The dashboard — query latency percentiles, most-used facets and the filter combinations that find nothing.
3. Facets filtering a WooCommerce catalog on the front end, with live counts and the query time.
4. The Styles screen — edit the `--hof-*` variables with a live preview of real facets.

== Changelog ==

= 2.1.0 =
* Fixed: filters work on category, tag, brand and attribute pages, and where
  the shop is the homepage.
* Fixed: orders, imports and the REST API update the filters, so sold-out
  products leave "In stock" and sale prices are followed.
* Fixed: drafts, private and pending items stay out of the filters.
* Fixed: names in Cyrillic, Greek, Arabic, Chinese and other scripts filter.
* Fixed: a parent category finds everything filed below it, and ticking a
  subcategory picks it.
* Fixed: a reindex no longer empties the shop, gets stuck, or loses the
  Visual DNA colors of Hooked on Facets Pro.
* Fixed: the Dashboard counts what shoppers filter by. It missed their picks.
* Fixed: an expired WordPress session no longer costs you your edits.
* Changed: the numbers next to the options come faster on large stores.
* Removed: the custom CSS box in Styles. CSS you saved there moves to WordPress's
  Additional CSS by itself.
* Added: a menu icon in color, and the `hof_filter_loop` and
  `hof_reindex_run_seconds` filters.
* Security: HTML that a filter swaps into the page is sanitized first.

= 2.0.0 =
* Removed: the bundled Freemius SDK. The plugin contacts no outside service
  and the ZIP is about 4 MB lighter. Breaking: `hof_fs()`, the
  `hof_fs_loaded` action and the `HOF_FS_*` constants are gone.
* Added: the License screen takes a Hooked on Facets Pro 1.4 license key.
* Changed: storefront checkboxes and radios are drawn by the plugin, the
  same on every OS and theme, with a brand focus ring.
* Changed: admin checkboxes, radios and links use the brand look inside
  WordPress instead of WordPress's grey and blue.
* Fixed: checkbox rows no longer break apart in themes that style sidebar
  lists.

= 1.5.0 =
* Changed: storefront facets are app-scale by default: 1rem text, 48px
  fields and dropdowns, a 54px search box with an icon, 44px button facets
  and 20px checkboxes. Every size is a design token.
* Changed: counts are tinted pills, button facets fill with your primary
  color when selected, and the active-filters bar is a bordered panel.
* Changed: Spin the wheel has four tones and a larger dial; the Ask input
  matches the search box.
* Added: facets follow common dark theme switches (Bricks, `.dark`,
  `data-theme="dark"`) and leave your brand colors alone.
* Fixed: Spin the wheel draws one segment per option.
* Security: the bundled Freemius SDK's development manifest is no longer
  shipped.

= 1.4.0 =
* Added: the Freemius SDK, for licensing and updates of Hooked on Facets Pro.
  It stays off until configured; once on, it asks before sharing any data and
  sends nothing unless the site owner opts in.
* Changed: the License screen shows Pro's Freemius license (status, plan,
  renewal date) and links to activate, renew or manage it.
* Changed: uninstall cleanup runs through the plugin's own uninstall hook.
  What it removes is unchanged.

= 1.3.0 =
* Changed: the admin and the storefront facets are restyled. Warm neutrals
  with purple only for actions and selection, sentence-case titles, 1px
  borders, and no card around every storefront facet by default (set the
  `--hof-facet-*` tokens to bring cards back).
* Changed: plain-language names. Blueprint is now Playground, Design tokens
  is now Styles, and the dashboard leads with the next step.
* Added: Publish all in the Playground saves every changed facet at once;
  edits are kept per facet while you switch between them.
* Fixed: saving from the Playground no longer erases a facet's other
  settings (match mode, button style, Visual DNA target).
* Fixed: clicking an option's name toggles it, option rows stay on one line,
  and every list input has an accessible name.
* Fixed: swipe-deck, wheel and matrix inputs stay hidden on themes without a
  `.screen-reader-text` rule.

= 1.2.1 =
* Fixed: without HOF Pro, publishing or updating an indexed post, and every
  background reindex, failed with a fatal "ColorExtractor not found" error.
  The Visual DNA palette pass now runs only when Pro provides it.

= 1.2.0 =
* Added: the facets list is grouped by post type (Everywhere, Products, custom
  post types, Posts) with indexed item counts, a Values column, a status pill
  and a "Found in your content" strip of suggested facets.
* Added: source-first facet editor — pick what a facet applies to, then its
  source, then a type; types that don't fit are disabled with the reason, and
  the preview runs the unsaved facet against your content.
* Added: button style for checkbox and radio facets (`settings.style: "buttons"`),
  styled from the `--hof-*` tokens. Every facet wrapper also carries
  `hof-facet--<slug>`.
* Added: Help drawer on every admin screen, with docs search and an "On this
  screen" note.
* Added: design tokens editor with a live preview, generated CSS, reset to
  brand, and custom CSS scoped site-wide or to one facet.
* Changed: the admin is restyled on the brand tokens, with a top bar and a left
  rail; Geist Sans and Geist Mono ship with the admin bundle, so wp-admin makes
  no request to a font CDN.
* Changed: front-end token defaults are the brand palette. Sites that never
  saved tokens change color on update; saved tokens are unaffected.
* Fixed: on plain-permalink sites the facet editor listed no sources (a
  malformed REST URL); on sites without WooCommerce it offered a `product`
  post type that doesn't exist.

= 1.1.1 =
* Added: pretty faceted URLs (opt-in, SEO screen) — filtered shop and product
  archive views get clean `/filter/brand/nike/` paths with canonical URLs and
  301 redirects from legacy query strings.
* Added: WooCommerce 11 readiness — declares HPOS and cart/checkout blocks
  compatibility and a `WC tested up to: 11.1` header, so WooCommerce no longer
  flags the plugin as untested or incompatible.
* Fixed: a database error logged on every plugin reactivation, caused by inline
  comments in the index-table schema.

= 1.1.0 =
* Changed: the six signature facets — Ask (AI natural language), Visual DNA,
  swipe deck, spin-the-wheel, intersection matrix, and the saved comparison
  bin — moved to the Hooked on Facets Pro add-on, together with the AI settings
  screen, the `/ask` and `/visual-dna` REST endpoints, and the licensing stack.
  The free plugin ships ten facet types at full resolver speed and contacts no
  external service. Stored Pro facet configs are preserved (and simply don't
  render) while the add-on is inactive.
* Security: the public `/visual-dna` endpoint is rate-limited (30 requests/min
  per IP).
* Fixed: the REST rate limiter is a true fixed window — steady below-limit
  traffic no longer accumulates to the cap.
* Fixed: elements toggled with the HTML `hidden` attribute could stay visible
  because author `display` rules beat the browser's `[hidden]` default; the
  public stylesheet now ships a scoped guard.

= 1.0.1 =
* Fixed: elements toggled with the HTML `hidden` attribute (Visual DNA result
  row and palette, eyedropper button, swiper done-card) could stay visible
  because author `display` rules beat the browser's `[hidden]` default.
* Fixed: the Visual DNA color map read the legacy `swatch_color` term-meta key,
  so palettes saved through the swatch fields UI never matched.

= 1.0.0 =
* First stable release. Promotes the feature-complete 0.13.x line to general
  availability with a committed public API and index schema. No functional changes
  from 0.13.1-alpha.

= 0.13.1-alpha =
* Counts query optimization — drill-down counts now `GROUP BY facet_value` alone
  (display via `MIN(facet_display)`); `resolve()` p95 dropped ~465ms → ~63ms on 100k
  products, uncached.

= 0.13.0-alpha =
* Added: SEO for filtered pages (canonical, conditional noindex, title suffix).
* Added: analytics dashboard — facet/value usage, zero-result combinations, p50/p95/p99
  resolver latency, dead-facet callout.
* Changed: resolver result-set cache keyed by index version + filter state, with O(1)
  invalidation.

= 0.12.0-alpha =
* Feature-complete milestone: spin-the-wheel, saved comparison bin, and the
  intersection matrix facets; AND-within-facet resolver mode; multisite support.

= 0.11.0-alpha =
* Custom-field sources: ACF, Meta Box, and Pods. Indexer ID→label resolution for
  post / user / term references. Divi bridge. Action Scheduler-backed background reindex.

= 0.10.0-alpha =
* Breakdance bridge (Array Query recipe).

= 0.9.0-alpha =
* Bricks bridge (query binding by CSS class).

= 0.8.0-alpha =
* Theming foundation (CSS variable tokens) and a numbered pagination facet.

= 0.7.0-alpha =
* Elementor bridge (Query ID binding).

= 0.6.0-alpha =
* Customer-ready foundation.

= 0.5.0-alpha =
* Premium licensing scaffold.

= 0.1.0-alpha =
* First public alpha.

== Upgrade Notice ==

= 2.1.0 =
Filters now work on category pages and follow stock and prices. After updating,
press Reindex now if the admin asks for it. Works with Hooked on Facets Pro 1.4.

= 2.0.0 =
Removes the bundled Freemius SDK. If you use Hooked on Facets Pro, update Pro
to 1.4 or newer first. Checkboxes and radios get a modern, theme-proof look.
No reindex needed.

= 1.5.0 =
Storefront facets get bigger, app-scale controls and follow dark themes. Sites
with custom Styles keep their colors; set the size tokens lower to keep the
compact look. No reindex needed.

= 1.4.0 =
Prepares for Hooked on Facets Pro licensing through Freemius. Nothing is sent
anywhere unless you opt in. Required by Pro 1.3.0. No reindex needed.

= 1.3.0 =
A cleaner look for the admin and the storefront facets, Publish all in the
Playground, and a fix for Playground saves erasing facet settings. Sites with
saved Styles keep their colors. No reindex needed.

= 1.2.1 =
Fixes a fatal error when indexing on sites without HOF Pro. Update recommended.

= 1.2.0 =
The admin is redesigned and the facet editor is rebuilt around sources. Sites
that never saved Design tokens get the brand palette on the front end. No
reindex needed.

= 1.1.0 =
The six signature facets (Ask, Visual DNA, swipe deck, wheel, matrix, saved
bin) moved to the Hooked on Facets Pro add-on — install and activate Pro to
keep them rendering. Their stored configs are preserved either way. No reindex
needed.

= 1.0.0 =
First stable release. The public API and index schema are now stable. Re-run the
indexer after upgrading.
