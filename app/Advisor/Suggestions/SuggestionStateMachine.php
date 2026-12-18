<?php
/**
 * Suggestion state machine (SRS 07 SUG-080..083, WP-15a).
 *
 * @package BuddyBot\Advisor
 */

namespace BuddyBot\Advisor\Suggestions;

use BuddyBot\Advisor\Contracts\Logger;
use BuddyBot\Advisor\Storage\Repository\SuggestionRepository;
use BuddyBot\Advisor\Support\Clock;
use BuddyBot\Advisor\Support\ErrorCatalogue;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * The only writer of `suggestions.status` after WP-14's initial insert (SUG-082). Every change is a
 * compare-and-set on the current status, one audit line (channel suggestion, ids and codes only) and
 * the action bbai_suggestion_status_changed( $id, $new, $old ) after the write.
 */
final class SuggestionStateMachine {

	/**
	 * From => action => allowed targets (first = default). Several targets: the caller picks one in
	 * $context['to'] (save_inputs, regen_failed, restore, undo of a discard).
	 */
	public const TRANSITIONS = array(
		'proposed'             => array(
			'save_inputs'       => array( 'proposed', 'needs_input' ),
			'accept'            => array( 'accepted' ),
			'regenerate'        => array( 'regenerate_requested' ),
			'discard_idea'      => array( 'discarded_idea' ),
			'discard_permanent' => array( 'discarded_permanent' ),
			'expire'            => array( 'expired' ),
			'stale'             => array( 'stale' ),
			'fail'              => array( 'failed' ),
			'task_done'         => array( 'applied' ),
		),
		'needs_input'          => array(
			'save_inputs'       => array( 'proposed', 'needs_input' ),
			'regenerate'        => array( 'regenerate_requested' ),
			'discard_idea'      => array( 'discarded_idea' ),
			'discard_permanent' => array( 'discarded_permanent' ),
			'expire'            => array( 'expired' ),
			'fail'              => array( 'failed' ),
		),
		'accepted'             => array(
			'apply_done'   => array( 'applied' ),
			'apply_failed' => array( 'proposed' ),
			'unstick'      => array( 'proposed' ),
		),
		'applied'              => array(
			'undo' => array( 'applied' ),
		),
		'stale'                => array(
			'regenerate'        => array( 'regenerate_requested' ),
			'discard_idea'      => array( 'discarded_idea' ),
			'discard_permanent' => array( 'discarded_permanent' ),
			'fail'              => array( 'failed' ),
		),
		'expired'              => array(
			'regenerate'        => array( 'regenerate_requested' ),
			'discard_idea'      => array( 'discarded_idea' ),
			'discard_permanent' => array( 'discarded_permanent' ),
			'fail'              => array( 'failed' ),
		),
		'regenerate_requested' => array(
			'regen_done'   => array( 'superseded' ),
			'regen_failed' => array( 'proposed', 'needs_input', 'stale', 'expired' ),
			'restore'      => array( 'proposed', 'needs_input', 'stale', 'expired' ),
		),
		'discarded_idea'       => array(
			'restore' => array( 'proposed', 'expired', 'needs_input', 'stale' ),
		),
		'discarded_permanent'  => array(
			'restore' => array( 'proposed', 'expired', 'needs_input', 'stale' ),
		),
	);

	/**
	 * Audit code per action (AI-SUG-1xx, SUG-082).
	 */
	public const AUDIT = array(
		'save_inputs'       => 'AI-SUG-101',
		'accept'            => 'AI-SUG-102',
		'apply_done'        => 'AI-SUG-103',
		'apply_failed'      => 'AI-SUG-104',
		'regenerate'        => 'AI-SUG-105',
		'discard_idea'      => 'AI-SUG-106',
		'discard_permanent' => 'AI-SUG-107',
		'regen_done'        => 'AI-SUG-108',
		'regen_failed'      => 'AI-SUG-109',
		'expire'            => 'AI-SUG-110',
		'stale'             => 'AI-SUG-111',
		'undo'              => 'AI-SUG-112',
		'restore'           => 'AI-SUG-113',
		'unstick'           => 'AI-SUG-114',
		'fail'              => 'AI-SUG-115',
		'task_done'         => 'AI-SUG-116',
	);

	/**
	 * Actions that record the deciding admin.
	 */
	private const DECIDING = array( 'accept', 'regenerate', 'discard_idea', 'discard_permanent', 'task_done' );

