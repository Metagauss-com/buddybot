<?php
namespace DPWAP\AIAdvisor\Tests\Unit;

use DPWAP\AIAdvisor\Bootstrap;
use DPWAP\AIAdvisor\Logging\DebugWindow;
use DPWAP\AIAdvisor\Logging\Failures;
use DPWAP\AIAdvisor\Logging\Logger;
use DPWAP\AIAdvisor\Support\Clock;
use DPWAP\AIAdvisor\Support\Redactor;
use DPWAP\AIAdvisor\Tests\Doubles\SpySink;
use Yoast\PHPUnitPolyfills\TestCases\TestCase;

/**
 * Shared set-up for logger unit tests: clean stub state, frozen clock, container logger.
 */
abstract class LoggerTestCase extends TestCase {

	/** @var SpySink */
	protected $sink;

	/** @var Logger */
	protected $logger;

	protected function set_up() {
		parent::set_up();
		$GLOBALS['dpwap_test_options']        = array();
		$GLOBALS['dpwap_test_transients']     = array();
		$GLOBALS['dpwap_test_actions']        = array();
		$GLOBALS['dpwap_test_filter_returns'] = array();
		Redactor::reset_secrets();
		Failures::reset_for_tests();
		Clock::freeze( 1800000000 );
		Bootstrap::reset_for_tests();
		Bootstrap::run( 'front' );
		$this->sink   = new SpySink();
		$this->logger = $this->make_logger( array( $this->sink ) );
		$logger       = $this->logger;
		Bootstrap::container()->set(
			'logger',
			function () use ( $logger ) {
				return $logger;
			}
		);
	}

	protected function tear_down() {
		Clock::freeze( null );
		Redactor::reset_secrets();
		Bootstrap::reset_for_tests();
		parent::tear_down();
	}

	protected function make_logger( array $sinks ) {
		return new Logger( new Redactor(), $sinks, new DebugWindow() );
	}

	protected function written() {
		$out = array();
		foreach ( $GLOBALS['dpwap_test_actions'] as $a ) {
			if ( 'dpwap_ai_log_written' === $a[0] ) {
				$out[] = $a[1];
			}
		}
		return $out;
	}
}
