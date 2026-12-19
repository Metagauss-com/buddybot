<?php
namespace BuddyBot\Advisor\Tests\Unit;

use BuddyBot\Advisor\Bootstrap;
use BuddyBot\Advisor\Loader;
use Yoast\PHPUnitPolyfills\TestCases\TestCase;

class LoaderTest extends TestCase {

	private $admin_env;

	protected function set_up() {
		parent::set_up();
		Loader::reset_for_tests();
		if ( class_exists( Bootstrap::class, false ) ) {
			Bootstrap::reset_for_tests();
		}
		$GLOBALS['bbai_test_hooks']          = array();
		$GLOBALS['bbai_test_options']        = array();
		$GLOBALS['bbai_test_transients']     = array();
		$GLOBALS['bbai_test_option_writes']  = array();
		$GLOBALS['bbai_test_filter_returns'] = array();
		$GLOBALS['bbai_test_ctx']            = array();
		$this->admin_env                      = getenv( 'BBAI_TEST_IS_ADMIN' );
	}

	protected function tear_down() {
		putenv( false === $this->admin_env ? 'BBAI_TEST_IS_ADMIN' : 'BBAI_TEST_IS_ADMIN=' . $this->admin_env );
		unset( $GLOBALS['wp_version'] );
		parent::tear_down();
	}

	private function boot_hooks() {
		$out = array();
		foreach ( $GLOBALS['bbai_test_hooks'] as $h ) {
			if ( 'action' === $h[0] && 'plugins_loaded' === $h[1] && array( Loader::class, 'boot' ) === $h[2] ) {
				$out[] = $h;
			}
		}
		return $out;
	}

	public function test_register_adds_boot_on_plugins_loaded_priority_20() {
		Loader::register();
		$hooks = $this->boot_hooks();
		$this->assertCount( 1, $hooks );
		$this->assertSame( 20, $hooks[0][3] );
	}

	public function test_register_is_idempotent() {
		Loader::register();
		Loader::register();
		$this->assertCount( 1, $this->boot_hooks() );
	}

	public function test_register_defines_loader_seen_constant() {
		Loader::register();
		$this->assertTrue( defined( 'BBAI_LOADER_SEEN' ) );
	}

	public function test_register_makes_no_option_writes_and_no_includes() {
		$before = get_included_files();
		Loader::register();
		$this->assertSame( $before, get_included_files() );
		$this->assertSame( array(), $GLOBALS['bbai_test_option_writes'] );
	}

	public function test_filter_false_disables_module() {
		$GLOBALS['bbai_test_filter_returns']['bbai_enabled'] = false;
		Loader::register();
		$this->assertCount( 0, $this->boot_hooks() );
		$state = Loader::state();
		$this->assertSame( 'filter', $state['switch'] );
		$this->assertFalse( $state['enabled'] );
	}

	public function test_option_zero_disables_module() {
		$GLOBALS['bbai_test_options']['bbai_module_enabled'] = '0';
		Loader::register();
		$this->assertCount( 0, $this->boot_hooks() );
		$state = Loader::state();
		$this->assertSame( 'option', $state['switch'] );
	}

	public function test_option_missing_means_enabled() {
		Loader::register();
		$this->assertCount( 1, $this->boot_hooks() );
		$state = Loader::state();
		$this->assertSame( '', $state['switch'] );
		$this->assertTrue( $state['enabled'] );
	}

	public function test_filter_beats_option() {
		$GLOBALS['bbai_test_filter_returns']['bbai_enabled'] = false;
		$GLOBALS['bbai_test_options']['bbai_module_enabled'] = '0';
		Loader::register();
		$state = Loader::state();
		$this->assertSame( 'filter', $state['switch'] );
	}

	/**
	 * @runInSeparateProcess
	 * @preserveGlobalState disabled
	 */
	public function test_constant_disables_module() {
		define( 'BBAI_DISABLE', true );
		Loader::register();
		$this->assertCount( 0, $this->boot_hooks() );
		$state = Loader::state();
		$this->assertSame( 'constant', $state['switch'] );
	}

	/**
	 * @runInSeparateProcess
	 * @preserveGlobalState disabled
	 */
	public function test_constant_beats_filter() {
		define( 'BBAI_DISABLE', true );
		$GLOBALS['bbai_test_filter_returns']['bbai_enabled'] = false;
		Loader::register();
		$state = Loader::state();
		$this->assertSame( 'constant', $state['switch'] );
	}

