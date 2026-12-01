<?php
/**
 * The live demo: a small WooCommerce-style shop with hooked on facets filters.
 * Rendered in full on the server; partials/demo.js filters it in the browser.
 * Expects $assets_url and $assets_dir.
 */
defined( 'ABSPATH' ) || exit;

$demo     = require dirname( __DIR__, 2 ) . '/includes/demo-products.php';
$products = $demo['products'];
$colors   = $demo['colors'];

$count_by = static function ( string $key ) use ( $products ): array {
	$out = array();
	foreach ( $products as $p ) {
		$out[ $p[ $key ] ] = ( $out[ $p[ $key ] ] ?? 0 ) + 1;
	}
	return $out;
};
$cat_counts   = $count_by( 'cat' );
$color_counts = $count_by( 'color' );
$prices       = array_map( static fn( $p ) => $p['sale'] ?? $p['price'], $products );
$price_max    = (int) ( ceil( max( $prices ) / 10 ) * 10 );
$money        = static fn( int $n ): string => '$' . number_format( $n );
?>
    <section class="tile demo wide" id="demo" aria-labelledby="demo-title">
      <p class="eyebrow">Live demo</p>
      <h2 class="sec" id="demo-title">Filter a WooCommerce shop, right here</h2>
      <p class="lede">These are the filters hooked on facets adds to a WooCommerce shop. Pick a category, a colour or a price: counts, results and the shop URL update as you go.</p>

      <div class="shop">
        <div class="facets" role="group" aria-label="Filters">
          <div class="facet">
            <label class="facet-label" for="demo-q">Search</label>
            <input id="demo-q" class="in" type="search" placeholder="Try “wool” or “boot”" autocomplete="off">
          </div>

          <fieldset class="facet">
            <legend class="facet-label">Category</legend>
            <div class="btns" data-facet="cat">
<?php foreach ( $cat_counts as $cat => $n ) : ?>
              <button type="button" class="fbtn" data-value="<?php echo esc_attr( $cat ); ?>" aria-pressed="false"><?php echo esc_html( ucfirst( $cat ) ); ?> <span class="n"><?php echo (int) $n; ?></span></button>
<?php endforeach; ?>
            </div>
          </fieldset>

          <fieldset class="facet">
            <legend class="facet-label">Colour</legend>
            <div class="swatches" data-facet="color">
<?php foreach ( $colors as $slug => [ $label, $hex ] ) : ?>
              <button type="button" class="sw" data-value="<?php echo esc_attr( $slug ); ?>" data-label="<?php echo esc_attr( $label ); ?>" aria-pressed="false" aria-label="<?php echo esc_attr( $label . ', ' . ( $color_counts[ $slug ] ?? 0 ) . ' products' ); ?>" title="<?php echo esc_attr( $label ); ?>" style="--c:<?php echo esc_attr( $hex ); ?>"></button>
<?php endforeach; ?>
            </div>
          </fieldset>

          <div class="facet">
            <label class="facet-label" for="demo-price">Price</label>
            <input id="demo-price" type="range" min="30" max="<?php echo (int) $price_max; ?>" step="10" value="<?php echo (int) $price_max; ?>">
            <output for="demo-price" class="range-out">Up to <?php echo esc_html( $money( $price_max ) ); ?></output>
          </div>

          <div class="facet">
            <label class="toggle"><input id="demo-stock" type="checkbox"> <span>In stock only</span></label>
          </div>
        </div>

        <div class="results">
          <div class="bar">
            <p class="count" aria-live="polite"><?php echo count( $products ); ?> of <?php echo count( $products ); ?> products</p>
            <label class="sort"><span class="vh">Sort by</span>
              <select id="demo-sort">
                <option value="featured">Featured</option>
                <option value="price-asc">Price: low to high</option>
                <option value="price-desc">Price: high to low</option>
              </select>
            </label>
          </div>
          <p class="url" title="The shop URL hooked on facets would give this filter, with pretty URLs on"><span class="host">yourstore.com</span><code id="demo-url">/shop/</code></p>
          <div class="chips" hidden></div>

          <ul class="cards">
<?php foreach ( $products as $i => $p ) :
	$price = $p['sale'] ?? $p['price'];
	$photo = 'products/' . $p['slug'] . '.jpg';
	?>
            <li class="card" data-name="<?php echo esc_attr( strtolower( $p['name'] . ' ' . $p['material'] . ' ' . $p['color'] . ' ' . $p['cat'] ) ); ?>" data-cat="<?php echo esc_attr( $p['cat'] ); ?>" data-color="<?php echo esc_attr( $p['color'] ); ?>" data-price="<?php echo (int) $price; ?>" data-stock="<?php echo $p['stock'] ? '1' : '0'; ?>" data-order="<?php echo (int) $i; ?>">
<?php if ( is_readable( $assets_dir . $photo ) ) : ?>
              <img src="<?php echo esc_url( $assets_url . $photo ); ?>" alt="<?php echo esc_attr( $p['name'] ); ?>" width="400" height="400" loading="lazy" decoding="async">
<?php else : ?>
              <div class="ph" style="--c:<?php echo esc_attr( $colors[ $p['color'] ][1] ); ?>" data-label="<?php echo esc_attr( $p['cat'] ); ?>" aria-hidden="true"></div>
<?php endif; ?>
<?php if ( null !== $p['sale'] ) : ?>
              <span class="badge sale">Sale</span>
<?php elseif ( ! $p['stock'] ) : ?>
              <span class="badge out">Sold out</span>
<?php endif; ?>
              <div class="card-body">
                <h3><?php echo esc_html( $p['name'] ); ?></h3>
                <p class="meta"><?php echo esc_html( $p['cat'] . ' · ' . $p['material'] . ' · ' . strtolower( $colors[ $p['color'] ][0] ) ); ?></p>
                <p class="price">
<?php if ( null !== $p['sale'] ) : ?>
                  <s><?php echo esc_html( $money( $p['price'] ) ); ?></s> <ins><?php echo esc_html( $money( $p['sale'] ) ); ?></ins>
<?php else : ?>
                  <?php echo esc_html( $money( $p['price'] ) ); ?>
<?php endif; ?>
                </p>
              </div>
            </li>
<?php endforeach; ?>
          </ul>
          <p class="empty" hidden>Nothing matches those filters. <button type="button" class="linkbtn" data-clear>Clear all filters</button></p>
        </div>
      </div>
      <p class="note">This demo filters 12 products in your browser. On a real store the same filters query the hooked on facets index on your server, which is how 100k-product catalogs stay fast.</p>
    </section>
