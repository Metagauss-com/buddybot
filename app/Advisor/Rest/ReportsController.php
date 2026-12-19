<?php
/**
 * Report routes of bbai/v1: GET /outcomes, GET /history, GET /reports/export, GET /seo/status
 * (SRS 08 5.2, 07 SUG-170/175; WP-17c).
 *
 * @package BuddyBot\Advisor
 */

namespace BuddyBot\Advisor\Rest;

use BuddyBot\Advisor\Bootstrap;
use BuddyBot\Advisor\Seo\SeoRegistry;
use BuddyBot\Advisor\Support\Capabilities;
use BuddyBot\Advisor\Support\Clock;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Read-only. CSV cells come from HistoryQuery::csv_cell() (history) or Suggestions\ExportQuery
 * (which reuses it); the body is built in memory and printed by the REST server, never stored.
 */
final class ReportsController {

	public const BOM      = "\xEF\xBB\xBF";
	public const KINDS    = array( 'suggestions', 'outcomes', 'ledger', 'history' );
	public const VERDICTS = array( 'improved', 'flat', 'declined', 'insufficient_data' );
	public const ACTIONS  = array( 'applied', 'partial', 'task_done', 'discarded', 'regenerated', 'undone' );

	/**
	 * Route config: key => [method, path, cap, cookie, [max, window], callback].
	 */
	public const ROUTES = array(
		'outcomes' => array( 'GET', '/outcomes', Capabilities::REVIEW, false, array( 60, 60 ), 'outcomes' ),
		'history'  => array( 'GET', '/history', Capabilities::REVIEW, false, array( 60, 60 ), 'history' ),
		'export'   => array( 'GET', '/reports/export', Capabilities::MANAGE, false, array( 6, 3600 ), 'export' ),
		'seo'      => array( 'GET', '/seo/status', Capabilities::MANAGE, false, array( 60, 60 ), 'seo_status' ),
	);

	/**
	 * Registers the routes (rest_api_init).
	 *
	 * @return void
	 */
	public static function register_routes(): void {
		foreach ( self::ROUTES as $key => $r ) {
			register_rest_route(
				BaseController::NAMESPACE_V1,
				$r[1],
				array(
					array(
						'methods'             => $r[0],
						'callback'            => array( self::class, 'dispatch' ),
						'permission_callback' => array( self::class, 'permission' ),
						'args'                => self::args( $key ),
						'bbai_route'          => $key,
					),
				)
			);
		}
	}

	/**
	 * Declared args.
	 *
	 * @param string $key Route key.
	 * @return array
	 */
	private static function args( string $key ): array {
		$date = array(
			'type'    => 'string',
			'pattern' => '^\d{4}-\d{2}-\d{2}$',
		);
		switch ( $key ) {
			case 'outcomes':
				$a            = BaseController::list_args( array( 'id' ) );
				$a['from']    = $date;
				$a['to']      = $date;
				$a['verdict'] = array(
					'type' => 'string',
					'enum' => self::VERDICTS,
				);
				return $a;
			case 'history':
				$a            = BaseController::list_args( array( 'decided_gmt' ) );
				$a['from']    = $date;
				$a['to']      = $date;
				$a['user']    = array(
					'type'    => 'integer',
					'minimum' => 1,
				);
				$a['post_id'] = array(
					'type'    => 'integer',
					'minimum' => 1,
				);
				$a['action']  = array(
					'type' => 'string',
					'enum' => self::ACTIONS,
				);
				return $a;
			case 'export':
				return array(
					'kind'   => array(
						'type'     => 'string',
						'required' => true,
						'enum'     => self::KINDS,
					),
					'from'   => $date,
					'to'     => $date,
					'format' => array(
						'type'    => 'string',
						'default' => 'csv',
						'enum'    => array( 'csv' ),
					),
				);
		}
		return array();
	}

	/**
	 * Capability per route.
	 *
	 * @param \WP_REST_Request $request Request.
	 * @return true|\WP_Error
	 */
	public static function permission( $request ) {
		$key = self::key( $request );
		if ( '' === $key ) {
			return new \WP_Error( 'rest_forbidden', __( 'Sorry, you are not allowed to do that.', 'buddybot-ai-custom-ai-assistant-and-chat-agent' ), array( 'status' => 403 ) );
		}
		return BaseController::guard( $request, self::ROUTES[ $key ][2], self::ROUTES[ $key ][3] );
	}

	/**
	 * Limiter, then the callback.
	 *
	 * @param \WP_REST_Request $request Request.
	 * @return \WP_REST_Response|\WP_Error
	 */
	public static function dispatch( $request ) {
		$key = self::key( $request );
		$r   = self::ROUTES[ $key ];
		$lim = BaseController::limit( 'reports_' . $key, get_current_user_id(), $r[4][0], $r[4][1] );
		if ( null !== $lim ) {
			return $lim;
		}
		$out = call_user_func( array( self::class, $r[5] ), $request );
		return $out instanceof \WP_Error || $out instanceof \WP_REST_Response ? $out : rest_ensure_response( $out );
	}

