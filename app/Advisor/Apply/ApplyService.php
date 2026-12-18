<?php
/**
 * Preview and approval-only apply with snapshot, revision and rollback (SRS 07 SUG-050..055,
 * SUG-063, SUG-150/151, SUG-172/173; WP-15b).
 *
 * @package BuddyBot\Advisor
 */

namespace BuddyBot\Advisor\Apply;

use BuddyBot\Advisor\Authoring\DisclosureMeta;
use BuddyBot\Advisor\Cache\CachePurger;
use BuddyBot\Advisor\Contracts\Logger;
use BuddyBot\Advisor\Images\AltTextOp;
use BuddyBot\Advisor\Jobs\Lock;
use BuddyBot\Advisor\Ops\BlockLocator;
use BuddyBot\Advisor\Ops\OpExecutor;
use BuddyBot\Advisor\Ops\OpSchema;
use BuddyBot\Advisor\Ops\PostTypeRules;
use BuddyBot\Advisor\Pipeline\Block_Index;
use BuddyBot\Advisor\Pipeline\Builder_Detector;
use BuddyBot\Advisor\Pipeline\Eligibility;
use BuddyBot\Advisor\Pipeline\Link_Target_Builder;
use BuddyBot\Advisor\Seo\OpExecutors;
use BuddyBot\Advisor\Seo\SeoRegistry;
use BuddyBot\Advisor\Storage\Options;
use BuddyBot\Advisor\Storage\Repository\SuggestionRepository;
use BuddyBot\Advisor\Suggestions\ReasoningSchema;
use BuddyBot\Advisor\Suggestions\Suggestion;
use BuddyBot\Advisor\Suggestions\SuggestionStateMachine;
use BuddyBot\Advisor\Support\Capabilities;
use BuddyBot\Advisor\Support\Clock;
use BuddyBot\Advisor\Support\Hasher;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Admins only approve or reject: nothing is written without a logged-in user holding bbai_review
 * and edit_post on the target who approved this exact op set, never from cron or WP-CLI. Apply is
 * a CAS proposed -> accepted, a per-post lock (`apply_<post_id>`, 60 s), a fresh read, the
 * in-memory executor, links resolved to fresh hrefs (D-109), the undo snapshot BEFORE any write, a
 * safety revision, one wp_update_post (content and excerpt only) and a post-write check. A failure
 * after the write restores the snapshot. Never touches post_status, post_date, post_author or
 * post_name. Nothing throws out of this class.
 */
final class ApplyService {

	/**
	 * New posts are drafts only (A-15-8; WP-16 must use it; not filterable).
	 */
	public const ALLOWED_NEW_STATUSES = array( 'draft' );

	public const LOCK_TTL = 60;

	/**
	 * Log-only audit codes (AI-SUG-1xx, D-109): applied, link dropped to plain text.
	 */
	public const AUDIT_APPLIED = 'AI-SUG-119';

	public const AUDIT_LINK_DROPPED = 'AI-SUG-121';

	/**
	 * Suggestions.
	 *
	 * @var SuggestionRepository
	 */
	private SuggestionRepository $repo;

	/**
	 * State machine.
	 *
	 * @var SuggestionStateMachine
	 */
	private SuggestionStateMachine $machine;

	/**
	 * Executor.
	 *
	 * @var OpExecutor
	 */
	private OpExecutor $exec;

	/**
	 * Lock.
	 *
	 * @var Lock
	 */
	private Lock $lock;

	/**
	 * Logger.
	 *
	 * @var Logger
	 */
	private Logger $logger;

	/**
	 * Returns the WP-16 new-post creator or null (container id apply.newpost).
	 *
	 * @var callable|null
	 */
	private $newpost;

	/**
	 * Constructor.
	 *
	 * @param SuggestionRepository   $repo    Suggestions.
	 * @param SuggestionStateMachine $machine State machine.
	 * @param OpExecutor             $exec    Executor.
	 * @param Lock                   $lock    CAS lock.
	 * @param Logger                 $logger  Logger.
	 * @param callable|null          $newpost fn(): ?object with create( array $row, array $inputs, int $user_id ).
	 */
	public function __construct( SuggestionRepository $repo, SuggestionStateMachine $machine, OpExecutor $exec, Lock $lock, Logger $logger, ?callable $newpost = null ) {
		$this->repo    = $repo;
		$this->machine = $machine;
		$this->exec    = $exec;
		$this->lock    = $lock;
		$this->logger  = $logger;
		$this->newpost = $newpost;
	}

	/**
	 * Approval-only check (owner brief): logged-in acting user, not cron or WP-CLI, bbai_review and
	 * edit_post on the target.
	 *
	 * @param int $user_id Acting user.
	 * @param int $post_id Target post (0 = none).
	 * @return \WP_Error|null
	 */
	public static function denied( int $user_id, int $post_id ): ?\WP_Error {
		$cli = defined( 'WP_CLI' ) && WP_CLI;
		$ok  = $user_id > 0 && get_current_user_id() === $user_id && ! wp_doing_cron() && ! $cli;
		if ( $ok ) {
			$ok = $post_id > 0 ? Capabilities::can( Capabilities::REVIEW, $post_id ) : Capabilities::can( Capabilities::REVIEW );
		}
		return $ok ? null : SuggestionStateMachine::error(
			'apply_forbidden',
			array(
				'status'  => 403,
				'post_id' => $post_id,
			)
		);
	}

