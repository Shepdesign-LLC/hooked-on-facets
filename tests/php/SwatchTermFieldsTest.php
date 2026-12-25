<?php
/**
 * @package HookedOnFacets\Tests
 */

declare(strict_types=1);

namespace HookedOnFacets\Tests;

use Brain\Monkey;
use Brain\Monkey\Actions;
use Brain\Monkey\Functions;
use HookedOnFacets\Admin\SwatchTermFields;
use HookedOnFacets\Indexer;
use Mockery\Adapter\Phpunit\MockeryPHPUnitIntegration;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * The swatch color and image fields on the term screens: which taxonomies get
 * them, and what saving does to the colors already there.
 */
final class SwatchTermFieldsTest extends TestCase {
    use MockeryPHPUnitIntegration;

    /** @var array<int, array<string, mixed>> Saved facets. */
    private array $facets = [];

    /** @var array<string, string> Registered taxonomy => the post type it belongs to. */
    private array $taxonomies = [];

    /** @var array<string, mixed> Meta of the one term these tests save. */
    private array $meta = [];

    protected function setUp(): void {
        parent::setUp();
        Monkey\setUp();
        $_GET             = [];
        $_POST            = [];
        $this->facets     = [];
        $this->taxonomies = [];
        $this->meta       = [];

        Functions\when( 'get_option' )->alias( fn( $name, $default = false ) => $name === Indexer::OPTION_FACETS ? $this->facets : $default );
        Functions\when( 'taxonomy_exists' )->alias( fn( $tax ) => isset( $this->taxonomies[ $tax ] ) );
        Functions\when( 'get_object_taxonomies' )->alias( fn( $type ) => array_keys( $this->taxonomies, $type, true ) );
        Functions\when( 'wp_unslash' )->returnArg();
        Functions\when( 'sanitize_text_field' )->alias( static fn( $s ) => trim( (string) $s ) );
        Functions\when( 'sanitize_key' )->alias( static fn( $s ) => preg_replace( '/[^a-z0-9_\-]/', '', strtolower( (string) $s ) ) );
        Functions\when( 'absint' )->alias( static fn( $n ) => abs( (int) $n ) );
        // As in wp-includes/formatting.php.
        Functions\when( 'sanitize_hex_color' )->alias( static fn( $c ) => preg_match( '|^#([A-Fa-f0-9]{3}){1,2}$|', (string) $c ) ? $c : null );
        Functions\when( 'maybe_hash_hex_color' )->alias( static fn( $c ) => preg_match( '|^#?(([A-Fa-f0-9]{3}){1,2})$|', (string) $c, $m ) ? '#' . $m[1] : $c );

        Functions\when( 'wp_verify_nonce' )->justReturn( 1 );
        Functions\when( 'current_user_can' )->justReturn( true );
        Functions\when( 'get_term' )->alias( static fn( $id ) => new \WP_Term( [ 'term_id' => (int) $id, 'taxonomy' => 'pa_color' ] ) );
        Functions\when( 'get_taxonomy' )->justReturn( (object) [ 'cap' => (object) [ 'edit_terms' => 'manage_categories' ] ] );
        Functions\when( 'update_term_meta' )->alias( function ( $id, $key, $value ): bool {
            $this->meta[ $key ] = $value;
            return true;
        } );
        Functions\when( 'get_term_meta' )->alias( fn( $id, $key ) => $this->meta[ $key ] ?? '' );
        Functions\when( 'delete_term_meta' )->alias( function ( $id, $key ): bool {
            unset( $this->meta[ $key ] );
            return true;
        } );
    }

    protected function tearDown(): void {
        $_GET  = [];
        $_POST = [];
        Monkey\tearDown();
        parent::tearDown();
    }

    // ── which term screens get the fields ─────────────────────────────────

    public function test_an_attribute_registered_after_the_plugin_boots_gets_the_fields(): void {
        $this->facets = [ self::swatchFacet( 'pa_color' ) ];

        $this->boot( [ 'pa_color' => 'product' ] );

        $this->assertHasFields( 'pa_color' );
    }

