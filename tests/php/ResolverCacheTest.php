<?php
/**
 * @package HookedOnFacets\Tests
 */

declare(strict_types=1);

namespace HookedOnFacets\Tests;

use Brain\Monkey;
use Brain\Monkey\Functions;
use HookedOnFacets\Filter\Resolver;
use Mockery;
use Mockery\Adapter\Phpunit\MockeryPHPUnitIntegration;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * Covers the resolver's result-set cache: a second identical resolve_ids hits
 * the (stubbed) object cache instead of the DB, and an index-version bump
 * orphans the old key so the next resolve re-queries. wp_cache_* are backed by
 * an in-memory store; $wpdb->get_col is a spy that counts real queries.
 */
final class ResolverCacheTest extends TestCase {
    use MockeryPHPUnitIntegration;

    /** @var array<string, mixed> */
    private array $cache;
    private int $queryCount;
    private int $indexVersion;

    /** @var array<int, array<string, mixed>> */
    private array $facets = [ [ 'name' => 'brand', 'kind' => 'taxonomy', 'display' => 'checkbox', 'settings' => [] ] ];

    /** Rows of a counting query: one for an option, one for the ends of a range. */
    private const BRAND = [ 'place' => '0', 'facet' => 'brand', 'value' => 'acme', 'display' => 'Acme', 'cnt' => '3', 'lo' => null, 'hi' => null ];
    private const PRICE = [ 'place' => '0', 'facet' => 'price', 'value' => null, 'display' => null, 'cnt' => null, 'lo' => '5', 'hi' => '9' ];

    /** The wpdb method that fails, and how: with an 'error', or with a connection that is 'gone' for good. */
    private string $failing = '';
    private string $trouble = '';

    protected function setUp(): void {
        parent::setUp();
        Monkey\setUp();
        Functions\when( 'wp_using_ext_object_cache' )->justReturn( false );
        $this->cache        = [];
        $this->queryCount   = 0;
        $this->indexVersion = 0;

        // Object cache — keyed "group:key" so groups stay isolated.
        Functions\when( 'wp_cache_get' )->alias( fn( $key, $group = '' ) => $this->cache["$group:$key"] ?? false );
        Functions\when( 'wp_cache_set' )->alias( function ( $key, $value, $group = '', $ttl = 0 ) {
            $this->cache["$group:$key"] = $value;
            return true;
        } );

        // Slow answers are kept in the database too: see ResolverNumbersTest.
        Functions\when( 'get_transient' )->justReturn( false );
        Functions\when( 'set_transient' )->justReturn( true );

        // Index version read from a test field.
        Functions\when( 'get_option' )->alias( function ( $name, $default = false ) {
            if ( $name === Resolver::VERSION_OPTION ) {
                return $this->indexVersion;
            }
            if ( $name === 'hof_facets' ) {
                return $this->facets;
            }
            return $default;
        } );

        $wpdb = Mockery::mock();
        $wpdb->prefix = 'wp_';
        $wpdb->shouldReceive( 'prepare' )->andReturnUsing( static fn( $sql ) => $sql );
        $wpdb->shouldReceive( 'get_col' )->andReturnUsing( function () {
            $this->queryCount++;
            return $this->answer( 'get_col', [ '1', '2', '3' ], [] );
        } );
        $wpdb->shouldReceive( 'suppress_errors' )->andReturn( false );
        $wpdb->dbh        = (object) [];
        $wpdb->last_error = '';
        $GLOBALS['wpdb']  = $wpdb;
    }

    /** For a query that fails wpdb gives the same as when there is nothing to find. */
    private function answer( string $method, array $found, ?array $nothing ): ?array {
        $trouble = $method === $this->failing ? $this->trouble : '';
        $GLOBALS['wpdb']->last_error = $trouble === 'error' ? 'Deadlock found when trying to get lock' : '';
        $GLOBALS['wpdb']->dbh        = $trouble === 'gone' ? null : (object) [];
        return $trouble === '' ? $found : $nothing;
    }

    protected function tearDown(): void {
        Monkey\tearDown();
        parent::tearDown();
    }

    public function test_second_identical_resolve_hits_cache(): void {
        $resolver = new Resolver();
        $state    = [ 'brand' => [ 'acme' ] ];

        $first  = $resolver->resolve_ids( $state );
        $second = $resolver->resolve_ids( $state );

        self::assertSame( [ 1, 2, 3 ], $first );
        self::assertSame( [ 1, 2, 3 ], $second );
        self::assertSame( 1, $this->queryCount, 'The cached second call must not re-query the DB.' );
    }

