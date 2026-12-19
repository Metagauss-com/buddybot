<?php
/**
 * Candidate builder (SRS 06 6.2 rules 1-10, PIP-060..065, PIP-175, PIP-204, PIP-223; WP-13b).
 *
 * @package BuddyBot\Advisor
 */

namespace BuddyBot\Advisor\Pipeline;

use BuddyBot\Advisor\Contracts\Entitlement;
use BuddyBot\Advisor\Pipeline\Detectors\Detector_Context;
use BuddyBot\Advisor\Pipeline\Detectors\Registry;
use BuddyBot\Advisor\Pipeline\Guards\Cannibalisation_Guard;
use BuddyBot\Advisor\Pipeline\Guards\Protected_Page_Guard;
use BuddyBot\Advisor\Pipeline\Guards\Scaled_Content_Guard;
use BuddyBot\Advisor\Signals\Engine;
use BuddyBot\Advisor\Signals\Signal;
use BuddyBot\Advisor\Signals\Thresholds;
use BuddyBot\Advisor\Signals\Window_Aggregator;
use BuddyBot\Advisor\Storage\Options;
use BuddyBot\Advisor\Storage\Repository\DigestRepository;
use BuddyBot\Advisor\Storage\Repository\DiscardRepository;
use BuddyBot\Advisor\Storage\Repository\SuggestionRepository;
use BuddyBot\Advisor\Support\Clock;
use BuddyBot\Advisor\Support\Settings;
use BuddyBot\Advisor\Support\Tokenizer;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Pure PHP and deterministic for fixed input. Iterates the detector registry (never names a detector);
 * `Entitlement::can( 'detector.<id>' )` is the only gate.
 */
final class Candidate_Builder {

	public const HARD_MAX        = 30;
	public const DEFAULT_MAX     = 25;
	public const DEFAULT_NEW     = 5;
	public const RESERVE_SHARE   = 0.2;
	public const PER_CLUSTER     = 3;
	public const EXTRA_SIGNAL    = 0.05;
	public const PRECHECK_SCORE  = 0.6;
	public const SLOWDOWN_LIMIT  = 3;
	public const SLOWDOWN_WINDOW = 10;

	/**
	 * Position used by the "potential" estimate of instant insights.
	 */
	public const POTENTIAL_POSITION = 3;

	/**
	 * Services.
	 *
	 * @var array
	 */
	private array $s;

	/**
	 * Context factory: fn( array $run, string $lang ): Detector_Context.
	 *
	 * @var callable
	 */
	private $context;

	/**
	 * Constructor.
	 *
	 * @param Registry                  $registry    Detector registry.
	 * @param DigestRepository          $digests     Digests.
	 * @param SuggestionRepository      $suggestions Suggestions.
	 * @param DiscardRepository         $discards    Discards.
	 * @param Entitlement|null          $ent         Entitlements (null = everything allowed).
	 * @param callable|null             $context     Detector_Context factory.
	 * @param Scaled_Content_Guard|null $scaled      Weekly room.
	 */
	public function __construct( Registry $registry, DigestRepository $digests, SuggestionRepository $suggestions, DiscardRepository $discards, ?Entitlement $ent = null, ?callable $context = null, ?Scaled_Content_Guard $scaled = null ) {
		$this->s       = array(
			'registry'    => $registry,
			'digests'     => $digests,
			'suggestions' => $suggestions,
			'discards'    => $discards,
			'ent'         => $ent,
			'scaled'      => null === $scaled ? new Scaled_Content_Guard( $suggestions ) : $scaled,
		);
		$this->context = null === $context ? array( self::class, 'default_context' ) : $context;
	}

	/**
	 * Default detector context for a run: window "today" from the run's created date in PT.
	 *
	 * @param array  $run  Run row.
	 * @param string $lang Language ('' = all).
	 * @return Detector_Context
	 */
	public static function default_context( array $run, string $lang ): Detector_Context {
		$created = (int) strtotime( (string) ( $run['created_gmt'] ?? '' ) . ' UTC' );
		$d       = new \DateTime( '@' . ( $created > 0 ? $created : Clock::now() ) );
		$d->setTimezone( new \DateTimeZone( 'America/Los_Angeles' ) );
		$scope = isset( $run['scope_json']['post_id'] ) ? array( (int) $run['scope_json']['post_id'] ) : null;
		return new Detector_Context( new Window_Aggregator( null, null, $d->format( 'Y-m-d' ) ), null, null, null, $lang, $scope, (int) ( $run['id'] ?? 0 ) );
	}

