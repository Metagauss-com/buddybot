<?php
/**
 * Edit generation for one plan item (SRS 06b 2, PIP-100..PIP-125; WP-14).
 *
 * @package BuddyBot\Advisor
 */

namespace BuddyBot\Advisor\Pipeline\Stages;

use BuddyBot\Advisor\Jobs\Step_Context;
use BuddyBot\Advisor\Jobs\Step_Result;
use BuddyBot\Advisor\Pipeline\Attempts;
use BuddyBot\Advisor\Pipeline\Edit_Validator;
use BuddyBot\Advisor\Pipeline\Eligibility;
use BuddyBot\Advisor\Pipeline\Generation_Inputs;
use BuddyBot\Advisor\Pipeline\Job_Factory;
use BuddyBot\Advisor\Pipeline\Link_Target_Builder;
use BuddyBot\Advisor\Pipeline\Orchestrator;
use BuddyBot\Advisor\Pipeline\Post_Blocks;
use BuddyBot\Advisor\Pipeline\Prompt_Store;
use BuddyBot\Advisor\Pipeline\Repair;
use BuddyBot\Advisor\Pipeline\Stage_Registry;
use BuddyBot\Advisor\Pipeline\Text_Extractor;
use BuddyBot\Advisor\Pipeline\Validation_Outcome;
use BuddyBot\Advisor\Pipeline\Validator;
use BuddyBot\Advisor\Providers\Request;
use BuddyBot\Advisor\Providers\Result;
use BuddyBot\Advisor\Providers\Tiers;
use BuddyBot\Advisor\Storage\Repository\JobRepository;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Not a job-stage handler of its own: Execute_Stage dispatches `edit` items here and Verify_Stage
 * dispatches regeneration items. One DRAFT call per step; accept enqueues `verify:<cid>[:n]`.
 * The normalised result (ops with block markup, link map, claims) is the job output; verify and
 * finalize read it from there (the post is never written, PIP-110).
 */
final class Edit_Stage {

	public const ITEM          = 'edit';
	public const TRUNC_TOKENS  = 5000;
	public const TRUNC_ADD     = 'Maximum 4 operations.';
	public const FEEDBACK_HEAD = 'The previous draft did not pass review. Fix these points:';

	/**
	 * Services.
	 *
	 * @var array
	 */
	private array $s;

	/**
	 * Router: fn( string $tier ): ?AiProvider.
	 *
	 * @var callable
	 */
	private $router;

	/**
	 * Constructor.
	 *
	 * @param JobRepository     $jobs      Jobs.
	 * @param Validator         $validator Validator.
	 * @param Prompt_Store      $prompts   Prompts.
	 * @param Job_Factory       $factory   Factory (reuse by input hash).
	 * @param Orchestrator      $orch      Orchestrator (quarantine, logger).
	 * @param Stage_Registry    $registry  Registry (expected seconds).
	 * @param Generation_Inputs $gen       Inputs.
	 * @param callable          $router    Router.
	 */
	public function __construct( JobRepository $jobs, Validator $validator, Prompt_Store $prompts, Job_Factory $factory, Orchestrator $orch, Stage_Registry $registry, Generation_Inputs $gen, callable $router ) {
		$this->s      = array(
			'jobs'      => $jobs,
			'validator' => $validator,
			'prompts'   => $prompts,
			'factory'   => $factory,
			'orch'      => $orch,
			'gen'       => $gen,
			'registry'  => $registry,
		);
		$this->router = $router;
		$validator->register_semantic( Stage_Registry::EDIT, array( Edit_Validator::class, 'semantic' ) );
	}

