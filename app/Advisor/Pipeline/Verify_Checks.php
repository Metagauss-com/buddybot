<?php
/**
 * Programmatic verify checks, no tokens (SRS 06b 4.1, PIP-150, PIP-163, PIP-216, PIP-218 c, PIP-220; WP-14).
 *
 * @package BuddyBot\Advisor
 */

namespace BuddyBot\Advisor\Pipeline;

use BuddyBot\Advisor\Storage\Options;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * The run() method returns {id, status: pass|warn|fail, detail}. Edits are checked on the
 * Op_Applier_Preview output (an in-memory copy, never saved).
 *
 * Payload: kind (edit|new_post), content (full block markup after the change), changed (new
 * text only, plain), changed_html, title, seo_title, meta_description, link_ids (post ids),
 * inputs (declared input ids), claims (texts), reasoning (strings), headings (new post),
 * archetype. Context: post_id, primary_query, lang, sources (texts), compare (post_id => text),
 * target_words, recent (recent new-post payload facts), avoid (voice avoid_phrases).
 */
final class Verify_Checks {

	public const SHINGLE        = 8;
	public const DUP_FAIL       = 0.30;
	public const DUP_WARN       = 0.15;
	public const DENSITY_WARN   = 2.0;
	public const DENSITY_FAIL   = 3.0;
	public const LINKS_PER_100  = 3;
	public const BANNED_FAIL    = 3;
	public const STRUCT_SIMILAR = 0.5;
	public const ENGLISH_ONLY   = 'Some checks are only available in English';

	/**
	 * Runs every check.
	 *
	 * @param array $p   Payload.
	 * @param array $ctx Context.
	 * @return array[]
	 */
	public static function run( array $p, array $ctx ): array {
		$new   = 'new_post' === (string) ( $p['kind'] ?? '' );
		$en    = 'en' === Language::primary( (string) ( $ctx['lang'] ?? 'en' ) );
		$text  = (string) ( $p['changed'] ?? '' );
		$words = Text_Extractor::words( $text );
		$out   = array(
			self::markup( (string) ( $p['content'] ?? '' ) ),
			self::safe( (string) ( $p['changed_html'] ?? '' ) ),
			self::links( $p, $ctx, count( $words ) ),
			self::headings( (string) ( $p['content'] ?? '' ) ),
			self::length( $p, $ctx, $new ),
			self::meta( $p, $ctx ),
			self::stuffing( $p, $ctx, $text ),
			self::banned( $text, $ctx, $en ),
			self::duplicate( $text, (array) ( $ctx['compare'] ?? array() ) ),
			self::numbers( $text, $p, $ctx ),
			self::tokens( $p, $new ),
			self::reasoning( (array) ( $p['reasoning'] ?? array() ) ),
		);
		if ( $new ) {
			$out[] = self::structure( $p, (array) ( $ctx['recent'] ?? array() ) );
		}
		if ( ! $en ) {
			$out[] = self::row( 'language_scope', 'pass', self::ENGLISH_ONLY );
		}
		return $out;
	}

	/**
	 * Any fail.
	 *
	 * @param array[] $checks Checks.
	 * @return bool
	 */
	public static function failed( array $checks ): bool {
		return in_array( 'fail', array_column( $checks, 'status' ), true );
	}

	/**
	 * Row.
	 *
	 * @param string $id     Id.
	 * @param string $status Status.
	 * @param string $detail Detail.
	 * @return array
	 */
	public static function row( string $id, string $status, string $detail = '' ): array {
		return array(
			'id'     => $id,
			'status' => $status,
			'detail' => mb_substr( $detail, 0, 300 ),
		);
	}

	/**
	 * Markup round trip.
	 *
	 * @param string $content Content.
	 * @return array
	 */
	public static function markup( string $content ): array {
		$blocks = parse_blocks( $content );
		foreach ( $blocks as $b ) {
			if ( null === $b['blockName'] && '' !== trim( (string) $b['innerHTML'] ) && false !== strpos( $content, '<!-- wp:' ) ) {
				return self::row( 'markup_valid', 'fail', 'freeform block' );
			}
		}
		return self::row( 'markup_valid', serialize_blocks( $blocks ) === $content || '' === $content ? 'pass' : 'warn', '' );
	}

