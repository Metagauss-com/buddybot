<?php
namespace BuddyBot\Advisor\Tests\Integration;

use BuddyBot\Advisor\Storage\Migrator;
use BuddyBot\Advisor\Storage\Options;
use BuddyBot\Advisor\Storage\Schema;

class SchemaInstallTest extends RealTablesTestCase {

	/**
	 * @covers-req TST-179
	 * @covers-req DAT-106
	 */
	public function test_ensure_installs_all_tables_and_sets_version() {
		$this->assertCount( 10, Schema::missing_tables() );
		$this->assertTrue( Migrator::ensure() );
		$this->assertSame( array(), Schema::missing_tables() );
		$this->assertCount( 10, $this->existing_tables() );
		$this->assertSame( (string) Schema::VERSION, get_option( Options::DB_VERSION ) );
		wp_cache_delete( 'alloptions', 'options' );
		$this->assertArrayHasKey( Options::DB_VERSION, wp_load_alloptions() );
		$this->assertFalse( get_option( Options::LAST_ERROR ) );
		$this->assertFalse( get_option( Options::LOCK_PREFIX . 'migrate' ) );
		$this->assertTrue( Schema::is_innodb() );
	}

	/**
	 * @covers-req DAT-012
	 */
	public function test_dbdelta_second_run_is_idempotent() {
		$first = Schema::install();
		$this->assertNotEmpty( $first );
		$second = Schema::install();
		$this->assertSame( array(), $second, 'dbDelta changes on second run: ' . wp_json_encode( $second ) );
		$this->assertTrue( Migrator::ensure() );
		$this->assertTrue( Migrator::ensure() );
		$this->assertSame( (string) Schema::VERSION, get_option( Options::DB_VERSION ) );
		$this->assertFalse( get_option( Options::LAST_ERROR ) );
		$this->assertCount( 10, $this->existing_tables() );
	}

	/**
	 * Index names, uniqueness and column order match the SQL in Schema::sql() (SRS 03 section 3).
	 */
	public function test_indexes_match_schema() {
		global $wpdb;
		$this->assertTrue( Migrator::ensure() );
		foreach ( Schema::sql() as $name => $sql ) {
			$expected = array();
			foreach ( explode( "\n", $sql ) as $line ) {
				if ( preg_match( '/^\s+PRIMARY KEY  \(([^)]+)\)/', $line, $m ) ) {
					$expected['PRIMARY'] = array( true, explode( ',', $m[1] ) );
				} elseif ( preg_match( '/^\s+(UNIQUE )?KEY (\w+) \(([^)]+)\)/', $line, $m ) ) {
					$expected[ $m[2] ] = array( '' !== $m[1], explode( ',', $m[3] ) );
				}
			}
			$actual = array();
			$table  = Schema::table( $name );
			foreach ( $wpdb->get_results( "SHOW INDEX FROM {$table}", ARRAY_A ) as $row ) {
				$key = $row['Key_name'];
				if ( ! isset( $actual[ $key ] ) ) {
					$actual[ $key ] = array( '0' === (string) $row['Non_unique'], array() );
				}
				$actual[ $key ][1][ (int) $row['Seq_in_index'] - 1 ] = $row['Column_name'];
			}
			ksort( $expected );
			ksort( $actual );
			$this->assertSame( $expected, $actual, $name );
		}
	}
}
