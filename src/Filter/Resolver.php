<?php
/**
 * Resolver — translates filter state into matching object IDs + facet counts.
 *
 * Single source of truth for the filter SQL. Used by both QueryHook (server
 * render path) and RestController (AJAX path). Designed around one core query
 * shape that hits the composite (facet_name, facet_value) index:
 *
 *   SELECT object_id FROM wp_hof_index
 *   WHERE (facet_name = 'A' AND ...)
 *      OR (facet_name = 'B' AND ...)
 *   GROUP BY object_id
 *   HAVING COUNT(DISTINCT facet_name) = N
 *
 * AND-across-facets (HAVING), OR-within-facet (IN). A facet can opt into
 * AND-within-facet (settings.match = 'all') — it then contributes one
 * single-value INTERSECT leg per selected value instead of one IN leg, so the
 * object must carry every value. Drill-down counts reuse the same subquery as
 * an INNER JOIN — one table sweep per facet count.
 *
 * @package HookedOnFacets
 */

declare(strict_types=1);

namespace HookedOnFacets\Filter;

use HookedOnFacets\Activator;
use HookedOnFacets\Indexer;
use HookedOnFacets\Routing\Slug;
use HookedOnFacets\Telemetry\Recorder;

defined( 'ABSPATH' ) || exit;

final class Resolver implements IdResolver {

    /**
     * Values one facet takes, and IDs one list takes. Each is a click, so no
     * shopper gets there, but anybody can write an address or call the public
     * route, and a facet that matches all of its values scans the index for each.
     */
    public const MAX_VALUES = 200;

    /**
     * Types whose values can be set to match all together. The setting stays
     * with a facet that becomes another type, where nothing shows it any more,
     * so there it doesn't count.
     */
    public const MATCH_ALL_DISPLAYS = [ 'checkbox', 'swatch', 'swiper', 'matrix' ];

    /** Per-request cache of normalized facet definitions, keyed by name. */
    private ?array $defs_by_name_cache = null;

    /** Queries that failed so far. What came of one of them is not remembered. */
    private int $failed_queries = 0;

    public function __construct( private readonly ?Recorder $recorder = null ) {}

    // ── Public API ──────────────────────────────────────────────────────────

    /**
     * Resolve a filter state to matching IDs + drilled-down facet counts.
     *
     * @param array<string, mixed> $filter_state
     * @param int[]                $within term_taxonomy IDs. Count only objects
     *                                     filed under one of these, as on a
     *                                     category page. The IDs are for the
     *                                     whole index all the same.
     * @param int[]                $without term_taxonomy IDs. Don't count
     *                                      objects that have one of these, as
     *                                      products the shop only shows in
     *                                      search results. The IDs keep them.
     * @param int[]|null           $found   Object IDs. Count only these, as on a
     *                                      search; see SearchMatches. The IDs
     *                                      are for the whole index here, too.
     * @return array{ids: ?int[], counts: array<string, array<string, mixed>>}
     */
    public function resolve( array $filter_state, array $within = [], array $without = [], ?array $found = null ): array {
        // Cache the full IDs+counts result. This is the expensive path — the
        // drill-down counts run 1 + N grouped queries — so it's where caching
        // pays off most for the AJAX /filter endpoint. Same version-keyed,
        // reserved-key-skipping policy as resolve_ids().
        $cacheable = $this->is_cacheable( $filter_state );
        if ( $cacheable ) {
            $key    = $this->cache_key( 'resolve', $filter_state, $within, $without, $found );
            $cached = $this->cache_get( $key );
            if ( is_array( $cached ) && isset( $cached['counts'] ) ) {
                return $cached; // ids is null without filters.
            }
        }

        // resolve_ids handles _visual_ids internally — but counts shouldn't
        // see it (drill-down counts treat each non-self filter as a facet
        // restriction, and _visual_ids would just be silently skipped, but
        // stripping it is clearer).
        $counts_state = $filter_state;
        unset( $counts_state['_visual_ids'], $counts_state['_bin_ids'] );

        $failed = $this->failed_queries;
        $ids    = $this->resolve_ids( $filter_state );
        $counts = $this->resolve_counts( $counts_state, $within, $this->any_indexed( $without ) ? $without : [], $found );

        $result = [
            'ids'    => $ids,
            'counts' => $counts,
        ];

        if ( $cacheable && $this->failed_queries === $failed ) {
            $this->cache_set( $key, $result );
        }
        return $result;
    }

