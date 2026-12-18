<?php
/**
 * `profile` job stage: the site voice profile per language (SRS 06 PIP-050..056; A-13a-3).
 *
 * @package BuddyBot\Advisor
 */

namespace BuddyBot\Advisor\Pipeline\Stages;

use BuddyBot\Advisor\Contracts\StepHandler;
use BuddyBot\Advisor\Jobs\Step_Context;
use BuddyBot\Advisor\Jobs\Step_Result;
use BuddyBot\Advisor\Pipeline\Attempts;
use BuddyBot\Advisor\Pipeline\Job_Factory;
use BuddyBot\Advisor\Pipeline\Orchestrator;
use BuddyBot\Advisor\Pipeline\Prompt_Store;
use BuddyBot\Advisor\Pipeline\Repair;
use BuddyBot\Advisor\Pipeline\Stage_Registry;
use BuddyBot\Advisor\Pipeline\Validation_Outcome;
use BuddyBot\Advisor\Pipeline\Validator;
use BuddyBot\Advisor\Pipeline\Voice_Profile;
use BuddyBot\Advisor\Pipeline\Voice_Sampler;
use BuddyBot\Advisor\Providers\Request;
use BuddyBot\Advisor\Providers\Result;
use BuddyBot\Advisor\Providers\Tiers;
use BuddyBot\Advisor\Storage\Repository\JobRepository;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Item `voice:<lang>` for each language needing a profile (PIP-053). Send mode
 * `titles_urls_metrics` or fewer than 3 sample posts -> PHP-only profile without a call. Otherwise
 * one ANALYSIS call per step (request stage `voice`); repair and truncation retry as later steps;
 * a validation failure after repair falls back to the PHP-only profile and the job succeeds.
 */
final class Voice_Stage implements StepHandler {

	public const MIN_POSTS      = 3;
	public const TRUNCATION_ADD = 'Keep preferred_terms to at most 5 items and structure_habits to at most 3.';
	public const URL_RE         = '#(https?://|www\.)#i';

	/**
	 * Services.
	 *
	 * @var array
	 */
	private array $s;

	/**
	 * Provider lookup: fn( string $tier ): ?AiProvider.
	 *
	 * @var callable
	 */
	private $router;

	/**
	 * Constructor.
	 *
	 * @param JobRepository  $jobs      Jobs.
	 * @param Validator      $validator Validator.
	 * @param Prompt_Store   $prompts   Prompts.
	 * @param Job_Factory    $factory   Job factory.
	 * @param Orchestrator   $orch      Orchestrator.
	 * @param Stage_Registry $registry  Registry.
	 * @param Voice_Profile  $profile   Profile storage.
	 * @param Voice_Sampler  $sampler   Sampler.
	 * @param callable       $router    fn( string $tier ): ?AiProvider.
	 */
	public function __construct( JobRepository $jobs, Validator $validator, Prompt_Store $prompts, Job_Factory $factory, Orchestrator $orch, Stage_Registry $registry, Voice_Profile $profile, Voice_Sampler $sampler, callable $router ) {
		$this->s      = array(
			'jobs'      => $jobs,
			'validator' => $validator,
			'prompts'   => $prompts,
			'factory'   => $factory,
			'orch'      => $orch,
			'registry'  => $registry,
			'profile'   => $profile,
			'sampler'   => $sampler,
		);
		$this->router = $router;
		$validator->register_semantic( Stage_Registry::PROFILE, array( self::class, 'semantic' ) );
		$factory->register( Stage_Registry::PROFILE, array( $this, 'page' ) );
	}

	/**
	 * Stage.
	 *
	 * @return string
	 */
	public function stage(): string {
		return Stage_Registry::PROFILE;
	}

	/**
	 * Expected seconds.
	 *
	 * @param array        $job Job.
	 * @param Step_Context $ctx Context.
	 * @return int
	 */
	public function expected_seconds( array $job, Step_Context $ctx ): int {
		return $this->s['registry']->expected_seconds( Stage_Registry::PROFILE, 4000, (string) ( $job['provider'] ?? '' ) );
	}

	/**
	 * Semantic check (PIP-054): rules without URLs or `<<<`; preferred terms must appear in an
	 * excerpt (others dropped); avoid_phrases lower-cased and deduplicated.
	 *
	 * @param array $data Data.
	 * @param array $ctx  Context (excerpts: string[]).
	 * @return array{data:array,errors:array}
	 */
	public static function semantic( array $data, array $ctx = array() ): array {
		$errors = array();
		foreach ( array( 'do_rules', 'dont_rules' ) as $k ) {
			foreach ( (array) ( $data[ $k ] ?? array() ) as $i => $rule ) {
				if ( 1 === preg_match( self::URL_RE, (string) $rule ) || false !== strpos( (string) $rule, '<<<' ) ) {
					$errors[] = Validator::error( '$.' . $k . '[' . $i . ']', 'no_url', (string) $rule );
				}
			}
		}
		$hay = mb_strtolower( implode( "\n", array_map( 'strval', (array) ( $ctx['excerpts'] ?? array() ) ) ) );
		if ( isset( $ctx['excerpts'] ) ) {
			$data['preferred_terms'] = array_values(
				array_filter(
					(array) ( $data['preferred_terms'] ?? array() ),
					static function ( $t ) use ( $hay ) {
						$term = mb_strtolower( trim( (string) ( $t['term'] ?? '' ) ) );
						return '' !== $term && false !== mb_strpos( $hay, $term );
					}
				)
			);
		}
		$data['avoid_phrases'] = array_values( array_unique( array_map( 'mb_strtolower', array_map( 'strval', (array) ( $data['avoid_phrases'] ?? array() ) ) ) ) );
		return array(
			'data'   => $data,
			'errors' => $errors,
		);
	}

