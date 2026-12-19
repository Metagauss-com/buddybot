<?php
/**
 * The single entitlements resolver (SRS 11 LIC-050..055, LIC-060..066).
 *
 * @package BuddyBot\Advisor
 */

namespace BuddyBot\Advisor\Licensing;

use BuddyBot\Advisor\Contracts\Entitlement;
use BuddyBot\Advisor\Contracts\Logger;
use BuddyBot\Advisor\Support\Clock;
use BuddyBot\Advisor\Support\Hasher;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Decides plan, limits, usage and throttle. Reads the snapshot, the plan config and stored rows only:
 * never a remote call, so it is safe in cron, REST and front end (LIC-051). Throttles defer new
 * generation only; review, apply, discard and undo never pass through here (LIC-002, LIC-060).
 */
final class Entitlements implements Entitlement {

	public const METERS = array( 'suggestions', 'new_posts', 'runs' );

	/**
	 * Upper bound for "used in the current window": rows dated after the window (clock moved back)
	 * still count, so a clock change cannot create units (LIC-065).
	 */
	private const FAR_FUTURE = '9999-12-31 23:59:59';

	/**
	 * Snapshot store.
	 *
	 * @var SnapshotStore
	 */
	private SnapshotStore $store;

	/**
	 * Plan config.
	 *
	 * @var LimitConfig
	 */
	private LimitConfig $config;

	/**
	 * Usage counts.
	 *
	 * @var UsageRepository
	 */
	private UsageRepository $usage;

	/**
	 * Capability registry.
	 *
	 * @var Capability_Registry
	 */
	private Capability_Registry $caps;

	/**
	 * Sources in evaluation order.
	 *
	 * @var Source[]
	 */
	private array $sources = array();

	/**
	 * Logger.
	 *
	 * @var Logger|null
	 */
	private ?Logger $logger;

	/**
	 * Clock seam (returns unix time).
	 *
	 * @var callable|null
	 */
	private $now;

	/**
	 * Force-plan reader seam (returns array( ?string $value, bool $allowed )).
	 *
	 * @var callable|null
	 */
	private $force;

	/**
	 * In-request resolution cache.
	 *
	 * @var array|null
	 */
	private ?array $resolved = null;

	/**
	 * Open reservations by id.
	 *
	 * @var array<string,array>
	 */
	private array $reservations = array();

	/**
	 * Consumed suggestion ids per meter (idempotency, this request).
	 *
	 * @var array<string,array<int,bool>>
	 */
	private array $consumed = array();

	/**
	 * Whether the ignored force-plan warning was logged.
	 *
	 * @var bool
	 */
	private bool $force_warned = false;

	/**
	 * Constructor (LIC-054).
	 *
	 * @param SnapshotStore       $store   Snapshot store.
	 * @param LimitConfig         $config  Plan config.
	 * @param UsageRepository     $usage   Usage counts.
	 * @param Capability_Registry $caps    Capability registry (booted here).
	 * @param Source[]            $sources Sources in evaluation order.
	 * @param Logger|null         $logger  Logger.
	 * @param callable|null       $now     Returns unix time.
	 * @param callable|null       $force   Returns array( ?string value, bool allowed ) for BBAI_FORCE_PLAN.
	 */
	public function __construct( SnapshotStore $store, LimitConfig $config, UsageRepository $usage, Capability_Registry $caps, array $sources, ?Logger $logger = null, ?callable $now = null, ?callable $force = null ) {
		$this->store  = $store;
		$this->config = $config;
		$this->usage  = $usage;
		$this->caps   = $caps;
		$this->logger = $logger;
		$this->now    = $now;
		$this->force  = $force;
		foreach ( $sources as $s ) {
			if ( $s instanceof Source ) {
				$this->sources[] = $s;
			}
		}
		$this->caps->boot();
	}

	/**
	 * Effective plan key.
	 *
	 * @return string
	 */
	public function plan_key(): string {
		return $this->resolved()['plan'];
	}

	/**
	 * Translated plan label.
	 *
	 * @return string
	 */
	public function plan_label(): string {
		return self::label_for( $this->plan_key() );
	}

