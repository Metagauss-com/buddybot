<?php
/**
 * In-memory apply of block ops for checks (SRS 06b 4.1, PIP-211, PIP-213; the real apply is WP-15).
 *
 * @package BuddyBot\Advisor
 */

namespace BuddyBot\Advisor\Pipeline;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Ops (normalised by Edit_Validator): {op, path, hash, new_html, meta_field, new_value}. Block posts:
 * the leaf at `path` (Block_Index addressing, nested paths included) is located in parse_blocks()
 * output, its hash re-checked, and replaced/deleted/followed by converted blocks; only the touched
 * parent's innerContent changes, so every other block serialises byte-identically. Containers are
 * never replaced. Classic posts: only the touched pseudo-paragraph substring changes (no block
 * conversion). Nothing is saved: the result is a copy.
 */
final class Op_Applier_Preview {

	/**
	 * Applies ops to a copy of the post.
	 *
	 * @param array    $index Block_Index::build() leaves.
	 * @param array    $ops   Normalised ops.
	 * @param \WP_Post $post  Post.
	 * @return array|\WP_Error {content, changed_paths, before_after: [{path, before, after}], meta}
	 */
	public static function apply( array $index, array $ops, \WP_Post $post ) {
		$leaves = array();
		foreach ( $index as $leaf ) {
			$leaves[ (string) $leaf['path'] ] = $leaf;
		}
		$content = (string) $post->post_content;
		$classic = ! has_blocks( $content );
		$meta    = array();
		$changed = array();
		$ba      = array();
		$body    = array();
		foreach ( $ops as $op ) {
			if ( 'update_meta' === ( $op['op'] ?? '' ) ) {
				$meta[ (string) $op['meta_field'] ] = (string) $op['new_value'];
				continue;
			}
			$body[] = $op;
		}
		// Apply from the last path to the first so earlier positions stay valid.
		usort(
			$body,
			static function ( $a, $b ) {
				return self::cmp_path( (string) $b['path'], (string) $a['path'] );
			}
		);
		$blocks = $classic ? array() : parse_blocks( $content );
		foreach ( $body as $op ) {
			$path = (string) ( $op['path'] ?? '' );
			$kind = (string) ( $op['op'] ?? '' );
			if ( '' !== $path && ! isset( $leaves[ $path ] ) ) {
				return new \WP_Error( 'bbai_target_hash_unknown', 'unknown path', array( 'path' => $path ) );
			}
			$leaf = '' === $path ? null : $leaves[ $path ];
			if ( null !== $leaf && ! hash_equals( (string) $leaf['hash'], (string) ( $op['hash'] ?? '' ) ) ) {
				return new \WP_Error( 'bbai_target_hash_unknown', 'hash mismatch', array( 'path' => $path ) );
			}
			if ( in_array( $kind, array( 'replace_block', 'delete_block' ), true ) && ( null === $leaf || empty( $leaf['editable'] ) ) ) {
				return new \WP_Error( 'bbai_target_hash_unknown', 'not editable', array( 'path' => $path ) );
			}
			$conv = null;
			if ( 'delete_block' !== $kind ) {
				$conv = Html_To_Blocks::convert( (string) $op['new_html'], null === $leaf || 'replace_block' !== $kind ? null : self::leaf_attrs( $blocks, $path ) );
				if ( $conv instanceof \WP_Error ) {
					return $conv;
				}
			}
			$res = $classic ? self::classic( $content, $path, $kind, $conv, $leaf ) : self::blocks( $blocks, $path, $kind, $conv );
			if ( $res instanceof \WP_Error ) {
				return $res;
			}
			if ( $classic ) {
				$content = $res;
			} else {
				$blocks = $res;
			}
			$changed[] = '' === $path ? '-1' : $path;
			$ba[]      = array(
				'path'   => '' === $path ? '-1' : $path,
				'op'     => $kind,
				'before' => 'insert_after' === $kind || null === $leaf ? '' : (string) $leaf['text'],
				'after'  => null === $conv ? '' : Block_Index::plain( (string) $conv['clean'] ),
			);
		}
		if ( ! $classic ) {
			$content = serialize_blocks( $blocks );
		}
		return array(
			'content'       => $content,
			'changed_paths' => array_reverse( $changed ),
			'before_after'  => array_reverse( $ba ),
			'meta'          => $meta,
		);
	}

	/**
	 * Path order (numeric per segment).
	 *
	 * @param string $a Path.
	 * @param string $b Path.
	 * @return int
	 */
	public static function cmp_path( string $a, string $b ): int {
		$x = '' === $a ? array( -1 ) : array_map( 'intval', explode( '.', $a ) );
		$y = '' === $b ? array( -1 ) : array_map( 'intval', explode( '.', $b ) );
		$n = max( count( $x ), count( $y ) );
		for ( $i = 0; $i < $n; $i++ ) {
			$c = ( $x[ $i ] ?? -2 ) <=> ( $y[ $i ] ?? -2 );
			if ( 0 !== $c ) {
				return $c;
			}
		}
		return 0;
	}

