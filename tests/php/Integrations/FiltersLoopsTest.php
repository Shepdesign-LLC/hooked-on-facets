<?php
/**
 * What every page builder bridge has to do the same way.
 *
 * @package HookedOnFacets\Tests\Integrations
 */

declare(strict_types=1);

namespace HookedOnFacets\Tests\Integrations;

use Brain\Monkey;
use Brain\Monkey\Functions;
use HookedOnFacets\Filter\IdResolver;
use HookedOnFacets\Filter\Resolver;
use HookedOnFacets\Frontend\PageLists;
use HookedOnFacets\Integrations\Breakdance;
use HookedOnFacets\Integrations\Bricks;
use HookedOnFacets\Integrations\Divi;
use HookedOnFacets\Integrations\Elementor;
use HookedOnFacets\QueryHook;
use HookedOnFacets\Telemetry\LoopHookRecorder;
use Mockery;
use Mockery\Adapter\Phpunit\MockeryPHPUnitIntegration;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use WP_Query;

final class FiltersLoopsTest extends TestCase {
    use MockeryPHPUnitIntegration;

    protected function setUp(): void {
        parent::setUp();
        Monkey\setUp();
        Functions\when( 'sanitize_key' )->alias( static fn( $s ) => strtolower( preg_replace( '/[^a-z0-9_-]/i', '', (string) $s ) ) );
        Functions\when( 'sanitize_text_field' )->returnArg();
        Functions\when( 'wp_unslash' )->returnArg();
        Functions\when( 'get_option' )->justReturn( false );
        Functions\when( 'is_admin' )->justReturn( false );
        \HookedOnFacets\Routing\FilterState::reset();
        PageLists::reset();
        $_GET = [ 'hof' => [ 'color' => [ 'moss' ] ] ];
    }

    protected function tearDown(): void {
        $_GET = [];
        \HookedOnFacets\Routing\FilterState::reset();
        Monkey\tearDown();
        parent::tearDown();
    }

    /** Each bridge: the loop's own arguments in, the filtered ones out. */
    public static function bridges(): array {
        return [
            'Elementor'  => [ static function ( IdResolver $resolver, ?LoopHookRecorder $recorder, array $args ): array {
                $query             = new WP_Query();
                $query->query_vars = $args;
                ( new Elementor( $resolver, $recorder ) )->bind_query( $query );
                return $query->query_vars;
            } ],
            'Bricks'     => [ static fn( IdResolver $resolver, ?LoopHookRecorder $recorder, array $args ): array => ( new Bricks( $resolver, $recorder ) )->bind_query_vars( $args, [ '_cssClasses' => 'hof' ] ) ],
            'Breakdance' => [ static fn( IdResolver $resolver, ?LoopHookRecorder $recorder, array $args ): array => ( new Breakdance( $resolver, $recorder ) )->query_args( $args ) ],
            'Divi'       => [ static fn( IdResolver $resolver, ?LoopHookRecorder $recorder, array $args ): array => ( new Divi( $resolver, $recorder ) )->query_args( $args ) ],
        ];
    }

    #[DataProvider( 'bridges' )]
    public function test_a_loop_with_its_own_items_is_narrowed_and_keeps_their_order( callable $filter ): void {
        $args = $filter( $this->matching( [ 12, 15, 18, 21 ] ), null, [ 'post_type' => 'product', 'post__in' => [ 18, 13, 15 ] ] );

        self::assertSame( [ 18, 15 ], $args['post__in'], 'On sale and moss: never a moss product that is not on sale.' );
    }

    #[DataProvider( 'bridges' )]
    public function test_a_color_match_shows_the_closest_first( callable $filter ): void {
        $_GET     = [ 'hof' => [ '_visual_ids' => [ '21', '15', '18' ] ] ];
        $resolver = Mockery::mock( IdResolver::class );
        $resolver->shouldReceive( 'resolve_ids' )->andReturn( [ 21, 15, 18 ] );

        $args = $filter( $resolver, null, [ 'post_type' => 'product', 'orderby' => 'date', 'post__in' => [ 18, 13, 15 ] ] );

        self::assertSame( [ [ 15, 18 ], 'post__in', 'ASC' ], [ $args['post__in'], $args['orderby'], $args['order'] ] );
    }

