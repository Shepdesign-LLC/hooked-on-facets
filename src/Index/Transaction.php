<?php
/**
 * Statements that belong together: all of them count, or none does.
 *
 * wpdb answers false when the database turns a statement down, and when it
 * lost its connection it opens another without a word, which leaves the open
 * transaction behind. Unnoticed, either lists a product under its old values
 * and its new ones.
 *
 * @package HookedOnFacets\Index
 */

declare(strict_types=1);

namespace HookedOnFacets\Index;

defined( 'ABSPATH' ) || exit;

final class Transaction {

    /**
     * MySQL's numbers for trouble that passes: waited too long for a lock,
     * undone to end a deadlock, connection lost (between two statements, or
     * during one).
     */
    private const PASSING = [ 1205, 1213, 2006, 2013 ];

    private const TRIES = 3;

    private function __construct() {}

    /**
     * Do this in one transaction. When another request was in the way,
     * everything is undone and done again, three times in all.
     *
     * @template T
     * @param callable( self ): T $work
     * @return T
     * @throws \RuntimeException What the database said, with its error number.
     */
    public static function run( callable $work ): mixed {
        global $wpdb;
        for ( $try = 1; ; $try++ ) {
            $transaction = new self();
            try {
                $transaction->query( 'START TRANSACTION' );
                $connection = $wpdb->dbh ?? null;
                $result     = $work( $transaction );
                $transaction->query( 'COMMIT' );
                if ( ( $wpdb->dbh ?? null ) !== $connection ) {
                    throw new \RuntimeException( 'MySQL server has gone away', 2006 );
                }
                return $result;
            } catch ( \Throwable $e ) {
                $wpdb->query( 'ROLLBACK' );
                if ( $try === self::TRIES || ! self::passes( $e ) ) {
                    throw $e;
                }
            }
        }
    }

    /**
     * One statement on its own, tried again when another request was in the way.
     *
     * For what a save changes. That can happen inside a transaction of
     * WooCommerce's, which run() would cut short.
     *
     * @param callable(): (int|bool) $statement
     * @return int|bool wpdb's answer, so false when the statement failed.
     */
    public static function insist( callable $statement ): int|bool {
        for ( $try = 1; ; $try++ ) {
            $answer = $statement();
            if ( $answer !== false || $try === self::TRIES || ! self::passes( self::error() ) ) {
                return $answer;
            }
        }
    }

    /** Run a statement that the others are worthless without. */
    public function query( string $sql ): void {
        global $wpdb;
        // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- the caller prepares it.
        if ( $wpdb->query( $sql ) === false ) {
            throw self::error();
        }
    }

    /**
     * After a statement failed that the others can do without, such as one with
     * a value the database refuses. Throws when the statement wasn't to blame.
     */
    public function check(): void {
        $error = self::error();
        if ( self::passes( $error ) ) {
            throw $error;
        }
    }

    /** What the database had against the last statement. */
    public static function error(): \RuntimeException {
        global $wpdb;
        return new \RuntimeException( (string) ( $wpdb->last_error ?? '' ), (int) ( $wpdb->dbh->errno ?? 0 ) );
    }

    private static function passes( \Throwable $error ): bool {
        return in_array( $error->getCode(), self::PASSING, true );
    }
}
