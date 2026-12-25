<?php
/**
 * @package HookedOnFacets\Tests
 */

declare(strict_types=1);

namespace HookedOnFacets\Tests;

use Brain\Monkey;
use HookedOnFacets\Filter\Resolver;
use HookedOnFacets\Indexer;
use HookedOnFacets\Tests\Support\IndexDatabase;
use HookedOnFacets\Tests\Support\SqliteWpdb;
use Mockery\Adapter\Phpunit\MockeryPHPUnitIntegration;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * The index holds copies: of a term's name, slug and place in the tree, and of
 * which products the shop lists. When the original changes, the copy has to
 * follow, or shoppers pick from a list that is no longer true.
 */
final class IndexerCatalogChangesTest extends TestCase {
    use IndexDatabase;
    use MockeryPHPUnitIntegration;

    private const OUTDOOR = 1;
    private const BOOTS   = 2;
    private const SALE    = 3;

    /** product_visibility terms, as WooCommerce names them. */
    private const VISIBILITY = [ 'exclude-from-catalog' => 91, 'exclude-from-search' => 92, 'outofstock' => 93 ];

    protected function setUp(): void {
        parent::setUp();
        Monkey\setUp();
        $this->boot_index_database();

        $this->options[ Indexer::OPTION_FACETS ] = [
            [ 'name' => 'category', 'kind' => 'taxonomy', 'source' => 'product_cat', 'display' => 'hierarchy' ],
        ];
        $this->db->term( self::OUTDOOR, 'outdoor', 'product_cat' );
        $this->db->term( self::BOOTS, 'boots', 'product_cat', self::OUTDOOR );
        $this->db->term( self::SALE, 'sale', 'product_cat' );
        foreach ( self::VISIBILITY as $name => $id ) {
            $this->db->term( $id, $name, 'product_visibility', 0, $name );
        }
        foreach ( [ 10, 11, 12 ] as $id ) {
            $this->db->post( $id );
            $this->db->file_under( $id, [ self::BOOTS ] );
        }
        ( new Indexer() )->reindex_all();
    }

    protected function tearDown(): void {
        unset( $GLOBALS['wpdb'] );
        Monkey\tearDown();
        parent::tearDown();
    }

    /** What a shopper finds under each category. */
    private function found(): array {
        return array_map( fn( $slug ) => $this->db->indexed( 'category', $slug ), [ 'outdoor' => 'outdoor', 'boots' => 'boots', 'footwear' => 'footwear', 'sale' => 'sale' ] );
    }

    /** The incremental path must leave the index exactly as a rebuild would. */
    private function assertSameAsRebuilt(): void {
        $sql  = 'SELECT object_id, facet_value, facet_display, parent_id, depth FROM wp_hof_index ORDER BY object_id, facet_value';
        $live = $this->db->get_results( $sql );
        ( new Indexer() )->reindex_all();
        self::assertSame( $this->db->get_results( $sql ), $live );
    }

    // ── products ─────────────────────────────────────────────────────────

    public function test_a_deleted_product_leaves_the_index(): void {
        ( new Indexer() )->on_post_delete( 11 );

        self::assertSame( [ [ 10, 12 ], [ 10, 12 ] ], [ $this->found()['outdoor'], $this->found()['boots'] ] );
    }

    /** What a shopper gets who filters by boots: remembered results, until something says that the index has changed. */
    private function boots(): array {
        $ids = ( new Resolver() )->resolve_ids( [ 'category' => [ 'boots' ] ] );
        sort( $ids );
        return $ids;
    }

    #[DataProvider( 'changes_to_a_product' )]
    public function test_a_change_to_a_product_empties_remembered_results( callable $change ): void {
        self::assertSame( [ 10, 11, 12 ], $this->boots() );
        $this->db->file_under( 11, [ self::SALE ] );
        self::assertSame( [ 10, 11, 12 ], $this->boots(), 'Nobody has said so yet.' );

        $change( new Indexer() );

        self::assertSame( [ 10, 12 ], $this->boots() );
    }

