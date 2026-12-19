<?php
namespace BuddyBot\Advisor\Tests\Integration;

require_once __DIR__ . '/AbilitiesTestCase.php';

use BuddyBot\Advisor\Bootstrap;
use BuddyBot\Advisor\Loader;

/**
 * Kill switch over the whole surface (ARC-140, JOB-305, D-004; WP-17d): with any switch that
 * Loader::register() evaluates (constant, filter, option) no bbai/v1 route, ability or category
 * is registered; a route answered after boot refuses with 503 bbai_module_disabled.
 *
 * @covers-req ARC-140
 * @covers-req JOB-305
 * @covers-req JOB-456
 */
class KillSwitchSurfaceTest extends AbilitiesTestCase {

	public function tear_down() {
		delete_option( Loader::OPTION_ENABLED );
		remove_all_filters( 'bbai_enabled' );
		Loader::reset_for_tests();
		self::seed_gate(); // As after the suite's real boot (later tests read Loader::gate_reason()).
		if ( null === Bootstrap::container() ) {
			Bootstrap::run( 'front' );
		}
		Loader::register();
		parent::tear_down();
	}

	/**
	 * The runtime gate would see this process's first boot as a duplicate copy: seed a passing gate.
	 */
	private static function seed_gate() {
		Loader::gate_reason(
			array(
				'php'     => PHP_VERSION,
				'wp'      => get_bloginfo( 'version' ),
				'json'    => true,
				'crypto'  => true,
				'utf8mb4' => true,
				'dup'     => false,
			)
		);
	}

	/**
	 * Simulates a fresh page load: clean hooks, Loader::register(), plugins_loaded, REST and
	 * ability registries built again.
	 *
	 * @return array{0:array,1:array,2:bool} routes, ability ids, category registered.
	 */
	private function fresh_load( $late_filter = false ) {
		self::clear();
		foreach ( array( 'rest_api_init', 'wp_abilities_api_init', 'wp_abilities_api_categories_init', 'plugins_loaded' ) as $hook ) {
			remove_all_actions( $hook );
		}
		Loader::reset_for_tests();
		Bootstrap::reset_for_tests();
		self::seed_gate();
		Loader::register();
		if ( $late_filter ) {
			// A plugin sorted after BuddyBot (or a theme) adds the filter after register() ran (WP-21d, F-04).
			add_filter( 'bbai_enabled', '__return_false' );
		}
		do_action( 'plugins_loaded' );
		$GLOBALS['wp_rest_server'] = null;
		$routes                    = rest_get_server()->get_routes( 'bbai/v1' );
		do_action( 'wp_abilities_api_categories_init', \WP_Ability_Categories_Registry::get_instance() );
		do_action( 'wp_abilities_api_init', \WP_Abilities_Registry::get_instance() );
		return array( $routes, self::registered(), wp_has_ability_category( 'bbai' ) );
	}

	private function assert_nothing( array $load, $label ) {
		$this->assertSame( array(), $load[0], "$label: routes" );
		$this->assertSame( array(), $load[1], "$label: abilities" );
		$this->assertFalse( $load[2], "$label: category" );
		$this->assertNull( Bootstrap::container(), "$label: module not booted" );
	}

	public function test_switch_off_registers_everything_control() {
		$load = $this->fresh_load();
		$this->assertGreaterThan( 20, count( $load[0] ) );
		$this->assertCount( 5, $load[1] );
		$this->assertTrue( $load[2] );
	}

	public function test_filter_switch_registers_nothing() {
		add_filter( 'bbai_enabled', '__return_false' );
		$this->assert_nothing( $this->fresh_load(), 'filter' );
	}

	/**
	 * WP-21d (F-04): the filter added after Loader::register() still stops the boot.
	 */
	public function test_filter_added_after_register_still_stops_the_boot() {
		$this->assert_nothing( $this->fresh_load( true ), 'late filter' );
	}

	public function test_option_switch_registers_nothing() {
		update_option( Loader::OPTION_ENABLED, '0', true );
		$this->assert_nothing( $this->fresh_load(), 'option' );
	}

	/**
	 * @runInSeparateProcess
	 * @preserveGlobalState disabled
	 */
	public function test_constant_switch_registers_nothing() {
		define( 'BBAI_DISABLE', true );
		$this->assert_nothing( $this->fresh_load(), 'constant' );
	}

	public function test_route_answered_after_boot_refuses_with_503() {
		list( , $id ) = $this->simple();
		$this->assertSame( 200, $this->req( 'GET', '/status' )->get_status() );
		add_filter( 'bbai_enabled', '__return_false' );
		$open = array();
		foreach ( rest_get_server()->get_routes( 'bbai/v1' ) as $route => $handlers ) {
			if ( '/bbai/v1' === $route ) {
				continue;
			}
			foreach ( $handlers as $h ) {
				foreach ( array_keys( $h['methods'] ) as $method ) {
					$r = new \WP_REST_Request( $method, self::concrete( $route, $id ) );
					$r->set_header( 'X-WP-Nonce', wp_create_nonce( 'wp_rest' ) );
					if ( 'GET' !== $method ) {
						$r->set_header( 'Content-Type', 'application/json' );
						$r->set_body( '{}' );
					}
					$res = rest_do_request( $r );
					if ( 503 !== $res->get_status() || 'bbai_module_disabled' !== $res->as_error()->get_error_code() ) {
						$open[] = "$method $route " . $res->get_status();
					}
				}
			}
		}
		$this->assertSame( array(), $open );
		$this->assertSame( 'proposed', $this->repo->find( $id )['status'] );
	}
}