    /**
     * IDs matching the filter state, or null when no filters apply.
     *
     * Return values:
     *   null   → no filters (caller should not restrict the query)
     *   []     → filters apply but match nothing (caller should return empty)
     *   [int…] → matching object IDs
     *
     * @param array<string, mixed> $filter_state
     * @return int[]|null
     */
    public function resolve_ids( array $filter_state ): ?array {
        // Cache the resolved ID set for plain-facet filters. Skipped when a
        // per-user reserved key (_visual_ids / _bin_ids) is present — those
        // have near-zero reuse and would bloat the cache. Stored in an
        // envelope so a genuine null (no recognized filters) is distinct from
        // a cache miss.
        $cacheable = $filter_state !== [] && $this->is_cacheable( $filter_state );
        if ( $cacheable ) {
            $key    = $this->cache_key( 'ids', $filter_state );
            $cached = $this->cache_get( $key );
            if ( is_array( $cached ) && array_key_exists( 'v', $cached ) ) {
                return $cached['v'];
            }
        }

        $failed = $this->failed_queries;
        $ids    = $this->compute_ids( $filter_state );

        if ( $cacheable && $this->failed_queries === $failed ) {
            $this->cache_set( $key, [ 'v' => $ids ] );
        }
        return $ids;
    }

    /**
     * Uncached ID resolution — the original resolve_ids body.
     *
     * @param array<string, mixed> $filter_state
     * @return int[]|null
     */
    private function compute_ids( array $filter_state ): ?array {
        global $wpdb;
        $table = $wpdb->prefix . Activator::TABLE;

        // Reserved keys aren't configured facets — pull them out before
        // building the facet subquery. Visual DNA v2 applies an intersection
        // + ordering at the end; the saved bin applies a plain intersection.
        $visual_ids = $this->pull_id_list( $filter_state, '_visual_ids' );
        $bin_ids    = $this->pull_id_list( $filter_state, '_bin_ids' );

        $parts = $this->build_filter_subquery( $filter_state, $table );

        $ids = null;
        if ( $parts !== null ) {
            $started = microtime( true );
            // phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber -- table name from $wpdb; the subquery is built by build_filter_sql() from %s/%d placeholders and its params are passed to prepare().
            $rows    = $wpdb->get_col( $wpdb->prepare( $parts['sql'], $parts['params'] ) );
            // phpcs:enable
            $this->note_failure();
            $this->recorder?->record_resolver_ms( ( microtime( true ) - $started ) * 1000 );
            // An object matches once, however many of its rows did: a product has a
            // price row for each price its variations sell at.
            $ids = array_keys( array_flip( array_map( 'intval', $rows ) ) );
        }

        // Saved-bin restriction — intersect the bin's IDs with the facet
        // result (or stand alone when no facets are active).
        if ( ! empty( $bin_ids ) ) {
            if ( $ids === null ) {
                $ids = array_values( $bin_ids );
            } else {
                $match = array_fill_keys( $ids, true );
                $ids   = array_values( array_filter( $bin_ids, static fn( $id ) => isset( $match[ $id ] ) ) );
            }
        }

        if ( ! empty( $visual_ids ) ) {
            if ( $ids === null ) {
                return $visual_ids;
            }
            $match_set = array_fill_keys( $ids, true );
            $ordered   = [];
            foreach ( $visual_ids as $id ) {
                if ( isset( $match_set[ $id ] ) ) $ordered[] = $id;
            }
            return $ordered;
        }

        return $ids;
    }

    /**
     * Put matching IDs into a query that may already have a list of its own,
     * such as products on sale. Filters only ever leave things out: the answer
     * holds what is in both lists, in the query's own order, without anything
     * the query excludes. WordPress ignores post__not_in once post__in is set,
     * so the exclusions have to be taken out here.
     *
     * @param int[] $ids      What the filters match.
     * @param mixed $own      The query's post__in; empty when it has none.
     * @param mixed $excluded The query's post__not_in.
     * @param bool  $ranked   Whether the order of the matches counts, as order() says.
     * @return int[] For post__in. [0] when nothing is left, because WordPress
     *               reads an empty list as "everything".
     */
    public static function narrow( array $ids, mixed $own = [], mixed $excluded = [], bool $ranked = false ): array {
        $list = static fn( mixed $v ): array => is_array( $v ) ? array_map( 'intval', $v ) : [];
        $own  = $list( $own );
        if ( $own !== [] ) {
            [ $listed, $other ] = $ranked ? [ $ids, $own ] : [ $own, $ids ];
            $other              = array_flip( $other );
            $ids                = array_filter( $listed, static fn( int $id ): bool => isset( $other[ $id ] ) );
        }
        $left_out = array_flip( $list( $excluded ) );
        if ( $left_out !== [] ) {
            $ids = array_filter( $ids, static fn( int $id ): bool => ! isset( $left_out[ $id ] ) );
        }
        return $ids === [] ? [ 0 ] : array_values( $ids );
    }

