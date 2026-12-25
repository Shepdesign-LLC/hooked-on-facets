<?php
/**
 * @package HookedOnFacets\Tests
 */

declare(strict_types=1);

namespace HookedOnFacets\Tests;

use Brain\Monkey;
use HookedOnFacets\Activator;
use HookedOnFacets\Filter\Resolver;
use HookedOnFacets\Indexer;
use HookedOnFacets\Tests\Support\IndexDatabase;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * Large stores are counted in two ways, whichever takes less time, and a slow
 * answer is remembered. None of that may show in the numbers: here plain PHP
 * counts the same store again, product by product.
 */
final class ResolverNumbersTest extends TestCase {
    use IndexDatabase;

    private const HIDDEN = 90;
    private const PRODUCTS = 60;

    /** @var array<int, array{kind: string[], color: string[], size: string[], price: float[], terms: int[]}> */
    private array $store = [];

    protected function setUp(): void {
        parent::setUp();
        Monkey\setUp();
        $this->boot_index_database();
        $this->options[ Indexer::OPTION_FACETS ] = [
            [ 'name' => 'kind', 'kind' => 'taxonomy', 'source' => 'product_cat', 'display' => 'checkbox' ],
            [ 'name' => 'color', 'kind' => 'meta', 'source' => 'color', 'display' => 'checkbox' ],
            [ 'name' => 'size', 'kind' => 'meta', 'source' => 'size', 'display' => 'swatch', 'settings' => [ 'match' => 'all' ] ],
            [ 'name' => 'price', 'kind' => 'meta', 'source' => '_price', 'display' => 'range' ],
        ];
        $kinds = [ 1 => 'boots', 2 => 'packs', 3 => 'tents', 4 => 'socks' ];
        foreach ( $kinds as $id => $slug ) {
            $this->db->term( $id, $slug, 'product_cat' );
        }
        $dice = new \Random\Randomizer( new \Random\Engine\Mt19937( 20261224 ) );
        $some = static fn( array $of, int $most ): array => array_values( array_intersect_key( $of, array_flip( (array) $dice->pickArrayKeys( $of, $dice->getInt( 1, $most ) ) ) ) );
        for ( $id = 1; $id <= self::PRODUCTS; $id++ ) {
            $filed  = $dice->getInt( 0, 5 ) === 0 ? [] : $some( array_keys( $kinds ), 3 );
            $colors = $dice->getInt( 0, 7 ) === 0 ? [] : $some( [ 'moss', 'rust', 'sand' ], 2 );
            $sizes  = $some( [ 's', 'm', 'l' ], 3 );
            $prices = $dice->getInt( 0, 9 ) === 0 ? [] : [ (float) $dice->getInt( 5, 90 ), (float) $dice->getInt( 5, 90 ) ];
            $terms  = $dice->getInt( 0, 6 ) === 0 ? [ self::HIDDEN ] : [];
            $this->store[ $id ] = [ 'kind' => array_map( static fn( int $t ): string => $kinds[ $t ], $filed ), 'color' => $colors, 'size' => $sizes, 'price' => $prices, 'terms' => [ ...$filed, ...$terms ] ];
            $this->db->post( $id );
            $this->db->file_under( $id, [ ...$filed, ...$terms ] );
            // Every color is stored twice: a product counts once all the same.
            foreach ( [ 'color' => [ ...$colors, ...$colors ], 'size' => $sizes, '_price' => array_map( 'strval', $prices ) ] as $key => $values ) {
                foreach ( $values as $value ) {
                    $this->db->meta( $id, $key, $value );
                }
            }
        }
        ( new Indexer() )->reindex_all();
    }

    protected function tearDown(): void {
        unset( $GLOBALS['wpdb'] );
        Monkey\tearDown();
        parent::tearDown();
    }

    // ── the same numbers, whichever way they are counted ─────────────────