	/**
	 * GET /outcomes: `{ summary: string[], rows: [...] }` (+ X-WP-Total).
	 *
	 * @param \WP_REST_Request $request Request.
	 * @return \WP_REST_Response
	 */
	public static function outcomes( $request ) {
		$p    = BaseController::page( $request, array( 'id' ) );
		$c    = Bootstrap::container();
		$from = (string) $request['from'];
		$to   = (string) $request['to'];
		$want = (string) $request['verdict'];
		$rows = array();
		$all  = $c->get( 'repo.suggestions' )->measured_outcomes( 5000 );
		// Only outcomes of posts the user can read (WP-21d, F-11).
		$pids   = array();
		foreach ( $all as $r ) {
			$pids[] = (int) $r['post_id'] > 0 ? (int) $r['post_id'] : (int) ( $r['created_post_id'] ?? 0 );
		}
		$hidden = array_flip( Permissions::unreadable( $pids ) );
		foreach ( $all as $r ) {
			$pid = (int) $r['post_id'] > 0 ? (int) $r['post_id'] : (int) ( $r['created_post_id'] ?? 0 );
			if ( $pid > 0 && isset( $hidden[ $pid ] ) ) {
				continue;
			}
			$row = self::outcome_row( (int) $r['id'], is_array( $r['outcome_json'] ) ? $r['outcome_json'] : array() );
			$day = substr( $row['measured_gmt'], 0, 10 );
			if ( ( '' !== $want && $want !== $row['verdict'] ) || ( '' !== $from && $day < $from ) || ( '' !== $to && $day > $to ) ) {
				continue;
			}
			$rows[] = $row + array( 'type' => (string) $r['type'] );
		}
		if ( 'ASC' === $p['order'] ) {
			$rows = array_reverse( $rows );
		}
		$response = rest_ensure_response(
			array(
				'summary' => array_values( $c->get( 'outcomes.summary' )->lines() ),
				'rows'    => array_map( array( self::class, 'outcome_post' ), array_slice( $rows, $p['offset'], $p['per_page'] ) ),
			)
		);
		$response->header( 'X-WP-Total', (string) count( $rows ) );
		$response->header( 'X-WP-TotalPages', (string) (int) ceil( count( $rows ) / $p['per_page'] ) );
		return $response;
	}

	/**
	 * Adds `post_id` (from the suggestion row), `post_title` and `edit_link` to one outcome row (H-21).
	 *
	 * @param array $row Outcome row.
	 * @return array
	 */
	public static function outcome_post( array $row ): array {
		$s   = Bootstrap::container()->get( 'repo.suggestions' )->find( (int) $row['suggestion_id'] );
		$pid = 0;
		if ( is_array( $s ) ) {
			$pid = (int) $s['post_id'] > 0 ? (int) $s['post_id'] : (int) ( $s['created_post_id'] ?? 0 );
		}
		return PostRef::decorate( $row + array( 'post_id' => $pid ) );
	}

	/**
	 * Outcome row, the same fields `wp bbai outcome show` prints (numbers only, no query text).
	 *
	 * @param int   $id Suggestion id.
	 * @param array $o  outcome_json.
	 * @return array
	 */
	public static function outcome_row( int $id, array $o ): array {
		return array(
			'suggestion_id'  => $id,
			'verdict'        => (string) ( $o['verdict'] ?? '' ),
			'change_kind'    => (string) ( $o['change_kind'] ?? '' ),
			'before'         => $o['before'] ?? array(),
			'after'          => $o['after'] ?? array(),
			'site_trend_pct' => $o['site_trend_pct'] ?? 0,
			'queries'        => count( (array) ( $o['queries'] ?? array() ) ),
			'confounders'    => $o['confounders'] ?? array(),
			'measured_gmt'   => (string) ( $o['measured_gmt'] ?? '' ),
		);
	}

	/**
	 * GET /history: decided rows inside the plan's retention window.
	 *
	 * @param \WP_REST_Request $request Request.
	 * @return \WP_REST_Response
	 */
	public static function history( $request ) {
		$p       = BaseController::page( $request, array( 'decided_gmt' ) );
		$history = Bootstrap::container()->get( 'history' );
		$filters = self::history_filters( $request );
		// Rows on posts the user cannot read are left out of the page and the total (WP-21d, F-11).
		$hidden = Permissions::unreadable( $history->post_ids( $filters ) );
		if ( array() !== $hidden ) {
			$filters['exclude_post_ids'] = $hidden;
		}
		$res = $history->list( $filters, $p['page'], $p['per_page'] );
		$act = (string) $request['action'];
		$out = array();
		foreach ( $res['rows'] as $row ) {
			if ( '' === $act || $act === $row['action'] ) {
				$out[] = PostRef::decorate( $row );
			}
		}
		return BaseController::paged( $out, (int) $res['total'], $p['per_page'] );
	}

