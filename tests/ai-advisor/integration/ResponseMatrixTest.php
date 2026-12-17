<?php
namespace DPWAP\AIAdvisor\Tests\Integration;

require_once __DIR__ . '/ProviderTestCase.php';
require_once dirname( __DIR__ ) . '/Doubles/AdapterKit.php';

use DPWAP\AIAdvisor\Providers\Request;
use DPWAP\AIAdvisor\Providers\Result;
use DPWAP\AIAdvisor\Tests\Doubles\AdapterKit;
use DPWAP\AIAdvisor\Tests\NetworkGuard;

/**
 * Response matrix over every recorded-shape adapter fixture (finish reason or error code,
 * retry_after, raw_code, request_id, usage mapping, answering model, attempts).
 *
 * @covers-req TST-012
 * @covers-req AIP-031
 * @covers-req AIP-032
 * @covers-req AIP-060
 * @covers-req AIP-061
 * @covers-req AIP-062
 */
class ResponseMatrixTest extends ProviderTestCase {

	public function cases() {
		$out = array();
		foreach ( array( 'anthropic', 'openai' ) as $id ) {
			foreach ( AdapterKit::fixtures( $id ) as $file ) {
				$out[ $id . ':' . basename( $file, '.json' ) ] = array( $id, $file );
			}
		}
		return $out;
	}

	/**
	 * @dataProvider cases
	 */
	public function test_fixture( $id, $file ) {
		$fx     = json_decode( file_get_contents( $file ), true );
		$kit    = new AdapterKit( $id, array( AdapterKit::item( $fx ) ) );
		$out    = $kit->provider->complete( Request::from_array( $fx['request'] ) );
		$expect = $fx['expect'];
		if ( isset( $expect['result'] ) ) {
			$e = $expect['result'];
			$this->assertInstanceOf( Result::class, $out );
			$this->assertSame( $e['finish_reason'], $out->finish_reason );
			$this->assertSame( $e['json'], $out->json );
			$this->assertSame( $e['request_id'], $out->request_id );
			$this->assertSame( $e['model'], $out->model );
			$this->assertSame( $id, $out->provider );
			$this->assertSame( $e['usage_input'], $out->usage->input );
			$this->assertSame( $e['usage_output'], $out->usage->output );
			$this->assertSame( $e['cached_read'] ?? 0, $out->usage->cached_read );
			$this->assertSame( $e['cache_write'] ?? 0, $out->usage->cache_write );
			$this->assertSame( $e['reasoning'] ?? 0, $out->usage->reasoning );
			$this->assertCount( 1, $kit->calls );
		} else {
			$this->assertInstanceOf( \WP_Error::class, $out, $file );
			$this->assertSame( $expect['error_code'], $out->get_error_code() );
			$data = $out->get_error_data();
			$this->assertSame( $id, $data['provider'] );
			if ( array_key_exists( 'retry_after', $expect ) ) {
				$this->assertSame( $expect['retry_after'], $data['retry_after'] );
			}
			if ( isset( $expect['raw_code'] ) ) {
				$this->assertSame( $expect['raw_code'], $data['raw_code'] );
			}
			if ( isset( $expect['request_id'] ) ) {
				$this->assertSame( $expect['request_id'], $data['request_id'] );
			}
			$this->assertCount( $expect['attempts'] ?? 1, $kit->calls );
			$this->assertStringNotContainsString( AdapterKit::KEYS[ $id ], wp_json_encode( $data ) );
		}
		$this->assertSame( array(), NetworkGuard::blocked_calls() );
	}
}