	/**
	 * Read-only review data (SUG-150/151). An all-conflict proposed row becomes stale (SUG-071).
	 *
	 * @param int $id Suggestion id.
	 * @return array|\WP_Error
	 */
	public function preview( int $id ) {
		try {
			$row = $this->repo->find( $id );
			if ( null === $row ) {
				return SuggestionStateMachine::error( 'not_found', array( 'id' => $id ) );
			}
			$s        = Suggestion::from_row( $row );
			$ops      = array_values( array_filter( $s->ops(), 'is_array' ) );
			$post     = $s->post_id() > 0 ? self::fresh( $s->post_id() ) : null;
			$out      = array(
				'id'              => $id,
				'status'          => $s->status(),
				'ops'             => array(),
				'after_content'   => '',
				'accept_blockers' => array(),
				'rate_note'       => ( new ApplyRateNote( $this->repo ) )->note( get_current_user_id() ), // WP-16d (SUG-177), never a blocker.
			);
			$links    = self::links( $s );
			$leaves   = $post instanceof \WP_Post ? Block_Index::build( $post ) : array();
			$conflict = 0;
			$usable   = array();
			foreach ( $ops as $i => $op ) {
				$oid    = OpSchema::id( $op, $i );
				$status = self::runnable( $op, $post ) ? 'ok' : 'unsupported';
				$path   = (string) ( $op['path'] ?? '' );
				if ( 'ok' === $status && ! OpExecutors::is_extra( $op ) ) { // WP-16b: title/SEO/alt ops have no block.
					$loc    = $post instanceof \WP_Post ? BlockLocator::locate( $leaves, $op ) : array(
						'status' => 'conflict',
						'path'   => $path,
					);
					$status = $loc['status'];
					$path   = $loc['path'];
				}
				if ( 'conflict' === $status ) {
					++$conflict;
				} elseif ( 'unsupported' !== $status && ! OpExecutors::is_extra( $op ) ) {
					$usable[] = $op;
				}
				$after        = 'update_meta' === (string) ( $op['op'] ?? '' ) || OpExecutors::is_extra( $op ) ? (string) ( $op['new_value'] ?? '' ) : (string) ( $op['new_html'] ?? '' );
				$out['ops'][] = array(
					'op_id'         => $oid,
					'op'            => (string) ( $op['op'] ?? '' ),
					'status'        => $status,
					'before_markup' => $post instanceof \WP_Post ? self::before_markup( $post, $leaves, $op, $path ) : '',
					'after_markup'  => $links->resolve_html( $after )['html'],
					'rationale'     => (string) ( $op['op_reason'] ?? '' ),
				);
			}
			if ( $post instanceof \WP_Post && array() !== $usable && 0 === $conflict ) {
				$res = $this->exec->execute( $post, $usable, OpExecutor::inputs_for( $s ) );
				if ( is_array( $res ) ) {
					$out['after_content'] = $links->resolve_html( (string) $res['content'] )['html'];
				}
			}
			if ( array() !== $s->required_inputs_missing() ) {
				$out['accept_blockers'][] = 'required_inputs';
			}
			if ( array() === $ops && in_array( $s->type(), array( 'edit_existing', 'merge_redirect' ), true ) ) {
				$out['accept_blockers'][] = 'no_ops';
			}
			if ( $conflict > 0 ) {
				$out['accept_blockers'][] = 'conflict';
			}
			$holder = $s->post_id() > 0 ? PostLockGuard::holder( $s->post_id() ) : null;
			if ( null !== $holder && get_current_user_id() !== $holder ) {
				$out['accept_blockers'][] = 'post_locked';
			}
			if ( 'proposed' === $s->status() && array() !== $ops && count( $ops ) === $conflict ) {
				$after         = $this->machine->transition( $id, 'stale', array( 'set' => array( 'needs_recheck' => 0 ) ) );
				$out['status'] = is_array( $after ) ? (string) $after['status'] : $out['status'];
			} elseif ( ! empty( $row['needs_recheck'] ) ) {
				$this->repo->set_fields( $id, array( 'needs_recheck' => 0 ) );
			}
			return $out;
		} catch ( \Throwable $e ) {
			return SuggestionStateMachine::error( 'internal', array( 'id' => $id ) );
		}
	}

	/**
	 * Saves needs-input values after the approval checks.
	 *
	 * @param int   $id      Suggestion id.
	 * @param array $values  Values.
	 * @param int   $user_id Acting user.
	 * @return array|\WP_Error
	 */
	public function save_inputs( int $id, array $values, int $user_id ) {
		$row = $this->repo->find( $id );
		if ( null === $row ) {
			return SuggestionStateMachine::error( 'not_found', array( 'id' => $id ) );
		}
		$denied = self::denied( $user_id, (int) $row['post_id'] );
		return null !== $denied ? $denied : $this->machine->save_inputs( $id, $values, $user_id );
	}

