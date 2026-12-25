<?php
/**
 * Activator — installs the HOF Turbo Indexer flat table on plugin activation.
 *
 * @package HookedOnFacets
 */

declare(strict_types=1);

namespace HookedOnFacets;

defined( 'ABSPATH' ) || exit;

/**
 * Handles one-time install work: schema creation, version stamping, capability
 * setup. Static-only by design — activation is a one-shot procedure, not state.
 */
final class Activator {

    /** Unprefixed table name. Real name is {$wpdb->prefix}hof_index. */
    public const TABLE = 'hof_index';

    /** Bump when the schema changes; triggers re-run of dbDelta on upgrade. */
    public const DB_VERSION = '1.3.0';

    /** Option key storing the installed schema version. */
    public const DB_VERSION_OPTION = 'hof_db_version';

    private function __construct() {}

    /**
     * Fired by register_activation_hook. The hook passes $network_wide = true
     * when the plugin is network-activated on multisite.
     *
     * The flat index table and facet options are per-blog (every read/write
     * goes through $wpdb->prefix / get_option, which switch_to_blog re-points),
     * so multisite support is purely a lifecycle concern: install on each
     * existing site now, and on each new site as it's created (see
     * install_new_site). A per-site activation just installs the current blog.
     */
    public static function activate( bool $network_wide = false ): void {
        if ( $network_wide && is_multisite() ) {
            self::install_network();
            return;
        }
        self::install_for_current_site();
    }

    /**
     * Install the schema + stamp the version on the current blog.
     */
    public static function install_for_current_site(): void {
        self::install_index_table();
        update_option( self::DB_VERSION_OPTION, self::DB_VERSION, true );

        // Rewrite rules (if pretty URLs are enabled) need a flush after
        // (re)activation; RewriteManager consumes this on the next admin_init.
        update_option( \HookedOnFacets\Routing\PrettyUrls::FLUSH_FLAG, 1, false );
    }

    /**
     * Network activation — install on every existing site. Sites created later
     * are covered by install_new_site() on the wp_initialize_site action.
     */
    public static function install_network(): void {
        if ( ! is_multisite() ) {
            self::install_for_current_site();
            return;
        }
        foreach ( get_sites( [ 'number' => 0, 'fields' => 'ids' ] ) as $site_id ) {
            switch_to_blog( (int) $site_id );
            self::install_for_current_site();
            restore_current_blog();
        }
    }

    /**
     * Install on a newly created network site, but only when HOF is
     * network-active — a per-site activation shouldn't seed tables on sites
     * that aren't running the plugin. Hooked to wp_initialize_site.
     */
    public static function install_new_site( \WP_Site $new_site ): void {
        if ( ! is_multisite() ) {
            return;
        }
        if ( ! function_exists( 'is_plugin_active_for_network' ) ) {
            require_once ABSPATH . 'wp-admin/includes/plugin.php';
        }
        if ( ! is_plugin_active_for_network( HOF_PLUGIN_BASENAME ) ) {
            return;
        }
        switch_to_blog( (int) $new_site->blog_id );
        self::install_for_current_site();
        restore_current_blog();
    }

    /**
     * The index goes with its site. WordPress drops only its own tables, plus
     * the ones it is told about.
     *
     * @param string[] $tables
     * @return string[]
     */
    public static function drop_with_site( array $tables, int $site_id ): array {
        global $wpdb;
        $tables[] = $wpdb->get_blog_prefix( $site_id ) . self::TABLE;
        return $tables;
    }

    /**
     * Tell the owner when the database can't combine filters. WordPress runs on
     * databases older than INTERSECT, and there two filters together quietly find
     * nothing. Before MySQL 8.0 and MariaDB 10.2 there is no WITH either, which
     * the numbers need, and then no filter has any options.
     */
    public static function database_notice(): void {
        $screen = get_current_screen();
        if (
            ! in_array( $screen->id ?? '', [ 'plugins', 'toplevel_page_hooked-on-facets' ], true )
            || ! current_user_can( 'activate_plugins' )
            || self::database_can_combine_filters()
        ) {
            return;
        }
        global $wpdb;
        printf(
            '<div class="notice notice-error"><p>%s</p></div>',
            esc_html( sprintf(
                /* translators: %s: database version */
                __( 'Hooked on Facets needs MySQL 8.0.31 or MariaDB 10.3, or newer, and your site runs %s. There, filters can be without options, and two together show no products. Ask your host to update the database.', 'hooked-on-facets' ),
                $wpdb->db_server_info()
            ) )
        );
    }

    /** Asks the database itself: version strings of forks and hosted services mislead. */
    private static function database_can_combine_filters(): bool {
        global $wpdb;
        $quiet = $wpdb->suppress_errors();
        $works = $wpdb->get_var( 'SELECT 1 INTERSECT SELECT 1' ) !== null;
        $wpdb->suppress_errors( $quiet );
        return $works;
    }

