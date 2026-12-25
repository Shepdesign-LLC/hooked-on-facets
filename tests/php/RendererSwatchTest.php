<?php
/**
 * @package HookedOnFacets\Tests
 */

declare(strict_types=1);

namespace HookedOnFacets\Tests;

use Brain\Monkey;
use Brain\Monkey\Functions;
use HookedOnFacets\Admin\SwatchTermFields;
use HookedOnFacets\Facets\Renderer;
use HookedOnFacets\Filter\Resolver;
use PHPUnit\Framework\TestCase;

/**
 * The swatches in tests/fixtures/swatches.json are what this class prints.
 * The script that updates them in place is tested against that file
 * (tests/js/refresh.test.js): with markup made up for the test it passed while
 * no number on a real page ever changed.
 */
final class RendererSwatchTest extends TestCase {

    private const FIXTURE = __DIR__ . '/../fixtures/swatches.json';

    protected function setUp(): void {
        parent::setUp();
        Monkey\setUp();
        Functions\stubTranslationFunctions();
        Functions\stubEscapeFunctions();
        Functions\when( 'number_format_i18n' )->alias( static fn( $n ) => (string) $n );
        Functions\when( 'checked' )->alias( static function ( $is ) {
            echo $is ? 'checked="checked"' : '';
        } );
        Functions\when( 'is_wp_error' )->justReturn( false );
        Functions\when( 'update_termmeta_cache' )->justReturn( [] );
        Functions\when( 'get_term_meta' )->justReturn( '' );
        Functions\when( 'get_option' )->justReturn( false );
        Functions\when( 'get_terms' )->alias( static fn( $args ) => array_map(
            static fn( $slug, $i ) => new \WP_Term( [ 'term_id' => $i + 1, 'slug' => $slug ] ),
            $args['slug'],
            array_keys( $args['slug'] )
        ) );
    }

    protected function tearDown(): void {
        Monkey\tearDown();
        parent::tearDown();
    }

    public function test_the_fixture_is_what_a_page_contains(): void {
        $states = json_decode( (string) file_get_contents( self::FIXTURE ), true, 512, JSON_THROW_ON_ERROR );
        self::assertNotEmpty( $states );

        foreach ( $states as $name => $state ) {
            self::assertSame( $state['html'], $this->swatches( $state['buckets'], $state['selected'] ), $name );
        }
    }

    /** "Hook" alone says little. The other facets with options have a legend. */
    public function test_a_screen_reader_hears_what_the_swatches_are_for(): void {
        foreach ( [ [ [ 'hook', 'Hook', 3 ] ], [] ] as $buckets ) {
            self::assertMatchesRegularExpression( '#^<div class="hof-facet hof-facet-swatch hof-facet--color" [^>]*role="group" aria-label="Color">#', $this->swatches( $buckets, [] ) );
        }
    }

    /** Version 2.0.0 stored any word as the color of a term. A browser draws nothing for it. */
    public function test_a_word_that_is_no_color_leaves_the_tile_its_letter(): void {
        $tile = function ( string $stored ): array {
            Functions\when( 'get_term_meta' )->alias( static fn( $id, $key ) => $key === SwatchTermFields::META_COLOR ? $stored : '' );
            $html = $this->swatches( [ [ 'rust', 'Rust', 9 ] ], [] );
            preg_match( '#--hof-swatch-color: ([^;]*);#', $html, $color );
            return [ $color[1] ?? '', str_contains( $html, '>R<' ) ];
        };

        self::assertSame( [ '', true ], $tile( 'rust' ) );
        self::assertSame( [ '#B7410E', false ], $tile( 'B7410E' ) );
        self::assertSame( [ 'tomato', false ], $tile( 'tomato' ) );
    }

    /** A chosen color without a match is there to be taken back. */
    public function test_a_color_without_a_match_is_the_smallest_and_moves_no_other(): void {
        $sizes = function ( array ...$buckets ): array {
            preg_match_all( '#--hof-swatch-weight: ([\d.]+)#', $this->swatches( $buckets, [ 'moss' ] ), $m );
            return array_map( 'floatval', $m[1] );
        };

        self::assertSame( [ 1.0, 0.0 ], $sizes( [ 'rust', 'Rust', 9 ], [ 'hook', 'Hook', 4 ] ) );
        self::assertSame( [ 1.0, 0.0, 0.0 ], $sizes( [ 'rust', 'Rust', 9 ], [ 'hook', 'Hook', 4 ], [ 'moss', 'Moss', 0 ] ) );
        self::assertSame( [ 1.0, 0.0 ], $sizes( [ 'rust', 'Rust', 9 ], [ 'moss', 'Moss', 0 ] ) );
        self::assertSame( [ 0.0 ], $sizes( [ 'moss', 'Moss', 0 ] ) );
    }

    /**
     * @param array<int, array{0: string, 1: string, 2: int}> $buckets
     * @param string[]                                        $selected
     */
    private function swatches( array $buckets, array $selected ): string {
        $facet  = [ 'name' => 'color', 'label' => 'Color', 'kind' => 'taxonomy', 'source' => 'pa_color', 'display' => 'swatch' ];
        $counts = [ 'type' => 'values', 'buckets' => array_map( static fn( $b ) => array_combine( [ 'value', 'display', 'count' ], $b ), $buckets ) ];
        $html   = ( new \ReflectionMethod( Renderer::class, 'render_swatch' ) )->invoke( new Renderer( new Resolver() ), $facet, $selected, $counts );

        return trim( (string) preg_replace( '/\s+/', ' ', Renderer::with_facet_class( $html, 'color' ) ) );
    }
}
