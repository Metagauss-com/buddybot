<?php
/**
 * Stage `plan` (SRS 06 7.1..7.4, PIP-070..077, PIP-008, PIP-201; DAT-067 place 2, DAT-068; WP-13b).
 *
 * @package BuddyBot\Advisor
 */

namespace BuddyBot\Advisor\Pipeline\Stages;

use BuddyBot\Advisor\Contracts\StepHandler;
use BuddyBot\Advisor\Jobs\Step_Context;
use BuddyBot\Advisor\Jobs\Step_Result;
use BuddyBot\Advisor\Pipeline\Attempts;
use BuddyBot\Advisor\Pipeline\Candidate;
use BuddyBot\Advisor\Pipeline\Candidate_Builder;
use BuddyBot\Advisor\Pipeline\Discard_Matcher;
use BuddyBot\Advisor\Pipeline\Eligibility;
use BuddyBot\Advisor\Pipeline\Evidence;
use BuddyBot\Advisor\Pipeline\Fingerprinter;
use BuddyBot\Advisor\Pipeline\Guards\Cannibalisation_Guard;
use BuddyBot\Advisor\Pipeline\Guards\Protected_Page_Guard;
use BuddyBot\Advisor\Pipeline\Guards\Scaled_Content_Guard;
use BuddyBot\Advisor\Pipeline\Job_Factory;
use BuddyBot\Advisor\Pipeline\Orchestrator;
use BuddyBot\Advisor\Pipeline\Prompt_Store;
use BuddyBot\Advisor\Pipeline\Repair;
use BuddyBot\Advisor\Pipeline\Stage_Registry;
use BuddyBot\Advisor\Pipeline\Validation_Outcome;
use BuddyBot\Advisor\Pipeline\Validator;
use BuddyBot\Advisor\Pipeline\Voice_Profile;
use BuddyBot\Advisor\Providers\Request;
use BuddyBot\Advisor\Providers\Result;
use BuddyBot\Advisor\Providers\Tiers;
use BuddyBot\Advisor\Signals\Window_Aggregator;
use BuddyBot\Advisor\Suggestions\SensitiveTopicRules;
use BuddyBot\Advisor\Storage\Repository\DigestRepository;
use BuddyBot\Advisor\Storage\Repository\DiscardRepository;
use BuddyBot\Advisor\Storage\Repository\JobRepository;
use BuddyBot\Advisor\Storage\Repository\RunRepository;
use BuddyBot\Advisor\Storage\Repository\SuggestionRepository;
use BuddyBot\Advisor\Support\Clock;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * One ANALYSIS call per step. Shards of at most 10 candidates when the estimate exceeds the cap.
 * Each shard stores its validated raw result in stats_json.plan_shards; the merged, post-processed
 * plan is rebuilt from all shards (PHP only, no re-ask) into stats_json.plan.
 */
final class Plan_Stage implements StepHandler {

	public const BASE_TOKENS    = 6000;
	public const PER_CANDIDATE  = 450;
	public const INPUT_CAP      = 24000;
	public const SHARD_SIZE     = 10;
	public const MAX_OUTPUT     = 7000;
	public const DEFAULT_EDITS  = 25;
	public const NO_ROOM        = 'Not enough room in this run';
	public const TRUNCATION_ADD = 'Fewer candidates were sent because the previous answer was cut off. Keep every rationale short.';
	public const MAX_FINDINGS   = 10;
	public const SUMMARY_CHARS  = 300;

	/**
	 * Services.
	 *
	 * @var array
	 */
	private array $s;

	/**
	 * Entitlements of the current step (caps).
	 *
	 * @var \BuddyBot\Advisor\Contracts\Entitlement|null
	 */
	private $ent = null;

	/**
	 * Router: fn( string $tier ): ?AiProvider.
	 *
	 * @var callable
	 */
	private $router;

	/**
	 * Constructor.
	 *
	 * @param JobRepository        $jobs        Jobs.
	 * @param Validator            $validator   Validator.
	 * @param Prompt_Store         $prompts     Prompts.
	 * @param Job_Factory          $factory     Factory.
	 * @param Orchestrator         $orch        Orchestrator.
	 * @param Stage_Registry       $registry    Registry.
	 * @param Voice_Profile        $voice       Voice.
	 * @param RunRepository        $runs        Runs.
	 * @param DiscardRepository    $discards    Discards.
	 * @param SuggestionRepository $suggestions Suggestions.
	 * @param DigestRepository     $digests     Digests.
	 * @param callable             $router      Router.
	 */
	public function __construct( JobRepository $jobs, Validator $validator, Prompt_Store $prompts, Job_Factory $factory, Orchestrator $orch, Stage_Registry $registry, Voice_Profile $voice, RunRepository $runs, DiscardRepository $discards, SuggestionRepository $suggestions, DigestRepository $digests, callable $router ) {
		$this->s      = array(
			'jobs'        => $jobs,
			'validator'   => $validator,
			'prompts'     => $prompts,
			'factory'     => $factory,
			'orch'        => $orch,
			'registry'    => $registry,
			'voice'       => $voice,
			'runs'        => $runs,
			'discards'    => $discards,
			'suggestions' => $suggestions,
			'digests'     => $digests,
		);
		$this->router = $router;
		$validator->register_semantic( Stage_Registry::PLAN, array( self::class, 'semantic' ) );
		$factory->register( Stage_Registry::PLAN, array( $this, 'page' ) );
	}