    /** @return array<string, array{0: callable}> */
    public static function changes_to_a_product(): array {
        return [
            'saved'   => [ static fn( Indexer $indexer ) => $indexer->on_product_save( 11 ) ],
            'deleted' => [ static fn( Indexer $indexer ) => $indexer->on_post_delete( 11 ) ],
        ];
    }

    /** @param int[] $left */
    #[DataProvider( 'changes_to_many_products' )]
    public function test_so_does_a_change_to_many_at_once( \Closure $change, array $left ): void {
        self::assertSame( [ 10, 11, 12 ], $this->boots() );

        $change->call( $this, new Indexer() );

        self::assertSame( $left, $this->boots() );
    }

    /** @return array<string, array{0: \Closure, 1: int[]}> */
    public static function changes_to_many_products(): array {
        return [
            'a category gets another slug'  => [ function ( Indexer $indexer ): void {
                $this->db->term( self::BOOTS, 'footwear', 'product_cat', self::OUTDOOR );
                $indexer->on_term_edited( self::BOOTS, self::BOOTS, 'product_cat' );
            }, [] ],
            'products are not indexed any more' => [ function ( Indexer $indexer ): void {
                $indexer->delete_post_type_rows( 'product' );
            }, [] ],
            'the sweep after an update'     => [ function ( Indexer $indexer ): void {
                $this->db->post( 11, 'draft' );
                $indexer->sweep();
            }, [ 10, 12 ] ],
        ];
    }

    /** Between its old rows and its new ones a product is not there, and a shopper who looks just then must not make that last. */
    public function test_a_save_also_empties_what_was_remembered_while_it_ran(): void {
        $seen             = null;
        $this->db->before = function ( string $sql ) use ( &$seen ): void {
            if ( str_starts_with( ltrim( $sql ), 'INSERT INTO wp_hof_index' ) ) {
                $this->db->before = null;
                $seen             = $this->boots();
            }
        };

        ( new Indexer() )->on_product_save( 11 );

        self::assertSame( [ [ 10, 12 ], [ 10, 11, 12 ] ], [ $seen, $this->boots() ] );
    }

    // ── categories, brands, attributes ───────────────────────────────────

    public function test_a_renamed_category_is_found_under_its_new_name(): void {
        $this->db->term( self::BOOTS, 'footwear', 'product_cat', self::OUTDOOR, 'Footwear' );

        ( new Indexer() )->on_term_edited( self::BOOTS, self::BOOTS, 'product_cat' );

        self::assertSame( [ 'outdoor' => [ 10, 11, 12 ], 'boots' => [], 'footwear' => [ 10, 11, 12 ], 'sale' => [] ], $this->found() );
        $this->assertSameAsRebuilt();
    }

    /** MySQL would do it without a word, but with its strict mode on it refuses the row. */
    public function test_a_long_name_is_cut_to_what_the_index_has_room_for(): void {
        $this->db->term( self::OUTDOOR, str_repeat( 'o', 200 ), 'product_cat' );
        $this->db->term( self::BOOTS, str_repeat( 'b', 200 ), 'product_cat', self::OUTDOOR );
        $lengths = fn(): array => $this->db->get_results( 'SELECT DISTINCT LENGTH(facet_value) AS slug, LENGTH(facet_display) AS name FROM wp_hof_index WHERE object_id = 10' );

        ( new Indexer() )->reindex_all();
        self::assertSame( [ [ 'slug' => 191, 'name' => 191 ] ], $lengths() );

        ( new Indexer() )->on_product_save( 10 );
        self::assertSame( [ [ 'slug' => 191, 'name' => 191 ] ], $lengths() );
        $this->assertSameAsRebuilt();
    }

    public function test_a_category_moved_to_another_parent_takes_its_products_along(): void {
        $this->db->term( self::BOOTS, 'boots', 'product_cat', self::SALE );

        ( new Indexer() )->on_term_edited( self::BOOTS, self::BOOTS, 'product_cat' );

        self::assertSame( [ [], [ 10, 11, 12 ] ], [ $this->found()['outdoor'], $this->found()['sale'] ] );
        $this->assertSameAsRebuilt();
    }

