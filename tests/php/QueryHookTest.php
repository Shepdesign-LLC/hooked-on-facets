<?php
/**
 * @package HookedOnFacets\Tests
 */

declare(strict_types=1);

namespace HookedOnFacets\Tests;

use Brain\Monkey;
use Brain\Monkey\Actions;
use Brain\Monkey\Filters;
use Brain\Monkey\Functions;
use HookedOnFacets\Facets\Renderer;
use HookedOnFacets\Filter\Resolver;
use HookedOnFacets\Frontend\PageLists;
use HookedOnFacets\Frontend\Shortcodes;
use HookedOnFacets\QueryHook;
use HookedOnFacets\Routing\FilterState;
use HookedOnFacets\Telemetry\Recorder;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * Which lists follow the filters in the address, and that a list with rules of
 * its own is only ever narrowed.
 */
final class QueryHookTest extends TestCase {

    /** @var callable|null The loop_shop_post_in callback QueryHook registers. */
    private $captured_filter = null;

    protected function setUp(): void {
        parent::setUp();
        Monkey\setUp();
        $_GET = [];
        FilterState::reset();
        PageLists::reset();
        $this->captured_filter = null;

        foreach ( [ 'is_admin', 'is_product', 'is_cart', 'is_checkout', 'is_account_page' ] as $page ) {
            Functions\when( $page )->justReturn( false );
        }
        Functions\when( 'get_option' )->alias( static function ( $name, $default = false ) {
            if ( $name === 'hof_facets' ) {
                return [ [ 'name' => 'brand', 'kind' => 'taxonomy', 'source' => 'product_brand', 'display' => 'checkbox' ] ];
            }
            return $default;
        } );
        Functions\when( 'wp_cache_get' )->justReturn( false );
        Functions\when( 'wp_cache_set' )->justReturn( true );
        Functions\when( 'sanitize_text_field' )->alias( static fn( $s ) => trim( (string) $s ) );
        Functions\when( 'sanitize_key' )->alias(
            static fn( $s ) => strtolower( preg_replace( '/[^a-z0-9_-]/i', '', (string) $s ) )
        );
        Functions\when( 'wp_unslash' )->returnArg();
        Functions\when( 'wp_json_encode' )->alias( static fn( $v ) => json_encode( $v ) );

        // The resolver's INTERSECT query — two matching product ids.
        $GLOBALS['wpdb'] = new class() {
            public string $prefix = 'wp_';
            public function prepare( string $sql, ...$args ): string {
                foreach ( $args as $a ) {
                    $replacement = is_scalar( $a ) ? (string) $a : '';
                    $sql         = preg_replace( '/%[sdf]/', "'" . $replacement . "'", $sql, 1 );
                }
                return $sql;
            }
            public function get_col( string $sql ): array {
                return [ 29, 49 ];
            }
        };
    }

    protected function tearDown(): void {
        unset( $GLOBALS['wpdb'], $GLOBALS['wp_query'] );
        $_GET = [];
        FilterState::reset();
        Monkey\tearDown();
        parent::tearDown();
    }

    /** Opt-in query carrying programmatic filters — no $_GET plumbing needed. */
    private function interceptedQuery( bool $main = false ): \WP_Query {
        $query = new \WP_Query();
        $query->is_main = $main;
        $query->set( 'hof_facet_target', true );
        $query->set( 'post_type', 'product' );
        $query->set( 'hof_filters', [ 'brand' => [ 'acme' ] ] );
        return $query;
    }

    /**
     * WC_Query::product_query() overwrites post__in at pre_get_posts@10 with the
     * result of its loop_shop_post_in filter (default []), which made every
     * main-query filter a no-op on live WooCommerce.
     */
    public function test_sets_post_in_and_feeds_loop_shop_post_in(): void {
        Filters\expectAdded( 'loop_shop_post_in' )->once()->whenHappen( function ( $cb ) {
            $this->captured_filter = $cb;
        } );

        $query = $this->interceptedQuery( main: true );
        ( new QueryHook( new Resolver() ) )->on_pre_get_posts( $query );

        self::assertSame( [ 29, 49 ], $query->get( 'post__in' ), 'ids must land on the query directly' );
        self::assertNotNull( $this->captured_filter, 'loop_shop_post_in must be fed for WC-managed queries' );

        // WC calls the filter with [] by default — our ids must come back.
        self::assertSame( [ 29, 49 ], ( $this->captured_filter )( [] ) );
        // Another plugin already narrowed — intersect, never widen.
        self::assertSame( [ 49 ], ( $this->captured_filter )( [ 49, 999 ] ) );
        // Disjoint contribution — the no-results sentinel, not an empty
        // array (empty means "no restriction" to WC).
        self::assertSame( [ 0 ], ( $this->captured_filter )( [ 999 ] ) );
    }

    /** Runs loops through the hook as one page view and returns facet usage. */
    private function usage_after( array $url, \WP_Query ...$loops ): array {
        $_GET     = $url;
        $recorder = new Recorder();
        $hook     = new QueryHook( new Resolver(), $recorder );
        foreach ( $loops as $loop ) {
            $hook->on_pre_get_posts( $loop );
        }
        $saved = [];
        Functions\when( 'update_option' )->alias( static function ( $name, $value ) use ( &$saved ) {
            $saved = $value;
            return true;
        } );
        $recorder->flush();
        return $saved['facets']['usage'] ?? [];
    }

    private function loop( int $page = 0 ): \WP_Query {
        $query = new \WP_Query();
        $query->is_main = false;
        $query->set( 'hof_facet_target', true );
        $query->set( 'post_type', 'product' );
        $query->set( 'paged', $page );
        return $query;
    }

