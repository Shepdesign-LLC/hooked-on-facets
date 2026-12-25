<?php
/**
 * @package HookedOnFacets\Tests
 */

declare(strict_types=1);

namespace HookedOnFacets\Tests;

use Brain\Monkey;
use Brain\Monkey\Functions;
use HookedOnFacets\Design\CustomCssMove;
use HookedOnFacets\Design\DesignTokens;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * CSS that a site saved in 2.0.0 moves to WordPress's Additional CSS. A shop
 * must look the same afterwards, and nothing may get lost on the way.
 */
final class CustomCssMoveTest extends TestCase {

    private const NOTE = "/* From Hooked on Facets, Styles */\n";

    /** @var array<string, mixed> */
    private array $options = [];

    /** What WordPress holds as Additional CSS. */
    private string $additional = '';

    private int $writes = 0;

    protected function setUp(): void {
        parent::setUp();
        Monkey\setUp();
        Functions\when( 'get_option' )->alias( fn( $name, $default = false ) => $this->options[ $name ] ?? $default );
        Functions\when( 'update_option' )->alias( function ( $name, $value ) {
            $this->options[ $name ] = $value;
            return true;
        } );
        Functions\when( 'wp_cache_delete' )->justReturn( true );
        Functions\when( 'is_customize_preview' )->justReturn( false );
        Functions\when( 'wp_is_block_theme' )->justReturn( false );
        Functions\when( 'wp_get_custom_css' )->alias( fn() => $this->additional );
        Functions\when( 'wp_update_custom_css_post' )->alias( function ( $css ) {
            $this->writes++;
            $this->additional = $css;
            return new \WP_Post( [ 'post_type' => 'custom_css' ] );
        } );
    }

    protected function tearDown(): void {
        Monkey\tearDown();
        parent::tearDown();
    }

    /** @param array<string, mixed> $over */
    private function saved( string $css, array $over = [] ): void {
        $this->options[ DesignTokens::OPTION ] = $over + [
            'tokens'     => [ '--hof-primary' => '#112233' ],
            'custom_css' => $css,
            'scope'      => 'site',
            'facet'      => '',
        ];
    }

    public function test_it_moves_after_what_is_there_and_the_colors_stay(): void {
        $this->additional = 'body{margin:0}';
        $css              = "/* Don't touch */\n.a > .b{color:red}\n@media (width < 600px){.a{content:\"\\201C\"}}";
        $this->saved( $css );

        ( new CustomCssMove() )->move();

        self::assertSame( "body{margin:0}\n\n" . self::NOTE . $css, $this->additional );
        self::assertSame( [ 'tokens' => [ '--hof-primary' => '#112233' ] ], $this->options[ DesignTokens::OPTION ] );
    }

    public function test_it_moves_once(): void {
        $this->saved( '.a{color:red}' );
        ( new CustomCssMove() )->move();
        ( new CustomCssMove() )->move();
        self::assertSame( 1, $this->writes );

        $this->saved( '.a{color:red}' ); // a second request that began before the first was done
        ( new CustomCssMove() )->move();
        self::assertSame( 1, $this->writes );
        self::assertArrayNotHasKey( 'custom_css', $this->options[ DesignTokens::OPTION ] );
    }

    public function test_what_wordpress_does_not_store_stays_and_saving_colors_keeps_it(): void {
        Functions\when( 'wp_update_custom_css_post' )->justReturn( new \stdClass() ); // a WP_Error
        $this->saved( '.a{color:red}' );

        ( new CustomCssMove() )->move();
        self::assertSame( '.a{color:red}', $this->options[ DesignTokens::OPTION ]['custom_css'] );

        DesignTokens::save( [ 'tokens' => [ '--hof-primary' => '#445566' ] ] );
        self::assertSame( '.a{color:red}', $this->options[ DesignTokens::OPTION ]['custom_css'] );
        self::assertSame( [ '--hof-primary' => '#445566' ], $this->options[ DesignTokens::OPTION ]['tokens'] );
    }

