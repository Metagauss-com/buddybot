<?php
namespace BuddyBot\Advisor\Tests\Unit;

require_once __DIR__ . '/LoggerTestCase.php';

use BuddyBot\Advisor\Logging\DebugWindow;
use BuddyBot\Advisor\Support\Redactor;

/**
 * AC-10-L vectors through the logger (debug window active).
 *
 * @covers-req TST-026
 * @covers-req AC-10-L
 * @covers-req LOG-060
 * @covers-req LOG-062
 * @covers-req NFR-035
 * @covers-req NFR-036
 */
class LoggerRedactionTest extends LoggerTestCase {

	const SECRETS = array(
		'sk-ant-api03-TESTabcdefghijklmnopqrstuvwxyz0123',
		'sk-proj-TESTabcdefghijklmnopqrstuvwxyz0123',
		'ya29.a0TESTabcdefghijklmnopqrstuvwxyz',
		'eyJhbGciOiJIUzI1NiJ9.eyJzdWIiOiIxMjM0NTY3ODkwIn0.SflKxwRJSMeKKF2QT4fwpMeJf36POk6yJV',
		'jane.doe@example.org',
		'MIIEvQIBADANBgkqhkiG9w0BAQEFAASC',
		'stored-secret-value-TEST-123456',
	);

	public static function provider_error_text() {
		return 'Provider said: key sk-ant-api03-TESTabcdefghijklmnopqrstuvwxyz0123 and sk-proj-TESTabcdefghijklmnopqrstuvwxyz0123 rejected; token ya29.a0TESTabcdefghijklmnopqrstuvwxyz; jwt eyJhbGciOiJIUzI1NiJ9.eyJzdWIiOiIxMjM0NTY3ODkwIn0.SflKxwRJSMeKKF2QT4fwpMeJf36POk6yJV; contact jane.doe@example.org; '
			. "-----BEGIN PRIVATE KEY-----\nMIIEvQIBADANBgkqhkiG9w0BAQEFAASC\n-----END PRIVATE KEY----- stored stored-secret-value-TEST-123456";
	}

	public function test_no_vector_reaches_the_sink() {
		Redactor::add_secret( 'stored-secret-value-TEST-123456' );
		DebugWindow::start( '1h', 1 );
		$this->logger->reset_threshold();
		$text = self::provider_error_text();
		$this->logger->debug( $text, array( 'nested' => array( 'deep' => array( 'body' => $text, 'json' => wp_json_encode( array( 'e' => $text ) ) ) ), 'tokens_in' => 123 ) );
		$this->logger->error( $text, array( 'code' => 'AI-AIP-002', 'exception' => new \RuntimeException( $text ) ) );
		$this->logger->flush();
		$records = $this->sink->records();
		$this->assertGreaterThanOrEqual( 3, count( $records ) ); // Audit line + debug + error.
		$json = wp_json_encode( $records ) . wp_json_encode( $this->written() );
		foreach ( self::SECRETS as $s ) {
			$this->assertStringNotContainsString( $s, $json, $s );
			$this->assertStringNotContainsString( $s, stripslashes( $json ), $s );
		}
		$debug = null;
		foreach ( $records as $r ) {
			if ( 100 === $r['level'] ) {
				$debug = $r;
			}
		}
		$this->assertSame( 123, $debug['context']['tokens_in'] );
		$this->assertStringContainsString( 'j***@example.org', $debug['message'] );
	}

	public function test_gsc_query_context_redacts_email_fully_at_debug() {
		DebugWindow::start( '15m', 1 );
		$this->logger->reset_threshold();
		$this->logger->debug( 'query {q}', array( 'q' => 'mail jane.doe@example.org now', 'redact_context' => 'gsc_query' ) );
		$this->logger->flush();
		$r = end( $this->sink->batches[0] );
		$this->assertStringContainsString( '[redacted:email]', $r['message'] );
		$this->assertStringNotContainsString( 'example.org', wp_json_encode( $r ) );
		$this->assertArrayNotHasKey( 'redact_context', (array) $r['context'] );
	}
}
