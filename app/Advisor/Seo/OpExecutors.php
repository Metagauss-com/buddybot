<?php
/**
 * Title, SEO and alt executors for bbai_op_executors (SRS 07 SUG-052 steps 4, 10-12, SUG-054,
 * SUG-113; WP-16b).
 *
 * @package BuddyBot\Advisor
 */

namespace BuddyBot\Advisor\Seo;

use BuddyBot\Advisor\Images\AltTextOp;
use BuddyBot\Advisor\Ops\OpSchema;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Registers executors (callable( int $post_id, array $op ): bool) for:
 * - `update_meta:seo_title|meta_description|focus_keyphrase` and the SRS names
 *   `update_seo_title|update_meta_description|update_focus_keyphrase`, only when the active
 *   adapter supports the field (NullAdapter: none, so those ops stay `unsupported` copy items);
 * - `update_title` and `update_meta:title` (core post_title: ApplyService writes it in its one
 *   wp_update_post, the callable only confirms);
 * - `update_image_alt` (AltTextOp).
 * Called only from ApplyService (apply and rollback), UndoService and NewPostCreator.
 */
final class OpExecutors {

	public const ALIASES = array(
		'update_seo_title'        => 'seo_title',
		'update_meta_description' => 'meta_description',
		'update_focus_keyphrase'  => 'focus_keyphrase',
	);

	/**
	 * Filter callback for bbai_op_executors.
	 *
	 * @param mixed $ex Executors.
	 * @return array
	 */
	public static function register( $ex ): array {
		$ex      = is_array( $ex ) ? $ex : array();
		$adapter = SeoRegistry::active();
		foreach ( SeoRegistry::FIELDS as $f ) {
			if ( ! $adapter->supports( $f ) ) {
				continue;
			}
			$write                     = static function ( int $post_id, array $op ) use ( $f ): bool {
				$value = MetaAdapter::clean( self::value( $op ) );
				return '' !== $value && SeoRegistry::active()->set( $post_id, $f, $value );
			};
			$ex[ 'update_meta:' . $f ] = $ex[ 'update_meta:' . $f ] ?? $write;
			$alias                     = array_search( $f, self::ALIASES, true );
			if ( is_string( $alias ) ) {
				$ex[ $alias ] = $ex[ $alias ] ?? $write;
			}
		}
		$title                   = static function ( int $post_id, array $op ): bool {
			return '' !== self::title_value( $op ) && $post_id > 0;
		};
		$ex['update_title']      = $ex['update_title'] ?? $title;
		$ex['update_meta:title'] = $ex['update_meta:title'] ?? $title;
		$ex['update_image_alt']  = $ex['update_image_alt'] ?? static function ( int $post_id, array $op ): bool {
			unset( $post_id );
			$v = AltTextOp::value( self::value( $op ) );
			return null !== $v && AltTextOp::set( AltTextOp::attachment( $op ), $v );
		};
		return $ex;
	}

	/**
	 * What an op writes: title | seo:<field> | alt | '' (a content or excerpt op).
	 *
	 * @param array $op Op.
	 * @return string
	 */
	public static function target( array $op ): string {
		$key = OpSchema::key( $op );
		if ( 'update_title' === $key || 'update_meta:title' === $key ) {
			return 'title';
		}
		if ( 'update_image_alt' === $key ) {
			return 'alt';
		}
		if ( isset( self::ALIASES[ $key ] ) ) {
			return 'seo:' . self::ALIASES[ $key ];
		}
		$f = 0 === strpos( $key, 'update_meta:' ) ? substr( $key, 12 ) : '';
		return in_array( $f, SeoRegistry::FIELDS, true ) ? 'seo:' . $f : '';
	}

	/**
	 * Whether an op is one of ours (not handled by OpExecutor).
	 *
	 * @param array $op Op.
	 * @return bool
	 */
	public static function is_extra( array $op ): bool {
		return '' !== self::target( $op );
	}

	/**
	 * Whether an unsupported op is an SEO copy item that apply ignores (SUG-113 e).
	 *
	 * @param array $op Op.
	 * @return bool
	 */
	public static function is_seo( array $op ): bool {
		return 0 === strpos( self::target( $op ), 'seo:' );
	}