	/**
	 * Applies the accepted ops of one suggestion (SUG-050..055, 063).
	 *
	 * @param int   $id              Suggestion id.
	 * @param array $accepted_op_ids Op ids the admin accepted.
	 * @param array $inputs          Needs-input values to save in the same call.
	 * @param int   $user_id         Approving user (must be the current user).
	 * @return array|\WP_Error {status, post_id, pre_apply_revision_id, applied_revision_id, ops_applied, warnings}
	 */
	public function apply( int $id, array $accepted_op_ids, array $inputs, int $user_id ) {
		try {
			return $this->run_apply( $id, array_values( array_map( 'strval', $accepted_op_ids ) ), $inputs, $user_id );
		} catch ( \Throwable $e ) {
			$this->logger->error(
				'Apply failed.',
				array(
					'channel'       => 'apply',
					'code'          => 'AI-APL-012',
					'suggestion_id' => $id,
					'exception'     => get_class( $e ),
				)
			);
			$this->back( $id, 'internal', $user_id );
			return SuggestionStateMachine::error( 'internal', array( 'id' => $id ) );
		}
	}

	/**
	 * Marks a manual task done (no post write, no lock).
	 *
	 * @param int $id      Suggestion id.
	 * @param int $user_id Acting user.
	 * @return array|\WP_Error Row.
	 */
	public function complete_task( int $id, int $user_id ) {
		$row = $this->repo->find( $id );
		if ( null === $row ) {
			return SuggestionStateMachine::error( 'not_found', array( 'id' => $id ) );
		}
		$denied = self::denied( $user_id, (int) $row['post_id'] );
		if ( null !== $denied ) {
			return $denied;
		}
		$now = Clock::now_gmt();
		return $this->machine->transition(
			$id,
			'task_done',
			array(
				'user_id' => $user_id,
				'set'     => array( 'applied_gmt' => $now ),
			)
		);
	}

	/**
	 * Apply body.
	 *
	 * @param int      $id       Id.
	 * @param string[] $accepted Accepted op ids.
	 * @param array    $inputs   Inputs.
	 * @param int      $user_id  User.
	 * @return array|\WP_Error
	 */
	private function run_apply( int $id, array $accepted, array $inputs, int $user_id ) {
		$row = $this->repo->find( $id );
		if ( null === $row ) {
			return SuggestionStateMachine::error( 'not_found', array( 'id' => $id ) );
		}
		$s       = Suggestion::from_row( $row );
		$post_id = $s->post_id();
		$denied  = self::denied( $user_id, $post_id );
		if ( null !== $denied ) {
			$this->refused( $id, 'AI-APL-001', $user_id );
			return $denied;
		}
		if ( 'applied' === $s->status() ) {
			return $this->already( $row );
		}
		if ( 'manual_task' === $s->type() ) {
			return $this->complete_task( $id, $user_id );
		}
		if ( 'new_post' === $s->type() ) {
			return $this->new_post( $row, $inputs, $user_id );
		}
		if ( 'needs_input' === $s->status() || ( 'proposed' === $s->status() && array() !== $inputs ) ) {
			$saved = $this->machine->save_inputs( $id, $inputs, $user_id );
			if ( $saved instanceof \WP_Error ) {
				return $saved;
			}
			$row = $saved;
			$s   = Suggestion::from_row( $row );
		}
		if ( 'needs_input' === $s->status() ) {
			return SuggestionStateMachine::error( 'missing_input', array( 'id' => $id ) );
		}
		if ( 'proposed' !== $s->status() ) {
			return SuggestionStateMachine::error(
				'invalid_transition',
				array(
					'id'     => $id,
					'status' => $s->status(),
				)
			);
		}
		if ( ! ReasoningSchema::valid( $row['reasoning'] ?? null, is_array( $row['evidence'] ?? null ) ? $row['evidence'] : null ) ) {
			return SuggestionStateMachine::error( 'reasoning_invalid', array( 'id' => $id ) );
		}
		if ( array() !== $s->required_inputs_missing() ) {
			return SuggestionStateMachine::error( 'missing_input', array( 'id' => $id ) );
		}
		$picked = $this->accepted_ops( $s, $accepted );
		if ( $picked instanceof \WP_Error ) {
			return $picked;
		}
		$post = self::fresh( $post_id );
		$bad  = self::post_problem( $post );
		$bad  = '' === $bad && $post instanceof \WP_Post ? self::op_problem( $post, $picked['ops'] ) : $bad;
		if ( '' !== $bad ) {
			return SuggestionStateMachine::error(
				'post_unavailable',
				array(
					'id'     => $id,
					'reason' => $bad,
				)
			);
		}
		$holder = PostLockGuard::holder( $post_id );
		if ( null !== $holder && $holder !== $user_id ) {
			return SuggestionStateMachine::error(
				'post_locked',
				array(
					'id'     => $id,
					'holder' => PostLockGuard::name( $holder ),
				)
			);
		}
		$acc = $this->machine->transition( $id, 'accept', array( 'user_id' => $user_id ) );
		if ( $acc instanceof \WP_Error ) {
			$now = $this->repo->find( $id );
			return is_array( $now ) && 'applied' === (string) $now['status'] ? $this->already( $now ) : $acc;
		}
		$handle = $this->lock->try_acquire( 'apply_' . $post_id, self::LOCK_TTL );
		if ( null === $handle ) {
			$this->back( $id, 'apply_locked', $user_id );
			return SuggestionStateMachine::error(
				'apply_locked',
				array(
					'id'     => $id,
					'status' => 409,
				)
			);
		}
		try {
			return $this->write( Suggestion::from_row( $acc ), $acc, $picked, $user_id );
		} finally {
			$this->lock->release( $handle );
		}
	}

