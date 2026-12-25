<?php
/**
 * @package HookedOnFacets\Tests\Integrations
 */

declare(strict_types=1);

namespace HookedOnFacets\Tests\Integrations;

use Brain\Monkey;
use Brain\Monkey\Functions;
use HookedOnFacets\Integrations\Suggestions;
use HookedOnFacets\Tests\Support\SqliteWpdb;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * The rules WooCommerce, ACF, Meta Box and Pods share: what counts as a facet
 * the site already has, and which post type a custom field belongs to.
 */
final class SuggestionsTest extends TestCase {

    protected function setUp(): void {
        parent::setUp();
        Monkey\setUp();
    }

    protected function tearDown(): void {
        unset( $GLOBALS['wpdb'] );
        Monkey\tearDown();
        parent::tearDown();
    }

    // ── already have it ───────────────────────────────────────────────────

    /**
     * The same cases as netNewSuggestions() in admin/src/lib/facets.js.
     *
     * @return array<string, array{0: array<string, string>, 1: bool}>
     */
    public static function brandFacets(): array {
        return [
            'the same source under another name' => [ [ 'name' => 'shop-brand', 'kind' => 'taxonomy', 'source' => 'pa_brand' ], true ],
            'the same slug on another source'    => [ [ 'name' => 'brand', 'kind' => 'meta', 'source' => 'brand' ], true ],
            'an old facet that has no kind'      => [ [ 'name' => 'maker', 'source' => 'pa_brand' ], true ],
            'the same key of another kind'       => [ [ 'name' => 'maker', 'kind' => 'meta', 'source' => 'pa_brand' ], false ],
            'a facet that reads no source'       => [ [ 'name' => 'pages', 'kind' => 'view', 'source' => '' ], false ],
        ];
    }

    /**
     * @param array<string, string> $facet
     */
    #[DataProvider( 'brandFacets' )]
    public function test_a_facet_covers_a_suggestion_with_its_source_or_its_slug( array $facet, bool $covers ): void {
        $suggestion = [ 'name' => 'brand', 'kind' => 'taxonomy', 'source' => 'pa_brand' ];

        self::assertSame( $covers, ( new Suggestions( [ $facet ] ) )->covers( $suggestion ) );
    }

    public function test_an_earlier_suggestion_counts_as_taken(): void {
        $suggestions = new Suggestions( [] );
        $suggestions->add( [ 'name' => 'price', 'kind' => 'meta', 'source' => '_price' ] );

        self::assertTrue( $suggestions->covers( [ 'name' => 'price', 'kind' => 'meta', 'source' => 'price' ] ) );
        self::assertCount( 1, $suggestions->all(), 'Facets the site already has are not part of the list.' );
    }

    /** ACF puts the names of the groups in front, and the index has room for 64 characters. */
    public function test_a_field_with_a_very_long_name_gets_a_slug_that_can_be_saved(): void {
        $group = 'product_specifications_materials_and_care_outer_shell_composition';
        $this->content( [ [ 'product', "{$group}_fabric", 'wool' ], [ 'product', "{$group}_weight", '300' ] ] );
        $names = function () use ( $group ): array {
            $suggestions = new Suggestions( [] );
            foreach ( [ 'fabric', 'weight' ] as $field ) {
                $suggestions->add_field( [ 'name' => "{$group}_{$field}", 'kind' => 'meta', 'source' => "{$group}_{$field}" ] );
            }
            return array_column( $suggestions->all(), 'name', 'source' );
        };

        self::assertSame( [ "{$group}_fabric", "{$group}_weight" ], array_keys( $names() ), 'Both are there, although they begin alike.' );
        self::assertSame( [ 64, 64 ], array_values( array_map( 'strlen', $names() ) ) );
        self::assertStringStartsWith( 'product_specifications_materials_and_care_', $names()[ "{$group}_fabric" ] );
        self::assertSame( $names(), $names() );
    }

    // ── the post type of a custom field ───────────────────────────────────

    public function test_a_field_belongs_to_the_post_type_that_has_values_for_it(): void {
        $this->content( [
            [ 'revision', 'difficulty', 'easy' ], // ACF's copy, on a post type nobody filters.
            [ 'product', 'difficulty', '' ],      // The form was saved, the field left blank.
            [ 'guide', 'difficulty', 'easy' ],
        ] );

        self::assertSame( [ 'guide' ], $this->post_types_for( 'difficulty' ) );
    }

    public function test_a_field_on_several_post_types_goes_to_one_that_is_indexed(): void {
        $this->content( [ [ 'guide', 'difficulty', 'easy' ], [ 'product', 'difficulty', 'hard' ] ] );

        self::assertSame( [ 'product' ], $this->post_types_for( 'difficulty' ) );
    }

