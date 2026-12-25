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
use HookedOnFacets\Tests\Support\IndexDatabase;
use Mockery\Adapter\Phpunit\MockeryPHPUnitIntegration;
use PHPUnit\Framework\TestCase;

/**
 * The Reindex button on a host without a scheduler: the request does the work
 * and says how it went.
 */
final class RestReindexTest extends TestCase {
    use IndexDatabase;
    use MockeryPHPUnitIntegration;

    protected function setUp(): void {
        parent::setUp();
        Monkey\setUp();
        $this->boot_index_database();
        $this->options[ Indexer::OPTION_FACETS ] = [ [ 'name' => 'title', 'kind' => 'field', 'source' => 'post_title', 'display' => 'search' ] ];
        $this->db->post( 1, title: 'Trail boot' );
    }

    protected function tearDown(): void {
        unset( $GLOBALS['wpdb'] );
        Monkey\tearDown();
        parent::tearDown();
    }

    private function reindex(): \WP_REST_Response {
        return ( new RestController( new Resolver(), new Indexer() ) )->reindex( new \WP_REST_Request( [ 'mode' => 'sync' ] ) );
    }

    public function test_it_says_how_much_is_indexed(): void {
        $response = $this->reindex();

        self::assertSame( [ 200, 1, 1 ], [ $response->get_status(), $response->get_data()['indexed'], $response->get_data()['rows'] ] );
    }

    public function test_a_rebuild_the_database_stops_is_an_error_with_its_reason(): void {
        $this->db->failures = [ [ 'DELETE', 1030 ] ];

        $response = $this->reindex();

        self::assertSame( 500, $response->get_status() );
        self::assertSame( 'The last reindex stopped before it was done: Error 1030', $response->get_data()['message'] );
    }

    public function test_a_preview_the_database_stops_is_one_too(): void {
        Functions\stubs( [ 'sanitize_key', 'sanitize_text_field', 'remove_accents', 'post_type_exists' => true, 'get_post_type_object' => null ] );
        $this->db->failures = [ [ 'SELECT ID, post_title AS value', 3024 ] ];

        $response = ( new RestController( new Resolver(), new Indexer() ) )->preview_facet( new \WP_REST_Request( [
            'facet'     => $this->options[ Indexer::OPTION_FACETS ][0] + [ 'label' => 'Title' ],
            'selection' => [ 'q' => 'boot' ],
        ] ) );

        self::assertSame( 500, $response->get_status() );
        self::assertStringContainsString( 'Error 3024', $response->get_data()['message'] );
    }
}
