<?php
/**
 * What the search on a page finds, before any filter.
 *
 * On a category page the numbers next to the options count within the category.
 * On a search they count within these items. Otherwise an option promises more
 * than the page has, and some lead to nothing.
 *
 * @package HookedOnFacets\Filter
 */

declare(strict_types=1);

namespace HookedOnFacets\Filter;

use HookedOnFacets\QueryHook;

defined( 'ABSPATH' ) || exit;

final class SearchMatches {

    /** Counting within more items than this would hold up the page. */
    public const MOST = 1000;

    /**
     * So would a second search through more items than this. WordPress reads the
     * text of every one, and has done it once for the page.
     */
    public const MOST_TO_SEARCH = 10000;

    /**
     * Null when nobody knows: there is too much to count or to search, or another
     * plugin does the searching, by its own rules. The options are better off
     * without numbers than with wrong ones.
     *
     * @param \WP_Query $search The page's own query, once it has run.
     * @return int[]|null
     */
    public static function of( \WP_Query $search ): ?array {
        $filtered = ! empty( $search->get( 'hof_applied_state' ) );
        $listed   = array_map( static fn( $post ): int => (int) ( $post->ID ?? $post ), (array) $search->posts );

        if ( ( ! $filtered && $search->found_posts > self::MOST ) || self::takes_long( QueryHook::listed_post_types( $search ) ) ) {
            return null;
        }
        if ( ! $filtered && $search->found_posts === count( $listed ) ) {
            return $listed; // All of them are on this page.
        }

        // The same search for IDs alone, and without the matches of the filters.
        // In no order the database can stop as soon as there are too many.
        $again = [
            'fields'            => 'ids',
            'posts_per_page'    => self::MOST + 1,
            'paged'             => 1,
            'orderby'           => 'none',
            'no_found_rows'     => true,
            'hof_applied_state' => '',
        ] + ( $filtered ? [ 'post__in' => [] ] : [] ) + $search->query_vars;
        $found = array_map( 'intval', ( new \WP_Query( $again ) )->posts );

        return count( $found ) > self::MOST || array_diff( $listed, $found ) !== [] ? null : $found;
    }

    /** @param string[] $types None when the page is about something that is gone. */
    private static function takes_long( array $types ): bool {
        global $wpdb;
        if ( $types === [] ) {
            return false;
        }
        // phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber -- the IN () list is generated %s placeholders; every value is prepared.
        $one_more = $wpdb->get_var( $wpdb->prepare(
            "SELECT 1 FROM %i WHERE post_type IN (" . implode( ', ', array_fill( 0, count( $types ), '%s' ) ) . ") AND post_status = 'publish' LIMIT %d, 1",
            [ $wpdb->posts, ...$types, self::MOST_TO_SEARCH ]
        ) );
        // phpcs:enable
        return $one_more !== null;
    }
}
