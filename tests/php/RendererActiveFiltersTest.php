<?php
/**
 * @package HookedOnFacets\Tests
 */

declare(strict_types=1);

namespace HookedOnFacets\Tests;

use Brain\Monkey;
use Brain\Monkey\Functions;
use HookedOnFacets\Facets\Renderer;
use HookedOnFacets\Filter\ActiveFilters;
use HookedOnFacets\Filter\Resolver;
use HookedOnFacets\Frontend\PageLists;
use HookedOnFacets\Indexer;
use HookedOnFacets\Routing\FilterState;
use HookedOnFacets\Tests\Support\IndexDatabase;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * What a shopper reads around the results: how many match, what they are
 * filtering on, how many pages there are, and how many are behind each option.
 * All of it has to agree with the list they are looking at.
 */
final class RendererActiveFiltersTest extends TestCase {
    use IndexDatabase;

    private const OUTDOOR = 1;
    private const BOOTS   = 2;
    private const MOSS    = 11;
    private const RUST    = 12;

    protected function setUp(): void {
        parent::setUp();
        Monkey\setUp();
        $this->boot_index_database();
        foreach ( [ 'esc_html', 'esc_attr', 'esc_url', 'sanitize_text_field', 'sanitize_key', 'wp_unslash' ] as $fn ) {
            Functions\when( $fn )->returnArg();
        }
        Functions\when( 'is_admin' )->justReturn( false );
        Functions\when( 'get_query_var' )->justReturn( 0 );
        Functions\when( 'get_pagenum_link' )->alias( static fn( $n ) => "/page/$n/" );
        Functions\when( 'wc_get_product_visibility_term_ids' )->justReturn( [] );
        Functions\when( 'wp_date' )->alias( static fn( $format, $time ) => gmdate( $format, $time ) );
        Functions\when( 'get_terms' )->alias( fn( $args ) => array_map( 'intval', $this->db->get_col( "SELECT term_taxonomy_id FROM wp_term_taxonomy WHERE parent = {$args['child_of']}" ) ) );

        $this->options[ Indexer::OPTION_FACETS ] = [
            [ 'name' => 'color', 'label' => 'Color', 'kind' => 'taxonomy', 'source' => 'pa_color', 'display' => 'checkbox', 'post_type' => 'product' ],
            [ 'name' => 'price', 'label' => 'Price', 'kind' => 'meta', 'source' => '_price', 'display' => 'range', 'post_type' => 'product' ],
            [ 'name' => 'stock', 'label' => 'Stock', 'kind' => 'meta', 'source' => '_stock_status', 'display' => 'toggle', 'post_type' => 'product', 'settings' => [ 'on_label' => 'In stock only' ] ],
            [ 'name' => 'added', 'label' => 'Added', 'kind' => 'field', 'source' => 'post_date', 'display' => 'date_range', 'post_type' => 'product' ],
            [ 'name' => 'q', 'label' => 'Search', 'kind' => 'field', 'source' => 'post_title', 'display' => 'search', 'post_type' => 'product' ],
        ];
        $this->options['date_format'] = 'j M Y';
        unset( $this->options[ Indexer::OPTION_FACETS ][3] ); // The posts table here has no dates.
        $this->options[ Indexer::OPTION_FACETS ] = array_values( $this->options[ Indexer::OPTION_FACETS ] );

        $this->db->term( self::OUTDOOR, 'outdoor', 'product_cat' );
        $this->db->term( self::BOOTS, 'boots', 'product_cat', self::OUTDOOR );
        $this->db->term( self::MOSS, 'moss', 'pa_color' );
        $this->db->term( self::RUST, 'rust', 'pa_color' );
        // Twelve products: 1 to 4 are moss, 3 to 8 outdoor, some of them filed under boots only.
        foreach ( range( 1, 12 ) as $id ) {
            $this->db->post( $id, title: "Boot $id" );
            $this->db->meta( $id, '_stock_status', 'instock' );
            $this->db->meta( $id, '_price', (string) ( $id * 10 ) );
            $this->db->file_under( $id, array_merge(
                [ $id <= 4 ? self::MOSS : self::RUST ],
                $id >= 3 && $id <= 8 ? [ $id % 2 ? self::OUTDOOR : self::BOOTS ] : []
            ) );
        }
        // And seven pages, which have titles too.
        foreach ( range( 21, 27 ) as $id ) {
            $this->db->post( $id, 'publish', 'page', "Boot care $id" );
        }
        ( new Indexer() )->reindex_all();
    }

    protected function tearDown(): void {
        unset( $GLOBALS['wpdb'], $GLOBALS['wp_query'] );
        $_GET = [];
        FilterState::reset();
        Monkey\tearDown();
        parent::tearDown();
    }

    /** Open a page with filters in its address. It is a list itself and has found $found, or has a list that did. */
    private function visit( array $filters, array $is = [ 'page' ], ?int $found = null, ?\WP_Term $term = null, array $vars = [] ): \WP_Query {
        $_GET = $filters === [] ? [] : [ 'hof' => $filters ];
        FilterState::reset();
        PageLists::reset();
        if ( $is === [ 'page' ] && $found !== null ) {
            $this->draw_list( $found, $vars['post_type'] ?? 'product' );
        }
        $query                 = new \WP_Query();
        $query->is             = $is;
        $query->found_posts    = (int) $found;
        $query->max_num_pages  = (int) ceil( $found / 16 );
        $query->queried_object = $term;
        $query->query_vars     = $vars;
        if ( $filters !== [] && $is !== [ 'page' ] ) {
            $query->set( 'hof_applied_state', $filters );
        }
        return $GLOBALS['wp_query'] = $query;
    }