    public function test_a_filtered_page_view_counts_as_one_use_of_each_facet(): void {
        $url = [ 'hof' => [ 'brand' => [ 'acme' ] ] ];

        self::assertSame( [ 'brand' => 1 ], $this->usage_after( $url, $this->loop() ) );
        self::assertSame( [ 'brand' => 1 ], $this->usage_after( $url, $this->loop(), $this->loop() ), 'Two lists on one page are one choice.' );
        self::assertSame( [], $this->usage_after( $url, $this->loop( 2 ) ), 'So is reading on to page 2.' );

        $block = $this->loop();
        $block->set( 'hof_pages', [ 'param' => 'query-21-page', 'page' => 2, 'max' => 0 ] );
        self::assertSame( [], $this->usage_after( $url, $block ), 'Also in a Query Loop, which skips items instead.' );
    }

    public function test_filters_the_site_set_itself_are_not_a_shoppers_choice(): void {
        self::assertSame( [], $this->usage_after( [], $this->interceptedQuery() ) );
    }

    // ── the page's own list ──────────────────────────────────────────────

    /** The main query of a page, after the hook. The filters match 29 and 49. */
    private function page( array $is, array $vars = [], ?\WP_Term $term = null, array $filters = [ 'brand' => [ 'acme' ] ] ): \WP_Query {
        FilterState::reset();
        $_GET = [ 'hof' => $filters ];
        Functions\when( 'get_taxonomy' )->alias( static fn( $t ) => [
            'product_cat' => (object) [ 'object_type' => [ 'product' ] ],
            'post_tag'    => (object) [ 'object_type' => [ 'post' ] ],
            'pa_hidden'   => (object) [ 'object_type' => [ 'dealer' ] ],
        ][ $t ] ?? false );
        Functions\when( 'get_post_types' )->justReturn( [ 'post' => 'post', 'page' => 'page', 'product' => 'product' ] );
        $query                 = new \WP_Query();
        $query->is             = $is;
        $query->query_vars     = $vars;
        $query->queried_object = $term;
        ( new QueryHook( new Resolver() ) )->on_pre_get_posts( $query );
        return $query;
    }

    /** An editor who looks for a product must find those that match no filter too. */
    public function test_lists_in_the_admin_are_left_alone(): void {
        Functions\when( 'is_admin' )->justReturn( true );
        $query = $this->interceptedQuery( main: true );

        ( new QueryHook( new Resolver() ) )->on_pre_get_posts( $query );

        self::assertSame( '', $query->get( 'post__in' ) );
    }

    private function term( string $taxonomy ): \WP_Term {
        return new \WP_Term( [ 'term_id' => 1, 'slug' => 'outdoor', 'taxonomy' => $taxonomy ] );
    }

    public function test_every_page_that_lists_an_indexed_type_is_filtered(): void {
        $pages = [
            'shop'             => $this->page( [ 'archive', 'post_type_archive' ], [ 'post_type' => 'product' ] ),
            // WordPress leaves post_type empty on all of these.
            'product category' => $this->page( [ 'archive', 'tax' ], [], $this->term( 'product_cat' ) ),
            'blog tag'         => $this->page( [ 'archive', 'tag' ], [], $this->term( 'post_tag' ) ),
            'author'           => $this->page( [ 'archive', 'author' ] ),
            'search'           => $this->page( [ 'search' ] ),
            'blog'             => $this->page( [ 'home' ] ),
        ];

        self::assertSame( array_fill_keys( array_keys( $pages ), [ 29, 49 ] ), array_map( static fn( $q ) => $q->get( 'post__in' ), $pages ) );
    }

    public function test_other_pages_are_left_alone(): void {
        self::assertSame( '', $this->page( [ 'page' ] )->get( 'post__in' ), 'A page is not a list.' );
        self::assertSame( '', $this->page( [ 'archive', 'tax' ], [], $this->term( 'pa_hidden' ) )->get( 'post__in' ), 'Nothing of this type is in the index.' );
        self::assertSame( '', $this->page( [ 'archive', 'tax' ] )->get( 'post__in' ), 'A category that does not exist.' );
    }

    /** Facets a site can have. Those of kind "view" have no source. */
    private const FACETS = [
        'brand'   => [ 'name' => 'brand', 'kind' => 'taxonomy', 'source' => 'product_brand', 'display' => 'checkbox' ],
        'topic'   => [ 'name' => 'topic', 'kind' => 'meta', 'source' => 'topic', 'display' => 'checkbox', 'post_type' => 'page' ],
        'section' => [ 'name' => 'section', 'kind' => 'taxonomy', 'source' => 'category', 'display' => 'checkbox', 'post_type' => 'post' ],
        'pages'   => [ 'name' => 'pages', 'kind' => 'view', 'source' => '', 'display' => 'pagination' ],
        'saved'   => [ 'name' => 'saved', 'kind' => 'view', 'source' => '', 'display' => 'saved_bin' ],
        'match'   => [ 'name' => 'match', 'kind' => 'view', 'source' => '', 'display' => 'visual_dna' ],
    ];

    /**
     * The facets of this site.
     *
     * @param array<string, mixed> $more  Something more in the brand facet.
     * @param string[]             $names
     */
    private function facets( array $more = [], array $names = [ 'brand', 'topic', 'pages' ] ): void {
        $facets          = self::FACETS;
        $facets['brand'] = $more + $facets['brand'];
        Functions\when( 'get_option' )->alias( static fn( $name, $default = false ) => $name === 'hof_facets'
            ? array_values( array_intersect_key( $facets, array_flip( $names ) ) )
            : $default );
    }

