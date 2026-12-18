<?php
namespace BuddyBot\Advisor\Tests\Unit;

use Yoast\PHPUnitPolyfills\TestCases\TestCase;
use BuddyBot\Advisor\Providers\Catalogue;
use BuddyBot\Advisor\Providers\Tiers;
use BuddyBot\Advisor\Storage\Options;

/**
 * @covers-req AIP-090
 * @covers-req AIP-091
 * @covers-req AIP-092
 * @covers-req AIP-093
 * @covers-req AIP-100
 */
class CatalogueTest extends TestCase {

	public function set_up() {
		parent::set_up();
		$GLOBALS['dpwap_test_options']        = array();
		$GLOBALS['dpwap_test_filter_returns'] = array();
		Catalogue::reset_cache();
	}

	public function tear_down() {
		$GLOBALS['dpwap_test_options']        = array();
		$GLOBALS['dpwap_test_filter_returns'] = array();
		parent::tear_down();
	}

	private function json() {
		return json_decode( file_get_contents( dirname( __DIR__, 3 ) . '/app/Advisor/Providers/data/model-catalogue.json' ), true, 32 );
	}

	public function test_bundled_json_valid_and_complete() {
		$j = $this->json();
		$this->assertCount( 12, $j['models'] );
		$this->assertMatchesRegularExpression( '/^\d{4}-\d{2}-\d{2}\.\d+$/', $j['catalogue_version'] );
		$c = new Catalogue();
		$this->assertCount( 12, $c->models() );
		$this->assertCount( 4, $c->models( 'anthropic' ) );
		$n = 0;
		foreach ( Tiers::PROFILES as $p ) {
			foreach ( array( 'anthropic', 'openai', 'gemini' ) as $prov ) {
				foreach ( Tiers::ALL as $t ) {
					$id = $c->tier_default( $p, $prov, $t );
					$this->assertNotNull( $id, "$p $prov $t" );
					$this->assertNotNull( $c->model( $prov, $id ), $id );
					++$n;
				}
			}
		}
		$this->assertSame( 27, $n );
		$this->assertNull( $c->tier_default( 'balanced', 'compat', 'draft' ) );
		foreach ( $j['models'] as $row ) {
			foreach ( array( 'price_in', 'price_out', 'price_cached_in' ) as $k ) {
				$this->assertIsInt( $row[ $k ], $row['id'] . ' ' . $k );
			}
			$this->assertStringContainsString( 'verified 2026-12-13', $row['notes'] );
		}
		$this->assertFalse( $c->model( 'anthropic', 'claude-fable-5-2' )->ui_offered );
		$this->assertSame( array( array( 'over_tokens' => 100000, 'price_in' => 500000, 'price_out' => 2500000 ) ), $c->model( 'anthropic', 'claude-haiku-5-5' )->price_steps );
		$this->assertNull( $c->model( 'gemini', 'gemini-4-carbon' )->price_batch_in_micros );
		$this->assertSame( 1000000, $c->model( 'anthropic', 'claude-sonnet-5-5' )->price_batch_in_micros );
	}

	public function test_layer_order() {
		$GLOBALS['dpwap_test_options'][ Options::CATALOGUE_REMOTE ] = array(
			'signature_ok' => true,
			'catalogue'    => array(
				'catalogue_version' => '2026-12-20.1',
				'models'            => array( array( 'provider' => 'anthropic', 'id' => 'claude-sonnet-5-5', 'price_in' => 111 ) ),
			),
		);
		$c = new Catalogue();
		$this->assertSame( '2026-12-20.1', $c->version() );
		$this->assertSame( 111, $c->model( 'anthropic', 'claude-sonnet-5-5' )->price_in_micros );
		$this->assertSame( 10000000, $c->model( 'anthropic', 'claude-sonnet-5-5' )->price_out_micros );

		$GLOBALS['dpwap_test_options'][ Options::CATALOGUE_REMOTE ]['signature_ok'] = 'yes';
		$this->assertSame( 2000000, ( new Catalogue() )->model( 'anthropic', 'claude-sonnet-5-5' )->price_in_micros );

		$GLOBALS['dpwap_test_options'][ Options::CATALOGUE_REMOTE ]['signature_ok'] = true;
		$GLOBALS['dpwap_test_options'][ Options::CATALOGUE_OVERRIDE ]               = array( array( 'provider' => 'anthropic', 'id' => 'claude-sonnet-5-5', 'price_in' => 222 ) );
		$this->assertSame( 222, ( new Catalogue() )->model( 'anthropic', 'claude-sonnet-5-5' )->price_in_micros );

		$GLOBALS['dpwap_test_filter_returns']['dpwap_ai_model_catalogue'] = function ( $cat ) {
			foreach ( $cat['models'] as $i => $row ) {
				if ( 'claude-sonnet-5-5' === $row['id'] ) {
					$cat['models'][ $i ]['price_in'] = 333;
				}
			}
			$cat['models'][] = array( 'provider' => 'compat', 'id' => 'local-1', 'price_in' => 1, 'price_out' => 1 );
			return $cat;
		};
		$c = new Catalogue();
		$this->assertSame( 333, $c->model( 'anthropic', 'claude-sonnet-5-5' )->price_in_micros );
		$this->assertNotNull( $c->model( 'compat', 'local-1' ) );
		$this->assertCount( 13, $c->models() );
	}

