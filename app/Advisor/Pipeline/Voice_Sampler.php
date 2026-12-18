<?php
/**
 * Voice sample (SRS 06 PIP-050).
 *
 * @package BuddyBot\Advisor
 */

namespace BuddyBot\Advisor\Pipeline;

use BuddyBot\Advisor\Storage\Options;
use BuddyBot\Advisor\Storage\Repository\DigestRepository;
use BuddyBot\Advisor\Storage\Repository\SnapshotRepository;
use BuddyBot\Advisor\Support\Clock;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Deterministic for fixed data: published posts older than 30 days with >= 400 words in the
 * language; the posts closest to the medians (sum of normalised distances, ties by id), max 3 per
 * primary category, more W90 clicks preferred when data exists, guest posts and (with several
 * authors) authors with < 3 posts skipped; one ~180-word excerpt each from a middle paragraph span.
 */
final class Voice_Sampler {

	public const MIN_WORDS     = 400;
	public const MIN_AGE_DAYS  = 30;
	public const SIZE          = 12;
	public const PER_CATEGORY  = 3;
	public const EXCERPT_WORDS = 180;
	public const EXCERPT_MAX   = 200;
	public const ANCHORS       = 3;
	public const ANCHOR_CHARS  = 280;
	public const SCAN          = 200;
	public const DISTANCE_KEYS = array( 'avg_sentence_words', 'avg_paragraph_words', 'heading_density' );

	/**
	 * Digests.
	 *
	 * @var DigestRepository
	 */
	private DigestRepository $digests;

	/**
	 * Snapshots (clicks), or null.
	 *
	 * @var SnapshotRepository|null
	 */
	private ?SnapshotRepository $snaps;

	/**
	 * Constructor.
	 *
	 * @param DigestRepository        $digests Digests.
	 * @param SnapshotRepository|null $snaps   Snapshots.
	 */
	public function __construct( DigestRepository $digests, ?SnapshotRepository $snaps = null ) {
		$this->digests = $digests;
		$this->snaps   = $snaps;
	}

	/**
	 * Sample size (filter dpwap_ai_voice_sample_size, clamp 6..12).
	 *
	 * @return int
	 */
	public static function size(): int {
		$n = apply_filters( 'dpwap_ai_voice_sample_size', self::SIZE );
		return max( 6, min( self::SIZE, is_numeric( $n ) ? (int) $n : self::SIZE ) );
	}

	/**
	 * Candidate post ids of a language (before ranking).
	 *
	 * @param string $lang Voice language key.
	 * @return array[] {post_id, content_hash}
	 */
	public function candidates( string $lang ): array {
		$key    = Language::key( $lang );
		$cutoff = gmdate( 'Y-m-d H:i:s', Clock::now() - self::MIN_AGE_DAYS * DAY_IN_SECONDS );
		$out    = array();
		foreach ( $this->digests->sample_candidates( $key, $cutoff, self::MIN_WORDS, self::SCAN ) as $row ) {
			$pid = (int) $row['post_id'];
			if ( 'default' !== $key && Language::voice_lang( $pid ) !== $key ) {
				continue;
			}
			if ( ! Eligibility::allowed( $pid ) || '' !== (string) get_post_meta( $pid, Options::POST_META_GUEST, true ) ) {
				continue;
			}
			$out[] = array(
				'post_id'      => $pid,
				'content_hash' => (string) $row['content_hash'],
			);
		}
		return $out;
	}

	/**
	 * Languages with candidate posts (`default` without a language plugin).
	 *
	 * @return string[]
	 */
	public function languages(): array {
		if ( ! Language::plugin_active() ) {
			return array( 'default' );
		}
		$langs = array();
		foreach ( $this->candidates( 'default' ) as $c ) {
			$langs[ Language::voice_lang( (int) $c['post_id'] ) ] = true;
		}
		$langs = array_keys( $langs );
		sort( $langs );
		return array() === $langs ? array( 'default' ) : $langs;
	}

