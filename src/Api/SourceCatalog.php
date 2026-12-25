<?php
/**
 * SourceCatalog — what a facet can read from, for one post type.
 *
 * Feeds the editor's Source step: taxonomies (with real term counts, whether
 * they nest, whether terms carry swatch colors), fields from the active
 * integrations that actually have data on this post type, and title search.
 * Each entry carries a `shape` the editor uses to decide which facet types fit.
 *
 * @package HookedOnFacets
 */

declare(strict_types=1);

namespace HookedOnFacets\Api;

use HookedOnFacets\Admin\SwatchTermFields;
use HookedOnFacets\Integrations\WooCommerce;

defined( 'ABSPATH' ) || exit;

final class SourceCatalog {

    public const SHAPE_TAXONOMY = 'taxonomy';
    public const SHAPE_OPTIONS  = 'options';
    public const SHAPE_NUMERIC  = 'numeric';
    public const SHAPE_DATE     = 'date';
    public const SHAPE_BOOLEAN  = 'boolean';
    public const SHAPE_TEXT     = 'text';

    /** Taxonomies that are plumbing, not something a shopper filters by. */
    private const HIDDEN_TAXONOMIES = [ 'post_format', 'product_visibility', 'product_shipping_class', 'product_type' ];

    /**
     * @param array<string, callable(): array<int, array<string, mixed>>> $providers
     *        Integration label => callable returning suggested facet configs.
     *        A provider that isn't active returns [].
     */
    public function __construct( private readonly array $providers = [] ) {}

    /**
     * @return array<int, array<string, mixed>>
     */
    public function for_post_type( string $post_type ): array {
        return array_merge(
            $this->taxonomies( $post_type ),
            $this->fields( $post_type ),
            [ $this->title_search() ]
        );
    }

    /**
     * Facet shape for a suggested display. Pure, so it unit-tests.
     */
    public static function shape_for_display( string $display ): string {
        return match ( $display ) {
            'range'      => self::SHAPE_NUMERIC,
            'date_range' => self::SHAPE_DATE,
            'toggle'     => self::SHAPE_BOOLEAN,
            'search'     => self::SHAPE_TEXT,
            default      => self::SHAPE_OPTIONS,
        };
    }

    /**
     * @return array<int, array<string, mixed>>
     */
    private function taxonomies( string $post_type ): array {
        global $wpdb;

        $out = [];
        foreach ( (array) get_object_taxonomies( $post_type, 'objects' ) as $slug => $tax ) {
            $slug = (string) $slug;
            if ( in_array( $slug, self::HIDDEN_TAXONOMIES, true ) ) {
                continue;
            }
            if ( empty( $tax->public ) && empty( $tax->show_ui ) ) {
                continue;
            }

            $count  = (int) wp_count_terms( [ 'taxonomy' => $slug, 'hide_empty' => false ] );
            $nested = (int) $wpdb->get_var( $wpdb->prepare(
                "SELECT COUNT(*) FROM {$wpdb->term_taxonomy} WHERE taxonomy = %s AND parent > 0",
                $slug
            ) ) > 0;
            $visual = (int) $wpdb->get_var( $wpdb->prepare(
                "SELECT COUNT(*) FROM {$wpdb->termmeta} tm
                 INNER JOIN {$wpdb->term_taxonomy} tt ON tt.term_id = tm.term_id
                 WHERE tt.taxonomy = %s AND tm.meta_key IN (%s, %s) AND tm.meta_value <> ''",
                $slug,
                SwatchTermFields::META_COLOR,
                SwatchTermFields::META_IMAGE
            ) ) > 0;

            $label = isset( $tax->labels->singular_name ) ? (string) $tax->labels->singular_name : $slug;

            $out[] = [
                'id'           => 'taxonomy:' . $slug,
                'kind'         => 'taxonomy',
                'source'       => $slug,
                'group'        => strncmp( $slug, 'pa_', 3 ) === 0 ? 'attribute' : 'taxonomy',
                'shape'        => self::SHAPE_TAXONOMY,
                'title'        => $label,
                'count'        => $count,
                'empty_terms'  => $this->empty_term_names( $slug ),
                'hierarchical' => ! empty( $tax->hierarchical ),
                'nested'       => $nested,
                'visual'       => $visual,
                'template'     => [
                    'name'     => self::taxonomy_facet_name( $slug ),
                    'label'    => $label,
                    'kind'     => 'taxonomy',
                    'source'   => $slug,
                    'display'  => $nested ? 'hierarchy' : ( $visual ? 'swatch' : 'checkbox' ),
                    'settings' => [],
                ],
            ];
        }
        return $out;
    }

