<?php
namespace BuddyBot\Advisor\Tests\Unit;

require_once __DIR__ . '/LoggerTestCase.php';

use BuddyBot\Advisor\Logging\Logger;
use BuddyBot\Advisor\Storage\Options;
use BuddyBot\Advisor\Tests\Doubles\CountingString;
use BuddyBot\Advisor\Tests\Doubles\SpySink;

/**
 * @covers-req TST-026
 * @covers-req LOG-001
 * @covers-req LOG-002
 * @covers-req LOG-003
 * @covers-req LOG-010
 * @covers-req LOG-011
 * @covers-req LOG-020
 * @covers-req LOG-021
 * @covers-req LOG-023
 * @covers-req LOG-041
 */
class LoggerTest extends LoggerTestCase {

	public function test_default_threshold_drops_info_and_debug_without_work() {
		$msg = new CountingString( 'hello {x}' );
		$ctx = new CountingString( 'v' );
		$this->logger->info( $msg, array( 'x' => $ctx ) );
		$this->logger->debug( $msg, array( 'x' => $ctx ) );
		$this->logger->flush();
		$this->assertSame( 0, $msg->casts );
		$this->assertSame( 0, $ctx->casts );
		$this->assertSame( array(), $this->sink->batches );
		$this->assertTrue( $this->logger->is_enabled( 'warning' ) );
		$this->assertFalse( $this->logger->is_enabled( 'info' ) );
	}

	public function test_stored_threshold_read_once() {
		$GLOBALS['dpwap_test_options'][ Options::LOG_LEVEL ] = 'info';
		$logger = $this->make_logger( array( $this->sink ) );
		$this->assertTrue( $logger->is_enabled( 'info' ) );
		$GLOBALS['dpwap_test_options'][ Options::LOG_LEVEL ] = 'error';
		$this->assertTrue( $logger->is_enabled( 'info' ), 'cached for the request' );
		$GLOBALS['dpwap_test_options'][ Options::LOG_LEVEL ] = 'debug';
		$this->assertFalse( $this->make_logger( array() )->is_enabled( 'debug' ), 'debug never comes from the option' );
	}

	public function test_interpolation_levels_and_columns() {
		$this->logger->log( 'critical', 'Run {run} failed at {stage} {arr}', array( 'code' => 'AI-RUN-002', 'run' => 5, 'stage' => 'plan', 'arr' => array( 1 ), 'run_id' => '12', 'job_id' => 3, 'channel' => 'pipeline' ) );
		$this->logger->log( 'notice', 'n' );
		$this->logger->log( 'emergency', 'e', array( 'code' => 'AI-SYS-003' ) );
		$this->logger->log( 'alert', 'a', array( 'code' => 'AI-SYS-003' ) );
		$r = $this->sink->records();
		$this->assertCount( 3, $r, 'notice is info: dropped at the default threshold' );
		$this->assertSame( 400, $r[0]['level'] );
		$this->assertSame( 'Run 5 failed at plan {arr}', $r[0]['message'] );
		$this->assertSame( 'pipeline', $r[0]['channel'] );
		$this->assertSame( 'AI-RUN-002', $r[0]['code'] );
		$this->assertSame( 12, $r[0]['run_id'] );
		$this->assertSame( 3, $r[0]['job_id'] );
		$this->assertArrayNotHasKey( 'code', $r[0]['context'] );
		$this->assertSame( 'plan', $r[0]['context']['stage'] );
		$this->assertSame( 400, $r[1]['level'] );
		$this->assertSame( 400, $r[2]['level'] );
	}

	public function test_missing_or_unknown_code_and_channel() {
		$this->logger->warning( 'no code' );
		$this->logger->warning( 'bad', array( 'code' => 'weird_thing', 'channel' => 'system' ) );
		$this->logger->warning( 'mapped', array( 'code' => 'dpwap_ai_rate_limited' ) );
		$this->logger->flush();
		$r = $this->sink->records();
		$this->assertSame( 'AI-SYS-099', $r[0]['code'] );
		$this->assertSame( 'runner', $r[0]['channel'] );
		$this->assertSame( 'AI-SYS-099', $r[1]['code'] );
		$this->assertSame( 'weird_thing', $r[1]['context']['original_code'] );
		$this->assertSame( 'runner', $r[1]['channel'] );
		$this->assertSame( 'system', $r[1]['context']['original_channel'] );
		$this->assertSame( 'dpwap_ai_rate_limited', $r[2]['code'], 'internal/REST codes are stored as given' );
	}

