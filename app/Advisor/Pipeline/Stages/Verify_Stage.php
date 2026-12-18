<?php
/**
 * Job stage `verify`: programmatic checks, one critique call, routing, regeneration (SRS 06b 4; WP-14).
 *
 * @package BuddyBot\Advisor
 */

namespace BuddyBot\Advisor\Pipeline\Stages;

use BuddyBot\Advisor\Contracts\StepHandler;
use BuddyBot\Advisor\Jobs\Step_Context;
use BuddyBot\Advisor\Jobs\Step_Result;
use BuddyBot\Advisor\Pipeline\Attempts;
use BuddyBot\Advisor\Pipeline\Block_Index;
use BuddyBot\Advisor\Pipeline\Eligibility;
use BuddyBot\Advisor\Pipeline\Generation_Inputs;
use BuddyBot\Advisor\Pipeline\Op_Applier_Preview;
use BuddyBot\Advisor\Pipeline\Orchestrator;
use BuddyBot\Advisor\Pipeline\Prompt_Store;
use BuddyBot\Advisor\Pipeline\Repair;
use BuddyBot\Advisor\Pipeline\Stage_Registry;
use BuddyBot\Advisor\Pipeline\Text_Extractor;
use BuddyBot\Advisor\Pipeline\Validation_Outcome;
use BuddyBot\Advisor\Pipeline\Validator;
use BuddyBot\Advisor\Pipeline\Verify_Checks;
use BuddyBot\Advisor\Pipeline\Verify_Router;
use BuddyBot\Advisor\Providers\Request;
use BuddyBot\Advisor\Providers\Result;
use BuddyBot\Advisor\Providers\Tiers;
use BuddyBot\Advisor\Storage\Repository\JobRepository;
use BuddyBot\Advisor\Storage\Repository\SuggestionRepository;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Items `verify` are handled here; regeneration items (edit, outline, section) enqueued in this
 * stage are dispatched to the execute workers, so the stage barrier waits for them (A-14-1).
 * Create -> `finalize:<cid>` job; regenerate -> the S5 item again with EDITOR_FEEDBACK (max one
 * cycle, PIP-154); drop -> stats_json.skipped (no suggestion row, no discard fingerprint).
 */
final class Verify_Stage implements StepHandler {

	public const STAGE   = 'verify';
	public const COMPARE = 8;

	/**
	 * Services.
	 *
	 * @var array
	 */
	private array $s;

	/**
	 * Router.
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
	 * @param Orchestrator         $orch        Orchestrator (quarantine).
	 * @param Generation_Inputs    $gen         Inputs.
	 * @param Execute_Stage        $execute     Execute dispatcher (regeneration workers).
	 * @param Edit_Stage           $edit        Edit worker.
	 * @param Outline_Stage        $outline     Outline worker.
	 * @param SuggestionRepository $suggestions Suggestions (recent new posts).
	 * @param callable             $router      Router.
	 */
	public function __construct( JobRepository $jobs, Validator $validator, Prompt_Store $prompts, Orchestrator $orch, Generation_Inputs $gen, Execute_Stage $execute, Edit_Stage $edit, Outline_Stage $outline, SuggestionRepository $suggestions, callable $router ) {
		$this->s      = array(
			'jobs'        => $jobs,
			'validator'   => $validator,
			'prompts'     => $prompts,
			'orch'        => $orch,
			'gen'         => $gen,
			'execute'     => $execute,
			'edit'        => $edit,
			'outline'     => $outline,
			'suggestions' => $suggestions,
		);
		$this->router = $router;
		$validator->register_semantic( Stage_Registry::VERIFY, array( self::class, 'semantic' ) );
	}

	/**
	 * Stage id.
	 *
	 * @return string
	 */
	public function stage(): string {
		return self::STAGE;
	}

	/**
	 * Expected seconds.
	 *
	 * @param array        $job Job.
	 * @param Step_Context $ctx Context.
	 * @return int
	 */
	public function expected_seconds( array $job, Step_Context $ctx ): int {
		return max( 1, (int) ( $job['expected_seconds'] ?? 20 ) );
	}

