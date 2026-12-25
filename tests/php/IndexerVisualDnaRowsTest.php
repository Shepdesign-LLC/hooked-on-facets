<?php
/**
 * @package HookedOnFacets\Tests
 */

declare(strict_types=1);

namespace HookedOnFacets\Tests;

use Brain\Monkey;
use Brain\Monkey\Functions;
use HookedOnFacets\Indexer;
use HookedOnFacets\Tests\Support\IndexDatabase;
use Mockery\Adapter\Phpunit\MockeryPHPUnitIntegration;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use PHPUnit\Framework\TestCase;

/**
 * With Pro active, every rebuild writes the Visual DNA palette rows. The
 * WP-CLI path used to empty the table and leave them out, which switched color
 * matching off until each product was saved again. A rebuild in the background
 * stopped at the first product with a picture, because Pro's extractor calls a
 * function that WordPress loads in wp-admin only.
 *
 * Separate processes: IndexerVisualDnaGuardTest relies on the Pro class being
 * absent, and a class can't be undefined again.
 */
#[RunTestsInSeparateProcesses]
final class IndexerVisualDnaRowsTest extends TestCase {
    use IndexDatabase;
    use MockeryPHPUnitIntegration;

    /** The file of each product's picture. */
    private array $pictures = [];

    /** @var array<int, string> The name of its medium size, where it has one. */
    private array $medium = [];

    /** @var array<int, string> What WordPress remembers of them within a request. */
    private array $remembered = [];

    /** What the clock says, in seconds. Only reading a picture takes any time. */
    public static float $now = 1000.0;

    /** Seconds each picture takes. */
    public static float $takes = 0.0;

    /** PHP's own limit for a request, as the host set it. */
    public static string $limit = '30';

    /** @var int[] How long PHP was asked to go on for. */
    public static array $asked = [];

    /** @var \Closure(int): void|null Runs once a product's picture has been read. */
    public static ?\Closure $then = null;

