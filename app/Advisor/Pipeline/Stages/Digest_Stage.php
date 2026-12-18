<?php
/**
 * `digest` stage: one cached digest per post (SRS 06 PIP-040..046; SRS 03 DAT-030..034, DAT-072).
 *
 * @package BuddyBot\Advisor
 */

namespace BuddyBot\Advisor\Pipeline\Stages;

use BuddyBot\Advisor\Contracts\StepHandler;
use BuddyBot\Advisor\Http\ConsentGate;
use BuddyBot\Advisor\Jobs\Backoff;
use BuddyBot\Advisor\Jobs\Step_Context;
use BuddyBot\Advisor\Jobs\Step_Result;
use BuddyBot\Advisor\Pipeline\Attempts;
use BuddyBot\Advisor\Pipeline\Block_Index;
use BuddyBot\Advisor\Pipeline\Builder_Detector;
use BuddyBot\Advisor\Pipeline\Collector;
use BuddyBot\Advisor\Pipeline\Digest_Facts;
use BuddyBot\Advisor\Pipeline\Eligibility;
use BuddyBot\Advisor\Pipeline\Job_Factory;
use BuddyBot\Advisor\Pipeline\Language;
use BuddyBot\Advisor\Pipeline\Orchestrator;
use BuddyBot\Advisor\Pipeline\Prompt_Store;
use BuddyBot\Advisor\Pipeline\Repair;
use BuddyBot\Advisor\Pipeline\Stage_Registry;
use BuddyBot\Advisor\Pipeline\Text_Extractor;
use BuddyBot\Advisor\Pipeline\Validation_Outcome;
use BuddyBot\Advisor\Pipeline\Validator;
use BuddyBot\Advisor\Providers\Request;
use BuddyBot\Advisor\Providers\Result;
use BuddyBot\Advisor\Providers\Tiers;
use BuddyBot\Advisor\Storage\Options;
use BuddyBot\Advisor\Storage\Repository\DigestRepository;
use BuddyBot\Advisor\Storage\Repository\JobRepository;
use BuddyBot\Advisor\Support\Clock;
use BuddyBot\Advisor\Support\Hasher;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Cache order: fresh row with the same key -> no job; same key on another post -> copy at zero cost
 * (DAT-033); same input_hash succeeded in any run -> reuse (PIP-002). Otherwise one provider call
 * per step; repair and truncation retry are later steps of the same job (A-13a-5). Batch results
 * arrive through Step_Context::batch_result() and are validated like a sync Result (D-093).
 */
final class Digest_Stage implements StepHandler {

	public const MAX_TOKENS     = 700;
	public const TRUNCATION_ADD = 'Keep summary under 60 words and secondary_keywords under 4.';
	public const SUMMARY_WORDS  = 120;
	public const META_CHARS     = 320;
	public const MIN_BODY_WORDS = 50;
	public const LANG_RE        = '/^[a-z]{2,3}(-[A-Za-z0-9]{2,8})?$/';

	/**
	 * Services: digests, jobs, validator, prompts, factory, orchestrator, registry.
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
	 * @param DigestRepository $digests  Digests.
	 * @param JobRepository    $jobs     Jobs.
	 * @param Validator        $validator Validator.
	 * @param Prompt_Store     $prompts  Prompts.
	 * @param Job_Factory      $factory  Job factory.
	 * @param Orchestrator     $orch     Orchestrator.
	 * @param Stage_Registry   $registry Registry.
	 * @param callable         $router   fn( string $tier ): ?AiProvider.
	 */
	public function __construct( DigestRepository $digests, JobRepository $jobs, Validator $validator, Prompt_Store $prompts, Job_Factory $factory, Orchestrator $orch, Stage_Registry $registry, callable $router ) {
		$this->s      = array(
			'digests'   => $digests,
			'jobs'      => $jobs,
			'validator' => $validator,
			'prompts'   => $prompts,
			'factory'   => $factory,
			'orch'      => $orch,
			'registry'  => $registry,
		);
		$this->router = $router;
		$validator->register_semantic( 'digest', array( self::class, 'semantic' ) );
		$factory->register( 'digest', array( $this, 'page' ) );
	}

	/**
	 * Stage.
	 *
	 * @return string
	 */
	public function stage(): string {
		return 'digest';
	}

