<?php
/**
 * @package HookedOnFacets\Tests
 */

declare(strict_types=1);

namespace HookedOnFacets\Tests;

use Brain\Monkey;
use Brain\Monkey\Functions;
use HookedOnFacets\Api\FacetPreview;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * The preview builds the rows a facet would index and then answers three
 * questions over them: which values exist (with counts), which objects survive
 * a selection, and what the numeric bounds are. All pure, so no WordPress,
 * except for its list of accents.
 */
final class FacetPreviewTest extends TestCase {

    protected function setUp(): void {
        parent::setUp();
        Monkey\setUp();
        // As WordPress does: on a German site, an umlaut becomes two letters unless another locale is asked for.
        Functions\when( 'remove_accents' )->alias( static fn( $text, $locale = '' ) => strtr( $text, ( $locale === '' ? [ 'ü' => 'ue', 'Ü' => 'Ue' ] : [] ) + [ 'É' => 'E', 'é' => 'e', 'ü' => 'u', 'Ü' => 'U' ] ) );
    }

    protected function tearDown(): void {
        Monkey\tearDown();
        parent::tearDown();
    }

    /** @return array<string, mixed> */
    private function row( int $object, string $value, string $label = '', ?float $numeric = null, ?int $term = null, ?int $parent = null ): array {
        return [
            'object_id'     => $object,
            'facet_value'   => $value,
            'facet_display' => $label !== '' ? $label : ucfirst( $value ),
            'facet_numeric' => $numeric,
            'term_id'       => $term,
            'parent_id'     => $parent,
            'depth'         => $parent ? 1 : 0,
        ];
    }

    // ── aggregate ────────────────────────────────────────────────────────

    public function test_aggregate_counts_distinct_objects_per_value(): void {
        $out = FacetPreview::aggregate( [
            $this->row( 1, 'alder' ), $this->row( 2, 'alder' ), $this->row( 3, 'kestrel' ),
            $this->row( 2, 'alder' ), // duplicate row for one object must not double count
        ] );

        self::assertSame( [ 'alder', 2 ], [ $out[0]['value'], $out[0]['count'] ] );
        self::assertSame( [ 'kestrel', 1 ], [ $out[1]['value'], $out[1]['count'] ] );
    }

    public function test_aggregate_orders_by_count_then_label(): void {
        $out = FacetPreview::aggregate( [
            $this->row( 1, 'b' ), $this->row( 2, 'a' ), $this->row( 3, 'c' ), $this->row( 4, 'c' ),
        ] );

        self::assertSame( [ 'c', 'a', 'b' ], array_column( $out, 'value' ) );
    }

    // ── numeric bounds ───────────────────────────────────────────────────

    public function test_numeric_bounds_ignore_rows_without_a_numeric(): void {
        $out = FacetPreview::numeric_bounds( [
            $this->row( 1, '19', '19', 19.0 ), $this->row( 2, '349', '349', 349.0 ), $this->row( 3, 'x' ),
        ] );

        self::assertSame( [ 'min' => 19.0, 'max' => 349.0 ], $out );
    }

    public function test_numeric_bounds_are_null_when_nothing_is_numeric(): void {
        self::assertSame( [ 'min' => null, 'max' => null ], FacetPreview::numeric_bounds( [ $this->row( 1, 'a' ) ] ) );
    }

    // ── selection ────────────────────────────────────────────────────────

    public function test_normalize_selection_cleans_input(): void {
        $sel = FacetPreview::normalize_selection( [
            'values' => [ 'a', '', [ 'nested' ], 'a', 'b' ],
            'match'  => 'bogus',
            'min'    => '10',
            'max'    => 'nope',
            'q'      => '  ridge ',
        ] );

        self::assertSame( [ 'a', 'b' ], $sel['values'] );
        self::assertSame( 'any', $sel['match'] );
        self::assertSame( 10.0, $sel['min'] );
        self::assertNull( $sel['max'] );
        self::assertSame( 'ridge', $sel['q'] );
    }

    private function sel( array $over = [] ): array {
        return FacetPreview::normalize_selection( $over );
    }

    public function test_empty_selection_keeps_every_object(): void {
        $rows = [ $this->row( 1, 'a' ), $this->row( 2, 'b' ) ];

        self::assertSame( [ 1, 2, 3 ], FacetPreview::match_ids( $rows, [ 1, 2, 3 ], 'checkbox', $this->sel() ) );
    }

    public function test_any_matches_objects_with_at_least_one_picked_value(): void {
        $rows = [ $this->row( 1, 'a' ), $this->row( 2, 'b' ), $this->row( 3, 'c' ) ];
        $out  = FacetPreview::match_ids( $rows, [ 1, 2, 3, 4 ], 'checkbox', $this->sel( [ 'values' => [ 'a', 'b' ] ] ) );

        self::assertSame( [ 1, 2 ], $out, 'Object 4 has no rows and never matches a pick.' );
    }

    public function test_all_requires_every_picked_value(): void {
        $rows = [
            $this->row( 1, 'a' ), $this->row( 1, 'b' ),
            $this->row( 2, 'a' ),
        ];
        $out = FacetPreview::match_ids( $rows, [ 1, 2 ], 'checkbox', $this->sel( [ 'values' => [ 'a', 'b' ], 'match' => 'all' ] ) );

        self::assertSame( [ 1 ], $out );
    }

