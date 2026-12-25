<?php
/**
 * MenuRegistrar — registers the HOF admin page and enqueues the SPA bundle.
 *
 * Bridges the Vite-built React app into wp-admin:
 *   1. Adds a top-level menu page.
 *   2. Reads assets/dist/.vite/manifest.json to resolve hashed JS/CSS files.
 *   3. Injects window.hofAdmin (REST URL, nonce, initial facets, CSS tokens)
 *      as an inline script that runs before the deferred ES module loads.
 *
 * Local dev: define HOF_VITE_DEV in wp-config.php (true or a URL like
 * 'http://localhost:5173') to bypass the manifest and load directly from the
 * Vite dev server with HMR.
 *
 * @package HookedOnFacets
 */

declare(strict_types=1);

namespace HookedOnFacets\Admin;

use HookedOnFacets\Api\PostTypeSettings;
use HookedOnFacets\Contracts\Bootable;
use HookedOnFacets\Design\DesignTokens;
use HookedOnFacets\Indexer;

defined( 'ABSPATH' ) || exit;

final class MenuRegistrar implements Bootable {

    public const PAGE_SLUG = 'hooked-on-facets';

    /** Vite entry path — matches the input key in vite.config.js. */
    private const ENTRY = 'admin/src/main.jsx';

    /** Script handles we tag as type="module" via script_loader_tag. */
    private const MODULE_HANDLES = [ 'hof-admin-main', 'hof-vite-client' ];

    /**
     * The mark's three planes on a 20px grid: path, color at rest, opacity when
     * the menu item is current. Lit like the logo (light top, mid left, deep
     * right). The vertical edges sit on whole pixels so they stay sharp on 1x
     * displays. Shell.jsx draws the same paths in the app's header.
     */
    private const MARK_PLANES = [
        [ 'M10 3.4L17 7.44L10 11.48L3 7.44Z', '#9A93EA', '1' ],
        [ 'M3 7.44L10 11.48L10 19.57L3 15.52Z', '#7F77DD', '.72' ],
        [ 'M17 7.44L17 15.52L10 19.57L10 11.48Z', '#534AB7', '.45' ],
    ];

    public function register_hooks(): void {
        add_action( 'admin_menu',            [ $this, 'register_menu' ] );
        add_action( 'admin_enqueue_scripts', [ $this, 'enqueue_assets' ] );
        add_filter( 'script_loader_tag',     [ $this, 'script_as_module' ], 10, 3 );
    }

    public function register_menu(): void {
        // One top-level item and no submenu: the nine screens live in the
        // app's own rail, so WordPress's sidebar stays a single entry.
        add_menu_page(
            __( 'hooked on facets', 'hooked-on-facets' ),
            __( 'hooked on facets', 'hooked-on-facets' ),
            'manage_options',
            self::PAGE_SLUG,
            [ $this, 'render_page' ],
            // wp-admin sets $plugin_page before it builds the menu.
            self::menu_icon( ( $GLOBALS['plugin_page'] ?? '' ) === self::PAGE_SLUG ),
            58
        );
    }

