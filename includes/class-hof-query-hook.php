<?php
/**
 * QueryHook: applies the filters in the address to the lists on the page.
 *
 *   1. The page's own list: the shop, a category, tag, brand or attribute page,
 *      a search, the blog. Its query is filtered when it shows an indexed post
 *      type the active filters describe.
 *
 *   2. On any other page, every other list that does: Query Loop and Product
 *      Collection blocks, and WooCommerce's [products] shortcodes.
 *
 *   3. A custom WP_Query with the `hof_facet_target` query var set to true.
 *
 * All three go through the Resolver, so they agree on what matches.
 *
 * @package HookedOnFacets
 */

declare(strict_types=1);

namespace HookedOnFacets;

use HookedOnFacets\Contracts\Bootable;
use HookedOnFacets\Filter\Resolver;
use HookedOnFacets\Frontend\PageAddress;
use HookedOnFacets\Frontend\PageLists;
use HookedOnFacets\Telemetry\Recorder;

defined( 'ABSPATH' ) || exit;

final class QueryHook implements Bootable {

    /** The mark on a block's query. Site code marks its own with true. */
    private const BLOCK = 'block';

    /** The shortcodes WooCommerce lists products with. */
    private const SHORTCODES = [ 'product', 'products', 'sale_products', 'featured_products', 'recent_products', 'best_selling_products', 'top_rated_products', 'product_category', 'product_attribute' ];

    /** @var array<string, true> Signatures already counted on this page. */
    private array $recorded_loops = [];

    /** Whether the list a shortcode is drawing right now follows the filters. */
    private bool $shortcode_follows = false;

    public function __construct(
        private readonly Resolver $resolver,
        private readonly ?Recorder $recorder = null,
    ) {}

    public function register_hooks(): void {
        // Priority 9 → run before WC's own pre_get_posts at 10, so our post__in
        // is already in place when WC builds its query.
        add_action( 'pre_get_posts', [ $this, 'on_pre_get_posts' ], 9, 1 );
        add_action( 'woocommerce_product_query', [ $this, 'on_front_shop' ] );
        add_filter( 'woocommerce_is_filtered', [ $this, 'on_is_filtered' ] );
        add_filter( 'woocommerce_redirect_single_search_result', [ $this, 'on_single_result' ] );

        // After WooCommerce has set the list a loop is limited to, such as
        // products on sale.
        add_filter( 'query_loop_block_query_vars', [ $this, 'on_block_loop' ], 20, 3 );
        add_filter( 'woocommerce_shortcode_products_query', [ $this, 'on_products_shortcode' ], 20 );
        add_filter( 'woocommerce_shortcode_products_query_results', [ $this, 'on_shortcode_results' ] );
        foreach ( self::SHORTCODES as $shortcode ) {
            add_filter( "shortcode_atts_{$shortcode}", [ $this, 'on_shortcode_atts' ] );
        }
        add_filter( 'do_shortcode_tag', [ $this, 'on_shortcode_drawn' ], 10, 2 );
        add_filter( 'render_block_core/post-template', [ $this, 'on_block_drawn' ], 10, 3 );
        add_filter( 'render_block_woocommerce/product-template', [ $this, 'on_block_drawn' ], 10, 3 );
        add_filter( 'render_block_woocommerce/product-collection-no-results', [ $this, 'on_nothing_found' ] );
    }