	/**
	 * Under the lock: hash guard, snapshot, revision, write, verify, status (SUG-052 steps 3-15).
	 *
	 * @param Suggestion $s       Suggestion (accepted).
	 * @param array      $row     Row.
	 * @param array      $picked  {ops, accepted ids, rejected ids}.
	 * @param int        $user_id User.
	 * @return array|\WP_Error
	 */
	private function write( Suggestion $s, array $row, array $picked, int $user_id ) {
		$id   = $s->id();
		$pid  = $s->post_id();
		$post = self::fresh( $pid );
		if ( ! $post instanceof \WP_Post ) {
			return $this->back( $id, 'post_unavailable', $user_id );
		}
		if ( $this->excerpt_stale( $row, $post, $picked['ops'] ) ) {
			$this->machine->transition( $id, 'apply_failed', array( 'set' => array( 'last_error' => 'stale_suggestion' ) ) );
			$this->machine->transition( $id, 'stale', array( 'user_id' => $user_id ) );
			return SuggestionStateMachine::error( 'stale_suggestion', array( 'id' => $id ) );
		}
		$extra = array_values( array_filter( $picked['ops'], array( OpExecutors::class, 'is_extra' ) ) );
		$body  = array_values(
			array_filter(
				$picked['ops'],
				static function ( $op ) {
					return ! OpExecutors::is_extra( $op );
				}
			)
		);
		foreach ( $extra as $op ) {
			if ( 'alt' === OpExecutors::target( $op ) && '' !== AltTextOp::check( $op, $post ) ) {
				return $this->back( $id, 'alt_not_allowed', $user_id );
			}
		}
		$title = (string) $post->post_title;
		foreach ( $extra as $op ) {
			if ( 'title' === OpExecutors::target( $op ) && '' !== OpExecutors::title_value( $op ) ) {
				$title = OpExecutors::title_value( $op );
			}
		}
		$res = array() === $body ? array(
			'content'   => (string) $post->post_content,
			'excerpt'   => (string) $post->post_excerpt,
			'relocated' => array(),
		) : $this->exec->execute( $post, $body, OpExecutor::inputs_for( $s ) );
		if ( $res instanceof \WP_Error ) {
			$code = substr( (string) $res->get_error_code(), 5 );
			$this->back( $id, $code, $user_id );
			return $res;
		}
		$warnings = array();
		$resolved = self::links( $s )->resolve_html( (string) $res['content'] );
		$content  = (string) $resolved['html'];
		if ( array() !== $resolved['unresolved'] ) {
			$warnings[] = 'link_dropped';
			$this->logger->warning(
				'Links to unavailable posts were applied as plain text.',
				array(
					'channel'       => 'apply',
					'code'          => self::AUDIT_LINK_DROPPED,
					'suggestion_id' => $id,
					'links'         => array_values( array_unique( $resolved['unresolved'] ) ),
				)
			);
		}
		if ( array() !== $res['relocated'] ) {
			$this->logger->info(
				'Changes matched after the paragraphs moved.',
				array(
					'channel'       => 'apply',
					'code'          => 'AI-APL-010',
					'suggestion_id' => $id,
					'op_ids'        => $res['relocated'],
				)
			);
		}
		$snapshot = array(
			'post_title'        => (string) $post->post_title,
			'post_excerpt'      => (string) $post->post_excerpt,
			'post_name'         => (string) $post->post_name,
			'post_content'      => (string) $post->post_content,
			'post_status'       => (string) $post->post_status,
			'post_modified_gmt' => (string) $post->post_modified_gmt,
			'meta'              => array( Options::POST_META_ASSISTED => (string) get_post_meta( $pid, Options::POST_META_ASSISTED, true ) ), // WP-16a: undo restores the record.
			'applied_ops'       => $picked['accepted'],
		) + OpExecutors::snapshot( $pid, $extra ); // WP-16b: seo {adapter, fields}, attachment_alts {id: old}.
		$this->repo->set_fields( $id, array( 'undo_snapshot' => $snapshot ) );
		try {
			$rev = RevisionGuard::before(
				$post,
				static function ( int $post_id ) {
					return wp_save_post_revision( $post_id );
				}
			);
		} catch ( \Throwable $e ) {
			unset( $e );
			return $this->rollback( $s, $snapshot, 0, $user_id, true );
		}
		if ( '' !== $rev['warning'] ) {
			$warnings[] = $rev['warning'];
			$this->logger->warning(
				'Revisions are off; the module keeps its own copy for undo.',
				array(
					'channel'       => 'apply',
					'code'          => 'AI-APL-011',
					'suggestion_id' => $id,
				)
			);
		}
		$sugg    = Suggestion::from_row( $this->repo->find( $id ) ?? $row );
		$allowed = apply_filters( 'bbai_before_apply_allowed', true, $sugg );
		if ( $allowed instanceof \WP_Error || false === $allowed ) {
			$this->back( $id, 'vetoed', $user_id );
			return $allowed instanceof \WP_Error ? $allowed : SuggestionStateMachine::error( 'forbidden', array( 'id' => $id ) );
		}
		do_action( 'bbai_before_apply', $sugg, $picked['ops'] );
		$attempted = false;
		try {
			$attempted = true;
			$upd       = wp_update_post(
				wp_slash(
					array(
						'ID'           => $pid,
						'post_content' => $content,
						'post_excerpt' => (string) $res['excerpt'],
						'post_title'   => $title,
					)
				),
				true
			);
		} catch ( \Throwable $e ) {
			unset( $e );
			$upd = null;
		}
		if ( ! is_int( $upd ) || $upd !== $pid ) {
			return $this->rollback( $s, $snapshot, $rev['revision_id'], $user_id, $attempted );
		}
		if ( ! $this->write_extra( $pid, $extra ) ) {
			return $this->rollback( $s, $snapshot, $rev['revision_id'], $user_id, true );
		}
		clean_post_cache( $pid );
		$after = get_post( $pid, OBJECT, 'raw' );
		if ( ! $after instanceof \WP_Post ) {
			return $this->rollback( $s, $snapshot, $rev['revision_id'], $user_id, true );
		}
		if ( (string) $after->post_content !== $content || (string) $after->post_excerpt !== (string) $res['excerpt'] ) {
			$warnings[] = 'kses_changed';
			$this->logger->warning(
				'WordPress cleaned some formatting on save.',
				array(
					'channel'       => 'apply',
					'code'          => 'AI-APL-011',
					'suggestion_id' => $id,
				)
			);
		}
		$now     = Clock::now_gmt();
		$applied = 0 === (int) $rev['revision_id'] && '' !== $rev['warning'] ? 0 : RevisionGuard::newest( $pid );
		$done    = $this->machine->transition(
			$id,
			'apply_done',
			array(
				'user_id' => $user_id,
				'set'     => array(
					'decided_gmt'           => $now,
					'decided_by'            => $user_id,
					'applied_gmt'           => $now,
					'applied_hash'          => Hasher::sha256( (string) $after->post_content ),
					'pre_apply_revision_id' => (int) $rev['revision_id'],
					'applied_revision_id'   => $applied,
					'ops_applied'           => count( $picked['accepted'] ),
					'outcome_due_gmt'       => gmdate( 'Y-m-d H:i:s', Clock::now() + 31 * DAY_IN_SECONDS ),
					'last_error'            => '',
				),
			)
		);
		if ( $done instanceof \WP_Error ) {
			return $this->rollback( $s, $snapshot, $rev['revision_id'], $user_id, true );
		}
		if ( ! DisclosureMeta::record(
			$pid,
			array(
				'type'           => 'edit_existing',
				'suggestion_id'  => $id,
				'run_id'         => $s->run_id(),
				'provider'       => (string) ( $row['provider'] ?? '' ),
				'model'          => (string) ( $row['model'] ?? '' ),
				'prompt_version' => (string) ( $row['prompt_version'] ?? '' ),
				'approved_by'    => $user_id,
				'approved_gmt'   => $now,
				'scope'          => array() === $picked['rejected'] ? 'full' : 'partial',
				'ops_applied'    => count( $picked['accepted'] ),
			)
		) ) {
			$warnings[] = 'meta_failed'; // WP-16a: the edit stays applied (SUG-060 step 8 rule).
		}
		$snapshot['applied_excerpt'] = (string) $after->post_excerpt; // Undo refuses when a human changed it later.
		$snapshot['applied_title']   = (string) $after->post_title;
		$payload                     = $s->payload();
		$payload['decisions']        = array(
			'accepted' => $picked['accepted'],
			'rejected' => $picked['rejected'],
		);
		$payload['warnings']         = $warnings;
		$this->repo->set_fields(
			$id,
			array(
				'payload'       => $payload,
				'ops_total'     => count( $s->ops() ),
				'undo_snapshot' => $snapshot,
			)
		);
		clean_post_cache( $pid );
		do_action( 'bbai_purge_post_cache', $pid, (string) get_permalink( $pid ) );
		do_action( 'bbai_after_apply', Suggestion::from_row( $this->repo->find( $id ) ?? $done ), $pid, $applied );
		$this->audit( 'Suggestion applied.', self::AUDIT_APPLIED, $id, $pid, $user_id );
		return array(
			'status'                => 'applied',
			'post_id'               => $pid,
			'pre_apply_revision_id' => (int) $rev['revision_id'],
			'applied_revision_id'   => $applied,
			'ops_applied'           => count( $picked['accepted'] ),
			'warnings'              => $warnings,
			'cache_note'            => CachePurger::note( $pid ), // WP-16c (SUG-172).
		);
	}

