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
use PHPUnit\Framework\TestCase;

/**
 * The facet save route keeps an optional `post_type` so the admin can group
 * facets by what they apply to. Unknown shapes are cleaned, not trusted.
 */
final class RestFacetSaveTest extends TestCase {

    /** @var array<string, mixed> */
    private array $saved = [];

    protected function setUp(): void {
        parent::setUp();
        Monkey\setUp();
        $this->saved = [];

        Functions\when( 'sanitize_key' )->alias( static fn( $k ) => strtolower( preg_replace( '/[^a-zA-Z0-9_\-]/', '', (string) $k ) ) );
        Functions\when( 'sanitize_text_field' )->alias( static fn( $v ) => trim( (string) $v ) );
        Functions\when( 'wp_json_encode' )->alias( static fn( $data ) => json_encode( $data ) );
        Functions\when( '__' )->returnArg();
        Functions\when( 'apply_filters' )->alias( static fn( $hook, $value ) => $value );
        Functions\when( 'get_option' )->alias( fn( $name, $default = false ) => $this->saved[ $name ] ?? $default );
        Functions\when( 'update_option' )->alias( function ( $name, $value ) {
            $this->saved[ $name ] = $value;
            return true;
        } );
        Functions\when( 'wp_cache_delete' )->justReturn( true );
    }

    protected function tearDown(): void {
        Monkey\tearDown();
        parent::tearDown();
    }

    private function save( array $facets ): array {
        $controller = new RestController( new Resolver(), new Indexer() );
        $response   = $controller->save_facets( new \WP_REST_Request( [ 'facets' => $facets ] ) );

        return $response->get_data()['facets'];
    }

    public function test_post_type_is_persisted_and_sanitized(): void {
        $out = $this->save( [
            [ 'name' => 'region', 'kind' => 'taxonomy', 'source' => 'region', 'display' => 'checkbox', 'post_type' => 'Guide<script>' ],
        ] );

        self::assertSame( 'guidescript', $out[0]['post_type'] );
        self::assertSame( $out, $this->saved[ Indexer::OPTION_FACETS ] );
    }

    public function test_facets_without_a_post_type_stay_without_one(): void {
        $out = $this->save( [
            [ 'name' => 'brand', 'kind' => 'taxonomy', 'source' => 'pa_brand', 'display' => 'checkbox' ],
        ] );

        self::assertArrayNotHasKey( 'post_type', $out[0], 'The key is omitted, not stored empty.' );
    }

    /**
     * ACF, Meta Box and Pods relationship fields store IDs. `resolve` says
     * what kind, and losing it shows shoppers "22" instead of a page title.
     */
    public function test_how_stored_ids_become_names_survives_every_display(): void {
        foreach ( [ 'checkbox', 'radio', 'dropdown', 'swatch', 'toggle', 'date_range', 'search' ] as $display ) {
            foreach ( [ 'post', 'user', 'term' ] as $resolve ) {
                $out = $this->save( [
                    [ 'name' => 'guide', 'kind' => 'meta', 'source' => 'related', 'display' => $display, 'settings' => [ 'resolve' => $resolve ] ],
                ] );
                self::assertSame( $resolve, $out[0]['settings']['resolve'] ?? null, "$display, $resolve" );
            }
        }
    }

    public function test_an_unknown_or_misplaced_resolve_is_dropped(): void {
        $out = $this->save( [
            [ 'name' => 'a', 'kind' => 'meta', 'source' => 'x', 'display' => 'checkbox', 'settings' => [ 'resolve' => 'option' ] ],
            [ 'name' => 'b', 'kind' => 'taxonomy', 'source' => 'x', 'display' => 'checkbox', 'settings' => [ 'resolve' => 'term' ] ],
            [ 'name' => 'c', 'kind' => 'meta', 'source' => 'x', 'display' => 'checkbox', 'settings' => 'resolve' ],
        ] );

        foreach ( $out as $facet ) {
            self::assertArrayNotHasKey( 'resolve', $facet['settings'], $facet['name'] );
        }
    }

    // ── two people editing at once ───────────────────────────────────────

    private function put( array $params ): \WP_REST_Response {
        return ( new RestController( new Resolver(), new Indexer() ) )->save_facets( new \WP_REST_Request( $params ) );
    }

