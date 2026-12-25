<?php
/**
 * FacetPreview — runs an unsaved facet definition against real content.
 *
 * Powers the editor's live preview. The index is keyed by saved facet name, so
 * an unsaved facet has no rows yet. Instead this builds the rows the facet
 * WOULD index (same builders as a real reindex, in memory, never written),
 * then aggregates values, applies a selection and hydrates a page of results.
 *
 * @package HookedOnFacets
 */

declare(strict_types=1);

namespace HookedOnFacets\Api;

use HookedOnFacets\Admin\SwatchTermFields;
use HookedOnFacets\Design\CssValue;
use HookedOnFacets\Facets\Renderer;
use HookedOnFacets\Filter\Resolver;
use HookedOnFacets\Indexer;

defined( 'ABSPATH' ) || exit;

final class FacetPreview {

    /** Objects the preview builds rows for. Beyond this it samples and says so. */
    public const OBJECT_CAP = 5000;

    public function __construct( private readonly Indexer $indexer ) {}

    /**
     * @param array<string, mixed> $facet     Sanitized facet definition.
     * @param array<string, mixed> $selection { values: string[], match: any|all, min, max, q }
     * @return array<string, mixed>
     */
    public function run( array $facet, array $selection = [], int $limit = 12 ): array {
        global $wpdb;
        $started = microtime( true );

        $post_type = (string) ( $facet['post_type'] ?? '' );
        if ( $post_type === '' || ! post_type_exists( $post_type ) ) {
            $post_type = post_type_exists( 'product' ) ? 'product' : 'post';
        }
        $obj  = get_post_type_object( $post_type );
        $noun = is_object( $obj ) && isset( $obj->labels->name ) ? strtolower( (string) $obj->labels->name ) : $post_type;

        $total = (int) $wpdb->get_var( $wpdb->prepare(
            "SELECT COUNT(*) FROM {$wpdb->posts} WHERE post_status = 'publish' AND post_type = %s",
            $post_type
        ) );
        $ids = array_map( 'intval', (array) $wpdb->get_col( $wpdb->prepare(
            "SELECT ID FROM {$wpdb->posts} WHERE post_status = 'publish' AND post_type = %s ORDER BY ID DESC LIMIT %d",
            $post_type,
            self::OBJECT_CAP
        ) ) );

        $rows      = $this->indexer->preview_rows( $facet, $ids );
        $kind      = (string) ( $facet['kind'] ?? '' );
        $display   = (string) ( $facet['display'] ?? '' );
        // Range and search read the rows directly; a list of every distinct
        // price or title would only bloat the response.
        $values    = in_array( $display, [ 'range', 'date_range', 'search' ], true ) ? [] : self::aggregate( $rows );
        $numerics  = self::numeric_bounds( $rows );
        $selection = self::normalize_selection( $selection );

        // Only buttons can show terms nothing is filed under, as in the shop.
        $shows_empty = in_array( $display, [ 'checkbox', 'radio' ], true ) && Renderer::uses_buttons( $facet )
            && (bool) ( $facet['settings']['show_empty'] ?? true );
        if ( $shows_empty && $kind === 'taxonomy' && ! empty( $facet['source'] ) ) {
            $values = self::with_empty_terms( $values, (string) $facet['source'] );
        }
        if ( in_array( $display, [ 'swatch', 'swiper' ], true ) ) {
            $values = self::with_colors( $values );
        }

        $matching = self::match_ids( $rows, $ids, $display, $selection, $facet );
        $values   = self::left_with_all( $values, $rows, $matching, $display, $selection );

        return [
            'post_type' => [ 'slug' => $post_type, 'label' => $noun ],
            'values'    => $values,
            'bounds'    => $numerics,
            'total'     => $total,
            'count'     => count( $matching ),
            'sampled'   => $total > count( $ids ),
            'items'     => $this->items( $matching, $display === 'toggle' ? self::switched_on( $rows, $facet ) : $rows, $limit ),
            'ms'        => round( ( microtime( true ) - $started ) * 1000, 1 ),
        ];
    }

