<?php
namespace BuddyBot\Advisor\Tests\Unit;

use BuddyBot\Advisor\Licensing\LimitConfig;
use BuddyBot\Advisor\Pipeline\Detectors\Registry;
use BuddyBot\Advisor\Tests\Doubles\NullLogger;
use Yoast\PHPUnitPolyfills\TestCases\TestCase;

/**
 * @covers-req LIC-080
 * @covers-req LIC-081
 * @covers-req LIC-082
 * @covers-req LIC-083
 * @covers-req LIC-021
 * @covers-req AC-11-E
 */
class LimitConfigTest extends TestCase {

	protected function set_up() {
		parent::set_up();
		$GLOBALS['bbai_test_filter_returns'] = array();
	}

	protected function tear_down() {
		$GLOBALS['bbai_test_filter_returns'] = array();
		parent::tear_down();
	}

	private function shipped(): array {
		return require dirname( __DIR__, 3 ) . '/app/Advisor/Licensing/plans.php';
	}

	public function test_shipped_file_validates_clean() {
		$log = new NullLogger();
		$cfg = new LimitConfig( null, $log );
		$c   = $cfg->config();
		$this->assertSame( array(), $cfg->warnings() );
		$this->assertSame( array(), $log->lines );
		$this->assertSame( array( 'free', 'plus', 'pro', 'agency' ), $cfg->keys() );
		$this->assertSame( array( 0, 1, 2, 3 ), array_map( array( $cfg, 'rank' ), $cfg->keys() ) );
		$this->assertSame( -1, $cfg->rank( 'enterprise' ) );
		$this->assertNull( $cfg->plan( 'enterprise' ) );
		$this->assertArrayNotHasKey( 'bounds', $c );
		$this->assertArrayNotHasKey( 'bridges', $c );
	}

	public function test_plans_carry_display_and_features_only() {
		$cfg = new LimitConfig();
		foreach ( $cfg->keys() as $plan ) {
			$this->assertSame( array( 'label', 'rank', 'display', 'features' ), array_keys( $cfg->plan( $plan ) ), $plan );
		}
		$this->assertSame( array( 0, 49, 99, 249 ), array_map( fn( $k ) => $cfg->plan( $k )['display']['price_usd_year'], $cfg->keys() ) );
		$this->assertSame( array( 1, 1, 5, 25 ), array_map( fn( $k ) => $cfg->plan( $k )['display']['sites'], $cfg->keys() ) );
		$this->assertSame( 2, $cfg->config()['version'] );
	}

	/**
	 * D-088: plans matched by slug, no Freemius plan IDs in code.
	 */
	public function test_no_plan_ids_and_labels_are_keys() {
		$src = file_get_contents( dirname( __DIR__, 3 ) . '/app/Advisor/Licensing/plans.php' );
		$this->assertStringNotContainsString( 'freemius_plan_id', $src );
		$this->assertDoesNotMatchRegularExpression( '/\b86(342|347|349|351)\b|48886/', $src );
		$this->assertStringNotContainsString( '__(', $src );
		$this->assertStringContainsString( 'BuddyBot plan configuration. Data only.', $src );
		foreach ( ( new LimitConfig() )->config()['plans'] as $key => $p ) {
			$this->assertSame( $key, $p['label'] );
		}
	}