    /**
     * A color match is a list with the closest items first, and the page shows
     * them like that, unless the shopper sorts by something else. Other filters
     * say nothing about the order.
     *
     * @param array<string, mixed> $filter_state
     * @return array<string, string> Query arguments; none to leave the order alone.
     */
    public static function order( array $filter_state ): array {
        // phpcs:ignore WordPress.Security.NonceVerification.Recommended, WordPress.Security.ValidatedSanitizedInput -- only compared; a public, shareable address.
        $sorted_by = $_GET['orderby'] ?? '';
        $default   = in_array( $sorted_by, [ '', 'menu_order', 'relevance' ], true ); // As WooCommerce calls it.
        return $default && ! empty( $filter_state['_visual_ids'] ) ? [ 'orderby' => 'post__in', 'order' => 'ASC' ] : [];
    }

    /**
     * Sanitize raw query-string / REST input into a normalized filter state.
     *
     * @param mixed $raw
     * @return array<string, mixed>
     */
    public static function sanitize_filter_state( mixed $raw ): array {
        if ( ! is_array( $raw ) ) {
            return [];
        }

        $clean = [];
        foreach ( $raw as $facet_name => $value ) {
            if ( ! is_string( $facet_name ) ) {
                continue;
            }
            $key = sanitize_key( $facet_name );
            if ( $key === '' ) {
                continue;
            }

            // Reserved keys — internal ID restrictions, not real facet names
            // (the leading underscore marks them). `_visual_ids` is Visual DNA
            // v2's ordered restriction; `_bin_ids` is the saved comparison bin.
            if ( $key === '_visual_ids' || $key === '_bin_ids' ) {
                if ( is_string( $value ) ) {
                    // CSV form for URL-driven state: `?hof[_bin_ids]=12,34,56`
                    $value = explode( ',', $value );
                }
                $ids = [];
                foreach ( is_array( $value ) ? array_slice( $value, 0, self::MAX_VALUES ) : [] as $v ) {
                    $id = (int) $v;
                    if ( $id > 0 ) $ids[] = $id;
                }
                if ( ! empty( $ids ) ) {
                    $clean[ $key ] = $ids;
                }
                continue;
            }

            if ( is_array( $value ) ) {
                // Range: { min, max }
                if ( array_key_exists( 'min', $value ) || array_key_exists( 'max', $value ) ) {
                    $range = [];
                    foreach ( [ 'min', 'max' ] as $end ) {
                        if ( self::is_number( $value[ $end ] ?? null ) ) {
                            $range[ $end ] = (float) $value[ $end ];
                        }
                    }
                    if ( ! empty( $range ) ) {
                        $clean[ $key ] = $range;
                    }
                    continue;
                }

                // Multi-value: ['acme', 'brio']
                $values = [];
                foreach ( array_slice( $value, 0, self::MAX_VALUES ) as $v ) {
                    if ( ! is_scalar( $v ) ) {
                        continue;
                    }
                    $s = self::clean_text( (string) $v );
                    if ( $s !== '' ) {
                        $values[] = $s;
                    }
                }
                if ( ! empty( $values ) ) {
                    $clean[ $key ] = self::as_indexed( $key, $values );
                }
                continue;
            }

            // Scalar (single value or search string).
            if ( is_scalar( $value ) && (string) $value !== '' ) {
                [ $clean[ $key ] ] = self::as_indexed( $key, [ self::clean_text( (string) $value ) ] );
            }
        }

        return $clean;
    }

    /**
     * Read the current request's filter state — pretty path ⊕ legacy ?hof[*].
     *
     * Delegates to Routing\FilterState so every caller is pretty-URL-aware.
     * Kept as the public API; FilterState owns the raw request read.
     *
     * @return array<string, mixed>
     */
    public static function parse_request_filters(): array {
        return \HookedOnFacets\Routing\FilterState::current();
    }

    // ── Internals ───────────────────────────────────────────────────────────