    /**
     * For a toggle: the rows it looks for, under the facet's own name. What
     * else an object carries ("outofstock") says nothing about the switch.
     *
     * @param array<int, array<string, mixed>> $rows
     * @param array<string, mixed>             $facet
     * @return array<int, array<string, mixed>>
     */
    public static function switched_on( array $rows, array $facet ): array {
        $true  = (string) ( $facet['settings']['true_value'] ?? '1' );
        $named = [ 'facet_display' => (string) ( $facet['label'] ?? '' ) ];
        return array_map(
            static fn( array $r ): array => $named + $r,
            array_values( array_filter( $rows, static fn( array $r ): bool => (string) $r['facet_value'] === $true ) )
        );
    }

    /**
     * Group rows by value: how many distinct objects carry each.
     *
     * @param array<int, array<string, mixed>> $rows
     * @return array<int, array<string, mixed>>
     */
    public static function aggregate( array $rows ): array {
        $by = [];
        foreach ( $rows as $r ) {
            $v = (string) $r['facet_value'];
            if ( ! isset( $by[ $v ] ) ) {
                $by[ $v ] = [
                    'value'     => $v,
                    'label'     => self::name( (string) $r['facet_display'] ),
                    'term_id'   => $r['term_id'] ?? null,
                    'parent_id' => $r['parent_id'] ?? null,
                    'depth'     => (int) ( $r['depth'] ?? 0 ),
                    'objects'   => [],
                ];
            }
            $by[ $v ]['objects'][ (int) $r['object_id'] ] = true;
        }

        $out = [];
        foreach ( $by as $v ) {
            $out[] = [
                'value'     => $v['value'],
                'label'     => $v['label'],
                'count'     => count( $v['objects'] ),
                'term_id'   => $v['term_id'] !== null ? (int) $v['term_id'] : null,
                'parent_id' => $v['parent_id'] !== null ? (int) $v['parent_id'] : null,
                'depth'     => $v['depth'],
            ];
        }
        usort( $out, static function ( array $a, array $b ): int {
            return $b['count'] <=> $a['count'] ?: strcmp( $a['label'], $b['label'] );
        } );
        return $out;
    }

    /**
     * With "All" another value leaves fewer items over, and its number says how
     * many, down to 0, as in the shop.
     *
     * @param array<int, array<string, mixed>> $values
     * @param array<int, array<string, mixed>> $rows
     * @param int[]                            $matching
     * @param array<string, mixed>             $selection normalize_selection() output
     * @return array<int, array<string, mixed>>
     */
    public static function left_with_all( array $values, array $rows, array $matching, string $display, array $selection ): array {
        if ( $selection['values'] === [] || $selection['match'] !== 'all' || ! in_array( $display, Resolver::MATCH_ALL_DISPLAYS, true ) ) {
            return $values;
        }
        $in   = array_flip( $matching );
        $left = array_column( self::aggregate( array_filter( $rows, static fn( array $r ): bool => isset( $in[ (int) $r['object_id'] ] ) ) ), 'count', 'value' );
        return array_map( static fn( array $v ): array => array_merge( $v, [ 'count' => $left[ $v['value'] ] ?? 0 ] ), $values );
    }

    /**
     * @param array<int, array<string, mixed>> $rows
     * @return array{min: ?float, max: ?float}
     */
    public static function numeric_bounds( array $rows ): array {
        $min = null;
        $max = null;
        foreach ( $rows as $r ) {
            if ( $r['facet_numeric'] === null ) {
                continue;
            }
            $n   = (float) $r['facet_numeric'];
            $min = $min === null ? $n : min( $min, $n );
            $max = $max === null ? $n : max( $max, $n );
        }
        return [ 'min' => $min, 'max' => $max ];
    }

