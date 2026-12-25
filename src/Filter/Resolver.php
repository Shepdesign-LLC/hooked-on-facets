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
 * object must carry every value. Drill-down counts reuse the same subquery:
 * facets that count within the same selection share one query, see numbers().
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

    /**
     * When each of the filters alone matches at least this many rows, the
     * selection counts as broad, and counting goes through the values instead of
     * the objects. Both take about as long here.
     */
    public const BROAD = 20000;

    /** Numbers that took longer than this many milliseconds are remembered. */
    public const SLOW_MS = 20.0;

    /**
     * Transients that remember them, by what they start with, how many there are
     * of each kind, how many bytes one may have, and for how many seconds it is
     * not given to another filter.
     */
    public const REMEMBERED   = 'hof_numbers_';
    public const PLACES       = 256;
    public const TYPED_PLACES = 32;
    public const MOST_BYTES   = 256 * 1024;
    public const HOLD         = 60;

    /** Visitors type there, and don't pick from a list. */
    private const TYPED_DISPLAYS = [ 'range', 'date_range', 'search' ];

    /** @var array<string, bool> Legs that match only a few objects, by their SQL and its values. */
    private array $narrow = [];

    /** Per-request cache of normalized facet definitions, keyed by name. */
    private ?array $defs_by_name_cache = null;

    /** Queries that failed so far. What came of one of them is not remembered. */
    private int $failed_queries = 0;

    public function __construct(
        private readonly ?Recorder $recorder = null,
        private readonly int $broad = self::BROAD,
        private readonly float $slow_ms = self::SLOW_MS
    ) {}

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
        // Cache the full IDs+counts result. This is the expensive path, so it's
        // where caching pays off most for the AJAX /filter endpoint. Same
        // version-keyed, reserved-key-skipping policy as resolve_ids().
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
     * @return array{sql: string, params: list<mixed>}|null
     */
    private function build_filter_subquery( array $filter_state, string $table ): ?array {
        return self::intersect( array_merge( ...array_values( $this->build_legs( $filter_state, $table ) ) ) );
    }

    /**
     * The objects that meet all of the legs.
     *
     * @param list<array{sql: string, params: list<mixed>}> $legs
     * @return array{sql: string, params: list<mixed>}|null
     */
    private static function intersect( array $legs ): ?array {
        return $legs === [] ? null : [
            'sql'    => implode( ' INTERSECT ', array_column( $legs, 'sql' ) ),
            'params' => array_merge( ...array_column( $legs, 'params' ) ),
        ];
    }

    /**
     * The objects that meet all of the filters, or all but one, and which one
     * that is: `missing` is its place in the list, counted from 1, or 0.
     *
     * The options of a filtered facet count without its own filter. Working out
     * each of these selections by itself scans nearly the same legs again for
     * every filter. Here each leg is scanned once, and says its number for each
     * object it matches. The numbers of an object that meets all of them add up
     * to a known sum, and with one too few, what is short of it is the number of
     * the one it doesn't meet.
     *
     * @param list<list<array{sql: string, params: list<mixed>}>> $filters At least two, each with its legs.
     * @param list<array{sql: string, params: list<mixed>}>       $page    Legs that every object has to meet.
     * @return array{sql: string, params: list<mixed>}
     */
    private static function all_but_one( array $filters, array $page ): array {
        $met    = [];
        $params = [];
        foreach ( [ ...$filters, ...array_map( static fn( array $leg ): array => [ $leg ], $page ) ] as $i => $legs ) {
            $both   = self::intersect( $legs );
            $met[]  = 'SELECT DISTINCT object_id, ' . ( $i + 1 ) . " AS leg FROM ({$both['sql']}) AS leg_" . ( $i + 1 );
            $params = array_merge( $params, $both['params'] );
        }
        $all = count( $met );
        return [
            'sql'    => 'SELECT object_id, ' . ( $all * ( $all + 1 ) / 2 ) . ' - SUM(leg) AS missing FROM (' . implode( ' UNION ALL ', $met ) . ') AS met
                GROUP BY object_id HAVING COUNT(*) >= ' . ( $all - 1 ) . ' AND missing <= ' . count( $filters ),
            'params' => $params,
        ];
    }

    /**
     * What an object has to meet for each facet in the state, as SELECTs of
     * object IDs. A facet without a usable value is left out.
     *
     * @param array<string, mixed> $filter_state
     * @return array<string, list<array{sql: string, params: list<mixed>}>>
     */
    private function build_legs( array $filter_state, string $table ): array {
        $defs = $this->configured_facets_by_name();
        $legs = [];

        foreach ( $filter_state as $facet_name => $value ) {
            if ( ! isset( $defs[ $facet_name ] ) ) {
                continue;
            }

            // PHP makes a number of a name like '2024' when it is the key of an array.
            foreach ( $this->build_facet_legs( (string) $facet_name, $value, $defs[ $facet_name ] ) as $clause ) {
                $index   = $clause['index'] ?? 'facet_lookup';
                // DISTINCT where a leg usually emits an object more than once:
                // several values of one taxonomy. INTERSECT dedupes across legs,
                // but a filter on one facet is a single leg with no INTERSECT.
                // The others skip the cost, so their index scan keeps streaming;
                // compute_ids() drops the repeats they can still have, and so does
                // the selection that the counts use.
                $distinct = ! empty( $clause['needs_distinct'] ) ? 'DISTINCT ' : '';
                $legs[ $facet_name ][] = [
                    'sql'    => "SELECT {$distinct}object_id FROM {$table} USE INDEX ({$index}) WHERE {$clause['sql']}",
                    'params' => $clause['params'],
                ];
            }
        }

        return $legs;
    }

    /**
     * What an object has to meet to be on the page at all.
     *
     * @param int[]      $within term_taxonomy IDs, for one leg.
     * @param int[]|null $found  Object IDs, for another one.
     * @return list<array{sql: string, params: list<mixed>}>
     */
    private static function build_page_legs( array $within, ?array $found ): array {
        global $wpdb;
        $legs = [];
        if ( $within !== [] ) {
            // An object filed under a category and one below it is there twice.
            $legs[] = [
                'sql'    => "SELECT DISTINCT object_id FROM {$wpdb->term_relationships} WHERE term_taxonomy_id IN ("
                    . implode( ', ', array_fill( 0, count( $within ), '%d' ) ) . ')',
                'params' => array_values( $within ),
            ];
        }

        if ( $found !== null ) {
            $found  = $found === [] ? [ 0 ] : array_values( $found );
            $legs[] = [
                'sql'    => "SELECT ID AS object_id FROM {$wpdb->posts} WHERE ID IN (" . implode( ', ', array_fill( 0, count( $found ), '%d' ) ) . ')',
                'params' => $found,
            ];
        }

        return $legs;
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
        $defs         = $this->configured_facets_by_name();
        $filter_state = array_filter(
            array_intersect_key( $filter_state, $defs ),
            fn( $value, $name ): bool => $this->build_facet_legs( (string) $name, $value, $defs[ $name ] ) !== [],
            ARRAY_FILTER_USE_BOTH
        );

        // Each facet counts without its own filter. For all that have none, that
        // is the whole selection, '' here.
        $partial = [];
        $groups  = [ '' => [] ];
        foreach ( $defs as $name => $facet ) {
            if ( ( $facet['display'] ?? 'checkbox' ) === 'search' ) {
                continue; // Search facets don't have countable buckets.
            }
            $own               = isset( $filter_state[ $name ] ) ? (string) $name : '';
            $partial[ $name ]  = $own;
            $groups[ $own ][]  = (string) $name;
            if ( $own !== '' && self::matches_all( $facet, $filter_state[ $name ] ) ) {
                $groups[''][] = (string) $name;
            }
        }
        if ( count( $filter_state ) > 1 ) {
            $numbers = $this->numbers( $groups, $filter_state, $within, $without, $found );
        } else {
            // Without the only filter it is the same store for every shopper, which
            // is remembered for all of them.
            $numbers = $this->numbers( [ '' => $groups[''] ], $filter_state, $within, $without, $found );
            foreach ( array_diff_key( $groups, [ '' => 1 ] ) as $own => $names ) {
                $numbers[ $own ] = $this->numbers( [ '' => $names ], [], $within, $without, $found )[''];
            }
        }

        $counts = [];
        foreach ( $defs as $name => $facet ) {
            if ( ! isset( $partial[ $name ] ) ) {
                $counts[ $name ] = [ 'type' => 'search' ];
                continue;
            }
            $counts[ $name ] = $numbers[ $partial[ $name ] ][ $name ];
            if ( $partial[ $name ] !== '' && isset( $numbers[''][ $name ] ) ) {
                $counts[ $name ]['buckets'] = self::options_left(
                    $facet,
                    $this->normalize_multi_values( $filter_state[ $name ] ),
                    $counts[ $name ]['buckets'],
                    $numbers[''][ $name ]['buckets']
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
     * The numbers of facets, in groups that count within the same selection:
     * '' for all that is filtered, or a facet, for what would be there without
     * its filter.
     *
     * A selection that covers much of a large store takes long to count, and so
     * does the whole store, which every single filter needs for its own options.
     * Those answers are kept in the database for up to a day, or until the index
     * changes, so they outlast the page also where there is no persistent object
     * cache.
     *
     * There is a fixed number of places, and a new answer takes the place of an old
     * one. Anybody can make up any number of price ranges and searches, and each
     * would be another write to the database. So nothing is replaced within its
     * first minute while it is still right, and what was typed has a few places of
     * its own, where it can't push out the filters that many shoppers use. The
     * whole store has its own, too.
     *
     * @param array<string, list<string>> $groups Names of facets.
     * @param array<string, mixed>        $state
     * @param int[]                       $within
     * @param int[]                       $without
     * @param int[]|null                  $found
     * @return array<string, array<string, array<string, mixed>>> By group, then by facet.
     */
    private function numbers( array $groups, array $state, array $within, array $without, ?array $found ): array {
        if ( $found !== null || ! $this->is_cacheable( $state ) ) {
            return $this->count_facets( $groups, $state, $within, $without, $found );
        }

        // A facet can turn from a list into a range without a change to the index.
        $key   = $this->cache_key( 'numbers', $state, $within, $without, $this->configured_facets_by_name() );
        $typed = $this->is_typed( $state );
        $kind  = $state === [] ? 'all_' : ( $typed ? 'typed_' : '' );
        $place = self::REMEMBERED . $kind . abs( crc32( (string) preg_replace( '/:v\d+:/', ':', $key ) ) ) % ( $typed ? self::TYPED_PLACES : self::PLACES );
        $kept  = get_transient( $place );
        $kept  = is_array( $kept ) ? $kept + [ 'key' => ':', 'numbers' => [], 'since' => 0, 'until' => 0 ] : null;
        $known = $kept !== null && $kept['key'] === $key ? $kept['numbers'] : [];
        // Not so once the index has changed: those numbers are of no use any more.
        $taken = $kept !== null && $kept['key'] !== $key && explode( ':', $kept['key'] )[1] === explode( ':', $key )[1] && time() - $kept['since'] < self::HOLD;
        $new   = [];
        foreach ( $groups as $own => $names ) {
            $new[ $own ] = array_values( array_diff( $names, array_keys( $known[ $own ] ?? [] ) ) );
        }
        if ( array_filter( $new ) !== [] ) {
            $failed  = $this->failed_queries;
            $started = microtime( true );
            foreach ( $this->count_facets( $new, $state, $within, $without, null ) as $own => $numbers ) {
                $known[ $own ] = $numbers + ( $known[ $own ] ?? [] );
            }
            if ( ( microtime( true ) - $started ) * 1000 > $this->slow_ms && $this->failed_queries === $failed && ! $taken ) {
                $seconds = self::seconds_to_keep();
                if ( $kept !== null && $kept['key'] === $key ) {
                    $seconds = max( 1, min( $seconds, $kept['until'] - time() ) ); // The ones that were there get no older than they should.
                }
                $keep = [ 'key' => $key, 'numbers' => $known, 'since' => time(), 'until' => time() + $seconds ];
                // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.serialize_serialize -- only measured. It is what WordPress stores.
                if ( strlen( serialize( $keep ) ) <= self::MOST_BYTES ) {
                    set_transient( $place, $keep, $seconds );
                }
            }
        }
        return $known;
    }

    /**
     * Whether a visitor typed any of it: a price range, a date range or a search.
     *
     * @param array<string, mixed> $state
     */
    private function is_typed( array $state ): bool {
        $displays = array_column( array_intersect_key( $this->configured_facets_by_name(), $state ), 'display' );
        return array_intersect( $displays, self::TYPED_DISPLAYS ) !== [];
    }

    /**
     * For how long what the index says now may be kept: a day, or what is asked
     * for, but in the first minute after a change no longer than that is ago.
     *
     * A save can happen inside a transaction. A persistent object cache shows the
     * new version to others right away, and the database the new rows only when
     * the save is done. What they count meanwhile is wrong, and this way it is
     * gone after about as long as the save took. Without such a cache both are in
     * the database, and others see them at the same moment.
     *
     * The version says when it was given, see Indexer::bump_index_version(). A
     * transient always needs an end, or WordPress would load it on every page.
     */
    public static function seconds_to_keep( int $at_most = 86400 ): int {
        $age = time() - intdiv( (int) get_option( self::VERSION_OPTION, 0 ), 1000000 );
        return $age < 60 && wp_using_ext_object_cache() ? max( 1, min( $age, $at_most ) ) : $at_most;
    }

    /** Forget all remembered numbers. They are in the options table, and with a persistent object cache in there. */
    public static function forget_numbers(): void {
        global $wpdb;
        $wpdb->query( $wpdb->prepare( // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- there are hundreds.
            'DELETE FROM %i WHERE option_name LIKE %s OR option_name LIKE %s',
            $wpdb->options,
            $wpdb->esc_like( '_transient_' . self::REMEMBERED ) . '%',
            $wpdb->esc_like( '_transient_timeout_' . self::REMEMBERED ) . '%'
        ) );
        if ( wp_using_ext_object_cache() ) {
            for ( $place = 0; $place < self::PLACES; $place++ ) {
                delete_transient( self::REMEMBERED . $place );
                delete_transient( self::REMEMBERED . 'all_' . $place );
                delete_transient( self::REMEMBERED . 'typed_' . $place );
            }
        }
    }

    /**
     * Count some facets, in one query.
     *
     * There are two ways. Going through the objects of a selection takes longer
     * the more there are. Going through all values of a facet, and looking up
     * each object in the selection, always takes about as long as the store is
     * large. An index holds all that either of them reads. Only the names of the
     * options are not in there, and each is looked up once, in the row of one
     * object that has it.
     *
     * An object counts once for a value, even if it has it several times.
     *
     * The query begins with SELECT, because plugins that spread the load over
     * several databases go by the first word, and take WITH for a write.
     *
     * @param array<string, list<string>> $groups See numbers().
     * @param array<string, mixed>        $state
     * @param int[]                       $within
     * @param int[]                       $without
     * @param int[]|null                  $found
     * @return array<string, array<string, array<string, mixed>>>
     */
    private function count_facets( array $groups, array $state, array $within, array $without, ?array $found ): array {
        global $wpdb;
        $groups = array_filter( $groups );
        if ( $groups === [] ) {
            return [];
        }
        $table   = $wpdb->prefix . Activator::TABLE;
        $defs    = $this->configured_facets_by_name();
        $filters = $this->build_legs( $state, $table );
        $page    = self::build_page_legs( $within, $found );
        $several = array_diff_key( $groups, [ '' => 1 ] ) !== [];
        $hidden  = [ 'sql' => '', 'params' => [] ];
        if ( $without !== [] ) {
            $hidden = [
                'sql'    => 'NOT EXISTS (SELECT 1 FROM %i tr WHERE tr.object_id = idx.object_id AND tr.term_taxonomy_id IN (' . implode( ', ', array_fill( 0, count( $without ), '%d' ) ) . '))',
                'params' => [ $wpdb->term_relationships, ...array_values( $without ) ],
            ];
        }

        $sql       = 'SELECT n.place, n.facet, n.value, n.cnt, n.lo, n.hi, n.display FROM ( WITH ';
        $params    = [];
        $selection = $several ? self::all_but_one( array_values( $filters ), $page ) : self::intersect( array_merge( $page, ...array_values( $filters ) ) );
        if ( $selection !== null ) {
            // DISTINCT makes the database work the selection out once and keep it.
            $sql   .= 'filtered AS (SELECT DISTINCT idx.object_id' . ( $several ? ', idx.missing' : '' ) . " FROM ({$selection['sql']}) AS idx" . ( $without === [] ? '' : " WHERE {$hidden['sql']}" ) . '), ';
            $params = [ ...$selection['params'], ...$hidden['params'] ];
            $hidden = [ 'sql' => '', 'params' => [] ];
        }

        $parts   = [];
        $numbers = [];
        $places  = array_flip( [ '', ...array_map( 'strval', array_keys( $filters ) ) ] );
        foreach ( $groups as $own => $names ) {
            $place  = $places[ $own ];
            $only   = $several ? 'filtered.missing IN (' . implode( ', ', array_unique( [ 0, $place ] ) ) . ')' : '';
            $ranges = array_values( array_filter( $names, static fn( string $name ): bool => in_array( $defs[ $name ]['display'] ?? '', [ 'range', 'date_range' ], true ) ) );
            $lists  = array_values( array_diff( $names, $ranges ) );
            $parts  = array_merge( $parts, $selection !== null && $this->is_narrow( array_merge( $page, ...array_values( array_diff_key( $filters, [ $own => 1 ] ) ) ) )
                ? self::by_object( $table, $place, $lists, $ranges, $only )
                : self::by_value( $table, $place, $lists, $ranges, $selection !== null, $only, $hidden ) );
            $numbers[ $own ] = array_fill_keys( $lists, [ 'type' => 'values', 'buckets' => [] ] ) + array_fill_keys( $ranges, [ 'type' => 'range', 'min' => null, 'max' => null ] );
        }
        $sql   .= 'numbers AS (' . implode( ' UNION ALL ', array_column( $parts, 'sql' ) ) . ")
            SELECT c.place, c.facet, c.value, c.cnt, c.lo, c.hi,
                (SELECT MIN(x.facet_display) FROM {$table} x USE INDEX (facet_lookup) WHERE x.facet_name = c.facet AND x.facet_value = c.value AND x.object_id = c.one) AS display
            FROM numbers c ) AS n
            ORDER BY n.cnt DESC, n.display ASC";
        $params = array_merge( $params, ...array_column( $parts, 'params' ) );

        // phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber -- table name from $wpdb; everything else is built above from numbers and %s/%d/%f/%i placeholders, and its params are passed to prepare().
        $sql   = $wpdb->prepare( $sql, $params );
        $quiet = $wpdb->suppress_errors();
        $rows  = $wpdb->get_results( $sql, ARRAY_A ) ?: [];
        $wpdb->suppress_errors( $quiet );
        if ( self::last_query_failed() ) {
            // MySQL 8.0 loses a temporary table that is read more than once when the
            // server allows less than 1 MB for one, and says that it doesn't exist.
            $rows = $wpdb->get_results( 'SELECT /*+ SET_VAR(tmp_table_size = 16777216) */' . substr( $sql, strlen( 'SELECT' ) ), ARRAY_A ) ?: [];
        }
        // phpcs:enable
        $this->note_failure();

        $owns = array_flip( $places );
        foreach ( $rows as $r ) {
            $name   = (string) $r['facet'];
            $counts = &$numbers[ $owns[ (int) $r['place'] ] ][ $name ];
            if ( $r['cnt'] === null ) {
                $counts['min'] = $r['lo'] !== null ? PriceTax::shown( (float) $r['lo'], $defs[ $name ] ) : null;
                $counts['max'] = $r['hi'] !== null ? PriceTax::shown( (float) $r['hi'], $defs[ $name ] ) : null;
                continue;
            }
            $counts['buckets'][] = [
                'value'   => (string) $r['value'],
                'display' => (string) $r['display'],
                'count'   => (int) $r['cnt'],
            ];
        }
        unset( $counts );
        return $numbers;
    }

    /**
     * Whether one of the legs matches so few objects that the selection is small.
     * The database stops looking as soon as there are too many.
     *
     * @param list<array{sql: string, params: list<mixed>}> $legs
     */
    private function is_narrow( array $legs ): bool {
        global $wpdb;
        foreach ( $legs as $leg ) {
            $key = md5( serialize( $leg ) ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.serialize_serialize -- only hashed, never read back.
            if ( ! isset( $this->narrow[ $key ] ) ) {
                // phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber -- the leg is built by build_legs() from placeholders and its params are passed to prepare().
                $matches = $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM ({$leg['sql']} LIMIT %d) AS few", [ ...$leg['params'], $this->broad ] ) );
                // phpcs:enable
                $this->note_failure();
                $this->narrow[ $key ] = (int) $matches < $this->broad;
            }
            if ( $this->narrow[ $key ] ) {
                return true;
            }
        }
        return false;
    }

    /**
     * Counting object by object: what each one of the selection has.
     *
     * @param int          $place  Comes back with each number, to tell the groups apart.
     * @param list<string> $lists
     * @param list<string> $ranges
     * @param string       $only   Which objects of the selection, if not all.
     * @return list<array{sql: string, params: list<mixed>}>
     */
    private static function by_object( string $table, int $place, array $lists, array $ranges, string $only ): array {
        $in    = static fn( array $names ): string => implode( ', ', array_fill( 0, count( $names ), '%s' ) );
        $and   = $only === '' ? '' : "AND {$only}";
        $parts = [];
        if ( $lists !== [] ) {
            $parts[] = [
                'sql'    => "SELECT {$place} AS place, once.facet_name AS facet, once.facet_value AS value, COUNT(*) AS cnt, MIN(once.object_id) AS one, NULL AS lo, NULL AS hi
                    FROM (SELECT DISTINCT idx.object_id, idx.facet_name, idx.facet_value
                        FROM filtered STRAIGHT_JOIN {$table} idx ON idx.object_id = filtered.object_id
                        WHERE idx.facet_name IN ({$in( $lists )}) {$and}) AS once
                    GROUP BY once.facet_name, once.facet_value",
                'params' => $lists,
            ];
        }
        if ( $ranges !== [] ) {
            $parts[] = [
                'sql'    => "SELECT {$place} AS place, idx.facet_name AS facet, NULL AS value, NULL AS cnt, NULL AS one, MIN(idx.facet_numeric) AS lo, MAX(idx.facet_numeric) AS hi
                    FROM filtered STRAIGHT_JOIN {$table} idx ON idx.object_id = filtered.object_id
                    WHERE idx.facet_name IN ({$in( $ranges )}) AND idx.facet_numeric IS NOT NULL {$and}
                    GROUP BY idx.facet_name",
                'params' => $ranges,
            ];
        }
        return $parts;
    }

    /**
     * Counting value by value: which objects of the selection have it. The ends
     * of a range are the first and the last of them in the order of the index.
     *
     * @param int                                      $place    As in by_object().
     * @param list<string>                             $lists
     * @param list<string>                             $ranges
     * @param bool                                     $selected Whether there is a selection.
     * @param string                                   $only     As in by_object().
     * @param array{sql: string, params: list<mixed>} $hidden   What to leave out, if there is no selection that has done it.
     * @return list<array{sql: string, params: list<mixed>}>
     */
    private static function by_value( string $table, int $place, array $lists, array $ranges, bool $selected, string $only, array $hidden ): array {
        $join  = $selected ? 'STRAIGHT_JOIN filtered ON filtered.object_id = idx.object_id' . ( $only === '' ? '' : " AND {$only}" ) : '';
        $and   = $hidden['sql'] === '' ? '' : "AND {$hidden['sql']}";
        $parts = [];
        foreach ( $lists as $name ) {
            $parts[] = [
                'sql'    => "SELECT {$place} AS place, idx.facet_name AS facet, idx.facet_value AS value, COUNT(DISTINCT idx.object_id) AS cnt, MIN(idx.object_id) AS one, NULL AS lo, NULL AS hi
                    FROM {$table} idx USE INDEX (facet_lookup) {$join}
                    WHERE idx.facet_name = %s {$and}
                    GROUP BY idx.facet_name, idx.facet_value",
                'params' => [ $name, ...$hidden['params'] ],
            ];
        }
        foreach ( $ranges as $name ) {
            $end     = static fn( string $order ): string => "(SELECT idx.facet_numeric
                    FROM {$table} idx USE INDEX (facet_numeric_range) {$join}
                    WHERE idx.facet_name = %s AND idx.facet_numeric IS NOT NULL {$and}
                    ORDER BY idx.facet_numeric {$order} LIMIT 1)";
            $parts[] = [
                'sql'    => "SELECT {$place} AS place, %s AS facet, NULL AS value, NULL AS cnt, NULL AS one, {$end( 'ASC' )} AS lo, {$end( 'DESC' )} AS hi",
                'params' => [ $name, $name, ...$hidden['params'], $name, ...$hidden['params'] ],
            ];
        }
        return $parts;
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
        // Shoppers in two countries can pay two prices for one product. The ends of
        // a price range are rounded the way the shop shows prices.
        $taxes    = array_filter( array_map( [ PriceTax::class, 'rates' ], $this->configured_facets_by_name() ) );
        $decimals = $taxes === [] ? null : wc_get_price_decimals();
        // JSON has no word for INF, and all states with one would share a key.
        // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.serialize_serialize -- only hashed, never read back.
        return sprintf( '%s:v%d:%s', $kind, $version, md5( serialize( [ $filter_state, $taxes, $decimals, ...$lists ] ) ) );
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
        wp_cache_set( $key, $value, self::CACHE_GROUP, self::seconds_to_keep( $ttl ) );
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
