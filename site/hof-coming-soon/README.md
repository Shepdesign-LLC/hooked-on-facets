# hooked on facets — coming soon

A throwaway WordPress plugin for `hookedonfacets.com` while the real site is built.

- `/` shows one bento-style homepage with a beta sign-up form.
- `/privacy/` (or `/privacy-policy/`) shows the privacy policy.
- `/buy/` (or `/pro/`) sends buyers to the Pro checkout on Creem, once it's set (see Selling Pro).
- Every other inner URL redirects to `/`.
- Logged-in administrators see the normal site, so you can build behind it.
- Deactivate the plugin to go live. Nothing else to undo.
- The page sends `noindex`, so search engines skip the stand-in.

## Setup

If the site already runs the **Bento SDK** plugin with its site key, publishable key and secret key
saved, there is nothing to configure: the plugin reads those settings. To override them, or on a
site without the Bento SDK, add to `wp-config.php`:

```php
define( 'HOF_SOON_BENTO_SITE_UUID',       '...' );
define( 'HOF_SOON_BENTO_PUBLISHABLE_KEY', '...' );
define( 'HOF_SOON_BENTO_SECRET_KEY',      '...' );
define( 'HOF_SOON_BENTO_TAGS',            'hof-beta' ); // optional
```

The form asks for an email and an optional first name. Sign-ups post to
`POST /wp-json/hof-soon/v1/subscribe`, and the server forwards them to Bento's
`/api/v1/batch/subscribers`. If Bento is unreachable or no credentials are found, the sign-up is held in
the `hof_soon_pending` option and retried hourly. The visitor still sees success, and wp-admin shows
what Bento said.

## The homepage

Hero and sign-up, then a live demo, six "built for WooCommerce" cards, two admin screenshots,
the builders strip and a closing link back to the sign-up.

The **live demo** (`templates/partials/demo.php` and `demo.js`) is a small WooCommerce-style
shop: search, category pills with counts, colour swatches, a price slider and an in-stock
toggle filtering 12 products in the browser. It shows the shop URL hooked on facets would
give each filter state (pretty URLs), and dims values that would leave nothing, like the
plugin's "show values with no results" setting. The page is rendered in full on the server,
so without JavaScript every product still shows.

The catalog is `includes/demo-products.php`. **Product photos** go in
`assets/products/<slug>.jpg` (square, 800 px). A product without its file shows a coloured
placeholder, so photos can be added one at a time. Each product's `photo` field is the search
phrase for it on Pexels. Record every photo's source in `assets/products/CREDITS.md`.

The admin screenshots in `assets/screens/` are cropped from `.wordpress-org/screenshot-1.png`
and `screenshot-2.png`.

## Selling Pro

Add the Creem product's share link to `wp-config.php` (test mode first, then the live one):

```php
define( 'HOF_SOON_PRO_BUY_URL', 'https://...' ); // the product's share link in Creem
define( 'HOF_SOON_PRO_PRICE',   '$49 a year' ); // optional, shown next to the button
```

With the link set, the homepage shows a **Buy Pro** tile above the closing line, and
`/buy/` (or `/pro/`) sends anyone, admins included, straight to Creem's checkout. Creem
shows the license key on its confirmation page and in the receipt, the same key the Pro
add-on activates on **Hooked on Facets → License**. Without the link, the tile is hidden
and `/buy/` redirects home. Only `https` links are accepted.

## Privacy policy

`templates/privacy.php` covers the site, the free plugin and Pro. It is linked from the sign-up form
and the footer, and WordPress' own privacy link (login screen, WooCommerce checkout) points to it until
you set a real Privacy Policy page. Admins see it too, unless a real page already answers `/privacy/`.

Privacy requests go to `privacy@hookedonfacets.com`. Make sure that mailbox exists, or override it:

```php
define( 'HOF_SOON_PRIVACY_EMAIL', 'you@example.com' );
```

When what we collect or who we share it with changes, edit the template and bump `$updated` at its top.

## Check it reaches Bento

```bash
wp hof-soon test you@example.com
```

This prints which credentials are in use (wp-config.php or the Bento SDK plugin), sends one test
subscriber and prints Bento's answer. Then look for it in your Bento people list.
A 401 means a wrong key. A 404 usually means a wrong site UUID.

## Test

```bash
php site/hof-coming-soon/tests/lib-test.php
```

Zip the `hof-coming-soon` folder and upload it via Plugins, Add New.