    /** @param array<string, mixed> $filters */
    #[DataProvider( 'filters' )]
    public function test_both_ways_of_counting_agree_with_a_recount( array $filters ): void {
        foreach ( [ 'the shop' => [ [], [], null ], 'a category' => [ [ 1, 2 ], [], null ], 'without what is hidden' => [ [], [ self::HIDDEN ], null ], 'a search' => [ [], [ self::HIDDEN ], range( 5, 40 ) ] ] as $page => [ $within, $without, $found ] ) {
            $expected = $this->recount( $filters, $within, $without, $found );
            foreach ( [ 'product by product' => PHP_INT_MAX, 'value by value' => 0 ] as $way => $broad ) {
                $counts = ( new Resolver( null, $broad ) )->resolve( $filters, $within, $without, $found )['counts'];
                self::assertSame( $expected, $this->readable( $counts ), "{$page}, {$way}" );
                $this->forget();
            }
        }
    }

    /** @return array<string, array{0: array<string, mixed>}> */
    public static function filters(): array {
        return [
            'no filter'                    => [ [] ],
            'one value'                    => [ [ 'color' => [ 'moss' ] ] ],
            'two values of one facet'      => [ [ 'kind' => [ 'boots', 'tents' ] ] ],
            'one that matches all'         => [ [ 'size' => [ 's', 'l' ] ] ],
            'a price'                      => [ [ 'price' => [ 'min' => 20.0, 'max' => 60.0 ] ] ],
            'two facets'                   => [ [ 'color' => [ 'rust' ], 'kind' => [ 'packs' ] ] ],
            'every facet'                  => [ [ 'kind' => [ 'boots', 'packs' ], 'color' => [ 'moss', 'sand' ], 'size' => [ 'm' ], 'price' => [ 'min' => 10.0 ] ] ],
            'two that match all and a price' => [ [ 'size' => [ 's', 'm' ], 'price' => [ 'max' => 50.0 ] ] ],
            'one that finds nothing, and one more' => [ [ 'color' => [ 'plaid' ], 'kind' => [ 'tents' ] ] ],
            'one without a value, and one more' => [ [ 'color' => [ '' ], 'kind' => [ 'tents' ] ] ],
            'nothing matches'              => [ [ 'color' => [ 'plaid' ] ] ],
            'a facet that is gone'         => [ [ 'brand' => [ 'acme' ] ] ],
            'a facet that is gone, and one more' => [ [ 'brand' => [ 'acme' ], 'color' => [ 'moss' ] ] ],
        ];
    }

    /** The numbers, without the resolver: each facet with all the filters but its own. */
    private function recount( array $filters, array $within, array $without, ?array $found ): array {
        $meets = static function ( array $product, string $facet, mixed $wanted ): bool {
            if ( $facet === 'price' ) {
                return array_filter( $product['price'], static fn( float $p ): bool => $p >= ( $wanted['min'] ?? -INF ) && $p <= ( $wanted['max'] ?? INF ) ) !== [];
            }
            $has = array_intersect( $wanted, $product[ $facet ] );
            return $facet === 'size' ? count( $has ) === count( $wanted ) : $has !== [];
        };
        $filters = array_filter( array_intersect_key( $filters, [ 'kind' => 1, 'color' => 1, 'size' => 1, 'price' => 1 ] ), static fn( array $wanted ): bool => $wanted !== [ '' ] );
        $count   = function ( string $facet, array $by ) use ( $meets, $within, $without, $found ): array {
            $values = [];
            foreach ( $this->store as $id => $product ) {
                if ( ( $within !== [] && array_intersect( $within, $product['terms'] ) === [] ) || array_intersect( $without, $product['terms'] ) !== [] || ( $found !== null && ! in_array( $id, $found, true ) ) ) {
                    continue;
                }
                foreach ( $by as $name => $wanted ) {
                    if ( ! $meets( $product, $name, $wanted ) ) {
                        continue 2;
                    }
                }
                foreach ( $product[ $facet ] as $value ) {
                    $values[] = $value;
                }
            }
            if ( $facet === 'price' ) {
                return $values === [] ? [ null, null ] : [ min( $values ), max( $values ) ];
            }
            $values = array_count_values( $values );
            ksort( $values );
            return $values;
        };
        $out = [];
        foreach ( [ 'kind', 'color', 'size', 'price' ] as $facet ) {
            $out[ $facet ] = $count( $facet, array_diff_key( $filters, [ $facet => 1 ] ) );
            if ( $facet === 'size' && isset( $filters['size'] ) ) {
                $out['size'] = array_merge( array_fill_keys( array_keys( $out['size'] ), 0 ), $count( 'size', $filters ) );
            }
        }
        return $out;
    }

