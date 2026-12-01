<?php
/**
 * A stand-in for wpdb::prepare() that the test doubles share.
 *
 * Fills placeholders left to right the way WordPress does: %i becomes a
 * backtick-quoted identifier (WordPress 6.2+), %s a quoted string, %d an
 * integer and %f a float. Arguments may be passed one by one or as a single
 * array. No escaping: the doubles only need to read the SQL back.
 *
 * @package HookedOnFacets\Tests
 */

declare(strict_types=1);

namespace HookedOnFacets\Tests\Support;

final class FakePrepare {

    /**
     * @param array<int, mixed> $args
     */
    public static function sql( string $sql, array $args ): string {
        if ( count( $args ) === 1 && is_array( $args[0] ) ) {
            $args = array_values( $args[0] );
        }
        $i = 0;
        return (string) preg_replace_callback(
            '/%([isdf])/',
            static function ( array $m ) use ( &$i, $args ): string {
                $value = $args[ $i++ ] ?? '';
                return match ( $m[1] ) {
                    'i'     => '`' . $value . '`',
                    'd'     => (string) (int) $value,
                    'f'     => (string) (float) $value,
                    default => "'" . $value . "'",
                };
            },
            $sql
        );
    }
}
