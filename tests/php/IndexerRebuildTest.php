<?php
/**
 * @package HookedOnFacets\Tests
 */

declare(strict_types=1);

namespace HookedOnFacets\Tests;

use Brain\Monkey;
use Brain\Monkey\Functions;
use HookedOnFacets\Filter\Resolver;
use HookedOnFacets\Indexer;
use HookedOnFacets\Tests\Support\IndexDatabase;
use Mockery\Adapter\Phpunit\MockeryPHPUnitIntegration;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * A rebuild on a store with shoppers in it. It used to empty the index first,
 * so every filter showed "no products" until the last chunk was done, and for
 * good when a chunk died.
 */
final class IndexerRebuildTest extends TestCase {
    use IndexDatabase;
    use MockeryPHPUnitIntegration;

    private const ALDER = 11;
    private const ORIN  = 12;

    protected function setUp(): void {
        parent::setUp();
        Monkey\setUp();
        $this->boot_index_database();
        $this->options[ Indexer::OPTION_FACETS ] = [
            [ 'name' => 'brand', 'kind' => 'taxonomy', 'source' => 'pa_brand', 'display' => 'checkbox' ],
            [ 'name' => 'title', 'kind' => 'field', 'source' => 'post_title', 'display' => 'search' ],
        ];
        $this->db->term( self::ALDER, 'alder', 'pa_brand' );
        $this->db->term( self::ORIN, 'orin', 'pa_brand' );
        foreach ( range( 1, 120 ) as $id ) {
            $this->db->post( $id, title: "Boot $id" );
            $this->db->file_under( $id, [ self::ALDER ] );
        }
        ( new Indexer() )->reindex_all();
    }

    protected function tearDown(): void {
        unset( $GLOBALS['wpdb'] );
        Monkey\tearDown();
        parent::tearDown();
    }

    /** Let the scheduler run once, the way Action Scheduler or WP-Cron would. */
    private function tick(): void {
        ( new Indexer() )->run_background_chunk( (string) array_shift( $this->scheduled ) );
    }

    private function state(): array {
        return ( new Indexer() )->background_state();
    }

    public function test_shoppers_find_every_product_while_a_rebuild_runs(): void {
        foreach ( range( 1, 120 ) as $id ) {
            $this->db->file_under( $id, [ self::ORIN ] );
        }

        ( new Indexer() )->queue_reindex_all( 50 );
        self::assertCount( 120, $this->db->indexed( 'brand', 'alder' ), 'Queued, not started: nothing has changed for shoppers.' );

        $this->tick();
        self::assertSame( range( 51, 120 ), $this->db->indexed( 'brand', 'alder' ) );
        self::assertSame( range( 1, 50 ), $this->db->indexed( 'brand', 'orin' ), 'Every product is in one of the two, none in neither.' );

        $this->tick();
        $this->tick();
        self::assertSame( [], $this->db->indexed( 'brand', 'alder' ) );
        self::assertSame( range( 1, 120 ), $this->db->indexed( 'brand', 'orin' ) );
        self::assertFalse( $this->state()['running'] );
        self::assertSame( [], $this->scheduled );
    }

    public function test_old_rows_and_new_ones_change_places_in_one_step(): void {
        $seen = [];
        $this->db->before = static function ( string $sql ) use ( &$seen ): void {
            $seen[] = strtok( trim( $sql ), ' ' );
        };

        ( new Indexer() )->queue_reindex_all( 200 );
        $this->tick();

        self::assertSame( [ 'START', 'DELETE', 'INSERT', 'COMMIT' ], $seen );
    }

    /** Any sooner, and what others still read from the old rows is remembered as new. */
    public function test_the_version_goes_up_once_others_see_the_new_rows(): void {
        ( new Indexer() )->queue_reindex_all( 200 );
        $old  = get_option( Resolver::VERSION_OPTION );
        $seen = [];
        $this->db->before = static function ( string $sql ) use ( &$seen ): void {
            if ( $sql === 'COMMIT' ) {
                $seen[] = get_option( Resolver::VERSION_OPTION );
            }
        };

        $this->tick();

        self::assertSame( [ $old ], $seen );
        self::assertGreaterThan( $old, get_option( Resolver::VERSION_OPTION ) );
    }

    public function test_a_product_saved_during_a_rebuild_is_listed_once(): void {
        ( new Indexer() )->queue_reindex_all( 200 );
        $this->db->file_under( 60, [ self::ORIN ] );
        ( new Indexer() )->reindex_object( 60 );
        $this->tick();

        self::assertSame( [ 60 ], $this->db->indexed( 'brand', 'orin' ) );
        self::assertCount( 119, $this->db->indexed( 'brand', 'alder' ) );
    }