    protected function setUp(): void {
        parent::setUp();
        Monkey\setUp();
        // Like the one in Pro, it makes a temporary file with wp_tempnam().
        eval( 'namespace HookedOnFacets\VisualDna; final class ColorExtractor {
            public static array $read = [];
            public function extract_palette_from_post( int $id ): array {
                unlink( wp_tempnam( "hof_vdna_" ) );
                self::$read[] = $id;
                \HookedOnFacets\Tests\IndexerVisualDnaRowsTest::$now += \HookedOnFacets\Tests\IndexerVisualDnaRowsTest::$takes;
                if ( $then = \HookedOnFacets\Tests\IndexerVisualDnaRowsTest::$then ) {
                    $then( $id );
                }
                return [ [ "L" => 50.0, "a" => 1.0, "b" => 2.0, "weight" => 1.0 ] ];
            }
            public function extract_palette_from_path( string $path ): ?array {
                self::$read[] = $path;
                return filesize( $path ) ? [ [ "L" => 50.0, "a" => 1.0, "b" => 2.0, "weight" => 1.0 ] ] : null;
            }
        }' );
        eval( 'namespace HookedOnFacets;
            function microtime(): float { return Tests\IndexerVisualDnaRowsTest::$now; }
            function ini_get(): string { return Tests\IndexerVisualDnaRowsTest::$limit; }
            function set_time_limit( int $seconds ): bool { return (bool) Tests\IndexerVisualDnaRowsTest::$asked[] = $seconds; }
        ' );
        foreach ( [ 1, 2 ] as $id ) {
            $this->new_picture( $id );
        }
        Functions\when( 'get_post_thumbnail_id' )->alias( static fn( int $id ): int => 100 + $id );
        Functions\when( 'wp_get_attachment_metadata' )->alias( fn( int $id ) => isset( $this->medium[ $id - 100 ] ) ? [ 'sizes' => [ 'medium' => [ 'file' => $this->medium[ $id - 100 ] ] ] ] : false );

        $this->boot_index_database();
        Functions\when( 'get_attached_file' )->alias( fn( int $id ) => $this->remembered[ $id - 100 ] ??= $this->pictures[ $id - 100 ] ?? '' );
        Functions\when( 'wp_cache_delete' )->alias( function ( $id, $group = '' ): bool {
            if ( $group === 'post_meta' ) {
                unset( $this->remembered[ $id ] );
            }
            return true;
        } );
        $this->options[ Indexer::OPTION_FACETS ] = [ [ 'name' => 'dna', 'kind' => 'view', 'display' => 'visual_dna' ] ];
        $this->db->post( 1 );
        $this->db->post( 2 );
    }

    /** Give a product another picture, in the database only. */
    private function new_picture( int $id ): void {
        $this->pictures[ $id ] = tempnam( sys_get_temp_dir(), 'hof_picture_' );
    }

    /** Whether the colors of a product come from the picture it has now. */
    private function up_to_date( int $id ): bool {
        $sources = $this->db->get_col( "SELECT DISTINCT facet_source FROM wp_hof_index WHERE object_id = $id AND facet_name = '_visual_dna_lab'" );
        return $sources === [ md5( $this->pictures[ $id ] . filemtime( $this->pictures[ $id ] ) ) ];
    }

    /** Products the index has colors for. */
    private function colored(): array {
        return $this->db->indexed( '_visual_dna_lab', '' );
    }

    /** Let the scheduler run once. */
    private function tick(): void {
        ( new Indexer() )->run_background_chunk( (string) array_shift( $this->scheduled ) );
    }

    private function state(): array {
        return ( new Indexer() )->background_state();
    }

    /** Products whose picture was read since the last time. */
    private function read(): array {
        return array_splice( \HookedOnFacets\VisualDna\ColorExtractor::$read, 0 );
    }

    protected function tearDown(): void {
        array_map( 'unlink', array_filter( $this->pictures ) );
        Monkey\tearDown();
        parent::tearDown();
    }

    public function test_a_synchronous_rebuild_writes_them(): void {
        ( new Indexer() )->reindex_all();

        self::assertSame( [ 1, 2 ], $this->colored() );
    }

    public function test_a_background_rebuild_writes_them(): void {
        $indexer = new Indexer();
        $indexer->queue_reindex_all();
        $indexer->run_background_chunk( 'job-1' );

        self::assertSame( [ 1, 2 ], $this->colored() );
    }

    /** Rebuilds of 2.0.0 lost them, and it kept no record of what it had built. */
    public function test_an_index_from_2_0_0_asks_for_a_reindex_once(): void {
        self::assertSame( [ 'dna' => 'stale' ], ( new Indexer() )->build_states() );

        ( new Indexer() )->reindex_all();

        self::assertSame( [ 'dna' => 'current' ], ( new Indexer() )->build_states() );
    }

    /** A shopper who places an order waits for this, and the picture is the same. */
    public function test_a_save_keeps_them_without_reading_the_picture_again(): void {
        ( new Indexer() )->reindex_all();
        self::assertSame( [ 1, 2 ], $this->read() );

        ( new Indexer() )->reindex_object( 1 );

        self::assertSame( [], $this->read() );
        self::assertSame( [ 1, 2 ], $this->colored() );
    }

    public function test_a_save_with_another_picture_reads_that_one(): void {
        ( new Indexer() )->reindex_all();
        $this->read();
        unlink( $this->pictures[1] );
        $this->new_picture( 1 );

        ( new Indexer() )->reindex_object( 1 );
        ( new Indexer() )->reindex_object( 1 );

        self::assertSame( [ 1 ], $this->read() );
        self::assertSame( [ 1, 2 ], $this->colored() );
    }

    public function test_a_file_that_changed_under_its_name_is_read_again(): void {
        ( new Indexer() )->reindex_all();
        $this->read();
        touch( $this->pictures[2], time() + 60 );
        clearstatcache();

        ( new Indexer() )->reindex_object( 2 );

        self::assertSame( [ 2 ], $this->read() );
    }

    public function test_a_product_that_lost_its_picture_loses_them(): void {
        ( new Indexer() )->reindex_all();
        unlink( $this->pictures[1] );
        $this->pictures[1] = '';

        ( new Indexer() )->reindex_object( 1 );

        self::assertSame( [ 2 ], $this->colored() );
    }

    public function test_a_hidden_product_has_none(): void {
        $this->db->term( 7, 'exclude-from-catalog', 'product_visibility', name: 'exclude-from-catalog' );
        $this->db->term( 8, 'exclude-from-search', 'product_visibility', name: 'exclude-from-search' );
        $this->db->file_under( 1, [ 7, 8 ] );

        ( new Indexer() )->reindex_all();

        self::assertSame( [ 2 ], $this->colored() );
    }

    /**
     * Two hundred large pictures take longer than hosts let a request run. It
     * was ended before anything was stored, so every attempt began anew.
     */
    public function test_a_run_stores_the_pictures_it_had_time_for_and_the_next_goes_on(): void {
        foreach ( range( 3, 7 ) as $id ) {
            $this->db->post( $id );
            $this->new_picture( $id );
        }
        $this->run_seconds = 10.0;
        self::$takes       = 4.0;
        ( new Indexer() )->queue_reindex_all();

        $this->tick();
        self::assertSame( [ 1, 2, 3 ], $this->colored() );
        self::assertSame( [ 3, true ], [ $this->state()['done_posts'], $this->state()['running'] ] );

        $this->tick();
        $this->tick();
        self::assertSame( range( 1, 7 ), $this->colored() );
        self::assertSame( range( 1, 7 ), $this->read(), 'Each picture is read once.' );
        self::assertFalse( $this->state()['running'] );
    }

    /**
     * Action Scheduler does several runs in one request, and pictures use up
     * PHP's time for all of them together: the third run was cut off.
     */
    public function test_every_run_has_the_time_of_a_request_to_itself(): void {
        ( new Indexer() )->queue_reindex_all();
        $this->tick();
        self::assertSame( [ 30 ], self::$asked );

        self::$limit = '0';
        ( new Indexer() )->queue_reindex_all();
        $this->tick();
        self::assertSame( [ 30 ], self::$asked, 'Without a limit there must not be one afterwards.' );
    }

    /** The admin takes a job that has not moved for ten minutes for one that died. */
    public function test_a_rebuild_from_the_command_line_reports_its_progress_between_pictures(): void {
        $this->db->post( 3 );
        $this->new_picture( 3 );
        self::$takes = 300.0;
        $seen        = [];

        ( new Indexer() )->reindex_all( static function ( int $done, int $total ) use ( &$seen ): void {
            $seen[] = "$done/$total";
        } );

        self::assertSame( [ '1/3', '2/3', '3/3' ], $seen );
    }

    /** It shows the same colors, and takes a fraction of the time and memory. */
    public function test_the_medium_size_of_a_picture_is_read_where_there_is_one(): void {
        $this->pictures['medium'] = tempnam( dirname( $this->pictures[1] ), 'hof_medium_' );
        file_put_contents( $this->pictures['medium'], 'a picture' );
        $this->medium[1] = basename( $this->pictures['medium'] );

        ( new Indexer() )->reindex_all();

        self::assertSame( [ $this->pictures['medium'], 2 ], $this->read() );
        self::assertSame( [ 1, 2 ], $this->colored() );
        self::assertTrue( $this->up_to_date( 1 ) );
    }

    public function test_a_medium_size_that_is_gone_or_damaged_leaves_the_original(): void {
        $this->pictures['empty'] = tempnam( dirname( $this->pictures[1] ), 'hof_medium_' );
        $this->medium            = [ 1 => 'hof-not-there.jpg', 2 => basename( $this->pictures['empty'] ) ];

        ( new Indexer() )->reindex_all();

        self::assertSame( [ 1, $this->pictures['empty'], 2 ], $this->read() );
        self::assertSame( [ 1, 2 ], $this->colored() );
    }

    /** With no time at all, a run is still worth starting. */
    public function test_a_site_that_allows_a_run_no_time_gets_on_with_many_pictures_at_once(): void {
        $this->run_seconds = 0.0;
        self::$takes       = 0.4;
        ( new Indexer() )->queue_reindex_all();

        $this->tick();

        self::assertSame( [ 1, 2 ], $this->colored() );
    }

    public function test_a_picture_changed_while_its_batch_is_being_read_is_the_one_that_counts(): void {
        self::$then = function ( int $id ): void {
            if ( $id === 2 ) {
                self::$then       = null;
                $ours             = $this->remembered;
                $this->remembered = [];
                unlink( $this->pictures[1] );
                $this->new_picture( 1 );
                ( new Indexer() )->reindex_object( 1 );
                $this->remembered = $ours; // That was another request.
            }
        };

        ( new Indexer() )->reindex_all();

        self::assertTrue( $this->up_to_date( 1 ) );
        self::assertTrue( $this->up_to_date( 2 ) );
        self::assertSame( [ 1, 2, 1, 1 ], $this->read(), 'In the batch, then by the save, then for the batch.' );
        self::assertSame( [], $this->remembered, 'A large catalog would not fit into memory.' );
    }

    /** Hooked to every change of a post's meta, so it has to leave the others alone. */
    public function test_a_picture_that_changes_without_a_save_is_read(): void {
        ( new Indexer() )->reindex_all();
        $this->read();
        $indexer = new Indexer();

        $indexer->on_picture_changed( 5, 2, '_price', '12' );
        self::assertSame( [], $this->read() );

        unlink( $this->pictures[2] );
        $this->new_picture( 2 );
        $indexer->on_picture_changed( 5, 2, '_thumbnail_id', '102' );
        self::assertSame( [ 2 ], $this->read() );
        self::assertTrue( $this->up_to_date( 2 ) );
    }

    /** WordPress takes a deleted picture off all posts in one step, without saying which. */
    public function test_a_picture_deleted_from_the_media_library_takes_its_colors_along(): void {
        ( new Indexer() )->reindex_all();
        $file = $this->pictures[1];
        // The products have none any more, but the attachment still has its file.
        Functions\when( 'get_post_thumbnail_id' )->alias( static fn( int $id ): int => $id === 1 ? 0 : 100 + $id );
        Functions\when( 'get_attached_file' )->alias( fn( int $id ) => [ 101 => $file, 102 => $this->pictures[2] ][ $id ] ?? false );

        ( new Indexer() )->on_picture_changed( [ 5 ], 0, '_thumbnail_id', '101' );

        self::assertSame( [ 2 ], $this->colored() );
    }

    /** A placeholder can stand in for thousands of products. Whoever deletes it does not wait for all of them. */
    public function test_a_deleted_picture_that_many_products_share_asks_for_a_reindex(): void {
        foreach ( range( 3, Indexer::ON_THE_SPOT + 2 ) as $id ) {
            $this->db->post( $id );
        }
        Functions\when( 'get_post_thumbnail_id' )->justReturn( 101 );
        ( new Indexer() )->reindex_all();
        self::assertSame( [ 'dna' => 'current' ], ( new Indexer() )->build_states() );

        Functions\when( 'get_post_thumbnail_id' )->justReturn( 0 );
        ( new Indexer() )->on_picture_changed( [ 5 ], 0, '_thumbnail_id', '101' );

        self::assertSame( [ 'dna' => 'stale' ], ( new Indexer() )->build_states() );
        self::assertCount( Indexer::ON_THE_SPOT + 2, $this->colored(), 'Not one by one.' );
    }

    /** A picture can be too large for the server, and then the request ends right there. */
    public function test_a_product_stays_in_the_index_until_its_new_picture_is_read(): void {
        ( new Indexer() )->reindex_all();
        unlink( $this->pictures[1] );
        $this->new_picture( 1 );
        $meanwhile  = [];
        self::$then = function () use ( &$meanwhile ): void {
            $meanwhile = $this->colored();
        };

        ( new Indexer() )->reindex_object( 1 );

        self::assertSame( [ 1, 2 ], $meanwhile );
        self::assertTrue( $this->up_to_date( 1 ) );
    }
}
