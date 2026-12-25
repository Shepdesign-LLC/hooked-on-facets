<?php
/**
 * A $wpdb backed by an in-memory SQLite database, for tests about which rows
 * end up in the index. It speaks enough of MySQL for the indexer's queries and
 * holds the few WordPress tables they join.
 *
 * @package HookedOnFacets\Tests
 */

declare(strict_types=1);

namespace HookedOnFacets\Tests\Support;

final class SqliteWpdb {

    public string $prefix             = 'wp_';
    public string $posts              = 'wp_posts';
    public string $postmeta           = 'wp_postmeta';
    public string $terms              = 'wp_terms';
    public string $term_taxonomy      = 'wp_term_taxonomy';
    public string $term_relationships = 'wp_term_relationships';
    public string $users              = 'wp_users';
    public string $options            = 'wp_options';

    /** The database turns down any statement that contains this, as MySQL does with a broken byte. */
    public string $refuses = '';

    /** Called with every statement before it runs. */
    public ?\Closure $before = null;

    /** Called with every question before it is answered. */
    public ?\Closure $reading = null;

    /**
     * Statements that fail once, by how they start, and MySQL's error number
     * for it. As there, a deadlock (1213) undoes the open transaction, a lock
     * timeout (1205) doesn't, and on a lost connection (2006) wpdb opens a new
     * one and runs the statement again without a word.
     *
     * @var array<int, array{0: string, 1: int}>
     */
    public array $failures = [];

    public string $last_error = '';

    /** @var string[] Errors that wpdb would put in the log or on the page. */
    public array $logged = [];
    private bool $quiet  = false;

    /** @var array<string, true> The named locks that are held. */
    public array $locks = [];

    /** Another request that waits for one of them. */
    private ?\Fiber $waiting = null;

    /** Another request has all the locks and doesn't let go. */
    public bool $locked = false;

    /** Seconds spent waiting for that. */
    public int $waited = 0;

    /** Stands for the mysqli connection, which knows the last error number. */
    public object $dbh;

    private \Pdo\Sqlite $db;
    private bool $in_transaction = false;

