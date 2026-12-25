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

        update_option( DesignTokens::OPTION, [ 'tokens' => $stored['tokens'] ?? [] ], true );
    }

    /**
     * For a visitor, WordPress runs what is stored through its filter for post
     * text, which turns the > in `.a > .b` into &gt;. This CSS was cleaned when
     * an administrator saved it, so it goes in as it is.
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
        // No < that starts a tag. 2.0.0 stored none, but anything can write an option.
        $css   = trim( (string) preg_replace( '#<(?=[a-z/!?])#i', '< ', (string) $stored['custom_css'] ) );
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
