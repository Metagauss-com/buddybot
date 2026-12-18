<?php
/**
 * Leaf index of a post's saved content (SRS 06 PIP-032; 06b PIP-210..213; A-13a-1).
 *
 * @package BuddyBot\Advisor
 */

namespace BuddyBot\Advisor\Pipeline;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Never renders: text comes from the saved innerHTML/innerContent only (strip_shortcodes +
 * wp_strip_all_tags). Layout containers are walked recursively (path `3.1.0`). Each leaf:
 * {path, name, hash, text, editable, level, keep}. Read-only leaves carry a KEEP token
 * `[[KEEP:n block=<name>]]`; dynamic blocks (no saved HTML) contribute `[[block:<name>]]` only.
 * Classic content is split on blank lines; `<!--more-->` / `<!--nextpage-->` become KEEP tokens.
 * Builder posts: every leaf read-only. Cached per request by content hash (WP-14/15 consume it).
 */
final class Block_Index {

	public const CONTAINERS = array( 'core/group', 'core/columns', 'core/column', 'core/cover', 'core/details' );
	public const EDITABLE   = array( 'core/paragraph', 'core/heading', 'core/list', 'core/quote', 'core/table' );
	public const STUB_CHARS = 1500;
	public const TABLE_ROWS = 30;

	/**
	 * Memo: content hash => leaves.
	 *
	 * @var array<string,array>
	 */
	private static array $memo = array();

	/**
	 * Leaves of a post.
	 *
	 * @param \WP_Post $p Post.
	 * @return array[]
	 */
	public static function build( \WP_Post $p ): array {
		$builder = Builder_Detector::detect( $p );
		$content = (string) $p->post_content;
		$key     = sha1( $content ) . ( '' === $builder ? '' : ':b' );
		if ( isset( self::$memo[ $key ] ) ) {
			return self::$memo[ $key ];
		}
		$keep   = 0;
		$leaves = has_blocks( $content ) ? self::walk( parse_blocks( $content ), '', $keep ) : self::classic( $content, '', $keep );
		if ( '' !== $builder ) {
			foreach ( $leaves as $i => $leaf ) {
				$leaves[ $i ]['editable'] = false;
			}
		}
		if ( count( self::$memo ) > 50 ) {
			self::$memo = array();
		}
		self::$memo[ $key ] = $leaves;
		return $leaves;
	}

	/**
	 * Clears the request memo (tests).
	 *
	 * @return void
	 */
	public static function reset(): void {
		self::$memo = array();
	}

	/**
	 * Headings h2/h3 (max 25): [{level, text}].
	 *
	 * @param array $index Leaves.
	 * @return array[]
	 */
	public static function headings( array $index ): array {
		$out = array();
		foreach ( $index as $leaf ) {
			$lvl = (int) ( $leaf['level'] ?? 0 );
			if ( ( 2 === $lvl || 3 === $lvl ) && '' !== $leaf['text'] ) {
				$out[] = array(
					'level' => $lvl,
					'text'  => $leaf['text'],
				);
				if ( count( $out ) >= 25 ) {
					break;
				}
			}
		}
		return $out;
	}

	/**
	 * Walks parsed blocks.
	 *
	 * @param array  $blocks Blocks.
	 * @param string $prefix Path prefix.
	 * @param int    $keep   KEEP counter (by reference).
	 * @return array[]
	 */
	private static function walk( array $blocks, string $prefix, int &$keep ): array {
		$out = array();
		$i   = 0;
		foreach ( $blocks as $b ) {
			$name = (string) ( $b['blockName'] ?? '' );
			$html = self::saved_html( $b );
			if ( '' === $name ) {
				if ( '' === trim( $html ) ) {
					continue;
				}
				$out = array_merge( $out, self::classic( $html, $prefix . $i . '.', $keep ) );
				++$i;
				continue;
			}
			$path = $prefix . $i;
			++$i;
			if ( in_array( $name, self::CONTAINERS, true ) && ! empty( $b['innerBlocks'] ) ) {
				$out = array_merge( $out, self::walk( $b['innerBlocks'], $path . '.', $keep ) );
				continue;
			}
			$text     = self::plain( $html );
			$editable = in_array( $name, self::EDITABLE, true );
			if ( 'core/table' === $name && substr_count( strtolower( $html ), '<tr' ) > self::TABLE_ROWS ) {
				$editable = false;
			}
			$dynamic = '' === trim( $html ) && empty( $b['innerBlocks'] );
			$leaf    = array(
				'path'     => $path,
				'name'     => $name,
				'hash'     => substr( sha1( serialize_block( $b ) ), 0, 12 ),
				'text'     => $dynamic ? '[[block:' . $name . ']]' : ( $editable ? $text : mb_substr( $text, 0, self::STUB_CHARS ) ),
				'editable' => $editable,
				'level'    => 'core/heading' === $name ? (int) ( $b['attrs']['level'] ?? 2 ) : 0,
				'keep'     => '',
			);
			if ( ! $editable ) {
				++$keep;
				$leaf['keep'] = '[[KEEP:' . $keep . ' block=' . $name . ']]';
			}
			$out[] = $leaf;
		}
		return $out;
	}

