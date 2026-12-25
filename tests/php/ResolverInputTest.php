<?php
/**
 * @package HookedOnFacets\Tests
 */

declare(strict_types=1);

namespace HookedOnFacets\Tests;

use Brain\Monkey;
use Brain\Monkey\Functions;
use HookedOnFacets\Api\RestController;
use HookedOnFacets\Filter\Resolver;
use HookedOnFacets\Indexer;
use HookedOnFacets\Routing\FilterState;
use HookedOnFacets\Tests\Support\IndexDatabase;
use Mockery\Adapter\Phpunit\MockeryPHPUnitIntegration;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * What a filter may hold. Anybody can write an address or call the public
 * route, so a number the database can't read, or more values than a shopper
 * can tick, must not reach it.
 */
final class ResolverInputTest extends TestCase {
    use IndexDatabase;
    use MockeryPHPUnitIntegration;

    /** WordPress stores up to 200 characters of a slug, the index 191. */
    private const LONG = '%d0%b0%d0%b2%d1%82%d0%be%d0%bc%d0%be%d0%b1%d0%b8%d0%bb%d1%8c%d0%bd%d1%8b%d0%b5-%d0%b7%d0%b0%d0%bf%d1%87%d0%b0%d1%81%d1%82%d0%b8-%d0%b8-%d0%b0%d0%ba%d1%81%d0%b5%d1%81%d1%81%d1%83%d0%b0%d1%80%d1%8b';

    protected function setUp(): void {
        parent::setUp();
        Monkey\setUp();
        $this->boot_index_database();
        foreach ( [ 'sanitize_text_field', 'sanitize_key', 'wp_unslash' ] as $fn ) {
            Functions\when( $fn )->returnArg();
        }
        $this->options[ Indexer::OPTION_FACETS ] = [
            [ 'name' => 'color', 'kind' => 'meta', 'source' => 'color', 'display' => 'checkbox' ],
            [ 'name' => 'price', 'kind' => 'meta', 'source' => '_price', 'display' => 'range' ],
        ];
        foreach ( [ 1 => 5, 2 => 20, 3 => 30 ] as $id => $price ) {
            $this->db->post( $id );
            $this->db->meta( $id, 'color', 'red' );
            $this->db->meta( $id, '_price', (string) $price );
        }
        ( new Indexer() )->reindex_all();
    }

    protected function tearDown(): void {
        unset( $GLOBALS['wpdb'] );
        $_GET = [];
        FilterState::reset();
        Monkey\tearDown();
        parent::tearDown();
    }

    /** What the shop page finds for the filters in its address. */
    private function address( array $filters ): ?array {
        $_GET = [ 'hof' => $filters ];
        FilterState::reset();
        return ( new Resolver() )->resolve_ids( Resolver::parse_request_filters() );
    }

    /** What the public route finds for the same. */
    private function route( array $params ): ?array {
        return ( new RestController( new Resolver(), new Indexer() ) )
            ->apply_filter( new \WP_REST_Request( $params + [ 'page' => 1, 'per_page' => 100 ] ) )->get_data()['ids'];
    }

    // ── numbers ──────────────────────────────────────────────────────────

    /** @param array<string, mixed> $range */
    #[DataProvider( 'ranges' )]
    public function test_a_range_goes_by_the_ends_the_database_can_read( array $range, ?array $found ): void {
        self::assertSame( $found, $this->address( [ 'price' => $range ] ) );
        self::assertSame( $found, $this->route( [ 'filters' => [ 'price' => $range ] ] ) );
    }

    /** @return array<string, array{0: array<string, mixed>, 1: ?int[]}> */
    public static function ranges(): array {
        return [
            'too large to be a number' => [ [ 'min' => '10', 'max' => '1e999' ], [ 2, 3 ] ],
            'and below zero'           => [ [ 'min' => '-1e999', 'max' => '25' ], [ 1, 2 ] ],
            'neither end is one'       => [ [ 'min' => '-1e999', 'max' => '1e999' ], null ],
            'as JSON has it'           => [ [ 'min' => 10, 'max' => INF ], [ 2, 3 ] ],
            'below zero and a decimal' => [ [ 'min' => '-5.5', 'max' => '20.0' ], [ 1, 2 ] ],
            'large, but a number'      => [ [ 'min' => '10', 'max' => '1e300' ], [ 2, 3 ] ],
        ];
    }

