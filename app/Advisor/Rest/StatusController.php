<?php
/**
 * Status, budget, entitlements, onboarding, consent preview, estimate, insights, dashboard,
 * connections and ui-state routes of bbai/v1 (SRS 08 5.2; 09 UIX-027, 030, 033, 042, 043; WP-17b).
 *
 * @package BuddyBot\Advisor
 */

namespace BuddyBot\Advisor\Rest;

use BuddyBot\Advisor\Bootstrap;
use BuddyBot\Advisor\Cli\Commands;
use BuddyBot\Advisor\Http\ConsentGate;
use BuddyBot\Advisor\Licensing\FreemiusClient;
use BuddyBot\Advisor\Licensing\Plans_Payload;
use BuddyBot\Advisor\Pipeline\Candidate_Builder;
use BuddyBot\Advisor\Pipeline\Eligibility;
use BuddyBot\Advisor\Providers\Budget_Guard;
use BuddyBot\Advisor\Providers\Catalogue;
use BuddyBot\Advisor\Providers\Site_Time;
use BuddyBot\Advisor\Providers\Tiers;
use BuddyBot\Advisor\Signals\Window_Aggregator;
use BuddyBot\Advisor\Storage\Options;
use BuddyBot\Advisor\Storage\Repository\LedgerRepository;
use BuddyBot\Advisor\Storage\Repository\RunRepository;
use BuddyBot\Advisor\Storage\Repository\SuggestionRepository;
use BuddyBot\Advisor\Support\Capabilities;
use BuddyBot\Advisor\Support\Clock;
use BuddyBot\Advisor\Support\Settings;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Read-mostly routes. No provider or Google call from any of them (estimate and consent preview
 * are PHP only); no key, token, service-account JSON or prompt text in any response.
 */
final class StatusController {

	public const QUALITIES      = array( 'economy', 'balanced', 'premium' );
	public const GATED_LISTS    = array(
		'losing_traffic'  => 'detector.content_decay',
		'competing_pages' => 'detector.cannibalisation',
	);
	public const TASKS          = array( 'consent', 'google', 'ai', 'voice', 'budget', 'estimate', 'finish' );
	public const STORED_TASKS   = array( 'voice', 'budget', 'finish' );
	public const UI_MAX_BYTES   = 4096;
	public const UI_KEYS        = array( 'v', 'tours', 'resume_banner_dismissed_until', 'review', 'settings', 'notice_drawer_seen', 'legacy_notice' );
	public const UI_TOUR_VALUES = array( 'done', 'hidden' );
	public const INSIGHTS_KEY   = 'bbai_insights_cache';
	public const INSIGHTS_TTL   = 60;
	public const EXCERPT_CHARS  = 300;

