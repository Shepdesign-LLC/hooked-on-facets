<?php
/**
 * @package HookedOnFacets\Tests
 */

declare(strict_types=1);

namespace HookedOnFacets\Tests;

use Brain\Monkey;
use Brain\Monkey\Functions;
use HookedOnFacets\Filter\Resolver;
use HookedOnFacets\Tests\Support\SqliteWpdb;
use Mockery\Adapter\Phpunit\MockeryPHPUnitIntegration;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

require_once HOF_PLUGIN_DIR . 'includes/uninstall.php';

/**
 * Deleting the plugin removes all it stored, for owners who asked for that.
 * The list of options is written by hand, so this compares it with the code.
 */
final class UninstallTest extends TestCase {
    use MockeryPHPUnitIntegration;

    protected function setUp(): void {
        parent::setUp();
        Monkey\setUp();
        Functions\when( 'wp_using_ext_object_cache' )->justReturn( false );
    }

    protected function tearDown(): void {
        unset( $GLOBALS['wpdb'] );
        Monkey\tearDown();
        parent::tearDown();
    }

    /**
     * Names of the options one file stores: the first argument of every
     * update_option() and add_option(), a literal or a class constant.
     *
     * @return string[]
     */
    private static function stored_in( string $php ): array {
        $php = implode( '', array_map( static fn( $t ) => $t->is( [ T_COMMENT, T_DOC_COMMENT ] ) ? '' : $t->text, \PhpToken::tokenize( $php ) ) );
        preg_match_all( '/\b(?:update|add)_option\(\s*([^,]+?)\s*,/', $php, $calls );
        preg_match( '/^namespace ([\w\\\\]+);/m', $php, $namespace );
        preg_match( '/^(?:final |abstract )*class (\w+)/m', $php, $class );
        preg_match_all( '/^use ([\w\\\\]+);/m', $php, $imports );

        return array_map( static function ( string $name ) use ( $namespace, $class, $imports ): string {
            if ( $name[0] === "'" ) {
                return trim( $name, "'" );
            }
            [ $owner, $constant ] = explode( '::', $name ) + [ 1 => '' ];
            $imported = preg_grep( '/\\\\' . preg_quote( $owner, '/' ) . '$/', $imports[1] );
            $owner    = match ( true ) {
                $owner === 'self'   => ( $namespace[1] ?? '' ) . '\\' . ( $class[1] ?? '' ),
                $owner[0] === '\\'  => $owner,
                $imported !== []    => reset( $imported ),
                default             => ( $namespace[1] ?? '' ) . '\\' . $owner,
            };
            self::assertTrue( defined( "{$owner}::{$constant}" ), "Say which option {$name} is, so this test can read it." );
            return constant( "{$owner}::{$constant}" );
        }, $calls[1] );
    }

    public function test_every_option_the_code_stores_is_on_the_list(): void {
        $stored = [];
        foreach ( [ 'src', 'includes', 'integrations', 'hooked-on-facets.php' ] as $where ) {
            $path  = HOF_PLUGIN_DIR . $where;
            $files = is_dir( $path ) ? new \RecursiveIteratorIterator( new \RecursiveDirectoryIterator( $path, \FilesystemIterator::SKIP_DOTS ) ) : [ new \SplFileInfo( $path ) ];
            foreach ( $files as $file ) {
                if ( $file->getExtension() === 'php' ) {
                    $stored = array_merge( $stored, self::stored_in( (string) file_get_contents( $file->getPathname() ) ) );
                }
            }
        }
        $stored = array_values( array_unique( $stored ) );

        self::assertContains( 'hof_facets', $stored, 'The search itself works.' );
        self::assertSame( [], array_values( array_diff( $stored, HOF_UNINSTALL_OPTIONS ) ), 'Add these to HOF_UNINSTALL_OPTIONS.' );
    }

    public function test_the_search_finds_every_way_to_name_an_option(): void {
        $php = <<<'CODE'
        <?php
        namespace HookedOnFacets\Api;
        use HookedOnFacets\Indexer;
        // update_option( 'hof_only_a_comment', 1 )
        final class Example {
            function a() { update_option( 'hof_literal', 1, false ); add_option('hof_added', 1); }
            function b() { update_option( Indexer::OPTION_FACETS, [], true ); update_option(
                \HookedOnFacets\Routing\PrettyUrls::FLUSH_FLAG, 1, false ); }
        }
        CODE;

        self::assertSame( [ 'hof_literal', 'hof_added', 'hof_facets', 'hof_flush_rewrites' ], self::stored_in( $php ) );
    }

    /** What is left of the plugin's options after it was deleted. */
    private function options_left( bool $opted_in, ?callable $delete_transient = null, ?callable $fill = null ): array {
        $options = array_fill_keys( HOF_UNINSTALL_OPTIONS, 'something' );
        $options['hof_uninstall_remove_data'] = $opted_in;
        Functions\when( 'is_multisite' )->justReturn( false );
        Functions\when( 'get_option' )->alias( static function ( $name, $default = false ) use ( &$options ) {
            return $options[ $name ] ?? $default;
        } );
        Functions\when( 'delete_option' )->alias( static function ( $name ) use ( &$options ) {
            unset( $options[ $name ] );
            return true;
        } );
        foreach ( [ 'delete_metadata', 'delete_transient', 'wp_unschedule_hook' ] as $function ) {
            Functions\when( $function )->justReturn( true );
        }
        if ( $delete_transient !== null ) {
            Functions\when( 'delete_transient' )->alias( $delete_transient );
        }
        $GLOBALS['wpdb'] = new SqliteWpdb();
        if ( $fill !== null ) {
            $fill();
        }

        \hof_uninstall();

        return array_keys( $options );
    }

