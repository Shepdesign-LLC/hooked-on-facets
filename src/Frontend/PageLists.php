<?php
/**
 * The lists on this page that follow its filters, written down as they are
 * drawn. The filter bar says how many items they have found, the page numbers
 * turn one of them, and the script in the browser has to know whether it can
 * change them without loading the page.
 *
 * @package HookedOnFacets
 */

declare(strict_types=1);

namespace HookedOnFacets\Frontend;

use HookedOnFacets\QueryHook;

defined( 'ABSPATH' ) || exit;

final class PageLists {

    /** @var \WP_Query[] The queries that were filtered. */
    private static array $filtered = [];

    /** @var array<string, array{0: string[], 1: \Closure(): int}> By the parameter that turns its pages: what a list shows, and how many pages it has. */
    private static array $paged = [];

    /** A block draws the page's own list, such as the products of the shop. */
    private static bool $own_is_block = false;

    /** A shortcode, a page builder or the site's own code draws a list that follows. */
    private static bool $others_follow = false;

    /** What is being drawn stands inside [hof_results]. */
    private static bool $in_results = false;

    /** A list that was filtered. */
    public static function add( \WP_Query $query ): void {
        self::$filtered[] = $query;
    }

    /** A list that follows the filters, also when there are none yet, and is no block. */
    public static function add_other(): void {
        self::$others_follow = true;
    }

    /**
     * A list that follows the filters, also when there are none yet, and turns
     * its pages with a parameter of its own.
     *
     * @param string[]        $types The post types it shows.
     * @param \Closure(): int $pages How many pages it has. Asked once it is drawn.
     */
    public static function add_paged( string $param, array $types, \Closure $pages ): void {
        self::$paged[ $param ] ??= [ $types, $pages ];
    }

    /**
     * The first of those lists that shows any of these post types, or anything
     * when there are none to go by, and has more than one page.
     *
     * @param string[] $types
     * @return array{param: string, pages: int}|null With fewer pages when none has more, and null when none is drawn yet.
     */
    public static function paged( array $types ): ?array {
        $turned = null;
        foreach ( self::$paged as $param => [ $shows, $pages ] ) {
            if ( ( $turned['pages'] ?? 0 ) < 2 && ( $types === [] || array_intersect( $shows, $types ) !== [] ) ) {
                $turned = [ 'param' => $param, 'pages' => $pages() ];
            }
        }
        return $turned;
    }

    public static function set_in_results( bool $in ): void {
        self::$in_results = $in;
    }

    /** Whether the site has marked the part being drawn as its results. A list there follows on any page. */
    public static function in_results(): bool {
        return self::$in_results;
    }

    public static function set_own_is_block(): void {
        self::$own_is_block = true;
    }

    /** Whether there is any list that follows the filters, apart from the page's own. */
    public static function any(): bool {
        return self::$others_follow || self::$paged !== [];
    }

    /** @param bool $own_follows Whether the page is a list itself, and follows the filters. */
    public static function only_blocks( bool $own_follows ): bool {
        return ! self::$others_follow && ( ! $own_follows || self::$own_is_block );
    }

    /** @return string[] The types the filtered lists show. None before the first of them is drawn. */
    public static function types(): array {
        return array_values( array_unique( array_merge( ...array_map( [ QueryHook::class, 'listed_post_types' ], self::$filtered ) ) ) );
    }

    /**
     * How many items the filtered lists have found. Null before the first of
     * them is drawn, when they differ, and when nobody has counted.
     */
    public static function found(): ?int {
        $found = array_map( static function ( \WP_Query $query ): ?int {
            if ( ! $query->get( 'no_found_rows' ) ) {
                return $query->found_posts;
            }
            // A list without page numbers may have been cut off at its limit.
            $shown = count( (array) $query->posts );
            return $shown === (int) $query->get( 'posts_per_page' ) ? null : $shown;
        }, self::$filtered );

        return count( array_unique( $found ) ) === 1 ? $found[0] : null;
    }

    /**
     * Whether the filtered lists show the same items, as a block does that is
     * asked again for its page numbers. Two lists can find as many by chance.
     */
    public static function show_the_same(): bool {
        $shown = array_map( static function ( \WP_Query $query ): string {
            $ids = array_map( static fn( $post ): int => (int) ( $post->ID ?? $post ), (array) $query->posts );
            sort( $ids );
            return implode( ',', $ids );
        }, self::$filtered );

        return count( array_unique( $shown ) ) < 2;
    }

    /** Forget the page. For tests, which show more than one per request. */
    public static function reset(): void {
        self::$filtered      = [];
        self::$paged         = [];
        self::$own_is_block  = false;
        self::$others_follow = false;
        self::$in_results    = false;
    }
}