    public function test_a_preview_of_another_theme_moves_nothing(): void {
        Functions\when( 'is_customize_preview' )->justReturn( true );
        $this->saved( '.a{color:red}' );

        ( new CustomCssMove() )->move();

        self::assertSame( 0, $this->writes );
        self::assertArrayHasKey( 'custom_css', $this->options[ DesignTokens::OPTION ] );
    }

    /** 2.0.0 stored the field with every save, mostly empty. */
    #[DataProvider( 'nothing_to_move' )]
    public function test_a_site_without_css_gets_no_additional_css( mixed $stored ): void {
        $this->options[ DesignTokens::OPTION ] = $stored;

        ( new CustomCssMove() )->move();

        self::assertSame( 0, $this->writes );
    }

    /** @return array<string, array{0: mixed}> */
    public static function nothing_to_move(): array {
        return [
            'nothing saved' => [ [] ],
            'only colors'   => [ [ 'tokens' => [ '--hof-primary' => '#112233' ] ] ],
            'an empty box'  => [ [ 'tokens' => [], 'custom_css' => ' ', 'scope' => 'site', 'facet' => '' ] ],
            'no option'     => [ false ],
        ];
    }

    /** WordPress filters what a visitor's request stores, and that turns > into &gt;. */
    public function test_it_is_stored_as_it_is_and_the_filter_is_back_afterwards(): void {
        Functions\when( 'wp_filter_post_kses' )->alias( static fn( $text ) => str_replace( '>', '&gt;', $text ) );
        add_filter( 'content_save_pre', 'wp_filter_post_kses' );
        $steps = [];
        Functions\when( 'kses_remove_filters' )->alias( static function () use ( &$steps ) { $steps[] = 'off'; } );
        Functions\when( 'kses_init_filters' )->alias( static function () use ( &$steps ) { $steps[] = 'on'; } );
        Functions\when( 'wp_update_custom_css_post' )->alias( static function () use ( &$steps ) {
            $steps[] = 'stored';
            return new \WP_Post();
        } );
        $this->saved( '.a > .b{color:red}' );

        ( new CustomCssMove() )->move();

        self::assertSame( [ 'off', 'stored', 'on' ], $steps );
    }

    /** 2.0.0 cleaned the CSS before it stored it, and again before it printed it. Anything can write an option. */
    #[DataProvider( 'unsafe_css' )]
    public function test_what_could_load_or_run_something_does_not_move( string $input, string $expected ): void {
        $this->saved( $input );

        ( new CustomCssMove() )->move();

        self::assertSame( self::NOTE . $expected, $this->additional );
    }