    public function on_pre_get_posts( \WP_Query $query ): void {
        if ( is_admin() ) {
            return;
        }
        $block = $query->get( 'hof_pages' );
        if ( is_array( $block ) ) {
            PageLists::add_paged(
                $block['param'],
                (array) $query->get( 'post_type' ),
                static fn(): int => (int) ( $block['max'] > 0 ? min( $block['max'], $query->max_num_pages ) : $query->max_num_pages )
            );
        }
        if ( ! empty( $query->get( 'hof_applied_state' ) ) ) {
            PageLists::add( $query ); // A shortcode or a page builder, narrowed already.
            return;
        }
        if ( ! $this->should_intercept( $query ) ) {
            return;
        }
        if ( ! in_array( $query->get( 'hof_facet_target' ), [ '', self::BLOCK ], true ) ) {
            PageLists::add_other(); // The site's own query, drawn by the site.
        }

        $filter_state = $this->collect_filter_state( $query );
        if ( empty( $filter_state ) ) {
            return;
        }

        $ids = $this->resolver->resolve_ids( $filter_state );
        if ( $ids === null ) {
            return; // No recognized filters resolved → leave query alone.
        }

        $order   = Resolver::order( $filter_state );
        $post_in = Resolver::narrow( $ids, $query->get( 'post__in' ), $query->get( 'post__not_in' ), $order !== [] );
        $query->set( 'post__in', $post_in );
        self::sort( $query, $order );
        // A sticky post stands among the matches, or not on the page at all.
        $query->set( 'ignore_sticky_posts', true );

        // WooCommerce-managed main queries do NOT keep that post__in:
        // WC_Query::product_query() (pre_get_posts@10, after us at 9)
        // overwrites it with the result of its loop_shop_post_in filter
        // (default []). Feed the ids through that filter too, on top of
        // anything another plugin contributed. Registered per-request; WC only
        // applies the filter on its own main product loop, so non-Woo queries
        // are untouched.
        if ( $query->is_main_query() && class_exists( 'WooCommerce' ) ) {
            add_filter( 'loop_shop_post_in', static fn( $existing ) => Resolver::narrow( $post_in, $existing, [], $order !== [] ) );
            if ( $order !== [] ) {
                // It sorts its list there too. By sales or by price it does so
                // in a way that no later order can replace.
                add_filter( 'woocommerce_default_catalog_orderby', static fn(): string => 'menu_order', PHP_INT_MAX );
                add_action( 'woocommerce_product_query', static fn( \WP_Query $list ) => self::sort( $list, $order ), PHP_INT_MAX );
            }
        }

        // Stash the resolved state so other layers (e.g. result-region JSON
        // payload, block render callbacks) can read what was applied.
        $query->set( 'hof_applied_state', $filter_state );
        PageLists::add( $query );

        $this->record_loop( $this->loop_signature( $query ) );
        if ( empty( $query->get( 'hof_filters' ) ) ) { // Those a block sets itself are no shopper's choice.
            $this->record_usage( $filter_state, count( $ids ), (int) ( $block['page'] ?? $query->get( 'paged' ) ) );
        }
    }

    /** @param array<string, string> $order Resolver::order() */
    private static function sort( \WP_Query $query, array $order ): void {
        foreach ( $order as $name => $value ) {
            $query->set( $name, $value );
        }
    }

    /**
     * The shop as the site's homepage. It is a page like any other until
     * WooCommerce makes the list of products of it, and says so with this action.
     */
    public function on_front_shop( \WP_Query $query ): void {
        if ( $query->is_page() ) {
            $this->on_pre_get_posts( $query );
        }
    }

    /**
     * WooCommerce asks whether the page's own list is filtered. A shop or a
     * category that shows its categories then shows the products instead.
     */
    public function on_is_filtered( mixed $filtered ): bool {
        return $filtered || self::page_is_filtered();
    }

    /**
     * WooCommerce opens the only result of a search. When a filter has left just
     * one, the shopper stays with the list, where it can be taken off again.
     */
    public function on_single_result( mixed $open ): bool {
        return $open && ! self::page_is_filtered();
    }

    /** Whether the filters in the address apply to the page's own list. */
    private static function page_is_filtered(): bool {
        global $wp_query;
        return $wp_query instanceof \WP_Query && ! empty( $wp_query->get( 'hof_applied_state' ) );
    }

    /**
     * Query Loop and Product Collection blocks. The list, its page numbers and
     * its "no results" text each build their own query, and all of them pass
     * through here.
     *
     * @param array<string, mixed> $query_vars
     * @param mixed                $block The block being rendered.
     * @param mixed                $page  The page of its list that the address asks for.
     * @return array<string, mixed>
     */
    public function on_block_loop( array $query_vars, mixed $block = null, mixed $page = 1 ): array {
        $state = Resolver::parse_request_filters();
        if ( isset( $block->context ) && $this->follows( null, $query_vars, $block ) ) {
            $id                      = $block->context['queryId'] ?? null;
            $query_vars['hof_pages'] = [
                'param' => $id === null ? 'query-page' : "query-{$id}-page",
                'page'  => (int) $page,
                'max'   => (int) ( $block->context['query']['pages'] ?? 0 ), // "Max pages to show" in its settings.
            ];
        }
        return $state !== [] && $this->follows( $state, $query_vars, $block )
            ? [ 'hof_facet_target' => self::BLOCK ] + $query_vars
            : $query_vars;
    }