    public function test_every_product_attribute_gets_the_fields_before_a_facet_exists(): void {
        $this->boot( [ 'pa_color' => 'product', 'pa_цвет' => 'product', 'product_cat' => 'product', 'category' => 'post' ] );

        $this->assertHasFields( 'pa_color' );
        $this->assertHasFields( 'pa_цвет' );
        self::assertFalse( Actions\has( 'product_cat_add_form_fields' ), 'Categories stay as they are until a swatch facet reads them.' );
        self::assertFalse( Actions\has( 'category_add_form_fields' ) );
    }

    /**
     * Both draw the color and the image of a term.
     *
     * @return array<string, array{0: string}>
     */
    public static function displaysWithSwatches(): array {
        return [ 'fluid swatches' => [ 'swatch' ], 'a swipe deck' => [ 'swiper' ] ];
    }

    #[DataProvider( 'displaysWithSwatches' )]
    public function test_any_other_taxonomy_gets_the_fields_once_a_facet_draws_its_swatches( string $display ): void {
        $this->facets = [
            [ 'display' => $display ] + self::swatchFacet( 'fabric' ),
            [ 'name' => 'topic', 'kind' => 'taxonomy', 'source' => 'category', 'display' => 'checkbox' ],
        ];

        $this->boot( [ 'fabric' => 'guide', 'category' => 'post' ] );

        $this->assertHasFields( 'fabric' );
        self::assertFalse( Actions\has( 'category_add_form_fields' ) );
    }

    // ── the image picker ──────────────────────────────────────────────────

    /**
     * @return array<string, array{0: string, 1: bool}>
     */
    public static function termScreens(): array {
        return [
            'an attribute'                   => [ 'pa_color', true ],
            'an attribute in another script' => [ 'pa_цвет', true ],
            'a taxonomy without the fields'  => [ 'product_cat', false ],
        ];
    }

    #[DataProvider( 'termScreens' )]
    public function test_the_image_picker_loads_where_the_fields_are( string $taxonomy, bool $loads ): void {
        $this->facets     = [ self::swatchFacet( 'pa_color' ), self::swatchFacet( 'pa_цвет' ) ];
        $this->taxonomies = [ 'pa_color' => 'product', 'pa_цвет' => 'product', 'product_cat' => 'product' ];
        $_GET['taxonomy'] = $taxonomy;
        Functions\when( 'get_current_screen' )->justReturn( (object) [ 'taxonomy' => $taxonomy ] );
        Functions\stubs( [ '__' => null, 'wp_json_encode' => static fn( $v ) => json_encode( $v ) ] );
        Functions\stubs( [ 'wp_register_script', 'wp_enqueue_script', 'wp_add_inline_script', 'wp_register_style', 'wp_enqueue_style', 'wp_add_inline_style' ] );
        Functions\expect( 'wp_enqueue_media' )->times( $loads ? 1 : 0 );

        ( new SwatchTermFields() )->maybe_enqueue_media( 'edit-tags.php' );
    }

    // ── saving a color ────────────────────────────────────────────────────

    /**
     * @return array<string, array{0: string, 1: string}>
     */
    public static function colors(): array {
        return [
            'with the #'           => [ '#0f766e', '#0f766e' ],
            'without the #'        => [ '0f766e', '#0f766e' ],
            'short, without the #' => [ 'ABC', '#ABC' ],
            'a color name'         => [ 'Navy', 'navy' ],
        ];
    }

    #[DataProvider( 'colors' )]
    public function test_a_color_is_saved_with_or_without_the_hash( string $typed, string $saved ): void {
        $this->save( [ 'hof_swatch_color' => $typed ] );

        self::assertSame( $saved, $this->meta[ SwatchTermFields::META_COLOR ] ?? null );
    }

    /**
     * @return array<string, array{0: string}>
     */
    public static function noColors(): array {
        return [ 'a digit short' => [ '#0f76' ], 'a word that is no color' => [ 'rust' ], 'two words' => [ 'dark red' ] ];
    }

    #[DataProvider( 'noColors' )]
    public function test_an_invalid_color_keeps_the_saved_one( string $typed ): void {
        $this->meta = [ SwatchTermFields::META_COLOR => '#0f766e' ];

        $this->save( [ 'hof_swatch_color' => $typed ] );

        self::assertSame( '#0f766e', $this->meta[ SwatchTermFields::META_COLOR ] ?? null );
    }