	/**
	 * {name, attrs} of the block at a path (for attribute inheritance).
	 *
	 * @param array  $blocks Parsed blocks.
	 * @param string $path   Path.
	 * @return array|null
	 */
	private static function leaf_attrs( array $blocks, string $path ): ?array {
		$segs  = array_map( 'intval', explode( '.', $path ) );
		$items = $blocks;
		$b     = null;
		foreach ( $segs as $depth => $seg ) {
			$pos = self::position( $items, $seg, 0 === $depth );
			if ( null === $pos ) {
				return null;
			}
			$b     = $items[ $pos ];
			$items = (array) ( $b['innerBlocks'] ?? array() );
		}
		return null === $b ? null : array(
			'name'  => (string) $b['blockName'],
			'attrs' => (array) ( $b['attrs'] ?? array() ),
		);
	}

	/**
	 * Array position of the n-th counted block (Block_Index counts named blocks and non-empty freeform).
	 *
	 * @param array $items Blocks.
	 * @param int   $n    Index.
	 * @param bool  $top  Top level.
	 * @return int|null
	 */
	private static function position( array $items, int $n, bool $top ): ?int {
		$i = 0;
		foreach ( $items as $pos => $b ) {
			if ( null === $b['blockName'] && '' === trim( (string) ( $b['innerHTML'] ?? '' ) ) ) {
				continue;
			}
			if ( $i === $n ) {
				return null === $b['blockName'] && ! $top ? null : $pos;
			}
			++$i;
		}
		return null;
	}

	/**
	 * One op on parsed blocks.
	 *
	 * @param array      $blocks Blocks.
	 * @param string     $path   Path ('' = start).
	 * @param string     $kind   Op.
	 * @param array|null $conv    Converted HTML.
	 * @return array|\WP_Error
	 */
	private static function blocks( array $blocks, string $path, string $kind, ?array $conv ) {
		$add = null === $conv ? array() : $conv['blocks'];
		if ( '' === $path ) {
			return array_merge( self::spaced( $add ), $blocks );
		}
		$segs = array_map( 'intval', explode( '.', $path ) );
		$res  = self::edit_list( $blocks, $segs, $kind, $add, true );
		if ( null === $res ) {
			return new \WP_Error( 'bbai_target_hash_unknown', 'path not found', array( 'path' => $path ) );
		}
		return $res;
	}

	/**
	 * Recursive edit of a block list (top level: blank-line freeform separators; nested: innerContent nulls).
	 *
	 * @param array  $items Blocks.
	 * @param int[]  $segs Path segments.
	 * @param string $kind Op.
	 * @param array  $add  New blocks.
	 * @param bool   $top  Top level.
	 * @return array|null
	 */
	private static function edit_list( array $items, array $segs, string $kind, array $add, bool $top ): ?array {
		$seg = array_shift( $segs );
		$pos = self::position( $items, (int) $seg, $top );
		if ( null === $pos ) {
			return null;
		}
		if ( array() !== $segs ) {
			$inner = self::edit_list( (array) $items[ $pos ]['innerBlocks'], $segs, $kind, $add, false );
			if ( null === $inner ) {
				return null;
			}
			$items[ $pos ] = self::with_inner( $items[ $pos ], $inner );
			return $items;
		}
		$target = $items[ $pos ];
		if ( 'replace_block' === $kind && in_array( (string) $target['blockName'], Block_Index::CONTAINERS, true ) ) {
			return null;
		}
		if ( 'replace_block' === $kind ) {
			array_splice( $items, $pos, 1, $add );
			if ( $top && count( $add ) > 1 ) {
				$items = self::respace( $items );
			}
		} elseif ( 'delete_block' === $kind ) {
			array_splice( $items, $pos, 1 );
		} else {
			array_splice( $items, $pos + 1, 0, $top ? array_merge( array( self::gap() ), $add ) : $add );
			if ( $top && count( $add ) > 1 ) {
				$items = self::respace( $items );
			}
		}
		return $items;
	}

