<?php
/**
 * @package HookedOnFacets\Tests
 */

declare(strict_types=1);

namespace HookedOnFacets\Tests;

use Brain\Monkey;
use HookedOnFacets\Admin\MenuRegistrar;
use HookedOnFacets\Frontend\AssetLoader;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * The admin and public bundles are ES modules, so script_loader_tag marks
 * their <script> as type="module". The filter edits the tag WordPress printed
 * rather than writing a new one, whatever order WordPress puts the attributes
 * in, and leaves inline bootstrap scripts and other handles alone.
 */
final class ScriptModuleTagTest extends TestCase {

    private const SRC = 'https://shop.test/wp-content/plugins/hooked-on-facets/assets/dist/app.abc123.js?ver=2.0.0';

    protected function setUp(): void {
        parent::setUp();
        Monkey\setUp();
    }

    protected function tearDown(): void {
        Monkey\tearDown();
        parent::tearDown();
    }

    /**
     * @return array<string, array{0: callable(string, string, string): string, 1: string}>
     */
    public static function filters(): array {
        return [
            'admin'  => [ static fn( ...$a ) => ( new MenuRegistrar() )->script_as_module( ...$a ), 'hof-admin-main' ],
            'public' => [ static fn( ...$a ) => ( new AssetLoader() )->script_as_module( ...$a ), 'hof-public-main' ],
        ];
    }

    #[DataProvider( 'filters' )]
    public function test_src_first_tag_becomes_a_module( callable $filter, string $handle ): void {
        $tag = '<script src="' . self::SRC . '" id="' . $handle . '-js"></script>';

        self::assertSame(
            '<script type="module" src="' . self::SRC . '" id="' . $handle . '-js"></script>',
            $filter( $tag, $handle, self::SRC )
        );
    }

    #[DataProvider( 'filters' )]
    public function test_id_first_tag_from_wordpress_7_becomes_a_module( callable $filter, string $handle ): void {
        $tag = '<script id="' . $handle . '-js" src="' . self::SRC . '"></script>';

        self::assertSame(
            '<script type="module" id="' . $handle . '-js" src="' . self::SRC . '"></script>',
            $filter( $tag, $handle, self::SRC )
        );
    }

    #[DataProvider( 'filters' )]
    public function test_an_existing_type_is_replaced_not_duplicated( callable $filter, string $handle ): void {
        $tag = "<script id=\"{$handle}-js\" src=\"" . self::SRC . "\" type='text/javascript'></script>";

        $out = $filter( $tag, $handle, self::SRC );

        self::assertSame( 1, substr_count( $out, 'type=' ) );
        self::assertStringStartsWith( '<script type="module" id="' . $handle . '-js"', $out );
    }

    #[DataProvider( 'filters' )]
    public function test_the_inline_bootstrap_before_the_bundle_is_left_alone( callable $filter, string $handle ): void {
        $before = "<script id=\"{$handle}-js-before\">\nwindow.hof = {\"a\":1};\n</script>\n";
        $tag    = $before . '<script id="' . $handle . '-js" src="' . self::SRC . '"></script>';

        $out = $filter( $tag, $handle, self::SRC );

        self::assertStringStartsWith( $before, $out );
        self::assertSame( 1, substr_count( $out, 'type="module"' ) );
    }

    #[DataProvider( 'filters' )]
    public function test_other_handles_are_untouched( callable $filter, string $handle ): void {
        $tag = '<script src="' . self::SRC . '" id="jquery-js"></script>';

        self::assertSame( $tag, $filter( $tag, 'jquery', self::SRC ) );
    }
}
