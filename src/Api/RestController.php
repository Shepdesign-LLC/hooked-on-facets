<?php
/**
 * RestController — exposes HOF over /wp-json/hof/v1/*.
 *
 * Endpoints:
 *   GET  /facets              → list configured facet definitions
 *   POST /filter              → resolve filter state to IDs + drill-down counts
 *   POST /reindex (admin)     → trigger full reindex
 *   GET  /reindex/status (admin) → current index stats (rows, objects, per-facet)
 *   GET  /indexer/stats (admin)  → item counts per post type + per-facet values / status
 *   GET  /sources (admin)        → what a facet can read from, per post type
 *   GET|PUT /post-types (admin)  → which post types the index covers
 *   GET|PUT /tokens (admin)      → design tokens + site CSS
 *   POST /facets/preview (admin) → run an unsaved facet against live content
 *   GET  /telemetry (admin)   → resolver timings + hooked-loop counts
 *   DELETE /telemetry (admin) → reset all telemetry counters
 *
 * @package HookedOnFacets
 */

declare(strict_types=1);

namespace HookedOnFacets\Api;

use HookedOnFacets\Contracts\Bootable;
use HookedOnFacets\Design\DesignTokens;
use HookedOnFacets\Filter\Resolver;
use HookedOnFacets\Indexer;
use HookedOnFacets\Integrations\Acf;
use HookedOnFacets\Integrations\MetaBox;
use HookedOnFacets\Integrations\Pods;
use HookedOnFacets\Integrations\WooCommerce;
use HookedOnFacets\Seo\SeoManager;
use HookedOnFacets\Telemetry\Recorder;

defined( 'ABSPATH' ) || exit;

final class RestController implements Bootable {

    public const NAMESPACE_V1 = 'hof/v1';

    public function __construct(
        private readonly Resolver $resolver,
        private readonly Indexer $indexer,
        private readonly ?Recorder $recorder = null,
        private readonly ?WooCommerce $woocommerce = null,
        private readonly ?Acf $acf = null,
        private readonly ?MetaBox $metabox = null,
        private readonly ?Pods $pods = null,
        private readonly ?SeoManager $seo = null,
    ) {}

    public function register_hooks(): void {
        add_action( 'rest_api_init', [ $this, 'register_routes' ] );
    }

