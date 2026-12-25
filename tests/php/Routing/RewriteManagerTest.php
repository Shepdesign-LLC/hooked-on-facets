<?php
/**
 * @package HookedOnFacets\Tests
 */

declare(strict_types=1);

namespace HookedOnFacets\Tests\Routing;

use Brain\Monkey;
use Brain\Monkey\Functions;
use HookedOnFacets\Routing\FilterState;
use HookedOnFacets\Routing\PrettyUrls;
use HookedOnFacets\Routing\RewriteManager;
use Mockery\Adapter\Phpunit\MockeryPHPUnitIntegration;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * Covers the pure rewrite-rule generation (plain + paginated variants per
 * base, capture renumbering after taxonomy captures, custom base segment),
 * plus the deferred-flush and 404-guard glue.
 */
final class RewriteManagerTest extends TestCase {
    use MockeryPHPUnitIntegration;

    protected function setUp(): void {
        parent::setUp();
        Monkey\setUp();
        FilterState::reset();
    }

    protected function tearDown(): void {
        unset( $GLOBALS['wpdb'], $GLOBALS['wp_rewrite'] );
        FilterState::reset();
        Monkey\tearDown();
        // MockeryPHPUnitIntegration closes Mockery and asserts expectations.
        parent::tearDown();
    }

    public function test_shop_base_rules(): void {
        $rules = RewriteManager::build_rules(
            [ [ 'prefix' => 'shop', 'query' => 'post_type=product', 'captures' => 0 ] ],
            'filter'
        );

        self::assertSame(
            [
                '^shop/filter/(.+?)/page/([0-9]{1,})/?$' => 'index.php?post_type=product&hof_path=$matches[1]&paged=$matches[2]',
                '^shop/filter/(.+?)/?$'                  => 'index.php?post_type=product&hof_path=$matches[1]',
            ],
            $rules
        );
    }

    public function test_taxonomy_base_renumbers_captures(): void {
        $rules = RewriteManager::build_rules(
            [ [ 'prefix' => 'product-category/(.+?)', 'query' => 'product_cat=$matches[1]', 'captures' => 1 ] ],
            'filter'
        );

        self::assertSame(
            [
                '^product-category/(.+?)/filter/(.+?)/page/([0-9]{1,})/?$' => 'index.php?product_cat=$matches[1]&hof_path=$matches[2]&paged=$matches[3]',
                '^product-category/(.+?)/filter/(.+?)/?$'                  => 'index.php?product_cat=$matches[1]&hof_path=$matches[2]',
            ],
            $rules
        );
    }

    public function test_custom_base_segment(): void {
        $rules = RewriteManager::build_rules(
            [ [ 'prefix' => 'shop', 'query' => 'post_type=product', 'captures' => 0 ] ],
            'f'
        );
        self::assertArrayHasKey( '^shop/f/(.+?)/?$', $rules );
    }

    /** Page 2 of a filtered list has the address WordPress makes for it, with the word this site has for "page". */
    public function test_another_word_for_a_page_in_addresses(): void {
        foreach ( [ 'seite' => 'seite', 'страница' => 'страница', '%d1%81%d1%82%d1%80.' => 'стр\.' ] as $base => $word ) {
            $GLOBALS['wp_rewrite'] = (object) [ 'pagination_base' => $base ];
            $rules = RewriteManager::build_rules(
                [ [ 'prefix' => 'shop', 'query' => 'post_type=product', 'captures' => 0 ] ],
                'filter'
            );
            self::assertSame( [ "^shop/filter/(.+?)/{$word}/([0-9]{1,})/?$", '^shop/filter/(.+?)/?$' ], array_keys( $rules ) );
        }
    }

