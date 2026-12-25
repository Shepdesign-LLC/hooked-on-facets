<?php
/**
 * PageNumber: the end of an address that says which page of a list it is, "/page/2/".
 *
 * A translation or another plugin can have another word for "page", also one
 * whose letters are encoded in an address.
 *
 * @package HookedOnFacets
 */

declare(strict_types=1);

namespace HookedOnFacets\Routing;

defined( 'ABSPATH' ) || exit;

final class PageNumber {

    private function __construct() {}

    /** The word this site uses for "page" in addresses, the way people read it. */
    public static function word(): string {
        return rawurldecode( $GLOBALS['wp_rewrite']->pagination_base ?? 'page' );
    }

    /**
     * Takes the page number off a path that comes from an address.
     *
     * @return array{0: string, 1: string} The path without it, and what was taken off: "/page/2/", or '' when there was none.
     */
    public static function split( string $path ): array {
        $word = preg_quote( rawurlencode( self::word() ), '#' );
        if ( ! preg_match( "#/({$word}/[0-9]+)/?$#i", $path, $found, PREG_OFFSET_CAPTURE ) ) {
            return [ $path, '' ];
        }
        return [ substr( $path, 0, $found[0][1] ) . '/', "/{$found[1][0]}/" ];
    }
}
