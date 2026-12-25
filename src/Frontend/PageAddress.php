<?php
/**
 * PageAddress: the address of the page being shown, for the links and tags the
 * server makes. In the browser, public/src/state.js follows the same rules.
 *
 * @package HookedOnFacets
 */

declare(strict_types=1);

namespace HookedOnFacets\Frontend;

use HookedOnFacets\Routing\FilterState;
use HookedOnFacets\Routing\PageNumber;
use HookedOnFacets\Routing\PrettySurface;
use HookedOnFacets\Routing\PrettyUrls;

defined( 'ABSPATH' ) || exit;

final class PageAddress {

    /** What makes WooCommerce put a product into the cart. */
    private const CART = '(?:add-to-cart|quantity|variation_id)(?:[=\[]|$)|attribute_';

    /** The filters, and the page number of a list: WordPress's own, a Query Loop's, a shortcode's, an Elementor widget's. */
    private const FILTERS_AND_PAGES = '(?:hof|hof_path|paged|product-page|query-(?:\d+-)?page|e-page-\w+)(?:[=\[]|$)';

    private function __construct() {}

    /**
     * This page with other filters, from the first page of its lists on.
     *
     * @param array<string, mixed> $state Empty for the page without filters.
     * @param string|null          $url   Its address, when it isn't the one asked for.
     */
    public static function with( array $state, ?string $url = null ): string {
        // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- Cleaning it would break encoded slugs. Whoever prints the result escapes it.
        $url ??= (string) preg_replace( '#^/+#', '/', wp_unslash( $_SERVER['REQUEST_URI'] ?? '/' ) ); // "//name" would be another site.
        [ $path, $query ] = explode( '?', self::without( self::FILTERS_AND_PAGES, self::without_cart( $url ) ), 2 ) + [ 1 => '' ];

        $codec = PrettyUrls::enabled() ? FilterState::codec() : null;
        $path  = PageNumber::split( $codec?->strip_base_path( $path ) ?? $path )[0];
        if ( $state !== [] && PrettySurface::context() !== null ) {
            [ 'path' => $filters, 'tail' => $state ] = $codec->encode( $state );
            $path = $filters === '' ? $path : user_trailingslashit( rtrim( $path, '/' ) . rtrim( $filters, '/' ) );
        }
        $query = implode( '&', array_filter( [ $query, http_build_query( [ 'hof' => $state ] ) ], 'strlen' ) );
        return $query === '' ? $path : "{$path}?{$query}";
    }

    /**
     * An address without what makes WooCommerce put a product into the cart.
     * That is done by the time a page is made, and asking for the address again
     * would do it again. Without add-to-cart the others only choose a variation,
     * as in the links of the cart.
     */
    public static function without_cart( string $url ): string {
        return preg_match( '/[?&]add-to-cart=/', urldecode( $url ) ) ? self::without( self::CART, $url ) : $url;
    }

    /** An address without the query args of these names. Everything else stays letter for letter. */
    private static function without( string $names, string $url ): string {
        [ $page, $query ] = explode( '?', $url, 2 ) + [ 1 => '' ];
        $kept = array_filter( explode( '&', $query ), static fn( string $arg ): bool => ! preg_match( "/^(?:{$names})/", urldecode( $arg ) ) );
        return rtrim( $page . '?' . implode( '&', $kept ), '?' );
    }
}