	/**
	 * Stage id.
	 *
	 * @return string
	 */
	public function stage(): string {
		return Stage_Registry::PLAN;
	}

	/**
	 * Expected seconds.
	 *
	 * @param array        $job Job.
	 * @param Step_Context $ctx Context.
	 * @return int
	 */
	public function expected_seconds( array $job, Step_Context $ctx ): int {
		$n = count( (array) ( $job['input_json']['ids'] ?? array() ) );
		return $this->s['registry']->expected_seconds( Stage_Registry::PLAN, self::estimate( $n ), (string) ( $job['provider'] ?? '' ) );
	}

	/**
	 * Input estimate (06 2.5).
	 *
	 * @param int $n Candidates.
	 * @return int
	 */
	public static function estimate( int $n ): int {
		return self::BASE_TOKENS + self::PER_CANDIDATE * max( 0, $n );
	}

	/**
	 * PIP-201 outcomes block (WP-16c): aggregate lines from OutcomeSummary, null below 3 outcomes.
	 *
	 * @param array $run Run.
	 * @return array|null
	 */
	public function outcomes_block( array $run ): ?array {
		unset( $run );
		$lines = ( new \BuddyBot\Advisor\Outcomes\OutcomeSummary( $this->s['suggestions'] ) )->lines();
		if ( array() === $lines ) {
			return null;
		}
		return array(
			'label'     => 'OUTCOMES',
			'text'      => implode( "\n", $lines ),
			'untrusted' => false,
		);
	}

	/**
	 * Candidate ids split into shards (PIP-008).
	 *
	 * @param string[] $ids Candidate ids in score order.
	 * @return array[]
	 */
	public static function shards( array $ids ): array {
		$cap = (int) ( Stage_Registry::budget( 'plan' )['input_cap'] ?? self::INPUT_CAP );
		if ( self::estimate( count( $ids ) ) <= $cap ) {
			return array( array_values( $ids ) );
		}
		return array_chunk( array_values( $ids ), self::SHARD_SIZE );
	}

	/**
	 * Job items for a run.
	 *
	 * @param array $run    Run.
	 * @param int   $offset Offset.
	 * @param int   $limit  Limit.
	 * @return array
	 */
	public function page( array $run, int $offset, int $limit ): array {
		unset( $limit );
		$none = array(
			'items' => array(),
			'next'  => 0,
		);
		if ( $offset > 0 || ! in_array( (string) ( $run['mode'] ?? '' ), array( 'analysis', 'post' ), true ) ) {
			return $none;
		}
		$fresh = $this->s['runs']->find( (int) $run['id'] );
		$stats = is_array( $fresh['stats_json'] ?? null ) ? $fresh['stats_json'] : array();
		$cands = is_array( $stats['candidates'] ?? null ) ? $stats['candidates'] : array();
		if ( array() === $cands ) {
			return $none;
		}
		$shards = self::shards( array_column( $cands, 'candidate_id' ) );
		$items  = array();
		$by_id  = array_column( $cands, null, 'candidate_id' );
		foreach ( $shards as $i => $ids ) {
			$hash_in = array();
			foreach ( $ids as $cid ) {
				$c = $by_id[ $cid ];
				unset( $c['candidate_id'] );
				$hash_in[] = array( $c, self::texts( (array) ( $stats['evidence'][ $cid ] ?? array() ) ) );
			}
			$items[] = array(
				'item_key'         => 1 === count( $shards ) ? 'plan:all' : 'plan:' . ( $i + 1 ),
				'item_type'        => 'plan',
				'item_id'          => 0,
				'input_json'       => array(
					'ids'   => $ids,
					'shard' => $i + 1,
					'of'    => count( $shards ),
				),
				'input_hash'       => Job_Factory::input_hash( Stage_Registry::PLAN, $hash_in ),
				'expected_seconds' => $this->s['registry']->expected_seconds( Stage_Registry::PLAN, self::estimate( count( $ids ) ) ),
				'exec_mode'        => 'sync',
			);
		}
		$this->s['jobs']->enqueue_many( (int) $run['id'], Stage_Registry::PLAN, $items );
		$p = call_user_func( $this->router, Tiers::ANALYSIS );
		if ( null !== $p ) {
			$this->s['jobs']->set_provider_for_stage( (int) $run['id'], Stage_Registry::PLAN, $p->id() );
		}
		$this->s['jobs']->set_max_attempts( (int) $run['id'], Stage_Registry::PLAN, Attempts::MAX );
		return array(
			'items' => $items,
			'next'  => 0,
		);
	}

	/**
	 * StageAdvancer seam.
	 *
	 * @param array  $run    Run.
	 * @param string $cursor Cursor.
	 * @param int    $limit  Limit.
	 * @return array
	 */
	public function next_items( array $run, string $cursor, int $limit ): array {
		$page = $this->s['factory']->items( $run, Stage_Registry::PLAN, (int) $cursor, $limit );
		return array(
			'items'  => $page['items'],
			'cursor' => '',
		);
	}

	/**
	 * One step.
	 *
	 * @param array        $job Job.
	 * @param Step_Context $ctx Context.
	 * @return Step_Result
	 */
	public function handle( array $job, Step_Context $ctx ): Step_Result {
		try {
			return $this->step( $job, $ctx );
		} catch ( \Throwable $e ) {
			return Step_Result::failed( 'internal', get_class( $e ) );
		}
	}

