<?php
/**
 * @package HookedOnFacets\Tests
 */

declare(strict_types=1);

namespace HookedOnFacets\Tests;

use HookedOnFacets\Design\CssValue;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * What a person types as a color or a size, on the Styles screen and on the
 * term screens. A browser drops what it can't read, without a word.
 */
final class CssValueTest extends TestCase {

    /** @return array<string, array{0: string, 1?: string}> */
    public static function colors(): array {
        return [
            'hex'                   => [ '#534AB7' ],
            'short hex'             => [ '#fff' ],
            'hex with alpha'        => [ '#534AB7cc' ],
            'hex without the #'     => [ '0B6B3A', '#0B6B3A' ],
            'short, without the #'  => [ 'abc', '#abc' ],
            'a name'                => [ 'Navy' ],
            'the longest name'      => [ 'lightgoldenrodyellow' ],
            'transparent'           => [ 'transparent' ],
            'the text color'        => [ 'currentColor' ],
            'a system color'        => [ 'CanvasText' ],
            'rgb'                   => [ 'rgb(1, 2, 3)' ],
            'rgb with alpha'        => [ 'RGBA(0,0,0,.5)' ],
            'hsl, new spelling'     => [ 'hsl(250 60% 40% / .8)' ],
            'oklch'                 => [ 'oklch(60% .2 300)' ],
            'mixed'                 => [ 'color-mix(in oklab, var(--hof-primary) 10%, transparent)' ],
            'one for dark mode'     => [ 'light-dark(#fff, rgb(0 0 0))' ],
            'a variable'            => [ 'var(--wp--preset--color--primary)' ],
            'a variable, or else'   => [ 'var(--brand, #fff)' ],
            'no color'              => [ 'bananas', '' ],
            'any property has it'   => [ 'inherit', '' ],
            'so does this one'      => [ 'Unset', '' ],
            'a color of the shop'   => [ 'rust', '' ],
            'five digits'           => [ '#12345', '' ],
            'not hex'               => [ '#gggggg', '' ],
            'two colors'            => [ 'red blue', '' ],
            'a size'                => [ '8px', '' ],
            'a function for sizes'  => [ 'calc(1px + 2px)', '' ],
            'not closed'            => [ 'rgb(1, 2, 3', '' ],
            'closed twice'          => [ 'rgb(1, 2, 3))', '' ],
            'closed in between'     => [ 'rgb(1) rgb(2)', '' ],
            'nothing inside'        => [ 'rgb()', '' ],
            'more than one value'   => [ 'var(--a;color:red)', '' ],
            'empty'                 => [ '', '' ],
        ];
    }

    #[DataProvider( 'colors' )]
    public function test_a_color_is_kept_as_typed_or_gets_its_hash_and_anything_else_is_refused( string $typed, ?string $expected = null ): void {
        self::assertSame( $expected ?? $typed, CssValue::color( $typed ) );
    }

    /**
     * In a variable, `inherit` is no color: a ticked box had none. Text does
     * have one then, that of the theme.
     */
    public function test_only_text_can_inherit_its_color(): void {
        foreach ( [ 'inherit', 'initial', 'unset', 'revert', 'revert-layer' ] as $word ) {
            self::assertSame( [ '', $word ], [ CssValue::color( $word ), CssValue::color( $word, true ) ] );
        }
        self::assertSame( [ '#0B6B3A', '' ], [ CssValue::color( '0B6B3A', true ), CssValue::color( 'bananas', true ) ] );
    }

    /** @return array<string, array{0: string, 1: bool}> */
    public static function sizes(): array {
        return [
            'pixels'              => [ '6px', true ],
            'nothing'             => [ '0', true ],
            'nothing, exactly'    => [ '0.0', true ],
            'a power of ten'      => [ '1e3px', true ],
            'a part'              => [ '.5rem', true ],
            'a fraction'          => [ '1.25em', true ],
            'percent'             => [ '50%', true ],
            'capitals'            => [ '10PX', true ],
            'of the window'       => [ '2dvh', true ],
            'a sum'               => [ 'calc(1px + (2px * 3))', true ],
            'between two'         => [ 'clamp(4px, 1vw, 12px)', true ],
            'the smaller one'     => [ 'min(8px, 1vw)', true ],
            'a variable'          => [ 'var(--radius, 4px)', true ],
            'one per corner'      => [ '12px 0 calc(1px + 2px) 0', true ],
            'an oval'             => [ '10px 5px / 20px', true ],
            'no unit'             => [ '8', false ],
            'no unit, a fraction' => [ '1.5', false ],
            'a word'              => [ 'round', false ],
            'any property has it' => [ 'inherit', false ],
            'below zero'          => [ '-5px', false ],
            'a space before px'   => [ '8 px', false ],
            'an unknown unit'     => [ '10pxx', false ],
            'only a unit'         => [ 'px', false ],
            'not closed'          => [ 'calc(1px', false ],
            'with a comma'        => [ '8px,4px', false ],
            'five'                => [ '1px 1px 1px 1px 1px', false ],
            'a color'             => [ '#fff', false ],
            'a color function'    => [ 'rgb(1, 2, 3)', false ],
            'empty'               => [ '', false ],
        ];
    }

    #[DataProvider( 'sizes' )]
    public function test_a_size_has_a_unit_and_is_not_below_zero( string $typed, bool $is_one ): void {
        self::assertSame( $is_one ? $typed : '', CssValue::size( $typed ) );
    }
}