    public function register_routes(): void {
        register_rest_route( self::NAMESPACE_V1, '/facets', [
            'methods'             => \WP_REST_Server::READABLE,
            'callback'            => [ $this, 'list_facets' ],
            'permission_callback' => '__return_true',
        ] );

        register_rest_route( self::NAMESPACE_V1, '/facets', [
            'methods'             => \WP_REST_Server::EDITABLE,
            'callback'            => [ $this, 'save_facets' ],
            'permission_callback' => static fn() => current_user_can( 'manage_options' ),
            'args'                => [
                'facets' => [
                    'type'     => 'array',
                    'required' => true,
                ],
            ],
        ] );

        register_rest_route( self::NAMESPACE_V1, '/filter', [
            'methods'             => \WP_REST_Server::CREATABLE,
            'callback'            => [ $this, 'apply_filter' ],
            'permission_callback' => '__return_true',
            'args'                => [
                'filters'  => [
                    'type'     => 'object',
                    'required' => false,
                    'default'  => [],
                ],
                'page'     => [
                    'type'    => 'integer',
                    'default' => 1,
                    'minimum' => 1,
                ],
                'per_page' => [
                    'type'    => 'integer',
                    'default' => 20,
                    'minimum' => 1,
                    'maximum' => 100,
                ],
            ],
        ] );

        register_rest_route( self::NAMESPACE_V1, '/reindex', [
            'methods'             => \WP_REST_Server::CREATABLE,
            'callback'            => [ $this, 'reindex' ],
            'permission_callback' => static fn() => current_user_can( 'manage_options' ),
            'args'                => [
                'mode' => [
                    'type'     => 'string',
                    'enum'     => [ 'sync', 'background' ],
                    'required' => false,
                ],
            ],
        ] );

        register_rest_route( self::NAMESPACE_V1, '/reindex/status', [
            'methods'             => \WP_REST_Server::READABLE,
            'callback'            => [ $this, 'reindex_status' ],
            'permission_callback' => static fn() => current_user_can( 'manage_options' ),
        ] );

        register_rest_route( self::NAMESPACE_V1, '/sources', [
            'methods'             => \WP_REST_Server::READABLE,
            'callback'            => [ $this, 'sources' ],
            'permission_callback' => static fn() => current_user_can( 'manage_options' ),
            'args'                => [
                'post_type' => [ 'type' => 'string', 'required' => true ],
            ],
        ] );

        register_rest_route( self::NAMESPACE_V1, '/facets/preview', [
            'methods'             => \WP_REST_Server::CREATABLE,
            'callback'            => [ $this, 'preview_facet' ],
            'permission_callback' => static fn() => current_user_can( 'manage_options' ),
            'args'                => [
                'facet'     => [ 'type' => 'object', 'required' => true ],
                'selection' => [ 'type' => 'object', 'required' => false, 'default' => [] ],
            ],
        ] );

        register_rest_route( self::NAMESPACE_V1, '/tokens', [
            [
                'methods'             => \WP_REST_Server::READABLE,
                'callback'            => [ $this, 'get_tokens' ],
                'permission_callback' => static fn() => current_user_can( 'manage_options' ),
            ],
            [
                'methods'             => \WP_REST_Server::EDITABLE,
                'callback'            => [ $this, 'save_tokens' ],
                'permission_callback' => static fn() => current_user_can( 'manage_options' ),
                'args'                => [
                    'tokens'     => [ 'type' => 'object', 'required' => false ],
                    'custom_css' => [ 'type' => 'string', 'required' => false ],
                    'scope'      => [ 'type' => 'string', 'enum' => [ 'site', 'facet' ], 'required' => false ],
                    'facet'      => [ 'type' => 'string', 'required' => false ],
                ],
            ],
        ] );

        register_rest_route( self::NAMESPACE_V1, '/post-types', [
            [
                'methods'             => \WP_REST_Server::READABLE,
                'callback'            => [ $this, 'list_post_types' ],
                'permission_callback' => static fn() => current_user_can( 'manage_options' ),
            ],
            [
                'methods'             => \WP_REST_Server::EDITABLE,
                'callback'            => [ $this, 'save_post_types' ],
                'permission_callback' => static fn() => current_user_can( 'manage_options' ),
                'args'                => [
                    'indexed' => [ 'type' => 'array', 'required' => true ],
                ],
            ],
        ] );

        register_rest_route( self::NAMESPACE_V1, '/indexer/stats', [
            'methods'             => \WP_REST_Server::READABLE,
            'callback'            => [ $this, 'indexer_stats' ],
            'permission_callback' => static fn() => current_user_can( 'manage_options' ),
        ] );

        register_rest_route( self::NAMESPACE_V1, '/telemetry', [
            [
                'methods'             => \WP_REST_Server::READABLE,
                'callback'            => [ $this, 'telemetry' ],
                'permission_callback' => static fn() => current_user_can( 'manage_options' ),
            ],
            [
                'methods'             => \WP_REST_Server::DELETABLE,
                'callback'            => [ $this, 'reset_telemetry' ],
                'permission_callback' => static fn() => current_user_can( 'manage_options' ),
            ],
        ] );

        register_rest_route( self::NAMESPACE_V1, '/seo-settings', [
            [
                'methods'             => \WP_REST_Server::READABLE,
                'callback'            => [ $this, 'get_seo_settings' ],
                'permission_callback' => static fn() => current_user_can( 'manage_options' ),
            ],
            [
                'methods'             => \WP_REST_Server::EDITABLE,
                'callback'            => [ $this, 'save_seo_settings' ],
                'permission_callback' => static fn() => current_user_can( 'manage_options' ),
            ],
        ] );

        register_rest_route( self::NAMESPACE_V1, '/integrations/woocommerce/suggest', [
            'methods'             => \WP_REST_Server::READABLE,
            'callback'            => [ $this, 'suggest_woocommerce_facets' ],
            'permission_callback' => static fn() => current_user_can( 'manage_options' ),
        ] );

        register_rest_route( self::NAMESPACE_V1, '/integrations/acf/suggest', [
            'methods'             => \WP_REST_Server::READABLE,
            'callback'            => [ $this, 'suggest_acf_facets' ],
            'permission_callback' => static fn() => current_user_can( 'manage_options' ),
        ] );

        register_rest_route( self::NAMESPACE_V1, '/integrations/metabox/suggest', [
            'methods'             => \WP_REST_Server::READABLE,
            'callback'            => [ $this, 'suggest_metabox_facets' ],
            'permission_callback' => static fn() => current_user_can( 'manage_options' ),
        ] );

        register_rest_route( self::NAMESPACE_V1, '/integrations/pods/suggest', [
            'methods'             => \WP_REST_Server::READABLE,
            'callback'            => [ $this, 'suggest_pods_facets' ],
            'permission_callback' => static fn() => current_user_can( 'manage_options' ),
        ] );
    }

