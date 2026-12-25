<?php
/**
 * @package HookedOnFacets\Tests
 */

declare(strict_types=1);

namespace HookedOnFacets\Tests;

use Brain\Monkey;
use Brain\Monkey\Functions;
use HookedOnFacets\Activator;
use HookedOnFacets\Tests\Support\FakePrepare;
use Mockery;
use Mockery\Adapter\Phpunit\MockeryPHPUnitIntegration;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * What the owner reads when the database is too old to combine filters, and
 * what happens to the index of a network site that is deleted.
 */
final class ActivatorTest extends TestCase {
    use MockeryPHPUnitIntegration;

    /** Whether wpdb stays silent about errors. */
    private bool $quiet = false;

    protected function setUp(): void {
        parent::setUp();
        Monkey\setUp();
        Functions\stubTranslationFunctions();
        Functions\stubEscapeFunctions();
    }

    protected function tearDown(): void {
        unset( $GLOBALS['wpdb'] );
        Monkey\tearDown();
        parent::tearDown();
    }

    /** What the notice says on this screen, to somebody who may or may not manage plugins. */
    private function notice( ?string $screen, bool $may = true ): string {
        Functions\when( 'get_current_screen' )->justReturn( $screen === null ? null : (object) [ 'id' => $screen ] );
        Functions\when( 'current_user_can' )->alias( static fn( $cap ) => $may && $cap === 'activate_plugins' );
        ob_start();
        Activator::database_notice();
        return (string) ob_get_clean();
    }

    /** A database that knows INTERSECT, or one that calls it a syntax error. */
    private function database( bool $can_intersect, string $version = '8.0.30' ): void {
        $wpdb = Mockery::mock();
        $wpdb->shouldReceive( 'suppress_errors' )->andReturnUsing( function ( bool $quiet = true ): bool {
            [ $before, $this->quiet ] = [ $this->quiet, $quiet ];
            return $before;
        } );
        $wpdb->shouldReceive( 'get_var' )->with( 'SELECT 1 INTERSECT SELECT 1' )->andReturnUsing( function () use ( $can_intersect ): ?string {
            self::assertTrue( $this->quiet || $can_intersect, 'An error the plugin expects belongs in no log.' );
            return $can_intersect ? '1' : null;
        } );
        $wpdb->shouldReceive( 'db_server_info' )->andReturn( $version );
        $GLOBALS['wpdb'] = $wpdb;
    }

    // ── a database that is too old ───────────────────────────────────────

    #[DataProvider( 'our_screens' )]
    public function test_the_owner_is_told_that_the_database_cannot_combine_filters( string $screen ): void {
        $this->database( false, '5.7.44-<log>' );

        $notice = $this->notice( $screen );

        self::assertStringContainsString( 'notice-error', $notice );
        self::assertStringContainsString( 'needs MySQL 8.0.31 or MariaDB 10.3', $notice );
        self::assertStringContainsString( 'your site runs 5.7.44-&lt;log&gt;.', $notice );
        self::assertStringNotContainsString( 'One filter works', $notice, 'Not on MySQL 5.7, which knows no WITH either.' );
        self::assertFalse( $this->quiet, 'Errors are reported again afterwards.' );
    }

    #[DataProvider( 'our_screens' )]
    public function test_nothing_is_said_when_it_can( string $screen ): void {
        $this->database( true );

        self::assertSame( '', $this->notice( $screen ) );
    }

    /** @return array<string, array{0: string}> */
    public static function our_screens(): array {
        return [ 'the list of plugins' => [ 'plugins' ], 'our own screen' => [ 'toplevel_page_hooked-on-facets' ] ];
    }

    public function test_nobody_else_is_bothered_and_the_database_is_not_asked(): void {
        $GLOBALS['wpdb'] = Mockery::mock(); // Any call to it fails.

        self::assertSame( '', $this->notice( 'edit-product' ), 'Another screen.' );
        self::assertSame( '', $this->notice( null ), 'No screen at all.' );
        self::assertSame( '', $this->notice( 'plugins', false ), 'Somebody who cannot do anything about it.' );
    }

    // ── an update that comes without an activation ───────────────────────