	/**
	 * Safe markup (kses output equals input).
	 *
	 * @param string $html Changed HTML.
	 * @return array
	 */
	public static function safe( string $html ): array {
		$norm = static function ( $s ) {
			return (string) preg_replace( '/\s+/', ' ', trim( (string) $s ) );
		};
		return self::row( 'safe_markup', $norm( wp_kses_post( $html ) ) === $norm( $html ) ? 'pass' : 'fail', '' );
	}

	/**
	 * Links resolve, no self/duplicate, density, external.
	 *
	 * @param array $p     Payload.
	 * @param array $ctx   Context.
	 * @param int   $words Changed words.
	 * @return array
	 */
	public static function links( array $p, array $ctx, int $words ): array {
		$ids  = array_map( 'intval', array_values( (array) ( $p['link_ids'] ?? array() ) ) );
		$self = (int) ( $ctx['post_id'] ?? 0 );
		foreach ( $ids as $id ) {
			if ( $id <= 0 || $id === $self || 'publish' !== get_post_status( $id ) ) {
				return self::row( 'links_resolve', 'fail', 'link target ' . $id );
			}
		}
		if ( count( $ids ) !== count( array_unique( $ids ) ) ) {
			return self::row( 'links_resolve', 'fail', 'duplicate link' );
		}
		$host = (string) wp_parse_url( home_url(), PHP_URL_HOST );
		if ( preg_match_all( '/href="([^"]+)"/i', (string) ( $p['changed_html'] ?? '' ), $m ) ) {
			foreach ( $m[1] as $u ) {
				$h = (string) wp_parse_url( $u, PHP_URL_HOST );
				if ( '' !== $h && $h !== $host ) {
					return self::row( 'links_resolve', 'warn', 'new_external_link' );
				}
			}
		}
		if ( $words > 0 && count( $ids ) > self::LINKS_PER_100 * max( 1, $words / 100 ) ) {
			return self::row( 'links_resolve', 'warn', 'link density' );
		}
		return self::row( 'links_resolve', 'pass' );
	}

	/**
	 * Heading order, empties, duplicates.
	 *
	 * @param string $content Content.
	 * @return array
	 */
	public static function headings( string $content ): array {
		if ( ! preg_match_all( '/<h([2-6])[^>]*>(.*?)<\/h\1>/is', $content, $m, PREG_SET_ORDER ) ) {
			return self::row( 'headings', 'pass' );
		}
		$seen = array();
		$prev = 1;
		$warn = '';
		foreach ( $m as $h ) {
			$t = Generation_Inputs::norm( wp_strip_all_tags( $h[2] ) );
			if ( '' === $t ) {
				return self::row( 'headings', 'fail', 'empty heading' );
			}
			if ( isset( $seen[ $t ] ) ) {
				$warn = 'duplicate heading: ' . $t;
			}
			if ( (int) $h[1] > $prev + 1 ) {
				$warn = 'heading level skipped';
			}
			$seen[ $t ] = true;
			$prev       = (int) $h[1];
		}
		return self::row( 'headings', '' === $warn ? 'pass' : 'warn', $warn );
	}

	/**
	 * Length (new posts: >= 400 words and outline target +/-30 %).
	 *
	 * @param array $p   Payload.
	 * @param array $ctx Context.
	 * @param bool  $is_new New post.
	 * @return array
	 */
	public static function length( array $p, array $ctx, bool $is_new ): array {
		if ( ! $is_new ) {
			return self::row( 'length', 'pass' );
		}
		$n      = count( Text_Extractor::words( (string) ( $p['changed'] ?? '' ) ) );
		$target = (int) ( $ctx['target_words'] ?? 0 );
		$ok     = $n >= 400 && ( $target <= 0 || ( $n >= 0.7 * $target && $n <= 1.3 * $target ) );
		return self::row( 'length', $ok ? 'pass' : 'fail', $n . ' words' );
	}

