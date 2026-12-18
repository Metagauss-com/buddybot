<?php
namespace BuddyBot\Advisor\Tests\Unit;

use BuddyBot\Advisor\Ops\OpSchema;
use Yoast\PHPUnitPolyfills\TestCases\TestCase;

/**
 * @covers-req SUG-020
 * @covers-req SUG-021
 * @covers-req SUG-022
 * @covers-req SUG-023
 * @covers-req SUG-026
 * @covers-req AC-07-B
 */
class OpSchemaTest extends TestCase {

	private function op( $kind, array $over = array() ) {
		return $over + array(
			'op'         => $kind,
			'path'       => '1',
			'hash'       => 'abcdef012345',
			'new_html'   => '<p>New text.</p>',
			'meta_field' => 'none',
			'new_value'  => '',
		);
	}

	public function test_supported_and_unsupported() {
		foreach ( array( 'replace_block', 'insert_after', 'delete_block' ) as $k ) {
			$this->assertSame( 'ok', OpSchema::support( $this->op( $k ) ), $k );
		}
		$this->assertSame( 'ok', OpSchema::support( $this->op( 'update_meta', array( 'meta_field' => 'excerpt' ) ) ) );
		foreach ( array( 'seo_title', 'meta_description' ) as $f ) {
			$this->assertSame( 'unsupported', OpSchema::support( $this->op( 'update_meta', array( 'meta_field' => $f ) ) ), $f );
		}
		foreach ( array( 'update_slug', 'update_seo_title', 'update_meta_description', 'update_focus_keyphrase', 'add_internal_link', 'update_image_alt', 'update_taxonomy_suggestion' ) as $k ) {
			$this->assertSame( 'unsupported', OpSchema::support( $this->op( $k ) ), $k );
		}
	}

	public function test_valid_payload_and_limits() {
		$ok = array( 'ops' => array( $this->op( 'replace_block' ), $this->op( 'update_meta', array( 'meta_field' => 'excerpt', 'new_value' => 'Short.' ) ), $this->op( 'insert_after', array( 'path' => '', 'hash' => '' ) ) ) );
		$this->assertSame( array(), OpSchema::validate( $ok, 'edit_existing' ) );
		$this->assertSame( array( 'no_ops' ), OpSchema::validate( array( 'ops' => array() ), 'edit_existing' ) );
		$this->assertSame( array(), OpSchema::validate( array( 'post' => array() ), 'new_post' ) );
		$many = array( 'ops' => array_fill( 0, 13, $this->op( 'delete_block' ) ) );
		$this->assertContains( 'too_many_ops', OpSchema::validate( $many, 'edit_existing' ) );
		$this->assertSame( array(), OpSchema::validate( array( 'ops' => array_fill( 0, 12, $this->op( 'delete_block' ) ) ), 'edit_existing' ) );
	}

	public function test_unknown_op_fields_and_depends_on() {
		$this->assertSame( array( 'unknown_op:op1' ), OpSchema::validate( array( 'ops' => array( $this->op( 'rewrite_everything' ) ) ), 'edit_existing' ) );
		$this->assertSame( array( 'fields:op1' ), OpSchema::validate( array( 'ops' => array( $this->op( 'replace_block', array( 'hash' => 'zz' ) ) ) ), 'edit_existing' ) );
		$pair = array(
			'ops' => array(
				$this->op( 'replace_block', array( 'id' => 'a' ) ),
				$this->op( 'insert_after', array( 'id' => 'b', 'depends_on' => array( 'a' ) ) ),
			),
		);
		$this->assertSame( array(), OpSchema::validate( $pair, 'edit_existing' ) );
		$pair['ops'][1]['depends_on'] = array( 'missing' );
		$this->assertSame( array( 'depends_on:b' ), OpSchema::validate( $pair, 'edit_existing' ) );
	}
}
