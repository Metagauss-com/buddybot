<?php
/**
 * Allowed ops per post type and builder state (SRS 07 SUG-173, SUG-174; WP-16d).
 *
 * @package BuddyBot\Advisor
 */

namespace BuddyBot\Advisor\Ops;

use BuddyBot\Advisor\Pipeline\Block_Index;
use BuddyBot\Advisor\Pipeline\Builder_Detector;
use BuddyBot\Advisor\Pipeline\Number_Guard;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * The one source of the op rules, used by OpSchema::support() (context `post`), Finalize_Stage
 * (ops dropped at generation) and ApplyService (precondition 6, AI-APL-003):
 * - builder-managed: title, excerpt, meta (SEO) and image alt only;
 * - product: content ops on the long description, excerpt (short description), title, meta, alt;
 * - other custom types: content ops only with `editor` support;
 * - post/page: every known v1 op.
 * Filter bbai_post_type_rules may only remove ops (the result is intersected).
 * Keys use OpSchema::key() (op name, or update_meta:<field>).
 */
final class PostTypeRules {

	public const CONTENT   = array( 'replace_block', 'insert_after', 'delete_block', 'add_internal_link' );
	public const SURFACE   = array( 'update_title', 'update_meta:title', 'update_meta:excerpt', 'update_meta:seo_title', 'update_meta:meta_description', 'update_meta:focus_keyphrase', 'update_seo_title', 'update_meta_description', 'update_focus_keyphrase', 'update_image_alt' );
	public const ONLY_POST = array( 'update_slug', 'update_taxonomy_suggestion' );

	/**
	 * Allowed op keys for a post.
	 *
	 * @param \WP_Post $p Post.
	 * @return string[]
	 */
	public static function allowed_ops( \WP_Post $p ): array {
		$type = (string) $p->post_type;
		if ( '' !== Builder_Detector::detect( $p ) ) {
			$base = self::SURFACE;
		} elseif ( in_array( $type, array( 'post', 'page' ), true ) ) {
			$base = array_merge( self::CONTENT, self::SURFACE, self::ONLY_POST );
		} elseif ( 'product' === $type || post_type_supports( $type, 'editor' ) ) {
			$base = array_merge( self::CONTENT, self::SURFACE );
		} else {
			$base = self::SURFACE;
		}
		$filtered = apply_filters( 'bbai_post_type_rules', $base, $p );
		return is_array( $filtered ) ? array_values( array_intersect( $base, array_map( 'strval', $filtered ) ) ) : $base;
	}

	/**
	 * Whether an op may run on a post.
	 *
	 * @param \WP_Post $p  Post.
	 * @param array    $op Op.
	 * @return bool
	 */
	public static function allows( \WP_Post $p, array $op ): bool {
		$key = OpSchema::key( $op );
		$key = 'update_excerpt' === $key ? 'update_meta:excerpt' : $key;
		return in_array( $key, self::allowed_ops( $p ), true );
	}

