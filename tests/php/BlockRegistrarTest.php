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
use HookedOnFacets\Frontend\BlockRegistrar;
use HookedOnFacets\Indexer;
use HookedOnFacets\Routing\FilterState;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * The hof/facet block: its own settings on the store, and an editor preview
 * that looks like the store and explains itself when there is nothing to see.
 */
final class BlockRegistrarTest extends TestCase {

    /** @var array<string, string> Stylesheets enqueued, handle => URL. */
    private array $styles = [];

    protected function setUp(): void {
        parent::setUp();
        Monkey\setUp();
        defined( 'HOF_PLUGIN_URL' ) || define( 'HOF_PLUGIN_URL', 'https://store.test/plugin/' );

        Functions\stubTranslationFunctions();
        Functions\stubEscapeFunctions();
        Functions\when( 'esc_attr_e' )->alias( static function ( $s ) { echo $s; } );
        Functions\when( 'sanitize_key' )->alias( static fn( $s ) => (string) preg_replace( '/[^a-z0-9_\-]/', '', strtolower( (string) $s ) ) );
        Functions\when( 'get_option' )->alias( static fn( $name, $default = false ) => $name === Indexer::OPTION_FACETS ? [
            [ 'name' => 'find', 'label' => 'Find a hook', 'kind' => 'field', 'source' => 'post_title', 'display' => 'search' ],
            [ 'name' => 'pages', 'label' => 'Pages', 'kind' => 'view', 'source' => '', 'display' => 'pagination' ],
            [ 'name' => 'deck', 'label' => 'Deck', 'kind' => 'taxonomy', 'source' => 'pa_color', 'display' => 'swiper' ],
        ] : $default );
        // What WordPress makes of a wide block with a class, plus what it is given.
        Functions\when( 'get_block_wrapper_attributes' )->alias(
            static fn( array $extra = [] ) => 'class="wp-block-hof-facet alignwide sale"' . ( isset( $extra['id'] ) ? ' id="' . $extra['id'] . '"' : '' )
        );
        Functions\when( 'wp_enqueue_style' )->alias( function ( string $handle, string $src ): void {
            $this->styles[ $handle ] = $src;
        } );
        FilterState::reset();
    }

    protected function tearDown(): void {
        FilterState::reset();
        Monkey\tearDown();
        parent::tearDown();
    }

    // ── on the store ──────────────────────────────────────────────────────

    public function test_the_store_shows_the_facet_with_the_blocks_own_settings(): void {
        $html = $this->block( [ 'facetName' => 'find', 'anchor' => 'search' ] );

        self::assertMatchesRegularExpression( '#^<div class="wp-block-hof-facet alignwide sale" id="search">\s*<div class="hof-facet #', $html );
        self::assertStringContainsString( 'data-hof-facet="find"', $html );
        self::assertMatchesRegularExpression( '#</div>\s*</div>$#', $html );
    }

    public function test_a_block_without_an_anchor_has_no_id(): void {
        self::assertStringNotContainsString( 'id="', $this->block( [ 'facetName' => 'find' ] ) );
    }

    /**
     * @return array<string, array{0: string, 1: string}>
     */
    public static function emptyBlocks(): array {
        return [
            'no facet chosen'       => [ '', 'Enter a facet slug' ],
            'no facet by that name' => [ 'fnid', 'No saved facet has the slug "fnid"' ],
            'a type that needs Pro' => [ 'deck', 'part of Pro' ],
            'one page of results'   => [ 'pages', 'more than one page' ],
        ];
    }

    #[DataProvider( 'emptyBlocks' )]
    public function test_shoppers_see_neither_a_message_nor_an_empty_box( string $slug, string $reason ): void {
        $html = $this->block( [ 'facetName' => $slug, 'anchor' => 'search' ] );

        // Page numbers may come with the next filter, so they have their place.
        // The stylesheet hides the box around them as long as there are none.
        $slug === 'pages'
            ? self::assertMatchesRegularExpression( '#^<div class="wp-block-hof-facet [^>]*>\s*<nav [^>]*data-hof-facet="pages"[^>]* hidden></nav>\s*</div>$#', $html )
            : self::assertSame( '', $html );
    }

    // ── in the editor ─────────────────────────────────────────────────────

    #[DataProvider( 'emptyBlocks' )]
    public function test_an_empty_preview_says_why( string $slug, string $reason ): void {
        self::assertStringContainsString(
            htmlspecialchars( $reason, ENT_QUOTES ),
            $this->block( [ 'facetName' => $slug, 'isPreview' => true ] )
        );
    }

    public function test_the_preview_leaves_the_blocks_settings_to_the_editor(): void {
        $html = $this->block( [ 'facetName' => 'find', 'isPreview' => true ] );

        self::assertStringStartsWith( '<div class="hof-facet ', trim( $html ) );
        self::assertStringNotContainsString( 'alignwide', $html, 'The editor draws them already; twice would double the spacing.' );
    }

    public function test_the_preview_may_send_every_attribute_it_uses(): void {
        $block = json_decode( (string) file_get_contents( HOF_PLUGIN_DIR . 'integrations/gutenberg/blocks/facet/block.json' ), true );

        // WordPress refuses a preview with an attribute block.json leaves out,
        // and before 7.0 it doesn't save an anchor that isn't declared.
        self::assertSame(
            [ 'facetName' => 'string', 'anchor' => 'string', 'isPreview' => 'boolean' ],
            array_column( array_map( static fn( $k, $v ) => [ $k, $v['type'] ], array_keys( $block['attributes'] ), $block['attributes'] ), 1, 0 )
        );
    }

    public function test_the_editor_loads_the_stylesheets_of_the_store(): void {
        Functions\when( 'is_admin' )->justReturn( true );
        $registrar = $this->registrar();
        $registrar->register_hooks();
        self::assertNotFalse( has_action( 'enqueue_block_assets', [ $registrar, 'enqueue_editor_styles' ] ), 'The hook WordPress runs for the editor canvas.' );

        $registrar->enqueue_editor_styles();
        self::assertSame( [
            'hof-public-' . md5( 'css/public.css' ) => HOF_PLUGIN_URL . 'assets/dist/css/public.css',
            'hof-public-' . md5( 'css/shared.css' ) => HOF_PLUGIN_URL . 'assets/dist/css/shared.css',
        ], $this->styles );
    }

    public function test_the_store_and_an_unbuilt_plugin_load_nothing_here(): void {
        Functions\when( 'is_admin' )->justReturn( false );
        $this->registrar()->enqueue_editor_styles();

        Functions\when( 'is_admin' )->justReturn( true );
        $this->registrar( __DIR__ . '/no-build/' )->enqueue_editor_styles();

        self::assertSame( [], $this->styles );
    }

    // ── helpers ───────────────────────────────────────────────────────────

    /**
     * @param array<string, mixed> $attributes
     */
    private function block( array $attributes ): string {
        return $this->registrar()->render_facet_block( $attributes );
    }

    private function registrar( string $dist = __DIR__ . '/../fixtures/dist/' ): BlockRegistrar {
        $renderer = new Renderer( new Resolver() );
        // An index with no counts, so nothing here needs a database.
        ( new \ReflectionProperty( Renderer::class, 'resolve_cache' ) )->setValue( $renderer, [ 'counts' => [] ] );
        return new BlockRegistrar( $renderer, $dist );
    }
}
