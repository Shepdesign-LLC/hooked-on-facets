<?php
/**
 * @package HookedOnFacets\Tests
 */

declare(strict_types=1);

namespace HookedOnFacets\Tests;

use Brain\Monkey;
use Brain\Monkey\Functions;
use HookedOnFacets\Frontend\AssetLoader;
use HookedOnFacets\Frontend\PageLists;
use HookedOnFacets\Routing\FilterState;
use PHPUnit\Framework\Attributes\PreserveGlobalState;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use PHPUnit\Framework\TestCase;

/**
 * What a page tells the storefront script. Runs as for the development server,
 * which needs no built files, and in processes of its own: that is a constant.
 */
#[RunTestsInSeparateProcesses]
#[PreserveGlobalState( false )]
final class AssetLoaderTest extends TestCase {

    /** Everything that is printed right before the script. */
    private string $before = '';

    protected function setUp(): void {
        parent::setUp();
        Monkey\setUp();
        define( 'HOF_VITE_DEV', true );
        FilterState::reset();
        PageLists::reset();
        Functions\when( 'get_option' )->justReturn( [] );
        Functions\when( 'rest_url' )->alias( static fn( $path ) => "https://shop.test/wp-json/$path" );
        Functions\when( 'esc_url_raw' )->returnArg();
        Functions\when( 'wp_json_encode' )->alias( static fn( $data ) => json_encode( $data ) );
        Functions\when( 'wp_create_nonce' )->justReturn( 'a-nonce' );
        Functions\when( 'wp_register_script' )->justReturn( true );
        Functions\when( 'wp_enqueue_script' )->justReturn( null );
        Functions\when( 'wp_add_inline_script' )->alias( function ( $handle, $js, $position ) {
            $this->before .= $handle === 'hof-public-main' && $position === 'before' ? $js : '';
            return true;
        } );
    }

    protected function tearDown(): void {
        unset( $GLOBALS['wp_rewrite'] );
        Monkey\tearDown();
        parent::tearDown();
    }

    /** A cached page would hand every visitor the same one, and it expires: each request with it is refused. */
    public function test_a_visitor_gets_an_empty_nonce(): void {
        Functions\when( 'is_user_logged_in' )->justReturn( false );
        ( new AssetLoader() )->enqueue();

        self::assertStringContainsString( '"nonce":""', $this->before );
        self::assertStringNotContainsString( 'a-nonce', $this->before );
    }

    public function test_someone_who_is_logged_in_gets_a_real_one(): void {
        Functions\when( 'is_user_logged_in' )->justReturn( true );
        ( new AssetLoader() )->enqueue();

        self::assertStringContainsString( '"nonce":"a-nonce"', $this->before );
    }

    /** Changing a filter starts at the first page again, so the script takes /page/2/ off the address. */
    public function test_the_script_knows_the_word_for_a_page_in_an_address(): void {
        Functions\when( 'is_user_logged_in' )->justReturn( false );
        foreach ( [ 'page' => 'page', 'seite' => 'seite', '%d1%81%d1%82%d1%80.' => 'стр.' ] as $base => $word ) {
            $GLOBALS['wp_rewrite'] = (object) [ 'pagination_base' => $base ];
            ( new AssetLoader() )->enqueue();
            self::assertStringContainsString( '"pageBase":' . json_encode( $word ), $this->before );
        }
    }

    /** Asked any earlier, a list further down the page would be missing from the answer. */
    public function test_the_footer_says_whether_only_blocks_follow_the_filters(): void {
        $loader = new AssetLoader();
        $loader->register_hooks();
        self::assertSame( 19, Monkey\Actions\has( 'wp_footer', [ $loader, 'say_which_lists_follow' ] ), 'WordPress prints the script at 20.' );

        $loader->say_which_lists_follow();
        self::assertStringEndsWith( 'window.hofPublic.onlyBlocks = true;', $this->before );

        PageLists::add_other();
        $loader->say_which_lists_follow();
        self::assertStringEndsWith( 'window.hofPublic.onlyBlocks = false;', $this->before );
    }

    /** The archive comes first: without permalinks, WooCommerce sends the shop's own page there, and loses the filter on the way. */
    public function test_on_a_product_the_footer_says_where_the_shop_is(): void {
        Functions\when( 'is_product' )->justReturn( true );
        Functions\when( 'wc_get_page_permalink' )->justReturn( 'https://shop.test/?page_id=5' );
        foreach ( [ 'https://shop.test/?post_type=product' => 'https://shop.test/?post_type=product', '' => 'https://shop.test/?page_id=5' ] as $archive => $shop ) {
            Functions\when( 'get_post_type_archive_link' )->justReturn( $archive ?: false ); // None in a theme that doesn't know WooCommerce.
            ( new AssetLoader() )->say_which_lists_follow();
            self::assertStringEndsWith( 'window.hofPublic.shop = ' . json_encode( $shop ) . ';', $this->before );
        }
    }
}
