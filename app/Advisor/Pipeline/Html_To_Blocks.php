<?php
/**
 * Limited HTML from the model to block markup (SRS 06b 2.2, D-011, PIP-112, TST-029).
 *
 * @package BuddyBot\Advisor
 */

namespace BuddyBot\Advisor\Pipeline;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Allow-list p, h2, h3, h4, ul, ol, li, strong, em, br, blockquote, a[data-link], table, thead,
 * tbody, tr, th, td. A model-written `href` is removed silently; any other tag, attribute or HTML
 * comment is a `disallowed_markup` error (security signal). Top-level elements map to core blocks
 * (p -> paragraph, h2..h4 -> heading, ul|ol -> list + list-item, blockquote -> quote, table ->
 * table); loose inline text becomes a paragraph. Markup comes from serialize_blocks() and is
 * round-tripped through parse_blocks(); a freeform or null block in the result is an error.
 * Nothing here renders content.
 */
final class Html_To_Blocks {

	public const TAGS = array( 'p', 'h2', 'h3', 'h4', 'ul', 'ol', 'li', 'strong', 'em', 'br', 'blockquote', 'a', 'table', 'thead', 'tbody', 'tr', 'th', 'td' );

	public const BLOCK_TAGS = array( 'p', 'h2', 'h3', 'h4', 'ul', 'ol', 'blockquote', 'table' );

	public const INHERIT = array( 'align', 'anchor', 'className' );

	/**
	 * Allowed tags for wp_kses (filter bbai_allowed_generated_html may only remove tags, A-14-5).
	 *
	 * @return array<string,array>
	 */
	public static function allowed(): array {
		$base = array();
		foreach ( self::TAGS as $t ) {
			$base[ $t ] = 'a' === $t ? array( 'data-link' => true ) : array();
		}
		$f = apply_filters( 'bbai_allowed_generated_html', $base );
		if ( ! is_array( $f ) ) {
			return $base;
		}
		return array_intersect_key( $base, $f );
	}

	/**
	 * Converts limited HTML.
	 *
	 * @param string     $html    Model HTML.
	 * @param array|null $inherit {name, attrs} of a replaced block (attributes kept when the name matches).
	 * @param string[]   $deny    Extra tags not allowed in this context (e.g. h2 inside a section).
	 * @return array|\WP_Error {blocks: array, markup: string, clean: string, stripped: string[]}
	 */
	public static function convert( string $html, ?array $inherit = null, array $deny = array() ) {
		$allowed = self::allowed();
		foreach ( $deny as $t ) {
			unset( $allowed[ $t ] );
		}
		$scan = self::scan( $html, $allowed );
		if ( array() !== $scan['bad'] ) {
			return new \WP_Error( 'bbai_disallowed_markup', 'disallowed markup', array( 'stripped' => array_values( array_unique( $scan['bad'] ) ) ) );
		}
		$clean = trim( wp_kses( $html, $allowed ) );
		if ( '' === trim( wp_strip_all_tags( $clean ) ) ) {
			return new \WP_Error( 'bbai_disallowed_markup', 'empty markup', array( 'stripped' => array( 'empty' ) ) );
		}
		$tops = self::top_level( $clean );
		if ( null === $tops ) {
			return new \WP_Error( 'bbai_disallowed_markup', 'unbalanced markup', array( 'stripped' => array( 'unbalanced' ) ) );
		}
		$blocks = array();
		foreach ( $tops as $el ) {
			$b = self::block_for( $el );
			if ( null === $b ) {
				return new \WP_Error( 'bbai_disallowed_markup', 'unbalanced markup', array( 'stripped' => array( 'unbalanced' ) ) );
			}
			$blocks[] = $b;
		}
		if ( null !== $inherit && 1 === count( $blocks ) && (string) ( $inherit['name'] ?? '' ) === $blocks[0]['blockName'] ) {
			$blocks[0] = self::inherit( $blocks[0], (array) ( $inherit['attrs'] ?? array() ) );
		}
		$markup = self::markup( $blocks );
		foreach ( parse_blocks( $markup ) as $p ) {
			if ( null === $p['blockName'] && '' !== trim( (string) $p['innerHTML'] ) ) {
				return new \WP_Error( 'bbai_disallowed_markup', 'freeform block', array( 'stripped' => array( 'freeform' ) ) );
			}
		}
		return array(
			'blocks'   => $blocks,
			'markup'   => $markup,
			'clean'    => $clean,
			'stripped' => $scan['silent'],
		);
	}

