<?php
/**
 * @package HookedOnFacets\Tests\Integrations
 */

declare(strict_types=1);

namespace HookedOnFacets\Tests\Integrations;

use Brain\Monkey;
use Brain\Monkey\Functions;
use HookedOnFacets\Integrations\Pods;
use Mockery;
use Mockery\Adapter\Phpunit\MockeryPHPUnitIntegration;
use PHPUnit\Framework\TestCase;

final class PodsTest extends TestCase {
    use MockeryPHPUnitIntegration;

    protected function setUp(): void {
        parent::setUp();
        Monkey\setUp();

        Functions\when( 'sanitize_key' )->alias(
            static fn( $s ) => strtolower( preg_replace( '/[^a-z0-9_]/i', '', (string) $s ) )
        );

        // Defining pods makes function_exists() true; pods_api is fed per-test.
        Functions\when( 'pods' )->justReturn( null );
    }

    protected function tearDown(): void {
        Monkey\tearDown();
        parent::tearDown();
    }

    // ── mapping ──────────────────────────────────────────────────────────

    public function test_maps_scalar_field_types_to_expected_displays(): void {
        $this->mockWpdb();
        $this->feedFields( [
            'blurb'   => [ 'label' => 'Blurb',   'type' => 'paragraph' ],
            'price'   => [ 'label' => 'Price',   'type' => 'currency' ],
            'in_demo' => [ 'label' => 'In Demo', 'type' => 'boolean' ],
            'site'    => [ 'label' => 'Site',    'type' => 'website' ],
        ] );

        $byName = [];
        foreach ( ( new Pods() )->suggest() as $f ) {
            $byName[ $f['name'] ] = $f;
        }

        self::assertSame( 'search', $byName['blurb']['display'] );
        self::assertSame( 'range',  $byName['price']['display'] );
        self::assertSame( 'toggle', $byName['in_demo']['display'] );
        self::assertSame( 'search', $byName['site']['display'] );

        self::assertSame( 'meta',  $byName['blurb']['kind'] );
        self::assertSame( 'blurb', $byName['blurb']['source'] );
    }

    public function test_maps_date_fields_to_date_range(): void {
        $this->mockWpdb();
        $this->feedFields( [
            'released' => [ 'label' => 'Released', 'type' => 'date' ],
            'starts'   => [ 'label' => 'Starts',   'type' => 'datetime' ],
        ] );

        $byName = [];
        foreach ( ( new Pods() )->suggest() as $f ) {
            $byName[ $f['name'] ] = $f;
        }

        self::assertSame( 'date_range', $byName['released']['display'] );
        self::assertSame( 'date_range', $byName['starts']['display'] );
    }

    public function test_maps_pick_relationships_by_object_to_resolve_kinds(): void {
        $this->mockWpdb();
        $this->feedFields( [
            'related' => [ 'label' => 'Related', 'type' => 'pick', 'pick_object' => 'post_type' ],
            'owner'   => [ 'label' => 'Owner',   'type' => 'pick', 'pick_object' => 'user' ],
            'topics'  => [ 'label' => 'Topics',  'type' => 'pick', 'pick_object' => 'taxonomy' ],
        ] );

        $byName = [];
        foreach ( ( new Pods() )->suggest() as $f ) {
            $byName[ $f['name'] ] = $f;
        }

        self::assertSame( 'post', $byName['related']['settings']['resolve'] );
        self::assertSame( 'user', $byName['owner']['settings']['resolve'] );
        self::assertSame( 'term', $byName['topics']['settings']['resolve'] );
        self::assertSame( 'meta', $byName['related']['kind'] );
    }

    public function test_reads_pick_object_from_options_array(): void {
        // Some Pods versions nest the pick target under 'options'.
        $this->mockWpdb();
        $this->feedFields( [
            'author' => [ 'label' => 'Author', 'type' => 'pick', 'options' => [ 'pick_object' => 'user' ] ],
        ] );

        $facets = ( new Pods() )->suggest();

        self::assertSame( 'user', $facets[0]['settings']['resolve'] );
    }

    public function test_custom_simple_pick_is_a_plain_checkbox(): void {
        $this->mockWpdb();
        $this->feedFields( [
            'size' => [ 'label' => 'Size', 'type' => 'pick', 'pick_object' => 'custom-simple' ],
        ] );

        $facets = ( new Pods() )->suggest();

        self::assertCount( 1, $facets );
        self::assertSame( 'checkbox', $facets[0]['display'] );
        self::assertSame( [], $facets[0]['settings'], 'A custom list stores its values directly — no ID resolution.' );
    }

