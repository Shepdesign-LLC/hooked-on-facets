<?php
/**
 * CssValue: whether something typed by hand is a CSS color or a CSS size.
 *
 * A browser drops a value it can't read without a word, and whatever takes its
 * color from it turns invisible. So it is checked before it is stored.
 *
 * @package HookedOnFacets
 */

declare(strict_types=1);

namespace HookedOnFacets\Design;

defined( 'ABSPATH' ) || exit;

final class CssValue {

    /** Every named color of CSS. */
    public const COLOR_NAMES = [
        'aliceblue', 'antiquewhite', 'aqua', 'aquamarine', 'azure', 'beige', 'bisque', 'black', 'blanchedalmond', 'blue',
        'blueviolet', 'brown', 'burlywood', 'cadetblue', 'chartreuse', 'chocolate', 'coral', 'cornflowerblue', 'cornsilk',
        'crimson', 'currentcolor', 'cyan', 'darkblue', 'darkcyan', 'darkgoldenrod', 'darkgray', 'darkgreen', 'darkgrey',
        'darkkhaki', 'darkmagenta', 'darkolivegreen', 'darkorange', 'darkorchid', 'darkred', 'darksalmon', 'darkseagreen',
        'darkslateblue', 'darkslategray', 'darkslategrey', 'darkturquoise', 'darkviolet', 'deeppink', 'deepskyblue',
        'dimgray', 'dimgrey', 'dodgerblue', 'firebrick', 'floralwhite', 'forestgreen', 'fuchsia', 'gainsboro', 'ghostwhite',
        'gold', 'goldenrod', 'gray', 'green', 'greenyellow', 'grey', 'honeydew', 'hotpink', 'indianred', 'indigo', 'ivory',
        'khaki', 'lavender', 'lavenderblush', 'lawngreen', 'lemonchiffon', 'lightblue', 'lightcoral', 'lightcyan',
        'lightgoldenrodyellow', 'lightgray', 'lightgreen', 'lightgrey', 'lightpink', 'lightsalmon', 'lightseagreen',
        'lightskyblue', 'lightslategray', 'lightslategrey', 'lightsteelblue', 'lightyellow', 'lime', 'limegreen', 'linen',
        'magenta', 'maroon', 'mediumaquamarine', 'mediumblue', 'mediumorchid', 'mediumpurple', 'mediumseagreen',
        'mediumslateblue', 'mediumspringgreen', 'mediumturquoise', 'mediumvioletred', 'midnightblue', 'mintcream',
        'mistyrose', 'moccasin', 'navajowhite', 'navy', 'oldlace', 'olive', 'olivedrab', 'orange', 'orangered', 'orchid',
        'palegoldenrod', 'palegreen', 'paleturquoise', 'palevioletred', 'papayawhip', 'peachpuff', 'peru', 'pink', 'plum',
        'powderblue', 'purple', 'rebeccapurple', 'red', 'rosybrown', 'royalblue', 'saddlebrown', 'salmon', 'sandybrown',
        'seagreen', 'seashell', 'sienna', 'silver', 'skyblue', 'slateblue', 'slategray', 'slategrey', 'snow', 'springgreen',
        'steelblue', 'tan', 'teal', 'thistle', 'tomato', 'transparent', 'turquoise', 'violet', 'wheat', 'white',
        'whitesmoke', 'yellow', 'yellowgreen',
    ];

    /** The colors of the visitor's system, such as its highlight. */
    private const SYSTEM_COLORS = [
        'accentcolor', 'accentcolortext', 'activetext', 'buttonborder', 'buttonface', 'buttontext', 'canvas', 'canvastext',
        'field', 'fieldtext', 'graytext', 'highlight', 'highlighttext', 'linktext', 'mark', 'marktext', 'selecteditem',
        'selecteditemtext', 'visitedtext',
    ];

    /**
     * Words that every property takes, but neither a color nor a size: handed
     * on in a variable, they leave what is drawn with it without one. Only
     * text can have them, because it then has the color of the text around it.
     */
    private const ANY_PROPERTY = [ 'inherit', 'initial', 'unset', 'revert', 'revert-layer' ];

    /**
     * What a function is called with: something, in parentheses that match up,
     * and nothing that ends the declaration it is printed in.
     */
    private const ARGS = '(?<args>\((?:[^(){};]++|(?&args))++\))';

    /**
     * The color as CSS reads it, or '' when it is none. A hex code gets the #
     * that is easily lost when it is copied.
     */
    public static function color( string $value, bool $of_text = false ): string {
        if ( preg_match( '/^#?([0-9a-f]{3,4}|[0-9a-f]{6}|[0-9a-f]{8})$/iD', $value, $hex ) ) {
            return '#' . $hex[1];
        }
        $function = '/^(?:(?:rgb|hsl)a?|hwb|(?:ok)?l(?:ab|ch)|color|color-mix|light-dark|contrast-color|var|env)' . self::ARGS . '$/iD';
        $words    = [ ...self::COLOR_NAMES, ...self::SYSTEM_COLORS, ...( $of_text ? self::ANY_PROPERTY : [] ) ];
        $known    = in_array( strtolower( $value ), $words, true );

        return $known || preg_match( $function, $value ) ? $value : '';
    }

    /**
     * The size as it is, or '' when it is none: a number from 0 up with its
     * unit, or a function that works one out. Corners take up to four of them,
     * and four more after a slash.
     */
    public static function size( string $value ): string {
        $units = '%|px|r?(?:em|ex|ch|cap|ic|lh)|[sld]?v(?:w|h|i|b|min|max)|cq(?:w|h|i|b|min|max)|cm|mm|q|in|pc|pt';
        $size  = '/(?(DEFINE)' . self::ARGS
            . '(?<one>0*\.?0+|\+?\d*\.?\d+(?:e[+-]?\d+)?(?:' . $units . ')|(?:calc|min|max|clamp|round|mod|rem|abs|var|env)(?&args))'
            . '(?<some>(?&one)(?:\s+(?&one)){0,3}))'
            . '^(?&some)(?:\s*\/\s*(?&some))?$/iD';

        return preg_match( $size, $value ) ? $value : '';
    }
}
