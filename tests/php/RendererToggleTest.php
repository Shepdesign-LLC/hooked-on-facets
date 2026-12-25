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
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * A toggle is one checkbox that looks like a switch. The storefront script reads
 * the value it filters by from the facet, and without the script the checkbox
 * is what a form would send.
 */
final class RendererToggleTest extends TestCase {

    protected function setUp(): void {
        parent::setUp();
        Monkey\setUp();
        Functions\stubTranslationFunctions();
        Functions\when( 'esc_attr' )->alias( static fn( $s ) => htmlspecialchars( (string) $s, ENT_QUOTES ) );
        Functions\when( 'esc_html' )->alias( static fn( $s ) => htmlspecialchars( (string) $s, ENT_QUOTES ) );
        Functions\when( 'checked' )->alias( static function ( $on ): void { echo $on ? 'checked' : ''; } );
    }

    protected function tearDown(): void {
        Monkey\tearDown();
        parent::tearDown();
    }

    /**
     * @return array<string, array{0: array<string, string>, 1: string[], 2: string, 3: bool, 4: string}>
     */
    public static function switches(): array {
        $stock = [ 'true_value' => 'instock', 'on_label' => 'In stock only', 'off_label' => 'All products' ];

        return [
            'off'                      => [ $stock, [], 'instock', false, 'All products' ],
            'on'                       => [ $stock, [ 'instock' ], 'instock', true, 'In stock only' ],
            'off, for another value'   => [ $stock, [ 'outofstock' ], 'instock', false, 'All products' ],
            'off, as it comes'         => [ [], [], '1', false, 'Off' ],
            'on, as it comes'          => [ [], [ '1' ], '1', true, 'Availability' ],
        ];
    }

    /**
     * @param array<string, string> $settings
     * @param string[]              $selected
     */
    #[DataProvider( 'switches' )]
    public function test_a_switch_shows_whether_it_is_on_and_what_that_means( array $settings, array $selected, string $value, bool $on, string $says ): void {
        $html = ( new \ReflectionMethod( Renderer::class, 'render_toggle' ) )->invoke(
            new Renderer( new Resolver() ),
            [ 'name' => 'stock', 'label' => 'Availability', 'settings' => $settings ],
            $selected
        );

        $doc = new \DOMDocument();
        $doc->loadHTML( '<?xml encoding="utf-8"?>' . $html, LIBXML_NOERROR );
        $page  = new \DOMXPath( $doc );
        $facet = $page->query( '//div[@data-hof-facet="stock"][@data-hof-display="toggle"]' )->item( 0 );
        $box   = $page->query( '//label//input[@type="checkbox"][@data-hof-toggle]' )->item( 0 );

        self::assertSame( $value, $facet?->getAttribute( 'data-hof-true-value' ) );
        self::assertSame( [ 'hof[stock]', $value, $on ], [ $box?->getAttribute( 'name' ), $box?->getAttribute( 'value' ), $box?->hasAttribute( 'checked' ) ] );
        self::assertSame( [ 'Availability', $says ], array_map( static fn( string $part ) => $page->query( '//label//*[@class="hof-toggle-text-' . $part . '"]' )->item( 0 )?->textContent, [ 'main', 'state' ] ) );
    }
}
