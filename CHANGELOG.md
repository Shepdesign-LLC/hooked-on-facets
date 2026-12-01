# Changelog

All notable changes to Hooked on Facets are documented in this file.

The format is based on [Keep a Changelog](https://keepachangelog.com/en/1.1.0/),
and the project follows [Semantic Versioning](https://semver.org/spec/v2.0.0.html).
As of 1.0.0 the public API and index schema are stable; breaking changes bump the
major version. Each version links to its full GitHub release notes.

## [Unreleased]

### Changed

- **Ready for WordPress.org review.** The plugin passes the WordPress Coding
  Standards security checks Plugin Check runs, with every remaining exception
  explained in the code:
  - Queries that only insert a table name use `prepare()` with the `%i`
    identifier placeholder. The slug lookup's `LIMIT` is a placeholder too.
  - Queries built from generated `IN ()` placeholders carry a short note saying
    why they are safe.
  - The swatch image picker's script and styles load through
    `wp_add_inline_script()` / `wp_add_inline_style()` instead of being printed
    in the footer.
  - The admin and storefront bundles are marked `type="module"` on the tag
    WordPress prints, keeping its `id`, instead of a hand-written `<script>`.
  - The Reset link reads only the names of `?hof*` query args, never their
    values.
  - No `load_plugin_textdomain()`: WordPress loads translations itself.

## [2.0.0] - 2026-12-01

A cleaner, more modern look everywhere, and no third-party SDK. Checkboxes and
radios are drawn by the plugin on the storefront and in the admin, so they look
the same on every OS, theme and WordPress install, and the bundled Freemius SDK
is gone.

**Breaking:** `hof_fs()`, the `hof_fs_loaded` action and the
`HOF_FS_PRODUCT_ID` / `HOF_FS_PUBLIC_KEY` constants are removed. Sites on
Hooked on Facets Pro need Pro 1.4 or newer.

### Removed

- **The bundled Freemius SDK** (`freemius/`, `includes/freemius.php`,
  `hof_fs()`, the `hof_fs_loaded` action and the `HOF_FS_PRODUCT_ID` /
  `HOF_FS_PUBLIC_KEY` constants). Pro 1.4 licenses through Creem, so the
  plugin no longer asks to share usage data and contacts no outside service.
  The ZIP is about 4 MB lighter.

### Changed

- Uninstall cleanup is always the plugin's own uninstall hook, registered on
  activation. What it removes is unchanged.
- A site still on Pro 1.3 or older sees "Update Hooked on Facets Pro" on the
  License screen instead of the Freemius links.
- **Storefront checkboxes and radios are drawn by the plugin**, not the browser:
  a rounded box that fills with the brand color and pops a check in, the same
  on every OS and theme. They stay real inputs, so keyboard use, forms and
  screen readers work as before. New tokens: `--hof-control-radius`,
  `--hof-control-border`, `--hof-control-border-w`, `--hof-control-bg` and
  `--hof-control-mark`. Checkboxes, radios and name links get the brand focus
  ring, and motion is off under reduced-motion settings.
- The category tree's expand arrow is a drawn chevron, and leaf rows line up
  with their siblings' checkboxes.
- **Admin checkboxes, radios and links match the app inside WordPress.**
  wp-admin draws its own grey checkbox with a blue check and colors every link
  WordPress blue, which the admin's `accent-color` never overrode. The admin
  now draws the same brand checkbox and radio as the storefront, and plain
  links in its copy are brand purple.

### Fixed

- Checkbox and radio rows no longer break apart in themes that style sidebar
  lists (`.widget ul li { display: block }`), which put the checkbox on its
  own line above its name. The category tree no longer picks up the theme's
  list indent.

### Documentation

- **`docs/creem-setup.md`** replaces the Freemius guide: step by step from test
  mode to live, covering the Creem product with license keys, the Vercel license
  server, a staging test purchase and releasing Pro updates.
  `licensing-and-updates.md`, the launch checklist and the WordPress.org guide
  describe Creem.
- The privacy page names Creem, Vercel (license server) and GitHub (update
  files) in place of Freemius, and says the free plugin sends no usage data.

### Added

- **The License screen takes a Pro license key.** With Hooked on Facets Pro
  1.4 or newer, which licenses through Creem, the screen has a key field,
  Activate, Check again and Deactivate on this site. It shows the key's last
  four characters, how many sites use it and when it renews. Messages for a
  rejected key (wrong key, too many sites, expired) come from the license
  server. Sites still on Pro 1.3 are asked to update Pro.

## [1.5.0] - 2026-10-19

The storefront grows up. Facets ship at app scale out of the box, counts read
as pills, the search box gets an icon, and facets follow a site's dark theme.
Every new size is a token, so a site that preferred the compact look can set
it back.

### Changed

- **Storefront facets are app-scale by default.** Body text 1rem, facet titles
  1.0625rem, 48px inputs and dropdowns, a 54px search box, 44px button facets,
  20px checkboxes and radios, a 46x26 toggle and roomier option rows. Every
  size is a token (`--hof-input-height`, `--hof-search-height`,
  `--hof-btn-height`, `--hof-control-size`), so a site that wants the compact
  look back sets them lower.
- **Counts are tinted pills** (`--hof-count-bg`), and turn solid when their
  option is selected. Set `--hof-count-bg: transparent` and
  `--hof-count-color: var(--hof-muted)` for the old bare number.
- **The search facet has an icon.** It sits in a new `.hof-facet-search-field`
  wrapper beside the input, centred on the field at any title length, and
  takes the primary color on focus.
- **Button facets** are taller with a soft lift; selected buttons fill with
  primary and their count flips to a light pill. Hover tints with primary.
- **Dropdowns** draw their own chevron instead of the browser's.
- **Active filters** sit in a bordered panel with larger chips and a primary
  remove button. The bar now carries the token block itself, so it styles
  correctly outside a facet.
- **Spin the wheel** draws four tones with hairline separators, labels that
  read outward from the hub, a 300px dial, a larger hub and pointer, options
  beside the dial when there is room, and Clear on the title row. Tones are
  `--hof-wheel-1` to `--hof-wheel-4`; `--hof-wheel-a` and `-b` still work.
- **The Ask input** matches the search box: 54px tall, the search type size,
  the input radius and a square submit button.

### Added

- **Dark themes.** Facets, results and the active-filters bar switch to dark
  neutrals when the page carries a common theme switch (`data-theme="dark"`,
  `.dark`, `data-brx-theme="dark"`, `.dark-mode`) or `data-hof-theme="dark"`.
  Brand colors are untouched. They follow the theme, not the OS setting; opt a
  page out with `data-hof-theme="light"`.
- `--hof-primary-text`: primary as readable text on a tint, lifted in dark.

### Fixed

- **Spin the wheel draws one segment per option.** The segment angle is
  worked out on `.hof-wheel`, where the renderer sets `--hof-wheel-n`;
  declared on the facet it always fell back to 8 segments, leaving blank
  segments and stopping the pointer on the wrong one.
- **The dropdown chevron stays visible in dark themes.**

### Security

- **The vendored Freemius SDK's `composer.json` is no longer shipped.** It
  listed the SDK's own dev tooling (PHPCS, WPCS) with ranges that carry known
  advisories. The plugin never installs it, and the release build now fails
  if it comes back.

## [1.4.0] - 2026-10-08

Groundwork for Hooked on Facets Pro's move to Freemius. The Freemius SDK ships
with the plugin but stays off until it is given a product ID and public key,
so on its own this release changes nothing a site owner or shopper sees except
the License screen.

### Added

- **Freemius.** The plugin bundles the Freemius SDK (2.13.4) in WordPress.org
  compliant mode: on activation it asks whether to share diagnostic data, and
  nothing is sent unless the site owner opts in. Freemius adds Account and
  Add-Ons screens under the plugin menu, and Hooked on Facets Pro registers with
  it as an add-on for licensing and updates. Inert until the product ID and
  public key are set (`HOF_FS_PRODUCT_ID`, `HOF_FS_PUBLIC_KEY`).

### Changed

- **The License screen reports Pro's Freemius license** (active, trial, expired
  or not activated, with plan and renewal date) and links to activate, renew or
  manage it in Freemius. The key field is gone: Freemius handles activation.
- **Uninstall cleanup moved** from `uninstall.php` to `hof_uninstall()`, which
  runs on Freemius' `after_uninstall` (a root `uninstall.php` would have stopped
  Freemius' uninstall hook). What it removes, and the opt-in that gates it, are
  unchanged.
- **The readme discloses Freemius** under "Does this plugin contact any
  external service?".

## [1.3.0] - 2026-10-08

The blueprint look is gone. The admin and the storefront facets are restyled
as a modern, quiet UI, the screens use plain names, and the Playground's
Publish all button works.

### Added

- **Publish all in the Playground.** Edits are kept per facet, so switching
  facets no longer discards them, and changed facets are marked on their chip.
  Publish all saves every changed facet in one request; Save to facet saves
  the one you're editing. A failed publish keeps your changes.

### Changed

- **The admin no longer looks like a blueprint.** The cool-lavender canvas,
  indigo text and monospace, letter-spaced labels are gone. Surfaces and text
  are warm neutrals with purple kept for actions and state; cards get a soft
  lift, panels a 12px radius, controls 8px, and inputs a focus ring. Labels
  are plain sans, sentence case; monospace is kept for real code only.
- **Plain-language names.** Blueprint is now **Playground** (Deploy → Publish
  all, Sync → Save to facet), Design tokens is now **Styles**, and the rail
  groups read Build, Design and Setup. Screen ids, routes and help slugs are
  unchanged.
- **A dashboard that leads with the next step.** The hero says what happens
  and puts New facet and Open playground right there. Latency percentiles with
  no data are hidden, facets are marked Live or Draft in words, and "dead
  facets" only appear once shoppers have used something (before, every new
  facet was flagged).
