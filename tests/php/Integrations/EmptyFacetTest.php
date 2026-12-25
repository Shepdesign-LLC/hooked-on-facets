<?php
/**
 * @package HookedOnFacets\Tests\Integrations
 */

declare(strict_types=1);

namespace HookedOnFacets\Tests\Integrations;

use Brain\Monkey;
use Brain\Monkey\Filters;
use Brain\Monkey\Functions;
use HookedOnFacets\Facets\Displays;
use HookedOnFacets\Facets\Renderer;
use HookedOnFacets\Filter\IdResolver;
use HookedOnFacets\Filter\Resolver;
use HookedOnFacets\Indexer;
use HookedOnFacets\Integrations\Breakdance;
use HookedOnFacets\Integrations\EmptyFacet;
use HookedOnFacets\Plugin;
use Mockery;
use Mockery\Adapter\Phpunit\MockeryPHPUnitIntegration;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * An empty facet explains itself inside a page builder's editor, in the same
 * words everywhere, and stays silent on the store.
 */
final class EmptyFacetTest extends TestCase {
    use MockeryPHPUnitIntegration;

    protected function setUp(): void {
        parent::setUp();
        Monkey\setUp();
        Functions\stubTranslationFunctions();
        Functions\stubEscapeFunctions();
        Functions\when( 'sanitize_key' )->alias( static fn( $s ) => (string) preg_replace( '/[^a-z0-9_\-]/', '', strtolower( (string) $s ) ) );
        Functions\when( 'get_option' )->alias( static fn( $name, $default = false ) => $name === Indexer::OPTION_FACETS ? [
            [ 'name' => 'brand', 'display' => 'checkbox' ],
            [ 'name' => 'deck', 'display' => 'swiper' ],
            [ 'name' => 'pages', 'kind' => 'view', 'display' => 'pagination' ],
        ] : $default );
        Functions\when( 'wp_cache_get' )->justReturn( false );
        Functions\when( 'get_transient' )->justReturn( false );
        Functions\when( 'set_transient' )->justReturn( true );
        Functions\when( 'wp_cache_set' )->justReturn( true );
        $GLOBALS['wpdb']         = Mockery::mock()->shouldIgnoreMissing( [] ); // An index with nothing in it.
        $GLOBALS['wpdb']->prefix = 'wp_';
        $GLOBALS['wpdb']->dbh    = (object) []; // Without a connection every query would have failed.
    }

    protected function tearDown(): void {
        unset( $GLOBALS['wpdb'] );
        $_POST                         = [];
        \Elementor\Plugin::$edit_mode = false;
        \ET_Builder_Module::reset();
        Monkey\tearDown();
        parent::tearDown();
    }

    // ── the message ───────────────────────────────────────────────────────

    /**
     * @return array<string, array{0: string, 1: string}>
     */
    public static function reasons(): array {
        return [
            'no slug yet'          => [ '', 'Enter a facet slug to see the facet here.' ],
            'a slug nothing has'   => [ 'brnad', 'No saved facet has the slug &quot;brnad&quot;. Check the slug on the Facets screen.' ],
            'a type that is Pro'   => [ 'deck', 'This facet type is part of Pro. The facet shows up once Pro is active on your site.' ],
            'one page of results'  => [ 'pages', 'Page links show up on your site when there is more than one page of results.' ],
            'nothing in the index' => [ 'brand', 'This facet has nothing to show here yet.' ],
        ];
    }

    #[DataProvider( 'reasons' )]
    public function test_the_message_says_why_there_is_no_facet( string $slug, string $reason ): void {
        self::assertStringContainsString( '>' . $reason . '</p>', EmptyFacet::notice( $slug ) );
    }

    public function test_an_active_pro_is_not_blamed_for_an_empty_facet(): void {
        Filters\expectApplied( 'hof_available_displays' )->andReturn( array_merge( Displays::FREE, Displays::SIGNATURE ) );

        self::assertStringContainsString( 'nothing to show here yet', EmptyFacet::notice( 'deck' ) );
    }

    // ── in each builder ───────────────────────────────────────────────────

