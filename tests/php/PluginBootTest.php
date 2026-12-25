<?php
/**
 * @package HookedOnFacets\Tests
 */

declare(strict_types=1);

namespace HookedOnFacets\Tests;

use Brain\Monkey;
use Brain\Monkey\Functions;
use HookedOnFacets\Design\CustomCssMove;
use HookedOnFacets\Index\Cleanup;
use HookedOnFacets\Index\ReferencedPosts;
use HookedOnFacets\Indexer;
use HookedOnFacets\Plugin;
use HookedOnFacets\QueryHook;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * Boots the plugin as WordPress does. A class that is missing from the list of
 * services does nothing, and its own tests don't notice.
 */
final class PluginBootTest extends TestCase {

    protected function setUp(): void {
        parent::setUp();
        Monkey\setUp();
        Functions\when( 'add_shortcode' )->justReturn( null );
    }

    protected function tearDown(): void {
        // Other tests start with a plugin that is not booted.
        ( new \ReflectionProperty( Plugin::class, 'instance' ) )->setValue( null, null );
        Monkey\tearDown();
        parent::tearDown();
    }

    #[DataProvider( 'upkeep' )]
    public function test_the_index_is_looked_after( string $hook, string $callback ): void {
        Plugin::instance()->boot();

        self::assertNotFalse( has_action( $hook, "$callback()" ) );
    }

    /** @return array<string, array{0: string, 1: string}> */
    public static function upkeep(): array {
        return [
            'rows left by an older version' => [ 'init', Cleanup::class . '->maybe_run' ],
            'a title is published'          => [ 'transition_post_status', ReferencedPosts::class . '->on_status_change' ],
            'a title changes'               => [ 'post_updated', ReferencedPosts::class . '->on_post_updated' ],
            'the title of a file changes'   => [ 'attachment_updated', ReferencedPosts::class . '->on_attachment_updated' ],
            'a title is deleted'            => [ 'deleted_post', ReferencedPosts::class . '->on_post_deleted' ],
            'a post is saved'               => [ 'save_post', Indexer::class . '->on_post_save' ],
            'a post is deleted'             => [ 'deleted_post', Indexer::class . '->on_post_delete' ],
            'a post gets a category'        => [ 'set_object_terms', Indexer::class . '->on_object_terms_changed' ],
            'a post loses a category'       => [ 'deleted_term_relationships', Indexer::class . '->on_object_terms_removed' ],
            'a category changes'            => [ 'edited_term', Indexer::class . '->on_term_edited' ],
            'a category is about to go'     => [ 'pre_delete_term', Indexer::class . '->on_term_deleting' ],
            'a category is gone'            => [ 'delete_term', Indexer::class . '->on_term_deleted' ],
            'a product is new'              => [ 'woocommerce_new_product', Indexer::class . '->on_product_save' ],
            'a product is saved or sold'    => [ 'woocommerce_update_product', Indexer::class . '->on_product_save' ],
            'a planned sale starts'         => [ 'wc_product_start_scheduled_sale', Indexer::class . '->on_product_save' ],
            'a planned sale ends'           => [ 'wc_product_end_scheduled_sale', Indexer::class . '->on_product_save' ],
            'planned sales start late'      => [ 'wc_after_products_starting_sales', Indexer::class . '->on_sales_changed' ],
            'planned sales end late'        => [ 'wc_after_products_ending_sales', Indexer::class . '->on_sales_changed' ],
            'a reindex in the background'   => [ Indexer::BACKGROUND_HOOK, Indexer::class . '->run_background_chunk' ],
        ];
    }

    /** CSS saved in 2.0.0. WordPress registers the post type it goes to, and its filters, on init at 0 and 10. */
    public function test_saved_css_moves_to_wordpress(): void {
        Plugin::instance()->boot();

        self::assertSame( 20, has_action( 'init', CustomCssMove::class . '->move()' ) );
    }

    public function test_the_lists_on_a_page_follow_the_filters(): void {
        Plugin::instance()->boot();

        self::assertNotFalse( has_action( 'pre_get_posts', QueryHook::class . '->on_pre_get_posts()' ) );
        foreach ( [
            'query_loop_block_query_vars'               => 'on_block_loop',
            'render_block_core/post-template'           => 'on_block_drawn',
            'render_block_woocommerce/product-template' => 'on_block_drawn',
            'woocommerce_shortcode_products_query'      => 'on_products_shortcode',
            'shortcode_atts_products'                   => 'on_shortcode_atts',
            'do_shortcode_tag'                          => 'on_shortcode_drawn',
        ] as $hook => $method ) {
            self::assertNotFalse( has_filter( $hook, QueryHook::class . "->$method()" ), $hook );
        }
    }
}
