<?php
/**
 * Suggestion routes of bbai/v1 (SRS 08 5.2 Suggestions block; SRS 07 SUG-050..054, 080..106, 160; WP-17a).
 *
 * @package BuddyBot\Advisor
 */

namespace BuddyBot\Advisor\Rest;

use BuddyBot\Advisor\Bootstrap;
use BuddyBot\Advisor\Discards\DiscardService;
use BuddyBot\Advisor\Ops\OpSchema;
use BuddyBot\Advisor\Pipeline\Evidence;
use BuddyBot\Advisor\Storage\Repository\SuggestionRepository;
use BuddyBot\Advisor\Support\Capabilities;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Thin REST layer: guard, validate, call the service, map the result. Never writes a post itself
 * and never takes the target post id from the request (JOB-415).
 */
final class SuggestionsController {

	public const BASE           = '/suggestions';
	public const ID             = '/suggestions/(?P<id>\d+)';
	public const REVIEW_TTL     = 2592000;
	public const MAX_NOTE       = 300;
	public const MAX_REASONS    = 8;
	public const REVIEW_PREFIX  = 'bbai_review_';
	public const DECISIONS      = array( 'accept', 'reject' );
	public const IGNORED_FIELDS = array( 'post_id' );

	/**
	 * Route config: key => [method, path, cookie, edit_post, body cap, [max, window], callback, schema].
	 */
	public const ROUTES = array(
		'list'         => array( 'GET', self::BASE, false, false, BaseController::BODY_DEFAULT, array( 300, 60 ), 'list_items', 'SuggestionSummary' ),
		'bulk_discard' => array( 'POST', self::BASE . '/bulk-discard', true, false, BaseController::BODY_DECISION, array( 12, 60 ), 'bulk_discard', 'BulkDiscardResult' ),
		'show'         => array( 'GET', self::ID, false, false, BaseController::BODY_DEFAULT, array( 300, 60 ), 'show', 'Suggestion' ),
		'patch'        => array( 'PATCH', self::ID, true, true, BaseController::BODY_DECISION, array( 120, 60 ), 'patch', 'Suggestion' ),
		'preview'      => array( 'GET', self::ID . '/preview', false, true, BaseController::BODY_DEFAULT, array( 120, 60 ), 'preview', 'SuggestionPreview' ),
		'apply'        => array( 'POST', self::ID . '/apply', true, true, BaseController::BODY_DECISION, array( 30, 60 ), 'apply', 'ApplyResult' ),
		'discard'      => array( 'POST', self::ID . '/discard', true, true, BaseController::BODY_DECISION, array( 120, 60 ), 'discard', 'DiscardResult' ),
		'undo_discard' => array( 'POST', self::ID . '/undo-discard', true, true, BaseController::BODY_DEFAULT, array( 60, 60 ), 'undo_discard', 'Suggestion' ),
		'undo'         => array( 'POST', self::ID . '/undo', true, true, BaseController::BODY_DEFAULT, array( 30, 60 ), 'undo', 'UndoResult' ),
		'regenerate'   => array( 'POST', self::ID . '/regenerate', true, true, BaseController::BODY_DEFAULT, array( 12, 3600 ), 'regenerate', 'RegenerateResult' ),
		'task_done'    => array( 'POST', self::ID . '/task-done', true, true, BaseController::BODY_DEFAULT, array( 60, 60 ), 'task_done', 'Suggestion' ),
		'refine'       => array( 'POST', self::ID . '/refine', true, false, BaseController::BODY_DEFAULT, array( 12, 60 ), 'refine', 'Suggestion' ),
	);

	/**
	 * Registers the routes (rest_api_init).
	 *
	 * @return void
	 */
	public static function register_routes(): void {
		$by_path = array();
		foreach ( self::ROUTES as $key => $r ) {
			$by_path[ $r[1] ][] = array(
				'methods'             => $r[0],
				'callback'            => array( self::class, 'dispatch' ),
				'permission_callback' => array( self::class, 'permission' ),
				'args'                => self::args( $key ),
				'bbai_route'          => $key,
			);
		}
		foreach ( $by_path as $path => $handlers ) {
			$schema             = self::ROUTES[ $handlers[0]['bbai_route'] ][7];
			$handlers['schema'] = static function () use ( $schema ) {
				return Schema::get( $schema );
			};
			register_rest_route( BaseController::NAMESPACE_V1, $path, $handlers );
		}
	}

