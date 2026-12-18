<?php
namespace BuddyBot\Advisor\Tests\Integration;

require_once __DIR__ . '/LoggerIntegrationTestCase.php';

use BuddyBot\Advisor\Bootstrap;
use BuddyBot\Advisor\Diagnostics\BundleBuilder;
use BuddyBot\Advisor\Storage\Options;
use BuddyBot\Advisor\Support\Secret_Store;

/**
 * Runs against real WordPress (the builder reads core APIs); covers the unit cases of the prompt.
 *
 * @covers-req LOG-071
 * @covers-req LOG-072
 * @covers-req LOG-073
 * @covers-req TST-026
 * @covers-req AC-10-L
 */
class BundleBuilderTest extends LoggerIntegrationTestCase {

	const KEY = 'sk-ant-api03-TESTbundleKEYabcdefghijklmnopqrstuvWXYZ';

	private function builder() {
		return Bootstrap::container()->get( 'bundle' );
	}

	public function test_sections_secrets_and_hash() {
		$store = new Secret_Store();
		$this->assertSame( 'stored', $store->set( 'provider:anthropic', self::KEY )->status );
		$this->logger->error( 'Provider said {e}', array( 'code' => 'AI-AIP-002', 'e' => 'bad key ' . self::KEY . ' from jane.doe@example.org' ) );
		$this->logger->flush();
		$b      = $this->builder();
		$bundle = $b->build();
		foreach ( array( 'meta', 'environment', 'plugins', 'settings', 'connections', 'scheduler', 'storage', 'runs', 'ledger', 'suggestions_summary', 'limits', 'errors', 'log', 'checks' ) as $section ) {
			$this->assertArrayHasKey( $section, $bundle, $section );
		}
		$this->assertSame( array( 'available' => false ), $bundle['ledger'] );
		$this->assertSame( array( 'present' => true ), $bundle['settings']['keys_present']['provider:anthropic'] );
		$this->assertSame( array( 'present' => false ), $bundle['settings']['keys_present']['provider:openai'] );
		$this->assertSame( wp_parse_url( home_url(), PHP_URL_HOST ), $bundle['meta']['site_url_host'] );
		$this->assertStringNotContainsString( '/', $bundle['meta']['site_url_host'] );
		$this->assertSame( 1, $bundle['errors']['AI-AIP-002'] );
		$this->assertSame( 'AI-AIP-002', $bundle['log'][0]['code'] );
		$this->assertArrayHasKey( 'tables', $bundle['checks'] );

		$json = $b->to_json( $bundle );
		$this->assertStringNotContainsString( self::KEY, $json );
		$this->assertStringNotContainsString( substr( self::KEY, -4 ), $json, 'no key tail' );
		$this->assertStringNotContainsString( 'jane.doe', $json );
		$this->assertStringNotContainsString( 'TESTbundleKEY', $json );
		$data = json_decode( $json, true );
		$this->assertSame( 'passed', $data['redaction_check'] );
		$sha = $data['sha256'];
		unset( $data['sha256'] );
		$this->assertSame( hash( 'sha256', wp_json_encode( $data, BundleBuilder::JSON_FLAGS ) ), $sha );

		$summary = explode( "\n", $b->summary( $bundle ) );
		$this->assertCount( 15, $summary );
		$this->assertStringNotContainsString( self::KEY, implode( "\n", $summary ) );
	}

	public function test_planted_secret_aborts_with_ai_sys_009() {
		update_option( Options::SETTINGS, array( 'note' => 'leaked ' . self::KEY ), false );
		try {
			$this->builder()->build();
			$this->fail( 'bundle built' );
		} catch ( \RuntimeException $e ) {
			$this->assertSame( 'AI-SYS-009', $e->getMessage() );
		}
	}

	public function test_without_install_and_without_plugins() {
		\BuddyBot\Advisor\Storage\Schema::drop_all();
		delete_option( Options::DB_VERSION );
		$bundle = $this->builder()->build( array( 'plugins' => false ) );
		$this->assertSame( array( 'included' => false ), $bundle['plugins'] );
		$this->assertFalse( $bundle['storage']['installed'] );
		$this->assertSame( array(), $bundle['log'] );
	}
}
