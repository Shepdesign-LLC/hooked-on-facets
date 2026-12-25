<?php
/**
 * ActiveFilters: what a shopper is filtering on, in the words they see.
 *
 * The bar above the results and the page title say the same thing, so both ask
 * here.
 *
 * @package HookedOnFacets\Filter
 */

declare(strict_types=1);

namespace HookedOnFacets\Filter;

use HookedOnFacets\Activator;
use HookedOnFacets\Indexer;
use HookedOnFacets\Routing\Slug;

defined( 'ABSPATH' ) || exit;

final class ActiveFilters {

    /**
     * One entry for each choice a shopper can take back: a picked value, a
     * range, a search. Names that aren't configured facets are skipped. They
     * filter nothing, and anyone can put them in a link.
     *
     * @param array<string, mixed> $state
     * @return list<array{facet: string, label: string, value: string, text: string, known: bool}>
     *         value is '' when the choice is the whole facet. text is '' when
     *         the label says it all, as "In stock only" does. known is false for
     *         a value no indexed item has.
     */
    public static function describe( array $state ): array {
        $out = [];
        foreach ( (array) get_option( Indexer::OPTION_FACETS, [] ) as $facet ) {
            $name = is_array( $facet ) ? (string) ( $facet['name'] ?? '' ) : '';
            // What Visual DNA has found is a list of items in the address, and
            // not a value of its own.
            if ( $name !== '' && ( $facet['display'] ?? '' ) === 'visual_dna' ) {
                $name = '_visual_ids';
                if ( ! empty( $state[ $name ] ) ) {
                    $out[ $name ] = [ 'facet' => $name, 'label' => (string) ( $facet['label'] ?? '' ) ?: $facet['name'], 'value' => '', 'text' => '', 'known' => true ];
                }
                continue;
            }
            if ( $name === '' || ! isset( $state[ $name ] ) ) {
                continue;
            }
            $value   = $state[ $name ];
            $label   = (string) ( $facet['label'] ?? '' ) ?: $name;
            $display = $facet['display'] ?? '';
            $whole   = [ 'facet' => $name, 'label' => $label, 'value' => '', 'text' => '', 'known' => true ];

            if ( is_array( $value ) && ( isset( $value['min'] ) || isset( $value['max'] ) ) ) {
                $text = self::range( $facet, $value );
                if ( $text !== '' ) {
                    $out[] = [ 'text' => $text ] + $whole;
                }
                continue;
            }
            if ( $display === 'search' ) {
                if ( is_scalar( $value ) && (string) $value !== '' ) {
                    $out[] = [ 'text' => (string) $value ] + $whole;
                }
                continue;
            }

            $values = array_map( 'strval', array_filter( (array) $value, 'is_scalar' ) );
            $values = array_values( array_filter( $values, static fn( string $v ): bool => $v !== '' ) );
            $names  = self::names( $name, $values );
            foreach ( $values as $v ) {
                $known = isset( $names[ $v ] );
                $out[] = $display === 'toggle' && $known
                    ? [ 'label' => (string) ( $facet['settings']['on_label'] ?? '' ) ?: $label, 'value' => $v ] + $whole
                    : [ 'value' => $v, 'text' => $names[ $v ] ?? Slug::readable( $v ), 'known' => $known ] + $whole;
            }
        }
        // Without its facet a color match still filters the list.
        if ( ! empty( $state['_visual_ids'] ) ) {
            $out += [ '_visual_ids' => [ 'facet' => '_visual_ids', 'label' => __( 'Color match', 'hooked-on-facets' ), 'value' => '', 'text' => '', 'known' => true ] ];
        }
        return array_values( $out );
    }

    /**
     * What shoppers call each value of a facet ("red" => "Red"), read from the
     * index. A value the index doesn't hold is left out.
     *
     * @param string[] $values
     * @return array<string, string>
     */
    public static function names( string $facet_name, array $values ): array {
        if ( $values === [] ) {
            return [];
        }
        global $wpdb;
        $placeholders = implode( ', ', array_fill( 0, count( $values ), '%s' ) );
        // phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber -- the IN () list is generated %s placeholders; every value is passed to prepare().
        $rows = $wpdb->get_results( $wpdb->prepare(
            "SELECT facet_value, MIN(facet_display) AS display
             FROM %i USE INDEX (facet_lookup)
             WHERE facet_name = %s AND facet_value IN ({$placeholders})
             GROUP BY facet_value",
            array_merge( [ $wpdb->prefix . Activator::TABLE, $facet_name ], $values )
        ), ARRAY_A );
        // phpcs:enable

        return array_map( 'strval', array_column( (array) $rows, 'display', 'facet_value' ) );
    }

    /**
     * "10–50", "≥10" or "≤50". Dates are kept as seconds, and shown the way the
     * site writes dates.
     *
     * @param array<string, mixed> $facet
     * @param array<string, mixed> $range
     */
    private static function range( array $facet, array $range ): string {
        $is_date = ( $facet['display'] ?? '' ) === 'date_range';
        $show    = static function ( mixed $v ) use ( $is_date ): string {
            if ( ! is_numeric( $v ) ) {
                return '';
            }
            return $is_date
                ? (string) wp_date( (string) get_option( 'date_format', 'Y-m-d' ), (int) $v, new \DateTimeZone( 'UTC' ) )
                : (string) (float) $v;
        };
        $min = $show( $range['min'] ?? null );
        $max = $show( $range['max'] ?? null );
        if ( $min !== '' && $max !== '' ) {
            return $min . ( $is_date ? ' – ' : '–' ) . $max;
        }
        return $min !== '' ? "≥{$min}" : ( $max !== '' ? "≤{$max}" : '' );
    }
}