    /** @param array<string, array<string, mixed>> $counts */
    private function readable( array $counts ): array {
        return array_map( static function ( array $facet ): array {
            if ( $facet['type'] === 'range' ) {
                return [ $facet['min'], $facet['max'] ];
            }
            $numbers = array_column( $facet['buckets'], 'count', 'value' );
            ksort( $numbers );
            return $numbers;
        }, $counts );
    }

    public function test_options_keep_their_names_and_the_most_frequent_comes_first(): void {
        foreach ( [ PHP_INT_MAX, 0 ] as $broad ) {
            foreach ( [ [], [ 'color' => [ 'moss' ] ] ] as $filters ) {
                $buckets = ( new Resolver( null, $broad ) )->resolve( $filters )['counts']['kind']['buckets'];
                self::assertSame( array_map( 'ucfirst', array_column( $buckets, 'value' ) ), array_column( $buckets, 'display' ) );
                $sorted = $buckets;
                usort( $sorted, static fn( array $a, array $b ): int => [ $b['count'], $a['display'] ] <=> [ $a['count'], $b['display'] ] );
                self::assertSame( $sorted, $buckets );
                $this->forget();
            }
        }
    }

    // ── how much is asked ────────────────────────────────────────────────

    public function test_facets_that_share_a_selection_share_a_query(): void {
        // Three facets count within "moss", and color itself without it.
        self::assertCount( 2, $this->counting( static fn() => ( new Resolver() )->resolve( [ 'color' => [ 'moss' ] ] ) ) );
    }

    public function test_so_do_all_facets_once_there_are_several_filters(): void {
        $filters = [ 'kind' => [ 'boots' ], 'color' => [ 'moss' ], 'size' => [ 'm', 'l' ], 'price' => [ 'min' => 10.0 ] ];
        foreach ( [ PHP_INT_MAX, 0 ] as $broad ) {
            self::assertCount( 1, $this->counting( static fn() => ( new Resolver( null, $broad ) )->resolve( $filters ) ) );
            $this->forget();
        }
    }

    public function test_a_narrow_filter_goes_product_by_product_and_a_broad_one_value_by_value(): void {
        $asked = fn( int $broad ): string => implode( "\n", $this->counting( static fn() => ( new Resolver( null, $broad ) )->resolve( [ 'color' => [ 'moss' ] ] ) ) );

        self::assertStringContainsString( 'FROM filtered STRAIGHT_JOIN', $asked( PHP_INT_MAX ) );
        $this->forget();
        self::assertStringNotContainsString( 'FROM filtered STRAIGHT_JOIN', $asked( 0 ) );
    }

    // ── slow answers are remembered ──────────────────────────────────────

    public function test_a_slow_answer_is_given_again_without_counting(): void {
        $this->slow_database();
        $first = ( new Resolver() )->resolve( [ 'color' => [ 'moss' ] ] );
        $this->next_page();

        self::assertSame( [], $this->counting( function () use ( $first ): void {
            self::assertEquals( $first, ( new Resolver() )->resolve( [ 'color' => [ 'moss' ] ] ) );
        } ) );
        // Before any filter only color has been counted so far.
        $this->next_page();
        self::assertSame( $this->recount( [], [], [], null ), $this->readable( ( new Resolver() )->resolve( [] )['counts'] ) );
    }

    public function test_a_change_to_the_index_makes_it_count_anew(): void {
        $this->slow_database();
        ( new Resolver() )->resolve( [ 'color' => [ 'moss' ] ] );
        $this->next_page();
        $this->db->post( 1, 'draft' );
        ( new Indexer() )->reindex_object( 1 );
        unset( $this->store[1] );

        self::assertSame( $this->recount( [ 'color' => [ 'moss' ] ], [], [], null ), $this->readable( ( new Resolver() )->resolve( [ 'color' => [ 'moss' ] ] )['counts'] ) );
    }

