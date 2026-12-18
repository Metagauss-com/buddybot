<?php
/**
 * Admin regenerate of one suggestion (SRS 07 SUG-090..093, LIC-060..066; WP-15b).
 *
 * @package BuddyBot\Advisor
 */

namespace BuddyBot\Advisor\Jobs;

use BuddyBot\Advisor\Contracts\Logger;
use BuddyBot\Advisor\Discards\DiscardService;
use BuddyBot\Advisor\Pipeline\Plan_Items;
use BuddyBot\Advisor\Pipeline\Stages\Edit_Stage;
use BuddyBot\Advisor\Storage\Repository\JobRepository;
use BuddyBot\Advisor\Storage\Repository\RunRepository;
use BuddyBot\Advisor\Storage\Repository\SuggestionRepository;
use BuddyBot\Advisor\Suggestions\Suggestion;
use BuddyBot\Advisor\Suggestions\SuggestionStateMachine;
use BuddyBot\Advisor\Support\Capabilities;
use BuddyBot\Advisor\Support\Hasher;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * A regenerate is a `post` run (trigger manual, A-15-10) with settings_json.regenerate. The
 * pipeline runs only execute, verify and finalize for it (Orchestrator); the execute job carries
 * EDITOR_FEEDBACK and purpose_kind regenerate; finalize stores the new version (origin regenerate)
 * and this class moves the parent to superseded (bbai_suggestion_ready) or back to its previous
 * status with last_error regen_failed (bbai_run_completed). Never writes a post.
 */
final class RegenerateJob {

	public const FROM          = array( 'proposed', 'needs_input', 'stale', 'expired' );
	public const MAX           = 2;
	public const QUEUED_MAX    = 5;
	public const FEEDBACK_LAST = 'Previous attempt rejected; do not repeat its approach';

	/**
	 * Services.
	 *
	 * @var array
	 */
	private array $s;

	/**
	 * Constructor.
	 *
	 * @param SuggestionRepository   $suggestions Suggestions.
	 * @param RunRepository          $runs        Runs.
	 * @param JobRepository          $jobs        Jobs.
	 * @param SuggestionStateMachine $machine     State machine.
	 * @param Logger                 $logger      Logger.
	 * @param callable               $lazy        fn( string $id ): object for discards, factory, edit, entitlements.
	 */
	public function __construct( SuggestionRepository $suggestions, RunRepository $runs, JobRepository $jobs, SuggestionStateMachine $machine, Logger $logger, callable $lazy ) {
		$this->s = array(
			'suggestions' => $suggestions,
			'runs'        => $runs,
			'jobs'        => $jobs,
			'machine'     => $machine,
			'logger'      => $logger,
			'lazy'        => $lazy,
		);
	}

	/**
	 * Lazy service.
	 *
	 * @param string $id discards | factory | edit | entitlements.
	 * @return mixed
	 */
	private function get( string $id ) {
		return call_user_func( $this->s['lazy'], $id );
	}

	/**
	 * Regenerate limit: min( 2, plan regenerate_per_suggestion ) (free 1).
	 *
	 * @return int
	 */
	public function limit(): int {
		$e   = $this->get( 'entitlements' );
		$lim = is_object( $e ) && method_exists( $e, 'limit' ) ? $e->limit( 'regenerate_per_suggestion' ) : false;
		return min( self::MAX, is_int( $lim ) ? max( 0, $lim ) : 0 );
	}

	/**
	 * Requests a regeneration.
	 *
	 * @param int      $id      Suggestion id.
	 * @param string[] $reasons Reason codes.
	 * @param string   $note    Admin note (untrusted).
	 * @param int      $user_id Acting user.
	 * @return array|\WP_Error {suggestion_id, run_id, status}
	 */
	public function request( int $id, array $reasons, string $note, int $user_id ) {
		try {
			return $this->run_request( $id, $reasons, $note, $user_id );
		} catch ( \Throwable $e ) {
			return SuggestionStateMachine::error( 'internal', array( 'id' => $id ) );
		}
	}