    public function test_a_field_that_products_have_too_is_for_products(): void {
        $this->content( [ [ 'post', 'material', 'ash' ], [ 'post', 'material', 'oak' ], [ 'product', 'material', 'wood' ] ] );

        self::assertSame( [ 'product' ], $this->post_types_for( 'material' ) );
    }

    public function test_without_products_it_is_for_the_post_type_with_the_most_values(): void {
        $this->content( [ [ 'page', 'material', 'ash' ], [ 'post', 'material', 'oak' ], [ 'post', 'material', 'wood' ] ] );

        self::assertSame( [ 'post' ], $this->post_types_for( 'material' ) );
    }

    public function test_a_field_nobody_filled_in_is_not_suggested(): void {
        $this->content( [ [ 'revision', 'difficulty', 'easy' ], [ 'product', 'difficulty', '' ] ] );

        self::assertSame( [], $this->post_types_for( 'difficulty' ) );
    }

    public function test_a_taxonomy_field_belongs_to_the_taxonomys_post_type(): void {
        Functions\when( 'get_taxonomy' )->justReturn( (object) [ 'object_type' => [ 'book' ] ] );
        Functions\when( 'wp_count_terms' )->justReturn( 5 );

        $suggestions = new Suggestions( [] );
        $suggestions->add_field( [ 'name' => 'genre', 'kind' => 'taxonomy', 'source' => 'genre' ] );

        self::assertSame( [ 'book' ], array_column( $suggestions->all(), 'post_type' ) );
    }

    /** @param string[] $in_use The post types of the items that have a material. */
    #[DataProvider( 'shared_taxonomies' )]
    public function test_a_taxonomy_of_several_post_types_goes_by_who_uses_it( array $in_use, string $post_type ): void {
        $this->content( [] );
        Functions\when( 'get_taxonomy' )->justReturn( (object) [ 'object_type' => [ 'page', 'post', 'product' ] ] );
        Functions\when( 'wp_count_terms' )->justReturn( 1 );
        $GLOBALS['wpdb']->term( 7, 'oak', 'material' );
        $GLOBALS['wpdb']->term( 8, 'news', 'category' );
        foreach ( $in_use as $i => $type ) {
            $GLOBALS['wpdb']->post( $i + 1, 'publish', $type );
            $GLOBALS['wpdb']->file_under( $i + 1, [ 7 ] );
        }
        $GLOBALS['wpdb']->post( 50, 'publish', 'product' );
        $GLOBALS['wpdb']->file_under( 50, [ 8 ] );

        $suggestions = new Suggestions( [] );
        $suggestions->add_field( [ 'name' => 'material', 'kind' => 'taxonomy', 'source' => 'material' ] );

        self::assertSame( [ $post_type ], array_column( $suggestions->all(), 'post_type' ) );
    }

    /** @return array<string, array{0: string[], 1: string}> */
    public static function shared_taxonomies(): array {
        return [
            'products use it too' => [ [ 'post', 'post', 'product' ], 'product' ],
            'products do not'     => [ [ 'page', 'post', 'post' ], 'post' ],
        ];
    }

    public function test_a_taxonomy_without_terms_in_use_is_not_suggested(): void {
        Functions\when( 'get_taxonomy' )->justReturn( (object) [ 'object_type' => [ 'book' ] ] );
        Functions\when( 'wp_count_terms' )->justReturn( 0 );

        $suggestions = new Suggestions( [] );
        $suggestions->add_field( [ 'name' => 'genre', 'kind' => 'taxonomy', 'source' => 'genre' ] );

        self::assertSame( [], $suggestions->all() );
    }

    /**
     * @return string[] The post type on the suggestion for a field, if there is one.
     */
    private function post_types_for( string $meta_key ): array {
        $suggestions = new Suggestions( [] );
        $suggestions->add_field( [ 'name' => $meta_key, 'kind' => 'meta', 'source' => $meta_key ] );
        return array_column( $suggestions->all(), 'post_type' );
    }

    /**
     * A site that indexes posts, pages and products, not guides, with these
     * custom field values, each on a post of its own.
     *
     * @param array<int, array{0: string, 1: string, 2: string}> $rows [ post type, key, value ]
     */
    private function content( array $rows ): void {
        Functions\when( 'get_post_types' )->justReturn( [ 'post' => 'post', 'page' => 'page', 'attachment' => 'attachment', 'product' => 'product', 'guide' => 'guide' ] );
        Functions\when( 'get_option' )->justReturn( [ 'post', 'page', 'product' ] );

        $GLOBALS['wpdb'] = $db = new SqliteWpdb();
        foreach ( $rows as $i => [ $post_type, $key, $value ] ) {
            $db->post( $i + 1, 'publish', $post_type );
            $db->meta( $i + 1, $key, $value );
        }
    }
}