	/**
	 * Registry copy without detectors the plan does not include (PIP-223).
	 *
	 * @param array $skipped Out: id => reason.
	 * @return Registry
	 */
	public function gated_registry( array &$skipped ): Registry {
		$r = new Registry();
		foreach ( $this->s['registry']->all() as $id => $d ) {
			if ( null !== $this->s['ent'] && ! $this->s['ent']->can( 'detector.' . $id ) ) {
				$skipped[ $id ] = 'skipped:not_in_plan';
				continue;
			}
			$r->register( $d );
		}
		return $r;
	}

	/**
	 * Runs rules 1-10.
	 *
	 * @param array  $run  Run row.
	 * @param string $lang Language ('' = all languages).
	 * @return array{candidates: array, evidence: array, stats: array}
	 */
	public function build( array $run, string $lang ): array {
		$run_id   = (int) ( $run['id'] ?? 0 );
		$scope    = isset( $run['scope_json']['post_id'] ) ? (int) $run['scope_json']['post_id'] : 0;
		$stats    = array(
			'signals'           => 0,
			'skipped'           => array(),
			'merged'            => 0,
			'capped'            => 0,
			'protected'         => 0,
			'data_quality'      => 'full',
			'blocked_by_memory' => 0,
			'excluded'          => array(),
		);
		$eligible = $this->eligible( $lang, $scope );
		$matcher  = new Discard_Matcher( $this->s['discards'] );
		$skipped  = array();
		$registry = $this->gated_registry( $skipped );
		$ctx      = call_user_func( $this->context, $run, $lang );
		$res      = ( new Engine( $registry ) )->run( $ctx, $matcher->for_signal( $lang ) );

		$stats['skipped']           = $skipped + $res['skipped'];
		$stats['signals']           = count( $res['signals'] );
		$stats['blocked_by_memory'] = (int) $res['stats']['discarded'];
		$stats['data_quality']      = $ctx->windows->has_search_data() ? 'full' : 'internal_only';

		$open_edit = array_flip( $this->s['suggestions']->open_post_ids( 'edit_existing' ) );
		$open_new  = array_flip( $this->s['suggestions']->open_cluster_keys() );
		$guard     = new Protected_Page_Guard( self::clicks_reader( $ctx->windows ) );
		$groups    = array();
		foreach ( $res['signals'] as $sig ) {
			$kind = Candidate::kind_for( $sig->type );
			if ( 'new_post' === $kind ) {
				if ( 'internal_only' === $stats['data_quality'] || $scope > 0 ) {
					self::count( $stats, 'no_demand_data' );
					continue;
				}
				$key = 'q:' . Cannibalisation_Guard::key( $sig->query, $lang );
				if ( isset( $open_new[ $key ] ) ) {
					self::count( $stats, 'open_suggestion' );
					continue;
				}
			} else {
				$pid   = (int) $sig->post_id;
				$decay = 'content_decay' === $sig->type && (float) ( $sig->metrics['clicks_w0'] ?? 0 ) < 0.5 * (float) ( $sig->metrics['clicks_w1'] ?? 0 );
				$why   = self::blocked( $pid, $eligible, $open_edit, $decay );
				if ( '' !== $why ) {
					self::count( $stats, $why );
					continue;
				}
				$key = 'p:' . $pid;
			}
			$groups[ $key ][] = $sig;
		}

		// Rule 6: merge per post / per cluster, build candidates and evidence.
		$cands    = array();
		$evidence = array();
		$n        = 0;
		foreach ( $groups as $key => $sigs ) {
			$stats['merged'] += count( $sigs ) - 1;
			$c                = $this->merge( $sigs, $run_id, ++$n, $lang, $eligible );
			if ( null === $c ) {
				continue;
			}
			$fp = Fingerprinter::for_item( self::provisional( $c ), $lang );
			if ( null !== $matcher->blocks( $fp, 'new_post' === $c->kind() ? 0 : $c->post_id(), $fp['type'], $lang ) ) {
				++$stats['blocked_by_memory'];
				continue;
			}
			$ev = array();
			foreach ( $sigs as $i => $sig ) {
				$ev[] = Evidence::from_signal( $sig, $i + 1 );
			}
			$cands[ $key ] = array( $c, $ev );
		}

		// Rule 7: related posts and the PIP-065 / PIP-219 pre-checks.
		$finder = new Related_Finder( $this->s['digests'] );
		$finder->prepare( $lang, array_keys( $eligible ) );
		$cannibal  = new Cannibalisation_Guard( self::pairs_reader( $ctx->windows ) );
		$converted = array();
		foreach ( $cands as $key => $pair ) {
			list( $c, $ev ) = $pair;
			$top            = $finder->top( $c, Related_Finder::params()['k'] );
			$c              = $c->with_neighbours( array_column( $top, 'post_id' ) );
			if ( 'new_post' === $c->kind() ) {
				$holder = $cannibal->holder( (string) $c->primary_query(), $lang );
				$close  = array_values(
					array_filter(
						$top,
						static function ( $row ) {
							return $row['bm25_normalised'] >= self::PRECHECK_SCORE;
						}
					)
				);
				$near   = array_column( $top, 'post_id' );
				if ( $holder > 0 && in_array( $holder, $near, true ) ) {
					$c = $c->with_kind( 'edit', $holder );
				} elseif ( count( $close ) >= 2 && $close[0]['search_intent'] === $close[1]['search_intent'] ) {
					$c = $c->with_kind( 'merge', (int) $close[0]['post_id'], array( (int) $close[1]['post_id'] ) );
				} elseif ( 1 <= count( $close ) ) {
					$c = $c->with_kind( 'edit', (int) $close[0]['post_id'] );
				}
				if ( 'new_post' !== $c->kind() ) {
					$why = self::blocked( $c->post_id(), $eligible, $open_edit, false );
					if ( '' !== $why || isset( $cands[ 'p:' . $c->post_id() ] ) || isset( $converted[ $c->post_id() ] ) ) {
						// The target already has a candidate or may not be touched: the idea folds into it.
						self::count( $stats, '' !== $why ? $why : 'folded_into_existing' );
						unset( $cands[ $key ] );
						continue;
					}
					$converted[ $c->post_id() ] = true;
					$ev[]                       = Evidence::precheck( count( $ev ) + 1 );
				}
			}
			$cands[ $key ] = array( $c, $ev );
		}

		// Rule 9: selection.
		$picked = $this->select( $cands, $run_id, $stats );

		$out = array();
		$map = array();
		foreach ( $picked as $i => $pair ) {
			list( $c, $ev ) = $pair;
			$id             = 'c' . $run_id . '-' . ( $i + 1 );
			$prot           = $guard->is_protected( $c->post_id() );
			if ( '' !== $prot ) {
				++$stats['protected'];
			}
			$c          = $c->with(
				array(
					'candidate_id'  => $id,
					'evidence_keys' => array_column( $ev, 'key' ),
					'protected'     => '' === $prot ? 'none' : $prot,
					'allow_body'    => $c->post_id() > 0 && Protected_Page_Guard::allow_body( $c->post_id() ),
				)
			);
			$out[]      = $c->to_array();
			$map[ $id ] = $ev;
		}
		return array(
			'candidates' => $out,
			'evidence'   => $map,
			'stats'      => $stats,
		);
	}