    public function suggest_woocommerce_facets( \WP_REST_Request $request ): \WP_REST_Response {
        if ( ! $this->woocommerce || ! $this->woocommerce->is_active() ) {
            return new \WP_REST_Response( [
                'available' => false,
                'reason'    => 'WooCommerce is not active on your site.',
                'facets'    => [],
            ], 200 );
        }
        $existing = (array) get_option( Indexer::OPTION_FACETS, [] );
        return new \WP_REST_Response( [
            'available' => true,
            'facets'    => $this->woocommerce->suggest( $existing ),
        ], 200 );
    }

    public function suggest_acf_facets( \WP_REST_Request $request ): \WP_REST_Response {
        if ( ! $this->acf || ! $this->acf->is_active() ) {
            return new \WP_REST_Response( [
                'available' => false,
                'reason'    => 'Advanced Custom Fields is not active on your site.',
                'facets'    => [],
            ], 200 );
        }
        $existing = (array) get_option( Indexer::OPTION_FACETS, [] );
        return new \WP_REST_Response( [
            'available' => true,
            'facets'    => $this->acf->suggest( $existing ),
        ], 200 );
    }

    public function suggest_metabox_facets( \WP_REST_Request $request ): \WP_REST_Response {
        if ( ! $this->metabox || ! $this->metabox->is_active() ) {
            return new \WP_REST_Response( [
                'available' => false,
                'reason'    => 'Meta Box is not active on your site.',
                'facets'    => [],
            ], 200 );
        }
        $existing = (array) get_option( Indexer::OPTION_FACETS, [] );
        return new \WP_REST_Response( [
            'available' => true,
            'facets'    => $this->metabox->suggest( $existing ),
        ], 200 );
    }

    public function suggest_pods_facets( \WP_REST_Request $request ): \WP_REST_Response {
        if ( ! $this->pods || ! $this->pods->is_active() ) {
            return new \WP_REST_Response( [
                'available' => false,
                'reason'    => 'Pods is not active on your site.',
                'facets'    => [],
            ], 200 );
        }
        $existing = (array) get_option( Indexer::OPTION_FACETS, [] );
        return new \WP_REST_Response( [
            'available' => true,
            'facets'    => $this->pods->suggest( $existing ),
        ], 200 );
    }

    public function get_seo_settings( \WP_REST_Request $request ): \WP_REST_Response {
        if ( ! $this->seo ) {
            return new \WP_REST_Response( [ 'available' => false, 'settings' => SeoManager::defaults() ], 200 );
        }
        $pretty = \HookedOnFacets\Routing\PrettyUrls::settings();
        return new \WP_REST_Response( [
            'available'   => true,
            'settings'    => $this->seo->settings(),
            'pretty_urls' => [
                'enabled'   => $pretty['enabled'],
                'base'      => \HookedOnFacets\Routing\Slug::readable( $pretty['base'] ),
                'available' => \HookedOnFacets\Routing\PrettyUrls::available(),
                'warning'   => \HookedOnFacets\Routing\PrettyUrls::base_collision_warning( $pretty['base'] ),
            ],
        ], 200 );
    }

    public function save_seo_settings( \WP_REST_Request $request ): \WP_REST_Response {
        if ( ! $this->seo ) {
            return new \WP_REST_Response( [ 'ok' => false, 'error' => 'SEO settings unavailable' ], 503 );
        }
        // Coerce only the known keys against the defaults' types — unknown keys
        // are dropped, missing keys keep their default.
        $raw   = (array) $request->get_param( 'settings' );
        $clean = [];
        foreach ( SeoManager::defaults() as $key => $default ) {
            if ( ! array_key_exists( $key, $raw ) ) {
                continue;
            }
            $clean[ $key ] = is_bool( $default )
                ? (bool) $raw[ $key ]
                : ( is_int( $default ) ? max( 1, (int) $raw[ $key ] ) : sanitize_text_field( (string) $raw[ $key ] ) );
        }
        $this->seo->update_settings( $clean );

        $pretty = $request->get_param( 'pretty_urls' );
        if ( is_array( $pretty ) ) {
            \HookedOnFacets\Routing\PrettyUrls::update( [
                'enabled' => ! empty( $pretty['enabled'] ),
                'base'    => (string) ( $pretty['base'] ?? 'filter' ),
            ] );
        }

        return $this->get_seo_settings( $request );
    }

