<?php
namespace BuddyBot\Advisor\Tests\Integration;

require_once __DIR__ . '/SuggestionsTestCase.php';

use BuddyBot\Advisor\Tests\Doubles\ApplyKit;

/**
 * @covers-req SUG-009
 * @covers-req SUG-010
 * @covers-req SUG-011
 */
class SaveInputsTest extends SuggestionsTestCase {

	private function needs() {
		return array(
			array( 'id' => 'example', 'kind' => 'textarea', 'prompt' => 'A real example.', 'why' => 'Experience.' ),
		);
	}

	public function test_plain_insert_wp14_row_is_a_valid_start_and_inputs_recompute_status() {
		$pid = ApplyKit::post( 'block' );
		$id  = ApplyKit::insert( $pid, array( ApplyKit::op( 'replace_block', ApplyKit::leaf( $pid, '1' ), '<p>Our team saw [[INPUT:example]] last year.</p>' ) ), array( 'needs' => $this->needs() ) );
		$row = $this->repo->find( $id );
		$this->assertSame( 'needs_input', $row['status'] );
		$this->assertNull( $row['expires_gmt'] );
		$this->assertIsString( $row['reasoning'] );
		$res = $this->machine->transition( $id, 'accept', array( 'user_id' => 1 ) );
		$this->assertWPError( $res );
		$this->assertSame( 'bbai_invalid_transition', $res->get_error_code() );
		$res = $this->machine->save_inputs( $id, array( 'example' => '  ' ), 1 );
		$this->assertSame( 'needs_input', $res['status'] );
		$res = $this->machine->save_inputs( $id, array( 'example' => "A <b>bold</b> claim\nsecond line" ), 1 );
		$this->assertSame( 'proposed', $res['status'] );
		$this->assertSame( "A bold claim\nsecond line", $res['input_values']['example'] );
		$this->assertCount( 2, $this->audits( 'save_inputs' ) );
		$this->assertIsArray( $this->machine->transition( $id, 'accept', array( 'user_id' => 1 ) ) );
	}

	public function test_sanitise_per_type() {
		$m = '\BuddyBot\Advisor\Suggestions\SuggestionStateMachine';
		$this->assertSame( 'https://example.test/a', $m::sanitise( array( 'type' => 'url' ), 'https://example.test/a' ) );
		$this->assertSame( '', $m::sanitise( array( 'type' => 'url' ), 'javascript:alert(1)' ) );
		$this->assertSame( '', $m::sanitise( array( 'type' => 'url' ), 'ftp://example.test/' ) );
		$this->assertSame( '12.5', $m::sanitise( array( 'type' => 'number' ), ' 12.5 ' ) );
		$this->assertSame( '', $m::sanitise( array( 'type' => 'number' ), '12abc' ) );
		$this->assertSame( 'b', $m::sanitise( array( 'type' => 'choice', 'options' => array( 'a', 'b' ) ), 'b' ) );
		$this->assertSame( '', $m::sanitise( array( 'type' => 'choice', 'options' => array( 'a', 'b' ) ), 'c' ) );
		$this->assertSame( 'one line', $m::sanitise( array( 'type' => 'text' ), "one\nline<script>x</script>" ) );
	}
}