    public function test_with_all_a_number_says_what_is_left_when_it_is_added_too(): void {
        $rows    = [ $this->row( 1, 'moss' ), $this->row( 2, 'moss' ), $this->row( 2, 'rust' ), $this->row( 3, 'hook' ) ];
        $numbers = fn( string $match ): array => array_column(
            FacetPreview::left_with_all( FacetPreview::aggregate( $rows ), $rows, [ 1, 2 ], 'checkbox', $this->sel( [ 'values' => [ 'moss' ], 'match' => $match ] ) ),
            'count',
            'value'
        );

        self::assertSame( [ 'moss' => 2, 'hook' => 0, 'rust' => 1 ], $numbers( 'all' ) );
        self::assertSame( [ 'moss' => 2, 'hook' => 1, 'rust' => 1 ], $numbers( 'any' ) );
    }

    public function test_match_all_only_counts_for_a_type_that_offers_it(): void {
        $rows = [ $this->row( 1, 'a' ), $this->row( 1, 'b' ), $this->row( 2, 'a' ) ];
        $both = $this->sel( [ 'values' => [ 'a', 'b' ], 'match' => 'all' ] );

        self::assertSame( [ 1 ], FacetPreview::match_ids( $rows, [ 1, 2 ], 'swatch', $both ) );
        self::assertSame( [ 1, 2 ], FacetPreview::match_ids( $rows, [ 1, 2 ], 'hierarchy', $both ), 'The store ignores it as well.' );
    }

    public function test_range_filters_on_the_numeric(): void {
        $rows = [ $this->row( 1, '19', '19', 19.0 ), $this->row( 2, '189', '189', 189.0 ), $this->row( 3, '349', '349', 349.0 ) ];
        $out  = FacetPreview::match_ids( $rows, [ 1, 2, 3 ], 'range', $this->sel( [ 'max' => 200 ] ) );

        self::assertSame( [ 1, 2 ], $out );
        self::assertSame( [ 2, 3 ], FacetPreview::match_ids( $rows, [ 1, 2, 3 ], 'range', $this->sel( [ 'min' => 100 ] ) ) );
    }

    public function test_search_matches_the_indexed_text_case_insensitively(): void {
        $rows = [ $this->row( 1, 'Summit shell', 'Summit shell' ), $this->row( 2, 'Trail runner', 'Trail runner' ) ];
        $out  = FacetPreview::match_ids( $rows, [ 1, 2 ], 'search', $this->sel( [ 'q' => 'SHELL' ] ) );

        self::assertSame( [ 1 ], $out );
    }

    #[DataProvider( 'searches' )]
    public function test_search_finds_what_the_database_would( string $title, string $q ): void {
        $rows = [ $this->row( 1, $title, $title ), $this->row( 2, 'Trail runner', 'Trail runner' ) ];

        self::assertSame( [ 1 ], FacetPreview::match_ids( $rows, [ 1, 2 ], 'search', $this->sel( [ 'q' => $q ] ) ) );
    }

    /** @return array<string, array{0: string, 1: string}> */
    public static function searches(): array {
        return [
            'an accent, small'     => [ 'Élan boot', 'élan' ],
            'without it'           => [ 'Élan boot', 'elan' ],
            'in capitals'          => [ 'Élan boot', 'ELAN' ],
            'only in the search'   => [ 'Elan boot', 'Élan' ],
            'umlaut, without dots' => [ 'Müller boot', 'muller' ],
            'another alphabet'     => [ 'Ботинки', 'БОТ' ],
        ];
    }

    public function test_hierarchy_selecting_a_parent_includes_its_children(): void {
        $rows = [
            $this->row( 1, 'apparel', 'Apparel', null, 10, null ),
            $this->row( 2, 'jackets', 'Jackets', null, 11, 10 ),
            $this->row( 2, 'apparel', 'Apparel', null, 10, null ), // the indexer adds every ancestor
            $this->row( 3, 'footwear', 'Footwear', null, 20, null ),
        ];
        $out = FacetPreview::match_ids( $rows, [ 1, 2, 3 ], 'hierarchy', $this->sel( [ 'values' => [ 'apparel' ] ] ) );

        self::assertSame( [ 1, 2 ], $out );
    }

    public function test_hierarchy_selecting_a_child_does_not_include_the_parent(): void {
        $rows = [
            $this->row( 1, 'apparel', 'Apparel', null, 10, null ),
            $this->row( 2, 'jackets', 'Jackets', null, 11, 10 ),
            $this->row( 2, 'apparel', 'Apparel', null, 10, null ),
        ];

        self::assertSame( [ 2 ], FacetPreview::match_ids( $rows, [ 1, 2 ], 'hierarchy', $this->sel( [ 'values' => [ 'jackets' ] ] ) ) );
    }

    public function test_a_toggle_names_the_items_it_finds_and_nothing_else_about_them(): void {
        $rows = [ $this->row( 1, 'featured' ), $this->row( 1, 'outofstock' ), $this->row( 2, 'outofstock' ) ];

        $on = FacetPreview::switched_on( $rows, [ 'label' => 'Our picks', 'settings' => [ 'true_value' => 'featured' ] ] );

        self::assertSame( [ [ 1, 'Our picks' ] ], array_map( static fn( array $r ): array => [ $r['object_id'], $r['facet_display'] ], $on ) );
    }

    public function test_toggle_matches_the_configured_true_value(): void {
        $rows  = [ $this->row( 1, 'instock' ), $this->row( 2, 'outofstock' ) ];
        $facet = [ 'settings' => [ 'true_value' => 'instock' ] ];
        $out   = FacetPreview::match_ids( $rows, [ 1, 2 ], 'toggle', $this->sel( [ 'values' => [ 'on' ] ] ), $facet );

        self::assertSame( [ 1 ], $out );
    }
}
