<?php
/**
 * @package HookedOnFacets\Tests
 */

declare(strict_types=1);

namespace HookedOnFacets\Tests;

use Brain\Monkey;
use Brain\Monkey\Functions;
use HookedOnFacets\Indexer;
use HookedOnFacets\Telemetry\Recorder;
use HookedOnFacets\Tests\Support\SqliteWpdb;
use PHPUnit\Framework\TestCase;

/**
 * Covers the filter-usage analytics the Recorder buffers and surfaces:
 * per-facet/value usage, zero-result combos, and resolver percentiles.
 * get_option/update_option are backed by an in-memory store, so flush() →
 * snapshot() round-trips without a database. Only the names of values come
 * from one: the index.
 */
final class RecorderTest extends TestCase {

    /** @var array<string, mixed> */
    private array $store;

    protected function setUp(): void {
        parent::setUp();
        Monkey\setUp();
        $GLOBALS['wpdb'] = new SqliteWpdb();
        $this->store = [
            Indexer::OPTION_FACETS => array_map( static fn( $name ) => [ 'name' => $name ], [ 'brand', 'color', 'size', 'price' ] ),
        ];

        Functions\when( 'get_option' )->alias( fn( $name, $default = false ) => $this->store[ $name ] ?? $default );
        Functions\when( 'update_option' )->alias( function ( $name, $value ) {
            $this->store[ $name ] = $value;
            return true;
        } );
        Functions\when( 'delete_option' )->alias( function ( $name ) {
            unset( $this->store[ $name ] );
            return true;
        } );
    }

    protected function tearDown(): void {
        Monkey\tearDown();
        parent::tearDown();
    }

    public function test_facet_and_value_usage_accumulates(): void {
        $rec = new Recorder();
        $rec->record_filter_usage( [ 'brand' => [ 'acme', 'brio' ] ], 5 );
        $rec->record_filter_usage( [ 'brand' => [ 'acme' ], 'color' => [ 'red' ] ], 3 );
        $rec->flush();

        $facets = ( new Recorder() )->snapshot()['facets'];

        $usage = [];
        foreach ( $facets['usage'] as $row ) {
            $usage[ $row['facet'] ] = $row['count'];
        }
        self::assertSame( 2, $usage['brand'], 'brand applied in both events' );
        self::assertSame( 1, $usage['color'] );

        // brand=acme counted twice, brio + red once each.
        $brandValues = [];
        foreach ( $facets['top_values']['brand'] as $row ) {
            $brandValues[ $row['value'] ] = $row['count'];
        }
        self::assertSame( 2, $brandValues['acme'] );
        self::assertSame( 1, $brandValues['brio'] );
        // total = sum of facet usage: brand(2) + color(1) = 3.
        self::assertSame( 3, $facets['total'], 'total facet applications across events' );
    }

    public function test_reserved_keys_and_empty_states_are_ignored(): void {
        $rec = new Recorder();
        $rec->record_filter_usage( [ '_visual_ids' => [ 1, 2 ], '_bin_ids' => [ 3 ] ], 10 );
        $rec->record_filter_usage( [], 0 );
        $rec->flush();

        // Nothing real was recorded → flush wrote no facet usage.
        self::assertSame( [], ( new Recorder() )->snapshot()['facets']['usage'] );
    }

    /** The facet names come from the URL, so anyone can make them up. */
    public function test_names_that_are_not_facets_are_never_stored(): void {
        $rec = new Recorder();
        $rec->record_filter_usage( [ 'brand' => [ 'acme' ], 'made-up' => [ 'x' ] ], 0 );
        $rec->record_filter_usage( array_fill_keys( range( 1, 4000 ), [ 'x' ] ), 0 );
        $rec->flush();

        $facets = ( new Recorder() )->snapshot()['facets'];

        self::assertSame( [ 'brand' ], array_column( $facets['usage'], 'facet' ) );
        self::assertSame( [ 'brand' ], array_keys( $facets['top_values'] ) );
        self::assertSame( [ 'brand=acme' ], array_column( $facets['zero_results'], 'signature' ) );
    }

    public function test_a_store_that_was_flooded_already_shrinks_on_the_next_write(): void {
        $junk = array_map( static fn( $i ) => "junk-$i", range( 1, 500 ) );
        $this->store[ Recorder::OPTION ] = [ 'facets' => [
            'usage'        => [ 'brand' => 3 ] + array_fill_keys( $junk, 1 ),
            'values'       => [ 'brand' => [ 'acme' => 3 ] ] + array_fill_keys( $junk, [ 'x' => 1 ] ),
            'zero_results' => [],
        ] ];
        $rec = new Recorder();
        $rec->record_resolver_ms( 1.0 );
        $rec->flush();

        self::assertSame( [ 'brand' => 3 ], $this->store[ Recorder::OPTION ]['facets']['usage'] );
        self::assertSame( [ 'brand' => [ 'acme' => 3 ] ], $this->store[ Recorder::OPTION ]['facets']['values'] );
    }

