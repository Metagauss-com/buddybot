<?php
/**
 * Job stage `finalize`: suggestion rows after verify, no model call (PIP-104, DAT-067 place 3, LIC-064; WP-14).
 *
 * @package BuddyBot\Advisor
 */

namespace BuddyBot\Advisor\Pipeline\Stages;

use BuddyBot\Advisor\Contracts\StepHandler;
use BuddyBot\Advisor\Jobs\Step_Context;
use BuddyBot\Advisor\Jobs\Step_Result;
use BuddyBot\Advisor\Jobs\Throttle_Gate;
use BuddyBot\Advisor\Ops\PostTypeRules;
use BuddyBot\Advisor\Pipeline\Builder_Task_Converter;
use BuddyBot\Advisor\Pipeline\Discard_Matcher;
use BuddyBot\Advisor\Pipeline\Evidence;
use BuddyBot\Advisor\Pipeline\Fingerprinter;
use BuddyBot\Advisor\Pipeline\Generation_Inputs;
use BuddyBot\Advisor\Pipeline\Reasoning_Composer;
use BuddyBot\Advisor\Providers\Request;
use BuddyBot\Advisor\Storage\Repository\JobRepository;
use BuddyBot\Advisor\Storage\Repository\SuggestionRepository;
use BuddyBot\Advisor\Suggestions\SensitiveTopicRules;
use BuddyBot\Advisor\Support\Clock;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * One SuggestionRepository::insert() per surviving item (idempotent on run + plan_item_key),
 * Throttle_Gate::consume() for quota-bearing rows, action `bbai_suggestion_ready( array $row )`
 * (SRS 08 8.1 name). on_run_completed() writes the run end: release of the unused grant,
 * completed_with_errors when items were dropped or failed, note failed_quality (A-14-9).
 */
final class Finalize_Stage implements StepHandler {

	public const STAGE = 'finalize';

	public const TYPES = array(
		'edit'      => 'edit_existing',
		'meta_only' => 'edit_existing',
		'merge'     => 'merge_redirect',
		'new_post'  => 'new_post',
	);

	/**
	 * Services.
	 *
	 * @var array
	 */
	private array $s;

	/**
	 * Constructor.
	 *
	 * @param JobRepository        $jobs        Jobs.
	 * @param SuggestionRepository $suggestions Suggestions.
	 * @param Discard_Matcher      $discards    Discard matcher (place 3).
	 * @param Generation_Inputs    $gen         Inputs.
	 * @param Throttle_Gate|null   $gate        Gate.
	 */
	public function __construct( JobRepository $jobs, SuggestionRepository $suggestions, Discard_Matcher $discards, Generation_Inputs $gen, ?Throttle_Gate $gate = null ) {
		$this->s = array(
			'jobs'        => $jobs,
			'suggestions' => $suggestions,
			'discards'    => $discards,
			'gen'         => $gen,
			'gate'        => $gate,
		);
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
		return 2;
	}

