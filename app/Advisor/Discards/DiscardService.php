<?php
/**
 * Discards, restore and discard undo (SRS 07 SUG-081..083, SUG-102..105, SUG-152/177; WP-15a).
 *
 * @package BuddyBot\Advisor
 */

namespace BuddyBot\Advisor\Discards;

use BuddyBot\Advisor\Contracts\Logger;
use BuddyBot\Advisor\Pipeline\Fingerprinter;
use BuddyBot\Advisor\Pipeline\Language;
use BuddyBot\Advisor\Storage\Options;
use BuddyBot\Advisor\Storage\Repository\DiscardRepository;
use BuddyBot\Advisor\Storage\Repository\SuggestionRepository;
use BuddyBot\Advisor\Suggestions\Suggestion;
use BuddyBot\Advisor\Suggestions\SuggestionStateMachine;
use BuddyBot\Advisor\Support\Clock;
use BuddyBot\Advisor\Support\Hasher;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * A discard writes the `discards` row and the suggestion transition in ONE transaction and returns
 * an undo token valid 10 s. Restore marks the row restored and returns the suggestion to `proposed`
 * (or `expired` past TTL). Bulk discard: idea/permanent only, max 50, permanent needs the typed
 * word. There is no bulk accept anywhere (SUG-152).
 */
final class DiscardService {

	public const SCOPE_OF      = array(
		'regenerate' => 'variant',
		'idea'       => 'idea',
		'permanent'  => 'permanent',
	);
	public const ACTION_OF     = array(
		'regenerate' => 'regenerate',
		'idea'       => 'discard_idea',
		'permanent'  => 'discard_permanent',
	);
	public const REASONS       = array( 'not_relevant', 'off_brand', 'already_covered', 'wrong_audience', 'low_quality', 'wrong_angle', 'too_generic', 'wrong_tone', 'factual_doubt', 'too_long', 'too_short', 'other' );
	public const UNDO_SECONDS  = 10;
	public const MAX_BULK      = 50;
	public const CONFIRM_BULK  = 'DISCARD';
	public const CONFIRM_CLEAR = 'CLEAR';
	public const DEFAULT_TTL   = 45;
	public const AUDIT_CLEAR   = 'AI-SUG-117';
	public const AUDIT_RESTORE = 'AI-SUG-118';

	/**
	 * Suggestions.
	 *
	 * @var SuggestionRepository
	 */
	private SuggestionRepository $suggestions;

	/**
	 * Discards.
	 *
	 * @var DiscardRepository
	 */
	private DiscardRepository $discards;

	/**
	 * State machine.
	 *
	 * @var SuggestionStateMachine
	 */
	private SuggestionStateMachine $machine;

	/**
	 * Logger.
	 *
	 * @var Logger
	 */
	private Logger $logger;

	/**
	 * Constructor.
	 *
	 * @param SuggestionRepository   $suggestions Suggestions.
	 * @param DiscardRepository      $discards    Discards.
	 * @param SuggestionStateMachine $machine     State machine.
	 * @param Logger                 $logger      Logger.
	 */
	public function __construct( SuggestionRepository $suggestions, DiscardRepository $discards, SuggestionStateMachine $machine, Logger $logger ) {
		$this->suggestions = $suggestions;
		$this->discards    = $discards;
		$this->machine     = $machine;
		$this->logger      = $logger;
	}

	/**
	 * TTL in days (filter bbai_suggestion_ttl_days, default 45).
	 *
	 * @return int
	 */
	public static function ttl_days(): int {
		return max( 1, (int) apply_filters( 'bbai_suggestion_ttl_days', self::DEFAULT_TTL ) );
	}