	/**
	 * Step body.
	 *
	 * @param array        $job Job.
	 * @param Step_Context $ctx Context.
	 * @return Step_Result
	 */
	private function step( array $job, Step_Context $ctx ): Step_Result {
		$this->ent = $ctx->entitlements();
		$run       = $this->s['runs']->find( $ctx->run_id() );
		$stats     = is_array( $run['stats_json'] ?? null ) ? $run['stats_json'] : array();
		$in        = is_array( $job['input_json'] ?? null ) ? $job['input_json'] : array();
		$all       = array_column( (array) ( $stats['candidates'] ?? array() ), null, 'candidate_id' );
		$ids       = array_values(
			array_filter(
				array_map( 'strval', (array) ( $in['ids'] ?? array() ) ),
				static function ( $id ) use ( $all ) {
					return isset( $all[ $id ] );
				}
			)
		);
		if ( array() === $ids ) {
			return Step_Result::skipped( 'no_candidates' );
		}
		$state = Attempts::state( $job );
		$used  = Attempts::used_after( $state );
		$trunc = in_array( 'truncation_retry', $used, true );
		$sent  = $trunc ? array_slice( $ids, 0, (int) ceil( count( $ids ) / 2 ) ) : $ids;
		$drop  = array_values( array_diff( $ids, $sent ) );

		if ( '' === $state['next'] ) {
			$prior = $this->s['factory']->reuse( Stage_Registry::PLAN, (string) ( $job['input_hash'] ?? '' ) );
			$res   = is_array( $prior['output_json']['result'] ?? null ) ? $prior['output_json']['result'] : null;
			if ( null !== $res && (int) ( $prior['id'] ?? 0 ) !== (int) ( $job['id'] ?? 0 ) ) {
				$res = self::remap( $res, (array) ( $prior['output_json']['order'] ?? array() ), $ids );
				$this->store_shard( $ctx->run_id(), (int) ( $in['shard'] ?? 1 ), (int) ( $in['of'] ?? 1 ), $res, array() );
				return Step_Result::succeeded(
					array(
						'result'      => $res,
						'order'       => $ids,
						'reused_from' => 'job:' . (int) $prior['id'],
					),
					self::usage( null )
				);
			}
		}

		$provider = call_user_func( $this->router, Tiers::ANALYSIS );
		if ( null === $provider ) {
			return Step_Result::failed( 'no_provider', 'No AI provider is set up.' );
		}
		$req   = $this->request( $job, $ctx, $stats, $sent, $state );
		$res   = $provider->complete( $req );
		$flags = Attempts::flags( $used ) + array( 'plan' => self::semantic_context( $stats, $sent ) );
		$out   = $this->s['validator']->check( Stage_Registry::PLAN, $res, $flags );
		$kind  = $out->kind();
		if ( in_array( $kind, array( Validation_Outcome::REPAIR, Validation_Outcome::TRUNCATION_RETRY ), true ) && ( (int) ( $job['attempts'] ?? 1 ) >= Attempts::MAX || ( Validation_Outcome::TRUNCATION_RETRY === $kind && $trunc ) ) ) {
			$kind = Validation_Outcome::FAIL;
		}
		switch ( $kind ) {
			case Validation_Outcome::ACCEPT:
				$data = $out->data();
				$skip = array();
				foreach ( $drop as $cid ) {
					$skip[] = array(
						'candidate_id' => $cid,
						'reason'       => self::NO_ROOM,
					);
				}
				$this->store_shard( $ctx->run_id(), (int) ( $in['shard'] ?? 1 ), (int) ( $in['of'] ?? 1 ), $data, $skip );
				return Step_Result::succeeded(
					array(
						'result' => $data,
						'order'  => $ids,
						'used'   => $used,
					),
					self::usage( $res )
				);
			case Validation_Outcome::REPAIR:
			case Validation_Outcome::TRUNCATION_RETRY:
				$this->s['jobs']->stash_attempt( (int) ( $job['id'] ?? 0 ), (string) ( $job['lease_token'] ?? '' ), Attempts::stash( $kind, $out->errors(), $used ), $res instanceof Result ? (string) $res->raw_text : '' );
				return Step_Result::retry( 0, Validation_Outcome::REPAIR === $kind ? 'validation_failed' : 'truncated' );
			case Validation_Outcome::TRANSIENT:
				return Step_Result::error( $out->error() );
			default:
				$this->s['orch']->logger()->warning(
					'The plan could not be created from the AI answer.',
					array(
						'channel' => 'pipeline',
						'code'    => 'AI-RUN-010',
						'run_id'  => $ctx->run_id(),
					)
				);
				$this->s['orch']->set_stat( $ctx->run_id(), 'plan_failed', true );
				return Step_Result::failed( 'validation_failed', 'The AI answer for the plan was not usable.' );
		}
	}

