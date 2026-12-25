<?php
/**
 * Removes what earlier versions put into the index and nobody may see: rows of
 * drafts and private posts, and their titles as labels of a relationship facet.
 * The public filter route hands out whatever is in there.
 *
 * Happens once per site, by itself after an update. It leaves alone what the
 * index was built for, so no store is asked to rebuild. While it reads the index
 * anyway, it notes what facets of those versions don't say: which post types
 * they belong to.
 *
 * WordPress keeps the rules for filter addresses until somebody has them written
 * again, and those of earlier versions don't fit names in every script. So that
 * happens here too, for the next page in wp-admin.
 *
 * @package HookedOnFacets\Index
 */

declare(strict_types=1);

namespace HookedOnFacets\Index;

use HookedOnFacets\Contracts\Bootable;
use HookedOnFacets\Indexer;
use HookedOnFacets\Routing\PrettyUrls;

defined( 'ABSPATH' ) || exit;

final class Cleanup implements Bootable {

    /** wp_options key: this site's index has been cleaned. */
    public const DONE_OPTION = 'hof_index_swept';

    public function __construct(
        private readonly Indexer $indexer,
        private readonly ReferencedPosts $references,
    ) {}

    /** Late, because what is indexed can depend on post types that other plugins register. */
    public function register_hooks(): void {
        add_action( 'init', [ $this, 'maybe_run' ], 100 );
    }

    /**
     * Reads the whole index, so only a scheduled task or somebody who works in
     * wp-admin does it, never a visitor. Those can send forms to wp-admin too.
     */
    public function maybe_run(): void {
        $unseen = wp_doing_cron() || ( is_admin() && ! wp_doing_ajax() && current_user_can( 'edit_posts' ) );
        if ( ! $unseen || get_option( self::DONE_OPTION ) ) {
            return;
        }
        try {
            $this->indexer->sweep();
            $this->references->forget_unpublished();
            $this->indexer->note_post_types();
        } catch ( \RuntimeException ) {
            return; // The database is busy; the next request tries again.
        }
        if ( PrettyUrls::enabled() ) {
            update_option( PrettyUrls::FLUSH_FLAG, 1, false );
        }
        update_option( self::DONE_OPTION, 1, true );
    }
}
