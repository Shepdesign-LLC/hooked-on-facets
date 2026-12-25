<?php
/**
 * @package HookedOnFacets\Tests
 */

declare(strict_types=1);

namespace HookedOnFacets\Tests;

use Brain\Monkey;
use Brain\Monkey\Functions;
use HookedOnFacets\Admin\SwatchTermFields;
use HookedOnFacets\Api\FacetPreview;
use HookedOnFacets\Indexer;
use HookedOnFacets\Tests\Support\IndexDatabase;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * The whole answer of the preview, over real rows. It has to be what shoppers
 * would get from the same facet.
 */
final class FacetPreviewAnswerTest extends TestCase {
    use IndexDatabase;

    /** @var array<int, string> term ID => swatch color */
    private array $colors = [];

    protected function setUp(): void {
        parent::setUp();
        Monkey\setUp();
        $this->boot_index_database();
        Functions\stubs( [ 'sanitize_key', 'remove_accents', 'post_type_exists' => true ] );
        Functions\when( 'get_post_type_object' )->justReturn( (object) [ 'labels' => (object) [ 'name' => 'Products' ] ] );
        Functions\when( 'get_terms' )->alias( fn( $args ) => $this->terms( "tt.taxonomy = '{$args['taxonomy']}'" ) );
        Functions\when( 'get_term_meta' )->alias( fn( $id, $key ) => $key === SwatchTermFields::META_COLOR ? $this->colors[ $id ] ?? '' : '' );
        Functions\when( 'wp_get_attachment_image_url' )->justReturn( false );

        $this->db->term( 1, 'orin', 'pa_brand', name: 'Orin &amp; Sons' );
        $this->db->term( 2, 'alder', 'pa_brand' );
        $this->db->term( 3, 'tundra', 'pa_brand', name: 'Tundra &amp; Co' ); // no product has it
        $this->db->post( 11, title: 'Nuts &#038; bolts' );
        $this->db->post( 12, title: 'Boot' );
        $this->db->post( 13, title: 'Sock' );
        $this->db->file_under( 11, [ 1 ] );
        $this->db->file_under( 12, [ 1 ] );
        $this->db->file_under( 13, [ 2 ] );
        $this->db->query( "ALTER TABLE wp_posts ADD COLUMN post_date TEXT DEFAULT ''" );
    }

    protected function tearDown(): void {
        Monkey\tearDown();
        parent::tearDown();
    }

    /** @param array<string, mixed> $settings */
    private function run_preview( string $display, array $settings = [] ): array {
        return ( new FacetPreview( new Indexer() ) )->run( [
            'name' => 'brand', 'label' => 'Brand', 'kind' => 'taxonomy', 'source' => 'pa_brand',
            'display' => $display, 'settings' => $settings, 'post_type' => 'product',
        ] );
    }

    /** @return array<string, array{0: string, 1: array<string, mixed>, 2: string[]}> */
    public static function facets(): array {
        $used = [ 'orin', 'alder' ];
        $all  = [ 'orin', 'alder', 'tundra' ];
        return [
            'a list'                     => [ 'checkbox', [], $used ],
            'a list that says so'        => [ 'checkbox', [ 'show_empty' => true ], $used ],
            'radio'                      => [ 'radio', [], $used ],
            'a dropdown'                 => [ 'dropdown', [], $used ],
            'a hierarchy'                => [ 'hierarchy', [], $used ],
            'swatches'                   => [ 'swatch', [], $used ],
            'buttons'                    => [ 'checkbox', [ 'style' => 'buttons' ], $all ],
            'radio buttons'              => [ 'radio', [ 'style' => 'buttons', 'show_empty' => true ], $all ],
            'buttons without the empty'  => [ 'checkbox', [ 'style' => 'buttons', 'show_empty' => false ], $used ],
            'a type that has no buttons' => [ 'dropdown', [ 'style' => 'buttons' ], $used ],
        ];
    }

    /** Only buttons can show a value that no product has, and only when they are told to. */
    #[DataProvider( 'facets' )]
    public function test_it_has_the_values_the_shop_would_show( string $display, array $settings, array $expected ): void {
        self::assertSame( $expected, array_column( $this->run_preview( $display, $settings )['values'], 'value' ) );
    }

    /** WordPress stores an ampersand as an entity. A page turns it back, the admin app would print it as it is. */
    public function test_names_read_as_in_the_shop(): void {
        $out = $this->run_preview( 'checkbox', [ 'style' => 'buttons' ] );

        self::assertSame( [ 'Orin & Sons', 'Alder', 'Tundra & Co' ], array_column( $out['values'], 'label' ) );
        self::assertSame( [ 'Nuts & bolts', 'Boot', 'Sock' ], array_column( $out['items'], 'title' ) );
        self::assertSame( [ 'Orin & Sons', 'Orin & Sons', 'Alder' ], array_column( $out['items'], 'meta' ) );
    }

    public function test_a_stored_word_that_is_no_color_leaves_the_tile_its_letter(): void {
        $this->colors = [ 1 => 'rust', 2 => '#0f766e' ];

        [ $orin, $alder ] = $this->run_preview( 'swatch' )['values'];

        self::assertArrayNotHasKey( 'color', $orin );
        self::assertSame( '#0f766e', $alder['color'] );
    }
}
