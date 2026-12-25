<?php
/**
 * Indexer — populates wp_hof_index from posts, terms, and post meta.
 *
 * Two entry points:
 *   - reindex_all()    — full rebuild (admin button, wp-cli)
 *   - reindex_object() — single object (incremental, called from WP hooks)
 *
 * Facets to index come from the `hof_facets` option, which the admin SPA
 * writes. Until that option is populated the indexer is a no-op — safe to
 * have hooks active before the UI ships.
 *
 * @package HookedOnFacets
 */

declare(strict_types=1);

namespace HookedOnFacets;

use HookedOnFacets\Contracts\Bootable;
use HookedOnFacets\Index\Transaction;

defined( 'ABSPATH' ) || exit;

final class Indexer implements Bootable, \HookedOnFacets\Contracts\IndexJobs {

    /** Option key holding the array of facet definitions. */
    public const OPTION_FACETS = 'hof_facets';

    /** The longest slug a facet can have: the index has room for no more. */
    public const MAX_SLUG = 64;

    /** Posts per batch in the bulk rebuild path. */
    private const BULK_BATCH_SIZE = 5000;

    /** Rows per bulk INSERT. Bump down if hitting max_allowed_packet. */
    private const INSERT_CHUNK = 500;

    /** object_type of the rows that make a save wait for its batch. Nobody else ever sees one. */
    private const HOLD = 'hold';

    /**
     * Post fields the `field` facet kind is allowed to read.
     *
     * Direct SQL means we can't trust user-supplied column names — this
     * allowlist is the safety boundary against injection via the facet
     * source config.
     */
    private const ALLOWED_POST_FIELDS = [
        'post_title', 'post_name', 'post_author', 'post_status',
        'post_type', 'post_date', 'post_modified', 'post_parent',
        'menu_order', 'comment_count',
    ];

    /** Per-chunk size for background reindex jobs. */
    public const BACKGROUND_CHUNK = 200;

    /** Seconds without progress after which a background job counts as stopped. */
    private const JOB_TIMEOUT = 600;

    /** Seconds without progress after which an open admin screen does the work. */
    private const NUDGE_AFTER = 10;

    /** Seconds one background run keeps going, and one batch keeps reading pictures. */
    private const RUN_SECONDS = 10.0;

    /** Characters the value and display columns hold: VARCHAR(191). */
    private const TEXT_LIMIT = 191;

    /** Objects a changed term or label updates on the spot; past this its facets ask for a reindex. */
    public const ON_THE_SPOT = 200;

    /**
     * Hook the chunked reindex runs under. Fired by Action Scheduler when
     * available, else by wp_cron — both dispatch via this WP action, so the
     * same run_background_chunk() callback serves either scheduler.
     */
    public const BACKGROUND_HOOK = 'hof_background_reindex';

    /** Action Scheduler group — keeps HOF jobs filterable in Tools → Scheduled Actions. */
    public const AS_GROUP = 'hooked-on-facets';

    /** wp_options key tracking background-reindex progress for /reindex/status. */
    public const BACKGROUND_STATE_OPTION = 'hof_background_reindex_state';

    /**
     * wp_options key: a fingerprint of each facet the index was built for, by
     * name. A facet that has changed since loses its own as soon as the index
     * moves on; absent on an index that was last built before fingerprints
     * existed.
     */
    public const BUILT_FOR_OPTION = 'hof_index_built_for';

    /**
     * wp_options key: how often the index couldn't follow a change, by what a
     * facet reads ("taxonomy:product_cat") when it was too big to do on the
     * spot, and as "*" when the database failed a save. It is part of the
     * fingerprint, so a rebuild that was already running can't vouch for a
     * facet it read before the change, and the next one can.
     */
    public const OUTDATED_OPTION = 'hof_index_outdated';

    /**
     * wp_options key: the post types that have values for a field whose facet
     * doesn't name one itself, by facet. Every page with a list asks for them,
     * so they are noted when the index changes and no shopper waits for them.
     */
    public const TYPES_OPTION = 'hof_index_types';

    /** Not a facet: the rows with the colors of an object's picture, for Visual DNA. */
    private const COLORS = '_visual_dna_lab';

    /** build_states(): the index holds what this facet reads. */
    public const BUILD_CURRENT = 'current';

    /** build_states(): the facet changed, or is new, since the last rebuild. */
    public const BUILD_STALE = 'stale';

    /** build_states(): the index predates fingerprints, so nobody can say. */
    public const BUILD_UNKNOWN = 'unknown';

    /** What the IDs in a relationship field can point at. */
    public const RESOLVE_KINDS = [ 'post', 'user', 'term' ];

    /** Posts whose title may be a label: published ones, and files, which inherit their status. */
    public const LABEL_STATUSES = [ 'publish', 'inherit' ];

    /** Between WordPress announcing that it deletes a term and saying it is done. */
    private bool $deleting_term = false;

    /** @var array<int, true> Objects this request has waited for in vain. */
    private array $waited_for = [];

    public function register_hooks(): void {
        add_action( 'save_post',        [ $this, 'on_post_save' ], 20, 3 );
        add_action( 'deleted_post',     [ $this, 'on_post_delete' ], 10, 1 );
        add_action( 'set_object_terms', [ $this, 'on_object_terms_changed' ], 10, 6 );
        add_action( 'deleted_term_relationships', [ $this, 'on_object_terms_removed' ], 10, 3 );

        add_action( 'edited_term',     [ $this, 'on_term_edited' ], 10, 3 );
        add_action( 'pre_delete_term', [ $this, 'on_term_deleting' ], 10, 0 );
        add_action( 'delete_term',     [ $this, 'on_term_deleted' ], 10, 5 );

        // WooCommerce writes price and stock after save_post has fired, and an
        // order changes stock without saving the post at all.
        add_action( 'woocommerce_new_product',    [ $this, 'on_product_save' ], 20, 1 );
        add_action( 'woocommerce_update_product', [ $this, 'on_product_save' ], 20, 1 );

        // A planned sale writes the new price after the product was saved, at
        // the minute it starts or ends, or a day later if that was missed.
        add_action( 'wc_product_start_scheduled_sale',  [ $this, 'on_product_save' ], 20, 1 );
        add_action( 'wc_product_end_scheduled_sale',    [ $this, 'on_product_save' ], 20, 1 );
        add_action( 'wc_after_products_starting_sales', [ $this, 'on_sales_changed' ], 10, 1 );
        add_action( 'wc_after_products_ending_sales',   [ $this, 'on_sales_changed' ], 10, 1 );

        // The REST API sets the picture after save_post has fired, imports set
        // it without a save, and the media library takes a deleted one off.
        add_action( 'added_post_meta',   [ $this, 'on_picture_changed' ], 10, 4 );
        add_action( 'updated_post_meta', [ $this, 'on_picture_changed' ], 10, 4 );
        add_action( 'deleted_post_meta', [ $this, 'on_picture_changed' ], 10, 4 );

        // Background reindex: each scheduled action handles one chunk and
        // re-schedules the next if work remains. Survives plugin upgrades.
        add_action( self::BACKGROUND_HOOK, [ $this, 'run_background_chunk' ], 10, 1 );
    }

    // ── Hook callbacks ──────────────────────────────────────────────────────

    public function on_post_save( int $post_id, \WP_Post $post, bool $update ): void {
        if ( empty( $this->get_configured_facets() ) ) {
            return;
        }
        if ( wp_is_post_revision( $post_id ) || wp_is_post_autosave( $post_id ) ) {
            return;
        }
        // Only published objects belong in the index — the bulk rebuild path
        // (bulk_reindex_all / run_background_chunk) filters on post_status =
        // 'publish', and the incremental path must agree. Any non-published
        // status (auto-draft, draft, pending, private, future, trash) wipes the
        // rows so unpublished data is never exposed through the public /filter
        // endpoint. Publishing (or restoring from trash) re-fires save_post with
        // a 'publish' status, which reindexes.
        if ( 'publish' !== $post->post_status ) {
            $this->delete_object( $post_id );
            return;
        }
        if ( ! in_array( $post->post_type, $this->indexed_post_types(), true ) ) {
            return;
        }

        $this->reindex_object( $post_id );
    }

    public function on_post_delete( int $post_id ): void {
        $this->delete_object( $post_id );
    }

    /** WooCommerce has finished writing a product, price and stock included. */
    public function on_product_save( int $product_id ): void {
        if ( $this->get_configured_facets() !== [] ) {
            $this->reindex_object( $product_id );
        }
    }

    /** @param array<int, mixed> $product_ids Products on sale since today, or no longer. */
    public function on_sales_changed( array $product_ids ): void {
        foreach ( array_filter( $product_ids, 'is_numeric' ) as $product_id ) {
            $this->on_product_save( (int) $product_id );
            $this->forget_post( (int) $product_id ); // There can be thousands, too many to keep in memory.
        }
    }

    /** Visual DNA goes by the colors of the picture. Fires for every other post meta, too. */
    public function on_picture_changed( mixed $meta_ids, int $post_id, string $meta_key, mixed $attachment_id ): void {
        if ( $meta_key !== '_thumbnail_id' || $this->get_configured_facets() === [] ) {
            return;
        }
        if ( ! class_exists( \HookedOnFacets\VisualDna\ColorExtractor::class ) ) {
            $this->forget_changed_facets(); // Pro may come back, and the index still has the old colors.
            return;
        }
        // A deleted picture goes off all posts at once, and WordPress doesn't say which.
        $this->reindex_objects( $post_id > 0 ? [ $post_id ] : $this->objects_with_picture( (int) $attachment_id ), 'view', '' );
    }

    /**
     * WordPress says this for every save and import, also when the terms are the
     * ones that were there before.
     *
     * @param int[]  $terms
     * @param int[]  $tt_ids
     * @param int[]  $old_tt_ids Empty when terms were added to the ones that were there.
     */
    public function on_object_terms_changed( int $object_id, array $terms, array $tt_ids, string $taxonomy, bool $append = true, array $old_tt_ids = [] ): void {
        $now    = array_map( 'intval', $tt_ids );
        $before = array_map( 'intval', $old_tt_ids );
        $same   = ! $append && array_diff( $now, $before ) === [] && array_diff( $before, $now ) === [];
        $this->follow_terms( $object_id, $taxonomy, ! $same );
    }

    /** @param int[] $tt_ids */
    public function on_object_terms_removed( int $object_id, array $tt_ids, string $taxonomy ): void {
        $this->follow_terms( $object_id, $taxonomy, true );
    }

    /** @param bool $changed Whether the object is filed differently now. Its rows are written again in any case. */
    private function follow_terms( int $object_id, string $taxonomy, bool $changed ): void {
        // Deleting a term takes it off every object one by one. on_term_deleted()
        // handles them together.
        if ( $this->deleting_term ) {
            return;
        }
        if ( $this->facets_reading( $taxonomy ) !== [] ) {
            $this->reindex_object( $object_id );
        } elseif ( get_post_status( $object_id ) === 'publish' ) {
            $this->forget_changed_facets();
            if ( $changed ) {
                $this->forget_numbers_of_pages( $taxonomy, [ $object_id ] );
            }
        }
    }

    /**
     * On the page of a term, options are counted for what is filed there, and
     * never for what the shop hides. Both are read from WordPress's own tables,
     * so remembered numbers also depend on taxonomies that no facet reads.
     *
     * What has no row in the index, such as most blog posts, is in no number.
     *
     * @param array<int|string> $object_ids What is filed differently now.
     */
    private function forget_numbers_of_pages( string $taxonomy, array $object_ids ): void {
        if ( $taxonomy !== 'product_visibility' && ! is_taxonomy_viewable( $taxonomy ) ) {
            return;
        }
        global $wpdb;
        $table = $wpdb->prefix . Activator::TABLE;
        foreach ( array_chunk( $object_ids, 1000 ) as $ids ) {
            $in = implode( ', ', array_fill( 0, count( $ids ), '%d' ) );
            // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare -- the IN () list is generated %d placeholders; every value is prepared.
            if ( $wpdb->get_var( $wpdb->prepare( "SELECT 1 FROM %i WHERE object_id IN ({$in}) LIMIT 1", [ $table, ...$ids ] ) ) ) {
                $this->bump_index_version();
                return;
            }
        }
    }

