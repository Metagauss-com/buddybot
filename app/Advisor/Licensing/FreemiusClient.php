<?php
/**
 * LicenseClient over the Freemius SDK (SRS 11 LIC-032, LIC-039; WP-20a).
 *
 * @package BuddyBot\Advisor
 */

namespace BuddyBot\Advisor\Licensing;

use BuddyBot\Advisor\Contracts\Logger;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * The only class besides the accessor (Freemius.php) and Refresh.php that calls the accessor. Each answer is
 * guarded: no SDK -> safe default; any Throwable -> safe default, `failed()` true and one
 * AI-LIC-002 warning per request (FreemiusSource then keeps the last snapshot). Plans are matched by
 * slug in FreemiusSource; plan_id() is only reported (D-088).
 */
final class FreemiusClient implements LicenseClient {

	/**
	 * Whether AI-LIC-002 was logged in this request.
	 *
	 * @var bool
	 */
	private static bool $warned = false;

	/**
	 * Logger.
	 *
	 * @var Logger|null
	 */
	private ?Logger $logger;

	/**
	 * Returns the SDK instance (seam; default bbai_fs).
	 *
	 * @var callable|null
	 */
	private $sdk;

	/**
	 * Whether a call failed in this client's life.
	 *
	 * @var bool
	 */
	private bool $failed = false;

	/**
	 * Constructor.
	 *
	 * @param Logger|null   $logger Logger.
	 * @param callable|null $sdk    Returns the SDK object or null (tests).
	 */
	public function __construct( ?Logger $logger = null, ?callable $sdk = null ) {
		$this->logger = $logger;
		$this->sdk    = $sdk;
	}

	/**
	 * SDK loaded, initialised and given a real public key.
	 *
	 * @return bool
	 */
	public function is_available(): bool {
		return (bool) $this->call(
			static function () {
				return FreemiusSdk::has_public_key();
			},
			false,
			true
		);
	}

	/**
	 * Opted in or licence entered (anonymous / skipped = false).
	 *
	 * @return bool
	 */
	public function is_registered(): bool {
		return (bool) $this->call(
			static function ( $fs ) {
				return (bool) $fs->is_registered();
			},
			false
		);
	}

	/**
	 * LIC-039: the non-suffixed SDK method (trial or features-enabled licence).
	 *
	 * @return bool
	 */
	public function can_use_premium_code(): bool {
		return (bool) $this->call(
			static function ( $fs ) {
				return (bool) $fs->can_use_premium_code();
			},
			false
		);
	}

	/**
	 * Plan slug (`name`) of the trial plan while on a trial, else of the site plan; '' if none.
	 *
	 * @return string
	 */
	public function plan_name(): string {
		return (string) $this->call(
			function ( $fs ) {
				$plan = $this->plan( $fs );
				return is_object( $plan ) && isset( $plan->name ) ? (string) $plan->name : '';
			},
			''
		);
	}

	/**
	 * Plan id (reported only; never used for mapping, D-088).
	 *
	 * @return int
	 */
	public function plan_id(): int {
		return (int) $this->call(
			function ( $fs ) {
				$plan = $this->plan( $fs );
				return is_object( $plan ) && isset( $plan->id ) ? (int) $plan->id : 0;
			},
			0
		);
	}

	/**
	 * Whether on a trial.
	 *
	 * @return bool
	 */
	public function is_trial(): bool {
		return (bool) $this->call(
			static function ( $fs ) {
				return (bool) $fs->is_trial();
			},
			false
		);
	}

	/**
	 * Trial end (GMT, Y-m-d H:i:s) from the install entity, or null.
	 *
	 * @return string|null
	 */
	public function trial_ends_gmt(): ?string {
		$v = $this->call(
			static function ( $fs ) {
				$site = $fs->get_site();
				if ( ! is_object( $site ) || empty( $site->trial_ends ) ) {
					return null;
				}
				$ts = strtotime( (string) $site->trial_ends . ' UTC' );
				return false === $ts ? null : gmdate( 'Y-m-d H:i:s', $ts );
			},
			null
		);
		return is_string( $v ) ? $v : null;
	}

	/**
	 * Licence id (FreemiusSource hashes it; never stored raw).
	 *
	 * @return int|null
	 */
	public function license_id(): ?int {
		$v = $this->call(
			function ( $fs ) {
				$l = $this->license( $fs );
				return is_object( $l ) && isset( $l->id ) && is_numeric( $l->id ) ? (int) $l->id : null;
			},
			null
		);
		return is_int( $v ) ? $v : null;
	}

	/**
	 * Sites allowed by the licence (`sites` field; null = unlimited or unknown).
	 *
	 * @return int|null
	 */
	public function sites_allowed(): ?int {
		$v = $this->call(
			function ( $fs ) {
				$l = $this->license( $fs );
				return is_object( $l ) && isset( $l->quota ) && is_numeric( $l->quota ) ? (int) $l->quota : null;
			},
			null
		);
		return is_int( $v ) ? $v : null;
	}

