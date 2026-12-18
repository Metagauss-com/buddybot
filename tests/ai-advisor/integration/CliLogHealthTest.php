<?php
namespace BuddyBot\Advisor\Tests\Integration;

use BuddyBot\Advisor\Cli\Commands;
use BuddyBot\Advisor\Storage\Migrator;
use BuddyBot\Advisor\Storage\Repository\LogRepository;

/**
 * Data behind `wp dpwap-ai log tail` and `wp dpwap-ai health`.
 */
class CliLogHealthTest extends RealTablesTestCase {

	public function test_log_tail_and_health_data() {
		$this->assertSame( array(), Commands::log_tail_data( 20, 'warning' ) );
		$this->assertTrue( Migrator::ensure() );
		( new LogRepository() )->insert_many(
			array(
				array( 'level' => 200, 'channel' => 'runner', 'message' => 'info line', 'context' => array( 'api_key' => 'x' ) ),
				array( 'level' => 400, 'channel' => 'storage', 'code' => 'AI-SYS-003', 'message' => 'key sk-ant-api03-TESTabcdefghijklmnopqrstuvwxyz0123' ),
			)
		);
		$rows = Commands::log_tail_data( 20, 'warning' );
		$this->assertCount( 1, $rows );
		$this->assertSame( array( 'time', 'level', 'channel', 'code', 'message' ), array_keys( $rows[0] ) );
		$this->assertSame( 'error', $rows[0]['level'] );
		$this->assertStringNotContainsString( 'sk-ant-api03', $rows[0]['message'] );
		$this->assertCount( 2, Commands::log_tail_data( 20, 'debug' ) );
		$ids = array_column( Commands::health_data(), 'status', 'id' );
		$this->assertSame( 'ok', $ids['tables'] );
		$this->assertSame( 'skip', $ids['email'] );
	}
}