	/**
	 * Picks the sample.
	 *
	 * @param string $lang Voice language key.
	 * @return array{post_ids:int[],excerpts:array[],stats:array,medians:array,anchors:string[],content_hashes:array}
	 */
	public function pick( string $lang ): array {
		$lang_tag = 'default' === Language::key( $lang ) ? Language::bcp47( (string) get_locale() ) : $lang;
		$rows     = array();
		foreach ( $this->candidates( $lang ) as $c ) {
			$p = get_post( (int) $c['post_id'] );
			if ( ! $p instanceof \WP_Post ) {
				continue;
			}
			$index  = Block_Index::build( $p );
			$paras  = self::paragraphs( $index );
			$rows[] = array(
				'post_id'      => (int) $p->ID,
				'author'       => (int) $p->post_author,
				'content_hash' => $c['content_hash'],
				'paras'        => $paras,
				'stats'        => Style_Stats::of_text( implode( "\n\n", $paras ), $lang_tag, Block_Index::headings( $index ) ),
			);
		}
		$rows    = self::author_filter( $rows );
		$medians = array();
		foreach ( self::DISTANCE_KEYS as $k ) {
			$medians[ $k ] = Style_Stats::median( array_column( array_column( $rows, 'stats' ), $k ) );
		}
		$rows   = $this->rank( $rows, $medians );
		$chosen = array();
		$cats   = array();
		foreach ( $rows as $r ) {
			if ( count( $chosen ) >= self::size() ) {
				break;
			}
			$cat = self::primary_category( $r['post_id'] );
			if ( ( $cats[ $cat ] ?? 0 ) >= self::PER_CATEGORY ) {
				continue;
			}
			$excerpt = self::excerpt( $r['paras'] );
			if ( '' === $excerpt ) {
				continue;
			}
			$cats[ $cat ] = ( $cats[ $cat ] ?? 0 ) + 1;
			$r['excerpt'] = $excerpt;
			$chosen[]     = $r;
		}
		$excerpts = array();
		$hashes   = array();
		foreach ( $chosen as $i => $r ) {
			$excerpts[]                       = array(
				'id'      => 'e' . ( $i + 1 ),
				'post_id' => $r['post_id'],
				'words'   => count( Text_Extractor::words( $r['excerpt'] ) ),
				'text'    => $r['excerpt'],
			);
			$hashes[ (string) $r['post_id'] ] = $r['content_hash'];
		}
		return array(
			'post_ids'       => array_map( 'intval', array_column( $chosen, 'post_id' ) ),
			'excerpts'       => $excerpts,
			'stats'          => Style_Stats::aggregate( array_column( $chosen, 'stats' ) ),
			'medians'        => $medians,
			'anchors'        => self::anchors( $excerpts ),
			'content_hashes' => $hashes,
			'language'       => $lang_tag,
		);
	}

	/**
	 * Body paragraphs of an index (no headings, lists, stubs or read-only blocks).
	 *
	 * @param array[] $index Leaves.
	 * @return string[]
	 */
	public static function paragraphs( array $index ): array {
		$out = array();
		foreach ( $index as $leaf ) {
			$name = (string) ( $leaf['name'] ?? '' );
			if ( 0 !== (int) ( $leaf['level'] ?? 0 ) || empty( $leaf['editable'] ) || '' === trim( (string) $leaf['text'] ) ) {
				continue;
			}
			if ( in_array( $name, array( 'core/list', 'core/table', 'core/quote' ), true ) ) {
				continue; // A list (of links or not) is never an excerpt.
			}
			$out[] = trim( (string) $leaf['text'] );
		}
		return $out;
	}

	/**
	 * ~180-word excerpt from a middle span; never the first or last paragraph.
	 *
	 * @param string[] $paras Paragraphs.
	 * @return string
	 */
	public static function excerpt( array $paras ): string {
		$n = count( $paras );
		if ( $n < 3 ) {
			return '';
		}
		$lo   = 1;
		$hi   = $n - 2;
		$mid  = max( $lo, min( $hi, intdiv( $n - 1, 2 ) ) );
		$span = array( $mid => $paras[ $mid ] );
		$a    = $mid - 1;
		$b    = $mid + 1;
		$have = count( Text_Extractor::words( $paras[ $mid ] ) );
		while ( $have < self::EXCERPT_WORDS && ( $b <= $hi || $a >= $lo ) ) {
			$at          = $b <= $hi ? $b++ : $a--;
			$span[ $at ] = $paras[ $at ];
			$have       += count( Text_Extractor::words( $paras[ $at ] ) );
		}
		ksort( $span );
		$words = Text_Extractor::words( implode( "\n\n", $span ) );
		if ( count( $words ) <= self::EXCERPT_MAX ) {
			return implode( "\n\n", $span );
		}
		return implode( ' ', array_slice( $words, 0, self::EXCERPT_MAX ) );
	}

