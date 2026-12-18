<?php
/**
 * Undo of an applied suggestion (SRS 07 SUG-054, SUG-081; WP-15b).
 *
 * @package BuddyBot\Advisor
 */

namespace BuddyBot\Advisor\Apply;

use BuddyBot\Advisor\Cache\CachePurger;
use BuddyBot\Advisor\Contracts\Logger;
use BuddyBot\Advisor\Jobs\Lock;
use BuddyBot\Advisor\Seo\OpExecutors;
use BuddyBot\Advisor\Storage\Repository\SuggestionRepository;
use BuddyBot\Advisor\Suggestions\SuggestionStateMachine;
use BuddyBot\Advisor\Support\Clock;
use BuddyBot\Advisor\Support\Hasher;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Same approval-only checks as apply. Undo only while the post is unchanged since the apply
 * (sha256 of the content equals applied_hash and the title equals the snapshot title), within
 * bbai_undo_days (30) of applied_gmt. Restores the pre-apply revision when it exists, else the
 * snapshot content and excerpt. Status stays `applied`; undone_gmt is set. Never post_status.
 */
final class UndoService {

	public const DAYS = 30;

	public const AUDIT_UNDONE = 'AI-SUG-120';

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
	 * Constructor.
	 *
	 * @param SuggestionRepository   $repo    Suggestions.
	 * @param SuggestionStateMachine $machine Machine.
	 * @param Lock                   $lock    Lock.
	 * @param Logger                 $logger  Logger.
	 */
	public function __construct( SuggestionRepository $repo, SuggestionStateMachine $machine, Lock $lock, Logger $logger ) {
		$this->repo    = $repo;
		$this->machine = $machine;
		$this->lock    = $lock;
		$this->logger  = $logger;
	}

	/**
	 * Undo window in days (filter bbai_undo_days).
	 *
	 * @return int
	 */
	public static function days(): int {
		return max( 0, (int) apply_filters( 'bbai_undo_days', self::DAYS ) );
	}

	/**
	 * Whether undo is possible now.
	 *
	 * @param int $id Suggestion id.
	 * @return array{ok:bool,code:string,compare_url:string}
	 */
	public function can_undo( int $id ): array {
		$row = $this->repo->find( $id );
		$chk = null === $row ? 'not_found' : $this->check( $row );
		$pid = null === $row ? 0 : (int) $row['post_id'];
		return array(
			'ok'          => '' === $chk,
			'code'        => $chk,
			'compare_url' => self::compare_url( $pid, null === $row ? 0 : (int) $row['applied_revision_id'] ),
		);
	}

	/**
	 * Undoes an applied suggestion.
	 *
	 * @param int $id      Suggestion id.
	 * @param int $user_id Acting user.
	 * @return array|\WP_Error {status, post_id, restored_from}
	 */
	public function undo( int $id, int $user_id ) {
		try {
			return $this->run( $id, $user_id );
		} catch ( \Throwable $e ) {
			return SuggestionStateMachine::error( 'internal', array( 'id' => $id ) );
		}
	}