- **Storefront facets look native, not like a form.** No card around every
  facet by default: facets stack as open sections divided by a hairline, with
  sentence-case titles in the theme's own font instead of small letter-spaced
  capitals. Neutrals are warm gray (the printed defaults were indigo text on
  lavender), borders are 1px instead of 0.5px, text inputs share one soft
  focus ring, and active-filter chips and button facets are neutral until
  selected. Sites that want cards back set the `--hof-facet-*` tokens.
- **Saved storefront colors no longer repaint the admin's neutrals.** Only the
  accent tokens (primary, on-primary, danger) flow from Styles into the admin,
  so a dark or loud storefront palette can't make the settings unreadable.
- **Attributed to Shepdesign, LLC.** Plugin header, readme, docs, translation
  template and package metadata. BRAND.md now allows the soft elevation
  shadows and 1px borders the redesign uses.

### Fixed

- **Saving from the Playground no longer wipes a facet's other settings.** It
  replaced the facet's whole settings with the four card-deck options, erasing
  its match mode, button style or Visual DNA target. Saves now merge.
- **Clicking an option's name now toggles it.** Checkbox, radio and
  hierarchy rows render the name beside the `<label>`, not inside it, so only
  the box itself was clickable and the input had no accessible name. The
  whole row is now the click target and each input carries `aria-label`.
