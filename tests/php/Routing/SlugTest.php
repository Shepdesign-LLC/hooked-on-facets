<?php
/**
 * @package HookedOnFacets\Tests
 */

declare(strict_types=1);

namespace HookedOnFacets\Tests\Routing;

use HookedOnFacets\Routing\Slug;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * The two ways to write a name in another script. tests/js/state.test.js has
 * the same pairs, because the script builds the same addresses.
 */
final class SlugTest extends TestCase {

    #[DataProvider( 'names' )]
    public function test_each_form_leads_to_the_other( string $stored, string $readable ): void {
        self::assertSame( $readable, Slug::readable( $stored ) );
        self::assertSame( $stored, Slug::stored( $readable ) );
        self::assertSame( $stored, Slug::stored( $stored ), 'It can come the way it is stored, too.' );
    }

    /** @return array<string, array{0: string, 1: string}> */
    public static function names(): array {
        return [
            'Russian'          => [ '%d0%be%d1%80%d1%91%d0%bb', 'орёл' ],
            'Arabic'           => [ '%d9%86%d8%b3%d8%b1', 'نسر' ],
            'Greek'            => [ '%ce%b1%ce%b5%cf%84%cf%8c%cf%82', 'αετός' ],
            'Japanese'         => [ '%e6%97%a5%e6%9c%ac', '日本' ],
            'mixed with Latin' => [ 'oak-%e6%97%a5-2', 'oak-日-2' ],
            'Latin'            => [ 'alder-2', 'alder-2' ],
        ];
    }

    public function test_a_capital_letter_is_the_same_name(): void {
        self::assertSame( '%d0%be%d1%80%d1%91%d0%bb', Slug::stored( 'Орёл' ) );
        self::assertSame( 'Solid Oak', Slug::stored( 'Solid Oak' ), 'A text without such letters is left alone.' );
    }

    /** The address would lead somewhere else. */
    #[DataProvider( 'slugs_without_a_readable_form' )]
    public function test_a_slug_that_would_not_come_back_the_same_is_left_alone( string $slug ): void {
        self::assertSame( $slug, Slug::readable( $slug ) );
    }

    /** @return array<string, array{0: string}> */
    public static function slugs_without_a_readable_form(): array {
        return [
            'cut off in the middle of a letter'   => [ '%d0%be%d1' ],
            'cut off in the middle of a sign'     => [ '%d0%be%d' ],
            'a slash'                             => [ 'a%2fb' ],
            'letters that are stored as they are' => [ '日本' ],
        ];
    }

    public function test_a_slug_that_was_cut_off_can_come_decoded(): void {
        self::assertSame( '%d0%be%d1', Slug::stored( rawurldecode( '%d0%be%d1' ) ) );
    }
}
