<?php
/**
 * Run-time privacy filter for search queries (SRS 04 GOO-090/091, SRS 03 DAT-025; A-10-2).
 *
 * @package BuddyBot\Advisor
 */

namespace BuddyBot\Advisor\Google;

use BuddyBot\Advisor\Support\PiiFilter;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Wraps PiiFilter and adds IP addresses, card-like numbers, URLs with '@', display names and the
 * prompt-bound length cap. Rejected text is never stored, returned or logged; only counts per reason.
 * The display-name list lives in memory for this request only.
 */
final class Query_Filter {

	public const PURPOSES          = array( 'store', 'prompt' );
	public const PROMPT_MAX_LENGTH = 120;
	public const MAX_NAMES         = 500;

	/**
	 * Returns display names (string[]) of users who can edit posts.
	 *
	 * @var callable|null
	 */
	private $names_provider;

	/**
	 * Lower-cased multi-word display names, built once.
	 *
	 * @var array<string,bool>|null
	 */
	private ?array $names = null;

	/**
	 * Constructor.
	 *
	 * @param callable|null $names_provider Test seam; default reads users with edit_posts (max 500).
	 */
	public function __construct( ?callable $names_provider = null ) {
		$this->names_provider = $names_provider;
	}

	/**
	 * Whether a query may be kept for the purpose.
	 *
	 * @param string $q       Query.
	 * @param string $purpose store|prompt.
	 * @return bool
	 */
	public function is_safe( string $q, string $purpose = 'store' ): bool {
		return '' === $this->reason( $q, $purpose );
	}

	/**
	 * Why a query is rejected, or ''.
	 *
	 * @param string $q       Query.
	 * @param string $purpose store|prompt.
	 * @return string
	 */
	public function reason( string $q, string $purpose = 'store' ): string {
		$r = PiiFilter::reason( $q );
		if ( '' !== $r ) {
			return $r;
		}
		if ( preg_match( '#[a-z][a-z0-9+.-]*://[^\s]*@#i', $q ) || preg_match( '#\bwww\.[^\s]*@#i', $q ) ) {
			return 'url_at';
		}
		foreach ( preg_split( '/[\s,;]+/', $q ) as $t ) {
			$t = trim( $t, '[]()<>"\'' );
			if ( '' !== $t && ( false !== strpos( $t, '.' ) || false !== strpos( $t, ':' ) ) && false !== filter_var( $t, FILTER_VALIDATE_IP ) ) {
				return 'ip';
			}
		}
		if ( preg_match_all( '/\d(?:[ -]?\d){12,18}/', $q, $m ) ) {
			foreach ( $m[0] as $run ) {
				if ( self::luhn( (string) preg_replace( '/\D/', '', $run ) ) ) {
					return 'card';
				}
			}
		}
		if ( $this->has_display_name( $q ) ) {
			return 'display_name';
		}
		if ( 'prompt' === $purpose ) {
			$len = function_exists( 'mb_strlen' ) ? mb_strlen( $q, 'UTF-8' ) : strlen( $q );
			if ( $len > self::PROMPT_MAX_LENGTH ) {
				return 'too_long_prompt';
			}
		}
		return '';
	}

	/**
	 * Filters rows with a 'query' key; rows without query text pass. Minimum impressions are the writer's job.
	 *
	 * @param array  $rows    Rows.
	 * @param string $purpose store|prompt.
	 * @return array{rows:array,dropped:array<string,int>}
	 */
	public function filter_rows( array $rows, string $purpose = 'store' ): array {
		$kept    = array();
		$dropped = array();
		foreach ( $rows as $row ) {
			$q = is_array( $row ) && isset( $row['query'] ) ? (string) $row['query'] : '';
			$r = '' === $q ? '' : $this->reason( $q, $purpose );
			if ( '' !== $r ) {
				$dropped[ $r ] = ( $dropped[ $r ] ?? 0 ) + 1;
				continue;
			}
			$kept[] = $row;
		}
		return array(
			'rows'    => $kept,
			'dropped' => $dropped,
		);
	}

	/**
	 * Luhn check for 13..19 digits.
	 *
	 * @param string $digits Digits.
	 * @return bool
	 */
	public static function luhn( string $digits ): bool {
		$n = strlen( $digits );
		if ( $n < 13 || $n > 19 ) {
			return false;
		}
		$sum = 0;
		for ( $i = 0; $i < $n; $i++ ) {
			$d = (int) $digits[ $n - 1 - $i ];
			if ( 1 === $i % 2 ) {
				$d *= 2;
				if ( $d > 9 ) {
					$d -= 9;
				}
			}
			$sum += $d;
		}
		return 0 === $sum % 10;
	}

	/**
	 * Whether 2+ consecutive capitalised words of the raw query equal a display name (case-insensitive).
	 *
	 * @param string $q Raw query.
	 * @return bool
	 */
	private function has_display_name( string $q ): bool {
		if ( ! preg_match_all( '/\p{Lu}[\p{L}\'-]*(?:\s+\p{Lu}[\p{L}\'-]*)+/u', $q, $m ) ) {
			return false;
		}
		$names = $this->names();
		if ( array() === $names ) {
			return false;
		}
		foreach ( $m[0] as $run ) {
			$words = preg_split( '/\s+/u', trim( $run ) );
			$n     = count( $words );
			for ( $i = 0; $i < $n - 1; $i++ ) {
				for ( $j = $i + 2; $j <= $n; $j++ ) {
					if ( isset( $names[ self::lower( implode( ' ', array_slice( $words, $i, $j - $i ) ) ) ] ) ) {
						return true;
					}
				}
			}
		}
		return false;
	}

	/**
	 * Multi-word display names, lower-cased (built once per instance; never stored or logged).
	 *
	 * @return array<string,bool>
	 */
	private function names(): array {
		if ( null !== $this->names ) {
			return $this->names;
		}
		$list = null === $this->names_provider ? self::wp_names() : (array) call_user_func( $this->names_provider );
		$out  = array();
		foreach ( array_slice( $list, 0, self::MAX_NAMES ) as $name ) {
			$name = self::lower( trim( (string) preg_replace( '/\s+/u', ' ', (string) $name ) ) );
			if ( false !== strpos( $name, ' ' ) ) {
				$out[ $name ] = true;
			}
		}
		$this->names = $out;
		return $out;
	}

	/**
	 * Display names of users who can edit posts.
	 *
	 * @return string[]
	 */
	private static function wp_names(): array {
		if ( ! function_exists( 'get_users' ) ) {
			return array();
		}
		$users = get_users(
			array(
				'capability' => 'edit_posts',
				'fields'     => array( 'display_name' ),
				'number'     => self::MAX_NAMES,
			)
		);
		$out   = array();
		foreach ( (array) $users as $u ) {
			$out[] = is_object( $u ) && isset( $u->display_name ) ? (string) $u->display_name : '';
		}
		return $out;
	}

	/**
	 * Lower-case.
	 *
	 * @param string $s Text.
	 * @return string
	 */
	private static function lower( string $s ): string {
		return function_exists( 'mb_strtolower' ) ? mb_strtolower( $s, 'UTF-8' ) : strtolower( $s );
	}
}
