<?php
/**
 * WooCommerce first-class integration.
 *
 * Inspects the active WC store and suggests sensible facet configs:
 *   - product_cat       hierarchy
 *   - product_brand     dropdown (WooCommerce's own brands)
 *   - product_tag       checkbox
 *   - pa_size           radio (single-select feels natural on size)
 *   - pa_brand          dropdown
 *   - pa_* (others)     checkbox
 *   - any pa_*          swatch, once a term has a swatch color or image
 *   - _price            range
 *   - _stock_status     toggle (true_value: instock)
 *   - featured          toggle, once a product has the star
 *
 * The detection runs against the live taxonomy / meta tables so it only
 * suggests facets the store actually has data for. Empty / unused
 * attributes are skipped so admins don't see a noisy list of zero-count
 * options.
 *
 * Also owns the WooCommerce feature-compatibility declaration (HPOS, cart /
 * checkout blocks) so WC's plugin-compat screens don't flag HOF.
 *
 * @package HookedOnFacets\Integrations
 */

declare(strict_types=1);

namespace HookedOnFacets\Integrations;

use HookedOnFacets\Admin\SwatchTermFields;
use HookedOnFacets\Contracts\Bootable;

defined( 'ABSPATH' ) || exit;

final class WooCommerce implements Bootable {

    /**
     * WC features HOF is compatible with. Both are declared positively
     * because HOF never reads or writes orders (HPOS-agnostic) and never
     * touches cart / checkout markup — it only indexes and filters products.
     */
    private const COMPATIBLE_FEATURES = [ 'custom_order_tables', 'cart_checkout_blocks' ];

    /** Well-known attributes, first in the list. Any other one gets checkboxes. */
    private const ATTRIBUTE_DISPLAYS = [
        'pa_color' => 'checkbox',
        'pa_size'  => 'radio',
        'pa_brand' => 'dropdown',
    ];

    /** Slugs of the suggestions that aren't attributes. */
    private const STORE_NAMES = [ 'category', 'product_brand', 'tags', 'price', 'in_stock', 'featured' ];

    public function register_hooks(): void {
        // FeaturesUtil is a per-request registry, so the declaration must be
        // repeated on every load — WC fires this hook before its own init.
        add_action( 'before_woocommerce_init', [ $this, 'declare_feature_compatibility' ] );
    }

    /**
     * Tell WooCommerce which of its opt-in features HOF supports.
     *
     * Guarded on the class so the hook is harmless on WC < 7.1 (no
     * FeaturesUtil yet) and when a stray third party fires the action
     * without WooCommerce loaded.
     */
    public function declare_feature_compatibility(): void {
        if ( ! class_exists( \Automattic\WooCommerce\Utilities\FeaturesUtil::class ) ) {
            return;
        }
        foreach ( self::COMPATIBLE_FEATURES as $feature ) {
            \Automattic\WooCommerce\Utilities\FeaturesUtil::declare_compatibility( $feature, HOF_PLUGIN_FILE, true );
        }
    }

    public function is_active(): bool {
        return function_exists( 'WC' ) || class_exists( \WooCommerce::class );
    }

    /**
     * Suggest a list of facet configs based on the active store.
     *
     * Only what the site has no facet for yet (see Suggestions), so calling
     * code can merge the result straight into the editor's facets array.
     *
     * @param array<int, array<string, mixed>> $existing  Currently configured facets.
     * @return array<int, array<string, mixed>>
     */
    public function suggest( array $existing = [] ): array {
        if ( ! $this->is_active() ) {
            return [];
        }

        $suggestions = new Suggestions( $existing );

        // Taxonomies: only suggest those that actually have terms.
        foreach ( $this->candidate_taxonomies() as $tax => $cfg ) {
            if ( $suggestions->covers( $cfg ) ) continue;
            if ( ! taxonomy_exists( $tax ) ) continue;
            $term_count = (int) wp_count_terms( [ 'taxonomy' => $tax, 'hide_empty' => true ] );
            if ( $term_count === 0 ) continue;

            $suggestions->add( $cfg + [ 'post_type' => 'product' ] );
        }

        // Meta facets: only suggest if at least one product has the meta.
        foreach ( $this->candidate_meta() as $meta_key => $cfg ) {
            if ( $suggestions->covers( $cfg ) ) continue;
            if ( ! $this->meta_in_use( $meta_key ) ) continue;
            $suggestions->add( $cfg + [ 'post_type' => 'product' ] );
        }

        $featured = $this->featured_facet();
        if ( ! $suggestions->covers( $featured ) && $this->has_featured_products() ) {
            $suggestions->add( $featured + [ 'post_type' => 'product' ] );
        }

        return $suggestions->all();
    }

