<?php
/**
 * @package HookedOnFacets\Tests
 */

declare(strict_types=1);

namespace HookedOnFacets\Tests;

use Brain\Monkey;
use Brain\Monkey\Functions;
use HookedOnFacets\Routing\FilterState;
use HookedOnFacets\Routing\PrettySurface;
use HookedOnFacets\Seo\SeoManager;
use HookedOnFacets\Tests\Support\FakePrepare;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * What a filtered page of the shop says to search engines, and which addresses
 * it sends on to the one to remember.
 */
final class SeoPageTest extends TestCase {

    protected function setUp(): void {
        parent::setUp();
        Monkey\setUp();
        Functions\when( 'is_admin' )->justReturn( false );
        Functions\when( 'is_ssl' )->justReturn( true );
        Functions\when( 'is_shop' )->justReturn( true );
        Functions\when( 'is_product_taxonomy' )->justReturn( false );
        Functions\when( 'is_singular' )->justReturn( false );
        Functions\when( 'did_action' )->justReturn( 1 );
        Functions\when( 'esc_url' )->returnArg();
        Functions\when( 'wp_unslash' )->returnArg();
        Functions\when( 'sanitize_text_field' )->returnArg();
        Functions\when( 'sanitize_key' )->returnArg();
        Functions\when( 'wp_cache_get' )->justReturn( false );
        Functions\when( 'wp_cache_set' )->justReturn( true );
        Functions\when( 'user_trailingslashit' )->alias( static fn( $s ) => rtrim( $s, '/' ) . '/' );
        Functions\when( 'wp_parse_url' )->alias( static fn( $url ) => parse_url( $url ) );
        Functions\when( 'wp_validate_redirect' )->returnArg();
        // WordPress sends the header, and the plugin ends the request.
        Functions\when( 'wp_safe_redirect' )->alias( static fn( $url, $status ) => throw new \DomainException( "$status $url" ) );
        $GLOBALS['wpdb'] = new class() {
            public string $prefix = 'wp_';
            public function prepare( string $sql, ...$args ): string {
                return FakePrepare::sql( $sql, $args );
            }
            public function get_col( string $sql ): array {
                return str_contains( $sql, "'brand'" ) ? [ 'adidas', 'nike' ] : [ 'red' ];
            }
        };
    }

    protected function tearDown(): void {
        unset( $GLOBALS['wpdb'], $_SERVER['HTTP_HOST'], $_SERVER['REQUEST_URI'] );
        $_GET = [];
        FilterState::reset();
        PrettySurface::reset();
        Monkey\tearDown();
        parent::tearDown();
    }

    /** @return array<string, array{0: bool, 1: string, 2: string, 3?: bool, 4?: string}> Pretty URLs, address, canonical, noindex, redirect. */
    public static function pages(): array {
        return [
            'no filter'                          => [ false, '/shop/', '' ],
            'one filter'                         => [ false, '/shop/?hof[brand][0]=nike', '/shop/' ],
            'two filters'                        => [ false, '/shop/?hof[brand][0]=nike&hof[color][0]=red', '/shop/', true ],
            'pretty, one filter'                 => [ true, '/shop/filter/brand/nike/', '/shop/filter/brand/nike/' ],
            'pretty, two filters'                => [ true, '/shop/filter/brand/nike/color/red/', '/shop/filter/brand/nike/color/red/', true ],
            'pretty, asked for the plain way'    => [ true, '/shop/?hof[brand][0]=nike', '/shop/filter/brand/nike/', false, '/shop/filter/brand/nike/' ],
            // The product is in the cart by the time the page is made. Asked for again, it would be there twice.
            'a link that adds to the cart'       => [ false, '/shop/?add-to-cart=10&quantity=2&orderby=price&hof[brand][0]=nike', '/shop/?orderby=price' ],
            'pretty, a link that does'           => [ true, '/shop/?add-to-cart=10&quantity=2&orderby=price&hof[brand][0]=nike', '/shop/filter/brand/nike/?orderby=price', false, '/shop/filter/brand/nike/?orderby=price' ],
            'pretty, one that adds a variation'  => [ true, '/shop/filter/brand/nike/?add-to-cart=44&variation_id=45&attribute_pa_color=red', '/shop/filter/brand/nike/' ],
        ];
    }

    /**
     * WordPress names the address of a single page itself, without the filters.
     * With anything else in the address, such as a newsletter's "utm_source", a
     * second one would contradict it, and a search engine ignores both.
     */
    public function test_a_single_page_is_named_once(): void {
        Functions\when( 'get_option' )->alias( static fn( $name, $default = false ) => $default );
        Functions\when( 'is_singular' )->justReturn( true );
        $_SERVER['HTTP_HOST']   = 'shop.test';
        $_SERVER['REQUEST_URI'] = '/our-boots/?utm_source=mail&hof[brand][0]=nike';
        parse_str( 'utm_source=mail&hof[brand][0]=nike', $_GET );
        $seo = new SeoManager();

        $this->expectOutputString( "<link rel=\"canonical\" href=\"https://shop.test/our-boots/?utm_source=mail\" />\n" );
        $seo->print_canonical(); // A theme can have switched off the one of WordPress.

        add_action( 'wp_head', 'rel_canonical' );
        $seo->print_canonical();
    }

    #[DataProvider( 'pages' )]
    public function test_a_filtered_page( bool $pretty, string $address, string $canonical, bool $noindex = false, string $redirect = '' ): void {
        Functions\when( 'get_option' )->alias( static fn( $name, $default = false ) => [
            'permalink_structure' => '/%postname%/',
            'hof_pretty_urls'     => [ 'enabled' => $pretty ],
            'hof_facets'          => [
                [ 'name' => 'brand', 'kind' => 'taxonomy', 'source' => 'product_brand', 'display' => 'checkbox' ],
                [ 'name' => 'color', 'kind' => 'taxonomy', 'source' => 'pa_color', 'display' => 'checkbox' ],
            ],
        ][ $name ] ?? $default );
        $_SERVER['HTTP_HOST']   = 'shop.test';
        $_SERVER['REQUEST_URI'] = $address;
        parse_str( (string) parse_url( $address, PHP_URL_QUERY ), $_GET );
        // What the rewrite rules make of a pretty address.
        Functions\when( 'get_query_var' )->justReturn( preg_match( '#/filter/([^?]+)/#', $address, $found ) ? $found[1] : '' );

        $seo = new SeoManager();
        $this->expectOutputString( $canonical === '' ? '' : "<link rel=\"canonical\" href=\"https://shop.test$canonical\" />\n" );
        $seo->print_canonical();
        self::assertSame( $noindex ? [ 'noindex' => true, 'follow' => true ] : [], $seo->filter_robots( [] ) );

        try {
            $seo->maybe_redirect();
            self::assertSame( '', $redirect );
        } catch ( \DomainException $sent ) {
            self::assertSame( "301 https://shop.test$redirect", $sent->getMessage() );
        }
    }
}