    /**
     * The items of a Query Loop or Product Collection block. With "inherit" they
     * are the page's own, which in a classic theme come from the theme.
     *
     * @param array<string, mixed> $parsed
     * @param mixed                $block The WP_Block that was drawn.
     */
    public function on_block_drawn( string $html, array $parsed, mixed $block ): string {
        if ( ! empty( $block->context['query']['inherit'] ) ) {
            PageLists::set_own_is_block();
        }
        return $html;
    }

    /**
     * What a product block says when it has found nothing. "Clearing any filters"
     * in it only takes off WooCommerce's own. Its address lacks a port, too.
     */
    public function on_nothing_found( string $html ): string {
        $link = new \WP_HTML_Tag_Processor( $html );
        if ( Resolver::parse_request_filters() !== [] && $link->next_tag( [ 'tag_name' => 'a', 'class_name' => 'wc-link-clear-any-filters' ] ) ) {
            $address = (string) preg_replace( '#^https?://[^/]+#', '', (string) $link->get_attribute( 'href' ) );
            $link->set_attribute( 'href', PageAddress::with( [], $address ) );
        }
        return $link->get_updated_html();
    }

    /**
     * Whether every list that follows the filters is a block. The script can
     * change those without loading the page. To be asked when the whole page is
     * drawn; the answer is the same before the first filter is picked.
     */
    public static function only_blocks_follow(): bool {
        global $wp_query;
        $types = $wp_query instanceof \WP_Query ? self::own_types( $wp_query ) : [];
        return PageLists::only_blocks( $types !== [] && self::describe( null, $types ) );
    }

    /**
     * Whether a filter picked here opens the shop, as nothing on the page follows
     * it. To be asked when the whole page is drawn.
     */
    public static function leads_to_shop(): bool {
        return self::only_suggests() && ! PageLists::any();
    }

    /**
     * A product, the cart, the checkout and the account page. The lists there,
     * such as "Related products", are suggestions and no choice of the shopper's.
     */
    private static function only_suggests(): bool {
        return function_exists( 'is_product' ) && ( is_product() || is_cart() || is_checkout() || is_account_page() );
    }

    /**
     * [products], [sale_products] and the rest. WooCommerce remembers a list by
     * these arguments, so the matches have to be part of them: marking the query
     * would show the next shopper this one's results.
     *
     * @param array<string, mixed> $query_vars
     * @return array<string, mixed>
     */
    public function on_products_shortcode( array $query_vars ): array {
        $state   = Resolver::parse_request_filters();
        $follows = $state !== [] && $this->follows( $state, $query_vars, null );

        $this->shortcode_follows = $follows || $this->follows( null, $query_vars, null );
        if ( $this->shortcode_follows ) {
            PageLists::add_other();
        }
        $ids = $follows ? $this->resolver->resolve_ids( $state ) : null;
        if ( $ids !== null ) {
            $order = Resolver::order( $state );
            if ( $order !== [] ) {
                WC()->query->remove_ordering_args(); // By price, popularity or rating it sorts in the SQL, and would win.
            }
            $query_vars['post__in']          = Resolver::narrow( $ids, $query_vars['post__in'] ?? [], $query_vars['post__not_in'] ?? [], $order !== [] );
            $query_vars['hof_applied_state'] = $state;
            $query_vars                      = $order + $query_vars;
            $this->record_loop( 'opt_in:product' );
            $this->record_usage( $state, count( $ids ), (int) ( $query_vars['paged'] ?? 1 ) );
        }
        return $query_vars;
    }

    /** How many pages that list has. WooCommerce may remember it, and then there is no query to ask. */
    public function on_shortcode_results( mixed $results ): mixed {
        if ( $this->shortcode_follows ) {
            PageLists::add_paged( 'product-page', [ 'product' ], static fn(): int => (int) ( $results->total_pages ?? 1 ) );
        }
        return $results;
    }

    /**
     * Mark a list that follows the filters. Where the site has marked the part of
     * the page to change, the script has to see a shortcode that stands outside.
     */
    public function on_shortcode_drawn( string $html, string $shortcode ): string {
        return $this->shortcode_follows && in_array( $shortcode, self::SHORTCODES, true )
            ? (string) preg_replace( '/<div\b/', '$0 data-hof-follows', $html, 1 )
            : $html;
    }

