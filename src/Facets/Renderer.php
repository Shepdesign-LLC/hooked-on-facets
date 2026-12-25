<?php
/**
 * Renderer — produces server-rendered facet markup.
 *
 * Same Renderer instance handles all surfaces (shortcode, block, future
 * builder integrations). Counts are cached per-request via a one-shot
 * Resolver::resolve() call — five facets on a page costs one resolve, not five.
 *
 * Markup contract (what the JS runtime relies on):
 *
 *   <div class="hof-facet hof-facet-{display}"
 *        data-hof-facet="{name}"
 *        data-hof-display="{display}">
 *     ...native form controls...
 *     <span class="hof-facet-count" data-hof-count="{value}">{n}</span>
 *   </div>
 *
 * @package HookedOnFacets
 */

declare(strict_types=1);

namespace HookedOnFacets\Facets;

use HookedOnFacets\Activator;
use HookedOnFacets\Admin\SwatchTermFields;
use HookedOnFacets\Design\CssValue;
use HookedOnFacets\Filter\ActiveFilters;
use HookedOnFacets\Filter\Resolver;
use HookedOnFacets\Filter\SearchMatches;
use HookedOnFacets\Frontend\PageAddress;
use HookedOnFacets\Frontend\PageLists;
use HookedOnFacets\Indexer;
use HookedOnFacets\QueryHook;
use HookedOnFacets\Routing\FilterState;
use HookedOnFacets\Routing\PrettySurface;
use HookedOnFacets\Routing\PrettyUrls;

defined( 'ABSPATH' ) || exit;

final class Renderer {

    /** Holds the place of the number of matches while the page is being drawn. */
    private const MATCHES_LATER = '<!-- hof-matches -->';

    /** Holds the place of the page numbers, by slug, while their list is not drawn yet. */
    private const PAGES_LATER = '<!-- hof-pages:%s -->';

    /** The transient with how many items there are. Goes when the plugin does. */
    private const TOTALS = 'hof_facet_counts';

    /** @var array<string, int> How many copies of each radio facet are on the page so far. */
    private array $radio_copies = [];

    /** @var array<string, array<string, mixed>> The facets on the page so far, by slug. */
    private array $drawn = [];

    /** Per-request cache of the resolver result. */
    private ?array $resolve_cache = null;

    /** Whether the numbers hold for this page. Nobody counts within a search that finds very many items. */
    private bool $numbers = true;

    /** @var array<string, array<string, string>> Per-request cache of all_values_for(). */
    private array $all_values_cache = [];

    public function __construct( private readonly Resolver $resolver ) {}

    /**
     * Render one facet by slug. Returns escaped HTML or '' if unknown.
     */
    public function render( string $name ): string {
        $facet = $this->find_facet( $name );
        if ( $facet === null ) {
            return '';
        }

        $this->drawn[ $name ] = $facet;

        $state         = Resolver::parse_request_filters();
        $current_value = $state[ $name ] ?? null;
        $counts        = self::with_chosen( $name, (array) $current_value, $this->counts_for( $name ) );
        $display       = (string) ( $facet['display'] ?? 'checkbox' );

        /**
         * Add-on facet renderers (HOF Pro's signature facets register here).
         *
         * @param array<string, callable(array, mixed, array): string> $renderers
         *        Map of display slug => renderer( $facet, $current_value, $counts ).
         */
        $external = apply_filters( 'hof_facet_renderers', [] );
        if ( isset( $external[ $display ] ) && is_callable( $external[ $display ] ) ) {
            $html = (string) call_user_func( $external[ $display ], $facet, $current_value, $counts );
            if ( ! $this->numbers ) {
                $html = (string) preg_replace( '/(\sdata-hof-count="[^"]*"[^>]*>)[^<]*/', '$1', $html ); // As in number().
            }
            return self::with_facet_class( $html, $name );
        }

        return self::with_facet_class( match ( $display ) {
            'range'       => $this->render_range( $facet, $current_value, $counts ),
            'date_range'  => $this->render_date_range( $facet, $current_value, $counts ),
            'search'      => $this->render_search( $facet, $current_value ),
            'swatch'      => $this->render_swatch( $facet, (array) $current_value, $counts ),
            'radio'       => $this->render_radio( $facet, (array) $current_value, $counts ),
            'dropdown'    => $this->render_dropdown( $facet, (array) $current_value, $counts ),
            'toggle'      => $this->render_toggle( $facet, (array) $current_value ),
            'hierarchy'   => $this->render_hierarchy( $facet, (array) $current_value, $counts ),
            'pagination'  => $this->pages_later( $name ) ?? $this->render_pagination( $facet ),
            // Retired displays — fall through to checkbox so stored configs
            // pointing at them don't crash the page:
            //   - 'venn' / 'upset' (matrix UX confused users; the active
            //     filters bar made the checkbox list the better default)
            //   - 'two_d_slider' (shelved during the NL search pivot, never
            //     completed; removed in v0.8)
            'checkbox', 'venn', 'upset', 'two_d_slider'
                => $this->render_checkbox( $facet, (array) $current_value, $counts ),
            // Any other display with no registered renderer — e.g. a Pro
            // facet while the add-on is inactive — renders nothing rather
            // than a broken control. The stored config is preserved.
            default => '',
        }, $name );
    }

    /**
     * Tag a facet's outermost wrapper with `hof-facet--<slug>` so a site can
     * restyle one facet without touching the rest. Done once here, after
     * rendering, so every display (and add-on renderer) gets it.
     */
    public static function with_facet_class( string $html, string $slug ): string {
        $slug = strtolower( (string) preg_replace( '/[^A-Za-z0-9_-]/', '', $slug ) );
        if ( $html === '' || $slug === '' ) {
            return $html;
        }
        // The first class attribute carrying the bare `hof-facet` token is the
        // wrapper. Lookarounds keep `hof-facet-checkbox` from matching.
        return (string) preg_replace_callback(
            '/class="([^"]*(?<![\w-])hof-facet(?![\w-])[^"]*)"/',
            static fn( array $m ): string => 'class="' . $m[1] . ' hof-facet--' . $slug . '"',
            $html,
            1
        );
    }

