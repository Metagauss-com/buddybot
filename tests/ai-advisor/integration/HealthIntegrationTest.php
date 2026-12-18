<?php
namespace BuddyBot\Advisor\Tests\Integration;

use BuddyBot\Advisor\Health\Checks\TablesCheck;
use BuddyBot\Advisor\Health\HealthCheck;
use BuddyBot\Advisor\Storage\Migrator;
use BuddyBot\Advisor\Storage\Schema;

/**
 * @covers-req LOG-080
 */
class HealthIntegrationTest extends RealTablesTestCase {

	public function test_tables_check_lifecycle() {
		$this->assertSame( 'skip', ( new TablesCheck() )->run()->status );
		$this->assertTrue( Migrator::ensure() );
		$this->assertSame( 'ok', ( new TablesCheck() )->run()->status );
		global $wpdb;
		$wpdb->query( 'DROP TABLE ' . Schema::table( 'notices' ) );
		$r = ( new TablesCheck() )->run();
		$this->assertSame( array( 'fail', 'AI-SYS-003' ), array( $r->status, $r->code ) );
		$this->assertSame( array( 'notices' ), $r->data['missing'] );
		$all = ( new HealthCheck( HealthCheck::default_checks() ) )->run( true );
		$this->assertSame( 'fail', $all['tables']->status );
		$this->assertSame( 'skip', $all['email']->status );
	}
}