	/**
	 * A-11-4 / D-088(3): detector feature ids equal the registry ids.
	 */
	public function test_detector_ids_match_registry() {
		$free_ids = array_keys( Registry::defaults()->all() );
		sort( $free_ids );
		$this->assertSame( array( 'ctr_gap', 'download_demand', 'new_query_cluster', 'orphan_thin', 'search_gap', 'striking_distance', 'zero_click' ), $free_ids );
		$cfg      = new LimitConfig();
		$premium  = array(
			'content_decay'   => array( false, true, true, true ),
			'cannibalisation' => array( false, false, true, true ),
			'yoy'             => array( false, false, true, true ),
		);
		foreach ( $cfg->keys() as $i => $plan ) {
			$features  = $cfg->plan( $plan )['features'];
			$detectors = array();
			foreach ( $features as $k => $v ) {
				if ( 0 === strpos( $k, 'detector.' ) ) {
					$detectors[] = substr( $k, 9 );
				}
			}
			sort( $detectors );
			$all = array_merge( $free_ids, array_keys( $premium ) );
			sort( $all );
			$this->assertSame( $all, $detectors, $plan );
			foreach ( $free_ids as $id ) {
				$this->assertTrue( $features[ 'detector.' . $id ], "$plan $id" );
			}
			foreach ( $premium as $id => $flags ) {
				$this->assertSame( $flags[ $i ], $features[ 'detector.' . $id ], "$plan $id" );
			}
		}
	}

	public function test_fixture_cases() {
		$dir   = dirname( __DIR__ ) . '/fixtures/licensing/config-invalid';
		$files = glob( $dir . '/*.php' );
		$this->assertGreaterThanOrEqual( 4, count( $files ) );
		$cfg = new LimitConfig();
		foreach ( $files as $f ) {
			$case = require $f;
			$res  = $cfg->validate( $case['config'] );
			$this->assertInstanceOf( \WP_Error::class, $res, basename( $f ) );
			$this->assertSame( 'bbai_plan_config_invalid', $res->get_error_code() );
		}
	}

	public function test_unknown_keys_dropped_and_missing_features_copy_free() {
		$c = $this->shipped();
		$c['plans']['agency']['made_up_block'] = array( 1 );
		$c['plans']['agency']['limits']        = array( 'suggestions_per_month' => 5 ); // A legacy limits block is ignored.
		$c['plans']['agency']['features']['made_up'] = true;
		unset( $c['plans']['agency']['features']['client_reports'] );
		$res = ( new LimitConfig() )->validate( $c );
		$a   = $res['config']['plans']['agency'];
		$this->assertArrayNotHasKey( 'made_up_block', $a );
		$this->assertArrayNotHasKey( 'limits', $a );
		$this->assertArrayNotHasKey( 'made_up', $a['features'] );
		$this->assertFalse( $a['features']['client_reports'] );
	}

	public function test_filter_override_applied_then_validated() {
		$c = $this->shipped();
		$c['plans']['free']['features']['detector.yoy'] = true;
		$GLOBALS['bbai_test_filter_returns']['bbai_plan_config'] = $c;
		$cfg = new LimitConfig( null, new NullLogger() );
		$this->assertTrue( $cfg->plan( 'free' )['features']['detector.yoy'] );
	}

	public function test_invalid_filter_falls_back_to_shipped_with_warning() {
		$c = $this->shipped();
		$c['plans']['plus']['rank'] = 0;
		$GLOBALS['bbai_test_filter_returns']['bbai_plan_config'] = $c;
		$log = new NullLogger();
		$cfg = new LimitConfig( null, $log );
		$this->assertSame( 1, $cfg->rank( 'plus' ) );
		$this->assertSame( 'warning', $log->lines[0][0] );
		$GLOBALS['bbai_test_filter_returns']['bbai_plan_config'] = 'nope';
		$cfg = new LimitConfig( null, $log );
		$this->assertSame( 0, $cfg->plan( 'free' )['rank'] );
	}

	public function test_config_loaded_once_per_instance() {
		$calls = 0;
		$GLOBALS['bbai_test_filter_returns']['bbai_plan_config'] = function ( $c ) use ( &$calls ) {
			++$calls;
			return $c;
		};
		$cfg = new LimitConfig();
		$cfg->config();
		$cfg->plan( 'pro' );
		$cfg->keys();
		$this->assertSame( 1, $calls );
		$cfg->reset_cache();
		$cfg->config();
		$this->assertSame( 2, $calls );
	}
}
