<?php
/**
 * CustomCssMove: takes CSS saved in Hooked on Facets to WordPress.
 *
 * Up to 2.0.0 the Styles screen had a box for custom CSS. WordPress has a place
 * for that, Additional CSS, so the box is gone and nothing here takes CSS from
 * anyone. What a site had saved moves over once, on the first request after the
 * update, and looks the same there.
 *
 * @package HookedOnFacets
 */

declare(strict_types=1);

namespace HookedOnFacets\Design;

use HookedOnFacets\Contracts\Bootable;

defined( 'ABSPATH' ) || exit;

final class CustomCssMove implements Bootable {

    /** 2.0.0 stored no more than this. */
    private const MAX_CSS_BYTES = 20000;

    public function register_hooks(): void {
        // After WordPress knows the post type that holds Additional CSS, and who is asking.
        add_action( 'init', [ $this, 'move' ], 20 );
    }

    /**
     * Add the saved CSS to the theme's Additional CSS, and only then forget it.
     * If WordPress doesn't store it, it stays here for the next request.
     */
    public function move(): void {
        $stored = get_option( DesignTokens::OPTION, [] );
        if ( ! is_array( $stored ) || ! isset( $stored['custom_css'] ) ) {
            return;
        }
        // A preview can be of another theme, and Additional CSS belongs to one theme.
        if ( is_customize_preview() ) {
            return;
        }

        $css = self::for_wordpress( $stored );
        if ( $css !== '' ) {
            $css   = "/* From Hooked on Facets, Styles */\n" . $css;
            $there = (string) wp_get_custom_css();
            // Two requests can come here at once. The second finds it done.
            if ( ! str_contains( $there, $css ) && ! self::store( ltrim( $there . "\n\n" . $css ) ) ) {
                return;
            }
        }

        // Colors may have been saved meanwhile. WordPress remembers what it read, so make it look again.
        wp_cache_delete( 'alloptions', 'options' );
        wp_cache_delete( DesignTokens::OPTION, 'options' );
        $now = (array) get_option( DesignTokens::OPTION, [] );
        unset( $now['custom_css'], $now['scope'], $now['facet'] );
        update_option( DesignTokens::OPTION, $now, true );
    }

    /**
     * For a visitor, WordPress runs what is stored through its filter for post
     * text, which turns the > in `.a > .b` into &gt;. This CSS has been through
     * sanitize(), so it goes in as it is.
     */
    private static function store( string $css ): bool {
        $filtered = has_filter( 'content_save_pre', 'wp_filter_post_kses' ) !== false;
        if ( $filtered ) {
            kses_remove_filters();
        }
        $post = wp_update_custom_css_post( $css );
        if ( $filtered ) {
            kses_init_filters();
        }
        return $post instanceof \WP_Post;
    }

    /**
     * The CSS as the front end printed it, so that it still wins where it won.
     *
     * CSS for one facet gets that facet's class. A block theme prints Additional
     * CSS before the plugin's stylesheet and not after it, where a rule as strong
     * as the plugin's would lose, so there each selector is made stronger by one
     * class.
     *
     * @param array<string, mixed> $stored
     */
    private static function for_wordpress( array $stored ): string {
        // 2.0.0 cleaned it before it stored it, but anything can write an option.
        $css   = self::sanitize( (string) $stored['custom_css'] );
        $facet = (string) preg_replace( '/[^a-z0-9_-]/', '', strtolower( (string) ( $stored['facet'] ?? '' ) ) );

        if ( ( $stored['scope'] ?? '' ) === 'facet' && $facet !== '' ) {
            $css = self::for_facet( $css, $facet );
        }
        return wp_is_block_theme() ? self::stronger( $css ) : $css;
    }

    /**
     * Only for one facet: every selector starts with its class. A selector that
     * starts with the bare `.hof-facet` class is the facet itself, so it is
     * joined to it rather than nested under it.
     */
    private static function for_facet( string $css, string $slug ): string {
        $class = '.hof-facet--' . $slug;
        return self::each_selector( $css, static fn( string $selector ): string =>
            preg_match( '/^\.hof-facet(?![A-Za-z0-9_-])/', $selector ) ? $class . $selector : "$class $selector" );
    }

    /** Every selector stronger by one class, for the same elements: all are in :root, and html is :root. */
    private static function stronger( string $css ): string {
        return self::each_selector( $css, static fn( string $selector ): string =>
            preg_match( '/^(html|:root)(?![A-Za-z0-9_-])/i', $selector, $m )
                ? $m[0] . ':root' . substr( $selector, strlen( $m[0] ) )
                : ":root $selector" );
    }