	/**
	 * Whether a paid plan is registered but the premium code cannot run (free zip with a paid licence).
	 *
	 * @return bool
	 */
	public function premium_missing(): bool {
		if ( ! $this->is_registered() || $this->can_use_premium_code() ) {
			return false;
		}
		$name = strtolower( $this->plan_name() );
		return '' !== $name && 1 !== preg_match( '/(^|[\s_-])free$/', $name );
	}

	/**
	 * Whether the SDK offers the free trial now: the product has a trial plan, the site has not used one
	 * and has no paid licence (WP-20c, LIC-044). False without the SDK.
	 *
	 * @return bool
	 */
	public function trial_available(): bool {
		return (bool) $this->call(
			static function ( $fs ) {
				return (bool) $fs->has_trial_plan() && ! $fs->is_trial() && ! $fs->is_trial_utilized() && ! $fs->is_paying();
			},
			false
		);
	}

	/**
	 * The SDK's start-trial address (empty without the SDK). Billing pages are Freemius's.
	 *
	 * @return string
	 */
	public function trial_url(): string {
		return (string) $this->call(
			static function ( $fs ) {
				return (string) $fs->get_trial_url();
			},
			''
		);
	}

	/**
	 * The SDK's account page address (LIC-042; empty without the SDK).
	 *
	 * @return string
	 */
	public function account_url(): string {
		return (string) $this->call(
			static function ( $fs ) {
				return (string) $fs->get_account_url();
			},
			''
		);
	}

	/**
	 * Licence renewal date (GMT, `Y-m-d H:i:s`), null for a lifetime licence or none.
	 *
	 * @return string|null
	 */
	public function renews_gmt(): ?string {
		$v = $this->call(
			function ( $fs ) {
				$lic = $this->license( $fs );
				return is_object( $lic ) && ! empty( $lic->expiration ) ? (string) $lic->expiration : null;
			},
			null
		);
		return is_string( $v ) && 1 === preg_match( '/^\d{4}-\d{2}-\d{2}/', $v ) ? substr( $v, 0, 19 ) : null;
	}

	/**
	 * Whether any call failed (SDK threw).
	 *
	 * @return bool
	 */
	public function failed(): bool {
		return $this->failed;
	}

	/**
	 * Plan entity: trial plan while on a trial, else the site plan.
	 *
	 * @param object $fs SDK.
	 * @return mixed
	 */
	private function plan( $fs ) {
		if ( $fs->is_trial() ) {
			$trial = $fs->get_trial_plan();
			if ( is_object( $trial ) ) {
				return $trial;
			}
		}
		return $fs->get_plan();
	}

	/**
	 * Licence entity.
	 *
	 * @param object $fs SDK.
	 * @return mixed
	 */
	private function license( $fs ) {
		return $fs->_get_license();
	}

	/**
	 * Runs one SDK read with the guards.
	 *
	 * @param callable $read     Receives the SDK object.
	 * @param mixed    $fallback Safe default.
	 * @param bool     $probe    Availability probe (needs only the instance).
	 * @return mixed
	 */
	private function call( callable $read, $fallback, bool $probe = false ) {
		try {
			$fs = $this->sdk_instance();
			if ( ! is_object( $fs ) ) {
				return $fallback;
			}
			return $probe ? (bool) $read( $fs ) : $read( $fs );
		} catch ( \Throwable $e ) {
			$this->failed = true;
			$this->warn( $e );
			return $fallback;
		}
	}

	/**
	 * The SDK instance or null.
	 *
	 * @return object|null
	 */
	private function sdk_instance() {
		if ( null !== $this->sdk ) {
			$fs = call_user_func( $this->sdk );
			return is_object( $fs ) ? $fs : null;
		}
		if ( ! function_exists( 'bbai_fs' ) ) {
			return null;
		}
		$fs = bbai_fs();
		return is_object( $fs ) ? $fs : null;
	}

	/**
	 * One AI-LIC-002 warning per request.
	 *
	 * @param \Throwable $e Error.
	 * @return void
	 */
	private function warn( \Throwable $e ): void {
		if ( self::$warned || null === $this->logger ) {
			return;
		}
		self::$warned = true;
		$this->logger->warning(
			'Licence check failed; last known plan kept.',
			array(
				'code'    => 'AI-LIC-002',
				'channel' => 'runner',
				'error'   => get_class( $e ),
			)
		);
	}

	/**
	 * Clears the once-per-request flag.
	 *
	 * @internal tests only.
	 * @return void
	 */
	public static function reset_for_tests(): void {
		self::$warned = false;
	}
}