    /**
     * A term has a new name, slug or parent. The index holds copies of all
     * three, so shoppers would keep seeing the old ones.
     */
    public function on_term_edited( int $term_id, int $tt_id, string $taxonomy ): void {
        $term = get_term( $term_id, $taxonomy );
        if ( ! $term instanceof \WP_Term ) {
            return;
        }
        $this->forget_changed_facets();

        global $wpdb;
        $table = $wpdb->prefix . Activator::TABLE;
        $moved = false;
        foreach ( $this->facets_reading( $taxonomy ) as $facet_name ) {
            $moved = $moved || (bool) $wpdb->get_var( $wpdb->prepare(
                'SELECT 1 FROM %i WHERE term_id = %d AND facet_name = %s AND COALESCE( parent_id, 0 ) <> %d LIMIT 1',
                $table,
                $term_id,
                $facet_name,
                (int) $term->parent
            ) );
            $this->insist( static fn() => $wpdb->update( $table, [ 'facet_value' => self::column_text( $term->slug ) ], [ 'term_id' => $term_id, 'facet_name' => $facet_name ] ) );
        }
        // Every row, so also a field that stores term IDs. That keeps the ID as
        // its value, and only shows the new name.
        $this->insist( static fn() => $wpdb->update( $table, [ 'facet_display' => self::column_text( $term->name ) ], [ 'term_id' => $term_id ] ) );
        $this->bump_index_version();

        if ( $moved ) {
            $this->reindex_objects( $this->objects_with_term( $term_id ), 'taxonomy', $taxonomy );
        }
    }

    public function on_term_deleting(): void {
        $this->deleting_term = true;
    }

    /**
     * A term is gone. Its rows go too, and what was filed under it may have
     * moved to the default category or up a level.
     *
     * @param array<int|string> $object_ids What was filed under it.
     */
    public function on_term_deleted( int $term_id, int $tt_id, string $taxonomy, mixed $deleted_term = null, array $object_ids = [] ): void {
        $this->deleting_term = false;

        global $wpdb;
        $objects = $this->objects_with_term( $term_id );
        if ( $objects === [] ) {
            $this->forget_numbers_of_pages( $taxonomy, $object_ids );
            return;
        }
        $this->insist( static fn() => $wpdb->delete( $wpdb->prefix . Activator::TABLE, [ 'term_id' => $term_id ], [ '%d' ] ) );
        $this->bump_index_version();
        $this->reindex_objects( $objects, 'taxonomy', $taxonomy );
    }

    /**
     * Objects the index lists under a term: enough to tell a handful from many.
     *
     * @return int[]
     */
    private function objects_with_term( int $term_id ): array {
        global $wpdb;
        return array_map( 'intval', $wpdb->get_col( $wpdb->prepare(
            'SELECT DISTINCT object_id FROM %i WHERE term_id = %d LIMIT %d',
            $wpdb->prefix . Activator::TABLE,
            $term_id,
            self::ON_THE_SPOT + 1
        ) ) );
    }

    // ── Public API ──────────────────────────────────────────────────────────

    /**
     * Rebuild the rows of a few objects now. Thousands would hold up the screen
     * the change was made on, so then the facets that read the same thing ask
     * for a rebuild instead, one that starts after this.
     *
     * @param int[]  $objects At least one more than ON_THE_SPOT when there are more.
     * @param string $kind    What changed, as facets name it: `taxonomy` or `meta`...
     * @param string $source  ... and the name of the taxonomy or field. `view` and '' for
     *                        pictures, as Visual DNA has no source.
     */
    public function reindex_objects( array $objects, string $kind, string $source ): void {
        if ( count( $objects ) <= self::ON_THE_SPOT ) {
            array_map( [ $this, 'reindex_object' ], $objects );
            return;
        }
        $this->outdate( "{$kind}:{$source}" );
    }

    /**
     * Change rows on the spot. A rebuild that is writing the same ones can
     * deadlock with this; tried again, it waits for the batch to be done. Rows
     * that won't change are wrong from now on, so the index asks for a rebuild.
     *
     * @param callable(): (int|bool) $statement
     * @return int|bool wpdb's answer, so false when the statement failed.
     */
    public function insist( callable $statement ): int|bool {
        $answer = Transaction::insist( $statement );
        if ( $answer === false ) {
            $this->outdate( '*' );
        }
        return $answer;
    }

    /** @param string $what What the index couldn't follow, as OUTDATED_OPTION counts it. */
    private function outdate( string $what ): void {
        // With nothing recorded yet, the index was built for the facets as they
        // are, by a version that left ancestors and colors out.
        if ( ! is_array( get_option( self::BUILT_FOR_OPTION, null ) ) ) {
            $this->set_built_for( self::signatures( $this->get_configured_facets(), false ) );
        }
        $outdated          = (array) get_option( self::OUTDATED_OPTION, [] );
        $outdated[ $what ] = 1 + (int) ( $outdated[ $what ] ?? 0 );
        update_option( self::OUTDATED_OPTION, $outdated, false );
    }

    /**
     * Rebuild the whole index, now.
     *
     * @param callable|null $progress Called as $progress(int $done, int $total) after each batch.
     * @return int Total objects indexed.
     */
    public function reindex_all( ?callable $progress = null ): int {
        return $this->bulk_reindex_all( $progress );
    }

    /**
     * The same job as queue_reindex_all(), run to its end in this request and
     * in bigger batches.
     *
     * Each batch runs at most one SQL query per configured facet (joined
     * directly to wp_term_relationships / wp_postmeta / wp_posts). It avoids
     * get_the_terms() / get_post_meta(), which is where the per-post path burns
     * its time on large catalogs.
     *
     * Trade-off vs. reindex_object(): plugin filters that hook into get_terms /
     * get_post_meta are skipped. Acceptable for a bulk rebuild, because
     * incremental updates (save_post, set_object_terms) still go through
     * reindex_object() and pick up those filters.
     *
     * @param callable|null $progress Called as $progress(int $done, int $total) after each batch.
     * @return int Total objects indexed.
     */
    public function bulk_reindex_all( ?callable $progress = null ): int {
        $job = $this->start_full_job( self::BULK_BATCH_SIZE );
        try {
            while ( $job['running'] ) {
                $job = $this->run_chunk( $job, microtime( true ) + self::RUN_SECONDS );
                $this->save_job( $job );
                if ( $progress && $job['total'] > 0 ) {
                    $progress( $job['done_posts'], $job['total'] );
                }
            }
        } catch ( \Throwable $e ) {
            $this->save_job( $this->stopped( $job, $e->getMessage() ) );
            throw $e;
        }
        return $job['done_posts'];
    }

    /**
     * What a bulk rebuild needs to know about the facets, worked out once:
     * facets grouped by kind, so each batch runs one query per (kind, source),
     * and the tree of every indexed taxonomy, which saves a recursive
     * get_term() walk per term per object.
     *
     * @param array<int, mixed> $facets
     * @return array{taxonomy: array<int, array<string, mixed>>, meta: array<int, array<string, mixed>>, field: array<int, array<string, mixed>>, trees: array<string, array<int, array{parent: int, depth: int}>>}
     */
    private function bulk_plan( array $facets ): array {
        $plan = [ 'taxonomy' => [], 'meta' => [], 'field' => [], 'trees' => [] ];
        foreach ( $facets as $facet ) {
            $name   = $facet['name']   ?? null;
            $source = $facet['source'] ?? null;
            $kind   = $facet['kind']   ?? null;
            if ( ! $name || ! $source || ! in_array( $kind, [ 'taxonomy', 'meta', 'field' ], true ) ) {
                continue;
            }
            $plan[ $kind ][] = [
                'name'      => $name,
                'source'    => $source,
                'post_type' => self::own_post_type( $facet ),
                'is_date'   => ( $facet['display'] ?? '' ) === 'date_range',
                'is_tree'   => ( $facet['display'] ?? '' ) === 'hierarchy',
                'resolve'   => $this->resolve_kind( $facet ),
            ];
            if ( $kind === 'taxonomy' ) {
                $plan['trees'][ $source ] ??= $this->build_term_tree( $source );
            }
        }
        return $plan;
    }

    /**
     * Give one batch of posts fresh rows. Old and new change places in one
     * transaction, so a shopper who filters meanwhile sees one or the other,
     * never a gap. The old rows go before anything is read: that locks them,
     * so a product saved at the same moment waits instead of being overwritten
     * with what it was before. A product without rows gives its save nothing to
     * wait for, so it gets one for that until the batch is done.
     *
     * Only for rebuilds. A save can happen inside a transaction of
     * WooCommerce's, which starting another one here would cut short.
     *
     * @param array<int, array<int, array<string, mixed>>> $colors read_colors() of the batch
     * @param array<int, mixed>                            $facets
     * @return int Rows the database refused.
     */
    private function replace_rows( array $colors, array $facets ): int {
        $post_ids = array_keys( $colors );
        $new      = $this->without_rows( $post_ids );

        $this->forget_changed_facets();
        $refused = Transaction::run( function ( Transaction $transaction ) use ( $post_ids, $facets, $colors, $new ): int {
            $this->delete_rows( $post_ids, $transaction );
            $this->bulk_insert( array_map( static fn( int $id ): array => [ 'object_id' => $id, 'object_type' => self::HOLD, 'facet_name' => '' ], $new ), $transaction );

            $types   = array_diff_key( $this->published_types_of( $post_ids ), array_flip( $this->unlisted_products( $post_ids ) ) );
            $refused = $this->bulk_insert( array_merge(
                $this->bulk_rows( $types, $this->bulk_plan( $facets ) ),
                // One that got another picture since is read again, and only that one.
                ...array_values( $this->read_colors( array_keys( array_intersect_key( $colors, $types ) ), INF, $colors ) )
            ), $transaction );
            if ( $new !== [] ) {
                $this->delete_rows( $new, $transaction, self::HOLD );
            }
            return $refused;
        } );
        // Only now do others see the new rows. Sooner, and they would remember
        // the old ones as the answer for the new version.
        $this->bump_index_version();
        return $refused;
    }

    /**
     * Every facet's rows for one batch of posts. A facet made for products says
     * nothing about pages, although both have a title: counted in, they would
     * turn "12 products" into 19.
     *
     * @param array<int, string>   $types post ID => post type
     * @param array<string, mixed> $plan  bulk_plan()
     * @return array<int, array<string, mixed>>
     */
    private function bulk_rows( array $types, array $plan ): array {
        $rows = [ [] ];
        foreach ( [ 'taxonomy', 'meta', 'field' ] as $kind ) {
            foreach ( $plan[ $kind ] as $f ) {
                $ids = $f['post_type'] === '' ? array_keys( $types ) : array_keys( $types, $f['post_type'], true );
                if ( $ids === [] ) {
                    continue;
                }
                $rows[] = match ( true ) {
                    $kind === 'taxonomy'    => $this->bulk_rows_from_taxonomy( $ids, $f['name'], $f['source'], $plan['trees'][ $f['source'] ], $f['is_tree'] ),
                    $kind === 'field'       => $this->bulk_rows_from_field( $ids, $f['name'], $f['source'], $f['is_date'] ),
                    $f['resolve'] !== null  => $this->bulk_rows_from_meta_resolved( $ids, $f['name'], $f['source'], $f['resolve'] ),
                    default                 => $this->bulk_rows_from_meta( $ids, $f['name'], $f['source'], $f['is_date'] ),
                };
            }
        }
        return array_merge( ...$rows );
    }

    /**
     * The posts of a batch that are still published. One may have been
     * withdrawn since the batch was picked, and its save has come and gone.
     *
     * @param int[] $post_ids
     * @return array<int, string> post ID => post type
     */
    private function published_types_of( array $post_ids ): array {
        global $wpdb;
        $ids_placeholders = implode( ', ', array_fill( 0, count( $post_ids ), '%d' ) );
        // phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber -- the IN () list is generated %d placeholders; every value is prepared.
        return array_column( $this->read( $wpdb->prepare(
            "SELECT ID, post_type FROM %i WHERE post_status = 'publish' AND ID IN ({$ids_placeholders})",
            array_merge( [ $wpdb->posts ], $post_ids )
        ) ), 'post_type', 'ID' );
        // phpcs:enable
    }

    /**
     * The posts of a batch that the index doesn't hold yet.
     *
     * @param int[] $post_ids
     * @return int[]
     */
    private function without_rows( array $post_ids ): array {
        global $wpdb;
        $ids_placeholders = implode( ', ', array_fill( 0, count( $post_ids ), '%d' ) );
        // phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber -- the IN () list is generated %d placeholders; every value is prepared.
        return array_values( array_diff( $post_ids, $this->ids( $wpdb->prepare(
            "SELECT DISTINCT object_id FROM %i WHERE object_id IN ({$ids_placeholders})",
            array_merge( [ $wpdb->prefix . Activator::TABLE ], $post_ids )
        ) ) ) );
        // phpcs:enable
    }

