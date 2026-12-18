<?php
namespace BuddyBot\Advisor\Tests\Integration;

require_once dirname( __DIR__ ) . '/Doubles/NullLogger.php';

use BuddyBot\Advisor\Jobs\Handler_Registry;
use BuddyBot\Advisor\Jobs\Handlers\Collect_Handler;
use BuddyBot\Advisor\Jobs\Step_Context;
use BuddyBot\Advisor\Jobs\Step_Result;
use BuddyBot\Advisor\Tests\Doubles\NullLogger;

/**
 * Collect handler over the WP-10 fetch job (fake fetch object) and the handler registry.
 *
 * @covers-req JOB-100
 * @covers-req JOB-011
 */
class CollectHandlerTest extends \WP_UnitTestCase {

	private function handler( $out ) {
		$fetch = new class( $out ) {
			public $out;
			public $budgets = array();
			public function __construct( $out ) {
				$this->out = $out;
			}
			public function step( $b ) {
				$this->budgets[] = $b;
				return $this->out;
			}
		};
		return new Collect_Handler(
			function () use ( $fetch ) {
				return $fetch;
			},
			function () {
				return 1000;
			}
		);
	}

	private function ctx() {
		return new Step_Context( array( 'id' => 1, 'mode' => 'refresh' ), 'cron', 1e12, 100, new NullLogger() );
	}

	public function test_states_map_to_results() {
		$r = $this->handler( array( 'state' => 'running' ) )->handle( array( 'item_key' => 'fetch:3' ), $this->ctx() );
		$this->assertSame( Step_Result::SPAWN, $r->kind() );
		$this->assertSame( array( array( 'item_key' => 'fetch:4' ) ), $r->items() );
		$r = $this->handler( array( 'state' => 'waiting', 'wait_until' => 1500 ) )->handle( array( 'item_key' => 'fetch:1' ), $this->ctx() );
		$this->assertSame( array( Step_Result::RETRY, 500 ), array( $r->kind(), $r->delay_hint() ) );
		$r = $this->handler( array( 'state' => 'done', 'done_units' => array( 'a' ) ) )->handle( array( 'item_key' => 'fetch:1' ), $this->ctx() );
		$this->assertSame( Step_Result::SUCCEEDED, $r->kind() );
		$r = $this->handler( new \WP_Error( 'fetch_locked', 'x' ) )->handle( array( 'item_key' => 'fetch:1' ), $this->ctx() );
		$this->assertSame( array( Step_Result::RETRY, 'fetch_locked' ), array( $r->kind(), $r->code() ) );
		$r = $this->handler( array( 'state' => 'running' ) )->handle( array( 'item_key' => 'fetch:200' ), $this->ctx() );
		$this->assertSame( Step_Result::FAILED, $r->kind() );
	}

	public function test_next_items_and_registry_filter() {
		$h = $this->handler( array() );
		$this->assertSame( array( array( 'item_key' => 'fetch:1' ) ), $h->next_items( array( 'mode' => 'refresh' ), '', 100 )['items'] );
		$this->assertSame( array(), $h->next_items( array( 'mode' => 'analysis' ), '', 100 )['items'] );
		$seen = null;
		$wired = has_filter( 'dpwap_ai_step_handlers', array( \BuddyBot\Advisor\Bootstrap::class, 'pipeline_handlers' ) );
		remove_filter( 'dpwap_ai_step_handlers', array( \BuddyBot\Advisor\Bootstrap::class, 'pipeline_handlers' ) ); // WP-13a stages are tested in PipelineWiringTest.
		add_filter(
			'dpwap_ai_step_handlers',
			function ( $reg ) use ( &$seen ) {
				$seen = $reg;
				return $reg;
			}
		);
		$reg = Handler_Registry::defaults( $h );
		$this->assertSame( $reg, $seen );
		$this->assertSame( array( 'collect' ), $reg->stages() );
		$this->assertNull( $reg->get( 'digest' ) );
		remove_all_filters( 'dpwap_ai_step_handlers' );
		if ( false !== $wired ) {
			add_filter( 'dpwap_ai_step_handlers', array( \BuddyBot\Advisor\Bootstrap::class, 'pipeline_handlers' ) );
		}
	}
}