    /** A list on an ordinary page that follows the filters. */
    private function draw_list( int $found, string $type = 'product', array $posts = [] ): void {
        $list              = new \WP_Query();
        $list->found_posts = $found;
        $list->posts       = $posts;
        $list->set( 'post_type', $type );
        PageLists::add( $list );
    }

    private function bar(): string {
        return ( new Renderer( new Resolver() ) )->render_active_filters();
    }

    /** The sentence, as read. */
    private function sentence(): string {
        preg_match( '#hof-active-filters-count">(.*?)</p>#s', $this->bar(), $m );
        return trim( strip_tags( $m[1] ?? '' ) );
    }

    private function outdoor(): \WP_Term {
        return new \WP_Term( [ 'term_id' => self::OUTDOOR, 'term_taxonomy_id' => self::OUTDOOR, 'slug' => 'outdoor', 'taxonomy' => 'product_cat' ] );
    }

    /** The script says it to a screen reader when the last filter goes, and only PHP can translate it. */
    public function test_the_bar_has_a_sentence_for_when_all_filters_are_off(): void {
        foreach ( [ [], [ 'color' => [ 'moss' ] ] ] as $filters ) {
            $this->visit( $filters );
            self::assertMatchesRegularExpression( '#^\s*<div class="hof-active-filters"[^>]*data-hof-all-off="All filters are off\."#', $this->bar() );
        }
    }

    // ── how many match ───────────────────────────────────────────────────

    public function test_the_shop_page_compares_with_all_products_and_nothing_else(): void {
        $this->visit( [ 'color' => [ 'moss' ] ], [ 'archive', 'post_type_archive' ], 4, null, [ 'post_type' => 'product' ] );

        self::assertSame( '4 of 12 products match.', $this->sentence(), 'Seven pages are in the index as well.' );
        self::assertStringContainsString( '<strong>4</strong> of 12', $this->bar() );
    }

    public function test_the_list_on_the_page_has_the_last_word(): void {
        $this->visit( [ 'color' => [ 'moss' ] ], [ 'archive', 'post_type_archive' ], 3, null, [ 'post_type' => 'product' ] );

        self::assertSame( '3 of 12 products match.', $this->sentence(), 'Something else narrowed it further.' );
    }

    public function test_a_category_page_is_not_compared_with_the_whole_shop(): void {
        $this->visit( [ 'color' => [ 'moss' ] ], [ 'archive', 'tax' ], 2, $this->outdoor() );

        self::assertSame( '2 products match.', $this->sentence() );
    }

    public function test_one_match_reads_right(): void {
        $this->visit( [ 'price' => [ 'min' => '120' ] ], found: 1 );
        self::assertSame( '1 of 12 products matches.', $this->sentence() );

        $this->visit( [ 'price' => [ 'min' => '120' ] ], [ 'archive', 'tax' ], 1, $this->outdoor() );
        self::assertSame( '1 product matches.', $this->sentence() );
    }

    public function test_a_search_looks_through_every_post_type_but_the_list_says_what_it_shows(): void {
        $this->visit( [ 'q' => 'Boot' ], found: 12 );

        self::assertSame( '12 products match.', $this->sentence() );
    }

    public function test_a_list_of_something_else_is_not_called_products(): void {
        $this->options[ Indexer::OPTION_FACETS ] = [ [ 'name' => 'q', 'label' => 'Title', 'kind' => 'field', 'source' => 'post_title', 'display' => 'dropdown', 'post_type' => 'page' ] ];
        ( new Indexer() )->reindex_all();
        $this->visit( [ 'q' => [ 'Boot care 21' ] ], found: 1, vars: [ 'post_type' => 'page' ] );

        self::assertSame( '1 of 7 items matches.', $this->sentence() );

        $this->options['woocommerce_hide_out_of_stock_items'] = 'yes';
        self::assertSame( '1 of 7 items matches.', $this->sentence(), 'Pages are not in stock.' );
    }

    // On an ordinary page a list may be hand-picked, on sale or one category. Four products are moss.

    public function test_a_list_with_limits_of_its_own_gives_its_own_number(): void {
        foreach ( [ 4 => '4 of 12 products match.', 3 => '3 products match.', 1 => '1 product matches.', 0 => '0 products match.' ] as $found => $sentence ) {
            $this->visit( [ 'color' => [ 'moss' ] ], found: $found );
            self::assertSame( $sentence, $this->sentence() );
        }
    }

    /** A product block can list what the shop hides, so there is no telling what it shows without filters. */
    public function test_a_page_is_not_compared_with_a_shop_that_hides_what_is_out_of_stock(): void {
        $this->options['woocommerce_hide_out_of_stock_items'] = 'yes';
        $this->visit( [ 'color' => [ 'moss' ] ], found: 4 );

        self::assertSame( '4 products match.', $this->sentence() );
    }