    public function test_a_deleted_category_disappears_and_its_children_move_up(): void {
        // What WordPress has done by the time delete_term fires.
        $this->db->query( 'DELETE FROM wp_term_taxonomy WHERE term_id = ' . self::OUTDOOR );
        $this->db->term( self::BOOTS, 'boots', 'product_cat', 0 );
        $indexer = new Indexer();

        $indexer->on_term_deleting();
        $indexer->on_term_deleted( self::OUTDOOR, self::OUTDOOR, 'product_cat' );

        self::assertSame( [ [], [ 10, 11, 12 ] ], [ $this->found()['outdoor'], $this->found()['boots'] ] );
        $this->assertSameAsRebuilt();
    }

    /** @param callable( SqliteWpdb, Indexer ): void $change */
    #[DataProvider( 'statements_for_a_category' )]
    public function test_a_change_that_a_rebuild_was_in_the_way_of_is_made_again( string $statement, callable $change ): void {
        $this->db->failures = [ [ $statement, 1213 ] ];

        $change( $this->db, new Indexer() );

        self::assertSame( [], $this->db->failures );
        self::assertFalse( ( new Indexer() )->is_stale() );
        $this->assertSameAsRebuilt();
    }

    /** @param callable( SqliteWpdb, Indexer ): void $change */
    #[DataProvider( 'statements_for_a_category' )]
    public function test_one_the_database_will_not_make_asks_for_a_reindex( string $statement, callable $change ): void {
        $this->db->failures = array_fill( 0, 3, [ $statement, 1213 ] );

        $change( $this->db, new Indexer() );

        self::assertTrue( ( new Indexer() )->is_stale() );
        ( new Indexer() )->reindex_all();
        self::assertFalse( ( new Indexer() )->is_stale() );
    }

    /** @return array<string, array{0: string, 1: callable}> */
    public static function statements_for_a_category(): array {
        $rename = static function ( SqliteWpdb $db, Indexer $indexer ): void {
            $db->term( self::BOOTS, 'footwear', 'product_cat', self::OUTDOOR, 'Footwear' );
            $indexer->on_term_edited( self::BOOTS, self::BOOTS, 'product_cat' );
        };
        $delete = static function ( SqliteWpdb $db, Indexer $indexer ): void {
            $db->query( 'DELETE FROM wp_term_taxonomy WHERE term_id = ' . self::OUTDOOR );
            $db->term( self::BOOTS, 'boots', 'product_cat', 0 );
            $indexer->on_term_deleting();
            $indexer->on_term_deleted( self::OUTDOOR, self::OUTDOOR, 'product_cat' );
        };
        return [
            'another slug' => [ 'UPDATE wp_hof_index SET facet_value', $rename ],
            'another name' => [ 'UPDATE wp_hof_index SET facet_display', $rename ],
            'deleted'      => [ 'DELETE FROM wp_hof_index', $delete ],
        ];
    }

    public function test_deleting_a_term_updates_its_products_once_not_one_by_one(): void {
        $writes = 0;
        $this->db->before = static function () use ( &$writes ): void {
            $writes++;
        };
        $indexer = new Indexer();

        $indexer->on_term_deleting();
        $indexer->on_object_terms_changed( 10, [], [ self::BOOTS ], 'product_cat' );
        $indexer->on_object_terms_removed( 11, [ self::BOOTS ], 'product_cat' );
        self::assertSame( 0, $writes );

        $indexer->on_term_deleted( self::BOOTS, self::BOOTS, 'product_cat' );
        $indexer->on_object_terms_removed( 11, [ self::BOOTS ], 'product_cat' );
        self::assertGreaterThan( 0, $writes, 'Afterwards, taking a term off a product counts again.' );
    }

    public function test_taking_a_category_off_a_product_updates_it(): void {
        $this->db->file_under( 11, [] );

        ( new Indexer() )->on_object_terms_removed( 11, [ self::BOOTS ], 'product_cat' );

        self::assertSame( [ 10, 12 ], $this->found()['boots'] );
    }