    /**
     * Bring the table up to date after an update that didn't activate the plugin
     * again, which is nearly every one.
     *
     * Adding an index to a large table takes a while, and shoppers keep coming.
     * One request does it, and the others go on without: no query asks for the new
     * index by name. Only where there is no table yet do they wait for it.
     */
    public static function upgrade(): void {
        $installed = (string) get_option( self::DB_VERSION_OPTION, '' );
        if ( $installed === self::DB_VERSION ) {
            return;
        }

        global $wpdb;
        // Other sites may use the same database server, and a name may have 64 characters.
        $name    = $wpdb->prepare( 'MD5( CONCAT( DATABASE(), %s ) )', "{$wpdb->prefix}hof_index upgrade" );
        $seconds = $installed === '' ? 10 : 0;
        $quiet   = $wpdb->suppress_errors();
        $locked  = $wpdb->get_var( "SELECT GET_LOCK( {$name}, {$seconds} )" ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- prepared above.
        $wpdb->suppress_errors( $quiet );
        if ( $locked === '0' ) {
            return;
        }

        // Without an answer the database knows no such locks, and it goes ahead.
        self::install_index_table();
        update_option( self::DB_VERSION_OPTION, self::DB_VERSION, true );
        if ( $locked === '1' ) {
            $wpdb->get_var( "SELECT RELEASE_LOCK( {$name} )" ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- prepared above.
        }
    }

    /**
     * Create (or migrate) the flat index table via dbDelta.
     */
    public static function install_index_table(): void {
        global $wpdb;

        $sql = self::index_table_schema( $wpdb->prefix . self::TABLE, $wpdb->get_charset_collate() );

        require_once ABSPATH . 'wp-admin/includes/upgrade.php';
        dbDelta( $sql );
        self::drop_replaced_index( $wpdb->prefix . self::TABLE );
    }

    /**
     * Up to 1.2.0 the table had an index object_facet. object_values begins with
     * the same columns, and dbDelta() only ever adds, so two would be kept up to
     * date on every save for the use of one.
     */
    private static function drop_replaced_index( string $table ): void {
        global $wpdb;
        $has = static fn( string $index ): bool => $wpdb->get_var( $wpdb->prepare( 'SHOW INDEX FROM %i WHERE Key_name = %s', $table, $index ) ) !== null;
        if ( $has( 'object_facet' ) && $has( 'object_values' ) ) {
            $wpdb->query( $wpdb->prepare( 'ALTER TABLE %i DROP INDEX object_facet', $table ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.SchemaChange -- the plugin's own table.
        }
    }

    /**
     * The dbDelta() schema for the flat index table.
     *
     * Must stay free of SQL comments: dbDelta() parses this string line by
     * line, and a `-- comment` line is read as a column named `--`. That
     * works by accident on a fresh CREATE (MySQL tolerates the comment) but
     * on reactivation, when the table already exists, dbDelta diffs columns
     * and emits a malformed `ALTER TABLE ... ADD COLUMN -- ...` statement.
     * ActivatorSchemaTest enforces this. Schema rationale lives here instead:
     *
     * Shape: intentionally a narrow EAV — one row per (object, facet, value).
     * This is the layout that wins on multi-facet intersect filtering at
     * scale — the composite index on (facet_name, facet_value) is the hot
     * path for "give me every object_id matching facet X = Y", and the
     * per-object index handles the reverse lookup needed for active-state
     * highlighting.
     *
     * Why VARCHAR(191) on indexed string columns:
     *   utf8mb4 indexed columns are capped at 191 chars under InnoDB's
     *   default 767-byte index prefix on older row formats. 191 is the safe
     *   universal ceiling and is more than enough for slugs, term names,
     *   and meta values that should be facetable.
     *
     * Why a separate facet_numeric DECIMAL(20,6):
     *   Range filters (price, rating, weight) and the 2D Slider Matrix need
     *   to scan numerics without parsing strings. NULL for non-numeric
     *   facets keeps row size sane.
     *
     * Why lab_l / lab_a / lab_b:
     *   Visual DNA v2 — per-product dominant-color LAB triplet. Populated
     *   only on the synthetic '_visual_dna_lab' row written by the indexer's
     *   color extractor. NULL on every other row.
     *
     * Why object_id is appended to facet_lookup / facet_numeric_range:
     *   Leg scans on the resolver hot path become index-only — no row lookup
     *   to fetch object_id from the heap.
     *
     * Why object_values has all that a count reads:
     *   The numbers next to the options go through the objects of a selection.
     *   Without the value in the index, each step is a jump into the table, and
     *   a broad filter on a large store makes hundreds of thousands of them.
     *
     * Why visual_dna_lookup leads with facet_name:
     *   Narrows to the single synthetic facet_name so the resolver only
     *   scans rows that actually carry LAB data.
     */
    public static function index_table_schema( string $table, string $charset ): string {
        return "CREATE TABLE {$table} (
            id              BIGINT UNSIGNED  NOT NULL AUTO_INCREMENT,
            object_id       BIGINT UNSIGNED  NOT NULL,
            object_type     VARCHAR(32)      NOT NULL DEFAULT 'post',
            facet_name      VARCHAR(64)      NOT NULL,
            facet_source    VARCHAR(64)      NOT NULL DEFAULT '',
            facet_value     VARCHAR(191)     NOT NULL DEFAULT '',
            facet_display   VARCHAR(191)     NOT NULL DEFAULT '',
            facet_numeric   DECIMAL(20,6)             DEFAULT NULL,
            lab_l           DECIMAL(8,4)              DEFAULT NULL,
            lab_a           DECIMAL(8,4)              DEFAULT NULL,
            lab_b           DECIMAL(8,4)              DEFAULT NULL,
            term_id         BIGINT UNSIGNED           DEFAULT NULL,
            parent_id       BIGINT UNSIGNED           DEFAULT NULL,
            depth           TINYINT UNSIGNED NOT NULL DEFAULT 0,
            created_at      DATETIME         NOT NULL DEFAULT CURRENT_TIMESTAMP,
            PRIMARY KEY  (id),
            KEY facet_lookup        (facet_name, facet_value, object_id),
            KEY facet_numeric_range (facet_name, facet_numeric, object_id),
            KEY object_values       (object_id, facet_name, facet_value, facet_numeric),
            KEY object_type         (object_type, object_id),
            KEY term_lookup         (term_id),
            KEY visual_dna_lookup   (facet_name, lab_l)
        ) {$charset};";
    }
}
