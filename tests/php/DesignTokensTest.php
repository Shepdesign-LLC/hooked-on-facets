<?php
/**
 * @package HookedOnFacets\Tests
 */

declare(strict_types=1);

namespace HookedOnFacets\Tests;

use Brain\Monkey;
use Brain\Monkey\Functions;
use HookedOnFacets\Api\RestController;
use HookedOnFacets\Design\DesignTokens;
use HookedOnFacets\Filter\Resolver;
use HookedOnFacets\Indexer;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * The design tokens and site CSS that the admin saves and the front end
 * prints. The CSS sanitizer is the security boundary, so it is tested against
 * the ways people try to get past one.
 */
final class DesignTokensTest extends TestCase {

    /** @var array<string, mixed> */
    private array $options = [];

    protected function setUp(): void {
        parent::setUp();
        Monkey\setUp();
        $this->options = [];
        Functions\when( 'get_option' )->alias( fn( $name, $default = false ) => $this->options[ $name ] ?? $default );
        Functions\when( 'update_option' )->alias( function ( $name, $value ) {
            $this->options[ $name ] = $value;
            return true;
        } );
    }

    protected function tearDown(): void {
        Monkey\tearDown();
        parent::tearDown();
    }

    // ── sanitize_css: what must be removed ───────────────────────────────