    /** Boots with 253 products, too many to update while the owner waits. */
    private function fill_boots(): void {
        foreach ( range( 1000, 1249 ) as $id ) {
            $this->db->post( $id );
            $this->db->file_under( $id, [ self::BOOTS ] );
        }
        ( new Indexer() )->reindex_all();
    }

    /** The owner moves Boots from Outdoor to Sale. */
    private function move_boots(): void {
        $this->db->term( self::BOOTS, 'boots', 'product_cat', self::SALE );
        ( new Indexer() )->on_term_edited( self::BOOTS, self::BOOTS, 'product_cat' );
    }

    public function test_moving_a_huge_category_asks_for_a_reindex_instead(): void {
        $this->fill_boots();

        $this->move_boots();

        self::assertTrue( ( new Indexer() )->is_stale(), 'Better to say so than to hold up the screen for minutes.' );
    }

    public function test_so_does_one_on_an_index_from_before_fingerprints(): void {
        $this->options[ Indexer::OPTION_FACETS ][0]['display'] = 'checkbox';
        $this->fill_boots();
        unset( $this->options[ Indexer::BUILT_FOR_OPTION ] );
        self::assertFalse( ( new Indexer() )->is_stale() );

        $this->move_boots();

        self::assertTrue( ( new Indexer() )->is_stale() );
    }

    /**
     * The batches before the move have the old parents, whichever batch it
     * falls into, so the rebuild that was running can't vouch for them.
     */
    #[DataProvider( 'batches' )]
    public function test_moving_a_huge_category_during_a_rebuild_still_asks_for_the_next( int $batch ): void {
        $this->fill_boots();
        $this->db->before = function ( string $sql ) use ( &$batch ): void {
            if ( $sql === 'COMMIT' && --$batch === 0 ) {
                $this->move_boots();
            }
        };

        ( new Indexer() )->queue_reindex_all( 50 );
        while ( $this->scheduled !== [] ) {
            ( new Indexer() )->run_background_chunk( array_shift( $this->scheduled ) );
        }

        self::assertSame( [ 253, false ], [ ( new Indexer() )->background_state()['done_posts'], ( new Indexer() )->background_state()['running'] ] );
        self::assertTrue( ( new Indexer() )->is_stale() );

        ( new Indexer() )->reindex_all();
        self::assertFalse( ( new Indexer() )->is_stale(), 'One that starts after the move is right about it.' );
        self::assertSame( [ 0, 253 ], [ count( $this->found()['outdoor'] ), count( $this->found()['sale'] ) ] );
    }

    /** @return array<string, array{0: int}> */
    public static function batches(): array {
        return [ 'the first of six' => [ 1 ], 'one in the middle' => [ 3 ], 'the last' => [ 6 ] ];
    }

    public function test_a_small_category_moved_just_before_its_batch_is_written_keeps_its_new_place(): void {
        $this->db->before = function ( string $sql ): void {
            if ( $sql === 'START TRANSACTION' ) {
                $this->db->before = null;
                $this->move_boots();
            }
        };

        ( new Indexer() )->reindex_all();

        self::assertSame( [ [], [ 10, 11, 12 ] ], [ $this->found()['outdoor'], $this->found()['sale'] ] );
    }

    public function test_renaming_a_term_keeps_the_id_a_field_filters_by(): void {
        $this->options[ Indexer::OPTION_FACETS ] = [
            [ 'name' => 'topic', 'kind' => 'meta', 'source' => 'topic', 'display' => 'checkbox', 'settings' => [ 'resolve' => 'term' ] ],
        ];
        $this->db->meta( 10, 'topic', (string) self::SALE );
        ( new Indexer() )->reindex_all();
        $this->db->term( self::SALE, 'offers', 'topic', 0, 'Offers' );

        ( new Indexer() )->on_term_edited( self::SALE, self::SALE, 'topic' );

        self::assertSame( [ 10 ], $this->db->indexed( 'topic', (string) self::SALE ) );
        self::assertSame( 'Offers', $this->db->get_var( 'SELECT facet_display FROM wp_hof_index' ) );
    }

