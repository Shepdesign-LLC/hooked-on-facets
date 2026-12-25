<?php
/**
 * @package HookedOnFacets\Tests
 */

declare(strict_types=1);

namespace HookedOnFacets\Tests;

use Brain\Monkey;
use Brain\Monkey\Functions;
use HookedOnFacets\Facets\Renderer;
use HookedOnFacets\Filter\Resolver;
use HookedOnFacets\Filter\SearchMatches;
use HookedOnFacets\Tests\Support\IndexDatabase;
use PHPUnit\Framework\TestCase;

/**
 * The numbers next to the options on a search count within what it found, so
 * somebody has to know that, also when the page only shows the first few. It
 * must never take longer than the search itself.
 */
final class SearchMatchesTest extends TestCase {
    use IndexDatabase;

    /** @var array<int, array<string, mixed>> The arguments of every search for the IDs. */
    private array $asked = [];

    protected function setUp(): void {
        parent::setUp();
        Monkey\setUp();
        $this->boot_index_database();
        $this->finds( range( 1, 40 ) );
    }

    protected function tearDown(): void {
        \WP_Query::$finds = null;
        unset( $GLOBALS['wpdb'], $GLOBALS['wp_query'] );
        Monkey\tearDown();
        parent::tearDown();
    }

    /** What WordPress finds without the filters. It returns no more than it was asked for. */
    private function finds( array $ids ): void {
        \WP_Query::$finds = function ( array $vars ) use ( $ids ): array {
            $this->asked[] = $vars;
            return array_slice( $ids, 0, $vars['posts_per_page'] );
        };
    }

    /** The page of a search for "boot": it has found $found, and lists these. */
    private function page( int $found, array $listed, array $vars = [] ): \WP_Query {
        $page              = new \WP_Query();
        $page->is          = [ 'archive', 'search' ];
        $page->query_vars  = $vars + [ 's' => 'boot', 'post_type' => 'product', 'posts_per_page' => 16, 'paged' => 2, 'orderby' => 'relevance', 'tax_query' => [ 'visible' ] ];
        $page->found_posts = $found;
        $page->posts       = array_map( static fn( int $id ): \WP_Post => new \WP_Post( [ 'ID' => $id ] ), $listed );
        return $page;
    }

    public function test_when_everything_is_on_the_page_nobody_has_to_search_again(): void {
        self::assertSame( [ 7, 3, 9 ], SearchMatches::of( $this->page( 3, [ 7, 3, 9 ] ) ) );
        self::assertSame( [], SearchMatches::of( $this->page( 0, [] ) ) );
        self::assertSame( [], $this->asked );
    }

    public function test_otherwise_the_same_search_gives_all_of_them(): void {
        self::assertSame( range( 1, 40 ), SearchMatches::of( $this->page( 40, range( 17, 32 ) ) ) );

        self::assertCount( 1, $this->asked );
        self::assertSame( [ 'boot', 'product', [ 'visible' ] ], [ $this->asked[0]['s'], $this->asked[0]['post_type'], $this->asked[0]['tax_query'] ] );
        self::assertSame( [ 'ids', 1, 'none', true ], [ $this->asked[0]['fields'], $this->asked[0]['paged'], $this->asked[0]['orderby'], $this->asked[0]['no_found_rows'] ], 'All from the start, nothing but IDs, in no order.' );
    }

    public function test_the_filters_do_not_narrow_it(): void {
        $page = $this->page( 2, [ 4, 8 ], [ 'post__in' => [ 4, 8, 99 ], 'hof_applied_state' => [ 'color' => [ 'moss' ] ] ] );

        self::assertSame( range( 1, 40 ), SearchMatches::of( $page ) );
        self::assertSame( [], $this->asked[0]['post__in'], 'Those are the matches of the filters.' );
        self::assertSame( '', $this->asked[0]['hof_applied_state'], 'Or it would count as a list on the page.' );
    }

