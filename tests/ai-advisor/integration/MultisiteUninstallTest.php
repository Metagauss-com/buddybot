<?php
namespace BuddyBot\Advisor\Tests\Integration;

use BuddyBot\Advisor\Storage\Migrator;
use BuddyBot\Advisor\Storage\Options;
use BuddyBot\Advisor\Storage\Schema;
use BuddyBot\Advisor\Storage\Repository\RunRepository;
use BuddyBot\Advisor\Uninstaller;

/**
 * @group multisite
 */
class MultisiteUninstallTest extends RealTablesTestCase {

	private $blogs = array();

	public function set_up() {
		if ( ! is_multisite() ) {
			$this->markTestSkipped( 'Multisite only (WP_MULTISITE=1).' );
		}
		parent::set_up();
		$this->blogs = self::factory()->blog->create_many( 2 );
		foreach ( $this->blogs as $i => $id ) {
			switch_to_blog( $id );
			$this->assertTrue( Migrator::ensure() );
			update_option( Options::CONSENT, array( 'version' => 1, 'granted_by' => $i + 1 ), false );
			update_option( Options::PROVIDER_KEYS, 'dpwap1:fake:' . $id, false );
			update_option( Options::SETTINGS, array( 'site' => $id ), false );
			( new RunRepository() )->create( array( 'trigger_type' => 'manual', 'created_by' => $id ) );
			restore_current_blog();
		}
		global $wpdb;
		$wpdb->query( 'COMMIT' );
	}

	public function tear_down() {
		foreach ( $this->blogs as $id ) {
			switch_to_blog( $id );
			Schema::drop_all();
			self::purge_module_rows();
			restore_current_blog();
			wp_delete_site( $id );
		}
		parent::tear_down();
	}

	private function on( $id, $fn ) {
		switch_to_blog( $id );
		try {
			return $fn();
		} finally {
			restore_current_blog();
		}
	}

	/**
	 * @covers-req TST-154
	 * @covers-req DAT-143
	 */
	public function test_tables_are_per_site_and_values_differ() {
		list( $a, $b ) = $this->blogs;
		$ta = $this->on( $a, function () { return Schema::table( 'runs' ); } );
		$tb = $this->on( $b, function () { return Schema::table( 'runs' ); } );
		$this->assertStringContainsString( '_' . $a . '_dpwap_ai_runs', $ta );
		$this->assertNotSame( $ta, $tb );
		$this->assertNotSame(
			$this->on( $a, function () { return get_option( Options::PROVIDER_KEYS ); } ),
			$this->on( $b, function () { return get_option( Options::PROVIDER_KEYS ); } )
		);
	}

	public function test_delete_data_on_every_site_removes_everything() {
		foreach ( $this->blogs as $id ) {
			$this->on( $id, function () { update_option( Options::DELETE_DATA, '1', false ); } );
		}
		Uninstaller::run();
		foreach ( $this->blogs as $id ) {
			$this->on(
				$id,
				function () {
					wp_cache_flush();
					$this->assertSame( array(), $this->existing_tables() );
					$this->assertSame( array(), $this->module_options() );
				}
			);
		}
		$this->assertSame( array(), Uninstaller::last_report()['incomplete'] );
		$this->assertFalse( get_site_option( Options::SITE_UNINSTALL_INCOMPLETE ) );
	}

	public function test_mixed_flags() {
		list( $a, $b ) = $this->blogs;
		$this->on( $a, function () { update_option( Options::DELETE_DATA, '0', false ); } );
		$this->on( $b, function () { update_option( Options::DELETE_DATA, '1', false ); } );
		Uninstaller::run();
		$this->on(
			$a,
			function () {
				wp_cache_flush();
				$this->assertCount( 10, $this->existing_tables() );
				$this->assertNotFalse( get_option( Options::SETTINGS ) );
				$this->assertFalse( get_option( Options::PROVIDER_KEYS ) );
				$this->assertFalse( get_option( Options::CONSENT ) );
			}
		);
		$this->on(
			$b,
			function () {
				wp_cache_flush();
				$this->assertSame( array(), $this->existing_tables() );
				$this->assertSame( array(), $this->module_options() );
			}
		);
	}
}