    /**
     * @param array<string, mixed> $raw
     * @return array{values: string[], match: string, min: ?float, max: ?float, q: string}
     */
    public static function normalize_selection( array $raw ): array {
        $values = [];
        foreach ( (array) ( $raw['values'] ?? [] ) as $v ) {
            if ( is_scalar( $v ) && (string) $v !== '' ) {
                $values[] = (string) $v;
            }
        }
        return [
            'values' => array_values( array_unique( $values ) ),
            'match'  => ( $raw['match'] ?? 'any' ) === 'all' ? 'all' : 'any',
            'min'    => isset( $raw['min'] ) && is_numeric( $raw['min'] ) ? (float) $raw['min'] : null,
            'max'    => isset( $raw['max'] ) && is_numeric( $raw['max'] ) ? (float) $raw['max'] : null,
            'q'      => isset( $raw['q'] ) && is_scalar( $raw['q'] ) ? trim( (string) $raw['q'] ) : '',
        ];
    }

    /**
     * Which of $all_ids the selection leaves in. An empty selection keeps all.
     *
     * @param array<int, array<string, mixed>> $rows
     * @param int[]                            $all_ids
     * @param array<string, mixed>             $selection normalize_selection() output
     * @param array<string, mixed>             $facet
     * @return int[]
     */
    public static function match_ids( array $rows, array $all_ids, string $display, array $selection, array $facet = [] ): array {
        if ( in_array( $display, [ 'range', 'date_range' ], true ) ) {
            if ( $selection['min'] === null && $selection['max'] === null ) {
                return $all_ids;
            }
            $hit = [];
            foreach ( $rows as $r ) {
                if ( $r['facet_numeric'] === null ) {
                    continue;
                }
                $n = (float) $r['facet_numeric'];
                if ( ( $selection['min'] === null || $n >= $selection['min'] ) && ( $selection['max'] === null || $n <= $selection['max'] ) ) {
                    $hit[ (int) $r['object_id'] ] = true;
                }
            }
            return self::keep( $all_ids, $hit );
        }

        if ( $display === 'search' ) {
            if ( $selection['q'] === '' ) {
                return $all_ids;
            }
            $needle = self::plain( $selection['q'] );
            $hit    = [];
            foreach ( $rows as $r ) {
                if ( str_contains( self::plain( (string) $r['facet_display'] ), $needle ) ) {
                    $hit[ (int) $r['object_id'] ] = true;
                }
            }
            return self::keep( $all_ids, $hit );
        }

        $picked = $selection['values'];
        if ( $display === 'toggle' ) {
            $true = (string) ( $facet['settings']['true_value'] ?? '1' );
            $picked = $picked === [] ? [] : [ $true ];
        }
        if ( $picked === [] ) {
            return $all_ids;
        }

        $by_object = [];
        foreach ( $rows as $r ) {
            $by_object[ (int) $r['object_id'] ][] = (string) $r['facet_value'];
        }

        $needed = $selection['match'] === 'all' && in_array( $display, Resolver::MATCH_ALL_DISPLAYS, true ) ? count( $picked ) : 1;
        $hit    = [];
        foreach ( $by_object as $object_id => $has ) {
            if ( count( array_intersect( $picked, $has ) ) >= $needed ) {
                $hit[ $object_id ] = true;
            }
        }
        return self::keep( $all_ids, $hit );
    }

    /**
     * Text as the store's search compares it: in the database neither case nor
     * accents count. A fixed locale, because for some WordPress would spell an
     * umlaut with two letters, which the database doesn't.
     */
    private static function plain( string $text ): string {
        return mb_strtolower( remove_accents( $text, 'en_US' ), 'UTF-8' );
    }

    /**
     * A name as shoppers read it. WordPress stores "&" as "&amp;", which a page
     * turns back and the admin app would print as it is.
     */
    private static function name( string $stored ): string {
        return html_entity_decode( $stored, ENT_QUOTES | ENT_HTML5, 'UTF-8' );
    }