    public function test_a_list_of_its_own_does(): void {
        SearchMatches::of( $this->page( 40, range( 1, 16 ), [ 'post__in' => range( 1, 40 ) ] ) );

        self::assertSame( range( 1, 40 ), $this->asked[0]['post__in'], 'The site only searches these.' );
    }

    public function test_nobody_counts_within_very_many(): void {
        self::assertNull( SearchMatches::of( $this->page( SearchMatches::MOST + 1, range( 1, 16 ) ) ) );
        self::assertSame( [], $this->asked, 'The page has said so already.' );

        $this->finds( range( 1, 5000 ) );
        $filtered = [ 'hof_applied_state' => [ 'color' => [ 'moss' ] ] ];
        self::assertNull( SearchMatches::of( $this->page( 2, [ 4, 8 ], $filtered ) ) );
        self::assertSame( SearchMatches::MOST + 1, $this->asked[0]['posts_per_page'], 'One more is enough to know.' );

        $this->finds( range( 1, SearchMatches::MOST ) );
        self::assertCount( SearchMatches::MOST, SearchMatches::of( $this->page( 2, [ 4, 8 ], $filtered ) ) );
    }

    public function test_nobody_searches_a_large_catalog_twice(): void {
        $this->db->query( 'WITH RECURSIVE n(i) AS (SELECT 1 UNION ALL SELECT i + 1 FROM n WHERE i < ' . SearchMatches::MOST_TO_SEARCH . ") INSERT INTO wp_posts (ID, post_type, post_status) SELECT i, 'product', 'publish' FROM n" );
        self::assertNotNull( SearchMatches::of( $this->page( 40, range( 1, 16 ) ) ) );
        $this->asked = [];

        $this->db->post( SearchMatches::MOST_TO_SEARCH + 1 );
        self::assertNull( SearchMatches::of( $this->page( 40, range( 1, 16 ) ) ) );
        self::assertSame( [], $this->asked );
    }

    /** The database can't read an empty list. */
    public function test_a_search_in_a_category_that_is_gone_asks_for_no_post_types(): void {
        $this->db->failures = [ [ 'SELECT 1', 1064 ] ];
        $page               = $this->page( 0, [], [ 'post_type' => '' ] );
        $page->is           = [ 'archive', 'tax', 'search' ];

        self::assertSame( [], SearchMatches::of( $page ) );
        self::assertCount( 1, $this->db->failures, 'The question that would fail was never asked.' );
    }

    /** Then the page lists something that WordPress would not have found. */
    public function test_nobody_knows_when_another_plugin_does_the_searching(): void {
        self::assertNull( SearchMatches::of( $this->page( 40, [ 1, 2, 777 ] ) ) );
    }

    /** HOF Pro draws the wheel, the deck and the matrix, with the numbers it is given: those of the whole shop. */
    public function test_a_facet_of_an_add_on_shows_no_number_either_when_nobody_has_counted(): void {
        $this->options['hof_facets'] = [ [ 'name' => 'brand', 'kind' => 'taxonomy', 'source' => 'pa_brand', 'display' => 'spin_the_wheel' ] ];
        Functions\when( 'wc_get_product_visibility_term_ids' )->justReturn( [] );
        $wheel = '<div class="hof-facet"><span class="hof-facet-count" data-hof-count="alder">1,700</span></div>';
        Functions\when( 'apply_filters' )->alias( static fn( $hook, $value ) => $hook === 'hof_facet_renderers' ? [ 'spin_the_wheel' => static fn(): string => $wheel ] : $value );
        $number = function ( int $found ): string {
            $GLOBALS['wp_query'] = $this->page( $found, range( 1, 16 ) );
            preg_match( '#data-hof-count="alder">([^<]*)</span></div>$#', ( new Renderer( new Resolver() ) )->render( 'brand' ), $m );
            return $m[1];
        };

        self::assertSame( '1,700', $number( 40 ) );
        self::assertSame( '', $number( SearchMatches::MOST + 1 ) );
    }
}