    /** @param int[] $post_ids */
    private function delete_rows( array $post_ids, Transaction $transaction, string $object_type = 'post' ): void {
        global $wpdb;
        $ids_placeholders = implode( ', ', array_fill( 0, count( $post_ids ), '%d' ) );
        // phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber -- the IN () list is generated %d placeholders; every value is prepared.
        $transaction->query( $wpdb->prepare(
            "DELETE FROM %i WHERE object_type = %s AND object_id IN ({$ids_placeholders})",
            array_merge( [ $wpdb->prefix . Activator::TABLE, $object_type ], $post_ids )
        ) );
        // phpcs:enable
    }

    /**
     * Remove the rows of posts a rebuild no longer meets: deleted, unpublished,
     * or of a type that isn't indexed any more.
     */
    public function sweep(): void {
        global $wpdb;
        $types    = $this->scan_types();
        $types_in = implode( ', ', array_fill( 0, count( $types ), '%s' ) );
        // phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber -- the IN () list is generated %s placeholders; every value is prepared.
        $gone = $this->ids( $wpdb->prepare(
            "SELECT DISTINCT i.object_id FROM %i i
             LEFT JOIN %i p ON p.ID = i.object_id AND p.post_status = 'publish' AND p.post_type IN ({$types_in})
             WHERE i.object_type = 'post' AND p.ID IS NULL",
            array_merge( [ $wpdb->prefix . Activator::TABLE, $wpdb->posts ], $types )
        ) );
        // phpcs:enable
        foreach ( array_chunk( $gone, 1000 ) as $ids ) {
            Transaction::run( fn( Transaction $transaction ) => $this->delete_rows( $ids, $transaction ) );
        }
        if ( $gone !== [] ) {
            $this->bump_index_version();
        }
    }

    /**
     * The IDs a rebuild goes by. None means that nothing is left to do, so a
     * query that failed must not pass for that.
     *
     * @return int[]
     */
    private function ids( string $sql ): array {
        global $wpdb;
        // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- the callers prepare it.
        $ids = $wpdb->get_col( $sql );
        if ( ( $wpdb->last_error ?? '' ) !== '' ) {
            throw Transaction::error();
        }
        return array_map( 'intval', $ids );
    }

    /**
     * What rows are made of. Hosts end slow queries, and wpdb answers those
     * like one that found nothing: products would lose their values, and the
     * rebuild would call itself complete.
     *
     * @return array<int, array<string, mixed>>
     * @throws \RuntimeException What the database said.
     */
    private function read( string $sql ): array {
        global $wpdb;
        // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- the callers prepare it.
        $rows = $wpdb->get_results( $sql, ARRAY_A );
        if ( ( $wpdb->last_error ?? '' ) !== '' ) {
            throw Transaction::error();
        }
        return (array) $rows;
    }

    /**
     * Products the shop never lists: hidden from both the catalog and search,
     * and sold out when WooCommerce is set to hide those. Indexed, they would
     * be counted in filters a shopper then can't find them with.
     *
     * @param int[] $post_ids
     * @return int[]
     */
    private function unlisted_products( array $post_ids ): array {
        global $wpdb;
        $ids_placeholders = implode( ', ', array_fill( 0, count( $post_ids ), '%d' ) );
        // WooCommerce keeps both as terms of a taxonomy of its own.
        // phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber -- the IN () list is generated %d placeholders; every value is prepared.
        $marks = $this->read( $wpdb->prepare(
            "SELECT tr.object_id, t.name FROM %i tr
             JOIN %i tt ON tt.term_taxonomy_id = tr.term_taxonomy_id AND tt.taxonomy = 'product_visibility'
             JOIN %i t ON t.term_id = tt.term_id
             WHERE tr.object_id IN ({$ids_placeholders})",
            array_merge( [ $wpdb->term_relationships, $wpdb->term_taxonomy, $wpdb->terms ], $post_ids )
        ) );
        // phpcs:enable

        $marked = [];
        foreach ( $marks as $m ) {
            $marked[ (int) $m['object_id'] ][ $m['name'] ] = true;
        }
        $hides_sold_out = self::hides_sold_out();
        return array_keys( array_filter(
            $marked,
            static fn( array $m ): bool => isset( $m['exclude-from-catalog'], $m['exclude-from-search'] ) || ( $hides_sold_out && isset( $m['outofstock'] ) )
        ) );
    }

    /** WooCommerce's "Hide out of stock items from the catalog". */
    private static function hides_sold_out(): bool {
        return get_option( 'woocommerce_hide_out_of_stock_items' ) === 'yes';
    }

    /**
     * Store a new facet list, and say whether the index now needs a rebuild.
     *
     * A rebuild reads the whole catalog, so it is never started from here: the
     * admin is told, and picks the moment.
     *
     * @param array<int, array<string, mixed>> $facets Sanitized definitions.
     */
    public function save_facets( array $facets ): bool {
        // With nothing recorded yet, the index was built for the facets being
        // replaced, by a version that left ancestors and colors out.
        $built_for = get_option( self::BUILT_FOR_OPTION, null );
        if ( ! is_array( $built_for ) ) {
            $built_for = self::signatures( $this->get_configured_facets(), false );
        }
        update_option( self::OPTION_FACETS, $facets, true );
        // Whether a shopper's choices add up or narrow down is a setting of the
        // facet, so remembered results may no longer be right.
        $this->bump_index_version();

        // Forget removed facets. Objects saved while one is gone get no rows
        // for it, so if it comes back it has to be built again.
        $this->set_built_for( array_intersect_key( $built_for, self::signatures( $facets ) ) );

        return $this->is_stale();
    }

    /**
     * The post type a facet was made for, '' when it takes any. A search takes
     * any: it looks through everything that is indexed, wherever it was made.
     *
     * @param array<string, mixed> $facet
     */
    private static function own_post_type( array $facet ): string {
        return ( $facet['display'] ?? '' ) === 'search' ? '' : (string) ( $facet['post_type'] ?? '' );
    }

    /**
     * Post types a facet describes; empty when it could be any. Facets made in
     * the builder say so themselves. For the others a taxonomy knows, and for a
     * field it has been noted.
     *
     * @param array<string, mixed> $facet
     * @return string[]
     */
    public static function facet_post_types( array $facet ): array {
        $own = self::own_post_type( $facet );
        if ( $own !== '' ) {
            return [ $own ];
        }
        $kind = $facet['kind'] ?? '';
        if ( $kind === 'taxonomy' ) {
            $taxonomy = get_taxonomy( (string) ( $facet['source'] ?? '' ) );
            return $taxonomy ? array_values( (array) $taxonomy->object_type ) : [];
        }
        return $kind === 'meta' ? ( (array) get_option( self::TYPES_OPTION, [] ) )[ $facet['name'] ] ?? [] : [];
    }

    /**
     * Find out which post types have values for the fields whose facets don't
     * name one. That takes all their rows, so it happens behind the scenes: at
     * the end of a rebuild, and once after an update.
     */
    public function note_post_types(): void {
        $names = [];
        foreach ( $this->get_configured_facets() as $facet ) {
            if ( ! empty( $facet['name'] ) && ( $facet['kind'] ?? '' ) === 'meta' && self::own_post_type( $facet ) === '' ) {
                $names[] = (string) $facet['name'];
            }
        }
        if ( $names === [] ) {
            return;
        }
        global $wpdb;
        $names_in = implode( ', ', array_fill( 0, count( $names ), '%s' ) );
        // phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber -- the IN () list is generated %s placeholders; every value is prepared.
        $rows = $this->read( $wpdb->prepare(
            "SELECT DISTINCT i.facet_name, p.post_type FROM %i i
             INNER JOIN %i p ON p.ID = i.object_id
             WHERE i.facet_name IN ({$names_in})",
            array_merge( [ $wpdb->prefix . Activator::TABLE, $wpdb->posts ], $names )
        ) );
        // phpcs:enable
        $types = array_fill_keys( $names, [] ); // One without values is noted too: note_post_type() adds to it.
        foreach ( $rows as $row ) {
            $types[ $row['facet_name'] ][] = $row['post_type'];
        }
        update_option( self::TYPES_OPTION, $types, true );
    }

    /**
     * The same for one saved post, which can be the first of its type to have a
     * value.
     *
     * @param array<int, array<string, mixed>> $rows What the index holds of it.
     */
    private function note_post_type( int $post_id, array $rows ): void {
        $noted = (array) get_option( self::TYPES_OPTION, [] );
        $type  = (string) get_post_type( $post_id );
        foreach ( array_unique( array_column( $rows, 'facet_name' ) ) as $name ) {
            if ( isset( $noted[ $name ] ) && ! in_array( $type, $noted[ $name ], true ) ) {
                $noted[ $name ][] = $type;
                update_option( self::TYPES_OPTION, $noted, true );
            }
        }
    }

    /**
     * How many objects the index holds: all of them, or one post type's. Goes
     * through the posts, which needs no DISTINCT over their rows and takes half
     * as long. Every page with a filter bar asks this.
     */
    public static function count_objects( string $post_type = '' ): int {
        global $wpdb;
        $table = $wpdb->prefix . Activator::TABLE;
        return (int) $wpdb->get_var( $post_type === ''
            ? $wpdb->prepare( 'SELECT COUNT(DISTINCT object_id) FROM %i', $table )
            : $wpdb->prepare(
                'SELECT COUNT(*) FROM %i p WHERE p.post_type = %s AND EXISTS ( SELECT 1 FROM %i i WHERE i.object_id = p.ID )',
                $wpdb->posts,
                $post_type,
                $table
            ) );
    }

    /**
     * Names the stored facet list as it is now, so a save can tell whether it
     * started from the same one.
     */
    public function facets_revision(): string {
        return md5( (string) wp_json_encode( $this->get_configured_facets() ) );
    }

    /** Whether any configured facet reads something the index doesn't hold. */
    public function is_stale(): bool {
        return in_array( self::BUILD_STALE, $this->build_states(), true );
    }

    /**
     * How each facet that owns index rows compares with what the index was
     * built for. Compares fingerprints instead of tracking edits, so the
     * answer survives a page load, and undoing an edit takes it back.
     *
     * @return array<string, string> facet name => BUILD_*
     */
    public function build_states(): array {
        $facets    = $this->get_configured_facets();
        $built_for = get_option( self::BUILT_FOR_OPTION, null );
        $unknown   = ! is_array( $built_for );
        if ( $unknown ) {
            $built_for = self::signatures( $facets, false );
        }

        $states = [];
        foreach ( self::signatures( $facets ) as $name => $signature ) {
            $matches         = ( $built_for[ $name ] ?? null ) === $signature;
            $states[ $name ] = $matches ? ( $unknown ? self::BUILD_UNKNOWN : self::BUILD_CURRENT ) : self::BUILD_STALE;
        }
        return $states;
    }

    /**
     * Something in the catalog changes, or gets its rows, for the facets as
     * they are now. A facet that was changed since the last rebuild may have
     * read it before, so from here on undoing that change no longer makes the
     * index right again.
     */
    private function forget_changed_facets(): void {
        $built_for = get_option( self::BUILT_FOR_OPTION, null );
        if ( is_array( $built_for ) ) {
            $changed = array_intersect_key( $built_for, array_flip( array_keys( $this->build_states(), self::BUILD_STALE, true ) ) );
            if ( $changed !== [] ) {
                $this->set_built_for( array_diff_key( $built_for, $changed ) );
            }
        }
    }

    /** @param array<string, string> $signatures */
    private function set_built_for( array $signatures ): void {
        update_option( self::BUILT_FOR_OPTION, $signatures, false );
    }

