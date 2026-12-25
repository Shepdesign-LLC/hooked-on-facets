<?php
/**
 * @package HookedOnFacets\Tests\Integrations
 */

declare(strict_types=1);

namespace HookedOnFacets\Tests\Integrations;

use Automattic\WooCommerce\Utilities\FeaturesUtil;
use Brain\Monkey;
use Brain\Monkey\Actions;
use Brain\Monkey\Functions;
use HookedOnFacets\Contracts\Bootable;
use HookedOnFacets\Integrations\WooCommerce;
use HookedOnFacets\Tests\Support\FakePrepare;
use Mockery\Adapter\Phpunit\MockeryPHPUnitIntegration;
use PHPUnit\Framework\TestCase;

require_once dirname( __DIR__, 2 ) . '/stubs/FeaturesUtil.php';

final class WooCommerceTest extends TestCase {
    use MockeryPHPUnitIntegration;

    protected function setUp(): void {
        parent::setUp();
        Monkey\setUp();
        FeaturesUtil::reset();
    }

    protected function tearDown(): void {
        unset( $GLOBALS['wpdb'] );
        FeaturesUtil::reset();
        Monkey\tearDown();
        parent::tearDown();
    }

    // ── boot wiring ───────────────────────────────────────────────────────

    public function test_is_bootable_and_hooks_before_woocommerce_init(): void {
        $wc = new WooCommerce();
        self::assertInstanceOf( Bootable::class, $wc );

        Actions\expectAdded( 'before_woocommerce_init' )
            ->once()
            ->with( [ $wc, 'declare_feature_compatibility' ] );

        $wc->register_hooks();
    }

    // ── feature compatibility ─────────────────────────────────────────────

    public function test_declares_hpos_and_cart_checkout_blocks_as_compatible(): void {
        ( new WooCommerce() )->declare_feature_compatibility();

        $features = array_column( FeaturesUtil::$declared, 'feature' );
        sort( $features );
        self::assertSame( [ 'cart_checkout_blocks', 'custom_order_tables' ], $features );

        foreach ( FeaturesUtil::$declared as $d ) {
            self::assertTrue( $d['positive'], "{$d['feature']} must be declared positively compatible" );
            self::assertSame( HOF_PLUGIN_FILE, $d['file'] );
        }
    }

    // ── suggestions ───────────────────────────────────────────────────────

    public function test_a_source_that_has_a_facet_is_not_suggested_under_another_name(): void {
        $this->store( [ 'pa_color' => 'Color', 'pa_brand' => 'Brand' ], [ '_price', '_stock_status' ] );

        $existing = [
            [ 'name' => 'shop-color', 'kind' => 'taxonomy', 'source' => 'pa_color' ],
            [ 'name' => 'shop-price', 'kind' => 'meta', 'source' => '_price' ],
        ];

        self::assertSame( [ 'brand', 'in_stock' ], array_column( ( new WooCommerce() )->suggest( $existing ), 'name' ) );
    }

    public function test_every_suggestion_has_a_slug_of_its_own(): void {
        $this->store(
            [ 'product_cat' => 'Category', 'pa_material' => 'Material', 'pa_price' => 'Price', 'pa_цвет' => 'Цвет', 'pa_размер-2' => 'Размер 2', 'pa_вес-2' => 'Вес 2' ],
            [ '_price' ]
        );

        $names = array_column( ( new WooCommerce() )->suggest(), 'name', 'source' );

        self::assertSame( [
            'product_cat' => 'category',
            'pa_material' => 'material',
            'pa_price'    => 'attribute-price',
            'pa_цвет'     => 'attribute-4',
            'pa_размер-2' => 'attribute-5',
            'pa_вес-2'    => 'attribute-6',
            '_price'      => 'price',
        ], $names );
    }

    public function test_woocommerces_own_brands_are_suggested_next_to_a_brand_attribute(): void {
        $this->store( [ 'product_brand' => 'Brands', 'pa_brand' => 'Brand', 'pa_product_brand' => 'Product brand' ] );
        $wc = new WooCommerce();

        $suggested = $wc->suggest();
        self::assertEqualsCanonicalizing(
            [ 'product_brand' => 'product_brand', 'pa_brand' => 'brand', 'pa_product_brand' => 'attribute-product_brand' ],
            array_column( $suggested, 'name', 'source' )
        );
        $brand = $suggested[ array_search( 'product_brand', array_column( $suggested, 'source' ), true ) ];
        self::assertSame( [ 'Brand', 'taxonomy', 'dropdown', 'product' ], [ $brand['label'], $brand['kind'], $brand['display'], $brand['post_type'] ] );

        // A facet for the attribute, which is called brand as well, doesn't stand in for it.
        self::assertContains( 'product_brand', array_column( $wc->suggest( [ [ 'name' => 'brand', 'kind' => 'taxonomy', 'source' => 'pa_brand' ] ] ), 'source' ) );
        self::assertNotContains( 'product_brand', array_column( $wc->suggest( [ $brand ] ), 'source' ) );
    }

    public function test_brands_nobody_uses_are_not(): void {
        $this->store( [ 'product_brand' => 'Brands', 'pa_brand' => 'Brand' ] );
        Functions\when( 'wp_count_terms' )->alias( static fn( $args ) => $args['taxonomy'] === 'product_brand' ? 0 : 3 );

        self::assertSame( [ 'pa_brand' ], array_column( ( new WooCommerce() )->suggest(), 'source' ) );
    }

