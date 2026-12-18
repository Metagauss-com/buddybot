<?php
namespace BuddyBot\Advisor\Tests\Doubles;

use BuddyBot\Advisor\Licensing\LicenseClient;

/**
 * Scripted licence client (tests only; no SDK, no network, dummy licence ids).
 *
 * Answers come from $answers (plan, is_trial, trial_ends_gmt, license_id, can_use_premium_code,
 * sites_allowed, registered, available). Mode 'throw' throws RuntimeException from every call
 * (SDK unreachable). $calls counts every method call.
 */
final class FakeLicenseClient implements LicenseClient {

	/** @var array */
	public $answers;
	/** @var string */
	public $mode = 'ok';
	/** @var int */
	public $calls = 0;

	public function __construct( array $answers = array(), string $mode = 'ok' ) {
		$this->answers = $answers + array(
			'available'            => true,
			'registered'           => true,
			'plan'                 => 'free',
			'plan_id'              => 0,
			'is_trial'             => false,
			'trial_ends_gmt'       => null,
			'license_id'           => null,
			'can_use_premium_code' => false,
			'sites_allowed'        => null,
		);
		$this->mode = $mode;
	}

	private function answer( string $key ) {
		++$this->calls;
		if ( 'throw' === $this->mode ) {
			throw new \RuntimeException( 'SDK unreachable (fake)' );
		}
		return $this->answers[ $key ];
	}

	public function is_available(): bool {
		return (bool) $this->answer( 'available' );
	}

	public function is_registered(): bool {
		return (bool) $this->answer( 'registered' );
	}

	public function can_use_premium_code(): bool {
		return (bool) $this->answer( 'can_use_premium_code' );
	}

	public function plan_name(): string {
		return (string) $this->answer( 'plan' );
	}

	public function plan_id(): int {
		return (int) $this->answer( 'plan_id' );
	}

	public function is_trial(): bool {
		return (bool) $this->answer( 'is_trial' );
	}

	public function trial_ends_gmt(): ?string {
		return $this->answer( 'trial_ends_gmt' );
	}

	public function license_id(): ?int {
		return $this->answer( 'license_id' );
	}

	public function sites_allowed(): ?int {
		return $this->answer( 'sites_allowed' );
	}
}