	/**
	 * Expected seconds (registry budget; input estimate from the stored item).
	 *
	 * @param array        $job Job.
	 * @param Step_Context $ctx Context.
	 * @return int
	 */
	public function expected_seconds( array $job, Step_Context $ctx ): int {
		$in = is_array( $job['input_json'] ?? null ) ? $job['input_json'] : array();
		return $this->s['registry']->expected_seconds( 'digest', (int) ( $in['tokens'] ?? 0 ), (string) ( $job['provider'] ?? '' ) );
	}

	/**
	 * Semantic check (PIP-042): primary keyword, language tag, quality flags default.
	 *
	 * @param array $data Data.
	 * @param array $ctx  Context.
	 * @return array{data:array,errors:array}
	 */
	public static function semantic( array $data, array $ctx = array() ): array {
		unset( $ctx );
		$errors = array();
		if ( '' === trim( (string) ( $data['primary_keyword'] ?? '' ) ) ) {
			$errors[] = Validator::error( '$.primary_keyword', 'required', '' );
		}
		if ( 1 !== preg_match( self::LANG_RE, (string) ( $data['language'] ?? '' ) ) ) {
			$errors[] = Validator::error( '$.language', 'pattern', (string) ( $data['language'] ?? '' ) );
		}
		if ( array() === ( $data['quality_flags'] ?? array() ) ) {
			$data['quality_flags'] = array( 'none' );
		}
		return array(
			'data'   => $data,
			'errors' => $errors,
		);
	}

	/**
	 * Digest input of a post (no provider call).
	 *
	 * @param \WP_Post $p Post.
	 * @return array
	 */
	public function input( \WP_Post $p ): array {
		$index    = Block_Index::build( $p );
		$builder  = Builder_Detector::detect( $p );
		$text     = Text_Extractor::post_text( $p );
		$headings = Block_Index::headings( $index );
		$lang     = Language::of_post( (int) $p->ID, $this->s['digests'] );
		$facts    = Digest_Facts::compute( $p, $index, $lang );
		$level    = self::payload_level();
		$partial  = 'titles_urls_metrics' === $level || ( '' !== $builder && $facts['word_count'] < self::MIN_BODY_WORDS );
		$meta     = apply_filters( 'dpwap_ai_meta_description', wp_strip_all_tags( (string) $p->post_excerpt ), (int) $p->ID );
		$facts   += array(
			'partial_text' => $partial,
			'builder'      => $builder,
		);
		$in       = array(
			'title'        => wp_strip_all_tags( (string) $p->post_title ),
			'meta'         => mb_substr( trim( wp_strip_all_tags( is_string( $meta ) ? $meta : '' ) ), 0, self::META_CHARS ),
			'headings'     => array_column( $headings, 'text' ),
			'body'         => $partial ? '' : Text_Extractor::digest_body( $text, $headings ),
			'language'     => $lang,
			'partial_text' => $partial,
		);
		return array(
			'post_id'      => (int) $p->ID,
			'inputs'       => $in,
			'facts'        => $facts,
			'builder'      => $builder,
			'content_hash' => Hasher::content_hash( (string) $p->post_title, (string) $p->post_content ),
			'input_hash'   => Job_Factory::input_hash( 'digest', $in ),
			'tokens'       => (int) ceil( mb_strlen( implode( ' ', array( $in['title'], $in['meta'], implode( ' ', $in['headings'] ), $in['body'] ) ) ) / 4 * Language::token_factor( $in['body'] . $in['title'] ) ),
		);
	}

	/**
	 * Consent payload level (NFR-040).
	 *
	 * @return string
	 */
	public static function payload_level(): string {
		$rec = ConsentGate::record();
		$lvl = is_array( $rec ) ? (string) ( $rec['payload_level'] ?? '' ) : '';
		return in_array( $lvl, Options::PAYLOAD_LEVELS, true ) ? $lvl : 'titles_urls_metrics';
	}