    /** Homepage set to "Your latest posts", with product facets and a product block in its template. */
    public function test_a_product_filter_leaves_the_blog_alone_and_reaches_the_products_on_it(): void {
        $this->facets( [ 'post_type' => 'product' ] );
        $blog = $this->page( [ 'home' ] );

        self::assertSame( '', $blog->get( 'post__in' ), 'No post has a brand.' );
        self::assertSame( [ 'hof_facet_target' => 'block', 'post_type' => 'product' ], $this->block_loop( [ 'post_type' => 'product' ], [], $blog ) );

        $still = [
            'shop'             => $this->page( [ 'archive', 'post_type_archive' ], [ 'post_type' => 'product' ] ),
            'product category' => $this->page( [ 'archive', 'tax' ], [], $this->term( 'product_cat' ) ),
            'search'           => $this->page( [ 'search' ] ),
            'told to'          => $this->page( [ 'home' ], [ 'hof_filters' => [ 'brand' => [ 'acme' ] ] ] ),
        ];
        self::assertSame( array_fill_keys( array_keys( $still ), [ 29, 49 ] ), array_map( static fn( $q ) => $q->get( 'post__in' ), $still ) );
    }

    /**
     * To WordPress it is a page, and with an order in the address the blog.
     * WooCommerce makes the shop of it after the hook has had its turn.
     */
    public function test_the_shop_as_the_homepage_is_filtered_like_the_shop(): void {
        $facets  = [ [ 'post_type' => 'product' ] + self::FACETS['brand'], self::FACETS['section'] ];
        $reading = [ 'hof_facets' => $facets, 'show_on_front' => 'page', 'page_on_front' => '5' ];
        Functions\when( 'get_option' )->alias( static fn( $name, $default = false ) => $reading[ $name ] ?? $default );
        $hook = new QueryHook( new Resolver() );
        $hook->register_hooks();
        self::assertNotFalse( has_action( 'woocommerce_product_query', [ $hook, 'on_front_shop' ] ) );

        foreach ( [ 'page', 'home' ] as $kind ) {
            foreach ( [ 'brand' => [ 29, 49 ], 'section' => '' ] as $facet => $matches ) {
                $query = $this->page( [ $kind ], filters: [ $facet => [ 'acme' ] ] );
                self::assertSame( '', $query->get( 'post__in' ), "Not a list yet: $kind, $facet" );

                $query->is = [ 'page', 'archive', 'post_type_archive' ];
                $query->set( 'post_type', 'product' );
                $hook->on_front_shop( $query );
                self::assertSame( $matches, $query->get( 'post__in' ), "The shop: $kind, $facet" );
            }
        }

        $reading['page_on_front'] = '0';
        Functions\when( 'get_option' )->alias( static fn( $name, $default = false ) => $reading[ $name ] ?? $default );
        self::assertSame( [ 29, 49 ], $this->page( [ 'home' ], filters: [ 'section' => [ 'news' ] ] )->get( 'post__in' ), 'Without a page as homepage it is the blog.' );
    }

    /**
     * It asks before it shows categories in place of products, and before it
     * opens the only result of a search.
     */
    public function test_woocommerce_hears_when_the_list_of_the_page_is_filtered(): void {
        $hook = new QueryHook( new Resolver() );
        $hook->register_hooks();
        self::assertNotFalse( has_filter( 'woocommerce_is_filtered', [ $hook, 'on_is_filtered' ] ) );
        self::assertNotFalse( has_filter( 'woocommerce_redirect_single_search_result', [ $hook, 'on_single_result' ] ) );

        $this->facets( [ 'post_type' => 'product' ], [ 'brand', 'section' ] );
        $shop    = [ [ 'archive', 'post_type_archive' ], [ 'post_type' => 'product' ] ];
        $answers = function ( array $filters, bool $filtered = false, bool $open = true ) use ( $hook, $shop ): array {
            $GLOBALS['wp_query'] = $this->page( ...$shop, filters: $filters );
            return [ $hook->on_is_filtered( $filtered ), $hook->on_single_result( $open ) ];
        };

        self::assertSame( [ true, false ], $answers( [ 'brand' => [ 'acme' ] ] ) );
        self::assertSame( [ false, true ], $answers( [] ) );
        self::assertSame( [ false, true ], $answers( [ 'section' => [ 'news' ] ] ), 'A filter for the blog.' );
        self::assertSame( [ true, false ], $answers( [], true, false ), 'What others have answered stays.' );
    }

    /** WordPress puts sticky posts above page 1 of any list of posts, whether they are in it or not. */
    public function test_a_sticky_post_has_to_match_too(): void {
        self::assertTrue( $this->page( [ 'home' ] )->get( 'ignore_sticky_posts' ) );

        $unfiltered = new \WP_Query();
        $unfiltered->is = [ 'home' ];
        $_GET = [];
        ( new QueryHook( new Resolver() ) )->on_pre_get_posts( $unfiltered );
        self::assertSame( '', $unfiltered->get( 'ignore_sticky_posts' ) );
    }

    /** @return array<string, array{0: int[], 1: bool}> Saved posts, and whether the shop shows only those. 29 and 49 are products, 64 is a post. */
    public static function saved(): array {
        return [
            'products'                          => [ [ 29, 49 ], true ],
            'the first was deleted since'       => [ [ 999, 29 ], true ],
            'all of them were deleted since'    => [ [ 998, 999 ], true ],
            'a post, and then a product'        => [ [ 64, 29 ], true ],
            'only posts, which no shop can list' => [ [ 64 ], false ],
        ];
    }

