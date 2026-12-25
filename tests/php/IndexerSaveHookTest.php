<?php
/**
 * @package HookedOnFacets\Tests
 */

declare(strict_types=1);

namespace HookedOnFacets\Tests;

use HookedOnFacets\Indexer;
use Brain\Monkey;
use Brain\Monkey\Functions;
use Mockery;
use Mockery\Adapter\Phpunit\MockeryPHPUnitIntegration;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * Regression guard for on_post_save() status gating: only 'publish' objects may
 * live in the index. Any other status (draft, pending, private, future,
 * auto-draft, trash) must wipe the object's rows and MUST NOT write index rows,
 * so unpublished data never surfaces through the public /filter endpoint. This
 * mirrors the bulk rebuild path's `post_status = 'publish'` filter — the
 * incremental and bulk paths must agree.
 *
 * The Indexer is `final`, so we drive the real on_post_save() and observe the
 * decision at the $wpdb layer: an unpublished save issues exactly one delete
 * (delete_object) and zero inserts, proving reindex_object() never ran.
 */
final class IndexerSaveHookTest extends TestCase {
    use MockeryPHPUnitIntegration;

    /** @var array<string, int> */
    private array $calls;

    protected function setUp(): void {
        parent::setUp();
        Monkey\setUp();

        // Facets are configured, so on_post_save() doesn't early-return.
        $this->facets( [ [ 'name' => 'brand', 'kind' => 'meta', 'source' => 'brand' ] ] );
        Functions\when( 'update_option' )->justReturn( true );
        Functions\when( 'wp_cache_delete' )->justReturn( true );
        Functions\when( 'wp_is_post_revision' )->justReturn( false );
        Functions\when( 'wp_is_post_autosave' )->justReturn( false );
        // indexed_post_types() runs its default list through this filter.
        Functions\when( 'apply_filters' )->returnArg( 2 );
        $this->stored( 'publish', 'product' );
        // Reached only if the reindex path runs — its presence in $calls would
        // itself be a failure for the unpublished cases.
        Functions\when( 'get_post_meta' )->alias( function () {
            $this->calls['get_post_meta'] = ( $this->calls['get_post_meta'] ?? 0 ) + 1;
            return [];
        } );

        $this->calls = [];
        $wpdb = Mockery::mock();
        $wpdb->prefix = 'wp_';
        foreach ( [ 'term_relationships', 'term_taxonomy', 'terms' ] as $table ) {
            $wpdb->$table = "wp_$table";
        }
        $wpdb->shouldReceive( 'get_results' )->andReturn( [] );
        $wpdb->shouldReceive( 'suppress_errors' )->andReturn( false );
        $wpdb->shouldReceive( 'get_var' )->andReturn( '1' ); // It gets the lock.
        foreach ( [ 'delete', 'insert', 'query' ] as $op ) {
            $wpdb->shouldReceive( $op )->andReturnUsing( function () use ( $op ) {
                $this->calls[ $op ] = ( $this->calls[ $op ] ?? 0 ) + 1;
                return 1;
            } );
        }
        $wpdb->shouldReceive( 'prepare' )->andReturnUsing( static fn( $sql ) => $sql );
        $GLOBALS['wpdb'] = $wpdb;
    }

    /** Configured facets; every other option falls back to its default. */
    private function facets( array $facets ): void {
        Functions\when( 'get_option' )->alias( static fn( $name, $default = false ) => $name === Indexer::OPTION_FACETS ? $facets : $default );
    }

    /** What WordPress has on file for the post, whatever hook fired. */
    private function stored( string $status, string $type ): void {
        Functions\when( 'get_post_status' )->justReturn( $status );
        Functions\when( 'get_post_type' )->justReturn( $type );
    }

    protected function tearDown(): void {
        Monkey\tearDown();
        parent::tearDown();
    }

    private function post( string $status ): \WP_Post {
        return new \WP_Post( [ 'ID' => 42, 'post_status' => $status, 'post_type' => 'product' ] );
    }

    #[DataProvider( 'unpublishedStatuses' )]
    public function test_unpublished_status_wipes_rows_and_never_indexes( string $status ): void {
        ( new Indexer() )->on_post_save( 42, $this->post( $status ), true );

        self::assertSame( 1, $this->calls['delete'] ?? 0, "'{$status}' must delete the object's index rows." );
        self::assertSame( 0, $this->calls['insert'] ?? 0, "'{$status}' must never insert index rows." );
        self::assertSame( 0, $this->calls['query'] ?? 0, "'{$status}' must never bulk-insert index rows." );
        self::assertArrayNotHasKey( 'get_post_meta', $this->calls, "'{$status}' must not enter the reindex/gather path." );
    }

    /** @return array<string, array{0: string}> */
    public static function unpublishedStatuses(): array {
        return [
            'draft'      => [ 'draft' ],
            'pending'    => [ 'pending' ],
            'private'    => [ 'private' ],
            'future'     => [ 'future' ],
            'auto-draft' => [ 'auto-draft' ],
            'trash'      => [ 'trash' ],
        ];
    }

    /**
     * Terms are saved apart from the post: WooCommerce does it after save_post,
     * which used to put a draft's rows straight back.
     */
    #[DataProvider( 'unpublishedStatuses' )]
    public function test_saving_terms_on_an_unpublished_product_does_not_index_it( string $status ): void {
        $this->facets( [ [ 'name' => 'category', 'kind' => 'taxonomy', 'source' => 'product_cat' ] ] );
        Functions\when( 'get_the_terms' )->justReturn( [ new \WP_Term( [ 'term_id' => 7, 'slug' => 'boots', 'name' => 'Boots' ] ) ] );
        Functions\when( 'is_wp_error' )->justReturn( false );
        $this->stored( $status, 'product' );

        ( new Indexer() )->on_object_terms_changed( 42, [ 7 ], [ 7 ], 'product_cat' );

        self::assertSame( 1, $this->calls['delete'] ?? 0 );
        self::assertSame( 0, $this->calls['query'] ?? 0, 'No rows for a product nobody can see.' );
    }

    public function test_a_post_type_that_is_not_indexed_stays_out_on_every_path(): void {
        Functions\when( 'get_post_meta' )->justReturn( [ 'Alder' ] );
        $this->stored( 'publish', 'attachment' );

        ( new Indexer() )->reindex_object( 42 );

        self::assertSame( 0, $this->calls['query'] ?? 0 );
    }

    /**
     * A sale changes stock without saving the post, and a product made through
     * the WooCommerce API has no price yet when save_post fires.
     */
    public function test_a_woocommerce_product_save_reindexes_the_product(): void {
        Functions\when( 'get_post_meta' )->justReturn( [ 'outofstock' ] );
        $indexer = new Indexer();
        $indexer->register_hooks();

        self::assertNotFalse( has_action( 'woocommerce_new_product', [ $indexer, 'on_product_save' ] ) );
        self::assertNotFalse( has_action( 'woocommerce_update_product', [ $indexer, 'on_product_save' ] ) );

        $indexer->on_product_save( 42 );

        self::assertSame( 1, $this->calls['delete'] ?? 0 );
        self::assertSame( 1, $this->calls['query'] ?? 0, 'The new value is written.' );
    }

    public function test_a_product_save_is_free_when_no_facets_are_configured(): void {
        $this->facets( [] );

        ( new Indexer() )->on_product_save( 42 );

        self::assertSame( [], $this->calls );
    }
}
