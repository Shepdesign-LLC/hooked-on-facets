<?php
/**
 * WP-CLI commands.
 *
 *   wp hof reindex                        full reindex with progress bar
 *   wp hof reindex --post=<id>            single object
 *   wp hof status                         index stats: rows, objects, by-facet breakdown
 *   wp hof facets                         list configured facets
 *
 * Every public method here is a subcommand, so nothing else may be public.
 * CommandRegistrar does the registering.
 *
 * @package HookedOnFacets\Cli
 */

declare(strict_types=1);

namespace HookedOnFacets\Cli;

use HookedOnFacets\Indexer;
use HookedOnFacets\Plugin;

defined( 'ABSPATH' ) || exit;

/**
 * Rebuild and inspect the Hooked on Facets index.
 */
final class Commands {

    /**
     * Rebuild the HOF index.
     *
     * ## OPTIONS
     *
     * [--post=<id>]
     * : Reindex a single object_id instead of the full catalog.
     *
     * [--object-type=<type>]
     * : Object type for single-post mode (default 'post').
     *
     * ## EXAMPLES
     *
     *     wp hof reindex
     *     wp hof reindex --post=42
     *
     * @when after_wp_load
     *
     * @param array<int, string>     $args
     * @param array<string, string>  $assoc_args
     */
    public function reindex( array $args, array $assoc_args ): void {
        $indexer = Plugin::instance()->make( Indexer::class );

        if ( isset( $assoc_args['post'] ) ) {
            $post_id     = (int) $assoc_args['post'];
            $object_type = $assoc_args['object-type'] ?? 'post';
            if ( $post_id <= 0 ) {
                \WP_CLI::error( 'Invalid --post value.' );
            }
            if ( $object_type === 'post' && ! get_post( $post_id ) ) {
                \WP_CLI::error( "There is no post {$post_id}." );
            }
            $indexer->reindex_object( $post_id, $object_type );
            global $wpdb;
            $rows = (int) $wpdb->get_var( $wpdb->prepare( 'SELECT COUNT(*) FROM %i WHERE object_id = %d', $wpdb->prefix . \HookedOnFacets\Activator::TABLE, $post_id ) );
            if ( $rows === 0 ) {
                \WP_CLI::warning( "{$object_type} {$post_id} is not in the index: it is unpublished, hidden, of a type that isn't indexed, or has no value for any facet." );
                return;
            }
            \WP_CLI::success( "Reindexed {$object_type} {$post_id}: {$rows} rows." );
            return;
        }

        \WP_CLI::log( 'Rebuilding the full index…' );
        $started = microtime( true );

        // Progress bar — Indexer::bulk_reindex_all accepts a progress
        // callback so we can route per-batch updates to wp-cli.
        $progress = null;
        $started_progress = false;
        $cb = function ( int $done, int $total ) use ( &$progress, &$started_progress ) {
            if ( ! $started_progress ) {
                $progress = \WP_CLI\Utils\make_progress_bar( 'Indexing', $total );
                $started_progress = true;
            }
            // make_progress_bar uses tick(); recompute deltas from cumulative.
            static $last_done = 0;
            $delta = max( 0, $done - $last_done );
            for ( $i = 0; $i < $delta; $i++ ) $progress->tick();
            $last_done = $done;
        };

        try {
            $count = $indexer->bulk_reindex_all( $cb );
        } catch ( \RuntimeException ) {
            \WP_CLI::error( $indexer->background_state()['error'] );
        }
        if ( $progress ) $progress->finish();
        $elapsed = round( microtime( true ) - $started, 2 );

        $problem = (string) ( $indexer->background_state()['error'] ?? '' );
        if ( $problem !== '' ) {
            \WP_CLI::warning( $problem );
        }
        \WP_CLI::success( sprintf( 'Reindexed %d objects in %ss.', $count, $elapsed ) );
    }

    /**
     * Print index stats.
     *
     * ## OPTIONS
     *
     * [--format=<format>]
     * : table | json (default: table).
     *
     * @when after_wp_load
     *
     * @param array<int, string>    $args
     * @param array<string, string> $assoc_args
     */
    public function status( array $args, array $assoc_args ): void {
        global $wpdb;
        $table   = $wpdb->prefix . \HookedOnFacets\Activator::TABLE;
        $rows    = (int) $wpdb->get_var( $wpdb->prepare( 'SELECT COUNT(*) FROM %i', $table ) );
        $objects = (int) $wpdb->get_var( $wpdb->prepare( 'SELECT COUNT(DISTINCT object_id) FROM %i', $table ) );

        $by_facet = $wpdb->get_results(
            $wpdb->prepare(
                'SELECT facet_name AS name, COUNT(*) AS rows_n, COUNT(DISTINCT object_id) AS objects_n
                 FROM %i
                 GROUP BY facet_name
                 ORDER BY facet_name',
                $table
            ),
            ARRAY_A
        ) ?: [];
        $indexer = Plugin::instance()->make( Indexer::class );
        $problem = $indexer->background_state()['error'];
        // As the admin says: what the last rebuild didn't finish is still to do.
        $due     = $indexer->is_stale() || $problem !== '';

        $format = (string) ( $assoc_args['format'] ?? 'table' );
        if ( $format === 'json' ) {
            \WP_CLI::log( wp_json_encode( [
                'rows'     => $rows,
                'objects'  => $objects,
                'by_facet' => $by_facet,
                'stale'    => $due,
                'error'    => $problem,
            ], JSON_PRETTY_PRINT ) );
            return;
        }

        \WP_CLI::log( sprintf( 'Index rows:    %s',  number_format_i18n( $rows ) ) );
        \WP_CLI::log( sprintf( 'Distinct IDs:  %s',  number_format_i18n( $objects ) ) );
        \WP_CLI::log( sprintf( 'Rebuild due:   %s',  $due ? 'yes, run wp hof reindex' : 'no' ) );
        if ( $problem !== '' ) {
            \WP_CLI::warning( $problem );
        }
        \WP_CLI::log( '' );
        \WP_CLI\Utils\format_items( 'table', $by_facet, [ 'name', 'rows_n', 'objects_n' ] );
    }

    /**
     * List configured facets.
     *
     * ## OPTIONS
     *
     * [--format=<format>]
     * : table | json (default: table).
     *
     * @when after_wp_load
     *
     * @param array<int, string>    $args
     * @param array<string, string> $assoc_args
     */
    public function facets( array $args, array $assoc_args ): void {
        $facets = (array) get_option( Indexer::OPTION_FACETS, [] );
        $rows   = [];
        foreach ( $facets as $f ) {
            if ( ! is_array( $f ) ) continue;
            $rows[] = [
                'name'    => (string) ( $f['name']    ?? '' ),
                'label'   => (string) ( $f['label']   ?? '' ),
                'kind'    => (string) ( $f['kind']    ?? '' ),
                'source'  => (string) ( $f['source']  ?? '' ),
                'display' => (string) ( $f['display'] ?? '' ),
            ];
        }

        $format = (string) ( $assoc_args['format'] ?? 'table' );
        \WP_CLI\Utils\format_items( $format, $rows, [ 'name', 'label', 'kind', 'source', 'display' ] );
    }
}
