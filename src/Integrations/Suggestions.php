<?php
/**
 * The facets a source integration proposes for this site.
 *
 * WooCommerce, ACF, Meta Box and Pods each know which fields exist. What they
 * share is here: when the site already has a facet, and which post type a
 * custom field belongs to. The first rule is netNewSuggestions() in
 * admin/src/lib/facets.js, so the server and the admin always agree on it.
 *
 * @package HookedOnFacets\Integrations
 */

declare(strict_types=1);

namespace HookedOnFacets\Integrations;

use HookedOnFacets\Indexer;

defined( 'ABSPATH' ) || exit;

final class Suggestions {

    /** @var array<string, true> Slugs and sources that have a facet, or a suggestion. */
    private array $taken = [];

    /** @var array<int, array<string, mixed>> */
    private array $new = [];

    /**
     * @param array<int, mixed> $existing Currently configured facets.
     */
    public function __construct( array $existing ) {
        foreach ( array_filter( $existing, 'is_array' ) as $facet ) {
            $this->take( $facet );
        }
    }

    /**
     * Whether there already is a facet with this slug, or one that reads the
     * same source under another slug.
     *
     * @param array<string, mixed> $facet
     */
    public function covers( array $facet ): bool {
        return array_intersect_key( $this->taken, self::keys( $facet ) ) !== [];
    }

    /**
     * @param array<string, mixed> $facet
     */
    public function add( array $facet ): void {
        $this->take( $facet );
        $this->new[] = $facet;
    }

    /**
     * Propose a custom field, unless it is covered or nobody has filled it in.
     * The post type has to be on it: the editor lists sources per post type, so
     * without one the admin would have to choose it and start over.
     *
     * A field in a group of a group can have a name too long for a slug.
     *
     * @param array<string, mixed> $facet
     */
    public function add_field( array $facet ): void {
        $name = (string) $facet['name'];
        if ( strlen( $name ) > Indexer::MAX_SLUG ) {
            $facet['name'] = substr( $name, 0, Indexer::MAX_SLUG - 7 ) . '_' . substr( md5( $name ), 0, 6 );
        }
        if ( $this->covers( $facet ) ) {
            return;
        }
        $post_type = self::post_type_of( $facet );
        if ( $post_type !== '' ) {
            $this->add( $facet + [ 'post_type' => $post_type ] );
        }
    }

    /**
     * @return array<int, array<string, mixed>> Only the new ones, in the order they were added.
     */
    public function all(): array {
        return $this->new;
    }

    /**
     * @param array<string, mixed> $facet
     */
    private function take( array $facet ): void {
        $this->taken += self::keys( $facet );
    }

    /**
     * What a facet occupies: its slug, and its source if it reads one.
     *
     * @param array<string, mixed> $facet
     * @return array<string, true>
     */
    private static function keys( array $facet ): array {
        $name   = (string) ( $facet['name'] ?? '' );
        $source = (string) ( $facet['source'] ?? '' );
        $keys   = [];
        if ( $name !== '' ) {
            $keys[ 'name:' . $name ] = true;
        }
        if ( $source !== '' ) {
            // Facets saved by the first versions have no kind; they read taxonomies.
            $keys[ ( $facet['kind'] ?? 'taxonomy' ) . ':' . $source ] = true;
        }
        return $keys;
    }

    /**
     * The post type to filter by a custom field, or '' when it has no values.
     *
     * @param array<string, mixed> $facet
     */
    private static function post_type_of( array $facet ): string {
        $source = (string) $facet['source'];
        if ( $facet['kind'] !== 'taxonomy' ) {
            return self::post_type_with_values( 'meta', $source );
        }

        $taxonomy = get_taxonomy( $source );
        if ( ! $taxonomy || (int) wp_count_terms( [ 'taxonomy' => $source, 'hide_empty' => true ] ) === 0 ) {
            return '';
        }
        $types = (array) $taxonomy->object_type;
        return count( $types ) > 1 ? self::post_type_with_values( 'taxonomy', $source ) : (string) reset( $types );
    }

    /**
     * Products, when any has a value: a field that posts have as well is there
     * to filter the shop. Otherwise the post type with the most values, first
     * among those that are indexed, since a facet works there at once.
     *
     * Only public ones count: ACF copies every value to the post's revisions.
     * It also saves an empty value for a field that was left blank.
     */
    private static function post_type_with_values( string $kind, string $source ): string {
        global $wpdb;

        // Every post that has a value, once for each.
        [ $posts, $of ] = $kind === 'taxonomy'
            ? [ '%i tt INNER JOIN %i tr ON tr.term_taxonomy_id = tt.term_taxonomy_id INNER JOIN %i p ON p.ID = tr.object_id WHERE tt.taxonomy = %s', [ $wpdb->term_taxonomy, $wpdb->term_relationships, $wpdb->posts, $source ] ]
            : [ "%i pm INNER JOIN %i p ON p.ID = pm.post_id WHERE pm.meta_key = %s AND pm.meta_value <> ''", [ $wpdb->postmeta, $wpdb->posts, $source ] ];

        $public  = array_diff( (array) get_post_types( [ 'public' => true ] ), [ 'attachment' ] );
        $indexed = array_intersect( $public, Indexer::configured_post_types() );

        foreach ( array_filter( [ array_intersect( $public, [ 'product' ] ), $indexed, array_diff( $public, $indexed ) ] ) as $types ) {
            $placeholders = implode( ', ', array_fill( 0, count( $types ), '%s' ) );
            // A single type needs no counting, and in a big shop the first value is found at once.
            $most_first   = count( $types ) > 1 ? 'GROUP BY p.post_type ORDER BY COUNT(*) DESC' : '';
            // phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber -- the tables and the IN () list are placeholders; all names and values are passed to prepare().
            $found = $wpdb->get_var( $wpdb->prepare(
                "SELECT p.post_type
                 FROM {$posts}
                   AND p.post_type IN ({$placeholders})
                 {$most_first}
                 LIMIT 1",
                ...$of,
                ...array_values( $types )
            ) );
            // phpcs:enable
            if ( $found !== null ) {
                return (string) $found;
            }
        }
        return '';
    }
}