    /**
     * @return array<string, array{0: string, 1: string, 2: string}>
     */
    public static function builders(): array {
        $all = [];
        foreach ( [ 'bricks', 'elementor', 'divi', 'breakdance' ] as $builder ) {
            $all[ "{$builder}, no slug yet" ]        = [ $builder, '', 'Enter a facet slug' ];
            $all[ "{$builder}, a slug nothing has" ] = [ $builder, 'brnad', 'No saved facet has the slug' ];
            $all[ "{$builder}, one page of results" ] = [ $builder, 'pages', 'when there is more than one page' ];
        }
        return $all;
    }

    #[DataProvider( 'builders' )]
    public function test_an_empty_facet_explains_itself_in_the_editor_and_never_to_shoppers( string $builder, string $slug, string $reason ): void {
        // Divi and Breakdance draw their editor with background requests. A
        // visitor can send one too, but may not edit.
        $_POST['action'] = 'breakdance_server_side_render';
        Functions\when( 'wp_doing_ajax' )->justReturn( true );
        self::assertStringContainsString( $reason, $this->draw( $builder, $slug, in_editor: true ), 'in the editor' );
        self::assertSame( '', $this->visible( $this->draw( $builder, $slug, in_editor: false ) ), 'a request like the editor sends, from a visitor' );

        $_POST = [];
        Functions\when( 'wp_doing_ajax' )->justReturn( false );
        self::assertSame( '', $this->visible( $this->draw( $builder, $slug, in_editor: false ) ), 'a page of the store' );
    }

    /** Page numbers are there without being seen, and may get something to show once a filter is taken off. */
    private function visible( string $html ): string {
        return trim( (string) preg_replace( '#<nav [^>]*data-hof-facet="pages"[^>]* hidden></nav>#', '', strip_tags( $html, '<nav><p>' ) ) );
    }

    public function test_what_is_set_on_the_bricks_element_reaches_the_page(): void {
        self::assertStringStartsWith( '<div class="brxe-test _root"><', $this->draw( 'bricks', 'brnad', in_editor: true ) );
    }

    /**
     * What a builder prints for its Hooked Facet with this slug.
     */
    private function draw( string $builder, string $slug, bool $in_editor ): string {
        Plugin::instance()->bind( Renderer::class, static fn() => new Renderer( new Resolver() ) );
        Functions\when( 'current_user_can' )->justReturn( $in_editor );
        Functions\when( 'bricks_is_builder_call' )->justReturn( $in_editor );
        Functions\when( 'bricks_is_builder' )->justReturn( false );
        \Elementor\Plugin::$edit_mode = $in_editor;

        ob_start();
        switch ( $builder ) {
            case 'bricks':
                require_once HOF_PLUGIN_DIR . 'integrations/bricks/elements/facet.php';
                $element           = new \HookedOnFacets\Integrations\Bricks\FacetElement();
                $element->settings = [ 'facet_name' => $slug ];
                $element->render();
                break;

            case 'elementor':
                require_once HOF_PLUGIN_DIR . 'integrations/elementor/widgets/facet.php';
                $widget           = new \HookedOnFacets\Integrations\Elementor\FacetWidget();
                $widget->settings = [ 'facet_name' => $slug ];
                ( new \ReflectionMethod( $widget, 'render' ) )->invoke( $widget );
                break;

            case 'divi':
                require_once HOF_PLUGIN_DIR . 'integrations/divi/modules/facet.php';
                $module        = new \HookedOnFacets\Integrations\Divi\FacetModule();
                $module->props = [ 'facet_name' => $slug ];
                echo $module->render( [], null, '' );
                break;

            case 'breakdance':
                // Placement is the shortcode, so this follows its output.
                echo ( new Breakdance( Mockery::mock( IdResolver::class ) ) )->explain_empty_facet(
                    $slug === '' ? '' : Plugin::instance()->make( Renderer::class )->render( $slug ),
                    'hof_facet',
                    $slug === '' ? '' : [ 'name' => $slug ]
                );
                break;
        }
        return (string) ob_get_clean();
    }
}
