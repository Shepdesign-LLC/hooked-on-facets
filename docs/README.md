# Hooked on Facets — Documentation

Ultra-modern faceted search and filtering for WordPress + WooCommerce, by
[Shepdesign, LLC](https://shepdesign.com). Sub-50ms filter queries on 100k+ product
catalogs, with a no-code facet builder. What that means in numbers, and where it takes
longer, is in the [measured baseline](Architecture#measured-baseline).

These docs live in the repository, so they travel with each release and are
reviewed in pull requests. The [wiki](https://github.com/Shepdesign-LLC/hooked-on-facets/wiki)
is made from them, and the links from page to page work there.

## Contents

- **[Getting Started](Getting-Started)**: install, index, and place your first facet.
- **[Facet Types](Facet-Types)**: the 16 facet types and when to use each.
- **[Page Builders](Page-Builders)**: Gutenberg, Elementor, Bricks, Breakdance, Divi.
- **[Architecture](Architecture)**: how the index and resolver deliver the speed.
- **[Licensing & Updates](Licensing-And-Updates)**: license keys, activation, auto-updates.
- **[Set up Pro in Creem](creem-setup.md)** — step-by-step store, license server and release setup (internal).
- **[Launch Checklist](launch-checklist.md)** — commercial readiness runway (internal).

## Requirements

- WordPress 6.4+
- PHP 8.2+
- MySQL 8.0.31+ (the resolver uses the `INTERSECT` operator)

## Links

- Product site: <https://hookedonfacets.com>
- Changelog: [CHANGELOG.md](Changelog)
- Roadmap & status: [plan.md](https://github.com/Shepdesign-LLC/hooked-on-facets/blob/main/plan.md)