    /** @return array<string, array{string, string}> */
    public static function unsafe_css(): array {
        return [
            'less-than'                => [ '.a::after{content:"</style><script>alert(1)</script>"}', '.a::after{content:"/style>< script>alert(1)/script>"}' ],
            'tag rebuilt by removal'   => [ '.a::after{content:"<<</style><<!--"}', '.a::after{content:"/style>!--"}' ],
            '@import url'              => [ '@import url("x.css"); .a{color:red}', '.a{color:red}' ],
            '@import string'           => [ "@import 'x.css';\n.a{color:red}", '.a{color:red}' ],
            '@import uppercase'        => [ '@IMPORT "x.css"; .a{color:red}', '.a{color:red}' ],
            'expression'               => [ '.a{width:expression(alert(1));color:red}', '.a{color:red}' ],
            'expression last decl'     => [ '.a{color:red;width:expression(1)}', '.a{color:red;}' ],
            'expression with spaces'   => [ '.a{width:EXPRESSION ( 1 );color:red}', '.a{color:red}' ],
            'javascript url'           => [ '.a{background:url(javascript:alert(1));color:red}', '.a{color:red}' ],
            'quoted javascript url'    => [ '.a{background:url("javascript:alert(1)");color:red}', '.a{color:red}' ],
            'relative url'             => [ '.a{background:url(/img.png);color:red}', '.a{color:red}' ],
            'protocol-relative url'    => [ '.a{background:url(//evil.test/x.png);color:red}', '.a{color:red}' ],
            'data url'                 => [ '.a{background:url(data:image/png;base64,AAAA);color:red}', '.a{color:red}' ],
            'ftp url'                  => [ '.a{background:url(ftp://x/y.png);color:red}', '.a{color:red}' ],
            'one good url, one bad'    => [ '.a{background:url(https://x/y.png),url(/z.png);color:red}', '.a{color:red}' ],
            'css escape for url'       => [ '.a{background:\75rl(javascript:alert(1));color:red}', '.a{color:red}' ],
            'padded escape for url'    => [ '.a{background:\000075rl(x.png);color:red}', '.a{color:red}' ],
            'comment split url'        => [ '.a{background:ur/**/l(javascript:x);color:red}', '.a{color:red}' ],
            'behavior'                 => [ '.a{behavior:url(x.htc);color:red}', '.a{color:red}' ],
            '-moz-binding'             => [ '.a{-moz-binding:url(x);color:red}', '.a{color:red}' ],
            'javascript: elsewhere'    => [ '.a{x:javascript:foo();color:red}', '.a{color:red}' ],
            'vbscript'                 => [ '.a{x:vbscript:foo;color:red}', '.a{color:red}' ],
            'null byte in the middle'  => [ ".a{background:ur\0l(javascript:x);color:red}", '.a{color:red}' ],
            'unsafe inside @media'     => [ '@media (min-width:1px){.a{background:url(/x.png);color:red}}', '@media (min-width:1px){.a{color:red}}' ],
        ];
    }

    public function test_no_more_moves_than_2_0_0_stored_and_no_letter_is_cut_in_half(): void {
        $this->saved( str_repeat( 'x', 19999 ) . 'é{color:red}' );

        ( new CustomCssMove() )->move();

        self::assertSame( self::NOTE . str_repeat( 'x', 19999 ), $this->additional );
    }

    /** WordPress remembers an option for the whole request, so reading it again alone shows nothing new. */
    public function test_colors_saved_while_it_moves_are_kept(): void {
        $this->saved( '.a{color:red}' );
        $remembered = $this->options;
        Functions\when( 'get_option' )->alias( function ( $name, $default = false ) use ( &$remembered ) {
            $remembered ??= $this->options;
            return $remembered[ $name ] ?? $default;
        } );
        Functions\when( 'wp_cache_delete' )->alias( static function () use ( &$remembered ) {
            $remembered = null;
            return true;
        } );
        Functions\when( 'wp_update_custom_css_post' )->alias( function () {
            $this->options[ DesignTokens::OPTION ]['tokens'] = [ '--hof-primary' => '#445566' ]; // another request
            return new \WP_Post();
        } );

        ( new CustomCssMove() )->move();

        self::assertSame( [ 'tokens' => [ '--hof-primary' => '#445566' ] ], $this->options[ DesignTokens::OPTION ] );
    }

    #[DataProvider( 'one_facet' )]
    public function test_css_for_one_facet_still_only_touches_that_one( string $css, string $expected ): void {
        $this->saved( $css, [ 'scope' => 'facet', 'facet' => 'brand' ] );

        ( new CustomCssMove() )->move();

        self::assertSame( self::NOTE . $expected, $this->additional );
    }

