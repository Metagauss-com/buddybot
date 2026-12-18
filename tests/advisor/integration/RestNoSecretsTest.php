<?php
namespace BuddyBot\Advisor\Tests\Integration;

require_once __DIR__ . '/RestTestCase.php';

use BuddyBot\Advisor\Tests\Doubles\ApplyKit;

/**
 * No secret, consent record, prompt or provider internals in any WP-17a response (NFR-001..010).
 *
 * @covers-req NFR-001
 * @covers-req JOB-301
 */
class RestNoSecretsTest extends RestTestCase {

	const PATTERN = '/sk-[A-Za-z0-9_-]{6,}|AIza[0-9A-Za-z_-]{10,}|-----BEGIN|"(granted_by|payload_level|prompt|prompt_version|provider|model|tokens_in|tokens_out|cost_micros|undo_snapshot|input_hash|system)"\s*:|<\|(system|im_start)\|>|SYSTEM PROMPT/i';

	public function test_responses_carry_no_secrets_or_prompts() {
		update_option( 'bbai_consent', array( 'granted_by' => $this->admin, 'payload_level' => 'excerpts' ) );
		list( $pid, $id ) = $this->simple( array(), array( 'over' => array( 'provider' => 'openai', 'model' => 'gpt-x', 'prompt_version' => 'edit.v1', 'cost_micros' => 77 ) ) );
		list( , $id2 )    = $this->simple();
		$task             = ApplyKit::plain( 'manual_task' );
		$bodies           = array();
		$calls            = array(
			array( 'GET', '/suggestions', null ),
			array( 'GET', '/suggestions/' . $id, null ),
			array( 'GET', '/suggestions/' . $id . '/preview', null ),
			array( 'PATCH', '/suggestions/' . $id, array( 'op_decisions' => array() ) ),
			array( 'POST', '/suggestions/' . $id . '/apply', array( 'base_hash' => $this->hash( $id ), 'accept_ops' => array( 'op1' ) ) ),
			array( 'POST', '/suggestions/' . $id . '/undo', array( 'confirm' => true ) ),
			array( 'POST', '/suggestions/' . $id2 . '/discard', array( 'mode' => 'idea' ) ),
			array( 'POST', '/suggestions/bulk-discard', array( 'ids' => array( $id2 ), 'mode' => 'idea' ) ),
			array( 'POST', '/suggestions/' . $id2 . '/regenerate', array() ),
			array( 'POST', '/suggestions/' . $task . '/task-done', array( 'done' => true ) ),
			array( 'POST', '/suggestions/' . $id . '/refine', array() ),
			array( 'POST', '/suggestions/' . $id . '/apply', array( 'base_hash' => 'x', 'accept_ops' => array() ) ),
		);
		foreach ( $calls as list( $method, $path, $body ) ) {
			$res      = $this->req( $method, $path, $body );
			$json     = (string) wp_json_encode( $res->get_data() );
			$bodies[] = $json;
			$this->assertDoesNotMatchRegularExpression( self::PATTERN, $json, "$method $path" );
			$this->assertStringNotContainsString( 'gpt-x', $json, "$method $path" );
			$this->assertStringNotContainsString( 'edit.v1', $json, "$method $path" );
		}
		$this->assertCount( count( $calls ), $bodies );
		$this->assertGreaterThan( 0, $pid );
	}
}
