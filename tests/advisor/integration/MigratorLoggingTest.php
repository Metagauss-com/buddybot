<?php
namespace BuddyBot\Advisor\Tests\Integration;

require_once __DIR__ . '/LoggerIntegrationTestCase.php';

use BuddyBot\Advisor\Bootstrap;
use BuddyBot\Advisor\Storage\Migrator;
use BuddyBot\Advisor\Storage\Options;
use BuddyBot\Advisor\Storage\Schema;

/**
 * @covers-req LOG-020
 * @covers-req DAT-102
 */
class MigratorLoggingTest extends LoggerIntegrationTestCase {

	public function test_failed_step_writes_last_error_and_a_storage_row() {
		Migrator::override_for_tests(
			Schema::VERSION + 1,
			array(
				Schema::VERSION + 1 => function () {
					throw new \RuntimeException( 'boom with sk-ant-api03-TESTabcdefghijklmnopqrstuvwxyz0123' );
				},
			)
		);
		$this->assertFalse( Migrator::ensure() );
		$err = get_option( Options::LAST_ERROR );
		$this->assertSame( 'migration_failed', $err['code'] );
		$rows = $this->log->query( array( 'channel' => 'storage' ), 10, 0 );
		$this->assertCount( 1, $rows, 'error level flushes immediately, logged even in safe mode' );
		$this->assertSame( 400, $rows[0]['level'] );
		$this->assertSame( 'AI-SYS-010', $rows[0]['code'] );
		$this->assertSame( Schema::VERSION + 1, $rows[0]['context']['step'] );
		$this->assertStringNotContainsString( 'sk-ant-api03', wp_json_encode( $rows ) );
	}

	public function test_throwing_logger_does_not_change_the_result() {
		Bootstrap::container()->set(
			'logger',
			function () {
				throw new \RuntimeException( 'logger down' );
			}
		);
		Migrator::override_for_tests(
			Schema::VERSION + 1,
			array(
				Schema::VERSION + 1 => function () {
					throw new \RuntimeException( 'boom' );
				},
			)
		);
		$this->assertFalse( Migrator::ensure() );
		$this->assertSame( 'migration_failed', get_option( Options::LAST_ERROR )['code'] );
		Migrator::override_for_tests( null );
		delete_option( Options::LAST_ERROR );
		$this->assertTrue( Migrator::ensure() );
	}
}