	/**
	 * Drops generated ops the rules refuse (and, on products, ops changing a number or unit).
	 * Builder posts keep every op here: Builder_Task_Converter turns their content ops into a task.
	 * Claims are re-indexed; dropped ops are logged in payload `dropped_ops` {op, reason}.
	 *
	 * @param \WP_Post $p       Post.
	 * @param array    $payload Edit payload (ops, claims_to_verify).
	 * @return array Payload.
	 */
	public static function filter_payload( \WP_Post $p, array $payload ): array {
		$builder = '' !== Builder_Detector::detect( $p );
		$leaves  = null;
		$keep    = array();
		$map     = array();
		$drop    = array();
		foreach ( array_values( (array) ( $payload['ops'] ?? array() ) ) as $i => $op ) {
			$op     = (array) $op;
			$reason = '';
			if ( ! $builder && ! self::allows( $p, $op ) ) {
				$reason = 'post_type_rules';
			} elseif ( 'product' === $p->post_type ) {
				if ( null === $leaves ) {
					$leaves = Block_Index::build( $p );
				}
				if ( self::changes_product_fact( self::old_text( $p, $leaves, $op ), (string) ( $op['new_html'] ?? '' ) . ' ' . (string) ( $op['new_value'] ?? '' ) ) ) {
					$reason = 'product_fact';
				}
			}
			if ( '' !== $reason ) {
				$drop[] = array(
					'op'     => OpSchema::key( $op ),
					'reason' => $reason,
				);
				continue;
			}
			$map[ $i ] = count( $keep );
			$keep[]    = $op;
		}
		if ( array() === $drop ) {
			return $payload;
		}
		$claims = array();
		foreach ( (array) ( $payload['claims_to_verify'] ?? array() ) as $c ) {
			$oi = isset( $c['op_index'] ) ? (int) $c['op_index'] : null;
			if ( null === $oi ) {
				$claims[] = $c;
			} elseif ( isset( $map[ $oi ] ) ) {
				$c['op_index'] = $map[ $oi ];
				$claims[]      = $c;
			}
		}
		$payload['ops']              = $keep;
		$payload['claims_to_verify'] = $claims;
		$payload['dropped_ops']      = $drop;
		return $payload;
	}

	/**
	 * Current text an op replaces.
	 *
	 * @param \WP_Post $p      Post.
	 * @param array    $leaves Block index.
	 * @param array    $op     Op.
	 * @return string
	 */
	private static function old_text( \WP_Post $p, array $leaves, array $op ): string {
		$key = OpSchema::key( $op );
		if ( 'update_meta:excerpt' === $key || 'update_excerpt' === $key ) {
			return (string) $p->post_excerpt;
		}
		if ( 'update_title' === $key || 'update_meta:title' === $key ) {
			return (string) $p->post_title;
		}
		$path = (string) ( $op['path'] ?? '' );
		foreach ( $leaves as $leaf ) {
			if ( '' !== $path && (string) ( $leaf['path'] ?? '' ) === $path ) {
				return (string) ( $leaf['text'] ?? '' );
			}
		}
		return '';
	}

	/**
	 * Product facts (SUG-174): the number/unit tokens of the old and new text differ, and the new
	 * ones are not supplied by a needs_input value. Text is cleaned with Number_Guard::plain().
	 * Number_Guard::unknown() is not used: it treats small numbers (0..10) as covered.
	 *
	 * @param string   $old_text Old text.
	 * @param string   $new_text New text.
	 * @param string[] $inputs   Input values.
	 * @return bool True = the op must be dropped.
	 */
	public static function changes_product_fact( string $old_text, string $new_text, array $inputs = array() ): bool {
		if ( '' === trim( Number_Guard::plain( $old_text ) ) ) {
			return false; // Nothing to change (an insert on a product adds text only).
		}
		$was = self::facts( $old_text );
		$now = self::facts( $new_text );
		$inp = self::facts( implode( ' ', array_map( 'strval', $inputs ) ) );
		$add = array_diff( $now, $was );
		if ( array() !== array_diff( $add, $inp ) ) {
			return true; // A new number/unit no input supplied.
		}
		return array() !== array_diff( $was, $now ) && array() === $add; // Removed, not replaced by an input.
	}

	/**
	 * Number tokens with their unit, e.g. `2|kg`, `30|cm`, `40|%`.
	 *
	 * @param string $text Text.
	 * @return string[]
	 */
	private static function facts( string $text ): array {
		$units = 'mg|g|kg|lb|lbs|oz|mm|cm|m|km|in|inch|inches|ft|ml|l|w|kw|v|mah|gb|tb|mb|hz|ghz|%|percent|pcs|pack|x';
		if ( ! preg_match_all( '/(\d+(?:[.,]\d+)*)\s?(' . $units . ')?(?![a-z])/iu', Number_Guard::plain( $text ), $m, PREG_SET_ORDER ) ) {
			return array();
		}
		$out = array();
		foreach ( $m as $hit ) {
			$out[] = str_replace( ',', '.', $hit[1] ) . '|' . strtolower( $hit[2] ?? '' );
		}
		return array_values( array_unique( $out ) );
	}
}