	/**
	 * Request body.
	 *
	 * @param int      $id      Id.
	 * @param string[] $reasons Reasons.
	 * @param string   $note    Note.
	 * @param int      $user_id User.
	 * @return array|\WP_Error
	 */
	private function run_request( int $id, array $reasons, string $note, int $user_id ) {
		$row = $this->s['suggestions']->find( $id );
		if ( null === $row ) {
			return SuggestionStateMachine::error( 'not_found', array( 'id' => $id ) );
		}
		$pid = (int) $row['post_id'];
		$ok  = $user_id > 0 && get_current_user_id() === $user_id && ( $pid > 0 ? Capabilities::can( Capabilities::REVIEW, $pid ) : Capabilities::can( Capabilities::REVIEW ) );
		if ( ! $ok ) {
			return SuggestionStateMachine::error( 'forbidden', array( 'id' => $id ) );
		}
		$from = (string) $row['status'];
		if ( ! in_array( $from, self::FROM, true ) ) {
			return SuggestionStateMachine::error(
				'invalid_transition',
				array(
					'id'     => $id,
					'status' => $from,
				)
			);
		}
		if ( (int) $row['regen_count'] >= $this->limit() ) {
			return SuggestionStateMachine::error( 'regen_limit', array( 'id' => $id ) );
		}
		if ( $this->queued_for_user( $user_id ) >= self::QUEUED_MAX ) {
			return SuggestionStateMachine::error( 'rate_limited', array( 'id' => $id ) );
		}
		$reasons = array_values( array_slice( array_filter( array_map( 'sanitize_key', array_map( 'strval', $reasons ) ) ), 0, 8 ) );
		$note    = mb_substr( sanitize_textarea_field( $note ), 0, 500 );
		$d       = $this->get( 'discards' )->discard(
			$id,
			'regenerate',
			array(
				'code' => $reasons[0] ?? 'other',
				'note' => $note,
			),
			$user_id
		);
		if ( $d instanceof \WP_Error ) {
			return $d;
		}
		$s    = Suggestion::from_row( $row );
		$item = $this->plan_item( $row );
		$set  = array(
			'suggestion_id'   => $id,
			'parent_run_id'   => (int) $row['run_id'],
			'plan_item_key'   => (string) $row['plan_item_key'],
			'plan_item'       => $item,
			'reasons'         => $reasons,
			'note'            => $note,
			'previous'        => array(
				'title'   => (string) $row['title'],
				'summary' => self::summary( $row['reasoning'] ?? '' ),
			),
			'previous_status' => $from,
			'input_values'    => $s->input_values(),
			'current_hash'    => self::current_hash( $pid ),
		);
		$run  = $this->get( 'factory' )->create( 'manual', 'post', array( 'regenerate_of' => $id ), array( 'regenerate' => $set ) );
		if ( $run instanceof \WP_Error ) {
			$this->get( 'discards' )->undo( $id, (string) $d['undo_token'], $user_id );
			$code = substr( (string) $run->get_error_code(), 5 );
			$this->s['suggestions']->set_fields( $id, array( 'last_error' => '' !== $code ? $code : 'regen_failed' ) );
			return $run;
		}
		$run_id = (int) $run['id'];
		$this->s['suggestions']->set_fields(
			$id,
			array(
				'regen_reasons' => array(
					'codes'  => $reasons,
					'note'   => $note,
					'run_id' => $run_id,
				),
			)
		);
		$this->seed_stats( $run_id, $row, $item );
		$this->s['logger']->info(
			'Regeneration requested.',
			array(
				'channel'       => 'suggestion',
				'code'          => SuggestionStateMachine::AUDIT['regenerate'],
				'suggestion_id' => $id,
				'run_id'        => $run_id,
			)
		);
		return array(
			'suggestion_id' => $id,
			'run_id'        => $run_id,
			'status'        => 'regenerate_requested',
		);
	}