	/**
	 * Block markup of blocks, joined like the editor does (blank line between top-level blocks).
	 *
	 * @param array $blocks Parsed-shape blocks.
	 * @return string
	 */
	public static function markup( array $blocks ): string {
		$out = array();
		foreach ( $blocks as $b ) {
			$out[] = serialize_block( $b );
		}
		return implode( "\n\n", $out );
	}

	/**
	 * Tags/attributes that wp_kses would remove: bad (error) and silent (href on a).
	 *
	 * @param string $html    HTML.
	 * @param array  $allowed Allowed tags.
	 * @return array{bad:string[],silent:string[]}
	 */
	private static function scan( string $html, array $allowed ): array {
		$bad    = array();
		$silent = array();
		if ( false !== strpos( $html, '<!--' ) ) {
			$bad[] = 'comment';
		}
		if ( 1 === preg_match( '/\[\[KEEP:/', $html ) ) {
			$bad[] = 'keep_token';
		}
		preg_match_all( '/<\s*(\/?)\s*([a-zA-Z][a-zA-Z0-9:-]*)([^>]*)>/', $html, $m, PREG_SET_ORDER );
		foreach ( $m as $tag ) {
			$name = strtolower( $tag[2] );
			if ( ! isset( $allowed[ $name ] ) ) {
				$bad[] = $name;
				continue;
			}
			if ( '/' === $tag[1] ) {
				continue;
			}
			$attr_src = trim( rtrim( trim( $tag[3] ), '/' ) );
			if ( '' === $attr_src ) {
				continue;
			}
			foreach ( wp_kses_hair( $attr_src, wp_allowed_protocols() ) as $attr ) {
				$an = strtolower( (string) $attr['name'] );
				if ( 'a' === $name && 'href' === $an ) {
					$silent[] = 'href';
				} elseif ( ! isset( $allowed[ $name ][ $an ] ) ) {
					$bad[] = $name . '@' . $an;
				} elseif ( 'data-link' === $an && 1 !== preg_match( '/^L\d{1,2}$/', (string) $attr['value'] ) ) {
					$bad[] = 'a@data-link';
				}
			}
			if ( 1 === preg_match( '/\son[a-z]+\s*=/i', ' ' . $attr_src ) ) {
				$bad[] = $name . '@on*';
			}
		}
		if ( 1 === preg_match( '/<\s*[^a-zA-Z\/\s]/', $html ) ) {
			$bad[] = 'malformed';
		}
		return array(
			'bad'    => $bad,
			'silent' => array_values( array_unique( $silent ) ),
		);
	}

