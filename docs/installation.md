# Installation

HOF 1.0.0 is shipped and feature-complete. Pick whichever install path fits how you work.

## install paths

### 1. zip upload

1. Download `hooked-on-facets.zip` from the [Releases page](https://github.com/Shepdesign/hooked-on-facets/releases).
2. WordPress admin → **Plugins** → **Add New** → **Upload Plugin**
3. Upload, activate, done.

### 2. composer (recommended for dev shops)

```bash
composer require shepdesign/hooked-on-facets
```

### 3. git (for contributors)

```bash
cd wp-content/plugins
git clone https://github.com/Shepdesign/hooked-on-facets.git
cd hooked-on-facets
composer install
npm install
npm run build
```

## activation

After activation, HOF will:

1. Create its custom index tables
2. Add a top-level **HOF** menu in the admin
3. Run a first-time indexer (this can take a few minutes on large catalogs)

> [!TIP]
> If you're on a host with low PHP timeouts and a huge catalog, the indexer is queued and chunked. You don't have to babysit it.

## uninstalling

Deleting the plugin keeps your facets, settings and index, so reinstalling picks up where you left off. To remove everything instead, do one of these before you delete it:

- Add `define( 'HOF_DELETE_DATA', true );` to `wp-config.php`.
- Run `wp option update hof_uninstall_remove_data 1`.

Then **Plugins** → **Deactivate** → **Delete** drops the index table, every setting, and the colors and images on swatch terms. On a multisite network this happens for each site that asked for it, or for all of them with the constant.