    /**
     * WooCommerce keeps the result of such a list for 30 days. Filtered, there
     * is another one for every price a shopper tries, so those are not kept.
     *
     * @param array<string, mixed> $atts
     * @return array<string, mixed>
     */
    public function on_shortcode_atts( array $atts ): array {
        if ( Resolver::parse_request_filters() !== [] ) {
            $atts['cache'] = false;
        }
        return $atts;
    }

    /**
     * Whether a list on the page follows the filters. On a shop or category page
     * the page's own list does, so others there, such as "You may also like",
     * are left alone. So are the suggestions on a product or in the cart, unless
     * they stand inside [hof_results].
     *
     * @param array<string, mixed>|null $state      Null: any filter there could be,
     *                                              whatever is picked now.
     * @param array<string, mixed>      $query_vars
     */
    private function follows( ?array $state, array $query_vars, mixed $block ): bool {
        global $wp_query;
        $page = $wp_query instanceof \WP_Query ? $wp_query : null;
        if ( is_admin() || ( $state !== null && ! empty( $page?->get( 'hof_applied_state' ) ) ) ) {
            return false;
        }
        $types = array_intersect( (array) ( $query_vars['post_type'] ?? 'post' ), Indexer::configured_post_types() );
        if ( $state === null && $page !== null ) {
            $types = array_diff( $types, self::own_types( $page ) ); // A filter on those goes to the page's own list.
        }
        /**
         * Filter whether one list on a page follows that page's filters. Return
         * false to leave a list, such as "Staff picks", as it is. It is asked
         * before the first filter is picked, too.
         *
         * @param bool                 $follows
         * @param array<string, mixed> $query_vars The list's WP_Query arguments.
         * @param mixed                $block      The WP_Block, or null for a shortcode.
         */
        $here = PageLists::in_results() || ! self::only_suggests();
        return (bool) apply_filters( 'hof_filter_loop', $types !== [] && $here && self::describe( $state, $types ), $query_vars, $block );
    }

    /**
     * Whether any active filter says something about these post types. Without
     * this, picking a color would empty the "Latest news" on the same page.
     *
     * @param array<string, mixed>|null $state Null: whether any facet does.
     * @param string[]                  $types
     */
    private static function describe( ?array $state, array $types ): bool {
        foreach ( (array) get_option( Indexer::OPTION_FACETS, [] ) as $facet ) {
            // Page numbers and a saved bin, of kind "view", are no filters
            // themselves, but they change whatever the page lists.
            if ( ! is_array( $facet ) || ( $state !== null && ( ( $facet['kind'] ?? '' ) === 'view' || ! isset( $state[ $facet['name'] ?? '' ] ) ) ) ) {
                continue;
            }
            $own = Indexer::facet_post_types( $facet );
            if ( $own === [] || array_intersect( $own, $types ) !== [] ) {
                return true;
            }
        }
        // A saved bin or a color match is a list of posts, not a facet.
        foreach ( [ '_bin_ids', '_visual_ids' ] as $list ) {
            if ( empty( $state[ $list ] ) ) {
                continue;
            }
            $own = self::types_of( $state[ $list ] );
            if ( $own === [] || array_intersect( $own, $types ) !== [] ) {
                return true;
            }
        }
        return false;
    }

    /**
     * The post types of a list of posts. Some may have been deleted since, and
     * when none is left there are no types, and nothing matches.
     *
     * One query for all of them, and the list shows them next anyway.
     *
     * @param int[] $ids
     * @return string[]
     */
    private static function types_of( array $ids ): array {
        _prime_post_caches( $ids, false, false );
        return array_column( array_filter( wp_cache_get_multiple( $ids, 'posts' ) ), 'post_type' );
    }

    /**
     * Count the loop for the Query loops screen: once per page view, although a
     * block list runs the same query for its items and again for its page
     * numbers.
     */
    private function record_loop( string $signature ): void {
        if ( ! isset( $this->recorded_loops[ $signature ] ) ) {
            $this->recorded_loops[ $signature ] = true;
            $this->recorder?->record_loop_hook( $signature );
        }
    }