	/**
	 * Splits clean HTML into top-level elements: {tag, inner, outer}; loose inline runs get tag ''.
	 *
	 * @param string $html Clean HTML.
	 * @return array[]|null Null when tags are unbalanced.
	 */
	public static function top_level( string $html ): ?array {
		$parts = preg_split( '/(<\/?[a-zA-Z][a-zA-Z0-9]*(?:\s[^>]*)?\/?>)/', $html, -1, PREG_SPLIT_DELIM_CAPTURE | PREG_SPLIT_NO_EMPTY );
		$out   = array();
		$stack = array();
		$cur   = null;
		$loose = '';
		foreach ( (array) $parts as $p ) {
			if ( 1 === preg_match( '/^<(\/?)([a-zA-Z][a-zA-Z0-9]*)/', $p, $t ) ) {
				$name  = strtolower( $t[2] );
				$close = '/' === $t[1];
				if ( 'br' === $name ) {
					if ( null === $cur ) {
						$loose .= $p;
					} else {
						$cur['outer'] .= $p;
					}
					continue;
				}
				if ( ! $close && array() === $stack && in_array( $name, self::BLOCK_TAGS, true ) ) {
					if ( '' !== trim( wp_strip_all_tags( $loose ) ) ) {
						$out[] = array(
							'tag'   => '',
							'inner' => trim( $loose ),
						);
					}
					$loose = '';
					$cur   = array(
						'tag'   => $name,
						'outer' => '',
					);
				}
				if ( $close ) {
					if ( array() === $stack || end( $stack ) !== $name ) {
						return null;
					}
					array_pop( $stack );
				} else {
					$stack[] = $name;
				}
				if ( null === $cur ) {
					$loose .= $p;
					continue;
				}
				$cur['outer'] .= $p;
				if ( array() === $stack ) {
					$cur['inner'] = (string) preg_replace( '/^<[^>]*>|<\/[^>]*>$/', '', $cur['outer'] );
					$out[]        = $cur;
					$cur          = null;
				}
				continue;
			}
			if ( null === $cur ) {
				$loose .= $p;
			} else {
				$cur['outer'] .= $p;
			}
		}
		if ( array() !== $stack || null !== $cur ) {
			return null;
		}
		if ( '' !== trim( wp_strip_all_tags( $loose ) ) ) {
			$out[] = array(
				'tag'   => '',
				'inner' => trim( $loose ),
			);
		}
		return $out;
	}

	/**
	 * Parsed-shape block for one top-level element.
	 *
	 * @param array $el Element.
	 * @return array|null
	 */
	private static function block_for( array $el ): ?array {
		$inner = trim( (string) $el['inner'] );
		switch ( $el['tag'] ) {
			case '':
			case 'p':
				return self::leaf( 'core/paragraph', array(), '<p>' . $inner . '</p>' );
			case 'h2':
			case 'h3':
			case 'h4':
				$level = (int) substr( $el['tag'], 1 );
				return self::leaf( 'core/heading', 2 === $level ? array() : array( 'level' => $level ), '<' . $el['tag'] . ' class="wp-block-heading">' . $inner . '</' . $el['tag'] . '>' );
			case 'ul':
			case 'ol':
				$items = array();
				$lis   = self::top_level_li( $inner );
				if ( null === $lis ) {
					return null;
				}
				foreach ( $lis as $li ) {
					$items[] = self::leaf( 'core/list-item', array(), '<li>' . $li . '</li>' );
				}
				return self::container( 'core/list', 'ol' === $el['tag'] ? array( 'ordered' => true ) : array(), '<' . $el['tag'] . ' class="wp-block-list">', '</' . $el['tag'] . '>', $items );
			case 'blockquote':
				$tops = self::top_level( $inner );
				if ( null === $tops ) {
					return null;
				}
				$kids = array();
				foreach ( $tops as $t ) {
					$k = self::block_for(
						'blockquote' === $t['tag'] || 'table' === $t['tag'] ? array(
							'tag'   => 'p',
							'inner' => wp_strip_all_tags( $t['inner'] ),
						) : $t
					);
					if ( null === $k ) {
						return null;
					}
					$kids[] = $k;
				}
				return self::container( 'core/quote', array(), '<blockquote class="wp-block-quote">', '</blockquote>', $kids );
			case 'table':
				return self::leaf( 'core/table', array(), '<figure class="wp-block-table"><table>' . $inner . '</table></figure>' );
		}
		return null;
	}

