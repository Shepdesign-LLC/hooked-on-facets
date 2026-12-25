<?php
/**
 * WordPress as the indexer sees it, over real rows: options in an array,
 * everything else in SqliteWpdb, and a scheduler that only remembers what it
 * was handed.
 *
 * @package HookedOnFacets\Tests
 */

declare(strict_types=1);

namespace HookedOnFacets\Tests\Support;

use Brain\Monkey\Functions;

trait IndexDatabase {

    /** @var array<string, mixed> */
    private array $options = [];

    /** @var list<string> Job ids handed to the scheduler. */
    private array $scheduled = [];

    /** Seconds one background run may take; 0 means one chunk per run. */
    private float $run_seconds = 0.0;

    private SqliteWpdb $db;

    /** Whether the site has a persistent object cache. */
    private bool $persistent = false;

    /** @var array<string, int> For how many seconds each transient, and each entry of the object cache, is kept. */
    private array $kept_for = [];

    /** @var string[] Every write of a transient, by its name. */
    private array $transients_written = [];

    /** @var array<string, mixed> The object cache, which lasts as long as one page does. */
    private array $page_cache = [];

    /** Call after Monkey\setUp(). */
    private function boot_index_database(): void {
        $this->db = $GLOBALS['wpdb'] = new SqliteWpdb();
        Functions\stubTranslationFunctions();

        Functions\when( 'get_option' )->alias( fn( $name, $default = false ) => $this->options[ $name ] ?? $default );
        Functions\when( 'update_option' )->alias( function ( $name, $value ) {
            $this->options[ $name ] = $value;
            $this->db->option( $name, $value );
            return true;
        } );
        Functions\when( 'get_transient' )->alias( fn( $name ) => $this->options[ "_transient_$name" ] ?? false );
        Functions\when( 'set_transient' )->alias( function ( $name, $value, $seconds = 0 ) {
            $this->options[ "_transient_$name" ] = $value;
            $this->kept_for[ $name ]      = $seconds;
            $this->transients_written[] = $name;
            return true;
        } );
        Functions\when( 'apply_filters' )->alias( fn( $hook, $value ) => $hook === 'hof_reindex_run_seconds' ? $this->run_seconds : $value );
        Functions\when( 'wp_json_encode' )->alias( static fn( $data ) => json_encode( $data ) );
        Functions\when( 'number_format_i18n' )->alias( static fn( $n ) => (string) $n );
        Functions\when( 'wp_cache_get' )->alias( fn( $key, $group = '' ) => $this->page_cache[ "$group:$key" ] ?? false );
        Functions\when( 'wp_using_ext_object_cache' )->alias( fn() => $this->persistent );
        Functions\when( 'wp_cache_set' )->alias( function ( $key, $value, $group = '', $seconds = 0 ) {
            $this->page_cache[ "$group:$key" ] = $value;
            $this->kept_for[ "$group:$key" ]   = $seconds;
            return true;
        } );
        // An option is read again after this, so what another request has stored shows.
        Functions\when( 'wp_cache_delete' )->alias( function ( $name, $group = '' ) {
            if ( $group !== 'options' ) {
                return true;
            }
            $stored                 = $this->db->get_var( "SELECT option_value FROM wp_options WHERE option_name = '$name'" );
            $this->options[ $name ] = $stored === null ? $this->options[ $name ] ?? null : unserialize( $stored );
            return true;
        } );
        $serialized = static fn( $v ): bool => is_string( $v ) && preg_match( '/^[aOsibd]:/', $v ) === 1;
        Functions\when( 'is_serialized' )->alias( $serialized );
        Functions\when( 'maybe_unserialize' )->alias( static fn( $v ) => $serialized( $v ) ? unserialize( $v ) : $v );
        Functions\when( 'is_wp_error' )->justReturn( false );

        Functions\when( 'wp_unschedule_hook' )->alias( function () {
            $this->scheduled = [];
            return 0;
        } );
        Functions\when( 'wp_schedule_single_event' )->alias( function ( $time, $hook, $args ) {
            $this->scheduled[] = $args[0];
            return true;
        } );
        $jobs = 0;
        Functions\when( 'wp_generate_uuid4' )->alias( static function () use ( &$jobs ) {
            return 'job-' . ++$jobs;
        } );

        Functions\when( 'get_post_status' )->alias( fn( $id ) => $this->db->get_var( "SELECT post_status FROM wp_posts WHERE ID = $id" ) ?? false );
        Functions\when( 'get_post_type' )->alias( fn( $id ) => $this->db->get_var( "SELECT post_type FROM wp_posts WHERE ID = $id" ) ?? false );
        Functions\when( 'get_post' )->alias( function ( $id ) {
            $row = $this->db->get_results( "SELECT * FROM wp_posts WHERE ID = $id" )[0] ?? null;
            return $row ? new \WP_Post( $row ) : null;
        } );
        Functions\when( 'get_post_meta' )->alias( fn( $id, $key ) => array_map(
            'maybe_unserialize',
            $this->db->get_col( "SELECT meta_value FROM wp_postmeta WHERE post_id = $id AND meta_key = '$key'" )
        ) );
        Functions\when( 'get_term' )->alias( fn( $id ) => $this->terms( "t.term_id = $id" )[0] ?? null );
        Functions\when( 'is_taxonomy_viewable' )->alias( static fn( $taxonomy ) => in_array( $taxonomy, [ 'product_cat', 'product_brand' ], true ) );
        Functions\when( 'get_taxonomy' )->justReturn( (object) [ 'object_type' => [ 'product' ] ] );
        Functions\when( 'get_the_terms' )->alias( fn( $id, $taxonomy ) => $this->terms(
            "tt.taxonomy = '$taxonomy' AND tt.term_taxonomy_id IN ( SELECT term_taxonomy_id FROM wp_term_relationships WHERE object_id = $id )"
        ) );
        Functions\when( 'get_ancestors' )->alias( function ( $id ) {
            $out = [];
            while ( ( $id = (int) $this->db->get_var( "SELECT parent FROM wp_term_taxonomy WHERE term_id = $id" ) ) > 0 ) {
                $out[] = $id;
            }
            return $out;
        } );
    }

    /** @return \WP_Term[] */
    private function terms( string $where ): array {
        return array_map(
            static fn( array $row ) => new \WP_Term( $row ),
            $this->db->get_results( "SELECT t.term_id, t.slug, t.name, tt.parent FROM wp_terms t JOIN wp_term_taxonomy tt ON tt.term_id = t.term_id WHERE $where" )
        );
    }
}
