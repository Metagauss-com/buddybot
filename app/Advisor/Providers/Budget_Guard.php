<?php
/**
 * Budget guard (SRS 05 AIP-110..115; 08 JOB-153; D-047).
 *
 * @package BuddyBot\Advisor
 */

namespace BuddyBot\Advisor\Providers;

use BuddyBot\Advisor\Storage\Options;
use BuddyBot\Advisor\Storage\Repository\LedgerRepository;
use BuddyBot\Advisor\Support\Clock;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Reads the ledger (fresh, DAT-043) and decides ALLOW / DOWNGRADE / STOP. Money in integers only.
 * Writes nothing except the warn-dedupe option (A-06-15). A cap of 0 blocks every paid call (A-06-11).
 */
final class Budget_Guard {

	public const DEFAULTS = array(
		'currency'              => 'USD',
		'run_cap_micros'        => 5000000,
		'day_cap_micros'        => 10000000,
		'month_cap_micros'      => 30000000,
		'run_cap_tokens'        => 3000000,
		'warn_pct'              => 80,
		'downgrade_pct'         => 90,
		'unknown_price_mode'    => 'tokens',
		'auto_resume_scheduled' => true,
		'auto_resume_manual'    => false,
	);

	public const CAPS            = array( 'run', 'day', 'month' );
	public const SCHEDULED_TYPES = array( 'daily', 'schedule', 'publish', 'retry' );

	/**
	 * Ledger.
	 *
	 * @var LedgerRepository
	 */
	private LedgerRepository $ledger;

	/**
	 * Catalogue.
	 *
	 * @var Catalogue
	 */
	private Catalogue $catalogue;

	/**
	 * Clock.
	 *
	 * @var callable
	 */
	private $now;

	/**
	 * Constructor.
	 *
	 * @param LedgerRepository $ledger    Ledger.
	 * @param Catalogue        $catalogue Catalogue.
	 * @param callable|null    $now       Unix time; default Clock::now().
	 */
	public function __construct( LedgerRepository $ledger, Catalogue $catalogue, ?callable $now = null ) {
		$this->ledger    = $ledger;
		$this->catalogue = $catalogue;
		$this->now       = null === $now ? array( Clock::class, 'now' ) : $now;
	}

	/**
	 * Option dpwap_ai_budget merged over DEFAULTS and clamped.
	 *
	 * @return array
	 */
	public static function settings(): array {
		$raw = get_option( Options::BUDGET, array() );
		$s   = array_merge( self::DEFAULTS, is_array( $raw ) ? array_intersect_key( $raw, self::DEFAULTS ) : array() );
		foreach ( array( 'run_cap_micros', 'day_cap_micros', 'month_cap_micros', 'run_cap_tokens' ) as $k ) {
			$s[ $k ] = max( 0, (int) $s[ $k ] );
		}
		$s['warn_pct']              = max( 1, min( 100, (int) $s['warn_pct'] ) );
		$s['downgrade_pct']         = max( $s['warn_pct'], min( 100, (int) $s['downgrade_pct'] ) );
		$s['unknown_price_mode']    = 'block' === $s['unknown_price_mode'] ? 'block' : 'tokens';
		$s['currency']              = is_string( $s['currency'] ) ? $s['currency'] : 'USD';
		$s['auto_resume_scheduled'] = (bool) $s['auto_resume_scheduled'];
		$s['auto_resume_manual']    = (bool) $s['auto_resume_manual'];
		return $s;
	}

	/**
	 * Spent per cap (fresh reads: sum_for_run + sum_cost( ..., true )).
	 *
	 * @param int    $run_id Run id (0 = no run).
	 * @param string $unit   Unit.
	 * @return array run|day|month => int.
	 */
	public function spent( int $run_id, string $unit ): array {
		$p = $this->periods();
		return array(
			'run'   => $run_id > 0 ? $this->ledger->sum_for_run( $run_id, $unit ) : 0,
			'day'   => $this->ledger->sum_cost( $unit, $p['day'][0], $p['day'][1], true ),
			'month' => $this->ledger->sum_cost( $unit, $p['month'][0], $p['month'][1], true ),
		);
	}

