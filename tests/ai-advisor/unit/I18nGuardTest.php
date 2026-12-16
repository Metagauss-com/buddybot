<?php
namespace DPWAP\AIAdvisor\Tests\Unit;

use DPWAP\AIAdvisor\Support\I18nGuard;
use Yoast\PHPUnitPolyfills\TestCases\TestCase;

/**
 * @covers-req NFR-080
 * @covers-req NFR-081
 * @covers-req TST-036
 */
class I18nGuardTest extends TestCase {

	public function test_module_has_no_violations() {
		$this->assertSame( array(), I18nGuard::scan( dirname( __DIR__, 3 ) . '/app/AIAdvisor' ) );
	}

	public function test_fixture_violations_detected() {
		$v = I18nGuard::scan( dirname( __DIR__ ) . '/fixtures/i18n' );
		$got = array();
		foreach ( $v as $row ) {
			$got[] = $row['function'] . ':' . $row['problem'];
		}
		$this->assertSame(
			array( '__:non_literal_domain', '__:wrong_domain', 'esc_html__:missing_domain', '__:non_literal_text', '_nx:wrong_domain', '__:wrong_domain' ),
			$got
		);
	}
}