	/**
	 * Columns a caller may set with a transition.
	 */
	private const SETTABLE = array( 'last_error', 'discard_mode', 'discard_reason', 'regen_reasons', 'input_values', 'needs_recheck', 'ops_applied', 'pre_apply_revision_id', 'applied_revision_id', 'applied_hash', 'applied_gmt', 'undone_gmt', 'outcome_due_gmt', 'created_post_id', 'undo_snapshot', 'decided_gmt', 'decided_by' );

	/**
	 * Repository.
	 *
	 * @var SuggestionRepository
	 */
	private SuggestionRepository $repo;

	/**
	 * Logger.
	 *
	 * @var Logger
	 */
	private Logger $logger;

	/**
	 * Constructor.
	 *
	 * @param SuggestionRepository $repo   Suggestions.
	 * @param Logger               $logger Logger.
	 */
	public function __construct( SuggestionRepository $repo, Logger $logger ) {
		$this->repo   = $repo;
		$this->logger = $logger;
	}

	/**
	 * Default target of an action from a status, or null when not allowed.
	 *
	 * @param string $from   Current status.
	 * @param string $action Action.
	 * @return string|null
	 */
	public static function allowed( string $from, string $action ): ?string {
		return self::TRANSITIONS[ $from ][ $action ][0] ?? null;
	}

	/**
	 * Applies an action.
	 *
	 * @param int    $id      Suggestion id.
	 * @param string $action  One of AUDIT's keys.
	 * @param array  $context user_id, to (one of the allowed targets), set (column => value of SETTABLE).
	 * @return array|\WP_Error Updated row, or WP_Error not_found / invalid_transition / reasoning_invalid / missing_input.
	 */
	public function transition( int $id, string $action, array $context = array() ) {
		$row = $this->repo->find( $id );
		if ( null === $row ) {
			return self::error( 'not_found', array( 'id' => $id ) );
		}
		$from    = (string) $row['status'];
		$targets = self::TRANSITIONS[ $from ][ $action ] ?? null;
		if ( null === $targets ) {
			return $this->refuse( $id, $action, $from );
		}
		$to = $targets[0];
		if ( isset( $context['to'] ) ) {
			if ( ! in_array( (string) $context['to'], $targets, true ) ) {
				return $this->refuse( $id, $action, $from );
			}
			$to = (string) $context['to'];
		}
		if ( 'accept' === $action ) {
			if ( ! ReasoningSchema::valid( $row['reasoning'] ?? null, is_array( $row['evidence'] ?? null ) ? $row['evidence'] : null ) ) {
				return self::error( 'reasoning_invalid', array( 'id' => $id ) );
			}
			if ( array() !== Suggestion::from_row( $row )->required_inputs_missing() ) {
				return self::error( 'missing_input', array( 'id' => $id ) );
			}
		}
		if ( 'task_done' === $action && 'manual_task' !== (string) $row['type'] ) {
			return $this->refuse( $id, $action, $from );
		}
		$set = array();
		foreach ( (array) ( $context['set'] ?? array() ) as $col => $value ) {
			if ( in_array( $col, self::SETTABLE, true ) ) {
				$set[ $col ] = $value;
			}
		}
		$user = (int) ( $context['user_id'] ?? 0 );
		if ( in_array( $action, self::DECIDING, true ) ) {
			$set += array(
				'decided_gmt' => Clock::now_gmt(),
				'decided_by'  => $user,
			);
		}
		if ( 'undo' === $action ) {
			$set += array( 'undone_gmt' => Clock::now_gmt() );
		}
		if ( ! $this->repo->transition( $id, $from, $to, $set ) ) {
			// A same-status change with identical values affects 0 rows; it is still a success.
			$now = $this->repo->find( $id );
			if ( null === $now || $from !== $to || (string) $now['status'] !== $from ) {
				return $this->refuse( $id, $action, null === $now ? '' : (string) $now['status'] );
			}
		}
		$this->audit( $id, $action, $from, $to, $user );
		do_action( 'bbai_suggestion_status_changed', $id, $to, $from );
		$after = $this->repo->find( $id );
		return null === $after ? self::error( 'not_found', array( 'id' => $id ) ) : $after;
	}