	public function test_volume_cap() {
		$GLOBALS['dpwap_test_options'][ Options::LOG_LEVEL ] = 'info';
		$logger = $this->make_logger( array( $this->sink ) );
		for ( $i = 0; $i < 210; $i++ ) {
			$logger->info( 'line ' . $i );
		}
		$logger->warning( 'still here', array( 'code' => 'AI-RUN-002' ) );
		$logger->debug( 'gone' );
		$logger->flush();
		$r = $this->sink->records();
		$this->assertCount( 202, $r );
		$this->assertSame( 'AI-SYS-008', $r[200]['code'] );
		$this->assertSame( 300, $r[200]['level'] );
		$this->assertSame( 'still here', $r[201]['message'] );
		$this->assertSame( 1, count( array_filter( array_column( $r, 'code' ), function ( $c ) { return 'AI-SYS-008' === $c; } ) ) );
		$this->assertSame( 201, $logger->lines_this_request() );
	}

	public function test_buffered_single_batch_and_error_flushes() {
		$this->logger->warning( 'a', array( 'code' => 'AI-RUN-002' ) );
		$this->logger->warning( 'b', array( 'code' => 'AI-RUN-002' ) );
		$this->assertSame( array(), $this->sink->batches );
		$this->logger->flush();
		$this->assertCount( 1, $this->sink->batches );
		$this->assertCount( 2, $this->sink->batches[0] );
		$this->logger->warning( 'c', array( 'code' => 'AI-RUN-002' ) );
		$this->logger->error( 'd', array( 'code' => 'AI-RUN-002' ) );
		$this->assertCount( 2, $this->sink->batches );
		$this->assertCount( 2, $this->sink->batches[1] );
		$this->logger->flush();
		$this->assertCount( 2, $this->sink->batches, 'empty buffer writes nothing' );
		$hooked = false;
		foreach ( $GLOBALS['dpwap_test_hooks'] as $h ) {
			if ( 'shutdown' === $h[1] && array( $this->logger, 'flush' ) === $h[2] && 99 === $h[3] ) {
				$hooked = true;
			}
		}
		$this->assertTrue( $hooked );
	}

	/**
	 * @covers-req AC-10-P
	 */
	public function test_throwing_sink_never_throws_or_warns() {
		$bad        = new SpySink();
		$bad->throw = true;
		$good       = new SpySink();
		$logger     = $this->make_logger( array( $bad, $good ) );
		set_error_handler(
			function ( $no, $str ) {
				throw new \ErrorException( $str, 0, $no );
			}
		);
		try {
			$logger->error( 'boom', array( 'code' => 'AI-RUN-002' ) );
			$logger->log( 'error', new \stdClass() );
			$logger->flush();
		} finally {
			restore_error_handler();
		}
		$this->assertCount( 1, $good->records() );
		$this->assertSame( 1, (int) $GLOBALS['dpwap_test_transients'][ Options::TRANSIENT_LOG_FAILURES ] );
	}

	public function test_log_written_receives_redacted_record_and_request_id() {
		$this->logger->warning( 'key sk-ant-api03-TESTabcdefghijklmnopqrstuvwxyz0123', array( 'code' => 'AI-AIP-002', 'api_key' => 'x' ) );
		$this->logger->warning( 'second', array( 'code' => 'AI-AIP-002' ) );
		$this->logger->flush();
		$w = $this->written();
		$this->assertCount( 2, $w );
		$this->assertStringNotContainsString( 'sk-ant-', wp_json_encode( $w ) );
		$this->assertSame( '[redacted]', $w[0]['context']['api_key'] );
		$this->assertMatchesRegularExpression( '/^[0-9a-f]{8}$/', $w[0]['request_id'] );
		$this->assertSame( $w[0]['request_id'], $w[1]['request_id'] );
		$this->assertSame( $this->logger->request_id(), $this->make_logger( array() )->request_id() );
	}

	public function test_context_cap_and_exception_shape() {
		$e = new \RuntimeException( 'failed at https://api.example.com/v1?key=AIzaSyTEST0123456789abcdefghijklmnopq' );
		$this->logger->error( 'x', array( 'code' => 'AI-AIP-011', 'exception' => $e, 'big' => str_repeat( 'a', 9000 ) ) );
		$r = $this->sink->records();
		$this->assertTrue( $r[0]['context']['_truncated'] );
		$this->logger->error( 'y', array( 'code' => 'AI-AIP-011', 'exception' => $e ) );
		$r = $this->sink->records();
		$ex = $r[1]['context']['exception'];
		$this->assertSame( 'RuntimeException', $ex['class'] );
		$this->assertStringNotContainsString( 'AIza', $ex['message'] );
		$this->assertStringNotContainsString( '?key', $ex['message'] );
		$this->assertIsInt( $ex['line'] );
	}
}