    /**
     * Render the "active filters" summary bar — one chip per applied filter,
     * a Clear-all link, and a live "N of M products match" count. The script
     * takes the links over; without it they lead to the page they stand for.
     *
     * The single feedback layer that makes the matrix facets (Venn, UpSet)
     * comprehensible: even when the dot-and-line visual is hard to read, the
     * chip strip tells the user exactly which terms are filtering the result
     * and the count tells them how many products match.
     *
     * Without filters the bar is there but hidden, so the first one picked has
     * a place to appear. What it says then is for the script to announce.
     */
    public function render_active_filters(): string {
        $state = Resolver::parse_request_filters();
        $chips = ActiveFilters::describe( $state );

        // Within a page the list mostly comes after the bar.
        $later = $chips !== [] && self::own_list() === null && doing_filter( 'the_content' );
        if ( $later ) {
            add_filter( 'the_content', [ $this, 'fill_in_matches' ], PHP_INT_MAX );
        }

        // Always render the wrapper so the refresh swap can find it. Inner
        // content is empty when no filters are active.
        ob_start();
        ?>
        <div class="hof-active-filters"
             data-hof-active-filters
             data-hof-all-off="<?php esc_attr_e( 'All filters are off.', 'hooked-on-facets' ); ?>"
             <?php if ( empty( $chips ) ) echo 'hidden'; ?>>
            <?php if ( ! empty( $chips ) ) : ?>
                <p class="hof-active-filters-count"><?php echo $later ? self::MATCHES_LATER : $this->matches_sentence( $state ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- escaped in matches_sentence(). ?></p>
                <div class="hof-active-filters-chips">
                    <span class="hof-active-filters-eyebrow"><?php esc_html_e( 'Filtering by', 'hooked-on-facets' ); ?></span>
                    <span class="hof-active-filters-list" role="list" aria-label="<?php esc_attr_e( 'Active filters', 'hooked-on-facets' ); ?>">
                        <?php foreach ( $chips as $chip ) : ?>
                            <span class="hof-active-filters-item" role="listitem">
                                <span class="hof-active-filters-chip"
                                      data-hof-active-chip
                                      data-hof-active-facet="<?php echo esc_attr( $chip['facet'] ); ?>"
                                      data-hof-active-value="<?php echo esc_attr( $chip['value'] ); ?>">
                                    <a class="hof-active-filters-link"
                                       href="<?php echo esc_url( PageAddress::with( self::without_choice( $state, $chip['facet'], $chip['value'] ) ) ); ?>"
                                       aria-label="<?php echo esc_attr( sprintf( /* translators: %s: a filter, such as "Color: Red" */ __( 'Remove filter %s', 'hooked-on-facets' ), rtrim( "{$chip['label']}: {$chip['text']}", ': ' ) ) ); ?>">
                                        <span class="hof-active-filters-chip-label">
                                            <?php if ( $chip['text'] === '' ) : ?>
                                                <strong><?php echo esc_html( $chip['label'] ); ?></strong>
                                            <?php else : ?>
                                                <?php echo esc_html( $chip['label'] ); ?>:
                                                <strong><?php echo esc_html( $chip['text'] ); ?></strong>
                                            <?php endif; ?>
                                        </span>
                                        <span class="hof-active-filters-chip-x" aria-hidden="true">×</span>
                                    </a>
                                </span>
                            </span>
                        <?php endforeach; ?>
                    </span>
                    <span class="hof-active-filters-clear" data-hof-reset><a class="hof-active-filters-link" href="<?php echo esc_url( PageAddress::with( [] ) ); ?>"><?php esc_html_e( 'Clear all', 'hooked-on-facets' ); ?></a></span>
                </div>
            <?php endif; ?>
        </div>
        <?php
        return (string) ob_get_clean();
    }

    /**
     * The filters with one choice taken back: a value, or the whole facet for ''.
     *
     * @param array<string, mixed> $state
     * @return array<string, mixed>
     */
    private static function without_choice( array $state, string $facet, string $value ): array {
        $left            = array_filter( (array) $state[ $facet ], static fn( mixed $v ): bool => is_scalar( $v ) && (string) $v !== $value );
        $state[ $facet ] = $value === '' ? [] : array_values( $left );
        return array_filter( $state, static fn( mixed $picked ): bool => $picked !== [] );
    }

    /** The number of matches, once the page with the list has been drawn. */
    public function fill_in_matches( string $content ): string {
        return str_replace( self::MATCHES_LATER, $this->matches_sentence( Resolver::parse_request_filters() ), $content );
    }

    /**
     * "4 of 12 products match.", escaped, with the first number in bold.
     *
     * Lists on an ordinary page may have limits of their own, such as "On
     * sale". So there the number is what they have found, and it is compared
     * with everything only if they show everything that matches.
     *
     * @param array<string, mixed> $state
     */
    private function matches_sentence( array $state ): string {
        [ 'type' => $type, 'whole' => $whole ] = $this->listed( $state );
        $matches = $this->matches( $state );
        if ( self::own_list() === null ) {
            $found   = PageLists::show_the_same() ? PageLists::found() : null;
            $whole   = $whole && $found === $matches;
            $matches = $found;
        }
        if ( $matches === null ) {
            return esc_html__( 'Active filters applied.', 'hooked-on-facets' );
        }
        $products = $type === 'product';
        $number   = '<strong>' . esc_html( number_format_i18n( $matches ) ) . '</strong>';

        if ( ! $whole ) {
            $format = $products
                /* translators: %s: number of products */
                ? _n( '%s product matches.', '%s products match.', $matches, 'hooked-on-facets' )
                /* translators: %s: number of items */
                : _n( '%s item matches.', '%s items match.', $matches, 'hooked-on-facets' );
            return sprintf( esc_html( $format ), $number );
        }
        $format = $products
            /* translators: 1: number of products that match, 2: number of products */
            ? _n( '%1$s of %2$s products matches.', '%1$s of %2$s products match.', $matches, 'hooked-on-facets' )
            /* translators: 1: number of items that match, 2: number of items */
            : _n( '%1$s of %2$s items matches.', '%1$s of %2$s items match.', $matches, 'hooked-on-facets' );
        return sprintf( esc_html( $format ), $number, esc_html( number_format_i18n( self::count_listed( $type ) ) ) );
    }

    /**
     * How many items of a post type this page would list without filters. Every
     * filtered page says so, and a large store takes long to count, so it is
     * only counted again after a change to the index.
     */
    private static function count_listed( string $type ): int {
        global $wpdb;
        $left_out = self::unlisted_terms();
        $key      = implode( ',', [ $type, ...$left_out ] );
        $version  = (int) get_option( Resolver::VERSION_OPTION, 0 );
        $totals   = get_transient( self::TOTALS )[ $version ] ?? [];
        if ( isset( $totals[ $key ] ) ) {
            return $totals[ $key ];
        }

        $totals[ $key ] = Indexer::count_objects( $type );
        if ( $left_out !== [] ) {
            $placeholders = implode( ', ', array_fill( 0, count( $left_out ), '%d' ) );
            // phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber -- the IN () list is generated %d placeholders; every value is prepared.
            $totals[ $key ] -= (int) $wpdb->get_var( $wpdb->prepare(
                "SELECT COUNT(DISTINCT r.object_id) FROM %i r
                 WHERE r.term_taxonomy_id IN ({$placeholders}) AND EXISTS ( SELECT 1 FROM %i i WHERE i.object_id = r.object_id )",
                array_merge( [ $wpdb->term_relationships ], $left_out, [ $wpdb->prefix . Activator::TABLE ] )
            ) );
            // phpcs:enable
        }
        set_transient( self::TOTALS, [ $version => $totals ], 86400 ); // With an end, or WordPress would load it on every page.
        return $totals[ $key ];
    }

    /**
     * How many items the filters leave. When they apply to the page's own list,
     * that list has counted already, and knows what else narrows it: its
     * category, its search, what the shop hides.
     *
     * @param array<string, mixed> $state
     */
    private function matches( array $state ): ?int {
        $own = self::own_list();
        if ( $own !== null ) {
            return (int) $own->found_posts;
        }
        $ids = $this->resolver->resolve_ids( $state );
        return $ids === null ? null : count( $ids );
    }

    /** The page's own list, such as the shop, if the filters apply to it. */
    private static function own_list(): ?\WP_Query {
        global $wp_query;
        return $wp_query instanceof \WP_Query && ! empty( $wp_query->get( 'hof_applied_state' ) ) ? $wp_query : null;
    }

    /**
     * What the filtered list holds: the one post type it shows, if it is only
     * one, and whether it would show all of that type without the filters. A
     * category page wouldn't, so "3 of 12" would compare with the wrong list.
     *
     * @param array<string, mixed> $state
     * @return array{type: string, whole: bool}
     */
    private function listed( array $state ): array {
        $own = self::own_list();
        if ( $own !== null ) {
            $types = QueryHook::listed_post_types( $own );
            $whole = ( $own->is_post_type_archive() || $own->is_home() ) && ! $own->is_search() && ! $own->is_tax();
        } else {
            $types = PageLists::types();
            foreach ( $types === [] ? $this->configured_facets() : [] as $facet ) {
                if ( isset( $state[ $facet['name'] ?? '' ] ) ) {
                    $types = array_merge( $types, Indexer::facet_post_types( $facet ) );
                }
            }
            $types = array_values( array_unique( $types ) );
            $whole = $types !== [ 'product' ] || ! self::hides_out_of_stock(); // A block can list those all the same.
        }
        $type = count( $types ) === 1 ? (string) $types[0] : '';
        return [ 'type' => $type, 'whole' => $whole && $type !== '' ];
    }

    /**
     * @return array<int, array<string, mixed>>
     */
    private function configured_facets(): array {
        $raw = get_option( Indexer::OPTION_FACETS, [] );
        return is_array( $raw ) ? $raw : [];
    }

    // ── Per-display renderers ───────────────────────────────────────────────

    /**
     * @param array<string, mixed>            $facet
     * @param array<int, string>              $selected_values
     * @param array<string, mixed>            $counts
     */
    private function render_checkbox( array $facet, array $selected_values, array $counts ): string {
        // The option name is a sibling of the <label> (it may be a crawlable
        // <a>, which can't nest inside one), so each input carries its name
        // in aria-label; the stylesheet stretches the label over the row so
        // a click on the name still toggles it. Radio and hierarchy match.
        if ( self::uses_buttons( $facet ) ) {
            return $this->render_buttons( $facet, $selected_values, $counts, 'checkbox' );
        }

        $name        = $facet['name'];
        $label       = $facet['label'] ?: $name;
        $buckets     = ( $counts['type'] ?? '' ) === 'values' ? $counts['buckets'] : [];
        $selected_lookup = array_fill_keys( array_map( 'strval', $selected_values ), true );

        ob_start();
        ?>
        <div class="hof-facet hof-facet-checkbox"
             data-hof-facet="<?php echo esc_attr( $name ); ?>"
             data-hof-display="checkbox">
            <fieldset class="hof-facet-fieldset">
                <legend class="hof-facet-label"><?php echo esc_html( $label ); ?></legend>
                <?php if ( empty( $buckets ) ) : ?>
                    <p class="hof-facet-empty"><?php esc_html_e( 'No options available.', 'hooked-on-facets' ); ?></p>
                <?php else : ?>
                    <ul class="hof-facet-options">
                        <?php foreach ( $buckets as $bucket ) :
                            $value   = (string) $bucket['value'];
                            $checked = isset( $selected_lookup[ $value ] );
                        ?>
                            <li class="hof-facet-option">
                                <label>
                                    <input type="checkbox"
                                           name="hof[<?php echo esc_attr( $name ); ?>][]"
                                           value="<?php echo esc_attr( $value ); ?>"
                                           aria-label="<?php echo esc_attr( $bucket['display'] ); ?>"
                                           <?php checked( $checked ); ?>>
                                </label>
                                <?php $link = $this->pretty_link( $facet, $value ); ?>
                                <?php if ( $link !== '' ) : ?>
                                    <a class="hof-facet-link hof-facet-name" href="<?php echo esc_url( $link ); ?>"><?php echo esc_html( $bucket['display'] ); ?></a>
                                <?php else : ?>
                                    <span class="hof-facet-name"><?php echo esc_html( $bucket['display'] ); ?></span>
                                <?php endif; ?>
                                <span class="hof-facet-count"
                                      data-hof-count="<?php echo esc_attr( $value ); ?>"><?php echo esc_html( $this->number( (int) $bucket['count'] ) ); ?></span>
                            </li>
                        <?php endforeach; ?>
                    </ul>
                <?php endif; ?>
            </fieldset>
        </div>
        <?php
        return (string) ob_get_clean();
    }

    /**
     * Radio — single-select variant of checkbox. Same data shape (single-
     * element array on the wire) but enforces one-of-N at the input layer.
     *
     * @param array<string, mixed> $facet
     * @param array<int, string>   $selected_values
     * @param array<string, mixed> $counts
     */
    private function render_radio( array $facet, array $selected_values, array $counts ): string {
        if ( self::uses_buttons( $facet ) ) {
            return $this->render_buttons( $facet, $selected_values, $counts, 'radio' );
        }

        $name            = $facet['name'];
        $label           = $facet['label'] ?: $name;
        $buckets         = ( $counts['type'] ?? '' ) === 'values' ? $counts['buckets'] : [];
        $selected        = isset( $selected_values[0] ) ? (string) $selected_values[0] : '';

        // One radio button per name can be on, so the same facet in a sidebar
        // and in a drawer needs two names.
        $copy  = $this->radio_copies[ $name ] = ( $this->radio_copies[ $name ] ?? 0 ) + 1;
        $group = "hof[{$name}]" . ( $copy > 1 ? "[{$copy}]" : '' );

        ob_start();
        ?>
        <div class="hof-facet hof-facet-radio"
             data-hof-facet="<?php echo esc_attr( $name ); ?>"
             data-hof-display="radio">
            <fieldset class="hof-facet-fieldset">
                <legend class="hof-facet-label"><?php echo esc_html( $label ); ?></legend>
                <?php if ( empty( $buckets ) ) : ?>
                    <p class="hof-facet-empty"><?php esc_html_e( 'No options available.', 'hooked-on-facets' ); ?></p>
                <?php else : ?>
                    <ul class="hof-facet-options">
                        <li class="hof-facet-option">
                            <label>
                                <input type="radio"
                                       name="<?php echo esc_attr( $group ); ?>"
                                       value=""
                                       <?php checked( $selected === '' ); ?>>
                                <span class="hof-facet-name"><?php esc_html_e( 'Any', 'hooked-on-facets' ); ?></span>
                            </label>
                        </li>
                        <?php foreach ( $buckets as $bucket ) :
                            $value     = (string) $bucket['value'];
                            $is_active = $selected === $value;
                        ?>
                            <li class="hof-facet-option">
                                <label>
                                    <input type="radio"
                                           name="<?php echo esc_attr( $group ); ?>"
                                           value="<?php echo esc_attr( $value ); ?>"
                                           aria-label="<?php echo esc_attr( $bucket['display'] ); ?>"
                                           <?php checked( $is_active ); ?>>
                                </label>
                                <?php $link = $this->pretty_link( $facet, $value ); ?>
                                <?php if ( $link !== '' ) : ?>
                                    <a class="hof-facet-link hof-facet-name" href="<?php echo esc_url( $link ); ?>"><?php echo esc_html( $bucket['display'] ); ?></a>
                                <?php else : ?>
                                    <span class="hof-facet-name"><?php echo esc_html( $bucket['display'] ); ?></span>
                                <?php endif; ?>
                                <span class="hof-facet-count"
                                      data-hof-count="<?php echo esc_attr( $value ); ?>"><?php echo esc_html( $this->number( (int) $bucket['count'] ) ); ?></span>
                            </li>
                        <?php endforeach; ?>
                    </ul>
                <?php endif; ?>
            </fieldset>
        </div>
        <?php
        return (string) ob_get_clean();
    }

    /**
     * Whether a checkbox/radio facet renders as buttons instead of a list.
     *
     * @param array<string, mixed> $facet
     */
    public static function uses_buttons( array $facet ): bool {
        $settings = is_array( $facet['settings'] ?? null ) ? $facet['settings'] : [];
        return ( $settings['style'] ?? 'list' ) === 'buttons';
    }

    /**
     * Append zero-count entries for values that exist but match nothing under
     * the current filters. The resolver's buckets only hold values that still
     * have results, so "show values with no results" needs the full set.
     *
     * @param array<int, array{value: string, display: string, count: int}> $buckets
     * @param array<string, string>                                        $all value => display
     * @return array<int, array{value: string, display: string, count: int}>
     */
    public static function merge_empty_values( array $buckets, array $all ): array {
        $have = [];
        foreach ( $buckets as $b ) {
            $have[ (string) $b['value'] ] = true;
        }
        $missing = [];
        foreach ( $all as $value => $display ) {
            if ( ! isset( $have[ (string) $value ] ) ) {
                $missing[] = [ 'value' => (string) $value, 'display' => (string) $display, 'count' => 0 ];
            }
        }
        usort( $missing, static fn( array $a, array $b ): int => strcmp( $a['display'], $b['display'] ) );
        return array_merge( $buckets, $missing );
    }

    /**
     * What is chosen stays among the options, with a 0, when the other filters
     * leave nothing of it. Otherwise it can't be taken back where it was picked.
     *
     * @param array<mixed>         $chosen
     * @param array<string, mixed> $counts
     * @return array<string, mixed>
     */
    private static function with_chosen( string $name, array $chosen, array $counts ): array {
        if ( ( $counts['type'] ?? '' ) !== 'values' ) {
            return $counts;
        }
        $chosen = array_filter( array_map( 'strval', array_filter( $chosen, 'is_scalar' ) ), 'strlen' );
        $gone   = array_diff( $chosen, array_map( 'strval', array_column( $counts['buckets'], 'value' ) ) );
        if ( $gone !== [] ) {
            // The filter bar calls them the same.
            $names             = ActiveFilters::names( $name, array_values( $gone ) ) + array_combine( $gone, $gone );
            $counts['buckets'] = self::merge_empty_values( $counts['buckets'], $names );
        }
        return $counts;
    }

    /**
     * Every value a facet can take, including ones nothing is filed under.
     * Taxonomies list all their terms (so a brand with no products yet still
     * appears); other sources list what the index holds.
     *
     * @param array<string, mixed> $facet
     * @return array<string, string> value => display
     */
    private function all_values_for( array $facet ): array {
        $name = (string) $facet['name'];
        if ( isset( $this->all_values_cache[ $name ] ) ) {
            return $this->all_values_cache[ $name ];
        }

        $out = [];
        if ( ( $facet['kind'] ?? '' ) === 'taxonomy' && ! empty( $facet['source'] ) ) {
            $terms = get_terms( [ 'taxonomy' => (string) $facet['source'], 'hide_empty' => false, 'number' => 200 ] );
            if ( is_array( $terms ) ) {
                foreach ( $terms as $t ) {
                    if ( is_object( $t ) ) {
                        $out[ (string) $t->slug ] = (string) $t->name;
                    }
                }
            }
        } else {
            global $wpdb;
            $table = $wpdb->prefix . \HookedOnFacets\Activator::TABLE;
            $rows  = $wpdb->get_results( $wpdb->prepare(
                'SELECT facet_value, MIN(facet_display) AS display FROM %i
                 WHERE facet_name = %s GROUP BY facet_value ORDER BY facet_value LIMIT 200',
                $table,
                $name
            ), ARRAY_A );
            foreach ( (array) $rows as $r ) {
                $out[ (string) $r['facet_value'] ] = (string) $r['display'];
            }
        }

        return $this->all_values_cache[ $name ] = $out;
    }

    /**
     * Checkbox / radio rendered as a row of buttons. Same values, same URL
     * state and same crawlable links as the list style; only the control
     * differs. The client reads `data-value` + `aria-pressed` the way it
     * reads checked inputs, so nothing about the request changes.
     *
     * @param array<string, mixed> $facet
     * @param array<int, string>   $selected_values
     * @param array<string, mixed> $counts
     * @param string               $display checkbox|radio
     */
    private function render_buttons( array $facet, array $selected_values, array $counts, string $display ): string {
        $name     = $facet['name'];
        $label    = $facet['label'] ?: $name;
        $settings = is_array( $facet['settings'] ?? null ) ? $facet['settings'] : [];

        $shape      = ( $settings['button_shape'] ?? 'pill' ) === 'square' ? 'square' : 'pill';
        $fill       = ( $settings['button_fill'] ?? 'outline' ) === 'tinted' ? 'tinted' : 'outline';
        $show_count = ! array_key_exists( 'button_count', $settings ) || (bool) $settings['button_count'];
        $show_empty = ! array_key_exists( 'show_empty', $settings ) || (bool) $settings['show_empty'];

        $buckets = ( $counts['type'] ?? '' ) === 'values' ? $counts['buckets'] : [];
        if ( $show_empty ) {
            $buckets = self::merge_empty_values( $buckets, $this->all_values_for( $facet ) );
        }

        $selected_lookup = $display === 'radio'
            ? ( isset( $selected_values[0] ) ? [ (string) $selected_values[0] => true ] : [] )
            : array_fill_keys( array_map( 'strval', $selected_values ), true );

        ob_start();
        ?>
        <div class="hof-facet hof-facet-<?php echo esc_attr( $display ); ?>"
             data-hof-facet="<?php echo esc_attr( $name ); ?>"
             data-hof-display="<?php echo esc_attr( $display ); ?>"
             data-hof-style="buttons">
            <fieldset class="hof-facet-fieldset">
                <legend class="hof-facet-label"><?php echo esc_html( $label ); ?></legend>
                <?php if ( empty( $buckets ) ) : ?>
                    <p class="hof-facet-empty"><?php esc_html_e( 'No options available.', 'hooked-on-facets' ); ?></p>
                <?php else : ?>
                    <div class="hof-facet__buttons">
                        <?php foreach ( $buckets as $bucket ) :
                            $value   = (string) $bucket['value'];
                            $count   = (int) $bucket['count'];
                            $pressed = isset( $selected_lookup[ $value ] );
                            // A value with no results can't be picked, but a
                            // selected one must stay clickable so it can be cleared.
                            $empty   = $count === 0 && ! $pressed;
                            $classes = 'hof-btn hof-btn--' . $shape . ' hof-btn--' . $fill . ( $empty ? ' hof-btn--empty' : '' );
                        ?>
                            <button type="button"
                                    class="<?php echo esc_attr( $classes ); ?>"
                                    data-value="<?php echo esc_attr( $value ); ?>"
                                    aria-pressed="<?php echo $pressed ? 'true' : 'false'; ?>"
                                    <?php echo $empty ? 'disabled' : ''; ?>>
                                <?php echo esc_html( $bucket['display'] ); ?>
                                <?php if ( $show_count ) : ?>
                                    <span class="hof-btn__count"
                                          data-hof-count="<?php echo esc_attr( $value ); ?>"><?php echo esc_html( $this->number( $count ) ); ?></span>
                                <?php endif; ?>
                            </button>
                        <?php endforeach; ?>
                    </div>
                    <?php
                    // Buttons can't be followed by a crawler or a no-JS visitor.
                    // Emit the same anchors the list style does, outside the
                    // fieldset flow; the runtime hides the list once it owns
                    // interaction (see syncPrettyLinkA11y).
                    $seo_links = [];
                    foreach ( $buckets as $bucket ) {
                        if ( (int) $bucket['count'] === 0 ) {
                            continue;
                        }
                        $link = $this->pretty_link( $facet, (string) $bucket['value'] );
                        if ( $link !== '' ) {
                            $seo_links[] = '<li><a class="hof-facet-link" href="' . esc_url( $link ) . '">' . esc_html( $bucket['display'] ) . '</a></li>';
                        }
                    }
                    if ( $seo_links !== [] ) {
                        echo '<ul class="hof-facet-seo-links">' . implode( '', $seo_links ) . '</ul>'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- each item is built from esc_url() and esc_html() above. // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped
                    }
                    ?>
                <?php endif; ?>
            </fieldset>
        </div>
        <?php
        return (string) ob_get_clean();
    }

    /**
     * Dropdown — single-select via native <select>. Same wire shape as radio.
     *
     * @param array<string, mixed> $facet
     * @param array<int, string>   $selected_values
     * @param array<string, mixed> $counts
     */
    private function render_dropdown( array $facet, array $selected_values, array $counts ): string {
        $name     = $facet['name'];
        $label    = $facet['label'] ?: $name;
        $buckets  = ( $counts['type'] ?? '' ) === 'values' ? $counts['buckets'] : [];
        $selected = isset( $selected_values[0] ) ? (string) $selected_values[0] : '';

        ob_start();
        ?>
        <div class="hof-facet hof-facet-dropdown"
             data-hof-facet="<?php echo esc_attr( $name ); ?>"
             data-hof-display="dropdown">
            <label class="hof-facet-label">
                <span class="hof-facet-label-text"><?php echo esc_html( $label ); ?></span>
                <select class="hof-facet-select"
                        name="hof[<?php echo esc_attr( $name ); ?>]"
                        data-hof-select>
                    <option value=""><?php esc_html_e( 'Any', 'hooked-on-facets' ); ?></option>
                    <?php foreach ( $buckets as $bucket ) :
                        $value = (string) $bucket['value'];
                    ?>
                        <option value="<?php echo esc_attr( $value ); ?>" <?php selected( $selected === $value ); ?>>
                            <?php echo esc_html( $bucket['display'] ); ?>
                            <?php echo $this->numbers ? ' (' . esc_html( $this->number( (int) $bucket['count'] ) ) . ')' : ''; ?>
                        </option>
                    <?php endforeach; ?>
                </select>
            </label>
            <?php
            // Rendered visible on purpose: no-JS users need working links per
            // the design contract, so the <select> can't be the only way to
            // filter. Task 9's boot JS hides this list once it owns
            // interaction (progressive enhancement — JS off means these are
            // the real navigation). Placed outside the <label> since <ul>
            // isn't valid label content.
            $seo_links = [];
            foreach ( $buckets as $bucket ) {
                $link = $this->pretty_link( $facet, (string) $bucket['value'] );
                if ( $link !== '' ) {
                    $seo_links[] = '<li><a class="hof-facet-link" href="' . esc_url( $link ) . '">' . esc_html( $bucket['display'] ) . '</a></li>';
                }
            }
            if ( $seo_links !== [] ) {
                echo '<ul class="hof-facet-seo-links">' . implode( '', $seo_links ) . '</ul>'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- each item is built from esc_url() and esc_html() above.
            }
            ?>
        </div>
        <?php
        return (string) ob_get_clean();
    }

    /**
     * Toggle — a boolean switch. When on, the facet value is [true_value];
     * when off, the facet is cleared. The index needs to carry the chosen
     * true_value as facet_value for the products that match — typically "1"
     * for boolean meta, but configurable so any string value works.
     *
     * @param array<string, mixed> $facet
     * @param array<int, string>   $selected_values
     */
    private function render_toggle( array $facet, array $selected_values ): string {
        $name       = $facet['name'];
        $label      = $facet['label'] ?: $name;
        $settings   = (array) ( $facet['settings'] ?? [] );
        $true_value = (string) ( $settings['true_value'] ?? '1' );
        $on_label   = (string) ( $settings['on_label']   ?? $label );
        $off_label  = (string) ( $settings['off_label']  ?? __( 'Off', 'hooked-on-facets' ) );
        $is_on      = in_array( $true_value, array_map( 'strval', $selected_values ), true );

        ob_start();
        ?>
        <div class="hof-facet hof-facet-toggle"
             data-hof-facet="<?php echo esc_attr( $name ); ?>"
             data-hof-display="toggle"
             data-hof-true-value="<?php echo esc_attr( $true_value ); ?>">
            <label class="hof-toggle-label">
                <input type="checkbox"
                       class="hof-toggle-input"
                       name="hof[<?php echo esc_attr( $name ); ?>]"
                       value="<?php echo esc_attr( $true_value ); ?>"
                       data-hof-toggle
                       <?php checked( $is_on ); ?>>
                <span class="hof-toggle-track" aria-hidden="true">
                    <span class="hof-toggle-thumb"></span>
                </span>
                <span class="hof-toggle-text">
                    <span class="hof-toggle-text-main"><?php echo esc_html( $label ); ?></span>
                    <?php if ( $on_label !== $label || $off_label !== '' ) : ?>
                        <span class="hof-toggle-text-state"><?php echo esc_html( $is_on ? $on_label : $off_label ); ?></span>
                    <?php endif; ?>
                </span>
            </label>
        </div>
        <?php
        return (string) ob_get_clean();
    }

    /**
     * Hierarchy: taxonomy parent/child view. Terms with children render as
     * collapsible <details> sections, children as a nested checkbox list
     * inside. Every row is a real filter. A parent matches and counts
     * everything filed below it, because the indexer writes a hierarchy
     * facet's ancestors too.
     *
     * Falls back to render_checkbox for non-taxonomy sources (since meta /
     * field sources don't carry a parent/child relationship).
     *
     * @param array<string, mixed> $facet
     * @param array<int, string>   $selected_values
     * @param array<string, mixed> $counts
     */
    private function render_hierarchy( array $facet, array $selected_values, array $counts ): string {
        if ( ( $facet['kind'] ?? '' ) !== 'taxonomy' ) {
            return $this->render_checkbox( $facet, $selected_values, $counts );
        }

        $name     = $facet['name'];
        $label    = $facet['label'] ?: $name;
        $taxonomy = (string) ( $facet['source'] ?? '' );
        $buckets  = ( $counts['type'] ?? '' ) === 'values' ? $counts['buckets'] : [];
        $selected_lookup = array_fill_keys( array_map( 'strval', $selected_values ), true );

        // Build a slug → bucket map, then a parent → children adjacency.
        $by_slug = [];
        foreach ( $buckets as $b ) {
            $by_slug[ (string) $b['value'] ] = $b;
        }

        $parent_of = [];
        $children  = [];
        foreach ( array_keys( $by_slug ) as $slug ) {
            $term = get_term_by( 'slug', $slug, $taxonomy );
            if ( ! $term instanceof \WP_Term ) {
                $parent_of[ $slug ] = '';
                continue;
            }
            if ( $term->parent ) {
                $parent_term = get_term( $term->parent, $taxonomy );
                $parent_of[ $slug ] = ( $parent_term instanceof \WP_Term ) ? $parent_term->slug : '';
            } else {
                $parent_of[ $slug ] = '';
            }
        }
        foreach ( $parent_of as $slug => $parent_slug ) {
            if ( $parent_slug !== '' && isset( $by_slug[ $parent_slug ] ) ) {
                $children[ $parent_slug ][] = $slug;
            }
        }

        $roots = [];
        foreach ( $parent_of as $slug => $parent_slug ) {
            if ( $parent_slug === '' || ! isset( $by_slug[ $parent_slug ] ) ) {
                $roots[] = $slug;
            }
        }

        // A branch opens when it holds a selection at any level, so a chosen
        // child is never hidden inside a closed parent.
        $holds_selection = static function ( string $slug ) use ( &$holds_selection, $children, $selected_lookup ): bool {
            if ( isset( $selected_lookup[ $slug ] ) ) {
                return true;
            }
            foreach ( $children[ $slug ] ?? [] as $child_slug ) {
                if ( $holds_selection( (string) $child_slug ) ) {
                    return true;
                }
            }
            return false;
        };

        $render_row = function ( string $slug, int $depth ) use ( &$render_row, $holds_selection, $by_slug, $children, $selected_lookup, $name, $facet ): string {
            $b       = $by_slug[ $slug ];
            $value   = (string) $b['value'];
            $display = (string) $b['display'];
            $count   = (int) $b['count'];
            $checked = isset( $selected_lookup[ $value ] );
            $kids    = $children[ $slug ] ?? [];

            ob_start();
            if ( ! empty( $kids ) ) : ?>
                <li class="hof-hierarchy-row hof-hierarchy-has-children" data-hof-depth="<?php echo esc_attr( (string) $depth ); ?>">
                    <details<?php echo $holds_selection( $slug ) ? ' open' : ''; ?>>
                        <summary>
                            <label class="hof-hierarchy-label">
                                <input type="checkbox"
                                       name="hof[<?php echo esc_attr( $name ); ?>][]"
                                       value="<?php echo esc_attr( $value ); ?>"
                                       aria-label="<?php echo esc_attr( $display ); ?>"
                                       <?php checked( $checked ); ?>>
                            </label>
                            <?php $link = $this->pretty_link( $facet, $value ); ?>
                            <?php if ( $link !== '' ) : ?>
                                <a class="hof-facet-link hof-facet-name" href="<?php echo esc_url( $link ); ?>"><?php echo esc_html( $display ); ?></a>
                            <?php else : ?>
                                <span class="hof-facet-name"><?php echo esc_html( $display ); ?></span>
                            <?php endif; ?>
                            <span class="hof-facet-count" data-hof-count="<?php echo esc_attr( $value ); ?>"><?php echo esc_html( $this->number( $count ) ); ?></span>
                        </summary>
                        <ul class="hof-hierarchy-children">
                            <?php foreach ( $kids as $child_slug ) {
                                echo $render_row( (string) $child_slug, $depth + 1 ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- the closure escapes every value it prints.
                            } ?>
                        </ul>
                    </details>
                </li>
            <?php else : ?>
                <li class="hof-hierarchy-row" data-hof-depth="<?php echo esc_attr( (string) $depth ); ?>">
                    <label class="hof-hierarchy-label">
                        <input type="checkbox"
                               name="hof[<?php echo esc_attr( $name ); ?>][]"
                               value="<?php echo esc_attr( $value ); ?>"
                               aria-label="<?php echo esc_attr( $display ); ?>"
                               <?php checked( $checked ); ?>>
                    </label>
                    <?php $link = $this->pretty_link( $facet, $value ); ?>
                    <?php if ( $link !== '' ) : ?>
                        <a class="hof-facet-link hof-facet-name" href="<?php echo esc_url( $link ); ?>"><?php echo esc_html( $display ); ?></a>
                    <?php else : ?>
                        <span class="hof-facet-name"><?php echo esc_html( $display ); ?></span>
                    <?php endif; ?>
                    <span class="hof-facet-count" data-hof-count="<?php echo esc_attr( $value ); ?>"><?php echo esc_html( $this->number( $count ) ); ?></span>
                </li>
            <?php endif;
            return (string) ob_get_clean();
        };

        ob_start();
        ?>
        <div class="hof-facet hof-facet-hierarchy"
             data-hof-facet="<?php echo esc_attr( $name ); ?>"
             data-hof-display="hierarchy">
            <fieldset class="hof-facet-fieldset">
                <legend class="hof-facet-label"><?php echo esc_html( $label ); ?></legend>
                <?php if ( empty( $roots ) ) : ?>
                    <p class="hof-facet-empty"><?php esc_html_e( 'No options available.', 'hooked-on-facets' ); ?></p>
                <?php else : ?>
                    <ul class="hof-hierarchy-tree">
                        <?php foreach ( $roots as $root_slug ) {
                            echo $render_row( (string) $root_slug, 0 ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- the closure escapes every value it prints.
                        } ?>
                    </ul>
                <?php endif; ?>
            </fieldset>
        </div>
        <?php
        return (string) ob_get_clean();
    }

    /**
     * Date Range — range over a date-typed numeric source. Renders HTML5 date
     * inputs; the JS layer converts ISO yyyy-mm-dd ↔ Unix epoch seconds so the
     * existing range resolver path works unchanged.
     *
     * Assumes the source meta is already stored as Unix timestamps in
     * facet_numeric. (The Indexer side of date-aware meta is a TODO.)
     *
     * @param array<string, mixed> $facet
     * @param mixed                $current_value
     * @param array<string, mixed> $counts
     */
    private function render_date_range( array $facet, $current_value, array $counts ): string {
        $name      = $facet['name'];
        $label     = $facet['label'] ?: $name;
        $bound_min = ( $counts['type'] ?? '' ) === 'range' ? $counts['min'] : null;
        $bound_max = ( $counts['type'] ?? '' ) === 'range' ? $counts['max'] : null;

        $epoch_to_iso = static function ( $v ): string {
            if ( ! is_numeric( $v ) ) return '';
            return gmdate( 'Y-m-d', (int) $v );
        };

        $value_min_iso = '';
        $value_max_iso = '';
        if ( is_array( $current_value ) ) {
            if ( isset( $current_value['min'] ) ) {
                $value_min_iso = $epoch_to_iso( $current_value['min'] );
            }
            if ( isset( $current_value['max'] ) ) {
                $value_max_iso = $epoch_to_iso( $current_value['max'] );
            }
        }
        $bound_min_iso = $bound_min !== null ? $epoch_to_iso( $bound_min ) : '';
        $bound_max_iso = $bound_max !== null ? $epoch_to_iso( $bound_max ) : '';

        ob_start();
        ?>
        <div class="hof-facet hof-facet-date-range"
             data-hof-facet="<?php echo esc_attr( $name ); ?>"
             data-hof-display="date_range">
            <span class="hof-facet-label"><?php echo esc_html( $label ); ?></span>
            <div class="hof-facet-range-inputs">
                <input type="date"
                       data-hof-input="min"
                       aria-label="<?php echo esc_attr( sprintf( /* translators: %s: facet label */ __( '%s, from', 'hooked-on-facets' ), $label ) ); ?>"
                       data-hof-date
                       name="hof[<?php echo esc_attr( $name ); ?>][min]"
                       value="<?php echo esc_attr( $value_min_iso ); ?>"
                       <?php if ( $bound_min_iso !== '' ) printf( 'min="%s"', esc_attr( $bound_min_iso ) ); ?>
                       <?php if ( $bound_max_iso !== '' ) printf( 'max="%s"', esc_attr( $bound_max_iso ) ); ?>>
                <span class="hof-facet-range-sep">→</span>
                <input type="date"
                       data-hof-input="max"
                       aria-label="<?php echo esc_attr( sprintf( /* translators: %s: facet label */ __( '%s, to', 'hooked-on-facets' ), $label ) ); ?>"
                       data-hof-date
                       name="hof[<?php echo esc_attr( $name ); ?>][max]"
                       value="<?php echo esc_attr( $value_max_iso ); ?>"
                       <?php if ( $bound_min_iso !== '' ) printf( 'min="%s"', esc_attr( $bound_min_iso ) ); ?>
                       <?php if ( $bound_max_iso !== '' ) printf( 'max="%s"', esc_attr( $bound_max_iso ) ); ?>>
            </div>
            <?php if ( $bound_min_iso !== '' && $bound_max_iso !== '' ) : ?>
                <p class="hof-facet-range-bounds">
                    <?php printf(
                        /* translators: 1: start date, 2: end date */
                        esc_html__( 'Range: %1$s – %2$s', 'hooked-on-facets' ),
                        esc_html( $bound_min_iso ),
                        esc_html( $bound_max_iso )
                    ); ?>
                </p>
            <?php endif; ?>
        </div>
        <?php
        return (string) ob_get_clean();
    }

    /**
     * @param array<string, mixed>      $facet
     * @param mixed                     $current_value
     * @param array<string, mixed>      $counts
     */
    private function render_range( array $facet, $current_value, array $counts ): string {
        $name      = $facet['name'];
        $label     = $facet['label'] ?: $name;
        $bound_min = ( $counts['type'] ?? '' ) === 'range' ? $counts['min'] : null;
        $bound_max = ( $counts['type'] ?? '' ) === 'range' ? $counts['max'] : null;

        $value_min = is_array( $current_value ) && isset( $current_value['min'] ) ? (string) $current_value['min'] : '';
        $value_max = is_array( $current_value ) && isset( $current_value['max'] ) ? (string) $current_value['max'] : '';

        ob_start();
        ?>
        <div class="hof-facet hof-facet-range"
             data-hof-facet="<?php echo esc_attr( $name ); ?>"
             data-hof-display="range">
            <span class="hof-facet-label"><?php echo esc_html( $label ); ?></span>
            <div class="hof-facet-range-inputs">
                <input type="number"
                       step="any"
                       data-hof-input="min"
                       aria-label="<?php echo esc_attr( sprintf( /* translators: %s: facet label */ __( '%s, minimum', 'hooked-on-facets' ), $label ) ); ?>"
                       name="hof[<?php echo esc_attr( $name ); ?>][min]"
                       value="<?php echo esc_attr( $value_min ); ?>"
                       <?php if ( $bound_min !== null ) printf( 'min="%s"', esc_attr( (string) $bound_min ) ); ?>
                       <?php if ( $bound_max !== null ) printf( 'max="%s"', esc_attr( (string) $bound_max ) ); ?>
                       placeholder="<?php echo $bound_min !== null ? esc_attr( (string) $bound_min ) : esc_attr__( 'Min', 'hooked-on-facets' ); ?>"
                       inputmode="decimal">
                <span class="hof-facet-range-sep">–</span>
                <input type="number"
                       step="any"
                       data-hof-input="max"
                       aria-label="<?php echo esc_attr( sprintf( /* translators: %s: facet label */ __( '%s, maximum', 'hooked-on-facets' ), $label ) ); ?>"
                       name="hof[<?php echo esc_attr( $name ); ?>][max]"
                       value="<?php echo esc_attr( $value_max ); ?>"
                       <?php if ( $bound_min !== null ) printf( 'min="%s"', esc_attr( (string) $bound_min ) ); ?>
                       <?php if ( $bound_max !== null ) printf( 'max="%s"', esc_attr( (string) $bound_max ) ); ?>
                       placeholder="<?php echo $bound_max !== null ? esc_attr( (string) $bound_max ) : esc_attr__( 'Max', 'hooked-on-facets' ); ?>"
                       inputmode="decimal">
            </div>
            <?php if ( $bound_min !== null && $bound_max !== null ) : ?>
                <p class="hof-facet-range-bounds">
                    <?php printf(
                        /* translators: 1: low bound, 2: high bound */
                        esc_html__( 'Range: %1$s – %2$s', 'hooked-on-facets' ),
                        esc_html( (string) $bound_min ),
                        esc_html( (string) $bound_max )
                    ); ?>
                </p>
            <?php endif; ?>
        </div>
        <?php
        return (string) ob_get_clean();
    }

    /**
     * Fluid swatch tiles. Tile size is driven by bucket count via a CSS
     * variable: `--hof-swatch-weight: 0..1`. CSS interpolates between
     * `--hof-swatch-min` and `--hof-swatch-max`.
     *
     * Weight formula: `(sqrt(count) - sqrt(min)) / (sqrt(max) - sqrt(min))`.
     * sqrt dampens the long-tail problem where one popular term would
     * crush everything else if we used raw counts.
     *
     * Only taxonomy-sourced facets — for anything else we bail to the
     * checkbox renderer so the user still sees something usable.
     *
     * @param array<string, mixed>  $facet
     * @param array<int, string>    $selected_values
     * @param array<string, mixed>  $counts
     */
    private function render_swatch( array $facet, array $selected_values, array $counts ): string {
        if ( ( $facet['kind'] ?? '' ) !== 'taxonomy' ) {
            return $this->render_checkbox( $facet, $selected_values, $counts );
        }

        $name     = $facet['name'];
        $label    = $facet['label'] ?: $name;
        $taxonomy = (string) ( $facet['source'] ?? '' );
        $buckets  = ( $counts['type'] ?? '' ) === 'values' ? $counts['buckets'] : [];

        if ( $taxonomy === '' || empty( $buckets ) ) {
            ob_start();
            ?>
            <div class="hof-facet hof-facet-swatch"
                 data-hof-facet="<?php echo esc_attr( $name ); ?>"
                 data-hof-display="swatch"
                 role="group"
                 aria-label="<?php echo esc_attr( $label ); ?>">
                <span class="hof-facet-label"><?php echo esc_html( $label ); ?></span>
                <p class="hof-facet-empty"><?php esc_html_e( 'No options available.', 'hooked-on-facets' ); ?></p>
            </div>
            <?php
            return (string) ob_get_clean();
        }

        $selected_lookup = array_fill_keys( array_map( 'strval', $selected_values ), true );

        // Hydrate term metadata in two batched calls so we don't fan out
        // one query per bucket.
        $slugs = array_map( static fn( $b ) => (string) $b['value'], $buckets );
        $terms = get_terms( [
            'taxonomy'   => $taxonomy,
            'slug'       => $slugs,
            'hide_empty' => false,
        ] );
        $by_slug   = [];
        $term_ids  = [];
        if ( ! is_wp_error( $terms ) ) {
            foreach ( $terms as $term ) {
                $by_slug[ $term->slug ] = $term;
                $term_ids[]             = $term->term_id;
            }
        }
        if ( ! empty( $term_ids ) ) {
            update_termmeta_cache( $term_ids );
        }

        // Weight bounds from sqrt(count) so the long tail doesn't dominate. A
        // chosen color with a 0 is the smallest, and changes no other.
        $counts_list = array_filter( array_map( static fn( $b ) => (int) $b['count'], $buckets ) ) ?: [ 0 ];
        $sqrt_min    = sqrt( min( $counts_list ) );
        $sqrt_max    = sqrt( max( $counts_list ) );
        $sqrt_range  = $sqrt_max - $sqrt_min;

        ob_start();
        ?>
        <div class="hof-facet hof-facet-swatch"
             data-hof-facet="<?php echo esc_attr( $name ); ?>"
             data-hof-display="swatch"
             role="group"
             aria-label="<?php echo esc_attr( $label ); ?>">
            <span class="hof-facet-label"><?php echo esc_html( $label ); ?></span>
            <ul class="hof-facet-swatches">
                <?php foreach ( $buckets as $bucket ) :
                    $value    = (string) $bucket['value'];
                    $count    = (int) $bucket['count'];
                    $checked  = isset( $selected_lookup[ $value ] );
                    $weight   = match ( true ) {
                        $count === 0    => 0.0,
                        $sqrt_range > 0 => ( sqrt( $count ) - $sqrt_min ) / $sqrt_range,
                        default         => 1.0,
                    };
                    $term     = $by_slug[ $value ] ?? null;
                    $image_id = $term ? (int) get_term_meta( $term->term_id, SwatchTermFields::META_IMAGE, true ) : 0;
                    $color    = $term ? CssValue::color( (string) get_term_meta( $term->term_id, SwatchTermFields::META_COLOR, true ) ) : ''; // 2.0.0 stored any word.
                    $img_url  = $image_id > 0 ? wp_get_attachment_image_url( $image_id, 'thumbnail' ) : '';
                    $style    = sprintf( '--hof-swatch-weight: %.4f;', $weight );
                    if ( $img_url ) {
                        $style .= sprintf( "--hof-swatch-image: url('%s');", esc_url_raw( $img_url ) );
                    }
                    if ( $color !== '' ) {
                        $style .= sprintf( '--hof-swatch-color: %s;', $color );
                    }
                    // Initial glyph for tiles with no per-term color/image —
                    // gives the long tail of default tiles distinct identity.
                    $has_visual_meta = $img_url || $color !== '';
                    $initial         = $has_visual_meta
                        ? ''
                        : mb_strtoupper( mb_substr( (string) $bucket['display'], 0, 1 ) );
                ?>
                    <?php
                    $count_fmt = $this->number( $count );
                    // Tooltip surfaces full term name + count on hover/focus.
                    // Crucial for the long-tail end of the deck where the
                    // visible label below the tile truncates and the tile
                    // itself shrinks toward --hof-swatch-min.
                    $tooltip = $this->numbers ? sprintf( '%s · %s', $bucket['display'], $count_fmt ) : $bucket['display'];
                    // Aria-label routes the same context to screen readers;
                    // the visible <span class="hof-facet-swatch-name"> stays
                    // as the primary readable label, this just adds count.
                    $aria_label = ! $this->numbers ? $bucket['display'] : sprintf(
                        /* translators: 1: facet value display name, 2: matching-product count */
                        _n( '%1$s, %2$s item', '%1$s, %2$s items', $count, 'hooked-on-facets' ),
                        $bucket['display'],
                        $count_fmt
                    );
                    ?>
                    <li class="hof-facet-swatch-item">
                        <label class="hof-facet-swatch-tile"
                               style="<?php echo esc_attr( $style ); ?>"
                               data-hof-swatch-value="<?php echo esc_attr( $value ); ?>"
                               data-hof-tooltip="<?php echo esc_attr( $tooltip ); ?>"
                               <?php echo $checked ? 'data-hof-selected="1"' : ''; ?>>
                            <input type="checkbox"
                                   class="hof-facet-swatch-input screen-reader-text"
                                   name="hof[<?php echo esc_attr( $name ); ?>][]"
                                   value="<?php echo esc_attr( $value ); ?>"
                                   aria-label="<?php echo esc_attr( $aria_label ); ?>"
                                   <?php checked( $checked ); ?>>
                            <span class="hof-facet-swatch-visual" aria-hidden="true">
                                <?php if ( $initial !== '' ) : ?>
                                    <span class="hof-facet-swatch-initial"><?php echo esc_html( $initial ); ?></span>
                                <?php endif; ?>
                            </span>
                        </label>
                        <span class="hof-facet-swatch-text">
                            <?php $link = $this->pretty_link( $facet, $value ); ?>
                            <?php if ( $link !== '' ) : ?>
                                <a class="hof-facet-link hof-facet-swatch-name" href="<?php echo esc_url( $link ); ?>"><?php echo esc_html( $bucket['display'] ); ?></a>
                            <?php else : ?>
                                <span class="hof-facet-swatch-name"><?php echo esc_html( $bucket['display'] ); ?></span>
                            <?php endif; ?>
                            <span class="hof-facet-count"
                                  data-hof-count="<?php echo esc_attr( $value ); ?>"><?php echo esc_html( $this->number( $count ) ); ?></span>
                        </span>
                    </li>
                <?php endforeach; ?>
            </ul>
        </div>
        <?php
        return (string) ob_get_clean();
    }

    private function render_search( array $facet, $current_value ): string {
        $name  = $facet['name'];
        $label = $facet['label'] ?: $name;
        $value = is_scalar( $current_value ) ? (string) $current_value : '';

        ob_start();
        ?>
        <div class="hof-facet hof-facet-search"
             data-hof-facet="<?php echo esc_attr( $name ); ?>"
             data-hof-display="search">
            <label class="hof-facet-label">
                <span class="hof-facet-label-text"><?php echo esc_html( $label ); ?></span>
                <span class="hof-facet-search-field">
                    <svg class="hof-facet-search-icon" viewBox="0 0 24 24" width="20" height="20"
                         fill="none" stroke="currentColor" stroke-width="2"
                         stroke-linecap="round" stroke-linejoin="round"
                         aria-hidden="true" focusable="false">
                        <circle cx="11" cy="11" r="7"/>
                        <path d="M20 20l-3.5-3.5"/>
                    </svg>
                    <input type="search"
                           name="hof[<?php echo esc_attr( $name ); ?>]"
                           value="<?php echo esc_attr( $value ); ?>"
                           placeholder="<?php esc_attr_e( 'Search…', 'hooked-on-facets' ); ?>"
                           autocomplete="off">
                </span>
            </label>
        </div>
        <?php
        return (string) ob_get_clean();
    }

    /**
     * Pagination — numbered nav with optional first/last and prev/next.
     *
     * A view facet that doesn't filter on its own; it reads the current
     * URL's `paged` var, computes total pages from either the active HOF
     * filter result or `$wp_query->found_posts`, and renders « 1 2 … N »
     * links that preserve every other URL param via `add_query_arg`.
     *
     * Click handling lives in public/src/pagination.js — clicks get
     * intercepted, the URL is pushState'd, and refresh.js re-fetches.
     *
     * Settings:
     *   per_page         (int|null)   override; null = use WP `posts_per_page`
     *   neighbors        (int)        numbers shown around current; default 2
     *   show_first_last  (bool)       default true
     *   show_prev_next   (bool)       default true
     *
     * @param array<string, mixed> $facet
     */
    private function render_pagination( array $facet ): string {
        $settings        = is_array( $facet['settings'] ?? null ) ? $facet['settings'] : [];
        $per_page        = isset( $settings['per_page'] ) ? max( 1, (int) $settings['per_page'] ) : 0;
        if ( $per_page === 0 ) {
            $per_page = max( 1, (int) get_option( 'posts_per_page', 10 ) );
        }
        $neighbors       = isset( $settings['neighbors'] )       ? max( 0, min( 5, (int) $settings['neighbors'] ) ) : 2;
        $show_first_last = ! isset( $settings['show_first_last'] ) || (bool) $settings['show_first_last'];
        $show_prev_next  = ! isset( $settings['show_prev_next'] )  || (bool) $settings['show_prev_next'];

        $list        = $this->turned_list();
        $total_pages = $list['pages'] ?? $this->page_count( $per_page );
        if ( $total_pages < 2 ) {
            // There but hidden, so that page numbers have a place to appear
            // when a filter is taken off, and to go from when one is picked.
            return sprintf(
                '<nav class="hof-facet hof-facet-pagination" data-hof-facet="%s" data-hof-display="pagination" aria-label="%s" hidden></nav>',
                esc_attr( $facet['name'] ),
                esc_attr__( 'Results pagination', 'hooked-on-facets' )
            );
        }

        // Page 1 is 0 there. A page as the homepage has its number in "page".
        $current = $list === null
            ? ( (int) get_query_var( 'paged' ) ?: (int) get_query_var( 'page' ) )
            : (int) ( $_GET[ $list['param'] ] ?? 1 ); // phpcs:ignore WordPress.Security.NonceVerification.Recommended, WordPress.Security.ValidatedSanitizedInput -- Cast to a number.
        $current = max( 1, min( $total_pages, $current ) );
        $url     = fn( int $page ): string => $this->pagination_url( $page, $list['param'] ?? null );

        $pages = $this->pagination_page_list( $current, $total_pages, $neighbors );

        ob_start();
        ?>
        <nav class="hof-facet hof-facet-pagination"
             data-hof-facet="<?php echo esc_attr( $facet['name'] ); ?>"
             data-hof-display="pagination"
             data-hof-current="<?php echo (int) $current; ?>"
             data-hof-total="<?php echo (int) $total_pages; ?>"
             aria-label="<?php esc_attr_e( 'Results pagination', 'hooked-on-facets' ); ?>">
            <ol class="hof-pagination-list">
                <?php if ( $show_first_last && $current > 2 ) : ?>
                    <li><a class="hof-pagination-btn hof-pagination-first"
                           data-hof-page="1"
                           href="<?php echo esc_url( $url( 1 ) ); ?>"
                           aria-label="<?php esc_attr_e( 'First page', 'hooked-on-facets' ); ?>">«</a></li>
                <?php endif; ?>

                <?php if ( $show_prev_next && $current > 1 ) : ?>
                    <li><a class="hof-pagination-btn hof-pagination-prev"
                           data-hof-page="<?php echo (int) ( $current - 1 ); ?>"
                           href="<?php echo esc_url( $url( $current - 1 ) ); ?>"
                           aria-label="<?php esc_attr_e( 'Previous page', 'hooked-on-facets' ); ?>">‹</a></li>
                <?php endif; ?>

                <?php foreach ( $pages as $page ) : ?>
                    <?php if ( $page === '…' ) : ?>
                        <li class="hof-pagination-gap" aria-hidden="true">…</li>
                    <?php else : ?>
                        <li>
                            <?php if ( $page === $current ) : ?>
                                <span class="hof-pagination-btn hof-pagination-num is-current"
                                      aria-current="page"><?php echo (int) $page; ?></span>
                            <?php else : ?>
                                <a class="hof-pagination-btn hof-pagination-num"
                                   data-hof-page="<?php echo (int) $page; ?>"
                                   href="<?php echo esc_url( $url( (int) $page ) ); ?>"
                                   aria-label="<?php echo esc_attr( sprintf( /* translators: %d: page number */ __( 'Page %d', 'hooked-on-facets' ), (int) $page ) ); ?>"><?php echo (int) $page; ?></a>
                            <?php endif; ?>
                        </li>
                    <?php endif; ?>
                <?php endforeach; ?>

                <?php if ( $show_prev_next && $current < $total_pages ) : ?>
                    <li><a class="hof-pagination-btn hof-pagination-next"
                           data-hof-page="<?php echo (int) ( $current + 1 ); ?>"
                           href="<?php echo esc_url( $url( $current + 1 ) ); ?>"
                           aria-label="<?php esc_attr_e( 'Next page', 'hooked-on-facets' ); ?>">›</a></li>
                <?php endif; ?>

                <?php if ( $show_first_last && $current < $total_pages - 1 ) : ?>
                    <li><a class="hof-pagination-btn hof-pagination-last"
                           data-hof-page="<?php echo (int) $total_pages; ?>"
                           href="<?php echo esc_url( $url( $total_pages ) ); ?>"
                           aria-label="<?php esc_attr_e( 'Last page', 'hooked-on-facets' ); ?>">»</a></li>
                <?php endif; ?>
            </ol>
        </nav>
        <?php
        return (string) ob_get_clean();
    }

    /**
     * Build the page-number list with ellipsis for gaps.
     * Example for current=5, total=10, neighbors=2 → [1, '…', 3, 4, 5, 6, 7, '…', 10]
     *
     * @return array<int, int|string>
     */
    private function pagination_page_list( int $current, int $total, int $neighbors ): array {
        $pages = [];
        $start = max( 1, $current - $neighbors );
        $end   = min( $total, $current + $neighbors );

        if ( $start > 1 ) {
            $pages[] = 1;
            if ( $start > 2 ) $pages[] = '…';
        }
        for ( $i = $start; $i <= $end; $i++ ) {
            $pages[] = $i;
        }
        if ( $end < $total ) {
            if ( $end < $total - 1 ) $pages[] = '…';
            $pages[] = $total;
        }
        return $pages;
    }

    /**
     * URL for page N, preserving every other current query arg (including
     * ?hof[*] filters). Uses WP's permalink-aware get_pagenum_link so the
     * resulting URL respects /shop/page/2/ vs ?paged=2 style, or the parameter
     * of a list that has one.
     */
    private function pagination_url( int $page, ?string $param ): string {
        return PageAddress::without_cart( (string) ( $param === null ? get_pagenum_link( $page, false ) : add_query_arg( $param, $page > 1 ? $page : false ) ) );
    }

    /**
     * The list that the page numbers turn, when it isn't the page's own: one
     * that shows what the facets on the page are about. Null for the shop and
     * its like, and while no such list is drawn.
     *
     * @return array{param: string, pages: int}|null
     */
    private function turned_list(): ?array {
        global $wp_query;
        $types = array_merge( [], ...array_values( array_map( [ Indexer::class, 'facet_post_types' ], $this->drawn ) ) );
        $own   = self::page_is_list() ? QueryHook::listed_post_types( $wp_query ) : [];
        return $own !== [] && ( $types === [] || array_intersect( $own, $types ) !== [] ) ? null : PageLists::paged( $types );
    }

    /** Whether the page is a list itself, such as the shop, a search or the blog. */
    private static function page_is_list(): bool {
        global $wp_query;
        return $wp_query instanceof \WP_Query && ( $wp_query->is_archive() || $wp_query->is_search() || $wp_query->is_home() );
    }

    /**
     * A place for the page numbers that stand above their list in a page: how
     * many there are is known once it is drawn. Null when they need not wait.
     */
    private function pages_later( string $name ): ?string {
        if ( self::page_is_list() || ! doing_filter( 'the_content' ) || $this->turned_list() !== null ) {
            return null;
        }
        add_filter( 'the_content', [ $this, 'fill_in_pages' ], PHP_INT_MAX );
        return sprintf( self::PAGES_LATER, $name );
    }

    /** The page numbers, once the page with their list has been drawn. */
    public function fill_in_pages( string $content ): string {
        return (string) preg_replace_callback(
            '/' . sprintf( self::PAGES_LATER, '(.+?)' ) . '/',
            fn( array $m ): string => isset( $this->drawn[ $m[1] ] ) ? self::with_facet_class( $this->render_pagination( $this->drawn[ $m[1] ] ), $m[1] ) : '',
            $content
        );
    }

    /**
     * How many pages the results take. The page's own list has worked that out,
     * and with its own page size: WooCommerce shows 16 products where WordPress
     * would show 10 posts. A list made in a page builder or by the site's own
     * code shows $per_page.
     */
    private function page_count( int $per_page ): int {
        global $wp_query;
        if ( self::page_is_list() ) {
            return (int) $wp_query->max_num_pages;
        }
        $state   = Resolver::parse_request_filters();
        $matches = $state === [] ? null : PageLists::found() ?? $this->matches( $state );
        $matches = $matches ?? ( $wp_query instanceof \WP_Query ? (int) $wp_query->found_posts : 0 );
        return (int) ceil( $matches / $per_page );
    }

    // ── Internals ───────────────────────────────────────────────────────────

    /**
     * Crawlable pretty URL for toggling one discrete value — '' when pretty
     * URLs are off, the facet isn't path-eligible, no codec exists, or
     * PrettySurface says the current request isn't a rule-bearing storefront
     * surface. The href is the full filter state with this value applied,
     * canonically encoded: multi-select displays (checkbox/hierarchy/swatch)
     * add/remove the value in the existing selection; single-select displays
     * (radio/dropdown) replace the selection with just this value, or clear
     * it when this value is already the active one.
     *
     * @param array<string, mixed> $facet
     */
    private function pretty_link( array $facet, string $value ): string {
        if ( ! PrettyUrls::enabled() ) {
            return '';
        }
        $codec = FilterState::codec();
        if ( ! $codec || ! $codec->is_path_facet( $facet ) ) {
            return '';
        }

        $name  = (string) $facet['name'];
        $state = Resolver::parse_request_filters();

        $single = in_array( (string) ( $facet['display'] ?? '' ), [ 'radio', 'dropdown' ], true );

        $values = array_map( 'strval', (array) ( $state[ $name ] ?? [] ) );
        if ( $single ) {
            // Single-select semantics: the link selects this value alone;
            // clicking the already-selected value clears the facet.
            $values = in_array( $value, $values, true ) ? [] : [ $value ];
        } else {
            $pos = array_search( $value, $values, true );
            if ( $pos !== false ) {
                unset( $values[ $pos ] );
                $values = array_values( $values );
            } else {
                $values[] = $value;
            }
        }
        if ( $values === [] ) {
            unset( $state[ $name ] );
        } else {
            $state[ $name ] = $values;
        }

        $encoded = $codec->encode( $state );

        // PrettySurface owns the "is this request a rule-bearing storefront
        // surface" gate — shared with SeoManager's 301/canonical layer so the
        // two never drift — plus the origin/base-path invariants, which are
        // the same for every option in a facet's bucket loop and so come back
        // memoized after the first call.
        $ctx = PrettySurface::context();
        if ( null === $ctx ) {
            return '';
        }

        $target = rtrim( $ctx['base_path'], '/' ) . ( $encoded['path'] !== '' ? $encoded['path'] : '/' );
        $url    = $ctx['origin'] . user_trailingslashit( rtrim( $target, '/' ) );

        if ( ! empty( $encoded['tail'] ) ) {
            $url .= '?' . http_build_query( [ 'hof' => $encoded['tail'] ] );
        }
        return $url;
    }

    /**
     * @return array<string, mixed>|null
     */
    private function find_facet( string $name ): ?array {
        $facets = (array) get_option( Indexer::OPTION_FACETS, [] );
        foreach ( $facets as $facet ) {
            if ( is_array( $facet ) && ( $facet['name'] ?? '' ) === $name ) {
                return $facet;
            }
        }
        return null;
    }

    /**
     * @return array<string, mixed>
     */
    private function counts_for( string $name ): array {
        if ( $this->resolve_cache === null ) {
            global $wp_query;
            $is_search           = $wp_query instanceof \WP_Query && $wp_query->is_search() && trim( (string) $wp_query->get( 's' ) ) !== '';
            $found               = $is_search ? SearchMatches::of( $wp_query ) : null;
            $this->numbers       = ! $is_search || $found !== null;
            $this->resolve_cache = $this->resolver->resolve( Resolver::parse_request_filters(), $this->page_terms(), self::unlisted_terms(), $found );
        }
        return $this->resolve_cache['counts'][ $name ] ?? [];
    }

    /** The number next to an option. Empty when nobody knows it; the script needs its place all the same. */
    private function number( int $count ): string {
        return $this->numbers ? (string) number_format_i18n( $count ) : '';
    }

    /**
     * On a category, tag, brand or attribute page the options and their numbers
     * are for what that page lists, so none of them leads to an empty page.
     *
     * @return int[] term_taxonomy IDs of the page's term and those below it.
     */
    private function page_terms(): array {
        global $wp_query;
        if ( ! $wp_query instanceof \WP_Query || ! ( $wp_query->is_tax() || $wp_query->is_category() || $wp_query->is_tag() ) ) {
            return [];
        }
        $term = $wp_query->get_queried_object();
        if ( ! $term instanceof \WP_Term ) {
            return [];
        }
        $below = get_terms( [ 'taxonomy' => $term->taxonomy, 'child_of' => $term->term_id, 'hide_empty' => false, 'fields' => 'tt_ids' ] );
        return array_map( 'intval', array_merge( [ $term->term_taxonomy_id ], is_array( $below ) ? $below : [] ) );
    }

    /**
     * A shop can show a product in search results only, or in the shop only, and
     * hide what is out of stock. Counting those would promise more than the list
     * on this page has.
     *
     * @return int[] term_taxonomy IDs of what WooCommerce leaves out on this page.
     */
    private static function unlisted_terms(): array {
        global $wp_query;
        if ( ! $wp_query instanceof \WP_Query || ! function_exists( 'wc_get_product_visibility_term_ids' ) ) {
            return [];
        }
        // An ordinary page isn't a list itself, but can have one of products.
        $is_list = $wp_query->is_archive() || $wp_query->is_search() || $wp_query->is_home();
        if ( $is_list && ! in_array( 'product', QueryHook::listed_post_types( $wp_query ), true ) ) {
            return [];
        }
        $hidden = [ $wp_query->is_search() ? 'exclude-from-search' : 'exclude-from-catalog' ];
        if ( self::hides_out_of_stock() && ( $wp_query->is_archive() || ! $wp_query->is_search() ) ) {
            $hidden[] = 'outofstock'; // A search in the whole site shows those.
        }
        $terms = wc_get_product_visibility_term_ids();
        return array_values( array_filter( array_map( static fn( string $name ): int => (int) ( $terms[ $name ] ?? 0 ), $hidden ) ) );
    }

    /** A setting of WooCommerce, for the shop, its categories and the shortcodes. */
    private static function hides_out_of_stock(): bool {
        return get_option( 'woocommerce_hide_out_of_stock_items' ) === 'yes';
    }
}