    /**
     * Change every selector, also in @media, @supports, @layer and @container.
     * @keyframes, @font-face and the like are left alone. Comments go first: an
     * apostrophe in one reads as an open string.
     *
     * @param callable(string): string $scope
     */
    private static function each_selector( string $css, callable $scope ): string {
        return self::scope_block( trim( self::without_comments( $css ) ), $scope );
    }

    /**
     * The CSS as 2.0.0 cleaned it before it printed any. Leaves no `<` that could open or
     * close a tag, and removes `@import`, `expression(`, script-ish URLs and
     * any `url()` that isn't http(s). A declaration that contains one is
     * dropped whole, so what remains still means what it said. Escapes are
     * decoded and comments ignored before checking, so neither `\75rl(` nor
     * a comment in the middle of a word can slip past.
     */
    private static function sanitize( string $css ): string {
        $css = self::without_tags( str_replace( "\0", '', $css ) );
        if ( strlen( $css ) > self::MAX_CSS_BYTES ) {
            // Not in the middle of a letter: that would make all of it unreadable.
            $css = (string) preg_replace( '/[\xC0-\xFF][\x80-\xBF]*$/D', '', substr( $css, 0, self::MAX_CSS_BYTES ) );
        }

        $out   = '';
        $chunk = '';
        $quote = '';
        $paren = 0; // a ';' inside url(data:…;base64,…) doesn't end the declaration
        $len   = strlen( $css );
        for ( $i = 0; $i < $len; $i++ ) {
            $c = $css[ $i ];
            if ( $quote !== '' ) {
                $chunk .= $c;
                if ( $c === '\\' && $i + 1 < $len ) {
                    $chunk .= $css[ ++$i ];
                } elseif ( $c === $quote ) {
                    $quote = '';
                }
                continue;
            }
            if ( $c === '"' || $c === "'" ) {
                $quote  = $c;
                $chunk .= $c;
                continue;
            }
            if ( $c === '/' && ( $css[ $i + 1 ] ?? '' ) === '*' ) {
                $end = strpos( $css, '*/', $i + 2 );
                if ( $end === false ) {
                    break; // unclosed: it would swallow whatever is printed next
                }
                $chunk .= substr( $css, $i, $end + 2 - $i );
                $i      = $end + 1;
                continue;
            }
            if ( $c === '\\' && $i + 1 < $len ) {
                $chunk .= $c . $css[ ++$i ];
                continue;
            }
            if ( $c === '(' ) {
                $paren++;
            } elseif ( $c === ')' ) {
                $paren = max( 0, $paren - 1 );
            }
            if ( $paren === 0 && ( $c === '{' || $c === '}' ) ) {
                // A block boundary. What came before it is a selector (or an
                // at-rule prelude) or the last declaration with no semicolon.
                $out  .= $c === '}' && self::is_unsafe( $chunk ) ? '' : $chunk;
                $out  .= $c;
                $chunk = '';
                continue;
            }
            if ( $paren === 0 && $c === ';' ) {
                $out  .= self::is_unsafe( $chunk ) ? '' : $chunk . ';';
                $chunk = '';
                continue;
            }
            $chunk .= $c;
        }
        $out .= self::is_unsafe( $chunk ) ? '' : $chunk;

        return trim( self::without_tags( $out ) );
    }

    /**
     * Take the tag out of every `<`. HTML only sees a tag in `</`, `<!`, `<?`
     * and `<` plus a letter, so a media range like (width < 600px) is left as
     * it is. Repeats, because removing one `<` can pair another with a slash.
     */
    private static function without_tags( string $css ): string {
        do {
            $css = (string) preg_replace( '#<(?=[/!?])#', '', $css, -1, $removed );
        } while ( $removed > 0 );
        return (string) preg_replace( '#<(?=[a-z])#i', '< ', $css );
    }

    /**
     * Whether one declaration (or an @import) must not be kept.
     */
    private static function is_unsafe( string $chunk ): bool {
        if ( trim( $chunk ) === '' ) {
            return false;
        }
        $n = self::normalize( $chunk );

        if ( preg_match( '/@import|expression\s*\(|javascript:|vbscript:|behavior\s*:|-moz-binding|data:text\/html/', $n ) ) {
            return true;
        }
        if ( preg_match_all( '/url\(\s*([\'"]?)([^)\'"]*)/', $n, $m ) ) {
            foreach ( $m[2] as $target ) {
                if ( ! preg_match( '#^https?://#', trim( $target ) ) ) {
                    return true;
                }
            }
        }
        return false;
    }

