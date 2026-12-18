<?php
namespace BuddyBot\Advisor\Tests\Integration;

use BuddyBot\Advisor\Cli\Commands;
use BuddyBot\Advisor\Storage\Migrator;
use BuddyBot\Advisor\Storage\Options;
use BuddyBot\Advisor\Storage\Schema;

/**
 * WP-CLI classes are not loaded under PHPUnit: the command logic is tested through status_data();
 * the real `wp dpwap-ai status|install|purge` commands are run manually (build-state WP-03 step 10).
 */
class CliCommandsTest extends RealTablesTestCase {

	public function test_status_creates_nothing_and_reports_after_install() {
		$s = Commands::status_data();
		$this->assertSame( 'no', $s['installed'] );
		$this->assertCount( 10, $s['missing_tables'] );
		$this->assertSame( array(), $this->existing_tables() );
		$this->assertSame( array(), $this->module_options() );

		$this->assertTrue( Migrator::ensure() );
		update_option( Options::CONSENT, array( 'version' => 2, 'granted_gmt' => '2026-12-13 10:00:00', 'granted_by' => 1, 'scopes' => array( 'titles' ) ), false );
		update_option( Options::PROVIDER_KEYS, 'dpwap1:secret-value', false );
		$s = Commands::status_data();
		$this->assertSame( Schema::VERSION, $s['schema_installed'] );
		$this->assertSame( array(), $s['missing_tables'] );
		$this->assertSame( 0, $s['rows']['runs'] );
		$this->assertSame( 'yes (version 2, 2026-12-13 10:00:00)', $s['consent'] );
		$this->assertSame( 'yes', $s['secrets'][ Options::PROVIDER_KEYS ] );
		$this->assertSame( 'no', $s['secrets'][ Options::GOOGLE_SA ] );
		$this->assertStringNotContainsString( 'secret-value', wp_json_encode( $s ) );
		$this->assertStringNotContainsString( 'titles', wp_json_encode( $s ) );
	}

	/**
	 * `wp dpwap-ai secrets status` data: ids and statuses only, never values.
	 */
	public function test_secrets_status_data() {
		$data = Commands::secrets_status_data();
		$this->assertSame( array_fill_keys( \BuddyBot\Advisor\Support\Secret_Store::IDS, 'missing' ), $data );
		( new \BuddyBot\Advisor\Support\Secret_Store() )->set( 'provider:openai', 'sk-TEST-cli-0000000000000001' );
		$data = Commands::secrets_status_data();
		$this->assertSame( 'stored', $data['provider:openai'] );
		$this->assertStringNotContainsString( 'sk-TEST', wp_json_encode( $data ) );
	}
}