    /**
     * Index the products for the first time, and let $save happen in another
     * request once the batch has read product 60. That request meets MySQL's
     * locks: its INSERT waits until the batch is done, and its DELETE too when
     * it finds a row of the product.
     */
    private function save_during_the_first_indexing( callable $save ): void {
        $this->db->query( 'DELETE FROM wp_hof_index' );
        $request          = new \Fiber( $save );
        $this->db->before = function ( string $sql ) use ( $request ): void {
            if ( \Fiber::getCurrent() !== $request ) {
                if ( str_starts_with( $sql, 'INSERT' ) && str_contains( $sql, "'alder'" ) ) {
                    $request->start();
                }
            } elseif ( str_starts_with( $sql, 'INSERT' ) || $this->db->get_var( 'SELECT 1 FROM wp_hof_index WHERE object_id = 60' ) !== null ) {
                \Fiber::suspend();
            }
        };

        ( new Indexer() )->queue_reindex_types( [ 'product' ], 200 );
        $this->tick();

        $this->db->before = null;
        if ( $request->isSuspended() ) {
            $request->resume();
        }
    }

    public function test_a_product_saved_during_its_first_indexing_has_only_its_new_values(): void {
        $this->save_during_the_first_indexing( function (): void {
            $this->db->file_under( 60, [ self::ORIN ] );
            ( new Indexer() )->reindex_object( 60 );
        } );

        self::assertSame( [ 60 ], $this->db->indexed( 'brand', 'orin' ) );
        self::assertSame( array_values( array_diff( range( 1, 120 ), [ 60 ] ) ), $this->db->indexed( 'brand', 'alder' ) );
        self::assertSame( '0', $this->db->get_var( "SELECT COUNT(*) FROM wp_hof_index WHERE object_type <> 'post'" ), 'Nothing is left of what the save waited for.' );
    }

    public function test_one_withdrawn_during_its_first_indexing_stays_out(): void {
        $this->save_during_the_first_indexing( function (): void {
            $this->db->post( 60, 'draft' );
            ( new Indexer() )->reindex_object( 60 );
        } );

        self::assertSame( array_values( array_diff( range( 1, 120 ), [ 60 ] ) ), $this->db->indexed( 'brand', 'alder' ) );
    }

    public function test_so_does_one_withdrawn_just_before_its_batch_is_written(): void {
        $this->db->before = function ( string $sql ): void {
            if ( $sql === 'START TRANSACTION' ) {
                $this->db->before = null;
                $this->db->post( 60, 'draft' );
                ( new Indexer() )->reindex_object( 60 );
            }
        };

        ( new Indexer() )->queue_reindex_types( [ 'product' ], 200 );
        $this->tick();

        self::assertSame( array_values( array_diff( range( 1, 120 ), [ 60 ] ) ), $this->db->indexed( 'brand', 'alder' ) );
    }

    public function test_the_last_chunk_removes_what_is_gone(): void {
        $this->db->post( 7, 'draft' );
        $this->db->post( 8, 'publish', 'dealer' );
        $this->db->query( 'DELETE FROM wp_posts WHERE ID = 9' );

        ( new Indexer() )->reindex_all();

        self::assertSame( array_values( array_diff( range( 1, 120 ), [ 7, 8, 9 ] ) ), $this->db->indexed( 'brand', 'alder' ) );
    }

    public function test_an_open_admin_screen_moves_a_job_along_that_nothing_else_starts(): void {
        foreach ( range( 1, 120 ) as $id ) {
            $this->db->file_under( $id, [ self::ORIN ] );
        }
        ( new Indexer() )->queue_reindex_all( 50 );

        ( new Indexer() )->nudge_background_job();
        self::assertSame( 0, $this->state()['done_posts'], 'The scheduler gets its chance first.' );

        foreach ( [ 10, 2, 2 ] as $round => $seconds ) {
            $this->options[ Indexer::BACKGROUND_STATE_OPTION ]['updated_at'] = time() - $seconds;
            ( new Indexer() )->nudge_background_job();
            self::assertSame( [ 50, 100, 120 ][ $round ], $this->state()['done_posts'] );
        }
        self::assertFalse( $this->state()['running'] );
        self::assertSame( range( 1, 120 ), $this->db->indexed( 'brand', 'orin' ) );
    }

