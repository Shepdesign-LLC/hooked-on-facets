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
use PHPUnit\Framework\Attributes\PreserveGlobalState;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use PHPUnit\Framework\TestCase;

/**
 * A rebuild with Action Scheduler, which every WooCommerce store has. An action
 * counts as in progress while its callback runs, so a run that asks whether
 * one is scheduled finds itself.
 *
 * Separate processes, because the as_* functions stay defined once a test has
 * made them and the other tests are about WP-Cron.
 */
#[RunTestsInSeparateProcesses]
#[PreserveGlobalState( false )]
final class IndexerActionSchedulerTest extends TestCase {
    use IndexDatabase;
    use MockeryPHPUnitIntegration;

    /** @var array<int, array{args: string[], status: string}> The scheduler's table. */
    private array $actions = [];

    protected function setUp(): void {
        parent::setUp();
        Monkey\setUp();
        $this->boot_index_database();

        Functions\when( 'as_enqueue_async_action' )->alias( function ( $hook, $args, $group ) {
            $this->actions[] = [ 'args' => $args, 'status' => \ActionScheduler_Store::STATUS_PENDING ];
            return count( $this->actions );
        } );
        Functions\when( 'as_has_scheduled_action' )->alias(
            fn( $hook, $args = null, $group = '' ) => $this->with( $args, [ \ActionScheduler_Store::STATUS_RUNNING, \ActionScheduler_Store::STATUS_PENDING ] ) !== []
        );
        Functions\when( 'as_get_scheduled_actions' )->alias(
            fn( $query, $return = 'OBJECT' ) => array_keys( $this->with( $query['args'], (array) $query['status'] ) )
        );
        Functions\when( 'as_unschedule_all_actions' )->alias( function () {
            $this->actions = [];
        } );

        $this->options[ Indexer::OPTION_FACETS ] = [ [ 'name' => 'title', 'kind' => 'field', 'source' => 'post_title', 'display' => 'search' ] ];
        foreach ( range( 1, 250 ) as $id ) {
            $this->db->post( $id, title: "Boot $id" );
        }
    }

    protected function tearDown(): void {
        unset( $GLOBALS['wpdb'] );
        Monkey\tearDown();
        parent::tearDown();
    }

    /** @param string[] $statuses */
    private function with( ?array $args, array $statuses ): array {
        return array_filter( $this->actions, static fn( $a ) => $a['args'] === $args && in_array( $a['status'], $statuses, true ) );
    }

    /** One pass of the queue: false when nothing waits. */
    private function run_queue(): bool {
        foreach ( $this->actions as $id => $action ) {
            if ( $action['status'] === \ActionScheduler_Store::STATUS_PENDING ) {
                $this->actions[ $id ]['status'] = \ActionScheduler_Store::STATUS_RUNNING;
                ( new Indexer() )->run_background_chunk( ...$action['args'] );
                $this->actions[ $id ]['status'] = 'complete';
                return true;
            }
        }
        return false;
    }

    public function test_every_run_plans_the_next_until_the_catalog_is_done(): void {
        ( new Indexer() )->queue_reindex_all( 50 );

        $runs = 0;
        while ( $runs < 20 && $this->run_queue() ) {
            $runs++;
        }

        $state = ( new Indexer() )->background_state();
        self::assertSame( [ 250, false ], [ $state['done_posts'], $state['running'] ] );
        self::assertSame( 6, $runs, 'Five batches of 50, and one that finds nothing left.' );
    }

    public function test_a_run_by_the_admin_screen_adds_no_second_action(): void {
        ( new Indexer() )->queue_reindex_all( 50 );
        $this->options[ Indexer::BACKGROUND_STATE_OPTION ]['updated_at'] = time() - 10;

        ( new Indexer() )->nudge_background_job();

        self::assertSame( 50, ( new Indexer() )->background_state()['done_posts'] );
        self::assertCount( 1, $this->actions, 'The one that was planned first still waits.' );
    }
}