    /** @return array<string, array{string, string}> */
    public static function unsafeCss(): array {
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

    #[DataProvider( 'unsafeCss' )]
    public function test_unsafe_css_is_removed( string $input, string $expected ): void {
        self::assertSame( $expected, DesignTokens::sanitize_css( $input ) );
    }

    // ── sanitize_css: what must survive ──────────────────────────────────

    /** @return array<string, array{string}> */
    public static function safeCss(): array {
        return [
            'plain rule'              => [ '.hof-btn{text-transform:uppercase;letter-spacing:.04em}' ],
            'child combinator'        => [ '.a > .b{color:red}' ],
            'sibling combinators'     => [ '.a + .b ~ .c{color:red}' ],
            'https url'               => [ '.a{background:url(https://cdn.example/y.png)}' ],
            'http url quoted'         => [ '.a{background:url("http://cdn.example/y.png")}' ],
            'uppercase https url'     => [ '.a{background:URL( HTTPS://cdn.example/y.png )}' ],
            'font-face with https'    => [ '@font-face{font-family:X;src:url(https://x/y.woff2)}' ],
            'legit css escape'        => [ '.a::before{content:"\201C"}' ],
            'attribute selector'      => [ '.a[data-x="y"]{color:red}' ],
            'custom property'         => [ '.a{--x:1px;width:var(--x)}' ],
            'media query'             => [ '@media (max-width:600px){.a{color:red}}' ],
            'keyframes'               => [ '@keyframes p{from{opacity:0}to{opacity:1}}' ],
            'important'               => [ '.a{color:red !important}' ],
            'color-mix'               => [ '.a{background:color-mix(in srgb,var(--hof-primary) 10%,transparent)}' ],
            'semicolon inside string' => [ '.a::after{content:"a;b"}' ],
            'media range'             => [ '@media (width < 600px){.a{color:red}}' ],
            'media range, no spaces'  => [ '@media (400px<=width<=700px){.a{color:red}}' ],
            'comment'                 => [ "/* Brand: don't touch { */\n.a{color:red; /* was url(/x.png); */ margin:0}" ],
            'comment-like string'     => [ '.a::after{content:"/* not a comment"}' ],
        ];
    }

    #[DataProvider( 'safeCss' )]
    public function test_ordinary_css_is_kept_exactly( string $css ): void {
        self::assertSame( $css, DesignTokens::sanitize_css( $css ) );
    }

    public function test_an_unclosed_comment_is_dropped(): void {
        // It would swallow whatever the page prints after it.
        self::assertSame( '.a{color:red}', DesignTokens::sanitize_css( '.a{color:red}/* oops' ) );
    }

    public function test_comments_stay_in_the_editor_but_are_not_sent_to_shoppers(): void {
        $css = '/* a { */.a{color:red}/* } */ .b::after{content:"/* kept */"}';
        DesignTokens::save( [ 'custom_css' => $css, 'scope' => 'facet', 'facet' => 'brand' ] );

        self::assertSame( $css, DesignTokens::get()['custom_css'] );
        self::assertSame( '.hof-facet--brand .a{color:red} .hof-facet--brand .b::after{content:"/* kept */"}', DesignTokens::public_css() );
    }

    public function test_a_rule_keeps_its_safe_declarations_when_one_is_dropped(): void {
        $out = DesignTokens::sanitize_css( ".a{color:red;background:url(/x.png);border:1px solid blue}\n.b{margin:0}" );

        self::assertSame( ".a{color:red;border:1px solid blue}\n.b{margin:0}", $out );
    }

    public function test_css_is_capped_in_size(): void {
        $out = DesignTokens::sanitize_css( str_repeat( '.a{color:red}', 5000 ) );

        self::assertLessThanOrEqual( DesignTokens::MAX_CSS_BYTES, strlen( $out ) );
    }

    public function test_the_size_cap_never_splits_a_character(): void {
        // Half a character makes the database refuse the whole row.
        $css = str_repeat( 'x', DesignTokens::MAX_CSS_BYTES - 1 ) . 'é{color:red}';

        self::assertTrue( mb_check_encoding( DesignTokens::sanitize_css( $css ), 'UTF-8' ) );
    }

    public function test_sanitizing_twice_changes_nothing(): void {
        foreach ( array_merge( self::unsafeCss(), self::safeCss() ) as [ $input ] ) {
            $once = DesignTokens::sanitize_css( $input );
            self::assertSame( $once, DesignTokens::sanitize_css( $once ) );
        }
    }

    // ── token values ─────────────────────────────────────────────────────

    /** @return array<string, array{string, string}> */
    public static function tokenValues(): array {
        return [
            'hex'                => [ '#534AB7', '#534AB7' ],
            'rgb'                => [ 'rgb(1, 2, 3)', 'rgb(1, 2, 3)' ],
            'length'             => [ '6px', '6px' ],
            'var reference'      => [ 'var(--hof-accent)', 'var(--hof-accent)' ],
            'font stack'         => [ '"Geist", system-ui, sans-serif', '"Geist", system-ui, sans-serif' ],
            'mono stack'         => [ 'ui-monospace, "SF Mono", Menlo, monospace', 'ui-monospace, "SF Mono", Menlo, monospace' ],
            'inherit'            => [ 'inherit', 'inherit' ],
            'trimmed'            => [ '  #fff  ', '#fff' ],
            'pasted semicolon'   => [ '#ff0000;', '#ff0000' ],
            'spaces around it'   => [ "#ff0000 ;\n", '#ff0000' ],
            'pasted from a page' => [ "\u{A0}#ff0000\u{200B}", '#ff0000' ],
            'accented font'      => [ '"Söhne", sans-serif', '"Söhne", sans-serif' ],
            // Taking the odd character out would leave something else, or nothing that works.
            'important'          => [ '#ffffff !important', '' ],
            'a sign between'     => [ '10px @x', '' ],
            'invisible, between' => [ "10\u{200B}px", '' ],
            'broken letter'      => [ "S\xF6hne", '' ],
            'declaration escape' => [ 'red; } body { display:none', '' ],
            'closing brace'      => [ 'red}', '' ],
            'url'                => [ 'url(https://x/y.png)', '' ],
            'expression'         => [ 'expression(1)', '' ],
            'javascript'         => [ 'javascript:alert(1)', '' ],
            'html'               => [ '<script>', '' ],
            'backslash'          => [ 'red\\', '' ],
            'empty'              => [ '', '' ],
            'too long'           => [ str_repeat( 'a', 201 ), '' ],
        ];
    }

    #[DataProvider( 'tokenValues' )]
    public function test_token_values( string $input, string $expected ): void {
        self::assertSame( $expected, DesignTokens::sanitize_value( $input ) );
    }

    // ── sanitize() / save() ──────────────────────────────────────────────

    public function test_only_hof_tokens_with_valid_names_are_kept(): void {
        $out = DesignTokens::sanitize( [ 'tokens' => [
            '--hof-primary' => '#123456',
            '--HOF-Text'    => '#000000',
            '--evil'        => 'red',
            'hof-primary'   => 'red',
            '--hof-x y'     => 'red',
            '--hof-bad'     => 'red; } a',
        ] ] );

        self::assertSame( [ '--hof-primary' => '#123456', '--hof-text' => '#000000' ], $out['tokens'] );
    }

    public function test_scope_needs_a_facet(): void {
        self::assertSame( 'site', DesignTokens::sanitize( [ 'scope' => 'facet' ] )['scope'] );
        self::assertSame( 'facet', DesignTokens::sanitize( [ 'scope' => 'facet', 'facet' => 'brand' ] )['scope'] );
        self::assertSame( 'site', DesignTokens::sanitize( [ 'scope' => 'bogus', 'facet' => 'brand' ] )['scope'] );
    }

    public function test_the_facet_slug_is_cleaned(): void {
        self::assertSame( 'brandscript', DesignTokens::sanitize( [ 'facet' => 'Brand"><script' ] )['facet'] );
    }

    public function test_save_stores_the_sanitized_payload_beside_the_token_values(): void {
        $out = DesignTokens::save( [
            'tokens'     => [ '--hof-primary' => '#D85A30' ],
            'custom_css' => '.hof-btn{text-transform:uppercase;background:url(/x.png)}',
            'scope'      => 'facet',
            'facet'      => 'brand',
        ] );

        self::assertSame(
            [
                'tokens'     => [ '--hof-primary' => '#D85A30' ],
                'custom_css' => '.hof-btn{text-transform:uppercase;}',
                'scope'      => 'facet',
                'facet'      => 'brand',
            ],
            $this->options[ DesignTokens::OPTION ],
            'Tokens and custom CSS live together in the hof_tokens option.'
        );
        self::assertSame( '#D85A30', $out['tokens']['--hof-primary'] );
    }

    public function test_save_says_what_it_did_not_keep(): void {
        $clean = DesignTokens::save( [ 'tokens' => [ '--hof-primary' => '#112233', '--hof-text' => '' ], 'custom_css' => " .a{color:red}\n" ] );
        self::assertSame( [], $clean['rejected'] );
        self::assertFalse( $clean['css_changed'] );

        $dirty = DesignTokens::save( [ 'tokens' => [ '--hof-primary' => '#445566' ], 'custom_css' => '.a{background:url(/x.png)}' ] );
        self::assertSame( [], $dirty['rejected'] );
        self::assertTrue( $dirty['css_changed'] );
    }

    #[DataProvider( 'refused_values' )]
    public function test_nothing_is_saved_while_a_value_is_refused( string $name, string $refused ): void {
        DesignTokens::save( [ 'tokens' => [ '--hof-primary' => '#112233', '--hof-text' => '#101010' ], 'custom_css' => '.a{color:red}' ] );
        $before = $this->options;

        $out = DesignTokens::save( [ 'tokens' => [ $name => $refused, '--hof-text' => '#202020' ], 'custom_css' => '.b{color:blue}' ] );

        self::assertSame( [ false, [ $name ] ], [ $out['saved'], $out['rejected'] ] );
        self::assertSame( $before, $this->options );
        self::assertSame( [ '#112233', '#101010' ], [ $out['tokens']['--hof-primary'], $out['tokens']['--hof-text'] ], 'It answers with what the site has.' );
        self::assertFalse( $out['css_changed'] );
    }

    /** The screen marks the field only then. Otherwise it says "Saved". */
    public function test_the_answer_to_the_screen_says_that_nothing_was_saved(): void {
        $controller = new RestController( new Resolver(), new Indexer() );
        $answer     = static fn( string $primary ): array => $controller->save_tokens(
            new \WP_REST_Request( [ 'tokens' => [ '--hof-primary' => $primary ] ] )
        )->get_data();

        self::assertFalse( $answer( 'bananas' )['saved'] );
        self::assertTrue( $answer( '#112233' )['saved'] );
    }

    /** @return array<string, array{0: string, 1: string}> */
    public static function refused_values(): array {
        return [
            'dangerous'            => [ '--hof-primary', 'url(evil.png)' ],
            'a character too many' => [ '--hof-primary', '#ffffff !important' ],
            'not a color'          => [ '--hof-primary', 'bananas' ],
            'a size for a color'   => [ '--hof-bg', '8px' ],
            'a size with no unit'  => [ '--hof-radius-md', '8' ],
            'a size below zero'    => [ '--hof-radius-lg', '-5px' ],
            'a word for a size'    => [ '--hof-space', 'round' ],
            'no font at all'       => [ '--hof-font-body', 'Georgia; }' ],
        ];
    }

    public function test_a_hex_color_gets_the_hash_it_lost(): void {
        $out = DesignTokens::save( [ 'tokens' => [ '--hof-primary' => '0B6B3A' ] ] );

        self::assertSame( [ [], '#0B6B3A' ], [ $out['rejected'], $out['tokens']['--hof-primary'] ] );
        self::assertSame( [ '--hof-primary' => '#0B6B3A' ], $this->options[ DesignTokens::OPTION ]['tokens'] );
    }

    /** 2.0.0 stored any word. A browser can't read it, so selected filters and buttons had no color. */
    public function test_a_value_stored_before_that_no_browser_can_read_is_repaired(): void {
        $this->options[ DesignTokens::OPTION ] = [ 'tokens' => [
            '--hof-primary'   => '0B6B3A',
            '--hof-danger'    => 'bananas',
            '--hof-radius-sm' => '8',
            '--hof-radius-md' => '12px 0',
            '--hof-accent'    => 'whatever a script put here',
        ] ];

        self::assertSame( [
            '--hof-primary'   => '#0B6B3A',
            '--hof-radius-md' => '12px 0',
            '--hof-accent'    => 'whatever a script put here',
        ], DesignTokens::saved_overrides(), 'What worked stays, also in tokens the screen does not show.' );
        self::assertSame( DesignTokens::brand()['--hof-danger'], DesignTokens::get()['tokens']['--hof-danger'] );
    }

    public function test_the_screen_and_the_server_agree_on_what_each_token_holds(): void {
        $screen = (string) file_get_contents( __DIR__ . '/../../admin/src/lib/tokens.js' );
        preg_match_all( "/name: '(--hof-[a-z-]+)'.*kind: '(color|size|font)'(, ofText: true)?/", $screen, $rows, PREG_SET_ORDER );
        self::assertSame( array_keys( DesignTokens::brand() ), array_column( $rows, 1 ), 'One field per value, in the same order.' );

        $wrong = [ 'color' => 'bananas', 'size' => '8', 'font' => 'a;b' ];
        foreach ( $rows as $row ) {
            [ , $name, $kind ] = $row;
            self::assertSame( [ $name ], DesignTokens::save( [ 'tokens' => [ $name => $wrong[ $kind ] ] ] )['rejected'], $name );
            self::assertSame( [], DesignTokens::save( [ 'tokens' => [ $name => DesignTokens::brand()[ $name ] ] ] )['rejected'], $name );
            $inherits = $kind === 'font' || isset( $row[3] );
            self::assertSame( $inherits, DesignTokens::save( [ 'tokens' => [ $name => 'inherit' ] ] )['saved'], $name );
        }
    }

    public function test_the_screen_knows_which_colors_the_admin_has_too(): void {
        $screen = (string) file_get_contents( __DIR__ . '/../../admin/src/lib/tokens.js' );
        preg_match_all( "/name: '(--hof-[a-z-]+)'.*inAdmin: true/", $screen, $rows );

        self::assertSame( DesignTokens::ADMIN_TOKENS, $rows[1] );
    }

    public function test_an_emptied_field_goes_back_to_the_default(): void {
        DesignTokens::save( [ 'tokens' => [ '--hof-primary' => '#112233' ] ] );

        $out = DesignTokens::save( [ 'tokens' => [ '--hof-primary' => ' ' ] ] );

        self::assertSame( [ [], DesignTokens::defaults()['--hof-primary'] ], [ $out['rejected'], $out['tokens']['--hof-primary'] ] );
    }

    public function test_a_refused_write_is_reported_and_an_unchanged_save_is_not(): void {
        DesignTokens::save( [ 'tokens' => [ '--hof-primary' => '#112233' ] ] );
        Functions\when( 'update_option' )->justReturn( false ); // refused, or nothing to change

        self::assertNotNull( DesignTokens::save( [ 'tokens' => [ '--hof-primary' => '#112233' ] ] ) );
        self::assertNull( DesignTokens::save( [ 'tokens' => [ '--hof-primary' => '#445566' ] ] ) );
    }

    // ── reading ──────────────────────────────────────────────────────────

    /**
     * Danger defaults to a reference to the storefront's accent, which the
     * admin doesn't define: there it drew error text and buttons with no color.
     */
    public function test_the_editor_starts_from_real_colors_not_references(): void {
        foreach ( DesignTokens::get()['tokens'] as $name => $value ) {
            self::assertStringNotContainsString( 'var(', $value, $name );
        }
        self::assertSame( '#D85A30', DesignTokens::get()['tokens']['--hof-danger'] );
    }

    public function test_a_site_that_saved_the_reference_is_repaired(): void {
        $this->options[ DesignTokens::OPTION ] = [ 'tokens' => [ '--hof-primary' => '#112233', '--hof-danger' => 'var(--hof-accent)' ] ];

        self::assertSame( '#D85A30', DesignTokens::get()['tokens']['--hof-danger'] );
        self::assertSame( [ '--hof-primary' => '#112233' ], DesignTokens::saved_overrides(), 'A saved default overrides nothing.' );
    }

    public function test_the_brand_set_is_shared_and_complete(): void {
        $brand = DesignTokens::brand();

        self::assertCount( 15, $brand );
        self::assertSame( '#534AB7', $brand['--hof-primary'] );
        self::assertSame( '#FFFFFF', $brand['--hof-on-primary'] );
        self::assertSame( '6px', $brand['--hof-radius-sm'] );
        self::assertSame( '8px', $brand['--hof-radius-md'] );
        self::assertSame( '12px', $brand['--hof-radius-lg'] );
        foreach ( array_keys( $brand ) as $name ) {
            self::assertArrayHasKey( $name, DesignTokens::defaults(), "$name needs a default so the editor has a starting value." );
        }
    }

    public function test_front_end_color_defaults_are_the_brand_set(): void {
        $brand    = DesignTokens::brand();
        $defaults = DesignTokens::defaults();

        foreach ( [ '--hof-primary', '--hof-on-primary', '--hof-surface', '--hof-bg', '--hof-border', '--hof-text', '--hof-muted' ] as $name ) {
            self::assertSame( $brand[ $name ], $defaults[ $name ], "$name must default to brand." );
        }
        self::assertSame( '#534AB7', $defaults['--hof-primary'], 'Hook purple, not the legacy blue.' );
        self::assertSame( $brand['--hof-danger'], $defaults['--hof-accent'] );
    }

    public function test_storefront_defaults_are_quiet_and_neutral(): void {
        $defaults = DesignTokens::defaults();

        // Sentence-case facet titles, not small letter-spaced capitals.
        self::assertSame( 'none', $defaults['--hof-label-transform'] );
        self::assertSame( 'normal', $defaults['--hof-label-letter-spacing'] );
        // 0.5px hairlines vanish or blur on 1x screens.
        self::assertSame( '1px', $defaults['--hof-input-border-w'] );

        // Text and neutrals are warm gray: blue must not lead red/green by
        // more than a hair, or the storefront reads cool-lavender again.
        foreach ( [ '--hof-text', '--hof-muted', '--hof-bg', '--hof-border' ] as $name ) {
            [ $r, $g, $b ] = sscanf( $defaults[ $name ], '#%02x%02x%02x' );
            self::assertLessThanOrEqual( 2, $b - min( $r, $g ), "$name should be a warm neutral" );
        }
    }

    public function test_nothing_saved_reads_as_the_current_defaults(): void {
        $out = DesignTokens::get();

        self::assertSame( DesignTokens::defaults()['--hof-primary'], $out['tokens']['--hof-primary'] );
        self::assertSame( '', $out['custom_css'] );
        self::assertSame( 'site', $out['scope'] );
        self::assertSame( [], DesignTokens::saved_overrides() );
        self::assertSame( '', DesignTokens::public_css() );
    }

    public function test_saved_values_win_over_the_defaults_and_only_they_are_overrides(): void {
        DesignTokens::save( [ 'tokens' => [ '--hof-primary' => '#00AA00' ] ] );

        self::assertSame( '#00AA00', DesignTokens::get()['tokens']['--hof-primary'] );
        self::assertSame( DesignTokens::defaults()['--hof-radius-md'], DesignTokens::get()['tokens']['--hof-radius-md'] );
        self::assertSame( [ '--hof-primary' => '#00AA00' ], DesignTokens::saved_overrides() );
    }

    public function test_the_editor_gets_the_brand_set_to_reset_to(): void {
        self::assertSame( DesignTokens::brand(), DesignTokens::get()['brand'] );
    }

    public function test_a_hostile_stored_option_is_cleaned_on_the_way_out(): void {
        // Whatever wrote the option, the front end never prints raw values.
        $this->options[ DesignTokens::OPTION ] = [
            'tokens'     => [ '--hof-primary' => 'red; } body { display:none' ],
            'custom_css' => '.a{background:url(javascript:x);color:red}</style><script>',
        ];

        self::assertSame( [], DesignTokens::saved_overrides() );
        self::assertSame( '.a{color:red}/style>< script>', DesignTokens::public_css() );
    }

    public function test_admin_only_follows_the_accent_tokens(): void {
        self::assertContains( '--hof-primary', DesignTokens::ADMIN_TOKENS );
        self::assertContains( '--hof-danger', DesignTokens::ADMIN_TOKENS );
        self::assertNotContains( '--hof-bg', DesignTokens::ADMIN_TOKENS );
        self::assertNotContains( '--hof-text', DesignTokens::ADMIN_TOKENS );
        self::assertNotContains( '--hof-space', DesignTokens::ADMIN_TOKENS );
        self::assertNotContains( '--hof-radius-md', DesignTokens::ADMIN_TOKENS );
        self::assertNotContains( '--hof-font-body', DesignTokens::ADMIN_TOKENS );
    }

    // ── printing ─────────────────────────────────────────────────────────

    public function test_site_scope_prints_the_css_as_written(): void {
        DesignTokens::save( [ 'custom_css' => '.hof-btn{text-transform:uppercase}', 'scope' => 'site' ] );

        self::assertSame( '.hof-btn{text-transform:uppercase}', DesignTokens::public_css() );
    }

    public function test_facet_scope_prefixes_every_selector(): void {
        DesignTokens::save( [ 'custom_css' => '.hof-btn{text-transform:uppercase}', 'scope' => 'facet', 'facet' => 'brand' ] );

        self::assertSame( '.hof-facet--brand .hof-btn{text-transform:uppercase}', DesignTokens::public_css() );
    }

    // ── scope_css, against the fixtures the JS preview also uses ─────────

    /** @return array<string, array{string, string, string}> */
    public static function scopeCases(): array {
        $fixtures = json_decode( (string) file_get_contents( __DIR__ . '/../fixtures/custom-css.json' ), true );
        $out      = [];
        foreach ( $fixtures['scope'] as $case ) {
            $out[ $case['name'] ] = [ $case['slug'], $case['input'], $case['expected'] ];
        }
        return $out;
    }

    #[DataProvider( 'scopeCases' )]
    public function test_scope_css( string $slug, string $input, string $expected ): void {
        self::assertSame( $expected, DesignTokens::scope_css( $input, $slug ) );
    }
}