	/**
	 * Route config: key => [method, path, cap, cookie, [max, window], callback, schema].
	 */
	public const ROUTES = array(
		'status'          => array( 'GET', '/status', Capabilities::REVIEW, false, array( 300, 60 ), 'status', 'Status' ),
		'budget'          => array( 'GET', '/budget', Capabilities::MANAGE, false, array( 120, 60 ), 'budget', 'Budget' ),
		'entitlements'    => array( 'GET', '/entitlements', Capabilities::MANAGE, false, array( 60, 60 ), 'entitlements', 'Entitlements' ),
		'ent_refresh'     => array( 'POST', '/entitlements/refresh', Capabilities::MANAGE, true, array( 6, 3600 ), 'entitlements_refresh', 'EntRefresh' ),
		'onboarding'      => array( 'GET', '/onboarding', Capabilities::MANAGE, false, array( 120, 60 ), 'onboarding', 'Onboarding' ),
		'onboarding_task' => array( 'POST', '/onboarding/(?P<task>voice|budget|finish)', Capabilities::MANAGE, true, array( 30, 60 ), 'onboarding_task', 'Onboarding' ),
		'consent_preview' => array( 'GET', '/consent/preview', Capabilities::MANAGE, false, array( 30, 60 ), 'consent_preview', 'ConsentPreview' ),
		'estimate'        => array( 'POST', '/estimate', Capabilities::MANAGE, true, array( 30, 60 ), 'estimate', 'Estimate' ),
		'insights'        => array( 'GET', '/insights', Capabilities::REVIEW, false, array( 60, 60 ), 'insights', 'Insights' ),
		'dashboard'       => array( 'GET', '/dashboard', Capabilities::REVIEW, false, array( 60, 60 ), 'dashboard', 'Dashboard' ),
		'connections'     => array( 'GET', '/connections', Capabilities::MANAGE, false, array( 120, 60 ), 'connections', 'Connections' ),
		'ui_get'          => array( 'GET', '/ui-state', Capabilities::REVIEW, false, array( 120, 60 ), 'ui_get', 'UiState' ),
		'ui_put'          => array( 'PUT', '/ui-state', Capabilities::REVIEW, true, array( 120, 60 ), 'ui_put', 'UiState' ),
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
				'args'                => array(),
				'bbai_route'          => $key,
			);
		}
		foreach ( $by_path as $path => $handlers ) {
			$schema             = self::ROUTES[ $handlers[0]['bbai_route'] ][6];
			$handlers['schema'] = static function () use ( $schema ) {
				return Schema::get( $schema );
			};
			register_rest_route( BaseController::NAMESPACE_V1, $path, $handlers );
		}
	}

	/**
	 * Guard per route.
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
		$guard = BaseController::guard( $request, $r[2], $r[3] );
		if ( true !== $guard ) {
			return $guard;
		}
		$cap = BaseController::body_cap( $request, BaseController::BODY_DECISION );
		return null === $cap ? true : $cap;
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
		$lim = BaseController::limit( 'status_' . $key, get_current_user_id(), $r[4][0], $r[4][1] );
		if ( null !== $lim ) {
			return $lim;
		}
		$out = call_user_func( array( self::class, $r[5] ), $request );
		return $out instanceof \WP_Error ? $out : rest_ensure_response( $out );
	}

	/**
	 * GET /status: boot summary (UIX-042). The unread count is read through the
	 * `bbai_unread_count( int $count, int $user_id )` seam (0 until notices exist, WP-17e).
	 *
	 * @return array
	 */
	public static function status() {
		$ent = self::service( 'entitlements' );
		$s   = null === $ent ? array() : $ent->snapshot();
		$ob  = self::onboarding_state();
		return array(
			'plan'           => array(
				'plan'           => (string) ( $s['plan'] ?? '' ),
				'label'          => (string) ( $s['label'] ?? '' ),
				'is_trial'       => (bool) ( $s['is_trial'] ?? false ),
				'trial_ends_gmt' => $s['trial_ends_gmt'] ?? null,
			),
			'active_run'     => RunsController::status( self::runs()->active() ),
			'unread_count'   => max( 0, (int) apply_filters( 'bbai_unread_count', 0, get_current_user_id() ) ),
			'pending_review' => self::pending_review(),
			'setup'          => array(
				'setup_complete' => $ob['setup_complete'],
				'done'           => $ob['done'],
				'total'          => $ob['total'],
			),
		);
	}

	/**
	 * GET /budget.
	 *
	 * @return array
	 */
	public static function budget() {
		$caps   = Budget_Guard::settings();
		$guard  = self::service( 'budget' );
		$active = self::runs()->active();
		$spent  = $guard instanceof Budget_Guard ? $guard->spent( null === $active ? 0 : (int) $active['id'], 'usd_micros' ) : array(
			'run'   => 0,
			'day'   => 0,
			'month' => 0,
		);
		$period = Site_Time::periods( Clock::now() );
		$ledger = self::service( 'repo.ledger' );
		$ledger = $ledger instanceof LedgerRepository ? $ledger : new LedgerRepository();
		$by     = array();
		foreach ( $ledger->sum_by( 'provider', $period['month'][0], $period['month'][1] ) as $r ) {
			$by[] = array(
				'id'           => $r['key'],
				'unit'         => $r['unit'],
				'calls'        => $r['calls'],
				'spent_micros' => $r['cost_micros'],
			);
		}
		$cat = self::service( 'catalogue.models' );
		return array(
			'caps'                => $caps,
			'spent_day'           => (int) $spent['day'],
			'spent_month'         => (int) $spent['month'],
			'spent_run'           => (int) $spent['run'],
			'by_provider'         => $by,
			'price_table_version' => $cat instanceof Catalogue ? $cat->version() : ( new Catalogue() )->version(),
		);
	}

	/**
	 * GET /entitlements (read only; 11).
	 *
	 * @return array
	 */
	public static function entitlements() {
		$ent    = self::service( 'entitlements' );
		$s      = null === $ent ? array() : $ent->snapshot();
		$client = self::license_client();
		$plan   = (string) ( $s['plan'] ?? '' );
		return array(
			'plan'            => $plan,
			'label'           => (string) ( $s['label'] ?? '' ),
			'is_trial'        => (bool) ( $s['is_trial'] ?? false ),
			'trial_ends_gmt'  => $s['trial_ends_gmt'] ?? null,
			'source'          => (string) ( $s['source']['type'] ?? '' ),
			'upgrade_url'     => esc_url_raw( (string) apply_filters( 'bbai_upgrade_url', '' ) ),
			// WP-20a: paid licence without the premium code (free zip), and the plan-change toast source (LIC-070).
			'premium_missing' => \BuddyBot\Advisor\Licensing\Refresh::premium_missing(),
			'plan_toast'      => \BuddyBot\Advisor\Licensing\Refresh::toast_once( (string) ( $s['label'] ?? '' ), get_current_user_id() ),
			// WP-20c: the Plans screen.
			'plans'           => Plans_Payload::plans( $plan ),
			'trial'           => self::trial( $client ),
			'account_url'     => null === $client ? '' : esc_url_raw( $client->account_url() ),
			'licence'         => array( 'renews_gmt' => null === $client ? null : $client->renews_gmt() ),
		);
	}

	/**
	 * POST /entitlements/refresh: "Check licence again" (LIC-043). Same path as the daily task and the CLI.
	 * No payload is read; the answer says whether the plan changed.
	 *
	 * @return array{plan:string,label:string,changed:bool}
	 */
	public static function entitlements_refresh() {
		$ent = self::service( 'entitlements' );
		$old = null === $ent ? '' : $ent->plan_key();
		\BuddyBot\Advisor\Licensing\Refresh::run();
		$new     = null === $ent ? '' : $ent->plan_key();
		$changed = $old !== $new;
		if ( $changed ) {
			// This user sees the change in the answer; no second toast on the next load.
			\BuddyBot\Advisor\Licensing\Refresh::mark_toast_seen( get_current_user_id() );
		}
		return array(
			'plan'    => $new,
			'label'   => null === $ent ? '' : $ent->plan_label(),
			'changed' => $changed,
		);
	}

	/**
	 * The trial block: available only when the SDK says so (LIC-044).
	 *
	 * Off until `Plans_Payload::TRIAL_APPROVED` is true [OWNER APPROVAL: Manvir]; `$approved` is a test seam.
	 *
	 * @param FreemiusClient|null $client   Client.
	 * @param bool|null           $approved Override of the approval constant (tests only).
	 * @return array
	 */
	private static function trial( $client, ?bool $approved = null ): array {
		$approved = $approved ?? \BuddyBot\Advisor\Licensing\Plans_Payload::TRIAL_APPROVED;
		$avail    = $approved && null !== $client && $client->trial_available();
		return array(
			'available' => $avail,
			'url'       => $avail ? esc_url_raw( $client->trial_url() ) : '',
			// OWNER APPROVAL NEEDED (Manvir Badwal, D-142): the trial wording below is a placeholder from SRS 11 10.1 and
			// 09b S10 (u.trial). It is sent only when the SDK says the trial is available. Replace once approved.
			'label'     => $avail ? __( 'Start the free 14-day Pro trial', 'buddybot-ai-custom-ai-assistant-and-chat-agent' ) : '',
			'note'      => $avail ? __( 'Try Pro free for 14 days. No card needed.', 'buddybot-ai-custom-ai-assistant-and-chat-agent' ) : '',
		);
	}

	/**
	 * The licence client, or null when the module has none (tests, no SDK).
	 *
	 * @return \BuddyBot\Advisor\Licensing\FreemiusClient|null
	 */
	private static function license_client() {
		$c = self::service( 'license.client' );
		return $c instanceof FreemiusClient ? $c : null;
	}

	/**
	 * GET /onboarding.
	 *
	 * @return array
	 */
	public static function onboarding() {
		return self::onboarding_state();
	}

	/**
	 * POST /onboarding/{voice|budget|finish}.
	 *
	 * @param \WP_REST_Request $request Request.
	 * @return array|\WP_Error
	 */
	public static function onboarding_task( $request ) {
		$task    = (string) $request['task'];
		$allowed = array(
			'voice'  => array(),
			'budget' => array( 'month_cap_micros' ),
			'finish' => array( 'run_first', 'tours' ),
		);
		if ( ! isset( $allowed[ $task ] ) ) {
			return BaseController::invalid( 'task' );
		}
		$body = BaseController::body( $request, $allowed[ $task ] );
		if ( is_wp_error( $body ) ) {
			return $body;
		}
		if ( ! ConsentGate::is_valid() ) {
			return BaseController::error( 'consent_required' );
		}
		foreach ( array( 'run_first', 'tours' ) as $b ) {
			if ( isset( $body[ $b ] ) && ! is_bool( $body[ $b ] ) ) {
				return BaseController::invalid( $b );
			}
		}
		if ( 'budget' === $task && array_key_exists( 'month_cap_micros', $body ) ) {
			$clean = Settings_Schema::validate( array( 'budget.month_cap_micros' => $body['month_cap_micros'] ) );
			if ( is_wp_error( $clean ) ) {
				return BaseController::invalid( 'month_cap_micros' );
			}
			Settings_Schema::write( $clean );
		}
		if ( 'finish' === $task ) {
			$state = self::onboarding_state();
			if ( ! $state['by_id']['google'] || ! $state['by_id']['ai'] ) {
				return BaseController::error( 'invalid_transition' );
			}
			if ( isset( $body['tours'] ) ) {
				$ui          = self::ui_state( get_current_user_id() );
				$ui['tours'] = array_fill_keys( array( 'overview', 'review', 'settings', 'logs', 'setup', 'connect', 'budget' ), $body['tours'] ? null : 'hidden' );
				update_user_meta( get_current_user_id(), Options::USER_META_UI_STATE, $ui );
			}
		}
		$extra = 'finish' === $task ? array( 'run_first' => (bool) ( $body['run_first'] ?? false ) ) : array();
		self::flag( $task, $extra );
		return self::onboarding_state();
	}

	/**
	 * GET /consent/preview: server-built sample payload for the newest published post (UIX-033).
	 * PHP only; emails, IP addresses and card-like numbers removed. No external request.
	 *
	 * @return array
	 */
	public static function consent_preview() {
		$posts = get_posts(
			array(
				'post_type'    => Eligibility::post_types(),
				'post_status'  => 'publish',
				'has_password' => false,
				'numberposts'  => 1,
				'orderby'      => 'date',
				'order'        => 'DESC',
			)
		);
		if ( empty( $posts ) ) {
			return array(
				'sample'           => true,
				'post_id'          => 0,
				'payload'          => null,
				'external_request' => false,
			);
		}
		$p       = $posts[0];
		$text    = '' !== trim( (string) $p->post_excerpt ) ? (string) $p->post_excerpt : (string) $p->post_content;
		$text    = trim( (string) preg_replace( '/\s+/', ' ', wp_strip_all_tags( strip_shortcodes( $text ) ) ) );
		$excerpt = self::scrub( function_exists( 'mb_substr' ) ? mb_substr( $text, 0, self::EXCERPT_CHARS ) : substr( $text, 0, self::EXCERPT_CHARS ) );
		$metrics = array(
			'clicks'      => 0,
			'impressions' => 0,
			'position'    => null,
		);
		$totals  = ( new Window_Aggregator() )->page_totals( 'W90' );
		if ( isset( $totals[ $p->ID ] ) ) {
			$metrics = array(
				'clicks'      => (int) $totals[ $p->ID ]['clicks'],
				'impressions' => (int) $totals[ $p->ID ]['impressions'],
				'position'    => round( (float) $totals[ $p->ID ]['position'], 1 ),
			);
		}
		return array(
			'sample'           => true,
			'post_id'          => (int) $p->ID,
			'payload'          => array(
				'title'   => self::scrub( wp_strip_all_tags( get_the_title( $p ) ) ),
				'url'     => (string) get_permalink( $p ),
				'excerpt' => $excerpt,
				'metrics' => $metrics,
			),
			'external_request' => false,
		);
	}

	/**
	 * POST /estimate: `{quality?, scope?}`; no run row, no AI call. Marks the setup task done.
	 *
	 * @param \WP_REST_Request $request Request.
	 * @return array|\WP_Error
	 */
	public static function estimate( $request ) {
		$body = BaseController::body( $request, array( 'quality', 'scope' ) );
		if ( is_wp_error( $body ) ) {
			return $body;
		}
		$quality = $body['quality'] ?? null;
		if ( null !== $quality && ( ! is_string( $quality ) || ! in_array( $quality, self::QUALITIES, true ) ) ) {
			return BaseController::invalid( 'quality' );
		}
		$scope = $body['scope'] ?? array();
		if ( ! is_array( $scope ) || array() !== array_diff( array_keys( $scope ), array( 'post_ids' ) ) ) {
			return BaseController::invalid( 'scope' );
		}
		foreach ( (array) ( $scope['post_ids'] ?? array() ) as $id ) {
			if ( ! is_int( $id ) || $id < 1 ) {
				return BaseController::invalid( 'scope' );
			}
		}
		$out = self::estimate_payload( $quality, $scope );
		self::flag( 'estimate' );
		return $out;
	}

	/**
	 * GET /insights: PHP-only lists and KPIs (PIP-204, UIX-043).
	 *
	 * @return array
	 */
	public static function insights() {
		$i           = self::insights_data();
		$gated       = self::gate_lists( $i['lists'] );
		$i['lists']  = self::with_posts( $gated['lists'] );
		$i['locked'] = $gated['locked'];
		return $i;
	}

	/**
	 * Plan gating of the two premium lists (UIX-043, H-03): a plan without the detector feature gets an
	 * empty list and a `locked` flag. Decided per request through Entitlements::can() (never by a
	 * premium class), after the shared cache, so a plan change shows at once. `wp bbai candidates instant`
	 * uses the same gate (WP-21b).
	 *
	 * @param array $lists Lists from the cache.
	 * @return array{lists:array,locked:array}
	 */
	public static function gate_lists( array $lists ): array {
		$ent    = self::service( 'entitlements' );
		$locked = array();
		foreach ( self::GATED_LISTS as $list => $feature ) {
			$locked[ $list ] = null === $ent || ! $ent->can( $feature );
			if ( $locked[ $list ] ) {
				$lists[ $list ] = array();
			}
		}
		return array(
			'lists'  => $lists,
			'locked' => $locked,
		);
	}

	/**
	 * Adds post titles and edit links per request and user, after the shared cache (H-21).
	 *
	 * @param array $lists Lists from the cache.
	 * @return array
	 */
	private static function with_posts( array $lists ): array {
		foreach ( $lists as $name => $rows ) {
			foreach ( (array) $rows as $i => $row ) {
				if ( is_array( $row ) && ( isset( $row['post_id'] ) || isset( $row['post_ids'] ) ) ) {
					$lists[ $name ][ $i ] = PostRef::decorate( $row );
				}
			}
		}
		return $lists;
	}

	/**
	 * GET /dashboard: KPIs, opportunities summary, status row (D-030).
	 *
	 * @return array
	 */
	public static function dashboard() {
		$i     = self::insights_data();
		$gated = self::gate_lists( $i['lists'] );
		$opps  = array();
		foreach ( $gated['lists'] as $name => $rows ) {
			$opps[ $name ] = array(
				'count' => count( $rows ),
				'top'   => self::with_posts( array( $name => array_slice( $rows, 0, 3 ) ) )[ $name ],
			);
			if ( isset( $gated['locked'][ $name ] ) ) {
				$opps[ $name ]['locked'] = $gated['locked'][ $name ];
			}
		}
		$last = self::runs()->search( array( 'status' => RunRepository::FINAL_STATUSES ), 'id', 'DESC', 1, 0 );
		return array(
			'kpis'          => $i['kpis'],
			'opportunities' => $opps,
			'status'        => array(
				'active_run'     => RunsController::status( self::runs()->active() ),
				'pending_review' => self::pending_review(),
				'last_run'       => array() === $last ? null : array(
					'id'           => (int) $last[0]['id'],
					'status'       => (string) $last[0]['status'],
					'finished_gmt' => $last[0]['finished_gmt'],
				),
			),
		);
	}

	/**
	 * GET /connections: per AI provider and Google method, masked only.
	 *
	 * @return array
	 */
	public static function connections() {
		$ai = array();
		foreach ( AiConnectionsController::PROVIDERS as $p ) {
			$ai[] = AiConnectionsController::connection( $p );
		}
		$google = array();
		foreach ( GoogleConnectionsController::METHODS as $m ) {
			$google[] = GoogleConnectionsController::connection( $m );
		}
		return array(
			'ai'     => $ai,
			'google' => $google,
		);
	}

	/**
	 * GET /ui-state.
	 *
	 * @return array
	 */
	public static function ui_get() {
		return self::ui_state( get_current_user_id() );
	}

	/**
	 * PUT /ui-state: partial, merged; max 4 KB (413).
	 *
	 * @param \WP_REST_Request $request Request.
	 * @return array|\WP_Error
	 */
	public static function ui_put( $request ) {
		if ( strlen( (string) $request->get_body() ) > self::UI_MAX_BYTES ) {
			return BaseController::error( 'file_too_large' );
		}
		$body = BaseController::body( $request, self::UI_KEYS );
		if ( is_wp_error( $body ) ) {
			return $body;
		}
		foreach ( $body as $k => $v ) {
			if ( ! self::ui_value_ok( $v, 0 ) ) {
				return BaseController::invalid( $k );
			}
		}
		if ( isset( $body['tours'] ) ) {
			if ( ! is_array( $body['tours'] ) ) {
				return BaseController::invalid( 'tours' );
			}
			foreach ( $body['tours'] as $t ) {
				if ( null !== $t && ! in_array( $t, self::UI_TOUR_VALUES, true ) ) {
					return BaseController::invalid( 'tours' );
				}
			}
		}
		$uid    = get_current_user_id();
		$merged = array_replace_recursive( self::ui_state( $uid ), self::ui_clean( $body ) );
		if ( strlen( (string) wp_json_encode( $merged ) ) > self::UI_MAX_BYTES ) {
			return BaseController::error( 'file_too_large' );
		}
		update_user_meta( $uid, Options::USER_META_UI_STATE, $merged );
		return $merged;
	}

	/**
	 * Estimate per quality level (05 section 12) through the `wp bbai estimate` code path. No run
	 * row, no AI call.
	 *
	 * @param string|null $quality One of QUALITIES, or null for all three.
	 * @param array       $scope   RunCreate scope (post_ids narrows the post count).
	 * @return array
	 */
	public static function estimate_payload( ?string $quality, array $scope = array() ): array {
		$posts   = ! empty( $scope['post_ids'] ) ? count( (array) $scope['post_ids'] ) : self::post_count();
		$levels  = null === $quality ? self::QUALITIES : array( $quality );
		$out     = array();
		$maxes   = array();
		$version = '';
		foreach ( $levels as $q ) {
			$e         = Commands::estimate_run( $posts, '', Tiers::profile( $q ) );
			$version   = (string) $e->price_version;
			$out[ $q ] = array(
				'low_micros'      => (int) $e->low_micros,
				'expected_micros' => (int) $e->expected_micros,
				'max_micros'      => (int) $e->max_micros,
				'unit'            => (string) $e->unit,
				'price_known'     => (bool) $e->price_known,
				'banner'          => (string) $e->banner,
			);

			// Token-unit estimates are held to the token cap by the runner, so they store 0 micros.
			$maxes[ $q ] = ( $e->price_known && 'usd_micros' === (string) $e->unit ) ? (int) $e->max_micros : 0;
		}
		return array(
			'estimate_id'         => Estimate_Ticket::issue( $maxes, $posts ),
			'posts'               => $posts,
			'levels'              => $out,
			'price_table_version' => $version,
			'ai_calls'            => 0,
		);
	}

	/**
	 * Published posts of the supported post types.
	 *
	 * @return int
	 */
	public static function post_count(): int {
		$n = 0;
		foreach ( Eligibility::post_types() as $type ) {
			$c  = wp_count_posts( $type );
			$n += isset( $c->publish ) ? (int) $c->publish : 0;
		}
		return $n;
	}

	/**
	 * Seven-task checklist derived from stored state (UIX-030; A-17b-2).
	 *
	 * @return array
	 */
	public static function onboarding_state(): array {
		$flags   = Settings::get( 'onboarding', array() );
		$flags   = is_array( $flags ) ? $flags : array();
		$consent = ConsentGate::is_valid();
		$google  = false;
		foreach ( GoogleConnectionsController::METHODS as $m ) {
			$google = $google || 'connected' === ( GoogleConnectionsController::connection( $m )['status'] ?? '' );
		}
		$ai = false;
		foreach ( AiConnectionsController::PROVIDERS as $p ) {
			$ai = $ai || ! empty( AiConnectionsController::connection( $p )['configured'] );
		}
		$budget = get_option( Options::BUDGET, array() );
		$done   = array(
			'consent'  => $consent,
			'google'   => $google,
			'ai'       => $ai,
			'voice'    => ! empty( $flags['voice'] ) || false !== get_option( Options::VOICE_PREFIX . 'default', false ),
			'budget'   => ! empty( $flags['budget'] ) || ( is_array( $budget ) && isset( $budget['month_cap_micros'] ) ),
			'estimate' => ! empty( $flags['estimate'] ),
			'finish'   => ! empty( $flags['finish'] ),
		);
		$tasks  = array();
		foreach ( self::TASKS as $id ) {
			$lock = '';
			if ( 'consent' !== $id && ! $consent ) {
				$lock = 'locked_consent';
			} elseif ( in_array( $id, array( 'estimate', 'finish' ), true ) && ( ! $google || ! $ai ) ) {
				$lock = 'locked_connect';
			}
			$tasks[] = array(
				'id'     => $id,
				'done'   => $done[ $id ],
				'locked' => '' !== $lock,
				'reason' => $lock,
				'stored' => in_array( $id, self::STORED_TASKS, true ),
			);
		}
		return array(
			'tasks'          => $tasks,
			'done'           => count( array_filter( $done ) ),
			'total'          => count( self::TASKS ),
			'setup_complete' => $done['finish'],
			'run_first'      => ! empty( $flags['run_first'] ),
			'by_id'          => $done,
		);
	}

	/**
	 * Stores a task flag in bbai_settings['onboarding'].
	 *
	 * @param string $task  Task id.
	 * @param array  $extra Extra flags.
	 * @return void
	 */
	private static function flag( string $task, array $extra = array() ): void {
		$all               = get_option( Options::SETTINGS, array() );
		$all               = is_array( $all ) ? $all : array();
		$ob                = is_array( $all['onboarding'] ?? null ) ? $all['onboarding'] : array();
		$ob[ $task ]       = Clock::now_gmt();
		$all['onboarding'] = array_merge( $ob, $extra );
		update_option( Options::SETTINGS, $all, false );
	}

	/**
	 * Lists and KPIs shared by /insights and /dashboard; cached 60 s (A-17b-3).
	 *
	 * @return array
	 */
	private static function insights_data(): array {
		$cached = get_transient( self::INSIGHTS_KEY );
		if ( is_array( $cached ) && isset( $cached['lists'], $cached['kpis'] ) ) {
			return $cached;
		}
		$w    = new Window_Aggregator();
		$sum  = static function ( array $rows, string $col ): int {
			return (int) array_sum( array_map( 'intval', array_column( $rows, $col ) ) );
		};
		$w0   = $w->page_totals( 'W0' );
		$w1   = $w->page_totals( 'W1' );
		$repo = self::suggestions();
		$wk   = $w->weekly_series( 12 );
		$out  = array(
			'lists'         => Candidate_Builder::instant( 10, $w ),
			'kpis'          => array(
				'clicks_w0'          => $sum( $w0, 'clicks' ),
				'clicks_w1'          => $sum( $w1, 'clicks' ),
				'impressions_w0'     => $sum( $w0, 'impressions' ),
				'impressions_w1'     => $sum( $w1, 'impressions' ),
				'clicks_weekly'      => $wk['clicks'],
				'impressions_weekly' => $wk['impressions'],
				'applied_30d'        => $repo->count_applied_since( SuggestionRepository::TYPES, gmdate( 'Y-m-d H:i:s', Clock::now() - 30 * DAY_IN_SECONDS ) ),
				'pending_review'     => self::pending_review(),
			),
			'generated_gmt' => Clock::now_gmt(),
		);
		set_transient( self::INSIGHTS_KEY, $out, self::INSIGHTS_TTL );
		return $out;
	}

	/**
	 * Public reader of the pending review count for the admin menu badge (WP-18a).
	 *
	 * @return int
	 */
	public static function pending_review_count(): int {
		return self::pending_review();
	}

	/**
	 * Rows waiting for review (proposed + needs_input).
	 *
	 * @return int
	 */
	private static function pending_review(): int {
		$c = self::suggestions()->count_by_status();
		return (int) ( $c['proposed'] ?? 0 ) + (int) ( $c['needs_input'] ?? 0 );
	}

	/**
	 * Removes emails, IP addresses and card-like numbers (UIX-033).
	 *
	 * @param string $text Text.
	 * @return string
	 */
	public static function scrub( string $text ): string {
		$text = (string) preg_replace( '/[A-Z0-9._%+-]+@[A-Z0-9.-]+\.[A-Z]{2,}/i', '[email]', $text );
		$text = (string) preg_replace( '/\b(?:\d{1,3}\.){3}\d{1,3}\b/', '[ip]', $text );
		$text = (string) preg_replace( '/\b(?:[0-9A-F]{1,4}:){2,7}[0-9A-F]{1,4}\b/i', '[ip]', $text );
		return (string) preg_replace( '/\b(?:\d[ -]?){12,18}\d\b/', '[number]', $text );
	}

	/**
	 * Stored UI state of a user.
	 *
	 * @param int $user_id User.
	 * @return array
	 */
	private static function ui_state( int $user_id ): array {
		$v = get_user_meta( $user_id, Options::USER_META_UI_STATE, true );
		return is_array( $v ) && array() !== $v ? $v : array( 'v' => 1 );
	}

	/**
	 * Scalars, null or nested arrays (depth 2) of them; strings <= 200 chars.
	 *
	 * @param mixed $v     Value.
	 * @param int   $depth Depth.
	 * @return bool
	 */
	private static function ui_value_ok( $v, int $depth ): bool {
		if ( is_array( $v ) ) {
			if ( $depth >= 2 ) {
				return false;
			}
			foreach ( $v as $k => $one ) {
				if ( ! preg_match( '/^[a-z0-9_]{1,40}$/', (string) $k ) || ! self::ui_value_ok( $one, $depth + 1 ) ) {
					return false;
				}
			}
			return true;
		}
		return null === $v || is_bool( $v ) || is_int( $v ) || ( is_string( $v ) && strlen( $v ) <= 200 );
	}

	/**
	 * Sanitised copy.
	 *
	 * @param array $v Value.
	 * @return array
	 */
	private static function ui_clean( array $v ): array {
		foreach ( $v as $k => $one ) {
			$v[ $k ] = is_array( $one ) ? self::ui_clean( $one ) : ( is_string( $one ) ? sanitize_text_field( $one ) : $one );
		}
		return $v;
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

	/**
	 * Container service or null.
	 *
	 * @param string $id Id.
	 * @return mixed
	 */
	private static function service( string $id ) {
		$c = Bootstrap::container();
		return null !== $c && $c->has( $id ) ? $c->get( $id ) : null;
	}

	/**
	 * Runs repository.
	 *
	 * @return RunRepository
	 */
	private static function runs(): RunRepository {
		$r = self::service( 'repo.runs' );
		return $r instanceof RunRepository ? $r : new RunRepository();
	}

	/**
	 * Suggestions repository.
	 *
	 * @return SuggestionRepository
	 */
	private static function suggestions(): SuggestionRepository {
		$r = self::service( 'repo.suggestions' );
		return $r instanceof SuggestionRepository ? $r : new SuggestionRepository();
	}
}