    /**
     * A text anybody can have sent: valid, in one line, without tags or control
     * characters. WordPress stores the slug of a name in another script as
     * "%d0%be...", and sanitize_text_field() would take that for an attempt to
     * hide something and empty it, so the percent signs sit this one out.
     */
    private static function clean_text( string $text ): string {
        $text = preg_replace( '/\p{Cc}+/u', ' ', $text ) ?? '';
        return str_replace( "\u{E000}", '%', sanitize_text_field( str_replace( '%', "\u{E000}", $text ) ) );
    }

    /**
     * The values as the index has them. An address can have the letters of a slug
     * in another script; a custom field holds such letters itself. Only the index
     * knows which of the two this facet goes by, and it cuts a long slug off. A
     * search has the letters in any case, because it looks through the names, and a
     * facet nobody has made is not asked about: anybody can send thousands of those.
     *
     * @param string[] $values
     * @return list<string>
     */
    private static function as_indexed( string $facet_name, array $values ): array {
        $facet = array_column( (array) get_option( Indexer::OPTION_FACETS, [] ), null, 'name' )[ $facet_name ] ?? null;
        if ( $facet === null || ( $facet['display'] ?? '' ) === 'search' ) {
            return array_values( array_unique( $values ) );
        }
        // sanitize_text_field() has made "&lt;5 kg" of "<5 kg".
        $stored = array_map( static fn( string $value ): string => Indexer::column_text( Slug::stored( htmlspecialchars_decode( $value, ENT_QUOTES ) ) ), $values );
        $known  = ActiveFilters::names( $facet_name, array_values( array_diff( $stored, $values ) ) );
        return array_values( array_unique( array_map(
            static fn( string $value, string $slug ): string => isset( $known[ $slug ] ) ? $slug : $value,
            $values,
            $stored
        ) ) );
    }

    /** Whether MySQL can compare with it. 1e999 is numeric too, but becomes INF, and MySQL has no word for that. */
    private static function is_number( mixed $value ): bool {
        return is_numeric( $value ) && is_finite( (float) $value );
    }

    /**
     * Extract and remove a reserved positive-integer ID list from the state.
     *
     * @param array<string, mixed> $filter_state
     * @return int[]
     */
    private function pull_id_list( array &$filter_state, string $key ): array {
        if ( ! isset( $filter_state[ $key ] ) || ! is_array( $filter_state[ $key ] ) ) {
            return [];
        }
        $ids = $filter_state[ $key ];
        unset( $filter_state[ $key ] );
        return array_values( array_filter( array_map( 'intval', $ids ), static fn( $id ) => $id > 0 ) );
    }

    /**
     * Build the core filter subquery: IDs matching all configured facets in
     * the state. Returns null when state is empty / unrecognized.
     *
     * Shape: INTERSECT (MySQL 8.0.31+) of per-facet SELECTs. Each leg's
     * USE INDEX hint pins facet_lookup for IN-list legs and
     * facet_numeric_range for BETWEEN legs — both are covering indexes
     * (object_id is the trailing column), so leg scans are index-only.
     *
     * Why not UNION ALL + GROUP BY/HAVING: that shape forced MySQL to
     * materialize the full union (~150k rows for non-selective filters),
     * sort by object_id, then count-distinct aggregate. ~50ms of fixed
     * overhead on top of the leg scans. INTERSECT streams set semantics
     * natively and skips the materialize/sort/aggregate.
     *
     * @param array<string, mixed> $filter_state
     * @param int[]                $within term_taxonomy IDs, for one more leg.
     * @param int[]|null           $found  Object IDs, for another one.
     * @return array{sql: string, params: list<mixed>}|null
     */
    private function build_filter_subquery( array $filter_state, string $table, array $within = [], ?array $found = null ): ?array {
        global $wpdb;
        $defs   = $this->configured_facets_by_name();
        $legs   = [];
        $params = [];

        foreach ( $filter_state as $facet_name => $value ) {
            if ( ! isset( $defs[ $facet_name ] ) ) {
                continue;
            }

            foreach ( $this->build_facet_legs( $facet_name, $value, $defs[ $facet_name ] ) as $clause ) {
                $index   = $clause['index'] ?? 'facet_lookup';
                // DISTINCT where a leg usually emits an object more than once:
                // several values of one taxonomy. INTERSECT dedupes across legs,
                // but a filter on one facet is a single leg with no INTERSECT.
                // The others skip the cost, so their index scan keeps streaming;
                // compute_ids() drops the repeats they can still have, and the
                // counts use COUNT(DISTINCT).
                $distinct = ! empty( $clause['needs_distinct'] ) ? 'DISTINCT ' : '';
                $legs[]   = "SELECT {$distinct}object_id FROM {$table} USE INDEX ({$index}) WHERE {$clause['sql']}";
                $params   = array_merge( $params, $clause['params'] );
            }
        }

        if ( $within !== [] ) {
            // An object filed under a category and one below it is there twice.
            $legs[] = "SELECT DISTINCT object_id FROM {$wpdb->term_relationships} WHERE term_taxonomy_id IN ("
                . implode( ', ', array_fill( 0, count( $within ), '%d' ) ) . ')';
            $params = array_merge( $params, array_values( $within ) );
        }

        if ( $found !== null ) {
            $found  = $found === [] ? [ 0 ] : array_values( $found );
            $legs[] = "SELECT ID AS object_id FROM {$wpdb->posts} WHERE ID IN (" . implode( ', ', array_fill( 0, count( $found ), '%d' ) ) . ')';
            $params = array_merge( $params, $found );
        }

        if ( empty( $legs ) ) {
            return null;
        }

        return [
            'sql'    => implode( ' INTERSECT ', $legs ),
            'params' => $params,
        ];
    }