	/**
	 * Builds the plan request (06 7.1..7.3).
	 *
	 * @param array        $job   Job.
	 * @param Step_Context $ctx   Context.
	 * @param array        $stats Run stats.
	 * @param string[]     $ids   Candidate ids sent.
	 * @param array        $state Attempt state.
	 * @return Request
	 */
	public function request( array $job, Step_Context $ctx, array $stats, array $ids, array $state ): Request {
		$caps         = $this->caps( $ctx );
		$lang         = self::language();
		$dq           = (string) ( $stats['candidates_stats']['data_quality'] ?? 'full' );
		$sys          = $this->s['prompts']->system(
			'plan.v1',
			array(
				'language'      => $lang,
				'max_new_posts' => $caps['new'],
				'max_edits'     => $caps['edits'],
				'data_quality'  => $dq,
			)
		);
		$r            = new Request();
		$r->custom_id = 'j' . (int) ( $job['id'] ?? 0 );
		$r->stage     = 'plan';
		$r->tier      = Tiers::ANALYSIS;
		$r->system    = is_string( $sys ) ? $sys : '';
		$voice        = $this->s['voice']->render( 'default' );
		if ( '' !== $voice ) {
			$r->prefix_blocks[] = array(
				'label'     => 'VOICE_PROFILE',
				'text'      => $voice,
				'untrusted' => true,
			);
		}
		$r->prefix_blocks[] = array(
			'label'     => 'SITE_FACTS',
			'text'      => (string) wp_json_encode( $this->site_facts( $caps, $dq, $lang ) ),
			'untrusted' => false,
		);
		$all                = array_column( (array) ( $stats['candidates'] ?? array() ), null, 'candidate_id' );
		$targets            = array();
		$topics             = array();
		$level              = Digest_Stage::payload_level();
		foreach ( $ids as $cid ) {
			$c                = $all[ $cid ];
			$targets[]        = (int) $c['post_id'];
			$topics[]         = Fingerprinter::for_item(
				array(
					'action'        => 'new_post',
					'primary_query' => (string) $c['primary_query'],
				),
				$lang
			)['fp_topic'];
			$r->user_blocks[] = array(
				'label'   => 'CANDIDATES',
				'text'    => (string) wp_json_encode( $this->candidate_block( $c, (array) ( $stats['evidence'][ $cid ] ?? array() ), $level ) ),
				'post_id' => (int) $c['post_id'],
			);
		}
		$lines = array();
		foreach ( $this->s['discards']->recent_for_prompt( $targets, $topics, 20 ) as $d ) {
			$lines[] = (string) $d['title'] . ' — ' . (string) $d['reason_code'];
		}
		if ( array() !== $lines ) {
			$r->user_blocks[] = array(
				'label'     => 'DISCARDS',
				'text'      => implode( "\n", array_slice( $lines, 0, 20 ) ),
				'untrusted' => true,
			);
		}
		$outcomes = $this->outcomes_block( array() );
		if ( null !== $outcomes ) {
			$r->user_blocks[] = $outcomes;
		}
		$trunc                = 'truncation_retry' === $state['next'] || in_array( 'truncation_retry', $state['used'], true );
		$r->user_blocks[]     = array(
			'label'     => 'INSTRUCTION',
			'text'      => $this->s['prompts']->user_instruction( 'plan.v1' ) . ( $trunc ? "\n" . self::TRUNCATION_ADD : '' ),
			'untrusted' => false,
		);
		$r->json_schema       = Stage_Registry::schema( Stage_Registry::PLAN );
		$r->schema_name       = 'bbai_plan_v1';
		$r->max_output_tokens = (int) ( Stage_Registry::budget( 'plan' )['max_output_tokens'] ?? self::MAX_OUTPUT );
		$r->run_id            = $ctx->run_id();
		$r->job_id            = (int) ( $job['id'] ?? 0 );
		$r->run_state         = array( 'trigger_type' => (string) ( $ctx->run()['trigger_type'] ?? '' ) );
		$r->attempt           = max( 1, (int) ( $job['attempts'] ?? 1 ) );
		if ( 'repair' === $state['next'] ) {
			$r = Repair::request( $r, $state['errors'], $this->s['prompts']->user_instruction( Prompt_Store::REPAIR ) );
		}
		return $r;
	}

	/**
	 * One candidate as data (no post body; summary only at the excerpts payload level or above).
	 *
	 * @param array  $c     Candidate.
	 * @param array  $ev    Evidence.
	 * @param string $level Consent payload level.
	 * @return array
	 */
	private function candidate_block( array $c, array $ev, string $level ): array {
		$pid = (int) $c['post_id'];
		$out = array(
			'candidate_id'  => $c['candidate_id'],
			'kind'          => $c['kind'],
			'post_id'       => $pid,
			'title'         => $pid > 0 ? get_the_title( $pid ) : '',
			'url_path'      => $pid > 0 ? (string) wp_parse_url( (string) get_permalink( $pid ), PHP_URL_PATH ) : '',
			'primary_query' => $c['primary_query'],
			'queries'       => array_slice( (array) ( $c['query_cluster'] ?? array() ), 0, 8 ),
			'signals'       => $c['signals'],
			'metrics'       => array_filter(
				(array) $c['metrics'],
				static function ( $v ) {
					return null !== $v;
				}
			),
			'evidence'      => self::texts( $ev ),
			'protected'     => $c['protected'],
		);
		if ( $pid > 0 ) {
			$row = $this->s['digests']->find( $pid );
			$llm = is_array( $row['digest_json']['llm'] ?? null ) ? $row['digest_json']['llm'] : array();
			$d   = array(
				'topic'                 => (string) ( $llm['topic'] ?? '' ),
				'primary_keyword'       => (string) ( $llm['primary_keyword'] ?? '' ),
				'search_intent'         => (string) ( $llm['search_intent'] ?? '' ),
				'content_type'          => (string) ( $llm['content_type'] ?? '' ),
				'quality_flags'         => (array) ( $llm['quality_flags'] ?? array() ),
				'time_sensitive_claims' => (array) ( $llm['time_sensitive_claims'] ?? array() ),
				'word_count'            => (int) ( $row['word_count'] ?? 0 ),
			);
			if ( 'titles_urls_metrics' !== $level ) {
				$d['summary'] = mb_substr( (string) ( $llm['summary'] ?? '' ), 0, self::SUMMARY_CHARS );
			}
			$out['digest'] = $d;
		}
		$out['neighbours'] = array();
		foreach ( array_slice( (array) $c['neighbours'], 0, 8 ) as $nid ) {
			$nrow                = $this->s['digests']->find( (int) $nid );
			$nl                  = is_array( $nrow['digest_json']['llm'] ?? null ) ? $nrow['digest_json']['llm'] : array();
			$out['neighbours'][] = array(
				'id'              => (int) $nid,
				'title'           => get_the_title( (int) $nid ),
				'primary_keyword' => (string) ( $nl['primary_keyword'] ?? '' ),
				'intent'          => (string) ( $nl['search_intent'] ?? '' ),
			);
		}
		return $out;
	}

