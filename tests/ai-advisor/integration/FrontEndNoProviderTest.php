<?php
namespace BuddyBot\Advisor\Tests\Integration;

use BuddyBot\Advisor\Bootstrap;

/**
 * TST-041 guard: a front-end request constructs none of the WP-06 services and runs no ledger query.
 *
 * @covers-req TST-041
 */
class FrontEndNoProviderTest extends \WP_UnitTestCase {

	private $queries = array();

	public function capture( $q ) {
		$this->queries[] = $q;
		return $q;
	}

	/** @var string[] Classes loaded before this test class ran. */
	private static $preloaded = array();

	public static function set_up_before_class() {
		parent::set_up_before_class();
		self::$preloaded = get_declared_classes();
	}

	public function test_front_boot_constructs_no_provider_service() {
		$ids   = array( 'catalogue.models', 'cost', 'budget', 'ledger.writer', 'circuit', 'transport', 'providers', 'router', 'estimator', 'renderer', 'conn.tester' ); // WP-07 adds renderer and conn.tester.
		$built = array();
		Bootstrap::reset_for_tests();
		add_filter( 'query', array( $this, 'capture' ) );
		Bootstrap::run( 'front' );
		$c = Bootstrap::container();
		foreach ( $ids as $id ) {
			$this->assertTrue( $c->has( $id ), $id );
			$c->set(
				$id,
				function () use ( $id, &$built ) {
					$built[] = $id;
					return null;
				}
			);
		}
		do_action( 'wp_loaded' );
		remove_filter( 'query', array( $this, 'capture' ) );
		$this->assertSame( array(), $built );
		// WP-08: no adapter, batch helper or hosted stub class is even loaded on a front request.
		foreach ( array( 'Gemini_Provider', 'OpenAI_Compatible_Provider', 'WP_Client_Provider', 'Hosted_Provider', 'Batch\\Anthropic_Batch' ) as $cls ) {
			$this->assertFalse( class_exists( 'BuddyBot\\Advisor\\Providers\\' . $cls, false ) && ! $this->loaded_before( $cls ), $cls );
		}
		foreach ( $this->queries as $q ) {
			$this->assertStringNotContainsString( 'dpwap_ai_ledger', $q );
		}
		Bootstrap::reset_for_tests();
		Bootstrap::run( 'front' );
	}

	/**
	 * Classes other tests in this process may already have loaded (class_exists cannot be undone).
	 *
	 * @param string $cls Short class name.
	 * @return bool
	 */
	private function loaded_before( $cls ) {
		return in_array( 'BuddyBot\\Advisor\\Providers\\' . $cls, self::$preloaded, true );
	}
}
