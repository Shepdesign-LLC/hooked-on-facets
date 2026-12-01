# Local WordPress

**Sources:** `docker-compose.yml`, `bin/seed-products.sh`, `bin/woo-pass-seed.php`,
`docs/design/woocommerce-pass.md`
**Checked at:** `49ad5e9`

On your own machine, `docker compose up -d` gives WordPress on
<http://localhost:8080> (`admin` / `admin`). The wp-cli container installs
WordPress and WooCommerce and activates the plugin. Run `composer install` and
`npm run build` first: the plugin directory is bind-mounted.

`bin/woo-pass-seed.php` builds a small known catalog for the WooCommerce checks in
`docs/design/woocommerce-pass.md`.

⚠️ Run seed scripts with `wp eval-file`, which evaluates the file. A
`declare(strict_types=1)` at the top is a fatal error there.

⚠️ `bin/woo-pass-seed.php` exits 1 without WooCommerce, so a script running it sees the
failure.

## In a Claude Code cloud sandbox

The sandbox has Docker, but the setup differs:

- Start the daemon with `nohup dockerd &`. Wrapping it in `timeout` kills it.
- Docker Hub rate-limits the shared IP (429). The same official images pull from
  `mirror.gcr.io/library/` (`mysql:8.0`, `wordpress:php8.2-apache`,
  `wordpress:cli-php8.2`).
- WordPress.org is unreachable, so WooCommerce can't be installed and the
  `docker-compose.yml` wp-cli step fails. Run WordPress and the plugin with
  `docker run` and test everything that doesn't need WooCommerce.
- Chromium and Playwright are preinstalled
  (`/opt/node-tools/node_modules/playwright`, `/opt/pw-browsers/`).
