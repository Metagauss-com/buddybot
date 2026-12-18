<?php
/**
 * Shared PHP-built inputs and run bookkeeping for stages 5 and 6 (SRS 06b 2.1, 3.1, 4.2, 8).
 *
 * @package BuddyBot\Advisor
 */

namespace BuddyBot\Advisor\Pipeline;

use BuddyBot\Advisor\Pipeline\Stages\Digest_Stage;
use BuddyBot\Advisor\Signals\Window_Aggregator;
use BuddyBot\Advisor\Storage\Repository\DigestRepository;
use BuddyBot\Advisor\Storage\Repository\RunRepository;
use BuddyBot\Advisor\Support\PiiFilter;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Plan item + candidate + evidence of a run item, METRICS, RELATED_POSTS, SITE_FACTS, voice, the
 * number whitelist, neighbour pools for link targets, and runs.stats_json bookkeeping:
 * `generation` {created, dropped: {reason: n}, failed, regenerated, blocked_by_memory} and
 * `skipped` [{candidate_id, reason}] (ids and reason codes only).
 */
final class Generation_Inputs {

	public const TOP_QUERIES = 15;
	public const SUMMARY     = 300;
	public const POOL        = 20;

	/**
	 * Runs.
	 *
	 * @var RunRepository
	 */
	private RunRepository $runs;

	/**
	 * Digests.
	 *
	 * @var DigestRepository
	 */
	private DigestRepository $digests;

	/**
	 * Voice.
	 *
	 * @var Voice_Profile
	 */
	private Voice_Profile $voice;

	/**
	 * Windows (lazy).
	 *
	 * @var Window_Aggregator|null
	 */
	private ?Window_Aggregator $windows = null;

	/**
	 * Constructor.
	 *
	 * @param RunRepository    $runs    Runs.
	 * @param DigestRepository $digests Digests.
	 * @param Voice_Profile    $voice   Voice.
	 */
	public function __construct( RunRepository $runs, DigestRepository $digests, Voice_Profile $voice ) {
		$this->runs    = $runs;
		$this->digests = $digests;
		$this->voice   = $voice;
	}

	/**
	 * Digests.
	 *
	 * @return DigestRepository
	 */
	public function digests(): DigestRepository {
		return $this->digests;
	}

	/**
	 * Runs.
	 *
	 * @return RunRepository
	 */
	public function runs(): RunRepository {
		return $this->runs;
	}

	/**
	 * Plan item, candidate and evidence of one run item.
	 *
	 * @param int    $run_id Run.
	 * @param string $cid    Candidate id.
	 * @return array|null {item, candidate, evidence, stats, run}
	 */
	public function context( int $run_id, string $cid ): ?array {
		$run  = $this->runs->find( $run_id );
		$item = ( new Plan_Items( $this->runs ) )->item( $run_id, $cid );
		if ( null === $run || null === $item ) {
			return null;
		}
		$stats = is_array( $run['stats_json'] ?? null ) ? $run['stats_json'] : array();
		$cand  = array();
		foreach ( (array) ( $stats['candidates'] ?? array() ) as $c ) {
			if ( (string) ( $c['candidate_id'] ?? '' ) === $cid ) {
				$cand = $c;
				break;
			}
		}
		return array(
			'item'      => $item,
			'candidate' => $cand,
			'evidence'  => array_values( (array) ( $stats['evidence'][ $cid ] ?? array() ) ),
			'stats'     => $stats,
			'run'       => $run,
		);
	}

	/**
	 * Site language (the plan stage's prompt language).
	 *
	 * @return string
	 */
	public static function site_language(): string {
		return (string) get_bloginfo( 'language' );
	}

	/**
	 * Language of a post (or the site for 0).
	 *
	 * @param int $post_id Post.
	 * @return string
	 */
	public function lang_for( int $post_id ): string {
		return $post_id > 0 ? Language::of_post( $post_id, $this->digests ) : self::site_language();
	}