    public function telemetry( \WP_REST_Request $request ): \WP_REST_Response {
        if ( ! $this->recorder ) {
            return new \WP_REST_Response( [
                'resolver' => [ 'avg_ms' => null, 'p50_ms' => null, 'p95_ms' => null, 'p99_ms' => null, 'sample_size' => 0, 'total_calls' => 0 ],
                'loops'    => [ 'count' => 0, 'total_hits' => 0, 'top' => [], 'signatures' => [] ],
                'facets'   => [ 'usage' => [], 'top_values' => [], 'zero_results' => [], 'total' => 0 ],
            ], 200 );
        }
        return new \WP_REST_Response( $this->recorder->snapshot(), 200 );
    }

    public function reset_telemetry( \WP_REST_Request $request ): \WP_REST_Response {
        $this->recorder?->reset();
        return new \WP_REST_Response( $this->recorder ? $this->recorder->snapshot() : [], 200 );
    }

    public function list_facets( \WP_REST_Request $request ): \WP_REST_Response {
        $facets = array_values( array_filter( (array) get_option( Indexer::OPTION_FACETS, [] ), 'is_array' ) );
        if ( ! current_user_can( 'manage_options' ) ) {
            // Where the values come from, such as the name of a private field,
            // is nobody else's business.
            $facets = array_map( static fn( array $f ): array => array_diff_key( $f, [ 'source' => 1, 'kind' => 1 ] ), $facets );
        }

        return new \WP_REST_Response( [ 'facets' => $facets ], 200 );
    }

    public function save_facets( \WP_REST_Request $request ): \WP_REST_Response {
        $raw = $request->get_param( 'facets' );
        if ( ! is_array( $raw ) ) {
            return new \WP_REST_Response( [ 'message' => 'Invalid facets payload.' ], 400 );
        }

        // The screen sends its whole list, so a page opened before somebody
        // else's change would undo it. A script may leave the revision out.
        $revision = (string) $request->get_param( 'revision' );
        if ( $revision !== '' && $revision !== $this->indexer->facets_revision() ) {
            return new \WP_REST_Response( [
                'code'    => 'hof_facets_changed',
                'message' => __( 'These facets were changed in another tab or by someone else, so nothing was saved. Reload the page to get their version, then make your change again.', 'hooked-on-facets' ),
            ], 409 );
        }

        $clean = $this->sanitize_facets( $raw );
        if ( $raw !== [] && $clean === [] ) {
            return new \WP_REST_Response( [ 'message' => __( 'None of these facets could be read, so nothing was saved.', 'hooked-on-facets' ) ], 400 );
        }
        foreach ( $clean as $facet ) {
            if ( strlen( $facet['name'] ) > Indexer::MAX_SLUG ) {
                return new \WP_REST_Response( [ 'message' => sprintf(
                    /* translators: 1: name of a facet, 2: number of characters */
                    __( 'The slug of "%1$s" is longer than %2$d characters, so nothing was saved. Shorten it, then save again.', 'hooked-on-facets' ),
                    $facet['label'] !== '' ? $facet['label'] : $facet['name'],
                    Indexer::MAX_SLUG
                ) ], 400 );
            }
        }
        $stale = $this->indexer->save_facets( $clean );

        return new \WP_REST_Response( [
            'facets'   => $clean,
            'saved'    => true,
            'reindex'  => $stale ? 'needed' : 'none',
            'revision' => $this->indexer->facets_revision(),
        ], 200 );
    }