    /** The slug a facet on this taxonomy starts with. */
    private static function taxonomy_facet_name( string $taxonomy ): string {
        return strncmp( $taxonomy, 'pa_', 3 ) === 0 && function_exists( 'wc_attribute_taxonomy_id_by_name' )
            ? WooCommerce::attribute_facet_name( $taxonomy )
            : sanitize_key( $taxonomy );
    }

    /**
     * Up to three names of terms nothing is filed under yet, there or in
     * anything nested below them.
     *
     * @return string[]
     */
    private function empty_term_names( string $taxonomy ): array {
        $terms = get_terms( [ 'taxonomy' => $taxonomy, 'hide_empty' => false, 'number' => 200 ] );
        if ( ! is_array( $terms ) ) {
            return [];
        }

        $parents = array_column( $terms, 'parent', 'term_id' );
        $used    = [];
        foreach ( $terms as $t ) {
            for ( $id = (int) $t->count > 0 ? (int) $t->term_id : 0; $id > 0 && ! isset( $used[ $id ] ); $id = (int) ( $parents[ $id ] ?? 0 ) ) {
                $used[ $id ] = true;
            }
        }

        $empty = array_filter( $terms, static fn( $t ): bool => ! isset( $used[ (int) $t->term_id ] ) );
        return array_slice( array_map( static fn( $t ): string => (string) $t->name, array_values( $empty ) ), 0, 3 );
    }

    /**
     * Fields from the active integrations that have data on this post type.
     *
     * @return array<int, array<string, mixed>>
     */
    private function fields( string $post_type ): array {
        global $wpdb;

        $out  = [];
        $seen = [];
        foreach ( $this->providers as $integration => $provider ) {
            foreach ( (array) $provider() as $cfg ) {
                if ( ! is_array( $cfg ) || empty( $cfg['source'] ) ) {
                    continue;
                }
                $source = (string) $cfg['source'];
                $kind   = (string) ( $cfg['kind'] ?? '' );
                // The star on a product is a term of a taxonomy nobody else
                // needs to see, so the integration speaks for it.
                $inside = $kind === 'taxonomy' && in_array( $source, self::HIDDEN_TAXONOMIES, true ) && ( $cfg['post_type'] ?? '' ) === $post_type;
                if ( isset( $seen[ $source ] ) || ( $kind !== 'meta' && ! $inside ) ) {
                    continue;
                }

                $used = $inside ? 1 : (int) $wpdb->get_var( $wpdb->prepare(
                    "SELECT COUNT(DISTINCT pm.meta_value) FROM {$wpdb->postmeta} pm
                     INNER JOIN {$wpdb->posts} p ON p.ID = pm.post_id
                     WHERE pm.meta_key = %s AND pm.meta_value <> '' AND p.post_type = %s",
                    $source,
                    $post_type
                ) );
                if ( $used === 0 ) {
                    continue; // Nothing of this post type carries the field.
                }

                $seen[ $source ] = true;
                $shape           = self::shape_for_display( (string) ( $cfg['display'] ?? '' ) );
                $out[]           = [
                    'id'          => $kind . ':' . $source,
                    'kind'        => $kind,
                    'source'      => $source,
                    'group'       => 'field',
                    'integration' => (string) $integration,
                    'shape'       => $shape,
                    'title'       => (string) ( $cfg['label'] ?? $source ),
                    'count'       => $shape === self::SHAPE_OPTIONS ? $used : null,
                    'template'    => [
                        'name'     => (string) ( $cfg['name'] ?? sanitize_key( $source ) ),
                        'label'    => (string) ( $cfg['label'] ?? $source ),
                        'kind'     => $kind,
                        'source'   => $source,
                        'display'  => (string) ( $cfg['display'] ?? 'checkbox' ),
                        'settings' => is_array( $cfg['settings'] ?? null ) ? $cfg['settings'] : [],
                    ],
                ];
            }
        }
        return $out;
    }

    /**
     * @return array<string, mixed>
     */
    private function title_search(): array {
        return [
            'id'       => 'field:post_title',
            'kind'     => 'field',
            'source'   => 'post_title',
            'group'    => 'text',
            'shape'    => self::SHAPE_TEXT,
            'title'    => 'Title',
            'count'    => null,
            'template' => [
                'name'     => 'search',
                'label'    => 'Search',
                'kind'     => 'field',
                'source'   => 'post_title',
                'display'  => 'search',
                'settings' => [],
            ],
        ];
    }
}