    /**
     * A switch for the products with the star. WooCommerce keeps the star as a
     * term since 3.0; the old `_featured` field no longer changes with it.
     *
     * @return array<string, mixed>
     */
    private function featured_facet(): array {
        return [
            'name'     => 'featured',
            'label'    => 'Featured',
            'kind'     => 'taxonomy',
            'source'   => 'product_visibility',
            'display'  => 'toggle',
            'settings' => [
                'true_value' => 'featured',
                'on_label'   => 'Featured only',
                'off_label'  => 'All products',
            ],
        ];
    }

    private function has_featured_products(): bool {
        $star = get_term_by( 'slug', 'featured', 'product_visibility' );
        return $star instanceof \WP_Term && $star->count > 0;
    }

    /**
     * The slug for an attribute's facet. A facet slug is plain a-z while an
     * attribute's can be in any script, and an attribute called Price must not
     * take the slug of the price facet.
     */
    public static function attribute_facet_name( string $taxonomy ): string {
        $slug = substr( $taxonomy, strlen( 'pa_' ) );
        if ( sanitize_key( $slug ) !== $slug ) {
            return 'attribute-' . wc_attribute_taxonomy_id_by_name( $taxonomy );
        }
        return in_array( $slug, self::STORE_NAMES, true ) ? 'attribute-' . $slug : $slug;
    }

    /**
     * The taxonomy → suggestion-template map. Keys are taxonomy slugs;
     * values are facet config dicts the merge step writes verbatim.
     *
     * @return array<string, array<string, mixed>>
     */
    private function candidate_taxonomies(): array {
        $base = [
            'product_cat' => [
                'name'    => 'category',
                'label'   => 'Category',
                'kind'    => 'taxonomy',
                'source'  => 'product_cat',
                'display' => 'hierarchy',
                'settings' => [],
            ],
            // Not `brand`: that is the slug for an attribute called Brand, and
            // a store can have both.
            'product_brand' => [
                'name'    => 'product_brand',
                'label'   => 'Brand',
                'kind'    => 'taxonomy',
                'source'  => 'product_brand',
                'display' => 'dropdown',
                'settings' => [],
            ],
            'product_tag' => [
                'name'    => 'tags',
                'label'   => 'Tags',
                'kind'    => 'taxonomy',
                'source'  => 'product_tag',
                'display' => 'checkbox',
                'settings' => [],
            ],
        ];

        // Every registered product attribute (pa_*), the well-known ones first.
        $product_taxonomies = get_object_taxonomies( 'product', 'names' );
        $with_swatches      = $this->taxonomies_with_swatches();
        foreach ( array_unique( array_merge( array_keys( self::ATTRIBUTE_DISPLAYS ), $product_taxonomies ) ) as $tax ) {
            if ( strpos( $tax, 'pa_' ) !== 0 ) continue;
            $base[ $tax ] = [
                'name'    => self::attribute_facet_name( $tax ),
                'label'   => wc_attribute_label( $tax ),
                'kind'    => 'taxonomy',
                'source'  => $tax,
                'display' => in_array( $tax, $with_swatches, true ) ? 'swatch' : ( self::ATTRIBUTE_DISPLAYS[ $tax ] ?? 'checkbox' ),
                'settings' => [],
            ];
        }

        return $base;
    }

    /**
     * @return array<string, array<string, mixed>>
     */
    private function candidate_meta(): array {
        return [
            '_price' => [
                'name'    => 'price',
                'label'   => 'Price',
                'kind'    => 'meta',
                'source'  => '_price',
                'display' => 'range',
                'settings' => [],
            ],
            '_stock_status' => [
                'name'    => 'in_stock',
                // "Now": products sold on backorder have another status, so
                // this leaves them out.
                'label'   => 'In stock now',
                'kind'    => 'meta',
                'source'  => '_stock_status',
                'display' => 'toggle',
                'settings' => [
                    'true_value' => 'instock',
                    'on_label'   => 'In stock now',
                    'off_label'  => 'All products',
                ],
            ],
        ];
    }

    /**
     * Taxonomies that would make good swatches: at least one of their terms
     * has a color or an image from the term screens (see SwatchTermFields).
     *
     * @return string[]
     */
    private function taxonomies_with_swatches(): array {
        global $wpdb;
        return $wpdb->get_col( $wpdb->prepare(
            "SELECT DISTINCT tt.taxonomy
             FROM %i tm
             INNER JOIN %i tt ON tt.term_id = tm.term_id
             WHERE tm.meta_key IN (%s, %s) AND tm.meta_value <> ''",
            $wpdb->termmeta,
            $wpdb->term_taxonomy,
            SwatchTermFields::META_COLOR,
            SwatchTermFields::META_IMAGE
        ) );
    }

    private function meta_in_use( string $meta_key ): bool {
        global $wpdb;
        $hit = $wpdb->get_var( $wpdb->prepare(
            "SELECT 1 FROM {$wpdb->postmeta} WHERE meta_key = %s LIMIT 1",
            $meta_key
        ) );
        return $hit !== null;
    }
}