	/**
	 * Declared args per route (validated by core; 401/403 still come first, see BaseController::permission_first()).
	 *
	 * @param string $key Route key.
	 * @return array
	 */
	public static function args( string $key ): array {
		$id = array(
			'id' => array(
				'type'     => 'integer',
				'required' => true,
				'minimum'  => 1,
			),
		);
		switch ( $key ) {
			case 'list':
				return BaseController::list_args( SuggestionRepository::ORDERBY ) + array(
					'status'  => array(
						'type'  => 'array',
						'items' => array(
							'type' => 'string',
							'enum' => SuggestionRepository::STATUSES,
						),
					),
					'type'    => array(
						'type'  => 'array',
						'items' => array(
							'type' => 'string',
							'enum' => SuggestionRepository::TYPES,
						),
					),
					'post_id' => array(
						'type'    => 'integer',
						'minimum' => 1,
					),
					'run_id'  => array(
						'type'    => 'integer',
						'minimum' => 1,
					),
				);
			case 'bulk_discard':
				return array(
					'ids'         => array(
						'type'     => 'array',
						'required' => true,
						'items'    => array( 'type' => 'integer' ),
					),
					'mode'        => array(
						'type'     => 'string',
						'required' => true,
						'enum'     => array( 'idea', 'permanent' ),
					),
					'reason_code' => array(
						'type' => 'string',
						'enum' => DiscardService::REASONS,
					),
				);
			case 'preview':
				return $id + array(
					'format' => array(
						'type'    => 'string',
						'default' => 'ops',
						'enum'    => array( 'ops', 'html' ),
					),
				);
			case 'apply':
				return $id + array(
					'base_hash'  => array(
						'type'      => 'string',
						'required'  => true,
						'maxLength' => 64,
					),
					'accept_ops' => array(
						'type'     => 'array',
						'required' => true,
					),
				);
			case 'discard':
				return $id + array(
					'mode' => array(
						'type'     => 'string',
						'required' => true,
						'enum'     => array( 'regenerate', 'idea', 'permanent' ),
					),
				);
			case 'undo_discard':
				return $id + array(
					'token' => array(
						'type'     => 'string',
						'required' => true,
					),
				);
		}
		return $id;
	}

	/**
	 * Permission: guard (module, login, bbai_review, cookie for C routes, safe mode), body cap, then
	 * for +edit_post routes edit_post on the STORED row's target (JOB-403, JOB-415).
	 *
	 * @param \WP_REST_Request $request Request.
	 * @return true|\WP_Error
	 */
	public static function permission( $request ) {
		$key = self::key( $request );
		if ( '' === $key ) {
			return new \WP_Error( 'rest_forbidden', __( 'Sorry, you are not allowed to do that.', 'buddybot-ai-custom-ai-assistant-and-chat-agent' ), array( 'status' => 403 ) );
		}
		$r     = self::ROUTES[ $key ];
		$guard = BaseController::guard( $request, Capabilities::REVIEW, $r[2] );
		if ( true !== $guard ) {
			return $guard;
		}
		$cap = BaseController::body_cap( $request, $r[4] );
		if ( null !== $cap ) {
			return $cap;
		}
		if ( $r[3] ) {
			$row = self::repo()->find( (int) $request['id'] );
			if ( null !== $row ) {
				return Permissions::review_post( $row );
			}
		}
		return true;
	}

	/**
	 * Single callback: rate limit (after the guard), then the route method.
	 *
	 * @param \WP_REST_Request $request Request.
	 * @return \WP_REST_Response|\WP_Error
	 */
	public static function dispatch( $request ) {
		$key = self::key( $request );
		$r   = self::ROUTES[ $key ];
		$lim = BaseController::limit( 'sugg_' . $key, get_current_user_id(), $r[5][0], $r[5][1] );
		if ( null !== $lim ) {
			return $lim;
		}
		$out = call_user_func( array( self::class, $r[6] ), $request );
		return $out instanceof \WP_Error ? $out : rest_ensure_response( $out );
	}