	/**
	 * Evidence as {key, text}.
	 *
	 * @param array $ev Evidence records.
	 * @return array
	 */
	private static function texts( array $ev ): array {
		$out = array();
		foreach ( $ev as $e ) {
			$out[] = array(
				'key'  => (string) ( $e['key'] ?? '' ),
				'text' => (string) ( $e['text'] ?? '' ),
			);
		}
		return $out;
	}

	/**
	 * SITE_FACTS data.
	 *
	 * @param array  $caps Caps.
	 * @param string $dq   Data quality.
	 * @param string $lang Language.
	 * @return array
	 */
	private function site_facts( array $caps, string $dq, string $lang ): array {
		$cats  = get_categories(
			array(
				'orderby' => 'count',
				'order'   => 'DESC',
				'number'  => 5,
			)
		);
		$count = wp_count_posts();
		return array(
			'site_name'      => get_bloginfo( 'name' ),
			'tagline'        => get_bloginfo( 'description' ),
			'post_count'     => isset( $count->publish ) ? (int) $count->publish : 0,
			'top_categories' => array_values(
				array_map(
					static function ( $c ) {
						return (string) $c->name;
					},
					is_array( $cats ) ? $cats : array()
				)
			),
			'language'       => $lang,
			'max_new_posts'  => $caps['new'],
			'max_edits'      => $caps['edits'],
			'data_quality'   => $dq,
			'sources'        => 'full' === $dq ? array( 'search console' ) : array( 'site content' ),
		);
	}

	/**
	 * Per-run caps: max_edits = suggestions_per_run, max_new_posts = new_posts_per_run (owner, 2026-12-18).
	 *
	 * @param Step_Context|null $ctx     Context.
	 * @param int               $log_run Run id for the one open-draft guard log row (0 = no log).
	 * @return array{new: int, edits: int}
	 */
	public function caps( ?Step_Context $ctx = null, int $log_run = 0 ): array {
		$ent   = null === $ctx ? $this->ent : $ctx->entitlements();
		$edits = self::DEFAULT_EDITS;
		$new   = max( 0, min( 10, (int) apply_filters( 'bbai_max_new_posts_per_run', (int) \BuddyBot\Advisor\Support\Settings::get( \BuddyBot\Advisor\Storage\Options::SET_MAX_NEW_POSTS, 5 ) ) ) );
		if ( null !== $ent ) {
			$e = $ent->limit( 'suggestions_per_run' );
			$n = $ent->limit( 'new_posts_per_run' );
			if ( is_int( $e ) && $e >= 0 ) {
				$edits = $e;
			}
			if ( is_int( $n ) && $n >= 0 ) {
				$new = min( $new, $n );
			}
		}
		$open = $new > 0 ? \BuddyBot\Advisor\Authoring\DisclosureMeta::open_ai_drafts() : 0; // WP-16a SUG-061 open-draft guard.
		if ( $new > 0 && $open >= max( 0, (int) apply_filters( 'bbai_max_open_ai_drafts', 15 ) ) ) {
			$new = 0;
			if ( $log_run > 0 ) {
				$this->s['orch']->logger()->info(
					'New-article suggestions paused: too many AI drafts are waiting for review.',
					array(
						'channel' => 'pipeline',
						'code'    => 'AI-SUG-014',
						'run_id'  => $log_run,
						'open'    => $open,
					)
				);
			}
		}
		return array(
			'new'   => $new,
			'edits' => $edits,
		);
	}

	/**
	 * Prompt language.
	 *
	 * @return string
	 */
	private static function language(): string {
		return (string) get_bloginfo( 'language' );
	}