    /**
     * Build the INTERSECT leg(s) one facet contributes to the subquery.
     *
     * Most facets contribute a single leg (range, search, or an OR-within
     * IN-list). A multi-value facet set to **match = all** (AND-within-facet)
     * contributes one single-value leg per selected value instead: INTERSECT
     * already gives AND across legs, so N legs means "object has all N values".
     * Each leg is a covering-index equality scan with no DISTINCT (a single
     * (facet_name, facet_value) pair matches an object at most once), so AND
     * mode is, if anything, cheaper than the OR IN-list.
     *
     * @param array<string, mixed> $facet_def
     * @return list<array{sql: string, params: list<mixed>, index: string, needs_distinct?: bool}>
     */
    private function build_facet_legs( string $facet_name, mixed $value, array $facet_def ): array {
        if ( self::matches_all( $facet_def, $value ) ) {
            $legs = [];
            foreach ( $this->normalize_multi_values( $value ) as $v ) {
                $legs[] = [
                    'sql'    => 'facet_name = %s AND facet_value = %s',
                    'params' => [ $facet_name, $v ],
                    'index'  => 'facet_lookup',
                ];
            }
            return $legs;
        }

        $clause = $this->build_facet_clause( $facet_name, $value, $facet_def );
        return $clause === null ? [] : [ $clause ];
    }

    /**
     * Whether an object needs all of these values, not just one of them.
     *
     * @param array<string, mixed> $facet_def
     */
    private static function matches_all( array $facet_def, mixed $value ): bool {
        $display  = $facet_def['display'] ?? 'checkbox';
        $is_range = is_array( $value ) && ( isset( $value['min'] ) || isset( $value['max'] ) );
        $settings = is_array( $facet_def['settings'] ?? null ) ? $facet_def['settings'] : [];
        // The matrix display is an intersection visualization, so it defaults
        // to AND-within-facet; every other multi-value display defaults to OR.
        $default_match = $display === 'matrix' ? 'all' : 'any';
        return ! $is_range && in_array( $display, self::MATCH_ALL_DISPLAYS, true ) && ( $settings['match'] ?? $default_match ) === 'all';
    }

    /**
     * Flatten a multi-value filter value into a deduped list of non-empty
     * strings — shared by the OR IN-list and the AND per-value legs.
     *
     * @return list<string>
     */
    private function normalize_multi_values( mixed $value ): array {
        $values = is_array( $value ) ? $value : [ $value ];
        return array_values( array_unique( array_filter(
            array_map( static fn( $v ) => is_scalar( $v ) ? (string) $v : null, $values ),
            static fn( $v ) => $v !== null && $v !== ''
        ) ) );
    }