	/**
	 * Job item of a post, or null when its cache already answers (copy/reuse done here).
	 *
	 * @param int   $post_id Post id.
	 * @param array $run     Run row.
	 * @return array|null
	 */
	public function item_for( int $post_id, array $run ): ?array {
		$p = get_post( $post_id );
		if ( ! $p instanceof \WP_Post || ! Eligibility::allowed( $post_id ) ) {
			return null;
		}
		$in  = $this->input( $p );
		$ver = Stage_Registry::digest_version();
		if ( $this->s['digests']->fresh_for_key( $post_id, $in['content_hash'], $ver ) ) {
			return null;
		}
		$row = $this->s['digests']->find( $post_id );
		$old = is_array( $row['digest_json'] ?? null ) ? (string) ( $row['digest_json']['language'] ?? '' ) : '';
		if ( '' !== $old && Language::mismatch( $post_id, $old ) ) {
			$this->s['orch']->logger()->info(
				'A post was skipped because its language does not match its stored digest.',
				array(
					'channel' => 'pipeline',
					'post_id' => $post_id,
				)
			);
			return null;
		}
		if ( null !== $this->reuse( $post_id, $in, (int) ( $run['id'] ?? 0 ) ) ) {
			return null;
		}
		return array(
			'item_key'         => 'post:' . $post_id,
			'item_type'        => 'post',
			'item_id'          => $post_id,
			'input_hash'       => $in['input_hash'],
			'input_json'       => array(
				'post_id'      => $post_id,
				'content_hash' => $in['content_hash'],
				'tokens'       => $in['tokens'],
			),
			'expected_seconds' => $this->s['registry']->expected_seconds( 'digest', $in['tokens'] ),
			'exec_mode'        => self::economy() && null !== $this->batch_provider() ? 'batch' : 'sync',
		);
	}

	/**
	 * Enqueues items in one call and sets their provider (batch routing; PIP-044).
	 *
	 * @param int   $run_id Run id.
	 * @param array $items  Items.
	 * @return int Rows inserted.
	 */
	public function enqueue( int $run_id, array $items ): int {
		if ( array() === $items ) {
			return 0;
		}
		$n = $this->s['jobs']->enqueue_many( $run_id, 'digest', $items );
		$p = call_user_func( $this->router, Tiers::TRIAGE );
		if ( null !== $p ) {
			$this->s['jobs']->set_provider_for_stage( $run_id, 'digest', $p->id() );
		}
		$this->s['jobs']->set_max_attempts( $run_id, 'digest', Backoff::ATTEMPTS['digest'] );
		return $n;
	}

	/**
	 * Job_Factory page: eligible posts after $offset without a fresh digest.
	 *
	 * @param array $run    Run.
	 * @param int   $offset Last post id seen.
	 * @param int   $limit  Limit.
	 * @return array{items:array[],next:int}
	 */
	public function page( array $run, int $offset, int $limit ): array {
		if ( ! in_array( (string) ( $run['mode'] ?? '' ), array( 'analysis', 'post' ), true ) ) {
			return array(
				'items' => array(),
				'next'  => 0,
			);
		}
		$collector = new Collector( $this->s['digests'], new \BuddyBot\Advisor\Storage\Repository\RunRepository() );
		$page      = $collector->enumerate( $run, $offset, $limit );
		$items     = array();
		foreach ( $page['eligible'] as $id ) {
			$item = $this->item_for( (int) $id, $run );
			if ( null !== $item ) {
				$items[] = $item;
			}
		}
		$this->enqueue( (int) $run['id'], $items );
		return array(
			'items' => $items,
			'next'  => (int) $page['next'],
		);
	}