    /** @return array<string, array{0: string, 1: string}> */
    public static function one_facet(): array {
        return [
            'a plain rule'          => [ '.hof-btn { color: red; }', '.hof-facet--brand .hof-btn { color: red; }' ],
            'a list of selectors'   => [ '.a, .b > .c{x:y}', '.hof-facet--brand .a, .hof-facet--brand .b > .c{x:y}' ],
            'the facet itself'      => [ '.hof-facet .hof-btn{x:y}', '.hof-facet--brand.hof-facet .hof-btn{x:y}' ],
            'a longer class'        => [ '.hof-facet-checkbox .x{a:b}', '.hof-facet--brand .hof-facet-checkbox .x{a:b}' ],
            'a class of its parts'  => [ '.hof-facet__buttons{gap:0}', '.hof-facet--brand .hof-facet__buttons{gap:0}' ],
            '@media'                => [ '@media (max-width: 600px) { .hof-btn { color: red } }', '@media (max-width: 600px) { .hof-facet--brand .hof-btn { color: red } }' ],
            '@supports'             => [ '@supports (display: grid) { .a { x: y } }', '@supports (display: grid) { .hof-facet--brand .a { x: y } }' ],
            '@keyframes'            => [ '@keyframes pop { from { opacity: 0 } to { opacity: 1 } } .x { animation: pop 1s }', '@keyframes pop { from { opacity: 0 } to { opacity: 1 } } .hof-facet--brand .x { animation: pop 1s }' ],
            '@font-face'            => [ '@font-face { font-family: X; src: url(https://x/y.woff2) } .a{b:c}', '@font-face { font-family: X; src: url(https://x/y.woff2) } .hof-facet--brand .a{b:c}' ],
            'a comma in :is()'      => [ '.a:is(.b, .c) { x: y }', '.hof-facet--brand .a:is(.b, .c) { x: y }' ],
            'a comma in a string'   => [ '[data-x="a,b"] .y {z:1}', '.hof-facet--brand [data-x="a,b"] .y {z:1}' ],
            'a brace in a string'   => [ '.a::after { content: "}; x"; color: red }', '.hof-facet--brand .a::after { content: "}; x"; color: red }' ],
            'several rules'         => [ ".a { x: 1 }\n\n.b { y: 2 }", ".hof-facet--brand .a { x: 1 }\n\n.hof-facet--brand .b { y: 2 }" ],
            'comments'              => [ "/* a { don't */.a{color:red}/* } */ .b::after{content:\"/* kept */\"}", '.hof-facet--brand .a{color:red} .hof-facet--brand .b::after{content:"/* kept */"}' ],
        ];
    }

    /** A block theme prints Additional CSS before the plugin's stylesheet, where a rule as strong as the plugin's loses. */
    #[DataProvider( 'block_theme' )]
    public function test_in_a_block_theme_it_still_wins( string $css, string $expected ): void {
        Functions\when( 'wp_is_block_theme' )->justReturn( true );
        $this->saved( $css );

        ( new CustomCssMove() )->move();

        self::assertSame( self::NOTE . $expected, $this->additional );
    }

    /** @return array<string, array{0: string, 1: string}> */
    public static function block_theme(): array {
        return [
            'a rule'         => [ '.hof-btn, .a{color:red}', ':root .hof-btn, :root .a{color:red}' ],
            'the facet'      => [ '.hof-facet{padding:0}', ':root .hof-facet{padding:0}' ],
            'the body'       => [ 'body .a{color:red}', ':root body .a{color:red}' ],
            'the whole page' => [ ':root{--x:1} html.dark .a{color:red}', ':root:root{--x:1} html:root.dark .a{color:red}' ],
            '@media'         => [ '@media print{.a{display:none}}', '@media print{:root .a{display:none}}' ],
        ];
    }

    public function test_css_for_one_facet_wins_in_a_block_theme_too(): void {
        Functions\when( 'wp_is_block_theme' )->justReturn( true );
        $this->saved( '.hof-facet .hof-btn{color:red}', [ 'scope' => 'facet', 'facet' => 'brand' ] );

        ( new CustomCssMove() )->move();

        self::assertSame( self::NOTE . ':root .hof-facet--brand.hof-facet .hof-btn{color:red}', $this->additional );
    }
}