    /**
     * @param array<int, mixed> $raw
     * @return array<int, array<string, mixed>>
     */
    private function sanitize_facets( array $raw ): array {
        $allowed_kinds    = [ 'taxonomy', 'meta', 'field', 'view' ];
        // Everything renderable now plus the signature (Pro) displays, so a
        // save while the add-on is inactive never rewrites stored Pro facets.
        $allowed_displays = \HookedOnFacets\Facets\Displays::storable();

        $clean = [];
        $seen  = [];
        foreach ( $raw as $def ) {
            if ( ! is_array( $def ) ) {
                continue;
            }

            $name = isset( $def['name'] ) ? sanitize_key( (string) $def['name'] ) : '';
            if ( $name === '' || isset( $seen[ $name ] ) ) {
                continue;
            }

            $kind = isset( $def['kind'] ) ? (string) $def['kind'] : '';
            if ( ! in_array( $kind, $allowed_kinds, true ) ) {
                continue;
            }

            $display = isset( $def['display'] ) ? (string) $def['display'] : 'checkbox';
            if ( ! in_array( $display, $allowed_displays, true ) ) {
                $display = 'checkbox';
            }

            $post_type = isset( $def['post_type'] ) ? sanitize_key( (string) $def['post_type'] ) : '';
            $settings  = $this->sanitize_settings( $def['settings'] ?? null, $display );

            // Relationship fields store IDs. What they point at decides what is
            // indexed, so it is kept whatever the display's own settings are.
            $resolve = is_array( $def['settings'] ?? null ) ? ( $def['settings']['resolve'] ?? null ) : null;
            if ( $kind === 'meta' && in_array( $resolve, Indexer::RESOLVE_KINDS, true ) ) {
                $settings['resolve'] = $resolve;
            }

            $clean[]       = [
                'name'     => $name,
                'label'    => isset( $def['label'] ) ? sanitize_text_field( (string) $def['label'] ) : $name,
                'source'   => isset( $def['source'] ) ? sanitize_text_field( (string) $def['source'] ) : '',
                'kind'     => $kind,
                'display'  => $display,
                'settings' => $settings,
            ] + ( $post_type !== '' ? [ 'post_type' => $post_type ] : [] );
            $seen[ $name ] = true;
        }

        return $clean;
    }