	/**
	 * Meta ranges, uniqueness, hygiene (PIP-220).
	 *
	 * @param array $p   Payload.
	 * @param array $ctx Context.
	 * @return array
	 */
	public static function meta( array $p, array $ctx ): array {
		$title = (string) ( $p['seo_title'] ?? '' );
		$desc  = (string) ( $p['meta_description'] ?? '' );
		if ( '' !== $title && ( mb_strlen( $title ) < 30 || mb_strlen( $title ) > 65 || self::pixels( $title ) > 600 ) ) {
			return self::row( 'meta', 'fail', 'title length' );
		}
		if ( '' !== $desc && ( mb_strlen( $desc ) < 70 || mb_strlen( $desc ) > 160 || self::pixels( $desc ) > 920 ) ) {
			return self::row( 'meta', 'fail', 'description length' );
		}
		$name = (string) ( $p['title'] ?? '' );
		$own  = (int) ( $ctx['post_id'] ?? 0 );
		if ( '' !== $name ) {
			$same = get_posts(
				array(
					'title'          => $name,
					'post_type'      => Eligibility::post_types(),
					'post_status'    => 'publish',
					'fields'         => 'ids',
					'posts_per_page' => 2,
					'no_found_rows'  => true,
				)
			);
			foreach ( (array) $same as $sid ) {
				if ( $own !== (int) $sid ) {
					return self::row( 'meta', 'fail', 'title used by post ' . (int) $sid );
				}
			}
		}
		$q = Generation_Inputs::norm( (string) ( $ctx['primary_query'] ?? '' ) );
		foreach ( array( $title, $desc ) as $s ) {
			if ( '' !== $q && substr_count( Generation_Inputs::norm( $s ), $q ) > 1 ) {
				return self::row( 'meta', 'warn', 'primary query repeated' );
			}
			if ( preg_match( '/\b[A-Z]{4,}\b/', $s ) || preg_match( '/[\x{1F300}-\x{1FAFF}\x{2600}-\x{27BF}]/u', $s ) ) {
				return self::row( 'meta', 'warn', 'all caps or emoji' );
			}
		}
		return self::row( 'meta', 'pass' );
	}

	/**
	 * Approximate pixel width (A-14-8: average 7 px per character, wide letters 11 px).
	 *
	 * @param string $s Text.
	 * @return int
	 */
	public static function pixels( string $s ): int {
		$wide = preg_match_all( '/[MWmw@%]/u', $s );
		$thin = preg_match_all( '/[ilIjt.,:;\'!|]/u', $s );
		$n    = mb_strlen( $s );
		return (int) ( 11 * $wide + 4 * $thin + 8.5 * max( 0, $n - $wide - $thin ) );
	}

	/**
	 * Keyword stuffing.
	 *
	 * @param array  $p    Payload.
	 * @param array  $ctx  Context.
	 * @param string $text Changed text.
	 * @return array
	 */
	public static function stuffing( array $p, array $ctx, string $text ): array {
		$q     = Generation_Inputs::norm( (string) ( $ctx['primary_query'] ?? '' ) );
		$words = count( Text_Extractor::words( $text ) );
		if ( '' === $q || $words < 50 ) {
			return self::row( 'keyword_stuffing', 'pass' );
		}
		$hits    = substr_count( Generation_Inputs::norm( $text ), $q );
		$density = 100 * $hits * max( 1, count( explode( ' ', $q ) ) ) / $words;
		if ( $density > self::DENSITY_FAIL ) {
			return self::row( 'keyword_stuffing', 'fail', round( $density, 1 ) . '%' );
		}
		$heads = (array) ( $p['headings'] ?? array() );
		$in    = count(
			array_filter(
				$heads,
				static function ( $h ) use ( $q ) {
					return false !== strpos( Generation_Inputs::norm( (string) $h ), $q );
				}
			)
		);
		if ( $density > self::DENSITY_WARN || ( count( $heads ) > 0 && $in / count( $heads ) > 0.4 ) ) {
			return self::row( 'keyword_stuffing', 'warn', round( $density, 1 ) . '%' );
		}
		return self::row( 'keyword_stuffing', 'pass' );
	}