	/**
	 * Translated label of any plan key (WP-20c: the plans table reads every label here, so no plan name is
	 * written anywhere else).
	 *
	 * @param string $key Plan key (free|plus|pro|agency).
	 * @return string
	 */
	public static function label_for( string $key ): string {
		switch ( $key ) {
			case 'plus':
				/* translators: Name of the paid plan "Plus". */
				return __( 'BuddyBot Plus', 'buddybot-ai-custom-ai-assistant-and-chat-agent' );
			case 'pro':
				/* translators: Name of the paid plan "Pro". */
				return __( 'BuddyBot Pro', 'buddybot-ai-custom-ai-assistant-and-chat-agent' );
			case 'agency':
				/* translators: Name of the paid plan "Agency". */
				return __( 'BuddyBot Agency', 'buddybot-ai-custom-ai-assistant-and-chat-agent' );
			default:
				/* translators: Name of the free plan. */
				return __( 'BuddyBot Free', 'buddybot-ai-custom-ai-assistant-and-chat-agent' );
		}
	}

	/**
	 * Winning source.
	 *
	 * @return array{type:string,detail:string}
	 */
	public function source(): array {
		$r = $this->resolved();
		return array(
			'type'   => $r['type'],
			'detail' => $r['detail'],
		);
	}

	/**
	 * Whether on an active trial.
	 *
	 * @return bool
	 */
	public function is_trial(): bool {
		return $this->resolved()['is_trial'];
	}

	/**
	 * Trial end (GMT).
	 *
	 * @return string|null
	 */
	public function trial_ends_gmt(): ?string {
		return $this->resolved()['trial_ends_gmt'];
	}

	/**
	 * Limit (int) or feature value of the effective plan; false for an unknown key. Never a WP_Error.
	 *
	 * @param string $key Key.
	 * @return int|bool|string
	 */
	public function limit( string $key ) {
		$p = $this->config->plan( $this->plan_key() );
		if ( null === $p ) {
			return false;
		}
		if ( isset( $p['limits'][ $key ] ) ) {
			return (int) $p['limits'][ $key ];
		}
		return array_key_exists( $key, $p['features'] ) ? $p['features'][ $key ] : false;
	}

	/**
	 * Feature allowed: flagged for the plan, and (unless the free plan already has it, i.e. it ships in
	 * the free build) registered in the capability registry (LIC-036, LIC-082).
	 *
	 * @param string $feature Feature id.
	 * @return bool
	 */
	public function can( string $feature ): bool {
		$p = $this->config->plan( $this->plan_key() );
		if ( null === $p || ! self::on( $p['features'][ $feature ] ?? false ) ) {
			return false;
		}
		$free = $this->config->plan( 'free' );
		if ( null !== $free && self::on( $free['features'][ $feature ] ?? false ) ) {
			return true;
		}
		return $this->caps->has( $feature );
	}

	/**
	 * Usage of a meter in its window (site timezone). Unknown meter: unlimited, warning.
	 *
	 * @param string $meter suggestions|new_posts|runs|suggestions_week.
	 * @return Usage
	 */
	public function usage( string $meter ): Usage {
		try {
			$now = $this->now();
			if ( 'suggestions' === $meter || 'new_posts' === $meter ) {
				list( $from, $to ) = Windows::month( $now );
				$used              = 'suggestions' === $meter ? $this->usage->suggestions_between( $from, self::FAR_FUTURE ) : $this->usage->new_posts_between( $from, self::FAR_FUTURE );
				$limit             = (int) $this->limit( 'suggestions' === $meter ? 'suggestions_per_month' : 'new_posts_per_month' );
				return Usage::make( $meter, $used, $limit, $from, $to );
			}
			if ( 'suggestions_week' === $meter ) { // WP-20c: pace meter shown on the Plans screen; not reserved here.
				list( $from, $to ) = Windows::week( $now );
				return Usage::make( $meter, $this->usage->suggestions_between( $from, self::FAR_FUTURE ), (int) $this->limit( 'suggestions_per_week_pace' ), $from, $to );
			}
			if ( 'runs' === $meter ) {
				$hours = (int) $this->limit( 'runs_min_interval_hours' );
				$last  = SnapshotStore::ts( $this->usage->last_generating_run_started_gmt() );
				$start = null === $last ? $now : $last;
				$end   = $start + max( 0, $hours ) * 3600;
				$used  = null !== $last && $now < $end ? 1 : 0;
				return Usage::make( 'runs', $used, $hours > 0 ? 1 : -1, gmdate( 'Y-m-d H:i:s', $start ), gmdate( 'Y-m-d H:i:s', $end ) );
			}
			$this->warn( 'Unknown usage meter.', array( 'meter' => $meter ) );
		} catch ( \Throwable $e ) {
			$this->warn( 'Usage could not be counted.', array( 'error' => get_class( $e ) ) );
		}
		return Usage::make( $meter, 0, -1, '', '' );
	}

