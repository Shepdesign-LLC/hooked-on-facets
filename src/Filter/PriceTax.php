<?php
/**
 * Prices with tax, in a shop that stores them without.
 *
 * The index has a price as WooCommerce stores it. When the shop adds tax to what
 * it shows, that is the price a shopper reads, types and expects to find, so a
 * price range is converted on its way in and out, as WooCommerce's own price
 * filter does it: with the standard rate for this shopper.
 *
 * @package HookedOnFacets\Filter
 */

declare(strict_types=1);

namespace HookedOnFacets\Filter;

defined( 'ABSPATH' ) || exit;

final class PriceTax {

    /**
     * The rates between a facet's stored and its shown amounts. Empty for all but
     * the price of products, and in every shop that shows prices as it stores them.
     *
     * @param array<string, mixed> $facet
     * @return array<int, array<string, mixed>>
     */
    public static function rates( array $facet ): array {
        $is_price = ( $facet['display'] ?? '' ) === 'range'
            && ( $facet['kind'] ?? '' ) === 'meta'
            && ( $facet['source'] ?? '' ) === '_price'
            && in_array( $facet['post_type'] ?? '', [ '', 'product' ], true );

        if ( ! $is_price || ! class_exists( 'WC_Tax' ) || get_option( 'woocommerce_tax_display_shop' ) !== 'incl' ) {
            return [];
        }
        if ( ! wc_tax_enabled() || wc_prices_include_tax() ) {
            return [];
        }
        if ( WC()->customer?->get_is_vat_exempt() ) {
            return []; // Shown without tax to them.
        }
        return (array) \WC_Tax::get_rates( apply_filters( 'woocommerce_price_filter_widget_tax_class', '' ) );
    }

    /**
     * A stored price as the shop shows it.
     *
     * @param array<string, mixed> $facet
     */
    public static function shown( float $price, array $facet ): float {
        $rates = self::rates( $facet );
        return $rates === [] ? $price : round( $price + array_sum( \WC_Tax::calc_exclusive_tax( $price, $rates ) ), wc_get_price_decimals() );
    }

    /**
     * A typed range as the index has it. Shown prices are rounded, so both ends
     * give way by half of the smallest coin: "from 10" finds the product that is
     * stored as 8.33 and shown as 10.00.
     *
     * @param array<string, mixed> $range
     * @param array<string, mixed> $facet
     * @return array<string, mixed>
     */
    public static function stored( array $range, array $facet ): array {
        $rates = self::rates( $facet );
        if ( $rates === [] ) {
            return $range;
        }
        $half_a_coin = 0.5 / 10 ** wc_get_price_decimals();
        foreach ( [ 'min' => -$half_a_coin, 'max' => $half_a_coin ] as $end => $way ) {
            if ( is_numeric( $range[ $end ] ?? null ) ) {
                $amount        = (float) $range[ $end ] + $way;
                $range[ $end ] = $amount - array_sum( \WC_Tax::calc_inclusive_tax( $amount, $rates ) );
            }
        }
        return $range;
    }
}
