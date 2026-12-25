<?php
/**
 * @package HookedOnFacets\Tests
 */

declare(strict_types=1);

namespace HookedOnFacets\Tests;

use Brain\Monkey;
use HookedOnFacets\Index\ReferencedPosts;
use HookedOnFacets\Indexer;
use HookedOnFacets\Tests\Support\IndexDatabase;
use Mockery;
use Mockery\Adapter\Phpunit\MockeryPHPUnitIntegration;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * A relationship field holds the IDs of other posts, and the facet shows their
 * titles. Everybody can read those, so only published posts may lend theirs,
 * and the facet has to follow when that changes.
 */
final class ReferencedPostsTest extends TestCase {
    use IndexDatabase;
    use MockeryPHPUnitIntegration;

    private const AUTUMN = 901;
    private const SPRING = 902;

    protected function setUp(): void {
        parent::setUp();
        Monkey\setUp();
        $this->boot_index_database();
        $this->options[ Indexer::OPTION_FACETS ] = [
            [ 'name' => 'collection', 'kind' => 'meta', 'source' => 'collection', 'display' => 'checkbox', 'settings' => [ 'resolve' => 'post' ] ],
        ];
        $this->db->post( self::AUTUMN, 'draft', 'collection', 'Autumn secret' );
        $this->db->post( self::SPRING, 'publish', 'collection', 'Spring range' );

        // The ways fields store what they point to.
        foreach ( [
            1 => '901',
            2 => serialize( [ '901', '902' ] ),
            3 => serialize( [ 901 ] ),
            4 => '902, 901',
            5 => '902',
        ] as $id => $value ) {
            $this->db->post( $id );
            $this->db->meta( $id, 'collection', $value );
        }
        ( new Indexer() )->reindex_all();
    }

    protected function tearDown(): void {
        unset( $GLOBALS['wpdb'] );
        Monkey\tearDown();
        parent::tearDown();
    }

    /** Give a collection another status and title, and tell the plugin as WordPress does. */
    private function save( int $id, string $status, string $title, string $type = 'collection' ): void {
        $before = get_post( $id );
        $this->db->post( $id, $status, $type, $title );
        $sync = new ReferencedPosts( new Indexer() );
        if ( $type === 'attachment' ) {
            $sync->on_attachment_updated( $id, get_post( $id ), $before );
            return;
        }
        $sync->on_status_change( $status, $before->post_status, get_post( $id ) );
        $sync->on_post_updated( $id, get_post( $id ), $before );
    }

    /** What the facet offers: label => products. */
    private function offered(): array {
        $out = [];
        foreach ( $this->db->get_results( "SELECT facet_display, object_id FROM wp_hof_index WHERE facet_name = 'collection' ORDER BY facet_display, object_id" ) as $row ) {
            $out[ $row['facet_display'] ][] = (int) $row['object_id'];
        }
        return $out;
    }

    // ── whose title may be shown ─────────────────────────────────────────

    #[DataProvider( 'unpublished_statuses' )]
    public function test_an_unpublished_post_lends_no_title( string $status ): void {
        $this->db->post( self::AUTUMN, $status, 'collection', 'Autumn secret' );

        ( new Indexer() )->reindex_all();
        self::assertSame( [ 'Spring range' => [ 2, 4, 5 ] ], $this->offered(), 'A rebuild.' );

        ( new Indexer() )->reindex_object( 1 );
        ( new Indexer() )->reindex_object( 2 );
        self::assertSame( [ 'Spring range' => [ 2, 4, 5 ] ], $this->offered(), 'A saved product.' );
    }

    /** @return array<string, array{0: string}> */
    public static function unpublished_statuses(): array {
        return array_combine( $s = [ 'draft', 'pending', 'private', 'future', 'trash' ], array_map( static fn( $status ) => [ $status ], $s ) );
    }

    public function test_a_file_from_the_media_library_does(): void {
        $this->db->post( self::AUTUMN, 'inherit', 'attachment', 'Size chart' );

        ( new Indexer() )->reindex_all();

        self::assertSame( [ 1, 2, 3, 4 ], $this->offered()['Size chart'] );
    }

    // ── following it ─────────────────────────────────────────────────────

    #[DataProvider( 'unfinished_statuses' )]
    public function test_once_published_it_is_offered_however_the_field_stores_it( string $status ): void {
        $this->db->post( self::AUTUMN, $status, 'collection', 'Autumn secret' );

        $this->save( self::AUTUMN, 'publish', 'Autumn range' );

        self::assertSame( [ 'Autumn range' => [ 1, 2, 3, 4 ], 'Spring range' => [ 2, 4, 5 ] ], $this->offered() );
    }

    /** @return array<string, array{0: string}> */
    public static function unfinished_statuses(): array {
        return [
            'a draft' => [ 'draft' ],
            // Other products in the file can point to it already.
            "a placeholder of WooCommerce's import" => [ 'importing' ],
        ];
    }

