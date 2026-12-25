<?php
/**
 * @package HookedOnFacets\Tests
 */

declare(strict_types=1);

namespace HookedOnFacets\Tests;

use Brain\Monkey;
use Brain\Monkey\Functions;
use HookedOnFacets\Facets\Renderer;
use HookedOnFacets\Filter\Resolver;
use HookedOnFacets\Frontend\Shortcodes;
use HookedOnFacets\Routing\FilterState;
use HookedOnFacets\Routing\PrettyUrls;
use PHPUnit\Framework\TestCase;

/**
 * "Clear all filters" is a link that works without JavaScript.
 */
final class ShortcodesTest extends TestCase {

    protected function setUp(): void {
        parent::setUp();
        Monkey\setUp();
        FilterState::reset();
        Functions\stubTranslationFunctions();
        Functions\when( 'esc_url' )->returnArg();
        Functions\when( 'esc_html' )->returnArg();
        Functions\when( 'sanitize_title' )->returnArg();
        Functions\when( 'add_shortcode' )->justReturn();
        Functions\when( 'shortcode_atts' )->alias( static fn( $defaults, $atts ) => array_merge( $defaults, $atts ) );
        Functions\when( 'wp_parse_url' )->alias( static fn( $url, $part = -1 ) => parse_url( $url, $part ) );
        Functions\when( 'wp_unslash' )->returnArg();
        $this->pretty_urls( true );
    }

    private function pretty_urls( bool $enabled ): void {
        FilterState::reset();
        Functions\when( 'get_option' )->alias( static fn( $name, $default = false ) => [
            'permalink_structure' => '/%postname%/',
            PrettyUrls::OPTION    => [ 'enabled' => $enabled, 'base' => 'filter' ],
            'hof_facets'          => [ [ 'name' => 'color', 'kind' => 'taxonomy', 'source' => 'pa_color', 'display' => 'checkbox' ] ],
        ][ $name ] ?? $default );
    }

    protected function tearDown(): void {
        unset( $_SERVER['REQUEST_URI'], $GLOBALS['wp_rewrite'] );
        FilterState::reset();
        Monkey\tearDown();
        parent::tearDown();
    }

    public function test_the_reset_link_leads_to_the_page_without_its_filters(): void {
        $href = static function ( string $address ): string {
            $_SERVER['REQUEST_URI'] = $address;
            preg_match( '/href="([^"]*)"/', ( new Shortcodes( new Renderer( new Resolver() ) ) )->shortcode_reset( [] ), $m );
            return $m[1];
        };

        self::assertSame( '/shop/', $href( '/shop/?hof[color][]=moss' ) );
        self::assertSame( '/shop/?orderby=price', $href( '/shop/page/3/?orderby=price&hof[color][]=moss' ), 'Sorting stays, and results start at page 1.' );
        self::assertSame( '/shop/', $href( '/shop/filter/color/moss/' ) );
        self::assertSame( '/shop/', $href( '/shop/' ), 'An empty link would load the same filters again.' );
        self::assertSame( '/shop/', $href( '/shop/?add-to-cart=10&quantity=2&hof[color][]=moss' ), 'Clearing the filters puts nothing into the cart.' );

        $this->pretty_urls( false );
        self::assertSame( '/coffee/filter/v60/', $href( '/coffee/filter/v60/?hof[color][]=moss' ), 'Without pretty URLs that is just an address.' );

        // A translation can have another word for "page". In an address it is encoded.
        $GLOBALS['wp_rewrite'] = (object) [ 'pagination_base' => 'seite' ];
        self::assertSame( '/shop/', $href( '/shop/seite/3/?hof[color][]=moss' ) );
        $GLOBALS['wp_rewrite']->pagination_base = 'страница';
        self::assertSame( '/shop/', $href( '/shop/' . rawurlencode( 'страница' ) . '/3/?hof[color][]=moss' ) );
        self::assertSame( '/catalog/2024/', $href( '/catalog/2024/?hof[color][]=moss' ) );
    }

    /** There WordPress fills in the shortcodes first, and then makes paragraphs and line breaks of what they printed. */
    public function test_a_block_template_shows_facets_the_way_they_were_made(): void {
        $shortcodes = new Shortcodes( new Renderer( new Resolver() ) );
        $shortcodes->register_hooks();
        self::assertSame( 10, has_filter( 'render_block_core/shortcode', [ $shortcodes, 'on_shortcode_block' ] ) );

        $facet = "\n<div data-hof-facet=\"color\">\n<span>Color</span>\n<ul><li>Moss</li></ul></div>\n";
        $torn  = "<div data-hof-facet=\"color\"><br />\n<span>Color</span></p>\n<ul>\n<li>Moss</li>\n</ul>\n</div>\n";
        self::assertSame( $facet, $shortcodes->on_shortcode_block( $torn, [ 'innerHTML' => $facet ] ) );

        foreach ( [ "\n[hof_facet name=\"color\"]\n", "\n<b>Another plugin</b>\n" ] as $other ) {
            self::assertSame( "<p>$other</p>", $shortcodes->on_shortcode_block( "<p>$other</p>", [ 'innerHTML' => $other ] ), 'Everything else is up to WordPress.' );
        }
    }
}