	/**
	 * Job_Factory page: one item per language needing a profile (analysis runs only).
	 *
	 * @param array $run    Run.
	 * @param int   $offset Offset.
	 * @param int   $limit  Limit.
	 * @return array{items:array[],next:int}
	 */
	public function page( array $run, int $offset, int $limit ): array {
		unset( $limit );
		$none = array(
			'items' => array(),
			'next'  => 0,
		);
		if ( 'analysis' !== (string) ( $run['mode'] ?? '' ) || $offset > 0 ) {
			return $none;
		}
		$items = array();
		foreach ( $this->s['sampler']->languages() as $lang ) {
			if ( ! $this->s['profile']->needs_refresh( $lang ) ) {
				continue;
			}
			$cands   = $this->s['sampler']->candidates( $lang );
			$items[] = array(
				'item_key'         => 'voice:' . $lang,
				'item_type'        => 'voice',
				'item_id'          => 0,
				'input_json'       => array( 'lang' => $lang ),
				'input_hash'       => Job_Factory::input_hash( Stage_Registry::PROFILE, array( $lang, $cands ) ),
				'expected_seconds' => $this->s['registry']->expected_seconds( Stage_Registry::PROFILE, 4000 ),
				'exec_mode'        => 'sync',
			);
		}
		if ( array() === $items ) {
			$this->s['orch']->set_stat( (int) $run['id'], 'voice', 'skipped' );
			return $none;
		}
		$this->s['jobs']->enqueue_many( (int) $run['id'], Stage_Registry::PROFILE, $items );
		$p = call_user_func( $this->router, Tiers::ANALYSIS );
		if ( null !== $p ) {
			$this->s['jobs']->set_provider_for_stage( (int) $run['id'], Stage_Registry::PROFILE, $p->id() );
		}
		$this->s['jobs']->set_max_attempts( (int) $run['id'], Stage_Registry::PROFILE, Attempts::MAX );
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
		$page = $this->s['factory']->items( $run, Stage_Registry::PROFILE, (int) $cursor, $limit );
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
		$in     = is_array( $job['input_json'] ?? null ) ? $job['input_json'] : array();
		$lang   = (string) ( $in['lang'] ?? 'default' );
		$sample = $this->s['sampler']->pick( $lang );
		if ( 'titles_urls_metrics' === Digest_Stage::payload_level() || count( $sample['post_ids'] ) < self::MIN_POSTS ) {
			return $this->fallback( $ctx, $lang, $sample, count( $sample['post_ids'] ) < self::MIN_POSTS ? 'too_few_posts' : 'send_mode', array() );
		}
		$provider = call_user_func( $this->router, Tiers::ANALYSIS );
		if ( null === $provider ) {
			return Step_Result::failed( 'no_provider', 'No AI provider is set up.' );
		}
		$state   = Attempts::state( $job );
		$res     = $provider->complete( $this->request( $job, $ctx, $sample, $state ) );
		$used    = Attempts::used_after( $state );
		$flags   = Attempts::flags( $used ) + array( 'excerpts' => array_column( $sample['excerpts'], 'text' ) );
		$outcome = $this->s['validator']->check( Stage_Registry::PROFILE, $res, $flags );
		return $this->settle( $job, $ctx, $lang, $sample, $outcome, $res, $used );
	}

