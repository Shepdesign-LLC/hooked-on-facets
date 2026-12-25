<?php
/**
 * BlockRegistrar: registers the `hof/facet` dynamic block.
 *
 * Block metadata lives in integrations/gutenberg/blocks/facet/. The render
 * callback delegates to the same Renderer the shortcode uses, so the facet is
 * identical regardless of placement surface. Around it goes one element with
 * the settings WordPress gives a block: alignment, spacing, anchor and class.
 *
 * @package HookedOnFacets
 */

declare(strict_types=1);

namespace HookedOnFacets\Frontend;

use HookedOnFacets\Contracts\Bootable;
use HookedOnFacets\Facets\Renderer;
use HookedOnFacets\Integrations\EmptyFacet;

defined( 'ABSPATH' ) || exit;

final class BlockRegistrar implements Bootable {

    /**
     * @param string $dist Folder with the built assets and Vite's manifest.
     */
    public function __construct(
        private readonly Renderer $renderer,
        private readonly string $dist = HOF_PLUGIN_DIR . 'assets/dist/',
    ) {}

    public function register_hooks(): void {
        add_action( 'init', [ $this, 'register_blocks' ] );
        add_action( 'enqueue_block_assets', [ $this, 'enqueue_editor_styles' ] );
    }

    public function register_blocks(): void {
        register_block_type(
            HOF_PLUGIN_DIR . 'integrations/gutenberg/blocks/facet',
            [
                'render_callback' => [ $this, 'render_facet_block' ],
            ]
        );
    }

    /**
     * Give the preview in the block editor the look of the store. This action
     * also runs on the store itself, where AssetLoader has loaded the same
     * stylesheets under the same handles.
     */
    public function enqueue_editor_styles(): void {
        if ( ! is_admin() || ! is_readable( $this->dist . '.vite/manifest.json' ) ) {
            return;
        }

        $manifest = (array) json_decode( (string) file_get_contents( $this->dist . '.vite/manifest.json' ), true ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- local file inside the plugin, not a URL.
        $entry    = $manifest['public/src/main.js'] ?? [];
        $files    = $entry['css'] ?? [];
        foreach ( $entry['imports'] ?? [] as $import ) {
            $files = array_merge( $files, $manifest[ $import ]['css'] ?? [] );
        }
        foreach ( $files as $file ) {
            wp_enqueue_style( 'hof-public-' . md5( $file ), HOF_PLUGIN_URL . 'assets/dist/' . $file, [], HOF_VERSION );
        }
    }

    /**
     * The editor sends isPreview, which is never saved. It draws the element
     * with the block's settings itself, and needs to hear why a facet is empty.
     *
     * @param array<string, mixed> $attributes
     */
    public function render_facet_block( array $attributes ): string {
        $name = isset( $attributes['facetName'] ) ? sanitize_key( (string) $attributes['facetName'] ) : '';
        $html = $name === '' ? '' : $this->renderer->render( $name );

        if ( ! empty( $attributes['isPreview'] ) ) {
            return EmptyFacet::shows_nothing( $html ) ? EmptyFacet::notice( $name ) : $html;
        }
        if ( $html === '' ) {
            return '';
        }

        // WordPress adds the anchor itself from 7.0 on; given here too, it is
        // still printed once.
        $anchor = (string) ( $attributes['anchor'] ?? '' );
        return sprintf(
            '<div %s>%s</div>',
            get_block_wrapper_attributes( $anchor === '' ? [] : [ 'id' => $anchor ] ),
            $html
        );
    }
}