    /**
     * Fingerprint of everything the row builders read from each facet: kind,
     * source, post type, resolve, and the displays that change the rows, plus
     * how often the source changed too much to follow. Labels, ordering and
     * pure display settings don't count, so editing them never asks for a
     * rebuild, and facets that own no rows (ask, pagination) are left out.
     *
     * @param array<int, mixed> $facets
     * @param bool              $as_now False for what 2.0.0 would have built:
     *                                  no ancestors, and no colors, because its
     *                                  rebuilds could lose them.
     * @return array<string, string> facet name => fingerprint
     */
    private static function signatures( array $facets, bool $as_now = true ): array {
        $outdated = (array) get_option( self::OUTDATED_OPTION, [] );
        $out      = [];
        foreach ( $facets as $f ) {
            if ( ! is_array( $f ) || empty( $f['name'] ) ) {
                continue;
            }
            $kind    = (string) ( $f['kind'] ?? '' );
            $display = (string) ( $f['display'] ?? '' );
            $palette = $display === 'visual_dna';
            if ( ! $palette && ( empty( $f['source'] ) || ! in_array( $kind, [ 'taxonomy', 'meta', 'field' ], true ) ) ) {
                continue;
            }
            $settings = is_array( $f['settings'] ?? null ) ? $f['settings'] : [];
            $source   = (string) ( $f['source'] ?? '' );

            $out[ (string) $f['name'] ] = md5( (string) wp_json_encode( [
                $kind,
                $source,
                self::own_post_type( $f ),
                $display === 'date_range',
                (string) ( $settings['resolve'] ?? '' ),
                $as_now && $kind === 'taxonomy' && $display === 'hierarchy',
                // Palette rows only exist if Pro was active during the rebuild.
                $as_now && $palette && class_exists( \HookedOnFacets\VisualDna\ColorExtractor::class ),
                self::hides_sold_out(),
                // Only when there was such a change, so that earlier fingerprints stay valid.
                ...array_filter( [ $outdated[ "{$kind}:{$source}" ] ?? 0, $outdated['*'] ?? 0 ] ),
            ] ) );
        }
        return $out;
    }

    /**
     * The index rows one facet definition would produce for the given
     * objects, built in memory and never written. Goes through the same bulk
     * row builders as a real reindex, so a preview and the saved facet agree
     * on values, numerics and term depth.
     *
     * @param array<string, mixed> $facet    A facet definition (need not be saved).
     * @param int[]                $post_ids Objects to build rows for.
     * @return array<int, array<string, mixed>>
     */
    public function preview_rows( array $facet, array $post_ids ): array {
        $name   = (string) ( $facet['name']   ?? '' );
        $source = (string) ( $facet['source'] ?? '' );
        $kind   = (string) ( $facet['kind']   ?? '' );
        if ( $name === '' || $source === '' ) {
            return [];
        }

        $is_date = ( $facet['display'] ?? '' ) === 'date_range';
        $is_tree = ( $facet['display'] ?? '' ) === 'hierarchy';
        $resolve = $this->resolve_kind( $facet );
        $tree    = $kind === 'taxonomy' ? $this->build_term_tree( $source ) : [];

        $rows = [];
        foreach ( array_chunk( array_values( array_unique( array_map( 'intval', $post_ids ) ) ), 1000 ) as $chunk ) {
            $chunk = array_values( array_diff( $chunk, $this->unlisted_products( $chunk ) ) );
            if ( $chunk === [] ) {
                continue;
            }
            $rows = array_merge( $rows, match ( $kind ) {
                'taxonomy' => $this->bulk_rows_from_taxonomy( $chunk, $name, $source, $tree, $is_tree ),
                'meta'     => $resolve !== null
                    ? $this->bulk_rows_from_meta_resolved( $chunk, $name, $source, $resolve )
                    : $this->bulk_rows_from_meta( $chunk, $name, $source, $is_date ),
                'field'    => $this->bulk_rows_from_field( $chunk, $name, $source, $is_date ),
                default    => [],
            } );
        }
        return $rows;
    }

    /**
     * Reindex a single object: clear its rows, then insert fresh ones if it
     * belongs in the index.
     */
    public function reindex_object( int $object_id, string $object_type = 'post' ): void {
        $this->one_at_a_time( $object_id, fn() => $this->replace_object( $object_id, $object_type ) );
    }

    private function replace_object( int $object_id, string $object_type ): void {
        $is_post = $object_type === 'post';
        $rows    = [];
        if ( $is_post ) {
            // This request may have read it before another one changed it, had its turn and was done.
            $this->forget_post( $object_id );
        }
        // All of it is read before the old rows go. A picture can be too large
        // for the server, and then the request ends here.
        try {
            if ( ! $is_post || $this->is_indexable( $object_id ) ) {
                $this->forget_changed_facets();
                $rows = $this->gather_rows( $object_id, $object_type );
                // Visual DNA: one row per color of the picture, with the color in
                // lab_l/lab_a/lab_b and its share of the picture in facet_numeric.
                // None without a picture, or when it can't be read.
                $rows = $is_post ? array_merge( $rows, $this->visual_dna_rows( $object_id, $this->indexed_colors( $object_id ) ) ) : $rows;
            }
        } catch ( \RuntimeException ) {
            // The save has to go on, but this object is missing from now on.
            $rows = [];
            $this->outdate( '*' );
        }

        // Old rows that won't go must not get new ones beside them.
        if ( ! $this->remove_object( $object_id ) || $rows === [] ) {
            return;
        }
        if ( $this->bulk_insert( $rows ) > 0 ) {
            $this->outdate( '*' );
        }
        $this->note_post_type( $object_id, $rows );
        $this->bump_index_version();
    }

    /** Drop what WordPress remembers of a post's status, fields and terms, so that it reads them anew. */
    private function forget_post( int $post_id ): void {
        wp_cache_delete( $post_id, 'posts' );
        wp_cache_delete( $post_id, 'post_meta' );
        foreach ( $this->get_configured_facets() as $facet ) {
            if ( ( $facet['kind'] ?? '' ) === 'taxonomy' ) {
                wp_cache_delete( $post_id, ( $facet['source'] ?? '' ) . '_relationships' );
            }
        }
    }

    /**
     * Published, and of a type that is indexed: what the bulk rebuild selects.
     * Asked here because terms and WooCommerce data are often saved apart from
     * the post, and a draft's rows would show up in the public /filter route.
     */
    private function is_indexable( int $post_id ): bool {
        return get_post_status( $post_id ) === 'publish'
            && in_array( get_post_type( $post_id ), $this->indexed_post_types(), true )
            && $this->unlisted_products( [ $post_id ] ) === [];
    }

    /**
     * The color rows of an object as the index holds them, to be read before
     * they are replaced.
     *
     * @return array<int, array<string, mixed>>
     */
    private function indexed_colors( int $object_id ): array {
        if ( ! class_exists( \HookedOnFacets\VisualDna\ColorExtractor::class ) ) {
            return [];
        }
        global $wpdb;
        return (array) $wpdb->get_results( $wpdb->prepare(
            'SELECT object_id, object_type, facet_name, facet_source, facet_numeric, lab_l, lab_a, lab_b FROM %i WHERE object_id = %d AND facet_name = %s',
            $wpdb->prefix . Activator::TABLE,
            $object_id,
            self::COLORS
        ), ARRAY_A );
    }

    /**
     * The posts with colors from this picture, for reindex_objects().
     *
     * @return int[]
     */
    private function objects_with_picture( int $attachment_id ): array {
        global $wpdb;
        $picture = self::picture( $attachment_id );
        return $picture === '' ? [] : array_map( 'intval', $wpdb->get_col( $wpdb->prepare(
            'SELECT DISTINCT object_id FROM %i WHERE facet_name = %s AND facet_source = %s LIMIT %d',
            $wpdb->prefix . Activator::TABLE,
            self::COLORS,
            $picture,
            self::ON_THE_SPOT + 1
        ) ) );
    }

    /** Marks the rows with the colors of a picture, and changes whenever its file does. '' when there is none to read. */
    private static function picture( int $attachment_id ): string {
        $file = (string) get_attached_file( $attachment_id );
        return is_readable( $file ) ? md5( $file . filemtime( $file ) ) : '';
    }

    /**
     * The colors of a batch. Large pictures take longer than hosts let a request
     * run, so when the time is up the rest is left to the next batch. A second
     * is always spent, or a batch would not be worth its while.
     *
     * @param int[]                                        $post_ids
     * @param float                                        $until microtime()
     * @param array<int, array<int, array<string, mixed>>> $known What was read before.
     * @return array<int, array<int, array<string, mixed>>> post ID => rows
     */
    private function read_colors( array $post_ids, float $until, array $known = [] ): array {
        if ( ! class_exists( \HookedOnFacets\VisualDna\ColorExtractor::class ) ) {
            return array_fill_keys( $post_ids, [] );
        }
        $until  = max( $until, microtime( true ) + 1.0 );
        $colors = [];
        foreach ( $post_ids as $post_id ) {
            $colors[ $post_id ] = $this->visual_dna_rows( $post_id, $known[ $post_id ] ?? [] );
            // There can be thousands, too many to keep in memory, and one may get another picture meanwhile.
            wp_cache_delete( (int) get_post_thumbnail_id( $post_id ), 'post_meta' );
            $this->forget_post( $post_id );
            if ( microtime( true ) >= $until ) {
                break;
            }
        }
        return $colors;
    }

    /**
     * Build the synthetic color rows for an object's palette. Returns [] when
     * extraction fails / there's no featured image.
     *
     * Reading a picture takes a while, and most saves don't bring a new one: an
     * order changes the stock. So a save keeps the rows that came from the same
     * file, and only a rebuild reads them all again.
     *
     * @param array<int, array<string, mixed>> $known indexed_colors(), or nothing to read the picture in any case.
     * @return array<int, array<string, mixed>>
     */
    private function visual_dna_rows( int $object_id, array $known = [] ): array {
        // ColorExtractor ships in HOF Pro. Without Pro there is no Visual DNA
        // facet to feed, so skip the palette pass instead of fataling.
        if ( ! class_exists( \HookedOnFacets\VisualDna\ColorExtractor::class ) ) {
            return [];
        }
        $attachment_id = (int) get_post_thumbnail_id( $object_id );
        $picture       = self::picture( $attachment_id );
        if ( $picture === '' ) {
            return [];
        }
        if ( ( $known[0]['facet_source'] ?? '' ) === $picture ) {
            return $known;
        }
        // The extractor needs wp_tempnam(), which WordPress loads in wp-admin
        // only. Rebuilds run in cron, and products are saved by orders and over
        // REST too.
        if ( ! function_exists( 'wp_tempnam' ) ) {
            require_once ABSPATH . 'wp-admin/includes/file.php';
        }
        static $extractor = null;
        $extractor ??= new \HookedOnFacets\VisualDna\ColorExtractor();
        // The medium size that WordPress keeps shows the same colors, and takes a
        // fraction of the time and the memory.
        $medium = wp_get_attachment_metadata( $attachment_id )['sizes']['medium']['file'] ?? '';
        $file   = dirname( (string) get_attached_file( $attachment_id ) ) . '/' . $medium;
        $colors = $medium !== '' && is_readable( $file ) ? $extractor->extract_palette_from_path( $file ) : null;
        $rows   = [];
        foreach ( $colors ?? $extractor->extract_palette_from_post( $object_id ) ?? [] as $entry ) {
            $rows[] = [
                'object_id'     => $object_id,
                'object_type'   => 'post',
                'facet_name'    => self::COLORS,
                'facet_source'  => $picture,
                'lab_l'         => $entry['L'],
                'lab_a'         => $entry['a'],
                'lab_b'         => $entry['b'],
                'facet_numeric' => $entry['weight'],
            ];
        }
        return $rows;
    }

    /** @return bool False when the database refused, so the rows are still there. */
    public function delete_object( int $object_id ): bool {
        return $this->one_at_a_time( $object_id, fn() => $this->remove_object( $object_id ) );
    }

