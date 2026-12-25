<?php
/**
 * DesignTokens — the CSS variables every HOF surface reads, plus site CSS.
 *
 * Stored in one option, `hof_tokens`, beside each other:
 *   tokens     name => value for the variables the admin edited
 *   custom_css free CSS, sanitized on save
 *   scope      'site' (as written) or 'facet' (every selector prefixed
 *              with .hof-facet--<slug>)
 *   facet      the slug the 'facet' scope targets
 *
 * The front end prints the tokens as an inline block and the custom CSS after
 * it, so a change here restyles every facet on the site with no rebuild.
 *
 * @package HookedOnFacets
 */

declare(strict_types=1);

namespace HookedOnFacets\Design;

defined( 'ABSPATH' ) || exit;

final class DesignTokens {

    public const OPTION = 'hof_tokens';

    /** Upper bound on stored custom CSS. Site CSS this large belongs in a theme. */
    public const MAX_CSS_BYTES = 20000;

    /**
     * Tokens the admin's own UI follows when they are saved: the brand accents
     * only. Surfaces, text and borders stay the admin's own neutrals so a dark
     * or loud storefront palette can never make the settings screens unreadable.
     */
    public const ADMIN_TOKENS = [
        '--hof-primary', '--hof-on-primary', '--hof-danger',
    ];

    /** The tokens on the Styles screen that hold a color, and the ones that hold a size. */
    private const COLORS = [
        '--hof-primary', '--hof-on-primary', '--hof-text', '--hof-muted',
        '--hof-surface', '--hof-bg', '--hof-border', '--hof-danger',
    ];
    private const SIZES = [
        '--hof-radius-sm', '--hof-radius-md', '--hof-radius-lg', '--hof-radius-pill', '--hof-space',
    ];

