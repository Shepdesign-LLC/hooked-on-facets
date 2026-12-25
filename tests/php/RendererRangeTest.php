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
 * The range and date range facets are two boxes under one visible label. A
 * screen reader gets no name from that label, so each box carries its own.
 */
final class RendererRangeTest extends TestCase {

    protected function setUp(): void {
        parent::setUp();
        Monkey\setUp();
        Functions\stubTranslationFunctions();
        Functions\when( 'esc_attr' )->alias( static fn( $s ) => htmlspecialchars( (string) $s, ENT_QUOTES ) );
        Functions\when( 'esc_html' )->alias( static fn( $s ) => htmlspecialchars( (string) $s, ENT_QUOTES ) );
    }

    protected function tearDown(): void {
        Monkey\tearDown();
        parent::tearDown();
    }

    /**
     * @return array<string, array{0: string, 1: string, 2: string[]}>
     */
    public static function displays(): array {
        return [
            'numbers'      => [ 'render_range', 'Price', [ 'Price, minimum', 'Price, maximum' ] ],
            'dates'        => [ 'render_date_range', 'Release date', [ 'Release date, from', 'Release date, to' ] ],
            'quotes'       => [ 'render_range', 'Screen 27"', [ 'Screen 27", minimum', 'Screen 27", maximum' ] ],
            'no label set' => [ 'render_date_range', '', [ 'price, from', 'price, to' ] ],
        ];
    }

    /**
     * @param string[] $names
     */
    #[DataProvider( 'displays' )]
    public function test_every_box_says_which_facet_and_which_end_it_sets( string $method, string $label, array $names ): void {
        $html = ( new \ReflectionMethod( Renderer::class, $method ) )->invoke(
            new Renderer( new Resolver() ),
            [ 'name' => 'price', 'label' => $label ],
            null,
            [ 'type' => 'range', 'min' => 12, 'max' => 140 ]
        );

        $doc = new \DOMDocument();
        $doc->loadHTML( '<?xml encoding="utf-8"?>' . $html, LIBXML_NOERROR );
        $found = [];
        foreach ( $doc->getElementsByTagName( 'input' ) as $input ) {
            $found[] = $input->getAttribute( 'aria-label' );
        }

        self::assertSame( $names, $found );
    }

    /** Without a step the browser calls 19.99 wrong, and a screen reader says so. */
    public function test_a_price_can_have_cents(): void {
        $html = ( new \ReflectionMethod( Renderer::class, 'render_range' ) )->invoke( new Renderer( new Resolver() ), [ 'name' => 'price', 'label' => 'Price' ], [ 'min' => '19.99' ], [ 'type' => 'range', 'min' => 12, 'max' => 140 ] );

        self::assertSame( 2, preg_match_all( '#<input type="number"[^>]* step="any"#', $html ) );
    }
}