    public function test_the_page_before_any_filter_is_remembered_too(): void {
        $GLOBALS['wpdb']->shouldReceive( 'get_results' )->once()->andReturn( [ self::BRAND ] );

        $first = ( new Resolver() )->resolve( [] );

        self::assertNull( $first['ids'] );
        self::assertSame( $first, ( new Resolver() )->resolve( [] ), 'Counted once, for the page most shoppers see.' );
    }

    #[DataProvider( 'trouble' )]
    public function test_matches_are_not_remembered_when_the_query_failed( string $trouble ): void {
        [ $this->failing, $this->trouble ] = [ 'get_col', $trouble ];
        self::assertSame( [], ( new Resolver() )->resolve_ids( [ 'brand' => [ 'acme' ] ] ) );

        $this->failing = '';
        self::assertSame( [ 1, 2, 3 ], ( new Resolver() )->resolve_ids( [ 'brand' => [ 'acme' ] ] ), 'Asked again, the database has an answer.' );
        self::assertSame( [ 1, 2, 3 ], ( new Resolver() )->resolve_ids( [ 'brand' => [ 'acme' ] ] ) );
        self::assertSame( 2, $this->queryCount, 'That one is remembered.' );
    }

    #[DataProvider( 'trouble' )]
    public function test_neither_is_a_page_with_counts_when_one_of_its_queries_failed( string $trouble ): void {
        $this->facets[] = [ 'name' => 'price', 'kind' => 'meta', 'display' => 'range', 'settings' => [] ];
        $GLOBALS['wpdb']->shouldReceive( 'get_results' )->andReturnUsing( fn() => $this->answer( 'get_results', [ self::BRAND, self::PRICE ], [] ) );
        $GLOBALS['wpdb']->shouldReceive( 'get_var' )->andReturnUsing( fn() => $this->answer( 'get_var', [ '3' ], null )[0] ?? null );
        $this->trouble = $trouble;

        foreach ( [ 'get_col', 'get_results', 'get_var' ] as $method ) {
            $this->cache   = [];
            $this->failing = $method;
            ( new Resolver() )->resolve( [ 'brand' => [ 'acme' ] ] );

            $this->failing = '';
            $answer        = ( new Resolver() )->resolve( [ 'brand' => [ 'acme' ] ] );
            self::assertSame( [ 1, 2, 3 ], $answer['ids'], $method );
            self::assertSame( 3, $answer['counts']['brand']['buckets'][0]['count'] ?? null, $method );
            self::assertSame( 9.0, $answer['counts']['price']['max'], $method );
        }
    }

    /** @return array<string, array{0: string}> */
    public static function trouble(): array {
        return [ 'an error' => [ 'error' ], 'no connection any more' => [ 'gone' ] ];
    }

    public function test_version_bump_busts_the_cache(): void {
        $resolver = new Resolver();
        $state    = [ 'brand' => [ 'acme' ] ];

        $resolver->resolve_ids( $state );           // query #1, cached under v0
        $this->indexVersion = 1;                    // an index write bumped the version
        $resolver->resolve_ids( $state );           // v1 key misses → query #2

        self::assertSame( 2, $this->queryCount, 'A version bump must invalidate the cached result.' );
    }

    public function test_per_user_reserved_keys_are_not_cached(): void {
        $resolver = new Resolver();
        // _bin_ids present → skip cache; both calls must re-query.
        $state = [ 'brand' => [ 'acme' ], '_bin_ids' => [ 5, 6 ] ];

        $resolver->resolve_ids( $state );
        $resolver->resolve_ids( $state );

        self::assertSame( 2, $this->queryCount, 'Filters carrying a reserved per-user key are never cached.' );
    }

    public function test_cache_disabled_via_filter(): void {
        Functions\when( 'apply_filters' )->alias( static function ( $hook, $value ) {
            return $hook === 'hof_resolver_cache_enabled' ? false : $value;
        } );

        $resolver = new Resolver();
        $state    = [ 'brand' => [ 'acme' ] ];

        $resolver->resolve_ids( $state );
        $resolver->resolve_ids( $state );

        self::assertSame( 2, $this->queryCount, 'The kill-switch filter disables caching.' );
    }
}
