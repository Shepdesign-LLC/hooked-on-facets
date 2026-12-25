<?php
/**
 * @package HookedOnFacets\Tests
 */

declare(strict_types=1);

namespace HookedOnFacets\Tests\Routing;

use HookedOnFacets\Routing\PageNumber;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/** The page number at the end of an address, in any language. */
final class PageNumberTest extends TestCase {

    protected function tearDown(): void {
        unset( $GLOBALS['wp_rewrite'] );
        parent::tearDown();
    }

    /** @return array<string, array{0: string|null, 1: string, 2: string, 3: string}> */
    public static function paths(): array {
        return [
            'as WordPress comes'          => [ null, '/shop/page/3/', '/shop/', '/page/3/' ],
            'without the last slash'      => [ null, '/shop/page/3', '/shop/', '/page/3/' ],
            'the home page'               => [ null, '/page/2/', '/', '/page/2/' ],
            'after filters'               => [ null, '/shop/filter/color/moss/page/12/', '/shop/filter/color/moss/', '/page/12/' ],
            'no page number'              => [ null, '/shop/', '/shop/', '' ],
            'a year is none'              => [ null, '/catalog/2024/', '/catalog/2024/', '' ],
            'a number in the middle'      => [ null, '/page/2/boots/', '/page/2/boots/', '' ],
            'another word'                => [ 'seite', '/shop/seite/2/', '/shop/', '/seite/2/' ],
            'the English one is no more'  => [ 'seite', '/shop/page/2/', '/shop/page/2/', '' ],
            'letters that get encoded'    => [ 'страница', '/shop/' . rawurlencode( 'страница' ) . '/2/', '/shop/', '/' . rawurlencode( 'страница' ) . '/2/' ],
            'encoded with small letters'  => [ 'страница', '/shop/' . strtolower( rawurlencode( 'страница' ) ) . '/2/', '/shop/', '/' . strtolower( rawurlencode( 'страница' ) ) . '/2/' ],
            'a word that is kept encoded' => [ '%d1%81%d1%82%d1%80.', '/shop/%D1%81%D1%82%D1%80./2/', '/shop/', '/%D1%81%D1%82%D1%80./2/' ],
        ];
    }

    #[DataProvider( 'paths' )]
    public function test_it_comes_off_a_path( ?string $base, string $path, string $without, string $number ): void {
        if ( $base !== null ) {
            $GLOBALS['wp_rewrite'] = (object) [ 'pagination_base' => $base ];
        }
        self::assertSame( [ $without, $number ], PageNumber::split( $path ) );
    }
}
