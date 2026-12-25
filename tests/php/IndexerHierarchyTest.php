<?php
/**
 * @package HookedOnFacets\Tests
 */

declare(strict_types=1);

namespace HookedOnFacets\Tests;

use Brain\Monkey;
use Brain\Monkey\Functions;
use HookedOnFacets\Indexer;
use HookedOnFacets\Tests\Support\FakePrepare;
use Mockery;
use Mockery\Adapter\Phpunit\MockeryPHPUnitIntegration;
use PHPUnit\Framework\TestCase;

/**
 * A hierarchy facet indexes the ancestors of every term, because stores file a
 * product under "Boots" and rarely tick "Outdoor" too. The bulk and the
 * per-object path build those rows separately, so they are held to one answer.
 */
final class IndexerHierarchyTest extends TestCase {
    use MockeryPHPUnitIntegration;

    /** term_id => [ slug, name, parent ] */
    private const TERMS = [
        23 => [ 'outdoor', 'Outdoor', 0 ],
        24 => [ 'packs', 'Packs', 23 ],
        25 => [ 'boots', 'Boots', 23 ],
        26 => [ 'apparel', 'Apparel', 0 ],
        30 => [ 'winter-boots', 'Winter boots', 25 ],
    ];

    /** object_id => term_ids it is filed under directly */
    private const FILED = [
        1 => [ 25 ],
        2 => [ 24 ],
        3 => [ 23, 25 ],
        4 => [ 30 ],
        5 => [ 26 ],
        6 => [ 30, 23 ],
    ];

    protected function setUp(): void {
        parent::setUp();
        Monkey\setUp();

        Functions\when( 'is_wp_error' )->justReturn( false );
        Functions\when( 'get_option' )->justReturn( false );
        Functions\when( 'get_the_terms' )->alias( fn( $id ) => array_map( [ $this, 'term' ], self::FILED[ $id ] ) );
        Functions\when( 'get_term' )->alias( fn( $id ) => $this->term( (int) $id ) );
        Functions\when( 'get_ancestors' )->alias( static function ( $id ): array {
            $out = [];
            while ( ( $id = self::TERMS[ $id ][2] ) !== 0 ) {
                $out[] = $id;
            }
            return $out;
        } );

        $wpdb                     = Mockery::mock();
        $wpdb->prefix             = 'wp_';
        $wpdb->terms              = 'wp_terms';
        $wpdb->term_taxonomy      = 'wp_term_taxonomy';
        $wpdb->term_relationships = 'wp_term_relationships';
        $wpdb->shouldReceive( 'prepare' )->andReturnUsing( static fn( $sql, ...$args ) => FakePrepare::sql( $sql, $args ) );
        $wpdb->shouldReceive( 'get_results' )->andReturnUsing( [ $this, 'answer' ] );
        $GLOBALS['wpdb'] = $wpdb;
    }

    protected function tearDown(): void {
        unset( $GLOBALS['wpdb'] );
        Monkey\tearDown();
        parent::tearDown();
    }

    public function term( int $id ): \WP_Term {
        [ $slug, $name, $parent ] = self::TERMS[ $id ];
        return new \WP_Term( [ 'term_id' => $id, 'slug' => $slug, 'name' => $name, 'parent' => $parent ] );
    }

    /** Answers the reads the bulk path makes, from the tables above. */
    public function answer( string $sql ): array {
        $rows = [];
        if ( str_contains( $sql, 'product_visibility' ) ) {
            return []; // Nothing is hidden.
        }
        if ( str_contains( $sql, 'wp_term_relationships' ) ) {
            foreach ( self::FILED as $object => $ids ) {
                foreach ( $ids as $id ) {
                    [ $slug, $name, $parent ] = self::TERMS[ $id ];
                    $rows[] = [ 'object_id' => $object, 'term_id' => $id, 'slug' => $slug, 'name' => $name, 'parent' => $parent ];
                }
            }
            return $rows;
        }
        foreach ( self::TERMS as $id => [ $slug, $name, $parent ] ) {
            $rows[] = str_contains( $sql, 'wp_term_taxonomy' )
                ? [ 'term_id' => $id, 'parent' => $parent ]
                : [ 'term_id' => $id, 'slug' => $slug, 'name' => $name ];
        }
        return $rows;
    }

    private function facet( string $display ): array {
        return [ 'name' => 'category', 'kind' => 'taxonomy', 'source' => 'product_cat', 'display' => $display ];
    }

    /** Rows from the full rebuild path. */
    private function bulk( string $display ): array {
        return self::sorted( ( new Indexer() )->preview_rows( $this->facet( $display ), array_keys( self::FILED ) ) );
    }

    /** Rows from the path a single product save takes. */
    private function per_object( string $display ): array {
        Functions\when( 'get_option' )->justReturn( [ $this->facet( $display ) ] );
        $gather = new \ReflectionMethod( Indexer::class, 'gather_rows' );
        $rows   = [];
        foreach ( array_keys( self::FILED ) as $id ) {
            $rows = array_merge( $rows, $gather->invoke( new Indexer(), $id, 'post' ) );
        }
        return self::sorted( $rows );
    }

    private static function sorted( array $rows ): array {
        usort( $rows, static fn( $a, $b ) => [ $a['object_id'], $a['term_id'] ] <=> [ $b['object_id'], $b['term_id'] ] );
        return $rows;
    }

    /** @return array<string, int> slug => how many objects carry it */
    private static function counts( array $rows ): array {
        $counts = array_count_values( array_column( $rows, 'facet_value' ) );
        ksort( $counts );
        return $counts;
    }

    public function test_a_parent_counts_everything_filed_below_it(): void {
        self::assertSame(
            [ 'apparel' => 1, 'boots' => 4, 'outdoor' => 5, 'packs' => 1, 'winter-boots' => 2 ],
            self::counts( $this->bulk( 'hierarchy' ) )
        );
    }

    public function test_an_ancestor_is_written_once_per_object(): void {
        // Object 3 is filed under both levels, object 6 skips the middle one.
        foreach ( [ 3 => [ 'outdoor', 'boots' ], 6 => [ 'outdoor', 'boots', 'winter-boots' ] ] as $object => $expected ) {
            $slugs = array_column( array_filter( $this->bulk( 'hierarchy' ), static fn( $r ) => $r['object_id'] === $object ), 'facet_value' );
            self::assertEqualsCanonicalizing( $expected, $slugs );
        }
    }

    public function test_an_ancestor_row_carries_its_own_label_parent_and_depth(): void {
        $rows = array_values( array_filter(
            $this->bulk( 'hierarchy' ),
            static fn( $r ) => $r['object_id'] === 4
        ) );

        self::assertSame(
            [ [ 23, 'outdoor', 'Outdoor', null, 0 ], [ 25, 'boots', 'Boots', 23, 1 ], [ 30, 'winter-boots', 'Winter boots', 25, 2 ] ],
            array_map( static fn( $r ) => [ $r['term_id'], $r['facet_value'], $r['facet_display'], $r['parent_id'], $r['depth'] ], $rows )
        );
    }

    public function test_other_displays_keep_only_the_terms_a_product_is_filed_under(): void {
        self::assertSame(
            [ 'apparel' => 1, 'boots' => 2, 'outdoor' => 2, 'packs' => 1, 'winter-boots' => 2 ],
            self::counts( $this->bulk( 'checkbox' ) )
        );
    }

    public function test_the_bulk_and_per_object_paths_write_the_same_rows(): void {
        foreach ( [ 'hierarchy', 'checkbox' ] as $display ) {
            self::assertEquals( $this->bulk( $display ), $this->per_object( $display ), $display );
        }
    }
}