    public function test_it_names_no_number_that_a_list_could_contradict(): void {
        $this->visit( [ 'color' => [ 'moss' ] ] );
        self::assertSame( 'Active filters applied.', $this->sentence(), 'No list has been drawn yet.' );

        $this->draw_list( 4 );
        $this->draw_list( 4 );
        self::assertSame( '4 of 12 products match.', $this->sentence(), 'A block asks again for its page numbers.' );

        $this->draw_list( 2 );
        self::assertSame( 'Active filters applied.', $this->sentence(), 'Another list found something else.' );
    }

    /** One of boots and one of packs, with two products each. */
    public function test_two_lists_that_find_as_many_by_chance_are_still_two(): void {
        $this->visit( [ 'color' => [ 'moss' ] ] );
        $this->draw_list( 2, posts: [ 1, 2 ] );
        $this->draw_list( 2, posts: [ (object) [ 'ID' => 2 ], (object) [ 'ID' => 1 ] ] );
        self::assertSame( '2 products match.', $this->sentence(), 'The same two, in another order.' );

        $this->draw_list( 2, posts: [ 3, 4 ] );
        self::assertSame( 'Active filters applied.', $this->sentence(), 'Four products are on the page.' );
    }

    /** [products limit="2"] does not count what it leaves out. */
    public function test_a_list_without_page_numbers_counts_what_it_shows(): void {
        $this->visit( [ 'color' => [ 'moss' ] ] );
        $list             = new \WP_Query();
        $list->posts      = [ 1, 2 ];
        $list->query_vars = [ 'post_type' => 'product', 'no_found_rows' => true, 'posts_per_page' => 2 ];
        PageLists::add( $list );
        self::assertSame( 'Active filters applied.', $this->sentence(), 'There may be more.' );

        $list->query_vars['posts_per_page'] = 20;
        self::assertSame( '2 products match.', $this->sentence() );

        $list->query_vars['posts_per_page'] = -1;
        self::assertSame( '2 products match.', $this->sentence() );
    }

    public function test_in_a_page_the_number_waits_for_the_list_below_the_bar(): void {
        $later = [];
        Functions\when( 'doing_filter' )->alias( static fn( $hook ) => $hook === 'the_content' );
        Functions\when( 'add_filter' )->alias( static function ( $hook, $callback, $priority ) use ( &$later ) {
            $later = [ $hook, $callback, $priority ];
            return true;
        } );
        $this->visit( [ 'color' => [ 'moss' ] ] );

        $content = $this->bar() . '<ul>Products</ul>';
        $this->draw_list( 3 );
        [ $hook, $fill_in, $priority ] = $later;

        self::assertSame( [ 'the_content', PHP_INT_MAX ], [ $hook, $priority ], 'After everything in the page.' );
        self::assertStringContainsString( '<p class="hof-active-filters-count"><strong>3</strong> products match.</p>', $fill_in( $content ) );
        self::assertSame( '<p>Another page.</p>', $fill_in( '<p>Another page.</p>' ) );
    }

    // ── what they filter on ──────────────────────────────────────────────

    public function test_filters_are_named_the_way_the_shop_names_them(): void {
        $this->options[ Indexer::OPTION_FACETS ][] = [ 'name' => 'added', 'label' => 'Added', 'kind' => 'field', 'source' => 'post_date', 'display' => 'date_range' ];
        $state = [
            'q'      => 'boot',
            'color'  => [ 'moss', 'teal' ],
            'price'  => [ 'min' => '10', 'max' => '50.50' ],
            'stock'  => [ 'instock' ],
            'added'  => [ 'min' => '1767225600', 'max' => '1798761599' ],
            'cheats' => [ 'x' ],
        ];

        $read = array_map( static fn( $f ) => rtrim( "{$f['label']}: {$f['text']}", ': ' ) . ( $f['known'] ? '' : ' (?)' ), ActiveFilters::describe( $state ) );

        self::assertSame(
            [ 'Color: Moss', 'Color: teal (?)', 'Price: 10–50.5', 'In stock only', 'Search: boot', 'Added: 1 Jan 2026 – 31 Dec 2026' ],
            $read,
            'A date is not a number of seconds, and a switch is not "Stock: instock".'
        );
    }

    /** Otherwise a shopper who comes back to the page sees no reason for its order, and no way out. */
    public function test_a_color_match_can_be_taken_off_too(): void {
        $this->options[ Indexer::OPTION_FACETS ][] = [ 'name' => 'dna', 'label' => 'By color', 'kind' => 'view', 'source' => '', 'display' => 'visual_dna' ];
        self::assertSame( [], ActiveFilters::describe( [ 'dna' => [ 'x' ] ] ), 'It has no value of its own.' );

        $this->visit( [ 'color' => [ 'moss' ], '_visual_ids' => [ '3', '4' ] ] );
        $_SERVER['REQUEST_URI'] = '/boots/?hof[color][]=moss&hof[_visual_ids][]=3&hof[_visual_ids][]=4';
        $bar                    = rawurldecode( html_entity_decode( $this->bar() ) );
        unset( $_SERVER['REQUEST_URI'] );

        self::assertMatchesRegularExpression( '#data-hof-active-facet="_visual_ids"\s+data-hof-active-value="">\s*<a[^>]+href="/boots/\?hof\[color\]\[0\]=moss"\s+aria-label="Remove filter By color"#', $bar );
    }

