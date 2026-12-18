<?php
namespace BuddyBot\Advisor\Tests\Unit;

require_once __DIR__ . '/LoggerTestCase.php';

use BuddyBot\Advisor\Logging\DebugWindow;
use BuddyBot\Advisor\Storage\Options;
use BuddyBot\Advisor\Support\Clock;

/**
 * @covers-req LOG-030
 * @covers-req LOG-031
 * @covers-req AC-10-M
 */
class DebugWindowTest extends LoggerTestCase {

	public function test_start_and_lazy_expiry_without_cron() {
		$GLOBALS['dpwap_test_options'][ Options::LOG_LEVEL ] = 'error';
		$until = DebugWindow::start( '15m', 7, true, false );
		$this->assertSame( 1800000000 + 900, $until );
		$this->assertTrue( DebugWindow::active() );
		$this->assertTrue( DebugWindow::prompt_text_allowed() );
		$this->assertFalse( DebugWindow::file_enabled() );
		$this->assertTrue( $this->logger->is_enabled( 'debug' ) );
		$this->assertSame( 7, $GLOBALS['dpwap_test_options'][ Options::DEBUG_UNTIL ]['by'] );

		Clock::freeze( 1800000000 + 900 );
		$this->assertFalse( $this->logger->is_enabled( 'debug' ) );
		$this->assertFalse( $this->logger->is_enabled( 'warning' ), 'threshold back to the stored level' );
		$this->assertTrue( $this->logger->is_enabled( 'error' ) );
		$this->assertArrayNotHasKey( Options::DEBUG_UNTIL, $GLOBALS['dpwap_test_options'] );
		$this->assertFalse( DebugWindow::active() );
		$this->logger->flush();
		$messages = array_column( $this->sink->records(), 'message' );
		$this->assertSame( array( 'Debug logging enabled', 'Debug logging expired' ), $messages );
		$this->assertSame( 200, $this->sink->records()[1]['level'] );
		$this->assertSame( 7, $this->sink->records()[0]['context']['user_id'] );
		foreach ( $GLOBALS['dpwap_test_hooks'] as $h ) {
			$this->assertStringNotContainsString( 'cron', (string) $h[1] );
		}
	}

	public function test_only_three_durations() {
		foreach ( array( '15m' => 900, '1h' => 3600, '24h' => 86400 ) as $d => $s ) {
			$this->assertSame( 1800000000 + $s, DebugWindow::start( $d, 1 ) );
		}
		foreach ( array( 'forever', '48h', '' ) as $bad ) {
			try {
				DebugWindow::start( $bad, 1 );
				$this->fail( 'accepted ' . $bad );
			} catch ( \InvalidArgumentException $e ) {
				$this->assertSame( 'Unknown debug duration.', $e->getMessage() );
			}
		}
	}

	public function test_stop() {
		DebugWindow::start( '1h', 1, false, true );
		$this->assertTrue( DebugWindow::file_enabled() );
		DebugWindow::stop( 1 );
		$this->assertFalse( DebugWindow::active() );
		$this->assertSame( 0, DebugWindow::until() );
		$this->assertFalse( $this->logger->is_enabled( 'debug' ) );
	}
}