    /**
     * WordPress stores a name in another script percent-encoded and keeps an
     * address the owner typed as it was typed. Its rules are for the letters:
     * it compares them with the decoded address too.
     *
     * @param array<string, string> $names Where such a name stands in this shop.
     */
    #[DataProvider( 'shops_in_other_scripts' )]
    public function test_a_shop_with_names_in_another_script_has_rules_that_match( array $names, string $address, string $query ): void {
        $names += [ 'shop' => 'shop', 'category' => 'product-category', 'attribute' => 'brand', 'base' => 'filter' ];
        Functions\when( 'get_option' )->alias( static fn( $name, $default = false ) => [
            'permalink_structure' => '/%postname%/',
            PrettyUrls::OPTION    => [ 'enabled' => true, 'base' => $names['base'] ],
        ][ $name ] ?? $default );
        Functions\when( 'wc_get_page_id' )->justReturn( 5 );
        Functions\when( 'get_page_uri' )->justReturn( $names['shop'] );
        Functions\when( 'wc_get_attribute_taxonomies' )->justReturn( [ (object) [ 'attribute_name' => 'brand' ] ] );
        Functions\when( 'wc_attribute_taxonomy_name' )->alias( static fn( $name ) => "pa_{$name}" );
        Functions\when( 'get_taxonomy' )->alias( static fn( $name ) => [
            'product_cat' => (object) [ 'rewrite' => [ 'slug' => $names['category'] ] ],
            'pa_brand'    => (object) [ 'rewrite' => [ 'slug' => $names['attribute'] ] ],
        ][ $name ] ?? false );
        $rules = [];
        Functions\when( 'add_rewrite_rule' )->alias( static function ( $regex, $target ) use ( &$rules ) {
            $rules[ $regex ] = $target;
        } );

        ( new RewriteManager() )->register_rules();

        foreach ( [ 'the way browsers write it' => rawurlencode( $address ), 'in lowercase, as WordPress does' => strtolower( rawurlencode( $address ) ) ] as $how => $request ) {
            self::assertSame( $query, self::matched( $rules, str_replace( [ '%2F', '%2f' ], '/', $request ) ), $how );
        }
    }

    /** @return array<string, array{0: array<string, string>, 1: string, 2: string}> */
    public static function shops_in_other_scripts(): array {
        $shop = '%d0%bc%d0%b0%d0%b3%d0%b0%d0%b7%d0%b8%d0%bd';
        return [
            'the shop page'                    => [ [ 'shop' => $shop ], 'магазин/filter/color/rust/', 'post_type=product&hof_path=color/rust' ],
            'its second page'                  => [ [ 'shop' => $shop ], 'магазин/filter/color/rust/page/2/', 'post_type=product&hof_path=color/rust&paged=2' ],
            'a shop page below another one'    => [ [ 'shop' => "ru/{$shop}" ], 'ru/магазин/filter/color/rust/', 'post_type=product&hof_path=color/rust' ],
            'the categories, typed as letters' => [ [ 'category' => 'категория' ], 'категория/boots/filter/color/rust/', 'product_cat=boots&hof_path=color/rust' ],
            'the categories, pasted encoded'   => [ [ 'category' => '%D0%BA%D0%B0%D1%82' ], 'кат/boots/filter/color/rust/', 'product_cat=boots&hof_path=color/rust' ],
            'an attribute'                     => [ [ 'attribute' => 'бренд' ], 'бренд/oak/filter/color/rust/', 'pa_brand=oak&hof_path=color/rust' ],
            'an attribute base, pasted encoded' => [ [ 'attribute' => '%D0%B0%D1%82/brand' ], 'ат/brand/oak/filter/color/rust/', 'pa_brand=oak&hof_path=color/rust' ],
            'the word for the filters'         => [ [ 'base' => '%d0%b2%d1%8b%d0%b1%d0%be%d1%80' ], 'shop/выбор/color/rust/', 'post_type=product&hof_path=color/rust' ],
        ];
    }

    /** What WP::parse_request() makes of an address. */
    private static function matched( array $rules, string $request ): string {
        foreach ( $rules as $regex => $target ) {
            if ( preg_match( "#^$regex#", $request, $found ) || preg_match( "#^$regex#", urldecode( $request ), $found ) ) {
                return (string) preg_replace_callback( '/\$matches\[(\d)\]/', static fn( array $m ): string => $found[ (int) $m[1] ], substr( $target, strlen( 'index.php?' ) ) );
            }
        }
        return 'page not found';
    }

