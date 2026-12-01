# Coming-soon site

**Sources:** `site/hof-coming-soon/`
**Checked at:** `49ad5e9`

A throwaway plugin for hookedonfacets.com while the real site is built. It is not part
of hooked on facets: `/site` is `export-ignore`d, so it never ships in the release zip.
Its own `README.md` covers setup.

- `/` shows the bento-layout homepage with the beta sign-up. `/privacy/` and
  `/privacy-policy/` show the privacy policy. Everything else redirects to `/`.
  Logged-in admins see the real site.
- Sign-ups post to `/wp-json/hof-soon/v1/subscribe`, and the server sends them to
  Bento's `/api/v1/batch/subscribers`.
- Credentials come from the `HOF_SOON_BENTO_*` constants in `wp-config.php`, or else
  the Bento SDK plugin's saved `bento_settings` option.
- `wp hof-soon test you@example.com` sends one test subscriber and prints Bento's
  answer.
- The homepage has a live demo shop (`templates/partials/demo.php`, `demo.js`, catalog in
  `includes/demo-products.php`). Product photos are `assets/products/<slug>.jpg`; a missing
  one falls back to a placeholder.

⚠️ A failed Bento call never shows to the visitor. The sign-up goes into the
`hof_soon_pending` option and retries hourly, and the error shows in a wp-admin notice.
Check there, or run the test command, before assuming sign-ups arrive.

⚠️ Delivery to a real Bento account had not been tested when this page was written.

⚠️ The demo's URL strip must follow the real pretty-URL rules in `docs/pretty-urls.md`:
facets in configured order, values sorted by slug, repeated keys for multi-value, price and
search in the query tail. The stock facet's name is `in_stock`, not `in-stock`.

⚠️ The admin screenshots in `.wordpress-org/` 3 and 4 show a facet layout bug (each checkbox
on its own line above its label), so the homepage uses only 1 and 2.

Tests: `php site/hof-coming-soon/tests/lib-test.php` covers the pure helpers in
`includes/lib.php`. The page itself can be rendered without WordPress by stubbing
`esc_url`, `esc_attr` and `esc_html` and requiring `templates/page.php`.