	/**
	 * GET /suggestions.
	 *
	 * @param \WP_REST_Request $request Request.
	 * @return \WP_REST_Response
	 */
	public static function list_items( $request ) {
		$p       = BaseController::page( $request, SuggestionRepository::ORDERBY );
		$filters = array();
		foreach ( array( 'status', 'type' ) as $f ) {
			if ( is_array( $request[ $f ] ) && array() !== $request[ $f ] ) {
				$filters[ $f ] = array_map( 'strval', $request[ $f ] );
			}
		}
		foreach ( array( 'post_id', 'run_id' ) as $f ) {
			if ( null !== $request[ $f ] ) {
				$filters[ $f ] = (int) $request[ $f ];
			}
		}
		if ( is_string( $request['search'] ) && '' !== $request['search'] ) {
			$filters['search'] = $request['search'];
		}
		$repo = self::repo();
		// Rows on posts the user cannot read are left out of the page AND the total (WP-21d, F-11).
		$hidden = Permissions::unreadable( $repo->search_post_ids( $filters ) );
		if ( array() !== $hidden ) {
			$filters['exclude_post_ids'] = $hidden;
		}
		$items = array();
		foreach ( $repo->search( $filters, $p['orderby'], $p['order'], $p['per_page'], $p['offset'], true ) as $row ) {
			if ( Permissions::read_post( $row ) ) {
				$items[] = self::list_row( $row );
			}
		}
		return BaseController::paged( $items, $repo->search_count( $filters ), $p['per_page'] );
	}

	/**
	 * GET /suggestions/{id}.
	 *
	 * @param \WP_REST_Request $request Request.
	 * @return array|\WP_Error
	 */
	public static function show( $request ) {
		$row = self::find( $request );
		return $row instanceof \WP_Error ? $row : self::item( $row );
	}

	/**
	 * GET /suggestions/{id}/preview (A-17a-1: also needs edit_post).
	 *
	 * @param \WP_REST_Request $request Request.
	 * @return array|\WP_Error
	 */
	public static function preview( $request ) {
		$row = self::find( $request );
		if ( $row instanceof \WP_Error ) {
			return $row;
		}
		$out = self::service( 'apply' )->preview( (int) $row['id'] );
		if ( $out instanceof \WP_Error ) {
			return BaseController::from_service( $out );
		}
		if ( 'stale' === (string) $out['status'] ) {
			return BaseController::error( 'stale_suggestion', array( 'id' => (int) $row['id'] ) );
		}
		$out['diff']     = '';
		$out['can_edit'] = Permissions::edit_target( $row ); // D-132.
		if ( 'html' === (string) $request['format'] && '' !== (string) $out['after_content'] && (int) $row['post_id'] > 0 ) {
			$post        = get_post( (int) $row['post_id'] );
			$out['diff'] = $post instanceof \WP_Post ? (string) wp_text_diff( (string) $post->post_content, (string) $out['after_content'] ) : '';
		}
		return $out;
	}

	/**
	 * PATCH /suggestions/{id}: op decisions (per user, transient) and input values (save_inputs()).
	 *
	 * @param \WP_REST_Request $request Request.
	 * @return array|\WP_Error
	 */
	public static function patch( $request ) {
		$body = BaseController::body( $request, array( 'op_decisions', 'input_values' ) );
		if ( $body instanceof \WP_Error ) {
			return $body;
		}
		$row = self::find( $request );
		if ( $row instanceof \WP_Error ) {
			return $row;
		}
		$id        = (int) $row['id'];
		$decisions = null;
		if ( array_key_exists( 'op_decisions', $body ) ) {
			$decisions = self::decisions( $body['op_decisions'], count( self::ops( $row ) ) );
			if ( $decisions instanceof \WP_Error ) {
				return $decisions;
			}
		}
		$values = array_key_exists( 'input_values', $body ) ? self::values( $body['input_values'] ) : array();
		if ( $values instanceof \WP_Error ) {
			return $values;
		}
		if ( array() !== $values ) {
			$saved = self::service( 'apply' )->save_inputs( $id, $values, get_current_user_id() );
			if ( $saved instanceof \WP_Error ) {
				return BaseController::from_service( $saved );
			}
			$row = $saved;
		}
		if ( null !== $decisions ) {
			set_transient( self::REVIEW_PREFIX . $id . '_' . get_current_user_id(), $decisions, self::REVIEW_TTL );
		}
		return self::item( $row );
	}

