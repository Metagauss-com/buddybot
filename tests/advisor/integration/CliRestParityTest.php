<?php
namespace BuddyBot\Advisor\Tests\Integration;

require_once __DIR__ . '/RestTestCase.php';

use BuddyBot\Advisor\Bootstrap;
use BuddyBot\Advisor\Cli\Commands;
use BuddyBot\Advisor\Cli\Suggestion_Commands;
use BuddyBot\Advisor\Storage\Repository\LedgerRepository;
use BuddyBot\Advisor\Storage\Repository\LogRepository;
use BuddyBot\Advisor\Support\Clock;

/**
 * CLI / REST parity (WP-17c 3.3): each read view with both a `wp bbai` command and a REST route
 * returns the same service data (formatting ignored).
 *
 * @covers-req JOB-300
 */
class CliRestParityTest extends RestTestCase {

	public function test_health() {
		$cli  = Commands::health_data();
		$rest = $this->req( 'GET', '/diagnostics/health', null, false, array( 'force' => true ) )->get_data();
		$this->assertNotEmpty( $cli );
		$this->assertSame(
			$cli,
			array_map(
				static function ( $r ) {
					return array(
						'id'     => $r['id'],
						'status' => $r['status'],
						'code'   => $r['message_key'],
					);
				},
				$rest
			)
		);
	}

	public function test_log_tail() {
		$repo = new LogRepository();
		foreach ( array( 'info', 'warning', 'error' ) as $i => $lvl ) {
			$repo->insert(
				array(
					'created_gmt' => Clock::now_gmt( $i ),
					'level'       => LogRepository::LEVELS[ $lvl ],
					'channel'     => 'runner',
					'code'        => 'AI-SYS-007',
					'message'     => 'row ' . $lvl . ' sk-abcdefghijklmnopqrstuvwxyz0123456789',
					'context'     => array(),
					'request_id'  => '',
				)
			);
		}
		$cli  = Commands::log_tail_data( 20, 'warning' );
		$rest = $this->req( 'GET', '/logs', null, false, array( 'level' => 'warning', 'per_page' => 20 ) )->get_data();
		$this->assertCount( 2, $cli );
		$this->assertSame(
			$cli,
			array_map(
				static function ( $r ) {
					return array_intersect_key( $r, array_flip( array( 'time', 'level', 'channel', 'code', 'message' ) ) );
				},
				$rest
			)
		);
	}

	public function test_budget() {
		( new LedgerRepository() )->reserve( array( 'run_id' => 0, 'usage_date' => gmdate( 'Y-m-d', Clock::now() ), 'provider' => 'openai', 'model' => 'm', 'unit' => 'usd_micros', 'cost_micros' => 2500000 ) );
		$cli     = Commands::budget_data();
		$rest    = $this->req( 'GET', '/budget', null, false )->get_data();
		$dollars = new \ReflectionMethod( Commands::class, 'dollars' );
		$dollars->setAccessible( true );
		foreach ( $cli as $row ) {
			if ( 'run' === $row['period'] ) {
				continue; // CLI shows run 0 (no run); REST shows the active run (none here: equal by construction).
			}
			$this->assertSame( $row['spent'], $dollars->invoke( null, $rest[ 'spent_' . $row['period'] ] ), $row['period'] );
			$this->assertSame( $row['cap'], $dollars->invoke( null, $rest['caps'][ $row['period'] . '_cap_micros' ] ), $row['period'] );
		}
	}

	public function test_plan_status_and_usage() {
		$cli  = Commands::plan_data();
		$rest = $this->req( 'GET', '/entitlements', null, false )->get_data();
		foreach ( array( 'plan', 'label', 'is_trial', 'trial_ends_gmt' ) as $k ) {
			$this->assertSame( $cli[ $k ], $rest[ $k ], $k );
		}
		$this->assertSame( Commands::plan_usage_data(), $rest['usage'] );
	}

	public function test_seo_status() {
		$rest = $this->req( 'GET', '/seo/status', null, false )->get_data();
		$this->assertSame(
			Suggestion_Commands::seo_status_data(),
			array(
				'adapter: ' . $rest['adapter'],
				'fields: ' . ( array() === $rest['writable_fields'] ? '-' : implode( ',', $rest['writable_fields'] ) ),
			)
		);
	}

	public function test_outcome_show_and_history_export() {
		list( , $id ) = $this->simple();
		Bootstrap::container()->get( 'repo.suggestions' )->set_outcome(
			$id,
			array(
				'verdict'        => 'improved',
				'change_kind'    => 'title',
				'before'         => array( 'clicks' => 3 ),
				'after'          => array( 'clicks' => 9 ),
				'site_trend_pct' => 1.5,
				'queries'        => array( array( 'impressions' => 4 ) ),
				'confounders'    => array(),
				'measured_gmt'   => Clock::now_gmt(),
			)
		);
		$rows = $this->req( 'GET', '/outcomes', null, false )->get_data()['rows'];
		$this->assertCount( 1, $rows );
		$row = $rows[0];
		unset( $row['type'], $row['post_id'], $row['post_title'], $row['edit_link'] ); // REST-only post reference (H-21).
		$this->assertSame( Suggestion_Commands::outcome_show_data( $id ), $row );

		$cli  = Suggestion_Commands::history_export_data( array( 'format' => 'csv' ) );
		$rest = $this->req( 'GET', '/reports/export', null, false, array( 'kind' => 'history' ) )->get_data();
		$this->assertSame( "\xEF\xBB\xBF" . $cli, $rest, 'byte-equal after the BOM (the CLI omits the BOM)' );
	}

	public function test_suggestion_show() {
		list( , $id ) = $this->simple();
		$cli          = Suggestion_Commands::show_data( $id );
		$rest         = $this->req( 'GET', '/suggestions/' . $id, null, false )->get_data();
		$this->assertSame( $cli['status'], $rest['status'] );
		$this->assertSame( $cli['type'], $rest['type'] );
		$this->assertSame( $cli['ops'], count( (array) ( $rest['payload']['ops'] ?? array() ) ) );
	}
}