	/**
	 * Runs the registered executors of the title/SEO/alt ops after wp_update_post (SUG-052 steps
	 * 10-11). Any false means rollback.
	 *
	 * @param int   $pid   Post.
	 * @param array $extra Ops.
	 * @return bool
	 */
	private function write_extra( int $pid, array $extra ): bool {
		if ( array() === $extra ) {
			return true;
		}
		$ex = apply_filters( 'bbai_op_executors', array() );
		foreach ( $extra as $op ) {
			$fn = is_array( $ex ) ? ( $ex[ OpSchema::key( $op ) ] ?? null ) : null;
			try {
				if ( ! is_callable( $fn ) || true !== call_user_func( $fn, $pid, $op ) ) {
					return false;
				}
			} catch ( \Throwable $e ) {
				return false;
			}
		}
		return true;
	}

	/**
	 * Restores the snapshot after a failed write; status back to proposed (SUG-052 step 15).
	 *
	 * @param Suggestion $s         Suggestion.
	 * @param array      $snapshot  Snapshot.
	 * @param int        $rev       Pre-apply revision id.
	 * @param int        $user_id   User.
	 * @param bool       $attempted Whether a write was attempted.
	 * @return \WP_Error
	 */
	private function rollback( Suggestion $s, array $snapshot, int $rev, int $user_id, bool $attempted ): \WP_Error {
		$pid = $s->post_id();
		$ok  = true;
		if ( $attempted ) {
			clean_post_cache( $pid );
			$now = get_post( $pid, OBJECT, 'raw' );
			if ( $now instanceof \WP_Post && ( $now->post_content !== $snapshot['post_content'] || $now->post_excerpt !== $snapshot['post_excerpt'] || $now->post_title !== $snapshot['post_title'] ) ) {
				try {
					wp_update_post(
						wp_slash(
							array(
								'ID'           => $pid,
								'post_content' => $snapshot['post_content'],
								'post_excerpt' => $snapshot['post_excerpt'],
								'post_title'   => $snapshot['post_title'],
							)
						),
						true
					);
				} catch ( \Throwable $e ) {
					unset( $e );
				}
				clean_post_cache( $pid );
				$now = get_post( $pid, OBJECT, 'raw' );
				$ok  = $now instanceof \WP_Post && $now->post_content === $snapshot['post_content'] && $now->post_excerpt === $snapshot['post_excerpt'] && $now->post_title === $snapshot['post_title'];
			}
			$ok = OpExecutors::restore( $snapshot, $pid )['ok'] && $ok; // WP-16b: SEO fields and alts.
		}
		$this->back( $s->id(), 'apply_failed', $user_id );
		do_action( 'bbai_apply_failed', $s, $ok ? 'apply_failed' : 'rollback_failed' );
		if ( ! $ok ) {
			$this->logger->error(
				'Rollback after a failed apply did not complete.',
				array(
					'channel'       => 'apply',
					'code'          => 'AI-APL-012',
					'suggestion_id' => $s->id(),
					'post_id'       => $pid,
				)
			);
			$this->logger->error(
				'Manual check needed.',
				array(
					'channel'       => 'apply',
					'code'          => 'AI-APL-012',
					'post_id'       => $pid,
					'revision_id'   => $rev,
					'suggestion_id' => $s->id(),
				)
			);
			return SuggestionStateMachine::error(
				'rollback_failed',
				array(
					'id'          => $s->id(),
					'revision_id' => $rev,
				)
			);
		}
		return SuggestionStateMachine::error( 'apply_failed', array( 'id' => $s->id() ) );
	}