	/**
	 * POST /suggestions/{id}/apply.
	 *
	 * @param \WP_REST_Request $request Request.
	 * @return array|\WP_Error
	 */
	public static function apply( $request ) {
		$body = BaseController::body( $request, array_merge( array_keys( Schema::get( 'ApplyRequest' )['properties'] ), self::IGNORED_FIELDS ) );
		if ( $body instanceof \WP_Error ) {
			return $body;
		}
		$row = self::find( $request );
		if ( $row instanceof \WP_Error ) {
			return $row;
		}
		if ( ! isset( $body['base_hash'] ) || ! is_string( $body['base_hash'] ) ) {
			return BaseController::invalid( 'base_hash' );
		}
		if ( ! hash_equals( (string) ( $row['base_hash'] ?? '' ), $body['base_hash'] ) ) {
			return BaseController::error( 'stale_suggestion', array( 'id' => (int) $row['id'] ) );
		}
		$status = isset( $body['publish_status'] ) ? (string) $body['publish_status'] : '';
		if ( 'pending' === $status || ( 'new_post' === (string) $row['type'] && ! in_array( $status, array( '', 'draft' ), true ) ) || ! in_array( $status, array( '', 'draft', 'keep' ), true ) ) {
			return BaseController::invalid( 'publish_status' ); // D-013, A-17a-3: new posts are drafts only.
		}
		$ops = self::accepted( $body['accept_ops'] ?? null, self::ops( $row ) );
		if ( $ops instanceof \WP_Error ) {
			return $ops;
		}
		$values = self::values( $body['input_values'] ?? array() );
		if ( $values instanceof \WP_Error ) {
			return $values;
		}
		$res = self::service( 'apply' )->apply( (int) $row['id'], $ops, $values, get_current_user_id() );
		if ( $res instanceof \WP_Error ) {
			return BaseController::from_service( $res );
		}
		return self::apply_result( $res, $row );
	}

	/**
	 * POST /suggestions/{id}/discard.
	 *
	 * @param \WP_REST_Request $request Request.
	 * @return array|\WP_Error
	 */
	public static function discard( $request ) {
		$body = BaseController::body( $request, array_keys( Schema::get( 'DiscardRequest' )['properties'] ) );
		if ( $body instanceof \WP_Error ) {
			return $body;
		}
		$row = self::find( $request );
		if ( $row instanceof \WP_Error ) {
			return $row;
		}
		$reason = self::reason( $body );
		if ( $reason instanceof \WP_Error ) {
			return $reason;
		}
		$mode = (string) $body['mode'];
		if ( 'permanent' === $mode ) {
			$confirm = BaseController::confirm( $body );
			if ( null !== $confirm ) {
				return $confirm;
			}
		}
		$res = self::service( 'discards' )->discard( (int) $row['id'], $mode, $reason, get_current_user_id() );
		if ( $res instanceof \WP_Error ) {
			return BaseController::from_service( $res );
		}
		return array(
			'suggestion' => self::item( $res['suggestion'] ),
			'discard_id' => (int) $res['discard_id'],
			'undo_token' => (string) $res['undo_token'],
			'undo_until' => (string) $res['undo_until'],
		);
	}

	/**
	 * POST /suggestions/{id}/undo-discard (D-109 c: the discarding user only).
	 *
	 * @param \WP_REST_Request $request Request.
	 * @return array|\WP_Error
	 */
	public static function undo_discard( $request ) {
		$body = BaseController::body( $request, array( 'token' ) );
		if ( $body instanceof \WP_Error ) {
			return $body;
		}
		$row = self::find( $request );
		if ( $row instanceof \WP_Error ) {
			return $row;
		}
		$token = isset( $body['token'] ) && is_string( $body['token'] ) ? $body['token'] : '';
		$res   = self::service( 'discards' )->undo( (int) $row['id'], $token, get_current_user_id() );
		return $res instanceof \WP_Error ? BaseController::from_service( $res ) : self::item( $res );
	}