    /**
     * Adding an index to a large table takes a while, and shoppers keep coming.
     *
     * @param string|null $lock What the database says when asked for the lock.
     */
    #[DataProvider( 'locks' )]
    public function test_only_one_request_updates_the_table( string $installed, ?string $lock, int $waits, bool $updates ): void {
        $options = [ Activator::DB_VERSION_OPTION => $installed ];
        Functions\when( 'get_option' )->alias( static function ( $name, $default = false ) use ( &$options ) {
            return $options[ $name ] ?? $default;
        } );
        Functions\when( 'update_option' )->alias( static function ( $name, $value ) use ( &$options ): bool {
            $options[ $name ] = $value;
            return true;
        } );
        Functions\expect( 'dbDelta' )->times( $updates ? 1 : 0 );
        $asked = [];
        $wpdb  = $GLOBALS['wpdb'] = Mockery::mock();
        $wpdb->prefix = 'wp_';
        $wpdb->shouldReceive( 'suppress_errors' )->andReturn( false );
        $wpdb->shouldReceive( 'get_charset_collate' )->andReturn( '' );
        $wpdb->shouldReceive( 'prepare' )->andReturnUsing( static fn( string $sql, mixed ...$args ): string => FakePrepare::sql( $sql, $args ) );
        $wpdb->shouldReceive( 'get_var' )->andReturnUsing( static function ( string $sql ) use ( &$asked, $lock ): ?string {
            if ( ! str_contains( $sql, '_LOCK(' ) ) {
                return null;
            }
            $asked[] = $sql;
            return $lock;
        } );

        Activator::upgrade();

        self::assertSame( $updates ? Activator::DB_VERSION : $installed, $options[ Activator::DB_VERSION_OPTION ] );
        self::assertStringEndsWith( ", {$waits} )", $asked[0] );
        self::assertCount( $lock === '1' ? 2 : 1, $asked, 'Given back only by the one who has it.' );
    }

    /** @return array<string, array{0: string, 1: ?string, 2: int, 3: bool}> */
    public static function locks(): array {
        return [
            'the first one to come'                => [ '1.2.0', '1', 0, true ],
            'one that comes while it is at work'   => [ '1.2.0', '0', 0, false ],
            'a database without such locks'        => [ '1.2.0', null, 0, true ],
            'a new site, which has no table yet'   => [ '', '1', 10, true ],
        ];
    }

    public function test_a_table_that_is_up_to_date_costs_no_query(): void {
        Functions\when( 'get_option' )->justReturn( Activator::DB_VERSION );
        $GLOBALS['wpdb'] = Mockery::mock(); // Any call to it fails.

        Activator::upgrade();

        $this->addToAssertionCount( 1 );
    }

    // ── the index that another one replaced ──────────────────────────────

    /** @param string[] $has */
    #[DataProvider( 'indexes' )]
    public function test_the_replaced_index_goes_once_the_new_one_is_there( array $has, bool $goes ): void {
        Functions\expect( 'dbDelta' )->once();
        $changed = [];
        $wpdb    = $GLOBALS['wpdb'] = Mockery::mock();
        $wpdb->prefix = 'wp_';
        $wpdb->shouldReceive( 'get_charset_collate' )->andReturn( '' );
        $wpdb->shouldReceive( 'prepare' )->andReturnUsing( static fn( string $sql, mixed ...$args ): string => FakePrepare::sql( $sql, $args ) );
        $wpdb->shouldReceive( 'get_var' )->andReturnUsing( static fn( string $sql ): ?string => preg_match( "/Key_name = '(\\w+)'/", $sql, $index ) && in_array( $index[1], $has, true ) ? 'wp_hof_index' : null );
        $wpdb->shouldReceive( 'query' )->andReturnUsing( static function ( string $sql ) use ( &$changed ): bool {
            $changed[] = $sql;
            return true;
        } );

        Activator::install_index_table();

        self::assertSame( $goes ? [ 'ALTER TABLE `wp_hof_index` DROP INDEX object_facet' ] : [], $changed );
    }

    /** @return array<string, array{0: string[], 1: bool}> */
    public static function indexes(): array {
        return [
            'an update'                        => [ [ 'object_facet', 'object_values' ], true ],
            'a new site'                       => [ [ 'object_values' ], false ],
            'an update that could not add one' => [ [ 'object_facet' ], false ],
        ];
    }

    // ── a network site that is deleted ───────────────────────────────────

    public function test_the_index_goes_with_its_site(): void {
        $GLOBALS['wpdb'] = Mockery::mock();
        $GLOBALS['wpdb']->shouldReceive( 'get_blog_prefix' )->with( 7 )->andReturn( 'wp_7_' );

        self::assertSame( [ 'posts' => 'wp_7_posts', 0 => 'wp_7_hof_index' ], Activator::drop_with_site( [ 'posts' => 'wp_7_posts' ], 7 ) );
    }

    // ── and WordPress calls both ─────────────────────────────────────────

    #[DataProvider( 'hooks' )]
    public function test_it_is_hooked_up( string $hook, string $method ): void {
        // The plugin's main file needs a running WordPress, so this only reads it.
        $main = php_strip_whitespace( dirname( __DIR__, 2 ) . '/hooked-on-facets.php' );

        self::assertStringContainsString( "( '{$hook}', [ \\HookedOnFacets\\Activator::class, '{$method}' ]", $main );
    }

    /** @return array<string, array{0: string, 1: string}> */
    public static function hooks(): array {
        return [ 'the notice' => [ 'admin_notices', 'database_notice' ], 'the deleted site' => [ 'wpmu_drop_tables', 'drop_with_site' ] ];
    }
}