	/**
	 * Accepted -> proposed with last_error (no-op when not accepted).
	 *
	 * @param int    $id      Id.
	 * @param string $code    Error code.
	 * @param int    $user_id User.
	 * @return \WP_Error
	 */
	private function back( int $id, string $code, int $user_id ): \WP_Error {
		$this->machine->transition(
			$id,
			'apply_failed',
			array(
				'user_id' => $user_id,
				'set'     => array( 'last_error' => $code ),
			)
		);
		return SuggestionStateMachine::error( $code, array( 'id' => $id ) );
	}

	/**
	 * Accepted op set: ids exist, at least one, supported, depends_on closed (SUG-051 step 5).
	 *
	 * @param Suggestion $s        Suggestion.
	 * @param string[]   $accepted Ids.
	 * @return array|\WP_Error {ops, accepted, rejected}
	 */
	private function accepted_ops( Suggestion $s, array $accepted ) {
		$ops  = array_values( array_filter( $s->ops(), 'is_array' ) );
		$pick = array();
		$ids  = array();
		$rej  = array();
		foreach ( $ops as $i => $op ) {
			$oid = OpSchema::id( $op, $i );
			if ( in_array( $oid, $accepted, true ) ) {
				$pick[ $oid ] = $op;
				$ids[]        = $oid;
			} else {
				$rej[] = $oid;
			}
		}
		foreach ( $pick as $oid => $op ) {
			if ( ! self::runnable( $op ) && OpExecutors::is_seo( $op ) ) {
				unset( $pick[ $oid ] ); // SUG-113 e: SEO copy item without an adapter; never blocks, never written.
				$ids   = array_values( array_diff( $ids, array( $oid ) ) );
				$rej[] = $oid;
			}
		}
		if ( array() === $pick ) {
			return SuggestionStateMachine::error( 'no_op_accepted', array( 'id' => $s->id() ) );
		}
		foreach ( $pick as $oid => $op ) {
			if ( ! self::runnable( $op ) ) {
				return SuggestionStateMachine::error( 'unsupported_op', array( 'op_ids' => array( $oid ) ) );
			}
			foreach ( (array) ( $op['depends_on'] ?? array() ) as $dep ) {
				if ( ! isset( $pick[ (string) $dep ] ) ) {
					return SuggestionStateMachine::error( 'depends_missing', array( 'op_ids' => array( $oid ) ) );
				}
			}
		}
		return array(
			'ops'      => array_values( $pick ),
			'accepted' => $ids,
			'rejected' => $rej,
		);
	}

