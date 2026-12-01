<?php
/**
 * The catalog behind the homepage's live demo: a small WooCommerce-style shop.
 *
 * A product's photo is assets/products/<slug>.jpg (square, 800 px). Until that
 * file exists the card shows a coloured placeholder instead. `photo` is the
 * phrase the photo was, or will be, found with on Pexels; credits go in
 * assets/products/CREDITS.md.
 */

defined( 'ABSPATH' ) || exit;

return array(
	'colors'   => array(
		'forest'   => array( 'Forest', '#2E5A3E' ),
		'rust'     => array( 'Rust', '#A0482A' ),
		'olive'    => array( 'Olive', '#6B6B35' ),
		'sand'     => array( 'Sand', '#CDBB98' ),
		'charcoal' => array( 'Charcoal', '#2E2E33' ),
		'navy'     => array( 'Navy', '#2C3A5A' ),
		'chalk'    => array( 'Chalk', '#E8E4DA' ),
	),
	'products' => array(
		array( 'slug' => 'field-messenger', 'name' => 'Field messenger', 'cat' => 'bags', 'material' => 'canvas', 'color' => 'forest', 'price' => 128, 'sale' => null, 'stock' => true, 'photo' => 'green canvas messenger bag' ),
		array( 'slug' => 'saddle-crossbody', 'name' => 'Saddle crossbody', 'cat' => 'bags', 'material' => 'leather', 'color' => 'rust', 'price' => 118, 'sale' => null, 'stock' => true, 'photo' => 'brown leather crossbody bag' ),
		array( 'slug' => 'weekender-duffle', 'name' => 'Weekender duffle', 'cat' => 'bags', 'material' => 'canvas', 'color' => 'olive', 'price' => 178, 'sale' => 139, 'stock' => true, 'photo' => 'olive canvas duffle bag' ),
		array( 'slug' => 'trail-boot', 'name' => 'Trail boot', 'cat' => 'boots', 'material' => 'leather', 'color' => 'rust', 'price' => 189, 'sale' => null, 'stock' => false, 'photo' => 'brown leather hiking boots' ),
		array( 'slug' => 'chelsea-boot', 'name' => 'Suede chelsea boot', 'cat' => 'boots', 'material' => 'suede', 'color' => 'sand', 'price' => 164, 'sale' => null, 'stock' => true, 'photo' => 'tan suede chelsea boots' ),
		array( 'slug' => 'fisherman-sweater', 'name' => 'Fisherman sweater', 'cat' => 'knitwear', 'material' => 'wool', 'color' => 'chalk', 'price' => 96, 'sale' => null, 'stock' => true, 'photo' => 'cream cable knit sweater' ),
		array( 'slug' => 'merino-crew', 'name' => 'Merino crew', 'cat' => 'knitwear', 'material' => 'wool', 'color' => 'charcoal', 'price' => 112, 'sale' => 89, 'stock' => true, 'photo' => 'charcoal wool sweater folded' ),
		array( 'slug' => 'rib-beanie', 'name' => 'Rib knit beanie', 'cat' => 'hats', 'material' => 'wool', 'color' => 'forest', 'price' => 32, 'sale' => null, 'stock' => true, 'photo' => 'green knit beanie' ),
		array( 'slug' => 'wide-brim-hat', 'name' => 'Wide-brim field hat', 'cat' => 'hats', 'material' => 'canvas', 'color' => 'sand', 'price' => 58, 'sale' => 44, 'stock' => true, 'photo' => 'wide brim hat' ),
		array( 'slug' => 'waxed-jacket', 'name' => 'Waxed field jacket', 'cat' => 'jackets', 'material' => 'waxed cotton', 'color' => 'olive', 'price' => 248, 'sale' => null, 'stock' => true, 'photo' => 'olive waxed jacket' ),
		array( 'slug' => 'rain-shell', 'name' => 'Packable rain shell', 'cat' => 'jackets', 'material' => 'nylon', 'color' => 'navy', 'price' => 168, 'sale' => null, 'stock' => false, 'photo' => 'navy rain jacket' ),
		array( 'slug' => 'court-sneaker', 'name' => 'Canvas court sneaker', 'cat' => 'sneakers', 'material' => 'canvas', 'color' => 'chalk', 'price' => 84, 'sale' => null, 'stock' => true, 'photo' => 'white canvas sneakers' ),
	),
);