	/**
	 * Discards a suggestion.
	 *
	 * @param int    $id      Suggestion id.
	 * @param string $mode    regenerate|idea|permanent.
	 * @param array  $reason  {code, note}.
	 * @param int    $user_id Acting user.
	 * @return array|\WP_Error {suggestion, discard_id, undo_token, undo_until}
	 */
	public function discard( int $id, string $mode, array $reason, int $user_id ) {
		if ( ! isset( self::SCOPE_OF[ $mode ] ) ) {
			return SuggestionStateMachine::error( 'invalid_param', array( 'field' => 'mode' ) );
		}
		$row = $this->suggestions->find( $id );
		if ( null === $row ) {
			return SuggestionStateMachine::error( 'not_found', array( 'id' => $id ) );
		}
		$action = self::ACTION_OF[ $mode ];
		$from   = (string) $row['status'];
		if ( null === SuggestionStateMachine::allowed( $from, $action ) ) {
			return $this->machine->transition( $id, $action, array( 'user_id' => $user_id ) );
		}
		$code   = in_array( (string) ( $reason['code'] ?? '' ), self::REASONS, true ) ? (string) $reason['code'] : 'other';
		$note   = mb_substr( sanitize_text_field( (string) ( $reason['note'] ?? '' ) ), 0, 200 );
		$record = $this->record( $row, self::SCOPE_OF[ $mode ], $code, $note, $user_id );
		$set    = array(
			'discard_mode'   => $mode,
			'discard_reason' => $code,
		);
		if ( 'regenerate' === $mode ) {
			$set['regen_reasons'] = array(
				'codes' => array( $code ),
				'note'  => $note,
			);
		}
		$failure = null;
		try {
			$done = $this->discards->atomic(
				function () use ( $record, $id, $action, $user_id, $set, &$failure ) {
					$did = $this->discards->insert( $record );
					if ( $did <= 0 ) {
						$failure = SuggestionStateMachine::error( 'internal' );
						throw new \RuntimeException( 'discard row' );
					}
					$res = $this->machine->transition(
						$id,
						$action,
						array(
							'user_id' => $user_id,
							'set'     => $set,
						)
					);
					if ( $res instanceof \WP_Error ) {
						$failure = $res;
						throw new \RuntimeException( 'transition' );
					}
					return array( $did, $res );
				}
			);
		} catch ( \Throwable $e ) {
			unset( $e );
			return $failure instanceof \WP_Error ? $failure : SuggestionStateMachine::error( 'internal' );
		}
		list( $did, $after ) = $done;
		$token               = wp_generate_password( 32, false, false );
		set_transient(
			Options::DISCARD_UNDO_PREFIX . $id,
			array(
				'hash'       => wp_hash( $token ),
				'discard_id' => (int) $did,
				'from'       => $from,
				'at'         => Clock::now(),
				'user'       => $user_id,
			),
			MINUTE_IN_SECONDS
		);
		do_action( 'bbai_suggestion_discarded', Suggestion::from_row( $after ), $mode );
		return array(
			'suggestion' => $after,
			'discard_id' => (int) $did,
			'undo_token' => $token,
			'undo_until' => Clock::now_gmt( self::UNDO_SECONDS ),
		);
	}

	/**
	 * Undoes a discard within 10 s: deletes the just-created row and reverts the transition.
	 *
	 * @param int    $id      Suggestion id.
	 * @param string $token   Undo token from discard().
	 * @param int    $user_id Acting user.
	 * @return array|\WP_Error Suggestion row.
	 */
	public function undo( int $id, string $token, int $user_id ) {
		$key   = Options::DISCARD_UNDO_PREFIX . $id;
		$state = get_transient( $key );
		if ( ! is_array( $state ) || '' === $token || ! hash_equals( (string) ( $state['hash'] ?? '' ), wp_hash( $token ) ) ) {
			return SuggestionStateMachine::error( 'undo_expired', array( 'id' => $id ) );
		}
		if ( (int) ( $state['user'] ?? 0 ) !== $user_id ) {
			return SuggestionStateMachine::error( 'forbidden', array( 'id' => $id ) ); // D-109 (c): only the discarding user.
		}
		$at = (int) ( $state['at'] ?? 0 );
		if ( Clock::now() - $at > self::UNDO_SECONDS ) {
			delete_transient( $key );
			return SuggestionStateMachine::error( 'undo_expired', array( 'id' => $id ) );
		}
		$failure = null;
		try {
			$res = $this->discards->atomic(
				function () use ( $state, $at, $id, $user_id, &$failure ) {
					if ( ! $this->discards->delete_by_id_if_recent( (int) $state['discard_id'], gmdate( 'Y-m-d H:i:s', $at ) ) ) {
						$failure = SuggestionStateMachine::error( 'undo_expired', array( 'id' => $id ) );
						throw new \RuntimeException( 'discard row' );
					}
					$r = $this->machine->transition(
						$id,
						'restore',
						array(
							'user_id' => $user_id,
							'to'      => (string) $state['from'],
							'set'     => array(
								'discard_mode'   => '',
								'discard_reason' => '',
								'decided_gmt'    => null,
								'decided_by'     => 0,
							),
						)
					);
					if ( $r instanceof \WP_Error ) {
						$failure = $r;
						throw new \RuntimeException( 'transition' );
					}
					return $r;
				}
			);
		} catch ( \Throwable $e ) {
			unset( $e );
			return $failure instanceof \WP_Error ? $failure : SuggestionStateMachine::error( 'internal' );
		}
		delete_transient( $key );
		return $res;
	}