	/**
	 * Whether an op can run: a v1 op, or a WP-16b title/SEO/alt op with a registered executor.
	 *
	 * @param array         $op   Op.
	 * @param \WP_Post|null $post Post (PostTypeRules, WP-16d), or null.
	 * @return bool
	 */
	private static function runnable( array $op, $post = null ): bool {
		if ( 'ok' !== OpSchema::support( $op, array( 'post' => $post ) ) ) {
			return false;
		}
		return in_array( OpSchema::key( $op ), OpSchema::SUPPORTED, true ) || OpExecutors::is_extra( $op );
	}

	/**
	 * Why a post cannot be written ('' = fine): missing, trash, unsupported type, builder (SUG-173).
	 *
	 * @param \WP_Post|null $post Post.
	 * @return string
	 */
	private static function post_problem( $post ): string {
		if ( ! $post instanceof \WP_Post ) {
			return 'missing';
		}
		if ( 'trash' === $post->post_status ) {
			return 'trash';
		}
		if ( ! in_array( $post->post_type, Eligibility::post_types(), true ) ) {
			return 'post_type';
		}
		return '';
	}

	/**
	 * Precondition 6 (SUG-173/174, WP-16d): first picked op the post type rules refuse ('' = none).
	 *
	 * @param \WP_Post $post Post.
	 * @param array    $ops  Picked ops.
	 * @return string builder_managed | op_not_allowed | ''
	 */
	private static function op_problem( \WP_Post $post, array $ops ): string {
		foreach ( $ops as $op ) {
			if ( is_array( $op ) && ! PostTypeRules::allows( $post, $op ) ) {
				return '' !== Builder_Detector::detect( $post ) ? 'builder_managed' : 'op_not_allowed';
			}
		}
		return '';
	}

	/**
	 * An accepted excerpt op while the excerpt changed since the suggestion was made (A-15-6).
	 * The op's old_value is compared when present; else any edit after base_modified_gmt counts.
	 *
	 * @param array    $row  Row.
	 * @param \WP_Post $post Fresh post.
	 * @param array    $ops  Accepted ops.
	 * @return bool
	 */
	private function excerpt_stale( array $row, \WP_Post $post, array $ops ): bool {
		foreach ( $ops as $op ) {
			$key = OpSchema::key( $op );
			$tgt = OpExecutors::target( $op );
			if ( 'update_meta:excerpt' !== $key && 'title' !== $tgt && 0 !== strpos( $tgt, 'seo:' ) ) {
				continue;
			}
			if ( array_key_exists( 'old_value', $op ) ) {
				$now = 'title' === $tgt ? (string) $post->post_title : ( 'update_meta:excerpt' === $key ? (string) $post->post_excerpt : SeoRegistry::active()->get( (int) $post->ID, substr( $tgt, 4 ) ) );
				if ( (string) $op['old_value'] !== $now ) {
					return true;
				}
				continue;
			}
			$base = (string) ( $row['base_modified_gmt'] ?? '' );
			if ( '' !== $base && (string) $post->post_modified_gmt !== $base && ! self::base_matches( $row, $post ) ) {
				return true;
			}
		}
		return false;
	}

	/**
	 * Hash guard fast path: base_hash equals content_hash( title, content ) (DAT-030) or WP-14's
	 * sha256 of the content.
	 *
	 * @param array    $row  Row.
	 * @param \WP_Post $post Post.
	 * @return bool
	 */
	public static function base_matches( array $row, \WP_Post $post ): bool {
		$base = (string) ( $row['base_hash'] ?? '' );
		if ( '' === $base ) {
			return false;
		}
		return hash_equals( $base, Hasher::content_hash( (string) $post->post_title, (string) $post->post_content ) ) || hash_equals( $base, Hasher::sha256( (string) $post->post_content ) );
	}

	/**
	 * Applied row: already_applied with the stored result and 409 data.
	 *
	 * @param array $row Row.
	 * @return \WP_Error
	 */
	private function already( array $row ): \WP_Error {
		return SuggestionStateMachine::error(
			'already_applied',
			array(
				'status' => 409,
				'id'     => (int) $row['id'],
				'result' => array(
					'status'                => 'applied',
					'post_id'               => (int) $row['post_id'],
					'pre_apply_revision_id' => (int) ( $row['pre_apply_revision_id'] ?? 0 ),
					'applied_revision_id'   => (int) ( $row['applied_revision_id'] ?? 0 ),
					'ops_applied'           => (int) ( $row['ops_applied'] ?? 0 ),
				),
			)
		);
	}