	/**
	 * Items are enqueued by the drafting workers.
	 *
	 * @param array  $run    Run.
	 * @param string $cursor Cursor.
	 * @param int    $limit  Limit.
	 * @return array
	 */
	public function next_items( array $run, string $cursor, int $limit ): array {
		return array(
			'items'  => array(),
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
		if ( 'verify' !== (string) ( $job['item_type'] ?? '' ) ) {
			return $this->s['execute']->handle( $job, $ctx );
		}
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
		$gen    = $this->s['gen'];
		$run_id = $ctx->run_id();
		$in     = is_array( $job['input_json'] ?? null ) ? $job['input_json'] : array();
		$cid    = (string) ( $in['candidate_id'] ?? '' );
		$kind   = (string) ( $in['kind'] ?? 'edit' );
		$round  = max( 1, (int) ( $in['round'] ?? 1 ) );
		$draft  = $this->s['jobs']->find( (int) ( $in['draft_job'] ?? 0 ) );
		$c      = $gen->context( $run_id, $cid );
		if ( null === $c || ! is_array( $draft['output_json'] ?? null ) ) {
			$gen->record( $run_id, 'failed', 'draft_missing', $cid );
			return Step_Result::failed( 'internal', 'Draft not found.' );
		}
		$pl = $this->payload( $kind, $draft['output_json'], $c );
		if ( null === $pl ) {
			$gen->record( $run_id, 'dropped', 'post_changed', $cid );
			return Step_Result::skipped( 'post_changed' );
		}
		$checks = Verify_Checks::run( $pl['payload'], $pl['ctx'] );
		$state  = Attempts::state( $job );
		$used   = Attempts::used_after( $state );
		$res    = null;
		$data   = array();
		if ( ! Verify_Checks::failed( $checks ) ) {
			$provider = call_user_func( $this->router, Tiers::ANALYSIS );
			if ( null === $provider ) {
				return Step_Result::failed( 'no_provider', 'No AI provider is set up.' );
			}
			$req = $this->request( $job, $ctx, $c, $pl, $checks, $state );
			$res = $provider->complete( $req );
			$out = $this->s['validator']->check( Stage_Registry::VERIFY, $res, Attempts::flags( $used ) );
			$vk  = $out->kind();
			if ( in_array( $vk, array( Validation_Outcome::REPAIR, Validation_Outcome::TRUNCATION_RETRY ), true ) && (int) ( $job['attempts'] ?? 1 ) < Attempts::MAX && ! ( Validation_Outcome::TRUNCATION_RETRY === $vk && in_array( 'truncation_retry', $used, true ) ) ) {
				$this->s['jobs']->stash_attempt( (int) ( $job['id'] ?? 0 ), (string) ( $job['lease_token'] ?? '' ), Attempts::stash( $vk, $out->errors(), $used ), $res instanceof Result ? (string) $res->raw_text : '' );
				return Step_Result::retry( 0, Validation_Outcome::REPAIR === $vk ? 'validation_failed' : 'truncated' );
			}
			if ( Validation_Outcome::TRANSIENT === $vk ) {
				return Step_Result::error( $out->error() );
			}
			if ( Validation_Outcome::ACCEPT !== $vk ) {
				$gen->record( $run_id, 'failed', 'verify_failed', $cid );
				return Step_Result::failed( 'validation_failed', 'The AI review of this suggestion was not usable.' );
			}
			$data = $out->data();
		}
		$route = Verify_Router::route( $checks, $data, 'new_post' === $kind ? 'new_post' : 'edit', $round );
		$out   = array(
			'checks'  => $checks,
			'verdict' => $data,
			'route'   => $route,
		);
		if ( 'injection_suspected' === $route['reason'] ) {
			if ( (int) $pl['ctx']['post_id'] > 0 ) {
				$this->s['orch']->quarantine( (int) $pl['ctx']['post_id'], 'verify', $run_id );
			}
			$gen->record( $run_id, 'dropped', 'injection_suspected', $cid );
		} elseif ( 'drop' === $route['decision'] ) {
			$gen->record( $run_id, 'dropped', $route['reason'], $cid );
		} elseif ( 'regenerate' === $route['decision'] ) {
			$extra = array(
				'feedback' => $route['feedback'],
				'round'    => 2,
			);
			$item  = 'new_post' === $kind ? $this->s['outline']->item( $c['item'], ':r', $extra ) : $this->s['edit']->item( $c['item'], ':r', $extra );
			$this->s['jobs']->enqueue_many( $run_id, self::STAGE, array( $item ) );
			$gen->record( $run_id, 'regenerated' );
		} else {
			$this->s['jobs']->enqueue_many(
				$run_id,
				Finalize_Stage::STAGE,
				array(
					array(
						'item_key'         => 'finalize:' . $cid,
						'item_type'        => 'finalize',
						'item_id'          => (int) $pl['ctx']['post_id'],
						'input_json'       => array(
							'candidate_id' => $cid,
							'kind'         => $kind,
							'draft_job'    => (int) $draft['id'],
							'verify_job'   => (int) ( $job['id'] ?? 0 ),
							'round'        => $round,
						),
						'input_hash'       => '',
						'expected_seconds' => 2,
						'exec_mode'        => 'sync',
					),
				)
			);
		}
		return Step_Result::succeeded( $out, Edit_Stage::usage( $res ) );
	}

	/**
	 * Payload and check context of a draft (edits on the preview copy).
	 *
	 * @param string $kind  edit | new_post.
	 * @param array  $draft Draft job output.
	 * @param array  $c     Item context.
	 * @return array{payload:array,ctx:array,changes:mixed}|null Null when the post changed.
	 */
	public function payload( string $kind, array $draft, array $c ): ?array {
		$gen  = $this->s['gen'];
		$item = $c['item'];
		$ev   = array_column( Generation_Inputs::evidence_text( $c['evidence'] ), 'text' );
		$cmp  = array();
		foreach ( array_slice( array_map( 'intval', (array) ( $c['candidate']['neighbours'] ?? array() ) ), 0, self::COMPARE ) as $nid ) {
			$np = get_post( $nid );
			if ( $np instanceof \WP_Post && Eligibility::allowed( $nid ) ) {
				$cmp[ $nid ] = Text_Extractor::post_text( $np );
			}
		}
		$voice = $gen->voice_record( 0 );
		$ctx   = array(
			'primary_query' => (string) ( $item['primary_query'] ?? '' ),
			'lang'          => Generation_Inputs::site_language(),
			'sources'       => $ev,
			'compare'       => $cmp,
			'avoid'         => (array) ( $voice['avoid_phrases'] ?? array() ),
			'post_id'       => 0,
		);
		if ( 'new_post' === $kind ) {
			$a       = (array) ( $draft['assembled'] ?? array() );
			$outline = (array) ( $draft['outline'] ?? array() );
			$secs    = (array) ( $outline['sections'] ?? array() );
			$html    = implode( "\n", array_column( (array) ( $draft['sections'] ?? array() ), 'clean' ) );

			$ctx['target_words'] = array_sum( array_map( 'intval', array_column( $secs, 'target_words' ) ) );
			$ctx['recent']       = $this->s['suggestions']->recent_new_post_payloads( 20 );
			$ctx['sources'][]    = (string) wp_json_encode( $outline );
			return array(
				'payload' => array(
					'kind'             => 'new_post',
					'content'          => (string) ( $a['blocks_html'] ?? '' ),
					'changed'          => (string) ( $a['text'] ?? '' ),
					'changed_html'     => $html,
					'title'            => (string) ( $a['title'] ?? '' ),
					'seo_title'        => (string) ( $a['seo_title'] ?? '' ),
					'meta_description' => (string) ( $a['meta_description'] ?? '' ),
					'link_ids'         => array_values( (array) ( $a['link_ids'] ?? array() ) ),
					'inputs'           => array_column( (array) ( $a['needs_input'] ?? array() ), 'id' ),
					'claims'           => array_column( (array) ( $draft['claims'] ?? array() ), 'text' ),
					'reasoning'        => array_values( array_filter( (array) ( $outline['reasoning'] ?? array() ), 'is_string' ) ),
					'headings'         => array_column( $secs, 'heading' ),
					'archetype'        => (string) ( $draft['archetype'] ?? '' ),
				),
				'ctx'     => $ctx,
				'changes' => (string) ( $a['text'] ?? '' ),
			);
		}
		$pid  = (int) ( $item['target_post_id'] ?? 0 );
		$post = get_post( $pid );
		if ( ! $post instanceof \WP_Post ) {
			return null;
		}
		$res  = (array) ( $draft['result'] ?? array() );
		$prev = Op_Applier_Preview::apply( Block_Index::build( $post ), (array) ( $res['ops'] ?? array() ), $post );
		if ( is_wp_error( $prev ) ) {
			return null;
		}
		$html  = implode( "\n", array_column( (array) ( $res['ops'] ?? array() ), 'new_html' ) );
		$meta  = array();
		$heads = array();
		foreach ( (array) ( $res['ops'] ?? array() ) as $op ) {
			if ( 'update_meta' === $op['op'] ) {
				$meta[ $op['meta_field'] ] = (string) $op['new_value'];
			}
			if ( preg_match_all( '/<h[2-6][^>]*>(.*?)<\/h[2-6]>/is', (string) $op['new_html'], $hm ) ) {
				$heads = array_merge( $heads, array_map( 'wp_strip_all_tags', $hm[1] ) );
			}
		}
		$ctx['post_id']   = $pid;
		$ctx['lang']      = $gen->lang_for( $pid );
		$ctx['sources'][] = Text_Extractor::post_text( $post );
		$ctx['avoid']     = (array) ( $gen->voice_record( $pid )['avoid_phrases'] ?? array() );
		return array(
			'payload' => array(
				'kind'             => 'edit',
				'content'          => (string) $prev['content'],
				'changed'          => trim( wp_strip_all_tags( str_replace( '<', ' <', $html ) ) . ' ' . implode( ' ', $meta ) ),
				'changed_html'     => $html,
				'title'            => '',
				'seo_title'        => (string) ( $meta['seo_title'] ?? '' ),
				'meta_description' => (string) ( $meta['meta_description'] ?? '' ),
				'link_ids'         => array_values( (array) ( $res['link_map'] ?? array() ) ),
				'inputs'           => array_column( (array) ( $res['needs_user_input'] ?? array() ), 'id' ),
				'claims'           => array_column( (array) ( $res['claims_to_verify'] ?? array() ), 'text' ),
				'reasoning'        => array_values( array_filter( (array) ( $res['reasoning'] ?? array() ), 'is_string' ) ),
				'headings'         => $heads,
			),
			'ctx'     => $ctx,
			'changes' => (array) $prev['before_after'],
		);
	}

	/**
	 * Verify request.
	 *
	 * @param array        $job    Job.
	 * @param Step_Context $ctx    Context.
	 * @param array        $c      Item context.
	 * @param array        $pl     Payload.
	 * @param array        $checks Checks.
	 * @param array        $state  Attempt state.
	 * @return Request
	 */
	private function request( array $job, Step_Context $ctx, array $c, array $pl, array $checks, array $state ): Request {
		$gen          = $this->s['gen'];
		$pid          = (int) $pl['ctx']['post_id'];
		$sys          = $this->s['prompts']->system( 'verify.v1', array( 'language' => (string) $pl['ctx']['lang'] ) );
		$r            = new Request();
		$r->custom_id = 'j' . (int) ( $job['id'] ?? 0 );
		$r->stage     = 'verify';
		$r->tier      = Tiers::ANALYSIS;
		$r->system    = is_string( $sys ) ? $sys : '';
		$voice        = $gen->voice( $pid );
		if ( '' !== $voice ) {
			$r->prefix_blocks[] = array(
				'label'     => 'VOICE_PROFILE',
				'text'      => $voice,
				'untrusted' => false,
			);
		}
		$blocks = array(
			array( 'OPPORTUNITY', Generation_Inputs::opportunity( $c['item'], $c['evidence'] ), true ),
			array( 'EVIDENCE', Generation_Inputs::evidence_text( $c['evidence'] ), false ),
			array(
				'CHANGES',
				array(
					'changes'          => $pl['changes'],
					'claims_to_verify' => $pl['payload']['claims'],
					'needs_user_input' => $pl['payload']['inputs'],
				),
				true,
			),
			array( 'RELATED_POSTS', $gen->related( (array) ( $c['candidate']['neighbours'] ?? array() ) ), true ),
			array( 'CHECKS', $checks, false ),
		);
		foreach ( $blocks as $b ) {
			$row = array(
				'label'     => $b[0],
				'text'      => (string) wp_json_encode( $b[1] ),
				'untrusted' => $b[2],
			);
			if ( $b[2] && $pid > 0 ) {
				$row['post_id'] = $pid;
				unset( $row['untrusted'] );
			}
			$r->user_blocks[] = $row;
		}
		$r->user_blocks[]     = array(
			'label'     => 'INSTRUCTION',
			'text'      => $this->s['prompts']->user_instruction( 'verify.v1' ),
			'untrusted' => false,
		);
		$r->json_schema       = Stage_Registry::schema( Stage_Registry::VERIFY );
		$r->schema_name       = 'bbai_verify_v1';
		$r->temperature       = 0.2;
		$r->max_output_tokens = (int) ( Stage_Registry::budget( 'verify' )['max_output_tokens'] ?? 1500 );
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
	 * Semantic check (PIP-151).
	 *
	 * @param array $json Schema-valid answer.
	 * @param array $vctx Context.
	 * @return array{data:array,errors:array}
	 */
	public static function semantic( array $json, array $vctx ): array {
		unset( $vctx );
		$e = array();
		foreach ( (array) ( $json['duplicate_with_post_ids'] ?? array() ) as $i => $pid ) {
			if ( ! Eligibility::allowed( (int) $pid ) ) {
				$e[] = Validator::error( '$.duplicate_with_post_ids[' . $i . ']', 'unknown_post', (string) $pid );
			}
		}
		if ( 'revise' === ( $json['verdict'] ?? '' ) && '' === trim( (string) ( $json['revision_instructions'] ?? '' ) ) ) {
			$e[] = Validator::error( '$.revision_instructions', 'required', '' );
		}
		return array(
			'data'   => $json,
			'errors' => $e,
		);
	}

	/**
	 * No runtime split.
	 *
	 * @param array        $job Job.
	 * @param Step_Context $ctx Context.
	 * @return array
	 */
	public function split( array $job, Step_Context $ctx ): array {
		return array();
	}

	/**
	 * Sync only.
	 *
	 * @param array        $job Job.
	 * @param Step_Context $ctx Context.
	 * @return Request|null
	 */
	public function batch_request( array $job, Step_Context $ctx ): ?Request {
		return null;
	}
}
