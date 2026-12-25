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
use Mockery;
use Mockery\Adapter\Phpunit\MockeryPHPUnitIntegration;
use PHPUnit\Framework\TestCase;

/**
 * Covers hierarchy-facet rendering edge cases that don't need a live WP.
 * WP escaping/format helpers are stubbed as pass-throughs.
 */
final class RendererHierarchyTest extends TestCase {
    use MockeryPHPUnitIntegration;

    protected function setUp(): void {
        parent::setUp();
        Monkey\setUp();
        Functions\when( 'esc_attr' )->returnArg();
        Functions\when( 'esc_html' )->returnArg();
        Functions\when( 'esc_html_e' )->echoArg();
        Functions\when( 'number_format_i18n' )->returnArg();
        Functions\when( 'checked' )->justReturn( '' );
        // A non-WP_Term return sends every bucket down the "root" branch — enough
        // to exercise the render-row closure without stubbing the WP_Term class.
        Functions\when( 'get_term_by' )->justReturn( false );
        // render_hierarchy's rows now probe PrettyUrls::enabled() per option
        // (pretty-link crawlable-anchor support) — stub get_option() so that
        // resolves to "off" (no permalink_structure) without a live WP.
        Functions\when( 'get_option' )->justReturn( false );
    }

    protected function tearDown(): void {
        Monkey\tearDown();
        parent::tearDown();
    }

    /**
     * Regression: a taxonomy term whose slug is a numeric string ("56") becomes
     * an *integer* array key — PHP coerces numeric-string keys — which was then
     * handed to the render-row closure's `string $slug` parameter. Under
     * strict_types that throws an uncaught TypeError, 500'ing every page that
     * renders the facet. The renderer must tolerate numeric slugs.
     */
    public function test_numeric_term_slug_renders_without_fatal(): void {
        $renderer = new Renderer( new Resolver() );

        $facet = [
            'name'    => 'category',
            'label'   => 'Category',
            'kind'    => 'taxonomy',
            'source'  => 'product_cat',
            'display' => 'hierarchy',
        ];
        $counts = [
            'type'    => 'values',
            'buckets' => [
                [ 'value' => '56', 'display' => 'Fifty-Six', 'count' => 3 ],
                [ 'value' => 'shoes', 'display' => 'Shoes', 'count' => 7 ],
            ],
        ];

        $method = new \ReflectionMethod( Renderer::class, 'render_hierarchy' );
        $method->setAccessible( true );

        $html = $method->invoke( $renderer, $facet, [], $counts );

        self::assertStringContainsString( 'hof-facet-hierarchy', $html );
        self::assertStringContainsString( 'value="56"', $html );
        self::assertStringContainsString( 'value="shoes"', $html );
    }

    /** Outdoor > Boots > Winter boots, Outdoor > Packs, Apparel. */
    private function render_tree( array $selected ): \DOMXPath {
        $terms = [
            'outdoor'      => new \WP_Term( [ 'term_id' => 23, 'slug' => 'outdoor' ] ),
            'boots'        => new \WP_Term( [ 'term_id' => 25, 'slug' => 'boots', 'parent' => 23 ] ),
            'winter-boots' => new \WP_Term( [ 'term_id' => 30, 'slug' => 'winter-boots', 'parent' => 25 ] ),
            'packs'        => new \WP_Term( [ 'term_id' => 24, 'slug' => 'packs', 'parent' => 23 ] ),
            'apparel'      => new \WP_Term( [ 'term_id' => 26, 'slug' => 'apparel' ] ),
        ];
        $by_id = array_column( $terms, null, 'term_id' );
        Functions\when( 'get_term_by' )->alias( static fn( $field, $slug ) => $terms[ $slug ] );
        Functions\when( 'get_term' )->alias( static fn( $id ) => $by_id[ $id ] );

        $buckets = [];
        foreach ( [ 'outdoor' => 8, 'boots' => 4, 'packs' => 4, 'apparel' => 4, 'winter-boots' => 1 ] as $slug => $count ) {
            $buckets[] = [ 'value' => $slug, 'display' => ucfirst( $slug ), 'count' => $count ];
        }
        $facet = [ 'name' => 'category', 'label' => 'Category', 'kind' => 'taxonomy', 'source' => 'product_cat', 'display' => 'hierarchy' ];
        $html  = ( new \ReflectionMethod( Renderer::class, 'render_hierarchy' ) )
            ->invoke( new Renderer( new Resolver() ), $facet, $selected, [ 'type' => 'values', 'buckets' => $buckets ] );

        $doc = new \DOMDocument();
        $doc->loadHTML( '<?xml encoding="utf-8"?>' . $html, LIBXML_NOERROR );
        return new \DOMXPath( $doc );
    }

    /** @return string[] values of the branches that are open */
    private static function open_branches( \DOMXPath $dom ): array {
        $open = [];
        foreach ( $dom->query( '//details[@open]/summary//input' ) as $input ) {
            $open[] = $input->getAttribute( 'value' );
        }
        return $open;
    }

    public function test_children_nest_under_their_parent(): void {
        $dom = $this->render_tree( [] );

        self::assertSame( 2, $dom->query( '//ul[contains(@class,"hof-hierarchy-tree")]/li' )->length );
        self::assertSame( 1, $dom->query( '//input[@value="outdoor"]/ancestor::details//input[@value="boots"]/ancestor::details[1]//input[@value="winter-boots"]' )->length );
        self::assertSame( '8', $dom->query( '//*[@data-hof-count="outdoor"]' )->item( 0 )->textContent );
    }

    public function test_a_selected_child_opens_every_branch_above_it(): void {
        self::assertSame( [], self::open_branches( $this->render_tree( [] ) ) );
        self::assertSame( [ 'outdoor' ], self::open_branches( $this->render_tree( [ 'packs' ] ) ) );
        self::assertSame( [ 'outdoor', 'boots' ], self::open_branches( $this->render_tree( [ 'winter-boots' ] ) ) );
        self::assertSame( [], self::open_branches( $this->render_tree( [ 'apparel' ] ) ) );
    }
}