    /** The wheel would point at nothing, and the choice could only be taken back in the filter bar. */
    public function test_a_choice_without_a_match_stays_in_a_facet_of_an_add_on_too(): void {
        $this->options[ Indexer::OPTION_FACETS ][0]['display'] = 'spin_the_wheel';
        $offered = [];
        $wheel   = static function ( $facet, $current, $counts ) use ( &$offered ): string {
            $offered = array_column( $counts['buckets'], 'count', 'value' );
            return '';
        };
        Functions\when( 'apply_filters' )->alias( static fn( $hook, $value ) => $hook === 'hof_facet_renderers' ? [ 'spin_the_wheel' => $wheel ] : $value );

        $this->visit( [ 'color' => [ 'moss' ], 'price' => [ 'min' => '90' ] ] );
        ( new Renderer( new Resolver() ) )->render( 'color' );

        self::assertSame( [ 'rust' => 4, 'moss' => 0 ], $offered );
    }

    /** Its facet was deleted, or came with a Pro that is gone. The link of a shopper still filters the list. */
    public function test_a_color_match_without_its_facet_can_be_taken_off_too(): void {
        $this->visit( [ '_visual_ids' => [ '3', '4' ] ] );
        $_SERVER['REQUEST_URI'] = '/boots/?hof[_visual_ids][]=3&hof[_visual_ids][]=4';
        $bar                    = rawurldecode( html_entity_decode( $this->bar() ) );
        unset( $_SERVER['REQUEST_URI'] );

        self::assertMatchesRegularExpression( '#data-hof-active-facet="_visual_ids"\s+data-hof-active-value="">\s*<a[^>]+href="/boots/"\s+aria-label="Remove filter Color match"#', $bar );
    }

    /** WordPress stores a name in another script as "%d0%be...", and nothing in the shop says any more what it was. */
    public function test_a_value_the_shop_no_longer_has_is_read_as_letters(): void {
        $chips = ActiveFilters::describe( [ 'color' => [ '%d0%be%d1%80%d1%91%d0%bb' ] ] );

        self::assertSame( [ 'орёл', '%d0%be%d1%80%d1%91%d0%bb' ], [ $chips[0]['text'], $chips[0]['value'] ] );
    }

    /** Links, so that a filter can be taken off without JavaScript too. */
    public function test_each_filter_is_a_link_in_a_list_of_filters(): void {
        $this->visit( [ 'color' => [ 'moss', 'rust' ], 'price' => [ 'min' => '10' ] ] );
        $_SERVER['REQUEST_URI'] = '/boots/?hof[color][]=moss&hof[color][]=rust&hof[price][min]=10';
        $doc                    = new \DOMDocument();
        @$doc->loadHTML( '<?xml encoding="utf-8"?>' . $this->bar() );
        unset( $_SERVER['REQUEST_URI'] );
        $links = [];
        foreach ( ( new \DOMXPath( $doc ) )->query( '//a' ) as $a ) {
            $links[ $a->getAttribute( 'aria-label' ) ?: $a->textContent ] = rawurldecode( $a->getAttribute( 'href' ) );
        }

        self::assertSame( [
            'Remove filter Color: Moss' => '/boots/?hof[color][0]=rust&hof[price][min]=10',
            'Remove filter Color: Rust' => '/boots/?hof[color][0]=moss&hof[price][min]=10',
            'Remove filter Price: ≥10'  => '/boots/?hof[color][0]=moss&hof[color][1]=rust',
            'Clear all'                 => '/boots/',
        ], $links );
        $x = new \DOMXPath( $doc );
        self::assertSame( 0, $x->query( '//a[@role]' )->length, 'A role would stop it from being announced as a link.' );
        self::assertSame( 3, $x->query( '//*[@role="list"]/*[@role="listitem"]/*[@data-hof-active-chip]/a' )->length );
        self::assertSame( 0, $x->query( '//*[@role="list"]//*[@data-hof-reset]' )->length, '"Clear all" is not one of the filters.' );
        self::assertSame( 1, $x->query( '//*[@data-hof-reset]/a' )->length );
    }

    // ── page numbers ─────────────────────────────────────────────────────

    private function pager( array $settings = [] ): string {
        return ( new \ReflectionMethod( Renderer::class, 'render_pagination' ) )->invoke( new Renderer( new Resolver() ), [ 'name' => 'pages', 'settings' => $settings ] );
    }

    /** @return string[] The page numbers offered. */
    private function pages( array $settings = [] ): array {
        preg_match_all( '#hof-pagination-num[^>]*>(\d+)<#', $this->pager( $settings ), $m );
        return $m[1];
    }

