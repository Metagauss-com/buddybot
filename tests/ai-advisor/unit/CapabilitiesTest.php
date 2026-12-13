<?php
namespace DPWAP\AIAdvisor\Tests\Unit;

use DPWAP\AIAdvisor\Support\Capabilities;
use Yoast\PHPUnitPolyfills\TestCases\TestCase;

/**
 * @covers-req NFR-001
 * @covers-req JOB-400
 * @covers-req JOB-401
 * @covers-req JOB-402
 */
class CapabilitiesTest extends TestCase {

	protected function set_up() {
		parent::set_up();
		$GLOBALS['dpwap_test_filter_returns'] = array();
		$GLOBALS['dpwap_test_actions']        = array();
		$GLOBALS['dpwap_caps']                = array();
		$GLOBALS['dpwap_denied_ids']          = array();
	}

	protected function tear_down() {
		$GLOBALS['dpwap_test_filter_returns'] = array();
		$GLOBALS['dpwap_caps']                = array();
		$GLOBALS['dpwap_denied_ids']          = array();
		parent::tear_down();
	}

	public function test_secrets_ignores_filter() {
		$GLOBALS['dpwap_test_filter_returns']['dpwap_ai_capability'] = 'edit_posts';
		$this->assertSame( array( 'manage_options' ), Capabilities::map( array( 'x' ), Capabilities::SECRETS, 1, array() ) );
		$this->assertSame( array( 'edit_posts' ), Capabilities::map( array(), Capabilities::MANAGE, 1, array() ) );
		$this->assertSame( array( 'edit_posts' ), Capabilities::map( array(), Capabilities::REVIEW, 1, array() ) );
	}

	public function test_defaults_and_review_context() {
		$this->assertSame( array( 'manage_options' ), Capabilities::map( array(), Capabilities::MANAGE, 1, array() ) );
		$this->assertSame( array( 'manage_options' ), Capabilities::map( array(), Capabilities::REVIEW, 1, array() ) );
		$GLOBALS['dpwap_test_filter_returns']['dpwap_ai_capability'] = function ( $cap, $ctx ) {
			return 'review' === $ctx ? 'edit_others_posts' : $cap;
		};
		$this->assertSame( array( 'manage_options' ), Capabilities::map( array(), Capabilities::MANAGE, 1, array() ) );
		$this->assertSame( array( 'edit_others_posts' ), Capabilities::map( array(), Capabilities::REVIEW, 1, array() ) );
	}

	public function test_invalid_filter_values_fall_back() {
		foreach ( array( '', 'dpwap_ai_manage', 'Edit Posts', 5, null ) as $bad ) {
			$GLOBALS['dpwap_test_actions']                               = array();
			$GLOBALS['dpwap_test_filter_returns']['dpwap_ai_capability'] = $bad;
			$this->assertSame( array( 'manage_options' ), Capabilities::map( array(), Capabilities::MANAGE, 1, array() ) );
			$this->assertSame( 'dpwap_ai_security_event', $GLOBALS['dpwap_test_actions'][0][0] );
			$this->assertSame( 'capability_filter_invalid', $GLOBALS['dpwap_test_actions'][0][1] );
		}
	}

	public function test_unrelated_caps_unchanged() {
		$this->assertSame( array( 'edit_posts' ), Capabilities::map( array( 'edit_posts' ), 'edit_post', 1, array( 5 ) ) );
		$this->assertSame( array( 'do_not_allow' ), Capabilities::map( array( 'do_not_allow' ), 'dpwap_ai_other', 1, array() ) );
	}

	public function test_can_checks_post_caps() {
		$GLOBALS['dpwap_caps'] = array( 'dpwap_ai_review' => true, 'edit_post' => true, 'read_post' => true );
		$this->assertTrue( Capabilities::can( Capabilities::REVIEW ) );
		$this->assertTrue( Capabilities::can( Capabilities::REVIEW, 7 ) );
		$GLOBALS['dpwap_denied_ids']['edit_post:7'] = true;
		$this->assertFalse( Capabilities::can( Capabilities::REVIEW, 7 ) );
		$this->assertTrue( Capabilities::can( Capabilities::REVIEW, 7, 'read' ) );
		$this->assertFalse( Capabilities::can( Capabilities::MANAGE ) );
		$this->assertFalse( Capabilities::can( Capabilities::REVIEW, 0 ) );
	}

	public function test_no_role_writes_in_module() {
		$it = new \RecursiveIteratorIterator( new \RecursiveDirectoryIterator( dirname( __DIR__, 3 ) . '/app/AIAdvisor', \FilesystemIterator::SKIP_DOTS ) );
		foreach ( $it as $f ) {
			if ( 'php' !== $f->getExtension() ) {
				continue;
			}
			$src = file_get_contents( $f->getPathname() );
			$this->assertDoesNotMatchRegularExpression( '/\b(add_cap|remove_cap|get_role)\s*\(/', $src, $f->getPathname() );
		}
	}
}
