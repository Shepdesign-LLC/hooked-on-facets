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
 * What stands next to the options is a promise: this many are left when you
 * pick this one, and something lies between these two ends.
 */
final class ResolverCountsTest extends TestCase {
    use IndexDatabase;

    private const BOOTS   = 1;
    private const PACKS   = 2;
    private const APPAREL = 3;

    protected function setUp(): void {
        parent::setUp();
        Monkey\setUp();
        $this->boot_index_database();
        $this->options[ Indexer::OPTION_FACETS ] = [
            [ 'name' => 'kind', 'kind' => 'taxonomy', 'source' => 'product_cat', 'display' => 'checkbox' ],
            [ 'name' => 'color', 'kind' => 'meta', 'source' => 'color', 'display' => 'checkbox' ],
            [ 'name' => 'added', 'kind' => 'meta', 'source' => 'added', 'display' => 'date_range' ],
        ];
        $this->db->term( self::BOOTS, 'boots', 'product_cat' );
        $this->db->term( self::PACKS, 'packs', 'product_cat' );
        $this->db->term( self::APPAREL, 'apparel', 'product_cat' );
        // Product: kinds, color, day.
        foreach ( [
            1 => [ [ self::BOOTS ], 'moss', '20260102' ],
            2 => [ [ self::BOOTS ], 'rust', '20260528' ],
            3 => [ [ self::BOOTS, self::PACKS ], 'rust', '20251224' ],
            4 => [ [ self::PACKS ], 'moss', '20260301' ],
            5 => [ [ self::APPAREL ], 'moss', '' ],
        ] as $id => [ $kinds, $color, $day ] ) {
            $this->db->post( $id );
            $this->db->file_under( $id, $kinds );
            $this->db->meta( $id, 'color', $color );
            $this->db->meta( $id, 'added', $day );
        }
        ( new Indexer() )->reindex_all();
    }

    protected function tearDown(): void {
        unset( $GLOBALS['wpdb'] );
        Monkey\tearDown();
        parent::tearDown();
    }

    /** @return array<string, int> The numbers next to a facet's options. */
    private function numbers( string $facet, array $filters ): array {
        $numbers = array_column( ( new Resolver() )->resolve( $filters )['counts'][ $facet ]['buckets'], 'count', 'value' );
        ksort( $numbers );
        return $numbers;
    }

    // ── match any, match all ─────────────────────────────────────────────

    public function test_with_match_any_an_option_adds_its_own(): void {
        self::assertSame( [ 'apparel' => 1, 'boots' => 3, 'packs' => 2 ], $this->numbers( 'kind', [ 'kind' => [ 'boots' ] ] ) );
    }

    /** @param array<string, mixed> $as */
    #[DataProvider( 'facets_that_match_all' )]
    public function test_with_match_all_a_number_says_what_is_left_when_it_is_added_too( array $as ): void {
        $this->options[ Indexer::OPTION_FACETS ][0] = $as + $this->options[ Indexer::OPTION_FACETS ][0];

        self::assertSame( [ 'apparel' => 1, 'boots' => 3, 'packs' => 2 ], $this->numbers( 'kind', [] ) );
        self::assertSame( [ 'apparel' => 0, 'boots' => 3, 'packs' => 1 ], $this->numbers( 'kind', [ 'kind' => [ 'boots' ] ] ), 'One pair of boots is a pack as well, and none is apparel.' );
        self::assertSame( [ 'apparel' => 0, 'boots' => 1, 'packs' => 1 ], $this->numbers( 'kind', [ 'kind' => [ 'boots', 'packs' ] ] ) );
        self::assertSame( [ 'apparel' => 0, 'boots' => 1, 'packs' => 0 ], $this->numbers( 'kind', [ 'kind' => [ 'boots' ], 'color' => [ 'moss' ] ] ) );
        self::assertSame( [ 'moss' => 1, 'rust' => 2 ], $this->numbers( 'color', [ 'kind' => [ 'boots' ], 'color' => [ 'moss' ] ] ), 'Color still matches any.' );
    }