    public function __construct() {
        $this->dbh = (object) [ 'errno' => 0 ];
        $this->db = new \Pdo\Sqlite( 'sqlite::memory:', null, null, [ \PDO::ATTR_ERRMODE => \PDO::ERRMODE_EXCEPTION ] );
        $this->db->createFunction( 'FIND_IN_SET', static function ( $value, $list ): int {
            $at = array_search( (string) $value, explode( ',', (string) $list ), true );
            return $at === false ? 0 : $at + 1;
        } );
        // Term IDs double as term_taxonomy IDs, as they do on almost every site.
        $this->db->exec( "
            CREATE TABLE wp_posts (ID INTEGER PRIMARY KEY, post_title TEXT DEFAULT '', post_status TEXT DEFAULT 'publish', post_type TEXT DEFAULT 'product');
            CREATE TABLE wp_postmeta (post_id INTEGER, meta_key TEXT, meta_value TEXT);
            CREATE TABLE wp_terms (term_id INTEGER PRIMARY KEY, slug TEXT, name TEXT);
            CREATE TABLE wp_term_taxonomy (term_taxonomy_id INTEGER PRIMARY KEY, term_id INTEGER, taxonomy TEXT, parent INTEGER DEFAULT 0);
            CREATE TABLE wp_term_relationships (object_id INTEGER, term_taxonomy_id INTEGER);
            CREATE TABLE wp_users (ID INTEGER PRIMARY KEY, display_name TEXT);
            CREATE TABLE wp_options (option_name TEXT PRIMARY KEY, option_value TEXT);
            CREATE TABLE wp_hof_index (
                id INTEGER PRIMARY KEY, object_id INTEGER, object_type TEXT DEFAULT 'post', facet_name TEXT, facet_source TEXT DEFAULT '',
                facet_value TEXT DEFAULT '', facet_display TEXT DEFAULT '', facet_numeric REAL, lab_l REAL, lab_a REAL, lab_b REAL,
                term_id INTEGER, parent_id INTEGER, depth INTEGER DEFAULT 0
            );
        " );
    }

    public function post( int $id, string $status = 'publish', string $type = 'product', string $title = '' ): void {
        $this->db->prepare( 'REPLACE INTO wp_posts VALUES (?, ?, ?, ?)' )->execute( [ $id, $title, $status, $type ] );
    }

    public function term( int $id, string $slug, string $taxonomy, int $parent = 0, string $name = '' ): void {
        $this->db->prepare( 'REPLACE INTO wp_terms VALUES (?, ?, ?)' )->execute( [ $id, $slug, $name !== '' ? $name : ucfirst( $slug ) ] );
        $this->db->prepare( 'REPLACE INTO wp_term_taxonomy VALUES (?, ?, ?, ?)' )->execute( [ $id, $id, $taxonomy, $parent ] );
    }

    /** @param int[] $term_ids */
    public function file_under( int $post_id, array $term_ids ): void {
        $this->db->prepare( 'DELETE FROM wp_term_relationships WHERE object_id = ?' )->execute( [ $post_id ] );
        foreach ( $term_ids as $term_id ) {
            $this->db->prepare( 'INSERT INTO wp_term_relationships VALUES (?, ?)' )->execute( [ $post_id, $term_id ] );
        }
    }

    public function meta( int $post_id, string $key, string $value ): void {
        $this->db->prepare( 'INSERT INTO wp_postmeta VALUES (?, ?, ?)' )->execute( [ $post_id, $key, $value ] );
    }

    /** An option another request has stored: this one's get_option() doesn't know yet. */
    public function option( string $name, mixed $value ): void {
        $this->db->prepare( 'REPLACE INTO wp_options VALUES (?, ?)' )->execute( [ $name, serialize( $value ) ] );
    }

    /** Posts a facet finds for one value, straight from the index. A post listed twice shows twice. */
    public function indexed( string $facet, string $value ): array {
        $q = $this->db->prepare( 'SELECT object_id FROM wp_hof_index WHERE facet_name = ? AND facet_value = ? ORDER BY object_id' );
        $q->execute( [ $facet, $value ] );
        return array_map( 'intval', $q->fetchAll( \PDO::FETCH_COLUMN ) );
    }

    // ── the wpdb surface ─────────────────────────────────────────────────

    public function prepare( string $sql, mixed ...$args ): string {
        if ( count( $args ) === 1 && is_array( $args[0] ) ) {
            $args = $args[0];
        }
        return FakePrepare::sql( $sql, [ array_map( static fn( $a ) => is_string( $a ) ? str_replace( "'", "''", $a ) : $a, array_values( $args ) ) ] );
    }

    public function esc_like( string $text ): string {
        return addcslashes( $text, '_%\\' );
    }

    public function query( string $sql ): int|bool {
        if ( $this->before !== null ) {
            ( $this->before )( $sql );
        }
        if ( $this->fails( $sql ) || ( $this->refuses !== '' && str_contains( $sql, $this->refuses ) ) ) {
            return false;
        }
        $ends = in_array( $sql, [ 'COMMIT', 'ROLLBACK' ], true );
        if ( $ends && ! $this->in_transaction ) {
            return 0; // MySQL has no objection, SQLite does.
        }
        $this->in_transaction = $sql === 'START TRANSACTION' || ( $this->in_transaction && ! $ends );
        $sql = self::with_escapes( $sql );
        // SQLite deletes from one table only, without a join.
        $sql = (string) preg_replace( '/^DELETE i FROM (\S+) i\s+(.+)$/s', 'DELETE FROM $1 WHERE id IN (SELECT i.id FROM $1 i $2)', $sql );
        return (int) $this->db->exec( strtr( $sql, [ 'START TRANSACTION' => 'BEGIN', 'TRUNCATE TABLE' => 'DELETE FROM' ] ) );
    }

    /** Whether this statement is the one that $failures is waiting for. */
    private function fails( string $sql ): bool {
        $this->last_error = '';
        $this->dbh->errno = 0;
        foreach ( $this->failures as $i => [ $start, $errno ] ) {
            if ( ! str_starts_with( ltrim( $sql ), $start ) ) {
                continue;
            }
            unset( $this->failures[ $i ] );
            if ( $this->in_transaction && in_array( $errno, [ 1213, 2006 ], true ) ) {
                $this->db->exec( 'ROLLBACK' );
                $this->in_transaction = false;
            }
            if ( $errno === 2006 ) {
                $this->dbh = (object) [ 'errno' => 0 ];
                return false;
            }
            $this->last_error = "Error {$errno}";
            $this->dbh->errno = $errno;
            if ( ! $this->quiet ) {
                $this->logged[] = $this->last_error;
            }
            return true;
        }
        return false;
    }

    public function get_results( string $sql, string $output = 'ARRAY_A' ): array {
        return $this->read( $sql )?->fetchAll( \PDO::FETCH_ASSOC ) ?? [];
    }

    public function get_row( string $sql, string $output = 'ARRAY_A' ): ?array {
        return $this->read( $sql )?->fetch( \PDO::FETCH_ASSOC ) ?: null;
    }

    public function get_col( string $sql ): array {
        return $this->read( $sql )?->fetchAll( \PDO::FETCH_COLUMN ) ?? [];
    }

    public function get_var( string $sql ): ?string {
        if ( preg_match( '/^SELECT (GET|RELEASE)_LOCK\((.+?)(?:, (\d+))? \)$/', $sql, $m ) ) {
            if ( $this->locked ) {
                $this->waited += (int) ( $m[3] ?? 0 );
                return '0';
            }
            return $this->fails( $sql ) ? null : $this->lock( $m[1] === 'GET', $m[2] );
        }
        $value = $this->read( $sql )?->fetchColumn();
        return $value === false || $value === null ? null : (string) $value;
    }

    /** Who asks for a lock that somebody else has goes on as soon as it is given back. */
    private function lock( bool $get, string $name ): string {
        if ( $get && isset( $this->locks[ $name ] ) ) {
            $this->waiting = \Fiber::getCurrent();
            \Fiber::suspend();
        }
        if ( $get ) {
            $this->locks[ $name ] = true;
            return '1';
        }
        unset( $this->locks[ $name ] );
        [ $next, $this->waiting ] = [ $this->waiting, null ];
        $next?->resume();
        return '1';
    }

    public function suppress_errors( bool $suppress = true ): bool {
        [ $before, $this->quiet ] = [ $this->quiet, $suppress ];
        return $before;
    }

    /** In MySQL a backslash takes the meaning from a % or _ by itself, in SQLite it has to be told. */
    private static function with_escapes( string $sql ): string {
        return (string) preg_replace( "/ LIKE '(?:[^']|'')*'/", "$0 ESCAPE '\\\\'", $sql );
    }

    /** Null when it fails. MySQL's index hints and join orders change how fast an answer comes, not the answer. */
    private function read( string $sql ): ?\PDOStatement {
        if ( $this->reading !== null ) {
            ( $this->reading )( $sql );
        }
        return $this->fails( $sql ) ? null : $this->db->query( (string) preg_replace( [ '/ USE INDEX \(\w+\)/', '/\bSTRAIGHT_JOIN\b/' ], [ '', 'JOIN' ], self::with_escapes( $sql ) ) );
    }

    /**
     * @param array<string, mixed>      $data
     * @param array<string, int|string> $where
     */
    public function update( string $table, array $data, array $where ): int|bool {
        $list = static fn( array $columns, string $glue ): string => implode( $glue, array_map( static fn( $c ) => "{$c} = ?", array_keys( $columns ) ) );
        $sql  = "UPDATE {$table} SET {$list( $data, ', ' )} WHERE {$list( $where, ' AND ' )}";
        if ( $this->fails( $sql ) ) {
            return false;
        }
        $q = $this->db->prepare( $sql );
        $q->execute( [ ...array_values( $data ), ...array_values( $where ) ] );
        return $q->rowCount();
    }

    /** @param array<string, int|string> $where */
    public function delete( string $table, array $where, array $formats = [] ): int|bool {
        if ( $this->before !== null ) {
            ( $this->before )( "DELETE FROM {$table}" );
        }
        if ( $this->fails( "DELETE FROM {$table}" ) ) {
            return false;
        }
        $q = $this->db->prepare( "DELETE FROM {$table} WHERE " . implode( ' AND ', array_map( static fn( $c ) => "{$c} = ?", array_keys( $where ) ) ) );
        $q->execute( array_values( $where ) );
        return $q->rowCount();
    }
}