	/**
	 * New post: delegated to WP-16a NewPostCreator (container apply.newpost).
	 *
	 * @param array $row     Row.
	 * @param array $inputs  Needs-input values from the same call.
	 * @param int   $user_id User.
	 * @return array|\WP_Error
	 */
	private function new_post( array $row, array $inputs, int $user_id ) {
		$creator = null === $this->newpost ? null : call_user_func( $this->newpost );
		if ( ! is_object( $creator ) || ! method_exists( $creator, 'create' ) ) {
			return SuggestionStateMachine::error( 'not_available', array( 'id' => (int) $row['id'] ) );
		}
		return $creator->create( $row, $inputs, $user_id );
	}

	/**
	 * Fresh raw post after clean_post_cache().
	 *
	 * @param int $post_id Post.
	 * @return \WP_Post|null
	 */
	private static function fresh( int $post_id ): ?\WP_Post {
		if ( $post_id <= 0 ) {
			return null;
		}
		clean_post_cache( $post_id );
		$p = get_post( $post_id, OBJECT, 'raw' );
		return $p instanceof \WP_Post ? $p : null;
	}

	/**
	 * Link resolver of a row (D-109): payload link_map through Link_Target_Builder (published,
	 * eligible, bbai_link_target_ok), noindex targets removed.
	 *
	 * @param Suggestion $s Suggestion.
	 * @return Link_Target_Builder
	 */
	private static function links( Suggestion $s ): Link_Target_Builder {
		$map = $s->payload()['link_map'] ?? array();
		$map = is_array( $map ) ? $map : array();
		foreach ( $map as $lid => $pid ) {
			if ( self::noindex( (int) $pid ) ) {
				unset( $map[ $lid ] ); // Resolves to plain text.
			}
		}
		return ( new Link_Target_Builder() )->load( $map );
	}

	/**
	 * Target marked noindex by Yoast SEO or Rank Math post meta (D-109; WP-16 adapters may add more
	 * through bbai_link_target_ok).
	 *
	 * @param int $post_id Post.
	 * @return bool
	 */
	private static function noindex( int $post_id ): bool {
		if ( $post_id <= 0 ) {
			return false;
		}
		return SeoRegistry::noindex( $post_id ); // WP-16b: SEO meta keys live only in Seo/.
	}

	/**
	 * Live markup of an op target (serialized block, or the classic leaf text).
	 *
	 * @param \WP_Post $post   Post.
	 * @param array    $leaves Leaves.
	 * @param array    $op     Op.
	 * @param string   $path   Located path.
	 * @return string
	 */
	private static function before_markup( \WP_Post $post, array $leaves, array $op, string $path ): string {
		if ( 'update_meta' === (string) ( $op['op'] ?? '' ) ) {
			return 'excerpt' === (string) ( $op['meta_field'] ?? '' ) ? (string) $post->post_excerpt : '';
		}
		if ( '' === $path ) {
			return '';
		}
		if ( has_blocks( $post->post_content ) ) {
			$list  = parse_blocks( $post->post_content );
			$block = null;
			foreach ( explode( '.', $path ) as $seg ) {
				$list  = array_values(
					array_filter(
						(array) $list,
						static function ( $b ) {
							return is_array( $b ) && null !== ( $b['blockName'] ?? null );
						}
					)
				);
				$block = $list[ (int) $seg ] ?? null;
				if ( ! is_array( $block ) ) {
					return '';
				}
				$list = $block['innerBlocks'] ?? array();
			}
			return is_array( $block ) ? serialize_block( $block ) : '';
		}
		foreach ( $leaves as $leaf ) {
			if ( (string) $leaf['path'] === $path ) {
				return (string) $leaf['text'];
			}
		}
		return '';
	}

	/**
	 * Refusal line (ids and codes only).
	 *
	 * @param int    $id      Id.
	 * @param string $code    Code.
	 * @param int    $user_id User.
	 * @return void
	 */
	private function refused( int $id, string $code, int $user_id ): void {
		$this->logger->warning(
			'Apply refused.',
			array(
				'channel'       => 'apply',
				'code'          => $code,
				'suggestion_id' => $id,
				'user_id'       => $user_id,
			)
		);
	}

	/**
	 * Audit row (ids only, SUG-175).
	 *
	 * @param string $message Message.
	 * @param string $code    Code.
	 * @param int    $id      Suggestion.
	 * @param int    $post_id Post.
	 * @param int    $user_id User.
	 * @return void
	 */
	private function audit( string $message, string $code, int $id, int $post_id, int $user_id ): void {
		$ctx = array(
			'channel'       => 'apply',
			'code'          => $code,
			'suggestion_id' => $id,
			'post_id'       => $post_id,
			'user_id'       => $user_id,
		);
		if ( method_exists( $this->logger, 'audit' ) ) {
			$this->logger->audit( $message, $ctx );
			return;
		}
		$this->logger->info( $message, $ctx );
	}
}