    public function test_page_numbers_go_by_the_shops_own_page_size(): void {
        // 12 products fit on one shop page of 16, but not on one blog page of 10.
        $this->visit( [], [ 'archive', 'post_type_archive' ], 12, null, [ 'post_type' => 'product' ] );
        self::assertSame( [], $this->pages() );

        $this->visit( [], [ 'archive', 'post_type_archive' ], 20, null, [ 'post_type' => 'product' ] );
        self::assertSame( [ '1', '2' ], $this->pages() );
        self::assertSame( [ '1', '2' ], $this->pages( [ 'per_page' => 5 ] ), 'A setting cannot add pages the shop does not have.' );
    }

    public function test_a_list_on_an_ordinary_page_uses_the_facets_own_size(): void {
        $this->visit( [ 'color' => [ 'rust' ] ] );
        self::assertSame( [ '1', '2' ], $this->pages( [ 'per_page' => 5 ] ) );

        $this->draw_list( 3 );
        self::assertSame( [], $this->pages( [ 'per_page' => 5 ] ), 'Eight are rust, and this list has limits of its own.' );
    }

    /** A block or [products] has a page size of its own, and a parameter in the address that turns its pages. */
    public function test_on_an_ordinary_page_the_numbers_turn_the_list_there(): void {
        Functions\when( 'add_query_arg' )->alias( static fn( $param, $page ) => $page === false ? '/boots/' : "/boots/?$param=$page" );
        foreach ( [ 'without a filter' => [], 'with one' => [ 'color' => [ 'rust' ] ] ] as $when => $filters ) {
            $this->visit( $filters );
            PageLists::add_paged( 'query-7-page', [ 'product' ], static fn(): int => 3 );
            $_GET['query-7-page'] = '2';

            $pager = $this->pager( [ 'per_page' => 1 ] );
            preg_match_all( '#hof-pagination-num"[^>]*href="([^"]+)"#', $pager, $links );
            self::assertSame( [ '/boots/', '/boots/?query-7-page=3' ], $links[1], $when );
            self::assertMatchesRegularExpression( '#aria-current="page">2<#', $pager, $when );
        }
    }

    /** Next to the products, "Latest news" may stand, and "Featured" above them. */
    public function test_they_turn_the_list_that_the_facets_on_the_page_are_about(): void {
        $list = static fn( string $type, int $pages, int $id ) => PageLists::add_paged( "query-$id-page", [ $type ], static fn(): int => $pages );
        $draw = function ( bool $facets, array ...$lists ) use ( $list ): string {
            $this->visit( [] );
            foreach ( $lists as $id => [ $type, $pages ] ) {
                $list( $type, $pages, $id );
            }
            $renderer = new Renderer( new Resolver() );
            if ( $facets ) {
                $renderer->render( 'color' );
            }
            preg_match( '#data-hof-total="(\d+)"#', ( new \ReflectionMethod( $renderer, 'render_pagination' ) )->invoke( $renderer, [ 'name' => 'pages' ] ), $m );
            return $m[1] ?? 'none';
        };
        Functions\when( 'add_query_arg' )->justReturn( '/boots/' );
        Functions\when( 'checked' )->justReturn( '' );

        self::assertSame( '3', $draw( true, [ 'post', 5 ], [ 'product', 3 ] ), 'A color says nothing about news.' );
        self::assertSame( 'none', $draw( true, [ 'post', 5 ], [ 'product', 1 ] ) );
        self::assertSame( '3', $draw( true, [ 'product', 1 ], [ 'product', 3 ], [ 'product', 4 ] ), 'The first one that has pages.' );
        self::assertSame( '5', $draw( false, [ 'post', 5 ], [ 'product', 3 ] ), 'No facet to go by.' );
    }

    public function test_the_shops_own_list_goes_before_others_next_to_it(): void {
        $this->visit( [], [ 'archive', 'post_type_archive' ], 20, null, [ 'post_type' => 'product' ] );
        PageLists::add_paged( 'query-7-page', [ 'post' ], static fn(): int => 5 );

        self::assertSame( [ '1', '2' ], $this->pages() );
    }

    public function test_the_blog_is_not_turned_by_facets_about_the_products_in_it(): void {
        Functions\when( 'add_query_arg' )->justReturn( '/blog/' );
        Functions\when( 'checked' )->justReturn( '' );
        $this->visit( [], [ 'home' ], 20, null, [ 'post_type' => 'post' ] );
        PageLists::add_paged( 'query-7-page', [ 'product' ], static fn(): int => 3 );
        $renderer = new Renderer( new Resolver() );
        $renderer->render( 'color' );

        self::assertStringContainsString( 'data-hof-total="3"', ( new \ReflectionMethod( $renderer, 'render_pagination' ) )->invoke( $renderer, [ 'name' => 'pages' ] ) );
    }

    /** Two [products] on a page share one parameter, and so does a block with its own page numbers, which asks twice. */
    public function test_the_first_of_two_lists_with_one_parameter_is_the_one_they_turn(): void {
        Functions\when( 'add_query_arg' )->justReturn( '/boots/' );
        $this->visit( [] );
        PageLists::add_paged( 'product-page', [ 'product' ], static fn(): int => 3 );
        PageLists::add_paged( 'product-page', [ 'product' ], static fn(): int => 5 );

        self::assertStringContainsString( 'data-hof-total="3"', $this->pager() );
    }