	/**
	 * This user's regenerate_requested rows whose run is still queued or running.
	 *
	 * @param int $user_id User.
	 * @return int
	 */
	public function queued_for_user( int $user_id ): int {
		$n = 0;
		foreach ( $this->s['suggestions']->regenerating_by( $user_id ) as $row ) {
			$rr  = is_array( $row['regen_reasons'] ?? null ) ? $row['regen_reasons'] : array();
			$run = $this->s['runs']->find( (int) ( $rr['run_id'] ?? 0 ) );
			if ( is_array( $run ) && in_array( (string) $run['status'], RunRepository::ACTIVE, true ) ) {
				++$n;
			}
		}
		return $n;
	}

	/**
	 * Settings of a regenerate run (null for any other run).
	 *
	 * @param array $run Run row.
	 * @return array|null
	 */
	public static function settings( array $run ): ?array {
		$r = $run['settings_json']['regenerate'] ?? null;
		return is_array( $r ) && (int) ( $r['suggestion_id'] ?? 0 ) > 0 ? $r : null;
	}

	/**
	 * Execute-stage seed (called by the Orchestrator before Execute_Stage::next_items): the one
	 * edit job with EDITOR_FEEDBACK and a fresh input hash. Execute_Stage's own enqueue of the same
	 * item key is then ignored (INSERT IGNORE).
	 *
	 * @param array $run Run row.
	 * @return int Jobs added.
	 */
	public function seed( array $run ): int {
		$r = self::settings( $run );
		if ( null === $r || 'new_post' === (string) ( $r['plan_item']['action'] ?? '' ) ) {
			return 0;
		}
		$edit = $this->get( 'edit' );
		if ( ! $edit instanceof Edit_Stage ) {
			return 0;
		}
		$job = $edit->item( (array) $r['plan_item'], '', array( 'feedback' => self::feedback( $r ) ) );
		return $this->s['jobs']->enqueue_many( (int) $run['id'], 'execute', array( $job ) );
	}

	/**
	 * EDITOR_FEEDBACK lines: reasons, note, and the previous attempt summary.
	 *
	 * @param array $r Regenerate settings.
	 * @return string[]
	 */
	public static function feedback( array $r ): array {
		$out = array();
		foreach ( (array) ( $r['reasons'] ?? array() ) as $code ) {
			$out[] = 'Reason: ' . str_replace( '_', ' ', (string) $code );
		}
		if ( '' !== (string) ( $r['note'] ?? '' ) ) {
			$out[] = 'Editor note: ' . (string) $r['note'];
		}
		$prev  = (array) ( $r['previous'] ?? array() );
		$out[] = self::FEEDBACK_LAST . ': ' . trim( (string) ( $prev['title'] ?? '' ) . '. ' . (string) ( $prev['summary'] ?? '' ) );
		return $out;
	}

	/**
	 * Action bbai_suggestion_ready: a regenerated row supersedes its parent (regen_done).
	 *
	 * @param mixed $row Stored row.
	 * @return void
	 */
	public function on_ready( $row ): void {
		if ( ! is_array( $row ) || 'regenerate' !== (string) ( $row['origin'] ?? '' ) || (int) ( $row['parent_id'] ?? 0 ) <= 0 ) {
			return;
		}
		$this->s['machine']->transition( (int) $row['parent_id'], 'regen_done' );
	}

