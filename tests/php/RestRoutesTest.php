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
use PHPUnit\Framework\TestCase;

/**
 * Who may use which route. The store needs two of them without an account;
 * everything else is for whoever runs the site, also what is added later.
 */
final class RestRoutesTest extends TestCase {

    private const PUBLIC = [ 'GET /facets', 'POST /filter' ];

    protected function setUp(): void {
        parent::setUp();
        Monkey\setUp();
    }

    protected function tearDown(): void {
        Monkey\tearDown();
        parent::tearDown();
    }

    /** @return array<string, callable> Method and route => the question whether somebody may use it. */
    private static function questions(): array {
        $questions = [];
        Functions\when( 'register_rest_route' )->alias( static function ( string $namespace, string $route, array $args ) use ( &$questions ): bool {
            foreach ( isset( $args['callback'] ) ? [ $args ] : array_filter( $args, 'is_array' ) as $endpoint ) {
                $questions[ "{$endpoint['methods']} {$route}" ] = $endpoint['permission_callback'];
            }
            return true;
        } );
        ( new RestController( new Resolver(), new Indexer() ) )->register_routes();
        return $questions;
    }

    public function test_visitors_can_only_read_the_facets_and_filter(): void {
        Functions\when( '__return_true' )->justReturn( true );
        Functions\when( 'current_user_can' )->justReturn( false );

        $open = array_keys( array_filter( self::questions(), static fn( callable $may ): bool => (bool) $may() ) );

        self::assertSame( self::PUBLIC, $open );
    }

    public function test_the_rest_takes_the_right_to_manage_the_site(): void {
        Functions\when( '__return_true' )->justReturn( true );
        Functions\when( 'current_user_can' )->alias( static fn( string $capability ): bool => $capability === 'manage_options' );
        $questions = self::questions();

        self::assertGreaterThan( 15, count( $questions ), 'All routes were looked at.' );
        self::assertSame( [], array_keys( array_filter( $questions, static fn( callable $may ): bool => ! $may() ) ) );
    }
}