    /**
     * Sanitize per-facet display settings written by the Blueprint sandbox.
     *
     * Unknown keys are dropped; missing keys default to null so the runtime
     * can fall back to its own defaults without checking for existence.
     *
     * @param mixed $raw
     * @return array<string, mixed>
     */
    private function sanitize_settings( $raw, string $display = '' ): array {
        if ( ! is_array( $raw ) ) {
            return [];
        }

        // View facets carry display-specific orchestration settings, not the
        // swiper sandbox knobs. Dispatch on display so each shape gets its
        // own allowlist.
        if ( $display === 'ask' ) {
            $out = [];
            if ( isset( $raw['placeholder'] ) && is_scalar( $raw['placeholder'] ) ) {
                $out['placeholder'] = sanitize_text_field( (string) $raw['placeholder'] );
            }
            return array_filter( $out, static fn( $v ) => $v !== '' );
        }

        if ( $display === 'pagination' ) {
            $out = [];
            // null/empty per_page → fall back to WP posts_per_page at render
            // time; explicit zero is treated the same as null.
            if ( isset( $raw['per_page'] ) && is_numeric( $raw['per_page'] ) ) {
                $n = max( 0, (int) $raw['per_page'] );
                if ( $n > 0 ) $out['per_page'] = $n;
            }
            if ( isset( $raw['neighbors'] ) && is_numeric( $raw['neighbors'] ) ) {
                $out['neighbors'] = max( 0, min( 5, (int) $raw['neighbors'] ) );
            }
            if ( isset( $raw['show_first_last'] ) ) {
                $out['show_first_last'] = (bool) $raw['show_first_last'];
            }
            if ( isset( $raw['show_prev_next'] ) ) {
                $out['show_prev_next'] = (bool) $raw['show_prev_next'];
            }
            return $out;
        }

        if ( $display === 'toggle' ) {
            $out = [];
            if ( isset( $raw['true_value'] ) && is_scalar( $raw['true_value'] ) ) {
                $out['true_value'] = (string) $raw['true_value'];
            }
            if ( isset( $raw['on_label'] ) && is_scalar( $raw['on_label'] ) ) {
                $out['on_label'] = sanitize_text_field( (string) $raw['on_label'] );
            }
            if ( isset( $raw['off_label'] ) && is_scalar( $raw['off_label'] ) ) {
                $out['off_label'] = sanitize_text_field( (string) $raw['off_label'] );
            }
            return array_filter( $out, static fn( $v ) => $v !== '' );
        }

        if ( $display === 'date_range' ) {
            // 'date' = ISO yyyy-mm-dd; assumes the source meta is already
            // Unix timestamps in facet_numeric. See Facet-Type-Date-Range.md.
            $out = [];
            if ( isset( $raw['format'] ) && in_array( (string) $raw['format'], [ 'date', 'datetime' ], true ) ) {
                $out['format'] = (string) $raw['format'];
            }
            return $out;
        }

        if ( $display === 'visual_dna' ) {
            // target_facet = which color-bearing facet to filter against once
            // the input image/URL/eyedrop resolves to a hex.
            $out = [];
            if ( isset( $raw['target_facet'] ) && is_scalar( $raw['target_facet'] ) ) {
                $out['target_facet'] = sanitize_key( (string) $raw['target_facet'] );
            }
            return array_filter( $out, static fn( $v ) => $v !== '' );
        }

        // Default path — swiper sandbox knobs from the Blueprint UI.
        $allowed_variants   = [ 'Card', 'Grid', 'Swipe' ];
        $allowed_card_sizes = [ 'Small', 'Medium', 'Large' ];
        $allowed_animations = [ 'Spring', 'Linear' ];

        $variant    = isset( $raw['variant'] )   && in_array( (string) $raw['variant'],   $allowed_variants,   true ) ? (string) $raw['variant']   : null;
        $card_size  = isset( $raw['cardSize'] )  && in_array( (string) $raw['cardSize'],  $allowed_card_sizes, true ) ? (string) $raw['cardSize']  : null;
        $animation  = isset( $raw['animation'] ) && in_array( (string) $raw['animation'], $allowed_animations, true ) ? (string) $raw['animation'] : null;
        $deck_depth = isset( $raw['deckDepth'] ) ? max( 1, min( 10, (int) $raw['deckDepth'] ) ) : null;

        // match = 'all' turns a multi-value facet into AND-within-facet (an
        // object must carry every selected value); 'any' (default) is OR. A type
        // without that choice doesn't keep one from the type it had before.
        $has_match = in_array( $display, Resolver::MATCH_ALL_DISPLAYS, true );
        $match     = $has_match && isset( $raw['match'] ) && in_array( (string) $raw['match'], [ 'any', 'all' ], true ) ? (string) $raw['match'] : null;

        $out = array_filter( [
            'variant'   => $variant,
            'cardSize'  => $card_size,
            'deckDepth' => $deck_depth,
            'animation' => $animation,
            'match'     => $match,
        ], static fn( $v ) => $v !== null );

        // Button style is an option on the checkbox and radio displays, not a
        // separate facet type. Unknown values are dropped so the renderer's
        // own defaults (list, pill, outline, counts on, empty values shown) apply.
        if ( in_array( $display, [ 'checkbox', 'radio' ], true ) ) {
            if ( isset( $raw['style'] ) && in_array( (string) $raw['style'], [ 'list', 'buttons' ], true ) ) {
                $out['style'] = (string) $raw['style'];
            }
            if ( isset( $raw['button_shape'] ) && in_array( (string) $raw['button_shape'], [ 'pill', 'square' ], true ) ) {
                $out['button_shape'] = (string) $raw['button_shape'];
            }
            if ( isset( $raw['button_fill'] ) && in_array( (string) $raw['button_fill'], [ 'outline', 'tinted' ], true ) ) {
                $out['button_fill'] = (string) $raw['button_fill'];
            }
            foreach ( [ 'button_count', 'show_empty' ] as $flag ) {
                if ( isset( $raw[ $flag ] ) && is_scalar( $raw[ $flag ] ) ) {
                    $out[ $flag ] = filter_var( $raw[ $flag ], FILTER_VALIDATE_BOOLEAN );
                }
            }
        }

        return $out;
    }

    public function apply_filter( \WP_REST_Request $request ): \WP_REST_Response {
        $raw_filters = $request->get_param( 'filters' );
        $filters     = Resolver::sanitize_filter_state( is_array( $raw_filters ) ? $raw_filters : [] );

        // Visual DNA v2 — optional ordered ID restriction passed as a sibling
        // param. Fold it into the filter state under the reserved key so the
        // resolver sees it the same way it would from URL state.
        $raw_visual_ids = $request->get_param( 'visual_ids' );
        if ( is_array( $raw_visual_ids ) && ! empty( $raw_visual_ids ) ) {
            $filters['_visual_ids'] = $raw_visual_ids;
            // Re-sanitize to coerce types + drop garbage.
            $filters = Resolver::sanitize_filter_state( $filters );
        }

        $page     = max( 1, (int) $request->get_param( 'page' ) );
        $per_page = max( 1, min( 100, (int) $request->get_param( 'per_page' ) ) );

        $result = $this->resolver->resolve( $filters );

        // Pagination is in-PHP for now — small enough lists for MVP. When
        // result sets get huge, push LIMIT/OFFSET into the resolver SQL.
        $total    = is_array( $result['ids'] ) ? count( $result['ids'] ) : null;
        $page_ids = is_array( $result['ids'] )
            ? array_slice( $result['ids'], ( $page - 1 ) * $per_page, $per_page )
            : null;

        // One usage signal per filter action — facet/value popularity and
        // zero-result combos for the admin analytics. Skipped when nothing is
        // filtered (record_filter_usage drops empty / reserved-only states).
        if ( $result['ids'] !== null ) {
            $this->recorder?->record_filter_usage( $filters, (int) $total );
        }

        return new \WP_REST_Response( [
            'ids'         => $page_ids,
            'total'       => $total,
            'counts'      => $result['counts'],
            'page'        => $page,
            'per_page'    => $per_page,
            'unfiltered'  => $result['ids'] === null,
        ], 200 );
    }