    // ── planned sales ────────────────────────────────────────────────────

    /** WooCommerce saves the product first and writes the new price after that. */
    public function test_a_planned_sale_is_followed_once_the_price_is_written(): void {
        $indexer = new Indexer();
        $indexer->register_hooks();

        self::assertGreaterThan( 10, has_action( 'wc_product_start_scheduled_sale', [ $indexer, 'on_product_save' ] ) );
        self::assertGreaterThan( 10, has_action( 'wc_product_end_scheduled_sale', [ $indexer, 'on_product_save' ] ) );
    }

    public function test_so_are_the_ones_that_the_daily_check_catches_up_on(): void {
        $this->options[ Indexer::OPTION_FACETS ] = [ [ 'name' => 'price', 'kind' => 'meta', 'source' => '_price', 'display' => 'range' ] ];
        foreach ( [ 10, 11, 12 ] as $id ) {
            $this->db->meta( $id, '_price', '53' );
        }
        $indexer = new Indexer();
        $indexer->reindex_all();
        $indexer->register_hooks();
        $this->db->query( "UPDATE wp_postmeta SET meta_value = '10' WHERE post_id < 12" );

        self::assertNotFalse( has_action( 'wc_after_products_starting_sales', [ $indexer, 'on_sales_changed' ] ) );
        self::assertNotFalse( has_action( 'wc_after_products_ending_sales', [ $indexer, 'on_sales_changed' ] ) );
        $indexer->on_sales_changed( [ '10', '11' ] ); // As the database hands them to WooCommerce.

        self::assertSame( [ [ 10, 11 ], [ 12 ] ], [ $this->db->indexed( 'price', '10' ), $this->db->indexed( 'price', '53' ) ] );
    }

    // ── a facet changed and changed back ─────────────────────────────────

    /** Point the facet at another source, let $meanwhile happen, and undo the change. */
    private function change_and_undo( callable $meanwhile ): void {
        $facets = $this->options[ Indexer::OPTION_FACETS ];
        ( new Indexer() )->save_facets( [ [ 'source' => 'pa_shade' ] + $facets[0] ] );
        $meanwhile();
        ( new Indexer() )->save_facets( $facets );
    }

    public function test_undoing_a_facet_change_is_not_enough_once_a_product_was_saved_in_between(): void {
        $this->change_and_undo( static fn() => ( new Indexer() )->on_product_save( 10 ) );

        self::assertSame( [ 11, 12 ], $this->found()['boots'], 'That product was indexed for the other source.' );
        self::assertTrue( ( new Indexer() )->is_stale() );

        ( new Indexer() )->reindex_all();
        self::assertSame( [ [ 10, 11, 12 ], false ], [ $this->found()['boots'], ( new Indexer() )->is_stale() ] );
    }

    public function test_nor_once_a_post_type_was_switched_on_in_between(): void {
        $this->db->post( 500, 'publish', 'dealer' );
        $this->db->file_under( 500, [ self::BOOTS ] );
        $this->options[ Indexer::OPTION_POST_TYPES ] = [ 'product', 'dealer' ];

        $this->change_and_undo( function (): void {
            ( new Indexer() )->queue_reindex_types( [ 'dealer' ] );
            ( new Indexer() )->run_background_chunk( array_shift( $this->scheduled ) );
        } );

        self::assertSame( [ 10, 11, 12 ], $this->found()['boots'], 'The dealer was indexed for the other source.' );
        self::assertTrue( ( new Indexer() )->is_stale() );
    }

    public function test_nor_once_a_rebuild_got_halfway_in_between(): void {
        $this->fill_boots();

        $this->change_and_undo( function (): void {
            ( new Indexer() )->queue_reindex_all( 50 );
            ( new Indexer() )->run_background_chunk( array_shift( $this->scheduled ) );
            $this->db->failures = [ [ 'START', 1030 ] ];
            ( new Indexer() )->run_background_chunk( array_shift( $this->scheduled ) );
        } );

        self::assertCount( 203, $this->found()['boots'], 'The first fifty were indexed for the other source.' );
        self::assertTrue( ( new Indexer() )->is_stale() );
    }