	/**
	 * Asks for units (LIC-063). Never throws; never negative.
	 *
	 * @param string $meter     suggestions|runs.
	 * @param int    $requested Units wanted.
	 * @param array  $context   new_posts (int), run_started_gmt (string: the asking run, excluded from the interval rule).
	 * @return ThrottleDecision
	 */
	public function reserve( string $meter, int $requested, array $context = array() ): ThrottleDecision {
		$requested = max( 0, $requested );
		$rid       = Hasher::uuid4();
		$np        = 0;
		try {
			if ( 'suggestions' === $meter ) {
				list( $d, $np ) = $this->reserve_suggestions( $requested, $context, $rid );
			} elseif ( 'runs' === $meter ) {
				$d = $this->reserve_runs( $requested, $context, $rid );
			} else {
				$this->warn( 'Unknown throttle meter; not limited.', array( 'meter' => $meter ) );
				$d = ThrottleDecision::make( $requested, $requested, 'none', null, '', $meter, $rid );
			}
		} catch ( \Throwable $e ) {
			$this->warn( 'Throttle decision failed; nothing granted.', array( 'error' => get_class( $e ) ) );
			$d = ThrottleDecision::make( $requested, 0, 'none', null, '', $meter, $rid );
		}
		$this->reservations[ $rid ] = array(
			'meter'       => $meter,
			'granted'     => $d->granted(),
			'new_posts'   => $np,
			'consumed'    => 0,
			'consumed_np' => 0,
		);
		return $d;
	}

	/**
	 * Records consumption of reserved units; idempotent by suggestion id. Writes nothing (usage is
	 * counted from rows, A-11-9).
	 *
	 * @param string $meter         suggestions|new_posts.
	 * @param int    $units         Units.
	 * @param int    $suggestion_id Suggestion id.
	 * @return void
	 */
	public function consume( string $meter, int $units, int $suggestion_id ): void {
		if ( $units <= 0 || ! empty( $this->consumed[ $meter ][ $suggestion_id ] ) ) {
			return;
		}
		$this->consumed[ $meter ][ $suggestion_id ] = true;
		$field                                      = 'new_posts' === $meter ? 'consumed_np' : 'consumed';
		$cap                                        = 'new_posts' === $meter ? 'new_posts' : 'granted';
		foreach ( $this->reservations as $id => $r ) {
			if ( 'suggestions' !== $r['meter'] || $units <= 0 ) {
				continue;
			}
			$take                                 = min( $units, max( 0, $r[ $cap ] - $r[ $field ] ) );
			$this->reservations[ $id ][ $field ] += $take;
			$units                               -= $take;
		}
	}

	/**
	 * Frees a reservation's unused units.
	 *
	 * @param ThrottleDecision $d Decision.
	 * @return void
	 */
	public function release( ThrottleDecision $d ): void {
		unset( $this->reservations[ $d->reservation_id() ] );
	}