	/**
	 * VOICE_PROFILE text for a post's voice language.
	 *
	 * @param int $post_id Post (0 = default).
	 * @return string
	 */
	public function voice( int $post_id ): string {
		return $this->voice->render( $post_id > 0 ? Language::voice_lang( $post_id ) : 'default' );
	}

	/**
	 * Voice record (avoid phrases).
	 *
	 * @param int $post_id Post (0 = default).
	 * @return array
	 */
	public function voice_record( int $post_id ): array {
		$rec = $this->voice->get( $post_id > 0 ? Language::voice_lang( $post_id ) : 'default' );
		return is_array( $rec ) ? $rec : array();
	}

	/**
	 * SITE_FACTS, with the fields the site can write (WP-16b SUG-115: title, excerpt, image_alt plus
	 * the active SEO adapter's fields), so unsupported SEO ops are not requested.
	 *
	 * @param string $lang Language.
	 * @return array
	 */
	public function site_facts( string $lang ): array {
		return array(
			'site_name'       => (string) get_bloginfo( 'name' ),
			'tagline'         => (string) get_bloginfo( 'description' ),
			'language'        => $lang,
			'writable_fields' => self::writable_fields(),
		);
	}

	/**
	 * Writable fields for stage 5 (SUG-115).
	 *
	 * @return string[]
	 */
	public static function writable_fields(): array {
		return array_merge( array( 'title', 'excerpt', 'image_alt' ), \BuddyBot\Advisor\Seo\SeoRegistry::writable_fields() );
	}

	/**
	 * METRICS for a post: W0/W1/W90 totals and the top 15 privacy-filtered queries (W90).
	 *
	 * @param int      $post_id Post (0 = query cluster only).
	 * @param string[] $queries Opportunity queries (new posts).
	 * @return array
	 */
	public function metrics( int $post_id, array $queries ): array {
		$w   = $this->windows();
		$out = array( 'totals' => array() );
		foreach ( array( 'W0', 'W1', 'W90' ) as $label ) {
			$t = $post_id > 0 ? ( $w->page_totals( $label )[ $post_id ] ?? null ) : null;
			if ( is_array( $t ) ) {
				$out['totals'][ $label ] = array(
					'clicks'      => (int) ( $t['clicks'] ?? 0 ),
					'impressions' => (int) ( $t['impressions'] ?? 0 ),
					'position'    => round( (float) ( $t['position'] ?? 0 ), 1 ),
				);
			}
		}
		$rows = array();
		$want = array_map( array( self::class, 'norm' ), $queries );
		foreach ( $w->pairs( 'W90', 1 ) as $r ) {
			$q = (string) ( $r['query'] ?? '' );
			if ( '' === $q || '' !== PiiFilter::reason( $q ) ) {
				continue;
			}
			$mine = $post_id > 0 ? (int) ( $r['post_id'] ?? 0 ) === $post_id : in_array( self::norm( $q ), $want, true );
			if ( $mine ) {
				$rows[] = array(
					'query'       => $q,
					'impressions' => (int) ( $r['impressions'] ?? 0 ),
					'clicks'      => (int) ( $r['clicks'] ?? 0 ),
					'position'    => round( (float) ( $r['position'] ?? 0 ), 1 ),
				);
			}
		}
		usort(
			$rows,
			static function ( $a, $b ) {
				return $b['impressions'] <=> $a['impressions'];
			}
		);
		$out['queries'] = array_slice( $rows, 0, self::TOP_QUERIES );
		return $out;
	}

