<?php
namespace BuddyBot\Advisor\Tests\Integration;

use BuddyBot\Advisor\Http\ConsentGate;
use BuddyBot\Advisor\Storage\Options;
use BuddyBot\Advisor\Support\Secret_Store;

/**
 * TST-028 names `dpwap_ai_secret_*`; the SRS 03 option names are authoritative (A-04-14).
 *
 * @covers-req TST-028
 * @covers-req DAT-074
 * @covers-req NFR-012
 */
class SecretAutoloadTest extends RealTablesTestCase {

	public function test_secrets_and_consent_are_not_autoloaded_and_not_plaintext() {
		$store  = new Secret_Store();
		$values = array(
			'provider:anthropic' => 'sk-ant-TEST-integration-0000000001',
			'provider:openai'    => 'sk-TEST-integration-0000000002',
			'provider:gemini'    => 'AIzaTEST-integration-0000000003',
			'provider:compat'    => 'compat-TEST-integration-0000000004',
			'google:sa'          => '{"type":"service_account","private_key":"TEST-integration-pk"}',
			'google:relay'       => '{"relay":"TEST-integration-relay"}',
		);
		foreach ( $values as $id => $v ) {
			$this->assertTrue( $store->set( $id, $v )->ok, $id );
		}
		// Second write goes through update_option on an existing option.
		$this->assertTrue( $store->set( 'provider:anthropic', $values['provider:anthropic'] )->ok );
		ConsentGate::save( 1, array( 'anthropic' ), array( 'titles' ), 'titles_urls_metrics' );

		wp_cache_delete( 'alloptions', 'options' );
		$all = wp_load_alloptions();
		foreach ( array( Options::PROVIDER_KEYS, Options::GOOGLE_SA, Options::GOOGLE_RELAY, Options::CONSENT ) as $name ) {
			$this->assertArrayNotHasKey( $name, $all, $name . ' is autoloaded' );
		}

		global $wpdb;
		$rows = $wpdb->get_results( "SELECT option_name, option_value, autoload FROM {$wpdb->options} WHERE option_name LIKE 'dpwap\\_ai\\_%'", ARRAY_A );
		$this->assertNotEmpty( $rows );
		foreach ( $rows as $row ) {
			foreach ( $values as $v ) {
				$this->assertStringNotContainsString( $v, $row['option_value'], $row['option_name'] );
			}
			$this->assertStringNotContainsString( 'TEST-integration', $row['option_value'], $row['option_name'] );
			$this->assertContains( $row['autoload'], array( 'no', 'off' ), $row['option_name'] );
		}
		wp_cache_flush();
		foreach ( $values as $id => $v ) {
			$this->assertSame( $v, $store->get( $id ), $id );
			$this->assertSame( 'stored', $store->status( $id ) );
		}
	}
}