    /**
     * What a facet reads changed while the facet looked elsewhere, so nobody
     * passed it on.
     */
    #[DataProvider( 'changes_to_a_category' )]
    public function test_nor_once_its_categories_changed_in_between( callable $change ): void {
        $this->change_and_undo( fn() => $change( $this->db, new Indexer() ) );

        self::assertTrue( ( new Indexer() )->is_stale() );
    }

    /** @return array<string, array{0: callable}> */
    public static function changes_to_a_category(): array {
        return [
            'another slug'           => [ static function ( SqliteWpdb $db, Indexer $indexer ): void {
                $db->term( self::BOOTS, 'footwear', 'product_cat', self::OUTDOOR );
                $indexer->on_term_edited( self::BOOTS, self::BOOTS, 'product_cat' );
            } ],
            'another parent'         => [ static function ( SqliteWpdb $db, Indexer $indexer ): void {
                $db->term( self::BOOTS, 'boots', 'product_cat', self::SALE );
                $indexer->on_term_edited( self::BOOTS, self::BOOTS, 'product_cat' );
            } ],
            'put on a product'       => [ static function ( SqliteWpdb $db, Indexer $indexer ): void {
                $db->file_under( 10, [ self::BOOTS, self::SALE ] );
                $indexer->on_object_terms_changed( 10, [], [ self::BOOTS, self::SALE ], 'product_cat' );
            } ],
            'taken off a product'    => [ static function ( SqliteWpdb $db, Indexer $indexer ): void {
                $db->file_under( 10, [] );
                $indexer->on_object_terms_removed( 10, [ self::BOOTS ], 'product_cat' );
            } ],
        ];
    }

    public function test_it_is_when_nothing_was_written_in_between(): void {
        $this->db->post( 13, 'draft' );

        $this->change_and_undo( static function (): void {
            ( new Indexer() )->on_object_terms_changed( 13, [], [ self::BOOTS ], 'product_cat' );
            ( new Indexer() )->on_product_save( 13 );
        } );

        self::assertFalse( ( new Indexer() )->is_stale(), 'A draft has no rows, whatever the facets read.' );
    }

    // ── products the shop doesn't list ───────────────────────────────────

    /** Tag a product with visibility terms, and save it the way WooCommerce does. */
    private function mark( int $id, string ...$marks ): void {
        $this->db->file_under( $id, [ self::BOOTS, ...array_map( static fn( $m ) => self::VISIBILITY[ $m ], $marks ) ] );
        ( new Indexer() )->on_product_save( $id );
    }

    public function test_a_hidden_product_is_not_counted(): void {
        $this->mark( 10, 'exclude-from-catalog', 'exclude-from-search' );

        self::assertSame( [ 11, 12 ], $this->found()['boots'] );
        $this->assertSameAsRebuilt();
    }

    public function test_a_product_shown_in_only_one_place_still_is(): void {
        $this->mark( 10, 'exclude-from-catalog' );
        $this->mark( 11, 'exclude-from-search' );

        self::assertSame( [ 10, 11, 12 ], $this->found()['boots'] );
    }

    public function test_sold_out_products_count_unless_the_shop_hides_them(): void {
        $this->mark( 10, 'outofstock' );
        self::assertSame( [ 10, 11, 12 ], $this->found()['boots'] );

        $this->options['woocommerce_hide_out_of_stock_items'] = 'yes';
        self::assertTrue( ( new Indexer() )->is_stale(), 'The setting changed what the index should hold.' );
        ( new Indexer() )->reindex_all();
        self::assertSame( [ 11, 12 ], $this->found()['boots'] );

        $this->mark( 10 );
        self::assertSame( [ 10, 11, 12 ], $this->found()['boots'], 'Back in stock.' );
    }
}