    /**
     * The brand mark for WordPress's menu, as a data URI.
     *
     * WordPress repaints base64 menu icons: svg-painter.js rewrites every
     * double-quoted fill to one color from the admin color scheme, which turns
     * a mark made of colored planes into a flat blob. Ours are single-quoted,
     * so they stay as they are in every scheme:
     *
     *  - At rest the mark has its colors. The purples are one step lighter than
     *    the logo's so the deep plane doesn't sink into a dark menu.
     *  - On our own screen the item sits on the scheme's highlight color, where
     *    purple is hard to see. The planes are white there and told apart by
     *    opacity. The spark stays coral.
     */
    public static function menu_icon( bool $current ): string {
        $planes = '';
        foreach ( self::MARK_PLANES as [ $path, $color, $opacity ] ) {
            $planes .= $current
                ? sprintf( "<path d='%s' fill='#fff' fill-opacity='%s'/>", $path, $opacity )
                : sprintf( "<path d='%s' fill='%s'/>", $path, $color );
        }

        $svg = '<svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 20 20">'
            . $planes
            . "<circle cx='10' cy='2.6' r='2.1' fill='#D85A30'/>"
            . '</svg>';

        return 'data:image/svg+xml;base64,' . base64_encode( $svg ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_encode -- inline SVG menu icon, the WordPress-documented data URI form.
    }

    /**
     * The white mark while the item is pointed at or has the keyboard focus,
     * because WordPress gives it the highlight color then too. svg-painter.js
     * sets the resting mark with !important, so no rule can replace it: it is
     * shrunk away, and the white one is drawn in its place.
     */
    private static function highlight_css(): string {
        $item = '#adminmenu #toplevel_page_' . self::PAGE_SLUG;
        return sprintf(
            '%1$s:hover .wp-menu-image, %1$s a:focus-visible .wp-menu-image { background-size: 0; }'
            . ' %1$s:hover .wp-menu-image::before, %1$s a:focus-visible .wp-menu-image::before'
            . ' { content: ""; display: block; height: 100%%; padding: 0; background: url("%2$s") center / 20px no-repeat; }',
            $item,
            self::menu_icon( true )
        );
    }

    public function render_page(): void {
        // React owns everything inside. We only print the mount point. The app
        // is English, so a right-to-left site must not mirror it.
        echo '<div id="hof-admin-root" class="hof-admin" dir="ltr" lang="en"></div>';
    }

    public function enqueue_assets( string $hook ): void {
        if ( current_user_can( 'manage_options' ) ) {
            wp_add_inline_style( 'wp-admin', self::highlight_css() );
        }
        if ( $hook !== 'toplevel_page_' . self::PAGE_SLUG ) {
            return;
        }

        $tokens = $this->css_tokens();
        $inline = sprintf(
            'window.hofAdmin = %s;',
            wp_json_encode( [
                'restUrl'            => esc_url_raw( rest_url( 'hof/v1/' ) ),
                'nonce'              => wp_create_nonce( 'wp_rest' ),
                'facets'             => array_values( (array) get_option( Indexer::OPTION_FACETS, [] ) ),
                // Sent back with every save, so two admins can't undo each other.
                'facetsRevision'     => \HookedOnFacets\Plugin::instance()->make( Indexer::class )->facets_revision(),
                'tokens'             => $tokens,
                // Editable design tokens and site CSS (Design tokens screen).
                'designTokens'       => DesignTokens::get(),
                'productsIndexed'    => Indexer::count_objects( 'product' ),
                // Names for the types that are switched off: the index stats
                // only name the ones they cover.
                'postTypes'          => array_map( static fn( object $type ): string => (string) $type->labels->name, PostTypeSettings::registered() ),
                'telemetry'          => $this->load_telemetry_snapshot(),
                'version'            => HOF_VERSION,
                // True when the HOF Pro add-on is active (unlocks the
                // signature displays + the AI/License screens in the SPA).
                'proActive'          => (bool) apply_filters( 'hof_pro_active', false ),
                'availableDisplays'  => \HookedOnFacets\Facets\Displays::available(),
                'woocommerceActive'  => function_exists( 'WC' ) || class_exists( \WooCommerce::class ),
                'acfActive'          => function_exists( 'acf_get_field_groups' ) && function_exists( 'acf_get_fields' ),
                'metaboxActive'      => function_exists( 'rwmb_meta' ) && function_exists( 'rwmb_get_registry' ),
                'podsActive'         => function_exists( 'pods' ) && function_exists( 'pods_api' ),
            ] )
        );

        $style_handle = 'wp-admin';
        if ( $this->is_vite_dev() ) {
            $this->enqueue_dev( $inline );
        } else {
            $handle = $this->enqueue_prod( $inline );
            if ( $handle === null ) {
                return;
            }
            $style_handle = $handle;
        }

        // Tokens live as inline CSS scoped to the admin shell — no rebuild needed
        // when the hof_admin_css_tokens filter changes them at runtime. Attached
        // to the app's own stylesheet (not wp-admin's) so it prints AFTER the
        // defaults in tokens.css; at equal specificity the later rule wins, and
        // before this the bundle's defaults silently beat the filter.
        wp_add_inline_style( $style_handle, $this->token_css_block( $tokens ) );
    }

    public function script_as_module( string $tag, string $handle, string $src ): string {
        if ( ! in_array( $handle, self::MODULE_HANDLES, true ) ) {
            return $tag;
        }
        // WP concatenates [wp_add_inline_script 'before'] + [main src tag] +
        // ['after'] into the $tag handed to this filter. Replace ONLY the
        // src tag so the inline window.hofAdmin bootstrap survives.
        //
        // WP 6.x rendered `<script src="…" id="…"></script>` (src first);
        // WP 7.0 swapped to `<script id="…" src="…"></script>`. The old
        // regex anchored on `<script src=`, so on 7.0 the module rewrite
        // became a no-op and our ES bundle loaded as a classic script —
        // colliding with the top-level `let wp = …` declarations across
        // core's wp-includes/js/dist scripts. The match below doesn't care
        // about attribute order.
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

    // ── Asset enqueue paths ─────────────────────────────────────────────────

    private function enqueue_dev( string $inline ): void {
        $base = $this->vite_dev_url();

        // Dev server only: Vite serves these with its own cache busting, so a
        // version query string would only break module resolution.
        wp_enqueue_script( 'hof-vite-client', $base . '/@vite/client', [], null, true ); // phpcs:ignore WordPress.WP.EnqueuedResourceParameters.MissingVersion

        wp_register_script(
            'hof-admin-main',
            $base . '/' . self::ENTRY,
            [ 'hof-vite-client' ],
            null, // phpcs:ignore WordPress.WP.EnqueuedResourceParameters.MissingVersion
            true
        );
        wp_add_inline_script( 'hof-admin-main', $inline, 'before' );
        wp_enqueue_script( 'hof-admin-main' );
    }

    /**
     * @return string|null The handle of the app's stylesheet, or null when the
     *                     build is missing. Falls back to 'wp-admin' when the
     *                     bundle carries no CSS of its own.
     */
    private function enqueue_prod( string $inline ): ?string {
        $manifest = $this->read_manifest();
        if ( ! $manifest || ! isset( $manifest[ self::ENTRY ] ) ) {
            add_action( 'admin_notices', static function (): void {
                printf(
                    '<div class="notice notice-error"><p>%s</p></div>',
                    esc_html__( 'hooked on facets: admin assets are missing. Run `npm install && npm run build` in the plugin directory.', 'hooked-on-facets' )
                );
            } );
            return null;
        }

        $entry = $manifest[ self::ENTRY ];

        wp_register_script(
            'hof-admin-main',
            HOF_PLUGIN_URL . 'assets/dist/' . $entry['file'],
            [],
            HOF_VERSION,
            true
        );
        wp_add_inline_script( 'hof-admin-main', $inline, 'before' );
        wp_enqueue_script( 'hof-admin-main' );

        return $this->enqueue_manifest_css( $manifest, $entry ) ?? 'wp-admin';
    }

    /**
     * @return string|null The last stylesheet handle enqueued.
     */
    private function enqueue_manifest_css( array $manifest, array $entry ): ?string {
        $seen = [];
        $last = null;

        $enqueue = static function ( string $css_path ) use ( &$seen, &$last ) {
            if ( isset( $seen[ $css_path ] ) ) {
                return;
            }
            $seen[ $css_path ] = true;
            $last              = 'hof-admin-' . md5( $css_path );
            wp_enqueue_style(
                'hof-admin-' . md5( $css_path ),
                HOF_PLUGIN_URL . 'assets/dist/' . $css_path,
                [],
                HOF_VERSION
            );
        };

        foreach ( $entry['css'] ?? [] as $css ) {
            $enqueue( $css );
        }
        // Pick up CSS from imported chunks too.
        foreach ( $entry['imports'] ?? [] as $import ) {
            if ( ! isset( $manifest[ $import ] ) ) {
                continue;
            }
            foreach ( $manifest[ $import ]['css'] ?? [] as $css ) {
                $enqueue( $css );
            }
        }

        return $last;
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

    /**
     * Telemetry snapshot for the initial Dashboard render — saves the SPA a
     * round trip on first paint.
     *
     * @return array<string, mixed>
     */
    private function load_telemetry_snapshot(): array {
        $recorder = \HookedOnFacets\Plugin::instance()->make( \HookedOnFacets\Telemetry\Recorder::class );
        return $recorder->snapshot();
    }

    /**
     * Default CSS custom-property tokens for the HOF admin and public surfaces.
     *
     * @return array<string, string>
     */
    private function css_tokens(): array {
        /**
         * Filter the HOF admin CSS variable tokens. Same shape as the public
         * runtime will read; the two stay in sync because the option lookup
         * happens server-side.
         *
         * @param array<string, string> $tokens
         */
        // The accent colors saved under Design tokens flow into the admin too;
        // neutrals, layout and font tokens stay the admin's own.
        $saved = array_intersect_key( DesignTokens::saved_overrides(), array_flip( DesignTokens::ADMIN_TOKENS ) );

        return apply_filters( 'hof_admin_css_tokens', $saved + [
            '--hof-primary'    => '#534AB7',
            '--hof-on-primary' => '#FFFFFF',
            '--hof-surface'    => '#FFFFFF',
            '--hof-bg'         => '#F7F7F5',
            '--hof-border'     => '#E6E4DF',
            '--hof-text'       => '#1C1B19',
            '--hof-muted'      => '#62615C',
            '--hof-danger'     => '#D85A30',
            '--hof-radius-ui'  => '8px',
            '--hof-space'      => '8px',
            '--hof-font'       => "'Geist Variable', 'Geist', -apple-system, BlinkMacSystemFont, 'Helvetica Neue', Arial, sans-serif",
        ] );
    }

    /**
     * @param array<string, string> $tokens
     */
    private function token_css_block( array $tokens ): string {
        $lines = [];
        foreach ( $tokens as $key => $value ) {
            // Tokens are filter-controlled; defensively strip anything that could break out.
            $safe_key   = preg_replace( '/[^a-zA-Z0-9_-]/', '', $key );
            $safe_value = str_replace( [ '<', '>', '{', '}' ], '', (string) $value );
            if ( $safe_key === '' || $safe_value === '' ) {
                continue;
            }
            $lines[] = sprintf( '%s: %s;', $safe_key, $safe_value );
        }
        // The page body is included so the WordPress content area behind the
        // app follows --hof-bg when a filter changes it.
        return 'body.toplevel_page_hooked-on-facets, .hof-admin, #hof-admin-root { ' . implode( ' ', $lines ) . ' }';
    }
}