	/**
	 * POST /suggestions/bulk-discard (no bulk accept, D-032).
	 *
	 * @param \WP_REST_Request $request Request.
	 * @return array|\WP_Error
	 */
	public static function bulk_discard( $request ) {
		$body = BaseController::body( $request, array( 'ids', 'mode', 'reason_code', 'note', 'confirmation', 'confirm' ) );
		if ( $body instanceof \WP_Error ) {
			return $body;
		}
		$ids = is_array( $body['ids'] ?? null ) ? array_values( array_unique( array_map( 'intval', $body['ids'] ) ) ) : array();
		if ( array() === $ids || count( $ids ) > DiscardService::MAX_BULK || min( $ids ) < 1 ) {
			return BaseController::invalid( 'ids' );
		}
		$mode = (string) ( $body['mode'] ?? '' );
		if ( ! in_array( $mode, array( 'idea', 'permanent' ), true ) ) {
			return BaseController::invalid( 'mode' );
		}
		$reason = self::reason( $body );
		if ( $reason instanceof \WP_Error ) {
			return $reason;
		}
		if ( 'permanent' === $mode ) {
			$confirm = BaseController::confirm( $body );
			if ( null !== $confirm ) {
				return $confirm;
			}
		}
		$repo    = self::repo();
		$allowed = array();
		$out     = array(
			'done'   => array(),
			'failed' => array(),
		);
		foreach ( $ids as $id ) {
			$row = $repo->find( $id );
			if ( null === $row ) {
				$out['failed'][] = array(
					'id'   => $id,
					'code' => 'bbai_not_found',
				);
			} elseif ( ! Permissions::edit_target( $row ) ) { // Discarding is an edit-level decision (WP-21d, F-10).
				$out['failed'][] = array(
					'id'   => $id,
					'code' => 'bbai_forbidden_post',
				);
			} else {
				$allowed[] = $id;
			}
		}
		if ( array() === $allowed ) {
			return $out;
		}
		$confirmation = isset( $body['confirmation'] ) && is_string( $body['confirmation'] ) ? $body['confirmation'] : '';
		$res          = self::service( 'discards' )->bulk( $allowed, $mode, $reason, get_current_user_id(), $confirmation );
		if ( $res instanceof \WP_Error ) {
			return BaseController::from_service( $res );
		}
		foreach ( $res['done'] as $id => $discard_id ) {
			$out['done'][] = array(
				'id'         => (int) $id,
				'discard_id' => (int) $discard_id,
			);
		}
		foreach ( $res['failed'] as $id => $code ) {
			$out['failed'][] = array(
				'id'   => (int) $id,
				'code' => sanitize_key( (string) $code ),
			);
		}
		return $out;
	}

	/**
	 * POST /suggestions/{id}/undo (confirm: true).
	 *
	 * @param \WP_REST_Request $request Request.
	 * @return array|\WP_Error
	 */
	public static function undo( $request ) {
		$body = BaseController::body( $request, array_merge( array( 'confirm' ), self::IGNORED_FIELDS ) );
		if ( $body instanceof \WP_Error ) {
			return $body;
		}
		$row = self::find( $request );
		if ( $row instanceof \WP_Error ) {
			return $row;
		}
		$confirm = BaseController::confirm( $body );
		if ( null !== $confirm ) {
			return $confirm;
		}
		$res = self::service( 'undo' )->undo( (int) $row['id'], get_current_user_id() );
		if ( $res instanceof \WP_Error ) {
			return BaseController::from_service( $res );
		}
		$pid = (int) ( $res['post_id'] ?? 0 );
		return array(
			'status'         => (string) ( $res['status'] ?? 'undone' ),
			'post_id'        => $pid,
			'restored_from'  => (string) ( $res['restored_from'] ?? '' ),
			'warnings'       => array_values( array_map( 'strval', (array) ( $res['warnings'] ?? array() ) ) ),
			'edit_link'      => $pid > 0 ? admin_url( 'post.php?post=' . $pid . '&action=edit' ) : '',
			'revisions_link' => null,
		);
	}

	/**
	 * POST /suggestions/{id}/regenerate.
	 *
	 * @param \WP_REST_Request $request Request.
	 * @return array|\WP_Error
	 */
	public static function regenerate( $request ) {
		$body = BaseController::body( $request, array_merge( array( 'reasons', 'note' ), self::IGNORED_FIELDS ) );
		if ( $body instanceof \WP_Error ) {
			return $body;
		}
		$row = self::find( $request );
		if ( $row instanceof \WP_Error ) {
			return $row;
		}
		$reasons = $body['reasons'] ?? array();
		if ( ! is_array( $reasons ) || count( $reasons ) > self::MAX_REASONS ) {
			return BaseController::invalid( 'reasons' );
		}
		foreach ( $reasons as $code ) {
			if ( ! is_string( $code ) || ! in_array( $code, DiscardService::REASONS, true ) ) {
				return BaseController::invalid( 'reasons' );
			}
		}
		$note = $body['note'] ?? '';
		if ( ! is_string( $note ) || mb_strlen( $note ) > self::MAX_NOTE ) {
			return BaseController::invalid( 'note' );
		}
		$res = self::service( 'regenerate' )->request( (int) $row['id'], array_values( $reasons ), $note, get_current_user_id() );
		if ( $res instanceof \WP_Error ) {
			return BaseController::from_service( $res );
		}
		return array(
			'suggestion_id' => (int) ( $res['suggestion_id'] ?? $row['id'] ),
			'run_id'        => (int) ( $res['run_id'] ?? 0 ),
			'status'        => (string) ( $res['status'] ?? '' ),
		);
	}