    #[DataProvider( 'bridges' )]
    public function test_nothing_in_common_shows_nothing_instead_of_everything( callable $filter ): void {
        $args = $filter( $this->matching( [ 12 ] ), null, [ 'post_type' => 'product', 'post__in' => [ 13, 14 ] ] );

        self::assertSame( [ 0 ], $args['post__in'] );
    }

    #[DataProvider( 'bridges' )]
    public function test_items_the_loop_leaves_out_stay_out( callable $filter ): void {
        $args = $filter( $this->matching( [ 12, 15 ] ), null, [ 'post_type' => 'product', 'post__not_in' => [ 12 ] ] );

        self::assertSame( [ 15 ], $args['post__in'] );
    }

    #[DataProvider( 'bridges' )]
    public function test_a_further_page_of_the_same_results_is_not_another_choice( callable $filter ): void {
        $recorder = Mockery::mock( LoopHookRecorder::class );
        $recorder->shouldReceive( 'record_loop_hook' )->once();
        $recorder->shouldNotReceive( 'record_filter_usage' );

        $filter( $this->matching( [ 12 ] ), $recorder, [ 'post_type' => 'product', 'paged' => 2 ] );
    }

    /** WordPress puts sticky posts on top of any list of posts, whether they are in it or not. */
    #[DataProvider( 'bridges' )]
    public function test_a_sticky_post_has_to_match_too( callable $filter ): void {
        $loop = [ 'post_type' => 'post', 'ignore_sticky_posts' => false ];
        self::assertTrue( $filter( $this->matching( [ 12 ] ), null, $loop )['ignore_sticky_posts'] );

        $_GET = [];
        \HookedOnFacets\Routing\FilterState::reset();
        self::assertFalse( $filter( $this->matching( [ 12 ] ), null, $loop )['ignore_sticky_posts'], 'Without filters it stays on top.' );
    }

    /** The number in the filter bar is what the lists have found. */
    #[DataProvider( 'bridges' )]
    public function test_the_filter_bar_hears_from_a_builder_loop( callable $filter ): void {
        $query              = new WP_Query();
        $query->found_posts = 3;
        if ( $this->dataName() === 'Elementor' ) {
            // It hands over the query itself, when QueryHook has seen it already.
            ( new Elementor( $this->matching( [ 12, 15, 18 ] ) ) )->bind_query( $query );
        } else {
            $query->query_vars = $filter( $this->matching( [ 12, 15, 18 ] ), null, [ 'post_type' => 'product' ] );
            ( new QueryHook( new Resolver() ) )->on_pre_get_posts( $query );
        }

        self::assertSame( 3, PageLists::found() );
    }

    /** The script in the browser cannot redraw what a builder draws, and has to know before the first filter. */
    #[DataProvider( 'bridges' )]
    public function test_the_page_has_to_load_for_a_builder_loop( callable $filter ): void {
        foreach ( [ $_GET, [] ] as $address ) {
            PageLists::reset();
            \HookedOnFacets\Routing\FilterState::reset();
            $_GET = $address;
            self::assertTrue( QueryHook::only_blocks_follow() );

            $filter( $this->matching( [ 12 ] ), null, [ 'post_type' => 'product' ] );

            self::assertFalse( QueryHook::only_blocks_follow() );
        }
    }

    /** @param int[] $ids */
    private function matching( array $ids ): IdResolver {
        $resolver = Mockery::mock( IdResolver::class );
        $resolver->shouldReceive( 'resolve_ids' )->with( [ 'color' => [ 'moss' ] ] )->andReturn( $ids );
        return $resolver;
    }
}