	/**
	 * Semantic-check context for the sent candidates.
	 *
	 * @param array    $stats Run stats.
	 * @param string[] $ids   Sent ids.
	 * @return array
	 */
	public static function semantic_context( array $stats, array $ids ): array {
		$all = array_column( (array) ( $stats['candidates'] ?? array() ), null, 'candidate_id' );
		$out = array();
		$num = array();
		foreach ( $ids as $cid ) {
			$c = Candidate::make( $all[ $cid ] );
			if ( ! $c instanceof Candidate ) {
				continue;
			}
			$ev          = (array) ( $stats['evidence'][ $cid ] ?? array() );
			$allowed     = Evidence::allowed_numbers( $c, array( 'evidence' => $ev ) );
			$num         = array_merge( $num, $allowed );
			$out[ $cid ] = array(
				'post_id'  => $c->post_id(),
				'kind'     => $c->kind(),
				'involved' => array_merge( $c->involved(), $c->neighbours() ),
				'queries'  => array_map( array( self::class, 'norm' ), $c->queries() ),
				'keys'     => array_column( $ev, 'key' ),
				'allowed'  => $allowed,
			);
		}
		return array(
			'cands'   => $out,
			'allowed' => array_values( array_unique( $num, SORT_REGULAR ) ),
		);
	}

	/**
	 * Normalised query for membership checks.
	 *
	 * @param string $q Query.
	 * @return string
	 */
	public static function norm( string $q ): string {
		return trim( (string) preg_replace( '/\s+/u', ' ', mb_strtolower( $q ) ) );
	}

	/**
	 * PIP-070 / PIP-072 semantic rules.
	 *
	 * @param array $data Schema-valid plan.
	 * @param array $ctx  Validator context (`plan` from semantic_context()).
	 * @return array{data: array, errors: array}
	 */
	public static function semantic( array $data, array $ctx = array() ): array {
		$p      = (array) ( $ctx['plan'] ?? array() );
		$cands  = (array) ( $p['cands'] ?? array() );
		$errors = array();
		$seen   = array();
		$prios  = array();
		foreach ( (array) ( $data['opportunities'] ?? array() ) as $i => $o ) {
			$path = '$.opportunities[' . $i . ']';
			$cid  = (string) ( $o['candidate_id'] ?? '' );
			if ( ! isset( $cands[ $cid ] ) || isset( $seen[ $cid ] ) ) {
				$errors[] = Validator::error( $path . '.candidate_id', isset( $seen[ $cid ] ) ? 'duplicate' : 'unknown_id', $cid );
				continue;
			}
			$seen[ $cid ] = true;
			$c            = $cands[ $cid ];
			$act          = (string) $o['action'];
			$tgt          = (int) $o['target_post_id'];
			if ( 'ignore' !== $act ) {
				if ( 'new_post' === $act && 0 !== $tgt ) {
					$errors[] = Validator::error( $path . '.target_post_id', 'new_post_target', (string) $tgt );
				} elseif ( 'new_post' !== $act && $tgt !== $c['post_id'] && ! in_array( $tgt, $c['involved'], true ) ) {
					$errors[] = Validator::error( $path . '.target_post_id', 'unknown_post', (string) $tgt );
				}
				if ( 'merge' === $act && ! in_array( (int) $o['merge_into_post_id'], array_merge( array( $c['post_id'] ), $c['involved'] ), true ) ) {
					$errors[] = Validator::error( $path . '.merge_into_post_id', 'unknown_post', (string) $o['merge_into_post_id'] );
				}
				if ( isset( $prios[ (int) $o['priority'] ] ) ) {
					$errors[] = Validator::error( $path . '.priority', 'duplicate', (string) $o['priority'] );
				}
				$prios[ (int) $o['priority'] ] = true;
				if ( array() === (array) $o['evidence_refs'] ) {
					$errors[] = Validator::error( $path . '.evidence_refs', 'min_items', '0' );
				}
			}
			$queries = $c['queries'];
			foreach ( array_merge( array( (string) $o['primary_query'] ), (array) $o['secondary_queries'] ) as $q ) {
				if ( '' !== trim( $q ) && array() !== $queries && ! in_array( self::norm( $q ), $queries, true ) ) {
					$errors[] = Validator::error( $path . '.primary_query', 'unknown_query', $q );
				}
			}
			foreach ( (array) $o['evidence_refs'] as $k ) {
				if ( ! in_array( (string) $k, $c['keys'], true ) ) {
					$errors[] = Validator::error( $path . '.evidence_refs', 'unknown_key', (string) $k );
				}
			}
			foreach ( (array) $o['overlap_post_ids'] as $pid ) {
				if ( ! Eligibility::allowed( (int) $pid ) ) {
					$errors[] = Validator::error( $path . '.overlap_post_ids', 'not_eligible', (string) $pid );
				}
			}
			if ( 'ignore' !== $act ) {
				$bad = Evidence::unknown_numbers( (string) $o['rationale'], $c['allowed'] );
				if ( array() !== $bad ) {
					$errors[] = Validator::error( $path . '.rationale', 'number_not_in_evidence', $bad[0] );
				}
				if ( ! preg_match_all( '/\[(E\d+)\]/', (string) $o['rationale'], $m ) || array() === array_intersect( $m[1], $c['keys'] ) ) {
					$errors[] = Validator::error( $path . '.rationale', 'no_evidence_ref', '' );
				}
			}
		}
		foreach ( array_keys( $cands ) as $cid ) {
			if ( ! isset( $seen[ $cid ] ) ) {
				$errors[] = Validator::error( '$.opportunities', 'missing_id', (string) $cid );
			}
		}
		$bad = Evidence::unknown_numbers( (string) ( $data['admin_summary'] ?? '' ), (array) ( $p['allowed'] ?? array() ) );
		if ( array() !== $bad ) {
			$errors[] = Validator::error( '$.admin_summary', 'number_not_in_evidence', $bad[0] );
		}
		return array(
			'data'   => $data,
			'errors' => $errors,
		);
	}