    public function test_so_does_one_that_code_passes_in(): void {
        self::assertSame( [ 2, 3 ], ( new Resolver() )->resolve_ids( [ 'price' => [ 'min' => 10, 'max' => INF ] ] ) );
        self::assertSame( [ 1, 2 ], ( new Resolver() )->resolve_ids( [ 'price' => [ 'min' => -INF, 'max' => 25 ] ] ) );
        self::assertSame( [ 1, 2 ], ( new Resolver() )->resolve_ids( [ 'price' => [ 'min' => INF, 'max' => 25 ] ] ) );
    }

    // ── names in other scripts ───────────────────────────────────────────

    /**
     * WordPress stores the slug of such a name percent-encoded, and that is
     * what the facet sends. An address can have the letters as well.
     */
    #[DataProvider( 'names' )]
    public function test_a_name_in_another_script_finds_its_products( string $sent, array $found, ?string $kept = null ): void {
        $this->index_names_in_other_scripts();

        self::assertSame( $found, $this->address( [ 'brand' => [ $sent ] ] ) );
        self::assertSame( [ $kept ?? $sent ], Resolver::parse_request_filters()['brand'], 'The option with this value is the one that is ticked.' );
        self::assertSame( $found, $this->address( [ 'brand' => $sent ] ), 'One value may come without the brackets.' );
        self::assertSame( $found, $this->route( [ 'filters' => [ 'brand' => [ $sent ] ] ] ) );
    }

    /** @return array<string, array{0: string, 1: int[], 2?: string}> */
    public static function names(): array {
        return [
            'as WordPress stores it' => [ '%d0%be%d1%80%d1%91%d0%bb', [ 1 ] ],
            'as people read it'      => [ 'орёл', [ 1 ], '%d0%be%d1%80%d1%91%d0%bb' ],
            'with a capital letter'  => [ 'Орёл', [ 1 ], '%d0%be%d1%80%d1%91%d0%bb' ],
            'mixed with Latin'       => [ 'oak-%e6%97%a5', [ 2 ] ],
            'Latin'                  => [ 'alder', [ 3 ] ],
            'nobody has it'          => [ 'сокол', [] ],
            'longer than the index'  => [ 'автомобильные-запчасти-и-аксессуары', [ 3 ], substr( self::LONG, 0, 191 ) ],
            'the same, as stored'    => [ self::LONG, [ 3 ], substr( self::LONG, 0, 191 ) ],
        ];
    }

    /** A custom field holds the text itself. */
    public function test_a_text_in_another_script_stays_a_text(): void {
        $this->index_names_in_other_scripts();

        self::assertSame( [ 1 ], $this->address( [ 'material' => [ 'дуб' ] ] ) );
        self::assertSame( [ 'material' => [ 'дуб' ] ], Resolver::parse_request_filters() );
        self::assertSame( [ 2 ], $this->address( [ 'material' => [ '50%ab' ] ] ), 'And a percent sign in it stays one.' );
        self::assertSame( [ 3 ], $this->address( [ 'material' => [ '<5 kg' ] ] ), 'So does a sign that belongs to no tag.' );
    }

    /** A search looks through the names, not through their slugs. */
    public function test_a_search_for_a_whole_name_finds_it(): void {
        $this->index_names_in_other_scripts();
        $this->options[ Indexer::OPTION_FACETS ][] = [ 'name' => 'find', 'kind' => 'taxonomy', 'source' => 'pa_brand', 'display' => 'search' ];
        ( new Indexer() )->reindex_all();

        self::assertSame( [ 1 ], $this->address( [ 'find' => 'Орё' ] ) );
        self::assertSame( [ 1 ], $this->address( [ 'find' => 'Орёл' ] ) );
    }

    /** Anybody can send thousands of them to the public route. */
    public function test_a_name_that_is_no_facet_asks_the_database_nothing(): void {
        $this->db->failures = [ [ 'SELECT facet_value', 1205 ] ];

        Resolver::sanitize_filter_state( [ 'nobody' => [ 'орёл' ], 'knows' => 'орёл' ] );
        self::assertCount( 1, $this->db->failures, 'The question that would fail was never asked.' );

        Resolver::sanitize_filter_state( [ 'color' => 'орёл' ] );
        self::assertCount( 0, $this->db->failures );
    }

    /** @param string $sent What anybody can put into an address. */
    #[DataProvider( 'texts' )]
    public function test_what_comes_with_a_name_is_still_cleaned( string $sent, ?string $kept ): void {
        $this->index_names_in_other_scripts();

        $this->address( [ 'brand' => [ $sent ] ] );
        self::assertSame( $kept === null ? [] : [ 'brand' => [ $kept ] ], Resolver::parse_request_filters() );
    }