    /**
     * @param int[]             $all_ids
     * @param array<int, true>  $hit
     * @return int[]
     */
    private static function keep( array $all_ids, array $hit ): array {
        return array_values( array_filter( $all_ids, static fn( int $id ): bool => isset( $hit[ $id ] ) ) );
    }

    /**
     * @param array<int, array<string, mixed>> $values
     * @return array<int, array<string, mixed>>
     */
    private static function with_empty_terms( array $values, string $taxonomy ): array {
        if ( ! function_exists( 'get_terms' ) ) {
            return $values;
        }
        $terms = get_terms( [ 'taxonomy' => $taxonomy, 'hide_empty' => false, 'number' => 500 ] );
        if ( ! is_array( $terms ) ) {
            return $values;
        }
        $have = array_column( $values, 'value' );
        foreach ( $terms as $t ) {
            if ( ! is_object( $t ) || in_array( (string) $t->slug, $have, true ) ) {
                continue;
            }
            $values[] = [
                'value'     => (string) $t->slug,
                'label'     => self::name( (string) $t->name ),
                'count'     => 0,
                'term_id'   => (int) $t->term_id,
                'parent_id' => ( (int) $t->parent ) ?: null,
                'depth'     => 0,
            ];
        }
        return $values;
    }

    /**
     * @param array<int, array<string, mixed>> $values
     * @return array<int, array<string, mixed>>
     */
    private static function with_colors( array $values ): array {
        foreach ( $values as $i => $v ) {
            if ( ! empty( $v['term_id'] ) ) {
                // 2.0.0 took any word for a color.
                $color = CssValue::color( (string) get_term_meta( (int) $v['term_id'], SwatchTermFields::META_COLOR, true ) );
                if ( $color !== '' ) {
                    $values[ $i ]['color'] = $color;
                }
                $image = wp_get_attachment_image_url( (int) get_term_meta( (int) $v['term_id'], SwatchTermFields::META_IMAGE, true ), 'thumbnail' );
                if ( $image ) {
                    $values[ $i ]['image'] = $image;
                }
            }
        }
        return $values;
    }

    /**
     * Hydrate the first $limit matching objects for the result grid.
     *
     * @param int[]                            $matching
     * @param array<int, array<string, mixed>> $rows
     * @return array<int, array{id: int, title: string, image: string, meta: string}>
     */
    private function items( array $matching, array $rows, int $limit ): array {
        global $wpdb;
        if ( $matching === [] ) {
            return [];
        }
        $ids          = array_slice( $matching, 0, $limit );
        $placeholders = implode( ', ', array_fill( 0, count( $ids ), '%d' ) );
        // phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber -- table name comes from $wpdb; the IN () list is generated %d/%s placeholders; all values are passed to prepare().
        $posts        = (array) $wpdb->get_results( $wpdb->prepare(
            "SELECT ID, post_title FROM {$wpdb->posts} WHERE ID IN ({$placeholders}) ORDER BY post_date DESC",
            $ids
        ), ARRAY_A );
        // phpcs:enable

        $labels = [];
        foreach ( $rows as $r ) {
            $labels[ (int) $r['object_id'] ][] = self::name( (string) $r['facet_display'] );
        }

        $out = [];
        foreach ( $posts as $p ) {
            $id    = (int) $p['ID'];
            $image = function_exists( 'get_the_post_thumbnail_url' ) ? get_the_post_thumbnail_url( $id, 'thumbnail' ) : '';
            $out[] = [
                'id'    => $id,
                'title' => self::name( (string) $p['post_title'] ),
                'image' => is_string( $image ) ? $image : '',
                'meta'  => implode( ', ', array_slice( $labels[ $id ] ?? [], 0, 3 ) ),
            ];
        }
        return $out;
    }
}