    public function reindex( \WP_REST_Request $request ): \WP_REST_Response {
        // Background mode — queue a chunked job (Action Scheduler when
        // available, else wp_cron) and return immediately so the admin doesn't
        // tie up PHP-FPM for large catalogs. The Indexer owns the decision of
        // whether a background run is viable here.
        $mode = (string) ( $request->get_param( 'mode' ) ?? 'background' );
        if ( $mode === 'background' && $this->indexer->can_run_background() ) {
            $job = $this->indexer->queue_reindex_all();
            return new \WP_REST_Response( array_merge( [
                'mode' => 'background',
                'job'  => $job,
            ], $this->collect_index_stats() ), 202 );
        }

        // Synchronous fallback — original behavior. Used by CLI + when no
        // background scheduler is available or `mode=sync` is explicit.
        if ( function_exists( 'set_time_limit' ) ) {
            @set_time_limit( 0 );
        }
        ignore_user_abort( true );

        $started = microtime( true );
        try {
            $count = $this->indexer->reindex_all();
        } catch ( \RuntimeException ) {
            return new \WP_REST_Response( [ 'message' => $this->indexer->background_state()['error'] ], 500 );
        }
        $elapsed = microtime( true ) - $started;

        $stats = $this->collect_index_stats();

        return new \WP_REST_Response( array_merge( [
            'mode'    => 'sync',
            'indexed' => $count,
            'elapsed' => round( $elapsed, 3 ),
        ], $stats ), 200 );
    }

    public function sources( \WP_REST_Request $request ): \WP_REST_Response {
        $post_type = sanitize_key( (string) $request->get_param( 'post_type' ) );
        if ( $post_type === '' || ! post_type_exists( $post_type ) ) {
            return new \WP_REST_Response( [ 'message' => 'Unknown post type.' ], 400 );
        }

        $catalog = new SourceCatalog( [
            'WooCommerce' => fn() => $this->woocommerce && $this->woocommerce->is_active() ? $this->woocommerce->suggest( [] ) : [],
            'ACF'         => fn() => $this->acf && $this->acf->is_active() ? $this->acf->suggest( [] ) : [],
            'Meta Box'    => fn() => $this->metabox && $this->metabox->is_active() ? $this->metabox->suggest( [] ) : [],
            'Pods'        => fn() => $this->pods && $this->pods->is_active() ? $this->pods->suggest( [] ) : [],
        ] );

        return new \WP_REST_Response( [ 'sources' => $catalog->for_post_type( $post_type ) ], 200 );
    }

    /**
     * Run an unsaved facet against live content: values with counts, the
     * matching total and a page of results, without touching the index.
     */
    public function preview_facet( \WP_REST_Request $request ): \WP_REST_Response {
        $raw = $request->get_param( 'facet' );
        if ( ! is_array( $raw ) ) {
            return new \WP_REST_Response( [ 'message' => 'Invalid facet payload.' ], 400 );
        }
        if ( empty( $raw['name'] ) ) {
            $raw['name'] = 'preview';
        }

        $clean = $this->sanitize_facets( [ $raw ] );
        if ( $clean === [] ) {
            return new \WP_REST_Response( [ 'message' => 'Facet is incomplete.' ], 400 );
        }

        $selection = $request->get_param( 'selection' );
        try {
            $result = ( new FacetPreview( $this->indexer ) )->run( $clean[0], is_array( $selection ) ? $selection : [], 12 );
        } catch ( \RuntimeException $e ) {
            return new \WP_REST_Response( [
                /* translators: %s: technical error message */
                'message' => sprintf( __( 'No preview, because the database did not answer: %s', 'hooked-on-facets' ), $e->getMessage() ),
            ], 500 );
        }

        return new \WP_REST_Response( $result, 200 );
    }

