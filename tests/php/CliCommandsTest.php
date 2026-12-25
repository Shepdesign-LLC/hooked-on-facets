<?php
/**
 * @package HookedOnFacets\Tests
 */

declare(strict_types=1);

namespace HookedOnFacets\Tests;

use Brain\Monkey;
use Brain\Monkey\Functions;
use HookedOnFacets\Cli\Commands;
use HookedOnFacets\Indexer;
use HookedOnFacets\Tests\Support\IndexDatabase;
use Mockery\Adapter\Phpunit\MockeryPHPUnitIntegration;
use PHPUnit\Framework\TestCase;

/**
 * WP-CLI makes a subcommand of every public, non-static, non-magic method, so
 * the public surface of the class is the list of commands people see.
 */
final class CliCommandsTest extends TestCase {
    use IndexDatabase;
    use MockeryPHPUnitIntegration;

    protected function setUp(): void {
        parent::setUp();
        Monkey\setUp();
        $this->boot_index_database();
        \WP_CLI::$said = [];
        $this->options[ Indexer::OPTION_FACETS ] = [ [ 'name' => 'title', 'kind' => 'field', 'source' => 'post_title', 'display' => 'search' ] ];
        $this->db->post( 1, title: 'Trail boot' );
        $this->db->post( 2, 'draft', title: 'Secret boot' );
    }

    protected function tearDown(): void {
        unset( $GLOBALS['wpdb'] );
        Monkey\tearDown();
        parent::tearDown();
    }

    /** What `wp hof reindex` prints, line by line. */
    private function reindex( array $options = [] ): array {
        try {
            ( new Commands() )->reindex( [], $options );
        } catch ( \LogicException ) {
            // An error ends the command.
        }
        return \WP_CLI::$said;
    }

    public function test_only_real_commands_are_public(): void {
        $public = [];
        foreach ( ( new \ReflectionClass( Commands::class ) )->getMethods( \ReflectionMethod::IS_PUBLIC ) as $method ) {
            if ( ! $method->isStatic() && ! str_starts_with( $method->getName(), '__' ) ) {
                $public[] = $method->getName();
            }
        }
        sort( $public );

        self::assertSame( [ 'facets', 'reindex', 'status' ], $public );
    }

    public function test_reindexing_a_post_that_does_not_exist_is_an_error(): void {
        self::assertSame( [ 'error: There is no post 999999.' ], $this->reindex( [ 'post' => '999999' ] ) );
        self::assertSame( [], $this->db->get_col( 'SELECT id FROM wp_hof_index' ) );
    }

    public function test_reindexing_one_post_says_whether_it_is_in_the_index(): void {
        self::assertSame( [ 'success: Reindexed post 1: 1 rows.' ], $this->reindex( [ 'post' => '1' ] ) );

        \WP_CLI::$said = [];
        self::assertStringStartsWith( 'warning: post 2 is not in the index', $this->reindex( [ 'post' => '2' ] )[0] );
    }

    public function test_a_rebuild_the_database_stops_ends_with_its_reason(): void {
        $this->db->failures = [ [ 'DELETE', 1030 ] ];

        $said = $this->reindex();

        self::assertSame( 'error: The last reindex stopped before it was done: Error 1030', end( $said ) );
    }

    /** What `wp hof status` prints. */
    private function print_status( array $options = [] ): array {
        \WP_CLI::$said = [];
        ( new Commands() )->status( [], $options );
        return \WP_CLI::$said;
    }

    public function test_a_changed_facet_makes_a_rebuild_due(): void {
        Functions\when( 'WP_CLI\Utils\format_items' )->justReturn( null );
        ( new Indexer() )->reindex_all();
        $this->options[ Indexer::OPTION_FACETS ][0]['source'] = 'post_excerpt';

        self::assertContains( 'log: Rebuild due:   yes, run wp hof reindex', $this->print_status() );
        $json = json_decode( substr( $this->print_status( [ 'format' => 'json' ] )[0], strlen( 'log: ' ) ), true );
        self::assertSame( [ true, '' ], [ $json['stale'], $json['error'] ] );
    }

    public function test_a_rebuild_that_stopped_is_still_due(): void {
        Functions\when( 'WP_CLI\Utils\format_items' )->justReturn( null );
        ( new Indexer() )->reindex_all();
        self::assertContains( 'log: Rebuild due:   no', $this->print_status() );

        $this->db->failures = [ [ 'DELETE', 1030 ] ];
        $this->reindex();

        self::assertContains( 'log: Rebuild due:   yes, run wp hof reindex', $this->print_status() );
        self::assertContains( 'warning: The last reindex stopped before it was done: Error 1030', $this->print_status() );
        $json = json_decode( substr( $this->print_status( [ 'format' => 'json' ] )[0], strlen( 'log: ' ) ), true );
        self::assertSame( [ true, 'The last reindex stopped before it was done: Error 1030' ], [ $json['stale'], $json['error'] ] );
    }
}
