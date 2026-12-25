<?php
/**
 * @package HookedOnFacets\Tests
 */

declare(strict_types=1);

namespace HookedOnFacets\Tests;

use Brain\Monkey;
use Brain\Monkey\Functions;
use HookedOnFacets\Admin\MenuRegistrar;
use PHPUnit\Framework\TestCase;

/**
 * The admin registers one top-level item and no submenu (the nine screens
 * live in the app's own rail), names itself in lowercase, and prints the
 * design tokens where they can actually override the bundle's defaults.
 */
final class MenuRegistrarTest extends TestCase {

    protected function setUp(): void {
        parent::setUp();
        Monkey\setUp();
        Functions\when( '__' )->returnArg();
        Functions\when( 'apply_filters' )->alias( static fn( $hook, $value ) => $value );
        Functions\when( 'get_option' )->alias( static fn( $name, $default = false ) => $default );
    }

    protected function tearDown(): void {
        Monkey\tearDown();
        parent::tearDown();
    }

    public function test_registers_exactly_one_top_level_menu_and_no_submenu(): void {
        $calls = [];
        Functions\when( 'add_menu_page' )->alias( static function ( ...$args ) use ( &$calls ) {
            $calls[] = $args;
            return 'toplevel_page_hooked-on-facets';
        } );
        Functions\expect( 'add_submenu_page' )->never();

        ( new MenuRegistrar() )->register_menu();

        self::assertCount( 1, $calls );
        self::assertSame( 'manage_options', $calls[0][2] );
        self::assertSame( 'hooked-on-facets', $calls[0][3] );
    }

    public function test_the_menu_names_the_plugin_in_lowercase(): void {
        $calls = [];
        Functions\when( 'add_menu_page' )->alias( static function ( ...$args ) use ( &$calls ) {
            $calls[] = $args;
            return '';
        } );

        ( new MenuRegistrar() )->register_menu();

        self::assertSame( 'hooked on facets', $calls[0][0], 'Page title' );
        self::assertSame( 'hooked on facets', $calls[0][1], 'Menu label' );
    }

    /** The app is English on every site, so a right-to-left language must not mirror it. */
    public function test_the_page_says_that_the_app_is_english_and_reads_left_to_right(): void {
        ob_start();
        ( new MenuRegistrar() )->render_page();
        $page = (string) ob_get_clean();

        self::assertMatchesRegularExpression( '/^<div id="hof-admin-root"[^>]* dir="ltr"[^>]*><\/div>$/', $page );
        self::assertMatchesRegularExpression( '/^<div id="hof-admin-root"[^>]* lang="en"[^>]*><\/div>$/', $page );
    }

    /**
     * What wp-admin/js/svg-painter.js does to a base64 menu icon: three regexes
     * that rewrite double-quoted fills and styles to one scheme color.
     */
    private static function painted_by_wordpress( string $data_uri, string $color = '#fff' ): string {
        $prefix = 'data:image/svg+xml;base64,';
        self::assertStringStartsWith( $prefix, $data_uri );
        $svg = (string) base64_decode( substr( $data_uri, strlen( $prefix ) ), true );

        $svg = (string) preg_replace( '/fill="(.+?)"/', 'fill="' . $color . '"', $svg );
        $svg = (string) preg_replace( '/style="(.+?)"/', 'style="fill:' . $color . '"', $svg );
        return (string) preg_replace( '/fill:.*?;/', 'fill: ' . $color . ';', $svg );
    }

    /** How each plane of the mark ends up looking: fill plus opacity. */
    private static function plane_looks( string $svg ): array {
        $xml = simplexml_load_string( $svg );
        self::assertNotFalse( $xml, 'The icon is well-formed SVG' );

        $looks = [];
        foreach ( $xml->path as $path ) {
            $looks[] = strtolower( (string) $path['fill'] ) . '/' . ( (string) $path['fill-opacity'] ?: '1' );
        }
        return $looks;
    }

    public function test_the_mark_keeps_its_three_planes_after_wordpress_repaints_it(): void {
        foreach ( [ 'at rest' => false, 'on our screen' => true ] as $when => $current ) {
            $svg   = self::painted_by_wordpress( MenuRegistrar::menu_icon( $current ) );
            $looks = self::plane_looks( $svg );

            self::assertCount( 3, $looks, $when );
            self::assertCount( 3, array_unique( $looks ), "Three distinct planes $when, not a flat blob" );
            self::assertStringContainsString( '#D85A30', $svg, "The spark stays coral $when" );
        }
    }

    /** The scheme Light has a gray for current icons, on a gray bar. */
    public function test_the_mark_keeps_brand_colors_at_rest_and_is_white_when_current_in_every_scheme(): void {
        foreach ( [ '#fff', '#ccc', '#123456' ] as $scheme ) {
            $rest    = self::plane_looks( self::painted_by_wordpress( MenuRegistrar::menu_icon( false ), $scheme ) );
            $current = self::plane_looks( self::painted_by_wordpress( MenuRegistrar::menu_icon( true ), $scheme ) );

            self::assertSame( [ '#9a93ea/1', '#7f77dd/1', '#534ab7/1' ], $rest, $scheme );
            self::assertSame( [ '#fff/1', '#fff/.72', '#fff/.45' ], $current, $scheme );
        }
    }

