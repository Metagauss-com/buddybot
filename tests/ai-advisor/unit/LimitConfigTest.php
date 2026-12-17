<?php
namespace DPWAP\AIAdvisor\Tests\Unit;

use DPWAP\AIAdvisor\Licensing\LimitConfig;
use DPWAP\AIAdvisor\Pipeline\Detectors\Registry;
use DPWAP\AIAdvisor\Tests\Doubles\NullLogger;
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
		$GLOBALS['dpwap_test_filter_returns'] = array();
	}

	protected function tear_down() {
		$GLOBALS['dpwap_test_filter_returns'] = array();
		parent::tear_down();
	}

	private function shipped(): array {
		return require dirname( __DIR__, 3 ) . '/app/AIAdvisor/Licensing/plans.php';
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
		$this->assertSame( array( 'new_posts_per_run_max' => 10, 'open_ai_drafts_max' => 15, 'regenerate_max' => 3 ), $cfg->bounds() );
		$this->assertArrayNotHasKey( 'bridges', $c );
	}

	public function test_srs_numbers() {
		$cfg    = new LimitConfig();
		$expect = array(
			'suggestions_per_month'     => array( 10, 50, 200, 1000 ),
			'suggestions_per_week_pace' => array( 3, 14, 50, 250 ),
			'suggestions_per_run'       => array( 3, 10, 25, 50 ),
			'new_posts_per_month'       => array( 3, 15, 50, 250 ),
			'new_posts_per_run'         => array( 1, 2, 5, 10 ),
			'runs_min_interval_hours'   => array( 168, 72, 24, 12 ),
			'regenerate_per_suggestion' => array( 1, 2, 2, 3 ),
			'google_properties'         => array( 1, 1, 3, 10 ),
			'providers_connected'       => array( 1, 1, 4, 4 ),
			'history_retention_days'    => array( 30, 90, 365, 730 ),
		);
		foreach ( $expect as $key => $values ) {
			foreach ( $cfg->keys() as $i => $plan ) {
				$this->assertSame( $values[ $i ], $cfg->plan( $plan )['limits'][ $key ], "$plan.$key" );
			}
		}
		$this->assertSame( array( 0, 49, 99, 249 ), array_map( fn( $k ) => $cfg->plan( $k )['display']['price_usd_year'], $cfg->keys() ) );
		$this->assertSame( array( 1, 1, 5, 25 ), array_map( fn( $k ) => $cfg->plan( $k )['display']['sites'], $cfg->keys() ) );
	}

	/**
	 * D-088: plans matched by slug, no Freemius plan IDs in code.
	 */
	public function test_no_plan_ids_and_labels_are_keys() {
		$src = file_get_contents( dirname( __DIR__, 3 ) . '/app/AIAdvisor/Licensing/plans.php' );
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
		$this->assertGreaterThanOrEqual( 6, count( $files ) );
		$cfg = new LimitConfig();
		foreach ( $files as $f ) {
			$case = require $f;
			$res  = $cfg->validate( $case['config'] );
			if ( 'error' === $case['expect'] ) {
				$this->assertInstanceOf( \WP_Error::class, $res, basename( $f ) );
				$this->assertSame( 'dpwap_ai_plan_config_invalid', $res->get_error_code() );
				continue;
			}
			$this->assertIsArray( $res, basename( $f ) );
			$this->assertNotEmpty( $res['warnings'], basename( $f ) );
			list( $plan, $key, $value ) = $case['check'];
			$this->assertSame( $value, $res['config']['plans'][ $plan ]['limits'][ $key ], basename( $f ) );
		}
	}

	public function test_unlimited_new_posts_is_clamped_and_unknown_keys_dropped() {
		$c = $this->shipped();
		$c['plans']['agency']['limits']['new_posts_per_run'] = -1;
		$c['plans']['agency']['limits']['made_up']           = 5;
		$c['plans']['agency']['made_up_block']               = array( 1 );
		$res = ( new LimitConfig() )->validate( $c );
		$this->assertSame( 10, $res['config']['plans']['agency']['limits']['new_posts_per_run'] );
		$this->assertArrayNotHasKey( 'made_up', $res['config']['plans']['agency']['limits'] );
		$this->assertArrayNotHasKey( 'made_up_block', $res['config']['plans']['agency'] );
		$this->assertSame( -1, $this->unlimited_month( $c ) );
	}

	private function unlimited_month( array $c ): int {
		$c['plans']['agency']['limits']['suggestions_per_month'] = -1;
		return ( new LimitConfig() )->validate( $c )['config']['plans']['agency']['limits']['suggestions_per_month'];
	}

	public function test_filter_override_applied_then_validated() {
		$c = $this->shipped();
		$c['plans']['free']['limits']['suggestions_per_run'] = 5;
		$c['plans']['pro']['limits']['regenerate_per_suggestion'] = 9; // Over bound 3.
		$c['bounds']['regenerate_max'] = 99; // A filter cannot raise a bound.
		$GLOBALS['dpwap_test_filter_returns']['dpwap_ai_plan_config'] = $c;
		$log = new NullLogger();
		$cfg = new LimitConfig( null, $log );
		$this->assertSame( 5, $cfg->plan( 'free' )['limits']['suggestions_per_run'] );
		$this->assertSame( 3, $cfg->plan( 'pro' )['limits']['regenerate_per_suggestion'] );
		$this->assertSame( 3, $cfg->bounds()['regenerate_max'] );
		$this->assertCount( 1, $cfg->warnings() );
		$this->assertSame( 'warning', $log->lines[0][0] );
	}

	public function test_invalid_filter_falls_back_to_shipped_with_warning() {
		$c = $this->shipped();
		$c['plans']['plus']['rank'] = 0;
		$GLOBALS['dpwap_test_filter_returns']['dpwap_ai_plan_config'] = $c;
		$log = new NullLogger();
		$cfg = new LimitConfig( null, $log );
		$this->assertSame( 1, $cfg->rank( 'plus' ) );
		$this->assertSame( 'warning', $log->lines[0][0] );
		$GLOBALS['dpwap_test_filter_returns']['dpwap_ai_plan_config'] = 'nope';
		$cfg = new LimitConfig( null, $log );
		$this->assertSame( 10, $cfg->plan( 'free' )['limits']['suggestions_per_month'] );
	}

	public function test_config_loaded_once_per_instance() {
		$calls = 0;
		$GLOBALS['dpwap_test_filter_returns']['dpwap_ai_plan_config'] = function ( $c ) use ( &$calls ) {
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