    public function test_a_batch_that_ended_two_requests_does_not_take_the_screen_down_again(): void {
        ( new Indexer() )->queue_reindex_all( 50 );
        // What two tries leave behind when PHP runs out of memory in them.
        $this->options[ Indexer::BACKGROUND_STATE_OPTION ] = [ 'nudged' => 2, 'nudged_at' => 0, 'updated_at' => time() - 60 ]
            + $this->options[ Indexer::BACKGROUND_STATE_OPTION ];

        ( new Indexer() )->nudge_background_job();

        self::assertSame( 0, $this->state()['done_posts'] );
        self::assertTrue( $this->state()['running'], 'Until it times out, the scheduler may still do it.' );
    }

    public function test_switching_on_a_post_type_leaves_the_rest_alone(): void {
        $this->db->post( 500, 'publish', 'dealer' );
        $this->db->file_under( 500, [ self::ORIN ] );
        $this->db->post( 7, 'draft' );
        $this->options[ Indexer::OPTION_POST_TYPES ] = [ 'product', 'dealer' ];

        ( new Indexer() )->queue_reindex_types( [ 'dealer' ], 50 );
        $this->tick();

        self::assertSame( [ 500 ], $this->db->indexed( 'brand', 'orin' ) );
        self::assertCount( 120, $this->db->indexed( 'brand', 'alder' ) );
    }

    /**
     * The owner switches a post type off in another request while batch $batch
     * is being written. This one still remembers what was on when it began.
     *
     * @param string[] $on What stays switched on.
     */
    private function switch_off_during( int $batch, string $off, array $on ): void {
        $this->db->before = function ( string $sql ) use ( &$batch, $off, $on ): void {
            if ( $sql === 'START TRANSACTION' && --$batch === 0 ) {
                $this->db->option( Indexer::OPTION_POST_TYPES, $on );
                ( new Indexer() )->delete_post_type_rows( $off );
            }
        };
    }

    public function test_a_post_type_switched_off_during_its_first_indexing_stays_out(): void {
        foreach ( range( 501, 620 ) as $id ) {
            $this->db->post( $id, 'publish', $id % 2 ? 'dealer' : 'venue' );
            $this->db->file_under( $id, [ self::ORIN ] );
        }
        $this->options[ Indexer::OPTION_POST_TYPES ] = [ 'product', 'dealer', 'venue' ];
        $this->run_seconds                           = 30.0;
        $this->switch_off_during( 2, 'dealer', [ 'product', 'venue' ] );

        ( new Indexer() )->queue_reindex_types( [ 'dealer', 'venue' ], 50 );
        $this->tick();

        self::assertSame( range( 502, 620, 2 ), $this->db->indexed( 'brand', 'orin' ), 'The other one goes on.' );
        self::assertFalse( $this->state()['running'] );
        self::assertCount( 120, $this->db->indexed( 'brand', 'alder' ) );
    }

    public function test_a_job_is_over_when_its_only_post_type_is_switched_off(): void {
        foreach ( range( 501, 620 ) as $id ) {
            $this->db->post( $id, 'publish', 'dealer' );
            $this->db->file_under( $id, [ self::ORIN ] );
        }
        $this->options[ Indexer::OPTION_POST_TYPES ] = [ 'product', 'dealer' ];
        ( new Indexer() )->queue_reindex_types( [ 'dealer' ], 50 );
        $this->tick();

        $this->options[ Indexer::OPTION_POST_TYPES ] = [ 'product' ];
        ( new Indexer() )->delete_post_type_rows( 'dealer' );
        $this->tick();

        self::assertSame( [ [], false, [] ], [ $this->db->indexed( 'brand', 'orin' ), $this->state()['running'], $this->scheduled ] );
    }

    public function test_a_post_type_switched_off_during_a_full_rebuild_stays_out_too(): void {
        $this->db->post( 60, 'publish', 'dealer' );
        $this->options[ Indexer::OPTION_POST_TYPES ] = [ 'product', 'dealer' ];
        $this->switch_off_during( 1, 'dealer', [ 'product' ] );

        ( new Indexer() )->reindex_all();

        self::assertSame( array_values( array_diff( range( 1, 120 ), [ 60 ] ) ), $this->db->indexed( 'brand', 'alder' ) );
    }