    /**
     * WordPress gives an entry the highlight color while it is pointed at or
     * has the keyboard focus, and purple is hard to see on most of them.
     */
    public function test_the_mark_is_white_while_its_entry_is_highlighted_on_every_admin_page(): void {
        $inline = [];
        Functions\when( 'current_user_can' )->justReturn( true );
        Functions\when( 'wp_add_inline_style' )->alias( static function ( string $handle, string $css ) use ( &$inline ): bool {
            $inline[ $handle ] = $css;
            return true;
        } );

        ( new MenuRegistrar() )->enqueue_assets( 'index.php' );

        $css  = $inline['wp-admin'] ?? '';
        $item = '#adminmenu #toplevel_page_hooked-on-facets';
        foreach ( [ "$item:hover .wp-menu-image", "$item a:focus-visible .wp-menu-image" ] as $image ) {
            self::assertMatchesRegularExpression( '/' . preg_quote( $image, '/' ) . '[ ,][^}]*background-size: 0;/', $css, 'The resting mark is out of the way' );
            self::assertStringContainsString( $image . '::before', $css, 'The white one takes its place' );
        }
        self::assertStringContainsString( 'url("' . MenuRegistrar::menu_icon( true ) . '")', $css );
    }

    public function test_who_cannot_see_the_entry_gets_no_styles_for_it(): void {
        Functions\when( 'current_user_can' )->justReturn( false );
        Functions\expect( 'wp_add_inline_style' )->never();

        ( new MenuRegistrar() )->enqueue_assets( 'index.php' );

        self::addToAssertionCount( 1 );
    }

    public function test_the_menu_uses_the_current_icon_only_on_the_plugins_own_screen(): void {
        $icon = null;
        Functions\when( 'add_menu_page' )->alias( static function ( ...$args ) use ( &$icon ) {
            $icon = $args[5];
            return '';
        } );

        unset( $GLOBALS['plugin_page'] );
        ( new MenuRegistrar() )->register_menu();
        self::assertSame( MenuRegistrar::menu_icon( false ), $icon );

        $GLOBALS['plugin_page'] = MenuRegistrar::PAGE_SLUG;
        ( new MenuRegistrar() )->register_menu();
        unset( $GLOBALS['plugin_page'] );
        self::assertSame( MenuRegistrar::menu_icon( true ), $icon );
    }

    public function test_the_app_header_draws_the_same_mark_as_the_menu(): void {
        $shell = (string) file_get_contents( dirname( __DIR__, 2 ) . '/admin/src/components/Shell.jsx' );
        $svg   = (string) base64_decode( substr( MenuRegistrar::menu_icon( false ), strlen( 'data:image/svg+xml;base64,' ) ), true );

        preg_match_all( "/ d='([^']+)'/", $svg, $planes );
        self::assertCount( 3, $planes[1] );
        foreach ( $planes[1] as $path ) {
            self::assertStringContainsString( 'd="' . $path . '"', $shell );
        }
    }

    private function call( string $method, mixed ...$args ): mixed {
        $m = new \ReflectionMethod( MenuRegistrar::class, $method );
        $m->setAccessible( true );
        return $m->invoke( new MenuRegistrar(), ...$args );
    }

    public function test_default_tokens_carry_the_brand_palette(): void {
        $tokens = $this->call( 'css_tokens' );

        self::assertSame( '#534AB7', $tokens['--hof-primary'] );
        self::assertSame( '#FFFFFF', $tokens['--hof-on-primary'] );
        self::assertSame( '#F7F7F5', $tokens['--hof-bg'] );
        self::assertSame( '#E6E4DF', $tokens['--hof-border'] );
        self::assertSame( '#D85A30', $tokens['--hof-danger'] );
        self::assertStringStartsWith( "'Geist Variable'", $tokens['--hof-font'] );
    }

    public function test_the_token_block_targets_the_page_body_and_the_app_root(): void {
        $css = (string) $this->call( 'token_css_block', [ '--hof-primary' => '#123456' ] );

        self::assertStringStartsWith( 'body.toplevel_page_hooked-on-facets, .hof-admin, #hof-admin-root {', $css );
        self::assertStringContainsString( '--hof-primary: #123456;', $css );
    }

    public function test_the_token_block_strips_anything_that_could_break_out(): void {
        $css = (string) $this->call( 'token_css_block', [ '--hof-primary' => 'red; } body { display:none', 'bad key!' => '#fff' ] );

        self::assertStringNotContainsString( '}', substr( $css, strpos( $css, '{' ) + 1, -1 ) );
        self::assertStringNotContainsString( 'bad key!', $css );
        self::assertStringContainsString( '--hof-primary:', $css );
    }
}