    public function test_an_unpublished_one_is_gone_at_once(): void {
        $version = $this->options['hof_index_version'];

        $this->save( self::SPRING, 'private', 'Spring range' );

        self::assertSame( [], $this->offered() );
        self::assertGreaterThan( $version, $this->options['hof_index_version'], 'Remembered results still have it.' );
    }

    public function test_so_is_one_that_was_deleted(): void {
        ( new ReferencedPosts( new Indexer() ) )->on_post_deleted( self::SPRING );

        self::assertSame( [], $this->offered() );
    }

    public function test_one_the_database_will_not_let_go_makes_the_index_ask_for_a_reindex(): void {
        $this->db->failures = array_fill( 0, 3, [ 'DELETE', 1205 ] );

        $this->save( self::SPRING, 'private', 'Spring range' );

        self::assertTrue( ( new Indexer() )->is_stale() );
    }

    public function test_a_new_title_is_shown_at_once(): void {
        $this->save( self::SPRING, 'publish', 'Spring and summer' );

        self::assertSame( [ 'Spring and summer' => [ 2, 4, 5 ] ], $this->offered() );
    }

    public function test_a_new_title_of_a_draft_stays_private(): void {
        $this->save( self::AUTUMN, 'draft', 'Autumn, still secret' );

        self::assertSame( [ 'Spring range' => [ 2, 4, 5 ] ], $this->offered() );
    }

    public function test_a_file_follows_too(): void {
        $this->db->post( self::AUTUMN, 'inherit', 'attachment', 'Size chart' );
        ( new Indexer() )->reindex_all();

        $this->save( self::AUTUMN, 'inherit', 'Size guide', 'attachment' );
        self::assertSame( [ 1, 2, 3, 4 ], $this->offered()['Size guide'] );

        $this->save( self::AUTUMN, 'trash', 'Size guide', 'attachment' );
        self::assertSame( [ 'Spring range' ], array_keys( $this->offered() ) );
    }

    public function test_one_that_very_many_products_point_to_asks_for_a_reindex(): void {
        foreach ( range( 1000, 1200 ) as $id ) {
            $this->db->post( $id );
            $this->db->meta( $id, 'collection', '901' );
        }
        ( new Indexer() )->reindex_all();
        self::assertFalse( ( new Indexer() )->is_stale() );

        $this->save( self::AUTUMN, 'publish', 'Autumn range' );

        self::assertTrue( ( new Indexer() )->is_stale(), 'Better to say so than to hold up the screen for minutes.' );
        ( new Indexer() )->reindex_all();
        self::assertSame( [ 205, false ], [ count( $this->offered()['Autumn range'] ), ( new Indexer() )->is_stale() ] );
    }

    // ── what it costs ────────────────────────────────────────────────────

    /** Every way this class can be called, for one post. */
    private function everything_happens(): void {
        $before = new \WP_Post( [ 'ID' => 7, 'post_status' => 'draft', 'post_title' => 'Old', 'post_type' => 'post' ] );
        $after  = new \WP_Post( [ 'ID' => 7, 'post_status' => 'publish', 'post_title' => 'New', 'post_type' => 'post' ] );
        $sync   = new ReferencedPosts( new Indexer() );
        $sync->on_status_change( 'publish', 'draft', $after );
        $sync->on_status_change( 'draft', 'publish', $before );
        $sync->on_post_updated( 7, $after, $before );
        $sync->on_attachment_updated( 7, $after, $before );
        $sync->on_post_deleted( 7 );
    }

    public function test_a_store_without_such_a_facet_pays_nothing(): void {
        $this->options[ Indexer::OPTION_FACETS ] = [
            [ 'name' => 'color', 'kind' => 'taxonomy', 'source' => 'pa_color', 'display' => 'checkbox' ],
            [ 'name' => 'maker', 'kind' => 'meta', 'source' => 'maker', 'display' => 'checkbox', 'settings' => [ 'resolve' => 'user' ] ],
            [ 'name' => 'sku', 'kind' => 'meta', 'source' => '_sku', 'display' => 'search', 'settings' => [] ],
        ];
        $GLOBALS['wpdb'] = Mockery::mock(); // Any call to it fails.

        $this->everything_happens();

        $this->addToAssertionCount( 1 );
    }

    public function test_neither_does_a_post_that_was_only_just_made(): void {
        $GLOBALS['wpdb'] = Mockery::mock();
        $sync            = new ReferencedPosts( new Indexer() );

        foreach ( [ 'by code' => 'new', 'in the editor' => 'auto-draft' ] as $status ) {
            $sync->on_status_change( 'publish', $status, new \WP_Post( [ 'ID' => 7 ] ) );
        }

        $this->addToAssertionCount( 1 );
    }

    public function test_it_listens_to_every_way_a_post_changes(): void {
        $sync = new ReferencedPosts( new Indexer() );
        $sync->register_hooks();

        foreach ( [
            'transition_post_status' => 'on_status_change',
            'post_updated'           => 'on_post_updated',
            'attachment_updated'     => 'on_attachment_updated',
            'deleted_post'           => 'on_post_deleted',
        ] as $hook => $method ) {
            self::assertNotFalse( has_action( $hook, [ $sync, $method ] ), $hook );
        }
    }
}
