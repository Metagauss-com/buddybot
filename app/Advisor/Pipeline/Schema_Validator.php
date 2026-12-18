<?php
/**
 * Own validator for the schema subset (SRS 06 2.3 step 3, PIP-020; A-13a-16).
 *
 * @package BuddyBot\Advisor
 */

namespace BuddyBot\Advisor\Pipeline;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Rules: type, required, enum (case-insensitive, normalised to the canonical value), additional
 * (additionalProperties:false), x-max / x-min. Limits come from explicit `x-max` / `x-min` keys
 * and from description text ("x-max 120 chars", "x-min 3, x-max 8 items, each x-max 160 chars").
 * String limits are characters (mb_strlen); array limits are item counts.
 */
final class Schema_Validator {

	public const MAX_ERRORS = 50;

	/**
	 * Validates and normalises.
	 *
	 * @param array $schema Schema.
	 * @param mixed $data   Decoded JSON.
	 * @return array{ok:bool,data:mixed,errors:array}
	 */
	public static function validate( array $schema, $data ): array {
		$errors = array();
		$out    = self::node( $schema, $data, '$', $errors, array() );
		return array(
			'ok'     => array() === $errors,
			'data'   => $out,
			'errors' => array_slice( $errors, 0, self::MAX_ERRORS ),
		);
	}

	/**
	 * Limits of a node: {min, max, item_max} (null = none).
	 *
	 * @param array $node Schema node.
	 * @return array{min:int|null,max:int|null,item_max:int|null}
	 */
	public static function limits( array $node ): array {
		$out  = array(
			'min'      => null,
			'max'      => null,
			'item_max' => null,
		);
		$desc = isset( $node['description'] ) ? (string) $node['description'] : '';
		if ( preg_match( '/each\s+x-max\s+(\d+)/i', $desc, $m ) ) {
			$out['item_max'] = (int) $m[1];
			$desc            = str_replace( $m[0], '', $desc );
		}
		if ( preg_match( '/x-max\s+(\d+)/i', $desc, $m ) ) {
			$out['max'] = (int) $m[1];
		}
		if ( preg_match( '/x-min\s+(\d+)/i', $desc, $m ) ) {
			$out['min'] = (int) $m[1];
		}
		if ( isset( $node['x-max'] ) && is_numeric( $node['x-max'] ) ) {
			$out['max'] = (int) $node['x-max'];
		}
		if ( isset( $node['x-min'] ) && is_numeric( $node['x-min'] ) ) {
			$out['min'] = (int) $node['x-min'];
		}
		return $out;
	}

	/**
	 * One node.
	 *
	 * @param array  $s      Schema node.
	 * @param mixed  $v      Value.
	 * @param string $path   Path.
	 * @param array  $errors Errors (by reference).
	 * @param array  $inherit Limits inherited from the parent array (item_max).
	 * @return mixed Normalised value.
	 */
	private static function node( array $s, $v, string $path, array &$errors, array $inherit ) {
		$type = (string) ( $s['type'] ?? '' );
		$lim  = self::limits( $s );
		if ( null === $lim['max'] && isset( $inherit['item_max'] ) ) {
			$lim['max'] = $inherit['item_max'];
		}
		switch ( $type ) {
			case 'object':
				if ( ! is_array( $v ) || ( array() !== $v && array_keys( $v ) === range( 0, count( $v ) - 1 ) ) ) {
					self::err( $errors, $path, 'type', $v );
					return $v;
				}
				$props = isset( $s['properties'] ) && is_array( $s['properties'] ) ? $s['properties'] : array();
				$out   = array();
				foreach ( (array) ( $s['required'] ?? array() ) as $req ) {
					if ( ! array_key_exists( $req, $v ) ) {
						self::err( $errors, $path . '.' . $req, 'required', null );
					}
				}
				foreach ( $v as $k => $item ) {
					if ( ! isset( $props[ $k ] ) ) {
						if ( false === ( $s['additionalProperties'] ?? true ) ) {
							self::err( $errors, $path . '.' . $k, 'additional', $item );
						}
						continue;
					}
				}
				foreach ( $props as $k => $ps ) {
					if ( array_key_exists( $k, $v ) ) {
						$out[ $k ] = self::node( (array) $ps, $v[ $k ], $path . '.' . $k, $errors, array() );
					}
				}
				return $out;
			case 'array':
				if ( ! is_array( $v ) || ( array() !== $v && array_keys( $v ) !== range( 0, count( $v ) - 1 ) ) ) {
					self::err( $errors, $path, 'type', $v );
					return $v;
				}
				self::bounds( $errors, $path, count( $v ), $lim, $v );
				$items = isset( $s['items'] ) && is_array( $s['items'] ) ? $s['items'] : array();
				$out   = array();
				foreach ( $v as $i => $item ) {
					$out[] = array() === $items ? $item : self::node( $items, $item, $path . '[' . $i . ']', $errors, array( 'item_max' => $lim['item_max'] ) );
				}
				return $out;
			case 'string':
				if ( ! is_string( $v ) ) {
					self::err( $errors, $path, 'type', $v );
					return $v;
				}
				if ( isset( $s['enum'] ) && is_array( $s['enum'] ) ) {
					foreach ( $s['enum'] as $canon ) {
						if ( 0 === strcasecmp( trim( $v ), (string) $canon ) ) {
							return (string) $canon;
						}
					}
					self::err( $errors, $path, 'enum', $v );
					return $v;
				}
				self::bounds( $errors, $path, mb_strlen( $v ), $lim, $v );
				return $v;
			case 'boolean':
				if ( ! is_bool( $v ) ) {
					self::err( $errors, $path, 'type', $v );
				}
				return $v;
			case 'integer':
				if ( ! is_int( $v ) ) {
					self::err( $errors, $path, 'type', $v );
				}
				return $v;
			case 'number':
				if ( ! is_int( $v ) && ! is_float( $v ) ) {
					self::err( $errors, $path, 'type', $v );
				}
				return $v;
			default:
				return $v;
		}
	}

	/**
	 * Min/max check.
	 *
	 * @param array  $errors Errors.
	 * @param string $path   Path.
	 * @param int    $n      Length or count.
	 * @param array  $lim    Limits.
	 * @param mixed  $v      Value.
	 * @return void
	 */
	private static function bounds( array &$errors, string $path, int $n, array $lim, $v ): void {
		if ( null !== $lim['max'] && $n > $lim['max'] ) {
			self::err( $errors, $path, 'x-max', $v );
		}
		if ( null !== $lim['min'] && $n < $lim['min'] ) {
			self::err( $errors, $path, 'x-min', $v );
		}
	}

	/**
	 * Adds an error (value as text, cut to 80 characters).
	 *
	 * @param array  $errors Errors.
	 * @param string $path   Path.
	 * @param string $rule   Rule.
	 * @param mixed  $v      Value.
	 * @return void
	 */
	private static function err( array &$errors, string $path, string $rule, $v ): void {
		$text     = is_scalar( $v ) ? (string) $v : (string) wp_json_encode( $v );
		$errors[] = array(
			'path'  => $path,
			'rule'  => $rule,
			'value' => mb_substr( $text, 0, 80 ),
		);
	}
}