	/**
	 * Refreshes sources that can refresh, recomputes, fires `bbai_plan_changed` on change. Never throws.
	 *
	 * @return void
	 */
	public function refresh(): void {
		try {
			$old = $this->plan_key();
			foreach ( $this->sources as $s ) {
				if ( is_callable( array( $s, 'refresh' ) ) ) {
					call_user_func( array( $s, 'refresh' ) );
				}
			}
			$this->reset_cache();
			$new = $this->plan_key();
			if ( $old !== $new ) {
				do_action( 'bbai_plan_changed', $old, $new );
			}
		} catch ( \Throwable $e ) {
			$this->reset_cache();
			$this->warn( 'Plan refresh failed.', array( 'error' => get_class( $e ) ) );
		}
	}

	/**
	 * Diagnostics / UI view (no licence id, key or hash).
	 *
	 * @return array
	 */
	public function snapshot(): array {
		$now   = $this->now();
		$p     = $this->config->plan( $this->plan_key() );
		$usage = array();
		foreach ( self::METERS as $m ) {
			$usage[ $m ] = $this->usage( $m )->to_array();
		}
		return array(
			'plan'           => $this->plan_key(),
			'label'          => $this->plan_label(),
			'source'         => $this->source(),
			'is_trial'       => $this->is_trial(),
			'trial_ends_gmt' => $this->trial_ends_gmt(),
			'refresh_due'    => ! $this->store->is_fresh( $now ),
			'in_grace'       => $this->store->in_grace( $now ),
			'resolved_gmt'   => $this->store->get()['resolved_gmt'],
			'limits'         => null === $p ? array() : $p['limits'],
			'usage'          => $usage,
		);
	}

	/**
	 * Clears the in-request cache.
	 *
	 * @internal tests and refresh().
	 * @return void
	 */
	public function reset_cache(): void {
		$this->resolved = null;
	}

	/**
	 * Resolution (cached): forced, else highest valid source rank, else free; never summed.
	 *
	 * @return array{plan:string,type:string,detail:string,is_trial:bool,trial_ends_gmt:?string}
	 */
	private function resolved(): array {
		if ( null !== $this->resolved ) {
			return $this->resolved;
		}
		$best    = array(
			'plan'           => 'free',
			'type'           => 'default',
			'detail'         => '',
			'is_trial'       => false,
			'trial_ends_gmt' => null,
		);
		$results = array();
		$forced  = $this->forced();
		if ( null !== $forced ) {
			$best['plan']   = $forced;
			$best['type']   = 'forced';
			$best['detail'] = 'BBAI_FORCE_PLAN';
			$results[]      = array(
				'source' => 'forced',
				'plan'   => $forced,
				'valid'  => true,
				'detail' => '',
			);
		} else {
			foreach ( $this->sources as $s ) {
				try {
					$r = $s->resolve();
				} catch ( \Throwable $e ) {
					$this->warn( 'Entitlement source failed.', array( 'source' => $s->id() ) );
					continue;
				}
				$results[] = $r;
				$rank      = $this->config->rank( (string) ( $r['plan'] ?? '' ) );
				$best_rank = $this->config->rank( $best['plan'] );
				if ( true !== ( $r['valid'] ?? false ) || $rank < 0 ) {
					continue;
				}
				if ( $rank > $best_rank || ( $rank === $best_rank && 'default' === $best['type'] ) ) {
					$best = array(
						'plan'           => (string) $r['plan'],
						'type'           => $s->id(),
						'detail'         => (string) ( $r['detail'] ?? '' ),
						'is_trial'       => ! empty( $r['is_trial'] ),
						'trial_ends_gmt' => isset( $r['trial_ends_gmt'] ) && is_string( $r['trial_ends_gmt'] ) ? $r['trial_ends_gmt'] : null,
					);
				}
			}
		}
		$filtered = apply_filters( 'bbai_effective_plan', $best['plan'], $results );
		if ( is_string( $filtered ) && $filtered !== $best['plan'] && $this->config->rank( $filtered ) >= 0 ) {
			$best['plan']           = $filtered;
			$best['detail']         = 'filtered';
			$best['is_trial']       = false;
			$best['trial_ends_gmt'] = null;
		}
		$this->resolved = $best;
		return $best;
	}