	/**
	 * GET /reports/export: CSV with a UTF-8 BOM; `kind` = suggestions|outcomes|ledger|history.
	 *
	 * @param \WP_REST_Request $request Request.
	 * @return \WP_REST_Response|\WP_Error
	 */
	public static function export( $request ) {
		$kind = (string) $request['kind'];
		if ( ! in_array( $kind, self::KINDS, true ) ) {
			return BaseController::invalid( 'kind' );
		}
		$csv = self::BOM . self::csv( $kind, (string) $request['from'], (string) $request['to'], $request );
		Bootstrap::container()->get( 'logger' )->audit(
			'Report exported.',
			array(
				'channel' => 'rest',
				'kind'    => $kind,
				'user_id' => get_current_user_id(),
			)
		);
		Bootstrap::container()->get( 'logger' )->flush();
		$response = new \WP_REST_Response( $csv, 200 );
		$response->header( 'Content-Type', 'text/csv; charset=utf-8' );
		$response->header( 'Content-Disposition', 'attachment; filename="bbai-' . $kind . '-' . gmdate( 'Ymd' ) . '.csv"' );
		$response->header( 'Cache-Control', 'no-store' );
		add_filter( 'rest_pre_serve_request', array( self::class, 'serve_csv' ), 10, 4 );
		return $response;
	}

	/**
	 * CSV body (no BOM) per kind (shared with the parity test).
	 *
	 * @param string                $kind    Kind.
	 * @param string                $from    Y-m-d or ''.
	 * @param string                $to      Y-m-d or ''.
	 * @param \WP_REST_Request|null $request Request (history filters).
	 * @return string
	 */
	public static function csv( string $kind, string $from, string $to, $request = null ): string {
		$c = Bootstrap::container();
		switch ( $kind ) {
			case 'history':
				$f     = null === $request ? array() : self::history_filters( $request );
				$range = array(
					'from' => $from,
					'to'   => $to,
				);
				return $c->get( 'history' )->csv( array_merge( $f, array_filter( $range ) ) );
			case 'suggestions':
				return $c->get( 'reports.export' )->suggestions( $from, $to );
			case 'outcomes':
				return $c->get( 'reports.export' )->outcomes( $from, $to );
		}
		$to   = '' === $to ? gmdate( 'Y-m-d', Clock::now() ) : $to;
		$from = '' === $from ? gmdate( 'Y-m-d', strtotime( $to . ' -29 days' ) ) : $from;
		return $c->get( 'reports.export' )->ledger( $from, $to );
	}

	/**
	 * Prints the CSV body as is (rest_pre_serve_request) for the export route only.
	 * The body is in memory; no file is written.
	 *
	 * @param bool              $served  Served already.
	 * @param \WP_HTTP_Response $result  Result.
	 * @param \WP_REST_Request  $request Request.
	 * @param \WP_REST_Server   $server  Server.
	 * @return bool
	 */
	public static function serve_csv( $served, $result, $request, $server ) {
		unset( $server );
		remove_filter( 'rest_pre_serve_request', array( self::class, 'serve_csv' ), 10 );
		if ( $served || ! $request instanceof \WP_REST_Request || '/' . BaseController::NAMESPACE_V1 . '/reports/export' !== $request->get_route() || ! $result instanceof \WP_HTTP_Response || 200 !== $result->get_status() || ! is_string( $result->get_data() ) ) {
			return $served;
		}
		echo $result->get_data(); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- text/csv download; every cell is quoted and formula-guarded by HistoryQuery::csv_cell().
		return true;
	}

	/**
	 * GET /seo/status: the `wp bbai seo status` data plus detected plugins (A-17c-1).
	 *
	 * @return array
	 */
	public static function seo_status() {
		$detected = array();
		foreach ( Bootstrap::container()->get( 'seo.registry' )->adapters() as $id => $a ) {
			if ( $a->is_active() ) {
				$detected[] = (string) $id;
			}
		}
		return array(
			'adapter'         => SeoRegistry::active()->id(),
			'detected'        => $detected,
			'writable_fields' => array_values( SeoRegistry::writable_fields() ),
		);
	}

	/**
	 * History service filters from the query.
	 *
	 * @param \WP_REST_Request $request Request.
	 * @return array
	 */
	private static function history_filters( $request ): array {
		return array(
			'from'    => (string) $request['from'],
			'to'      => (string) $request['to'],
			'user_id' => (int) $request['user'],
			'post_id' => (int) $request['post_id'],
		);
	}

	/**
	 * Route key.
	 *
	 * @param \WP_REST_Request $request Request.
	 * @return string
	 */
	private static function key( $request ): string {
		$attr = $request->get_attributes();
		$key  = is_array( $attr ) ? (string) ( $attr['bbai_route'] ?? '' ) : '';
		return isset( self::ROUTES[ $key ] ) ? $key : '';
	}
}
