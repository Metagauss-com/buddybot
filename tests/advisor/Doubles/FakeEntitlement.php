<?php
namespace BuddyBot\Advisor\Tests\Doubles;

use BuddyBot\Advisor\Contracts\Entitlement;
use BuddyBot\Advisor\Licensing\ThrottleDecision;
use BuddyBot\Advisor\Licensing\Usage;

/**
 * Scripted entitlements (dev only): grants per meter, records reserve contexts.
 */
class FakeEntitlement implements Entitlement {

	public $grant    = array( 'runs' => 1, 'suggestions' => 1000 );
	public $deferred = '2027-02-01 00:00:00';
	public $reserves = array();
	public $consumed = array();
	public $released = array();

	public function plan_key(): string {
		return 'free';
	}
	public function plan_label(): string {
		return 'BuddyBot Free';
	}
	public function source(): array {
		return array( 'type' => 'default', 'detail' => '' );
	}
	public function is_trial(): bool {
		return false;
	}
	public function trial_ends_gmt(): ?string {
		return null;
	}
	public $limits = array();
	public function limit( string $key ) {
		return $this->limits[ $key ] ?? -1;
	}
	public function can( string $feature ): bool {
		return true;
	}
	public function usage( string $meter ): Usage {
		throw new \LogicException( 'not used' );
	}
	public function reserve( string $meter, int $requested, array $context = array() ): ThrottleDecision {
		$this->reserves[] = array( $meter, $requested, $context );
		$g                = min( $requested, (int) ( $this->grant[ $meter ] ?? $requested ) );
		return ThrottleDecision::make( $requested, $g, $g < $requested ? ( 'runs' === $meter ? 'interval' : 'monthly' ) : 'none', $g < $requested ? $this->deferred : null, $g < $requested ? 'AI-LIC-001' : '', $meter, 'res-' . count( $this->reserves ) );
	}
	public function consume( string $meter, int $units, int $suggestion_id ): void {
		$this->consumed[] = array( $meter, $units, $suggestion_id );
	}
	public function release( ThrottleDecision $d ): void {
		$this->released[] = $d->reservation_id();
	}
	public function refresh(): void {
	}
	public function snapshot(): array {
		return array();
	}
}