	/**
	 * Per-run caps (06 6.2 rule 9, PIP-175).
	 *
	 * @param int $run_id Run (weekly room excludes it).
	 * @return array{n: int, new: int, slowed: bool}
	 */
	public function caps( int $run_id = 0 ): array {
		$n   = max( 1, min( self::HARD_MAX, (int) apply_filters( 'bbai_max_candidates', (int) Settings::get( Options::SET_MAX_CANDIDATES, self::DEFAULT_MAX ) ) ) );
		$new = max( 0, min( 10, (int) apply_filters( 'bbai_max_new_posts_per_run', (int) Settings::get( Options::SET_MAX_NEW_POSTS, self::DEFAULT_NEW ) ) ) );
		if ( null !== $this->s['ent'] ) {
			$lim = $this->s['ent']->limit( 'new_posts_per_run' );
			if ( is_int( $lim ) && $lim >= 0 ) {
				$new = min( $new, $lim );
			}
		}
		$new    = min( $new, $this->s['scaled']->weekly_room( Clock::now_gmt(), $run_id ) );
		$slowed = $this->s['discards']->low_quality_share( self::SLOWDOWN_WINDOW ) > self::SLOWDOWN_LIMIT;
		if ( $slowed ) {
			$n   = max( 1, intdiv( $n, 2 ) );
			$new = intdiv( $new, 2 );
		}
		return array(
			'n'      => $n,
			'new'    => $new,
			'slowed' => $slowed,
		);
	}