	/**
	 * Classic content: pseudo-paragraphs split on blank lines; more/nextpage markers are KEEP tokens.
	 *
	 * @param string $content Content.
	 * @param string $prefix  Path prefix.
	 * @param int    $keep    KEEP counter.
	 * @return array[]
	 */
	private static function classic( string $content, string $prefix, int &$keep ): array {
		$content = str_replace( "\r\n", "\n", $content );
		$parts   = preg_split( '/(<!--more(?:\s[^>]*)?-->|<!--nextpage-->)/', $content, -1, PREG_SPLIT_DELIM_CAPTURE );
		$out     = array();
		$i       = 0;
		foreach ( (array) $parts as $part ) {
			if ( 1 === preg_match( '/^<!--(more|nextpage)/', $part, $m ) ) {
				++$keep;
				$out[] = array(
					'path'     => $prefix . ( $i++ ),
					'name'     => 'classic/' . $m[1],
					'hash'     => substr( sha1( $part ), 0, 12 ),
					'text'     => '',
					'editable' => false,
					'level'    => 0,
					'keep'     => '[[KEEP:' . $keep . ' block=classic/' . $m[1] . ']]',
				);
				continue;
			}
			foreach ( (array) preg_split( '/\n\s*\n/', $part ) as $chunk ) {
				if ( '' === trim( (string) $chunk ) ) {
					continue;
				}
				$level    = 1 === preg_match( '/^\s*<h([1-6])\b/i', $chunk, $hm ) ? (int) $hm[1] : 0;
				$editable = 1 !== preg_match( '/\[[a-z][a-z0-9_-]*[\s\]]/i', $chunk );
				$leaf     = array(
					'path'     => $prefix . ( $i++ ),
					'name'     => 'core/freeform',
					'hash'     => substr( sha1( $chunk ), 0, 12 ),
					'text'     => self::plain( $chunk ),
					'editable' => $editable,
					'level'    => $level,
					'keep'     => '',
				);
				if ( ! $editable ) {
					++$keep;
					$leaf['keep'] = '[[KEEP:' . $keep . ' block=core/shortcode]]';
				}
				$out[] = $leaf;
			}
		}
		return $out;
	}

	/**
	 * Saved markup of a block (innerContent with inner blocks in place); never rendered.
	 *
	 * @param array $b Parsed block.
	 * @return string
	 */
	public static function saved_html( array $b ): string {
		$inner = isset( $b['innerBlocks'] ) && is_array( $b['innerBlocks'] ) ? $b['innerBlocks'] : array();
		if ( ! isset( $b['innerContent'] ) || ! is_array( $b['innerContent'] ) ) {
			return (string) ( $b['innerHTML'] ?? '' );
		}
		$html = '';
		$k    = 0;
		foreach ( $b['innerContent'] as $piece ) {
			if ( is_string( $piece ) ) {
				$html .= $piece;
			} elseif ( isset( $inner[ $k ] ) ) {
				$html .= self::saved_html( $inner[ $k ] );
				++$k;
			}
		}
		return $html;
	}

	/**
	 * Plain text of saved HTML: strip_shortcodes + wp_strip_all_tags, entities decoded, spaces folded.
	 *
	 * @param string $html HTML.
	 * @return string
	 */
	public static function plain( string $html ): string {
		$html = (string) preg_replace( '#</(p|li|h[1-6]|tr|td|th|div|blockquote)>#i', '$0 ', $html );
		$text = wp_strip_all_tags( strip_shortcodes( $html ) );
		$text = html_entity_decode( $text, ENT_QUOTES | ENT_HTML5, 'UTF-8' );
		return trim( (string) preg_replace( '/[ \t\x{00A0}]+/u', ' ', (string) preg_replace( '/\s*\n\s*/', "\n", $text ) ) );
	}
}
