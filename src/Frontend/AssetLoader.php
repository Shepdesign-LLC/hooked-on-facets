<?php
/**
 * AssetLoader — enqueues the public runtime bundle on the frontend.
 *
 * Mirrors MenuRegistrar's pattern: reads assets/dist/.vite/manifest.json,
 * loads CSS + ES module via the same script_loader_tag rewrite. A
 * `HOF_VITE_DEV` define swaps to the Vite dev server for HMR.
 *
 * Inline-injects window.hofPublic (REST URL, nonce, applied filter state, and
 * — when the current request is a rule-bearing pretty-URL surface — the
 * client's pretty-URL encoder config) before the module loads.
 *
 * @package HookedOnFacets
 */

declare(strict_types=1);

namespace HookedOnFacets\Frontend;

use HookedOnFacets\Contracts\Bootable;
use HookedOnFacets\Design\DesignTokens;
use HookedOnFacets\Filter\Resolver;
use HookedOnFacets\Indexer;
use HookedOnFacets\QueryHook;
use HookedOnFacets\Routing\FilterState;
use HookedOnFacets\Routing\PageNumber;
use HookedOnFacets\Routing\PrettySurface;
use HookedOnFacets\Routing\PrettyUrls;

defined( 'ABSPATH' ) || exit;

final class AssetLoader implements Bootable {

    private const ENTRY = 'public/src/main.js';

    private const MODULE_HANDLES = [ 'hof-public-main', 'hof-vite-public-client' ];

    public function register_hooks(): void {
        add_action( 'wp_enqueue_scripts',  [ $this, 'enqueue' ] );
        // After every list on the page, and before WordPress prints the script.
        add_action( 'wp_footer',           [ $this, 'say_which_lists_follow' ], 19 );
        add_filter( 'script_loader_tag',   [ $this, 'script_as_module' ], 10, 3 );
        // Priority 20 — must run AFTER wp_print_styles (default 8) so the
        // inline <style> block follows the bundled stylesheet in source
        // order. CSS cascade: equal specificity, later wins → the filter's
        // user-provided values override the bundle's defaults. At p5 (the
        // previous value) the bundle was overwriting filter values, making
        // hof_public_css_tokens effectively dead for any token the bundle
        // also defined.
        add_action( 'wp_head',             [ $this, 'print_token_block' ], 20 );
        // Site CSS from Design tokens prints straight after the tokens so it
        // can use and override them.
        add_action( 'wp_head',             [ $this, 'print_custom_css' ], 21 );
    }

    public function enqueue(): void {
        $inline = sprintf(
            'window.hofPublic = %s;',
            wp_json_encode( [
                'restUrl'    => esc_url_raw( rest_url( 'hof/v1/' ) ),
                // Visitors need none, and a cached page would hand them one that
                // has expired: every request with it is refused.
                'nonce'      => is_user_logged_in() ? wp_create_nonce( 'wp_rest' ) : '',
                'state'      => Resolver::parse_request_filters(),
                // The word in /page/2/, which a translation can change.
                'pageBase'   => PageNumber::word(),
                'prettyUrls' => $this->pretty_urls_config(),
            ] )
        );

        if ( $this->is_vite_dev() ) {
            $base = $this->vite_dev_url();

            // Dev server only: Vite serves these with its own cache busting, so a
            // version query string would only break module resolution.
            wp_enqueue_script( 'hof-vite-public-client', $base . '/@vite/client', [], null, true ); // phpcs:ignore WordPress.WP.EnqueuedResourceParameters.MissingVersion

            wp_register_script(
                'hof-public-main',
                $base . '/' . self::ENTRY,
                [ 'hof-vite-public-client' ],
                null, // phpcs:ignore WordPress.WP.EnqueuedResourceParameters.MissingVersion
                true
            );
            wp_add_inline_script( 'hof-public-main', $inline, 'before' );
            wp_enqueue_script( 'hof-public-main' );
            return;
        }

        $manifest = $this->read_manifest();
        if ( ! $manifest || ! isset( $manifest[ self::ENTRY ] ) ) {
            // Frontend should never spam admin notices — fail silently.
            return;
        }

        $entry = $manifest[ self::ENTRY ];

        wp_register_script(
            'hof-public-main',
            HOF_PLUGIN_URL . 'assets/dist/' . $entry['file'],
            [],
            HOF_VERSION,
            true
        );
        wp_add_inline_script( 'hof-public-main', $inline, 'before' );
        wp_enqueue_script( 'hof-public-main' );

        $seen = [];
        $css_enqueue = static function ( string $css_path ) use ( &$seen ) {
            if ( isset( $seen[ $css_path ] ) ) return;
            $seen[ $css_path ] = true;
            wp_enqueue_style(
                'hof-public-' . md5( $css_path ),
                HOF_PLUGIN_URL . 'assets/dist/' . $css_path,
                [],
                HOF_VERSION
            );
        };
        foreach ( $entry['css'] ?? [] as $css ) {
            $css_enqueue( $css );
        }
        foreach ( $entry['imports'] ?? [] as $import ) {
            if ( ! isset( $manifest[ $import ] ) ) continue;
            foreach ( $manifest[ $import ]['css'] ?? [] as $css ) {
                $css_enqueue( $css );
            }
        }
    }