	/**
	 * Op value.
	 *
	 * @param array $op Op.
	 * @return string
	 */
	public static function value( array $op ): string {
		return is_scalar( $op['new_value'] ?? null ) ? (string) $op['new_value'] : '';
	}

	/**
	 * Clean title value.
	 *
	 * @param array $op Op.
	 * @return string
	 */
	public static function title_value( array $op ): string {
		return sanitize_text_field( wp_strip_all_tags( self::value( $op ) ) );
	}

	/**
	 * Old values of what the extra ops will write: {seo: {adapter, fields}, attachment_alts}.
	 *
	 * @param int   $post_id Post.
	 * @param array $ops     Extra ops.
	 * @return array
	 */
	public static function snapshot( int $post_id, array $ops ): array {
		$adapter = SeoRegistry::active();
		$fields  = array();
		$alts    = array();
		foreach ( $ops as $op ) {
			$t = self::target( $op );
			if ( 0 === strpos( $t, 'seo:' ) ) {
				$f            = substr( $t, 4 );
				$fields[ $f ] = $adapter->get( $post_id, $f );
			} elseif ( 'alt' === $t ) {
				$att          = AltTextOp::attachment( $op );
				$alts[ $att ] = AltTextOp::get( $att );
			}
		}
		$out = array();
		if ( array() !== $fields ) {
			$out['seo'] = array(
				'adapter' => $adapter->id(),
				'fields'  => $fields,
			);
		}
		if ( array() !== $alts ) {
			$out['attachment_alts'] = $alts;
		}
		return $out;
	}

	/**
	 * Restores SEO fields and alts of a snapshot. A different active adapter skips the SEO part
	 * with warning seo_adapter_changed.
	 *
	 * @param array $snap    Snapshot.
	 * @param int   $post_id Post.
	 * @return array{ok:bool,warnings:string[]}
	 */
	public static function restore( array $snap, int $post_id ): array {
		$ok   = true;
		$warn = array();
		$seo  = is_array( $snap['seo'] ?? null ) ? $snap['seo'] : array();
		if ( array() !== (array) ( $seo['fields'] ?? array() ) ) {
			$adapter = SeoRegistry::active();
			if ( $adapter->id() !== (string) ( $seo['adapter'] ?? '' ) ) {
				$warn[] = 'seo_adapter_changed';
			} else {
				foreach ( (array) $seo['fields'] as $f => $old ) {
					if ( $adapter->get( $post_id, (string) $f ) !== (string) $old && ! $adapter->set( $post_id, (string) $f, (string) $old ) ) {
						$ok = false;
					}
				}
			}
		}
		foreach ( (array) ( $snap['attachment_alts'] ?? array() ) as $att => $old ) {
			if ( AltTextOp::get( (int) $att ) !== (string) $old && ! AltTextOp::set( (int) $att, (string) $old ) ) {
				$ok = false;
			}
		}
		return array(
			'ok'       => $ok,
			'warnings' => $warn,
		);
	}

	/**
	 * Writes the SEO fields of a new draft (16a seo_pending). Unsupported fields stay pending.
	 *
	 * @param int   $post_id Post.
	 * @param array $post    payload.post.
	 * @param array $pending Field names.
	 * @return array{pending:string[],failed:string[]}
	 */
	public static function new_post( int $post_id, array $post, array $pending ): array {
		$adapter = SeoRegistry::active();
		$left    = array();
		$failed  = array();
		foreach ( $pending as $f ) {
			$f = (string) $f;
			if ( ! $adapter->supports( $f ) ) {
				$left[] = $f;
				continue;
			}
			$value = MetaAdapter::clean( is_scalar( $post[ $f ] ?? null ) ? (string) $post[ $f ] : '' );
			if ( '' === $value || ! $adapter->set( $post_id, $f, $value ) ) {
				$left[]   = $f;
				$failed[] = $f;
			}
		}
		return array(
			'pending' => $left,
			'failed'  => $failed,
		);
	}
}