    /** A link had just put a product into the cart. Page 2 must not do that again. */
    public function test_page_numbers_put_nothing_into_the_cart(): void {
        Functions\when( 'get_pagenum_link' )->alias( static fn( $n ) => "/shop/page/$n/?orderby=price&add-to-cart=12&quantity=2" );
        $this->visit( [], [ 'archive', 'post_type_archive' ], 20, null, [ 'post_type' => 'product' ] );

        self::assertStringContainsString( 'href="/shop/page/2/?orderby=price"', $this->pager() );
    }

    /** WordPress has the page number of a page that is the homepage in "page", not in "paged". */
    public function test_page_numbers_know_where_they_are_on_the_homepage(): void {
        Functions\when( 'get_query_var' )->alias( static fn( $name ) => $name === 'page' ? 2 : 0 );
        $this->visit( [ 'color' => [ 'rust' ] ] );

        self::assertMatchesRegularExpression( '#aria-current="page">2<#', $this->pager( [ 'per_page' => 3 ] ) );
    }

    public function test_in_a_page_the_numbers_above_the_list_wait_for_it(): void {
        $later = null;
        Functions\when( 'add_query_arg' )->justReturn( '/boots/' );
        Functions\when( 'doing_filter' )->alias( static fn( $hook ) => $hook === 'the_content' );
        Functions\when( 'add_filter' )->alias( static function ( $hook, $callback, $priority ) use ( &$later ) {
            $later = [ $hook, $callback, $priority ];
            return true;
        } );
        $this->options[ Indexer::OPTION_FACETS ][] = [ 'name' => 'pages', 'kind' => 'view', 'source' => '', 'display' => 'pagination' ];
        $this->visit( [] );
        $content = '<div>' . ( new Renderer( new Resolver() ) )->render( 'pages' ) . '</div><ul>Products</ul>';
        PageLists::add_paged( 'query-7-page', [ 'product' ], static fn(): int => 3 );
        [ $hook, $fill_in, $priority ] = $later;

        self::assertSame( [ 'the_content', PHP_INT_MAX ], [ $hook, $priority ], 'After everything in the page.' );
        self::assertMatchesRegularExpression( '#^<div>\s*<nav class="hof-facet hof-facet-pagination hof-facet--pages".*data-hof-total="3".*</nav>\s*</div><ul>Products</ul>$#s', $fill_in( $content ) );
        self::assertSame( '<p></p>', $fill_in( '<p><!-- hof-pages:else --></p>' ), 'Nothing the plugin has written.' );
    }

    /** A filter that leaves one page, and one taken off again, both change the page in place. */
    public function test_page_numbers_keep_their_place_when_everything_fits_on_one_page(): void {
        foreach ( [ 0, 12 ] as $found ) {
            $this->visit( [ 'color' => [ 'moss' ] ], [ 'archive', 'post_type_archive' ], $found, null, [ 'post_type' => 'product' ] );
            self::assertMatchesRegularExpression( '#^<nav [^>]*data-hof-facet="pages"[^>]*data-hof-display="pagination"[^>]* hidden></nav>$#', trim( $this->pager() ) );
        }

        $this->visit( [], [ 'archive', 'post_type_archive' ], 20, null, [ 'post_type' => 'product' ] );
        self::assertStringNotContainsString( 'hidden>', $this->pager() );
    }

    // ── how many are behind each option ──────────────────────────────────

    /** @return array<string, int> */
    private function colors(): array {
        $counts = ( new \ReflectionMethod( Renderer::class, 'counts_for' ) )->invoke( new Renderer( new Resolver() ), 'color' );
        return array_column( $counts['buckets'], 'count', 'value' );
    }

    public function test_options_on_a_category_page_count_that_category(): void {
        $this->visit( [], [ 'archive', 'post_type_archive' ], 12, null, [ 'post_type' => 'product' ] );
        self::assertSame( [ 'rust' => 8, 'moss' => 4 ], $this->colors() );

        $this->visit( [], [ 'archive', 'tax' ], 6, $this->outdoor() );
        self::assertSame( [ 'rust' => 4, 'moss' => 2 ], $this->colors(), 'With what is filed under a category below it.' );

        $this->visit( [ 'price' => [ 'min' => '40', 'max' => '50' ] ], [ 'archive', 'tax' ], 2, $this->outdoor() );
        self::assertSame( [ 'moss' => 1, 'rust' => 1 ], $this->colors(), 'Other filters still count.' );
    }

    /** @return array<string, array{0: array<string, mixed>, 1: string}> A facet, and what marks an option of it as chosen. */
    public static function kinds_with_options(): array {
        $checked = '#value="moss"[^>]*aria-label="Moss[^>]*checked#';
        return [
            'checkbox'  => [ [ 'display' => 'checkbox' ], $checked ],
            'radio'     => [ [ 'display' => 'radio' ], $checked ],
            'dropdown'  => [ [ 'display' => 'dropdown' ], '#<option value="moss" selected>\s*Moss\s*\(0\)#' ],
            'hierarchy' => [ [ 'display' => 'hierarchy' ], $checked ],
            'swatches'  => [ [ 'display' => 'swatch' ], $checked ],
            'buttons'   => [ [ 'display' => 'checkbox', 'settings' => [ 'style' => 'buttons', 'show_empty' => false ] ], '#data-value="moss"\s+aria-pressed="true"\s*>\s*Moss#' ],
        ];
    }

