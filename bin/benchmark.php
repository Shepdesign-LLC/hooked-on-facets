<?php
/**
 * Benchmark: how long the filters take on this store.
 *
 * What it measures:
 *   1. Setup snapshot (product count, index row count, configured facets)
 *   2. Optional: full reindex time (60 s gate)
 *   3. Four filters, from none to a value nearly every product has. For each:
 *      finding the products, the numbers next to the options, and both, which
 *      is the plugin's share of what a shopper waits for (50 ms gate at the
 *      95th percentile)
 *   4. The same on the pages after the first one, when slow numbers are remembered
 *   5. Queries per call (no-N+1 gate: they grow with the filters, never with the products)
 *   6. EXPLAIN ANALYZE of the slowest query
 *
 * Within one request the resolver remembers its answers. That is switched off
 * here and each call gets a resolver of its own, or all calls but the first
 * would measure memory.
 *
 * Assumes a warm MySQL buffer pool: a `--warmup N` phase populates it before
 * measurement. To benchmark a cold cache, restart MySQL between runs.
 *
 * Invoke via:
 *   wp eval "require '/path/to/benchmark.php'; hof_benchmark_run([...]);"
 *
 * @package HookedOnFacets
 */

declare(strict_types=1);

defined( 'ABSPATH' ) || exit;

if ( ! function_exists( 'hof_benchmark_run' ) ) :

/**
 * @param array{iterations?: int, warmup?: int, reindex?: bool, explain?: bool} $opts
 */
function hof_benchmark_run( array $opts = [] ): void {
    $iterations = max( 10, (int) ( $opts['iterations'] ?? 20 ) );
    $warmup     = max( 1,  (int) ( $opts['warmup'] ?? 2 ) );
    $do_reindex = (bool) ( $opts['reindex'] ?? false );
    $do_explain = (bool) ( $opts['explain'] ?? true );

    echo "HOF Benchmark\n";
    echo str_repeat( '=', 60 ) . "\n\n";

    if ( ! class_exists( \HookedOnFacets\Plugin::class ) ) {
        fwrite( STDERR, "Error: HOF plugin not loaded.\n" );
        return;
    }

    hof_benchmark_setup();

    if ( $do_reindex ) {
        hof_benchmark_reindex();
    }

    $cases = hof_benchmark_cases();
    if ( empty( $cases ) ) {
        echo "\n⚠ No facets configured or index is empty. Configure facets and run reindex first:\n";
        echo "    wp option update hof_facets '<json>' --format=json\n";
        echo "    wp eval '\\HookedOnFacets\\Plugin::instance()->make(\\HookedOnFacets\\Indexer::class)->reindex_all();'\n\n";
        return;
    }

    echo "\nFilters under test:\n";
    foreach ( $cases as $name => $filter ) {
        printf( "  %-14s %s\n", $name, wp_json_encode( (object) $filter ) );
    }

    $remember = false;
    $switch   = static function () use ( &$remember ): bool {
        return $remember;
    };
    add_filter( 'hof_resolver_cache_enabled', $switch, PHP_INT_MAX );

    hof_benchmark_time( 'The first page after a change to the index', $cases, $iterations, $warmup );
    hof_benchmark_query_count( $cases );
    if ( $do_explain ) {
        hof_benchmark_explain( $cases );
    }
    $remember = true;
    hof_benchmark_time( 'Pages after that', $cases, $iterations, $warmup, true );

    remove_filter( 'hof_resolver_cache_enabled', $switch, PHP_INT_MAX );
    echo "\n" . str_repeat( '=', 60 ) . "\n";
}

// ── Sections ────────────────────────────────────────────────────────────────

function hof_benchmark_setup(): void {
    global $wpdb;
    $index_table = $wpdb->prefix . \HookedOnFacets\Activator::TABLE;

    $products = (int) $wpdb->get_var(
        "SELECT COUNT(*) FROM {$wpdb->posts} WHERE post_type = 'product' AND post_status = 'publish'"
    );
    $index_rows = (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$index_table}" );
    $facets     = (array) get_option( \HookedOnFacets\Indexer::OPTION_FACETS, [] );

    echo "Setup:\n";
    printf( "  Products (publish):  %s\n", number_format( $products ) );
    printf( "  Index rows:          %s\n", number_format( $index_rows ) );
    printf( "  Configured facets:   %d  (%s)\n",
        count( $facets ),
        implode( ', ', array_map( static fn( $f ) => $f['name'] ?? '?', $facets ) )
    );
}