    /**
     * Build one OR-clause for the filter subquery.
     *
     * Returns the index name MySQL should use for this leg. Without a hint,
     * the optimizer often picks facet_lookup for range queries because both
     * indexes start with facet_name — it can't tell facet_numeric_range is
     * far better for `facet_numeric BETWEEN ...` predicates.
     *
     * @param array<string, mixed> $facet_def
     * @return array{sql: string, params: list<mixed>, index: string}|null
     */
    private function build_facet_clause( string $facet_name, mixed $value, array $facet_def ): ?array {
        $display = $facet_def['display'] ?? 'checkbox';

        // Range: { min?, max? }
        if ( is_array( $value ) && ( isset( $value['min'] ) || isset( $value['max'] ) ) ) {
            $value  = PriceTax::stored( $value, $facet_def );
            $sql    = 'facet_name = %s';
            $params = [ $facet_name ];
            if ( self::is_number( $value['min'] ?? null ) ) {
                $sql     .= ' AND facet_numeric >= %f';
                $params[] = (float) $value['min'];
            }
            if ( self::is_number( $value['max'] ?? null ) ) {
                $sql     .= ' AND facet_numeric <= %f';
                $params[] = (float) $value['max'];
            }
            return [ 'sql' => $sql, 'params' => $params, 'index' => 'facet_numeric_range' ];
        }

        // Search: scalar string + facet typed as search.
        if ( $display === 'search' && is_scalar( $value ) && (string) $value !== '' ) {
            global $wpdb;
            return [
                'sql'    => 'facet_name = %s AND facet_display LIKE %s',
                'params' => [ $facet_name, '%' . $wpdb->esc_like( (string) $value ) . '%' ],
                'index'  => 'facet_lookup',
            ];
        }

        // Multi-value (checkbox / radio / swatch) — OR-within via IN-list.
        $values = $this->normalize_multi_values( $value );
        if ( empty( $values ) ) {
            return null;
        }

        $placeholders = implode( ', ', array_fill( 0, count( $values ), '%s' ) );

        // An object with several of these terms matches once for each. Fields
        // that hold several values can do the same, but rarely; see
        // build_filter_subquery().
        $kind          = $facet_def['kind'] ?? 'taxonomy';
        $needs_distinct = ( $kind === 'taxonomy' && count( $values ) > 1 );

        return [
            'sql'           => "facet_name = %s AND facet_value IN ({$placeholders})",
            'params'        => array_merge( [ $facet_name ], $values ),
            'index'         => 'facet_lookup',
            'needs_distinct' => $needs_distinct,
        ];
    }

    /**
     * Compute drill-down counts: for each configured facet, count what's
     * available given the filter state *with that facet's own filter removed*,
     * since another value of it brings more objects in. Where all values have
     * to match, another one leaves fewer over. That takes a second query, which
     * is a small one, since it only looks at what is left; see options_left().
     *
     * @param array<string, mixed> $filter_state
     * @param int[]                $within
     * @param int[]                $without
     * @param int[]|null           $found
     * @return array<string, array<string, mixed>>
     */
    private function resolve_counts( array $filter_state, array $within, array $without, ?array $found ): array {
        $defs   = $this->configured_facets_by_name();
        $counts = [];

        foreach ( $defs as $name => $facet ) {
            $partial_state = $filter_state;
            unset( $partial_state[ $name ] );

            $counts[ $name ] = $this->count_facet( $facet, $partial_state, $within, $without, $found );

            if ( isset( $filter_state[ $name ] ) && self::matches_all( $facet, $filter_state[ $name ] ) ) {
                $counts[ $name ]['buckets'] = self::options_left(
                    $facet,
                    $this->normalize_multi_values( $filter_state[ $name ] ),
                    $counts[ $name ]['buckets'],
                    $this->count_facet( $facet, $filter_state, $within, $without, $found )['buckets']
                );
            }
        }

        return $counts;
    }

    /**
     * The options of a facet whose values all have to match. Each number says
     * how many objects are left when that option is added too, down to 0. The
     * options with a 0 stay, last in the list, so that what is picked can be
     * taken back.
     *
     * @param array<string, mixed>                                    $facet
     * @param list<string>                                            $picked
     * @param list<array{value: string, display: string, count: int}> $every The options without what is picked.
     * @param list<array{value: string, display: string, count: int}> $left  Those with it.
     * @return list<array{value: string, display: string, count: int}>
     */
    private static function options_left( array $facet, array $picked, array $every, array $left ): array {
        $settings    = is_array( $facet['settings'] ?? null ) ? $facet['settings'] : [];
        $hides_empty = ( $settings['style'] ?? 'list' ) === 'buttons' && ! ( $settings['show_empty'] ?? true );
        $numbers     = array_column( $left, 'count', 'value' );
        foreach ( $every as $option ) {
            if ( ! isset( $numbers[ $option['value'] ] ) && ( ! $hides_empty || in_array( $option['value'], $picked, true ) ) ) {
                $left[] = array_merge( $option, [ 'count' => 0 ] );
            }
        }
        return $left;
    }

