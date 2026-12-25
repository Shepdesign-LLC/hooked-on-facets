<?php
/**
 * Keeps the labels of a relationship facet in step with the posts they name.
 *
 * Such a field stores the IDs of other posts, and the index shows shoppers
 * their titles. Those posts are saved without the products that point to them,
 * so nothing else would notice that a title may no longer be shown, may be
 * shown now, or has changed.
 *
 * @package HookedOnFacets\Index
 */

declare(strict_types=1);

namespace HookedOnFacets\Index;

use HookedOnFacets\Activator;
use HookedOnFacets\Contracts\Bootable;
use HookedOnFacets\Indexer;

defined( 'ABSPATH' ) || exit;

final class ReferencedPosts implements Bootable {

    /**
     * Status of a post that was only just made, by code or in the editor.
     * Nothing points to it yet, and looking anyway would cost an import one
     * search for each. WooCommerce's `importing` isn't one of these: other
     * products in the file can point to such a placeholder.
     */
    private const JUST_MADE = [ 'new', 'auto-draft' ];

    public function __construct( private readonly Indexer $indexer ) {}

    public function register_hooks(): void {
        add_action( 'transition_post_status', [ $this, 'on_status_change' ], 10, 3 );
        add_action( 'post_updated', [ $this, 'on_post_updated' ], 10, 3 );
        add_action( 'attachment_updated', [ $this, 'on_attachment_updated' ], 10, 3 );
        add_action( 'deleted_post', [ $this, 'on_post_deleted' ], 10, 1 );
    }

    public function on_status_change( string $new, string $old, \WP_Post $post ): void {
        $shown = in_array( $new, Indexer::LABEL_STATUSES, true );
        if ( $shown === in_array( $old, Indexer::LABEL_STATUSES, true ) || in_array( $old, self::JUST_MADE, true ) ) {
            return;
        }
        if ( $shown ) {
            $this->offer( $post->ID );
        } else {
            $this->change_rows( $post->ID, null );
        }
    }

    public function on_post_updated( int $post_id, \WP_Post $after, \WP_Post $before ): void {
        if ( $after->post_title !== $before->post_title && in_array( $after->post_status, Indexer::LABEL_STATUSES, true ) ) {
            $this->change_rows( $post_id, [ 'facet_display' => Indexer::column_text( $after->post_title !== '' ? $after->post_title : (string) $post_id ) ] );
        }
    }

    /** WordPress announces no change of status for a file. */
    public function on_attachment_updated( int $post_id, \WP_Post $after, \WP_Post $before ): void {
        $this->on_status_change( $after->post_status, $before->post_status, $after );
        $this->on_post_updated( $post_id, $after, $before );
    }

    public function on_post_deleted( int $post_id ): void {
        $this->change_rows( $post_id, null );
    }

    /**
     * The facets that show titles of posts, and the field each one reads. They
     * come from an option that is always loaded, so a store without one pays no
     * query to find out.
     *
     * @return array<string, string> facet name => meta key
     */
    private function facets(): array {
        return array_column( array_filter(
            (array) get_option( Indexer::OPTION_FACETS, [] ),
            static fn( $f ): bool => is_array( $f ) && ( $f['kind'] ?? '' ) === 'meta' && ( $f['settings']['resolve'] ?? '' ) === 'post'
        ), 'source', 'name' );
    }

    /**
     * Change every row that names this post, or remove them.
     *
     * @param array<string, string>|null $values New values by column, or null to remove the rows.
     */
    private function change_rows( int $post_id, ?array $values ): void {
        global $wpdb;
        $changed = 0;
        foreach ( array_keys( $this->facets() ) as $facet ) {
            $table    = $wpdb->prefix . Activator::TABLE;
            $rows     = [ 'facet_name' => (string) $facet, 'facet_value' => (string) $post_id ];
            $changed += (int) $this->indexer->insist( static fn() => $values === null ? $wpdb->delete( $table, $rows ) : $wpdb->update( $table, $values, $rows ) );
        }
        if ( $changed > 0 ) {
            $this->indexer->bump_index_version();
        }
    }

    /**
     * Take back the titles of unpublished posts that earlier versions lent.
     *
     * @throws \RuntimeException When the database can't do it now.
     */
    public function forget_unpublished(): void {
        global $wpdb;
        $statuses = "'" . implode( "', '", Indexer::LABEL_STATUSES ) . "'";
        foreach ( array_keys( $this->facets() ) as $facet ) {
            // phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- the statuses are our own constant.
            $sql = $wpdb->prepare(
                "DELETE i FROM %i i
                 LEFT JOIN %i p ON p.ID = CAST( i.facet_value AS UNSIGNED ) AND p.post_status IN ({$statuses})
                 WHERE i.facet_name = %s AND p.ID IS NULL",
                $wpdb->prefix . Activator::TABLE,
                $wpdb->posts,
                (string) $facet
            );
            // phpcs:enable
            Transaction::run( static fn( Transaction $transaction ) => $transaction->query( $sql ) );
            $this->indexer->bump_index_version();
        }
    }

    /**
     * Give whatever points to this post its row. A field holds one ID, several
     * with commas, or a serialized list of strings or numbers. A number can
     * also be a position in such a list; that only costs a look too many.
     *
     * The first LIKE is for speed: it lets MySQL start from the few values that
     * can match instead of from every post, a third of the time among 100,000.
     */
    private function offer( int $post_id ): void {
        global $wpdb;
        foreach ( array_unique( $this->facets() ) as $meta_key ) {
            $objects = $wpdb->get_col( $wpdb->prepare(
                "SELECT DISTINCT m.post_id FROM %i m
                 INNER JOIN %i p ON p.ID = m.post_id AND p.post_status = 'publish'
                 WHERE m.meta_key = %s
                 AND m.meta_value LIKE %s
                 AND ( FIND_IN_SET( %d, REPLACE( m.meta_value, ' ', '' ) ) OR m.meta_value LIKE %s OR m.meta_value LIKE %s )
                 LIMIT %d",
                $wpdb->postmeta,
                $wpdb->posts,
                $meta_key,
                "%{$post_id}%",
                $post_id,
                "%\"{$post_id}\"%",
                "%i:{$post_id};%",
                Indexer::ON_THE_SPOT + 1
            ) );
            $this->indexer->reindex_objects( array_map( 'intval', $objects ), 'meta', $meta_key );
        }
    }
}