	/**
	 * Builds the request (normal, truncation retry or repair).
	 *
	 * @param array        $job    Job.
	 * @param Step_Context $ctx    Context.
	 * @param array        $sample Sample.
	 * @param array        $state  Attempt state.
	 * @return Request
	 */
	public function request( array $job, Step_Context $ctx, array $sample, array $state ): Request {
		$sys          = $this->s['prompts']->system( 'voice.v1', array( 'language' => (string) $sample['language'] ) );
		$trunc        = 'truncation_retry' === $state['next'] || in_array( 'truncation_retry', $state['used'], true );
		$r            = new Request();
		$r->custom_id = 'j' . (int) ( $job['id'] ?? 0 );
		$r->stage     = 'voice';
		$r->tier      = Tiers::ANALYSIS;
		$r->system    = is_string( $sys ) ? $sys : '';
		foreach ( $sample['excerpts'] as $e ) {
			$r->user_blocks[] = array(
				'label'   => 'EXCERPTS',
				'text'    => '[' . $e['id'] . '] (' . (int) $e['words'] . " words)\n" . $e['text'],
				'post_id' => (int) $e['post_id'],
			);
		}
		$r->user_blocks[]     = array(
			'label'     => 'METRICS',
			'text'      => (string) wp_json_encode( $sample['stats'] ),
			'untrusted' => false,
		);
		$r->user_blocks[]     = array(
			'label'     => 'INSTRUCTION',
			'text'      => $this->s['prompts']->user_instruction( 'voice.v1' ) . ( $trunc ? "\n" . self::TRUNCATION_ADD : '' ),
			'untrusted' => false,
		);
		$r->json_schema       = Stage_Registry::schema( Stage_Registry::PROFILE );
		$r->schema_name       = 'dpwap_voice_v1';
		$r->max_output_tokens = (int) ( Stage_Registry::budget( 'voice' )['max_output_tokens'] ?? 1800 );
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
	 * Applies a validation outcome.
	 *
	 * @param array              $job    Job.
	 * @param Step_Context       $ctx    Context.
	 * @param string             $lang   Language.
	 * @param array              $sample Sample.
	 * @param Validation_Outcome $o      Outcome.
	 * @param mixed              $res    Result|WP_Error.
	 * @param string[]           $used   Used actions.
	 * @return Step_Result
	 */
	private function settle( array $job, Step_Context $ctx, string $lang, array $sample, Validation_Outcome $o, $res, array $used ): Step_Result {
		$usage = self::usage( $res );
		$kind  = $o->kind();
		if ( in_array( $kind, array( Validation_Outcome::REPAIR, Validation_Outcome::TRUNCATION_RETRY ), true ) && (int) ( $job['attempts'] ?? 1 ) >= Attempts::MAX ) {
			$kind = Validation_Outcome::FAIL;
		}
		switch ( $kind ) {
			case Validation_Outcome::ACCEPT:
				$rec = $this->s['profile']->save_detected( $lang, $o->data(), $sample, 'model' );
				$this->s['orch']->set_stat( $ctx->run_id(), 'voice', 'model' );
				$this->s['orch']->logger()->info(
					'Your site\'s voice profile was refreshed.',
					array(
						'channel' => 'pipeline',
						'run_id'  => $ctx->run_id(),
						'version' => $rec['version'],
					)
				);
				return Step_Result::succeeded(
					array(
						'result' => array(
							'source'  => 'model',
							'version' => $rec['version'],
						),
						'used'   => $used,
					),
					$usage
				);
			case Validation_Outcome::REPAIR:
			case Validation_Outcome::TRUNCATION_RETRY:
				$this->s['jobs']->stash_attempt( (int) ( $job['id'] ?? 0 ), (string) ( $job['lease_token'] ?? '' ), Attempts::stash( $kind, $o->errors(), $used ), $res instanceof Result ? (string) $res->raw_text : '' );
				return Step_Result::retry( 0, Validation_Outcome::REPAIR === $kind ? 'validation_failed' : 'truncated' );
			case Validation_Outcome::TRANSIENT:
				return Step_Result::error( $o->error() );
			default:
				return $this->fallback( $ctx, $lang, $sample, 'validation_failed', $usage );
		}
	}

	/**
	 * PHP-only profile; the job succeeds (PIP-054).
	 *
	 * @param Step_Context $ctx    Context.
	 * @param string       $lang   Language.
	 * @param array        $sample Sample.
	 * @param string       $why    Reason.
	 * @param array        $usage  Usage of a failed call.
	 * @return Step_Result
	 */
	private function fallback( Step_Context $ctx, string $lang, array $sample, string $why, array $usage ): Step_Result {
		$rec = $this->s['profile']->php_only( $lang, $sample );
		$this->s['orch']->set_stat( $ctx->run_id(), 'voice', 'php_only' );
		if ( 'validation_failed' === $why ) {
			$this->s['orch']->logger()->warning(
				'Voice profile could not be detected; using measured style only.',
				array(
					'channel' => 'pipeline',
					'run_id'  => $ctx->run_id(),
				)
			);
		}
		return Step_Result::succeeded(
			array(
				'result' => array(
					'source'  => 'php_only',
					'reason'  => $why,
					'version' => $rec['version'],
				),
			),
			array() === $usage ? array(
				'tokens_in'   => 0,
				'tokens_out'  => 0,
				'cost_micros' => 0,
			) : $usage
		);
	}

	/**
	 * Usage of a result.
	 *
	 * @param mixed $res Result|WP_Error.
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
	 * No split rule.
	 *
	 * @param array        $job Job.
	 * @param Step_Context $ctx Context.
	 * @return array
	 */
	public function split( array $job, Step_Context $ctx ): array {
		return array();
	}

	/**
	 * Voice is never batched (Exec_Mode::BATCH_STAGE is digest only).
	 *
	 * @param array        $job Job.
	 * @param Step_Context $ctx Context.
	 * @return Request|null
	 */
	public function batch_request( array $job, Step_Context $ctx ): ?Request {
		return null;
	}
}