	/**
	 * Items come from Verify_Stage.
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
		$have   = $this->s['suggestions']->find_by_plan_item( $run_id, $cid );
		if ( null !== $have ) {
			return Step_Result::succeeded( array( 'suggestion_id' => (int) $have['id'] ) );
		}
		$c      = $gen->context( $run_id, $cid );
		$draft  = $this->s['jobs']->find( (int) ( $in['draft_job'] ?? 0 ) );
		$verify = $this->s['jobs']->find( (int) ( $in['verify_job'] ?? 0 ) );
		if ( null === $c || ! is_array( $draft['output_json'] ?? null ) || ! is_array( $verify['output_json'] ?? null ) ) {
			$gen->record( $run_id, 'failed', 'finalize_missing', $cid );
			return Step_Result::failed( 'internal', 'Draft or review not found.' );
		}
		$regen = $c['run']['settings_json']['regenerate'] ?? array();
		$row   = $this->row( $run_id, $c, (string) ( $in['kind'] ?? 'edit' ), $draft, $verify, (int) ( $in['round'] ?? 1 ), is_array( $regen ) ? $regen : array() );
		if ( is_string( $row ) ) {
			$gen->record( $run_id, 'blocked_by_memory' === $row ? 'blocked_by_memory' : 'dropped', $row, $cid );
			if ( 'blocked_by_memory' === $row ) {
				$gen->record( $run_id, 'dropped', 'blocked_by_memory', $cid );
			}
			return Step_Result::skipped( $row );
		}
		$first = 0;
		foreach ( Builder_Task_Converter::split( $row ) as $one ) { // WP-16d: builder content edits -> copy task.
			$id = $this->s['suggestions']->insert( $one );
			if ( $id <= 0 ) {
				return Step_Result::failed( 'internal', 'The suggestion could not be stored.' );
			}
			$first = 0 === $first ? $id : $first;
			if ( null !== $this->s['gate'] && 'manual_task' !== $one['type'] ) {
				$this->s['gate']->consume( $run_id, $id );
			}
			$gen->record( $run_id, 'created' );
			$stored = $this->s['suggestions']->find( $id );
			do_action( 'bbai_suggestion_ready', is_array( $stored ) ? $stored : $one + array( 'id' => $id ) );
		}
		return Step_Result::succeeded( array( 'suggestion_id' => $first ) );
	}

	/**
	 * Suggestion row, or a drop reason.
	 *
	 * @param int    $run_id Run.
	 * @param array  $c      Item context.
	 * @param string $kind   edit | new_post.
	 * @param array  $draft  Draft job.
	 * @param array  $verify Verify job.
	 * @param int    $round  Cycle.
	 * @param array  $regen  settings_json.regenerate of a regenerate run (WP-15b), else empty.
	 * @return array|string
	 */
	public function row( int $run_id, array $c, string $kind, array $draft, array $verify, int $round, array $regen = array() ) {
		$item   = $c['item'];
		$action = (string) ( $item['action'] ?? ( 'new_post' === $kind ? 'new_post' : 'edit' ) );
		$pid    = 'new_post' === $kind ? 0 : (int) ( $item['target_post_id'] ?? 0 );
		$lang   = $this->s['gen']->lang_for( $pid );
		$type   = self::TYPES[ $action ] ?? 'edit_existing';
		$fp     = Fingerprinter::for_item( $item, $lang );
		if ( array() === $regen && null !== $this->s['discards']->blocks( $fp, $pid, $type, $lang ) ) {
			return 'blocked_by_memory';
		}
		$out   = $draft['output_json'];
		$vout  = $verify['output_json'];
		$route = (array) ( $vout['route'] ?? array() );
		$extra = array();
		foreach ( (array) ( $route['flags'] ?? array() ) as $f ) {
			if ( is_array( $f ) ) {
				$extra = $f;
			}
		}
		if ( 'new_post' === $kind ) {
			$a       = (array) ( $out['assembled'] ?? array() );
			$model   = (array) ( $out['outline']['reasoning'] ?? array() );
			$needs   = (array) ( $a['needs_input'] ?? array() );
			$claims  = (array) ( $out['claims'] ?? array() );
			$secs    = (array) ( $out['outline']['sections'] ?? array() );
			$payload = array(
				'post'       => $a,
				'archetype'  => (string) ( $out['archetype'] ?? '' ),
				'headings'   => array_column( $secs, 'heading' ),
				'intro'      => mb_substr( (string) ( $out['sections'][0]['clean'] ?? '' ), 0, 300 ),
				'link_map'   => (array) ( $out['link_map'] ?? array() ),
				'image_note' => (array) ( $a['image_note'] ?? array() ),
			);
			$title   = (string) ( $a['title'] ?? '' );
			$base    = '';
			$mod     = null;
			$ops_n   = 0;
		} else {
			$res     = (array) ( $out['result'] ?? array() );
			$model   = (array) ( $res['reasoning'] ?? array() );
			$needs   = (array) ( $res['needs_user_input'] ?? array() );
			$claims  = (array) ( $res['claims_to_verify'] ?? array() );
			$post    = get_post( $pid );
			$payload = array(
				'ops'               => (array) ( $res['ops'] ?? array() ),
				'link_map'          => (array) ( $res['link_map'] ?? array() ),
				'image_suggestions' => (array) ( $res['image_suggestions'] ?? array() ),
				'change_summary'    => (string) ( $res['change_summary'] ?? '' ),
				'mode'              => (string) ( $out['mode'] ?? '' ),
			);
			$title   = (string) ( $item['working_title'] ?? '' );
			$base    = $post instanceof \WP_Post ? hash( 'sha256', (string) $post->post_content ) : '';
			$mod     = $post instanceof \WP_Post ? (string) $post->post_modified_gmt : null;
			if ( $post instanceof \WP_Post ) { // WP-16d: post type / product rules at generation (SUG-173/174).
				$payload = PostTypeRules::filter_payload( $post, $payload + array( 'claims_to_verify' => $claims ) );
				$claims  = (array) $payload['claims_to_verify'];
				if ( array() === $payload['ops'] && ! empty( $payload['dropped_ops'] ) ) {
					return 'op_not_allowed';
				}
			}
			$ops_n = count( $payload['ops'] );
		}
		foreach ( (array) ( $extra['unsupported_numbers'] ?? array() ) as $n ) {
			$claims[] = array(
				'text' => (string) $n,
				'kind' => 'statistic',
				'auto' => true,
			);
		}
		$payload['claims_to_verify'] = $claims;
		$stats                       = is_array( $c['stats'] ?? null ) ? $c['stats'] : array();
		$rung_b                      = 'internal_only' === (string) ( $stats['candidates_stats']['data_quality'] ?? '' );
		$note                        = Reasoning_Composer::compose( $model, Generation_Inputs::evidence_text( $c['evidence'] ), $item, $rung_b );
		if ( null === $note ) {
			return 'reasoning_missing';
		}
		$inputs = array();
		foreach ( $needs as $n ) {
			$inputs[] = array(
				'id'       => (string) ( $n['id'] ?? '' ),
				'kind'     => (string) ( $n['kind'] ?? 'other' ),
				'prompt'   => (string) ( $n['prompt'] ?? ( $n['question'] ?? '' ) ),
				'why'      => (string) ( $n['why'] ?? '' ),
				'required' => true,
			);
		}
		foreach ( (array) ( $extra['eeat_gaps'] ?? array() ) as $i => $g ) {
			$inputs[] = array(
				'id'       => 'eeat' . ( $i + 1 ),
				'kind'     => (string) ( $g['kind'] ?? 'other' ),
				'prompt'   => (string) ( $g['prompt'] ?? '' ),
				'why'      => (string) ( $g['why'] ?? '' ),
				'required' => false,
			);
		}
		$cost = $this->cost( $run_id, (string) $item['candidate_id'] );
		$now  = Clock::now_gmt();
		$row  = array(
			'run_id'            => $run_id,
			'plan_item_key'     => (string) $item['candidate_id'],
			'origin'            => 'generation',
			'version'           => 1,
			'post_id'           => $pid,
			'related_post_id'   => 'merge' === $action ? (int) ( $item['merge_source_post_id'] ?? ( $item['merge_into_post_id'] ?? 0 ) ) : 0,
			'type'              => $type,
			'status'            => array() !== array_filter( array_column( $inputs, 'required' ) ) ? 'needs_input' : 'proposed',
			'priority'          => self::priority( $item ),
			'title'             => mb_substr( '' !== $title ? $title : (string) ( $item['primary_query'] ?? '' ), 0, 190 ),
			'reasoning'         => (string) wp_json_encode( $note ),
			'evidence'          => Evidence::with_extras( (array) $note['evidence'], (array) ( $c['candidate'] ?? array() ), (array) $item ),
			'payload'           => $payload,
			'needs_input'       => $inputs,
			'verify_json'       => array(
				'checks'  => (array) ( $vout['checks'] ?? array() ),
				'verdict' => (string) ( $vout['verdict']['verdict'] ?? '' ),
				'reason'  => (string) ( $route['reason'] ?? '' ),
				'flags'   => (array) ( $route['flags'] ?? array() ),
			),
			'base_hash'         => $base,
			'base_modified_gmt' => $mod,
			'fp_exact'          => (string) $fp['fp_exact'],
			'fp_topic'          => (string) $fp['fp_topic'],
			'simhash'           => (string) $fp['simhash'],
			'provider'          => (string) ( $draft['provider'] ?? '' ),
			'model'             => (string) ( $draft['model'] ?? '' ),
			'prompt_version'    => 'new_post' === $kind ? 'outline.v1' : 'edit.v1',
			'schema_version'    => 1,
			'tokens_in'         => $cost['tokens_in'],
			'tokens_out'        => $cost['tokens_out'],
			'cost_micros'       => $cost['cost_micros'],
			'regen_count'       => max( 0, $round - 1 ),
			'ops_total'         => $ops_n,
			'ready_gmt'         => $now,
		);

		// WP-16d (SUG-178): sensitive-topic safeguards.
		$topic = 'new_post' === $kind ? (string) ( $item['sensitive_topic'] ?? 'none' ) : SensitiveTopicRules::of_digest( $this->s['gen']->digests()->find( $pid ) );
		$row   = SensitiveTopicRules::apply( $row, $topic );
		return array() === $regen ? $row : $this->regenerated( $row, $regen );
	}

