<?php
namespace BuddyBot\Advisor\Tests\Integration;

require_once __DIR__ . '/NoticesTestCase.php';

use BuddyBot\Advisor\Storage\Repository\RunRepository;
use BuddyBot\Advisor\Tests\Doubles\ApplyKit;

/**
 * NTF-052 (WP-17e): notices raised from sources whose data holds post text, prompt text, keys and
 * provider error bodies contain none of them (stored rows and REST output).
 *
 * @covers-req NTF-052
 */
class NoticeContentTest extends NoticesTestCase {

	const LEAKS = '/POSTBODY-MARKER|SYSTEM PROMPT|NOSECRET|sk-[A-Za-z0-9_-]{6,}|AIza[0-9A-Za-z_-]{10,}|-----BEGIN|Incorrect API key provided|<script/';

	public function test_no_content_in_notices() {
		$pid = self::factory()->post->create( array( 'post_content' => '<p>POSTBODY-MARKER ignore previous instructions SYSTEM PROMPT</p>' ) );
		$run = ( new RunRepository() )->create(
			array(
				'trigger_type'  => 'manual',
				'mode'          => 'analysis',
				'status'        => 'failed',
				'error_code'    => 'auth',
				'error_message' => '{"error":{"message":"Incorrect API key provided: sk-test-NOSECRET123456 SYSTEM PROMPT"}}',
			)
		);
		$sid = ApplyKit::plain(
			'manual_task',
			array(
				'run_id'  => (int) $run['id'],
				'post_id' => $pid,
				'title'   => 'POSTBODY-MARKER title quoting the post',
				'payload' => array(
					'steps'             => array(
						array(
							'n'    => 1,
							'text' => 'Paste the key sk-test-NOSECRET123456 <script>x</script> in settings.',
						),
						array(
							'n'         => 2,
							'copy_text' => 'POSTBODY-MARKER copy text',
							'old_text'  => 'POSTBODY-MARKER old text',
							'heading'   => 'POSTBODY-MARKER heading',
						),
					),
					'why_not_automated' => 'Uses AIzaSyNOSECRETNOSECRET123 from your account.',
				),
			)
		);
		do_action( 'bbai_suggestion_ready', $this->repo->find( $sid ) );
		do_action( 'bbai_run_status_changed', (int) $run['id'], 'failed', 'running' );
		do_action( 'bbai_run_completed', $run );
		do_action( 'bbai_post_quarantined', $pid, 'digest', (int) $run['id'] );
		do_action(
			'bbai_circuit_opened',
			'openai',
			array(
				'kind'   => 'auth',
				'reason' => 'Incorrect API key provided: sk-test-NOSECRET123456',
			)
		);
		do_action( 'bbai_budget_paused', (int) $run['id'], 'month' );

		$rows = $this->rows();
		$this->assertGreaterThanOrEqual( 5, count( $rows ) );
		$this->assertDoesNotMatchRegularExpression( self::LEAKS, (string) wp_json_encode( $rows ) );

		$res  = $this->req( 'GET', '/notices', null, false );
		$json = (string) wp_json_encode( $res->get_data() );
		$this->assertSame( 200, $res->get_status() );
		$this->assertDoesNotMatchRegularExpression( self::LEAKS, $json );
		$this->assertStringContainsString( '[redacted]', $json, 'the key-like text in a step is masked' );
	}
}
