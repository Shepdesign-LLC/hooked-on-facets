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

    /** The admin allows no such name, but code that sets up facets can. PHP makes a number of it. */
    public function test_a_facet_can_be_named_after_a_year(): void {
        $this->options[ Indexer::OPTION_FACETS ][1]['name'] = '2024';
        ( new Indexer() )->reindex_all();
        $counts = ( new Resolver() )->resolve( [ '2024' => [ 'moss' ], 'kind' => [ 'boots' ] ] )['counts'];

        self::assertSame( [ 'kind', 2024, 'size', 'price' ], array_keys( $counts ) );
        $this->forget(); // Or it is asked for what the first one has remembered.
        self::assertSame( $counts, ( new Resolver( null, 0 ) )->resolve( [ '2024' => [ 'moss' ], 'kind' => [ 'boots' ] ] )['counts'] );
        self::assertNotSame( [], $counts['2024']['buckets'] );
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

    /** Anybody can type any number of them, and each would be another write to the database. */
    #[DataProvider( 'typed_filters' )]
    public function test_made_up_filters_write_little_and_push_nothing_out( callable $type, string $display ): void {
        $this->options[ Indexer::OPTION_FACETS ][3]['display'] = $display;
        ( new Resolver( null, Resolver::BROAD, 0.0 ) )->resolve( [ 'color' => [ 'moss' ] ] );
        $before = $this->remembered();
        $this->transients_written = [];
        for ( $i = 1; $i <= 200; $i++ ) {
            ( new Resolver( null, Resolver::BROAD, 0.0 ) )->resolve( [ 'price' => $type( $i ), 'color' => [ 'moss' ] ] );
            $this->next_page();
        }

        self::assertLessThanOrEqual( Resolver::TYPED_PLACES, count( $this->transients_written ), 'Within one minute.' );
        self::assertSame( [], preg_grep( '/_typed_/', $this->transients_written, PREG_GREP_INVERT ) );
        self::assertSame( [], array_diff( $before, $this->remembered() ) );
    }

    /** Page 2 is as quick as for any other filter. */
    public function test_a_shopper_with_a_price_range_can_turn_the_page(): void {
        $this->slow_database();
        ( new Resolver() )->resolve( [ 'price' => [ 'min' => 12.34 ], 'color' => [ 'moss' ] ] );
        $this->next_page();

        self::assertSame( [], $this->counting( static fn() => ( new Resolver() )->resolve( [ 'price' => [ 'min' => 12.34 ], 'color' => [ 'moss' ] ] ) ) );
    }

    public function test_a_place_is_given_away_after_a_minute_or_once_the_index_has_changed(): void {
        $writes = function ( callable $meanwhile ): int {
            for ( $i = 1; $i <= 2; $i++ ) { // The second round is for others than the first.
                $this->transients_written = [];
                for ( $n = 0; $n < 150; $n++ ) {
                    ( new Resolver( null, Resolver::BROAD, 0.0 ) )->resolve( [ 'price' => [ 'min' => $i + $n / 1000 ], 'color' => [ 'moss' ] ] );
                    $this->next_page();
                }
                if ( $i === 1 ) {
                    $meanwhile();
                }
            }
            return count( preg_grep( '/_typed_/', $this->transients_written ) );
        };

        self::assertSame( 0, $writes( static fn() => null ), 'All places were taken moments ago.' );
        self::assertGreaterThan( 0, $writes( function (): void {
            foreach ( preg_grep( '/_typed_/', $this->remembered() ) as $name ) {
                $this->options[ $name ]['since'] -= Resolver::HOLD;
            }
        } ) );
        self::assertGreaterThan( 0, $writes( static fn() => ( new Indexer() )->bump_index_version() ) );
    }

    /** @return array<string, array{0: callable, 1: string}> */
    public static function typed_filters(): array {
        return [
            'price ranges' => [ static fn( int $i ): array => [ 'min' => $i / 10 ], 'range' ],
            'searches'     => [ static fn( int $i ): string => (string) $i, 'search' ],
        ];
    }

    /** They used to push each other out: of 40 filters visited in turn, most were counted and written again each time. */
    public function test_filters_visited_in_turn_leave_each_other_in_place(): void {
        $visit = function (): void {
            foreach ( [ 'boots', 'packs', 'tents', 'socks' ] as $kind ) {
                foreach ( [ 'moss', 'rust', 'sand' ] as $color ) {
                    foreach ( [ [ 's' ], [ 'm' ], [ 'l' ] ] as $size ) {
                        ( new Resolver( null, Resolver::BROAD, 0.0 ) )->resolve( [ 'kind' => [ $kind ], 'color' => [ $color ], 'size' => $size ] );
                        $this->next_page();
                    }
                }
            }
        };
        $visit();

        self::assertLessThan( 12, count( $this->counting( $visit ) ), 'Of 36.' );
    }

    public function test_a_very_long_list_is_not_kept(): void {
        for ( $i = 0; $i < 3000; $i++ ) {
            $this->db->meta( 1, 'color', 'a color with quite a long name, number ' . $i );
        }
        ( new Indexer() )->reindex_object( 1 );
        ( new Resolver( null, Resolver::BROAD, 0.0 ) )->resolve( [] );

        self::assertSame( [], $this->remembered() );
    }

    /**
     * With a persistent object cache, a save inside a transaction says that the
     * index has changed before others can see the change. What is counted just
     * then is wrong, so for the first minute it is kept only as long as the
     * change is old. Every other way of keeping an answer has the same limit.
     */
    public function test_what_is_counted_while_a_save_is_under_way_is_soon_forgotten(): void {
        $longest = function ( int $seconds_ago ): int {
            $this->options[ Resolver::VERSION_OPTION ] = ( time() - $seconds_ago ) * 1000000;
            $this->kept_for                            = [];
            $this->next_page();
            ( new Resolver( null, Resolver::BROAD, 0.0 ) )->resolve( [ 'color' => [ 'moss' ] ] );
            self::assertCount( 1, preg_grep( '/^hof_resolve:resolve:/', array_keys( $this->kept_for ) ) );
            self::assertNotSame( [], preg_grep( '/^' . Resolver::REMEMBERED . '/', array_keys( $this->kept_for ) ) );
            return max( $this->kept_for );
        };
        $this->persistent = true;

        self::assertLessThanOrEqual( 2, $longest( 0 ) );
        self::assertEqualsWithDelta( 20, $longest( 20 ), 2 );
        self::assertSame( 86400, $longest( 61 ), 'No save takes that long.' );
    }

    /** There the version and the rows are in the same database, and others see both at the same moment. */
    public function test_without_a_persistent_object_cache_they_are_kept_right_away(): void {
        $this->options[ Resolver::VERSION_OPTION ] = time() * 1000000;
        ( new Resolver( null, Resolver::BROAD, 0.0 ) )->resolve( [ 'color' => [ 'moss' ] ] );

        self::assertSame( 86400, max( $this->kept_for ) );
    }

    /** All single filters share the numbers of the whole store, and each adds its own. That must not keep the others for longer. */
    public function test_new_numbers_do_not_give_old_ones_a_longer_life(): void {
        $this->persistent                          = true;
        $this->options[ Resolver::VERSION_OPTION ] = ( time() - 30 ) * 1000000;
        ( new Resolver( null, Resolver::BROAD, 0.0 ) )->resolve( [ 'color' => [ 'moss' ] ] );
        $this->next_page();
        $whole = array_values( preg_grep( '/_all_/', $this->remembered() ) );
        self::assertCount( 1, $whole );
        $this->options[ $whole[0] ]['until'] = time() + 5; // 25 seconds later, say.
        ( new Resolver( null, Resolver::BROAD, 0.0 ) )->resolve( [ 'kind' => [ 'boots' ] ] );

        self::assertLessThanOrEqual( 5, $this->kept_for[ substr( $whole[0], strlen( '_transient_' ) ) ] );
        self::assertArrayHasKey( 'color', $this->options[ $whole[0] ]['numbers'][''] );
        self::assertArrayHasKey( 'kind', $this->options[ $whole[0] ]['numbers'][''] );
    }

    /** The version was a small number that only counted up. */
    public function test_a_version_from_before_this_has_no_age_and_is_kept_for_a_day(): void {
        $this->options[ Resolver::VERSION_OPTION ] = 37;
        ( new Resolver( null, Resolver::BROAD, 0.0 ) )->resolve( [ 'color' => [ 'moss' ] ] );

        self::assertSame( 86400, max( $this->kept_for ) );
    }

    // ── what a page lists changes without a save ─────────────────────────

    /**
     * What is filed under the term of the page, and what is hidden, comes from
     * WordPress's own tables. No facet reads these taxonomies here.
     *
     * @param int[] $within
     * @param int[] $without
     */
    #[DataProvider( 'pages_of_other_taxonomies' )]
    public function test_filing_a_product_somewhere_else_counts_anew( string $taxonomy, array $within, array $without ): void {
        $this->slow_database();
        ( new Resolver() )->resolve( [], $within, $without );
        $this->next_page();
        $this->store[7]['terms'] = [ ...array_diff( $this->store[7]['terms'], [ self::HIDDEN ] ), 50, self::HIDDEN ];
        $this->db->file_under( 7, $this->store[7]['terms'] );
        ( new Indexer() )->on_object_terms_changed( 7, [], [ 50 ], $taxonomy );

        self::assertSame( $this->recount( [], $within, $without, null ), $this->readable( ( new Resolver() )->resolve( [], $within, $without )['counts'] ) );
    }

    /** @return array<string, array{0: string, 1: int[], 2: int[]}> */
    public static function pages_of_other_taxonomies(): array {
        return [
            'the page of a brand' => [ 'product_brand', [ 50 ], [] ],
            'what is hidden'      => [ 'product_visibility', [], [ self::HIDDEN ] ],
        ];
    }

    /** A nightly import sets the same brands again. WordPress says so each time. */
    public function test_setting_the_same_terms_again_leaves_the_numbers_alone(): void {
        $before  = $this->options[ Resolver::VERSION_OPTION ];
        $indexer = new Indexer();
        $indexer->on_object_terms_changed( 7, [], [ '51', '50' ], 'product_brand', false, [ 50, 51 ] );
        self::assertSame( $before, $this->options[ Resolver::VERSION_OPTION ] );

        $indexer->on_object_terms_changed( 7, [], [ 50 ], 'product_brand', false, [ 50, 51 ] );
        self::assertNotSame( $before, $before = $this->options[ Resolver::VERSION_OPTION ], 'One was taken off.' );

        $indexer->on_object_terms_changed( 7, [], [], 'product_brand', true, [] );
        self::assertNotSame( $before, $this->options[ Resolver::VERSION_OPTION ], 'When terms are added, WordPress does not say which there were.' );
    }

    public function test_so_does_deleting_a_term_that_no_facet_shows(): void {
        $before  = $this->options[ Resolver::VERSION_OPTION ];
        $indexer = new Indexer();
        $indexer->on_term_deleting();
        $indexer->on_term_deleted( 50, 50, 'product_brand', null, [ 900, '7' ] );

        self::assertNotSame( $before, $this->options[ Resolver::VERSION_OPTION ] );
    }

    /**
     * An editor who tidies up the tags of the blog is no reason to count the shop again.
     *
     * @param array<int|string> $had
     */
    #[DataProvider( 'terms_without_products' )]
    public function test_but_not_deleting_one_that_no_product_had( array $had ): void {
        $before  = $this->options[ Resolver::VERSION_OPTION ];
        $indexer = new Indexer();
        $indexer->on_term_deleting();
        $indexer->on_term_deleted( 60, 60, 'product_brand', null, $had );

        self::assertSame( $before, $this->options[ Resolver::VERSION_OPTION ] );
    }

    /** @return array<string, array{0: array<int|string>}> */
    public static function terms_without_products(): array {
        return [ 'an unused one' => [ [] ], 'one of blog posts' => [ [ '900', '901' ] ], 'one of thousands' => [ range( 1000, 6000 ) ] ];
    }

    /** Or every blog post with a tag would throw away the numbers of the shop. */
    public function test_what_no_page_shows_leaves_the_numbers_alone(): void {
        $this->db->post( 900, 'publish', 'post' );
        $before  = $this->options[ Resolver::VERSION_OPTION ];
        $indexer = new Indexer();
        $indexer->on_object_terms_changed( 900, [], [ 50 ], 'product_brand' );
        $indexer->on_object_terms_changed( 7, [], [ 51 ], 'internal_notes' );

        self::assertSame( $before, $this->options[ Resolver::VERSION_OPTION ] );
    }

    // ── a database that can't, at first ──────────────────────────────────

    /**
     * MySQL 8.0 loses a temporary table that is read twice when the server allows
     * less than 1 MB for one, and the query fails. With more room it works.
     */
    public function test_a_failed_count_is_tried_again_with_more_room(): void {
        $asked = [];
        $this->db->reading  = static function ( string $sql ) use ( &$asked ): void {
            if ( str_contains( $sql, 'numbers AS (' ) ) {
                $asked[] = str_contains( $sql, 'SET_VAR(tmp_table_size' );
            }
        };
        $this->db->failures = [ [ 'SELECT n.', 1146 ] ];
        $counts = ( new Resolver() )->resolve( [ 'color' => [ 'moss' ], 'kind' => [ 'boots' ] ] )['counts'];

        self::assertSame( [ false, true ], $asked );
        self::assertSame( $this->recount( [ 'color' => [ 'moss' ], 'kind' => [ 'boots' ] ], [], [], null ), $this->readable( $counts ) );
        self::assertSame( [], $this->db->logged, 'It worked out, so nobody needs to hear of it.' );
    }

    /** Drop-ins that spread the load over several databases go by the first word: anything else is a write, and all of those go to one. */
    public function test_a_count_begins_like_any_other_read(): void {
        $asked = $this->counting( static fn() => ( new Resolver() )->resolve( [ 'color' => [ 'moss' ], 'kind' => [ 'boots' ] ] ) );

        self::assertNotSame( [], $asked );
        self::assertSame( $asked, array_values( preg_grep( '/^SELECT /', $asked ) ) );
    }

    public function test_what_a_failed_query_said_is_not_remembered(): void {
        $this->slow_database();
        $this->db->failures = [ [ 'SELECT n.', 1317 ], [ 'SELECT /*+', 1317 ] ];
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
            if ( str_contains( $sql, 'numbers AS (' ) ) {
                usleep( $ms * 1000 );
            }
        };
    }

    /** @return string[] The queries that count. */
    private function counting( callable $work ): array {
        $asked  = [];
        $before = $this->db->reading;
        $this->db->reading = static function ( string $sql ) use ( &$asked ): void {
            if ( str_contains( $sql, 'numbers AS (' ) ) {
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