	/**
	 * Re-labels a reused result to this run's candidate ids (same order, same content hash).
	 *
	 * @param array    $res   Result.
	 * @param string[] $old   Old order.
	 * @param string[] $now   New order.
	 * @return array
	 */
	private static function remap( array $res, array $old, array $now ): array {
		$map = array();
		foreach ( array_values( $old ) as $i => $id ) {
			if ( isset( $now[ $i ] ) ) {
				$map[ (string) $id ] = $now[ $i ];
			}
		}
		foreach ( (array) ( $res['opportunities'] ?? array() ) as $i => $o ) {
			$res['opportunities'][ $i ]['candidate_id'] = $map[ (string) $o['candidate_id'] ] ?? $o['candidate_id'];
		}
		return $res;
	}

	/**
	 * Stores one shard and rebuilds the merged plan when every shard is in.
	 *
	 * @param int   $run_id Run.
	 * @param int   $shard  Shard number.
	 * @param int   $of     Shard count.
	 * @param array $data   Validated result.
	 * @param array $skip   Dropped candidates.
	 * @return void
	 */
	private function store_shard( int $run_id, int $shard, int $of, array $data, array $skip ): void {
		$run              = $this->s['runs']->find( $run_id );
		$stats            = is_array( $run['stats_json'] ?? null ) ? $run['stats_json'] : array();
		$shards           = is_array( $stats['plan_shards'] ?? null ) ? $stats['plan_shards'] : array();
		$shards[ $shard ] = array(
			'data' => $data,
			'skip' => $skip,
		);
		$this->s['runs']->merge_stats( $run_id, array( 'plan_shards' => $shards ) );
		if ( count( $shards ) < $of ) {
			return;
		}
		ksort( $shards );
		$plan = $this->postprocess( $run_id, $stats, $shards );
		$this->s['runs']->merge_stats(
			$run_id,
			array(
				'plan'              => $plan,
				'blocked_by_memory' => (int) ( $stats['blocked_by_memory'] ?? 0 ) + (int) $plan['blocked_by_memory'],
				'capped_new_posts'  => (int) $plan['capped_new_posts'],
			)
		);
		do_action( 'bbai_plan_ready', $run_id, count( $plan['items'] ) );
	}

