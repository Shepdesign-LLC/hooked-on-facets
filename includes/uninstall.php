<?php
/**
 * Uninstall — runs when the user clicks "Delete" on the plugin.
 *
 * Conservative by default: leaves the index table and configured facets in
 * place so reinstall picks up where the user left off.
 *
 * To opt into full cleanup, either:
 *   1. Set `define( 'HOF_DELETE_DATA', true );` in wp-config.php, or
 *   2. Set the option `hof_uninstall_remove_data` to a truthy value.
 *
 * When opted in, drops (per site on multisite):
 *   - the wp_hof_index table
 *   - every option the plugin stores (HOF_UNINSTALL_OPTIONS)
 *   - swatch colors and images on terms
 *   - the `hof_facet_counts` and `hof_numbers_*` transients
 *   - any scheduled `hof_background_reindex` events (Action Scheduler + wp_cron)
 *
 * Multisite: every site's data is per-blog, so cleanup runs once per site
 * (switch_to_blog), and the opt-in gate is checked per site — a site that
 * never set hof_uninstall_remove_data keeps its data even if a sibling opted
 * in. The HOF_DELETE_DATA constant, if set, opts in network-wide.
 *
 * How it runs: hof_uninstall() is registered as the plugin's uninstall hook on
 * activation, and on update for sites that activated a version before 1.4.
 * There is deliberately no root uninstall.php, which WordPress would run
 * instead of it.
 *
 * Uses only WP core APIs and raw $wpdb. Hook / option names are literals on
 * purpose; keep them in sync with HookedOnFacets\Indexer.
 *
 * @package HookedOnFacets
 */

declare(strict_types=1);

defined( 'ABSPATH' ) || exit;

/**
 * Every option the plugin writes. UninstallTest compares it with the code.
 */
const HOF_UNINSTALL_OPTIONS = [
    'hof_background_reindex_state',
    'hof_db_version',
    'hof_facets',
    'hof_flush_rewrites',
    'hof_index_built_for',
    'hof_index_outdated',
    'hof_index_swept',
    'hof_index_types',
    'hof_index_version',
    'hof_indexed_post_types',
    'hof_pretty_urls',
    'hof_seo',
    'hof_telemetry',
    'hof_tokens',
    'hof_uninstall_remove_data',
];

/**
 * Whether the current site has opted into full data removal.
 */
function hof_uninstall_should_remove(): bool {
    return ( defined( 'HOF_DELETE_DATA' ) && HOF_DELETE_DATA )
        || (bool) get_option( 'hof_uninstall_remove_data', false );
}

/**
 * Remove all HOF data for the current blog, if it opted in.
 */
function hof_uninstall_cleanup_current_site(): void {
    if ( ! hof_uninstall_should_remove() ) {
        return;
    }

    global $wpdb;

    // Drop the flat index table.
    $table = $wpdb->prefix . 'hof_index';
    $wpdb->query( $wpdb->prepare( 'DROP TABLE IF EXISTS %i', $table ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.DirectDatabaseQuery.SchemaChange -- uninstall removes the plugin's own table.

    // Remove plugin options.
    foreach ( HOF_UNINSTALL_OPTIONS as $option ) {
        delete_option( $option );
    }
    delete_metadata( 'term', 0, '_hof_swatch_color', '', true );
    delete_metadata( 'term', 0, '_hof_swatch_image', '', true );

    // Drop any short-lived caches we own.
    delete_transient( 'hof_facet_counts' );
    $wpdb->query( $wpdb->prepare( // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- there are hundreds.
        'DELETE FROM %i WHERE option_name LIKE %s OR option_name LIKE %s',
        $wpdb->options,
        $wpdb->esc_like( '_transient_hof_numbers_' ) . '%',
        $wpdb->esc_like( '_transient_timeout_hof_numbers_' ) . '%'
    ) );
    if ( wp_using_ext_object_cache() ) {
        for ( $hof_place = 0; $hof_place < 256; $hof_place++ ) {
            delete_transient( "hof_numbers_{$hof_place}" );
            delete_transient( "hof_numbers_all_{$hof_place}" );
            delete_transient( "hof_numbers_typed_{$hof_place}" );
        }
    }

    // Clear any pending background-reindex chunks under both schedulers. They
    // carry a job id, so they are found by hook alone.
    if ( function_exists( 'as_unschedule_all_actions' ) ) {
        as_unschedule_all_actions( 'hof_background_reindex' );
    }
    wp_unschedule_hook( 'hof_background_reindex' );
}

/**
 * Uninstall entry point: clean up every site that opted in.
 */
function hof_uninstall(): void {
    if ( is_multisite() ) {
        foreach ( get_sites( [ 'number' => 0, 'fields' => 'ids' ] ) as $hof_site_id ) {
            switch_to_blog( (int) $hof_site_id );
            hof_uninstall_cleanup_current_site();
            restore_current_blog();
        }
    } else {
        hof_uninstall_cleanup_current_site();
    }
}