    /** With one question to the database, however many there are. */
    #[DataProvider( 'saved' )]
    public function test_only_what_was_saved_is_shown_whatever_was_deleted_since( array $ids, bool $filtered ): void {
        $posts = [ 29 => 'product', 49 => 'product', 64 => 'post' ];
        $asked = [];
        Functions\when( '_prime_post_caches' )->alias( static function ( array $ids ) use ( &$asked ) {
            $asked[] = $ids;
        } );
        Functions\when( 'wp_cache_get_multiple' )->alias( static fn( array $ids ) => array_map(
            static fn( int $id ) => isset( $posts[ $id ] ) ? (object) [ 'post_type' => $posts[ $id ] ] : false,
            array_combine( $ids, $ids )
        ) );

        foreach ( [ '_bin_ids', '_visual_ids' ] as $list ) {
            $shop = $this->page( [ 'archive', 'post_type_archive' ], [ 'post_type' => 'product' ], filters: [ $list => array_map( 'strval', $ids ) ] );
            self::assertSame( $filtered ? $ids : '', $shop->get( 'post__in' ), $list );
        }
        self::assertSame( [ $ids, $ids ], $asked );
    }

    // ── a color match ────────────────────────────────────────────────────

    /** Whether WooCommerce would still sort the list in the SQL, as it does by price, popularity and rating. */
    private bool $sorted_in_sql = true;

    /** Visual DNA has found 49, 7 and 29, in this order, and the shop has 7 and 49 on sale. */
    private function color_match( string $sorted_by = '' ): array {
        $this->sorted_in_sql = true;
        $query               = \Mockery::mock();
        $query->allows( 'remove_ordering_args' )->andReturnUsing( function (): void {
            $this->sorted_in_sql = false;
        } );
        Functions\when( 'WC' )->justReturn( (object) [ 'query' => $query ] );
        FilterState::reset();
        $_GET = [ 'hof' => [ '_visual_ids' => [ '49', '7', '29' ] ] ] + ( $sorted_by === '' ? [] : [ 'orderby' => $sorted_by ] );
        Functions\when( '_prime_post_caches' )->justReturn();
        Functions\when( 'wp_cache_get_multiple' )->alias( static fn( array $ids ) => array_fill_keys( $ids, (object) [ 'post_type' => 'product' ] ) );
        $GLOBALS['wp_query'] = new \WP_Query();
        $list = ( new QueryHook( new Resolver() ) )->on_products_shortcode( [ 'post_type' => 'product', 'orderby' => 'title', 'order' => 'DESC', 'post__in' => [ 7, 8, 49 ] ] );
        unset( $GLOBALS['wp_query'] );
        return [ $list['post__in'], $list['orderby'], $list['order'] ];
    }

    public function test_a_color_match_shows_the_closest_first(): void {
        self::assertSame( [ [ 49, 7 ], 'post__in', 'ASC' ], $this->color_match() );
    }

    /** [products orderby="popularity"] looked the same with a color match as without. */
    public function test_also_in_a_shortcode_that_woocommerce_sorts_in_the_sql(): void {
        $this->color_match();
        self::assertFalse( $this->sorted_in_sql );

        $this->color_match( 'price' );
        self::assertTrue( $this->sorted_in_sql, 'The shopper wants it that way.' );
    }

    public function test_unless_the_shopper_sorts_by_something_else(): void {
        self::assertSame( [ [ 7, 49 ], 'title', 'DESC' ], $this->color_match( 'price' ) );
        self::assertSame( [ [ 49, 7 ], 'post__in', 'ASC' ], $this->color_match( 'menu_order' ), '"Default sorting" in the menu of WooCommerce.' );
    }

    /** WooCommerce sorts the shop after this plugin, so its order has to be replaced when it is done. */
    public function test_in_the_shop_itself_too(): void {
        $sort = null;
        Actions\expectAdded( 'woocommerce_product_query' )->once()->whenHappen( static function ( $callback ) use ( &$sort ) {
            $sort = $callback;
        } );
        Filters\expectAdded( 'woocommerce_default_catalog_orderby' )->once();
        $shop = $this->interceptedQuery( main: true );
        $shop->set( 'hof_filters', [ '_visual_ids' => [ 49, 7, 29 ] ] );
        ( new QueryHook( new Resolver() ) )->on_pre_get_posts( $shop );
        self::assertSame( [ 49, 7, 29 ], $shop->get( 'post__in' ) );

        $shop->set( 'orderby', 'menu_order title' );
        $sort( $shop );

        self::assertSame( [ 'post__in', 'ASC' ], [ $shop->get( 'orderby' ), $shop->get( 'order' ) ] );
    }

    public function test_other_filters_leave_the_order_alone(): void {
        Actions\expectAdded( 'woocommerce_product_query' )->never();
        $shop = $this->interceptedQuery( main: true );
        ( new QueryHook( new Resolver() ) )->on_pre_get_posts( $shop );
        self::assertSame( '', $shop->get( 'orderby' ) );
    }

    // ── other lists on a page ────────────────────────────────────────────

    /** Shopper picked a brand on an ordinary page; the plugin sees one loop there. */
    private function block_loop( array $vars, array $facet = [], ?\WP_Query $page = null ): array {
        $_GET = [ 'hof' => [ 'brand' => [ 'acme' ] ] ];
        $this->facets( $facet + [ 'post_type' => 'product' ] );
        $GLOBALS['wp_query'] = $page ?? new \WP_Query();
        try {
            return ( new QueryHook( new Resolver() ) )->on_block_loop( $vars );
        } finally {
            unset( $GLOBALS['wp_query'] );
        }
    }

    public function test_a_product_block_on_an_ordinary_page_follows_the_filters(): void {
        self::assertSame( [ 'hof_facet_target' => 'block', 'post_type' => 'product' ], $this->block_loop( [ 'post_type' => 'product' ] ) );
    }