	/**
	 * Selection with per-cluster cap, new-post reserve and caps.
	 *
	 * @param array $cands  key => [Candidate, evidence].
	 * @param int   $run_id Run.
	 * @param array $stats  Stats (capped).
	 * @return array List of [Candidate, evidence] in score order.
	 */
	private function select( array $cands, int $run_id, array &$stats ): array {
		$caps = $this->caps( $run_id );
		$list = array_values( $cands );
		usort(
			$list,
			static function ( $a, $b ) {
				$c = $b[0]->score() <=> $a[0]->score();
				return 0 !== $c ? $c : strcmp( self::sort_key( $a[0] ), self::sort_key( $b[0] ) );
			}
		);
		$reserve  = min( $caps['new'], (int) ceil( $caps['n'] * self::RESERVE_SHARE ) );
		$taken    = array();
		$clusters = array();
		$new      = 0;
		$try      = function ( $i ) use ( &$taken, &$clusters, &$new, $list, $caps ) {
			$c  = $list[ $i ][0];
			$cl = self::cluster_of( $c );
			if ( isset( $taken[ $i ] ) || count( $taken ) >= $caps['n'] || ( $clusters[ $cl ] ?? 0 ) >= self::PER_CLUSTER ) {
				return;
			}
			if ( 'new_post' === $c->kind() ) {
				if ( $new >= $caps['new'] ) {
					return;
				}
				++$new;
			}
			$taken[ $i ]     = true;
			$clusters[ $cl ] = ( $clusters[ $cl ] ?? 0 ) + 1;
		};
		foreach ( $list as $i => $pair ) {
			if ( $new < $reserve && 'new_post' === $pair[0]->kind() ) {
				$try( $i );
			}
		}
		foreach ( array_keys( $list ) as $i ) {
			$try( $i );
		}
		$stats['capped'] = count( $list ) - count( $taken );
		$stats['caps']   = $caps;
		$out             = array();
		foreach ( $list as $i => $pair ) {
			if ( isset( $taken[ $i ] ) ) {
				$out[] = $pair;
			}
		}
		return $out;
	}

	/**
	 * Merges a group of signals into one candidate.
	 *
	 * @param Signal[] $sigs     Signals (score-sorted).
	 * @param int      $run_id   Run.
	 * @param int      $n        Provisional number.
	 * @param string   $lang     Language.
	 * @param array    $eligible Eligible post ids => word count.
	 * @return Candidate|null
	 */
	private function merge( array $sigs, int $run_id, int $n, string $lang, array $eligible ): ?Candidate {
		$kinds = array();
		$best  = $sigs[0];
		$max   = 0.0;
		$q     = array();
		$inv   = array();
		foreach ( $sigs as $s ) {
			$kinds[ Candidate::kind_for( $s->type ) ] = true;
			if ( $s->score > $max ) {
				$max  = $s->score;
				$best = $s;
			}
			if ( '' !== $s->query ) {
				$q[] = $s->query;
			}
			foreach ( (array) ( $s->metrics['members'] ?? array() ) as $m ) {
				if ( is_numeric( $m ) && isset( $eligible[ (int) $m ] ) ) {
					$inv[] = (int) $m;
				}
			}
		}
		$kind = isset( $kinds['merge'] ) ? 'merge' : ( isset( $kinds['edit'] ) ? 'edit' : ( isset( $kinds['meta'] ) ? 'meta' : 'new_post' ) );
		$m    = $best->metrics;
		$c    = Candidate::make(
			array(
				'candidate_id'  => 'c' . $run_id . '-' . $n,
				'kind'          => $kind,
				'post_id'       => (int) $best->post_id,
				'primary_query' => '' !== $best->query ? $best->query : ( $q[0] ?? null ),
				'signals'       => array_map(
					static function ( $s ) {
						return $s->type;
					},
					$sigs
				),
				'metrics'       => array(
					'clicks_w0'      => $m['clicks_w0'] ?? ( $m['clicks'] ?? null ),
					'clicks_w1'      => $m['clicks_w1'] ?? null,
					'impressions_w0' => $m['impressions_w0'] ?? null,
					'impr_w90'       => $m['impressions'] ?? null,
					'position'       => $m['position'] ?? null,
					'ctr'            => $m['ctr'] ?? null,
					'expected_ctr'   => $m['expected_ctr'] ?? null,
				),
				'score'         => min( 1.0, $max + self::EXTRA_SIGNAL * ( count( $sigs ) - 1 ) ),
				'query_cluster' => array_slice( array_values( array_unique( $q ) ), 0, 8 ),
				'lang'          => '' === $lang && $best->post_id > 0 ? Language::of_post( (int) $best->post_id ) : $lang,
				'involved'      => $inv,
			)
		);
		return $c instanceof Candidate ? $c : null;
	}

