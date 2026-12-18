<?php
/**
 * Base class of the ten module repositories (SRS 03 DAT-120..128).
 *
 * @package BuddyBot\Advisor
 */

namespace BuddyBot\Advisor\Storage\Repository;

use BuddyBot\Advisor\Contracts\Repository;
use BuddyBot\Advisor\Storage\Schema;
use BuddyBot\Advisor\Support\Cache;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Shared hydration, prepared writes, compare-and-set and prune primitives.
 *
 * Identifiers (table and column names) never come from request data: tables from Schema::table(),
 * columns from the COLUMNS allow-list of each child. Every value goes through $wpdb->prepare()
 * or the $wpdb->insert()/update() format arrays.
 */
abstract class BaseRepository implements Repository {

	protected const NAME         = '';
	protected const PK           = 'id';
	protected const COLUMNS      = array();
	protected const JSON_COLUMNS = array();
	protected const INT_COLUMNS  = array();

	public const MAX_JSON_BYTES = 2097152;
	public const MAX_LIMIT      = 200;
	public const MAX_BATCH      = 1000;

	/**
	 * Database object.
	 *
	 * @var \wpdb
	 */
	protected \wpdb $db;

	/**
	 * Constructor.
	 *
	 * @param \wpdb|null $db Database object; defaults to the global one.
	 */
	public function __construct( ?\wpdb $db = null ) {
		$this->db = null === $db ? $GLOBALS['wpdb'] : $db;
	}

	/**
	 * Full table name.
	 *
	 * @return string
	 */
	public function table(): string {
		return Schema::table( static::NAME );
	}

