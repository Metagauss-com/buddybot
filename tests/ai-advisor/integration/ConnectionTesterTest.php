<?php
namespace BuddyBot\Advisor\Tests\Integration;

require_once __DIR__ . '/ProviderTestCase.php';
require_once dirname( __DIR__ ) . '/Doubles/AdapterKit.php';
require_once dirname( __DIR__ ) . '/Doubles/FakeWpAiClientBuilder.php';

use BuddyBot\Advisor\Http\ConsentGate;
use BuddyBot\Advisor\Providers\Anthropic_Provider;
use BuddyBot\Advisor\Providers\Catalogue;
use BuddyBot\Advisor\Providers\Connection_Tester;
use BuddyBot\Advisor\Providers\OpenAI_Provider;
use BuddyBot\Advisor\Providers\Provider_Registry;
use BuddyBot\Advisor\Support\Secret_Store;
use BuddyBot\Advisor\Providers\OpenAI_Compatible_Provider;
use BuddyBot\Advisor\Providers\WP_Client_Provider;
use BuddyBot\Advisor\Tests\Doubles\AdapterKit;
use BuddyBot\Advisor\Tests\Doubles\FakeWpAiClientBuilder;

/**
 * @covers-req AIP-080
 * @covers-req AIP-081
 * @covers-req AIP-082
 */
class ConnectionTesterTest extends ProviderTestCase {

	/** @var int */
	private $now;

	/** @var AdapterKit */
	private $kit;

	public function set_up() {
		parent::set_up();
		$this->now = strtotime( '2026-12-17 12:00:00 UTC' );
	}

	public static function models( array $ids, $more = false ) {
		return array(
			'http' => array(
				'status'  => 200,
				'headers' => array( 'request-id' => 'req_TEST0009' ),
				'body'    => array(
					'data'     => array_map(
						function ( $id ) {
							return array(
								'type' => 'model',
								'id'   => $id,
							);
						},
						$ids
					),
					'has_more' => $more,
				),
			),
		);
	}

	private function tester( $id, array $items, array $options = array() ) {
		$this->kit = new AdapterKit( $id, $items, $options );
		$kit       = $this->kit;
		add_filter(
			'dpwap_ai_providers',
			function ( $p ) use ( $id ) {
				$p[ $id ] = AdapterKit::CLASSES[ $id ];
				return $p;
			}
		);
		$registry = new Provider_Registry(
			new Catalogue(),
			function () use ( $kit ) {
				return $kit->provider;
			}
		);
		return new Connection_Tester(
			$registry,
			new Secret_Store(),
			$kit->transport,
			new Catalogue(),
			function () {
				return $this->now;
			}
		);
	}

	private function statuses( array $checks ) {
		$out = array();
		foreach ( $checks as $c ) {
			$out[ $c->id ] = $c->status;
		}
		return $out;
	}

	public function test_all_pass_in_order_without_generate() {
		$t      = $this->tester( 'anthropic', array( self::models( array( 'claude-haiku-5-5', 'claude-sonnet-5-5', 'claude-opus-5-5' ) ) ) );
		$checks = $t->run( 'anthropic' );
		$this->assertSame(
			array(
				'key_present'      => 'pass',
				'auth'             => 'pass',
				'models_available' => 'pass',
				'generate'         => 'skip',
				'schema_mode'      => 'skip',
				'region_hint'      => 'warn',
			),
			$this->statuses( $checks )
		);
		$this->assertCount( 1, $this->kit->calls, 'only the model list; generate false makes no complete()' );
		$this->assertSame( 'https://api.anthropic.com/v1/models?limit=1000', $this->kit->calls[0][0] );
		$this->assertSame( 'GET', $this->kit->calls[0][1]['method'] );
		$this->assertTrue( Connection_Tester::summary( $checks )['ok'] );
		$this->assertSame( 0, (int) $GLOBALS['wpdb']->get_var( "SELECT COUNT(*) FROM {$this->repo->table()}" ) );
	}

	public function test_401_fails_auth_and_skips_the_rest() {
		$fx     = json_decode( file_get_contents( dirname( __DIR__ ) . '/fixtures/ai/anthropic/401.json' ), true );
		$checks = $this->tester( 'anthropic', array( AdapterKit::item( $fx ) ) )->run( 'anthropic', true );
		$this->assertSame( 'fail', $checks[1]->status );
		$this->assertSame( 'AI-AIP-002', $checks[1]->code );
		$this->assertSame( array( 'skip', 'skip', 'skip' ), array( $checks[2]->status, $checks[3]->status, $checks[4]->status ) );
		$this->assertSame( 'AI-AIP-002', Connection_Tester::summary( $checks )['code'] );
	}