    public function test_zero_result_combos_are_captured_and_ranked(): void {
        $rec = new Recorder();
        // Same combo twice (order-independent), plus a different one once.
        $rec->record_filter_usage( [ 'brand' => [ 'acme' ], 'color' => [ 'red' ] ], 0 );
        $rec->record_filter_usage( [ 'color' => [ 'red' ], 'brand' => [ 'acme' ] ], 0 );
        $rec->record_filter_usage( [ 'size' => [ 'xl' ] ], 0 );
        // A non-zero result must NOT land in zero_results.
        $rec->record_filter_usage( [ 'brand' => [ 'brio' ] ], 7 );
        $rec->flush();

        $zero = ( new Recorder() )->snapshot()['facets']['zero_results'];

        self::assertCount( 2, $zero, 'two distinct zero-result signatures' );
        self::assertSame( 'brand=acme&color=red', $zero[0]['signature'], 'order-independent signature, ranked by count' );
        self::assertSame( 2, $zero[0]['count'] );
    }

    /** The Dashboard shows them to the owner, who knows the names in the shop and not the slugs. */
    /** A post type that was off for an hour left every filter used in it on the list. */
    public function test_a_combination_that_finds_something_again_leaves_the_list(): void {
        foreach ( [ [ 'red', 0 ], [ 'blue', 0 ], [ 'red', 4 ] ] as [ $color, $found ] ) {
            $rec = new Recorder();
            $rec->record_filter_usage( [ 'color' => [ $color ] ], $found );
            $rec->flush();
        }

        $facets = ( new Recorder() )->snapshot()['facets'];

        self::assertSame( [ 'color=blue' ], array_column( $facets['zero_results'], 'signature' ) );
        self::assertSame( 3, $facets['total'], 'What was used still counts.' );
    }

    public function test_a_combination_that_found_nothing_has_the_names_shoppers_see(): void {
        Functions\when( 'wp_date' )->alias( static fn( $format, $time ) => gmdate( $format, $time ) );
        $empty = [ 'slug hats-gloves product_cat' => (object) [ 'name' => 'Hats &amp; Gloves' ] ];
        Functions\when( 'get_term_by' )->alias( static fn( ...$args ) => $empty[ implode( ' ', $args ) ] ?? false );
        $this->store['date_format'] = 'j M Y';
        $this->store[ Indexer::OPTION_FACETS ] = [
            [ 'name' => 'brand', 'label' => 'Brand', 'kind' => 'taxonomy', 'source' => 'pa_brand', 'display' => 'checkbox' ],
            [ 'name' => 'category', 'label' => 'Category', 'kind' => 'taxonomy', 'source' => 'product_cat', 'display' => 'hierarchy' ],
            [ 'name' => 'price', 'label' => 'Price', 'display' => 'range' ],
            [ 'name' => 'added', 'label' => 'Added', 'display' => 'date_range' ],
            [ 'name' => 'in_stock', 'label' => 'Stock', 'display' => 'toggle', 'settings' => [ 'on_label' => 'In stock only' ] ],
            [ 'name' => 'q', 'label' => 'Search', 'display' => 'search' ],
            [ 'name' => '2026', 'label' => 'Season', 'display' => 'radio' ],
            [ 'label' => 'Never finished' ],
        ];
        foreach ( [ [ 'brand', 'alder', 'Alder' ], [ 'brand', 'orin', 'Orin' ], [ 'category', 'packs', 'Packs &amp; Bags' ], [ 'in_stock', 'instock', 'In stock' ] ] as $row ) {
            $GLOBALS['wpdb']->query( "INSERT INTO wp_hof_index (object_id, facet_name, facet_value, facet_display) VALUES (1, '" . implode( "', '", $row ) . "')" );
        }
        $filters = function ( array $state ): array {
            $rec = new Recorder();
            $rec->reset();
            $rec->record_filter_usage( $state, 0 );
            $rec->flush();
            return array_column( ( new Recorder() )->snapshot()['facets']['zero_results'][0]['filters'], 'values', 'facet' );
        };

        self::assertSame( [ 'brand' => [ 'Alder', 'Orin' ], 'category' => [ 'Packs & Bags' ] ], $filters( [ 'category' => [ 'packs' ], 'brand' => [ 'orin', 'alder' ] ] ) );
        self::assertSame( [ 'category' => [ 'Hats & Gloves' ] ], $filters( [ 'category' => 'hats-gloves' ] ), 'a category without products' );
        self::assertSame( [ 'brand' => [ 'long-gone' ] ], $filters( [ 'brand' => [ 'long-gone' ] ] ), 'a brand that was deleted' );
        self::assertSame( [ 'in_stock' => [] ], $filters( [ 'in_stock' => 'instock' ] ), 'a switch is only on' );
        self::assertSame( [ 'price' => [ '10–50' ] ], $filters( [ 'price' => [ 'min' => '10', 'max' => '50' ] ] ) );
        self::assertSame( [ 'price' => [ '≤50' ] ], $filters( [ 'price' => [ 'max' => '50' ] ] ) );
        self::assertSame( [ 'price' => [ '≥10' ] ], $filters( [ 'price' => [ 'min' => '10' ] ] ) );
        self::assertSame( [ 'price' => [ '-20–-5' ] ], $filters( [ 'price' => [ 'min' => '-20', 'max' => '-5' ] ] ) );
        self::assertSame( [ 'price' => [ '≤-5' ] ], $filters( [ 'price' => [ 'max' => '-5' ] ] ) );
        self::assertSame( [ 'added' => [ '≥1 Jan 2026' ] ], $filters( [ 'added' => [ 'min' => '1767225600' ] ] ) );
        self::assertSame( [ 'q' => [ 'salt & pepper, large' ] ], $filters( [ 'q' => 'salt & pepper, large' ] ) );
        self::assertSame( [ 2026 => [ 'summer' ] ], $filters( [ '2026' => 'summer', '0' => 'x' ] ), 'a facet named after a year' );
    }