    public function test_the_rows_of_one_switched_off_go_or_the_index_asks_for_a_reindex(): void {
        $this->db->failures = [ [ 'DELETE i FROM', 1213 ] ];
        ( new Indexer() )->delete_post_type_rows( 'product' );
        self::assertSame( [ [], false ], [ $this->db->indexed( 'brand', 'alder' ), ( new Indexer() )->is_stale() ] );

        $this->db->failures = array_fill( 0, 3, [ 'DELETE i FROM', 1213 ] );
        ( new Indexer() )->delete_post_type_rows( 'product' );
        self::assertTrue( ( new Indexer() )->is_stale() );
    }

    /**
     * Results are remembered by the version of the index. A number that comes
     * back brings the results of its first time with it.
     */
    public function test_a_rebuild_counts_on_from_what_others_saved_meanwhile(): void {
        $this->run_seconds = 30.0;
        $this->db->before  = function ( string $sql ): void {
            if ( $sql === 'START TRANSACTION' ) {
                $this->db->before = null;
                $this->db->option( Resolver::VERSION_OPTION, 1000 );
            }
        };

        ( new Indexer() )->queue_reindex_all( 50 );
        $this->tick();

        self::assertGreaterThan( 1002, get_option( Resolver::VERSION_OPTION ), 'Three batches on.' );
    }

    /** Two saves that can't see each other yet, because each is in a transaction, count on from the same number. */
    public function test_two_saves_at_once_never_end_up_with_the_same_number(): void {
        $this->db->option( Resolver::VERSION_OPTION, 8 );
        ( new Indexer() )->bump_index_version();
        $one = get_option( Resolver::VERSION_OPTION );
        usleep( 2 );
        $this->db->option( Resolver::VERSION_OPTION, 8 );
        ( new Indexer() )->bump_index_version();

        self::assertNotSame( $one, get_option( Resolver::VERSION_OPTION ) );
    }

    public function test_the_number_goes_up_even_when_the_clock_goes_back(): void {
        $ahead = ( time() + 3600 ) * 1000000;
        $this->db->option( Resolver::VERSION_OPTION, $ahead );
        ( new Indexer() )->bump_index_version();

        self::assertSame( $ahead + 1, get_option( Resolver::VERSION_OPTION ) );
    }

    public function test_one_run_takes_as_many_chunks_as_fit_in_its_time(): void {
        $this->run_seconds = 30.0;

        ( new Indexer() )->queue_reindex_all( 50 );
        $this->tick();

        self::assertSame( [ 120, false, [] ], [ $this->state()['done_posts'], $this->state()['running'], $this->scheduled ] );
    }

    // ── when something goes wrong ────────────────────────────────────────

    public function test_a_chunk_that_fails_changes_nothing_and_says_so(): void {
        $this->db->before = static function ( string $sql ): void {
            if ( str_starts_with( $sql, 'INSERT' ) ) {
                throw new \RuntimeException( 'Disk full' );
            }
        };

        ( new Indexer() )->queue_reindex_all( 50 );
        $this->tick();

        self::assertCount( 120, $this->db->indexed( 'brand', 'alder' ) );
        self::assertFalse( $this->state()['running'], 'Or the Reindex button stays off for good.' );
        self::assertStringContainsString( 'Disk full', $this->state()['error'] );
        self::assertSame( [], $this->scheduled );
    }

    /** Every product goes from Alder to Orin, behind the plugin's back. */
    private function move_all_to_orin(): void {
        foreach ( range( 1, 120 ) as $id ) {
            $this->db->file_under( $id, [ self::ORIN ] );
        }
    }

    /**
     * Shoppers and orders use the same tables, so a batch can meet a lock.
     */
    #[DataProvider( 'passing_trouble' )]
    public function test_a_batch_that_met_a_lock_or_lost_its_connection_is_done_again( string $statement, int $errno ): void {
        $this->move_all_to_orin();
        $this->db->failures = [ [ $statement, $errno ], [ $statement, $errno ] ];

        ( new Indexer() )->reindex_all();

        self::assertSame( [], $this->db->failures, 'It did go wrong, twice.' );
        self::assertSame( [ [], range( 1, 120 ) ], [ $this->db->indexed( 'brand', 'alder' ), $this->db->indexed( 'brand', 'orin' ) ], 'Never listed under the old brand and the new one.' );
        self::assertSame( [ 100.0, '' ], [ $this->state()['percent'], $this->state()['error'] ] );
    }

    /** @return array<string, array{0: string, 1: int}> */
    public static function passing_trouble(): array {
        return [
            'waited too long to remove the old rows' => [ 'DELETE', 1205 ],
            'deadlock over the old rows'             => [ 'DELETE', 1213 ],
            'waited too long to add the new rows'    => [ 'INSERT', 1205 ],
            'deadlock over the new rows'             => [ 'INSERT', 1213 ],
            'deadlock at the very end'               => [ 'COMMIT', 1213 ],
            'connection lost before the new rows'    => [ 'INSERT', 2006 ],
            'connection lost at the very end'        => [ 'COMMIT', 2006 ],
        ];
    }

