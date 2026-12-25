<?php
/**
 * @package HookedOnFacets\Tests
 */

declare(strict_types=1);

namespace HookedOnFacets\Tests;

use Brain\Monkey;
use Brain\Monkey\Functions;
use HookedOnFacets\Api\RestController;
use HookedOnFacets\Filter\Resolver;
use HookedOnFacets\Indexer;
use Mockery;
use Mockery\Adapter\Phpunit\MockeryPHPUnitIntegration;
use PHPUnit\Framework\TestCase;

/**
 * "Does the index need a rebuild?" is answered from what the index was built
 * for, so the answer survives a page refresh and an undone edit clears it.
 */
final class IndexerStaleTest extends TestCase {
    use MockeryPHPUnitIntegration;

    /** @var array<string, mixed> */
    private array $options = [];

    /** IDs each successive "next batch of posts" query returns. */
    private array $batches = [];

    protected function setUp(): void {
        parent::setUp();
        Monkey\setUp();
        $this->options = [];
        $this->batches = [];

        Functions\when( 'sanitize_key' )->alias( static fn( $k ) => strtolower( (string) preg_replace( '/[^a-zA-Z0-9_\-]/', '', (string) $k ) ) );
        Functions\when( 'sanitize_text_field' )->alias( static fn( $v ) => trim( (string) $v ) );
        Functions\when( 'wp_json_encode' )->alias( static fn( $data ) => json_encode( $data ) );
        // A run of no seconds is one chunk, so a job can be looked at half way.
        Functions\when( 'apply_filters' )->alias( static fn( $hook, $value ) => $hook === 'hof_reindex_run_seconds' ? 0.0 : $value );
        Functions\when( 'wp_generate_uuid4' )->justReturn( 'job-1' );
        Functions\when( 'wp_unschedule_hook' )->justReturn( 0 );
        Functions\when( 'wp_cache_delete' )->justReturn( true );
        Functions\when( 'maybe_unserialize' )->returnArg();
        Functions\stubTranslationFunctions();
        Functions\when( 'wp_schedule_single_event' )->justReturn( true );
        Functions\when( 'get_option' )->alias( fn( $name, $default = false ) => $this->options[ $name ] ?? $default );
        Functions\when( 'update_option' )->alias( function ( $name, $value ) {
            $this->options[ $name ] = $value;
            return true;
        } );

        $wpdb                     = Mockery::mock();
        $wpdb->prefix             = 'wp_';
        $wpdb->posts              = 'wp_posts';
        $wpdb->options            = 'wp_options';
        $wpdb->terms              = 'wp_terms';
        $wpdb->term_taxonomy      = 'wp_term_taxonomy';
        $wpdb->term_relationships = 'wp_term_relationships';
        $wpdb->shouldReceive( 'prepare' )->andReturnUsing( static fn( $sql ) => $sql );
        $wpdb->shouldReceive( 'query' )->andReturn( 1 );
        $wpdb->shouldReceive( 'get_results' )->andReturn( [] );
        $wpdb->shouldReceive( 'get_var' )->andReturnUsing( fn() => (string) count( array_merge( ...( $this->batches ?: [ [] ] ) ) ) );
        $wpdb->shouldReceive( 'get_col' )->andReturnUsing( fn() => array_shift( $this->batches ) ?? [] );
        $GLOBALS['wpdb'] = $wpdb;
    }

    protected function tearDown(): void {
        unset( $GLOBALS['wpdb'] );
        Monkey\tearDown();
        parent::tearDown();
    }

    private function facet( array $over = [] ): array {
        return $over + [ 'name' => 'brand', 'kind' => 'taxonomy', 'source' => 'pa_brand', 'display' => 'checkbox' ];
    }

    /** Save through the REST route, the way the admin does, and report its verdict. */
    private function save( array $facets ): string {
        $controller = new RestController( new Resolver(), new Indexer() );
        return $controller->save_facets( new \WP_REST_Request( [ 'facets' => $facets ] ) )->get_data()['reindex'];
    }

    private function stale(): bool {
        return ( new Indexer() )->is_stale();
    }

    public function test_a_new_install_has_nothing_to_rebuild(): void {
        self::assertFalse( $this->stale() );
    }

    public function test_the_first_facet_needs_a_rebuild_until_one_runs(): void {
        self::assertSame( 'needed', $this->save( [ $this->facet() ] ) );
        self::assertSame( 'needed', $this->save( [ $this->facet() ] ), 'Saving again does not build the index.' );
        self::assertTrue( $this->stale(), 'Still true for the next page load.' );

        ( new Indexer() )->reindex_all();

        self::assertFalse( $this->stale() );
        self::assertSame( 'none', $this->save( [ $this->facet() ] ) );
    }

    public function test_changes_the_index_depends_on_need_a_rebuild(): void {
        $this->save( [ $this->facet() ] );
        ( new Indexer() )->reindex_all();

        foreach ( [
            'another source'    => [ $this->facet( [ 'source' => 'pa_maker' ] ) ],
            'a second facet'    => [ $this->facet(), $this->facet( [ 'name' => 'color' ] ) ],
            'date range'        => [ $this->facet( [ 'display' => 'date_range' ] ) ],
            'a tree of parents' => [ $this->facet( [ 'display' => 'hierarchy' ] ) ],
            'another post type' => [ $this->facet( [ 'post_type' => 'post' ] ) ],
        ] as $what => $facets ) {
            self::assertSame( 'needed', $this->save( $facets ), $what );
        }

        self::assertSame( 'none', $this->save( [ $this->facet() ] ), 'Undoing the change clears it.' );
    }