- **Option rows no longer break onto two lines.** The checkbox or radio sat
  on its own line above its name and count.
- **Swipe-deck, wheel and matrix inputs stay visually hidden on themes without a
  `.screen-reader-text` rule.**

## [1.2.1] - 2026-10-04

### Fixed

- **Free installs no longer crash when indexing.** Without HOF Pro, publishing
  or updating an indexed post, and every background reindex chunk, failed with
  `Class "HookedOnFacets\VisualDna\ColorExtractor" not found`. The Visual DNA
  palette pass now runs only when Pro provides its color extractor.

## [1.2.0] - 2026-10-04

The admin redesign. Every screen is restyled on the brand tokens and
the facet editor is rebuilt around the source a facet reads from.

### Added

- **Facets list grouped by post type** — Everywhere, Products, custom post
  types, then Posts, with indexed item counts, a Values column, a status pill
  and a "Found in your content" strip of suggested facets. New
  `GET /indexer/stats` route; facets can carry an optional `post_type`.
- **Source-first facet editor** — pick what a facet applies to, then its source,
  then a type. Types that don't fit the source are disabled with the reason, and
  an explainer is written from real counts. The preview runs the unsaved facet
  against your content (`POST /facets/preview`, `GET /sources`). Saving reports
  when the index needs a rebuild; it never starts one.