    /**
     * Tell the script whether it can change the lists without loading the page.
     * Where there are none, on a product or in the cart, tell it where the shop is.
     */
    public function say_which_lists_follow(): void {
        $says = sprintf( 'window.hofPublic.onlyBlocks = %s;', QueryHook::only_blocks_follow() ? 'true' : 'false' );
        if ( QueryHook::leads_to_shop() ) {
            // Without permalinks, WooCommerce sends the shop's page to the archive and loses the filter.
            $shop  = get_post_type_archive_link( 'product' ) ?: wc_get_page_permalink( 'shop', '' );
            $says .= sprintf( 'window.hofPublic.shop = %s;', wp_json_encode( (string) $shop ) );
        }
        wp_add_inline_script( 'hof-public-main', $says, 'before' );
    }

    /**
     * Pretty-URL config for the client encoder, or null when pretty links
     * must not render here. Gated on PrettySurface::context() — the same
     * "is this request a rule-bearing storefront surface" check SeoManager's
     * 301/canonical layer and Renderer's crawlable links use, so an
     * off-surface page (builder/shortcode page, shop-as-front-page) ships no
     * prettyUrls config and the client falls back to query-string URLs
     * exactly like the server does there.
     *
     * Ships the path-eligible facets in canonical order, `facetOrder` (every
     * configured facet name, path-eligible or not, in saved order — the
     * client needs the full list to reproduce UrlCodec::encode()'s tail
     * ordering byte-for-byte, not just the path-eligible subset), and
     * value→slug maps for every path-eligible facet (taxonomy included —
     * see SlugMapper::client_map(); over-cap facets are simply absent from
     * both `facets` and `slugMaps`, so the client falls back to the query
     * tail exactly like the server).
     *
     * @return array<string, mixed>|null
     */
    private function pretty_urls_config(): ?array {
        $ctx = PrettySurface::context();
        if ( ! $ctx ) {
            return null;
        }
        $codec = FilterState::codec();
        if ( ! $codec ) {
            return null;
        }
        // Reuse the SlugMapper FilterState::codec() already built from the
        // same facet defs, rather than constructing a second instance — a
        // second instance would double the bounded probe query per facet
        // (SlugMapper::build_map()) on every request that ships this config.
        $mapper = FilterState::mapper();

        $defs = (array) get_option( Indexer::OPTION_FACETS, [] );

        $facet_order = [];
        $facets      = [];
        $slug_maps   = [];
        foreach ( $defs as $def ) {
            if ( ! is_array( $def ) || ! isset( $def['name'] ) ) {
                continue;
            }
            $name          = (string) $def['name'];
            $facet_order[] = $name;

            if ( ! $codec->is_path_facet( $def ) ) {
                continue;
            }
            $facets[] = $name;
            $map      = $mapper?->client_map( $name );
            if ( $map !== null ) {
                $slug_maps[ $name ] = $map;
            }
        }

        return [
            'base'       => PrettyUrls::base(),
            'basePath'   => $ctx['base_path'],
            'facets'     => $facets,
            'facetOrder' => $facet_order,
            'slugMaps'   => $slug_maps,
        ];
    }

