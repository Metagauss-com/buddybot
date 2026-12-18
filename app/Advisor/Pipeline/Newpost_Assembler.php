<?php
/**
 * New-post assembly from an outline and its sections (SRS 06b 3.2, PIP-141; WP-14).
 *
 * @package BuddyBot\Advisor
 */

namespace BuddyBot\Advisor\Pipeline;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Heading blocks from the outline + converted section blocks, links resolved to permalinks,
 * [[INPUT:id]] tokens kept visible, excerpt = meta description, image brief as a note. Nothing is
 * inserted into wp_posts: the result is the proposed payload of the suggestion.
 */
final class Newpost_Assembler {

	/**
	 * Assembles.
	 *
	 * @param array                    $outline  Accepted outline.
	 * @param array[]                  $sections Section results in order {id, markup, clean, needs_user_input, claims_to_verify}.
	 * @param Link_Target_Builder|null $links    Loaded link map.
	 * @return array
	 */
	public static function assemble( array $outline, array $sections, ?Link_Target_Builder $links = null ): array {
		$by    = array_column( $sections, null, 'id' );
		$parts = array();
		$text  = '';
		$used  = array();
		$needs = array_values( (array) ( $outline['needs_user_input'] ?? array() ) );
		$seen  = array_flip( array_column( $needs, 'id' ) );
		foreach ( (array) ( $outline['sections'] ?? array() ) as $s ) {
			$sid     = (string) $s['id'];
			$level   = 'h3' === (string) ( $s['level'] ?? 'h2' ) ? 3 : 2;
			$head    = esc_html( (string) $s['heading'] );
			$attrs   = 3 === $level ? ' {"level":3}' : '';
			$parts[] = '<!-- wp:heading' . $attrs . " -->\n<h" . $level . ' class="wp-block-heading">' . $head . '</h' . $level . ">\n<!-- /wp:heading -->";
			$text   .= ' ' . (string) $s['heading'];
			$sec     = $by[ $sid ] ?? array();
			$markup  = (string) ( $sec['markup'] ?? '' );
			if ( null !== $links && '' !== $markup ) {
				$markup = $links->resolve_html( $markup )['html'];
				if ( preg_match_all( '/data-link="(L\d{1,2})"/', (string) ( $sec['markup'] ?? '' ), $m ) ) {
					foreach ( $m[1] as $lid ) {
						$used[ $lid ] = $links->post_id( $lid );
					}
				}
			}
			if ( '' !== $markup ) {
				$parts[] = $markup;
			}
			$text .= ' ' . (string) ( $sec['clean'] ?? '' );
			foreach ( (array) ( $sec['needs_user_input'] ?? array() ) as $n ) {
				if ( ! isset( $seen[ (string) ( $n['id'] ?? '' ) ] ) ) {
					$seen[ (string) $n['id'] ] = true;
					$needs[]                   = $n + array( 'section_id' => $sid );
				}
			}
		}
		$meta = (string) ( $outline['meta_description'] ?? '' );
		return array(
			'blocks_html'      => implode( "\n\n", $parts ),
			'title'            => (string) ( $outline['title'] ?? '' ),
			'seo_title'        => (string) ( $outline['seo_title'] ?? '' ),
			'meta_description' => $meta,
			'slug'             => self::slug( (string) ( $outline['slug'] ?? '' ), (string) ( $outline['title'] ?? '' ) ),
			'excerpt'          => $meta,
			'status'           => 'draft',
			'needs_input'      => $needs,
			'link_ids'         => $used,
			'image_note'       => (array) ( $outline['image_brief'] ?? array() ),
			'text'             => trim( $text ),
			'words'            => count( Text_Extractor::words( $text ) ),
		);
	}

	/**
	 * Slug that passes sanitize_title and does not collide (appends -2.. instead of failing).
	 *
	 * @param string $slug  Proposed slug.
	 * @param string $title Title fallback.
	 * @return string
	 */
	public static function slug( string $slug, string $title ): string {
		$base = sanitize_title( '' !== $slug ? $slug : $title );
		$out  = $base;
		$i    = 2;
		while ( $i < 50 && null !== get_page_by_path( $out, OBJECT, array( 'post', 'page' ) ) ) {
			$out = $base . '-' . $i;
			++$i;
		}
		return $out;
	}
}