	/**
	 * StageAdvancer seam (D-093).
	 *
	 * @param array  $run    Run.
	 * @param string $cursor Cursor.
	 * @param int    $limit  Limit.
	 * @return array
	 */
	public function next_items( array $run, string $cursor, int $limit ): array {
		$page = $this->s['factory']->items( $run, 'digest', (int) $cursor, $limit );
		return array(
			'items'  => $page['items'],
			'cursor' => $page['next'] > 0 ? (string) $page['next'] : '',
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
		$pid    = (int) ( $job['item_id'] ?? 0 );
		$run_id = $ctx->run_id();
		$early  = $this->gate( $pid );
		if ( null !== $early ) {
			return $early;
		}
		$in    = $this->input( get_post( $pid ) );
		$batch = $ctx->batch_result();
		$state = null === $batch ? Attempts::state( $job ) : array(
			'next'   => '',
			'errors' => array(),
			'used'   => array(),
		);
		if ( null === $batch ) {
			if ( '' === $state['next'] ) {
				$cached = $this->cached( $pid, $in, $run_id );
				if ( null !== $cached ) {
					return $cached;
				}
			}
			$provider = call_user_func( $this->router, Tiers::TRIAGE );
			if ( null === $provider ) {
				return Step_Result::failed( 'no_provider', 'No AI provider is set up.' );
			}
			$res = $provider->complete( $this->request( $job, $ctx, $in, $state ) );
		} else {
			$res = $batch;
		}
		$used    = Attempts::used_after( $state );
		$outcome = $this->s['validator']->check( 'digest', $res, Attempts::flags( $used ) );
		return $this->settle( $job, $ctx, $in, $outcome, $res, $used, null !== $batch );
	}

	/**
	 * Eligibility and quarantine gate.
	 *
	 * @param int $pid Post id.
	 * @return Step_Result|null
	 */
	private function gate( int $pid ): ?Step_Result {
		$why = Eligibility::reason( $pid );
		if ( 'quarantined' === $why ) {
			return Step_Result::skipped( 'quarantined' );
		}
		if ( 'missing' === $why ) {
			$this->s['digests']->delete( $pid );
			return Step_Result::skipped( 'missing' );
		}
		if ( '' !== $why ) {
			$this->s['digests']->set_excluded( $pid );
			return Step_Result::skipped( 'ineligible' );
		}
		return null;
	}

	/**
	 * Cache answers (fresh, cross-post copy, input_hash reuse).
	 *
	 * @param int   $pid    Post id.
	 * @param array $in     Input.
	 * @param int   $run_id Run id.
	 * @return Step_Result|null
	 */
	private function cached( int $pid, array $in, int $run_id ): ?Step_Result {
		if ( $this->s['digests']->fresh_for_key( $pid, $in['content_hash'], Stage_Registry::digest_version() ) ) {
			return Step_Result::skipped( 'cached' );
		}
		$from = $this->reuse( $pid, $in, $run_id );
		if ( null !== $from ) {
			return Step_Result::succeeded(
				array(
					'result'      => $from['result'],
					'reused_from' => $from['from'],
				),
				array(
					'tokens_in'   => 0,
					'tokens_out'  => 0,
					'cost_micros' => 0,
				)
			);
		}
		return null;
	}

	/**
	 * Copies a digest of another post with the same content key, or reuses a succeeded job with the
	 * same input hash; both at zero cost.
	 *
	 * @param int   $pid    Post id.
	 * @param array $in     Input.
	 * @param int   $run_id Run id.
	 * @return array|null {result, from}
	 */
	private function reuse( int $pid, array $in, int $run_id ): ?array {
		$ver  = Stage_Registry::digest_version();
		$copy = $this->s['digests']->find_by_content_key( $in['content_hash'], $ver, $pid );
		$llm  = is_array( $copy['digest_json']['llm'] ?? null ) ? $copy['digest_json']['llm'] : null;
		$from = null === $llm ? '' : 'post:' . (int) $copy['post_id'];
		if ( null === $llm ) {
			$job  = $this->s['factory']->reuse( 'digest', $in['input_hash'] );
			$llm  = is_array( $job['output_json']['result'] ?? null ) ? $job['output_json']['result'] : null;
			$from = null === $llm ? '' : 'job:' . (int) $job['id'];
		}
		if ( null === $llm ) {
			return null;
		}
		$this->save( $in, $llm, 0, 0, 0 );
		if ( $run_id > 0 ) {
			$this->s['orch']->bump( $run_id, 'digests_reused' );
		}
		return array(
			'result' => $llm,
			'from'   => $from,
		);
	}

	/**
	 * Builds the request (normal, truncation retry or repair).
	 *
	 * @param array        $job   Job.
	 * @param Step_Context $ctx   Context.
	 * @param array        $in    Input.
	 * @param array        $state Attempt state.
	 * @return Request
	 */
	public function request( array $job, Step_Context $ctx, array $in, array $state ): Request {
		$pid            = (int) $in['post_id'];
		$i              = $in['inputs'];
		$sys            = $this->s['prompts']->system( 'digest.v1', array( 'language' => $i['language'] ) );
		$instr          = $this->s['prompts']->user_instruction( 'digest.v1' );
		$trunc          = 'truncation_retry' === $state['next'] || in_array( 'truncation_retry', $state['used'], true );
		$r              = new Request();
		$r->custom_id   = 'j' . (int) ( $job['id'] ?? 0 );
		$r->stage       = 'digest';
		$r->tier        = Tiers::TRIAGE;
		$r->system      = is_string( $sys ) ? $sys : '';
		$r->user_blocks = array(
			array(
				'label'   => 'POST_TITLE',
				'text'    => $i['title'],
				'post_id' => $pid,
			),
		);
		if ( '' !== $i['meta'] ) {
			$r->user_blocks[] = array(
				'label'   => 'META_DESCRIPTION',
				'text'    => $i['meta'],
				'post_id' => $pid,
			);
		}
		$r->user_blocks[] = array(
			'label'   => 'HEADINGS',
			'text'    => implode( "\n", $i['headings'] ),
			'post_id' => $pid,
		);
		if ( ! $i['partial_text'] ) {
			$r->user_blocks[] = array(
				'label'   => 'POST_BODY',
				'text'    => $i['body'],
				'post_id' => $pid,
			);
		}
		$r->user_blocks[]     = array(
			'label'     => 'INSTRUCTION',
			'text'      => $instr . ( $trunc ? "\n" . self::TRUNCATION_ADD : '' ),
			'untrusted' => false,
		);
		$r->json_schema       = Stage_Registry::schema( 'digest' );
		$r->schema_name       = 'dpwap_digest_v1';
		$r->max_output_tokens = $trunc ? Stage_Registry::DIGEST_TRUNCATION_TOKENS : (int) ( Stage_Registry::budget( 'digest' )['max_output_tokens'] ?? self::MAX_TOKENS );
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
	 * @param array              $job     Job.
	 * @param Step_Context       $ctx     Context.
	 * @param array              $in      Input.
	 * @param Validation_Outcome $o       Outcome.
	 * @param mixed              $res     Result|WP_Error.
	 * @param string[]           $used    Used actions.
	 * @param bool               $batched Result came from a batch.
	 * @return Step_Result
	 */
	private function settle( array $job, Step_Context $ctx, array $in, Validation_Outcome $o, $res, array $used, bool $batched ): Step_Result {
		$jid   = (int) ( $job['id'] ?? 0 );
		$token = (string) ( $job['lease_token'] ?? '' );
		$raw   = $res instanceof Result ? (string) $res->raw_text : '';
		$usage = self::usage( $res );
		$kind  = $o->kind();
		if ( in_array( $kind, array( Validation_Outcome::REPAIR, Validation_Outcome::TRUNCATION_RETRY ), true ) && (int) ( $job['attempts'] ?? 1 ) >= Attempts::MAX ) {
			$o    = Validation_Outcome::fail( Validator::FAILED_CODE, $o->errors() );
			$kind = $o->kind();
		}
		switch ( $kind ) {
			case Validation_Outcome::ACCEPT:
				$data = $o->data();
				$this->save( $in, $data, $usage['tokens_in'], $usage['tokens_out'], (int) ( $job['attempts'] ?? 1 ) );
				if ( ! empty( $data['injection_suspected'] ) ) {
					$this->s['orch']->quarantine( (int) $in['post_id'], 'digest', $ctx->run_id() );
				}
				return Step_Result::succeeded(
					array(
						'result'      => $data,
						'reused_from' => '',
						'used'        => $used,
					),
					$usage
				);
			case Validation_Outcome::REPAIR:
			case Validation_Outcome::TRUNCATION_RETRY:
				$this->s['jobs']->stash_attempt( $jid, $token, Attempts::stash( $kind, $o->errors(), $used ), $raw );
				if ( $batched ) {
					$this->s['jobs']->set_exec_mode( $jid, 'sync' );
				}
				return Step_Result::retry( 0, Validation_Outcome::REPAIR === $kind ? 'validation_failed' : 'truncated' );
			case Validation_Outcome::TRANSIENT:
				return Step_Result::error( $o->error() );
			default:
				$this->s['jobs']->stash_attempt(
					$jid,
					$token,
					array(
						'errors' => array_slice( $o->errors(), 0, 10 ),
						'used'   => $used,
					),
					$raw
				);
				$this->s['digests']->save(
					(int) $in['post_id'],
					array(
						'status'     => 'failed',
						'last_error' => substr( $o->code(), 0, 60 ),
						'attempts'   => (int) ( $job['attempts'] ?? 1 ),
					)
				);
				$this->s['orch']->bump( $ctx->run_id(), 'digests_failed' );
				return Step_Result::failed( $o->code(), 'The digest could not be validated.' );
		}
	}

	/**
	 * Saves a fresh digest row (DAT-030..034; summary capped at 120 words, DAT-072).
	 *
	 * @param array $in       Input.
	 * @param array $llm      Validated model data.
	 * @param int   $t_in     Tokens in.
	 * @param int   $t_out    Tokens out.
	 * @param int   $attempts Attempts.
	 * @return void
	 */
	private function save( array $in, array $llm, int $t_in, int $t_out, int $attempts ): void {
		$words = Text_Extractor::words( (string) ( $llm['summary'] ?? '' ) );
		if ( count( $words ) > self::SUMMARY_WORDS ) {
			$llm['summary'] = implode( ' ', array_slice( $words, 0, self::SUMMARY_WORDS ) );
		}
		$p    = get_post( (int) $in['post_id'] );
		$lang = Language::plugin_language( (int) $in['post_id'] );
		$this->s['digests']->save(
			(int) $in['post_id'],
			array(
				'status'            => 'fresh',
				'content_hash'      => $in['content_hash'],
				'digest_version'    => Stage_Registry::digest_version(),
				'digest_json'       => array(
					'llm'          => $llm,
					'facts'        => $in['facts'],
					'language'     => '' !== $lang ? $lang : (string) ( $llm['language'] ?? $in['inputs']['language'] ),
					'partial_text' => (bool) $in['inputs']['partial_text'],
					'builder'      => (string) $in['builder'],
				),
				'keywords_text'     => trim( (string) ( $llm['primary_keyword'] ?? '' ) . ' ' . implode( ' ', (array) ( $llm['secondary_keywords'] ?? array() ) ) ),
				'links_out'         => (string) wp_json_encode( $in['facts']['internal_links_out']['post_ids'] ),
				'word_count'        => (int) $in['facts']['word_count'],
				'post_modified_gmt' => $p instanceof \WP_Post ? (string) $p->post_modified_gmt : null,
				'analysed_gmt'      => Clock::now_gmt(),
				'tokens_in'         => $t_in,
				'tokens_out'        => $t_out,
				'attempts'          => $attempts,
				'last_error'        => '',
			)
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
	 * Digest has no split rule (truncation is the shrink path).
	 *
	 * @param array        $job Job.
	 * @param Step_Context $ctx Context.
	 * @return array
	 */
	public function split( array $job, Step_Context $ctx ): array {
		return array();
	}

	/**
	 * Batch request; cache answers and ineligible posts finish the job here (no request).
	 *
	 * @param array        $job Job.
	 * @param Step_Context $ctx Context.
	 * @return Request|null
	 */
	public function batch_request( array $job, Step_Context $ctx ): ?Request {
		$jid   = (int) ( $job['id'] ?? 0 );
		$token = (string) ( $job['lease_token'] ?? '' );
		$pid   = (int) ( $job['item_id'] ?? 0 );
		$early = $this->gate( $pid );
		if ( null !== $early ) {
			$this->s['jobs']->skip( $jid, $token, $early->code() );
			return null;
		}
		$in     = $this->input( get_post( $pid ) );
		$cached = $this->cached( $pid, $in, $ctx->run_id() );
		if ( null !== $cached ) {
			if ( Step_Result::SKIPPED === $cached->kind() ) {
				$this->s['jobs']->skip( $jid, $token, $cached->code() );
			} else {
				$this->s['jobs']->complete( $jid, $token, array( 'output_json' => $cached->output() ) );
			}
			return null;
		}
		return $this->request(
			$job,
			$ctx,
			$in,
			array(
				'next'   => '',
				'errors' => array(),
				'used'   => array(),
			)
		);
	}

	/**
	 * Economy mode (batch digests).
	 *
	 * @return bool
	 */
	public static function economy(): bool {
		return (bool) get_option( Options::ECONOMY_MODE, false );
	}

	/**
	 * Batch-capable triage provider, or null.
	 *
	 * @return object|null
	 */
	private function batch_provider() {
		$p = call_user_func( $this->router, Tiers::TRIAGE );
		return null !== $p && $p->capabilities()->batch ? $p : null;
	}
}
