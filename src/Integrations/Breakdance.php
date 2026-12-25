<?php
/**
 * Breakdance bridge.
 *
 * Breakdance is the odd one out among the page-builder bridges. Elementor
 * exposes `elementor/query/{id}` and Bricks exposes `bricks/posts/query_vars`
 * — scoped, documented filters that let us inject post__in into a specific
 * query loop. Breakdance documents no equivalent: its Post Loop Builder is
 * customized *in the builder* (Custom / Text / Array query), and the only
 * PHP injection point is the user-authored **Array Query**, where the user
 * writes a snippet returning WP_Query args.
 *
 * So the binding is a recipe, not a hook. We expose a global template-tag
 * helper, `hof_breakdance_query_args()`, that the user pastes into a loop's
 * Array Query:
 *
 *     return hof_breakdance_query_args( [
 *         'post_type'      => 'product',
 *         'posts_per_page' => 12,
 *     ] );
 *
 * It returns those base args with HOF's URL-derived `post__in` merged in
 * when `?hof[*]` filters are active, and returns them untouched otherwise.
 * register_hooks() loads the helper file; the logic lives here in
 * query_args() so it's unit-testable with a mocked resolver.
 *
 * Two deliberate departures from the Elementor/Bricks bridges:
 *
 *   - No presence gate. There's nothing to register *against* Breakdance
 *     (no documented element/query API we use), and the helper is an inert
 *     function definition until Breakdance's Array Query calls it — so we
 *     load it unconditionally rather than guess at a presence check.
 *   - No native placement element. Breakdance elements are Element-Studio
 *     directory bundles, not a registerable PHP class; until that format is
 *     authored against a live Breakdance install, placement uses the
 *     existing [hof_facet] shortcode inside a Breakdance Shortcode/Code
 *     element.
 *
 * @package HookedOnFacets\Integrations
 */

declare(strict_types=1);

namespace HookedOnFacets\Integrations;

use HookedOnFacets\Contracts\Bootable;
use HookedOnFacets\Filter\IdResolver;
use HookedOnFacets\Telemetry\LoopHookRecorder;

defined( 'ABSPATH' ) || exit;

final class Breakdance implements Bootable {
    use FiltersLoops;

    public function __construct(
        private readonly IdResolver $resolver,
        private readonly ?LoopHookRecorder $recorder = null,
    ) {}

    public function register_hooks(): void {
        // Load the global hof_breakdance_query_args() template tag. It's a
        // bare function definition (no side effects), only ever invoked from
        // a Breakdance Array Query, so it's safe to define unconditionally.
        require_once HOF_PLUGIN_DIR . 'integrations/breakdance/helpers.php';

        add_filter( 'do_shortcode_tag', [ $this, 'explain_empty_facet' ], 10, 3 );
    }

    /**
     * Say why a facet is empty while Breakdance draws its editor. Placement is
     * the [hof_facet] shortcode, so its output is where that can go.
     *
     * @param mixed                        $output What the shortcode printed.
     * @param array<string, string>|string $atts   '' when it has none.
     * @return mixed
     */
    public function explain_empty_facet( $output, string $tag, $atts ) {
        if ( $tag !== 'hof_facet' || ! is_string( $output ) || ! EmptyFacet::shows_nothing( $output ) || ! $this->is_builder_preview() ) {
            return $output;
        }
        return EmptyFacet::notice( sanitize_key( (string) ( ( (array) $atts )['name'] ?? '' ) ) );
    }

    /**
     * Breakdance draws an element in its editor with this background request.
     * Anybody can send one, so the message is only for people who may edit.
     */
    private function is_builder_preview(): bool {
        // phpcs:ignore WordPress.Security.NonceVerification.Missing -- read-only: decides between a message and nothing.
        return ( $_POST['action'] ?? '' ) === 'breakdance_server_side_render' && current_user_can( 'edit_posts' );
    }

    /**
     * Merge HOF's URL-derived filter state into a Breakdance Array Query's
     * WP_Query args.
     *
     * The Array Query's return value *is* the full query, so the user passes
     * their base args (post type, ordering, per-page) and we layer post__in
     * on top. A list of products they gave the loop is narrowed, not replaced.
     *
     * @param array<string, mixed> $base_args The loop's own WP_Query args.
     * @return array<string, mixed>
     */
    public function query_args( array $base_args = [] ): array {
        return $this->narrow( 'breakdance', $base_args );
    }
}
