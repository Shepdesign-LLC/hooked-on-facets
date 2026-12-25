# Developer Guide

Everything for the people who hook things.

> [!NOTE]
> This page is the index. Detailed reference pages (PHP API, JS API, REST API, hooks) are being filled in.

## what's here

| Page | What |
|---|---|
| [Architecture](Architecture) | The data path, the index and the code layout |
| `PHP API` *(coming)* | Public classes and methods |
| `JavaScript API` *(coming)* | Frontend hooks, signal subscriptions |
| `REST API` *(coming)* | Endpoint reference |
| `Hooks Reference` *(coming)* | All `apply_filters` / `do_action` points |
| `Extending Facet Types` *(coming)* | Build a custom facet type |

## development workflow

### local setup

See [Contributing → quick setup](Contributing#quick-setup).

### running tests

```bash
# PHP unit + integration (PHPUnit)
composer test

# JS / component (Vitest)
npm run test
```

### code style

- **PHP:** WordPress Coding Standards + PSR-12 hybrid via PHPCS
- **JS/TS:** ESLint + Prettier, config in repo
- **Commit format:** Conventional Commits (`feat:`, `fix:`, `chore:`, etc.)

## wp-cli commands

| Command | What it does |
|---|---|
| `wp hof reindex` | Rebuilds the whole index and shows how far it is |
| `wp hof reindex --post=<id>` | Reindexes one item |
| `wp hof status` | Says how many rows and items the index holds, for each facet too, and whether a rebuild is due |
| `wp hof facets` | Lists your saved facets with their source and type |

`status` and `facets` print a table, or JSON with `--format=json`. On a multisite network, `--url=<address>` says which site you mean.

## debugging

HOF honors the standard WordPress debug constants. Set `WP_DEBUG` (and `SCRIPT_DEBUG` for unminified assets) in `wp-config.php` to surface PHP notices and load readable frontend bundles. The **Indexer** admin screen reports index stats (rows, objects, per-facet breakdown), which `wp hof status` also prints from the CLI, with whether a rebuild is due and what stopped the last one.

## filters for lists and indexing

| Filter | Arguments | What it decides |
|---|---|---|
| `hof_filter_loop` | `$follows, $query_vars, $block` | Whether one list on a page follows the filters. See [Page Builders](Page-Builders) |
| `hof_reindex_run_seconds` | `$seconds` (default 10) | How long one background run keeps indexing before it schedules the next. Lower it on a host that stops requests early |

## design tokens

The facets take their colors, corners and type from CSS variables. Change them on the **Styles** admin screen, in PHP with the `hof_public_css_tokens` filter, or in your theme's CSS:

```css
body .hof-facet,
body .hof-results,
body .hof-active-filters {
  --hof-primary: #1F6F54;
  --hof-radius-sm: 2px;
}
```

Set them on these three classes, not on `:root`: the plugin sets its own values there, and those win over anything a facet inherits. The Styles screen lists every variable next to its field.

For CSS of your own, use your theme or **Additional CSS** in WordPress. Every facet has the class `hof-facet`, and one facet has `hof-facet--` with its slug, such as `hof-facet--brand`.

On a dark page, facets that could not be read switch to light text and dark fields by themselves. Colors that can be read stay as they are. To decide it yourself, put `data-hof-theme="light"` or `data-hof-theme="dark"` on an element around the facets, such as `<body>`.

## getting help

- 🐛 [Open an issue](https://github.com/Shepdesign/hooked-on-facets/issues)
- 💬 Discussions (coming soon)
- 🤝 [Contributing guide](Contributing)
