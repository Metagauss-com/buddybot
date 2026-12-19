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

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Decides the plan and which features it allows. Reads the snapshot and the plan config only: never a
 * remote call, so it is safe in cron, REST and front end (LIC-051). No plan carries a numeric usage cap
 * (owner decision F-01): nothing here counts, meters or defers generation.
 */
final class Entitlements implements Entitlement {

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
	 * @param Capability_Registry $caps    Capability registry (booted here).
	 * @param Source[]            $sources Sources in evaluation order.
	 * @param Logger|null         $logger  Logger.
	 * @param callable|null       $now     Returns unix time.
	 * @param callable|null       $force   Returns array( ?string value, bool allowed ) for BBAI_FORCE_PLAN.
	 */
	public function __construct( SnapshotStore $store, LimitConfig $config, Capability_Registry $caps, array $sources, ?Logger $logger = null, ?callable $now = null, ?callable $force = null ) {
		$this->store  = $store;
		$this->config = $config;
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
		$now = $this->now();
		return array(
			'plan'           => $this->plan_key(),
			'label'          => $this->plan_label(),
			'source'         => $this->source(),
			'is_trial'       => $this->is_trial(),
			'trial_ends_gmt' => $this->trial_ends_gmt(),
			'refresh_due'    => ! $this->store->is_fresh( $now ),
			'in_grace'       => $this->store->in_grace( $now ),
			'resolved_gmt'   => $this->store->get()['resolved_gmt'],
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