    /**
     * Count what a shopper picked, for the Dashboard. The storefront applies a
     * filter by loading the filtered page, so this is where every choice
     * arrives. Further pages of the same results are not another choice.
     *
     * @param array<string, mixed> $filter_state
     */
    private function record_usage( array $filter_state, int $matches, int $page ): void {
        if ( $page <= 1 ) {
            $this->recorder?->record_filter_usage( $filter_state, $matches );
        }
    }

    /**
     * Build a stable, low-cardinality signature for the loop we just hooked,
     * for the admin telemetry counter.
     *
     * Format: <intercept_type>:<post_type>
     *   intercept_type ∈ { archive, tax, search, home, opt_in }
     *   post_type      ∈ first detected post type, or 'unknown'
     */
    private function loop_signature( \WP_Query $query ): string {
        $pt = self::listed_post_types( $query )[0] ?? 'unknown';

        if ( $query->get( 'hof_facet_target' ) ) {
            return "opt_in:{$pt}";
        }
        // A search within a category is still that category's page.
        if ( $query->is_tax() || $query->is_category() || $query->is_tag() ) {
            return "tax:{$pt}";
        }
        if ( $query->is_search() ) {
            return "search:{$pt}";
        }
        if ( $query->is_home() ) {
            return "home:{$pt}";
        }
        return "archive:{$pt}";
    }

    /**
     * Two gates: main query on an indexed archive, OR opt-in via query var.
     */
    private function should_intercept( \WP_Query $query ): bool {
        if ( $query->get( 'hof_facet_target' ) ) {
            return true;
        }

        if ( ! $query->is_main_query() ) {
            return false;
        }

        $types = self::own_types( $query );
        if ( $types === [] ) {
            return false;
        }

        // Only intercept main query if the URL actually carries facet state:
        // legacy ?hof[*] params or a pretty /filter/ path.
        $hof_path = $query->get( 'hof_path' );
        // phpcs:ignore WordPress.Security.NonceVerification.Recommended
        if ( empty( $_GET['hof'] ?? null ) && ( ! is_string( $hof_path ) || '' === $hof_path ) ) {
            return false;
        }

        // And only if that says something about what is listed: a color must
        // not empty the blog, nor keep the products next to it from following.
        return ! empty( $query->get( 'hof_filters' ) ) || self::describe( Resolver::parse_request_filters(), $types );
    }

    /**
     * The indexed post types that a page lists: the shop, a category, tag, brand
     * or attribute, an author or month, a search, the blog. None on other pages.
     *
     * @return string[]
     */
    private static function own_types( \WP_Query $query ): array {
        // A page as the homepage passes for the blog when the address has an
        // order too, until WooCommerce corrects that.
        $front_page = $query->is_home() && ! $query->is_posts_page && get_option( 'show_on_front' ) === 'page' && get_option( 'page_on_front' );
        return $query->is_archive() || $query->is_search() || ( $query->is_home() && ! $front_page )
            ? array_intersect( self::listed_post_types( $query ), Indexer::configured_post_types() )
            : [];
    }

    /**
     * Filter state precedence:
     *   1. query var `hof_filters` (programmatic / block attribute)
     *   2. URL state (pretty /filter/ path ⊕ ?hof[*], via
     *      Resolver::parse_request_filters)
     *
     * @return array<string, mixed>
     */
    private function collect_filter_state( \WP_Query $query ): array {
        $programmatic = $query->get( 'hof_filters' );
        if ( is_array( $programmatic ) && ! empty( $programmatic ) ) {
            return Resolver::sanitize_filter_state( $programmatic );
        }
        return Resolver::parse_request_filters();
    }

    /**
     * Post types a query lists. WordPress leaves the query var empty on most
     * pages, so for those it has to come from the kind of page.
     *
     * @return string[]
     */
    public static function listed_post_types( \WP_Query $query ): array {
        $types = array_values( array_filter( (array) $query->get( 'post_type' ) ) );
        if ( $types !== [] && $types !== [ 'any' ] ) {
            return $types;
        }
        if ( $query->is_tax() || $query->is_category() || $query->is_tag() ) {
            $term = $query->get_queried_object();
            return $term instanceof \WP_Term ? Indexer::facet_post_types( [ 'kind' => 'taxonomy', 'source' => $term->taxonomy ] ) : [];
        }
        if ( $query->is_search() || $types === [ 'any' ] ) {
            return array_values( get_post_types( [ 'exclude_from_search' => false ] ) );
        }
        return [ 'post' ];
    }
}
