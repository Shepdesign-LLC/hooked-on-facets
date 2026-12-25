<?php
/**
 * Slug: the two ways to write a name in another script.
 *
 * WordPress stores the slug of 日本 as "%e6%97%a5%e6%9c%ac", and so does the
 * index. In an address people read and type the letters. public/src/state.js
 * has the same two functions, because the script builds the same addresses.
 *
 * @package HookedOnFacets
 */

declare(strict_types=1);

namespace HookedOnFacets\Routing;

defined( 'ABSPATH' ) || exit;

final class Slug {

    private function __construct() {}

    /** The way WordPress stores it. A text without such letters stays as it is. */
    public static function stored( string $slug ): string {
        if ( ! preg_match( '/[\x80-\xff]/', $slug ) ) {
            return $slug;
        }
        // The index can cut a long one off in the middle of a letter, and such a
        // rest has no lowercase form.
        if ( preg_match( '//u', $slug ) ) {
            $slug = mb_strtolower( $slug, 'UTF-8' );
        }
        return (string) preg_replace_callback( '/[\x80-\xff]+/', static fn( array $m ): string => strtolower( rawurlencode( $m[0] ) ), $slug );
    }

    /** The way people read it, unless that would not lead back to the same slug. */
    public static function readable( string $slug ): string {
        $text = rawurldecode( $slug );
        return preg_match( '/^[^%]*$/u', $text ) && self::stored( $text ) === $slug ? $text : $slug;
    }
}
