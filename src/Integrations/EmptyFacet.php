<?php
/**
 * Why a facet shows nothing, for the person who is placing it.
 *
 * On the store a facet without anything to show can't be seen. In an editor
 * that looks broken, so the block and the page builder elements show this
 * message there. Each of them knows when it is drawing its own editor;
 * shoppers must never get it.
 *
 * @package HookedOnFacets\Integrations
 */

declare(strict_types=1);

namespace HookedOnFacets\Integrations;

use HookedOnFacets\Facets\Displays;
use HookedOnFacets\Indexer;

defined( 'ABSPATH' ) || exit;

final class EmptyFacet {

    /** Whether there is nothing to see. For a single page, page numbers are there but hidden. */
    public static function shows_nothing( string $html ): bool {
        return $html === '' || str_ends_with( $html, ' hidden></nav>' );
    }

    /**
     * The reason in a dashed box, escaped. The style is inline because no
     * builder loads the plugin's admin styles where it draws the page.
     */
    public static function notice( string $slug ): string {
        return sprintf(
            '<p style="padding:12px;border:1px dashed #c3c4c7;color:#646970;">%s</p>',
            esc_html( self::reason( $slug ) )
        );
    }

    private static function reason( string $slug ): string {
        if ( $slug === '' ) {
            return __( 'Enter a facet slug to see the facet here.', 'hooked-on-facets' );
        }

        $facets = array_column( (array) get_option( Indexer::OPTION_FACETS, [] ), null, 'name' );
        if ( ! isset( $facets[ $slug ] ) ) {
            return sprintf(
                /* translators: %s: facet slug */
                __( 'No saved facet has the slug "%s". Check the slug on the Facets screen.', 'hooked-on-facets' ),
                $slug
            );
        }

        $display = $facets[ $slug ]['display'] ?? '';
        if ( in_array( $display, Displays::SIGNATURE, true ) && ! in_array( $display, Displays::available(), true ) ) {
            return __( 'This facet type is part of Pro. The facet shows up once Pro is active on your site.', 'hooked-on-facets' );
        }
        if ( $display === 'pagination' ) {
            return __( 'Page links show up on your site when there is more than one page of results.', 'hooked-on-facets' );
        }
        return __( 'This facet has nothing to show here yet.', 'hooked-on-facets' );
    }
}