	/**
	 * Merge + PHP post-processing (PIP-071, PIP-073, guards, fingerprints, discard place 2).
	 *
	 * @param int   $run_id Run.
	 * @param array $stats  Run stats.
	 * @param array $shards Shards in order.
	 * @return array
	 */
	public function postprocess( int $run_id, array $stats, array $shards ): array {
		$items    = array();
		$findings = array();
		$skipped  = array();
		$summary  = '';
		$inject   = false;
		$lang     = self::language();
		foreach ( $shards as $n => $sh ) {
			$data    = (array) $sh['data'];
			$summary = '' === $summary ? (string) ( $data['admin_summary'] ?? '' ) : $summary;
			$inject  = $inject || ! empty( $data['injection_suspected'] );
			foreach ( (array) ( $data['cannibalisation_findings'] ?? array() ) as $f ) {
				$findings[] = $f;
			}
			foreach ( (array) ( $data['opportunities'] ?? array() ) as $o ) {
				$o['shard']       = (int) $n;
				$o['guard_flags'] = array();
				$items[]          = $o;
			}
			$skipped = array_merge( $skipped, (array) $sh['skip'] );
		}
		usort(
			$items,
			static function ( $a, $b ) {
				$c = $a['shard'] <=> $b['shard'];
				$x = ( 'ignore' === $a['action'] ? 1 : 0 ) <=> ( 'ignore' === $b['action'] ? 1 : 0 );
				return 0 !== $c ? $c : ( 0 !== $x ? $x : (int) $a['priority'] <=> (int) $b['priority'] );
			}
		);
		$prio = 0;
		foreach ( $items as $i => $it ) {
			$items[ $i ]['priority'] = 'ignore' === $it['action'] ? 0 : ++$prio;
			unset( $items[ $i ]['shard'] );
		}

		// PIP-071 caps.
		$caps   = $this->caps( null, $run_id );
		$capped = 0;
		$news   = 0;
		$edits  = 0;
		foreach ( $items as $i => $it ) {
			if ( 'new_post' === $it['action'] ) {
				if ( ++$news > $caps['new'] ) {
					$items[ $i ]['action']      = 'ignore';
					$items[ $i ]['skip_reason'] = 'per-run new post limit';
					++$capped;
				}
			} elseif ( in_array( $it['action'], array( 'edit', 'merge', 'meta_only' ), true ) && ++$edits > $caps['edits'] ) {
				$items[ $i ]['action']      = 'ignore';
				$items[ $i ]['skip_reason'] = 'per-run edit limit';
			}
		}

		// PIP-073 new-post sanity.
		foreach ( $items as $i => $it ) {
			if ( 'new_post' !== $it['action'] ) {
				continue;
			}
			foreach ( (array) $it['overlap_post_ids'] as $pid ) {
				$row = $this->s['digests']->find( (int) $pid );
				if ( (string) ( $row['digest_json']['llm']['search_intent'] ?? '' ) === (string) $it['search_intent'] ) {
					$items[ $i ]['needs_duplicate_review'] = true;
				}
			}
		}

		// PIP-202 inheritance and SUG-178 sensitive new-post block (WP-16d).
		foreach ( $items as $i => $it ) {
			if ( 'new_post' !== $it['action'] ) {
				continue;
			}
			$topics = array();
			foreach ( (array) ( $it['overlap_post_ids'] ?? array() ) as $pid ) {
				$topics[] = SensitiveTopicRules::of_digest( $this->s['digests']->find( (int) $pid ) );
			}
			$items[ $i ]['sensitive_topic'] = SensitiveTopicRules::inherit( $topics );
			if ( ! SensitiveTopicRules::new_post_allowed( $items[ $i ]['sensitive_topic'] ) ) {
				$items[ $i ]['action']      = 'ignore';
				$items[ $i ]['skip_reason'] = 'sensitive_new_post_blocked';
				$this->s['orch']->logger()->info(
					'A new-article suggestion on a sensitive topic was skipped because the setting is off.',
					array(
						'channel' => 'pipeline',
						'code'    => 'AI-SUG-016',
						'run_id'  => $run_id,
						'topic'   => $items[ $i ]['sensitive_topic'],
					)
				);
			}
		}

		// Guards.
		$w     = new Window_Aggregator();
		$flags = array();
		foreach ( array(
			'scaled'    => new Scaled_Content_Guard( $this->s['suggestions'], $this->s['runs'] ),
			'cannibal'  => new Cannibalisation_Guard( Candidate_Builder::pairs_reader( $w ), array( self::class, 'titles' ) ),
			'protected' => new Protected_Page_Guard( Candidate_Builder::clicks_reader( $w ) ),
		) as $k => $g ) {
			$res         = $g->apply(
				$items,
				array(
					'now_gmt' => Clock::now_gmt(),
					'run_id'  => $run_id,
					'lang'    => $lang,
				)
			);
			$items       = $res['items'];
			$flags[ $k ] = $res['flags'];
		}

		// Fingerprints and discard place 2.
		$matcher = new Discard_Matcher( $this->s['discards'] );
		$blocked = 0;
		$out     = array();
		foreach ( $items as $it ) {
			$fp = Fingerprinter::for_item( $it, $lang );
			if ( 'ignore' !== $it['action'] && null !== $matcher->blocks( $fp, (int) $it['target_post_id'], $fp['type'], $lang ) ) {
				++$blocked;
				continue;
			}
			unset( $fp['type'] );
			$it = $it + $fp;
			if ( $inject && (int) $it['target_post_id'] > 0 ) {
				$it['needs_review_injection'] = true;
			}
			$out[] = $it;
		}
		if ( $inject ) {
			$this->s['orch']->logger()->warning(
				'The plan answer may contain instructions aimed at AI; affected items are marked for review.',
				array(
					'channel' => 'pipeline',
					'code'    => 'AI-RUN-011',
					'run_id'  => $run_id,
				)
			);
		}
		return array(
			'admin_summary'            => $summary,
			'cannibalisation_findings' => array_slice( $findings, 0, self::MAX_FINDINGS ),
			'items'                    => $out,
			'skipped'                  => $skipped,
			'blocked_by_memory'        => $blocked,
			'capped_new_posts'         => $capped + (int) ( $flags['scaled']['weekly_capped'] ?? 0 ),
			'data_quality'             => (string) ( $stats['candidates_stats']['data_quality'] ?? 'full' ),
			'injection_suspected'      => $inject,
			'guards'                   => $flags,
		);
	}

	/**
	 * Published titles (post id => title), at most 5,000.
	 *
	 * @return array
	 */
	public static function titles(): array {
		$out = array();
		for ( $page = 1; $page <= 50; $page++ ) {
			$ids = get_posts(
				array(
					'post_type'      => Eligibility::post_types(),
					'post_status'    => 'publish',
					'fields'         => 'ids',
					'posts_per_page' => 100,
					'paged'          => $page,
					'orderby'        => 'ID',
					'order'          => 'ASC',
					'no_found_rows'  => true,
				)
			);
			if ( array() === $ids ) {
				break;
			}
			foreach ( $ids as $id ) {
				$out[ (int) $id ] = get_the_title( (int) $id );
			}
		}
		return $out;
	}

	/**
	 * Usage of a result.
	 *
	 * @param mixed $res Result.
	 * @return array
	 */
	private static function usage( $res ): array {
		if ( ! $res instanceof Result || null === $res->usage ) {
			return array(
				'tokens_in'   => 0,
				'tokens_out'  => 0,
				'cost_micros' => $res instanceof Result ? (int) $res->cost_micros : 0,
			);
		}
		return array(
			'tokens_in'   => $res->usage->prompt_tokens(),
			'tokens_out'  => $res->usage->output,
			'cost_micros' => (int) $res->cost_micros,
		);
	}

	/**
	 * Shards are planned up front by the input estimate (page()); no runtime split.
	 *
	 * @param array        $job Job.
	 * @param Step_Context $ctx Context.
	 * @return array
	 */
	public function split( array $job, Step_Context $ctx ): array {
		return array();
	}

	/**
	 * Plan is always sync (D-089).
	 *
	 * @param array        $job Job.
	 * @param Step_Context $ctx Context.
	 * @return Request|null
	 */
	public function batch_request( array $job, Step_Context $ctx ): ?Request {
		return null;
	}
}