	/**
	 * Neighbour pool for link targets: candidate neighbours first, then same-category posts.
	 *
	 * @param array $candidate Candidate array.
	 * @param int   $own       Target post (0 = new post).
	 * @return array[] {post_id, search_intent, inbound_links, clicks_w0}
	 */
	public function neighbour_pool( array $candidate, int $own ): array {
		$ids    = array_map( 'intval', (array) ( $candidate['neighbours'] ?? array() ) );
		$anchor = $own > 0 ? $own : ( $ids[0] ?? 0 );
		$cats   = $anchor > 0 ? wp_get_post_categories( $anchor ) : array();
		if ( is_array( $cats ) && array() !== $cats ) {
			$more = get_posts(
				array(
					'post_type'      => Eligibility::post_types(),
					'post_status'    => 'publish',
					'category'       => (int) min( $cats ),
					'fields'         => 'ids',
					'posts_per_page' => self::POOL,
					'orderby'        => 'comment_count',
					'no_found_rows'  => true,
				)
			);
			$ids  = array_merge( $ids, array_map( 'intval', (array) $more ) );
		}
		$clicks = array();
		foreach ( $this->windows()->page_totals( 'W0' ) as $pid => $r ) {
			$clicks[ (int) $pid ] = (int) ( $r['clicks'] ?? 0 );
		}
		$out = array();
		foreach ( array_values( array_unique( $ids ) ) as $pid ) {
			if ( $pid === $own ) {
				continue;
			}
			$row   = $this->digests->find( $pid );
			$out[] = array(
				'post_id'       => $pid,
				'search_intent' => (string) ( $row['digest_json']['llm']['search_intent'] ?? '' ),
				'inbound_links' => 0,
				'clicks_w0'     => (int) ( $clicks[ $pid ] ?? 0 ),
			);
		}
		return $out;
	}

	/**
	 * RELATED_POSTS rows (summaries only above payload level titles_urls_metrics).
	 *
	 * @param int[] $ids      Post ids.
	 * @param bool  $headings Include headings (outline input).
	 * @return array[]
	 */
	public function related( array $ids, bool $headings = false ): array {
		$level = Digest_Stage::payload_level();
		$out   = array();
		foreach ( array_slice( array_values( array_map( 'intval', $ids ) ), 0, 8 ) as $pid ) {
			if ( ! Eligibility::allowed( $pid ) ) {
				continue;
			}
			$row = $this->digests->find( $pid );
			$llm = is_array( $row['digest_json']['llm'] ?? null ) ? $row['digest_json']['llm'] : array();
			$r   = array(
				'id'              => $pid,
				'title'           => (string) get_the_title( $pid ),
				'primary_keyword' => (string) ( $llm['primary_keyword'] ?? '' ),
				'search_intent'   => (string) ( $llm['search_intent'] ?? '' ),
			);
			if ( 'titles_urls_metrics' !== $level ) {
				$r['summary'] = mb_substr( (string) ( $llm['summary'] ?? '' ), 0, self::SUMMARY );
			}
			if ( $headings ) {
				$r['headings'] = array_slice( array_map( 'strval', (array) ( $row['digest_json']['facts']['heading_list'] ?? array() ) ), 0, 12 );
			}
			$out[] = $r;
		}
		return $out;
	}

	/**
	 * OPPORTUNITY block data (plan item + PHP evidence text).
	 *
	 * @param array $item     Plan item.
	 * @param array $evidence Evidence records.
	 * @return array
	 */
	public static function opportunity( array $item, array $evidence ): array {
		return array(
			'action'                 => (string) ( $item['action'] ?? '' ),
			'working_title'          => (string) ( $item['working_title'] ?? '' ),
			'primary_query'          => (string) ( $item['primary_query'] ?? '' ),
			'secondary_queries'      => array_values( (array) ( $item['secondary_queries'] ?? array() ) ),
			'search_intent'          => (string) ( $item['search_intent'] ?? '' ),
			'rationale'              => (string) ( $item['rationale'] ?? '' ),
			'change_kind'            => (string) ( $item['change_kind'] ?? '' ),
			'unique_angle'           => (string) ( $item['unique_angle'] ?? '' ),
			'needs_user_input_hints' => array_values( (array) ( $item['needs_user_input_hints'] ?? array() ) ),
			'evidence'               => self::evidence_text( $evidence ),
		);
	}