	public function test_malformed_layers_ignored_without_php_warning() {
		set_error_handler(
			function ( $no, $str ) {
				throw new \ErrorException( $str, 0, $no );
			}
		);
		try {
			$GLOBALS['dpwap_test_options'][ Options::CATALOGUE_REMOTE ]   = array( 'signature_ok' => true, 'catalogue' => 'garbage' );
			$GLOBALS['dpwap_test_options'][ Options::CATALOGUE_OVERRIDE ] = array( 'models' => 'nope' );
			$GLOBALS['dpwap_test_filter_returns']['dpwap_ai_model_catalogue'] = 42;
			$c = new Catalogue();
			$this->assertCount( 12, $c->models() );
			$this->assertSame( '2026-12-17.2', $c->version() );
			$c2 = new Catalogue( '/nonexistent/file.json' );
			$this->assertSame( array(), $c2->models() );
		} finally {
			restore_error_handler();
		}
	}

	public function test_resolution_order_and_synthetic() {
		$c = new Catalogue();
		$this->assertSame( 'claude-sonnet-5-5', $c->resolve( 'anthropic', 'draft' )->id );
		$this->assertSame( 'claude-opus-5-5', $c->resolve( 'anthropic', 'draft', 'premium' )->id );
		$this->assertSame( 'claude-haiku-5-5', $c->resolve( 'anthropic', 'analysis', 'economy' )->id );
		$GLOBALS['dpwap_test_options'][ Options::QUALITY_PROFILE ] = 'premium';
		$this->assertSame( 'gpt-6.3-astra', ( new Catalogue() )->resolve( 'openai', 'analysis' )->id );
		$GLOBALS['dpwap_test_options'][ Options::TIER_MODELS ] = array( 'openai' => array( 'analysis' => 'gpt-6-luna', 'draft' => 'my-new-model' ) );
		$c = new Catalogue();
		$this->assertSame( 'gpt-6-luna', $c->resolve( 'openai', 'analysis' )->id );
		$syn = $c->resolve( 'openai', 'draft' );
		$this->assertSame( 'my-new-model', $syn->id );
		$this->assertFalse( $syn->price_known );
		$this->assertNull( $syn->price_in_micros );
		$this->assertNull( $c->model( 'openai', 'my-new-model' ) );
		$this->assertNull( $c->resolve( 'compat', 'draft' ) );
	}

	public function test_cheaper_in_tier() {
		$c = new Catalogue();
		$this->assertSame( 'claude-sonnet-5-5', $c->cheaper_in_tier( 'anthropic', 'draft', 'claude-opus-5-5' )->id );
		$this->assertSame( 'gpt-6.2-sol', $c->cheaper_in_tier( 'openai', 'analysis', 'gpt-6.3-astra' )->id );
		$this->assertNull( $c->cheaper_in_tier( 'anthropic', 'draft', 'claude-sonnet-5-5' ) );
		$this->assertNull( $c->cheaper_in_tier( 'anthropic', 'triage', 'claude-sonnet-5-5' ) );
		// Draft never below mid: a filter making the balanced draft model cheap yields no target.
		$GLOBALS['dpwap_test_filter_returns']['dpwap_ai_model_catalogue'] = function ( $cat ) {
			$cat['tier_defaults']['balanced']['openai']['draft'] = 'gpt-6-luna';
			return $cat;
		};
		$this->assertNull( ( new Catalogue() )->cheaper_in_tier( 'openai', 'draft', 'gpt-6.3-astra' ) );
		$this->assertSame( 'gpt-6.2-sol', ( new Catalogue() )->cheaper_in_tier( 'openai', 'analysis', 'gpt-6.3-astra' )->id );
	}

	public function test_deprecation() {
		$GLOBALS['dpwap_test_options'][ Options::CATALOGUE_OVERRIDE ] = array(
			array( 'provider' => 'openai', 'id' => 'gpt-6.2-sol', 'deprecated_after' => '2027-01-31' ),
			array( 'provider' => 'openai', 'id' => 'gpt-5.4-mini', 'deprecated_after' => '2026-12-01' ),
		);
		$c   = new Catalogue();
		$now = strtotime( '2026-12-14 12:00:00 UTC' );
		$w   = $c->deprecation_warnings( 60, $now );
		$ids = array_column( $w, 'past', 'id' );
		$this->assertEquals( array( 'gpt-6.2-sol' => false, 'gpt-5.4-mini' => true ), $ids );
		$this->assertSame( array( 'gpt-5.4-mini' ), array_column( $c->deprecation_warnings( 10, $now ), 'id' ) );
		$this->assertTrue( $c->is_deprecated( $c->model( 'openai', 'gpt-5.4-mini' ), $now ) );
		$this->assertFalse( $c->is_deprecated( $c->model( 'openai', 'gpt-6.2-sol' ), $now ) );
		$this->assertFalse( $c->is_deprecated( $c->model( 'openai', 'gpt-6-luna' ), $now ) );
	}

	public function test_age_days() {
		$c = new Catalogue();
		$this->assertSame( 0, $c->age_days( strtotime( '2026-12-17 10:00:00 UTC' ) ) );
		$this->assertSame( 91, $c->age_days( strtotime( '2027-03-18 10:00:00 UTC' ) ) );
	}
}
