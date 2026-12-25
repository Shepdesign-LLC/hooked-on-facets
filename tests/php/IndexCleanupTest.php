<?php
/**
 * @package HookedOnFacets\Tests
 */

declare(strict_types=1);

namespace HookedOnFacets\Tests;

use Brain\Monkey;
use Brain\Monkey\Functions;
use HookedOnFacets\Filter\Resolver;
use HookedOnFacets\Index\Cleanup;
use HookedOnFacets\Index\ReferencedPosts;
use HookedOnFacets\Indexer;
use HookedOnFacets\Routing\PrettyUrls;
use HookedOnFacets\Tests\Support\IndexDatabase;
use Mockery;
use Mockery\Adapter\Phpunit\MockeryPHPUnitIntegration;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * Earlier versions indexed drafts and showed their titles as labels. After an
 * update those rows are still there, and the public filter route hands them
 * out, so they are removed once, without a shopper waiting for it.
 */
final class IndexCleanupTest extends TestCase {
    use IndexDatabase;
    use MockeryPHPUnitIntegration;

    private const SECRET = 901;

    /** What kind of request this is: storefront, admin, ajax, cron, or a form a visitor sends to wp-admin. */
    private string $request = 'admin';

    protected function setUp(): void {
        parent::setUp();
        Monkey\setUp();
        $this->boot_index_database();
        Functions\when( 'wp_doing_cron' )->alias( fn() => $this->request === 'cron' );
        Functions\when( 'wp_doing_ajax' )->alias( fn() => $this->request === 'ajax' );
        Functions\when( 'is_admin' )->alias( fn() => in_array( $this->request, [ 'admin', 'ajax', 'form' ], true ) );
        Functions\when( 'current_user_can' )->alias( fn() => in_array( $this->request, [ 'admin', 'ajax' ], true ) );

        $this->options[ Indexer::OPTION_FACETS ] = [
            [ 'name' => 'color', 'kind' => 'meta', 'source' => 'color', 'display' => 'checkbox' ],
            [ 'name' => 'collection', 'kind' => 'meta', 'source' => 'collection', 'display' => 'checkbox', 'settings' => [ 'resolve' => 'post' ] ],
        ];
        $this->db->post( self::SECRET, 'draft', 'collection', 'Autumn secret' );
        foreach ( [ 1 => 'publish', 2 => 'draft', 3 => 'private' ] as $id => $status ) {
            $this->db->post( $id, $status );
            // As version 2.0.0 left them.
            $this->db->query( "INSERT INTO wp_hof_index (object_id, facet_name, facet_value, facet_display) VALUES ($id, 'color', 'red', 'Red'), ($id, 'collection', '901', 'Autumn secret')" );
        }
    }

    protected function tearDown(): void {
        unset( $GLOBALS['wpdb'] );
        Monkey\tearDown();
        parent::tearDown();
    }

    private function visit( string $request ): void {
        $this->request = $request;
        ( new Cleanup( new Indexer(), new ReferencedPosts( new Indexer() ) ) )->maybe_run();
    }

    private function red(): array {
        return $this->db->indexed( 'color', 'red' );
    }

    #[DataProvider( 'requests_nobody_waits_for' )]
    public function test_rows_of_unpublished_posts_are_removed_behind_the_scenes( string $request ): void {
        self::assertSame( [ 1, 2, 3 ], ( new Resolver() )->resolve_ids( [ 'color' => [ 'red' ] ] ), 'What the update finds.' );

        $this->visit( $request );

        self::assertSame( [ 1 ], ( new Resolver() )->resolve_ids( [ 'color' => [ 'red' ] ] ) );
        self::assertSame( [], $this->db->indexed( 'collection', (string) self::SECRET ), 'Nor does anybody read the title of a draft.' );
        self::assertFalse( ( new Indexer() )->is_stale(), 'An update must not ask every store to rebuild.' );
    }

    /** @return array<string, array{0: string}> */
    public static function requests_nobody_waits_for(): array {
        return [ 'an admin page' => [ 'admin' ], 'a scheduled task' => [ 'cron' ] ];
    }

    #[DataProvider( 'requests_of_visitors' )]
    public function test_a_visitor_never_waits_for_it( string $request ): void {
        $this->visit( $request );

        self::assertSame( [ 1, 2, 3 ], $this->red() );
    }

    /** @return array<string, array{0: string}> */
    public static function requests_of_visitors(): array {
        return [ 'the store' => [ 'store' ], 'a request from a script' => [ 'ajax' ], 'a form sent to wp-admin' => [ 'form' ] ];
    }

    public function test_it_happens_once(): void {
        $this->visit( 'admin' );
        $GLOBALS['wpdb'] = Mockery::mock(); // Any call to it fails.

        $this->visit( 'admin' );

        self::assertSame( 1, $this->options[ Cleanup::DONE_OPTION ] );
    }

    /** WordPress keeps the rules of version 2.0.0, which don't fit a shop page with a name in another script. */
    public function test_an_update_has_the_rules_for_filter_addresses_written_again(): void {
        $this->options['permalink_structure'] = '/%postname%/';

        $this->visit( 'admin' );
        self::assertArrayNotHasKey( PrettyUrls::FLUSH_FLAG, $this->options, 'Without such addresses there is nothing to do.' );

        unset( $this->options[ Cleanup::DONE_OPTION ] );
        $this->options[ PrettyUrls::OPTION ] = [ 'enabled' => true, 'base' => 'filter' ];
        $this->visit( 'admin' );
        self::assertSame( 1, $this->options[ PrettyUrls::FLUSH_FLAG ] );
    }

    public function test_when_the_database_is_busy_the_next_request_tries_again(): void {
        $this->db->failures = array_fill( 0, 3, [ 'DELETE', 1205 ] );
        $this->visit( 'admin' );
        self::assertSame( [ 1, 2, 3 ], $this->red() );

        $this->visit( 'admin' );
        self::assertSame( [ 1 ], $this->red() );
    }

    public function test_it_waits_until_other_plugins_have_their_post_types(): void {
        $cleanup = new Cleanup( new Indexer(), new ReferencedPosts( new Indexer() ) );
        $cleanup->register_hooks();

        self::assertGreaterThan( 20, has_action( 'init', [ $cleanup, 'maybe_run' ] ) );
    }
}
