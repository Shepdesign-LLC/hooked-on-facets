<?php
/**
 * @package HookedOnFacets\Tests
 */

declare(strict_types=1);

namespace HookedOnFacets\Tests;

use Brain\Monkey;
use Brain\Monkey\Functions;
use HookedOnFacets\Filter\Resolver;
use HookedOnFacets\Indexer;
use HookedOnFacets\Tests\Support\IndexDatabase;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * A shop that enters prices without tax and shows them with it: what a shopper
 * types and what the facet says are the prices on the page. Every other shop
 * goes by what it stores, as ever.
 */
final class PriceTaxTest extends TestCase {
    use IndexDatabase;

    /** Product: its price without tax. With 20% on top the shop shows 6.00, 10.00, 28.00, 28.80 and 144.00. */
    private const PRICES = [ 1 => '5', 2 => '8.33', 3 => '23.33', 4 => '24', 5 => '120' ];

    protected function setUp(): void {
        parent::setUp();
        Monkey\setUp();
        $this->boot_index_database();
        $this->options = [
            Indexer::OPTION_FACETS         => [ [ 'name' => 'price', 'kind' => 'meta', 'source' => '_price', 'display' => 'range' ] ],
            'woocommerce_tax_display_shop' => 'incl',
        ];
        Functions\when( 'wc_tax_enabled' )->justReturn( true );
        Functions\when( 'wc_prices_include_tax' )->justReturn( false );
        Functions\when( 'wc_get_price_decimals' )->justReturn( 2 );
        Functions\when( 'WC' )->justReturn( (object) [ 'customer' => null ] );
        \WC_Tax::$rates = [ 7 => [ 'rate' => '20.0000', 'compound' => 'no' ] ];

        foreach ( self::PRICES as $id => $price ) {
            $this->db->post( $id );
            $this->db->meta( $id, '_price', $price );
            $this->db->meta( $id, 'weight', $price );
        }
        ( new Indexer() )->reindex_all();
    }

    protected function tearDown(): void {
        \WC_Tax::$rates = [];
        unset( $GLOBALS['wpdb'] );
        Monkey\tearDown();
        parent::tearDown();
    }

    /** @return int[]|null */
    private function found( array $range ): ?array {
        return ( new Resolver() )->resolve_ids( [ 'price' => $range ] );
    }

    private function range(): string {
        $range = ( new Resolver() )->resolve( [] )['counts']['price'];
        return "{$range['min']} to {$range['max']}";
    }

    /** @param int[] $found */
    #[DataProvider( 'typed_amounts' )]
    public function test_a_shopper_finds_what_the_page_shows_at_that_price( array $typed, array $found ): void {
        self::assertSame( $found, $this->found( $typed ) );
    }

    /** @return array<string, array{0: array<string, float>, 1: int[]}> */
    public static function typed_amounts(): array {
        return [
            'up to a price that is shown'      => [ [ 'max' => 28.0 ], [ 1, 2, 3 ] ],
            'up to a cent less'                => [ [ 'max' => 27.99 ], [ 1, 2 ] ],
            'from a price that is shown'       => [ [ 'min' => 28.0 ], [ 3, 4, 5 ] ],
            'from a price that was rounded up' => [ [ 'min' => 10.0 ], [ 2, 3, 4, 5 ] ],
            'from a cent more'                 => [ [ 'min' => 10.01 ], [ 3, 4, 5 ] ],
            'between two'                      => [ [ 'min' => 10.0, 'max' => 28.8 ], [ 2, 3, 4 ] ],
            'both ends of the range'           => [ [ 'min' => 6.0, 'max' => 144.0 ], [ 1, 2, 3, 4, 5 ] ],
        ];
    }

    public function test_the_range_is_that_of_the_prices_on_the_page(): void {
        self::assertSame( '6 to 144', $this->range() );

        ( new Indexer() )->delete_object( 1 );
        self::assertSame( '10 to 144', $this->range(), 'Not 9.996.' );
    }

    public function test_a_shopper_in_another_country_gets_answers_of_their_own(): void {
        self::assertSame( [ 1, 2, 3 ], $this->found( [ 'max' => 28.0 ] ) );
        self::assertSame( '6 to 144', $this->range() );

        \WC_Tax::$rates = [ 9 => [ 'rate' => '7.0000', 'compound' => 'no' ] ];

        self::assertSame( [ 1, 2, 3, 4 ], $this->found( [ 'max' => 28.0 ] ), '24 with 7% on top is 25.68.' );
        self::assertSame( '5.35 to 128.4', $this->range() );
    }

    /** Remembered numbers are rounded already. */
    public function test_a_shop_that_drops_the_cents_gets_new_ends(): void {
        \WC_Tax::$rates = [ 9 => [ 'rate' => '7.0000', 'compound' => 'no' ] ];
        self::assertSame( '5.35 to 128.4', $this->range() );

        Functions\when( 'wc_get_price_decimals' )->justReturn( 0 );

        self::assertSame( '5 to 128', $this->range() );
    }

    #[DataProvider( 'shops_and_facets_without' )]
    public function test_nothing_is_converted( callable $change ): void {
        $change( $this );
        ( new Indexer() )->reindex_all();

        self::assertSame( [ 1, 2, 3, 4 ], $this->found( [ 'max' => 24.0 ] ) );
        self::assertSame( '5 to 120', $this->range() );
    }

    /** @return array<string, array{0: callable}> */
    public static function shops_and_facets_without(): array {
        $facet = static fn( array $as ) => static function ( self $t ) use ( $as ): void {
            $t->options[ Indexer::OPTION_FACETS ][0] = $as + $t->options[ Indexer::OPTION_FACETS ][0];
        };
        return [
            'in a shop without taxes'                 => [ static fn() => Functions\when( 'wc_tax_enabled' )->justReturn( false ) ],
            'when prices are entered with tax'        => [ static fn() => Functions\when( 'wc_prices_include_tax' )->justReturn( true ) ],
            'when the shop shows them without'        => [ static function ( self $t ): void { $t->options['woocommerce_tax_display_shop'] = 'excl'; } ],
            'where no tax is due'                     => [ static function (): void { \WC_Tax::$rates = []; } ],
            'for a customer who is exempt from tax'   => [ static fn() => Functions\when( 'WC' )->justReturn( (object) [ 'customer' => new class() {
                public function get_is_vat_exempt(): bool {
                    return true;
                }
            } ] ) ],
            'for another number of a product'         => [ $facet( [ 'source' => 'weight' ] ) ],
            'for the price of something else'         => [ static function ( self $t ) use ( $facet ): void {
                $facet( [ 'post_type' => 'ticket' ] )( $t );
                $t->options[ Indexer::OPTION_POST_TYPES ] = [ 'ticket' ];
                $t->db->query( "UPDATE wp_posts SET post_type = 'ticket'" );
            } ],
        ];
    }
}
