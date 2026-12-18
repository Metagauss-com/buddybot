<?php
namespace BuddyBot\Advisor\Tests\Integration;

require_once __DIR__ . '/ProviderTestCase.php';

use BuddyBot\Advisor\Cli\Commands;
use BuddyBot\Advisor\Health\HealthCheck;
use BuddyBot\Advisor\Providers\Catalogue;
use BuddyBot\Advisor\Providers\Health\Budget_Check;
use BuddyBot\Advisor\Providers\Health\Catalogue_Check;
use BuddyBot\Advisor\Storage\Options;

/**
 * Budget and catalogue health checks (AIP-091, AIP-111 rule 4) and the WP-06 CLI data.
 *
 * @covers-req AIP-091
 * @covers-req AIP-111
 */
class ProviderHealthCliTest extends ProviderTestCase {

	public function test_checks_registered_through_filter() {
		$ids = array_map(
			function ( $c ) {
				return $c->id();
			},
			HealthCheck::default_checks()
		);
		$this->assertContains( 'budget', $ids );
		$this->assertContains( 'catalogue', $ids );
	}

	public function test_budget_check_ok_then_warn() {
		$r = ( new Budget_Check() )->run();
		$this->assertSame( 'ok', $r->status );
		$this->assertSame( 10000000, $r->data['day'] );
		$this->repo->reserve( array( 'run_id' => 1, 'job_id' => 1, 'provider' => 'anthropic', 'model' => 'm', 'usage_date' => gmdate( 'Y-m-d' ), 'cost_micros' => 8000000 ) );
		$r = ( new Budget_Check() )->run();
		$this->assertSame( array( 'warn', 'AI-RUN-001' ), array( $r->status, $r->code ) );
		$this->assertSame( 2000000, $r->data['day'] );
	}

	public function test_catalogue_check_skip_warn_fail() {
		$this->assertSame( 'skip', ( new Catalogue_Check() )->run()->status );
		update_option( Options::PROVIDER_SETTINGS, array( 'active' => 'anthropic' ) );
		$this->assertSame( 'ok', ( new Catalogue_Check() )->run()->status );
		update_option( Options::CATALOGUE_OVERRIDE, array( array( 'provider' => 'anthropic', 'id' => 'claude-sonnet-5-5', 'deprecated_after' => '2027-01-20' ) ) );
		Catalogue::reset_cache();
		$now = strtotime( '2026-12-16 00:00:00 UTC' );
		$this->assertSame( 'warn', ( new Catalogue_Check( null, $now ) )->run()->status );
		$r = ( new Catalogue_Check( null, strtotime( '2027-02-01 00:00:00 UTC' ) ) )->run();
		$this->assertSame( array( 'fail', 'AI-AIP-008' ), array( $r->status, $r->code ) );
	}

	public function test_cli_budget_and_estimate_data() {
		$rows = Commands::budget_data();
		$this->assertSame( array( 'run', 'day', 'month' ), array_column( $rows, 'period' ) );
		$this->assertSame( '$5.00', $rows[0]['cap'] );
		$this->assertSame( '$30.00', $rows[2]['remaining'] );
		$e = Commands::estimate_data( 200, 'anthropic', 'balanced' );
		$this->assertSame( 'yes', $e['price_known'] );
		$this->assertMatchesRegularExpression( '/^\$\d+\.\d{2}$/', $e['max'] );
		fwrite( STDERR, sprintf( "\n[ProviderHealthCliTest] 200-post balanced anthropic estimate low/expected/max = %s / %s / %s\n", $e['low'], $e['expected'], $e['max'] ) );
	}
}