- **Button style for checkbox and radio facets** — `settings.style: "buttons"`
  renders each value as a pill or square button with an optional count and
  dimmed empty values. Same URLs and links as list style, styled from the
  `--hof-*` tokens. Every facet wrapper now also carries `hof-facet--<slug>`.
- **Help drawer** — a Help button in the top right of every screen opens a
  drawer with docs search, an "On this screen" note that follows the screen (and
  the facet editor), Start here and Reference links, and support. Closes on
  Escape, the close button or a click outside; focus moves to the search box on
  open and returns to the Help button on close.
- **Design tokens editor** — edit the `--hof-*` tokens, see the change in a live
  preview of a list facet and a button facet (rendered with the real public
  stylesheet), copy the generated CSS, or reset to brand. Custom CSS loads after
  the tokens, site-wide or scoped to one facet (`.hof-facet--<slug>`), is
  sanitized on save (no `@import`, `expression()`, script URLs or non-http
  `url()`) and is stored with the tokens in the `hof_tokens` option.
  `GET|PUT /tokens`. Saved values now reach the front end.
- **Settings tabs** — Ask, Sources and Post types. Ask gains a Provider select
  (only providers your HOF Pro supports are selectable). Post types lists what
  can be indexed with a switch each; turning one on indexes just that type in
  the background, without emptying the index. `GET|PUT /post-types`.
- **Indexer** — a status pill per facet (Fresh, Indexing n%, Not indexed), a
  Post types stat, a WP-CLI hint and a Reindex that follows the background job.
- Help tips on the Dashboard, Query loops (Intercept), Blueprint (Deploy
  blueprint) and SEO (Canonical, Noindex threshold).

### Changed

- **Front-end token defaults are the brand set.** A site that has never saved
  Design tokens now gets Hook purple (`#534AB7`) and the rest of the brand
  palette instead of the legacy blue (`#5b6cff`), so facets on those sites change
  color on update. The defaults come from the same file as "Reset to brand", so
  the two can't drift. Sites that saved tokens are unaffected. (#73)
- The Facets screen is a list that opens an editor, replacing the sidebar.
  Drag reorder is replaced by move up / down within a post type group.
- **Admin restyled on the brand tokens.** Page, cards, buttons, pills and
  controls read `--hof-*` tokens only: 1px borders, 8px panels, 6px controls,
  no shadows or gradients. A top bar and a left rail (Main, Studio, System)
  replace the dark sidebar and breadcrumb bar; below 900px the rail is a
  scrolling strip. WordPress's own sidebar and admin bar are untouched.
- Geist Sans and Geist Mono now ship with the admin bundle instead of loading
  from Google Fonts, so wp-admin makes no request to a font CDN.
- The WordPress menu entry is one item named `hooked on facets`, with no submenu.
- The Query loops screen is a table; the Blueprint action reads "Deploy blueprint"; numbers on
  the Dashboard, Query loops and Indexer use tabular figures.
- The Help button style is the only coral button; the Create facet and Reindex
  calls to action are primary purple.

### Fixed

- Admin token overrides from the `hof_admin_css_tokens` filter printed before
  the bundle's own defaults, so the defaults silently won. They now print after.
- On sites with plain permalinks the facet editor listed no sources: the admin
  built `?rest_route=…/sources?post_type=…` with a second `?`, so the request
  404'd. Query strings now join with `&` when the REST base already has one. (#72)