    /**
     * Whether anything in the index has one of these terms. In almost every
     * store nothing does, and then the counts are spared the comparison.
     *
     * @param int[] $term_taxonomy_ids
     */
    private function any_indexed( array $term_taxonomy_ids ): bool {
        global $wpdb;
        if ( $term_taxonomy_ids === [] ) {
            return false;
        }
        // phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber -- the IN () list is generated %d placeholders; every value is prepared.
        $found = $wpdb->get_var( $wpdb->prepare(
            'SELECT 1 FROM %i tr INNER JOIN %i idx ON idx.object_id = tr.object_id
             WHERE tr.term_taxonomy_id IN (' . implode( ', ', array_fill( 0, count( $term_taxonomy_ids ), '%d' ) ) . ')
             LIMIT 1',
            [ $wpdb->term_relationships, $wpdb->prefix . Activator::TABLE, ...$term_taxonomy_ids ]
        ) );
        // phpcs:enable
        $this->note_failure();
        return $found !== null;
    }

    /**
     * Count one facet under a partial filter state.
     *
     * Composes build_filter_subquery as an INNER JOIN — single sweep, single
     * use of the composite index, no IN-list of resolved IDs.
     *
     * @param array<string, mixed> $facet_def
     * @param array<string, mixed> $partial_state
     * @param int[]                $within
     * @param int[]                $without
     * @param int[]|null           $found
     * @return array<string, mixed>
     */
    private function count_facet( array $facet_def, array $partial_state, array $within, array $without, ?array $found ): array {
        global $wpdb;
        $table   = $wpdb->prefix . Activator::TABLE;
        $name    = $facet_def['name'];
        $display = $facet_def['display'] ?? 'checkbox';

        // Search facets don't have countable buckets.
        if ( $display === 'search' ) {
            return [ 'type' => 'search' ];
        }

        $subquery = $this->build_filter_subquery( $partial_state, $table, $within, $found );
        $join     = $subquery === null ? '' : "INNER JOIN ({$subquery['sql']}) AS filtered ON filtered.object_id = idx.object_id";
        $params   = [ ...( $subquery['params'] ?? [] ), $name ];
        $and_not  = '';
        if ( $without !== [] ) {
            $and_not = 'AND NOT EXISTS (SELECT 1 FROM %i tr WHERE tr.object_id = idx.object_id AND tr.term_taxonomy_id IN ('
                . implode( ', ', array_fill( 0, count( $without ), '%d' ) ) . '))';
            $params  = [ ...$params, $wpdb->term_relationships, ...$without ];
        }

        if ( in_array( $display, [ 'range', 'date_range' ], true ) ) {
            // phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber -- table name from $wpdb; the subquery is built by build_filter_subquery() from %s/%d placeholders and its params are passed to prepare().
            $row = $wpdb->get_row( $wpdb->prepare(
                "SELECT MIN(idx.facet_numeric) AS lo, MAX(idx.facet_numeric) AS hi
                 FROM {$table} idx {$join}
                 WHERE idx.facet_name = %s AND idx.facet_numeric IS NOT NULL {$and_not}",
                $params
            ), ARRAY_A );
            // phpcs:enable
            $this->note_failure();
            return [
                'type' => 'range',
                'min'  => $row && $row['lo'] !== null ? PriceTax::shown( (float) $row['lo'], $facet_def ) : null,
                'max'  => $row && $row['hi'] !== null ? PriceTax::shown( (float) $row['hi'], $facet_def ) : null,
            ];
        }

        // Default: bucket counts (checkbox / radio / swatch / etc.).
        //
        // GROUP BY facet_value only, NOT (facet_value, facet_display). The
        // value→display mapping is 1:1 (slug→name, ID→title, or value===display
        // for meta), so MIN(facet_display) picks that single display, and
        // grouping by the lone covering-index column instead of two 191-char
        // VARCHARs shrinks the aggregation temp table dramatically: measured
        // 454ms → 60ms (7.5×) on 100k rows. COUNT(DISTINCT object_id) is kept
        // (not COUNT(*)) so a multi-row-per-object meta facet still counts each
        // object once.
        // phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber -- table name from $wpdb; the subquery is built by build_filter_subquery() from %s/%d placeholders and its params are passed to prepare().
        $rows = $wpdb->get_results( $wpdb->prepare(
            "SELECT idx.facet_value AS value, MIN(idx.facet_display) AS display, COUNT(DISTINCT idx.object_id) AS cnt
             FROM {$table} idx {$join}
             WHERE idx.facet_name = %s {$and_not}
             GROUP BY idx.facet_value
             ORDER BY cnt DESC, display ASC",
            $params
        ), ARRAY_A ) ?: [];
        // phpcs:enable
        $this->note_failure();
        return [
            'type'    => 'values',
            'buckets' => array_map(
                static fn( $r ) => [
                    'value'   => (string) $r['value'],
                    'display' => (string) $r['display'],
                    'count'   => (int) $r['cnt'],
                ],
                $rows
            ),
        ];
    }