	public function test_bad_version_surfaces_raw_code() {
		$fx     = json_decode( file_get_contents( dirname( __DIR__ ) . '/fixtures/ai/anthropic/400_bad_version.json' ), true );
		$checks = $this->tester( 'anthropic', array( AdapterKit::item( $fx ) ) )->run( 'anthropic' );
		$this->assertSame( 'fail', $checks[1]->status );
		$this->assertSame( 'bad_version', $checks[1]->data['raw_code'] );
	}

	public function test_missing_tier_model_warns_with_replacement_and_partial() {
		$checks = $this->tester( 'openai', array( self::models( array( 'gpt-6-luna' ), true ) ) )->run( 'openai' );
		$m      = $checks[2];
		$this->assertSame( 'warn', $m->status );
		$this->assertSame( 'AI-AIP-008', $m->code );
		$this->assertSame( array( 'gpt-6.2-sol' ), $m->data['missing'] );
		$this->assertArrayHasKey( 'gpt-6.2-sol', $m->data['replacement'] );
		$this->assertTrue( $m->data['partial'] );
		$this->assertSame( 'skip', $checks[5]->status, 'openai has no region hint' );
		$this->assertTrue( Connection_Tester::summary( $checks )['ok'] );
	}

	public function test_key_missing_fails_without_network() {
		$checks = $this->tester( 'openai', array( self::models( array() ) ), array( 'configured' => false ) )->run( 'openai' );
		$this->assertSame( 'fail', $checks[0]->status );
		$this->assertSame( 'AI-AIP-001', $checks[0]->code );
		$this->assertSame( array(), $this->kit->calls );
	}

	public function test_not_consented_fails_auth_without_network() {
		ConsentGate::revoke( 1 );
		$checks = $this->tester( 'anthropic', array( self::models( array() ) ) )->run( 'anthropic' );
		$this->assertSame( 'fail', $checks[1]->status );
		$this->assertSame( 'AI-RUN-008', $checks[1]->code );
		$this->assertSame( array(), $this->kit->calls );
	}

	public function test_generate_runs_one_ledgered_test_call() {
		$ok     = json_decode( file_get_contents( dirname( __DIR__ ) . '/fixtures/ai/anthropic/success.json' ), true );
		$t      = $this->tester( 'anthropic', array( self::models( array( 'claude-haiku-5-5', 'claude-sonnet-5-5' ) ), AdapterKit::item( $ok ) ) );
		$checks = $t->run( 'anthropic', true );
		$this->assertSame( 'pass', $checks[3]->status, wp_json_encode( $checks[3]->to_array() ) );
		$this->assertCount( 2, $this->kit->calls );
		$body = $this->kit->body( 1 );
		$this->assertSame( 32, $body['max_tokens'] );
		$this->assertSame( 'claude-haiku-5-5', $body['model'] );
		$rows = $GLOBALS['wpdb']->get_results( "SELECT purpose, status FROM {$this->repo->table()}", ARRAY_A );
		$this->assertSame(
			array(
				array(
					'purpose' => 'test',
					'status'  => 'settled',
				),
			),
			$rows
		);
	}

	public function test_result_cached_ten_minutes_without_secrets_or_text() {
		$ok = json_decode( file_get_contents( dirname( __DIR__ ) . '/fixtures/ai/anthropic/success.json' ), true );
		$t  = $this->tester( 'anthropic', array( self::models( array( 'claude-haiku-5-5', 'claude-sonnet-5-5' ) ), AdapterKit::item( $ok ) ) );
		$t->run( 'anthropic', true );
		$cached = $t->cached( 'anthropic' );
		$this->assertSame( '2026-12-17 12:00:00', $cached['checked_gmt'] );
		$this->assertCount( 6, $cached['checks'] );
		$json = wp_json_encode( get_transient( 'dpwap_ai_conn_test_anthropic' ) );
		$this->assertStringNotContainsString( AdapterKit::KEYS['anthropic'], $json );
		$this->assertStringNotContainsString( 'Return ok true', $json );
		$this->assertStringNotContainsString( '"note":"fine"', $json );
		$this->assertStringNotContainsString( '"ids"', $json );
		$this->now += 599;
		$this->assertNotNull( $t->cached( 'anthropic' ) );
		$this->now += 1;
		$this->assertNull( $t->cached( 'anthropic' ) );
	}