	/**
	 * Action bbai_run_completed: a regenerate run that made no new version returns the parent to
	 * its previous status with last_error regen_failed (SUG-093).
	 *
	 * @param mixed $run Run row.
	 * @return void
	 */
	public function on_run_completed( $run ): void {
		if ( ! is_array( $run ) ) {
			return;
		}
		$r = self::settings( $run );
		if ( null === $r ) {
			return;
		}
		$id  = (int) $r['suggestion_id'];
		$row = $this->s['suggestions']->find( $id );
		if ( null === $row || 'regenerate_requested' !== (string) $row['status'] ) {
			return;
		}
		$to = in_array( (string) ( $r['previous_status'] ?? '' ), self::FROM, true ) ? (string) $r['previous_status'] : 'proposed';
		$this->s['machine']->transition(
			$id,
			'regen_failed',
			array(
				'to'  => $to,
				'set' => array( 'last_error' => 'regen_failed' ),
			)
		);
	}

	/**
	 * Stored plan item of the parent run, or one rebuilt from the row.
	 *
	 * @param array $row Row.
	 * @return array
	 */
	private function plan_item( array $row ): array {
		$item = ( new Plan_Items( $this->s['runs'] ) )->item( (int) $row['run_id'], (string) $row['plan_item_key'] );
		if ( is_array( $item ) ) {
			return $item;
		}
		$payload = is_array( $row['payload'] ?? null ) ? $row['payload'] : array();
		$actions = array(
			'merge_redirect' => 'merge',
			'new_post'       => 'new_post',
		);
		return array(
			'candidate_id'   => (string) $row['plan_item_key'],
			'action'         => $actions[ (string) $row['type'] ] ?? 'edit',
			'target_post_id' => (int) $row['post_id'],
			'working_title'  => (string) $row['title'],
			'primary_query'  => (string) ( $payload['primary_query'] ?? $row['title'] ),
		);
	}

	/**
	 * Copies the item's plan, candidate and evidence into the new run's stats so the WP-14 stages
	 * read them as for any post run.
	 *
	 * @param int   $run_id Run.
	 * @param array $row    Parent row.
	 * @param array $item   Plan item.
	 * @return void
	 */
	private function seed_stats( int $run_id, array $row, array $item ): void {
		$parent = $this->s['runs']->find( (int) $row['run_id'] );
		$stats  = is_array( $parent['stats_json'] ?? null ) ? $parent['stats_json'] : array();
		$cid    = (string) $item['candidate_id'];
		$cands  = array();
		foreach ( (array) ( $stats['candidates'] ?? array() ) as $c ) {
			if ( (string) ( $c['candidate_id'] ?? '' ) === $cid ) {
				$cands[] = $c;
			}
		}
		$evidence = $stats['evidence'][ $cid ] ?? ( is_array( $row['evidence'] ?? null ) ? $row['evidence'] : array() );
		$this->s['runs']->merge_stats(
			$run_id,
			array(
				'plan'             => array( 'items' => array( $item ) ),
				'candidates'       => $cands,
				'evidence'         => array( $cid => array_values( (array) $evidence ) ),
				'candidates_stats' => (array) ( $stats['candidates_stats'] ?? array() ),
			)
		);
	}

	/**
	 * First sentence of the reasoning's what_changes / why_this_post.
	 *
	 * @param mixed $reasoning Stored reasoning JSON.
	 * @return string
	 */
	private static function summary( $reasoning ): string {
		$r    = is_string( $reasoning ) ? json_decode( $reasoning, true ) : $reasoning;
		$text = is_array( $r ) ? (string) ( $r['what_changes'] ?? ( $r['why_this_post'] ?? '' ) ) : '';
		$text = trim( wp_strip_all_tags( $text ) );
		return preg_match( '/^.*?[.!?](\s|$)/u', $text, $m ) ? trim( $m[0] ) : mb_substr( $text, 0, 200 );
	}

	/**
	 * Current content hash of the target (DAT-030), '' for new posts.
	 *
	 * @param int $post_id Post.
	 * @return string
	 */
	private static function current_hash( int $post_id ): string {
		$p = $post_id > 0 ? get_post( $post_id ) : null;
		return $p instanceof \WP_Post ? Hasher::content_hash( (string) $p->post_title, (string) $p->post_content ) : '';
	}
}