	/**
	 * Day and month ranges in the site timezone (AIP-110).
	 *
	 * @param int|null $now Unix time.
	 * @return array
	 */
	public function periods( ?int $now = null ): array {
		return Site_Time::periods( null === $now ? $this->now() : $now );
	}

	/**
	 * Decision table (AIP-111).
	 *
	 * @param Request       $r         Request.
	 * @param Cost_Estimate $est       Estimate for the resolved model.
	 * @param array         $run_state downgraded (bool), trigger_type, profile, provider, model (Model_Info).
	 * @return Budget_Decision
	 */
	public function check( Request $r, Cost_Estimate $est, array $run_state = array() ): Budget_Decision {
		$s     = self::settings();
		$model = ( $run_state['model'] ?? null ) instanceof Model_Info ? $run_state['model'] : $this->find_model( $est->model, (string) ( $run_state['provider'] ?? '' ) );
		if ( null !== $model && $this->catalogue->is_deprecated( $model, $this->now() ) ) {
			return Budget_Decision::make( Budget_Decision::STOP, 'model_deprecated' );
		}
		if ( ! $est->price_known ) {
			if ( 'block' === $s['unknown_price_mode'] ) {
				return Budget_Decision::make( Budget_Decision::STOP, 'price_unknown' );
			}
			return $this->check_tokens( $r, $est, $s );
		}

		$provider   = null === $model ? (string) ( $run_state['provider'] ?? '' ) : $model->provider;
		$downgraded = ! empty( $run_state['downgraded'] );
		$spent      = $this->spent( $r->run_id, $est->unit );
		$caps       = array(
			'run'   => $s['run_cap_micros'],
			'day'   => $s['day_cap_micros'],
			'month' => $s['month_cap_micros'],
		);
		$remaining  = array();
		foreach ( $caps as $cap => $limit ) {
			$remaining[ $cap ] = $limit - $spent[ $cap ];
		}
		$d            = Budget_Decision::make( Budget_Decision::ALLOW );
		$d->remaining = array_map(
			static function ( $v ) {
				return max( 0, $v );
			},
			$remaining
		);
		$max          = $est->max_micros;
		$cheaper      = null === $model ? null : $this->catalogue->cheaper_in_tier( $provider, $r->tier, $model->id );
		$tightest     = min( $remaining );
		$over_pct     = false;
		foreach ( $caps as $cap => $limit ) {
			if ( $spent[ $cap ] * 100 >= $limit * $s['downgrade_pct'] ) {
				$over_pct = true;
			}
		}
		$above_mid = null !== $model && Tiers::hint_rank( $model->tier_hint ) > Tiers::hint_rank( 'mid' );

		if ( null !== $cheaper && ( $downgraded || ( $max > $tightest ) || ( $over_pct && $above_mid ) ) ) {
			// Rules 1 and 2 (sticky). A run already downgraded keeps the cheaper model without a second notice.
			$cheaper_max = $this->max_for( $cheaper, $est );
			if ( null !== $cheaper_max ) {
				$d->action = Budget_Decision::DOWNGRADE;
				$d->model  = $cheaper;
				$d->sticky = true;
				if ( ! $downgraded ) {
					$d->notices[] = array(
						'key'    => 'budget_downgraded',
						'cap'    => '',
						'period' => '',
						'pct'    => 0,
					);
				}
				$max = $cheaper_max;
			}
		}

		// Rule 3: the tightest failing cap, tie order run > day > month.
		$fail = '';
		foreach ( self::CAPS as $cap ) {
			if ( $max > $remaining[ $cap ] && ( '' === $fail || $remaining[ $cap ] < $remaining[ $fail ] ) ) {
				$fail = $cap;
			}
		}
		if ( '' !== $fail ) {
			$stop            = Budget_Decision::make( Budget_Decision::STOP, 'budget_' . $fail );
			$stop->remaining = $d->remaining;
			$stop->notices   = array(
				array(
					'key'    => 'budget_stop_' . $fail,
					'cap'    => $fail,
					'period' => $this->period_key( $fail, $r->run_id ),
					'pct'    => 100,
				),
			);
			return $stop;
		}

		// Rule 4: one warn intent per cap per period.
		foreach ( $caps as $cap => $limit ) {
			if ( $limit > 0 && $spent[ $cap ] * 100 >= $limit * $s['warn_pct'] ) {
				$intent = $this->warn_intent( $cap, $this->period_key( $cap, $r->run_id ), (int) intdiv( $spent[ $cap ] * 100, $limit ) );
				if ( null !== $intent ) {
					$d->notices[] = $intent;
				}
			}
		}
		return $d;
	}