	/**
	 * Phrase list for a language (data file + option add/remove + voice avoid phrases + filter).
	 *
	 * @param string   $lang  Language.
	 * @param string[] $avoid Voice avoid phrases.
	 * @return string[]
	 */
	public static function phrases( string $lang, array $avoid = array() ): array {
		$data = require __DIR__ . '/Data/banned-phrases.php';
		$key  = Language::primary( $lang );
		$list = (array) ( $data[ $key ] ?? array() );
		$opt  = get_option( Options::BANNED_PHRASES, array() );
		$mine = is_array( $opt[ $key ] ?? null ) ? $opt[ $key ] : array();
		$list = array_diff( array_merge( $list, (array) ( $mine['add'] ?? array() ) ), (array) ( $mine['remove'] ?? array() ) );
		$list = array_merge( $list, $avoid );
		$f    = apply_filters( 'bbai_banned_phrases', array( $key => array_values( $list ) ) );
		$out  = is_array( $f[ $key ] ?? null ) ? $f[ $key ] : $list;
		return array_values( array_unique( array_filter( array_map( 'strval', $out ) ) ) );
	}

	/**
	 * Banned phrases.
	 *
	 * @param string $text Changed text.
	 * @param array  $ctx  Context.
	 * @param bool   $en   English.
	 * @return array
	 */
	public static function banned( string $text, array $ctx, bool $en ): array {
		$list = self::phrases( (string) ( $ctx['lang'] ?? 'en' ), (array) ( $ctx['avoid'] ?? array() ) );
		$hits = array();
		foreach ( $list as $ph ) {
			if ( '' !== $ph && false !== mb_stripos( $text, $ph ) ) {
				$hits[] = $ph;
			}
		}
		if ( array() === $hits ) {
			return self::row( 'banned_phrases', 'pass', $en ? '' : self::ENGLISH_ONLY );
		}
		return self::row( 'banned_phrases', count( $hits ) > self::BANNED_FAIL ? 'fail' : 'warn', implode( ', ', $hits ) );
	}

	/**
	 * Duplicate content (8-word shingles).
	 *
	 * @param string $text    Changed text.
	 * @param array  $compare post_id => text.
	 * @return array
	 */
	public static function duplicate( string $text, array $compare ): array {
		$mine  = self::shingles( $text );
		$worst = 0.0;
		$with  = 0;
		foreach ( $compare as $pid => $other ) {
			$j = self::jaccard( $mine, self::shingles( (string) $other ) );
			if ( $j > $worst ) {
				$worst = $j;
				$with  = (int) $pid;
			}
		}
		if ( $worst > self::DUP_FAIL ) {
			return self::row( 'duplicate_content', 'fail', 'post ' . $with );
		}
		return self::row( 'duplicate_content', $worst > self::DUP_WARN ? 'warn' : 'pass', $worst > self::DUP_WARN ? 'post ' . $with : '' );
	}

	/**
	 * Shingles.
	 *
	 * @param string $text Text.
	 * @return string[]
	 */
	public static function shingles( string $text ): array {
		$w   = (array) preg_split( '/[^\p{L}\p{N}]+/u', mb_strtolower( $text ), -1, PREG_SPLIT_NO_EMPTY );
		$out = array();
		for ( $i = 0, $n = count( $w ) - self::SHINGLE; $i <= $n; $i++ ) {
			$out[ implode( ' ', array_slice( $w, $i, self::SHINGLE ) ) ] = true;
		}
		return array_keys( $out );
	}

