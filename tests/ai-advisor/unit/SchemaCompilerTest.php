<?php
namespace BuddyBot\Advisor\Tests\Unit;

use Yoast\PHPUnitPolyfills\TestCases\TestCase;
use BuddyBot\Advisor\Providers\Schema_Compiler;

/**
 * @covers-req AIP-040
 * @covers-req PIP-020
 */
class SchemaCompilerTest extends TestCase {

	private function fixture( $name ) {
		return json_decode( file_get_contents( dirname( __DIR__ ) . '/fixtures/ai/schemas/' . $name . '.json' ), true );
	}

	private function obj( array $props ) {
		return array(
			'type'                 => 'object',
			'additionalProperties' => false,
			'required'             => array_keys( $props ),
			'properties'           => $props,
		);
	}

	public function test_conforming_fixtures_pass() {
		foreach ( array( 'dpwap_digest_v1', 'dpwap_conn_test_v1' ) as $name ) {
			$s = $this->fixture( $name );
			$this->assertSame( array(), Schema_Compiler::check_subset( $s ), $name );
			$this->assertSame( $s, Schema_Compiler::for_provider( $s, 'anthropic' ), $name );
			$this->assertSame( $s, Schema_Compiler::for_provider( $s, 'openai' ), $name );
		}
	}

	public function violations() {
		$base = array( 'a' => array( 'type' => 'string' ) );
		$deep = array( 'type' => 'string' );
		for ( $i = 0; $i < 5; $i++ ) {
			$deep = array(
				'type'                 => 'object',
				'additionalProperties' => false,
				'required'             => array( 'n' ),
				'properties'           => array( 'n' => $deep ),
			);
		}
		$no_ap = $this->obj( $base );
		unset( $no_ap['additionalProperties'] );
		$partial                    = $this->obj( $base + array( 'b' => array( 'type' => 'string' ) ) );
		$partial['required']        = array( 'a' );
		$reordered                  = $this->obj( $base + array( 'b' => array( 'type' => 'string' ) ) );
		$reordered['required']      = array( 'b', 'a' );
		return array(
			'missing additionalProperties' => array( $no_ap, '$: additionalProperties must be false' ),
			'partial required'             => array( $partial, '$: required must list every property in order' ),
			'required out of order'        => array( $reordered, '$: required must list every property in order' ),
			'oneOf'                        => array( $this->obj( array( 'a' => array( 'oneOf' => array( array( 'type' => 'string' ) ) ) ) ), '$.a: keyword oneOf not allowed' ),
			'ref'                          => array( $this->obj( array( 'a' => array( '$ref' => '#/x' ) ) ), '$.a: keyword $ref not allowed' ),
			'depth 6'                      => array( $this->obj( array( 'top' => $deep ) ), '$.top.n.n.n.n: depth over 5' ),
			'minItems 2'                   => array(
				$this->obj(
					array(
						'a' => array(
							'type'     => 'array',
							'minItems' => 2,
							'items'    => array( 'type' => 'string' ),
						),
					)
				),
				'$.a: minItems must be 0 or 1',
			),
			'root not object'              => array( array( 'type' => 'string' ), '$: root must be an object' ),
			'bad anyOf'                    => array( $this->obj( array( 'a' => array( 'anyOf' => array( array( 'type' => 'string' ), array( 'type' => 'integer' ) ) ) ) ), '$.a: anyOf only as [ {type:X}, {type:null} ]' ),
		);
	}

	/**
	 * @dataProvider violations
	 */
	public function test_violation_reported_with_path( $schema, $expected ) {
		$v = Schema_Compiler::check_subset( $schema );
		$this->assertContains( $expected, $v, implode( ' | ', $v ) );
		$err = Schema_Compiler::for_provider( $schema, 'openai' );
		$this->assertInstanceOf( \WP_Error::class, $err );
		$this->assertSame( 'dpwap_ai_bad_request', $err->get_error_code() );
		$this->assertContains( $expected, $err->get_error_data()['violations'] );
	}

	public function test_nullable_patterns_allowed() {
		$s = $this->obj(
			array(
				'a' => array( 'anyOf' => array( array( 'type' => 'string' ), array( 'type' => 'null' ) ) ),
				'b' => array( 'type' => array( 'integer', 'null' ) ),
			)
		);
		$this->assertSame( array(), Schema_Compiler::check_subset( $s ) );
	}

	public function test_php_only_keys_stripped_at_every_depth_and_order_kept() {
		$s = $this->obj(
			array(
				'z'    => array(
					'type'  => 'string',
					'x-max' => 120,
				),
				'list' => array(
					'type'  => 'array',
					'x-min' => 0,
					'x-max' => 8,
					'items' => $this->obj(
						array(
							'q' => array(
								'type'  => 'string',
								'x-max' => 60,
							),
						)
					),
				),
				'a'    => array( 'type' => 'boolean' ),
			)
		);
		$out  = Schema_Compiler::for_provider( $s, 'anthropic' );
		$json = wp_json_encode( $out );
		$this->assertStringNotContainsString( 'x-max', $json );
		$this->assertStringNotContainsString( 'x-min', $json );
		$this->assertSame( array( 'z', 'list', 'a' ), array_keys( $out['properties'] ) );
		$this->assertSame( array( 'z', 'list', 'a' ), $out['required'] );
		$this->assertSame( array( 'type', 'additionalProperties', 'required', 'properties' ), array_keys( $out ) );
	}

	public function test_deterministic_and_unknown_provider_same_subset() {
		$s = $this->fixture( 'dpwap_digest_v1' );
		$a = wp_json_encode( Schema_Compiler::for_provider( $s, 'anthropic' ) );
		$b = wp_json_encode( Schema_Compiler::for_provider( $s, 'anthropic' ) );
		$this->assertSame( $a, $b );
		$this->assertSame( $a, wp_json_encode( Schema_Compiler::for_provider( $s, 'compat' ) ) );
	}
}
