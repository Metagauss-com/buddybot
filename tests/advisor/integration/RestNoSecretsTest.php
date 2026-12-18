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

	/**
	 * WP-17b routes: runs, settings, status and setup.
	 */
	public function test_wp17b_responses_carry_no_secrets_or_prompts() {
		\BuddyBot\Advisor\Bootstrap::container()->get( 'secrets' )->set( 'provider:openai', 'sk-test-NOSECRET123456' );
		update_option( 'bbai_consent', array( 'version' => 1, 'granted_gmt' => gmdate( 'Y-m-d H:i:s' ), 'granted_by' => $this->admin, 'providers' => array( 'openai' ), 'scopes' => array( 'titles' ), 'payload_level' => 'excerpts' ) );
		$run = ( new \BuddyBot\Advisor\Storage\Repository\RunRepository() )->create( array( 'trigger_type' => 'manual', 'mode' => 'analysis', 'stats_json' => array( 'plan' => array( 'prompt' => 'SYSTEM PROMPT' ) ), 'estimate_json' => array( 'models' => array( 'analysis' => 'gpt-x' ) ) ) );
		self::factory()->post->create( array( 'post_title' => 'Sample' ) );
		$calls = array(
			array( 'GET', '/runs', null ),
			array( 'GET', '/runs/active', null ),
			array( 'GET', '/runs/' . $run['id'], null ),
			array( 'POST', '/runs', array( 'mode' => 'dry_run' ) ),
			array( 'POST', '/runs/' . $run['id'] . '/pause', null ),
			array( 'GET', '/settings', null ),
			array( 'GET', '/settings/schema', null ),
			array( 'POST', '/settings', array( 'bbai_max_candidates' => 10 ) ),
			array( 'GET', '/status', null ),
			array( 'GET', '/budget', null ),
			array( 'GET', '/entitlements', null ),
			array( 'GET', '/onboarding', null ),
			array( 'GET', '/consent/preview', null ),
			array( 'POST', '/estimate', array() ),
			array( 'GET', '/insights', null ),
			array( 'GET', '/dashboard', null ),
			array( 'GET', '/connections', null ),
			array( 'GET', '/ui-state', null ),
		);
		foreach ( $calls as list( $method, $path, $body ) ) {
			$res  = $this->req( $method, $path, $body );
			$json = (string) wp_json_encode( $res->get_data() );
			$this->assertLessThan( 300, $res->get_status(), "$method $path" );
			// The connection list names each provider by id by design (status per provider); every other rule applies.
			$pattern = '/connections' === $path ? str_replace( '|provider|', '|', self::PATTERN ) : self::PATTERN;
			$this->assertDoesNotMatchRegularExpression( $pattern, $json, "$method $path" );
			$this->assertStringNotContainsString( 'NOSECRET', $json, "$method $path" );
			$this->assertStringNotContainsString( 'gpt-x', $json, "$method $path" );
		}
	}

	public function test_wp17c_responses_carry_no_secrets_or_prompts() {
		\BuddyBot\Advisor\Bootstrap::container()->get( 'secrets' )->set( 'provider:openai', 'sk-test-NOSECRET123456' );
		$logger = \BuddyBot\Advisor\Bootstrap::container()->get( 'logger' );
		$logger->warning( 'Bad key sk-test-NOSECRET123456', array( 'code' => 'AI-SYS-007', 'prompt' => 'SYSTEM PROMPT', 'post_content' => array( 'x' ), 'nested' => array( 'system' => 'SYSTEM PROMPT' ), 'authorization' => 'Bearer NOSECRET' ) );
		$logger->flush();
		list( , $id ) = $this->simple();
		$calls = array(
			array( 'GET', '/logs', null, true ),
			array( 'GET', '/diagnostics/health', null, true ),
			array( 'GET', '/outcomes', null, true ),
			array( 'GET', '/history', null, true ),
			array( 'GET', '/seo/status', null, true ),
			array( 'GET', '/discards', null, true ),
			array( 'POST', '/logs/client', array( 'message' => 'oops sk-test-NOSECRET123456', 'screen' => 'review' ), true ),
			// Ledger rows and the bundle carry token counts, costs and model ids by design; secrets never.
			array( 'GET', '/ledger', null, false ),
			array( 'GET', '/diagnostics/bundle', null, false ),
			array( 'GET', '/reports/export?kind=history', null, false ),
		);
		foreach ( $calls as list( $method, $path, $body, $strict ) ) {
			$query = array();
			if ( false !== strpos( $path, '?' ) ) {
				list( $path, $qs ) = explode( '?', $path, 2 );
				parse_str( $qs, $query );
			}
			$res  = $this->req( $method, $path, $body, true, $query );
			$data = $res->get_data();
			$json = is_string( $data ) ? $data : (string) wp_json_encode( $data );
			$this->assertLessThan( 300, $res->get_status(), "$method $path" );
			$this->assertStringNotContainsString( 'NOSECRET', $json, "$method $path" );
			$this->assertStringNotContainsString( 'SYSTEM PROMPT', $json, "$method $path" );
			$this->assertDoesNotMatchRegularExpression( '/sk-[A-Za-z0-9_-]{6,}|AIza[0-9A-Za-z_-]{10,}|-----BEGIN/', $json, "$method $path" );
			if ( $strict ) {
				$this->assertDoesNotMatchRegularExpression( self::PATTERN, $json, "$method $path" );
			}
		}
		$this->assertGreaterThan( 0, $id );
	}
}
