<?php
/**
 * Minimal Bricks surface: the static register_element() entry point the
 * Bricks bridge calls, and the base class of its element. Records each
 * registration so tests can assert what the bridge handed Bricks.
 *
 * Lives outside tests/php/ on purpose: composer's autoload-dev PSR-4 rule
 * scans tests/php/ for namespaced classes, and the Bricks namespace
 * declared there would trip the "doesn't comply with PSR-4" warning.
 *
 * Real Bricks installs far heavier classes; the bridge only ever calls
 * register_element() and reads an element's settings, so that's all the
 * stubs provide.
 */

declare(strict_types=1);

namespace Bricks;

if ( class_exists( \Bricks\Elements::class ) ) {
    return;
}

/**
 * @internal Test-only stub. Not present in production runtime.
 */
class Elements {

    /**
     * Captured register_element() calls: [ file, name, class ].
     *
     * @var array<int, array{0:string,1:?string,2:?string}>
     */
    public static array $registered = [];

    public static function register_element( string $file, ?string $name = null, ?string $class = null ): void {
        self::$registered[] = [ $file, $name, $class ];
    }

    public static function reset(): void {
        self::$registered = [];
    }
}

/**
 * @internal Test-only stub. Not present in production runtime.
 */
abstract class Element {

    /** @var array<string, mixed> */
    public $settings = [];

    /** @var array<string, mixed> */
    public $controls = [];

    /** The real one prints the ID, the classes and whatever else was set on the element. */
    public function render_attributes( string $key ): string {
        return 'class="brxe-test ' . $key . '"';
    }
}