    /** Four products are moss, for 10 to 40. The other filters leave none of them, or nothing at all. */
    #[DataProvider( 'kinds_with_options' )]
    public function test_what_is_chosen_stays_in_its_facet_without_a_match( array $facet, string $chosen ): void {
        foreach ( [ 'checked', 'selected' ] as $mark ) {
            Functions\when( $mark )->alias( static function ( $is ) use ( $mark ) {
                echo $is ? $mark : '';
            } );
        }
        Functions\when( 'get_term_by' )->justReturn( false );
        Functions\when( 'get_term_meta' )->justReturn( '' );
        Functions\when( 'is_wp_error' )->justReturn( false );
        Functions\when( 'update_termmeta_cache' )->justReturn( [] );
        Functions\when( 'get_terms' )->justReturn( [] );
        $this->options[ Indexer::OPTION_FACETS ][0] = $facet + $this->options[ Indexer::OPTION_FACETS ][0];

        foreach ( [ 'others' => [ 'min' => '100' ], 'nothing' => [ 'min' => '999' ] ] as $left => $price ) {
            $this->visit( [ 'color' => [ 'moss' ], 'price' => $price ] );
            $html = ( new Renderer( new Resolver() ) )->render( 'color' );

            self::assertMatchesRegularExpression( $chosen, $html, $left );
            self::assertSame( $left === 'others', str_contains( $html, '"rust"' ), $left );
            self::assertStringNotContainsString( 'No options available.', $html, $left );
        }
    }

    /** An old link can ask for a value that is gone. The bar has a chip for it, and the facet a tick. */
    public function test_a_value_that_no_product_has_any_more_is_ticked_too(): void {
        Functions\when( 'checked' )->alias( static function ( $is ) {
            echo $is ? 'checked' : '';
        } );
        $this->visit( [ 'color' => [ 'teal' ] ] );

        self::assertMatchesRegularExpression( '#value="teal"[^>]*checked#', ( new Renderer( new Resolver() ) )->render( 'color' ) );
    }

    /** WooCommerce's own terms. A shop where nothing is hidden may not have one of them. */
    private const VISIBILITY = [ 'exclude-from-catalog' => 31, 'exclude-from-search' => 32, 'featured' => 33, 'outofstock' => 34 ];

    /** @return array<string, array{0: string[], 1: array<string, string>, 2: int[], 3: int[]}> The page, its query, what is not on it, and what is not when the shop hides products that are out of stock. */
    public static function product_pages(): array {
        return [
            'the shop'                         => [ [ 'archive', 'post_type_archive' ], [ 'post_type' => 'product' ], [ 31 ], [ 31, 34 ] ],
            'a product category'               => [ [ 'archive', 'tax' ], [], [ 31 ], [ 31, 34 ] ],
            'a page with a list of products'   => [ [ 'page' ], [], [ 31 ], [ 31, 34 ] ],
            'a product search'                 => [ [ 'archive', 'post_type_archive', 'search' ], [ 'post_type' => 'product' ], [ 32 ], [ 32, 34 ] ],
            'a search in the whole site'       => [ [ 'search' ], [], [ 32 ], [ 32 ] ],
            'the blog'                         => [ [ 'home' ], [], [], [] ],
        ];
    }

    #[DataProvider( 'product_pages' )]
    public function test_it_knows_which_products_woocommerce_leaves_out( array $is, array $vars, array $expected, array $in_stock_only ): void {
        $left_out = fn(): array => ( new \ReflectionMethod( Renderer::class, 'unlisted_terms' ) )->invoke( new Renderer( new Resolver() ) );
        Functions\when( 'get_post_types' )->justReturn( [ 'post', 'page', 'product' ] );
        $this->visit( [], $is, 0, $this->outdoor(), $vars );

        Functions\when( 'wc_get_product_visibility_term_ids' )->justReturn( self::VISIBILITY );
        self::assertSame( $expected, $left_out() );

        $this->options['woocommerce_hide_out_of_stock_items'] = 'yes';
        self::assertSame( $in_stock_only, $left_out() );

        Functions\when( 'wc_get_product_visibility_term_ids' )->justReturn( [ 'exclude-from-catalog' => 0, 'exclude-from-search' => 0 ] );
        self::assertSame( [], $left_out(), 'No such term yet.' );
    }

    /** One moss product is for search results only, one rust product for the shop only, and one more is hidden. */
    private function hide_some(): void {
        Functions\when( 'wc_get_product_visibility_term_ids' )->justReturn( self::VISIBILITY );
        $this->db->term( 31, 'exclude-from-catalog', 'product_visibility', 0, 'exclude-from-catalog' );
        $this->db->term( 32, 'exclude-from-search', 'product_visibility', 0, 'exclude-from-search' );
        $this->db->file_under( 1, [ self::MOSS, 31 ] );
        $this->db->file_under( 12, [ self::RUST, 32 ] );
        $this->db->file_under( 11, [ self::RUST, 31, 32 ] );
        ( new Indexer() )->reindex_all();
    }