    /** Notice when the last query failed, so that what came of it is not remembered. */
    private function note_failure(): void {
        if ( self::last_query_failed() ) {
            $this->failed_queries++;
        }
    }

    /**
     * Whether the last query failed. wpdb answers those as if there was nothing
     * to find, and remembering that would empty the shop for as long as the
     * cache lives. A connection that is lost for good leaves no error.
     */
    public static function last_query_failed(): bool {
        global $wpdb;
        return ( $wpdb->last_error ?? '' ) !== '' || ! isset( $wpdb->dbh );
    }

    // ── Result-set cache ─────────────────────────────────────────────────────
    //
    // Keyed by (index version, filter state), stored in the object cache. The
    // version (option `hof_index_version`, bumped by the Indexer on every
    // write) makes invalidation O(1): a bump orphans every old key, which the
    // backend evicts on its own. Most effective with a persistent object cache
    // (Redis / Memcached) — common on production WooCommerce — where identical
    // filters across requests and users hit cache. Without one it degrades to
    // a harmless per-request memo. A short TTL is a safety net in case a write
    // ever slips past the version bump.

    public const CACHE_GROUP   = 'hof_resolve';
    public const VERSION_OPTION = 'hof_index_version';

    /**
     * Cacheable unless a per-user reserved key is in play. The page before any
     * filter is the one most shoppers see, and counting for it costs as much as
     * for any other. Filterable kill switch: `hof_resolver_cache_enabled`.
     *
     * @param array<string, mixed> $filter_state
     */
    private function is_cacheable( array $filter_state ): bool {
        if ( ! function_exists( 'wp_cache_get' ) || ! function_exists( 'wp_cache_set' ) ) {
            return false;
        }
        if ( isset( $filter_state['_visual_ids'] ) || isset( $filter_state['_bin_ids'] ) ) {
            return false;
        }
        return (bool) apply_filters( 'hof_resolver_cache_enabled', true );
    }

    /**
     * @param array<string, mixed> $filter_state From the address, so it can hold any name.
     * @param int[]|null           ...$lists     Kept apart from it for that reason.
     */
    private function cache_key( string $kind, array $filter_state, ?array ...$lists ): string {
        ksort( $filter_state );
        $version = (int) get_option( self::VERSION_OPTION, 0 );
        // Shoppers in two countries can pay two prices for one product.
        $taxes = array_filter( array_map( [ PriceTax::class, 'rates' ], $this->configured_facets_by_name() ) );
        // JSON has no word for INF, and all states with one would share a key.
        // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.serialize_serialize -- only hashed, never read back.
        return sprintf( '%s:v%d:%s', $kind, $version, md5( serialize( [ $filter_state, $taxes, ...$lists ] ) ) );
    }

    private function cache_get( string $key ): mixed {
        if ( ! function_exists( 'wp_cache_get' ) ) {
            return false;
        }
        return wp_cache_get( $key, self::CACHE_GROUP );
    }

    private function cache_set( string $key, mixed $value ): void {
        if ( ! function_exists( 'wp_cache_set' ) ) {
            return;
        }
        $ttl = (int) apply_filters( 'hof_resolver_cache_ttl', 300 );
        wp_cache_set( $key, $value, self::CACHE_GROUP, $ttl );
    }

    /**
     * @return array<string, array<string, mixed>>
     */
    private function configured_facets_by_name(): array {
        if ( $this->defs_by_name_cache !== null ) {
            return $this->defs_by_name_cache;
        }

        $raw     = (array) get_option( Indexer::OPTION_FACETS, [] );
        $by_name = [];
        foreach ( $raw as $def ) {
            if ( is_array( $def ) && isset( $def['name'] ) ) {
                $by_name[ (string) $def['name'] ] = $def;
            }
        }

        return $this->defs_by_name_cache = $by_name;
    }
}