	/**
	 * Evidence as {key, text} (PHP text only).
	 *
	 * @param array $evidence Records.
	 * @return array[]
	 */
	public static function evidence_text( array $evidence ): array {
		$out = array();
		foreach ( $evidence as $e ) {
			$out[] = array(
				'key'  => (string) ( $e['key'] ?? '' ),
				'text' => (string) ( $e['text'] ?? '' ),
			);
		}
		return $out;
	}

	/**
	 * Number whitelist of an item (PIP-066): evidence numbers, 0..10, the post's word count.
	 *
	 * @param array $candidate Candidate.
	 * @param array $evidence  Evidence.
	 * @param int   $post_id   Post.
	 * @return float[]
	 */
	public function allowed_numbers( array $candidate, array $evidence, int $post_id ): array {
		$c   = Candidate::make( $candidate );
		$row = $post_id > 0 ? $this->digests->find( $post_id ) : null;
		$d   = array( 'evidence' => $evidence );
		if ( null !== $row ) {
			$d['word_count'] = (int) ( $row['word_count'] ?? 0 );
		}
		if ( $c instanceof Candidate ) {
			return Evidence::allowed_numbers( $c, $d );
		}
		$out = range( 0, 10 );
		foreach ( $evidence as $e ) {
			foreach ( (array) ( $e['numbers'] ?? array() ) as $n ) {
				$out[] = (float) ( is_array( $n ) ? ( $n['value'] ?? 0 ) : $n );
			}
		}
		return array_map( 'floatval', $out );
	}

	/**
	 * Run bookkeeping: created | regenerated | failed | blocked_by_memory | dropped (+ skipped list).
	 *
	 * @param int    $run_id Run.
	 * @param string $what   Counter.
	 * @param string $reason Reason (dropped/skipped).
	 * @param string $cid    Candidate id (skipped list).
	 * @return void
	 */
	public function record( int $run_id, string $what, string $reason = '', string $cid = '' ): void {
		$run = $this->runs->find( $run_id );
		if ( null === $run ) {
			return;
		}
		$stats = is_array( $run['stats_json'] ?? null ) ? $run['stats_json'] : array();
		$g     = is_array( $stats['generation'] ?? null ) ? $stats['generation'] : array();
		$g    += array(
			'created'           => 0,
			'dropped'           => array(),
			'failed'            => 0,
			'regenerated'       => 0,
			'blocked_by_memory' => 0,
		);
		$set   = array();
		if ( 'dropped' === $what ) {
			$g['dropped'][ $reason ] = (int) ( $g['dropped'][ $reason ] ?? 0 ) + 1;
		} elseif ( isset( $g[ $what ] ) && is_int( $g[ $what ] ) ) {
			++$g[ $what ];
		}
		if ( 'blocked_by_memory' === $what ) {
			$set['blocked_by_memory'] = (int) ( $stats['blocked_by_memory'] ?? 0 ) + 1;
		}
		if ( '' !== $cid && in_array( $what, array( 'dropped', 'failed' ), true ) ) {
			$skipped        = is_array( $stats['skipped'] ?? null ) ? $stats['skipped'] : array();
			$skipped[]      = array(
				'candidate_id' => $cid,
				'reason'       => '' === $reason ? $what : $reason,
			);
			$set['skipped'] = array_slice( $skipped, -100 );
		}
		$set['generation'] = $g;
		$this->runs->merge_stats( $run_id, $set );
	}

	/**
	 * Normalised query.
	 *
	 * @param string $q Query.
	 * @return string
	 */
	public static function norm( string $q ): string {
		return trim( (string) preg_replace( '/\s+/u', ' ', mb_strtolower( $q ) ) );
	}

	/**
	 * Windows.
	 *
	 * @return Window_Aggregator
	 */
	private function windows(): Window_Aggregator {
		if ( null === $this->windows ) {
			$this->windows = new Window_Aggregator();
		}
		return $this->windows;
	}
}