    public function test_skips_unsupported_pick_targets_and_structural_types(): void {
        $this->mockWpdb();
        $this->feedFields( [
            'commenter' => [ 'label' => 'Commenter', 'type' => 'pick', 'pick_object' => 'comment' ],
            'doc'       => [ 'label' => 'Doc',       'type' => 'file' ],
            'body'      => [ 'label' => 'Body',      'type' => 'wysiwyg' ],
            'swatch'    => [ 'label' => 'Swatch',    'type' => 'color' ],
        ] );

        self::assertSame( [], ( new Pods() )->suggest(),
            'Non-post/user/taxonomy relationships and structural / media types are deferred.' );
    }

    public function test_newer_versions_answer_with_objects_that_read_like_arrays(): void {
        $this->mockWpdb();
        $object = static fn( array $entries ) => new class( $entries ) implements \ArrayAccess {
            public function __construct( private array $entries ) {}
            public function offsetExists( mixed $key ): bool { return isset( $this->entries[ $key ] ); }
            public function offsetGet( mixed $key ): mixed { return $this->entries[ $key ] ?? null; }
            public function offsetSet( mixed $key, mixed $value ): void { throw new \LogicException( 'Not ours to change.' ); }
            public function offsetUnset( mixed $key ): void { throw new \LogicException( 'Not ours to change.' ); }
        };
        $this->feed( [ $object( [ 'name' => 'book', 'fields' => [
            'price' => $object( [ 'name' => 'price', 'label' => 'Price', 'type' => 'number' ] ),
            'owner' => $object( [ 'label' => 'Owner', 'type' => 'pick', 'pick_object' => 'user' ] ),
            'topic' => $object( [ 'name' => 'topic', 'type' => 'pick', 'options' => [ 'pick_object' => 'taxonomy' ] ] ),
            'odd'   => new \stdClass(),
        ] ] ), new \stdClass() ] );

        $facets = ( new Pods() )->suggest();

        self::assertSame( [ 'price' => 'range', 'owner' => 'checkbox', 'topic' => 'checkbox' ], array_column( $facets, 'display', 'name' ) );
        self::assertSame( [ 'Price', 'Owner', 'Topic' ], array_column( $facets, 'label' ) );
        self::assertSame( [ [], [ 'resolve' => 'user' ], [ 'resolve' => 'term' ] ], array_column( $facets, 'settings' ) );
    }

    public function test_skips_fields_already_configured(): void {
        $this->mockWpdb();
        $this->feedFields( [
            'price' => [ 'label' => 'Price', 'type' => 'number' ],
        ] );

        self::assertSame( [], ( new Pods() )->suggest( [ [ 'name' => 'price' ] ] ) );
    }

    public function test_skips_a_field_that_a_facet_with_another_name_reads(): void {
        $this->mockWpdb();
        $this->feedFields( [
            'price' => [ 'label' => 'Price', 'type' => 'number' ],
        ] );

        $existing = [ [ 'name' => 'cost', 'kind' => 'meta', 'source' => 'price' ] ];
        self::assertSame( [], ( new Pods() )->suggest( $existing ) );
    }

    public function test_a_suggestion_names_the_post_type_it_filters(): void {
        $this->mockWpdb();
        $this->feedFields( [
            'price' => [ 'label' => 'Price', 'type' => 'number' ],
        ] );

        self::assertSame( [ 'guide' ], array_column( ( new Pods() )->suggest(), 'post_type' ) );
    }

    public function test_skips_fields_whose_meta_is_not_in_use(): void {
        $this->mockWpdb( false );
        $this->feedFields( [
            'price' => [ 'label' => 'Price', 'type' => 'number' ],
        ] );

        self::assertSame( [], ( new Pods() )->suggest() );
    }

    // ── helpers ────────────────────────────────────────────────────────────

    /**
     * Feed a single post-type Pod whose `fields` map is keyed by field name.
     *
     * @param array<string, array<string, mixed>> $fields
     */
    private function feedFields( array $fields ): void {
        $this->feed( [ [ 'name' => 'book', 'fields' => $fields ] ] );
    }

    /** @param array<int, mixed> $pods What load_pods() answers. */
    private function feed( array $pods ): void {
        $api = Mockery::mock();
        $api->shouldReceive( 'load_pods' )->andReturn( $pods );
        Functions\when( 'pods_api' )->justReturn( $api );
    }

    /**
     * A site with guides. The field lookup answers with the post type that has
     * values for the field.
     */
    private function mockWpdb( bool $metaInUse = true ): void {
        Functions\when( 'get_post_types' )->justReturn( [ 'guide' => 'guide' ] );
        Functions\when( 'get_option' )->justReturn( [ 'guide' ] );
        $wpdb = Mockery::mock();
        $wpdb->posts    = 'wp_posts';
        $wpdb->postmeta = 'wp_postmeta';
        $wpdb->shouldReceive( 'prepare' )->andReturnUsing(
            static fn( $query, ...$args ) => $query
        );
        $wpdb->shouldReceive( 'get_var' )->andReturn( $metaInUse ? 'guide' : null );
        $GLOBALS['wpdb'] = $wpdb;
    }
}