	/**
	 * Suggestions grant (LIC-063): min of per-run, month and week-pace room; new posts trimmed first.
	 *
	 * @param int    $requested Units.
	 * @param array  $context   Context.
	 * @param string $rid       Reservation id.
	 * @return array{0:ThrottleDecision,1:int} Decision and new posts granted.
	 */
	private function reserve_suggestions( int $requested, array $context, string $rid ): array {
		$now   = $this->now();
		$until = $this->interval_until( $now, $context );
		if ( null !== $until ) {
			return array( ThrottleDecision::make( $requested, 0, 'interval', gmdate( 'Y-m-d H:i:s', $until ), $requested > 0 ? 'AI-LIC-001' : '', 'suggestions', $rid ), 0 );
		}
		$np_req                 = min( $requested, max( 0, (int) ( $context['new_posts'] ?? 0 ) ) );
		$edit_req               = $requested - $np_req;
		list( $mfrom, $mto )    = Windows::month( $now );
		list( $wfrom, $wto )    = Windows::week( $now );
		list( $open, $open_np ) = $this->outstanding();

		$caps    = array();
		$monthly = (int) $this->limit( 'suggestions_per_month' );
		if ( $monthly >= 0 ) {
			$caps['monthly'] = max( 0, $monthly - $this->usage->suggestions_between( $mfrom, self::FAR_FUTURE ) - $open );
		}
		$weekly = (int) $this->limit( 'suggestions_per_week_pace' );
		if ( $weekly >= 0 ) {
			$caps['weekly_pace'] = max( 0, $weekly - $this->usage->suggestions_between( $wfrom, self::FAR_FUTURE ) - $open );
		}
		$per_run = (int) $this->limit( 'suggestions_per_run' );
		if ( $per_run >= 0 ) {
			$caps['per_run'] = $per_run;
		}
		// Ties keep the longer window: its boundary is the one that clears the limit.
		$room   = $requested;
		$factor = 'none';
		foreach ( array( 'monthly', 'weekly_pace', 'per_run' ) as $k ) {
			if ( isset( $caps[ $k ] ) && $caps[ $k ] < $room ) {
				$room   = $caps[ $k ];
				$factor = $k;
			}
		}

		$np_room   = $np_req;
		$np_factor = 'none';
		if ( $np_req > 0 ) {
			$np_month = (int) $this->limit( 'new_posts_per_month' );
			if ( $np_month >= 0 ) {
				$left = max( 0, $np_month - $this->usage->new_posts_between( $mfrom, self::FAR_FUTURE ) - $open_np );
				if ( $left < $np_room ) {
					$np_room   = $left;
					$np_factor = 'new_posts_month';
				}
			}
			$np_run = (int) $this->limit( 'new_posts_per_run' );
			if ( $np_run >= 0 && $np_run < $np_room ) {
				$np_room   = $np_run;
				$np_factor = 'new_posts_run';
			}
		}

		$edits   = min( $edit_req, $room );
		$news    = min( $np_room, $room - $edits );
		$granted = $edits + $news;
		if ( $granted < $requested && 'none' === $factor ) {
			$factor = $np_factor;
		}
		$deferred = null;
		if ( 'monthly' === $factor || 'new_posts_month' === $factor ) {
			$deferred = $mto;
		} elseif ( 'weekly_pace' === $factor ) {
			$deferred = $wto;
		}
		$reason = '';
		if ( $granted < $requested ) {
			$reason = null === $deferred ? 'AI-RUN-012' : 'AI-LIC-001';
		}
		$trimmed = $np_req > 0 ? array( 'new_posts' => $np_req - $news ) : array();
		return array( ThrottleDecision::make( $requested, $granted, $granted < $requested ? $factor : 'none', $granted < $requested ? $deferred : null, $reason, 'suggestions', $rid, $trimmed ), $news );
	}