    public function test_an_attributes_label_is_the_one_woocommerce_shows(): void {
        $this->store( [ 'pa_color' => 'Farbe', 'pa_screen-size' => 'Screen size (inches)' ] );

        self::assertSame(
            [ 'Farbe', 'Screen size (inches)' ],
            array_column( ( new WooCommerce() )->suggest(), 'label' )
        );
    }

    public function test_an_attribute_whose_terms_have_swatches_is_suggested_as_swatches(): void {
        $this->store( [ 'pa_color' => 'Color', 'pa_fabric' => 'Fabric', 'pa_finish' => 'Finish', 'pa_size' => 'Size' ], [], [
            [ 'pa_color', '_hof_swatch_color', 'navy' ],
            [ 'pa_fabric', '_hof_swatch_image', '42' ],
            [ 'pa_size', '_hof_swatch_color', '' ],
            // An old key that nothing else reads.
            [ 'pa_finish', 'swatch_color', '#0f766e' ],
        ] );

        self::assertSame(
            [ 'pa_color' => 'swatch', 'pa_size' => 'radio', 'pa_fabric' => 'swatch', 'pa_finish' => 'checkbox' ],
            array_column( ( new WooCommerce() )->suggest(), 'display', 'source' )
        );
    }

    public function test_the_stock_toggle_says_it_matches_what_is_in_stock_now(): void {
        $this->store( [], [ '_stock_status' ] );

        [ $toggle ] = ( new WooCommerce() )->suggest();

        // Backorder products are sold but not in stock, and this leaves them out.
        self::assertSame( 'In stock now', $toggle['label'] );
        self::assertSame( 'In stock now', $toggle['settings']['on_label'] );
        self::assertSame( 'instock', $toggle['settings']['true_value'] );
        self::assertSame( 'product', $toggle['post_type'] );
    }

    public function test_the_featured_toggle_follows_the_star_not_the_field_woocommerce_gave_up(): void {
        $this->store( [], [ '_featured' ] );
        self::assertSame( [], ( new WooCommerce() )->suggest(), 'The old field alone says nothing about today.' );

        $this->store( [], [], [], 2 );
        [ $toggle ] = ( new WooCommerce() )->suggest();
        self::assertSame( [ 'taxonomy', 'product_visibility', 'toggle' ], [ $toggle['kind'], $toggle['source'], $toggle['display'] ] );
        self::assertSame( 'featured', $toggle['settings']['true_value'] );

        self::assertSame( [], ( new WooCommerce() )->suggest( [ $toggle ] ), 'Once added, it is not offered again.' );
    }

    // ── helpers ───────────────────────────────────────────────────────────

    /**
     * A store with these product taxonomies (all with terms in use), product
     * meta keys and term meta.
     *
     * @param array<string, string>                          $taxonomies taxonomy => label
     * @param string[]                                       $meta_keys
     * @param array<int, array{0: string, 1: string, 2: string}> $term_meta [ taxonomy, key, value ]
     * @param int                                            $featured  how many products have the star
     */
    private function store( array $taxonomies, array $meta_keys = [], array $term_meta = [], int $featured = 0 ): void {
        $names = array_keys( $taxonomies );
        Functions\when( 'get_term_by' )->alias( static function ( string $field, string $slug, string $taxonomy ) use ( $featured ) {
            $star = new \WP_Term();
            $star->count = $featured;
            return [ $field, $slug, $taxonomy ] === [ 'slug', 'featured', 'product_visibility' ] ? $star : false;
        } );
        Functions\when( 'sanitize_key' )->alias( static fn( $s ) => preg_replace( '/[^a-z0-9_\-]/', '', strtolower( (string) $s ) ) );
        Functions\when( 'get_object_taxonomies' )->justReturn( $names );
        Functions\when( 'taxonomy_exists' )->alias( static fn( $tax ) => isset( $taxonomies[ $tax ] ) );
        Functions\when( 'wp_count_terms' )->justReturn( 3 );
        Functions\when( 'wc_attribute_label' )->alias( static fn( $tax ) => $taxonomies[ $tax ] ?? $tax );
        Functions\when( 'wc_attribute_taxonomy_id_by_name' )->alias( static fn( $tax ) => 1 + (int) array_search( $tax, $names, true ) );

        $GLOBALS['wpdb'] = new class( $meta_keys, $term_meta ) {
            public string $postmeta      = 'wp_postmeta';
            public string $termmeta      = 'wp_termmeta';
            public string $term_taxonomy = 'wp_term_taxonomy';
            public function __construct( private array $meta_keys, private array $term_meta ) {}
            public function prepare( string $sql, ...$args ): string {
                return FakePrepare::sql( $sql, $args );
            }
            /** Taxonomies with a term that meets the conditions in the SQL. */
            public function get_col( string $sql ): array {
                $filled = str_contains( $sql, "meta_value <> ''" );
                $hits   = array_filter( $this->term_meta, static fn( array $row ): bool => str_contains( $sql, "'{$row[1]}'" ) && ( $row[2] !== '' || ! $filled ) );
                return array_values( array_unique( array_column( $hits, 0 ) ) );
            }
            public function get_var( string $sql ): ?string {
                foreach ( $this->meta_keys as $key ) {
                    if ( str_contains( $sql, "'{$key}'" ) ) {
                        return '1';
                    }
                }
                return null;
            }
        };
    }
}
