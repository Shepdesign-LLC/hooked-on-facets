# Design tokens

**Sources:** `src/Design/DesignTokens.php`, `src/Design/brand-tokens.json`,
`src/Frontend/AssetLoader.php`, `public/src/styles/facets.css`,
`admin/src/components/DesignTokens.jsx`
**Checked at:** `49ad5e9`

There are three layers:

1. `facets.css` declares the `--hof-*` variables on `.hof-facet, .hof-results`.
2. `AssetLoader` prints an inline block: `DesignTokens::defaults()` merged with the
   saved overrides from the `hof_tokens` option, then the `hof_public_css_tokens`
   filter. It wins over the stylesheet.
3. Custom CSS from the Design tokens screen prints after the tokens.

`brand-tokens.json` is the single source for brand values: "Reset to brand" in the
admin and the colour defaults in `defaults()` both read it (#73).

⚠️ A token change in the admin reaches the front end with no rebuild, because it's
printed inline. Editing `facets.css` defaults alone changes nothing that the inline block
also sets.

⚠️ Tokens are scoped to `.hof-facet, .hof-results`, not `:root`. An override on `:root`
never reaches a facet.