    public function test_a_list_the_filters_say_nothing_about_is_left_alone(): void {
        self::assertSame( [ 'post_type' => 'post' ], $this->block_loop( [ 'post_type' => 'post' ] ), 'A brand must not empty "Latest news".' );
        self::assertSame( [ 'post_type' => 'dealer' ], $this->block_loop( [ 'post_type' => 'dealer' ] ), 'Not in the index.' );
    }

    public function test_an_older_facet_without_a_post_type_asks_its_taxonomy(): void {
        Functions\when( 'get_taxonomy' )->justReturn( (object) [ 'object_type' => [ 'product' ] ] );

        self::assertArrayHasKey( 'hof_facet_target', $this->block_loop( [ 'post_type' => 'product' ], [ 'post_type' => '' ] ) );
        self::assertArrayNotHasKey( 'hof_facet_target', $this->block_loop( [ 'post_type' => 'post' ], [ 'post_type' => '' ] ) );
    }

    public function test_on_a_filtered_shop_page_other_lists_stay_as_they_are(): void {
        $shop = new \WP_Query();
        $shop->set( 'hof_applied_state', [ 'brand' => [ 'acme' ] ] );

        self::assertSame( [ 'post_type' => 'product' ], $this->block_loop( [ 'post_type' => 'product' ], [], $shop ) );
    }

    public function test_without_filters_a_block_is_not_touched(): void {
        self::assertSame( [ 'post_type' => 'product' ], ( new QueryHook( new Resolver() ) )->on_block_loop( [ 'post_type' => 'product' ] ) );
    }

    public function test_a_developer_can_leave_one_list_out(): void {
        Filters\expectApplied( 'hof_filter_loop' )->once()->andReturn( false );

        self::assertSame( [ 'post_type' => 'product' ], $this->block_loop( [ 'post_type' => 'product' ] ) );
    }

    /** @return array<string, array{0: string}> Every shortcode WooCommerce lists products with. */
    public static function shortcodes(): array {
        $types = [ 'product', 'products', 'sale_products', 'featured_products', 'recent_products', 'best_selling_products', 'top_rated_products', 'product_category', 'product_attribute' ];
        return array_map( static fn( string $type ): array => [ $type ], array_combine( $types, $types ) );
    }

    /** It would keep one for 30 days for every price a shopper tries. */
    #[DataProvider( 'shortcodes' )]
    public function test_woocommerce_only_keeps_lists_without_filters( string $type ): void {
        $hook = new QueryHook( new Resolver() );
        $hook->register_hooks();
        self::assertNotFalse( has_filter( "shortcode_atts_{$type}", [ $hook, 'on_shortcode_atts' ] ) );

        $_GET = [ 'hof' => [ 'price' => [ 'max' => '31' ] ] ];
        self::assertSame( [ 'limit' => '20', 'cache' => false ], $hook->on_shortcode_atts( [ 'limit' => '20', 'cache' => true ] ) );

        $_GET = [];
        FilterState::reset();
        self::assertSame( [ 'limit' => '20', 'cache' => true ], $hook->on_shortcode_atts( [ 'limit' => '20', 'cache' => true ] ) );
    }

    public function test_the_products_shortcode_gets_the_matches_themselves(): void {
        $_GET                = [ 'hof' => [ 'brand' => [ 'acme' ] ] ];
        $GLOBALS['wp_query'] = new \WP_Query();
        Functions\when( 'get_taxonomy' )->justReturn( (object) [ 'object_type' => [ 'product' ] ] );

        $vars = ( new QueryHook( new Resolver() ) )->on_products_shortcode( [ 'post_type' => 'product', 'post__in' => [ 7, 49 ] ] );
        unset( $GLOBALS['wp_query'] );

        self::assertSame(
            [ 'post_type' => 'product', 'post__in' => [ 49 ], 'hof_applied_state' => [ 'brand' => [ 'acme' ] ] ],
            $vars,
            'WooCommerce names a list by these arguments, so a filtered one never answers for an unfiltered one.'
        );
    }

    /** Otherwise the Dashboard advises to remove a facet that shoppers use on such a page. */
    public function test_the_list_of_a_shortcode_counts_like_any_other(): void {
        $_GET = [ 'hof' => [ 'brand' => [ 'acme' ] ] ];
        Functions\when( 'get_taxonomy' )->justReturn( (object) [ 'object_type' => [ 'product' ] ] );
        $counted = static function ( array ...$lists ): array {
            $GLOBALS['wp_query'] = new \WP_Query();
            $recorder            = new Recorder();
            $hook                = new QueryHook( new Resolver(), $recorder );
            foreach ( $lists as $list ) {
                $hook->on_products_shortcode( $list + [ 'post_type' => 'product' ] );
            }
            unset( $GLOBALS['wp_query'] );
            $saved = [];
            Functions\when( 'update_option' )->alias( static function ( $name, $value ) use ( &$saved ) {
                $saved = $value;
                return true;
            } );
            $recorder->flush();
            return [ $saved['facets']['usage'] ?? [], array_column( $saved['loops']['signatures'] ?? [], 'count' ) ];
        };

        self::assertSame( [ [ 'brand' => 1 ], [ 1 ] ], $counted( [] ) );
        self::assertSame( [ [ 'brand' => 1 ], [ 1 ] ], $counted( [], [] ), 'Two lists on one page are one choice.' );
        self::assertSame( [ [], [ 1 ] ], $counted( [ 'paged' => 2 ] ), 'Reading on to page 2 is no other choice.' );
    }

