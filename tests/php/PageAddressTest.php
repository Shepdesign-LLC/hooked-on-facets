<?php
/**
 * @package HookedOnFacets\Tests
 */

declare(strict_types=1);

namespace HookedOnFacets\Tests;

use Brain\Monkey;
use Brain\Monkey\Functions;
use HookedOnFacets\Frontend\PageAddress;
use HookedOnFacets\Routing\FilterState;
use HookedOnFacets\Routing\PrettySurface;
use HookedOnFacets\Routing\PrettyUrls;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * Where a chip and "Clear all" lead without JavaScript. With it, buildUrl() in
 * public/src/state.js takes the shopper to the same page (tests/js/state.test.js).
 */
final class PageAddressTest extends TestCase {

    protected function setUp(): void {
        parent::setUp();
        Monkey\setUp();
        foreach ( [ 'sanitize_text_field', 'sanitize_title', 'sanitize_key', 'wp_unslash' ] as $fn ) {
            Functions\when( $fn )->returnArg();
        }
        Functions\when( 'wp_parse_url' )->alias( static fn( $url, $part = -1 ) => parse_url( $url, $part ) );
        Functions\when( 'user_trailingslashit' )->alias( static fn( $path ) => rtrim( $path, '/' ) . '/' );
        Functions\when( 'is_ssl' )->justReturn( true );
        Functions\when( 'did_action' )->justReturn( 1 );
        Functions\when( 'is_product_taxonomy' )->justReturn( false );
        Functions\when( 'wp_cache_get' )->justReturn( false );
        Functions\when( 'wp_cache_set' )->justReturn( true );
        $_SERVER['HTTP_HOST'] = 'shop.test';
        $GLOBALS['wpdb']      = new class() {
            public string $prefix = 'wp_';
            public function prepare( string $sql, ...$args ): string {
                return Support\FakePrepare::sql( $sql, $args );
            }
            public function get_col(): array {
                return [ 'moss', 'rust' ];
            }
        };
    }

    protected function tearDown(): void {
        unset( $GLOBALS['wpdb'], $_SERVER['HTTP_HOST'], $_SERVER['REQUEST_URI'] );
        FilterState::reset();
        PrettySurface::reset();
        Monkey\tearDown();
        parent::tearDown();
    }

    /** @return array<string, array{0: bool, 1: string, 2: array<string, mixed>, 3: string}> Pretty URLs, the page asked for, the filters it shall have, its address. */
    public static function pages(): array {
        $price = [ 'price' => [ 'min' => '10' ] ];
        $rust  = [ 'color' => [ 'rust' ] ];
        return [
            'one filter less'               => [ false, '/shop/?hof[color][]=moss&hof[price][min]=10', $price, '/shop/?hof[price][min]=10' ],
            'sorting stays, page 3 not'     => [ false, '/shop/page/3/?orderby=price&hof[color][]=moss', $rust, '/shop/?orderby=price&hof[color][0]=rust' ],
            'no list keeps its page'        => [ false, '/boots/?paged=2&product-page=2&query-page=2&query-21-page=2&e-page-7f=2&hof[color][]=moss', [], '/boots/' ],
            'without permalinks'            => [ false, '/?page_id=5&hof[color][]=moss', [], '/?page_id=5' ],
            'nothing goes into the cart'    => [ false, '/shop/?add-to-cart=10&quantity=2&hof[color][]=moss', $rust, '/shop/?hof[color][0]=rust' ],
            'nor a group of products'       => [ false, '/shop/?add-to-cart=60&quantity[61]=1&hof[color][]=moss', $rust, '/shop/?hof[color][0]=rust' ],
            'a chosen variation stays'      => [ false, '/boots/?attribute_pa_color=rust&quantity=2&hof[color][]=moss', [], '/boots/?attribute_pa_color=rust&quantity=2' ],
            'never to another site'         => [ false, '//else.test/?hof[color][]=moss', [], '/else.test/' ],
            'pretty: one filter less'       => [ true, '/shop/filter/color/moss/color/rust/?hof[price][min]=10', $rust + $price, '/shop/filter/color/rust/?hof[price][min]=10' ],
            'pretty: only a price left'     => [ true, '/shop/filter/color/moss/page/2/?orderby=price&hof[price][min]=10', $price, '/shop/?orderby=price&hof[price][min]=10' ],
            'pretty: none left'             => [ true, '/shop/filter/color/moss/page/2/', [], '/shop/' ],
            'pretty, but no page of a shop' => [ true, '/boots/?hof[color][]=moss', $rust, '/boots/?hof[color][0]=rust' ],
        ];
    }

    #[DataProvider( 'pages' )]
    public function test_the_page_with_these_filters( bool $pretty, string $request, array $state, string $expected ): void {
        Functions\when( 'get_option' )->alias( static fn( $name, $default = false ) => [
            'permalink_structure' => '/%postname%/',
            PrettyUrls::OPTION    => [ 'enabled' => $pretty, 'base' => 'filter' ],
            'hof_facets'          => [ [ 'name' => 'color', 'kind' => 'taxonomy', 'source' => 'pa_color', 'display' => 'checkbox' ], [ 'name' => 'price', 'kind' => 'meta', 'source' => '_price', 'display' => 'range' ] ],
        ][ $name ] ?? $default );
        Functions\when( 'is_shop' )->justReturn( str_starts_with( $request, '/shop/' ) );
        $_SERVER['REQUEST_URI'] = $request;

        self::assertSame( $expected, rawurldecode( PageAddress::with( $state ) ) );
    }

    public function test_the_rest_of_an_address_stays_letter_for_letter(): void {
        Functions\when( 'get_option' )->justReturn( false );

        self::assertSame( '/shop/?q=a%20b+c&x', PageAddress::with( [], '/shop/?q=a%20b+c&hof%5Bcolor%5D%5B%5D=moss&x' ) );
    }
}