	/**
	 * POST /suggestions/{id}/task-done ({ done: true }).
	 *
	 * @param \WP_REST_Request $request Request.
	 * @return array|\WP_Error
	 */
	public static function task_done( $request ) {
		$body = BaseController::body( $request, array( 'done' ) );
		if ( $body instanceof \WP_Error ) {
			return $body;
		}
		$row = self::find( $request );
		if ( $row instanceof \WP_Error ) {
			return $row;
		}
		if ( ! isset( $body['done'] ) || true !== $body['done'] ) {
			return BaseController::invalid( 'done' );
		}
		$res = self::service( 'apply' )->complete_task( (int) $row['id'], get_current_user_id() );
		return $res instanceof \WP_Error ? BaseController::from_service( $res ) : self::item( $res );
	}

	/**
	 * POST /suggestions/{id}/refine: reserved, always 501 (SUG-160).
	 *
	 * @param \WP_REST_Request $request Request.
	 * @return \WP_Error
	 */
	public static function refine( $request ): \WP_Error {
		return BaseController::error( 'not_available', array( 'id' => (int) $request['id'] ) );
	}

	/**
	 * Evidence for the detail screen (WP-QA-d7b): `{ lines, metrics, trend }`, or null when the row
	 * has no evidence. `lines` are the stored {key, text} records; `metrics` {impressions, clicks,
	 * position, ctr} only when finalize stored them (older rows: null); `trend` stays null because the
	 * module keeps weekly snapshots only (no daily series).
	 *
	 * @param mixed $evidence Stored evidence.
	 * @return array|null
	 */
	public static function evidence_shape( $evidence ): ?array {
		if ( ! is_array( $evidence ) ) {
			return null;
		}
		$lines = array();
		foreach ( $evidence as $rec ) {
			if ( is_array( $rec ) ) {
				$lines[] = array(
					'key'  => (string) ( $rec['key'] ?? '' ),
					'text' => (string) ( $rec['text'] ?? '' ),
				);
			}
		}
		$x = Evidence::extras_of( $evidence );
		return array(
			'lines'   => $lines,
			'metrics' => $x['metrics'],
			'trend'   => $x['trend'],
		);
	}

	/**
	 * Public URL of the target post; null for new posts and for posts that are gone.
	 *
	 * @param array $row Row.
	 * @return string|null
	 */
	private static function permalink( array $row ): ?string {
		$id = (int) ( $row['post_id'] ?? 0 );
		if ( $id <= 0 ) {
			return null;
		}
		$url = get_permalink( $id );
		return is_string( $url ) && '' !== $url ? $url : null;
	}

	/**
	 * List row: the summary plus `primary_query` and `impressions` from the stored evidence extras
	 * (null when the row has none, e.g. rows made before WP-QA-d7b).
	 *
	 * @param array $row Row with the evidence column.
	 * @return array
	 */
	public static function list_row( array $row ): array {
		$x = Evidence::extras_of( $row['evidence'] ?? null );
		return self::summary( $row ) + array(
			'primary_query' => $x['primary_query'],
			'impressions'   => null === $x['metrics'] ? null : $x['metrics']['impressions'],
		);
	}

	/**
	 * Summary (list) shape: SUMMARY_COLUMNS only.
	 *
	 * @param array $row Row.
	 * @return array
	 */
	public static function summary( array $row ): array {
		$out = array();
		foreach ( SuggestionRepository::SUMMARY_COLUMNS as $col ) {
			$out[ $col ] = $row[ $col ] ?? null;
		}
		foreach ( array( 'id', 'run_id', 'post_id', 'related_post_id', 'parent_id', 'version', 'priority', 'ops_total' ) as $col ) {
			$out[ $col ] = (int) $out[ $col ];
		}
		$out['needs_recheck'] = ! empty( $out['needs_recheck'] );
		$out['title']         = (string) $out['title'];
		$out['origin']        = (string) $out['origin'];
		$out['type']          = (string) $out['type'];
		$out['status']        = (string) $out['status'];
		return $out;
	}