    /**
     * Change the rows of one object while nobody else does. Two orders for one
     * product at the same moment would both clear its rows first and then both
     * add theirs, and it would be in stock and sold out. A transaction won't do,
     * because a save can happen inside one of WooCommerce's.
     *
     * Some databases don't know such locks. There, and after waiting for five
     * seconds, it goes on without one. It never waits a second time: inside of a
     * transaction, the one with the lock is waiting for this one to finish.
     *
     * @template T
     * @param callable(): T $work
     * @return T
     */
    private function one_at_a_time( int $object_id, callable $work ): mixed {
        global $wpdb;
        // Other sites may use the same database server, and a name may have 64 characters.
        $name    = $wpdb->prepare( 'MD5( CONCAT( DATABASE(), %s ) )', "{$wpdb->prefix}hof_index {$object_id}" );
        $seconds = isset( $this->waited_for[ $object_id ] ) ? 0 : 5;
        $quiet   = $wpdb->suppress_errors();
        $locked  = $wpdb->get_var( "SELECT GET_LOCK( {$name}, {$seconds} )" ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- prepared above.
        $wpdb->suppress_errors( $quiet );
        if ( ! $locked ) {
            $this->waited_for[ $object_id ] = true;
        }
        try {
            return $work();
        } finally {
            if ( $locked ) {
                $wpdb->get_var( "SELECT RELEASE_LOCK( {$name} )" ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- prepared above.
            }
        }
    }

    private function remove_object( int $object_id ): bool {
        global $wpdb;
        $table   = $wpdb->prefix . Activator::TABLE;
        $deleted = $this->insist( static fn() => $wpdb->delete( $table, [ 'object_id' => $object_id ], [ '%d' ] ) );
        // Most saves are of things that were never indexed, such as an order.
        // Those must not throw away the remembered results of every filter.
        if ( $deleted ) {
            $this->bump_index_version();
        }
        return $deleted !== false;
    }

    /**
     * Invalidate the resolver's result-set cache by advancing the index
     * version. Every cache key embeds this number (see Resolver::cache_key),
     * so one bump orphans every stale entry: O(1) invalidation. Called from
     * each index mutation.
     *
     * Others count on during a rebuild, so this looks past the number this
     * request remembers. One that came back would bring its old results along.
     * Two saves inside of transactions can't see each other's number, so it is
     * the time in microseconds, and one more only if that is not enough. The
     * resolver also reads from it how long ago the last change was.
     */
    public function bump_index_version(): void {
        wp_cache_delete( \HookedOnFacets\Filter\Resolver::VERSION_OPTION, 'options' );
        $current = (int) get_option( \HookedOnFacets\Filter\Resolver::VERSION_OPTION, 0 );
        update_option( \HookedOnFacets\Filter\Resolver::VERSION_OPTION, max( $current + 1, (int) ( microtime( true ) * 1000000 ) ), false );
    }

    // ── Internals ───────────────────────────────────────────────────────────

    /**
     * @return array<int, array<string, mixed>>
     */
    private function gather_rows( int $object_id, string $object_type ): array {
        $facets = $this->get_configured_facets();
        if ( empty( $facets ) ) {
            return [];
        }

        $rows = [];
        foreach ( $facets as $facet ) {
            $name   = $facet['name']   ?? null;
            $source = $facet['source'] ?? null;
            $kind   = $facet['kind']   ?? null;

            if ( ! $name || ! $source || ! $kind ) {
                continue;
            }
            $own = self::own_post_type( $facet );
            if ( $object_type === 'post' && $own !== '' && $own !== get_post_type( $object_id ) ) {
                continue; // As bulk_rows() does.
            }

            $is_date = ( $facet['display'] ?? '' ) === 'date_range';
            $is_tree = ( $facet['display'] ?? '' ) === 'hierarchy';
            $resolve = $this->resolve_kind( $facet );

            $rows = array_merge( $rows, match ( $kind ) {
                'taxonomy' => $this->rows_from_taxonomy( $object_id, $object_type, $name, $source, $is_tree ),
                'meta'     => $resolve !== null
                    ? $this->rows_from_meta_resolved( $object_id, $object_type, $name, $source, $resolve )
                    : $this->rows_from_meta( $object_id, $object_type, $name, $source, $is_date ),
                'field'    => $this->rows_from_field( $object_id, $object_type, $name, $source, $is_date ),
                default    => [],
            } );
        }

        return $rows;
    }

    /**
     * @param bool $with_ancestors Also index every term the object's terms sit under.
     * @return array<int, array<string, mixed>>
     */
    private function rows_from_taxonomy( int $object_id, string $object_type, string $facet_name, string $taxonomy, bool $with_ancestors = false ): array {
        $filed = get_the_terms( $object_id, $taxonomy );
        if ( ! $filed || is_wp_error( $filed ) ) {
            return [];
        }

        $terms = array_column( $filed, null, 'term_id' );
        foreach ( $with_ancestors ? $filed : [] as $term ) {
            foreach ( get_ancestors( (int) $term->term_id, $taxonomy, 'taxonomy' ) as $ancestor_id ) {
                $terms[ $ancestor_id ] ??= get_term( $ancestor_id, $taxonomy );
            }
        }

        $rows = [];
        foreach ( $terms as $term ) {
            if ( ! $term instanceof \WP_Term ) {
                continue;
            }
            $rows[] = [
                'object_id'     => $object_id,
                'object_type'   => $object_type,
                'facet_name'    => $facet_name,
                'facet_source'  => $taxonomy,
                'facet_value'   => self::column_text( $term->slug ),
                'facet_display' => self::column_text( $term->name ),
                'facet_numeric' => null,
                'term_id'       => (int) $term->term_id,
                'parent_id'     => $term->parent ? (int) $term->parent : null,
                'depth'         => $this->term_depth( $term, $taxonomy ),
            ];
        }
        return $rows;
    }

    /**
     * @return array<int, array<string, mixed>>
     */
    private function rows_from_meta( int $object_id, string $object_type, string $facet_name, string $meta_key, bool $is_date = false ): array {
        $values = get_post_meta( $object_id, $meta_key, false );
        if ( empty( $values ) ) {
            return [];
        }

        $rows = [];
        foreach ( $values as $value ) {
            // get_post_meta() auto-unserializes, so a multi-value field (ACF
            // checkbox / multi-select) arrives here as an array. Explode it
            // into one row per scalar element via normalize_meta_values().
            foreach ( $this->normalize_meta_values( $value, $is_date ) as $nv ) {
                $rows[] = [
                    'object_id'     => $object_id,
                    'object_type'   => $object_type,
                    'facet_name'    => $facet_name,
                    'facet_source'  => $meta_key,
                    'facet_value'   => $nv['value'],
                    'facet_display' => $nv['value'],
                    'facet_numeric' => $nv['numeric'],
                    'term_id'       => null,
                    'parent_id'     => null,
                    'depth'         => 0,
                ];
            }
        }
        return $rows;
    }

    /**
     * @return array<int, array<string, mixed>>
     */
    private function rows_from_field( int $object_id, string $object_type, string $facet_name, string $field, bool $is_date = false ): array {
        $post = get_post( $object_id );
        if ( ! $post ) {
            return [];
        }

        $value = $post->{$field} ?? null;
        if ( ! is_scalar( $value ) || $value === '' ) {
            return [];
        }

        $string  = (string) $value;
        $numeric = $this->resolve_numeric( $string, $is_date );

        return [ [
            'object_id'     => $object_id,
            'object_type'   => $object_type,
            'facet_name'    => $facet_name,
            'facet_source'  => $field,
            'facet_value'   => self::column_text( $string ),
            'facet_display' => self::column_text( $string ),
            'facet_numeric' => $numeric,
            'term_id'       => null,
            'parent_id'     => null,
            'depth'         => 0,
        ] ];
    }

    // ── Bulk row gatherers (used by bulk_reindex_all) ──────────────────────

    /**
     * @param int[] $post_ids
     * @param array<int, array{parent: int, depth: int}> $tree build_term_tree(), precomputed once per taxonomy.
     * @param bool $with_ancestors Also index every term the objects' terms sit under.
     * @return array<int, array<string, mixed>>
     */
    private function bulk_rows_from_taxonomy( array $post_ids, string $facet_name, string $taxonomy, array $tree, bool $with_ancestors = false ): array {
        global $wpdb;
        $ids_placeholders = implode( ', ', array_fill( 0, count( $post_ids ), '%d' ) );

        // phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber -- table names come from $wpdb; IN () lists are generated %d/%s placeholders; the column name is allowlisted; all values are prepared.
        $records = $this->read( $wpdb->prepare(
            "SELECT tr.object_id, t.term_id, t.slug, t.name, tt.parent
             FROM {$wpdb->term_relationships} tr
             JOIN {$wpdb->term_taxonomy} tt ON tt.term_taxonomy_id = tr.term_taxonomy_id
             JOIN {$wpdb->terms} t ON t.term_id = tt.term_id
             WHERE tt.taxonomy = %s
             AND tr.object_id IN ({$ids_placeholders})",
            array_merge( [ $taxonomy ], $post_ids )
        ) );
        // phpcs:enable

        if ( empty( $records ) ) {
            return [];
        }

        $rows = [];
        foreach ( $records as $r ) {
            $term_id = (int) $r['term_id'];
            $rows[] = [
                'object_id'     => (int) $r['object_id'],
                'object_type'   => 'post',
                'facet_name'    => $facet_name,
                'facet_source'  => $taxonomy,
                'facet_value'   => self::column_text( (string) $r['slug'] ),
                'facet_display' => self::column_text( (string) $r['name'] ),
                'facet_numeric' => null,
                'term_id'       => $term_id,
                'parent_id'     => ( (int) $r['parent'] ) ?: null,
                'depth'         => $tree[ $term_id ]['depth'] ?? 0,
            ];
        }
        return $with_ancestors ? array_merge( $rows, $this->ancestor_rows( $rows, $tree ) ) : $rows;
    }

    /**
     * The rows a hierarchy facet needs on top of $rows: one per ancestor of
     * each object's terms. Without them "Outdoor" matches nothing when every
     * product is filed under "Boots" or "Packs". An ancestor the object already
     * has is skipped, so it is never counted twice.
     *
     * @param array<int, array<string, mixed>>           $rows Rows for the terms objects are filed under.
     * @param array<int, array{parent: int, depth: int}> $tree
     * @return array<int, array<string, mixed>>
     */
    private function ancestor_rows( array $rows, array $tree ): array {
        global $wpdb;

        $have = [];
        foreach ( $rows as $row ) {
            $have[ $row['object_id'] ][ $row['term_id'] ] = true;
        }

        $extra = [];
        foreach ( $rows as $row ) {
            $id = $row['term_id'];
            for ( $guard = 0; $guard < 20; $guard++ ) {
                $id = $tree[ $id ]['parent'] ?? 0;
                if ( $id === 0 ) {
                    break;
                }
                if ( ! isset( $have[ $row['object_id'] ][ $id ] ) ) {
                    $have[ $row['object_id'] ][ $id ] = true;
                    $extra[] = [
                        'term_id'   => $id,
                        'parent_id' => ( $tree[ $id ]['parent'] ?? 0 ) ?: null,
                        'depth'     => $tree[ $id ]['depth'] ?? 0,
                    ] + $row;
                }
            }
        }
        if ( $extra === [] ) {
            return [];
        }

        $ids          = array_values( array_unique( array_column( $extra, 'term_id' ) ) );
        $placeholders = implode( ', ', array_fill( 0, count( $ids ), '%d' ) );
        // phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber -- table names come from $wpdb; IN () lists are generated %d/%s placeholders; the column name is allowlisted; all values are prepared.
        $terms = array_column( $this->read( $wpdb->prepare(
            "SELECT term_id, slug, name FROM {$wpdb->terms} WHERE term_id IN ({$placeholders})",
            $ids
        ) ), null, 'term_id' );
        // phpcs:enable

        $out = [];
        foreach ( $extra as $row ) {
            $term = $terms[ $row['term_id'] ] ?? null;
            if ( $term !== null ) {
                $out[] = [ 'facet_value' => self::column_text( (string) $term['slug'] ), 'facet_display' => self::column_text( (string) $term['name'] ) ] + $row;
            }
        }
        return $out;
    }

    /**
     * @param int[] $post_ids
     * @return array<int, array<string, mixed>>
     */
    private function bulk_rows_from_meta( array $post_ids, string $facet_name, string $meta_key, bool $is_date = false ): array {
        global $wpdb;
        $ids_placeholders = implode( ', ', array_fill( 0, count( $post_ids ), '%d' ) );

        // phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber -- table names come from $wpdb; IN () lists are generated %d/%s placeholders; the column name is allowlisted; all values are prepared.
        $records = $this->read( $wpdb->prepare(
            "SELECT post_id, meta_value
             FROM {$wpdb->postmeta}
             WHERE meta_key = %s
             AND post_id IN ({$ids_placeholders})",
            array_merge( [ $meta_key ], $post_ids )
        ) );
        // phpcs:enable

        if ( empty( $records ) ) {
            return [];
        }

        $rows = [];
        foreach ( $records as $r ) {
            $value = (string) $r['meta_value'];
            if ( $value === '' ) {
                continue;
            }
            // The bulk path reads raw meta_value (no auto-unserialize), so a
            // multi-value field arrives as a serialized string. Decode it and
            // funnel through the same normalize_meta_values() as the per-object
            // path so incremental and bulk reindex produce identical rows.
            // maybe_unserialize() only does work for genuinely serialized
            // values, so scalar meta keeps the fast path.
            $decoded = is_serialized( $value ) ? maybe_unserialize( $value ) : $value;
            foreach ( $this->normalize_meta_values( $decoded, $is_date ) as $nv ) {
                $rows[] = [
                    'object_id'     => (int) $r['post_id'],
                    'object_type'   => 'post',
                    'facet_name'    => $facet_name,
                    'facet_source'  => $meta_key,
                    'facet_value'   => $nv['value'],
                    'facet_display' => $nv['value'],
                    'facet_numeric' => $nv['numeric'],
                    'term_id'       => null,
                    'parent_id'     => null,
                    'depth'         => 0,
                ];
            }
        }
        return $rows;
    }

    /**
     * @param int[] $post_ids
     * @return array<int, array<string, mixed>>
     */
    private function bulk_rows_from_field( array $post_ids, string $facet_name, string $field, bool $is_date = false ): array {
        // Direct SQL with a dynamic column name — allowlist is the safety boundary.
        if ( ! in_array( $field, self::ALLOWED_POST_FIELDS, true ) ) {
            return [];
        }

        global $wpdb;
        $ids_placeholders = implode( ', ', array_fill( 0, count( $post_ids ), '%d' ) );

        // phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber -- table names come from $wpdb; IN () lists are generated %d/%s placeholders; the column name is allowlisted; all values are prepared.
        $records = $this->read( $wpdb->prepare(
            "SELECT ID, {$field} AS value
             FROM {$wpdb->posts}
             WHERE ID IN ({$ids_placeholders})",
            $post_ids
        ) );
        // phpcs:enable

        if ( empty( $records ) ) {
            return [];
        }

        $rows = [];
        foreach ( $records as $r ) {
            $value = (string) $r['value'];
            if ( $value === '' ) {
                continue;
            }
            $rows[] = [
                'object_id'     => (int) $r['ID'],
                'object_type'   => 'post',
                'facet_name'    => $facet_name,
                'facet_source'  => $field,
                'facet_value'   => self::column_text( $value ),
                'facet_display' => self::column_text( $value ),
                'facet_numeric' => $this->resolve_numeric( $value, $is_date ),
                'term_id'       => null,
                'parent_id'     => null,
                'depth'         => 0,
            ];
        }
        return $rows;
    }

    /**
     * As much of a text as the value and display columns hold. Counted in
     * characters: a cut inside a letter, or any other broken byte, makes the
     * database refuse the row and every row sent along with it.
     */
    public static function column_text( string $text ): string {
        if ( ! preg_match( '//u', $text ) ) {
            $text = function_exists( 'mb_scrub' ) ? mb_scrub( $text, 'UTF-8' ) : (string) preg_replace( '/[^\x00-\x7F]/', '?', $text );
        }
        return mb_substr( $text, 0, self::TEXT_LIMIT, 'UTF-8' );
    }

    /**
     * Resolution kind for a meta facet whose stored values are IDs that need
     * mapping to a human label, or null for a plain scalar/multi-value facet.
     *
     * Driven by the facet's `settings.resolve`:
     *   'post' — ACF relationship / post_object (arrays of post IDs).
     *   'user' — ACF user field (arrays of user IDs).
     *   'term' — ACF taxonomy field with "Save Terms" off (term IDs in meta
     *            only, never written to wp_term_relationships).
     *
     * @param array<string, mixed> $facet
     */
    private function resolve_kind( array $facet ): ?string {
        $settings = $facet['settings'] ?? [];
        $resolve  = is_array( $settings ) ? (string) ( $settings['resolve'] ?? '' ) : '';
        return in_array( $resolve, self::RESOLVE_KINDS, true ) ? $resolve : null;
    }

    /**
     * Flatten a decoded meta value into a list of positive integer IDs.
     *
     * ACF relationship stores a serialized array of post-ID strings; a single
     * post_object stores a scalar ID; Meta Box's taxonomy_advanced stores its
     * term IDs as one comma-separated string ("12,34,56"). All land here as the
     * get_post_meta() / maybe_unserialize() output. Each scalar is split on
     * commas (a no-op for a plain ID), and non-numeric / non-positive entries
     * drop out.
     *
     * @return int[]
     */
    public function extract_ids( mixed $decoded ): array {
        $items = is_array( $decoded ) ? $decoded : [ $decoded ];

        $ids = [];
        foreach ( $items as $item ) {
            if ( ! is_scalar( $item ) ) {
                continue;
            }
            foreach ( explode( ',', (string) $item ) as $piece ) {
                $id = (int) trim( $piece );
                if ( $id > 0 ) {
                    $ids[] = $id;
                }
            }
        }
        return array_values( array_unique( $ids ) );
    }

    /**
     * Resolve a set of target IDs to facet value/display pairs in one query.
     *
     * The stored ID is always the facet value (a stable filter key — the same
     * role the slug plays for a taxonomy facet); the human label varies by
     * kind: post title, user display name, or term name. IDs that no longer
     * resolve (deleted post / user / term) are simply absent from the map, so
     * the caller drops them, and so are unpublished posts: anybody can read a
     * label. ReferencedPosts follows when a post is published or withdrawn. For
     * 'term', `term_id` is carried through so the row records the source term;
     * 'post' and 'user' leave it null.
     *
     * @param int[] $ids
     * @return array<int, array{value: string, display: string, term_id: ?int}>
     */
    private function resolve_targets( array $ids, string $resolve ): array {
        if ( empty( $ids ) ) {
            return [];
        }

        global $wpdb;
        $ids_placeholders = implode( ', ', array_fill( 0, count( $ids ), '%d' ) );

        // term_id is globally unique in wp_terms, so no taxonomy join is needed.
        switch ( $resolve ) {
            case 'post':
                $sql      = "SELECT ID AS id, post_title AS label FROM {$wpdb->posts} WHERE ID IN ({$ids_placeholders}) AND post_status IN ('" . implode( "', '", self::LABEL_STATUSES ) . "')";
                $is_term  = false;
                break;
            case 'user':
                $sql      = "SELECT ID AS id, display_name AS label FROM {$wpdb->users} WHERE ID IN ({$ids_placeholders})";
                $is_term  = false;
                break;
            case 'term':
                $sql      = "SELECT term_id AS id, name AS label FROM {$wpdb->terms} WHERE term_id IN ({$ids_placeholders})";
                $is_term  = true;
                break;
            default:
                return [];
        }

        // phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber -- table names come from $wpdb; IN () lists are generated %d/%s placeholders; the column name is allowlisted; all values are prepared.
        $records = $this->read( $wpdb->prepare( $sql, $ids ) );
        // phpcs:enable

        $map = [];
        foreach ( $records as $r ) {
            $id    = (int) $r['id'];
            $label = (string) $r['label'];
            $map[ $id ] = [
                'value'   => (string) $id,
                'display' => self::column_text( $label !== '' ? $label : (string) $id ),
                'term_id' => $is_term ? $id : null,
            ];
        }
        return $map;
    }

    /**
     * Per-object gatherer for an ID-resolved meta facet (incremental path).
     *
     * @return array<int, array<string, mixed>>
     */
    private function rows_from_meta_resolved( int $object_id, string $object_type, string $facet_name, string $meta_key, string $resolve ): array {
        $ids = [];
        foreach ( (array) get_post_meta( $object_id, $meta_key, false ) as $value ) {
            $ids = array_merge( $ids, $this->extract_ids( $value ) );
        }
        $ids = array_values( array_unique( $ids ) );
        if ( empty( $ids ) ) {
            return [];
        }

        $map  = $this->resolve_targets( $ids, $resolve );
        $rows = [];
        foreach ( $ids as $id ) {
            if ( ! isset( $map[ $id ] ) ) {
                continue;
            }
            $rows[] = [
                'object_id'     => $object_id,
                'object_type'   => $object_type,
                'facet_name'    => $facet_name,
                'facet_source'  => $meta_key,
                'facet_value'   => $map[ $id ]['value'],
                'facet_display' => $map[ $id ]['display'],
                'facet_numeric' => null,
                'term_id'       => $map[ $id ]['term_id'],
                'parent_id'     => null,
                'depth'         => 0,
            ];
        }
        return $rows;
    }

    /**
     * Bulk gatherer for an ID-resolved meta facet. Collects every target ID
     * across the batch, resolves them in one query, then builds rows — same
     * one-query-per-facet-per-batch shape as bulk_rows_from_taxonomy().
     *
     * @param int[] $post_ids
     * @return array<int, array<string, mixed>>
     */
    private function bulk_rows_from_meta_resolved( array $post_ids, string $facet_name, string $meta_key, string $resolve ): array {
        global $wpdb;
        $ids_placeholders = implode( ', ', array_fill( 0, count( $post_ids ), '%d' ) );

        // phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber -- table names come from $wpdb; IN () lists are generated %d/%s placeholders; the column name is allowlisted; all values are prepared.
        $records = $this->read( $wpdb->prepare(
            "SELECT post_id, meta_value
             FROM {$wpdb->postmeta}
             WHERE meta_key = %s
             AND post_id IN ({$ids_placeholders})",
            array_merge( [ $meta_key ], $post_ids )
        ) );
        // phpcs:enable

        if ( empty( $records ) ) {
            return [];
        }

        // First pass: decode each post's referenced IDs and collect the union.
        $by_post = [];
        $targets = [];
        foreach ( $records as $r ) {
            $ids = $this->extract_ids( maybe_unserialize( (string) $r['meta_value'] ) );
            if ( empty( $ids ) ) {
                continue;
            }
            // One choice per meta row, or all in one: both are how fields store several.
            $pid             = (int) $r['post_id'];
            $by_post[ $pid ] = array_values( array_unique( array_merge( $by_post[ $pid ] ?? [], $ids ) ) );
            foreach ( $ids as $id ) {
                $targets[ $id ] = true;
            }
        }
        if ( empty( $targets ) ) {
            return [];
        }

        $map = $this->resolve_targets( array_keys( $targets ), $resolve );

        $rows = [];
        foreach ( $by_post as $pid => $ids ) {
            foreach ( $ids as $id ) {
                if ( ! isset( $map[ $id ] ) ) {
                    continue;
                }
                $rows[] = [
                    'object_id'     => $pid,
                    'object_type'   => 'post',
                    'facet_name'    => $facet_name,
                    'facet_source'  => $meta_key,
                    'facet_value'   => $map[ $id ]['value'],
                    'facet_display' => $map[ $id ]['display'],
                    'facet_numeric' => null,
                    'term_id'       => $map[ $id ]['term_id'],
                    'parent_id'     => null,
                    'depth'         => 0,
                ];
            }
        }
        return $rows;
    }

    /**
     * Normalize a decoded meta value into facet value/numeric tuples.
     *
     * A scalar yields one tuple. A (serialized) array — ACF checkbox and
     * multi-select store these — yields one tuple per scalar element, so each
     * selected option becomes its own index row / bucket. Empty strings are
     * dropped; non-scalar elements are skipped — that includes nested
     * arrays/objects and ID arrays needing name resolution (ACF taxonomy /
     * relationship / post_object), which are a separate deferred adapter.
     *
     * Both meta gatherers funnel through here so incremental (per-object) and
     * bulk reindex emit identical rows. The bulk path passes the
     * maybe_unserialize()'d value; the per-object path passes the value
     * get_post_meta() already auto-decoded.
     *
     * @return array<int, array{value: string, numeric: float|null}>
     */
    public function normalize_meta_values( mixed $decoded, bool $is_date = false ): array {
        $items = is_array( $decoded ) ? $decoded : [ $decoded ];

        $out = [];
        foreach ( $items as $item ) {
            if ( ! is_scalar( $item ) ) {
                continue;
            }
            $string = (string) $item;
            if ( $string === '' ) {
                continue;
            }
            $out[] = [
                'value'   => self::column_text( $string ),
                'numeric' => $this->resolve_numeric( $string, $is_date ),
            ];
        }
        return $out;
    }

    /**
     * Resolve a string value to a numeric for `facet_numeric`.
     *
     * Numeric strings convert directly. Date strings (when $is_date) convert
     * via strtotime() to a Unix epoch: `Date Range` facets store epoch seconds
     * so the existing range resolver path works unchanged. Unparseable dates
     * return null so a single bad row doesn't poison the index.
     */
    private function resolve_numeric( string $value, bool $is_date ): ?float {
        if ( $is_date ) {
            // ACF date_picker stores a compact Ymd string (e.g. 20260528) — a
            // valid integer that would otherwise pass through as a raw number
            // and mis-scale the range. Parse it as a calendar date first,
            // validated by round-trip so an out-of-range value (e.g. 20261345)
            // falls through to the numeric path rather than silently rolling
            // over. A genuine epoch is ~10 digits, so the 8-digit gate keeps
            // real timestamps on the passthrough below.
            if ( ctype_digit( $value ) && strlen( $value ) === 8 ) {
                $dt     = \DateTime::createFromFormat( '!Ymd', $value, new \DateTimeZone( 'UTC' ) );
                $errors = \DateTime::getLastErrors();
                $clean  = $errors === false || ( empty( $errors['warning_count'] ) && empty( $errors['error_count'] ) );
                if ( $dt !== false && $clean && $dt->format( 'Ymd' ) === $value ) {
                    return (float) $dt->getTimestamp();
                }
            }
            // Existing epochs / unix timestamps pass through.
            if ( is_numeric( $value ) ) {
                return (float) $value;
            }
            // date_time_picker (Y-m-d H:i:s) and other parseable date strings.
            $ts = strtotime( $value );
            return $ts === false ? null : (float) $ts;
        }
        return is_numeric( $value ) ? (float) $value : null;
    }

    /**
     * Every term's parent and depth in one taxonomy, in a single query.
     *
     * @return array<int, array{parent: int, depth: int}>
     */
    private function build_term_tree( string $taxonomy ): array {
        global $wpdb;

        $rows = $this->read( $wpdb->prepare(
            "SELECT tt.term_id, tt.parent
             FROM {$wpdb->term_taxonomy} tt
             WHERE tt.taxonomy = %s",
            $taxonomy
        ) );

        if ( empty( $rows ) ) {
            return [];
        }

        $parents = [];
        foreach ( $rows as $r ) {
            $parents[ (int) $r['term_id'] ] = (int) $r['parent'];
        }

        $tree = [];
        foreach ( $parents as $term_id => $parent ) {
            $depth   = 0;
            $current = $term_id;
            $guard   = 0;
            while ( ! empty( $parents[ $current ] ) && $guard < 20 ) {
                $current = $parents[ $current ];
                $depth++;
                $guard++;
            }
            $tree[ $term_id ] = [ 'parent' => $parent, 'depth' => $depth ];
        }
        return $tree;
    }

    /**
     * Insert rows, many at a time.
     *
     * @param array<int, array<string, mixed>> $rows
     * @param Transaction|null                 $transaction The one they are part of.
     * @return int Rows the database refused.
     */
    private function bulk_insert( array $rows, ?Transaction $transaction = null ): int {
        $refused = 0;
        foreach ( array_chunk( $rows, self::INSERT_CHUNK ) as $chunk ) {
            if ( $this->insert_rows( $chunk, $transaction ) ) {
                continue;
            }
            // One row it won't take makes the database refuse them all. Send
            // them one by one, so only that row is lost.
            foreach ( $chunk as $row ) {
                $refused += $this->insert_rows( [ $row ], $transaction ) ? 0 : 1;
            }
        }
        return $refused;
    }

    /**
     * One INSERT.
     *
     * wpdb::prepare can't emit NULL via %d/%s, so we build per-row placeholders
     * dynamically: numeric/term/parent columns become either a typed
     * placeholder or the literal `NULL`, and we only push their values into
     * the params array when they're non-null.
     *
     * @param array<int, array<string, mixed>> $rows
     */
    private function insert_rows( array $rows, ?Transaction $transaction ): bool {
        global $wpdb;
        $table = $wpdb->prefix . Activator::TABLE;

        // Fill in defaults so visual_dna_row's narrow shape coexists with the
        // full facet-row shape in the same INSERT.
        $defaults = [
            'object_type'   => 'post',
            'facet_source'  => '',
            'facet_value'   => '',
            'facet_display' => '',
            'facet_numeric' => null,
            'lab_l'         => null,
            'lab_a'         => null,
            'lab_b'         => null,
            'term_id'       => null,
            'parent_id'     => null,
            'depth'         => 0,
        ];

        $value_clauses = [];
        $params        = [];
        foreach ( $rows as $row ) {
            $row += $defaults;

            $value_clauses[] = sprintf(
                '(%%d, %%s, %%s, %%s, %%s, %%s, %s, %s, %s, %s, %s, %s, %%d)',
                $row['facet_numeric'] !== null ? '%f' : 'NULL',
                $row['lab_l']         !== null ? '%f' : 'NULL',
                $row['lab_a']         !== null ? '%f' : 'NULL',
                $row['lab_b']         !== null ? '%f' : 'NULL',
                $row['term_id']       !== null ? '%d' : 'NULL',
                $row['parent_id']     !== null ? '%d' : 'NULL'
            );

            $params[] = $row['object_id'];
            $params[] = $row['object_type'];
            $params[] = $row['facet_name'];
            $params[] = $row['facet_source'];
            $params[] = $row['facet_value'];
            $params[] = $row['facet_display'];
            if ( $row['facet_numeric'] !== null ) { $params[] = $row['facet_numeric']; }
            if ( $row['lab_l']         !== null ) { $params[] = $row['lab_l']; }
            if ( $row['lab_a']         !== null ) { $params[] = $row['lab_a']; }
            if ( $row['lab_b']         !== null ) { $params[] = $row['lab_b']; }
            if ( $row['term_id']       !== null ) { $params[] = $row['term_id']; }
            if ( $row['parent_id']     !== null ) { $params[] = $row['parent_id']; }
            $params[] = $row['depth'];
        }

        $sql = "INSERT INTO {$table}
                (object_id, object_type, facet_name, facet_source, facet_value, facet_display, facet_numeric, lab_l, lab_a, lab_b, term_id, parent_id, depth)
                VALUES " . implode( ', ', $value_clauses );

        // phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber -- table names come from $wpdb; IN () lists are generated %d/%s placeholders; the column name is allowlisted; all values are prepared.
        $inserted = $wpdb->query( $wpdb->prepare( $sql, $params ) ) !== false;
        // phpcs:enable
        if ( ! $inserted ) {
            $transaction?->check();
        }
        return $inserted;
    }

    /**
     * @return array<int, array<string, string>>
     */
    private function get_configured_facets(): array {
        $facets = get_option( self::OPTION_FACETS, [] );
        return is_array( $facets ) ? $facets : [];
    }

    /**
     * Names of the facets that show this taxonomy's terms.
     *
     * @return string[]
     */
    private function facets_reading( string $taxonomy ): array {
        return array_column( array_filter(
            $this->get_configured_facets(),
            static fn( $f ): bool => ( $f['kind'] ?? null ) === 'taxonomy' && ( $f['source'] ?? null ) === $taxonomy
        ), 'name' );
    }

    private function term_depth( \WP_Term $term, string $taxonomy ): int {
        $depth   = 0;
        $current = $term;
        while ( $current->parent && $depth < 20 ) {
            $parent = get_term( $current->parent, $taxonomy );
            if ( ! $parent || is_wp_error( $parent ) ) {
                break;
            }
            $current = $parent;
            $depth++;
        }
        return $depth;
    }

    /** wp_options key for the post types the admin turned indexing on for. */
    public const OPTION_POST_TYPES = 'hof_indexed_post_types';

    /** Indexed until the admin chooses otherwise. */
    public const DEFAULT_POST_TYPES = [ 'post', 'page', 'product' ];

    /**
     * The post types the admin chose (Settings → Post types), before any
     * developer filter. Falls back to the defaults until a choice is saved.
     *
     * @param mixed $saved The option, when the caller has read it itself.
     * @return string[]
     */
    public static function saved_post_types( mixed $saved = null ): array {
        $saved ??= get_option( self::OPTION_POST_TYPES, null );
        if ( ! is_array( $saved ) ) {
            return self::DEFAULT_POST_TYPES;
        }
        return array_values( array_unique( array_filter( array_map( 'strval', $saved ) ) ) );
    }

    /**
     * Post types eligible for indexing: the admin's choice, then the
     * `hof_indexed_post_types` filter. Shared by the indexer and the query
     * hook so the two can never disagree about what is indexed.
     *
     * @param mixed $saved The option, when the caller has read it itself.
     * @return string[]
     */
    public static function configured_post_types( mixed $saved = null ): array {
        /**
         * Filter post types eligible for HOF indexing.
         *
         * @param string[] $types
         */
        return array_values( array_unique( array_map( 'strval', (array) apply_filters( 'hof_indexed_post_types', self::saved_post_types( $saved ) ) ) ) );
    }

    /**
     * Those of these post types that are switched on right now. A rebuild goes
     * on for a while, and WordPress remembers the options from when its request
     * began, so this asks the database.
     *
     * @param string[] $types
     * @return string[]
     */
    private function still_on( array $types ): array {
        global $wpdb;
        $saved = $this->read( $wpdb->prepare( 'SELECT option_value FROM %i WHERE option_name = %s', $wpdb->options, self::OPTION_POST_TYPES ) );
        return array_values( array_intersect( $types, self::configured_post_types( $saved === [] ? null : maybe_unserialize( $saved[0]['option_value'] ) ) ) );
    }

    /**
     * @return string[]
     */
    public function indexed_post_types(): array {
        return self::configured_post_types();
    }

    /**
     * Post types to scan in SQL. An empty list would make `IN ()` a syntax
     * error, so it becomes one that matches nothing.
     *
     * @return string[]
     */
    private function scan_types(): array {
        $types = $this->indexed_post_types();
        return $types === [] ? [ '__hof_none__' ] : $types;
    }

    /**
     * Drop every index row belonging to objects of one post type, for when
     * indexing it is turned off. Other post types are untouched.
     */
    public function delete_post_type_rows( string $post_type ): void {
        global $wpdb;
        $table = $wpdb->prefix . Activator::TABLE;

        // phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber -- table names come from $wpdb; IN () lists are generated %d/%s placeholders; the column name is allowlisted; all values are prepared.
        $sql = $wpdb->prepare(
            "DELETE i FROM {$table} i
             INNER JOIN {$wpdb->posts} p ON p.ID = i.object_id
             WHERE i.object_type = 'post' AND p.post_type = %s",
            $post_type
        );
        $this->insist( static fn() => $wpdb->query( $sql ) );
        // phpcs:enable
        $this->bump_index_version();
    }

    // ── Background reindex (Action Scheduler, wp_cron fallback) ─────────────

    /**
     * Whether a chunked background reindex can run in this environment.
     *
     * Action Scheduler has its own async queue runner (loopback request +
     * WP-CLI), so it works even when WP-Cron is disabled. Raw wp_cron
     * scheduling only fires if WP-Cron is enabled. The REST layer asks this
     * before choosing the background path over the synchronous fallback.
     */
    public function can_run_background(): bool {
        if ( function_exists( 'as_enqueue_async_action' ) ) {
            return true;
        }
        return ! ( defined( 'DISABLE_WP_CRON' ) && DISABLE_WP_CRON );
    }

    /**
     * Schedule one chunk of the named job to run as soon as the queue allows.
     *
     * Prefers Action Scheduler's async queue — it retries, surfaces in
     * Tools → Scheduled Actions, and doesn't wait on site traffic to tick
     * wp_cron. Falls back to a +1s single wp_cron event when AS isn't loaded.
     *
     * Args are passed as a positional list (`[ $job_id ]`) so the same
     * run_background_chunk( string $job_id ) callback receives the id under
     * either scheduler — AS and wp_cron both spread the args array onto the
     * action callback.
     */
    private function schedule_chunk( string $job_id ): void {
        if ( function_exists( 'as_enqueue_async_action' ) ) {
            // A run the admin screen did leaves the planned one waiting. Ask for
            // that status alone: as_has_scheduled_action() would also find the
            // run this call comes from, and the job would end here.
            $waiting = as_get_scheduled_actions( [
                'hook'     => self::BACKGROUND_HOOK,
                'args'     => [ $job_id ],
                'group'    => self::AS_GROUP,
                'status'   => \ActionScheduler_Store::STATUS_PENDING,
                'per_page' => 1,
            ], 'ids' );
            if ( $waiting === [] ) {
                as_enqueue_async_action( self::BACKGROUND_HOOK, [ $job_id ], self::AS_GROUP );
            }
            return;
        }
        wp_schedule_single_event( time() + 1, self::BACKGROUND_HOOK, [ $job_id ] );
    }

    /**
     * Drop whatever a background job still had planned: another one replaces
     * it, or the plugin is switched off. Its chunks carry a job id, so they are
     * cancelled by hook alone; asking for empty arguments would match none.
     */
    public static function cancel_background_job(): void {
        if ( function_exists( 'as_unschedule_all_actions' ) ) {
            as_unschedule_all_actions( self::BACKGROUND_HOOK );
        }
        wp_unschedule_hook( self::BACKGROUND_HOOK );

        $job = get_option( self::BACKGROUND_STATE_OPTION, [] );
        if ( is_array( $job ) && ! empty( $job['running'] ) ) {
            update_option( self::BACKGROUND_STATE_OPTION, [ 'running' => false ] + $job, false );
        }
    }

    /**
     * Queue a full reindex to run in the background, in chunks.
     *
     * Rows are replaced batch by batch, so the store keeps filtering on what it
     * had until a product's turn comes.
     *
     * Returns an array describing the queued job so the REST layer can report
     * it back to the admin polling UI.
     *
     * @return array{job_id: string, total: int, chunks: int, chunk_size: int, started_at: int}
     */
    public function queue_reindex_all( int $chunk_size = self::BACKGROUND_CHUNK ): array {
        return $this->schedule_job( $this->start_full_job( max( 50, min( 2000, $chunk_size ) ) ) );
    }

    /**
     * Queue a background index for just these post types, for when indexing
     * one is switched on. The rest of the index is left alone.
     *
     * Returns null when another job is already running, since two jobs would
     * fight over the one progress record; the caller should try again later.
     *
     * @param string[] $types
     * @return array{job_id: string, total: int, chunks: int, chunk_size: int, started_at: int, types: string[]}|null
     */
    public function queue_reindex_types( array $types, int $chunk_size = self::BACKGROUND_CHUNK ): ?array {
        $types = array_values( array_unique( array_filter( array_map( 'strval', $types ) ) ) );
        if ( $types === [] || $this->background_state()['running'] ) {
            return null;
        }
        $job = $this->start_job( $types, max( 50, min( 2000, $chunk_size ) ), [ 'types' => $types ] );
        return $this->schedule_job( $job ) + [ 'types' => $types ];
    }

    /**
     * Begin a rebuild of everything. The finished job vouches for the facets it
     * started with; until then the index counts as built for what it was.
     *
     * @return array<string, mixed>
     */
    private function start_full_job( int $chunk_size ): array {
        return $this->start_job( $this->scan_types(), $chunk_size, [ 'built_for' => self::signatures( $this->get_configured_facets() ) ] );
    }

    /**
     * Count the work and open a new progress record.
     *
     * @param string[]             $types Post types to walk.
     * @param array<string, mixed> $scope `built_for` on a full job, `types` on one for new post types.
     * @return array<string, mixed>
     */
    private function start_job( array $types, int $chunk_size, array $scope ): array {
        global $wpdb;
        self::cancel_background_job();

        $types_in = implode( ', ', array_fill( 0, count( $types ), '%s' ) );
        // phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber -- the IN () list is generated %s placeholders; every value is prepared.
        $total = (int) $wpdb->get_var( $wpdb->prepare(
            "SELECT COUNT(*) FROM %i WHERE post_status = 'publish' AND post_type IN ({$types_in})",
            array_merge( [ $wpdb->posts ], $types )
        ) );
        // phpcs:enable

        $job = $scope + [
            'job_id'      => wp_generate_uuid4(),
            'total'       => $total,
            'chunks'      => (int) ceil( $total / $chunk_size ),
            'chunk_size'  => $chunk_size,
            'done_posts'  => 0,
            'done_chunks' => 0,
            'last_id'     => 0,
            'refused'     => 0,
            'started_at'  => time(),
            'updated_at'  => time(),
            'finished_at' => null,
            'running'     => true,
        ];
        update_option( self::BACKGROUND_STATE_OPTION, $job, false );
        return $job;
    }

    /**
     * Hand a new job to the scheduler, or finish it here when there is nothing
     * to index. If that was only a count that failed, the job goes on from here.
     *
     * @param array<string, mixed> $job
     * @return array{job_id: string, total: int, chunks: int, chunk_size: int, started_at: int}
     */
    private function schedule_job( array $job ): array {
        if ( $job['total'] > 0 ) {
            $this->schedule_chunk( $job['job_id'] );
        } else {
            $this->run_background_chunk( $job['job_id'] );
        }
        return array_intersect_key( $job, array_flip( [ 'job_id', 'total', 'chunks', 'chunk_size', 'started_at' ] ) );
    }

    /**
     * Move the job along when nothing else does.
     *
     * Background work starts with the site calling itself, and many hosts block
     * that: the job would wait at 0% and then count as stopped. An open admin
     * screen asks for the progress every few seconds, so that request does the
     * work instead. Two runs at once are harmless: rows are replaced, and the
     * job record says which batch comes next.
     */
    public function nudge_background_job(): void {
        $job  = (array) get_option( self::BACKGROUND_STATE_OPTION, [] );
        $idle = time() - (int) ( $job['updated_at'] ?? 0 );
        if ( empty( $job['running'] ) || $idle < ( empty( $job['nudged'] ) ? self::NUDGE_AFTER : 2 ) || $idle > self::JOB_TIMEOUT ) {
            return;
        }
        // A batch that ends the request every time must not take this screen
        // down with it: two tries, then the job is left to time out.
        $tries = ( $job['nudged_at'] ?? null ) === $job['last_id'] ? (int) $job['nudged'] + 1 : 1;
        if ( $tries > 2 || ! $this->save_job( [ 'nudged' => $tries, 'nudged_at' => $job['last_id'] ] + $job ) ) {
            return;
        }
        $this->run_background_chunk( (string) $job['job_id'], 4.0 );
    }

    /**
     * Scheduler callback: work through the job for a few seconds, then schedule
     * the rest. A site without Action Scheduler gets one run per visit, so one
     * chunk per run would take a day over a big catalog.
     *
     * @param float|null $seconds How long to keep going, or null for the usual time.
     */
    public function run_background_chunk( string $job_id, ?float $seconds = null ): void {
        $job = (array) get_option( self::BACKGROUND_STATE_OPTION, [] );
        if ( ( $job['job_id'] ?? '' ) !== $job_id || empty( $job['running'] ) ) {
            return; // A newer job replaced this one, or it is over.
        }
        if ( $seconds === null ) {
            unset( $job['nudged'] ); // The scheduler works after all.
        }
        // Reading pictures keeps the processor busy. PHP adds that up over the
        // whole request, and a scheduler can do several runs in one.
        $limit = (int) ini_get( 'max_execution_time' );
        if ( $limit > 0 && function_exists( 'set_time_limit' ) ) {
            @set_time_limit( $limit ); // Counts from zero again.
        }

        /**
         * Filter how many seconds one background run keeps indexing before it
         * schedules the next. Lower it on a host that stops requests early.
         *
         * @param float $seconds
         */
        $until = microtime( true ) + min( $seconds ?? INF, (float) apply_filters( 'hof_reindex_run_seconds', self::RUN_SECONDS ) );
        try {
            do {
                $job = $this->run_chunk( $job, $until );
                if ( ! $this->save_job( $job ) ) {
                    return;
                }
            } while ( $job['running'] && microtime( true ) < $until );
        } catch ( \Throwable $e ) {
            // What is done is right, and the rest is as it was. The Indexer screen says why it stopped.
            $this->save_job( $this->stopped( $job, $e->getMessage() ) );
            return;
        }

        if ( $job['running'] ) {
            $this->schedule_chunk( $job_id );
        }
    }

    /**
     * Index the job's next batch of posts and return the job as it then stands.
     *
     * @param array<string, mixed> $job
     * @param float                $until When to stop reading pictures, as microtime().
     * @return array<string, mixed>
     */
    private function run_chunk( array $job, float $until ): array {
        global $wpdb;
        $facets = $this->get_configured_facets();
        if ( isset( $job['built_for'] ) ) {
            // Facets can change while a job runs. It vouches only for those
            // that read the same thing in every chunk.
            $job['built_for'] = array_intersect_assoc( (array) $job['built_for'], self::signatures( $facets ) );
        }

        // A job for new post types walks only those; a full one whatever is indexed.
        $types = $this->still_on( ! empty( $job['types'] ) ? (array) $job['types'] : $this->indexed_post_types() );
        if ( $types === [] ) {
            return $this->finished( $job );
        }
        $types_in = implode( ', ', array_fill( 0, count( $types ), '%s' ) );
        $size     = (int) ( $job['chunk_size'] ?? self::BACKGROUND_CHUNK );
        // Keyset pagination beats LIMIT/OFFSET at scale (no growing offset cost).
        // phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber -- the IN () list is generated %s placeholders; every value is prepared.
        $post_ids = $this->ids( $wpdb->prepare(
            "SELECT ID FROM %i
             WHERE post_status = 'publish' AND post_type IN ({$types_in}) AND ID > %d
             ORDER BY ID ASC
             LIMIT %d",
            array_merge( [ $wpdb->posts ], $types, [ (int) ( $job['last_id'] ?? 0 ), $size ] )
        ) );
        // phpcs:enable

        // Colors come out of image files, which is slow: do it before the lock.
        $colors = $this->read_colors( $post_ids, $until );
        if ( $colors !== [] ) {
            $job['refused']     = (int) ( $job['refused'] ?? 0 ) + $this->replace_rows( $colors, $facets );
            $job['done_posts']  = (int) $job['done_posts'] + count( $colors );
            $job['done_chunks'] = (int) $job['done_chunks'] + 1;
            $job['last_id']     = array_key_last( $colors );
            // Switched off while the batch was being written: its rows have to go again.
            foreach ( array_diff( $types, $this->still_on( $types ) ) as $type ) {
                $this->delete_post_type_rows( $type );
            }
        }
        $job['updated_at'] = time();

        return count( $post_ids ) < $size && count( $colors ) === count( $post_ids ) ? $this->finished( $job ) : $job;
    }

    /**
     * Tidy up after the last chunk and close the job. A full one also vouches
     * for the facets it was started with.
     *
     * @param array<string, mixed> $job
     * @return array<string, mixed>
     */
    private function finished( array $job ): array {
        if ( isset( $job['built_for'] ) ) {
            $this->sweep();
            $this->set_built_for( (array) $job['built_for'] );
        }
        $this->note_post_types();
        $job['running']     = false;
        $job['finished_at'] = time();
        if ( ! empty( $job['refused'] ) ) {
            $job['error'] = sprintf(
                /* translators: %s: number of values */
                _n( 'Done, but the database refused %s value.', 'Done, but the database refused %s values.', (int) $job['refused'], 'hooked-on-facets' ),
                number_format_i18n( (int) $job['refused'] )
            );
        }
        return $job;
    }

    /**
     * The job after something went wrong.
     *
     * @param array<string, mixed> $job
     * @return array<string, mixed>
     */
    private function stopped( array $job, string $reason ): array {
        return [
            'running' => false,
            /* translators: %s: technical error message */
            'error'   => sprintf( __( 'The last reindex stopped before it was done: %s', 'hooked-on-facets' ), $reason ),
        ] + $job;
    }

    /**
     * Store a job's progress, unless another job has taken its place since.
     * Another request may have written the record, so this looks past the copy
     * this request keeps.
     *
     * @param array<string, mixed> $job
     */
    private function save_job( array $job ): bool {
        wp_cache_delete( self::BACKGROUND_STATE_OPTION, 'options' );
        $stored = (array) get_option( self::BACKGROUND_STATE_OPTION, [] );
        if ( ( $stored['job_id'] ?? '' ) !== $job['job_id'] || empty( $stored['running'] ) ) {
            return false;
        }
        update_option( self::BACKGROUND_STATE_OPTION, $job, false );
        return true;
    }

    /**
     * The current or last rebuild. One that hasn't moved for ten minutes ran
     * out of memory or time, which nothing can report, so it no longer counts
     * as running and a new one can start.
     *
     * @return array{job_id: ?string, total: int, done_posts: int, chunks: int,
     *               done_chunks: int, started_at: ?int, finished_at: ?int,
     *               running: bool, percent: float, error: string}
     */
    public function background_state(): array {
        $raw     = (array) get_option( self::BACKGROUND_STATE_OPTION, [] );
        $total   = (int) ( $raw['total'] ?? 0 );
        $done    = (int) ( $raw['done_posts'] ?? 0 );
        $running = ! empty( $raw['running'] );
        $error   = (string) ( $raw['error'] ?? '' );
        if ( $running && time() - (int) ( $raw['updated_at'] ?? $raw['started_at'] ?? 0 ) > self::JOB_TIMEOUT ) {
            $running = false;
            $error   = __( 'The last reindex stopped before it was done. Your site still shows the earlier results for the rest.', 'hooked-on-facets' );
        }
        return [
            'job_id'      => isset( $raw['job_id'] )      ? (string) $raw['job_id'] : null,
            'total'       => $total,
            'done_posts'  => $done,
            'chunks'      => (int) ( $raw['chunks']      ?? 0 ),
            'done_chunks' => (int) ( $raw['done_chunks'] ?? 0 ),
            'started_at'  => isset( $raw['started_at'] )  ? (int) $raw['started_at']  : null,
            'finished_at' => isset( $raw['finished_at'] ) ? (int) $raw['finished_at'] : null,
            'running'     => $running,
            'percent'     => $total > 0 ? min( 100.0, round( ( $done / $total ) * 100, 1 ) ) : 0.0,
            'error'       => $error,
        ];
    }
}