    public function test_a_lock_that_does_not_pass_stops_the_job_with_the_old_rows_in_place(): void {
        $this->move_all_to_orin();
        $this->db->failures = array_fill( 0, 3, [ 'DELETE', 1205 ] );

        ( new Indexer() )->queue_reindex_all( 200 );
        $this->tick();

        self::assertSame( [ range( 1, 120 ), [] ], [ $this->db->indexed( 'brand', 'alder' ), $this->db->indexed( 'brand', 'orin' ) ] );
        self::assertFalse( $this->state()['running'] );
        self::assertStringContainsString( 'Error 1205', $this->state()['error'] );
        self::assertSame( [], $this->scheduled );
    }

    #[DataProvider( 'statements_a_batch_needs' )]
    public function test_any_other_failure_stops_the_job_at_once( string $statement ): void {
        $this->move_all_to_orin();
        $this->db->failures = [ [ $statement, 1030 ] ];

        ( new Indexer() )->queue_reindex_all( 200 );
        $this->tick();

        self::assertSame( [ range( 1, 120 ), [] ], [ $this->db->indexed( 'brand', 'alder' ), $this->db->indexed( 'brand', 'orin' ) ] );
        self::assertStringContainsString( 'Error 1030', $this->state()['error'] );
    }

    /** @return array<string, array{0: string}> */
    public static function statements_a_batch_needs(): array {
        return [ 'start' => [ 'START' ], 'old rows' => [ 'DELETE' ], 'end' => [ 'COMMIT' ] ];
    }

    public function test_a_failed_question_for_the_next_batch_is_not_the_end_of_the_catalog(): void {
        ( new Indexer() )->queue_reindex_all( 50 );
        $this->tick();
        $this->db->failures = [ [ 'SELECT ID', 1317 ] ];

        $this->tick();

        self::assertSame( [ 50, false ], [ $this->state()['done_posts'], $this->state()['running'] ] );
        self::assertStringContainsString( 'Error 1317', $this->state()['error'] );
    }

    /**
     * wpdb answers a question that failed with nothing, as when there is
     * nothing. Hosts end slow ones, and the products would lose their values.
     */
    #[DataProvider( 'questions_of_a_batch' )]
    public function test_a_failed_question_about_a_batch_is_not_an_answer( string $question ): void {
        $this->options[ Indexer::OPTION_FACETS ] = [
            [ 'name' => 'brand', 'kind' => 'taxonomy', 'source' => 'pa_brand', 'display' => 'hierarchy' ],
            [ 'name' => 'price', 'kind' => 'meta', 'source' => '_price', 'display' => 'range' ],
            [ 'name' => 'title', 'kind' => 'field', 'source' => 'post_title', 'display' => 'search' ],
            [ 'name' => 'designer', 'kind' => 'meta', 'source' => 'designer', 'display' => 'checkbox', 'settings' => [ 'resolve' => 'post' ] ],
        ];
        $this->db->term( 13, 'outdoor', 'pa_brand' );
        $this->db->term( self::ALDER, 'alder', 'pa_brand', 13 );
        $this->db->meta( 60, '_price', '49' );
        $this->db->meta( 60, 'designer', '61' );
        ( new Indexer() )->reindex_all();
        $all  = 'SELECT object_id, facet_name, facet_value FROM wp_hof_index ORDER BY id';
        $rows = $this->db->get_results( $all );
        $this->db->failures = [ [ $question, 3024 ] ];

        ( new Indexer() )->queue_reindex_all( 200 );
        $this->tick();

        self::assertSame( [], $this->db->failures, 'It was asked.' );
        self::assertSame( $rows, $this->db->get_results( $all ) );
        self::assertFalse( $this->state()['running'] );
        self::assertStringContainsString( 'Error 3024', $this->state()['error'] );
    }

    /** @return array<string, array{0: string}> */
    public static function questions_of_a_batch(): array {
        return [
            'which post types are on'         => [ 'SELECT option_value' ],
            'which posts have rows'           => [ 'SELECT DISTINCT object_id' ],
            'which posts are published'       => [ 'SELECT ID, post_type' ],
            'which products are hidden'       => [ 'SELECT tr.object_id, t.name' ],
            'how the terms are nested'        => [ 'SELECT tt.term_id, tt.parent' ],
            'which terms they have'           => [ 'SELECT tr.object_id, t.term_id' ],
            'what the terms above are called' => [ 'SELECT term_id, slug, name' ],
            'what is in a field'              => [ 'SELECT post_id, meta_value' ],
            'what is in a column'             => [ 'SELECT ID, post_title AS value' ],
            'what a field points to'          => [ 'SELECT ID AS id, post_title AS label' ],
        ];
    }

