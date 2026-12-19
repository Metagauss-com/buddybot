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

	public function test_licence_key_is_redacted() {
		$key = 's' . 'k_' . 'TEST' . str_repeat( 'x7Q', 9 ) . '#P&'; // Built at run time: no key literal in the source.
		$this->logger->warning( 'Licence ' . $key . ' rejected', array( 'code' => 'AI-LIC-002', 'detail' => 'key=' . $key ) );
		$this->logger->flush();
		$json = wp_json_encode( $this->sink->records() ) . wp_json_encode( $this->written() );
		$this->assertStringNotContainsString( $key, stripslashes( $json ) );
		$this->assertStringNotContainsString( 'TESTx7Q', $json );
		$this->assertStringContainsString( '[redacted:license-key]', $json );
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

	/**
	 * D-120: text-bearing context keys are dropped on write; ids, codes and counts stay.
	 */
	public function test_text_keys_never_stored() {
		DebugWindow::start( '1h', 1 );
		$this->logger->reset_threshold();
		$this->logger->debug(
			'step',
			array(
				'prompt'       => 'PROMPT-TEXT-D120',
				'post_id'      => 7,
				'tokens_in'    => 12,
				'request'      => array(
					'system'   => 'SYSTEM-TEXT-D120',
					'messages' => array( array( 'content' => 'MSG-TEXT-D120' ) ),
					'model'    => 'm1',
				),
				'post_content' => 'POST-TEXT-D120',
			)
		);
		$this->logger->flush();
		$json = wp_json_encode( $this->sink->records() ) . wp_json_encode( $this->written() );
		foreach ( array( 'PROMPT-TEXT-D120', 'SYSTEM-TEXT-D120', 'MSG-TEXT-D120', 'POST-TEXT-D120' ) as $t ) {
			$this->assertStringNotContainsString( $t, $json, $t );
		}
		$debug = null;
		foreach ( $this->sink->records() as $r ) {
			if ( 100 === $r['level'] ) {
				$debug = $r;
			}
		}
		$this->assertSame( 7, $debug['context']['post_id'] );
		$this->assertSame( 12, $debug['context']['tokens_in'] );
		$this->assertSame( array( 'model' => 'm1' ), $debug['context']['request'] );
	}
}