    public function test_multiple_bases_paginated_rules_stay_grouped_first(): void {
        $rules = RewriteManager::build_rules(
            [
                [ 'prefix' => 'shop', 'query' => 'post_type=product', 'captures' => 0 ],
                [ 'prefix' => 'product-tag/([^/]+)', 'query' => 'product_tag=$matches[1]', 'captures' => 1 ],
            ],
            'filter'
        );
        // Paginated must precede plain per base so /page/2/ isn't swallowed by (.+?).
        $keys = array_keys( $rules );
        self::assertStringContainsString( '/page/', $keys[0] );
        self::assertCount( 4, $rules );
    }

    // ── maybe_flush ─────────────────────────────────────────────────────────

    public function test_maybe_flush_consumes_flag_once(): void {
        $flag = true;
        Functions\when( 'get_option' )->alias(
            function ( $name, $default = false ) use ( &$flag ) {
                return $name === PrettyUrls::FLUSH_FLAG ? ( $flag ? 1 : false ) : $default;
            }
        );
        Functions\expect( 'delete_option' )
            ->once()
            ->with( PrettyUrls::FLUSH_FLAG );
        Functions\expect( 'flush_rewrite_rules' )
            ->once()
            ->with( false );

        $manager = new RewriteManager();

        $manager->maybe_flush(); // Flag present — delete_option + flush fire.

        $flag = false;
        $manager->maybe_flush(); // Flag absent — neither fires again (still exactly once total).
    }

    // ── guard_invalid_path ──────────────────────────────────────────────────

    public function test_guard_404s_invalid_path_and_skips_when_disabled_or_admin_or_non_main(): void {
        Functions\when( 'sanitize_key' )->alias(
            static fn( $s ) => strtolower( preg_replace( '/[^a-z0-9_-]/i', '', (string) $s ) )
        );
        Functions\when( 'sanitize_text_field' )->alias( static fn( $s ) => trim( (string) $s ) );
        Functions\when( 'sanitize_title' )->alias(
            static fn( $t ) => trim( preg_replace( '/[^a-z0-9-]+/', '-', strtolower( (string) $t ) ), '-' )
        );
        Functions\when( 'wp_cache_get' )->justReturn( false );
        Functions\when( 'wp_cache_set' )->justReturn( true );

        $options = [
            'permalink_structure' => '/%postname%/',
            'hof_pretty_urls'     => [ 'enabled' => true, 'base' => 'filter' ],
            'hof_facets'          => [
                [ 'name' => 'brand', 'kind' => 'taxonomy', 'display' => 'checkbox' ],
            ],
        ];
        // Reference capture — later sub-cases mutate $options and expect the
        // stub to see the change on the next call.
        Functions\when( 'get_option' )->alias(
            function ( $name, $default = false ) use ( &$options ) {
                return $options[ $name ] ?? $default;
            }
        );

        $GLOBALS['wpdb'] = new class() {
            public string $prefix = 'wp_';
            public function prepare( string $sql, ...$args ): string {
                return \HookedOnFacets\Tests\Support\FakePrepare::sql( $sql, $args );
            }
            public function get_col( string $sql ): array {
                return str_contains( $sql, "'brand'" ) ? [ 'adidas', 'nike' ] : [];
            }
        };

        $manager = new RewriteManager();

        // 1. Non-main query — must not even reach the PrettyUrls/codec checks.
        Functions\when( 'is_admin' )->justReturn( false );
        FilterState::reset();
        $query = new \WP_Query();
        $query->is_main = false;
        $query->set( 'hof_path', 'brand/puma' );
        $manager->guard_invalid_path( $query );
        self::assertFalse( $query->is_404, 'non-main query must not be 404d' );

        // 2. Admin — first-line guard, short-circuits before anything else.
        Functions\when( 'is_admin' )->justReturn( true );
        FilterState::reset();
        $query = new \WP_Query();
        $query->is_main = true;
        $query->set( 'hof_path', 'brand/puma' );
        $manager->guard_invalid_path( $query );
        self::assertFalse( $query->is_404, 'admin requests must not be 404d' );

        Functions\when( 'is_admin' )->justReturn( false );

        // 3. Empty / non-string hof_path — nothing to validate.
        foreach ( [ '', [ 'brand', 'puma' ] ] as $path ) {
            FilterState::reset();
            $query = new \WP_Query();
            $query->is_main = true;
            $query->set( 'hof_path', $path );
            $manager->guard_invalid_path( $query );
            self::assertFalse( $query->is_404, 'empty/non-string hof_path must not be 404d' );
        }

        // 4. Pretty URLs disabled — known transient-window skip (see the
        // comment on guard_invalid_path()).
        $options['hof_pretty_urls'] = [ 'enabled' => false, 'base' => 'filter' ];
        FilterState::reset();
        $query = new \WP_Query();
        $query->is_main = true;
        $query->set( 'hof_path', 'brand/puma' );
        $manager->guard_invalid_path( $query );
        self::assertFalse( $query->is_404, 'disabled pretty urls must not be 404d' );

        $options['hof_pretty_urls'] = [ 'enabled' => true, 'base' => 'filter' ];

        // 5. Enabled + undecodable path ('puma' isn't a known brand slug) —
        // hard 404. The guard must send the status itself: WP::handle_404()
        // bails when is_404 is already set, assuming the setter shipped the
        // headers (sandbox-verified soft-404 without status_header(404)).
        Functions\expect( 'status_header' )->once()->with( 404 );
        Functions\expect( 'nocache_headers' )->once();
        FilterState::reset();
        $query = new \WP_Query();
        $query->is_main = true;
        $query->set( 'hof_path', 'brand/puma' );
        $manager->guard_invalid_path( $query );
        self::assertTrue( $query->is_404, 'unresolvable path must 404' );
        self::assertSame( [ 0 ], $query->get( 'post__in' ), 'query must be emptied, not just flagged' );
    }