    public function script_as_module( string $tag, string $handle, string $src ): string {
        if ( ! in_array( $handle, self::MODULE_HANDLES, true ) ) {
            return $tag;
        }
        // WP concatenates [wp_add_inline_script 'before'] + [main src tag] +
        // ['after'] into $tag. Touch ONLY the src tag so any inline-before
        // bootstrap (window.hofPublic = …) survives. The match tolerates
        // attribute order across WP versions (6.x had src first; 7.x puts id
        // first). Same shape as MenuRegistrar::script_as_module.
        //
        // Mark the tag WordPress printed as a module: drop any type= it
        // carries and add type="module", leaving id and other attributes alone.
        $pattern  = '#<script\b[^>]*\bsrc=(["\'])' . preg_quote( $src, '#' ) . '\1[^>]*>#';
        $replaced = preg_replace_callback(
            $pattern,
            static function ( array $m ): string {
                $open = (string) preg_replace( '#\s+type=(["\'])[^"\']*\1#', '', $m[0] );
                return '<script type="module"' . substr( $open, strlen( '<script' ) );
            },
            $tag,
            1
        );
        return $replaced ?? $tag;
    }

    /**
     * Print CSS tokens scoped to .hof-facet / .hof-results on the frontend.
     *
     * Same tokens as the admin (single source of truth via filter), but
     * scoped to HOF surfaces so we don't leak vars into the theme.
     */
    public function print_token_block(): void {
        /**
         * Mirrors `hof_admin_css_tokens` — same shape, separate filter so
         * frontend can diverge from the dashboard if desired.
         *
         * @param array<string, string> $tokens
         */
        // The token contract is documented in the project's theming notes.
        // What's shipped here is the curated set people typically want to
        // override (brand colors, radii, focus ring, label/count/input chrome).
        // The CSS bundle defines ~50 more tokens with sensible defaults — any
        // of them can be added to this filter from theme code without
        // touching the bundle.
        $tokens = (array) apply_filters( 'hof_public_css_tokens', apply_filters( 'hof_admin_css_tokens',
            // What the admin saved under Design tokens, over the defaults. The
            // filters still get the last word.
            array_merge( DesignTokens::defaults(), DesignTokens::saved_overrides() )
        ) );

        if ( empty( $tokens ) ) {
            return;
        }

        $lines = [];
        foreach ( $tokens as $key => $value ) {
            $safe_key   = preg_replace( '/[^a-zA-Z0-9_-]/', '', (string) $key );
            $safe_value = str_replace( [ '<', '>', '{', '}' ], '', (string) $value );
            if ( $safe_key === '' || $safe_value === '' ) continue;
            $lines[] = sprintf( '%s: %s;', $safe_key, $safe_value );
        }

        printf(
            '<style id="hof-tokens">.hof-facet, .hof-results, .hof-active-filters { %s }</style>',
            implode( ' ', $lines ) // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- sanitized above.
        );
    }

    /**
     * Print the site CSS saved under Design tokens, after the token block.
     * Sanitized on save and again here; scoped to one facet when asked.
     */
    public function print_custom_css(): void {
        $css = DesignTokens::public_css();
        if ( $css === '' ) {
            return;
        }
        printf(
            '<style id="hof-custom-css">%s</style>',
            $css // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- DesignTokens::sanitize_css() leaves no '<' that starts a tag, and no unsafe declarations.
        );
    }

    // ── Helpers ─────────────────────────────────────────────────────────────

    private function is_vite_dev(): bool {
        return defined( 'HOF_VITE_DEV' ) && HOF_VITE_DEV;
    }

    private function vite_dev_url(): string {
        if ( defined( 'HOF_VITE_DEV' ) && is_string( HOF_VITE_DEV ) ) {
            return rtrim( HOF_VITE_DEV, '/' );
        }
        return 'http://localhost:5173';
    }

    private function read_manifest(): ?array {
        static $cache = null;
        if ( $cache !== null ) {
            return $cache ?: null;
        }

        $path = HOF_PLUGIN_DIR . 'assets/dist/.vite/manifest.json';
        if ( ! is_readable( $path ) ) {
            $cache = false;
            return null;
        }

        $raw     = file_get_contents( $path ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- local file inside the plugin, not a URL.
        $decoded = $raw !== false ? json_decode( $raw, true ) : null;
        $cache   = is_array( $decoded ) ? $decoded : false;

        return is_array( $decoded ) ? $decoded : null;
    }
}
