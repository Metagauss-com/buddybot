<?php
namespace BuddyBot\Advisor\Tests\Doubles;

use BuddyBot\Advisor\Contracts\Entitlement;

/**
 * Scripted entitlements (dev only): every feature allowed, free plan, no counting.
 */
class FakeEntitlement implements Entitlement {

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
	public function can( string $feature ): bool {
		return true;
	}
	public function refresh(): void {
	}
	public function snapshot(): array {
		return array();
	}
}