    public function get_tokens( \WP_REST_Request $request ): \WP_REST_Response {
        return new \WP_REST_Response( DesignTokens::get(), 200 );
    }

    public function save_tokens( \WP_REST_Request $request ): \WP_REST_Response {
        $css = (string) $request->get_param( 'custom_css' );
        if ( strlen( $css ) > DesignTokens::MAX_CSS_BYTES ) {
            return new \WP_REST_Response( [
                'message' => sprintf(
                    /* translators: 1: size of the CSS in KB, 2: the limit in KB */
                    __( 'Your custom CSS is %1$s KB and the limit is %2$s KB, so nothing was saved. Move some of it to your theme.', 'hooked-on-facets' ),
                    number_format_i18n( strlen( $css ) / 1000, 1 ),
                    number_format_i18n( DesignTokens::MAX_CSS_BYTES / 1000 )
                ),
            ], 400 );
        }

        $saved = DesignTokens::save( [
            'tokens'     => $request->get_param( 'tokens' ),
            'custom_css' => $css,
            'scope'      => $request->get_param( 'scope' ),
            'facet'      => $request->get_param( 'facet' ),
        ] );
        if ( $saved === null ) {
            return new \WP_REST_Response( [ 'message' => __( 'The database refused the change, so nothing was saved.', 'hooked-on-facets' ) ], 500 );
        }

        return new \WP_REST_Response( $saved + [ 'saved' => true ], 200 );
    }

    public function list_post_types( \WP_REST_Request $request ): \WP_REST_Response {
        return new \WP_REST_Response( ( new PostTypeSettings( $this->indexer ) )->all(), 200 );
    }

    public function save_post_types( \WP_REST_Request $request ): \WP_REST_Response {
        $requested = $request->get_param( 'indexed' );
        if ( ! is_array( $requested ) ) {
            return new \WP_REST_Response( [ 'message' => 'Invalid post types payload.' ], 400 );
        }

        $settings = new PostTypeSettings( $this->indexer );
        $result   = $settings->save( $requested );
        if ( $result['status'] !== 200 ) {
            return new \WP_REST_Response( [ 'message' => $result['message'] ?? 'Could not save.' ], $result['status'] );
        }

        return new \WP_REST_Response( $settings->all() + [
            'queued'  => $result['queued'],
            'added'   => $result['added'],
            'removed' => $result['removed'],
        ], 200 );
    }

    public function indexer_stats( \WP_REST_Request $request ): \WP_REST_Response {
        $this->indexer->nudge_background_job();
        $facets = array_values( (array) get_option( Indexer::OPTION_FACETS, [] ) );
        return new \WP_REST_Response( ( new IndexerStats( $this->indexer ) )->snapshot( $facets ), 200 );
    }

    public function reindex_status( \WP_REST_Request $request ): \WP_REST_Response {
        return new \WP_REST_Response( array_merge(
            $this->collect_index_stats(),
            [ 'background' => $this->indexer->background_state() ]
        ), 200 );
    }

    /**
     * Snapshot of the index table for the admin Indexer view.
     *
     * @return array{rows: int, objects: int, by_facet: array<int, array{name: string, rows: int, objects: int}>, stale: bool}
     */
    private function collect_index_stats(): array {
        global $wpdb;
        $table = $wpdb->prefix . \HookedOnFacets\Activator::TABLE;

        $rows    = (int) $wpdb->get_var( $wpdb->prepare( 'SELECT COUNT(*) FROM %i', $table ) );
        $objects = (int) $wpdb->get_var( $wpdb->prepare( 'SELECT COUNT(DISTINCT object_id) FROM %i', $table ) );

        $by_facet_raw = $wpdb->get_results(
            $wpdb->prepare(
                'SELECT facet_name AS name,
                        COUNT(*) AS rows_n,
                        COUNT(DISTINCT object_id) AS objects_n
                 FROM %i
                 GROUP BY facet_name
                 ORDER BY facet_name',
                $table
            ),
            ARRAY_A
        );

        $by_facet = [];
        foreach ( (array) $by_facet_raw as $r ) {
            $by_facet[] = [
                'name'    => (string) $r['name'],
                'rows'    => (int) $r['rows_n'],
                'objects' => (int) $r['objects_n'],
            ];
        }

        return [
            'rows'     => $rows,
            'objects'  => $objects,
            'by_facet' => $by_facet,
            'stale'    => $this->indexer->is_stale(),
        ];
    }
}
