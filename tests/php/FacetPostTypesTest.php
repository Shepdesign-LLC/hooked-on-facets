<?php
/**
 * @package HookedOnFacets\Tests
 */

declare(strict_types=1);

namespace HookedOnFacets\Tests;

use Brain\Monkey;
use Brain\Monkey\Functions;
use HookedOnFacets\Filter\Resolver;
use HookedOnFacets\Frontend\PageLists;
use HookedOnFacets\Index\Cleanup;
use HookedOnFacets\Index\ReferencedPosts;
use HookedOnFacets\Indexer;
use HookedOnFacets\QueryHook;
use HookedOnFacets\Routing\FilterState;
use HookedOnFacets\Tests\Support\IndexDatabase;
use Mockery;
use PHPUnit\Framework\TestCase;

/**
 * Which of a site's lists a facet filters, from the index to the page: a field
 * can belong to posts and products alike, and a search looks through both.
 */
final class FacetPostTypesTest extends TestCase {
    use IndexDatabase;

    /** As version 2.0.0 saved it from its ACF, Meta Box or Pods button. */
    private const MATERIAL = [ 'name' => 'material', 'kind' => 'meta', 'source' => 'material', 'display' => 'checkbox' ];

    private const SEARCH = [ 'name' => 'search', 'kind' => 'field', 'source' => 'post_title', 'display' => 'search', 'post_type' => 'product' ];

    protected function setUp(): void {
        parent::setUp();
        Monkey\setUp();
        $this->boot_index_database();
        PageLists::reset();
        Functions\when( 'is_admin' )->justReturn( false );
        Functions\when( 'sanitize_text_field' )->alias( static fn( $s ) => trim( (string) $s ) );
        Functions\when( 'sanitize_key' )->alias( static fn( $s ) => strtolower( (string) $s ) );
        Functions\when( 'wp_unslash' )->returnArg();

        $this->options[ Indexer::OPTION_FACETS ] = [ self::MATERIAL, self::SEARCH ];
        $this->db->post( 5, 'publish', 'post', 'Oak care guide' );
        $this->db->post( 6, 'publish', 'post', 'Our new shop' );
        $this->db->post( 7, 'publish', 'page', 'Contact' );
        $this->db->post( 50, 'publish', 'product', 'Oak table' );
        $this->db->post( 51, 'publish', 'product', 'Lamp' );
        foreach ( [ 5 => 'ash', 50 => 'wood', 51 => 'steel' ] as $id => $material ) {
            $this->db->meta( $id, 'material', $material );
        }
    }

    protected function tearDown(): void {
        unset( $GLOBALS['wpdb'] );
        $_GET = [];
        FilterState::reset();
        Monkey\tearDown();
        parent::tearDown();
    }

    /** What the page that lists one post type is limited to, '' if it isn't. */
    private function listed( string $type, array $filters ): array|string {
        $_GET = [ 'hof' => $filters ];
        FilterState::reset();
        $page     = new \WP_Query();
        $page->is = $type === 'post' ? [ 'home' ] : [ 'archive', 'post_type_archive' ];
        $page->set( 'post_type', $type );
        ( new QueryHook( new Resolver() ) )->on_pre_get_posts( $page );
        $ids = $page->get( 'post__in' );
        if ( is_array( $ids ) ) {
            sort( $ids );
        }
        return $ids;
    }

    public function test_a_field_of_posts_and_products_filters_the_blog_and_the_shop(): void {
        ( new Indexer() )->reindex_all();

        self::assertSame( [ 50 ], $this->listed( 'product', [ 'material' => [ 'wood' ] ] ) );
        self::assertSame( [ 5 ], $this->listed( 'post', [ 'material' => [ 'ash' ] ] ) );
        self::assertSame( '', $this->listed( 'page', [ 'material' => [ 'wood' ] ] ), 'No page has a material, so the filter says nothing about them.' );
    }

    public function test_so_it_does_once_the_first_page_gets_a_value(): void {
        ( new Indexer() )->reindex_all();
        $this->db->meta( 7, 'material', 'wood' );

        ( new Indexer() )->reindex_object( 7 );

        self::assertSame( [ 7, 50 ], $this->listed( 'page', [ 'material' => [ 'wood' ] ] ) );
    }

    public function test_a_field_nobody_had_filled_in_filters_only_the_lists_of_what_gets_a_value(): void {
        $this->options[ Indexer::OPTION_FACETS ][] = [ 'name' => 'finish', 'source' => 'finish' ] + self::MATERIAL;
        ( new Indexer() )->reindex_all();
        $this->db->meta( 50, 'finish', 'matte' );

        ( new Indexer() )->reindex_object( 50 );

        self::assertSame( [ 50 ], $this->listed( 'product', [ 'finish' => [ 'matte' ] ] ) );
        self::assertSame( '', $this->listed( 'post', [ 'finish' => [ 'matte' ] ] ) );
    }

    public function test_after_an_update_it_filters_every_list_until_the_index_was_looked_through(): void {
        // As version 2.0.0 left it.
        $this->db->query( "INSERT INTO wp_hof_index (object_id, facet_name, facet_value) VALUES (5, 'material', 'ash'), (50, 'material', 'wood')" );
        self::assertSame( [ 50 ], $this->listed( 'product', [ 'material' => [ 'wood' ] ] ) );
        self::assertSame( [ 50 ], $this->listed( 'page', [ 'material' => [ 'wood' ] ] ) );

        Functions\when( 'wp_doing_cron' )->justReturn( true );
        ( new Cleanup( new Indexer(), new ReferencedPosts( new Indexer() ) ) )->maybe_run();

        self::assertSame( [ 50 ], $this->listed( 'product', [ 'material' => [ 'wood' ] ] ) );
        self::assertSame( '', $this->listed( 'page', [ 'material' => [ 'wood' ] ] ) );
    }

    public function test_a_shopper_never_waits_for_the_answer(): void {
        ( new Indexer() )->reindex_all();
        $GLOBALS['wpdb'] = Mockery::mock(); // Any call to it fails.

        self::assertEqualsCanonicalizing( [ 'post', 'product' ], Indexer::facet_post_types( self::MATERIAL ) );
    }

    /** The admin says so: "Everywhere, all post types". */
    public function test_a_search_finds_every_post_type_whatever_it_was_made_for(): void {
        ( new Indexer() )->reindex_all();
        self::assertSame( [ 5, 50 ], $this->listed( 'post', [ 'search' => 'oak' ] ) );
        self::assertSame( [ 5, 50 ], $this->listed( 'product', [ 'search' => 'oak' ] ) );

        $this->db->post( 6, 'publish', 'post', 'Our new oak' );
        ( new Indexer() )->reindex_object( 6 );
        self::assertSame( [ 5, 6, 50 ], $this->listed( 'post', [ 'search' => 'oak' ] ) );
    }
}
