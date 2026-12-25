<?php
/**
 * WooCommerce's tax calculation, for prices that are shown with tax: the two
 * sums as WooCommerce does them, for rates that are not compound.
 */
if ( ! class_exists( 'WC_Tax' ) ) {
    class WC_Tax {
        /** @var array<int, array{rate: string, compound: string}> The rates for whoever is shopping. */
        public static array $rates = [];

        public static function get_rates( $tax_class = '' ): array {
            return self::$rates;
        }

        public static function calc_exclusive_tax( $price, $rates ): array {
            return array_map( static fn( $rate ) => round( $price * $rate['rate'] / 100, 4 ), $rates );
        }

        public static function calc_inclusive_tax( $price, $rates ): array {
            $all = 1 + array_sum( array_column( $rates, 'rate' ) ) / 100;
            return array_map( static fn( $rate ) => round( $price * $rate['rate'] / 100 / $all, 4 ), $rates );
        }
    }
}