    public function test_one_page_never_gets_the_numbers_of_another(): void {
        $this->slow_database();
        foreach ( [ [ [], [], [], null ], [ [ 'color' => [ 'moss' ] ], [], [], null ], [ [ 'color' => [ 'moss' ] ], [ 1 ], [], null ], [ [ 'color' => [ 'moss' ] ], [], [ self::HIDDEN ], null ], [ [ 'color' => [ 'moss' ] ], [], [], [ 3, 4, 5 ] ], [ [ 'price' => [ 'min' => 30.0 ] ], [], [], null ] ] as $page ) {
            self::assertSame( $this->recount( ...$page ), $this->readable( ( new Resolver() )->resolve( ...$page )['counts'] ) );
            $this->next_page();
        }
    }

    public function test_a_facet_that_becomes_a_range_is_counted_as_one(): void {
        $this->slow_database();
        ( new Resolver() )->resolve( [] );
        $this->next_page();
        $this->options[ Indexer::OPTION_FACETS ][1]['display'] = 'range';

        self::assertSame( 'range', ( new Resolver() )->resolve( [] )['counts']['color']['type'] );
    }

    public function test_a_quick_answer_leaves_nothing_behind(): void {
        ( new Resolver() )->resolve( [ 'color' => [ 'moss' ] ] );

        self::assertSame( [], $this->remembered() );
    }

    public function test_thousands_of_price_ranges_take_a_fixed_number_of_places(): void {
        $this->slow_database( 0 );
        $resolver = new Resolver( null, Resolver::BROAD, 0.0 );
        for ( $i = 1; $i <= 200; $i++ ) {
            $resolver->resolve( [ 'price' => [ 'min' => $i / 10 ] ] );
        }

        self::assertLessThanOrEqual( 2 * Resolver::PLACES, count( $this->remembered() ) );
    }

    public function test_what_a_failed_query_said_is_not_remembered(): void {
        $this->slow_database();
        $this->db->failures = [ [ 'WITH', 1317 ] ];
        ( new Resolver() )->resolve( [ 'color' => [ 'moss' ] ] );
        $this->next_page();

        self::assertSame( $this->recount( [ 'color' => [ 'moss' ] ], [], [], null ), $this->readable( ( new Resolver() )->resolve( [ 'color' => [ 'moss' ] ] )['counts'] ) );
    }

    // ── the index they need ──────────────────────────────────────────────

    public function test_the_table_has_the_index_that_holds_all_a_count_reads(): void {
        self::assertStringContainsString( '(object_id, facet_name, facet_value, facet_numeric)', Activator::index_table_schema( 'wp_hof_index', '' ) );
    }

    // ── helpers ──────────────────────────────────────────────────────────

    /** Every counting query now takes longer than a page should wait. */
    private function slow_database( int $ms = 30 ): void {
        $this->db->reading = static function ( string $sql ) use ( $ms ): void {
            if ( str_starts_with( ltrim( $sql ), 'WITH' ) ) {
                usleep( $ms * 1000 );
            }
        };
    }

    /** @return string[] The queries that count. */
    private function counting( callable $work ): array {
        $asked  = [];
        $before = $this->db->reading;
        $this->db->reading = static function ( string $sql ) use ( &$asked ): void {
            if ( str_starts_with( ltrim( $sql ), 'WITH' ) ) {
                $asked[] = $sql;
            }
        };
        $work();
        $this->db->reading = $before;
        return $asked;
    }

    /** @return string[] */
    private function remembered(): array {
        return array_values( preg_grep( '/^_transient_' . Resolver::REMEMBERED . '/', array_keys( $this->options ) ) );
    }

    private function next_page(): void {
        $this->page_cache = [];
    }

    private function forget(): void {
        $this->next_page();
        $this->options = array_diff_key( $this->options, array_flip( $this->remembered() ) );
    }
}
