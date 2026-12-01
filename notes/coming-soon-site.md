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

⚠️ A failed Bento call never shows to the visitor. The sign-up goes into the
`hof_soon_pending` option and retries hourly, and the error shows in a wp-admin notice.
Check there, or run the test command, before assuming sign-ups arrive.

⚠️ Delivery to a real Bento account had not been tested when this page was written.

Tests: `php site/hof-coming-soon/tests/lib-test.php` covers the pure helpers in
`includes/lib.php`.