    /** A site can mark one part of a page to be changed in place. The script has to see a list it left out. */
    public function test_a_shortcode_that_follows_the_filters_carries_a_mark(): void {
        $this->facets( [ 'post_type' => 'product' ] );
        $hook = new QueryHook( new Resolver() );
        $hook->register_hooks();
        self::assertNotFalse( has_filter( 'do_shortcode_tag', [ $hook, 'on_shortcode_drawn' ] ) );

        $list   = '<div class="woocommerce columns-4 "><div class="notice"></div><ul class="products"></ul></div>';
        $marked = '<div data-hof-follows class="woocommerce columns-4 "><div class="notice"></div><ul class="products"></ul></div>';
        $draw   = static function ( array $page, string $shortcode ) use ( $hook, $list ): string {
            $GLOBALS['wp_query']     = new \WP_Query();
            $GLOBALS['wp_query']->is = $page;
            $GLOBALS['wp_query']->set( 'post_type', 'product' );
            $hook->on_products_shortcode( [ 'post_type' => 'product' ] );
            return $hook->on_shortcode_drawn( $list, $shortcode );
        };

        self::assertSame( $marked, $draw( [ 'page' ], 'sale_products' ), 'Before the first filter.' );
        self::assertSame( $list, $draw( [ 'page' ], 'gallery' ), 'No list of products.' );
        self::assertSame( $list, $draw( [ 'archive', 'post_type_archive' ], 'products' ), 'On the shop, the filters go to its own list.' );

        $_GET = [ 'hof' => [ 'brand' => [ 'acme' ] ] ];
        FilterState::reset();
        self::assertSame( $marked, $draw( [ 'page' ], 'products' ), 'And with one.' );
    }

    // ── what the page says about its lists ───────────────────────────────

    /**
     * A page: what kind it is, the lists on it in the order they are drawn, and
     * whether every list that follows the filters is a block.
     */
    public static function pages(): array {
        $shop = [ [ 'archive', 'post_type_archive' ], [ 'post_type' => 'product' ] ];
        $page = [ [ 'page' ], [] ];
        $blog = [ [ 'home' ], [] ];
        return [
            'the shop of a block theme'                           => [ $shop, [ 'inherited' ], true ],
            'and news next to it'                                 => [ $shop, [ 'inherited', 'news' ], true ],
            'and [products] next to it, which stay as they are'   => [ $shop, [ 'inherited', 'shortcode' ], true ],
            'the shop of a classic theme'                         => [ $shop, [], false ],
            'and news in its footer'                              => [ $shop, [ 'news' ], false ],
            'where page numbers are the only facet'               => [ $shop, [ 'news' ], false, [ 'pages' ] ],
            'where a saved bin is'                                => [ $shop, [ 'news' ], false, [ 'saved' ] ],
            'where a color match is'                              => [ $shop, [ 'news' ], false, [ 'match' ] ],
            'where there is no facet at all'                      => [ $shop, [ 'news' ], true, [] ],
            'the shop of a block theme with only a saved bin'     => [ $shop, [ 'inherited', 'news' ], true, [ 'saved' ] ],
            'a page with a product block next to news'            => [ $page, [ 'products', 'news' ], true ],
            'a page with [products] next to news'                 => [ $page, [ 'shortcode', 'news' ], false ],
            'a page with a query the site marked itself'          => [ $page, [ 'marked', 'news' ], false ],
            'the blog of a classic theme, with a product block'   => [ $blog, [ 'products' ], true, [ 'brand', 'topic' ] ],
            'and with page numbers, for its posts'                => [ $blog, [ 'products' ], false ],
            'the blog of a block theme, with [products]'          => [ $blog, [ 'inherited', 'shortcode' ], false, [ 'brand', 'section' ] ],
            'a page without lists'                                => [ $page, [], true ],
        ];
    }

    /** Whatever is picked now: the next choice may be about another list. */
    #[DataProvider( 'pages' )]
    public function test_the_script_hears_whether_only_blocks_follow_the_filters( array $page, array $lists, bool $only_blocks, array $facets = [ 'brand', 'topic', 'pages' ] ): void {
        foreach ( [
            'before the first filter'     => [],
            'filtered by brand'           => [ 'brand' => [ 'acme' ] ],
            'filtered by something else'  => [ 'topic' => [ 'care' ] ],
            'filtered by a blog category' => [ 'section' => [ 'news' ] ],
        ] as $when => $filters ) {
            $this->draw( $page, $lists, $filters, $facets );
            self::assertSame( $only_blocks, QueryHook::only_blocks_follow(), $when );
        }
    }

    public function test_a_list_the_site_keeps_out_does_not_make_the_page_load(): void {
        Filters\expectApplied( 'hof_filter_loop' )->andReturn( false );
        $this->draw( [ [ 'page' ], [] ], [ 'shortcode' ], [] );

        self::assertTrue( QueryHook::only_blocks_follow() );
    }

    /** "Related products" and what the cart suggests are no lists to filter. The shop is one. */
    public function test_on_a_product_and_on_the_way_to_paying_a_filter_is_for_the_shop(): void {
        foreach ( [ 'is_product', 'is_cart', 'is_checkout', 'is_account_page' ] as $page ) {
            Functions\when( $page )->justReturn( true );
            $this->draw( [ [ 'page' ], [] ], [ 'products', 'shortcode' ], [ 'brand' => [ 'acme' ] ] );
            self::assertNull( PageLists::found(), "$page: every list stays as it is." );
            self::assertTrue( QueryHook::leads_to_shop(), $page );

            $this->draw( [ [ 'page' ], [] ], [ 'products', 'marked' ], [] );
            self::assertFalse( QueryHook::leads_to_shop(), "$page: but the site has marked a list of its own there." );
            Functions\when( $page )->justReturn( false );
        }

        $this->draw( [ [ 'page' ], [] ], [], [] );
        self::assertFalse( QueryHook::leads_to_shop(), 'Another page.' );
    }

