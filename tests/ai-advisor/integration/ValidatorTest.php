<?php
namespace BuddyBot\Advisor\Tests\Integration;

require_once dirname( __DIR__ ) . '/unit/SchemaValidatorTest.php';

use BuddyBot\Advisor\Pipeline\Repair;
use BuddyBot\Advisor\Pipeline\Validation_Outcome;
use BuddyBot\Advisor\Pipeline\Validator;
use BuddyBot\Advisor\Providers\Errors;
use BuddyBot\Advisor\Providers\Request;
use BuddyBot\Advisor\Providers\Result;
use BuddyBot\Advisor\Tests\Unit\SchemaValidatorTest;

/**
 * Validator outcomes and the repair request.
 *
 * @covers-req PIP-020
 * @covers-req PIP-021
 * @covers-req PIP-022
 * @covers-req TST-113
 */
class ValidatorTest extends \WP_UnitTestCase {

	private function result( $json, $finish = 'complete' ) {
		$r                = new Result();
		$r->json          = $json;
		$r->finish_reason = $finish;
		return $r;
	}

	public function test_outcomes() {
		$v    = new Validator();
		$good = SchemaValidatorTest::digest();
		$good['summary'] = '<b>Bold</b> summary';
		$o    = $v->check( 'digest', $this->result( $good ) );
		$this->assertSame( Validation_Outcome::ACCEPT, $o->kind() );
		$this->assertSame( 'Bold summary', $o->data()['summary'] );
		$bad                  = $good;
		$bad['search_intent'] = 'nope';
		$this->assertSame( Validation_Outcome::REPAIR, $v->check( 'digest', $this->result( $bad ) )->kind() );
		$f = $v->check( 'digest', $this->result( $bad ), array( 'repaired' => true ) );
		$this->assertSame( array( Validation_Outcome::FAIL, 'dpwap_ai_validation_failed' ), array( $f->kind(), $f->code() ) );
		$this->assertNotEmpty( $f->errors() );
		$this->assertSame( Validation_Outcome::TRUNCATION_RETRY, $v->check( 'digest', Errors::make( Errors::TRUNCATED, 'anthropic' ) )->kind() );
		$this->assertSame( Validation_Outcome::FAIL, $v->check( 'digest', Errors::make( Errors::TRUNCATED, 'anthropic' ), array( 'truncation_retried' => true ) )->kind() );
		foreach ( array( Errors::REFUSAL, Errors::FILTERED ) as $code ) {
			$o = $v->check( 'digest', Errors::make( $code, 'anthropic' ) );
			$this->assertSame( array( Validation_Outcome::FAIL, $code ), array( $o->kind(), $o->code() ) );
		}
		$this->assertSame( Validation_Outcome::FAIL, $v->check( 'digest', $this->result( $good, 'refusal' ) )->kind() );
		$this->assertSame( Validation_Outcome::REPAIR, $v->check( 'digest', Errors::make( Errors::JSON_INVALID, 'anthropic' ) )->kind() );
		foreach ( array( Errors::RATE_LIMIT, Errors::BUDGET_EXCEEDED, Errors::NOT_CONSENTED ) as $code ) {
			$e = Errors::make( $code, 'anthropic' );
			$o = $v->check( 'digest', $e );
			$this->assertSame( Validation_Outcome::TRANSIENT, $o->kind() );
			$this->assertSame( $e, $o->error() );
		}
	}

	public function test_semantic_hook() {
		$v = new Validator();
		$v->register_semantic(
			'digest',
			function ( $data ) {
				return array( 'data' => $data, 'errors' => '' === $data['primary_keyword'] ? array( Validator::error( '$.primary_keyword', 'required', '' ) ) : array() );
			}
		);
		$d                    = SchemaValidatorTest::digest();
		$d['primary_keyword'] = '';
		$this->assertSame( Validation_Outcome::REPAIR, $v->check( 'digest', $this->result( $d ) )->kind() );
	}

	public function test_repair_request() {
		$r                 = new Request();
		$r->system         = 'SYS';
		$r->user_blocks    = array( array( 'label' => 'POST_TITLE', 'text' => 'T', 'post_id' => 3 ) );
		$r->attempt        = 1;
		$errors            = array();
		for ( $i = 0; $i < 12; $i++ ) {
			$errors[] = array( 'path' => '$.x' . $i, 'rule' => 'enum', 'value' => str_repeat( 'v', 200 ) );
		}
		$rep = Repair::request( $r, $errors );
		$this->assertSame( 'SYS', $rep->system );
		$this->assertSame( 'repair', $rep->purpose_kind );
		$this->assertSame( 2, $rep->attempt );
		$this->assertCount( 1, $r->user_blocks, 'original untouched' );
		$this->assertSame( $r->user_blocks[0], $rep->user_blocks[0] );
		$this->assertSame( array( 'VALIDATION_ERRORS', false ), array( $rep->user_blocks[1]['label'], $rep->user_blocks[1]['untrusted'] ) );
		$rows = json_decode( $rep->user_blocks[1]['text'], true );
		$this->assertCount( 10, $rows );
		$this->assertSame( 80, mb_strlen( $rows[0]['value'] ) );
		$this->assertStringStartsWith( 'REPAIR REQUEST.', $rep->user_blocks[2]['text'] );
		$this->assertCount( 3, $rep->user_blocks );
	}
}