	/**
	 * Regenerate branch (WP-15b, SUG-091): origin regenerate, parent_id, version + 1,
	 * regen_count + 1 and the parent's input values carried over.
	 *
	 * @param array $row   New row.
	 * @param array $regen Regenerate settings.
	 * @return array
	 */
	private function regenerated( array $row, array $regen ): array {
		$parent = $this->s['suggestions']->find( (int) ( $regen['suggestion_id'] ?? 0 ) );
		if ( null === $parent ) {
			return $row;
		}
		$values              = is_array( $regen['input_values'] ?? null ) ? $regen['input_values'] : array();
		$row['origin']       = 'regenerate';
		$row['parent_id']    = (int) $parent['id'];
		$row['version']      = (int) $parent['version'] + 1;
		$row['regen_count']  = (int) $parent['regen_count'] + 1;
		$row['input_values'] = $values;
		$missing             = false;
		foreach ( (array) $row['needs_input'] as $n ) {
			if ( ! empty( $n['required'] ) && '' === trim( (string) ( $values[ (string) ( $n['id'] ?? '' ) ] ?? '' ) ) ) {
				$missing = true;
			}
		}
		$row['status'] = $missing ? 'needs_input' : 'proposed';
		return $row;
	}

	/**
	 * PHP priority from plan order and expected impact (SUG-004; never the raw model value).
	 *
	 * @param array $item Plan item.
	 * @return int
	 */
	public static function priority( array $item ): int {
		$bonus = array(
			'high'   => 20,
			'medium' => 10,
		);
		return max( 1, min( 100, 80 - 3 * (int) ( $item['priority'] ?? 10 ) + (int) ( $bonus[ (string) ( $item['expected_impact'] ?? '' ) ] ?? 0 ) ) );
	}

