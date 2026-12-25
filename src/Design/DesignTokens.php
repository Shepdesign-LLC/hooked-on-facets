<?php
/**
 * DesignTokens — the CSS variables every HOF surface reads.
 *
 * The option `hof_tokens` holds them under `tokens`: name => value for the
 * variables the admin edited. The front end adds them as inline styles, so a
 * change here restyles every facet on the site with no rebuild.
 *
 * Up to 2.0.0 the option held CSS of the site's own, too. CustomCssMove takes
 * that to WordPress's Additional CSS.
 *
 * @package HookedOnFacets
 */

declare(strict_types=1);

namespace HookedOnFacets\Design;

defined( 'ABSPATH' ) || exit;

final class DesignTokens {

    public const OPTION = 'hof_tokens';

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
     * Only the values the admin saved, cleaned: what to lay over the defaults.
     * Values equal to their default are left out: the Styles screen saves every
     * token it shows, and a default is not an override.
     *
     * @return array<string, string>
     */
    public static function saved_overrides(): array {
        return array_diff_assoc( self::sanitize( (array) get_option( self::OPTION, [] ) ), self::defaults() );
    }

    /**
     * Everything the Styles screen needs: the values in effect now for each
     * editable token, and the brand set.
     *
     * @return array{tokens: array<string, string>, brand: array<string, string>}
     */
    public static function get(): array {
        $saved    = self::saved_overrides();
        $defaults = self::defaults();
        $tokens   = [];
        foreach ( self::brand() as $name => $brand ) {
            // A default that points at another storefront token (danger follows
            // the accent) means nothing in the admin, so show what it stands for.
            $default         = str_contains( $defaults[ $name ] ?? 'var(', 'var(' ) ? $brand : $defaults[ $name ];
            $tokens[ $name ] = $saved[ $name ] ?? $default;
        }

        return [
            'tokens' => $tokens,
            'brand'  => self::brand(),
        ];
    }

    /**
     * Clean a payload from the admin (or the stored option) down to the tokens
     * that may be kept.
     *
     * @param array<string, mixed> $raw
     * @return array<string, string>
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

        return $tokens;
    }

    /**
     * Store the styles. Nothing is stored while a value can't be used:
     * `rejected` names the tokens it is about, and `saved` is false.
     *
     * @param array<string, mixed> $raw
     * @return array<string, mixed>|null Null when the database refused the write.
     */
    public static function save( array $raw ): ?array {
        $clean    = self::sanitize( $raw );
        $sent     = array_filter( (array) ( $raw['tokens'] ?? [] ), static fn( $v ): bool => is_scalar( $v ) && trim( (string) $v ) !== '' );
        $rejected = array_keys( array_diff_key( $sent, $clean ) );
        if ( $rejected !== [] ) {
            return self::get() + [ 'saved' => false, 'rejected' => $rejected ];
        }

        // The rest of the option is CSS that CustomCssMove could not move yet.
        $next = [ 'tokens' => $clean ] + (array) get_option( self::OPTION, [] );
        // update_option() also returns false when nothing changed.
        if ( ! update_option( self::OPTION, $next, true ) && get_option( self::OPTION ) !== $next ) {
            return null;
        }

        return self::get() + [ 'saved' => true, 'rejected' => [] ];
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
}