	/**
	 * Rebuilds a container's innerContent for a new innerBlocks list (one null per inner block).
	 *
	 * @param array $b     Container.
	 * @param array $inner New inner blocks.
	 * @return array
	 */
	private static function with_inner( array $b, array $inner ): array {
		$old   = (array) ( $b['innerContent'] ?? array() );
		$nulls = 0;
		foreach ( $old as $piece ) {
			if ( null === $piece ) {
				++$nulls;
			}
		}
		$delta   = count( $inner ) - $nulls;
		$content = array();
		$seen    = 0;
		foreach ( $old as $piece ) {
			if ( null !== $piece ) {
				$content[] = $piece;
				continue;
			}
			$content[] = null;
			++$seen;
			if ( $seen === $nulls && $delta > 0 ) {
				for ( $i = 0; $i < $delta; $i++ ) {
					$content[] = null;
				}
			}
		}
		if ( $delta < 0 ) {
			$drop = -$delta;
			for ( $i = count( $content ) - 1; $i >= 0 && $drop > 0; $i-- ) {
				if ( null === $content[ $i ] ) {
					array_splice( $content, $i, 1 );
					--$drop;
				}
			}
		}
		$b['innerBlocks']  = $inner;
		$b['innerContent'] = $content;
		return $b;
	}

	/**
	 * New top-level blocks separated by blank-line freeform blocks.
	 *
	 * @param array $add Blocks.
	 * @return array
	 */
	private static function spaced( array $add ): array {
		$out = array();
		foreach ( $add as $b ) {
			$out[] = $b;
			$out[] = self::gap();
		}
		return $out;
	}

	/**
	 * Ensures a blank-line freeform block between adjacent named top-level blocks.
	 *
	 * @param array $items Blocks.
	 * @return array
	 */
	private static function respace( array $items ): array {
		$out  = array();
		$prev = null;
		foreach ( $items as $b ) {
			if ( null !== $prev && null !== $prev['blockName'] && null !== $b['blockName'] ) {
				$out[] = self::gap();
			}
			$out[] = $b;
			$prev  = $b;
		}
		return $out;
	}

	/**
	 * Blank-line freeform block.
	 *
	 * @return array
	 */
	private static function gap(): array {
		return array(
			'blockName'    => null,
			'attrs'        => array(),
			'innerBlocks'  => array(),
			'innerHTML'    => "\n\n",
			'innerContent' => array( "\n\n" ),
		);
	}

	/**
	 * One op on classic content: only the touched pseudo-paragraph substring changes (PIP-213).
	 *
	 * @param string     $content Content.
	 * @param string     $path    Path ('' = start).
	 * @param string     $kind    Op.
	 * @param array|null $conv     Converted HTML (its clean HTML is used, never block markup).
	 * @param array|null $leaf    Leaf.
	 * @return string|\WP_Error
	 */
	private static function classic( string $content, string $path, string $kind, ?array $conv, ?array $leaf ) {
		$html = null === $conv ? '' : (string) $conv['clean'];
		if ( '' === $path ) {
			return $html . "\n\n" . $content;
		}
		$chunks = self::classic_chunks( $content );
		if ( ! isset( $chunks[ $path ] ) || null === $leaf || substr( sha1( $chunks[ $path ]['text'] ), 0, 12 ) !== (string) $leaf['hash'] ) {
			return new \WP_Error( 'bbai_target_hash_unknown', 'classic chunk not found', array( 'path' => $path ) );
		}
		$c   = $chunks[ $path ];
		$len = strlen( $c['text'] );
		if ( 'replace_block' === $kind ) {
			return substr( $content, 0, $c['offset'] ) . $html . substr( $content, $c['offset'] + $len );
		}
		if ( 'delete_block' === $kind ) {
			$after = substr( $content, $c['offset'] + $len );
			return rtrim( substr( $content, 0, $c['offset'] ) ) . ( '' === trim( $after ) ? '' : "\n\n" . ltrim( $after ) );
		}
		return substr( $content, 0, $c['offset'] + $len ) . "\n\n" . $html . substr( $content, $c['offset'] + $len );
	}

	/**
	 * Classic pseudo-paragraphs with byte offsets, keyed by Block_Index path.
	 *
	 * @param string $content Content.
	 * @return array<string,array{text:string,offset:int}>
	 */
	public static function classic_chunks( string $content ): array {
		$out   = array();
		$i     = 0;
		$parts = preg_split( '/(<!--more(?:\s[^>]*)?-->|<!--nextpage-->)/', $content, -1, PREG_SPLIT_DELIM_CAPTURE | PREG_SPLIT_OFFSET_CAPTURE );
		foreach ( (array) $parts as $part ) {
			list( $text, $off ) = $part;
			if ( 1 === preg_match( '/^<!--(more|nextpage)/', $text ) ) {
				++$i;
				continue;
			}
			$sub = preg_split( '/(?:\r?\n)\s*(?:\r?\n)/', $text, -1, PREG_SPLIT_OFFSET_CAPTURE );
			foreach ( (array) $sub as $s ) {
				list( $chunk, $o ) = $s;
				if ( '' === trim( (string) $chunk ) ) {
					continue;
				}
				$out[ (string) $i ] = array(
					'text'   => (string) $chunk,
					'offset' => (int) $off + (int) $o,
				);
				++$i;
			}
		}
		return $out;
	}
}