	/**
	 * Post-reserve confirmation (AIP-112): the run/day/month sums of rows up to and including the
	 * reservation must stay within the caps; otherwise the caller voids it. Returns the failing cap
	 * (budget_run|budget_day|budget_month) or ''. USD mode only.
	 *
	 * @param int    $reservation_id Own ledger id.
	 * @param int    $run_id         Run id.
	 * @param string $unit           Unit.
	 * @return string
	 */
	public function confirm( int $reservation_id, int $run_id, string $unit ): string {
		$s    = self::settings();
		$sums = $this->ledger->sums_upto( $reservation_id, $run_id, $unit, $this->periods() );
		$caps = array(
			'run'   => $s['run_cap_micros'],
			'day'   => $s['day_cap_micros'],
			'month' => $s['month_cap_micros'],
		);
		foreach ( self::CAPS as $cap ) {
			if ( $sums[ $cap ] > $caps[ $cap ] ) {
				return 'budget_' . $cap;
			}
		}
		return '';
	}

	/**
	 * Whether a paused run may auto-resume (AIP-111 rule 5; the runner, WP-12, acts on it).
	 *
	 * @param string   $pause_reason budget_run|budget_day|budget_month|...
	 * @param string   $trigger_type Run trigger type.
	 * @param int|null $now          Unix time.
	 * @param int|null $paused_at    When the run was paused (null = the period is assumed to have changed).
	 * @return bool
	 */
	public static function can_resume( string $pause_reason, string $trigger_type, ?int $now = null, ?int $paused_at = null ): bool {
		if ( ! in_array( $pause_reason, array( 'budget_day', 'budget_month' ), true ) ) {
			return false;
		}
		$s       = self::settings();
		$applies = in_array( $trigger_type, self::SCHEDULED_TYPES, true ) ? $s['auto_resume_scheduled'] : $s['auto_resume_manual'];
		if ( ! $applies ) {
			return false;
		}
		if ( null === $paused_at ) {
			return true;
		}
		$now = null === $now ? Clock::now() : $now;
		$fmt = 'budget_day' === $pause_reason ? 'Y-m-d' : 'Y-m';
		return Site_Time::format( $fmt, $now ) !== Site_Time::format( $fmt, $paused_at );
	}