    public function test_only_the_changed_facet_is_out_of_date(): void {
        $color = $this->facet( [ 'name' => 'color', 'source' => 'pa_color' ] );
        $this->save( [ $this->facet(), $color ] );
        ( new Indexer() )->reindex_all();

        $this->save( [ $this->facet( [ 'source' => 'pa_maker' ] ), $color ] );

        self::assertSame( [ 'brand' => 'stale', 'color' => 'current' ], ( new Indexer() )->build_states() );
    }

    public function test_a_removed_facet_needs_nothing_until_it_comes_back(): void {
        $this->save( [ $this->facet() ] );
        ( new Indexer() )->reindex_all();

        self::assertSame( 'none', $this->save( [] ), 'No query reads the rows it leaves behind.' );
        self::assertSame( 'needed', $this->save( [ $this->facet() ] ), 'Products saved in between have no rows for it.' );
    }

    public function test_facets_that_own_no_rows_never_ask_for_a_rebuild(): void {
        self::assertSame( 'none', $this->save( [
            [ 'name' => 'pages', 'kind' => 'view', 'display' => 'pagination' ],
            [ 'name' => 'ask', 'kind' => 'view', 'display' => 'ask' ],
        ] ) );
    }

    public function test_labels_order_and_display_settings_do_not(): void {
        $color = $this->facet( [ 'name' => 'color', 'source' => 'pa_color' ] );
        $this->save( [ $this->facet(), $color ] );
        ( new Indexer() )->reindex_all();

        self::assertSame( 'none', $this->save( [
            [ 'display' => 'radio' ] + $color,
            $this->facet( [ 'label' => 'Maker', 'settings' => [ 'match' => 'all' ] ] ),
        ] ) );
    }

    public function test_a_search_covers_every_post_type_so_moving_it_does_not(): void {
        $search = $this->facet( [ 'kind' => 'field', 'source' => 'post_title', 'display' => 'search', 'post_type' => 'product' ] );
        $this->save( [ $search ] );
        ( new Indexer() )->reindex_all();

        self::assertSame( 'none', $this->save( [ [ 'post_type' => 'post' ] + $search ] ) );
        self::assertSame( 'needed', $this->save( [ [ 'display' => 'dropdown' ] + $search ] ), 'A dropdown is for products alone.' );
    }

    public function test_a_background_job_counts_only_once_its_last_chunk_is_done(): void {
        $this->save( [ $this->facet() ] );
        $this->batches = [ range( 1, 50 ), range( 51, 60 ) ];
        $indexer       = new Indexer();

        $indexer->queue_reindex_all( 50 );
        self::assertTrue( $this->stale() );
        $indexer->run_background_chunk( 'job-1' );
        self::assertTrue( $this->stale() );
        $indexer->run_background_chunk( 'job-1' );
        self::assertFalse( $this->stale() );
    }

    public function test_facets_changed_during_a_job_still_need_a_rebuild(): void {
        $this->save( [ $this->facet() ] );
        $this->batches = [ range( 1, 50 ), range( 51, 60 ) ];
        $indexer       = new Indexer();

        $indexer->queue_reindex_all( 50 );
        $indexer->run_background_chunk( 'job-1' );
        $this->save( [ $this->facet( [ 'source' => 'pa_maker' ] ) ] );
        $indexer->run_background_chunk( 'job-1' );

        self::assertTrue( $this->stale(), 'The first chunk was built for the old source.' );
    }

    public function test_a_facet_changed_and_changed_back_during_a_job_still_needs_one(): void {
        $this->save( [ $this->facet() ] );
        $this->batches = [ range( 1, 50 ), range( 51, 100 ), range( 101, 110 ) ];
        $indexer       = new Indexer();

        $indexer->queue_reindex_all( 50 );
        $indexer->run_background_chunk( 'job-1' );
        $this->save( [ $this->facet( [ 'source' => 'pa_maker' ] ) ] );
        $indexer->run_background_chunk( 'job-1' );
        $this->save( [ $this->facet() ] );
        $indexer->run_background_chunk( 'job-1' );

        self::assertTrue( $this->stale(), 'The second chunk was built for another source.' );
    }

    public function test_an_interrupted_rebuild_changes_nothing_about_the_answer(): void {
        $this->save( [ $this->facet() ] );
        ( new Indexer() )->reindex_all();
        $this->batches = [ range( 1, 50 ), range( 51, 60 ) ];

        ( new Indexer() )->queue_reindex_all( 50 );

        self::assertFalse( $this->stale(), 'Every row is still there, old or new, and both read the same source.' );
    }

    public function test_hiding_sold_out_products_needs_one(): void {
        $this->save( [ $this->facet() ] );
        ( new Indexer() )->reindex_all();

        $this->options['woocommerce_hide_out_of_stock_items'] = 'yes';

        self::assertTrue( $this->stale(), 'They are still in the index, and counted.' );
    }

    public function test_an_index_from_before_fingerprints_is_trusted_except_for_trees(): void {
        $this->options[ Indexer::OPTION_FACETS ] = [ $this->facet() ];
        self::assertFalse( $this->stale(), 'An update must not ask every store to rebuild.' );

        $this->options[ Indexer::OPTION_FACETS ] = [ $this->facet( [ 'display' => 'hierarchy' ] ) ];
        self::assertTrue( $this->stale(), 'Older versions left parents out of the index.' );
        self::assertSame( 'needed', $this->save( [ $this->facet( [ 'display' => 'hierarchy', 'label' => 'Shop by brand' ] ) ] ) );
    }
}