	/**
	 * Undo body.
	 *
	 * @param int $id      Id.
	 * @param int $user_id User.
	 * @return array|\WP_Error
	 */
	private function run( int $id, int $user_id ) {
		$row = $this->repo->find( $id );
		if ( null === $row ) {
			return SuggestionStateMachine::error( 'not_found', array( 'id' => $id ) );
		}
		$pid    = (int) $row['post_id'];
		$denied = ApplyService::denied( $user_id, $pid );
		if ( null !== $denied ) {
			return $denied;
		}
		$handle = $this->lock->try_acquire( 'apply_' . $pid, ApplyService::LOCK_TTL );
		if ( null === $handle ) {
			return SuggestionStateMachine::error( 'apply_locked', array( 'id' => $id ) );
		}
		try {
			$row = $this->repo->find( $id ) ?? $row;
			$chk = $this->check( $row );
			if ( '' !== $chk ) {
				$data = array( 'id' => $id );
				if ( 'post_changed_since_apply' === $chk ) {
					$data['compare_url'] = self::compare_url( $pid, (int) $row['applied_revision_id'] );
				}
				return SuggestionStateMachine::error( $chk, $data );
			}
			$snap = is_array( $row['undo_snapshot'] ?? null ) ? $row['undo_snapshot'] : array();
			$rev  = (int) ( $row['pre_apply_revision_id'] ?? 0 );
			$from = 'snapshot';
			if ( $rev > 0 && get_post( $rev ) instanceof \WP_Post ) {
				$from = 'revision';
				$done = wp_restore_post_revision( $rev );
				if ( ! $done ) {
					return SuggestionStateMachine::error( 'rollback_failed', array( 'id' => $id ) );
				}
			} else {
				$done = wp_update_post(
					wp_slash(
						array(
							'ID'           => $pid,
							'post_content' => (string) ( $snap['post_content'] ?? '' ),
							'post_excerpt' => (string) ( $snap['post_excerpt'] ?? '' ),
							'post_title'   => (string) ( $snap['post_title'] ?? '' ),
						)
					),
					true
				);
				if ( $done instanceof \WP_Error ) {
					return SuggestionStateMachine::error( 'rollback_failed', array( 'id' => $id ) );
				}
			}
			foreach ( (array) ( $snap['meta'] ?? array() ) as $key => $value ) {
				update_post_meta( $pid, (string) $key, wp_slash( $value ) );
			}
			$extra = OpExecutors::restore( $snap, $pid ); // WP-16b: SEO fields through the adapter, image alts.
			foreach ( $extra['warnings'] as $w ) {
				$this->logger->warning(
					'SEO fields were not restored because the SEO plugin changed since the apply.',
					array(
						'channel'       => 'apply',
						'code'          => 'AI-APL-023',
						'suggestion_id' => $id,
						'warning'       => $w,
					)
				);
			}
			$res = $this->machine->transition( $id, 'undo', array( 'user_id' => $user_id ) );
			if ( $res instanceof \WP_Error ) {
				return $res;
			}
			clean_post_cache( $pid );
			do_action( 'bbai_purge_post_cache', $pid, (string) get_permalink( $pid ) );
			do_action( 'bbai_suggestion_undone', $id, $pid );
			$ctx = array(
				'channel'       => 'apply',
				'code'          => self::AUDIT_UNDONE,
				'suggestion_id' => $id,
				'post_id'       => $pid,
				'user_id'       => $user_id,
			);
			if ( method_exists( $this->logger, 'audit' ) ) {
				$this->logger->audit( 'Suggestion undone.', $ctx );
			} else {
				$this->logger->info( 'Suggestion undone.', $ctx );
			}
			return array(
				'status'        => 'undone',
				'post_id'       => $pid,
				'restored_from' => $from,
				'warnings'      => $extra['warnings'],
				'cache_note'    => CachePurger::note( $pid ), // WP-16c (SUG-172).
			);
		} finally {
			$this->lock->release( $handle );
		}
	}

	/**
	 * '' when undo is allowed, else the internal code.
	 *
	 * @param array $row Row.
	 * @return string
	 */
	private function check( array $row ): string {
		if ( 'applied' !== (string) $row['status'] || ! empty( $row['undone_gmt'] ) || '' === (string) ( $row['applied_hash'] ?? '' ) ) {
			return 'invalid_transition';
		}
		$at = strtotime( (string) $row['applied_gmt'] . ' UTC' );
		if ( false === $at || Clock::now() - $at > self::days() * DAY_IN_SECONDS ) {
			return 'undo_expired';
		}
		$pid = (int) $row['post_id'];
		clean_post_cache( $pid );
		$post = get_post( $pid, OBJECT, 'raw' );
		if ( ! $post instanceof \WP_Post ) {
			return 'post_unavailable';
		}
		$snap    = is_array( $row['undo_snapshot'] ?? null ) ? $row['undo_snapshot'] : array();
		$title   = isset( $snap['applied_title'] ) ? (string) $snap['applied_title'] : ( isset( $snap['post_title'] ) ? (string) $snap['post_title'] : (string) $post->post_title );
		$excerpt = isset( $snap['applied_excerpt'] ) ? (string) $snap['applied_excerpt'] : (string) $post->post_excerpt;
		if ( ! hash_equals( (string) $row['applied_hash'], Hasher::sha256( (string) $post->post_content ) ) || $title !== (string) $post->post_title || $excerpt !== (string) $post->post_excerpt ) {
			return 'post_changed_since_apply';
		}
		return '';
	}

	/**
	 * Core revision compare screen URL.
	 *
	 * @param int $post_id     Post.
	 * @param int $revision_id Revision (0 = post's latest).
	 * @return string
	 */
	private static function compare_url( int $post_id, int $revision_id ): string {
		if ( $post_id <= 0 ) {
			return '';
		}
		return $revision_id > 0 ? admin_url( 'revision.php?revision=' . $revision_id ) : admin_url( 'revision.php?post=' . $post_id );
	}
}