    public function test_a_save_from_an_outdated_page_is_refused(): void {
        $brand    = [ 'name' => 'brand', 'kind' => 'taxonomy', 'source' => 'pa_brand', 'display' => 'checkbox' ];
        $material = [ 'name' => 'material', 'kind' => 'taxonomy', 'source' => 'pa_material', 'display' => 'checkbox' ];
        $opened   = $this->put( [ 'facets' => [ $brand ] ] )->get_data()['revision'];

        $theirs = $this->put( [ 'facets' => [ $brand, $material ], 'revision' => $opened ] );
        $mine   = $this->put( [ 'facets' => [ [ 'label' => 'Maker' ] + $brand ], 'revision' => $opened ] );

        self::assertSame( 200, $theirs->get_status() );
        self::assertSame( 409, $mine->get_status() );
        self::assertSame( [ 'brand', 'material' ], array_column( $this->saved[ Indexer::OPTION_FACETS ], 'name' ), 'Their facet survives.' );
    }

    public function test_saving_twice_from_the_same_page_works(): void {
        $brand = [ 'name' => 'brand', 'kind' => 'taxonomy', 'source' => 'pa_brand', 'display' => 'checkbox' ];
        $first = $this->put( [ 'facets' => [ $brand ] ] )->get_data()['revision'];
        $next  = $this->put( [ 'facets' => [ [ 'label' => 'Maker' ] + $brand ], 'revision' => $first ] );

        self::assertSame( 200, $next->get_status() );
        self::assertSame( 200, $this->put( [ 'facets' => [ $brand ], 'revision' => $next->get_data()['revision'] ] )->get_status() );
    }

    public function test_a_script_may_leave_the_revision_out(): void {
        self::assertSame( 200, $this->put( [ 'facets' => [] ] )->get_status() );
    }

    public function test_a_list_that_makes_no_sense_leaves_the_saved_one_alone(): void {
        $this->saved[ Indexer::OPTION_FACETS ] = [ [ 'name' => 'brand', 'kind' => 'taxonomy', 'source' => 'pa_brand' ] ];
        $before     = $this->saved;
        $controller = new RestController( new Resolver(), new Indexer() );

        // WordPress turns "facets": "brand" into a list of one word.
        $response = $controller->save_facets( new \WP_REST_Request( [ 'facets' => [ 'brand' ] ] ) );

        self::assertSame( 400, $response->get_status() );
        self::assertSame( $before, $this->saved );
    }

    public function test_a_slug_the_index_has_no_room_for_is_refused(): void {
        $facet      = static fn( int $length ): array => [ 'name' => str_repeat( 'a', $length ), 'label' => 'Outer material', 'kind' => 'meta', 'source' => 'material', 'display' => 'checkbox' ];
        $controller = new RestController( new Resolver(), new Indexer() );
        $kept       = $this->save( [ $facet( 64 ) ] );

        $refused = $controller->save_facets( new \WP_REST_Request( [ 'facets' => [ $facet( 64 ), $facet( 65 ) ] ] ) );

        self::assertSame( 400, $refused->get_status() );
        self::assertSame( 'The slug of "Outer material" is longer than 64 characters, so nothing was saved. Shorten it, then save again.', $refused->get_data()['message'] );
        self::assertSame( $kept, $this->saved[ Indexer::OPTION_FACETS ] );
    }

    public function test_clearing_the_list_is_allowed(): void {
        self::assertSame( [], $this->save( [] ) );
    }

    public function test_changed_facets_retire_remembered_results(): void {
        $this->save( [ [ 'name' => 'brand', 'kind' => 'taxonomy', 'source' => 'pa_brand', 'display' => 'checkbox' ] ] );
        $before = $this->saved[ Resolver::VERSION_OPTION ];

        $this->save( [ [ 'name' => 'brand', 'kind' => 'taxonomy', 'source' => 'pa_brand', 'display' => 'checkbox', 'settings' => [ 'match' => 'all' ] ] ] );

        self::assertGreaterThan( $before, $this->saved[ Resolver::VERSION_OPTION ], 'Any or all is a different answer to the same filters.' );
    }

    public function test_visitors_are_not_told_where_values_come_from(): void {
        $this->saved[ Indexer::OPTION_FACETS ] = [ [ 'name' => 'margin', 'label' => 'Margin', 'kind' => 'meta', 'source' => '_supplier_margin', 'display' => 'range' ] ];
        $list = static fn(): array => ( new RestController( new Resolver(), new Indexer() ) )->list_facets( new \WP_REST_Request() )->get_data()['facets'];

        Functions\when( 'current_user_can' )->justReturn( false );
        self::assertSame( [ [ 'name' => 'margin', 'label' => 'Margin', 'display' => 'range' ] ], $list() );

        Functions\when( 'current_user_can' )->justReturn( true );
        self::assertSame( '_supplier_margin', $list()[0]['source'] );
    }
}