    public function test_a_developer_can_bring_a_list_in_on_a_product(): void {
        Functions\when( 'is_product' )->justReturn( true );
        Filters\expectApplied( 'hof_filter_loop' )->andReturn( true );
        $this->draw( [ [ 'page' ], [] ], [ 'products' ], [] );

        self::assertFalse( QueryHook::leads_to_shop() );
    }

    /** Whoever puts [hof_results] around a list has said that it is one to filter. */
    public function test_a_list_marked_as_the_results_is_filtered_on_a_product_too(): void {
        Functions\when( 'is_product' )->justReturn( true );
        $this->draw( [ [ 'page' ], [] ], [], [ 'brand' => [ 'acme' ] ] );
        $hook  = new QueryHook( new Resolver() );
        $lists = [];
        Functions\when( 'do_shortcode' )->alias( static function () use ( $hook, &$lists ): string {
            $lists[] = $hook->on_products_shortcode( [ 'post_type' => 'product' ] )['post__in'] ?? null;
            return '';
        } );

        do_shortcode( '[products]' );
        ( new Shortcodes( new Renderer( new Resolver() ) ) )->shortcode_results( [], '[products]' );
        self::assertFalse( QueryHook::leads_to_shop() );
        do_shortcode( '[products]' );

        self::assertSame( [ null, [ 29, 49 ], null ], $lists, 'Before it, in it, after it.' );
    }

    /** The number above the lists comes from the lists: only they know what else limits them. */
    public function test_every_list_that_was_filtered_says_what_it_found(): void {
        foreach ( [ 'products', 'shortcode', 'marked' ] as $list ) {
            $this->draw( [ [ 'page' ], [] ], [ $list, 'news' ], [ 'brand' => [ 'acme' ] ] );
            self::assertSame( 3, PageLists::found(), $list );

            $this->draw( [ [ 'page' ], [] ], [ $list ], [] );
            self::assertNull( PageLists::found(), "$list, without a filter" );
        }
    }

    /** Draw a page the way WordPress does: its own query, then the lists on it. Products find 3, news 9. */
    private function draw( array $page, array $lists, array $filters, array $facets = [ 'brand', 'topic', 'pages' ] ): void {
        PageLists::reset();
        FilterState::reset();
        $_GET = $filters === [] ? [] : [ 'hof' => $filters ];
        $this->facets( [ 'post_type' => 'product' ], $facets );
        Functions\when( 'get_taxonomy' )->justReturn( false );
        Functions\when( 'get_post_types' )->justReturn( [ 'post' => 'post', 'page' => 'page', 'product' => 'product' ] );

        $hook             = new QueryHook( new Resolver() );
        $main             = $GLOBALS['wp_query'] = new \WP_Query();
        $main->is         = $page[0];
        $main->query_vars = $page[1];
        $hook->on_pre_get_posts( $main );

        $block = (object) [ 'context' => [ 'query' => [ 'inherit' => false ] ] ];
        foreach ( $lists as $list ) {
            if ( $list === 'inherited' ) {
                $hook->on_block_drawn( '', [], (object) [ 'context' => [ 'query' => [ 'inherit' => true ] ] ] );
                continue;
            }
            $query              = new \WP_Query();
            $query->is_main     = false;
            $query->found_posts = $list === 'news' ? 9 : 3;
            $query->query_vars  = match ( $list ) {
                'products'  => $hook->on_block_loop( [ 'post_type' => 'product' ], $block ),
                'news'      => $hook->on_block_loop( [ 'post_type' => 'post' ], $block ),
                'shortcode' => $hook->on_products_shortcode( [ 'post_type' => 'product' ] ),
                'marked'    => [ 'post_type' => 'product', 'hof_facet_target' => true ],
            };
            $hook->on_pre_get_posts( $query );
            $hook->on_block_drawn( '', [], $block );
        }
    }

    /**
     * The page numbers have to know which list to turn, how, and how far.
     *
     * @return array{param: string, pages: int}|null
     */
    private function turned( \WP_Query $page, \Closure $draw, array $filters = [] ): ?array {
        PageLists::reset();
        FilterState::reset();
        $_GET = $filters === [] ? [] : [ 'hof' => $filters ];
        $this->facets( [ 'post_type' => 'product' ] );
        $GLOBALS['wp_query'] = $page;
        try {
            $draw( new QueryHook( new Resolver() ) );
            return PageLists::paged( [ 'product' ] );
        } finally {
            unset( $GLOBALS['wp_query'] );
        }
    }

    public function test_a_block_says_how_its_pages_are_turned_and_how_many_there_are(): void {
        $block = static fn( array $context, string $type = 'product' ): \Closure => static function ( QueryHook $hook ) use ( $context, $type ): void {
            $list             = new \WP_Query();
            $list->is_main    = false;
            $list->query_vars = $hook->on_block_loop( [ 'post_type' => $type ], (object) [ 'context' => $context ] );
            $hook->on_pre_get_posts( $list );
            $list->max_num_pages = 4; // Known once it has run.
        };
        $page = new \WP_Query();
        $shop = new \WP_Query();
        $shop->is = [ 'archive', 'post_type_archive' ];
        $shop->set( 'post_type', 'product' );

        foreach ( [ [], [ 'brand' => [ 'acme' ] ] ] as $filters ) {
            self::assertSame( [ 'param' => 'query-21-page', 'pages' => 4 ], $this->turned( $page, $block( [ 'queryId' => 21 ] ), $filters ) );
        }
        self::assertSame( [ 'param' => 'query-page', 'pages' => 4 ], $this->turned( $page, $block( [] ) ) );
        self::assertSame( [ 'param' => 'query-21-page', 'pages' => 2 ], $this->turned( $page, $block( [ 'queryId' => 21, 'query' => [ 'pages' => 2 ] ] ) ), 'The site shows no more than two.' );
        self::assertNull( $this->turned( $shop, $block( [ 'queryId' => 21 ] ) ), 'On the shop page others stay as they are.' );
    }