    /** @param array<string, mixed> $as */
    #[DataProvider( 'facets_that_match_all' )]
    public function test_when_nothing_is_left_every_option_stays_and_says_so( array $as ): void {
        $this->options[ Indexer::OPTION_FACETS ][0] = $as + $this->options[ Indexer::OPTION_FACETS ][0];

        self::assertSame( [ 'apparel' => 0, 'boots' => 0, 'packs' => 0 ], $this->numbers( 'kind', [ 'kind' => [ 'boots', 'apparel' ] ] ) );
    }

    public function test_buttons_that_hide_options_without_matches_go_on_doing_so(): void {
        $this->options[ Indexer::OPTION_FACETS ][0]['settings'] = [ 'match' => 'all', 'style' => 'buttons', 'show_empty' => false ];

        self::assertSame( [ 'boots' => 3, 'packs' => 1 ], $this->numbers( 'kind', [ 'kind' => [ 'boots' ] ] ) );
        self::assertSame( [ 'apparel' => 0, 'boots' => 0 ], $this->numbers( 'kind', [ 'kind' => [ 'boots', 'apparel' ] ] ), 'What is picked can be taken back.' );
    }

    public function test_options_with_matches_come_first(): void {
        $this->options[ Indexer::OPTION_FACETS ][0]['settings'] = [ 'match' => 'all' ];
        $buckets = ( new Resolver() )->resolve( [ 'kind' => [ 'apparel' ] ] )['counts']['kind']['buckets'];

        self::assertSame( [ [ 'Apparel', 1 ], [ 'Boots', 0 ], [ 'Packs', 0 ] ], array_map( static fn( array $b ): array => [ $b['display'], $b['count'] ], $buckets ) );
    }

    /** @return array<string, array{0: array<string, mixed>}> */
    public static function facets_that_match_all(): array {
        return [
            'set to all'              => [ [ 'settings' => [ 'match' => 'all' ] ] ],
            'a type that always does' => [ [ 'display' => 'matrix' ] ],
        ];
    }

    // ── within what a search found ───────────────────────────────────────

    public function test_on_a_search_the_numbers_are_within_what_it_found(): void {
        $numbers = static function ( array $filters, ?array $found ): array {
            $counts = ( new Resolver() )->resolve( $filters, [], [], $found )['counts'];
            return array_map( static fn( string $facet ): array => array_column( $counts[ $facet ]['buckets'], 'count', 'value' ), [ 'kind', 'color' ] );
        };

        self::assertSame( [ [ 'boots' => 2, 'packs' => 2 ], [ 'rust' => 2, 'moss' => 1 ] ], $numbers( [], [ 2, 3, 4 ] ) );
        self::assertSame( [ [ 'packs' => 1 ], [ 'rust' => 2, 'moss' => 1 ] ], $numbers( [ 'color' => [ 'moss' ] ], [ 2, 3, 4 ] ), 'Each facet still counts with the others.' );
        self::assertSame( [ [], [] ], $numbers( [], [] ), 'It found nothing.' );
        self::assertSame( [ [ 'boots' => 3, 'packs' => 2, 'apparel' => 1 ], [ 'moss' => 3, 'rust' => 2 ] ], $numbers( [], null ), 'No search, so everything.' );
    }

    public function test_the_matches_stay_the_same_because_the_list_does_the_searching(): void {
        self::assertSame( [ 1, 4, 5 ], ( new Resolver() )->resolve( [ 'color' => [ 'moss' ] ], [], [], [ 2, 3, 4 ] )['ids'] );
    }

    // ── the two ends of a range ──────────────────────────────────────────

    public function test_a_date_facet_knows_its_first_and_its_last_date(): void {
        $dates = static fn( array $filters ): array => array_map(
            static fn( $end ) => is_float( $end ) ? gmdate( 'Y-m-d', (int) $end ) : $end,
            ( new Resolver() )->resolve( $filters )['counts']['added']
        );

        self::assertSame( [ 'type' => 'range', 'min' => '2025-12-24', 'max' => '2026-05-28' ], $dates( [] ) );
        self::assertSame( [ 'type' => 'range', 'min' => '2026-01-02', 'max' => '2026-03-01' ], $dates( [ 'color' => [ 'moss' ] ] ) );
        self::assertSame( [ 'type' => 'range', 'min' => null, 'max' => null ], $dates( [ 'kind' => [ 'apparel' ] ] ), 'No product with a date.' );
    }
}