	/**
	 * Full shape. Input values only for users who can edit the target (reviewer entry, SUG-178);
	 * `can_edit` tells the UI which case a null `input_values` is (D-132);
	 * never provider, prompt, cost or undo snapshot data.
	 *
	 * @param array $row Row.
	 * @return array
	 */
	public static function item( array $row ): array {
		$full    = self::repo()->find( (int) $row['id'] );
		$row     = is_array( $full ) ? $full : $row;
		$payload = is_array( $row['payload'] ?? null ) ? $row['payload'] : null;
		$edit    = Permissions::edit_target( $row );
		$can     = array(
			'ok'   => false,
			'code' => 'invalid_transition',
		);
		if ( 'applied' === (string) $row['status'] && (int) $row['post_id'] > 0 ) {
			$c   = self::service( 'undo' )->can_undo( (int) $row['id'] );
			$can = array(
				'ok'   => (bool) $c['ok'],
				'code' => (string) $c['code'],
			);
		}
		$decisions = get_transient( self::REVIEW_PREFIX . (int) $row['id'] . '_' . get_current_user_id() );
		return self::summary( $row ) + array(
			'reasoning'           => $row['reasoning'] ?? null,
			'evidence'            => self::evidence_shape( $row['evidence'] ?? null ),
			'post_permalink'      => self::permalink( $row ),
			'payload'             => $payload,
			'needs_input'         => $row['needs_input'] ?? null,
			'input_values'        => $edit ? ( $row['input_values'] ?? null ) : null,
			'verify'              => $row['verify_json'] ?? null,
			'op_decisions'        => is_array( $decisions ) ? $decisions : null,
			'steps'               => is_array( $payload['steps'] ?? null ) ? array_values( $payload['steps'] ) : array(),
			'base_hash'           => (string) ( $row['base_hash'] ?? '' ),
			'last_error'          => isset( $row['last_error'] ) ? sanitize_key( (string) $row['last_error'] ) : null,
			'applied_gmt'         => $row['applied_gmt'] ?? null,
			'decided_gmt'         => $row['decided_gmt'] ?? null,
			'applied_revision_id' => (int) ( $row['applied_revision_id'] ?? 0 ),
			'created_post_id'     => (int) ( $row['created_post_id'] ?? 0 ),
			'can_undo'            => $can,
			'can_edit'            => $edit,
		);
	}

	/**
	 * ApplyResult (SRS 08 5.3 + cache_note, warnings, new_post).
	 *
	 * @param array $res Service result (edit result, new post result or manual-task row).
	 * @param array $row Stored row.
	 * @return array
	 */
	private static function apply_result( array $res, array $row ): array {
		$pid = (int) ( $res['post_id'] ?? $row['post_id'] ?? 0 );
		$rev = (int) ( $res['applied_revision_id'] ?? 0 );
		$out = array(
			'status'                => (string) ( $res['status'] ?? 'applied' ),
			'post_id'               => $pid,
			'revision_id'           => $rev,
			'pre_apply_revision_id' => (int) ( $res['pre_apply_revision_id'] ?? 0 ),
			'ops_applied'           => (int) ( $res['ops_applied'] ?? 0 ),
			'edit_link'             => $pid > 0 ? admin_url( 'post.php?post=' . $pid . '&action=edit' ) : '',
			'revisions_link'        => $rev > 0 ? admin_url( 'revision.php?revision=' . $rev ) : null,
			'undo_hint'             => sprintf(
				/* translators: %d: number of days. */
				__( 'You can undo this change for %d days.', 'buddybot-ai-custom-ai-assistant-and-chat-agent' ),
				\BuddyBot\Advisor\Apply\UndoService::days()
			),
			'warnings'              => array_values( array_map( 'strval', is_array( $res['warnings'] ?? null ) ? $res['warnings'] : array() ) ),
			'cache_note'            => isset( $res['cache_note'] ) && is_string( $res['cache_note'] ) ? $res['cache_note'] : null,
			'new_post'              => null,
		);
		if ( 'new_post' === (string) $row['type'] && isset( $res['edit_url'] ) ) {
			$out['new_post']  = array(
				'post_id'     => $pid,
				'edit_url'    => (string) $res['edit_url'],
				'author_id'   => (int) ( $res['author_id'] ?? 0 ),
				'seo_pending' => array_values( array_map( 'strval', (array) ( $res['seo_pending'] ?? array() ) ) ),
			);
			$out['undo_hint'] = '';
		}
		if ( 'manual_task' === (string) $row['type'] ) {
			$out['post_id']   = (int) $row['post_id'];
			$out['undo_hint'] = '';
		}
		return $out;
	}

	/**
	 * Accepted op ids from `accept_ops`: integers are op indexes, strings are op ids.
	 *
	 * @param mixed $raw Body value.
	 * @param array $ops Stored ops.
	 * @return string[]|\WP_Error
	 */
	private static function accepted( $raw, array $ops ) {
		if ( ! is_array( $raw ) ) {
			return BaseController::invalid( 'accept_ops' );
		}
		$known = array();
		foreach ( $ops as $i => $op ) {
			$known[ $i ] = OpSchema::id( $op, $i );
		}
		$out = array();
		foreach ( $raw as $v ) {
			if ( is_int( $v ) && isset( $known[ $v ] ) ) {
				$out[] = $known[ $v ];
			} elseif ( is_string( $v ) && in_array( $v, $known, true ) ) {
				$out[] = $v;
			} else {
				return BaseController::invalid( 'accept_ops' );
			}
		}
		return array_values( array_unique( $out ) );
	}