    /** With no color the tile shows the first letter of the name; with one no browser knows it stays empty. */
    public function test_a_word_that_is_no_color_leaves_the_tile_its_letter(): void {
        $this->save( [ 'hof_swatch_color' => 'rust' ] );
        self::assertArrayNotHasKey( SwatchTermFields::META_COLOR, $this->meta );

        $this->meta = [ SwatchTermFields::META_COLOR => 'rgb(1 2 3)' ]; // the field takes none, but a script can set one
        $this->save( [ 'hof_swatch_color' => 'rgb(1 2 3)' ] );
        self::assertSame( 'rgb(1 2 3)', $this->meta[ SwatchTermFields::META_COLOR ] ?? null );

        $this->meta = [ SwatchTermFields::META_COLOR => 'rust' ]; // 2.0.0 took any word
        $this->save( [ 'hof_swatch_color' => 'rust' ] );
        self::assertArrayNotHasKey( SwatchTermFields::META_COLOR, $this->meta );
    }

    public function test_emptying_the_field_removes_the_color(): void {
        $this->meta = [ SwatchTermFields::META_COLOR => '#0f766e' ];

        $this->save( [ 'hof_swatch_color' => ' ' ] );

        self::assertArrayNotHasKey( SwatchTermFields::META_COLOR, $this->meta );
    }

    #[DataProvider( 'saves_to_refuse' )]
    public function test_a_save_without_permission_changes_nothing( array $sent, bool $may_edit ): void {
        Functions\when( 'wp_verify_nonce' )->alias( static fn( $nonce, $action ) => $nonce === 'nonce' && $action === 'hof_swatch_term_meta' ? 1 : false );
        Functions\when( 'current_user_can' )->alias( static fn( $right ) => $may_edit && $right === 'manage_categories' );
        $saved      = [ SwatchTermFields::META_COLOR => '#0f766e', SwatchTermFields::META_IMAGE => 5 ];
        $this->meta = $saved;

        $_POST = $sent + [ 'hof_swatch_color' => '', 'hof_swatch_image' => '' ];
        ( new SwatchTermFields() )->save_term_meta( 7 );
        self::assertSame( $saved, $this->meta );

        Functions\when( 'current_user_can' )->justReturn( true );
        $this->save( [ 'hof_swatch_color' => '', 'hof_swatch_image' => '' ] );
        self::assertSame( [], $this->meta, 'With both it would have.' );
    }

    /** @return array<string, array{0: array<string, string>, 1: bool}> */
    public static function saves_to_refuse(): array {
        return [
            'from another form'              => [ [], true ],
            'with a nonce that is not ours'  => [ [ 'hof_swatch_nonce' => 'other' ], true ],
            'by a user who may not edit it'  => [ [ 'hof_swatch_nonce' => 'nonce' ], false ],
        ];
    }

    // ── helpers ───────────────────────────────────────────────────────────

    /**
     * Boot in WordPress's order: the plugin hooks in first, the taxonomies are
     * registered on init, and only then do the callbacks it left there run.
     *
     * @param array<string, string> $taxonomies
     */
    private function boot( array $taxonomies ): void {
        $late = [];
        foreach ( [ 'init', 'admin_init' ] as $hook ) {
            Actions\expectAdded( $hook )->zeroOrMoreTimes()->whenHappen( static function ( callable $callback ) use ( &$late ): void {
                $late[] = $callback;
            } );
        }

        ( new SwatchTermFields() )->register_hooks();
        $this->taxonomies = $taxonomies;
        foreach ( $late as $callback ) {
            $callback();
        }
    }

    private function assertHasFields( string $taxonomy ): void {
        foreach ( [ "{$taxonomy}_add_form_fields", "{$taxonomy}_edit_form_fields", "created_{$taxonomy}", "edited_{$taxonomy}" ] as $hook ) {
            self::assertTrue( Actions\has( $hook ), $hook );
        }
    }

    /**
     * @param array<string, string> $post
     */
    private function save( array $post ): void {
        $_POST = [ 'hof_swatch_nonce' => 'nonce' ] + $post;
        ( new SwatchTermFields() )->save_term_meta( 7 );
    }

    /**
     * @return array<string, string>
     */
    private static function swatchFacet( string $source ): array {
        return [ 'name' => 'shade', 'kind' => 'taxonomy', 'source' => $source, 'display' => 'swatch' ];
    }
}
