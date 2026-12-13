<?php
namespace DPWAP\AIAdvisor\Tests\Integration;

use DPWAP\AIAdvisor\Storage\Migrator;
use DPWAP\AIAdvisor\Storage\Options;
use DPWAP\AIAdvisor\Storage\Schema;

class MigratorTest extends RealTablesTestCase {

	/**
	 * @covers-req TST-048
	 * @covers-req DAT-101
	 */
	public function test_maybe_upgrade_without_version_creates_nothing() {
		Migrator::maybe_upgrade();
		$this->assertSame( array(), $this->existing_tables() );
		$this->assertSame( array(), $this->module_options() );
		$this->assertFalse( Migrator::is_installed() );
		$this->assertSame( 0, Migrator::installed_version() );
	}

	public function test_maybe_upgrade_with_version_zero_installs() {
		update_option( Options::DB_VERSION, '0', true );
		Migrator::maybe_upgrade();
		$this->assertSame( array(), Schema::missing_tables() );
		$this->assertSame( '1', get_option( Options::DB_VERSION ) );
	}

	public function test_maybe_upgrade_repairs_missing_table_once_per_hour() {
		$this->assertTrue( Migrator::ensure() );
		global $wpdb;
		$table = Schema::table( 'log' );
		$wpdb->query( "DROP TABLE {$table}" );
		$this->assertSame( array( 'log' ), Schema::missing_tables() );
		Migrator::maybe_upgrade();
		$this->assertSame( array(), Schema::missing_tables() );
		$this->assertSame( '1', get_transient( Options::TRANSIENT_SCHEMA_CHECKED ) );
		$wpdb->query( "DROP TABLE {$table}" );
		Migrator::maybe_upgrade(); // Checked within the hour: no repair.
		$this->assertSame( array( 'log' ), Schema::missing_tables() );
	}

	/**
	 * @covers-req DAT-102
	 */
	public function test_failing_step_sets_safe_mode_and_keeps_last_good_version() {
		$this->assertTrue( Migrator::ensure() );
		Migrator::override_for_tests(
			2,
			array(
				2 => function () {
					throw new \RuntimeException( 'boom' );
				},
			)
		);
		$this->assertFalse( Migrator::ensure() );
		$error = get_option( Options::LAST_ERROR );
		$this->assertSame( 'migration_failed', $error['code'] );
		$this->assertSame( 2, $error['step'] );
		$this->assertStringContainsString( 'RuntimeException: boom', $error['message'] );
		$this->assertSame( '1', get_option( Options::DB_VERSION ) );
		$this->assertTrue( Migrator::is_safe_mode() );
		$this->assertTrue( Migrator::is_read_only() );
		$this->assertFalse( get_option( Options::LOCK_PREFIX . 'migrate' ) );

		Migrator::override_for_tests( 2, array( 2 => '__return_null' ) );
		$this->assertTrue( Migrator::ensure() );
		$this->assertSame( '2', get_option( Options::DB_VERSION ) );
		$this->assertFalse( Migrator::is_safe_mode() );
		$this->assertFalse( get_option( Options::LAST_ERROR ) );
	}

	/**
	 * @covers-req DAT-104
	 */
	public function test_newer_schema_is_read_only_and_writes_nothing() {
		update_option( Options::DB_VERSION, '99', true );
		$this->assertTrue( Migrator::is_read_only() );
		$this->assertFalse( Migrator::ensure() );
		Migrator::maybe_upgrade();
		$this->assertSame( array(), $this->existing_tables() );
		$this->assertSame( array( Options::DB_VERSION ), $this->module_options() );
		$this->assertSame( '99', get_option( Options::DB_VERSION ) );
	}

	public function test_held_lock_blocks_ensure() {
		add_option( Options::LOCK_PREFIX . 'migrate', wp_json_encode( array( 'owner' => 'x', 'expires' => time() + 60 ) ), '', false );
		$this->assertFalse( Migrator::ensure() );
		$this->assertSame( array(), $this->existing_tables() );
		$this->assertFalse( Migrator::is_installed() );
		$this->assertNotFalse( get_option( Options::LOCK_PREFIX . 'migrate' ) );
	}

	public function test_stale_lock_is_taken_over() {
		add_option( Options::LOCK_PREFIX . 'migrate', wp_json_encode( array( 'owner' => 'x', 'expires' => time() - 60 ) ), '', false );
		$this->assertTrue( Migrator::ensure() );
		$this->assertSame( '1', get_option( Options::DB_VERSION ) );
		$this->assertFalse( get_option( Options::LOCK_PREFIX . 'migrate' ) );
	}

	public function test_step_class_name() {
		$this->assertSame( 'DPWAP\\AIAdvisor\\Storage\\Migrations\\Migration_0001', Migrator::step_class( 1 ) );
		$this->assertTrue( class_exists( Migrator::step_class( 1 ) ) );
	}
}