	public static function gate_env_provider() {
		$ok = array(
			'php'     => '8.4.0',
			'wp'      => '7.2',
			'json'    => true,
			'crypto'  => true,
			'utf8mb4' => true,
			'dup'     => false,
		);
		return array(
			'all pass'      => array( $ok, '' ),
			'php'           => array( array_merge( $ok, array( 'php' => '7.3.33', 'wp' => '6.5' ) ), 'php_version' ),
			'wp'            => array( array_merge( $ok, array( 'wp' => '6.5.5', 'json' => false ) ), 'wp_version' ),
			'json'          => array( array_merge( $ok, array( 'json' => false, 'crypto' => false ) ), 'ext_json' ),
			'crypto'        => array( array_merge( $ok, array( 'crypto' => false, 'utf8mb4' => false ) ), 'ext_openssl_or_sodium' ),
			'utf8mb4'       => array( array_merge( $ok, array( 'utf8mb4' => false, 'dup' => true ) ), 'utf8mb4_db' ),
			'dup'           => array( array_merge( $ok, array( 'dup' => true ) ), 'not_standalone_dup' ),
			'boundary pass' => array( array_merge( $ok, array( 'php' => '7.4.0', 'wp' => '6.6' ) ), '' ),
		);
	}

	/**
	 * @dataProvider gate_env_provider
	 */
	public function test_gate_reason_codes_in_order( $env, $expected ) {
		$this->assertSame( $expected, Loader::gate_reason( $env ) );
	}

	/**
	 * WP-21d, F-09: the notice names the requirement that really failed.
	 */
	public function test_gate_message_names_the_real_failure() {
		$ok = array( 'php' => '8.4.0', 'wp' => '7.2', 'json' => true, 'crypto' => true, 'utf8mb4' => true, 'dup' => false );
		$m  = static function ( $reason, array $over = array() ) use ( $ok ) {
			return Loader::gate_message( $reason, array_merge( $ok, $over ) );
		};
		$php  = $m( 'php_version', array( 'php' => '7.3.0' ) );
		$wp   = $m( 'wp_version', array( 'wp' => '6.5' ) );
		$both = $m( 'php_version', array( 'php' => '7.3.0', 'wp' => '6.5' ) );
		$this->assertStringContainsString( 'PHP 7.4', $php );
		$this->assertStringNotContainsString( 'WordPress', $php );
		$this->assertStringContainsString( 'WordPress 6.6', $wp );
		$this->assertStringNotContainsString( 'PHP 7.4', $wp );
		$this->assertStringContainsString( 'WordPress 6.6', $both );
		$this->assertStringContainsString( 'PHP 7.4', $both );
		$all = array(
			$php,
			$wp,
			$m( 'ext_json' ),
			$m( 'ext_openssl_or_sodium' ),
			$m( 'utf8mb4_db' ),
			$m( 'not_standalone_dup' ),
			$m( 'something_new' ),
		);
		$this->assertCount( 7, array_unique( $all ), 'one distinct message per reason' );
		foreach ( $all as $text ) {
			$this->assertDoesNotMatchRegularExpression( '/\b[Pp]lease\b|!|\x{2014}/u', $text );
		}
	}

	/**
	 * @runInSeparateProcess
	 * @preserveGlobalState disabled
	 */
	public function test_gate_failure_sets_transient_and_does_not_load_bootstrap() {
		$GLOBALS['wp_version'] = '6.5';
		Loader::boot();
		$this->assertSame( 'wp_version', get_transient( Loader::GATE_TRANSIENT ) );
		$this->assertFalse( class_exists( Bootstrap::class, false ) );
		$this->assertFalse( defined( 'BBAI_LOADED' ) );
		$notice = false;
		foreach ( $GLOBALS['bbai_test_hooks'] as $h ) {
			if ( 'admin_notices' === $h[1] && array( Loader::class, 'render_gate_notice' ) === $h[2] ) {
				$notice = true;
			}
		}
		$this->assertTrue( $notice );
	}

	/**
	 * @runInSeparateProcess
	 * @preserveGlobalState disabled
	 */
	public function test_gate_pass_boots_with_context() {
		$GLOBALS['bbai_test_transients'][ Loader::GATE_TRANSIENT ] = 'php_version';
		Loader::boot();
		$this->assertTrue( defined( 'BBAI_LOADED' ) );
		$this->assertSame( '2.0.0', BBAI_VERSION );
		$this->assertSame( 'admin', Bootstrap::context() );
		$this->assertInstanceOf( 'BuddyBot\Advisor\Container', Bootstrap::container() );
		$this->assertFalse( get_transient( Loader::GATE_TRANSIENT ) );
	}

	public function test_context_detection() {
		putenv( 'BBAI_TEST_IS_ADMIN=1' );
		$this->assertSame( 'admin', Loader::context() );

		putenv( 'BBAI_TEST_IS_ADMIN=0' );
		$this->assertSame( 'front', Loader::context(), 'REST requests also report front at plugins_loaded (REST_REQUEST not yet defined).' );

		$GLOBALS['bbai_test_ctx']['ajax'] = true;
		$this->assertSame( 'ajax', Loader::context() );

		$GLOBALS['bbai_test_ctx']['cron'] = true;
		$this->assertSame( 'cron', Loader::context() );
	}

	/**
	 * @runInSeparateProcess
	 * @preserveGlobalState disabled
	 */
	public function test_context_detection_cli() {
		define( 'WP_CLI', true );
		$GLOBALS['bbai_test_ctx']['cron'] = true;
		$this->assertSame( 'cli', Loader::context() );
	}
}