	/**
	 * Row by primary key.
	 *
	 * @param int $id Primary key value.
	 * @return array|null
	 */
	public function find( int $id ): ?array {
		$wpdb  = $this->db;
		$table = $this->table();
		$pk    = static::PK;
		$row   = $wpdb->get_row( $wpdb->prepare( "SELECT * FROM {$table} WHERE {$pk} = %d", $id ), ARRAY_A ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, PluginCheck.Security.DirectDB.UnescapedDBParameter -- custom table, no WP API exists; identifier from Schema::table(), not request data
		return is_array( $row ) ? $this->hydrate( $row ) : null;
	}

	/**
	 * Number of rows in the table.
	 *
	 * @return int
	 */
	public function count_rows(): int {
		$wpdb  = $this->db;
		$table = $this->table();
		return (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$table}" ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, PluginCheck.Security.DirectDB.UnescapedDBParameter -- custom table, no WP API exists; identifier from Schema::table(), not request data
	}

	/**
	 * Casts int columns and decodes JSON columns (DAT-123). Invalid or oversize JSON becomes null.
	 *
	 * @param array $row Raw row.
	 * @return array
	 */
	protected function hydrate( array $row ): array {
		foreach ( static::INT_COLUMNS as $col ) {
			if ( isset( $row[ $col ] ) ) {
				$row[ $col ] = (int) $row[ $col ];
			}
		}
		foreach ( static::JSON_COLUMNS as $col ) {
			if ( ! isset( $row[ $col ] ) ) {
				continue;
			}
			$raw = (string) $row[ $col ];
			if ( strlen( $raw ) > self::MAX_JSON_BYTES ) {
				$row[ $col ] = null;
				continue;
			}
			$decoded     = json_decode( $raw, true );
			$row[ $col ] = JSON_ERROR_NONE === json_last_error() ? $decoded : null;
		}
		return $row;
	}

	/**
	 * Validates column names and encodes JSON columns.
	 *
	 * @param array $data Column => value.
	 * @return array
	 * @throws \InvalidArgumentException On an unknown column or unencodable JSON.
	 * @throws \LengthException On JSON over MAX_JSON_BYTES.
	 */
	protected function dehydrate( array $data ): array {
		foreach ( $data as $col => $value ) {
			if ( ! in_array( $col, static::COLUMNS, true ) ) {
				throw new \InvalidArgumentException( 'Unknown column.' );
			}
			if ( null === $value || ! in_array( $col, static::JSON_COLUMNS, true ) ) {
				continue;
			}
			$json = wp_json_encode( $value );
			if ( false === $json ) {
				throw new \InvalidArgumentException( 'Value cannot be encoded as JSON.' );
			}
			if ( strlen( $json ) > self::MAX_JSON_BYTES ) {
				throw new \LengthException( 'JSON value too large.' );
			}
			$data[ $col ] = $json;
		}
		return $data;
	}

	/**
	 * Format placeholders for dehydrated data.
	 *
	 * @param array $data Column => value.
	 * @return string[]
	 */
	protected function formats( array $data ): array {
		$out = array();
		foreach ( array_keys( $data ) as $col ) {
			$out[] = in_array( $col, static::INT_COLUMNS, true ) ? '%d' : '%s';
		}
		return $out;
	}

	/**
	 * Inserts one row. Null values are written as SQL NULL.
	 *
	 * @param array $data Column => value.
	 * @return int Insert id, or 0 on failure.
	 */
	protected function insert_row( array $data ): int {
		$wpdb = $this->db;
		$data = $this->dehydrate( $data );
		$ok   = $wpdb->insert( $this->table(), $data, $this->formats( $data ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery -- custom table, no WP API exists; write path invalidates cache group dpwap_ai
		Cache::bump( static::NAME );
		return false === $ok ? 0 : (int) $wpdb->insert_id;
	}

	/**
	 * Builds "col = %s, col2 = NULL" and its values from dehydrated data.
	 *
	 * @param array $data Dehydrated column => value.
	 * @return array{0:string,1:array}
	 */
	protected function set_clause( array $data ): array {
		$parts = array();
		$args  = array();
		foreach ( $data as $col => $value ) {
			if ( null === $value ) {
				$parts[] = "{$col} = NULL";
				continue;
			}
			$parts[] = $col . ' = ' . ( in_array( $col, static::INT_COLUMNS, true ) ? '%d' : '%s' );
			$args[]  = $value;
		}
		return array( implode( ', ', $parts ), $args );
	}

	/**
	 * Compare-and-set update (DAT-124): changes the row only if it still has the expected status.
	 *
	 * @param int    $id          Primary key.
	 * @param string $from_status Expected current status.
	 * @param array  $set         Column => new value.
	 * @param array  $also        Extra equality conditions, column => value.
	 * @return bool True only when exactly one row changed.
	 */
	protected function cas_update( int $id, string $from_status, array $set, array $also = array() ): bool {
		$wpdb = $this->db;
		$this->dehydrate( $also );
		list( $set_sql, $args ) = $this->set_clause( $this->dehydrate( $set ) );
		$table                  = $this->table();
		$pk                     = static::PK;
		$where                  = "{$pk} = %d AND status = %s";
		$args[]                 = $id;
		$args[]                 = $from_status;
		foreach ( $also as $col => $value ) {
			$where .= " AND {$col} = " . ( in_array( $col, static::INT_COLUMNS, true ) ? '%d' : '%s' );
			$args[] = $value;
		}
		$sql = "UPDATE {$table} SET {$set_sql} WHERE {$where}";
		$res = $wpdb->query( $wpdb->prepare( $sql, $args ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.NotPrepared, PluginCheck.Security.DirectDB.UnescapedDBParameter -- custom table, no WP API exists; write path invalidates cache group dpwap_ai; SQL built from allow-listed identifiers, values prepared
		Cache::bump( static::NAME );
		return 1 === $res;
	}

	/**
	 * Placeholder list for IN() (DAT-121). Callers short-circuit empty arrays.
	 *
	 * @param array  $values Values.
	 * @param string $type   '%d' or '%s'.
	 * @return string
	 */
	protected function placeholders( array $values, string $type ): string {
		$type = '%s' === $type ? '%s' : '%d';
		return implode( ',', array_fill( 0, count( $values ), $type ) );
	}

	/**
	 * Prune primitive part 1 (DAT-126): ids matching a code-built condition, oldest first.
	 *
	 * @param string $where_sql Condition with placeholders (code-built, never request data).
	 * @param array  $args      Values for the placeholders.
	 * @param int    $limit     Max ids (1..MAX_BATCH).
	 * @return int[]
	 */
	protected function select_ids( string $where_sql, array $args, int $limit ): array {
		$wpdb   = $this->db;
		$table  = $this->table();
		$pk     = static::PK;
		$args[] = max( 1, min( self::MAX_BATCH, $limit ) );
		$sql    = "SELECT {$pk} FROM {$table} WHERE {$where_sql} ORDER BY {$pk} ASC LIMIT %d";
		$ids    = $wpdb->get_col( $wpdb->prepare( $sql, $args ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.NotPrepared, PluginCheck.Security.DirectDB.UnescapedDBParameter -- custom table, no WP API exists; SQL built from allow-listed identifiers, values prepared
		return array_map( 'intval', (array) $ids );
	}

	/**
	 * Prune primitive part 2 (DAT-126): deletes rows by id, in chunks of MAX_BATCH.
	 *
	 * @param int[] $ids Primary keys.
	 * @return int Rows deleted.
	 */
	protected function delete_ids( array $ids ): int {
		$ids = array_values( array_unique( array_map( 'intval', $ids ) ) );
		if ( array() === $ids ) {
			return 0;
		}
		$wpdb  = $this->db;
		$table = $this->table();
		$pk    = static::PK;
		$n     = 0;
		foreach ( array_chunk( $ids, self::MAX_BATCH ) as $chunk ) {
			$in  = $this->placeholders( $chunk, '%d' );
			$sql = "DELETE FROM {$table} WHERE {$pk} IN ({$in})";
			$n  += (int) $wpdb->query( $wpdb->prepare( $sql, $chunk ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.NotPrepared, PluginCheck.Security.DirectDB.UnescapedDBParameter -- custom table, no WP API exists; write path invalidates cache group dpwap_ai; SQL built from allow-listed identifiers, values prepared
		}
		Cache::bump( static::NAME );
		return $n;
	}

	/**
	 * Runs a prepared statement and invalidates the table cache. Returns rows affected (0 on error).
	 *
	 * @param string $sql  SQL with placeholders (code-built, identifiers from Schema::table()).
	 * @param array  $args Values.
	 * @return int
	 */
	protected function write( string $sql, array $args ): int {
		$wpdb = $this->db;
		$res  = array() === $args ? $wpdb->query( $sql ) : $wpdb->query( $wpdb->prepare( $sql, $args ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.NotPrepared, PluginCheck.Security.DirectDB.UnescapedDBParameter -- custom table, no WP API exists; write path invalidates cache group dpwap_ai; SQL built from allow-listed identifiers, values prepared
		Cache::bump( static::NAME );
		return false === $res ? 0 : (int) $res;
	}

	/**
	 * Reads rows with a prepared statement and hydrates them.
	 *
	 * @param string $sql  SQL with placeholders (code-built).
	 * @param array  $args Values.
	 * @return array[]
	 */
	protected function rows( string $sql, array $args ): array {
		$wpdb = $this->db;
		$rows = array() === $args ? $wpdb->get_results( $sql, ARRAY_A ) : $wpdb->get_results( $wpdb->prepare( $sql, $args ), ARRAY_A ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.NotPrepared, PluginCheck.Security.DirectDB.UnescapedDBParameter -- custom table, no WP API exists; SQL built from allow-listed identifiers, values prepared
		$out  = array();
		foreach ( (array) $rows as $row ) {
			$out[] = $this->hydrate( $row );
		}
		return $out;
	}

	/**
	 * Reads one value with a prepared statement.
	 *
	 * @param string $sql  SQL with placeholders (code-built).
	 * @param array  $args Values.
	 * @return string|null
	 */
	protected function value( string $sql, array $args ) {
		$wpdb = $this->db;
		return array() === $args ? $wpdb->get_var( $sql ) : $wpdb->get_var( $wpdb->prepare( $sql, $args ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.NotPrepared, PluginCheck.Security.DirectDB.UnescapedDBParameter -- custom table, no WP API exists; SQL built from allow-listed identifiers, values prepared
	}

	/**
	 * INSERT ... ON DUPLICATE KEY UPDATE for one row. Returns the id of the inserted or existing row
	 * (id = LAST_INSERT_ID(id) trick), or the PK value given in $data for tables without AUTO_INCREMENT.
	 *
	 * @param array    $data        Column => value.
	 * @param string[] $update_cols Columns copied from the new values on duplicate.
	 * @param array    $raw_updates Extra "col = expr" fragments (code-built constants only).
	 * @return int
	 */
	protected function upsert_row( array $data, array $update_cols, array $raw_updates = array() ): int {
		$wpdb  = $this->db;
		$data  = $this->dehydrate( $data );
		$table = $this->table();
		$pk    = static::PK;
		$vals  = array();
		$args  = array();
		foreach ( $data as $col => $value ) {
			if ( null === $value ) {
				$vals[] = 'NULL';
				continue;
			}
			$vals[] = in_array( $col, static::INT_COLUMNS, true ) ? '%d' : '%s';
			$args[] = $value;
		}
		$updates = 'id' === $pk ? array( 'id = LAST_INSERT_ID(id)' ) : array();
		foreach ( $update_cols as $col ) {
			if ( in_array( $col, static::COLUMNS, true ) ) {
				$updates[] = "{$col} = VALUES({$col})";
			}
		}
		foreach ( $raw_updates as $fragment ) {
			$updates[] = $fragment;
		}
		if ( array() === $updates ) {
			$updates[] = "{$pk} = {$pk}";
		}
		$cols = implode( ', ', array_keys( $data ) );
		$sql  = "INSERT INTO {$table} ({$cols}) VALUES (" . implode( ', ', $vals ) . ') ON DUPLICATE KEY UPDATE ' . implode( ', ', $updates );
		$res  = array() === $args ? $wpdb->query( $sql ) : $wpdb->query( $wpdb->prepare( $sql, $args ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.NotPrepared, PluginCheck.Security.DirectDB.UnescapedDBParameter -- custom table, no WP API exists; write path invalidates cache group dpwap_ai; SQL built from allow-listed identifiers, values prepared
		Cache::bump( static::NAME );
		if ( false === $res ) {
			return 0;
		}
		if ( 'id' !== $pk ) {
			return isset( $data[ $pk ] ) ? (int) $data[ $pk ] : 0;
		}
		return (int) $wpdb->insert_id;
	}

	/**
	 * Runs $work atomically when the engine is InnoDB (DAT-124); otherwise a plain call.
	 *
	 * @param callable $work Work.
	 * @return mixed The result of $work.
	 * @throws \Throwable Rethrown after ROLLBACK.
	 */
	protected function transaction( callable $work ) {
		if ( ! Schema::is_innodb() ) {
			return $work();
		}
		$wpdb = $this->db;
		$wpdb->query( 'START TRANSACTION' ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- transaction control for module-table writes (DAT-124)
		try {
			$result = $work();
			$wpdb->query( 'COMMIT' ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- transaction control for module-table writes (DAT-124)
			return $result;
		} catch ( \Throwable $e ) {
			$wpdb->query( 'ROLLBACK' ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- transaction control for module-table writes (DAT-124)
			throw $e;
		}
	}

	/**
	 * Allow-listed ORDER BY column (DAT-128).
	 *
	 * @param string   $requested Requested column.
	 * @param string[] $allowed   Allowed columns.
	 * @param string   $fallback  Default column.
	 * @return string
	 */
	protected static function orderby( string $requested, array $allowed, string $fallback ): string {
		return in_array( $requested, $allowed, true ) ? $requested : $fallback;
	}

	/**
	 * ASC or DESC.
	 *
	 * @param string $order Requested order.
	 * @return string
	 */
	protected static function order( string $order ): string {
		return 'ASC' === strtoupper( $order ) ? 'ASC' : 'DESC';
	}

	/**
	 * Clamped page size (1..MAX_LIMIT).
	 *
	 * @param int $limit Requested size.
	 * @return int
	 */
	protected static function limit( int $limit ): int {
		return max( 1, min( self::MAX_LIMIT, $limit ) );
	}

	/**
	 * Validates a value against an allowed list.
	 *
	 * @param string   $value   Value.
	 * @param string[] $allowed Allowed values.
	 * @return string
	 * @throws \InvalidArgumentException When not allowed.
	 */
	protected static function must_be( string $value, array $allowed ): string {
		if ( ! in_array( $value, $allowed, true ) ) {
			throw new \InvalidArgumentException( 'Value not allowed.' );
		}
		return $value;
	}
}