function hof_benchmark_reindex(): void {
    $indexer = \HookedOnFacets\Plugin::instance()->make( \HookedOnFacets\Indexer::class );

    echo "\nReindex (full):\n";
    $start = microtime( true );
    $count = $indexer->reindex_all();
    $elapsed = microtime( true ) - $start;

    printf( "  Total:    %.2fs\n", $elapsed );
    printf( "  Rate:     %s objects/sec\n", number_format( $count / max( $elapsed, 0.001 ) ) );
    printf( "  GATE:     ≤60s — %s\n", $elapsed <= 60.0 ? 'PASS' : 'FAIL' );
}

/**
 * Four filters that differ in how much of the store they leave: from none, over
 * one value, to one that nearly every product has.
 *
 * @return array<string, array<string, mixed>>
 */
function hof_benchmark_cases(): array {
    global $wpdb;
    $table = $wpdb->prefix . \HookedOnFacets\Activator::TABLE;
    $all   = hof_benchmark_build_filter();
    $lists = array_filter( $all, static fn( array $wanted ): bool => array_is_list( $wanted ) );
    if ( $lists === [] ) {
        return [];
    }

    $options = $wpdb->get_results( $wpdb->prepare(
        "SELECT facet_name, facet_value, COUNT(DISTINCT object_id) AS products FROM {$table}
         WHERE facet_name IN (" . implode( ', ', array_fill( 0, count( $lists ), '%s' ) ) . ')
         GROUP BY facet_name, facet_value ORDER BY products DESC',
        array_keys( $lists )
    ), ARRAY_A );
    $values  = array_count_values( array_column( $options, 'facet_name' ) );
    arsort( $values );
    $finest  = (string) array_key_first( $values );

    return [
        'no filter'      => [],
        'one value'      => [ $finest => [ $lists[ $finest ][0] ] ],
        'every filter'   => $all,
        'broadest value' => [ $options[0]['facet_name'] => [ $options[0]['facet_value'] ] ],
    ];
}

/**
 * Build a realistic filter from whatever's in the configured facets + index.
 *
 * @return array<string, mixed>
 */
function hof_benchmark_build_filter(): array {
    global $wpdb;
    $table = $wpdb->prefix . \HookedOnFacets\Activator::TABLE;

    $facets = (array) get_option( \HookedOnFacets\Indexer::OPTION_FACETS, [] );
    $filter = [];

    foreach ( $facets as $facet ) {
        $name    = $facet['name'] ?? null;
        $display = $facet['display'] ?? 'checkbox';
        if ( ! $name ) continue;

        if ( $display === 'range' ) {
            $bounds = $wpdb->get_row( $wpdb->prepare(
                "SELECT MIN(facet_numeric) AS lo, MAX(facet_numeric) AS hi FROM {$table} WHERE facet_name = %s",
                $name
            ), ARRAY_A );
            if ( $bounds && $bounds['lo'] !== null && $bounds['hi'] !== null ) {
                $lo = (float) $bounds['lo'];
                $hi = (float) $bounds['hi'];
                // Middle 80% — narrow enough to actually filter, wide enough to match.
                $filter[ $name ] = [
                    'min' => $lo + ( $hi - $lo ) * 0.1,
                    'max' => $lo + ( $hi - $lo ) * 0.9,
                ];
            }
            continue;
        }

        if ( $display === 'checkbox' ) {
            // Top 2 most-common values — realistic multi-select.
            $vals = $wpdb->get_col( $wpdb->prepare(
                "SELECT facet_value FROM {$table}
                 WHERE facet_name = %s
                 GROUP BY facet_value
                 ORDER BY COUNT(*) DESC
                 LIMIT 2",
                $name
            ) );
            if ( ! empty( $vals ) ) {
                $filter[ $name ] = $vals;
            }
            continue;
        }

        // Skip search facets — LIKE-pattern timing isn't comparable.
    }

    return $filter;
}

/**
 * Time every case, with a new resolver for each call.
 *
 * @param array<string, array<string, mixed>> $cases
 * @param bool                                $new_page Empty the object cache before each call, as at the start of a page.
 */
function hof_benchmark_time( string $title, array $cases, int $iterations, int $warmup, bool $new_page = false ): void {
    $resolver = static fn() => new \HookedOnFacets\Filter\Resolver();
    $numbers  = new ReflectionMethod( \HookedOnFacets\Filter\Resolver::class, 'resolve_counts' );
    $parts    = [
        'products' => static fn( array $filter ) => $resolver()->resolve_ids( $filter ),
        'numbers'  => static fn( array $filter ) => $numbers->invoke( $resolver(), $filter, [], [], null ),
        'both'     => static fn( array $filter ) => $resolver()->resolve( $filter ),
    ];

    echo "\n{$title} ({$iterations} calls each, median / 95th percentile in ms):\n";
    printf( "  %-14s %19s %19s %19s   %s\n", '', 'finding products', 'the numbers', 'both', 'GATE: both, p95 ≤ 50 ms' );
    foreach ( $cases as $name => $filter ) {
        for ( $i = 0; $i < $warmup; $i++ ) {
            $resolver()->resolve( $filter );
        }
        printf( '  %-14s', $name );
        $p95 = 0.0;
        foreach ( $parts as $work ) {
            $times = [];
            for ( $i = 0; $i < $iterations; $i++ ) {
                if ( $new_page ) {
                    wp_cache_flush_runtime();
                    get_option( \HookedOnFacets\Filter\Resolver::VERSION_OPTION );
                }
                $start   = hrtime( true );
                $work( $filter );
                $times[] = ( hrtime( true ) - $start ) / 1e6;
            }
            sort( $times );
            $p95 = $times[ (int) ceil( $iterations * 0.95 ) - 1 ];
            printf( ' %8.1f / %8.1f', $times[ intdiv( $iterations, 2 ) ], $p95 );
        }
        printf( "   %s\n", $p95 <= 50.0 ? 'PASS' : 'FAIL' );
    }
}

/**
 * One query finds the products. The numbers take one for all facets, and a
 * second one while a single filter is on, which counts its own options in the
 * whole store. At most one small one per filter sees how much it leaves.
 *
 * @param array<string, array<string, mixed>> $cases
 */
function hof_benchmark_query_count( array $cases ): void {
    global $wpdb;
    echo "\nQueries per call:\n";
    foreach ( $cases as $name => $filter ) {
        $before = $wpdb->num_queries;
        ( new \HookedOnFacets\Filter\Resolver() )->resolve( $filter );
        $asked = $wpdb->num_queries - $before;
        $most  = 2 + 2 * count( $filter );
        printf( "  %-14s %3d   GATE: no N+1, at most %d: %s\n", $name, $asked, $most, $asked <= $most ? 'PASS' : 'FAIL' );
    }
}

/**
 * EXPLAIN ANALYZE the slowest query of all cases, as the resolver sent it.
 *
 * Needs SAVEQUERIES on. We define it on the fly, which works for queries that
 * run after this point, and those are the ones we look at.
 *
 * @param array<string, array<string, mixed>> $cases
 */
function hof_benchmark_explain( array $cases ): void {
    global $wpdb;

    if ( ! defined( 'SAVEQUERIES' ) ) {
        define( 'SAVEQUERIES', true );
    }
    if ( ! SAVEQUERIES ) {
        echo "\nEXPLAIN: skipped. Set define('SAVEQUERIES', true) in wp-config.php to enable.\n";
        return;
    }

    $wpdb->queries = [];
    foreach ( $cases as $filter ) {
        ( new \HookedOnFacets\Filter\Resolver() )->resolve( $filter );
    }
    if ( empty( $wpdb->queries ) ) {
        echo "\nEXPLAIN: no query captured.\n";
        return;
    }

    // [0] is the SQL string, [1] is the time, [2] is the call stack.
    $took = array_column( $wpdb->queries, 1 );
    $sql  = $wpdb->queries[ array_search( max( $took ), $took, true ) ][0];

    printf( "\nEXPLAIN ANALYZE of the slowest query (%.0f ms):\n", max( $took ) * 1000 );
    $rows = $wpdb->get_results( 'EXPLAIN ANALYZE ' . $sql, ARRAY_N );
    if ( empty( $rows ) ) {
        echo "  (no output: MySQL older than 8.0.18, or MariaDB?)\n";
        return;
    }
    foreach ( $rows as $row ) {
        // EXPLAIN ANALYZE returns a single text column with embedded newlines.
        foreach ( explode( "\n", (string) ( $row[0] ?? '' ) ) as $line ) {
            echo '  ' . $line . "\n";
        }
    }
}

endif;