    public function test_a_catalog_that_could_not_be_counted_is_indexed_all_the_same(): void {
        $this->move_all_to_orin();
        $this->db->failures = [ [ 'SELECT COUNT(*)', 3024 ] ];

        ( new Indexer() )->queue_reindex_all( 50 );
        while ( $this->scheduled !== [] ) {
            $this->tick();
        }

        self::assertFalse( $this->state()['running'], 'Nothing would have moved it on.' );
        self::assertSame( range( 1, 120 ), $this->db->indexed( 'brand', 'orin' ) );
    }

    public function test_a_save_goes_on_when_a_question_fails_and_the_index_asks_for_a_reindex(): void {
        $this->db->failures = [ [ 'SELECT tr.object_id, t.name', 3024 ] ];

        ( new Indexer() )->reindex_object( 60 );

        self::assertNotContains( 60, $this->db->indexed( 'brand', 'alder' ), 'It may be hidden.' );
        self::assertTrue( ( new Indexer() )->is_stale() );
    }

    /** @param array<int, array{0: string, 1: int}> $failures */
    #[DataProvider( 'failed_saves' )]
    public function test_a_save_that_failed_during_a_rebuild_is_not_settled_by_its_end( array $failures ): void {
        ( new Indexer() )->queue_reindex_all( 50 );
        $this->tick();
        $this->db->failures = $failures;
        ( new Indexer() )->reindex_object( 10 );
        while ( $this->state()['running'] ) {
            $this->tick();
        }

        self::assertSame( '', $this->state()['error'] );
        self::assertTrue( ( new Indexer() )->is_stale(), 'Its batch was done before.' );
        ( new Indexer() )->reindex_all();
        self::assertFalse( ( new Indexer() )->is_stale(), 'The next one reads it again.' );
    }

    /** @return array<string, array{0: array<int, array{0: string, 1: int}>}> */
    public static function failed_saves(): array {
        return [
            'its old rows will not go' => [ array_fill( 0, 3, [ 'DELETE', 1205 ] ) ],
            'a question fails'         => [ [ [ 'SELECT tr.object_id, t.name', 3024 ] ] ],
            'a new row is refused'     => [ array_fill( 0, 2, [ 'INSERT', 1205 ] ) ],
        ];
    }

    public function test_rows_of_unpublished_posts_that_cannot_be_removed_stop_the_job_too(): void {
        $this->db->post( 7, 'draft' );
        // The batch's own DELETE first, then the one that sweeps.
        $this->db->before = function ( string $sql ): void {
            if ( $sql === 'COMMIT' ) {
                $this->db->failures = [ [ 'DELETE', 1030 ] ];
            }
        };

        ( new Indexer() )->queue_reindex_all( 200 );
        $this->tick();

        self::assertStringContainsString( 'Error 1030', $this->state()['error'] );
    }

    /** The product's rows, while the database fails its DELETE this many times. */
    private function saved_into_a_lock( int $failures ): array {
        $this->db->file_under( 60, [ self::ORIN ] );
        $this->db->failures = array_fill( 0, $failures, [ 'DELETE', 1213 ] );

        ( new Indexer() )->reindex_object( 60 );

        return [ in_array( 60, $this->db->indexed( 'brand', 'alder' ), true ), in_array( 60, $this->db->indexed( 'brand', 'orin' ), true ) ];
    }

    public function test_a_product_saved_while_its_batch_is_being_written_still_gets_its_new_rows(): void {
        self::assertSame( [ false, true ], $this->saved_into_a_lock( 1 ) );
    }

    public function test_a_product_whose_old_rows_will_not_go_gets_no_new_ones_beside_them(): void {
        self::assertSame( [ true, false ], $this->saved_into_a_lock( 3 ) );
        self::assertTrue( ( new Indexer() )->is_stale() );
    }

    public function test_one_withdrawn_whose_rows_will_not_go_makes_the_index_ask_for_a_reindex(): void {
        $this->db->post( 60, 'private' );
        $this->db->failures = array_fill( 0, 3, [ 'DELETE', 1205 ] );

        ( new Indexer() )->delete_object( 60 );

        self::assertTrue( ( new Indexer() )->is_stale() );
    }

