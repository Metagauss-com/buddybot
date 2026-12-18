<?php
namespace BuddyBot\Advisor\Tests\Integration;

use BuddyBot\Advisor\Logging\DbSink;
use BuddyBot\Advisor\Logging\DebugWindow;
use BuddyBot\Advisor\Logging\Failures;
use BuddyBot\Advisor\Logging\Logger;
use BuddyBot\Advisor\Storage\Migrator;
use BuddyBot\Advisor\Storage\Options;
use BuddyBot\Advisor\Storage\Repository\LogRepository;
use BuddyBot\Advisor\Support\Redactor;

/**
 * @covers-req LOG-020
 * @covers-req LOG-021
 * @covers-req TST-053
 */
class LogDbSinkTest extends RealTablesTestCase {

	/** @var string[] */
	private $queries = array();

	public function capture( $q ) {
		$this->queries[] = $q;
		return $q;
	}

	private function logger( LogRepository $repo ) {
		return new Logger( new Redactor(), array( new DbSink( $repo ) ), new DebugWindow() );
	}

	public function test_fifty_lines_one_insert() {
		global $wpdb;
		$this->assertTrue( Migrator::ensure() );
		update_option( Options::LOG_LEVEL, 'info', false );
		$repo   = new LogRepository();
		$logger = $this->logger( $repo );
		add_filter( 'query', array( $this, 'capture' ) );
		for ( $i = 0; $i < 50; $i++ ) {
			$logger->info( 'line {i}', array( 'i' => $i, 'channel' => 'pipeline', 'run_id' => 4 ) );
		}
		$logger->flush();
		remove_filter( 'query', array( $this, 'capture' ) );
		$inserts = array_filter(
			$this->queries,
			function ( $q ) use ( $repo ) {
				return 0 === stripos( ltrim( $q ), 'INSERT INTO ' . $repo->table() );
			}
		);
		$this->assertCount( 1, $inserts );
		$this->assertSame( '', $wpdb->last_error );
		$this->assertSame( count( $this->queries ), count( array_unique( $this->queries ) ), 'no duplicate identical queries' );
		$rows = $repo->query( array( 'run_id' => 4 ), 200, 0 );
		$this->assertCount( 50, $rows );
		$this->assertSame( 'line 49', $rows[0]['message'] );
		$this->assertSame( 'pipeline', $rows[0]['channel'] );
		$this->assertSame( 200, $rows[0]['level'] );
		$this->assertSame( 49, $rows[0]['context']['i'] );
		$this->assertSame( 8, strlen( $rows[0]['request_id'] ) );
	}

	public function test_lines_before_install_are_dropped_silently() {
		Failures::reset_for_tests();
		$logger = $this->logger( new LogRepository() );
		$logger->error( 'early', array( 'code' => 'AI-SYS-003' ) );
		$logger->flush();
		$this->assertFalse( Migrator::is_installed() );
		$this->assertFalse( get_transient( Options::TRANSIENT_LOG_FAILURES ) );
	}

	public function test_insert_many_chunks_and_cuts() {
		$this->assertTrue( Migrator::ensure() );
		$repo = new LogRepository();
		$rows = array();
		for ( $i = 0; $i < 450; $i++ ) {
			$rows[] = array( 'level' => 300, 'channel' => 'runner', 'code' => 'AI-RUN-002', 'message' => str_repeat( 'm', 600 ), 'context' => array( 'i' => $i ), 'request_id' => 'abcdef0123456789' );
		}
		$this->assertSame( 450, $repo->insert_many( $rows ) );
		$this->assertSame( 450, $repo->count_rows() );
		$one = $repo->query( array(), 1, 0 )[0];
		$this->assertSame( 500, strlen( $one['message'] ) );
		$this->assertSame( 12, strlen( $one['request_id'] ) );
		$this->assertSame( 0, $one['run_id'] );
	}
}