	/**
	 * Saves needs-input values (SUG-009..011) and recomputes proposed/needs_input.
	 *
	 * @param int   $id      Suggestion id.
	 * @param array $values  Input id => raw value.
	 * @param int   $user_id Acting user.
	 * @return array|\WP_Error Updated row.
	 */
	public function save_inputs( int $id, array $values, int $user_id ) {
		$row = $this->repo->find( $id );
		if ( null === $row ) {
			return self::error( 'not_found', array( 'id' => $id ) );
		}
		if ( null === self::allowed( (string) $row['status'], 'save_inputs' ) ) {
			return $this->refuse( $id, 'save_inputs', (string) $row['status'] );
		}
		$s     = Suggestion::from_row( $row );
		$saved = $s->input_values();
		foreach ( $s->needs_input() as $def ) {
			$key = (string) ( $def['id'] ?? ( $def['key'] ?? '' ) );
			if ( '' === $key || ! array_key_exists( $key, $values ) ) {
				continue;
			}
			$saved[ $key ] = self::sanitise( $def, $values[ $key ] );
		}
		$next    = Suggestion::from_row( array( 'input_values' => $saved ) + $row );
		$to      = array() === $next->required_inputs_missing() ? 'proposed' : 'needs_input';
		$context = array(
			'user_id' => $user_id,
			'to'      => $to,
			'set'     => array( 'input_values' => $saved ),
		);
		return $this->transition( $id, 'save_inputs', $context );
	}

	/**
	 * Sanitises one value by its type (text, textarea, url, number, choice).
	 *
	 * @param array $def   Needs-input definition.
	 * @param mixed $value Raw value.
	 * @return string
	 */
	public static function sanitise( array $def, $value ): string {
		$value = is_scalar( $value ) ? (string) $value : '';
		$type  = (string) ( $def['type'] ?? ( $def['kind'] ?? 'text' ) );
		$max   = max( 1, min( 5000, (int) ( $def['max_len'] ?? 1200 ) ) );
		switch ( $type ) {
			case 'url':
				$url = esc_url_raw( trim( $value ), array( 'http', 'https' ) );
				return 1 === preg_match( '#^https?://#i', $url ) ? $url : '';
			case 'number':
				$n = trim( $value );
				return is_numeric( $n ) ? (string) ( 0 + $n ) : '';
			case 'choice':
				$opts = array_map( 'strval', (array) ( $def['options'] ?? array() ) );
				return in_array( $value, $opts, true ) ? $value : '';
			case 'text':
				return mb_substr( sanitize_text_field( $value ), 0, $max );
			default:
				return mb_substr( sanitize_textarea_field( $value ), 0, $max );
		}
	}

	/**
	 * WP_Error with the catalogue message of an internal code.
	 *
	 * @param string $code Internal code (mapped in ErrorCatalogue::map()).
	 * @param array  $data Data (ids and codes only).
	 * @return \WP_Error
	 */
	public static function error( string $code, array $data = array() ): \WP_Error {
		$entry = ErrorCatalogue::get( ErrorCatalogue::for_code( $code ) );
		return new \WP_Error( 'bbai_' . $code, (string) $entry['admin_message'], $data + array( 'catalogue' => $entry['code'] ) );
	}

	/**
	 * Refusal: warning line and WP_Error invalid_transition with the current status (A-15-1).
	 *
	 * @param int    $id      Id.
	 * @param string $action  Action.
	 * @param string $current Current status.
	 * @return \WP_Error
	 */
	private function refuse( int $id, string $action, string $current ): \WP_Error {
		$this->logger->warning(
			'Suggestion transition refused.',
			array(
				'channel'       => 'suggestion',
				'code'          => 'AI-APL-002',
				'suggestion_id' => $id,
				'action'        => $action,
				'status'        => $current,
			)
		);
		return self::error(
			'invalid_transition',
			array(
				'id'     => $id,
				'action' => $action,
				'status' => $current,
			)
		);
	}

	/**
	 * One audit line (ids and codes only).
	 *
	 * @param int    $id     Id.
	 * @param string $action Action.
	 * @param string $from   Old status.
	 * @param string $to     New status.
	 * @param int    $user   User.
	 * @return void
	 */
	private function audit( int $id, string $action, string $from, string $to, int $user ): void {
		$ctx = array(
			'channel'       => 'suggestion',
			'code'          => self::AUDIT[ $action ],
			'suggestion_id' => $id,
			'action'        => $action,
			'from'          => $from,
			'to'            => $to,
			'user_id'       => $user,
		);
		if ( method_exists( $this->logger, 'audit' ) ) {
			$this->logger->audit( 'Suggestion status changed.', $ctx );
			return;
		}
		$this->logger->info( 'Suggestion status changed.', $ctx );
	}
}