    /**
     * The brand set, the target of "Reset to brand". Shared with the admin UI
     * through one JSON file so the two can never drift.
     *
     * @return array<string, string>
     */
    public static function brand(): array {
        static $brand = null;
        if ( $brand === null ) {
            $raw   = file_get_contents( __DIR__ . '/brand-tokens.json' ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- local file inside the plugin, not a URL.
            $brand = is_string( $raw ) ? (array) json_decode( $raw, true ) : [];
        }
        return $brand;
    }

    /**
     * What the front end uses when nothing has been saved: the brand set for
     * every token it covers, plus the tokens only the stylesheet defines.
     * Colors come from brand() so "Reset to brand" and the front end can never
     * disagree.
     *
     * @return array<string, string>
     */
    public static function defaults(): array {
        $brand = self::brand();

        return [
            // Brand
            '--hof-primary'    => $brand['--hof-primary'],
            '--hof-on-primary' => $brand['--hof-on-primary'],
            '--hof-accent'     => $brand['--hof-danger'], // facet coral; --hof-danger below follows it
            '--hof-surface'    => $brand['--hof-surface'],
            '--hof-bg'         => $brand['--hof-bg'],
            '--hof-border'     => $brand['--hof-border'],
            '--hof-text'       => $brand['--hof-text'],
            '--hof-muted'      => $brand['--hof-muted'],
            '--hof-danger'     => 'var(--hof-accent)',

            // Spacing + radius scale
            '--hof-space'       => '8px',
            '--hof-radius-xs'   => '4px',
            '--hof-radius-sm'   => '6px',
            '--hof-radius-md'   => '8px',
            '--hof-radius-lg'   => '12px',
            '--hof-radius-xl'   => '18px',
            '--hof-radius-pill' => '999px',
            '--hof-radius-ui'   => 'var(--hof-radius-md)',

            // Typography
            '--hof-font-body'         => 'inherit',
            '--hof-font-mono'         => 'ui-monospace, "SF Mono", Menlo, monospace',
            '--hof-font-size-body'    => '1rem',
            '--hof-font-size-sm'      => '0.9375rem',
            '--hof-font-size-xs'      => '0.875rem',
            '--hof-font-size-eyebrow' => '0.75rem',

            // Facet title: sentence case, the theme's own weight scale.
            '--hof-label-color'          => 'var(--hof-text)',
            '--hof-label-font-size'      => '1.0625rem',
            '--hof-label-font-weight'    => '600',
            '--hof-label-letter-spacing' => 'normal',
            '--hof-label-transform'      => 'none',

            // Count badge: a tinted pill. bg transparent + color muted for a bare number.
            '--hof-count-color'       => 'var(--hof-primary-text)',
            '--hof-count-bg'          => 'var(--hof-tint)',
            '--hof-count-font-size'   => '0.8125rem',
            '--hof-count-font-weight' => '500',

            // Input chrome (range, search, date, dropdown, ask, visual-dna)
            '--hof-input-bg'       => 'var(--hof-surface)',
            '--hof-input-border'   => 'var(--hof-border)',
            '--hof-input-border-w' => '1px',
            '--hof-input-radius'   => 'var(--hof-radius-lg)',
            '--hof-input-height'   => '48px',
            '--hof-search-height'  => '54px',

            // Button facets + native controls
            '--hof-btn-height'    => '44px',
            '--hof-control-size'  => '20px',
        ];
    }

    /**
     * The saved option, cleaned, or an empty array when nothing was saved.
     * Values equal to their default are left out: the Styles screen saves every
     * token it shows, and a default is not an override.
     *
     * @return array{tokens: array<string, string>, custom_css: string, scope: string, facet: string}|array{}
     */
    private static function saved(): array {
        $raw = get_option( self::OPTION, [] );
        if ( ! is_array( $raw ) || $raw === [] ) {
            return [];
        }
        $saved           = self::sanitize( $raw );
        $saved['tokens'] = array_diff_assoc( $saved['tokens'], self::defaults() );
        return $saved;
    }

    /**
     * Only the values the admin saved: what to lay over the defaults.
     *
     * @return array<string, string>
     */
    public static function saved_overrides(): array {
        return self::saved()['tokens'] ?? [];
    }

    /**
     * Everything the Design tokens screen needs: the values in effect now for
     * each editable token, and the site CSS.
     *
     * @return array{tokens: array<string, string>, brand: array<string, string>, custom_css: string, scope: string, facet: string}
     */
    public static function get(): array {
        $saved    = self::saved();
        $defaults = self::defaults();
        $tokens   = [];
        foreach ( self::brand() as $name => $brand ) {
            // A default that points at another storefront token (danger follows
            // the accent) means nothing in the admin, so show what it stands for.
            $default         = str_contains( $defaults[ $name ] ?? 'var(', 'var(' ) ? $brand : $defaults[ $name ];
            $tokens[ $name ] = $saved['tokens'][ $name ] ?? $default;
        }

        return [
            'tokens'     => $tokens,
            'brand'      => self::brand(),
            'custom_css' => $saved['custom_css'] ?? '',
            'scope'      => $saved['scope'] ?? 'site',
            'facet'      => $saved['facet'] ?? '',
        ];
    }

    /**
     * Clean a payload from the admin (or the stored option) down to what may
     * be kept.
     *
     * @param array<string, mixed> $raw
     * @return array{tokens: array<string, string>, custom_css: string, scope: string, facet: string}
     */
    public static function sanitize( array $raw ): array {
        $tokens = [];
        foreach ( (array) ( $raw['tokens'] ?? [] ) as $name => $value ) {
            $name = is_string( $name ) ? strtolower( trim( $name ) ) : '';
            if ( ! preg_match( '/^--hof-[a-z0-9-]{1,60}$/', $name ) || ! is_scalar( $value ) ) {
                continue;
            }
            $clean = self::sanitize_value( (string) $value );
            if ( in_array( $name, self::COLORS, true ) ) {
                $clean = CssValue::color( $clean, $name === '--hof-text' );
            } elseif ( in_array( $name, self::SIZES, true ) ) {
                $clean = CssValue::size( $clean );
            }
            if ( $clean !== '' && count( $tokens ) < 80 ) {
                $tokens[ $name ] = $clean;
            }
        }

        $facet = isset( $raw['facet'] ) ? preg_replace( '/[^a-z0-9_-]/', '', strtolower( (string) $raw['facet'] ) ) : '';

        return [
            'tokens'     => $tokens,
            'custom_css' => self::sanitize_css( isset( $raw['custom_css'] ) ? (string) $raw['custom_css'] : '' ),
            'scope'      => ( $raw['scope'] ?? 'site' ) === 'facet' && $facet !== '' ? 'facet' : 'site',
            'facet'      => (string) $facet,
        ];
    }

    /**
     * Store the styles. Nothing is stored while a value can't be used:
     * `rejected` names the tokens it is about, and `saved` is false. With
     * `css_changed` some CSS was removed.
     *
     * @param array<string, mixed> $raw
     * @return array<string, mixed>|null Null when the database refused the write.
     */
    public static function save( array $raw ): ?array {
        $clean    = self::sanitize( $raw );
        $sent     = array_filter( (array) ( $raw['tokens'] ?? [] ), static fn( $v ): bool => is_scalar( $v ) && trim( (string) $v ) !== '' );
        $rejected = array_keys( array_diff_key( $sent, $clean['tokens'] ) );
        if ( $rejected !== [] ) {
            return self::get() + [ 'saved' => false, 'rejected' => $rejected, 'css_changed' => false ];
        }

        // update_option() also returns false when nothing changed.
        if ( ! update_option( self::OPTION, $clean, true ) && get_option( self::OPTION ) !== $clean ) {
            return null;
        }

        return self::get() + [
            'saved'       => true,
            'rejected'    => [],
            'css_changed' => $clean['custom_css'] !== trim( (string) ( $raw['custom_css'] ?? '' ) ),
        ];
    }

    /**
     * A token value is a color, length, number, font list or var() reference,
     * and comes back as it is, or empty when it can't be used. Anything that
     * could end the declaration or load something is refused, and so is any
     * other character these never have: without it the rest would be something
     * else. What gets pasted along at the ends (spaces, invisible characters, a
     * semicolon) is not worth refusing.
     */
    public static function sanitize_value( string $value ): string {
        $value = (string) preg_replace( '/^[\p{Z}\p{C}]+|[\p{Z}\p{C};]+$/u', '', $value );
        if ( strlen( $value ) > 200 || preg_match( '/url\s*\(|expression\s*\(/i', $value ) ) {
            return '';
        }
        return preg_match( '/^[\p{L}\p{M}\p{N}#%.,()\/\-_ \'"+*]*$/Du', $value ) ? $value : '';
    }

    // ── Custom CSS ───────────────────────────────────────────────────────

    /**
     * Site CSS, made safe to store and print. Leaves no `<` that could open or
     * close a tag, and removes `@import`, `expression(`, script-ish URLs and
     * any `url()` that isn't http(s). A declaration that contains one is
     * dropped whole, so what remains still means what it said. Escapes are
     * decoded and comments ignored before checking, so neither `\75rl(` nor
     * a comment in the middle of a word can slip past.
     */
    public static function sanitize_css( string $css ): string {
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

    /** CSS without its comments. A `/*` inside a string is not one. */
    private static function without_comments( string $css ): string {
        return (string) preg_replace( '#("(?:\\\\.|[^"\\\\])*"|\'(?:\\\\.|[^\'\\\\])*\')|/\*.*?\*/#s', '$1', $css );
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

    /**
     * Prefix every rule's selectors with `.hof-facet--<slug>`, so the CSS only
     * touches one facet. Rules nested in @media, @supports, @layer and
     * @container are prefixed too; @keyframes, @font-face and the like are left
     * alone. A selector that starts with the bare `.hof-facet` class is the
     * facet itself, so it is joined to the prefix rather than nested under it.
     *
     * Only selectors change: everything else is copied through verbatim. The
     * admin's live preview runs the same algorithm in JS (customCss.js); both
     * are tested against tests/fixtures/custom-css.json.
     */
    public static function scope_css( string $css, string $slug ): string {
        $slug = preg_replace( '/[^a-z0-9_-]/', '', strtolower( $slug ) );
        if ( $slug === '' || trim( $css ) === '' ) {
            return $css;
        }
        return self::scope_block( $css, '.hof-facet--' . $slug );
    }

    private static function scope_block( string $css, string $prefix ): string {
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
                $out    .= $prelude . '{' . ( $recurse ? self::scope_block( $body, $prefix ) : $body ) . '}';
            } else {
                $out .= self::scope_selectors( $prelude, $prefix ) . '{' . $body . '}';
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

    private static function scope_selectors( string $prelude, string $prefix ): string {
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

        $scoped = array_map(
            static fn( string $sel ): string => preg_match( '/^\.hof-facet(?![A-Za-z0-9_-])/', $sel )
                ? $prefix . $sel
                : $prefix . ' ' . $sel,
            array_filter( $parts, static fn( string $p ): bool => $p !== '' )
        );

        return $lead[0] . implode( ', ', $scoped ) . $trail[0];
    }

    // ── Output ───────────────────────────────────────────────────────────

    /**
     * The site CSS as the front end prints it: sanitized again on the way out
     * (the option may have been written by anything), without the admin's
     * comments, and scoped if asked.
     */
    public static function public_css(): string {
        $saved = self::saved();
        $css   = trim( self::without_comments( $saved['custom_css'] ?? '' ) );
        if ( $css === '' ) {
            return '';
        }
        return ( $saved['scope'] ?? 'site' ) === 'facet' && ( $saved['facet'] ?? '' ) !== ''
            ? self::scope_css( $css, $saved['facet'] )
            : $css;
    }
}