    // ── two saves of one product at the same moment ──────────────────────

    /** While product 60 is being indexed, another request does this, as far as it gets without waiting. */
    private function meanwhile( string $statement, \Closure $change ): void {
        $this->db->before = function ( string $sql ) use ( $statement, $change ): void {
            if ( str_starts_with( $sql, $statement ) ) {
                $this->db->before = null;
                ( new \Fiber( $change ) )->start();
            }
        };
        ( new Indexer() )->reindex_object( 60 );
    }

    public function test_the_last_of_two_orders_for_one_product_has_the_last_word(): void {
        $this->meanwhile( 'INSERT', function (): void {
            $this->db->file_under( 60, [ self::ORIN ] );
            ( new Indexer() )->reindex_object( 60 );
        } );

        self::assertNotContains( 60, $this->db->indexed( 'brand', 'alder' ), 'That was before.' );
        self::assertSame( [ 60 ], $this->db->indexed( 'brand', 'orin' ) );
        self::assertSame( [], $this->db->locks );
    }

    public function test_one_withdrawn_while_it_is_being_indexed_stays_out(): void {
        $this->meanwhile( 'INSERT', function (): void {
            $this->db->post( 60, 'draft' );
            ( new Indexer() )->delete_object( 60 );
        } );

        self::assertNotContains( 60, $this->db->indexed( 'brand', 'alder' ) );
    }

    public function test_the_one_that_had_to_wait_reads_what_the_other_one_stored(): void {
        // What this request has read of the product before, until WordPress is told to forget it.
        $known = [ 'posts' => 'publish', 'pa_brand_relationships' => get_the_terms( 60, 'pa_brand' ) ];
        Functions\when( 'wp_cache_delete' )->alias( static function ( $key, $group = '' ) use ( &$known ): bool {
            unset( $known[ $key === 60 ? $group : '' ] );
            return true;
        } );
        Functions\when( 'get_post_status' )->alias( function () use ( &$known ) {
            return $known['posts'] ?? $this->db->get_var( 'SELECT post_status FROM wp_posts WHERE ID = 60' );
        } );
        Functions\when( 'get_the_terms' )->alias( function () use ( &$known ) {
            return $known['pa_brand_relationships'] ?? $this->terms( 't.term_id = ' . self::ORIN );
        } );

        ( new Indexer() )->reindex_object( 60 );
        self::assertSame( [ 60 ], $this->db->indexed( 'brand', 'orin' ), 'It has been moved to Orin.' );

        $known['posts'] = 'publish';
        $this->db->post( 60, 'draft' );
        ( new Indexer() )->reindex_object( 60 );
        self::assertSame( [], $this->db->indexed( 'brand', 'orin' ), 'And then withdrawn.' );
    }

    public function test_so_it_does_with_the_stock(): void {
        $this->options[ Indexer::OPTION_FACETS ][] = [ 'name' => 'stock', 'kind' => 'meta', 'source' => '_stock_status', 'display' => 'toggle' ];
        $known = [ 'post_meta' => [ 'instock' ] ];
        Functions\when( 'wp_cache_delete' )->alias( static function ( $key, $group = '' ) use ( &$known ): bool {
            unset( $known[ $key === 60 ? $group : '' ] );
            return true;
        } );
        Functions\when( 'get_post_meta' )->alias( static function () use ( &$known ) {
            return $known['post_meta'] ?? [ 'outofstock' ];
        } );

        ( new Indexer() )->reindex_object( 60 );

        self::assertSame( [ [], [ 60 ] ], [ $this->db->indexed( 'stock', 'instock' ), $this->db->indexed( 'stock', 'outofstock' ) ] );
    }

    /** Inside of a transaction, the one with the lock can be waiting for this one to finish. */
    public function test_a_save_waits_for_the_other_one_in_vain_only_once(): void {
        $this->db->file_under( 60, [ self::ORIN ] );
        $this->db->locked = true;
        $indexer          = new Indexer();

        $indexer->reindex_object( 60 );
        $indexer->reindex_object( 60 );

        self::assertSame( [ 60 ], $this->db->indexed( 'brand', 'orin' ), 'It goes on without.' );
        self::assertSame( 5, $this->db->waited );
    }