    public function test_nothing_is_removed_unless_the_owner_asked_for_it(): void {
        self::assertSame( HOF_UNINSTALL_OPTIONS, $this->options_left( false ) );
        self::assertSame( [], $GLOBALS['wpdb']->indexed( 'color', 'red' ), 'The table is still there to ask.' );
    }

    public function test_then_every_option_and_the_index_go(): void {
        self::assertSame( [], $this->options_left( true ) );
        $this->expectException( \PDOException::class );
        $GLOBALS['wpdb']->indexed( 'color', 'red' );
    }

    /** There are hundreds of places, so one query takes them all. It is written by hand on uninstall, because the plugin's classes are not loaded then. */
    #[DataProvider( 'ways_to_go' )]
    public function test_and_so_do_all_remembered_numbers( bool $deleted ): void {
        $others = [ '_transient_hofXnumbers_1', '_transient_doing_cron', 'hof_numbers_of_another_plugin' ];
        $fill   = static function () use ( $others ): void {
            foreach ( [ '_transient_hof_numbers_7', '_transient_timeout_hof_numbers_7', '_transient_hof_numbers_all_255', '_transient_timeout_hof_numbers_all_255', '_transient_hof_numbers_typed_31', '_transient_timeout_hof_numbers_typed_31', ...$others ] as $name ) {
                $GLOBALS['wpdb']->option( $name, 'something' );
            }
        };

        if ( $deleted ) {
            $this->options_left( true, null, $fill );
        } else {
            $GLOBALS['wpdb'] = new SqliteWpdb();
            $fill();
            Resolver::forget_numbers();
        }

        self::assertSame( $others, $GLOBALS['wpdb']->get_col( 'SELECT option_name FROM wp_options ORDER BY rowid' ) );
    }

    /** @return array<string, array{0: bool}> */
    public static function ways_to_go(): array {
        return [ 'when the plugin is switched off' => [ false ], 'when it is deleted' => [ true ] ];
    }

    /** There they are not in the database at all. */
    public function test_with_a_persistent_object_cache_each_place_is_emptied(): void {
        $emptied = [];
        $note    = static function ( string $name ) use ( &$emptied ): bool {
            $emptied[] = $name;
            return true;
        };
        Functions\when( 'delete_transient' )->alias( $note );
        Functions\when( 'wp_using_ext_object_cache' )->justReturn( true );
        $GLOBALS['wpdb'] = new SqliteWpdb();
        Resolver::forget_numbers();
        $by_the_plugin = $emptied;
        $emptied       = [];
        $this->options_left( true, $note );

        self::assertCount( 3 * Resolver::PLACES, $by_the_plugin );
        self::assertSame( [], array_diff( $by_the_plugin, $emptied ) );
    }

    /** Each site of a network keeps its data until its own owner says otherwise. */
    public function test_on_a_network_every_site_decides_for_itself(): void {
        $options = array_fill_keys( [ 1, 2, 3 ], array_fill_keys( HOF_UNINSTALL_OPTIONS, 'something' ) );
        $options[1]['hof_uninstall_remove_data'] = $options[3]['hof_uninstall_remove_data'] = false;
        $visited = [ 1 ]; // Where WordPress is, and the way back.
        $dropped = [];

        $GLOBALS['wpdb']         = new SqliteWpdb();
        $GLOBALS['wpdb']->before = static function ( string $sql ) use ( &$dropped ): void {
            if ( preg_match( '/^DROP TABLE.*?(wp_\w+)/', $sql, $table ) ) {
                $dropped[] = $table[1];
            }
        };
        Functions\when( 'is_multisite' )->justReturn( true );
        Functions\when( 'get_sites' )->justReturn( [ 1, 2, 3 ] );
        Functions\when( 'switch_to_blog' )->alias( static function ( int $site ) use ( &$visited ): bool {
            $visited[]                = $site;
            $GLOBALS['wpdb']->prefix = $site === 1 ? 'wp_' : "wp_{$site}_";
            return true;
        } );
        Functions\when( 'restore_current_blog' )->alias( static function () use ( &$visited ): bool {
            array_pop( $visited );
            return true;
        } );
        Functions\when( 'get_option' )->alias( static function ( $name, $default = false ) use ( &$options, &$visited ) {
            return $options[ end( $visited ) ][ $name ] ?? $default;
        } );
        Functions\when( 'delete_option' )->alias( static function ( $name ) use ( &$options, &$visited ): bool {
            unset( $options[ end( $visited ) ][ $name ] );
            return true;
        } );
        foreach ( [ 'delete_metadata', 'delete_transient', 'wp_unschedule_hook' ] as $function ) {
            Functions\when( $function )->justReturn( true );
        }

        \hof_uninstall();

        self::assertSame( [ 'wp_2_hof_index' ], $dropped );
        self::assertSame( [ 1 => count( HOF_UNINSTALL_OPTIONS ), 2 => 0, 3 => count( HOF_UNINSTALL_OPTIONS ) ], array_map( 'count', $options ) );
        self::assertSame( [ 1 ], $visited, 'It ends on the site it started from.' );
    }
}
