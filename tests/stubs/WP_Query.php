<?php
/**
 * Minimal WP_Query surface: query vars, and the questions the plugin asks
 * about the kind of page.
 *
 * Lives outside tests/php/ on purpose: composer's autoload-dev PSR-4 rule
 * scans tests/php/ for namespaced classes, and a global class declared
 * there would (correctly) trip the "doesn't comply with PSR-4" warning.
 *
 * Real WordPress installs a far heavier class; we don't need its parser,
 * its DB code, or its loop machinery for unit tests.
 */

declare(strict_types=1);

if ( class_exists( 'WP_Query' ) ) {
    return;
}

/**
 * @internal Test-only stub. Not present in production runtime.
 *
 * @method bool is_archive()
 * @method bool is_post_type_archive()
 * @method bool is_tax()
 * @method bool is_category()
 * @method bool is_tag()
 * @method bool is_search()
 * @method bool is_home()
 * @method bool is_page()
 */
class WP_Query {

    /** @var array<string, mixed> */
    public array $query_vars = [];

    /** Defaults true — matches the common case tests exercise (the main query). */
    public bool $is_main = true;

    public bool $is_404 = false;

    /** The page chosen for the blog. */
    public bool $is_posts_page = false;

    public int $found_posts = 0;

    public int $max_num_pages = 0;

    /** @var array<int, mixed> What it found, at most one page of it. */
    public array $posts = [];

    /** @var string[] What kind of page this is: [ 'archive', 'tax' ]. */
    public array $is = [];

    /** The term, author or post type the page is about. */
    public ?object $queried_object = null;

    /** @var ?\Closure What a query with arguments of its own finds: fn( array $vars ): array. */
    public static ?\Closure $finds = null;

    public function __construct( array $vars = [] ) {
        $this->query_vars = $vars;
        $this->posts      = $vars !== [] && self::$finds !== null ? ( self::$finds )( $vars ) : [];
    }

    public function set( string $key, mixed $value ): void {
        $this->query_vars[ $key ] = $value;
    }

    public function get( string $key, mixed $default = '' ): mixed {
        return $this->query_vars[ $key ] ?? $default;
    }

    public function is_main_query(): bool {
        return $this->is_main;
    }

    public function set_404(): void {
        $this->is_404 = true;
    }

    public function get_queried_object(): ?object {
        return $this->queried_object;
    }

    /** is_tax(), is_search() and the rest. */
    public function __call( string $name, array $args ): bool {
        return str_starts_with( $name, 'is_' ) && in_array( substr( $name, 3 ), $this->is, true );
    }
}