    /** @return array<string, array{0: string, 1: ?string}> */
    public static function texts(): array {
        return [
            'tags'               => [ '<b onclick="x()">%d0%be%d1%80%d1%91%d0%bb</b>', '%d0%be%d1%80%d1%91%d0%bb' ],
            'half a tag'         => [ '<b onclick=', '&lt;b onclick=' ],
            'control characters' => [ "\x00al\x08der\x7F\n", 'al der' ],
            'broken bytes'       => [ "alder\xC3\x28", null ],
        ];
    }

    private function index_names_in_other_scripts(): void {
        // As WordPress does it: valid, one line, no tags, and nothing that looks like "%d0".
        Functions\when( 'sanitize_text_field' )->alias( static function ( string $text ): string {
            $text = (string) preg_replace_callback( '/<[^>]*$/', static fn( array $m ): string => htmlspecialchars( $m[0] ), $text );
            $text = preg_match( '//u', $text ) ? trim( (string) preg_replace( '/[\r\n\t ]+/', ' ', strip_tags( $text ) ) ) : '';
            while ( preg_match( '/%[a-f0-9]{2}/i', $text, $found ) ) {
                $text = trim( str_replace( $found[0], '', $text ) );
            }
            return $text;
        } );
        $this->options[ Indexer::OPTION_FACETS ] = [
            [ 'name' => 'brand', 'kind' => 'taxonomy', 'source' => 'pa_brand', 'display' => 'checkbox' ],
            [ 'name' => 'material', 'kind' => 'meta', 'source' => 'material', 'display' => 'checkbox' ],
        ];
        $this->db->term( 11, '%d0%be%d1%80%d1%91%d0%bb', 'pa_brand', 0, 'Орёл' );
        $this->db->term( 12, 'oak-%e6%97%a5', 'pa_brand', 0, 'Oak 日' );
        $this->db->term( 13, 'alder', 'pa_brand', 0, 'Alder' );
        $this->db->term( 14, self::LONG, 'pa_brand', 0, 'Автомобильные запчасти и аксессуары' );
        foreach ( [ 1 => [ 11 ], 2 => [ 12 ], 3 => [ 13, 14 ] ] as $id => $terms ) {
            $this->db->file_under( $id, $terms );
        }
        $this->db->meta( 1, 'material', 'дуб' );
        $this->db->meta( 2, 'material', '50%ab' );
        $this->db->meta( 3, 'material', '<5 kg' );
        ( new Indexer() )->reindex_all();
    }

    // ── how many ─────────────────────────────────────────────────────────

    /** This many values, of which only the last is in the shop. */
    private static function values( int $n ): array {
        return [ ...array_map( static fn( $i ) => "none-$i", range( 2, $n ) ), 'red' ];
    }

    public function test_a_facet_takes_200_values_in_the_address_and_in_the_route(): void {
        self::assertSame( [ 1, 2, 3 ], $this->address( [ 'color' => self::values( 200 ) ] ) );
        self::assertSame( [ 1, 2, 3 ], $this->route( [ 'filters' => [ 'color' => self::values( 200 ) ] ] ) );

        self::assertSame( [], $this->address( [ 'color' => self::values( 201 ) ] ) );
        self::assertSame( [], $this->route( [ 'filters' => [ 'color' => self::values( 201 ) ] ] ) );
    }

    public function test_so_does_a_list_of_products(): void {
        $many = range( 1001, 1300 );

        self::assertCount( 200, $this->address( [ '_bin_ids' => $many ] ) );
        self::assertCount( 200, $this->address( [ '_bin_ids' => implode( ',', $many ) ] ) );
        self::assertSame( 200, $this->total( [ 'filters' => [ '_bin_ids' => $many ] ] ) );
        self::assertSame( 200, $this->total( [ 'visual_ids' => $many ] ) );
        self::assertSame( 120, $this->total( [ 'visual_ids' => array_slice( $many, 0, 120 ) ] ), 'As many as Visual DNA sends.' );
    }

    private function total( array $params ): int {
        return ( new RestController( new Resolver(), new Indexer() ) )
            ->apply_filter( new \WP_REST_Request( $params + [ 'page' => 1, 'per_page' => 100 ] ) )->get_data()['total'];
    }
}