	/**
	 * Op decisions [{index, decision}] validated against the stored op count.
	 *
	 * @param mixed $raw   Body value.
	 * @param int   $count Op count.
	 * @return array|\WP_Error
	 */
	private static function decisions( $raw, int $count ) {
		if ( ! is_array( $raw ) || count( $raw ) > max( 1, $count ) ) {
			return BaseController::invalid( 'op_decisions' );
		}
		$out = array();
		foreach ( $raw as $d ) {
			if ( ! is_array( $d ) || array() !== array_diff( array_keys( $d ), array( 'index', 'decision' ) ) || ! isset( $d['index'], $d['decision'] ) || ! is_int( $d['index'] ) || $d['index'] < 0 || $d['index'] >= $count || ! in_array( $d['decision'], self::DECISIONS, true ) ) {
				return BaseController::invalid( 'op_decisions' );
			}
			$out[] = array(
				'index'    => $d['index'],
				'decision' => $d['decision'],
			);
		}
		return $out;
	}

	/**
	 * Input values: object of scalar values (strings after cast; the service sanitises per field).
	 *
	 * @param mixed $raw Body value.
	 * @return array|\WP_Error
	 */
	private static function values( $raw ) {
		if ( ! is_array( $raw ) ) {
			return BaseController::invalid( 'input_values' );
		}
		$out = array();
		foreach ( $raw as $k => $v ) {
			if ( ! is_string( $k ) || ! is_scalar( $v ) ) {
				return BaseController::invalid( 'input_values' );
			}
			$out[ sanitize_key( $k ) ] = (string) $v;
		}
		return $out;
	}

	/**
	 * Discard reason {code, note} from reason_code / note.
	 *
	 * @param array $body Body.
	 * @return array|\WP_Error
	 */
	private static function reason( array $body ) {
		$code = $body['reason_code'] ?? 'other';
		if ( ! is_string( $code ) || ! in_array( $code, DiscardService::REASONS, true ) ) {
			return BaseController::invalid( 'reason_code' );
		}
		$note = $body['note'] ?? '';
		if ( ! is_string( $note ) || mb_strlen( $note ) > self::MAX_NOTE ) {
			return BaseController::invalid( 'note' );
		}
		return array(
			'code' => $code,
			'note' => $note,
		);
	}

	/**
	 * Stored ops of a row.
	 *
	 * @param array $row Row.
	 * @return array[]
	 */
	private static function ops( array $row ): array {
		$payload = is_array( $row['payload'] ?? null ) ? $row['payload'] : array();
		return array_values( array_filter( is_array( $payload['ops'] ?? null ) ? $payload['ops'] : array(), 'is_array' ) );
	}

	/**
	 * Row of the URL id that the user may see (read_post), else 404 / 403.
	 *
	 * @param \WP_REST_Request $request Request.
	 * @return array|\WP_Error
	 */
	private static function find( $request ) {
		$row = self::repo()->find( (int) $request['id'] );
		if ( null === $row ) {
			return BaseController::error( 'not_found', array( 'id' => (int) $request['id'] ) );
		}
		return Permissions::read_post( $row ) ? $row : BaseController::error( 'forbidden_post', array( 'id' => (int) $row['id'] ) );
	}

	/**
	 * Route key of the matched handler.
	 *
	 * @param \WP_REST_Request $request Request.
	 * @return string
	 */
	private static function key( $request ): string {
		$attr = $request->get_attributes();
		$key  = is_array( $attr ) ? (string) ( $attr['bbai_route'] ?? '' ) : '';
		return isset( self::ROUTES[ $key ] ) ? $key : '';
	}

	/**
	 * Suggestions repository.
	 *
	 * @return SuggestionRepository
	 */
	private static function repo(): SuggestionRepository {
		$c = Bootstrap::container();
		$r = null !== $c && $c->has( 'repo.suggestions' ) ? $c->get( 'repo.suggestions' ) : null;
		return $r instanceof SuggestionRepository ? $r : new SuggestionRepository();
	}

	/**
	 * Container service (apply, undo, discards, regenerate).
	 *
	 * @param string $id Service id.
	 * @return object
	 */
	private static function service( string $id ) {
		return Bootstrap::container()->get( $id );
	}
}
