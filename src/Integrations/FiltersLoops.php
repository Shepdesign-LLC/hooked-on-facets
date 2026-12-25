<?php
/**
 * FiltersLoops: what the page builder bridges share.
 *
 * Every builder hands over its loop in its own way, but the answer has to be
 * the same everywhere: filters leave things out of a loop, they never add to it.
 *
 * @package HookedOnFacets
 */

declare(strict_types=1);

namespace HookedOnFacets\Integrations;

use HookedOnFacets\Filter\Resolver;
use HookedOnFacets\Frontend\PageLists;

defined( 'ABSPATH' ) || exit;

/**
 * For a class with an IdResolver in $resolver and a LoopHookRecorder or null in
 * $recorder.
 */
trait FiltersLoops {

    /**
     * The items a loop may show under the filters in the address.
     *
     * Also counts the loop for the Query loops screen, and what the shopper
     * picked for the Dashboard: the main query of a page made in a builder is
     * the page itself, so QueryHook never sees these.
     *
     * @param string               $builder Name of the builder, for the count.
     * @param array<string, mixed> $args    The loop's own WP_Query arguments.
     * @return int[]|null For post__in, or null when the loop stays as it is.
     */
    private function matching_items( string $builder, array $args ): ?array {
        PageLists::add_other();
        $state = Resolver::parse_request_filters();
        if ( $state === [] ) {
            return null;
        }
        $ids = $this->resolver->resolve_ids( $state );
        if ( $ids === null ) {
            return null; // No filter in the address belongs to a saved facet.
        }

        $post_type = is_array( $args['post_type'] ?? '' ) ? reset( $args['post_type'] ) : ( $args['post_type'] ?? '' );
        $this->recorder?->record_loop_hook( $builder . ':' . ( is_string( $post_type ) && $post_type !== '' ? $post_type : 'unknown' ) );
        // Another page of the same results is not another choice.
        if ( (int) ( $args['paged'] ?? 1 ) <= 1 ) {
            $this->recorder?->record_filter_usage( $state, count( $ids ) );
        }

        return Resolver::narrow( $ids, $args['post__in'] ?? [], $args['post__not_in'] ?? [], Resolver::order( $state ) !== [] );
    }

    /**
     * A loop's arguments, narrowed to the items that match. WordPress would put
     * its sticky posts on top of those. The state tells QueryHook that this query
     * is filtered already.
     *
     * @param array<string, mixed> $args
     * @return array<string, mixed>
     */
    private function narrow( string $builder, array $args ): array {
        $items = $this->matching_items( $builder, $args );
        $state = Resolver::parse_request_filters();
        return $items === null ? $args : [
            'post__in'            => $items,
            'ignore_sticky_posts' => true,
            'hof_applied_state'   => $state,
        ] + Resolver::order( $state ) + $args;
    }
}