	/**
	 * Tokens mode (AIP-114): USD caps not applicable, run_cap_tokens enforced.
	 *
	 * @param Request       $r   Request.
	 * @param Cost_Estimate $est Estimate.
	 * @param array         $s   Settings.
	 * @return Budget_Decision
	 */
	private function check_tokens( Request $r, Cost_Estimate $est, array $s ): Budget_Decision {
		$spent        = $r->run_id > 0 ? $this->ledger->sum_tokens_for_run( $r->run_id ) : 0;
		$remaining    = $s['run_cap_tokens'] - $spent;
		$max          = intdiv( ( $est->tokens_in + $est->tokens_out ) * 3 + 1, 2 );
		$d            = Budget_Decision::make( Budget_Decision::ALLOW );
		$d->mode      = 'tokens';
		$d->remaining = array( 'run' => max( 0, $remaining ) );
		if ( $max > $remaining ) {
			$d->action  = Budget_Decision::STOP;
			$d->reason  = 'budget_run';
			$d->notices = array(
				array(
					'key'    => 'budget_stop_run',
					'cap'    => 'run',
					'period' => $this->period_key( 'run', $r->run_id ),
					'pct'    => 100,
				),
			);
			return $d;
		}
		if ( $s['run_cap_tokens'] > 0 && $spent * 100 >= $s['run_cap_tokens'] * $s['warn_pct'] ) {
			$intent = $this->warn_intent( 'run', $this->period_key( 'run', $r->run_id ), (int) intdiv( $spent * 100, $s['run_cap_tokens'] ) );
			if ( null !== $intent ) {
				$d->notices[] = $intent;
			}
		}
		return $d;
	}

	/**
	 * Max estimate (1.5 x expected, rounded up) for another model with the same token counts.
	 *
	 * @param Model_Info    $m   Model.
	 * @param Cost_Estimate $est Estimate.
	 * @return int|null
	 */
	private function max_for( Model_Info $m, Cost_Estimate $est ): ?int {
		$expected = Cost_Calculator::estimate( $m, $est->tokens_in, $est->tokens_out );
		return null === $expected ? null : intdiv( $expected * 3 + 1, 2 );
	}

	/**
	 * Period key of a cap: run-<id>, Y-m-d or Y-m (site timezone).
	 *
	 * @param string $cap    Cap.
	 * @param int    $run_id Run id.
	 * @return string
	 */
	private function period_key( string $cap, int $run_id ): string {
		if ( 'run' === $cap ) {
			return 'run-' . $run_id;
		}
		return Site_Time::format( 'day' === $cap ? 'Y-m-d' : 'Y-m', $this->now() );
	}

	/**
	 * Warn intent once per cap per period (dedupe option, pruned to current periods on write).
	 *
	 * @param string $cap    Cap.
	 * @param string $period Period key.
	 * @param int    $pct    Percent spent.
	 * @return array|null
	 */
	private function warn_intent( string $cap, string $period, int $pct ): ?array {
		$key  = $cap . '_' . $period;
		$seen = get_option( Options::BUDGET_WARNED, array() );
		$seen = is_array( $seen ) ? $seen : array();
		if ( isset( $seen[ $key ] ) ) {
			return null;
		}
		$day   = Site_Time::format( 'Y-m-d', $this->now() );
		$month = Site_Time::format( 'Y-m', $this->now() );
		$keep  = array();
		foreach ( array_keys( $seen ) as $k ) {
			if ( 0 === strpos( (string) $k, 'run_' ) || 'day_' . $day === $k || 'month_' . $month === $k ) {
				$keep[ $k ] = true;
			}
		}
		$keep[ $key ] = true;
		update_option( Options::BUDGET_WARNED, array_slice( $keep, -50, null, true ), false );
		return array(
			'key'    => 'budget_warn_' . $key,
			'cap'    => $cap,
			'period' => $period,
			'pct'    => $pct,
		);
	}

	/**
	 * Model by id (provider-scoped when given).
	 *
	 * @param string $id       Model id.
	 * @param string $provider Provider or ''.
	 * @return Model_Info|null
	 */
	private function find_model( string $id, string $provider ): ?Model_Info {
		if ( '' === $id ) {
			return null;
		}
		foreach ( $this->catalogue->models( $provider ) as $m ) {
			if ( $m->id === $id ) {
				return $m;
			}
		}
		return null;
	}

	/**
	 * Current unix time.
	 *
	 * @return int
	 */
	private function now(): int {
		return (int) call_user_func( $this->now );
	}
}