	/**
	 * Job item for a plan item (execute stage).
	 *
	 * @param array  $item   Plan item.
	 * @param string $suffix Key suffix ('' | ':r' | ':p1' ...).
	 * @param array  $extra  Extra input (feedback, sections, attempt).
	 * @return array
	 */
	public function item( array $item, string $suffix = '', array $extra = array() ): array {
		$cid  = (string) ( $item['candidate_id'] ?? '' );
		$pid  = (int) ( $item['target_post_id'] ?? 0 );
		$row  = $this->s['gen']->digests()->find( $pid );
		$hash = Job_Factory::input_hash(
			Stage_Registry::EDIT,
			array( $item, (string) ( $row['content_hash'] ?? '' ), $extra, $this->s['gen']->voice( $pid ), 'edit.v1' )
		);
		return array(
			'item_key'         => 'edit:' . $cid . $suffix,
			'item_type'        => self::ITEM,
			'item_id'          => $pid,
			'input_json'       => $extra + array(
				'candidate_id' => $cid,
				'post_id'      => $pid,
				'content_hash' => (string) ( $row['content_hash'] ?? '' ),
			),
			'input_hash'       => $hash,
			'expected_seconds' => $this->seconds( Stage_Registry::EDIT, 4500 ),
			'exec_mode'        => 'sync',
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
		$run_id = $ctx->run_id();
		$in     = is_array( $job['input_json'] ?? null ) ? $job['input_json'] : array();
		$cid    = (string) ( $in['candidate_id'] ?? '' );
		$pid    = (int) ( $in['post_id'] ?? 0 );
		$c      = $this->s['gen']->context( $run_id, $cid );
		$post   = get_post( $pid );
		if ( null === $c || ! $post instanceof \WP_Post ) {
			return $this->drop( $run_id, $cid, 'not_in_plan' );
		}
		if ( ! Eligibility::allowed( $pid ) ) {
			$why = Eligibility::reason( $pid );
			return $this->drop( $run_id, $cid, '' !== $why ? $why : 'not_eligible' );
		}
		$row = $this->s['gen']->digests()->find( $pid );
		if ( '' !== (string) ( $in['content_hash'] ?? '' ) && ! hash_equals( (string) $in['content_hash'], (string) ( $row['content_hash'] ?? '' ) ) ) {
			return $this->drop( $run_id, $cid, 'post_changed' );
		}
		$state = Attempts::state( $job );
		$used  = Attempts::used_after( $state );
		if ( '' === $state['next'] ) {
			$prior = $this->s['factory']->reuse( Execute_Stage::STAGE, (string) ( $job['input_hash'] ?? '' ) );
			if ( is_array( $prior['output_json']['result'] ?? null ) && (int) ( $prior['id'] ?? 0 ) !== (int) ( $job['id'] ?? 0 ) ) {
				$out                = $prior['output_json'];
				$out['reused_from'] = 'job:' . (int) $prior['id'];
				$this->enqueue_verify( $run_id, $cid, $in, (int) ( $job['id'] ?? 0 ) );
				return Step_Result::succeeded( $out, self::usage( null ) );
			}
		}
		$provider = call_user_func( $this->router, Tiers::DRAFT );
		if ( null === $provider ) {
			return Step_Result::failed( 'no_provider', 'No AI provider is set up.' );
		}
		$built = $this->build( $job, $ctx, $c, $post, $state );
		$res   = $provider->complete( $built['request'] );
		$flags = Attempts::flags( $used ) + array( 'edit' => $built['vctx'] );
		$out   = $this->s['validator']->check( Stage_Registry::EDIT, $res, $flags );
		$kind  = $out->kind();
		$trunc = in_array( 'truncation_retry', $used, true );
		if ( in_array( $kind, array( Validation_Outcome::REPAIR, Validation_Outcome::TRUNCATION_RETRY ), true ) && ( (int) ( $job['attempts'] ?? 1 ) >= Attempts::MAX || ( Validation_Outcome::TRUNCATION_RETRY === $kind && $trunc ) ) ) {
			$kind = Validation_Outcome::FAIL;
		}
		switch ( $kind ) {
			case Validation_Outcome::ACCEPT:
				$norm = Edit_Validator::normalise( $out->data(), $built['vctx'] );
				if ( $norm['injection_suspected'] ) {
					$this->s['orch']->quarantine( $pid, 'generate', $run_id );
					$this->s['gen']->record( $run_id, 'dropped', 'injection_suspected', $cid );
					return Step_Result::skipped( 'injection_suspected' );
				}
				if ( 'merge' === (string) ( $c['item']['action'] ?? '' ) ) {
					$norm['needs_user_input'][] = array(
						'id'       => 'redirect',
						'question' => 'Set up a 301 redirect from the merged post to this post after you apply the change.',
						'kind'     => 'other',
					);
				}
				$this->enqueue_verify( $run_id, $cid, $in, (int) ( $job['id'] ?? 0 ) );
				return Step_Result::succeeded(
					array(
						'result'    => $norm,
						'item'      => $c['item'],
						'mode'      => $built['mode'],
						'link_map'  => $built['vctx']['links']->map(),
						'used'      => $used,
						'prompt_id' => 'edit.v1',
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
				$this->s['gen']->record( $run_id, 'failed', 'validation_failed', $cid );
				return Step_Result::failed( 'validation_failed', 'The AI answer for this change was not usable.' );
		}
	}

	/**
	 * Builds the request and the validator context.
	 *
	 * @param array        $job   Job.
	 * @param Step_Context $ctx   Context.
	 * @param array        $c     Item context.
	 * @param \WP_Post     $post  Post.
	 * @param array        $state Attempt state.
	 * @return array{request:Request,vctx:array,mode:string}
	 */
	public function build( array $job, Step_Context $ctx, array $c, \WP_Post $post, array $state ): array {
		$gen     = $this->s['gen'];
		$in      = is_array( $job['input_json'] ?? null ) ? $job['input_json'] : array();
		$item    = $c['item'];
		$pid     = (int) $post->ID;
		$lang    = $gen->lang_for( $pid );
		$queries = array_values( array_filter( array_merge( array( (string) ( $item['primary_query'] ?? '' ) ), (array) ( $item['secondary_queries'] ?? array() ) ) ) );
		$level   = Digest_Stage::payload_level();
		$blocks  = Post_Blocks::render( $post, $queries, $level, array_map( 'intval', (array) ( $in['sections'] ?? array() ) ) );
		$links   = new Link_Target_Builder( $gen->digests() );
		$targets = $links->for( $item + array( 'lang' => $lang ), $gen->neighbour_pool( $c['candidate'], $pid ) );
		$text    = Text_Extractor::post_text( $post );
		$ev      = $c['evidence'];
		$meta    = array(
			'seo_title'        => (string) $post->post_title,
			'meta_description' => '',
			'excerpt'          => (string) $post->post_excerpt,
		);
		$trunc   = 'truncation_retry' === $state['next'] || in_array( 'truncation_retry', $state['used'], true );
		$action  = 'meta_only' === $blocks['mode'] ? 'meta_only' : (string) ( $item['change_kind'] ?? 'edit' );

		$sys          = $this->s['prompts']->system( 'edit.v1', array( 'language' => $lang ) );
		$r            = new Request();
		$r->custom_id = 'j' . (int) ( $job['id'] ?? 0 );
		$r->stage     = 'generate';
		$r->tier      = Tiers::DRAFT;
		$r->system    = is_string( $sys ) ? $sys : '';
		$voice        = $gen->voice( $pid );
		if ( '' !== $voice ) {
			$r->prefix_blocks[] = array(
				'label'     => 'VOICE_PROFILE',
				'text'      => $voice,
				'untrusted' => false,
			);
		}
		$r->prefix_blocks[] = array(
			'label'     => 'SITE_FACTS',
			'text'      => (string) wp_json_encode( $gen->site_facts( $lang ) ),
			'untrusted' => false,
		);
		$r->user_blocks[]   = array(
			'label'   => 'OPPORTUNITY',
			'text'    => (string) wp_json_encode( Generation_Inputs::opportunity( $item, $ev ) ),
			'post_id' => $pid,
		);
		$r->user_blocks[]   = array(
			'label'   => 'METRICS',
			'text'    => (string) wp_json_encode( $gen->metrics( $pid, $queries ) ),
			'post_id' => $pid,
		);
		$r->user_blocks[]   = array(
			'label'   => 'POST_BLOCKS',
			'text'    => $blocks['text'],
			'post_id' => $pid,
		);
		$related            = $gen->related( (array) ( $c['candidate']['neighbours'] ?? array() ) );
		if ( array() !== $related ) {
			$r->user_blocks[] = array(
				'label'   => 'RELATED_POSTS',
				'text'    => (string) wp_json_encode( $related ),
				'post_id' => $pid,
			);
		}
		if ( array() !== $targets ) {
			$r->user_blocks[] = array(
				'label'     => 'LINK_TARGETS',
				'text'      => (string) wp_json_encode( Link_Target_Builder::for_prompt( $targets ) ),
				'untrusted' => false,
			);
		}
		$source = (int) ( $item['merge_source_post_id'] ?? 0 );
		if ( 'merge' === (string) ( $item['action'] ?? '' ) && $source > 0 && 'titles_urls_metrics' !== $level ) {
			$sp = get_post( $source );
			if ( $sp instanceof \WP_Post && Eligibility::allowed( $source ) ) {
				$r->user_blocks[] = array(
					'label'   => 'SOURCE_TO_FOLD',
					'text'    => Post_Blocks::render( $sp, $queries, $level )['text'],
					'post_id' => $source,
				);
			}
		}
		$feedback = array_values( array_map( 'strval', (array) ( $in['feedback'] ?? array() ) ) );
		if ( array() !== $feedback ) {
			$r->user_blocks[] = array(
				'label'   => 'EDITOR_FEEDBACK',
				'text'    => self::FEEDBACK_HEAD . "\n- " . implode( "\n- ", array_slice( $feedback, 0, 8 ) ),
				'post_id' => $pid,
			);
		}
		$r->user_blocks[]     = array(
			'label'     => 'INSTRUCTION',
			'text'      => $this->s['prompts']->user_instruction( 'edit.v1' ) . ( $trunc ? "\n" . self::TRUNC_ADD : '' ),
			'untrusted' => false,
		);
		$r->json_schema       = Stage_Registry::schema( Stage_Registry::EDIT );
		$r->schema_name       = 'bbai_edit_v1';
		$r->temperature       = 0.2;
		$r->max_output_tokens = $trunc ? self::TRUNC_TOKENS : (int) ( Stage_Registry::budget( 'edit' )['max_output_tokens'] ?? 4000 );
		$r->run_id            = $ctx->run_id();
		$r->job_id            = (int) ( $job['id'] ?? 0 );
		$r->run_state         = array( 'trigger_type' => (string) ( $ctx->run()['trigger_type'] ?? '' ) );
		$r->attempt           = max( 1, (int) ( $job['attempts'] ?? 1 ) );
		if ( 'repair' === $state['next'] ) {
			$r = Repair::request( $r, $state['errors'], $this->s['prompts']->user_instruction( Prompt_Store::REPAIR ) );
		}
		$ev_text = array_column( Generation_Inputs::evidence_text( $ev ), 'text' );
		$vctx    = array(
			'leaf_map'     => $blocks['leaf_map'],
			'body_ops'     => $blocks['body_ops'],
			'links'        => $links,
			'post_text'    => $text,
			'post_id'      => $pid,
			'protected'    => (string) ( $c['candidate']['protected'] ?? 'none' ),
			'allow_body'   => ! empty( $item['allow_body'] ),
			'action'       => $action,
			'meta_current' => $meta,
			'evidence'     => $ev,
			'allowed'      => $gen->allowed_numbers( $c['candidate'], $ev, $pid ),
			'sources'      => array_merge( array( $text ), $ev_text ),
			'lang'         => $lang,
		);
		return array(
			'request' => $r,
			'vctx'    => $vctx,
			'mode'    => $blocks['mode'],
		);
	}

	/**
	 * Enqueues the verify job of an accepted draft.
	 *
	 * @param int    $run_id Run.
	 * @param string $cid    Candidate id.
	 * @param array  $in     Job input.
	 * @param int    $job_id Draft job.
	 * @param string $kind   edit | new_post.
	 * @return void
	 */
	public function enqueue_verify( int $run_id, string $cid, array $in, int $job_id, string $kind = 'edit' ): void {
		$round = max( 1, (int) ( $in['round'] ?? 1 ) );
		$this->s['jobs']->enqueue_many(
			$run_id,
			Stage_Registry::VERIFY,
			array(
				array(
					'item_key'         => 'verify:' . $cid . ( $round > 1 ? ':' . $round : '' ),
					'item_type'        => 'verify',
					'item_id'          => (int) ( $in['post_id'] ?? 0 ),
					'input_json'       => array(
						'candidate_id' => $cid,
						'kind'         => $kind,
						'draft_job'    => $job_id,
						'round'        => $round,
					),
					'input_hash'       => '',
					'expected_seconds' => $this->seconds( Stage_Registry::VERIFY, 6000 ),
					'exec_mode'        => 'sync',
				),
			)
		);
	}

	/**
	 * Expected seconds of one call.
	 *
	 * @param string $stage  Registry stage.
	 * @param int    $tokens Input estimate.
	 * @return int
	 */
	public function seconds( string $stage, int $tokens ): int {
		return $this->s['registry']->expected_seconds( $stage, $tokens );
	}

	/**
	 * Drops an item (bookkeeping, no call).
	 *
	 * @param int    $run_id Run.
	 * @param string $cid    Candidate id.
	 * @param string $reason Reason code.
	 * @return Step_Result
	 */
	private function drop( int $run_id, string $cid, string $reason ): Step_Result {
		$this->s['gen']->record( $run_id, 'dropped', $reason, $cid );
		return Step_Result::skipped( $reason );
	}

	/**
	 * Usage row.
	 *
	 * @param mixed $res Result.
	 * @return array
	 */
	public static function usage( $res ): array {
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
}