	/**
	 * Jaccard on shingle sets.
	 *
	 * @param array $a Set.
	 * @param array $b Set.
	 * @return float
	 */
	public static function jaccard( array $a, array $b ): float {
		if ( array() === $a || array() === $b ) {
			return 0.0;
		}
		$i = count( array_intersect( $a, $b ) );
		return $i / ( count( $a ) + count( $b ) - $i );
	}

	/**
	 * Number provenance.
	 *
	 * @param string $text Changed text.
	 * @param array  $p    Payload.
	 * @param array  $ctx  Context.
	 * @return array
	 */
	public static function numbers( string $text, array $p, array $ctx ): array {
		$claims = strtolower( implode( ' ', array_map( 'strval', (array) ( $p['claims'] ?? array() ) ) ) );
		$bad    = array();
		foreach ( Number_Guard::unknown( $text, (array) ( $ctx['sources'] ?? array() ), (string) ( $ctx['lang'] ?? 'en' ) ) as $u ) {
			if ( false === strpos( $claims, strtolower( $u['text'] ) ) ) {
				$bad[] = $u['text'];
			}
		}
		return self::row( 'number_provenance', array() === $bad ? 'pass' : 'warn', implode( ', ', array_slice( $bad, 0, 5 ) ) );
	}

	/**
	 * Input tokens equal declared inputs; new posts need one.
	 *
	 * @param array $p   Payload.
	 * @param bool  $is_new New post.
	 * @return array
	 */
	public static function tokens( array $p, bool $is_new ): array {
		preg_match_all( '/\[\[INPUT:([A-Za-z0-9_-]+)\]\]/', (string) ( $p['content'] ?? '' ), $m );
		$have = array_values( array_unique( $m[1] ) );
		$want = array_values( array_unique( array_map( 'strval', (array) ( $p['inputs'] ?? array() ) ) ) );
		sort( $have );
		sort( $want );
		if ( array() !== array_diff( $have, $want ) ) {
			return self::row( 'tokens', 'fail', 'undeclared input token' );
		}
		if ( $is_new && array() === $want ) {
			return self::row( 'tokens', 'fail', 'no owner input' );
		}
		return self::row( 'tokens', 'pass' );
	}

	/**
	 * No outcome promises in the reasoning (PIP-163).
	 *
	 * @param array $reasoning Reasoning strings.
	 * @return array
	 */
	public static function reasoning( array $reasoning ): array {
		$data = require __DIR__ . '/Data/banned-phrases.php';
		$text = strtolower( implode( ' ', array_filter( $reasoning, 'is_string' ) ) );
		foreach ( (array) $data['reasoning'] as $ph ) {
			if ( false !== strpos( $text, $ph ) ) {
				return self::row( 'reasoning_claims', 'fail', $ph );
			}
		}
		return self::row( 'reasoning_claims', 'pass' );
	}

	/**
	 * Structural similarity vs recent drafts (PIP-218 c).
	 *
	 * @param array   $p      Payload.
	 * @param array[] $recent Recent {archetype, headings}.
	 * @return array
	 */
	public static function structure( array $p, array $recent ): array {
		$mine = Stages\Outline_Stage::tokens( implode( ' ', (array) ( $p['headings'] ?? array() ) ) );
		foreach ( array_slice( $recent, 0, 20 ) as $r ) {
			if ( Stages\Outline_Stage::jaccard( $mine, Stages\Outline_Stage::tokens( implode( ' ', (array) ( $r['headings'] ?? array() ) ) ) ) >= self::STRUCT_SIMILAR ) {
				return self::row( 'structural_similarity', 'fail', 'suggestion ' . (int) ( $r['id'] ?? 0 ) );
			}
		}
		$arch = (string) ( $p['archetype'] ?? '' );
		$last = array_slice( array_column( $recent, 'archetype' ), 0, 2 );
		if ( '' !== $arch && 2 === count( $last ) && array( $arch, $arch ) === $last ) {
			return self::row( 'structural_similarity', 'fail', 'same archetype three times' );
		}
		return self::row( 'structural_similarity', 'pass' );
	}
}