    public function test_everything_is_what_the_shop_shows_without_filters(): void {
        $this->hide_some();
        $this->visit( [ 'color' => [ 'moss' ] ], [ 'archive', 'post_type_archive' ], 3, null, [ 'post_type' => 'product' ] );

        self::assertSame( '3 of 10 products match.', $this->sentence() );
    }

    public function test_products_hidden_because_they_are_out_of_stock_do_not_count(): void {
        $this->hide_some();
        $this->db->term( 34, 'outofstock', 'product_visibility', 0, 'outofstock' );
        $this->db->file_under( 5, [ self::RUST, 34 ] );
        $this->db->file_under( 1, [ self::MOSS, 31, 34 ] ); // Left out for two reasons, but only once.
        $this->visit( [ 'color' => [ 'moss' ] ], [ 'archive', 'post_type_archive' ], 3, null, [ 'post_type' => 'product' ] );
        self::assertSame( '3 of 10 products match.', $this->sentence(), 'The shop shows them.' );

        $this->options['woocommerce_hide_out_of_stock_items'] = 'yes';
        self::assertSame( '3 of 9 products match.', $this->sentence() );
    }

    /** The totals are kept by post type, together with the version of the index. */
    public function test_a_post_type_can_be_called_version(): void {
        $this->db->query( "UPDATE wp_posts SET post_type = 'version' WHERE post_type = 'product'" );
        $this->visit( [ 'color' => [ 'moss' ] ], [ 'archive', 'post_type_archive' ], 4, null, [ 'post_type' => 'version' ] );

        self::assertSame( '4 of 12 items match.', $this->sentence() );
    }

    /** On a store with 100,000 products counting them takes a third of a second, and every filtered page says how many there are. */
    public function test_everything_is_only_counted_again_after_a_change_to_the_index(): void {
        $this->visit( [ 'color' => [ 'moss' ] ], [ 'archive', 'post_type_archive' ], 4, null, [ 'post_type' => 'product' ] );
        self::assertSame( '4 of 12 products match.', $this->sentence() );

        $this->db->query( 'DELETE FROM wp_hof_index WHERE object_id = 12' );
        self::assertSame( '4 of 12 products match.', $this->sentence(), 'Nobody has said that the index changed.' );

        $this->db->post( 13, title: 'Boot 13' );
        ( new Indexer() )->reindex_all();
        self::assertSame( '4 of 13 products match.', $this->sentence() );
    }

    public function test_options_do_not_count_products_the_page_leaves_out(): void {
        $this->hide_some();

        $this->visit( [], [ 'archive', 'post_type_archive' ], 10, null, [ 'post_type' => 'product' ] );
        self::assertSame( [ 'rust' => 7, 'moss' => 3 ], $this->colors() );

        $this->visit( [], [ 'archive', 'post_type_archive', 'search' ], 10, null, [ 'post_type' => 'product' ] )->posts = range( 1, 10 );
        self::assertSame( [ 'rust' => 6, 'moss' => 4 ], $this->colors() );

        $this->db->term( 34, 'outofstock', 'product_visibility', 0, 'outofstock' );
        $this->db->file_under( 5, [ self::RUST, 34 ] );
        $this->options['woocommerce_hide_out_of_stock_items'] = 'yes';
        $this->visit( [], [ 'archive', 'post_type_archive' ], 9, null, [ 'post_type' => 'product' ] );
        self::assertSame( [ 'rust' => 6, 'moss' => 3 ], $this->colors() );
    }

    public function test_on_a_search_the_options_count_within_what_it_found(): void {
        $this->visit( [], [ 'archive', 'search' ], 3, null, [ 'post_type' => 'product', 's' => 'boot' ] )->posts = [ 3, 4, 5 ];
        self::assertSame( [ 'moss' => 2, 'rust' => 1 ], $this->colors() );
    }

    /** Pressing Search with an empty field lists the whole shop, however large it is. */
    public function test_a_search_for_nothing_counts_like_the_shop(): void {
        $this->visit( [], [ 'archive', 'search' ], 5000, null, [ 'post_type' => 'product', 's' => ' ' ] )->posts = [ 3, 4, 5 ];
        self::assertSame( [ 'rust' => 8, 'moss' => 4 ], $this->colors() );
    }

    public function test_a_search_that_finds_very_many_has_options_without_numbers(): void {
        Functions\when( 'checked' )->justReturn( '' );
        $this->visit( [], [ 'archive', 'search' ], 5000, null, [ 'post_type' => 'product', 's' => 'boot' ] )->posts = [ 3, 4, 5 ];
        preg_match_all( '#data-hof-count="(\w+)">(.*?)</span>#', ( new Renderer( new Resolver() ) )->render( 'color' ), $m );
        self::assertSame( [ 'rust' => '', 'moss' => '' ], array_combine( $m[1], $m[2] ) );
    }

    public function test_a_product_with_several_prices_matches_once(): void {
        $this->db->meta( 5, '_price', '51' );
        $this->db->meta( 5, '_price', '52' );
        ( new Indexer() )->reindex_all();

        self::assertSame( [ 4, 5, 6 ], self::sorted( ( new Resolver() )->resolve_ids( [ 'price' => [ 'min' => 40, 'max' => 60 ] ] ) ) );
    }

    private static function sorted( array $ids ): array {
        sort( $ids );
        return $ids;
    }
}