	/**
	 * Eligible post ids (rule 1) => word count.
	 *
	 * @param string $lang  Language ('' = all).
	 * @param int    $scope Only this post (post mode), 0 = all.
	 * @return array
	 */
	public function eligible( string $lang, int $scope = 0 ): array {
		$out   = array();
		$after = 0;
		for ( $page = 0; $page < 200; $page++ ) {
			$rows = $this->s['digests']->usable_after( $after, 200 );
			if ( array() === $rows ) {
				break;
			}
			foreach ( $rows as $r ) {
				$id    = (int) $r['post_id'];
				$after = $id;
				if ( ( $scope > 0 && $id !== $scope ) || ! Eligibility::allowed( $id ) || Eligibility::quarantined( $id ) ) {
					continue;
				}
				if ( '' !== $lang && Language::key( Language::of_post( $id, $this->s['digests'] ) ) !== Language::key( $lang ) ) {
					continue;
				}
				$out[ $id ] = (int) $r['word_count'];
			}
		}
		return $out;
	}

	/**
	 * Provisional plan item of a candidate (fingerprint before the plan call).
	 *
	 * @param Candidate $c Candidate.
	 * @return array
	 */
	public static function provisional( Candidate $c ): array {
		$map = array(
			'meta'     => 'meta_only',
			'edit'     => 'edit',
			'new_post' => 'new_post',
			'merge'    => 'merge',
		);
		return array(
			'action'         => $map[ $c->kind() ],
			'target_post_id' => 'new_post' === $c->kind() ? 0 : $c->post_id(),
			'primary_query'  => (string) $c->primary_query(),
			'working_title'  => '',
			'change_kind'    => 'other',
		);
	}

	/**
	 * Topic cluster: first category, else top keyword token.
	 *
	 * @param Candidate $c Candidate.
	 * @return string
	 */
	public static function cluster_of( Candidate $c ): string {
		if ( $c->post_id() > 0 ) {
			$cats = wp_get_post_categories( $c->post_id() );
			if ( is_array( $cats ) && array() !== $cats ) {
				return 'cat:' . (int) $cats[0];
			}
		}
		$t = Tokenizer::tokens( (string) $c->primary_query() );
		return 'kw:' . ( $t[0] ?? 'none' );
	}

	/**
	 * Deterministic tie-break key.
	 *
	 * @param Candidate $c Candidate.
	 * @return string
	 */
	private static function sort_key( Candidate $c ): string {
		return sprintf( '%010d|%s', $c->post_id(), (string) $c->primary_query() );
	}

	/**
	 * Rules 1, 3 and 4 for an existing-post target: '' when the post may get a candidate.
	 *
	 * @param int   $pid       Post.
	 * @param array $eligible  Eligible ids => word count.
	 * @param array $open_edit Post ids with an open edit suggestion (flipped).
	 * @param bool  $decay     content_decay exception applies.
	 * @return string
	 */
	private static function blocked( int $pid, array $eligible, array $open_edit, bool $decay ): string {
		if ( ! isset( $eligible[ $pid ] ) ) {
			return 'not_eligible';
		}
		if ( isset( $open_edit[ $pid ] ) ) {
			return 'open_suggestion';
		}
		if ( ! $decay && Protected_Page_Guard::recently_human_edited( $pid ) ) {
			return 'recent_edit';
		}
		return '';
	}

	/**
	 * Increments an exclusion counter.
	 *
	 * @param array  $stats Stats.
	 * @param string $why   Reason.
	 * @return void
	 */
	private static function count( array &$stats, string $why ): void {
		$stats['excluded'][ $why ] = ( $stats['excluded'][ $why ] ?? 0 ) + 1;
	}

	/**
	 * W90 clicks per post.
	 *
	 * @param Window_Aggregator $w Windows.
	 * @return callable
	 */
	public static function clicks_reader( Window_Aggregator $w ): callable {
		return static function () use ( $w ) {
			$out = array();
			foreach ( $w->page_totals( 'W90' ) as $pid => $r ) {
				$out[ (int) $pid ] = (int) ( $r['clicks'] ?? 0 );
			}
			return $out;
		};
	}

