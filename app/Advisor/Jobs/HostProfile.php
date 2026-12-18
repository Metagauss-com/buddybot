<?php
/**
 * Host limits and budgets (SRS 08 JOB-110, JOB-120, JOB-124).
 *
 * @package BuddyBot\Advisor
 */

namespace BuddyBot\Advisor\Jobs;

use BuddyBot\Advisor\Storage\Options;
use BuddyBot\Advisor\Storage\Repository\JobRepository;
use BuddyBot\Advisor\Support\Clock;
use BuddyBot\Advisor\Support\Settings;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Option dpwap_ai_host_profile (autoload no) = { max_execution_time, set_time_limit_ok, memory_limit,
 * cron_mode, web_budget_s, cron_budget_s, observed_ceiling_s, measured_gmt, profile }. Measuring
 * reads ini values and stored job durations only (no external call).
 */
final class HostProfile {

	public const WEB_BUDGET  = 20;
	public const CRON_MAX    = 100;
	public const TIME_BUDGET = 20;
	public const GENTLE      = 10;
	public const FLOOR       = 5;

	/**
	 * Jobs repository (for measure()).
	 *
	 * @var JobRepository|null
	 */
	private ?JobRepository $jobs;

	/**
	 * Clock.
	 *
	 * @var callable
	 */
	private $now;

	/**
	 * The ini reader: fn( string $key ): string.
	 *
	 * @var callable
	 */
	private $ini;

	/**
	 * Constructor.
	 *
	 * @param JobRepository|null $jobs Jobs.
	 * @param callable|null      $now  Unix time.
	 * @param callable|null      $ini  ini_get replacement (tests).
	 */
	public function __construct( ?JobRepository $jobs = null, ?callable $now = null, ?callable $ini = null ) {
		$this->jobs = $jobs;
		$this->now  = null === $now ? array( Clock::class, 'now' ) : $now;
		$this->ini  = null === $ini ? 'ini_get' : $ini;
	}

	/**
	 * Profile with defaults, after the dpwap_ai_host_profile filter.
	 *
	 * @return array
	 */
	public function get(): array {
		$stored = get_option( Options::HOST_PROFILE, array() );
		$stored = is_array( $stored ) ? $stored : array();
		$met    = $this->max_execution_time();
		$p      = $stored + array(
			'max_execution_time' => $met,
			'set_time_limit_ok'  => null,
			'memory_limit'       => (string) call_user_func( $this->ini, 'memory_limit' ),
			'cron_mode'          => 'unknown',
			'web_budget_s'       => self::WEB_BUDGET,
			'cron_budget_s'      => $met > 0 ? (int) min( self::CRON_MAX, floor( 0.8 * $met ) ) : self::CRON_MAX,
			'observed_ceiling_s' => 0,
			'measured_gmt'       => '',
			'profile'            => 'normal',
		);
		$f      = apply_filters( 'dpwap_ai_host_profile', $p );
		return is_array( $f ) ? $f + $p : $p;
	}

	/**
	 * Measures and stores the profile (weekly and at onboarding).
	 *
	 * @return array
	 */
	public function measure(): array {
		$met     = $this->max_execution_time();
		$stored  = get_option( Options::HOST_PROFILE, array() );
		$stored  = is_array( $stored ) ? $stored : array();
		$longest = null === $this->jobs ? 0 : $this->jobs->longest_success_seconds();
		$p       = array(
			'max_execution_time' => $met,
			'set_time_limit_ok'  => function_exists( 'set_time_limit' ) && false === strpos( (string) call_user_func( $this->ini, 'disable_functions' ), 'set_time_limit' ),
			'memory_limit'       => (string) call_user_func( $this->ini, 'memory_limit' ),
			'cron_mode'          => defined( 'DISABLE_WP_CRON' ) && constant( 'DISABLE_WP_CRON' ) ? 'real_cron' : 'wp_cron',
			'web_budget_s'       => self::WEB_BUDGET,
			'cron_budget_s'      => $met > 0 ? (int) min( self::CRON_MAX, floor( 0.8 * $met ) ) : self::CRON_MAX,
			'observed_ceiling_s' => (float) ( $stored['observed_ceiling_s'] ?? 0 ),
			'longest_call_s'     => $longest,
			'measured_gmt'       => gmdate( 'Y-m-d H:i:s', (int) call_user_func( $this->now ) ),
			'profile'            => (string) ( $stored['profile'] ?? 'normal' ),
		);
		update_option( Options::HOST_PROFILE, $p, false );
		return $p;
	}

	/**
	 * Admin step budget, capped by the observed ceiling.
	 *
	 * @return int
	 */
	public function web_budget_s(): int {
		$p = $this->get();
		return $this->cap( (int) $p['web_budget_s'], (float) $p['observed_ceiling_s'] );
	}

	/**
	 * Cron/CLI budget, capped by the observed ceiling.
	 *
	 * @return int
	 */
	public function cron_budget_s(): int {
		$p = $this->get();
		return $this->cap( (int) $p['cron_budget_s'], (float) $p['observed_ceiling_s'] );
	}

	/**
	 * Call budget for a trigger context.
	 *
	 * @param string $context admin_step|piggyback (web) or cron|cli.
	 * @return int
	 */
	public function call_budget_s( string $context ): int {
		return in_array( $context, array( 'admin_step', 'piggyback' ), true ) ? $this->web_budget_s() : $this->cron_budget_s();
	}

	/**
	 * Slice time budget (JOB-110): min( setting, 0.6 x max_execution_time, filter ), floor 5.
	 *
	 * @return float
	 */
	public function time_budget(): float {
		$p    = $this->get();
		$base = 'gentle' === $p['profile'] ? self::GENTLE : self::TIME_BUDGET;
		$set  = Settings::get( 'time_budget', null );
		$b    = is_numeric( $set ) && (int) $set > 0 ? min( (int) $set, 300 ) : $base;
		$met  = (int) $p['max_execution_time'];
		if ( $met > 0 ) {
			$b = min( $b, 0.6 * $met );
		}
		$f = apply_filters( 'dpwap_ai_time_budget', $b );
		$b = is_numeric( $f ) ? (float) $f : (float) $b;
		return max( (float) self::FLOOR, $b );
	}

	/**
	 * Records a host kill: the observed ceiling becomes 0.8 x elapsed (never raised).
	 *
	 * @param float $elapsed Seconds until the host stopped the request.
	 * @return void
	 */
	public function record_ceiling( float $elapsed ): void {
		$stored = get_option( Options::HOST_PROFILE, array() );
		$stored = is_array( $stored ) ? $stored : array();
		$new    = round( max( 1.0, 0.8 * $elapsed ), 1 );
		$old    = (float) ( $stored['observed_ceiling_s'] ?? 0 );
		if ( $old <= 0 || $new < $old ) {
			$stored['observed_ceiling_s'] = $new;
			update_option( Options::HOST_PROFILE, $stored, false );
		}
	}

	/**
	 * Applies the ceiling.
	 *
	 * @param int   $budget  Budget.
	 * @param float $ceiling Ceiling (0 = unknown).
	 * @return int
	 */
	private function cap( int $budget, float $ceiling ): int {
		return $ceiling > 0 ? max( 1, (int) min( $budget, floor( $ceiling ) ) ) : max( 1, $budget );
	}

	/**
	 * The ini max_execution_time.
	 *
	 * @return int
	 */
	private function max_execution_time(): int {
		return max( 0, (int) call_user_func( $this->ini, 'max_execution_time' ) );
	}
}
