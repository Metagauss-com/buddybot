<?php
namespace BuddyBot\Advisor\Tests\Integration;

use BuddyBot\Advisor\Bootstrap;
use BuddyBot\Advisor\Cli\Commands;
use BuddyBot\Advisor\Storage\Options;

/**
 * WP-10 CLI bodies through the container (no WP-CLI under PHPUnit): plan, step, map, prune and
 * signals print ids and counts only, never query text or secrets.
 *
 * @covers-req GOO-080
 * @covers-req GOO-093
 * @covers-req DAT-080
 */
class FetchSignalsCliTest extends FetchTestCase {

	public function set_up() {
		parent::set_up();
		Bootstrap::reset_for_tests();
		Bootstrap::run( 'cli' );
	}

	public function tear_down() {
		Bootstrap::reset_for_tests();
		Bootstrap::run( 'front' );
		parent::tear_down();
	}

	public function test_plan_step_map_prune_signals() {
		$plan = Commands::fetch_plan_data();
		$this->assertCount( 34, $plan, '17 weeks x 2 shapes, no GA4' );
		$this->assertEqualsCanonicalizing( array( 'key', 'source_family', 'shape', 'week_start', 'week_end' ), array_keys( $plan[0] ) );

		FakeGoogleSourceAlias::script_two_page_week();
		$res = Commands::fetch_step_data( 20 );
		$this->assertIsArray( $res );
		$this->assertNotFalse( get_option( Options::FETCH_STATE ) );

		$m = Commands::map_data( 'https://example.test/widget-guide/' );
		$this->assertSame( array( 'mapped', $this->posts['widget-guide'] ), array( $m['status'], $m['post_id'] ) );
		$this->assertIsInt( Commands::map_recheck_data( 10 ) );

		$p = Commands::prune_data( 5 );
		$this->assertIsArray( $p );

		$s    = Commands::signals_run_data();
		$json = (string) wp_json_encode( $s );
		$this->assertSame( array( 'counts', 'skipped', 'signals' ), array_keys( $s ) );
		$this->assertStringNotContainsString( 'widget pricing', $json );
		$this->assertSame( 'skipped:no_item_counts', $s['skipped']['download_demand'] );
	}
}

/**
 * Small helper around the fake source fixture.
 */
class FakeGoogleSourceAlias {
	public static function script_two_page_week() {
		$f = \BuddyBot\Advisor\Tests\Doubles\FakeGoogleSource::fixture( 'two_page_week' );
		\BuddyBot\Advisor\Tests\Doubles\FakeGoogleSource::$fallback['gsc'] = $f['responses'][0];
	}
}