	/**
	 * W90 pairs.
	 *
	 * @param Window_Aggregator $w Windows.
	 * @return callable
	 */
	public static function pairs_reader( Window_Aggregator $w ): callable {
		return static function () use ( $w ) {
			return $w->pairs( 'W90', 1 );
		};
	}

	/**
	 * PIP-204 instant insights: PHP-only lists, zero provider calls, nothing stored.
	 *
	 * @param int                    $limit Rows per list.
	 * @param Window_Aggregator|null $w     Windows (default: current data).
	 * @return array{close_to_page_one: array, losing_traffic: array, competing_pages: array, unmapped_with_impressions: array}
	 */
	public static function instant( int $limit = 10, ?Window_Aggregator $w = null ): array {
		$w     = null === $w ? new Window_Aggregator() : $w;
		$limit = max( 1, min( 50, $limit ) );
		$close = array();
		$by_q  = array();
		$ctr3  = ( new Thresholds() )->expected_ctr( self::POTENTIAL_POSITION );
		foreach ( $w->pairs( 'W90', 10 ) as $r ) {
			$pid = (int) ( $r['post_id'] ?? 0 );
			if ( $pid > 0 && $r['position'] > 10 && $r['position'] <= 20 ) {
				$clicks  = (int) ( $r['clicks'] ?? 0 );
				$close[] = array(
					'post_id'     => $pid,
					'query'       => (string) $r['query'],
					'position'    => round( (float) $r['position'], 1 ),
					'impressions' => (int) $r['impressions'],
					'clicks'      => $clicks,
					// Estimate only: extra clicks if the page sat at position 3 (README-MODULE, "potential").
					'potential'   => max( 0, (int) round( (int) $r['impressions'] * $ctr3 - $clicks ) ),
				);
			}
			if ( $pid > 0 ) {
				$by_q[ (string) $r['query'] ][ $pid ] = (int) $r['impressions'];
			}
		}
		$losing = array();
		$w1     = $w->page_totals( 'W1' );
		foreach ( $w->page_totals( 'W0' ) as $pid => $r ) {
			$before = (int) ( $w1[ $pid ]['clicks'] ?? 0 );
			if ( $pid > 0 && $before > 0 && (int) $r['clicks'] < $before ) {
				$losing[] = array(
					'post_id'   => (int) $pid,
					'clicks_w0' => (int) $r['clicks'],
					'clicks_w1' => $before,
				);
			}
		}
		foreach ( $w1 as $pid => $r ) {
			if ( $pid > 0 && (int) $r['clicks'] > 0 && ! isset( $w->page_totals( 'W0' )[ $pid ] ) ) {
				$losing[] = array(
					'post_id'   => (int) $pid,
					'clicks_w0' => 0,
					'clicks_w1' => (int) $r['clicks'],
				);
			}
		}
		$comp = array();
		foreach ( $by_q as $q => $posts ) {
			if ( count( $posts ) >= 2 ) {
				ksort( $posts );
				$comp[] = array(
					'query'    => (string) $q,
					'post_ids' => array_keys( $posts ),
				);
			}
		}
		$unmapped = array();
		foreach ( $w->page_totals( 'W90' ) as $pid => $r ) {
			if ( (int) $pid <= 0 && (int) ( $r['impressions'] ?? 0 ) > 0 ) {
				$unmapped[] = array( 'impressions' => (int) $r['impressions'] );
			}
		}
		usort(
			$close,
			static function ( $a, $b ) {
				$c = $b['impressions'] <=> $a['impressions'];
				return 0 !== $c ? $c : $a['post_id'] <=> $b['post_id'];
			}
		);
		usort(
			$losing,
			static function ( $a, $b ) {
				$c = ( $b['clicks_w1'] - $b['clicks_w0'] ) <=> ( $a['clicks_w1'] - $a['clicks_w0'] );
				return 0 !== $c ? $c : $a['post_id'] <=> $b['post_id'];
			}
		);
		return array(
			'close_to_page_one'         => array_slice( $close, 0, $limit ),
			'losing_traffic'            => array_slice( $losing, 0, $limit ),
			'competing_pages'           => array_slice( $comp, 0, $limit ),
			'unmapped_with_impressions' => array_slice( $unmapped, 0, $limit ),
		);
	}
}