    /** WordPress names it to those who ask for three arguments. Without it, page 2 would count as another choice. */
    public function test_a_block_is_asked_which_page_it_shows(): void {
        $hook = new QueryHook( new Resolver() );
        Filters\expectAdded( 'query_loop_block_query_vars' )->once()->with( [ $hook, 'on_block_loop' ], 20, 3 );
        $hook->register_hooks();
        self::assertNotFalse( has_filter( 'query_loop_block_query_vars', [ $hook, 'on_block_loop' ] ) );
    }

    /** WooCommerce remembers what a shortcode has found, so there may be no query. */
    public function test_a_shortcode_says_how_many_pages_it_has(): void {
        $draw = static fn( int $pages ): \Closure => static function ( QueryHook $hook ) use ( $pages ): void {
            $hook->register_hooks();
            self::assertNotFalse( has_filter( 'woocommerce_shortcode_products_query_results', [ $hook, 'on_shortcode_results' ] ) );
            $hook->on_products_shortcode( [ 'post_type' => 'product' ] );
            $results = (object) [ 'ids' => [ 1 ], 'total_pages' => $pages ];
            self::assertSame( $results, $hook->on_shortcode_results( $results ) );
        };

        foreach ( [ [], [ 'brand' => [ 'acme' ] ] ] as $filters ) {
            self::assertSame( [ 'param' => 'product-page', 'pages' => 4 ], $this->turned( new \WP_Query(), $draw( 4 ), $filters ) );
        }
        self::assertSame( [ 'param' => 'product-page', 'pages' => 1 ], $this->turned( new \WP_Query(), $draw( 1 ) ), 'Without paginate="true" there is one.' );

        Filters\expectApplied( 'hof_filter_loop' )->andReturn( false );
        self::assertNull( $this->turned( new \WP_Query(), $draw( 4 ) ), 'A list the site keeps out.' );
    }

    /** WooCommerce takes only its own filters out of that link, and doesn't know a port. */
    public function test_nothing_found_the_link_that_clears_the_filters_does(): void {
        $hook = new QueryHook( new Resolver() );
        $hook->register_hooks();
        self::assertNotFalse( has_filter( 'render_block_woocommerce/product-collection-no-results', [ $hook, 'on_nothing_found' ] ) );
        $text = static fn( string $href ): string => '<p>You can try <a class="wc-link-clear-any-filters" href="' . $href . '">clearing any filters</a> or head to our <a class="wc-link-stores-home" href="http://shop.test">store\'s home</a></p>';
        $left = 'http://shop.test/shop/?s=boot&amp;hof%5Bbrand%5D%5B0%5D=acme';

        self::assertSame( $text( $left ), $hook->on_nothing_found( $text( $left ) ), 'No filter of ours.' );

        $_GET = [ 'hof' => [ 'brand' => [ 'acme' ] ] ];
        FilterState::reset();
        self::assertSame( $text( '/shop/?s=boot' ), $hook->on_nothing_found( $text( $left ) ) );
        self::assertSame( '<p>No products.</p>', $hook->on_nothing_found( '<p>No products.</p>' ) );
    }

    // ── lists with rules of their own ────────────────────────────────────

    public function test_filters_narrow_a_list_and_never_widen_it(): void {
        $on_sale = $this->interceptedQuery();
        $on_sale->set( 'post__in', [ 49, 13, 14 ] );
        $staff_picks = $this->interceptedQuery();
        $staff_picks->set( 'post__in', [ 13, 14 ] );
        $without = $this->interceptedQuery();
        $without->set( 'post__not_in', [ 29 ] );
        $hook = new QueryHook( new Resolver() );

        foreach ( [ $on_sale, $staff_picks, $without ] as $query ) {
            $hook->on_pre_get_posts( $query );
        }

        self::assertSame( [ [ 49 ], [ 0 ], [ 49 ] ], [ $on_sale->get( 'post__in' ), $staff_picks->get( 'post__in' ), $without->get( 'post__in' ) ] );
    }

    public function test_narrow(): void {
        self::assertSame( [ 3, 1 ], Resolver::narrow( [ 1, 2, 3 ], [ 3, 9, 1 ] ), 'In the order the list had.' );
        self::assertSame( [ 1, 2, 3 ], Resolver::narrow( [ 1, 2, 3 ], '' ), 'No list of its own.' );
        self::assertSame( [ 0 ], Resolver::narrow( [ 1, 2, 3 ], [ 0 ] ), 'A list that was already empty stays empty.' );
        self::assertSame( [ 0 ], Resolver::narrow( [] ) );
        self::assertSame( [ 1 ], Resolver::narrow( [ 1, 2 ], [], [ '2' ] ) );
    }

    public function test_one_page_view_counts_a_loop_once(): void {
        $recorder = new Recorder();
        $hook     = new QueryHook( new Resolver(), $recorder );
        $hook->on_pre_get_posts( $this->loop() );
        $hook->on_pre_get_posts( $this->interceptedQuery() );
        $hook->on_pre_get_posts( $this->interceptedQuery() );
        $saved = [];
        Functions\when( 'update_option' )->alias( static function ( $name, $value ) use ( &$saved ) {
            $saved = $value;
            return true;
        } );
        $recorder->flush();

        self::assertSame( [ 'opt_in:product' => 1 ], array_map( static fn( $l ) => $l['count'], $saved['loops']['signatures'] ), 'A block runs its query again for its page numbers.' );
    }
}