    /**
     * Lowercase, comment-free, escape-decoded, whitespace-collapsed text for
     * checking. Never used for output.
     */
    private static function normalize( string $chunk ): string {
        $chunk = (string) preg_replace( '#/\*.*?\*/#s', '', $chunk );
        $chunk = (string) preg_replace_callback(
            '/\\\\([0-9a-fA-F]{1,6})\s?|\\\\(.)/s',
            static function ( array $m ): string {
                if ( isset( $m[2] ) && $m[2] !== '' ) {
                    return $m[2];
                }
                $cp = hexdec( $m[1] );
                return $cp > 0 && $cp < 0x110000 ? mb_chr( (int) $cp, 'UTF-8' ) : '';
            },
            $chunk
        );
        return strtolower( (string) preg_replace( '/\s+/', ' ', $chunk ) );
    }

    /** CSS without its comments. A `/*` inside a string is not one. */
    private static function without_comments( string $css ): string {
        return (string) preg_replace( '#("(?:\\\\.|[^"\\\\])*"|\'(?:\\\\.|[^\'\\\\])*\')|/\*.*?\*/#s', '$1', $css );
    }

    private static function scope_block( string $css, callable $scope ): string {
        $out   = '';
        $len   = strlen( $css );
        $start = 0; // where the current prelude began
        $quote = '';
        $paren = 0;

        for ( $i = 0; $i < $len; $i++ ) {
            $c = $css[ $i ];
            if ( $quote !== '' ) {
                if ( $c === '\\' ) {
                    $i++;
                } elseif ( $c === $quote ) {
                    $quote = '';
                }
                continue;
            }
            if ( $c === '"' || $c === "'" ) {
                $quote = $c;
                continue;
            }
            if ( $c === '\\' ) {
                $i++;
                continue;
            }
            if ( $c === '(' || $c === '[' ) {
                $paren++;
                continue;
            }
            if ( $c === ')' || $c === ']' ) {
                $paren = max( 0, $paren - 1 );
                continue;
            }
            if ( $paren > 0 ) {
                continue;
            }
            if ( $c === ';' || $c === '}' ) {
                $out  .= substr( $css, $start, $i - $start + 1 );
                $start = $i + 1;
                continue;
            }
            if ( $c !== '{' ) {
                continue;
            }

            $prelude = substr( $css, $start, $i - $start );
            $end     = self::matching_brace( $css, $i );
            $body    = substr( $css, $i + 1, $end - $i - 1 );

            if ( preg_match( '/^\s*@([a-z-]+)/i', $prelude, $m ) ) {
                $recurse = in_array( strtolower( $m[1] ), [ 'media', 'supports', 'layer', 'container' ], true );
                $out    .= $prelude . '{' . ( $recurse ? self::scope_block( $body, $scope ) : $body ) . '}';
            } else {
                $out .= self::scope_selectors( $prelude, $scope ) . '{' . $body . '}';
            }

            $i     = $end;
            $start = $end + 1;
        }

        return $out . substr( $css, $start );
    }

    private static function matching_brace( string $css, int $open ): int {
        $depth = 0;
        $quote = '';
        $len   = strlen( $css );
        for ( $i = $open; $i < $len; $i++ ) {
            $c = $css[ $i ];
            if ( $quote !== '' ) {
                if ( $c === '\\' ) {
                    $i++;
                } elseif ( $c === $quote ) {
                    $quote = '';
                }
                continue;
            }
            if ( $c === '"' || $c === "'" ) {
                $quote = $c;
            } elseif ( $c === '\\' ) {
                $i++;
            } elseif ( $c === '{' ) {
                $depth++;
            } elseif ( $c === '}' && --$depth === 0 ) {
                return $i;
            }
        }
        return $len;
    }

    private static function scope_selectors( string $prelude, callable $scope ): string {
        preg_match( '/^\s*/', $prelude, $lead );
        preg_match( '/\s*$/', $prelude, $trail );
        $core = trim( $prelude );
        if ( $core === '' ) {
            return $prelude;
        }

        $parts = [];
        $depth = 0;
        $quote = '';
        $buf   = '';
        for ( $i = 0, $n = strlen( $core ); $i < $n; $i++ ) {
            $c = $core[ $i ];
            if ( $quote !== '' ) {
                $buf .= $c;
                if ( $c === '\\' && $i + 1 < $n ) {
                    $buf .= $core[ ++$i ];
                } elseif ( $c === $quote ) {
                    $quote = '';
                }
                continue;
            }
            if ( $c === '"' || $c === "'" ) {
                $quote = $c;
            } elseif ( $c === '(' || $c === '[' ) {
                $depth++;
            } elseif ( $c === ')' || $c === ']' ) {
                $depth = max( 0, $depth - 1 );
            } elseif ( $c === ',' && $depth === 0 ) {
                $parts[] = trim( $buf );
                $buf     = '';
                continue;
            }
            $buf .= $c;
        }
        $parts[] = trim( $buf );

        $scoped = array_map( $scope, array_filter( $parts, static fn( string $p ): bool => $p !== '' ) );

        return $lead[0] . implode( ', ', $scoped ) . $trail[0];
    }
}
