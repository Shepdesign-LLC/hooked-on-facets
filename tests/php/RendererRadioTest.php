<?php
/**
 * @package HookedOnFacets\Tests
 */

declare(strict_types=1);

namespace HookedOnFacets\Tests;

use Brain\Monkey;
use Brain\Monkey\Functions;
use HookedOnFacets\Facets\Renderer;
use HookedOnFacets\Filter\Resolver;
use PHPUnit\Framework\TestCase;

/**
 * Of the radio buttons with one name, a browser lets one be on. So the name
 * decides which of them are one question.
 */
final class RendererRadioTest extends TestCase {

    protected function setUp(): void {
        parent::setUp();
        Monkey\setUp();
        Functions\stubTranslationFunctions();
        Functions\stubEscapeFunctions();
        Functions\when( 'number_format_i18n' )->alias( static fn( $n ) => (string) $n );
        Functions\when( 'checked' )->alias( static function ( $on ) { echo $on ? 'checked' : ''; } );
        Functions\when( 'get_option' )->alias( static fn( $name, $default = false ) => $default );
    }

    protected function tearDown(): void {
        Monkey\tearDown();
        parent::tearDown();
    }

    /** With one name, picking a brand in the drawer would clear it in the sidebar. */
    public function test_each_copy_of_a_facet_is_a_question_of_its_own(): void {
        $renderer = new Renderer( new Resolver() );
        $names    = static function ( string $facet ) use ( $renderer ): array {
            $html = ( new \ReflectionMethod( Renderer::class, 'render_radio' ) )->invoke(
                $renderer,
                [ 'name' => $facet, 'label' => 'Pick one' ],
                [],
                [ 'type' => 'values', 'buckets' => [ [ 'value' => 'alder', 'display' => 'Alder', 'count' => 3 ] ] ]
            );
            preg_match_all( '/type="radio"\s+name="([^"]+)"/', $html, $m );
            return $m[1];
        };

        self::assertSame( [ 'hof[brand]', 'hof[brand]' ], $names( 'brand' ), '"Any" and Alder' );
        self::assertSame( [ 'hof[brand][2]', 'hof[brand][2]' ], $names( 'brand' ) );
        self::assertSame( [ 'hof[size]', 'hof[size]' ], $names( 'size' ) );
    }
}