	/**
	 * Runs grant: the interval rule only.
	 *
	 * @param int    $requested Units.
	 * @param array  $context   Context.
	 * @param string $rid       Reservation id.
	 * @return ThrottleDecision
	 */
	private function reserve_runs( int $requested, array $context, string $rid ): ThrottleDecision {
		$until = $this->interval_until( $this->now(), $context );
		if ( null !== $until && $requested > 0 ) {
			return ThrottleDecision::make( $requested, 0, 'interval', gmdate( 'Y-m-d H:i:s', $until ), 'AI-LIC-001', 'runs', $rid );
		}
		return ThrottleDecision::make( $requested, $requested, 'none', null, '', 'runs', $rid );
	}

	/**
	 * When the interval rule clears, or null when not blocked. A last run dated in the future (clock
	 * moved back) still blocks.
	 *
	 * @param int   $now     Unix time.
	 * @param array $context Context (run_started_gmt excludes the asking run).
	 * @return int|null
	 */
	private function interval_until( int $now, array $context ): ?int {
		$hours = (int) $this->limit( 'runs_min_interval_hours' );
		if ( $hours <= 0 ) {
			return null;
		}
		$before = isset( $context['run_started_gmt'] ) && is_string( $context['run_started_gmt'] ) ? $context['run_started_gmt'] : null;
		$last   = SnapshotStore::ts( $this->usage->last_generating_run_started_gmt( $before ) );
		if ( null === $last ) {
			return null;
		}
		$until = $last + $hours * 3600;
		return $now < $until ? $until : null;
	}

	/**
	 * Units reserved in this request and not yet consumed.
	 *
	 * @return array{0:int,1:int} Suggestions, new posts.
	 */
	private function outstanding(): array {
		$s = 0;
		$n = 0;
		foreach ( $this->reservations as $r ) {
			if ( 'suggestions' === $r['meter'] ) {
				$s += max( 0, $r['granted'] - $r['consumed'] );
				$n += max( 0, $r['new_posts'] - $r['consumed_np'] );
			}
		}
		return array( $s, $n );
	}

	/**
	 * Forced plan when BBAI_FORCE_PLAN is set and allowed (LIC-053); otherwise null.
	 *
	 * @return string|null
	 */
	private function forced(): ?string {
		list( $value, $allowed ) = null === $this->force ? self::force_from_environment() : call_user_func( $this->force );
		if ( null === $value || '' === $value ) {
			return null;
		}
		if ( ! $allowed ) {
			if ( ! $this->force_warned ) {
				$this->force_warned = true;
				$this->warn( 'BBAI_FORCE_PLAN ignored outside local, development or tests.', array() );
			}
			return null;
		}
		$value = (string) $value;
		if ( $this->config->rank( $value ) < 0 ) {
			if ( ! $this->force_warned ) {
				$this->force_warned = true;
				$this->warn( 'BBAI_FORCE_PLAN names an unknown plan; ignored.', array() );
			}
			return null;
		}
		return $value;
	}

	/**
	 * Reads BBAI_FORCE_PLAN and whether it may apply.
	 *
	 * @return array{0:?string,1:bool}
	 */
	private static function force_from_environment(): array {
		if ( ! defined( 'BBAI_FORCE_PLAN' ) ) {
			return array( null, false );
		}
		$env = function_exists( 'wp_get_environment_type' ) ? wp_get_environment_type() : 'production';
		return array( (string) constant( 'BBAI_FORCE_PLAN' ), in_array( $env, array( 'local', 'development' ), true ) || defined( 'BBAI_TESTING' ) );
	}

	/**
	 * Whether a feature value means "on".
	 *
	 * @param mixed $v Value.
	 * @return bool
	 */
	private static function on( $v ): bool {
		return ! ( false === $v || null === $v || 0 === $v || '' === $v || 'none' === $v );
	}

	/**
	 * Unix time.
	 *
	 * @return int
	 */
	private function now(): int {
		return null === $this->now ? Clock::now() : (int) call_user_func( $this->now );
	}

	/**
	 * Logs a warning.
	 *
	 * @param string $message Message.
	 * @param array  $context Context.
	 * @return void
	 */
	private function warn( string $message, array $context ): void {
		if ( null !== $this->logger ) {
			$this->logger->warning( $message, $context + array( 'channel' => 'runner' ) );
		}
	}
}