	/**
	 * Restores a discard (SUG-105); the linked discarded suggestion returns to proposed, or expired
	 * when past its TTL.
	 *
	 * @param int $discard_id Discard id.
	 * @param int $user_id    Acting user.
	 * @return array|\WP_Error {discard_id, suggestion (row or null)}
	 */
	public function restore( int $discard_id, int $user_id ) {
		$d = $this->discards->find( $discard_id );
		if ( null === $d || null !== $d['restored_gmt'] ) {
			return SuggestionStateMachine::error( 'not_found', array( 'id' => $discard_id ) );
		}
		$sid     = (int) $d['suggestion_id'];
		$row     = $sid > 0 ? $this->suggestions->find( $sid ) : null;
		$revert  = null !== $row && in_array( (string) $row['status'], array( 'discarded_idea', 'discarded_permanent' ), true );
		$to      = $revert && $this->past_ttl( $row ) ? 'expired' : 'proposed';
		$failure = null;
		try {
			$res = $this->discards->atomic(
				function () use ( $discard_id, $sid, $revert, $to, $user_id, &$failure ) {
					if ( ! $this->discards->restore( $discard_id ) ) {
						$failure = SuggestionStateMachine::error( 'not_found', array( 'id' => $discard_id ) );
						throw new \RuntimeException( 'restore' );
					}
					if ( ! $revert ) {
						return null;
					}
					$r = $this->machine->transition(
						$sid,
						'restore',
						array(
							'user_id' => $user_id,
							'to'      => $to,
							'set'     => array(
								'discard_mode'   => '',
								'discard_reason' => '',
							),
						)
					);
					if ( $r instanceof \WP_Error ) {
						$failure = $r;
						throw new \RuntimeException( 'transition' );
					}
					return $r;
				}
			);
		} catch ( \Throwable $e ) {
			unset( $e );
			return $failure instanceof \WP_Error ? $failure : SuggestionStateMachine::error( 'internal' );
		}
		$this->audit( self::AUDIT_RESTORE, 'Discard restored.', $user_id, array( 'discard_id' => $discard_id ) );
		return array(
			'discard_id' => $discard_id,
			'suggestion' => $res,
		);
	}

	/**
	 * Bulk discard (idea|permanent), max 50 rows; permanent needs the typed word.
	 *
	 * @param int[]  $ids          Suggestion ids.
	 * @param string $mode         idea|permanent.
	 * @param array  $reason       {code, note}.
	 * @param int    $user_id      Acting user.
	 * @param string $confirmation Typed word for permanent (CONFIRM_BULK).
	 * @return array|\WP_Error {done: id => discard_id, failed: id => error code}
	 */
	public function bulk( array $ids, string $mode, array $reason, int $user_id, string $confirmation = '' ) {
		$ids = array_values( array_unique( array_filter( array_map( 'intval', $ids ) ) ) );
		if ( ! in_array( $mode, array( 'idea', 'permanent' ), true ) || array() === $ids || count( $ids ) > self::MAX_BULK ) {
			return SuggestionStateMachine::error( 'invalid_param', array( 'field' => array() === $ids || count( $ids ) > self::MAX_BULK ? 'ids' : 'mode' ) );
		}
		if ( 'permanent' === $mode && self::CONFIRM_BULK !== $confirmation ) {
			return SuggestionStateMachine::error( 'invalid_param', array( 'field' => 'confirmation' ) );
		}
		$out = array(
			'done'   => array(),
			'failed' => array(),
		);
		foreach ( $ids as $id ) {
			$r = $this->discard( $id, $mode, $reason, $user_id );
			if ( $r instanceof \WP_Error ) {
				$out['failed'][ $id ] = $r->get_error_code();
				continue;
			}
			$out['done'][ $id ] = $r['discard_id'];
		}
		return $out;
	}

