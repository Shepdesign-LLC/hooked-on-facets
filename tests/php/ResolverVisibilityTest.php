<?php
/**
 * @package HookedOnFacets\Tests
 */

declare(strict_types=1);

namespace HookedOnFacets\Tests;

use Brain\Monkey;
use HookedOnFacets\Filter\Resolver;
use HookedOnFacets\Indexer;
use HookedOnFacets\Tests\Support\IndexDatabase;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * WooCommerce marks a product that only shows up in search results, or only in
 * the shop, with a term. A page that leaves such products out must not count
 * them either, or an option promises more than its page lists.
 */
final class ResolverVisibilityTest extends TestCase {
    use IndexDatabase;

    private const OUTDOOR      = 1;
    private const SEARCH_ONLY  = 91; // The term exclude-from-catalog.
    private const SHOP_ONLY    = 92; // The term exclude-from-search.
    private const NOBODY_HAS   = 93;

    protected function setUp(): void {
        parent::setUp();
        Monkey\setUp();
        $this->boot_index_database();
        $this->options[ Indexer::OPTION_FACETS ] = [
            [ 'name' => 'color', 'kind' => 'meta', 'source' => 'color', 'display' => 'checkbox' ],
            [ 'name' => 'size', 'kind' => 'meta', 'source' => 'size', 'display' => 'checkbox' ],
            [ 'name' => 'price', 'kind' => 'meta', 'source' => '_price', 'display' => 'range' ],
        ];
        // Product: color, size, price, terms.
        foreach ( [
            1 => [ 'red', 'l', 10, [ self::OUTDOOR ] ],
            2 => [ 'red', 's', 20, [ self::OUTDOOR ] ],
            3 => [ 'red', 'l', 90, [ self::OUTDOOR, self::SEARCH_ONLY ] ],
            4 => [ 'blue', 'l', 5, [ self::SHOP_ONLY ] ],
            5 => [ 'blue', 'l', 30, [] ],
        ] as $id => [ $color, $size, $price, $terms ] ) {
            $this->db->post( $id );
            $this->db->meta( $id, 'color', $color );
            $this->db->meta( $id, 'size', $size );
            $this->db->meta( $id, '_price', (string) $price );
            $this->db->file_under( $id, $terms );
        }
        ( new Indexer() )->reindex_all();
    }

    protected function tearDown(): void {
        unset( $GLOBALS['wpdb'] );
        Monkey\tearDown();
        parent::tearDown();
    }

    /** The answer as "red 2, blue 2; l 3, s 1; 5 to 30". */
    private function counts( array $filters, array $within = [], array $without = [] ): string {
        $counts  = ( new Resolver() )->resolve( $filters, $within, $without )['counts'];
        $buckets = static function ( string $facet ) use ( $counts ): string {
            $of = array_column( $counts[ $facet ]['buckets'], 'count', 'value' );
            ksort( $of );
            return implode( ', ', array_map( static fn( $value, $n ) => "$value $n", array_keys( $of ), $of ) );
        };
        return "{$buckets( 'color' )}; {$buckets( 'size' )}; {$counts['price']['min']} to {$counts['price']['max']}";
    }

    /** @param array<int, int> $within */
    #[DataProvider( 'pages' )]
    public function test_a_page_counts_only_what_it_lists( array $filters, array $within, string $shop, string $search ): void {
        self::assertSame( $shop, $this->counts( $filters, $within, [ self::SEARCH_ONLY ] ), 'The shop.' );
        self::assertSame( $search, $this->counts( $filters, $within, [ self::SHOP_ONLY ] ), 'A search.' );
    }

    /** @return array<string, array{0: array<string, mixed>, 1: int[], 2: string, 3: string}> */
    public static function pages(): array {
        return [
            'no filter'      => [ [], [], 'blue 2, red 2; l 3, s 1; 5 to 30', 'blue 1, red 3; l 3, s 1; 10 to 90' ],
            'a filter'       => [ [ 'size' => [ 'l' ] ], [], 'blue 2, red 1; l 3, s 1; 5 to 30', 'blue 1, red 2; l 3, s 1; 10 to 90' ],
            'a category'     => [ [], [ self::OUTDOOR ], 'red 2; l 1, s 1; 10 to 20', 'red 3; l 2, s 1; 10 to 90' ],
            'a filter there' => [ [ 'size' => [ 'l' ] ], [ self::OUTDOOR ], 'red 1; l 1, s 1; 10 to 10', 'red 2; l 2, s 1; 10 to 90' ],
        ];
    }

    public function test_the_matches_stay_the_same_because_the_list_has_its_own_say(): void {
        $with = ( new Resolver() )->resolve( [ 'color' => [ 'red' ] ], [], [ self::SEARCH_ONLY ] );

        self::assertSame( [ 1, 2, 3 ], $with['ids'] );
    }

    public function test_each_page_remembers_its_own_counts(): void {
        $everything = 'blue 2, red 3; l 4, s 1; 5 to 90';
        self::assertSame( $everything, $this->counts( [] ) );

        self::assertNotSame( $everything, $this->counts( [], [], [ self::SEARCH_ONLY ] ) );
        self::assertSame( 'red 1; l 1; 90 to 90', $this->counts( [], [ self::SEARCH_ONLY ] ), 'Within a term is not without it.' );
        self::assertSame( $everything, $this->counts( [] ) );
    }

    public function test_an_address_cannot_pose_as_another_page(): void {
        $crafted = [ '_within' => [ 'x' ], '_without' => [ 'x' ] ]; // Unknown facets, so they filter nothing.
        self::assertSame( 'red 3; l 2, s 1; 10 to 90', $this->counts( $crafted, [ self::OUTDOOR ] ) );

        self::assertSame( 'blue 2, red 3; l 4, s 1; 5 to 90', $this->counts( $crafted ), 'Not the counts of the category.' );
    }

    public function test_a_term_nobody_has_changes_nothing(): void {
        self::assertSame( 'blue 2, red 3; l 4, s 1; 5 to 90', $this->counts( [], [], [ self::NOBODY_HAS ] ) );
    }
}