	public function test_cost_from_catalogue() {
		$c = $this->tester( 'anthropic', array() )->test_cost( 'anthropic' );
		$this->assertTrue( $c['price_known'] );
		$this->assertGreaterThan( 0, $c['micros'] );
		$this->assertSame( 'usd_micros', $c['unit'] );
	}

	/**
	 * @covers-req AIP-080
	 */
	public function test_gemini_model_list_prefix_and_free_tier_hint() {
		$list   = array(
			'http' => array(
				'status'  => 200,
				'headers' => array(),
				'body'    => array(
					'models' => array(
						array( 'name' => 'models/gemini-3.5-flash-lite' ),
						array( 'name' => 'models/gemini-4-hydrogen' ),
					),
				),
			),
		);
		$checks = $this->tester( 'gemini', array( $list ) )->run( 'gemini' );
		$st     = $this->statuses( $checks );
		$this->assertSame( 'pass', $st['auth'] );
		$this->assertSame( 'pass', $st['models_available'] );
		$this->assertSame( 'skip', $st['schema_mode'] );
		$this->assertSame( 'warn', $st['region_hint'] );
		$this->assertSame( 'gemini_free_tier', $checks[5]->data['note'] );
	}

	public function test_compat_model_list_404_is_skip_and_host_hint() {
		$checks = $this->tester(
			'compat',
			array(
				array(
					'http' => array(
						'status'  => 404,
						'headers' => array(),
						'body'    => '{"error":{"message":"Not found","type":"invalid_request_error","code":null}}',
					),
				),
			)
		)->run( 'compat' );
		$st     = $this->statuses( $checks );
		$this->assertSame( 'skip', $st['auth'] );
		$this->assertSame( 'skip', $st['models_available'] );
		$this->assertSame( 'warn', $st['region_hint'] );
		$this->assertSame( '8.8.8.8', $checks[5]->data['host'] );
		$this->assertTrue( Connection_Tester::summary( $checks )['ok'] );
	}

	public function test_compat_schema_mode_reports_the_mode_that_worked() {
		$fx     = json_decode( file_get_contents( dirname( __DIR__ ) . '/fixtures/ai/compat/downgrade_json_schema_to_json_object.json' ), true );
		$items  = array_merge( array( self::models( array( 'test-compat-model' ) ) ), AdapterKit::items( $fx ) );
		$checks = $this->tester( 'compat', $items )->run( 'compat', true );
		$st     = $this->statuses( $checks );
		$this->assertSame( 'pass', $st['generate'], wp_json_encode( $checks[3]->to_array() ) );
		$this->assertSame( 'pass', $st['schema_mode'] );
		$this->assertSame( 'json_object', $checks[4]->data['mode'] );
		$this->assertSame( 'json_object', OpenAI_Compatible_Provider::settings()['schema_mode'] );
	}

	public function test_compat_local_server_needs_no_key() {
		$checks = $this->tester(
			'compat',
			array( self::models( array( 'test-compat-model' ) ) ),
			array(
				'keyless' => true,
				'compat'  => array(
					'base_url'     => 'http://127.0.0.1:11434/v1',
					'local_server' => true,
				),
			)
		)->run( 'compat' );
		$st     = $this->statuses( $checks );
		$this->assertSame( 'pass', $st['key_present'] );
		$this->assertSame( 'local', $checks[0]->data['source'] );
		$this->assertSame( 'pass', $st['auth'] );
		$this->assertArrayNotHasKey( 'Authorization', $this->kit->calls[0][1]['headers'] );
		$this->assertSame( 'skip', $st['region_hint'] );
	}

	public function test_wp_client_supported_and_model_hint() {
		list( $p ) = FakeWpAiClientBuilder::provider( array( 'supported' => true ) );
		add_filter(
			'dpwap_ai_providers',
			function ( $list ) {
				$list['wp_client'] = WP_Client_Provider::class;
				return $list;
			}
		);
		$kit    = new AdapterKit( 'openai', array() );
		$tester = new Connection_Tester(
			new Provider_Registry(
				new Catalogue(),
				function () use ( $p ) {
					return $p;
				}
			),
			new Secret_Store(),
			$kit->transport,
			new Catalogue()
		);
		$checks = $tester->run( 'wp_client' );
		$st     = $this->statuses( $checks );
		$this->assertSame( 'pass', $st['key_present'] );
		$this->assertSame( 'supported', $checks[0]->data['source'] );
		$this->assertSame( 'pass', $st['auth'] );
		$this->assertSame( 'warn', $st['region_hint'] );
		$this->assertSame( 'model_chosen_by_wordpress', $checks[5]->data['note'] );
		$this->assertCount( 0, $kit->calls );
	}
}
