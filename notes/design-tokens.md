# Design tokens

**Sources:** `src/Design/DesignTokens.php`, `src/Design/CssValue.php`, `src/Design/CustomCssMove.php`,
`src/Design/brand-tokens.json`, `src/Frontend/AssetLoader.php`, `src/Frontend/BlockRegistrar.php`,
`public/src/styles/facets.css`, `public/src/on-dark.js`, `admin/src/components/DesignTokens.jsx`,
`admin/src/lib/tokens.js`, `admin/src/styles/tokens.css`, `admin/src/styles/admin.css`
**Checked at:** `edcec80` plus the changes under `[Unreleased]` in `CHANGELOG.md`

There are three layers:

1. `facets.css` declares the `--hof-*` variables on `.hof-facet, .hof-results`.
2. `AssetLoader` enqueues inline styles (`hof-tokens`): `DesignTokens::defaults()` merged with the
   saved overrides from the `hof_tokens` option, then the `hof_public_css_tokens`
   filter. It wins over the stylesheet.
3. The site's own CSS: its theme, or Additional CSS in WordPress.

2.0.0 had a box for custom CSS on the Styles screen. WordPress.org takes no plugin that
stores CSS someone types, so `CustomCssMove` adds what a site had saved to Additional CSS,
once, and only then takes it out of `hof_tokens`.

⚠️ A block theme prints Additional CSS inside `global-styles`, before `facets.css`. There
the move puts `:root` in front of each selector, or the CSS would lose to rules of the
plugin that are as strong.

`brand-tokens.json` is the single source for brand values: "Reset to brand" in the
admin and the colour defaults in `defaults()` both read it (#73).

The Styles screen keeps no copy of what is saved. `App` holds the saved styles and the
unsaved draft, so opening another screen loses neither.

A color token takes only a color and a size token only a size. The screen asks the browser
(`CSS.supports()`) and says what is wrong at the field, before it sends anything. The server
asks `CssValue`. While it refuses a value, `PUT /tokens` stores nothing: it answers with
`saved: false` and the names in `rejected`. Otherwise it answers with what it stored. A value
is refused as a whole, also when it holds a character that no token value needs, as
`#fff !important` does.

⚠️ `inherit`, `initial` and the like are neither a color nor a size here, although
`CSS.supports()` says yes. In a variable they leave `var()` with nothing, so a background or a
border drawn with it is gone. Only `--hof-text` takes them: text falls back to the color
around it.

2.0.0 stored any word. `DesignTokens::saved()` checks again on the way out, so a hex color
gets its missing `#` and a word that is no color gives way to the default. Tokens the screen
doesn't show (a script can store them) are only checked for characters.

What each token holds and which ones the admin follows (`ADMIN_TOKENS`, `inAdmin`) are
written down twice, in `DesignTokens.php` and in `lib/tokens.js`.

⚠️ A token change in the admin reaches the front end with no rebuild, because it's
printed inline. Editing `facets.css` defaults alone changes nothing that the inline block
also sets.

⚠️ Tokens are scoped to `.hof-facet, .hof-results`, not `:root`. An override on `:root`
never reaches a facet.

On a page that is dark without one of the usual switches, `on-dark.js` measures what is
painted behind each facet and sets `data-hof-on-dark` on those whose texts can't be read.
That turns on the dark block of `facets.css`, which wins over the inline block.
`data-hof-still` is there while it measures: a color that fades still has its old value.

⚠️ The block editor gets the stylesheet (`BlockRegistrar::enqueue_editor_styles()`) but
not layers 2 and 3, so a block preview shows the defaults and not the saved colors.

## The admin's own tokens

`tokens.css` dresses the admin screens. PHP prints the saved `--hof-primary`,
`--hof-on-primary` and `--hof-danger` after it (`DesignTokens::ADMIN_TOKENS`), so every
shade of those is a `color-mix()` of the saved color: `-deep` for hover, `-light`,
`-tint`, and `-text` for words. The logo reads the fixed `--hof-color-*` values instead:
it is never recolored.

⚠️ The plain accents are for borders, dots, icons and fills. As text, coral stays under
4.5:1 even on white (3.87), and green does on its own tint (4.39). Words use
`--hof-primary-text`, `--hof-danger-text` and `--hof-good-text`; fields, boxes and
switches take `--hof-control-border`. `tests/js/admin-contrast.test.js` measures every
pair in `admin.css`, with the brand colors and with a saved green.

⚠️ `--hof-faint` is for small print on a card or on the page. On a tint it drops to 4.38:
use `--hof-muted` there.

⚠️ WordPress styles `input[type="text"]` and `.wp-core-ui select` at (0,1,1), so a rule
for a field starts with `#hof-admin-root`. Set `background-color` on it: the shorthand
erases the arrow WordPress draws on a select.

⚠️ Every screen sits in the size container `view`. Switch a layout with `@container view`,
not `@media`: the WordPress menu and the rail together take up to 396px of the window.

⚠️ Up to 782px wide, fields have 16px text, as WordPress's own do: an iPhone zooms in on a
field with smaller text. A more specific `font-size` on a field undoes it.

⚠️ The app is in English, so its root says `dir="ltr"` and `lang="en"`, and nothing in it is
mirrored on a right-to-left site. WordPress mirrors its own rules around it, so `admin.css`
sets the padding of `#wpcontent` and the arrow of a select itself.