	/**
	 * "Clear all discards": restores every active row after the typed word; logged.
	 *
	 * @param string $typed_confirmation Must equal CONFIRM_CLEAR.
	 * @param int    $user_id            Acting user.
	 * @return int|\WP_Error Rows restored.
	 */
	public function clear_all( string $typed_confirmation, int $user_id ) {
		if ( self::CONFIRM_CLEAR !== $typed_confirmation ) {
			return SuggestionStateMachine::error( 'invalid_param', array( 'field' => 'confirmation' ) );
		}
		$n = $this->discards->restore_all( $user_id );
		$this->audit( self::AUDIT_CLEAR, 'All discards cleared.', $user_id, array( 'rows' => $n ) );
		return $n;
	}

	/**
	 * Active idea/permanent discards (SUG-105 list data; WP-17 serves it).
	 *
	 * @param array $filters scope, post_id, type.
	 * @param int   $limit   Page size.
	 * @param int   $offset  Offset.
	 * @return array[]
	 */
	public function list_active( array $filters, int $limit, int $offset ): array {
		return $this->discards->active_list( $filters, $limit, $offset );
	}

	/**
	 * The discards row of a suggestion (fp columns copied; tokens from Fingerprinter, A-15-9).
	 *
	 * @param array  $row     Suggestion row.
	 * @param string $scope   Scope.
	 * @param string $code    Reason code.
	 * @param string $note    Reason note.
	 * @param int    $user_id User.
	 * @return array
	 */
	private function record( array $row, string $scope, string $code, string $note, int $user_id ): array {
		$pid     = (int) $row['post_id'];
		$payload = is_array( $row['payload'] ?? null ) ? $row['payload'] : array();
		$title   = (string) ( $row['title'] ?? '' );
		$lang    = Language::of_post( $pid );
		$item    = array(
			'type'           => (string) $row['type'],
			'target_post_id' => $pid,
			'working_title'  => $title,
			'primary_query'  => (string) ( $payload['primary_query'] ?? $title ),
		);
		$fp      = Fingerprinter::for_item( $item, $lang );
		$text    = '';
		if ( 'variant' === $scope ) {
			foreach ( Suggestion::from_row( $row )->ops() as $op ) {
				$text .= (string) ( $op['new_html'] ?? '' ) . "\n" . (string) ( $op['new_value'] ?? '' ) . "\n";
			}
			if ( '' === trim( $text ) ) {
				$text = (string) wp_json_encode( $payload['post'] ?? $payload );
			}
		}
		return array(
			'scope'         => $scope,
			'post_id'       => $pid,
			'type'          => (string) $row['type'],
			'fp_exact'      => (string) ( $row['fp_exact'] ?? '' ),
			'fp_topic'      => (string) ( $row['fp_topic'] ?? '' ),
			'fp_content'    => 'variant' === $scope ? Hasher::sha1( Hasher::normalise_content( $text ) ) : '',
			'simhash'       => (string) ( $row['simhash'] ?? '' ),
			'tokens'        => (string) $fp['tokens'],
			'title'         => mb_substr( $title, 0, 255 ),
			'reason_code'   => $code,
			'reason_note'   => $note,
			'suggestion_id' => (int) $row['id'],
			'created_by'    => $user_id,
		);
	}

	/**
	 * Whether a row is past its TTL (expires_gmt, else created_gmt + TTL; A-15-11).
	 *
	 * @param array $row Row.
	 * @return bool
	 */
	private function past_ttl( array $row ): bool {
		$exp = (string) ( $row['expires_gmt'] ?? '' );
		if ( '' === $exp ) {
			$exp = gmdate( 'Y-m-d H:i:s', (int) strtotime( (string) $row['created_gmt'] . ' UTC' ) + self::ttl_days() * DAY_IN_SECONDS );
		}
		return $exp <= Clock::now_gmt();
	}

	/**
	 * One audit line (ids and counts only).
	 *
	 * @param string $code    Code.
	 * @param string $message Message.
	 * @param int    $user_id User.
	 * @param array  $extra   Ids.
	 * @return void
	 */
	private function audit( string $code, string $message, int $user_id, array $extra ): void {
		$ctx = array(
			'channel' => 'suggestion',
			'code'    => $code,
			'user_id' => $user_id,
		) + $extra;
		if ( method_exists( $this->logger, 'audit' ) ) {
			$this->logger->audit( $message, $ctx );
			return;
		}
		$this->logger->info( $message, $ctx );
	}
}