    public function test_a_name_in_many_combinations_is_looked_up_once(): void {
        $this->store[ Indexer::OPTION_FACETS ] = [
            [ 'name' => 'category', 'kind' => 'taxonomy', 'source' => 'product_cat', 'display' => 'checkbox' ],
            [ 'name' => 'color', 'display' => 'checkbox' ],
        ];
        Functions\expect( 'get_term_by' )->once()->andReturn( (object) [ 'name' => 'Hats' ] );
        $rec = new Recorder();
        foreach ( [ 'blue', 'green', 'red' ] as $color ) {
            $rec->record_filter_usage( [ 'category' => 'hats', 'color' => $color ], 0 );
        }
        $rec->flush();

        $zero = ( new Recorder() )->snapshot()['facets']['zero_results'];

        self::assertSame( [ [ 'Hats' ], [ 'Hats' ], [ 'Hats' ] ], array_column( array_column( array_column( $zero, 'filters' ), 0 ), 'values' ) );
    }

    /** At once, not when the next shopper filters, and also when it stands in more rows than the screen gets. */
    public function test_facets_that_are_gone_leave_no_trace(): void {
        $rec = new Recorder();
        foreach ( range( 1, 25 ) as $n ) {
            foreach ( [ 1, 2 ] as $time ) {
                $rec->record_filter_usage( [ 'brand' => [ "b$n" ], 'size' => [ 's' ] ], 0 );
                $rec->flush();
            }
        }
        $rec->record_filter_usage( [ 'color' => [ 'red' ] ], 0 );
        $rec->flush();
        $this->store[ Indexer::OPTION_FACETS ] = [ [ 'name' => 'color' ], [ 'name' => 'size' ] ];

        $facets = ( new Recorder() )->snapshot()['facets'];

        self::assertSame( [ 'size' => 50, 'color' => 1 ], array_column( $facets['usage'], 'count', 'facet' ) );
        self::assertSame( [ 'size', 'color' ], array_keys( $facets['top_values'] ) );
        self::assertSame( [ 'color=red' ], array_column( $facets['zero_results'], 'signature' ) );
        self::assertSame( 51, $facets['total'] );
    }

    public function test_one_choice_counts_once_however_many_lists_the_page_has(): void {
        $rec = new Recorder();
        $rec->record_filter_usage( [ 'brand' => [ 'acme' ] ], 4 );
        $rec->record_filter_usage( [ 'brand' => [ 'acme' ], '_bin_ids' => [ 1 ] ], 0 );
        $rec->flush();

        $facets = ( new Recorder() )->snapshot()['facets'];
        self::assertSame( 1, $facets['usage'][0]['count'] );
        self::assertSame( [], $facets['zero_results'], 'The first list speaks for the page.' );
    }

    public function test_range_values_count_facet_usage_but_no_discrete_value(): void {
        $rec = new Recorder();
        $rec->record_filter_usage( [ 'price' => [ 'min' => '10', 'max' => '50' ] ], 4 );
        $rec->flush();

        $facets = ( new Recorder() )->snapshot()['facets'];

        self::assertSame( 'price', $facets['usage'][0]['facet'] );
        self::assertSame( 1, $facets['usage'][0]['count'] );
        // A range has no discrete value bucket.
        self::assertArrayNotHasKey( 'price', $facets['top_values'] );
    }

    public function test_resolver_percentiles_present(): void {
        $rec = new Recorder();
        foreach ( range( 1, 100 ) as $ms ) {
            $rec->record_resolver_ms( (float) $ms );
        }
        $rec->flush();

        $resolver = ( new Recorder() )->snapshot()['resolver'];

        self::assertNotNull( $resolver['p50_ms'] );
        self::assertNotNull( $resolver['p95_ms'] );
        self::assertNotNull( $resolver['p99_ms'] );
        // Monotonic: p50 <= p95 <= p99.
        self::assertLessThanOrEqual( $resolver['p95_ms'], $resolver['p50_ms'] );
        self::assertLessThanOrEqual( $resolver['p99_ms'], $resolver['p95_ms'] );
    }

    public function test_reset_clears_everything(): void {
        $rec = new Recorder();
        $rec->record_filter_usage( [ 'brand' => [ 'acme' ] ], 0 );
        $rec->flush();
        $rec->reset();

        $facets = ( new Recorder() )->snapshot()['facets'];
        self::assertSame( [], $facets['usage'] );
        self::assertSame( [], $facets['zero_results'] );
    }
}
