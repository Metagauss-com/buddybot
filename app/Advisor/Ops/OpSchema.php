<?php
/**
 * Op schema (SRS 07 SUG-020..026, A-15-5; WP-15a).
 *
 * @package BuddyBot\Advisor
 */

namespace BuddyBot\Advisor\Ops;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Validates a stored payload's ops and says whether v1 can execute each one. v1 executes
 * replace_block, insert_after, delete_block and update_meta(excerpt). The other known ops stay
 * `unsupported` until an executor is registered through filter bbai_op_executors (WP-16):
 * array( '<op>' or 'update_meta:<field>' => callable ).
 */
final class OpSchema {

	public const MAX_OPS   = 12;
	public const BLOCK_OPS = array( 'replace_block', 'insert_after', 'delete_block' );
	public const SUPPORTED = array( 'replace_block', 'insert_after', 'delete_block', 'update_meta:excerpt' );
	public const KNOWN     = array( 'replace_block', 'insert_after', 'delete_block', 'update_meta', 'update_slug', 'update_seo_title', 'update_meta_description', 'update_focus_keyphrase', 'add_internal_link', 'update_image_alt', 'update_taxonomy_suggestion' );
	public const META      = array( 'excerpt', 'seo_title', 'meta_description', 'title', 'none' );

	/**
	 * Op id: `id` when given, else `op<n>` by position (WP-14 rows carry no id).
	 *
	 * @param array $op    Op.
	 * @param int   $index Position.
	 * @return string
	 */
	public static function id( array $op, int $index ): string {
		$id = isset( $op['id'] ) && is_scalar( $op['id'] ) ? (string) $op['id'] : '';
		return '' !== $id ? $id : 'op' . ( $index + 1 );
	}

	/**
	 * Errors of a payload (empty when valid).
	 *
	 * @param array  $payload Payload.
	 * @param string $type    Suggestion type.
	 * @return string[] Codes like `too_many_ops`, `unknown_op:op2`, `fields:op1`, `depends_on:op3`.
	 */
	public static function validate( array $payload, string $type ): array {
		$ops = $payload['ops'] ?? array();
		if ( ! is_array( $ops ) ) {
			return array( 'ops_not_list' );
		}
		if ( array() === $ops ) {
			return in_array( $type, array( 'edit_existing', 'merge_redirect' ), true ) ? array( 'no_ops' ) : array();
		}
		$out = array();
		if ( count( $ops ) > self::MAX_OPS ) {
			$out[] = 'too_many_ops';
		}
		$ids = array();
		foreach ( array_values( $ops ) as $i => $op ) {
			if ( is_array( $op ) ) {
				$ids[ self::id( $op, $i ) ] = true;
			}
		}
		foreach ( array_values( $ops ) as $i => $op ) {
			if ( ! is_array( $op ) ) {
				$out[] = 'not_object:op' . ( $i + 1 );
				continue;
			}
			$id   = self::id( $op, $i );
			$kind = (string) ( $op['op'] ?? '' );
			if ( ! in_array( $kind, self::KNOWN, true ) ) {
				$out[] = 'unknown_op:' . $id;
				continue;
			}
			if ( ! self::fields_ok( $op, $kind ) ) {
				$out[] = 'fields:' . $id;
			}
			foreach ( (array) ( $op['depends_on'] ?? array() ) as $dep ) {
				if ( ! is_scalar( $dep ) || ! isset( $ids[ (string) $dep ] ) || (string) $dep === $id ) {
					$out[] = 'depends_on:' . $id;
					break;
				}
			}
		}
		return $out;
	}

	/**
	 * Whether v1 (or a registered executor) can run an op.
	 *
	 * @param array $op  Op.
	 * @param array $ctx Context: `post` (WP_Post) applies PostTypeRules (WP-16d).
	 * @return string ok|unsupported
	 */
	public static function support( array $op, array $ctx = array() ): string {
		$post = $ctx['post'] ?? null;
		if ( $post instanceof \WP_Post && ! PostTypeRules::allows( $post, $op ) ) {
			return 'unsupported';
		}
		$key = self::key( $op );
		if ( in_array( $key, self::SUPPORTED, true ) ) {
			return 'ok';
		}
		$ex = apply_filters( 'bbai_op_executors', array() );
		return is_array( $ex ) && isset( $ex[ $key ] ) && is_callable( $ex[ $key ] ) ? 'ok' : 'unsupported';
	}

	/**
	 * Support key: op name, or update_meta:<field>.
	 *
	 * @param array $op Op.
	 * @return string
	 */
	public static function key( array $op ): string {
		$kind = (string) ( $op['op'] ?? '' );
		return 'update_meta' === $kind ? 'update_meta:' . (string) ( $op['meta_field'] ?? '' ) : $kind;
	}

	/**
	 * Required fields per op.
	 *
	 * @param array  $op   Op.
	 * @param string $kind Op name.
	 * @return bool
	 */
	private static function fields_ok( array $op, string $kind ): bool {
		$path = (string) ( $op['path'] ?? '' );
		$hash = (string) ( $op['hash'] ?? '' );
		$html = (string) ( $op['new_html'] ?? '' );
		switch ( $kind ) {
			case 'replace_block':
				return '' !== $path && 1 === preg_match( '/^[0-9a-f]{12}$/', $hash ) && '' !== trim( $html );
			case 'delete_block':
				return '' !== $path && 1 === preg_match( '/^[0-9a-f]{12}$/', $hash );
			case 'insert_after':
				return '' !== trim( $html ) && ( '' === $path || 1 === preg_match( '/^[0-9a-f]{12}$/', $hash ) );
			case 'update_meta':
				return in_array( (string) ( $op['meta_field'] ?? '' ), self::META, true ) && 'none' !== (string) $op['meta_field'] && is_string( $op['new_value'] ?? null );
			default:
				return true;
		}
	}
}
