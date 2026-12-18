<?php
/**
 * Read-only lookups in third-party redirect tables (SRS 03 DAT-082 step 5; WP-10 3.4).
 *
 * @package BuddyBot\Advisor
 */

namespace BuddyBot\Advisor\Storage\Repository;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * The only place that reads tables of other plugins. Prepared statements only; table existence is
 * checked once per request with SHOW TABLES LIKE. Never writes.
 */
final class ThirdPartyRedirects {

	/**
	 * Allowed table suffixes (after the site prefix).
	 */
	public const TABLES = array( 'redirection_items', 'rank_math_redirections' );

	/**
	 * Existence per table for this request.
	 *
	 * @var array<string,bool>
	 */
	private static array $exists = array();

	/**
	 * Database.
	 *
	 * @var \wpdb
	 */
	private \wpdb $db;

	/**
	 * Constructor.
	 *
	 * @param \wpdb|null $db Database.
	 */
	public function __construct( ?\wpdb $db = null ) {
		$this->db = null === $db ? $GLOBALS['wpdb'] : $db;
	}

	/**
	 * Whether a third-party table exists (cached per request).
	 *
	 * @param string $suffix One of TABLES.
	 * @return bool
	 */
	public function table_exists( string $suffix ): bool {
		if ( ! in_array( $suffix, self::TABLES, true ) ) {
			return false;
		}
		if ( ! isset( self::$exists[ $suffix ] ) ) {
			$name                    = $this->name( $suffix );
			$found                   = $this->db->get_var( $this->db->prepare( 'SHOW TABLES LIKE %s', $this->db->esc_like( $name ) ) );
			self::$exists[ $suffix ] = $found === $name;
		}
		return self::$exists[ $suffix ];
	}

	/**
	 * Full name of an allow-listed third-party table (site prefix + constant suffix, never request data).
	 *
	 * @param string $suffix One of TABLES.
	 * @return string
	 * @throws \InvalidArgumentException On an unknown suffix.
	 */
	private function name( string $suffix ): string {
		if ( ! in_array( $suffix, self::TABLES, true ) ) {
			throw new \InvalidArgumentException( 'Unknown third-party table.' );
		}
		return $this->db->prefix . $suffix;
	}

	/**
	 * Redirection plugin: target of an enabled plain (non-regex) item whose url equals the path.
	 *
	 * @param string $path Request path (and query).
	 * @return string|null
	 */
	public function redirection_target( string $path ): ?string {
		if ( ! $this->table_exists( 'redirection_items' ) ) {
			return null;
		}
		$tp = $this->name( 'redirection_items' );
		$v  = $this->db->get_var( $this->db->prepare( "SELECT action_data FROM {$tp} WHERE url = %s AND status = 'enabled' AND regex = 0 LIMIT 1", $path ) );
		return is_string( $v ) && '' !== $v ? $v : null;
	}

	/**
	 * Rank Math: target of an active redirection whose serialized sources mention the path.
	 *
	 * @param string $path Request path without the leading slash.
	 * @return string|null
	 */
	public function rank_math_target( string $path ): ?string {
		if ( ! $this->table_exists( 'rank_math_redirections' ) ) {
			return null;
		}
		$tp   = $this->name( 'rank_math_redirections' );
		$like = '%' . $this->db->esc_like( '"' . $path . '"' ) . '%';
		$v    = $this->db->get_var( $this->db->prepare( "SELECT url_to FROM {$tp} WHERE status = 'active' AND sources LIKE %s LIMIT 1", $like ) );
		return is_string( $v ) && '' !== $v ? $v : null;
	}

	/**
	 * Clears the per-request existence cache.
	 *
	 * @internal tests only.
	 * @return void
	 */
	public static function reset_for_tests(): void {
		self::$exists = array();
	}
}