- On sites without WooCommerce the editor offered a `product` post type that
  doesn't exist, and defaulted new facets to it. `GET /indexer/stats` now leaves
  out unregistered post types. (#72)

## [1.1.1] - 2026-09-18

### Added

- **Pretty faceted URLs** (opt-in) — filtered WooCommerce views get clean,
  crawlable paths: `/shop/?hof[brand]=nike` becomes `/shop/filter/brand/nike/`
  on the shop and product category/tag/attribute archives. Includes canonical
  URLs in a deterministic order, 301 redirects from legacy query-string and
  non-canonical URLs, hard 404s for unresolvable filter paths, crawlable
  `<a>` links in the checkbox, radio, dropdown, hierarchy, and swatch
  displays, and a client-side encoder — byte-for-byte matched to the
  server's canonical encoding — so AJAX filtering pushes the same pretty
  URLs. Configure on the SEO screen; requires non-plain permalinks. New
  filters: `hof_pretty_urls_bases`, `hof_pretty_urls_max_values`,
  `hof_slugmap_cache_ttl`. (#42)
- **WooCommerce 11 readiness.** The plugin header now declares
  `WC requires at least: 8.0` / `WC tested up to: 11.1`, and the WooCommerce
  integration declares compatibility with High-Performance Order Storage
  (`custom_order_tables`) and cart/checkout blocks on `before_woocommerce_init`,
  so WooCommerce's plugin-compatibility screens no longer flag Hooked on
  Facets. Verified against the 11.0 breaking changes (shop-page queried object,
  private shipping-class taxonomy, Action Scheduler 4.0) — none touch HOF.

### Fixed

- **Reactivation database error.** The index-table schema carried inline
  `-- comment` lines that `dbDelta()` parsed as a column named `--`, emitting a
  malformed `ALTER TABLE` and logging a database error on every reactivation
  and version-bump upgrade. The rationale moved into the docblock and a
  regression test keeps the schema comment-free. (#43)
- Dependency advisories: patched `undici` and `postcss`. (#54)

## [1.1.0] - 2026-07-21

### Changed

- **Free/Pro split.** The six signature facets — Ask (AI natural language),
  Visual DNA, swipe deck, spin-the-wheel, intersection matrix, and the saved
  comparison bin — moved to the separate Hooked on Facets Pro add-on, together
  with the AI settings screen, the `/ask` and `/visual-dna` REST endpoints, and
  the entire licensing/self-update stack. The free core now ships ten facet
  types at full resolver speed, contacts no external service, and contains no
  license code — it is the WordPress.org artifact as-is. Extension seams for
  add-ons: `hof_available_displays`, `hof_facet_renderers`, `hof_pro_active`,
  and the `hof_booted` container hook. Stored Pro facet configs are preserved
  (and simply don't render) while the add-on is inactive.
- `Tested up to: 7.0` after a smoke test on WordPress 7.0.2.
- Documented MariaDB 10.3+ support alongside MySQL 8.0.31+ (both provide
  `INTERSECT`; the plugin feature-uses it without version-sniffing).

### Security

- The public `/visual-dna` endpoint is now rate-limited (30 requests/min per
  IP), completing the hardening that capped its palette at 8 colors — the cap
  bounded per-request DB cost but not request rate.

### Fixed

- The REST rate limiter is now a true fixed window: the reset time is anchored
  at the window's first hit and the transient TTL is set to the remaining
  window on each increment. Previously every under-limit hit reset the TTL to
  the full window, so steady below-limit traffic (e.g. one `/ask` request every
  50 seconds) never let the window expire, accumulated to the cap, and was
  blocked despite being far under the allowed rate.
- Elements toggled with the HTML `hidden` attribute (Visual DNA result row and
  palette, eyedropper button, swiper done-card) could stay visible because
  author `display` rules beat the browser's `[hidden] { display: none }`
  default. The public stylesheet now ships a scoped, cascade-final guard with a
  regression test that models the cascade from the parsed stylesheet. (#38,
  also shipped in 1.0.1)

## [1.0.1] - 2026-07-21

Hotfix release cut from `v1.0.0` (branch `hotfix/1.0.1`), deployed to
hookedonfacets.com ahead of the 1.1.0 split.

### Fixed

- The `[hidden]`-attribute CSS guard described under 1.1.0. (#38)
- The Visual DNA color map read the legacy `swatch_color` term-meta key, so
  palettes saved through the swatch fields UI never matched. (#35)

## [1.0.0] - 2026-06-04

First stable release. Promotes the feature-complete 0.13.x line to general
availability with a committed public API and index schema. No functional changes
from 0.13.1-alpha.

## [0.13.1-alpha] - 2026-05-29

### Changed

- **Counts query optimization** — the drill-down counts now `GROUP BY
  facet_value` alone (picking the display via `MIN(facet_display)`) instead of
  `(facet_value, facet_display)`. The value→display mapping is 1:1 so results
  are identical, but dropping the second 191-char column from the GROUP BY
  shrinks the aggregation temp table: `resolve()` p95 dropped from ~465ms to
  ~63ms (7.5×) on 100k products, uncached.

## [0.13.0-alpha] - 2026-05-29

First round of post-feature-complete enhancements — SEO, analytics, and resolver caching.

### Added

- **SEO for filtered pages** (`src/Seo/SeoManager.php`) — `rel=canonical` to the
  filter-stripped URL, `noindex,follow` once a configurable number of facets are
  stacked (default 2), and an active-filters title suffix. Defers canonical to an
  active general SEO plugin (Yoast / Rank Math / AIOSEO / SEOPress). New admin
  **SEO** screen and `GET|POST /seo-settings`.
- **Analytics dashboard** — the Telemetry recorder now captures per-facet/value
  usage and zero-result filter combinations; `snapshot()` adds p50/p95/p99
  resolver latency. The admin **Dashboard** renders most-used facets, "filters
  that find nothing," latency percentiles, and a dead-facets callout.

### Changed

- **Resolver result-set cache** — `resolve()` and `resolve_ids()` cache their
  output in the object cache, keyed by `(index version, filter state)`. The
  Indexer bumps `hof_index_version` on every write for O(1) invalidation.
  Benchmarking showed the IDs+counts `/filter` path was ~465ms on 100k products;
  cached repeat hits are sub-millisecond. Kill switch: `hof_resolver_cache_enabled`.

## [0.12.0-alpha] - 2026-05-29

Feature-complete milestone — the full "wow kit" plus the AND-within-facet resolver.

### Added

- **Spin-the-wheel facet** (`spin_the_wheel`) — a gamified single-select picker:
  a cosmetic conic-gradient dial over a real, accessible radiogroup that
  degrades to a plain single-select with JS off.
- **Saved-bin facet** (`saved_bin`) — a drag-and-drop / click comparison bin.
  Items are pinned to a per-site `localStorage` bin (via the new
  `[hof_bin_button]` shortcode or any `data-hof-bin-add` element) and filtered
  to with a "show only saved" toggle, backed by the reserved `_bin_ids`
  resolver key.
- **Intersection matrix facet** (`matrix`) — the Venn/UpSet matrix returns on
  real AND-within-facet semantics, paired with an explicit selected-state dot,
  per-row count bars, and the active-filters chip strip.
- **AND-within-facet resolver mode** — `settings.match = 'all'` makes a facet
  require objects to carry _every_ selected value (one single-value `INTERSECT`
  leg per value), exposed as an any/all control on multi-value facets.
- **Multisite support** — network-aware activation, new-site table seeding
  (`wp_initialize_site`), the `plugins_loaded` schema auto-heal, and per-site
  opt-in uninstall. Validated on a live `WP_ALLOW_MULTISITE` network.

## [0.11.0-alpha] - 2026-05-29

Custom-field source line — ACF, Meta Box, and Pods.

### Added

- **ACF, Meta Box, and Pods** suggestion providers — one-click facet configs
  from registered custom fields, gated so only in-use fields are offered.
- **Indexer resolve mechanism** — ID→label resolution for `post` / `user` /
  `term` references, serialized-array and comma-separated-ID adapters, and ACF
  `date_picker` (`Ymd`) → epoch normalization.
- **Divi bridge** — query helper plus a native module for placement.
- **Action Scheduler-backed background reindex**, with a `wp_cron` fallback.

## [0.10.0-alpha] - 2026-05-26

- Third page-builder bridge: **Breakdance** (Array Query recipe).

## [0.9.0-alpha] - 2026-05-26

- Second page-builder bridge: **Bricks** (query binding by CSS class).

## [0.8.0-alpha] - 2026-05-24

- Polish pass: theming foundation (CSS variable tokens), admin clarity, and a
  numbered **pagination** facet.

## [0.7.0-alpha] - 2026-05-24

- First page-builder bridge: **Elementor** (Query ID binding).

## [0.6.1-alpha] - 2026-05-24

- Test harness and CI hygiene.

## [0.6.0-alpha] - 2026-05-21

- Customer-ready foundation.

## [0.5.0-alpha] - 2026-05-21

- Premium licensing scaffold.

## [0.4.0-alpha] - 2026-05-21

- Admin SPA expansion ("admin grows up").

## [0.3.0-alpha] - 2026-05-21

- Visual DNA v3 — palette matching.

## [0.2.0-alpha] - 2026-05-21

- Visual DNA lands — color-extraction-driven filtering.

## [0.1.0-alpha] - 2026-05-21

- First public alpha.

[Unreleased]: https://github.com/Shepdesign/hooked-on-facets/compare/v2.0.0...HEAD
[2.0.0]: https://github.com/Shepdesign/hooked-on-facets/releases/tag/v2.0.0
[1.5.0]: https://github.com/Shepdesign/hooked-on-facets/releases/tag/v1.5.0
[1.4.0]: https://github.com/Shepdesign/hooked-on-facets/releases/tag/v1.4.0
[1.3.0]: https://github.com/Shepdesign/hooked-on-facets/releases/tag/v1.3.0
[1.2.1]: https://github.com/Shepdesign/hooked-on-facets/releases/tag/v1.2.1
[1.2.0]: https://github.com/Shepdesign/hooked-on-facets/releases/tag/v1.2.0
[1.1.1]: https://github.com/Shepdesign/hooked-on-facets/releases/tag/v1.1.1
[1.1.0]: https://github.com/Shepdesign/hooked-on-facets/releases/tag/v1.1.0
[1.0.1]: https://github.com/Shepdesign/hooked-on-facets/releases/tag/v1.0.1
[1.0.0]: https://github.com/Shepdesign/hooked-on-facets/releases/tag/v1.0.0
[0.13.1-alpha]: https://github.com/Shepdesign/hooked-on-facets/releases/tag/v0.13.1-alpha
[0.13.0-alpha]: https://github.com/Shepdesign/hooked-on-facets/releases/tag/v0.13.0-alpha
[0.12.0-alpha]: https://github.com/Shepdesign/hooked-on-facets/releases/tag/v0.12.0-alpha
[0.11.0-alpha]: https://github.com/Shepdesign/hooked-on-facets/releases/tag/v0.11.0-alpha
[0.10.0-alpha]: https://github.com/Shepdesign/hooked-on-facets/releases/tag/v0.10.0-alpha
[0.9.0-alpha]: https://github.com/Shepdesign/hooked-on-facets/releases/tag/v0.9.0-alpha
[0.8.0-alpha]: https://github.com/Shepdesign/hooked-on-facets/releases/tag/v0.8.0-alpha
[0.7.0-alpha]: https://github.com/Shepdesign/hooked-on-facets/releases/tag/v0.7.0-alpha
[0.6.1-alpha]: https://github.com/Shepdesign/hooked-on-facets/releases/tag/v0.6.1-alpha
[0.6.0-alpha]: https://github.com/Shepdesign/hooked-on-facets/releases/tag/v0.6.0-alpha
[0.5.0-alpha]: https://github.com/Shepdesign/hooked-on-facets/releases/tag/v0.5.0-alpha
[0.4.0-alpha]: https://github.com/Shepdesign/hooked-on-facets/releases/tag/v0.4.0-alpha
[0.3.0-alpha]: https://github.com/Shepdesign/hooked-on-facets/releases/tag/v0.3.0-alpha
[0.2.0-alpha]: https://github.com/Shepdesign/hooked-on-facets/releases/tag/v0.2.0-alpha
[0.1.0-alpha]: https://github.com/Shepdesign/hooked-on-facets/releases/tag/v0.1.0-alpha