    public function test_a_database_without_such_locks_goes_on_without(): void {
        $this->db->file_under( 60, [ self::ORIN ] );
        $this->db->failures = [ [ 'SELECT GET_LOCK', 1235 ] ];

        ( new Indexer() )->reindex_object( 60 );

        self::assertSame( [ 60 ], $this->db->indexed( 'brand', 'orin' ) );
        self::assertFalse( ( new Indexer() )->is_stale() );
        self::assertSame( [], $this->db->logged, 'Not a word about it with every save.' );
    }

    public function test_a_save_that_fails_gives_the_lock_back(): void {
        $this->db->failures = [ [ 'SELECT tr.object_id, t.name', 3024 ] ];

        ( new Indexer() )->reindex_object( 60 );

        self::assertSame( [], $this->db->locks );
    }

    public function test_a_job_that_died_without_a_word_does_not_block_the_next(): void {
        ( new Indexer() )->queue_reindex_all( 50 );
        $this->options[ Indexer::BACKGROUND_STATE_OPTION ]['updated_at'] = time() - 601;

        self::assertFalse( $this->state()['running'] );
        self::assertNotSame( '', $this->state()['error'] );
        self::assertNotNull( ( new Indexer() )->queue_reindex_types( [ 'dealer' ] ) );
    }

    public function test_a_rebuild_from_the_command_line_replaces_a_stuck_job(): void {
        ( new Indexer() )->queue_reindex_all( 50 );

        ( new Indexer() )->reindex_all();

        self::assertSame( [], $this->scheduled );
        self::assertSame( [ false, 100.0, '' ], [ $this->state()['running'], $this->state()['percent'], $this->state()['error'] ] );
    }

    public function test_a_replaced_job_stops_and_leaves_the_new_ones_record_alone(): void {
        ( new Indexer() )->queue_reindex_all( 50 );
        $old = $this->scheduled[0];
        // The new job arrives while the old one is writing its first chunk.
        $this->db->before = function ( string $sql ): void {
            if ( $sql === 'COMMIT' ) {
                $this->db->before = null;
                ( new Indexer() )->queue_reindex_all( 50 );
            }
        };

        ( new Indexer() )->run_background_chunk( $old );

        self::assertNotSame( $old, $this->state()['job_id'] );
        self::assertSame( [ 0, true ], [ $this->state()['done_posts'], $this->state()['running'] ] );
        self::assertCount( 1, $this->scheduled, 'Only the new job goes on.' );
    }

    public function test_deactivating_leaves_no_job_behind(): void {
        ( new Indexer() )->queue_reindex_all( 50 );

        Indexer::cancel_background_job();

        self::assertSame( [], $this->scheduled );
        self::assertFalse( $this->state()['running'] );
    }

    // ── values the database turns down ───────────────────────────────────

    public function test_a_long_name_is_cut_between_letters(): void {
        $this->db->post( 1, title: str_repeat( 'Б', 300 ) );

        ( new Indexer() )->reindex_all();

        self::assertSame( [ 1 ], $this->db->indexed( 'title', str_repeat( 'Б', 191 ) ), 'Half a letter used to cost every product in the batch its rows.' );
    }

    public function test_a_broken_byte_is_repaired(): void {
        $rows = ( new Indexer() )->normalize_meta_values( "caf\xE9" );

        self::assertSame( 'caf?', $rows[0]['value'] );
    }

    public function test_one_refused_row_does_not_take_the_others_with_it(): void {
        $this->db->post( 5, title: 'REFUSED' );
        $this->db->refuses = 'REFUSED';

        ( new Indexer() )->reindex_all();

        self::assertCount( 120, $this->db->indexed( 'brand', 'alder' ) );
        self::assertSame( [], $this->db->indexed( 'title', 'REFUSED' ) );
        self::assertStringContainsString( '1', $this->state()['error'], 'Never report success over a lost value.' );
    }

    public function test_a_field_with_one_row_per_choice_keeps_them_all(): void {
        $this->options[ Indexer::OPTION_FACETS ] = [
            [ 'name' => 'designer', 'kind' => 'meta', 'source' => 'designer', 'display' => 'checkbox', 'settings' => [ 'resolve' => 'post' ] ],
        ];
        foreach ( [ 901 => 'Ann', 902 => 'Bob', 903 => 'Cat' ] as $id => $name ) {
            $this->db->post( $id, 'publish', 'person', $name );
            $this->db->meta( 1, 'designer', (string) $id );
        }

        ( new Indexer() )->reindex_all();

        self::assertSame( [ [ 1 ], [ 1 ], [ 1 ] ], array_map( fn( $id ) => $this->db->indexed( 'designer', (string) $id ), [ 901, 902, 903 ] ) );
    }
}