	/**
	 * Sum of the item's job usage.
	 *
	 * @param int    $run_id Run.
	 * @param string $cid    Candidate id.
	 * @return array{tokens_in:int,tokens_out:int,cost_micros:int}
	 */
	private function cost( int $run_id, string $cid ): array {
		$out = array(
			'tokens_in'   => 0,
			'tokens_out'  => 0,
			'cost_micros' => 0,
		);
		foreach ( array( Execute_Stage::STAGE, Verify_Stage::STAGE ) as $stage ) {
			foreach ( $this->s['jobs']->in_stage( $run_id, $stage ) as $j ) {
				if ( hash_equals( $cid, (string) ( $j['input_json']['candidate_id'] ?? '' ) ) ) {
					foreach ( $out as $k => $v ) {
						$out[ $k ] = $v + (int) ( $j[ $k ] ?? 0 );
					}
				}
			}
		}
		return $out;
	}

	/**
	 * Run end (action bbai_run_completed): release the unused grant, completed_with_errors when
	 * items were dropped or failed, note failed_quality when every drafted item failed.
	 *
	 * @param mixed $run Run row.
	 * @return void
	 */
	public function on_run_completed( $run ): void {
		if ( ! is_array( $run ) || ! in_array( (string) ( $run['mode'] ?? '' ), array( 'analysis', 'post' ), true ) ) {
			return;
		}
		$id = (int) $run['id'];
		if ( null !== $this->s['gate'] ) {
			$this->s['gate']->release( $id );
		}
		$g = is_array( $run['stats_json']['generation'] ?? null ) ? $run['stats_json']['generation'] : null;
		if ( null === $g ) {
			return;
		}
		$lost = (int) ( $g['failed'] ?? 0 ) + array_sum( array_map( 'intval', (array) ( $g['dropped'] ?? array() ) ) );
		if ( 0 === (int) ( $g['created'] ?? 0 ) && (int) ( $g['failed'] ?? 0 ) > 0 ) {
			$this->s['gen']->runs()->merge_stats( $id, array( 'note' => 'failed_quality' ) );
		}
		if ( $lost > 0 && 'completed' === (string) ( $run['status'] ?? '' ) ) {
			$this->s['gen']->runs()->transition( $id, 'completed', 'completed_with_errors' );
		}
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
