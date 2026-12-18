<?php
namespace BuddyBot\Advisor\Tests\Unit;

require_once __DIR__ . '/LoggerTestCase.php';

use BuddyBot\Advisor\Logging\DebugWindow;
use BuddyBot\Advisor\Logging\FileSink;
use BuddyBot\Advisor\Logging\Logger;
use BuddyBot\Advisor\Storage\Options;
use BuddyBot\Advisor\Support\Redactor;

/**
 * Temp dir stands in for uploads.
 *
 * @covers-req LOG-022
 * @covers-req AC-10-O
 * @covers-req AC-10-L
 */
class FileSinkTest extends LoggerTestCase {

	private $base;

	protected function set_up() {
		parent::set_up();
		$this->base = sys_get_temp_dir() . '/dpwap-filesink-' . bin2hex( random_bytes( 4 ) );
		mkdir( $this->base );
	}

	protected function tear_down() {
		$this->rmrf( $this->base );
		parent::tear_down();
	}

	private function rmrf( $d ) {
		if ( ! is_dir( $d ) ) {
			return;
		}
		foreach ( scandir( $d ) as $f ) {
			if ( '.' !== $f && '..' !== $f ) {
				is_dir( "$d/$f" ) ? $this->rmrf( "$d/$f" ) : unlink( "$d/$f" );
			}
		}
		rmdir( $d );
	}

	private function record( $msg ) {
		return array( 'created_gmt' => '2027-01-01 00:00:00', 'level' => 300, 'channel' => 'runner', 'code' => 'AI-RUN-002', 'message' => $msg, 'context' => null, 'run_id' => 0, 'job_id' => 0, 'request_id' => 'abcd1234' );
	}

	public function test_off_by_default() {
		$sink = new FileSink( $this->base );
		$sink->write( array( $this->record( 'x' ) ) );
		$this->assertSame( array( '.', '..' ), scandir( $this->base ) );
		$this->assertArrayNotHasKey( Options::LOG_DIR_KEY, $GLOBALS['dpwap_test_options'] );
	}

	public function test_guarded_folder_json_lines_and_redaction() {
		DebugWindow::start( '1h', 1, false, true );
		$this->assertTrue( FileSink::enabled() );
		$logger = new Logger( new Redactor(), array( new FileSink( $this->base ) ), new DebugWindow() );
		$logger->debug( 'token ya29.a0TESTabcdefghijklmnopqrstuvwxyz and sk-ant-api03-TESTabcdefghijklmnopqrstuvwxyz0123' );
		$logger->flush();
		$key = $GLOBALS['dpwap_test_options'][ Options::LOG_DIR_KEY ];
		$this->assertMatchesRegularExpression( '/^[0-9a-f]{16}$/', $key );
		$dir = $this->base . '/dpwap-ai/logs-' . $key . '/';
		$this->assertSame( $dir, FileSink::dir( $this->base ) );
		$this->assertTrue( FileSink::is_protected( $dir ) );
		$this->assertStringContainsString( 'Require all denied', file_get_contents( $dir . '.htaccess' ) );
		$this->assertStringContainsString( 'Deny from all', file_get_contents( $dir . '.htaccess' ) );
		$this->assertStringContainsString( 'Silence is golden', file_get_contents( $dir . 'index.php' ) );
		$this->assertStringContainsString( 'deny users', file_get_contents( $dir . 'web.config' ) );
		$files = FileSink::files( $dir );
		$this->assertCount( 1, $files );
		$this->assertMatchesRegularExpression( '/ai-\d{8}-[0-9a-f]{8}\.log$/', $files[0] );
		$this->assertSame( '0640', substr( sprintf( '%o', fileperms( $files[0] ) ), -4 ) );
		$lines = array_filter( explode( "\n", file_get_contents( $files[0] ) ) );
		$this->assertCount( 1, $lines );
		foreach ( $lines as $l ) {
			$this->assertIsArray( json_decode( $l, true ) );
		}
		$raw = file_get_contents( $files[0] );
		$this->assertStringNotContainsString( 'ya29.a0TEST', $raw );
		$this->assertStringNotContainsString( 'sk-ant-api03', $raw );
	}

	public function test_rotation_keeps_five() {
		$GLOBALS['dpwap_test_filter_returns']['dpwap_ai_log_file_enabled'] = true;
		$sink = new FileSink( $this->base );
		$big  = str_repeat( 'x', 400000 );
		for ( $i = 0; $i < 24; $i++ ) {
			$sink->write( array( $this->record( $big ) ) );
		}
		$dir   = FileSink::dir( $this->base );
		$files = FileSink::files( $dir );
		$this->assertCount( 5, $files );
		foreach ( $files as $f ) {
			$this->assertLessThan( FileSink::MAX_BYTES + 500000, filesize( $f ) );
		}
	}

	public function test_unwritable_dir_disables_and_counts() {
		$GLOBALS['dpwap_test_filter_returns']['dpwap_ai_log_file_enabled'] = true;
		chmod( $this->base, 0555 );
		$sink = new FileSink( $this->base );
		$sink->write( array( $this->record( 'a' ) ) );
		$sink->write( array( $this->record( 'b' ) ) );
		chmod( $this->base, 0755 );
		$this->assertSame( 1, (int) $GLOBALS['dpwap_test_transients'][ Options::TRANSIENT_LOG_FAILURES ] );
		$this->assertFalse( is_dir( $this->base . '/dpwap-ai' ) );
	}

	public function test_nothing_under_plugin_dir() {
		$plugin = dirname( __DIR__, 3 );
		$before = shell_exec( 'find ' . escapeshellarg( $plugin ) . ' -name "ai-*.log" -o -name "logs-*" | wc -l' );
		$GLOBALS['dpwap_test_filter_returns']['dpwap_ai_log_file_enabled'] = true;
		( new FileSink( $this->base ) )->write( array( $this->record( 'a' ) ) );
		$this->assertStringStartsNotWith( $plugin, FileSink::dir( $this->base ) );
		$this->assertSame( $before, shell_exec( 'find ' . escapeshellarg( $plugin ) . ' -name "ai-*.log" -o -name "logs-*" | wc -l' ) );
	}
}