	/**
	 * Up to 3 anchors, each <= 280 chars cut at a sentence end.
	 *
	 * @param array[] $excerpts Excerpts.
	 * @return string[]
	 */
	public static function anchors( array $excerpts ): array {
		$out = array();
		foreach ( array_slice( $excerpts, 0, self::ANCHORS ) as $e ) {
			$text = '';
			foreach ( Digest_Facts::sentences( str_replace( "\n\n", ' ', (string) $e['text'] ) ) as $s ) {
				if ( mb_strlen( $text . ' ' . $s ) > self::ANCHOR_CHARS ) {
					break;
				}
				$text = trim( $text . ' ' . $s );
			}
			$out[] = '' === $text ? mb_substr( (string) $e['text'], 0, self::ANCHOR_CHARS ) : $text;
		}
		return $out;
	}

	/**
	 * Drops authors with fewer than 3 candidate posts when several authors exist.
	 *
	 * @param array[] $rows Rows.
	 * @return array[]
	 */
	private static function author_filter( array $rows ): array {
		$count = array_count_values( array_map( 'strval', array_column( $rows, 'author' ) ) );
		if ( count( $count ) < 2 ) {
			return $rows;
		}
		return array_values(
			array_filter(
				$rows,
				static function ( $r ) use ( $count ) {
					return $count[ (string) $r['author'] ] >= 3;
				}
			)
		);
	}

	/**
	 * Orders by distance to the medians (clicks lower the distance when data exists), then id.
	 *
	 * @param array[] $rows    Rows.
	 * @param array   $medians Medians.
	 * @return array[]
	 */
	private function rank( array $rows, array $medians ): array {
		$clicks = array();
		foreach ( $rows as $r ) {
			$clicks[ $r['post_id'] ] = $this->clicks( $r['post_id'] );
		}
		$max = array() === $clicks ? 0 : max( $clicks );
		foreach ( $rows as $i => $r ) {
			$d = 0.0;
			foreach ( $medians as $k => $m ) {
				$d += abs( (float) $r['stats'][ $k ] - $m ) / max( 1.0, $m );
			}
			if ( $max > 0 ) {
				$d -= 0.25 * $clicks[ $r['post_id'] ] / $max;
			}
			$rows[ $i ]['distance'] = round( $d, 6 );
		}
		usort(
			$rows,
			static function ( $a, $b ) {
				return array( $a['distance'], $a['post_id'] ) <=> array( $b['distance'], $b['post_id'] );
			}
		);
		return $rows;
	}

	/**
	 * Organic (GSC page-row) clicks in the last 90 days (0 without snapshots).
	 *
	 * @param int $post_id Post id.
	 * @return int
	 */
	private function clicks( int $post_id ): int {
		if ( null === $this->snaps ) {
			return 0;
		}
		$to   = gmdate( 'Y-m-d', Clock::now() );
		$from = gmdate( 'Y-m-d', Clock::now() - 90 * DAY_IN_SECONDS );
		$sum  = 0;
		foreach ( $this->snaps->rows_for_post( $post_id, $from, $to, 'gsc' ) as $r ) {
			$sum += 'page' === (string) $r['row_kind'] ? (int) $r['clicks'] : 0;
		}
		return $sum;
	}

	/**
	 * Primary category: the lowest category term id (0 when none).
	 *
	 * @param int $post_id Post id.
	 * @return int
	 */
	private static function primary_category( int $post_id ): int {
		$ids = array_map( 'intval', (array) wp_get_post_categories( $post_id ) );
		return array() === $ids ? 0 : min( $ids );
	}
}