	/**
	 * Inner HTML of the top-level li elements of a list body.
	 *
	 * @param string $html List body.
	 * @return string[]|null
	 */
	private static function top_level_li( string $html ): ?array {
		$parts = preg_split( '/(<\/?li\b[^>]*>)/i', $html, -1, PREG_SPLIT_DELIM_CAPTURE );
		$out   = array();
		$depth = 0;
		$buf   = '';
		foreach ( (array) $parts as $p ) {
			if ( 1 === preg_match( '/^<li\b/i', $p ) ) {
				if ( $depth > 0 ) {
					$buf .= $p;
				}
				++$depth;
				continue;
			}
			if ( 1 === preg_match( '/^<\/li/i', $p ) ) {
				--$depth;
				if ( $depth < 0 ) {
					return null;
				}
				if ( 0 === $depth ) {
					$out[] = trim( $buf );
					$buf   = '';
				} else {
					$buf .= $p;
				}
				continue;
			}
			if ( $depth > 0 ) {
				$buf .= $p;
			} elseif ( '' !== trim( $p ) ) {
				$out[] = trim( wp_strip_all_tags( $p ) );
			}
		}
		return 0 === $depth && array() !== $out ? $out : null;
	}

	/**
	 * Leaf block.
	 *
	 * @param string $name  Name.
	 * @param array  $attrs Attributes.
	 * @param string $html  Saved HTML.
	 * @return array
	 */
	private static function leaf( string $name, array $attrs, string $html ): array {
		return array(
			'blockName'    => $name,
			'attrs'        => $attrs,
			'innerBlocks'  => array(),
			'innerHTML'    => $html,
			'innerContent' => array( $html ),
		);
	}

	/**
	 * Container block (list, quote).
	 *
	 * @param string $name  Name.
	 * @param array  $attrs Attributes.
	 * @param string $open  Opening wrapper.
	 * @param string $close Closing wrapper.
	 * @param array  $kids  Inner blocks.
	 * @return array
	 */
	private static function container( string $name, array $attrs, string $open, string $close, array $kids ): array {
		$content = array( $open );
		foreach ( $kids as $i => $k ) {
			unset( $k );
			$content[] = null;
		}
		$content[] = $close;
		return array(
			'blockName'    => $name,
			'attrs'        => $attrs,
			'innerBlocks'  => $kids,
			'innerHTML'    => $open . $close,
			'innerContent' => $content,
		);
	}

	/**
	 * Keeps align/anchor/className of the replaced block (same name only).
	 *
	 * @param array $b     New block.
	 * @param array $attrs Old attributes.
	 * @return array
	 */
	private static function inherit( array $b, array $attrs ): array {
		$keep = array_intersect_key( $attrs, array_flip( self::INHERIT ) );
		$keep = array_filter(
			$keep,
			static function ( $v ) {
				return is_string( $v ) && '' !== $v && 1 === preg_match( '/^[A-Za-z0-9 _-]{1,100}$/', $v );
			}
		);
		if ( array() === $keep ) {
			return $b;
		}
		$classes = array();
		if ( isset( $keep['className'] ) ) {
			$classes[] = $keep['className'];
		}
		if ( isset( $keep['align'] ) ) {
			$classes[] = 'core/paragraph' === $b['blockName'] || 'core/heading' === $b['blockName'] ? 'has-text-align-' . $keep['align'] : 'align' . $keep['align'];
		}
		$html = (string) $b['innerContent'][0];
		if ( array() !== $classes ) {
			if ( 1 === preg_match( '/^<([a-z0-9]+) class="/', $html ) ) {
				$html = (string) preg_replace( '/^<([a-z0-9]+) class="/', '<$1 class="' . esc_attr( implode( ' ', $classes ) ) . ' ', $html, 1 );
			} else {
				$html = (string) preg_replace( '/^<([a-z0-9]+)/', '<$1 class="' . esc_attr( implode( ' ', $classes ) ) . '"', $html, 1 );
			}
		}
		if ( isset( $keep['anchor'] ) ) {
			$html = (string) preg_replace( '/^<([a-z0-9]+)/', '<$1 id="' . esc_attr( $keep['anchor'] ) . '"', $html, 1 );
		}
		$b['attrs']           = array_merge( $b['attrs'], $keep );
		$b['innerHTML']       = $html;
		$b['innerContent'][0] = $html;
		return $b;
	}
}