    public function test_new_settings_work_as_soon_as_they_are_saved(): void {
        $options = [ 'permalink_structure' => '/%postname%/', PrettyUrls::OPTION => [ 'enabled' => true, 'base' => 'filter' ] ];
        Functions\when( 'get_option' )->alias( static function ( $name, $default = false ) use ( &$options ) {
            return $options[ $name ] ?? $default;
        } );
        Functions\when( 'wc_get_page_id' )->justReturn( 5 );
        Functions\when( 'get_page_uri' )->justReturn( 'shop' );
        Functions\when( 'get_taxonomy' )->justReturn( false );
        Functions\when( 'get_object_taxonomies' )->justReturn( [] );
        Functions\when( 'wc_get_attribute_taxonomies' )->justReturn( [] );
        $GLOBALS['wp_rewrite'] = (object) [ 'extra_rules_top' => [ '^wc-api/?$' => 'index.php?wc-api=1' ] ];
        Functions\when( 'add_rewrite_rule' )->alias( static function ( $regex, $target ) {
            $GLOBALS['wp_rewrite']->extra_rules_top[ $regex ] = $target;
        } );
        $flushed = [];
        Functions\when( 'flush_rewrite_rules' )->alias( static function () use ( &$flushed ) {
            $flushed[] = array_keys( $GLOBALS['wp_rewrite']->extra_rules_top );
        } );
        $manager = new RewriteManager();

        $manager->apply_change( [ 'enabled' => false, 'base' => 'filter' ] );
        $options[ PrettyUrls::OPTION ]['base'] = 'by';
        $manager->apply_change( [ 'enabled' => true, 'base' => 'filter' ] );
        $options[ PrettyUrls::OPTION ]['enabled'] = false;
        $manager->apply_change( [ 'enabled' => true, 'base' => 'by' ] );
        unset( $GLOBALS['wp_rewrite'] );

        self::assertSame( [
            [ '^wc-api/?$', '^shop/filter/(.+?)/page/([0-9]{1,})/?$', '^shop/filter/(.+?)/?$' ],
            [ '^wc-api/?$', '^shop/by/(.+?)/page/([0-9]{1,})/?$', '^shop/by/(.+?)/?$' ],
            [ '^wc-api/?$' ],
        ], $flushed, 'Turned on, renamed, turned off. Nobody else\'s rules are touched.' );
    }
}
